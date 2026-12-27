<?php
declare(strict_types=1);
require __DIR__.'/price-invalidation-retry-draft-test.php';
require __DIR__.'/../theme/inc/price-invalidation-run-guard-draft.php';
function guard_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$run=['id'=>'1','status'=>'running','finished_at_utc'=>null,'geographic_scope'=>'unspecified','sources_attempted'=>'["digikala_fresh"]','started_at_utc'=>'2026-12-17 06:00:00'];
$check=static fn($r,$e=null,$a=null,$ctx=null,$id=1)=>sp_prepare_invalidation_for_run_draft($id,$e??$event,$a??$audit,$ctx??$context,$r);
$r=$check($run);guard_assert($r['ok'] && $r['status']==='review_only' && !$r['write_allowed'],'valid snapshot is review only');
guard_assert(in_array('run_snapshot_not_locked',$r['warnings'],true),'unlocked snapshot warning');
$bad=$run;$bad['id']='2';guard_assert($check($bad)['reason']==='run_identity_mismatch','reject different run');
$bad=$run;$bad['status']='completed';guard_assert($check($bad)['reason']==='run_not_running','reject completed run');
$bad=$run;$bad['status']='failed';guard_assert($check($bad)['reason']==='run_not_running','reject failed run');
$bad=$run;$bad['finished_at_utc']='2026-12-17 06:40:00';guard_assert($check($bad)['reason']==='run_not_running','reject finished timestamp');
$bad=$run;unset($bad['finished_at_utc']);guard_assert($check($bad)['reason']==='run_not_running','reject missing finished field');
$bad=$run;$bad['geographic_scope']='tehran';guard_assert($check($bad)['reason']==='run_scope_not_supported','reject scoped run until supported');
$a=$audit;$a['location']['city']='تهران';guard_assert($check($run,null,$a)['reason']==='event_scope_not_supported','reject city tagged event');
$a=$audit;$a['location']['verified']=true;guard_assert($check($run,null,$a)['reason']==='event_scope_not_supported','reject verified location without scoping');
foreach (['',null,'{}','{"0":"digikala_fresh"}','[]','["torob"]','["digikala_fresh",17]'] as $s) {$bad=$run;$bad['sources_attempted']=$s;guard_assert($check($bad)['reason']==='invalid_run_sources','reject invalid source list');}
$bad=$run;$bad['sources_attempted']='["snapp_market"]';guard_assert($check($bad)['reason']==='source_not_in_run','reject unattempted source');
$bad=$run;$bad['started_at_utc']='2026-12-17 06:30:01';guard_assert($check($bad)['reason']==='event_before_run_start','reject prior cached event');
$bad=$run;$bad['started_at_utc']='2026-02-30 06:00:00';guard_assert($check($bad)['reason']==='invalid_run_start','reject invalid run start');
$bad=$run;$bad['started_at_utc']='2026-12-17 06:30:00';guard_assert($check($bad)['ok'],'allow same-second run start');
$e=$event;$e['regular_price_verified']=true;guard_assert(!$check($run,$e)['ok'],'reject invalid event');
guard_assert(!$check($run,null,null,null,0)['ok'],'reject invalid run argument');
