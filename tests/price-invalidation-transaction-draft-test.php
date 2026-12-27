<?php
declare(strict_types=1);
require __DIR__.'/price-invalidation-run-guard-draft-test.php';
define('SP_INVALIDATION_DRAFT_TEST_ONLY',true);
require __DIR__.'/../theme/inc/price-invalidation-transaction-draft.php';
function tx_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
class FakeInvalidationDriver implements SP_Invalidation_Draft_Transaction_Driver {
 public bool $pinned=true,$start=true,$same=true,$roll=true,$commit_ok=true,$lock_ok=true,$read_ok=true,$throw_commit=false;
 public int $calls=0,$commits=0,$rollbacks=0,$reads=0; public string $insert_outcome='inserted';
 public array $run=[]; public ?array $existing=null,$race_row=null;
 public function is_pinned_and_exclusive():bool{return $this->pinned;}
 public function begin():bool{$this->calls++;return $this->start;}
 public function same_transaction():bool{return $this->same;}
 public function lock_run(int $run_id):array{return ['ok'=>$this->lock_ok,'row'=>$this->run];}
 public function lock_event(array $row):array{$this->reads++;return ['ok'=>$this->read_ok,'row'=>$this->existing];}
 public function insert_event(array $row):string{if($this->insert_outcome==='duplicate')$this->existing=$this->race_row;return $this->insert_outcome;}
 public function commit():bool{$this->commits++;if($this->throw_commit)throw new RuntimeException('private');return $this->commit_ok;}
 public function rollback():bool{$this->rollbacks++;return $this->roll;}
}
$driver=new FakeInvalidationDriver();$driver->run=$run;$coordinator=new SP_Invalidation_Draft_Transaction($driver);
$execute=static fn()=> $coordinator->execute(1,$event,$audit,$context);
$r=$execute();tx_assert($r['status']==='inserted' && $r['production_ready']===false && $driver->commits===1,'confirmed simulated insertion');
$driver->existing=$prepared['row'];$r=$execute();tx_assert($r['status']==='duplicate' && $driver->rollbacks===1,'matching retry resolved without insertion');
$conflict=$prepared['row'];$conflict['reason_code']='invalid_selling_price';$a=json_decode($conflict['audit_json'],true);$a['rejection_reason']='invalid_selling_price';$conflict['audit_json']=json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
$driver->existing=$conflict;$r=$execute();tx_assert($r['status']==='conflict','same identity different facts held');
$driver->existing=null;$driver->run['status']='completed';$r=$execute();tx_assert($r['status']==='rejected' && $r['code']==='run_not_running','finished run blocked');
$driver->run=$run;$driver->run['geographic_scope']='tehran';$r=$execute();tx_assert($r['status']==='rejected' && $r['code']==='run_scope_not_supported','unimplemented city scope blocked');
$driver->run=$run;$driver->run['sources_attempted']='["snapp_market"]';$r=$execute();tx_assert($r['status']==='rejected' && $r['code']==='source_not_in_run','unattempted source blocked');
$driver->run=$run;$driver->pinned=false;$prior=$driver->calls;$r=$execute();tx_assert($r['status']==='blocked' && $driver->calls===$prior,'unverified connection never begins');
$driver->pinned=true;$driver->start=false;$r=$execute();tx_assert($r['status']==='unknown' && $r['code']==='transaction_start_unconfirmed','uncertain start not success');
$driver->start=true;$driver->same=false;$r=$execute();tx_assert($r['status']==='unknown' && $r['code']==='connection_changed','lost connection not success');
$driver->same=true;$driver->lock_ok=false;$r=$execute();tx_assert($r['status']==='failed' && $r['code']==='run_read_failed','run read failure rolled back');
$driver->lock_ok=true;$driver->read_ok=false;$r=$execute();tx_assert($r['status']==='failed' && $r['code']==='event_read_failed','event read failure rolled back');
$driver->read_ok=true;$driver->insert_outcome='failed';$r=$execute();tx_assert($r['status']==='failed' && $r['code']==='event_insert_failed','failed insert rolled back');
$driver->roll=false;$r=$execute();tx_assert($r['status']==='unknown' && $r['code']==='rollback_unconfirmed','unconfirmed rollback unknown');
$driver->roll=true;$driver->insert_outcome='inserted';$driver->commit_ok=false;$previous=$driver->rollbacks;$r=$execute();tx_assert($r['status']==='unknown' && $r['code']==='commit_outcome_unknown' && $driver->rollbacks===$previous,'unconfirmed commit unknown without misleading rollback');
$driver->commit_ok=true;$driver->throw_commit=true;$r=$execute();tx_assert($r['status']==='unknown' && !str_contains(json_encode($r),'private'),'commit exception sanitized');
$driver->throw_commit=false;$driver->insert_outcome='duplicate';$driver->existing=null;$driver->race_row=$prepared['row'];$r=$execute();tx_assert($r['status']==='duplicate','duplicate insertion rereads and compares row');
$driver->existing=null;$driver->race_row=$conflict;$r=$execute();tx_assert($r['status']==='conflict','duplicate race with different facts blocked');
$driver->existing=null;$driver->race_row=null;$r=$execute();tx_assert($r['status']==='failed' && $r['code']==='duplicate_read_failed','unreadable duplicate not assumed success');
