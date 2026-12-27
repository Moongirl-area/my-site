<?php
/** In-memory propagation only. No DB writer or production pipeline connection. */
require __DIR__.'/price-adapters-test.php';
function event_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$adapter=new SP_Digikala_Fresh_Adapter();
$old=$adapter->adapt_product('butter',sp_dk_fixture(),['observed_at'=>'2026-12-17T09:00:00+03:30']);
event_assert($old['accepted'],'older valid observation');
$bad=sp_dk_fixture(); unset($bad['default_variant']['price']['rrp_price']);
$batch=$adapter->adapt_products('butter',[$bad],['observed_at'=>$sp_test_now]);
event_assert(count($batch['observations'])===0 && count($batch['rejected'])===1 && count($batch['invalidation_events'])===1,'invalid price returned as separate in-memory event');
$event=$batch['invalidation_events'][0];
event_assert($event['available']===true && $event['regular_price_verified']===false,'price uncertainty does not assert stock is unavailable');
$q=sp_aggregate_ingredient_prices('butter',[$old['observation'],$event],['now'=>$sp_test_now]);
event_assert($q['reference_price']===null,'new invalid event blocks older price');
$q=sp_aggregate_ingredient_prices('butter',[$event,$old['observation']],['now'=>$sp_test_now]);
event_assert($q['reference_price']===null,'suppression is independent of order');
$other=$bad;$other['id']=999;unset($other['url']);
$event2=$adapter->adapt_products('butter',[$other],['observed_at'=>$sp_test_now])['invalidation_events'][0];
event_assert(sp_aggregate_ingredient_prices('butter',[$old['observation'],$event2],['now'=>$sp_test_now])['reference_price']!==null,'different product does not suppress');
$untrusted=$bad;$untrusted['source']='torob';
event_assert(count($adapter->adapt_products('butter',[$untrusted],['observed_at'=>$sp_test_now])['invalidation_events'])===0,'untrusted source cannot issue event');
$uncat=$bad;unset($uncat['data_layer']['category']);
event_assert(count($adapter->adapt_products('butter',[$uncat],['observed_at'=>$sp_test_now])['invalidation_events'])===0,'unverified category cannot issue event');
$badid=$bad;unset($badid['id']);
event_assert(count($adapter->adapt_products('butter',[$badid],['observed_at'=>$sp_test_now])['invalidation_events'])===0,'missing product id cannot issue event');
event_assert(count($adapter->adapt_products('butter',[$bad],[])['invalidation_events'])===0,'missing observation time cannot issue event');
event_assert(sp_aggregate_ingredient_prices('butter',[$old['observation']],['now'=>$sp_test_now])['reference_price']!==null,'older valid price alone is eligible in fixture');
$badurl=$bad;$badurl['url']=['uri'=>'https://example.com/product/1'];
event_assert(count($adapter->adapt_products('butter',[$badurl],['observed_at'=>$sp_test_now])['invalidation_events'])===0,'invalid URL cannot issue event');
$badtitle=$bad;$badtitle['title_fa']='مربا شیشه ۱۰۰ گرم';
event_assert(count($adapter->adapt_products('butter',[$badtitle],['observed_at'=>$sp_test_now])['invalidation_events'])===0,'ingredient mismatch cannot issue event');
$badstock=$bad;unset($badstock['status']);
event_assert(count($adapter->adapt_products('butter',[$badstock],['observed_at'=>$sp_test_now])['invalidation_events'])===0,'unknown stock cannot issue marketable event');
$event_old=$event;$event_old['observed_at']='2026-12-17T08:00:00+03:30';
event_assert(sp_aggregate_ingredient_prices('butter',[$old['observation'],$event_old],['now'=>$sp_test_now])['reference_price']!==null,'older event does not block newer valid price');
