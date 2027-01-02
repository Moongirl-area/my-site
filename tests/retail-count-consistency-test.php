<?php
/** Regression checks for explicit counts in the existing retail quote path. */
require __DIR__.'/retail-prices-test.php';
function count_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$egg=product(901,'تخم مرغ بسته ۱۲ عددی',5000000,3600000);
$ref=sp_retail_quote('egg',[$egg]);
count_assert($ref!==null && $ref['p']===41667.0,'no structured count uses regular price divided by 12');
$egg['package_count']=12; count_assert(sp_retail_quote('egg',[$egg])['p']===41667.0,'matching count accepted');
$egg['package_count']=20; count_assert(sp_retail_quote('egg',[$egg])===null,'conflicting top-level count rejected');
$egg['package_count']=12; $egg['properties']=['package_count'=>20]; count_assert(sp_retail_quote('egg',[$egg])===null,'conflicting nested count rejected');
$egg['properties']['package_count']='۱۲'; count_assert(sp_retail_quote('egg',[$egg])['p']===41667.0,'matching Persian digits accepted');
foreach ([null,0,-1,'',true,1.5,'12 eggs'] as $bad) { $egg['package_count']=$bad; count_assert(sp_retail_quote('egg',[$egg])===null,'invalid count rejected '.gettype($bad)); }
$egg['package_count']=12; $egg['default_variant']['price']['rrp_price']=null;
count_assert(sp_retail_quote('egg',[$egg])===null,'missing regular price not replaced by discount');
