<?php
declare(strict_types=1);
require __DIR__.'/price-invalidation-validator-test.php';
require __DIR__.'/../theme/inc/price-schema.php';
require __DIR__.'/../theme/inc/price-invalidation-storage-draft.php';
function storage_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$prepared=sp_price_invalidation_draft_row(1,$event,$audit,$context);
storage_assert($prepared['ok'] && $prepared['row']['event_type']==='price_unverified','prepared unverified event');
storage_assert(!array_key_exists('available',$prepared['row']) && !array_key_exists('unit_price',$prepared['row']),'neither stock nor price recorded');
storage_assert($prepared['row']['observed_at_utc']==='2026-12-17 06:30:00','UTC conversion');
storage_assert(in_array('run_not_checked',$prepared['warnings'],true),'unverified run explicitly reported');
$evidence=json_decode($prepared['row']['audit_json'],true,512,JSON_THROW_ON_ERROR);
storage_assert($evidence['available']===true && $evidence['regular_price_verified']===false,'audit preserves observed marketability and unverified price');
$a=$audit; $a['untrusted_field']='PRIVATE_MARKER';$p=sp_price_invalidation_draft_row(1,$event,$a,$context);
storage_assert(!str_contains($p['row']['audit_json'],'PRIVATE_MARKER'),'audit uses minimal allowlist');
$e=$event;$e['available']=false;storage_assert(!sp_price_invalidation_draft_row(1,$e,$audit,$context)['ok'],'unavailable event rejected');
storage_assert(!sp_price_invalidation_draft_row(0,$event,$audit,$context)['ok'],'invalid run rejected');
$a=$audit;$a['product_url']='https://www.digikala.com/product/dkp-12345/'.str_repeat('x',520);
storage_assert(sp_price_invalidation_draft_row(1,$event,$a,$context)['reason']==='product_url_too_long','oversized product URL rejected');
$a=$audit;$a['extraction']['category']='[FF,'.str_repeat('a',500).']';
storage_assert(sp_price_invalidation_draft_row(1,$event,$a,$context)['reason']==='category_too_long','oversized category rejected');
$sql=sp_price_invalidation_draft_sql(null,'test_');
storage_assert(str_contains($sql,'`test_sp_price_invalidation_events`') && str_contains($sql,'UNIQUE KEY uniq_event_identity'),'separate event table and uniqueness SQL');
$blocked=false;try{sp_price_invalidation_draft_sql(null,str_repeat('x',40));}catch(InvalidArgumentException $e){$blocked=true;}
storage_assert($blocked,'prefix too long for event table rejected');
$blocked=false;try{sp_price_invalidation_draft_sql(null,'bad-prefix');}catch(InvalidArgumentException $e){$blocked=true;}
storage_assert($blocked,'malformed prefix rejected');
