<?php
ob_start();require __DIR__.'/price-variant-aggregation-test.php';ob_end_clean();
require_once __DIR__.'/../theme/inc/price-proposal-writer.php';
class ProposalTestDB {
 public $prefix='test_',$last_error='',$insert_id=0,$active=false,$rows=[],$before=[],$prepared=[],$fault='',$run_status='completed';
 function prepare($sql,...$args){$this->prepared=$args;return $sql;}
 function get_var($sql){return 21;}
 function get_row($sql,$mode){return ['id'=>1,'status'=>$this->run_status,'geographic_scope'=>'unspecified','sources_attempted'=>'["digikala_fresh"]','started_at_utc'=>'2026-12-17 06:00:00','finished_at_utc'=>'2026-12-17 09:00:00'];}
 function get_results($sql,$mode){return array_values(array_intersect_key($this->rows,array_flip($this->prepared)));}
 function query($sql){
 if($sql==='SET TRANSACTION ISOLATION LEVEL READ COMMITTED')return !$this->active;
 if($sql==='START TRANSACTION'){$this->active=true;$this->before=$this->rows;return true;}
 if($sql==='ROLLBACK'){$this->active=false;$this->rows=$this->before;return true;}
 if($sql==='COMMIT'){if($this->fault==='commit')return false;$this->active=false;return true;}
 if(str_starts_with($sql,'INSERT INTO')){
 if($this->fault==='write')return false;
 preg_match('/\(([^)]+)\) SELECT (.*?) FROM DUAL/',$sql,$m);
 $cols=array_map('trim',explode(',',$m[1]));$types=array_map('trim',explode(',',$m[2]));$values=$this->prepared;$row=[];
 foreach($cols as $i=>$c)$row[$c]=$types[$i]==='NULL'?null:array_shift($values);
 if(array_shift($values)!==21)return 0;
 $row['id']=++$this->insert_id;$this->rows[$row['proposal_hash']]=$row;return 1;
 }return false;
 }
}
$o=[sp_vagg_obs(['product_id'=>'101']),sp_vagg_obs(['product_id'=>'102','brand_id'=>'pegah','brand_name'=>'پگاه','title'=>'کره حیوانی پگاه ۱۰۰ گرم','package_price'=>160000,'unit_price'=>1600000])];
$q=sp_aggregate_variant_prices('butter',$o,['now'=>$sp_vagg_now]);$key=array_key_first($q['variants']);$ctx=['now'=>$sp_vagg_now];$db=new ProposalTestDB();$w=new SP_Price_Proposal_Writer($db);
function check_pw($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$a=$w->insert_reference_proposal(1,$q,$key,$ctx);check_pw($a['status']==='inserted',json_encode($a));
$b=$w->insert_reference_proposal(1,$q,$key,$ctx);check_pw($b['status']==='duplicate',json_encode($b));
$id=array_key_first($q['variants'][$key]['brands']);$c=$w->insert_brand_proposal(1,$q,$key,$id,$ctx);check_pw($c['status']==='inserted',json_encode($c));
$e=$db->rows[array_key_first($db->rows)];$e['approval_status']='approved';$db->rows[$e['proposal_hash']]=$e;
check_pw($w->insert_reference_proposal(1,$q,$key,$ctx)['status']==='conflict','reviewed immutable');
$db->run_status='running';check_pw($w->insert_reference_proposal(1,$q,$key,$ctx)['code']==='run_not_completed','run incomplete');
$db->run_status='completed';$db->active=true;check_pw($w->insert_reference_proposal(1,$q,$key,$ctx)['ok']===false&&$db->active,'external transaction');
$db->active=false;$db->fault='write';$other=array_keys($q['variants'][$key]['brands'])[1];$r=$w->insert_brand_proposal(1,$q,$key,$other,$ctx);check_pw(!$r['ok']&&$r['rolled_back'],'rollback on error');
echo "Proposal writer passed 7 checks with simulated DB.\n";
