<?php
if(PHP_SAPI!=='cli')exit;
define('ABSPATH',__DIR__.'/');
require __DIR__.'/../theme/inc/price-history-migration-preflight.php';
class PreflightTestDB {
 public $prefix='test_',$last_error='',$rows=[],$args=[],$fail=false;
 function prepare($sql,...$args){$this->args=$args;return $sql;}
 function get_var($sql){if($this->fail)$this->last_error='private info';return null;}
 function get_row($sql,$mode){return null;}
 function get_results($sql,$mode){if($this->fail){$this->last_error='private info';return null;}return array_slice(array_values(array_filter($this->rows,fn($r)=>$r['id']>$this->args[0])),0,$this->args[1]);}
}
$key='egg_chicken_standard|species:chicken|grade:a';
$row=['id'=>1,'proposal_id'=>1,'run_id'=>1,'price_scope'=>'reference','ingredient_key'=>'egg','brand_id'=>'','brand_name'=>'','variant_id'=>'egg_chicken_standard','compatibility_key'=>$key,'compatibility_hash'=>sp_price_compatibility_hash($key),'variant_name_fa'=>'تخم مرغ','geographic_scope'=>'tehran','unit'=>'عدد','approved_price'=>'35500.00','approval_source'=>'proposal_approved','confidence'=>'high','sample_count'=>3,'source_count'=>1,'is_current'=>1,'approved_by'=>1,'observed_at_utc'=>'2026-12-17 12:00:00','effective_from_utc'=>'2026-12-17 13:00:00','superseded_at_utc'=>null];
$db=new PreflightTestDB();$p=new SP_Price_History_Migration_Preflight($db);$n=0;
function pre_assert($x,$m){global $n;if(!$x)throw new RuntimeException($m);++$n;}
$init=new ReflectionMethod($p,'init_report_state');$scan=new ReflectionMethod($p,'scan_history_rows');
$meta=['columns'=>[]];$cfg=['page_size'=>2,'safety_limit'=>20,'max_issues'=>10,'catalog'=>['egg'=>['unit'=>'عدد']]];
$run=function($rows,$config=null)use($db,$p,$init,$scan,$meta,$cfg){$db->rows=$rows;$state=$init->invoke($p);$args=['test_sp_price_history',$meta,$config??$cfg,&$state];$scan->invokeArgs($p,$args);return $state;};
$x=$run([$row]);pre_assert($x['scan']['is_complete']&&$x['scan_counts']['invalid_rows']===0,'valid');
$x=$run([$row,['id'=>2,'proposal_id'=>2]+$row]);pre_assert($x['scan_counts']['duplicate_active_identities']===1,'duplicate');
$x=$run([$row,['id'=>2,'proposal_id'=>2,'geographic_scope'=>'karaj']+$row]);pre_assert($x['scan_counts']['duplicate_active_identities']===0,'separate city');
$x=$run([['is_current'=>2]+$row]);pre_assert($x['scan_counts']['malformed_current_flags']===1,'invalid flag');
$x=$run([['compatibility_hash'=>str_repeat('a',64)]+$row]);pre_assert($x['scan_counts']['compatibility_hash_mismatches']===1,'bad hash');
$x=$run([$row,['id'=>2,'proposal_id'=>2]+$row],['page_size'=>1,'safety_limit'=>1,'max_issues'=>10,'catalog'=>$cfg['catalog']]);pre_assert(!$x['scan']['is_complete']&&$x['scan']['limit_reached'],'incomplete');
$huge='egg_chicken_standard|'.str_repeat('a',64000);$many=[];
for($i=1;$i<=70;$i++)$many[]=['id'=>$i,'proposal_id'=>$i,'compatibility_key'=>$huge,'compatibility_hash'=>sp_price_compatibility_hash($huge),'geographic_scope'=>'city'.$i]+$row;
$x=$run($many,['page_size'=>10,'safety_limit'=>100,'max_issues'=>10,'catalog'=>$cfg['catalog']]);pre_assert(!$x['scan']['is_complete']&&$x['scan']['memory_limit_reached'],'memory bound');
$final=new ReflectionMethod($p,'finalize_report');$x=$final->invoke($p,'complete',null,'ok',$init->invoke($p));pre_assert($x['data_scan_clean']&&!$x['migration_ready'],'not ready');
$db->fail=true;$x=$p->inspect();pre_assert($x['status']==='database_error'&&!str_contains(json_encode($x),'private info'),'database failure');
echo "Preflight passed $n simulated database checks.\n";
