<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
$inc = is_file(__DIR__.'/../theme/inc/price-schema.php') ? __DIR__.'/../theme/inc' : __DIR__;
require ($inc === __DIR__ ? __DIR__.'/../site/theme/inc/price-schema.php' : $inc.'/price-schema.php');
require $inc.'/price-history-fresh-install.php';
require $inc.'/price-history-identity-validator.php';
function check($v,$name){if(!$v){fwrite(STDERR,"FAIL $name\n");exit(1);} echo "PASS $name\n";}
$row=['price_scope'=>'reference','ingredient_key'=>'egg','compatibility_key'=>'egg_chicken_standard|' . str_repeat('long_key_', 70),'brand_id'=>'','geographic_scope'=>'tehran'];
$row['identity_hash']=sp_price_history_identity_hash($row['price_scope'],$row['ingredient_key'],$row['compatibility_key'],$row['brand_id'],$row['geographic_scope']);
check(sp_history_validate_identity($row)['valid'], 'valid full long identity');
$bad=$row; $bad['compatibility_key'].='x'; check(sp_history_validate_identity($bad)['reason']==='identity_hash_mismatch','reject altered long key');
$bad=$row; $bad['geographic_scope']='shiraz'; check(sp_history_validate_identity($bad)['reason']==='identity_hash_mismatch','reject altered city');
$bad=$row; $bad['identity_hash']=str_repeat('G',64); check(sp_history_validate_identity($bad)['reason']==='invalid_hash_format','reject non-hex');
$bad=$row; $bad['identity_hash']=strtoupper($row['identity_hash']); check(sp_history_validate_identity($bad)['reason']==='invalid_hash_format','reject uppercase');
$bad=$row; $bad['identity_hash']=''; check(sp_history_validate_identity($bad)['reason']==='invalid_hash_format','reject empty hash');
$bad=$row; $bad['identity_hash']=str_repeat('0',64); check(sp_history_validate_identity($bad)['reason']==='identity_hash_mismatch','reject valid format but incorrect hash');
$bad=$row; unset($bad['brand_id']); check(sp_history_validate_identity($bad)['reason']==='missing_or_invalid_field','reject missing field');
$bad=$row; $bad['price_scope']='brand'; check(sp_history_validate_identity($bad)['reason']==='invalid_identity','reject invalid brand scope');
$bad=$row; $bad['geographic_scope']='esfahan'; $bad['identity_hash']=sp_price_history_identity_hash($bad['price_scope'],$bad['ingredient_key'],$bad['compatibility_key'],$bad['brand_id'],$bad['geographic_scope']);
check(sp_history_validate_identity($bad)['reason']==='noncanonical_identity','reject alias with differing preflight digest');
$bad=$row; $bad['geographic_scope']='اصفهان'; $bad['identity_hash']=sp_price_history_identity_hash($bad['price_scope'],$bad['ingredient_key'],$bad['compatibility_key'],$bad['brand_id'],$bad['geographic_scope']);
check(sp_history_validate_identity($bad)['reason']==='noncanonical_identity','reject noncanonical Persian city before storage');
$brand=$row; $brand['price_scope']='brand'; $brand['brand_id']='KALEH'; $brand['identity_hash']=sp_price_history_identity_hash($brand['price_scope'],$brand['ingredient_key'],$brand['compatibility_key'],$brand['brand_id'],$brand['geographic_scope']);
check(sp_history_validate_identity($brand)['reason']==='noncanonical_identity','reject noncanonical brand');
$brand['brand_id']='kaleh'; $brand['geographic_scope']='isfahan'; $brand['identity_hash']=sp_price_history_identity_hash($brand['price_scope'],$brand['ingredient_key'],$brand['compatibility_key'],$brand['brand_id'],$brand['geographic_scope']);
check(sp_history_validate_identity($brand)['valid'],'accept canonical brand and city');
require $inc.'/price-history-migration-preflight.php';
class IdentityTestDB { public string $prefix='test_'; public function prepare($sql,...$args){return $sql;} public function get_var($sql){return null;} public function get_row($sql,$mode=null){return null;} public function get_results($sql,$mode=null){return [];} }
$preflight=new SP_Price_History_Migration_Preflight(new IdentityTestDB());
$method=new ReflectionMethod($preflight,'compute_identity_hash');
foreach ([$row,$brand] as $entry) {
  $preflight_hash=$method->invoke($preflight,$entry['price_scope'],$entry['ingredient_key'],$entry['compatibility_key'],$entry['brand_id'],$entry['geographic_scope']);
  check(hash_equals($entry['identity_hash'],$preflight_hash),'canonical identity matches preflight hash');
}
