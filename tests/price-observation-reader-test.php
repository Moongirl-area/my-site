<?php
if ( PHP_SAPI !== 'cli' ) exit;
define('ABSPATH',__DIR__.'/');
require __DIR__.'/../theme/inc/price-observation-validator.php';
require __DIR__.'/../theme/inc/price-observation-reader.php';
class ReaderTestDB {
 public $prefix='test_'; public $last_error='';
 function prepare($sql,...$args){return $sql;}
 function get_row($sql,$mode){return null;}
 function get_results($sql,$mode){return array();}
}
$v=new SP_Price_Observation_Validator();
$r=new SP_Price_Observation_Reader(new ReaderTestDB());
$m=new ReflectionMethod($r,'hydrate_observation_row');
$ctx=['ingredients'=>['egg'=>['unit'=>'عدد']],'now'=>'2026-12-17T13:00:00Z'];
$o=['product_id'=>'123','ingredient_key'=>'egg','source'=>'digikala_fresh','title'=>'تخم مرغ','package_price'=>500000,'package_quantity'=>12,'unit'=>'عدد','unit_price'=>500000/12,'available'=>true,'regular_price_verified'=>true,'observed_at'=>'2026-12-17T12:00:00Z'];
$make=function($o,$audit=null)use($v,$ctx){$x=$v->validate(1,$o,$audit,$ctx);if(!$x['ok'])throw new Exception($x['code']);return ['id'=>1]+$x['row'];};
$read=fn($row)=>$m->invoke($r,$row,1,'egg',0,$ctx['ingredients']);
$assert=function($ok,$label){if(!$ok)throw new Exception($label);};
$row=$make($o,[]);$x=$read($row);
$assert($x['ok']&&$x['observation']['unit_price']==='41666.666667','valid price');
$assert($x['observation']['available']===true,'strict boolean');
$assert($x['observation']['observed_at']==='2026-12-17T12:00:00Z','UTC timestamp');
$assert($x['audit']['location']['verified']===false,'unknown location');
$gone=$read($make(['available'=>false]+$o));$assert($gone['ok']&&$gone['observation']['available']===false&&$gone['observation']['unit_price']===null,'unavailable');
$bad=$row;$bad['compatibility_hash']=str_repeat('a',64);$assert(!$read($bad)['ok'],'bad hash rejected');
$bad=$row;$bad['unit_price']='1.000000';$assert(!$read($bad)['ok'],'bad price rejected');
$bad=$row;$bad['audit_json']='{';$assert(!$read($bad)['ok'],'corrupt audit rejected');
echo "Reader round-trip checks passed (8 assertions).\n";
