<?php
/** Ensure a newer unusable observation cannot revive an earlier price for the same product. */
require __DIR__.'/price-aggregation-test.php';
function latest_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$old=['brand_id'=>'simorgh','brand_name'=>'سیمرغ','observed_at'=>'2026-12-17T15:00:00+03:30']+offer_fixture(1,100);
$new=['brand_id'=>'simorgh','brand_name'=>'سیمرغ','observed_at'=>TEST_NOW]+offer_fixture(1,200);
$cases=[['regular_price_verified'=>false],['available'=>'unknown'],['package_quantity'=>0],['package_price'=>null],['unit'=>'kg'],['unit_price'=>900]];
foreach($cases as $patch){$bad=$patch+$new; foreach([[$old,$bad],[$bad,$old]] as $rows){$q=quote_fixture($rows);latest_assert($q['reference_price']===null,'new invalid blocks old '.key($patch));}}
$bad=['regular_price_verified'=>false]+$new;
$q=quote_fixture([$old,$bad]);
latest_assert(in_array('superseded_by_invalid_observation',array_column($q['excluded_observations'],'reason'),true),'suppression reason recorded');
$bad=['regular_price_verified'=>false,'observed_at'=>TEST_NOW]+$old;$tie=['observed_at'=>TEST_NOW]+$old;
latest_assert(quote_fixture([$bad,$tie])['reference_price']===null,'invalid wins timestamp tie');
$bad=['regular_price_verified'=>false,'observed_at'=>'2026-12-17T14:00:00+03:30']+$old;
latest_assert(quote_fixture([$bad,$new])['reference_price']===200,'new valid replaces older invalid');
$bad=['regular_price_verified'=>false,'product_id'=>2]+$new;
latest_assert(quote_fixture([$old,$bad])['reference_price']===100,'different product does not block');
$bad=['regular_price_verified'=>false,'ingredient_key'=>'milk']+$new;
latest_assert(quote_fixture([$old,$bad])['reference_price']===100,'different ingredient does not block');
$bad=['regular_price_verified'=>false,'source'=>'torob']+$new;
latest_assert(quote_fixture([$old,$bad])['reference_price']===100,'disallowed source does not block');
$bad=['regular_price_verified'=>false,'observed_at'=>'2026-12-17T16:01:00+03:30']+$new;
latest_assert(quote_fixture([$old,$bad])['reference_price']===100,'future timestamp does not block');
