<?php
/** Regression checks: unknown/non-supermarket categories must not yield a quote. */
require __DIR__.'/retail-prices-test.php';
function category_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$egg=product(901,'تخم مرغ بسته ۱۲ عددی',5000000,3600000);
category_assert(sp_retail_quote('egg',[$egg])['p']===41667.0,'valid supermarket and regular price');
foreach (['[FF,لبنیات]','[DF,لبنیات]'] as $cat) {
  $egg['data_layer']['category']=$cat;
  category_assert(sp_retail_quote('egg',[$egg])!==null,'allowed category '.substr($cat,0,3));
}
foreach (['',null,42,'[XX,لبنیات]','[FFX,لبنیات]','fashion'] as $cat) {
  $egg['data_layer']['category']=$cat;
  category_assert(sp_retail_quote('egg',[$egg])===null,'unverified category rejected');
}
unset($egg['data_layer']); category_assert(sp_retail_quote('egg',[$egg])===null,'missing category rejected');
$egg['data_layer']=['category'=>'[FF,لبنیات]'];$egg['default_variant']['price']['rrp_price']=null;
category_assert(sp_retail_quote('egg',[$egg])===null,'category alone cannot substitute missing regular price');
