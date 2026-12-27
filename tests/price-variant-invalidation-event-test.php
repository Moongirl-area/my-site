<?php
/** In-memory integration only, no database or proposal pipeline. */
require __DIR__.'/price-adapter-invalidation-event-test.php';
require __DIR__.'/../theme/inc/price-variants.php';
require __DIR__.'/../theme/inc/price-variant-aggregation.php';
function variant_event_assert($v,$msg){if(!$v){fwrite(STDERR,"FAIL $msg\n");exit(1);} echo "PASS $msg\n";}
$now=['now'=>$sp_test_now];
$oldres=sp_aggregate_variant_prices('butter',[$old['observation']],$now+['audits'=>[$old['audit']]]);
variant_event_assert($oldres['valid_sample_count']===1,'older verified observation is eligible');
$event=$batch['invalidation_events'][0];$audit=$batch['invalidation_audits'][0];
variant_event_assert($audit['available']===true && $audit['event_type']==='price_unverified','audit distinguishes unverified price from unavailable');
$res=sp_aggregate_variant_prices('butter',[$old['observation'],$event],$now+['audits'=>[$old['audit'],$audit]]);
variant_event_assert($res['valid_sample_count']===0 && $res['variant_count']===0,'new invalidation suppresses old variant price');
variant_event_assert(in_array('unverified_regular_price',array_column($res['excluded_observations'],'reason'),true),'unverified price excluded explicitly');
$res=sp_aggregate_variant_prices('butter',[$event,$old['observation']],$now+['audits'=>[$audit,$old['audit']]]);
variant_event_assert($res['valid_sample_count']===0,'reversed observations and audits do not revive price');
$res=sp_aggregate_variant_prices('butter',[$old['observation'],$event],$now+['audits'=>[$old['audit']]]);
variant_event_assert(in_array('audit_mismatch',$res['review_reasons'],true) && $res['valid_sample_count']===0,'missing audit fails closed');
$tampered=$audit;$tampered['product_id']='999';
$res=sp_aggregate_variant_prices('butter',[$old['observation'],$event],$now+['audits'=>[$old['audit'],$tampered]]);
variant_event_assert(in_array('audit_mismatch',$res['review_reasons'],true),'incorrect event audit rejected');
$multi=sp_adapt_multi_source_products('butter',['digikala_fresh'=>[$bad]],['observed_at'=>$sp_test_now]);
variant_event_assert(count($multi['invalidation_events'])===1 && count($multi['invalidation_audits'])===1,'multisource preserves paired event and audit');
variant_event_assert($multi['invalidation_events'][0]['product_id']===$multi['invalidation_audits'][0]['product_id'],'multisource event identity aligned');
$other=$bad;$other['id']=999;unset($other['url']);
$otherbatch=$adapter->adapt_products('butter',[$other],['observed_at'=>$sp_test_now]);
$res=sp_aggregate_variant_prices('butter',[$old['observation'],$otherbatch['invalidation_events'][0]],$now+['audits'=>[$old['audit'],$otherbatch['invalidation_audits'][0]]]);
variant_event_assert($res['valid_sample_count']===1,'invalid event for another product does not suppress valid price');
$tie=$event;$tie['observed_at']=$old['observation']['observed_at'];$tie_audit=$audit;$tie_audit['observed_at']=$tie['observed_at'];
foreach ([[[$old['observation'],$tie],[$old['audit'],$tie_audit]],[[$tie,$old['observation']],[$tie_audit,$old['audit']]]] as [$rows,$audits]) {
 $res=sp_aggregate_variant_prices('butter',$rows,$now+['audits'=>$audits]);
 variant_event_assert($res['valid_sample_count']===0,'equal timestamps fail closed in either input order');
}
$other_source=$event;$other_source['source']='torob';$other_audit=$audit;$other_audit['source']='torob';
$res=sp_aggregate_variant_prices('butter',[$old['observation'],$other_source],$now+['audits'=>[$old['audit'],$other_audit]]);
variant_event_assert($res['valid_sample_count']===1,'prohibited source event does not suppress valid price');
class SpoofTestAdapter implements SP_Price_Source_Adapter_Interface {
 public array $events=[]; public array $audits=[];
 public function get_source_id():string{return 'okala';}
 public function get_source_label():string{return 'test';}
 public function get_source_tier():int{return 2;}
 public function adapt_product(string $ingredient_key,$raw_product,array $context=[]):array{return [];}
 public function adapt_products(string $ingredient_key,array $raw_products,array $context=[]):array{return ['source'=>'okala','observations'=>[],'audits'=>[],'rejected'=>[],'invalidation_events'=>$this->events,'invalidation_audits'=>$this->audits,'counts'=>[]];}
}
$spoof=new SpoofTestAdapter();$reg=new SP_Price_Adapter_Registry();$reg->register($spoof);
$spoof->events=[$event];$spoof->audits=[$audit];$blocked=false;
try {sp_adapt_multi_source_products('butter',['okala'=>[[]]],[],$reg);} catch(UnexpectedValueException $e){$blocked=true;}
variant_event_assert($blocked,'adapter cannot impersonate another source');
$spoof->events=[];$spoof->audits=[$audit];$blocked=false;
try {sp_adapt_multi_source_products('butter',['okala'=>[[]]],[],$reg);} catch(UnexpectedValueException $e){$blocked=true;}
variant_event_assert($blocked,'misaligned event audits fail closed');
