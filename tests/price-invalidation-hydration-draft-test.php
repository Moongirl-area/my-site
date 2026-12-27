<?php
declare(strict_types=1);
require __DIR__.'/price-invalidation-run-guard-draft-test.php';
require __DIR__.'/../theme/inc/price-invalidation-hydration-draft.php';
function hyd_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$row=$prepared['row'];
$read=static fn($r,$c=null)=>sp_hydrate_invalidation_row_draft($r,$c??$context);
$h=$read($row);
hyd_assert($h['ok'] && $h['event']===$event && $h['production_ready']===false,'stored event round-trips exactly');
foreach (['raw_status','variant_status','status','product_url','rejection_reason'] as $k) hyd_assert($h['audit'][$k]===$audit[$k],"preserved $k");
hyd_assert($h['audit']['location']==$audit['location'],'preserved scope evidence');
hyd_assert($h['audit']['extraction']['category']===$audit['extraction']['category'],'preserved category');
hyd_assert(in_array('read_completeness_unverified',$h['warnings'],true),'partial reads cannot claim completeness');
$r=$row;$r['run_id']='1';hyd_assert($read($r)['ok'],'database numeric run string accepted');
$r=$row;$a=json_decode($r['audit_json'],true);unset($a['raw_status']);$r['audit_json']=json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);hyd_assert(!$read($r)['ok'],'legacy lossy evidence rejected');
$r=$row;$a=json_decode($r['audit_json'],true);$a['raw_status']='unavailable';$r['audit_json']=json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);hyd_assert(!$read($r)['ok'],'changed stock evidence rejected');
$r=$row;$a=json_decode($r['audit_json'],true);$a['location']['city']='tehran';$r['audit_json']=json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);hyd_assert(!$read($r)['ok'],'unsupported city scope rejected');
$r=$row;$a=json_decode($r['audit_json'],true);$a['rejection_reason']='bogus';$r['reason_code']='bogus';$r['audit_json']=json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);hyd_assert(!$read($r)['ok'],'unrecognized reason rejected by validator');
$r=$row;$r['audit_json']='{}';hyd_assert(!$read($r)['ok'],'incomplete audit rejected');
hyd_assert(!$read($row,['ingredient_key'=>'milk','now'=>$context['now']])['ok'],'wrong ingredient blocked');
hyd_assert(!$read($row,['ingredient_key'=>'butter','now'=>'2026-12-25T10:00:00+03:30'])['ok'],'stale event blocked');
$a=$audit;$a['location']['city']='tehran';hyd_assert(!sp_price_invalidation_draft_row(1,$event,$a,$context)['ok'],'city evidence cannot be silently discarded');
$r=$row;$a=json_decode($r['audit_json'],true);$a['raw_status']='MARKETABLE';$r['audit_json']=json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);hyd_assert(sp_compare_invalidation_retry_rows($row,$r)['status']==='conflict','changed evidence causes retry conflict');
$agg=sp_aggregate_variant_prices('butter',[$old['observation'],$h['event']],['now'=>$sp_test_now,'audits'=>[$old['audit'],$h['audit']]]);
hyd_assert($agg['valid_sample_count']===0 && $agg['variant_count']===0,'reconstructed event suppresses older sample in memory');
