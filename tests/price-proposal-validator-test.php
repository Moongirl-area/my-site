<?php
ob_start();require __DIR__.'/price-variant-aggregation-test.php';ob_end_clean();
require_once __DIR__.'/../theme/inc/price-proposal-validator.php';
$obs=[sp_vagg_obs(['product_id'=>'101']),sp_vagg_obs(['product_id'=>'102','brand_id'=>'pegah','brand_name'=>'پگاه','title'=>'کره حیوانی پگاه ۱۰۰ گرم','package_price'=>160000,'unit_price'=>1600000])];
$q=sp_aggregate_variant_prices('butter',$obs,['now'=>$sp_vagg_now]);
$key=array_key_first($q['variants']);$group=$q['variants'][$key];$v=new SP_Price_Proposal_Validator();$ctx=['now'=>$sp_vagg_now];$n=0;
$check=function($ok,$label)use(&$n){if(!$ok)throw new RuntimeException($label);$n++;};
$r=$v->validate_reference_proposal(1,$q,$key,$ctx);
$check($r['ok'],'reference accepted '.json_encode($r['errors']??[]));
$check($r['row']['approval_status']==='pending' && $r['row']['approved_price']===null,'pending only');
$check(!isset($r['public_projection']['approved_price']),'pending private');
$ids=array_keys($group['brands']);
foreach($ids as $id){$b=$v->validate_brand_proposal(1,$q,$key,$id,$ctx);$check($b['ok']&&$b['row']['brand_id']===$id,'brand preserved');$check($r['row']['proposal_hash']!==$b['row']['proposal_hash'],'distinct identities');}
$bad=$q;$bad['variants'][$key]['reference_price']*=5;$check(!$v->validate_reference_proposal(1,$bad,$key,$ctx)['ok'],'altered price rejected');
$bad=$q;$bad['variants'][$key]['brands'][$ids[0]]['price']*=5;$check(!$v->validate_brand_proposal(1,$bad,$key,$ids[0],$ctx)['ok'],'altered brand rejected');
$check(!$v->validate_reference_proposal(1,$q,$key,['now'=>$sp_vagg_now,'approval_status'=>'approved'])['ok'],'approval override rejected');
$check(!$v->validate_reference_proposal(1,$q,'other',$ctx)['ok'],'missing variant');
$check(!$v->validate_brand_proposal(1,$q,$key,'nonexistent',$ctx)['ok'],'unknown brand');
$check(!$v->validate_reference_proposal(1,$q,$key,['now'=>$sp_vagg_now,'expected_city'=>'tehran'])['ok'],'city mismatch');
echo "Proposal validation passed $n assertions.\n";
