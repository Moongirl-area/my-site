<?php
if(PHP_SAPI!=='cli')exit;
define('ABSPATH',__DIR__.'/');
require __DIR__.'/../theme/inc/price-history-reader.php';
class SP_History_Test_DB {
 public $prefix='test_',$last_error='',$rows=[],$args=[],$fail=false,$query_count=0,$fail_at=0;
 function prepare($sql,...$args){$this->args=$args;return $sql;}
 function get_row($sql,$mode){return null;}
 function get_results($sql,$mode){++$this->query_count;if($this->fail||$this->query_count===$this->fail_at){$this->last_error='internal error';return null;}
 if(str_contains($sql,'SELECT id FROM'))return array_map(fn($r)=>['id'=>$r['id']],$this->rows);
 return $this->rows;}
}
$key='egg_chicken_standard|species:chicken|grade:a';
$row=['id'=>1,'proposal_id'=>1,'run_id'=>1,'price_scope'=>'reference','ingredient_key'=>'egg','brand_id'=>'','brand_name'=>'','variant_id'=>'egg_chicken_standard','compatibility_key'=>$key,'compatibility_hash'=>sp_price_compatibility_hash($key),'variant_name_fa'=>'تخم مرغ','geographic_scope'=>'tehran','unit'=>'عدد','approved_price'=>'35500.00','approval_source'=>'proposal_approved','confidence'=>'high','sample_count'=>3,'source_count'=>1,'is_current'=>1,'approved_by'=>1,'observed_at_utc'=>'2026-12-17 12:00:00','effective_from_utc'=>'2026-12-17 13:00:00','superseded_at_utc'=>null,'audit_json'=>'{"source":"private"}'];
$db=new SP_History_Test_DB();$db->rows=[$row];$r=new SP_Price_History_Reader($db);$opts=['ingredients'=>['egg'=>['unit'=>'عدد']]];
$n=0;function hist_assert($b,$msg){global $n;if(!$b)throw new RuntimeException($msg);++$n;}
$x=$r->get_current_reference_price('egg',$key,'tehran',$opts);
hist_assert($x['ok']&&$x['record']['approved_price']==='35500.00','reference');
hist_assert(!isset($x['public_projection']['audit_json'])&&!str_contains(json_encode($x['public_projection']),'private'),'internal audit');
$db->rows=[$row,['id'=>2]+array_diff_key($row,['id'=>true])];
$x=$r->get_current_reference_price('egg',$key,'tehran',$opts);
hist_assert($x['status']==='conflict'&&$x['record']===null,'multiple current');
$db->rows=[];hist_assert($r->get_current_reference_price('egg',$key,'tehran',$opts)['status']==='not_found','missing');
$db->fail=true;hist_assert($r->get_current_reference_price('egg',$key,'tehran',$opts)['code']==='database_error','db error');
$db->fail=false;$db->rows=[$row,['id'=>2]+array_diff_key($row,['id'=>true])];$db->query_count=0;$db->fail_at=2;
$x=$r->get_reference_history('egg',$key,'tehran',['page_size'=>1,'ingredients'=>$opts['ingredients']]);
hist_assert($x['code']==='database_error','cross-page query failure');
$db->fail_at=0;$db->rows=[$row];$db->rows[0]['compatibility_hash']=str_repeat('a',64);
hist_assert($r->get_current_reference_price('egg',$key,'tehran',$opts)['code']==='malformed_stored_record','hash mismatch');
echo "History reader passed $n simulated database checks.\n";
