<?php
ob_start();require __DIR__.'/price-variant-aggregation-test.php';ob_end_clean();
require_once __DIR__.'/../theme/inc/price-schema.php';
class SP_Price_Observation_Reader {
 const DEFAULT_SAFETY_LIMIT=2500, MAX_SAFETY_LIMIT=10000, DEFAULT_PAGE_SIZE=100, MAX_PAGE_SIZE=250;
 function get_observations_for_aggregation($run,$key,$opts){
 $observations=[sp_vagg_obs(['product_id'=>'201','observed_at'=>'2020-01-01T10:00:00Z']),sp_vagg_obs(['product_id'=>'202','observed_at'=>'2020-01-01T10:00:00Z'])];
 return ['ok'=>true,'status'=>'complete','is_complete'=>true,'run_status'=>'completed','geographic_scope'=>'unspecified','observations'=>$observations,'audits'=>array_map(fn($o)=>['source'=>$o['source'],'product_id'=>$o['product_id'],'ingredient_key'=>$o['ingredient_key'],'available'=>true,'observed_at'=>$o['observed_at'],'location'=>['city'=>null,'verified'=>false]],$observations),'aggregation_options'=>['now'=>'2020-01-01T11:00:00Z'],'pagination'=>['pages_read'=>1]];
 }
}
class SP_Price_Proposal_Writer {
 const DEFAULT_BATCH_SIZE=100,MAX_BATCH_SIZE=250;
 function insert_proposals_batch(...$args){throw new RuntimeException('Stale observations reached writer');}
}
require __DIR__.'/../theme/inc/price-proposal-pipeline.php';
$p=new SP_Price_Proposal_Pipeline(null,new SP_Price_Observation_Reader(),new SP_Price_Proposal_Writer());
$r=$p->run(1,'butter');
if($r['status']!=='no_proposals'||$r['counts']['inserted']!==0)throw new RuntimeException(json_encode($r));
$r=$p->run(1,'butter',['observations'=>[]]);
if($r['ok']||$r['counts']['inserted']!==0)throw new RuntimeException('Caller data accepted');
echo "Pipeline stale-data and caller-input checks passed.\n";
