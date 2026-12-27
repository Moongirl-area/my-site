<?php
declare(strict_types=1);
require __DIR__.'/price-variant-invalidation-event-test.php';
require __DIR__.'/../theme/inc/price-invalidation-validator.php';
function inval_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$context=['ingredient_key'=>'butter','now'=>$sp_test_now];
$validate=static fn($e,$a,$ctx=null,$run=1)=>sp_validate_price_invalidation_event($run,$e,$a,$ctx??$context);
$r=$validate($event,$audit);
inval_assert($r['ok'] && $r['event']['available']===true && $r['event']['regular_price_verified']===false,'genuine adapter event accepted without changing availability');
$e=$event;$e['available']=false;inval_assert(!$validate($e,$audit)['ok'],'unavailable cannot masquerade as invalidation');
$e=$event;$e['regular_price_verified']=true;inval_assert(!$validate($e,$audit)['ok'],'verified price cannot masquerade as invalidation');
$e=$event;$e['package_price']=1;inval_assert(!$validate($e,$audit)['ok'],'unexpected price data blocked');
$e=$event;$e['source']='torob';inval_assert(!$validate($e,$audit)['ok'],'unsupported source blocked');
$e=$event;$e['product_id']='0';inval_assert(!$validate($e,$audit)['ok'],'invalid product blocked');
$e=$event;$e['ingredient_key']='milk';inval_assert(!$validate($e,$audit)['ok'],'different ingredient blocked');
$e=$event;$e['observed_at']='2026-12-17T10:00:01+03:30';inval_assert($validate($e,$audit)['reason']==='future_timestamp','future event blocked');
$e=$event;$e['observed_at']='2026-12-10T09:59:59+03:30';inval_assert($validate($e,$audit)['reason']==='stale_event','stale event blocked');
$e=$event;$e['observed_at']='2026-02-30T10:00:00+03:30';inval_assert(!$validate($e,$audit)['ok'],'invalid calendar date blocked');
$a=$audit;$a['product_id']='999';inval_assert($validate($event,$a)['reason']==='audit_identity_mismatch','mismatched audit blocked');
$a=$audit;$a['event_type']='unavailable';inval_assert(!$validate($event,$a)['ok'],'wrong audit type blocked');
$a=$audit;$a['rejection_reason']='prohibited_price_source';inval_assert(!$validate($event,$a)['ok'],'invalid rejection reason blocked');
$a=$audit;$a['raw_status']='unavailable';inval_assert(!$validate($event,$a)['ok'],'inconsistent stock status blocked');
$a=$audit;$a['variant_status']=[];inval_assert(!$validate($event,$a)['ok'],'malformed stock status blocked');
$a=$audit;$a['product_url']='https://digikala.com.example.com/product/dkp-12345/';inval_assert(!$validate($event,$a)['ok'],'spoofed domain blocked');
$a=$audit;$a['product_url']='https://www.digikala.com/product/dkp-999/';inval_assert(!$validate($event,$a)['ok'],'mismatched product URL blocked');
$a=$audit;$a['extraction']['category']='';inval_assert(!$validate($event,$a)['ok'],'missing category blocked');
inval_assert(!$validate($event,$audit,$context,0)['ok'],'invalid run ID blocked');
inval_assert(!$validate($event,$audit,['ingredient_key'=>'milk','now'=>$sp_test_now])['ok'],'context ingredient mismatch blocked');
inval_assert(!$validate($event,$audit,['ingredient_key'=>'butter'])['ok'],'missing trusted current time blocked');
