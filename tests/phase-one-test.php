<?php
// Pure arithmetic regression checks (no WordPress database or Telegram required).
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function sp_fa($v,$thousands=true){return (string)$v;}
require __DIR__.'/../theme/inc/phase-one.php';
require __DIR__.'/../theme/inc/growth.php';
function expect($actual,$wanted,$label){
    if(is_numeric($actual)&&is_numeric($wanted)&&abs($actual-$wanted)<0.001)return;
    if($actual===$wanted)return;
    fwrite(STDERR,$label.': '.var_export($actual,true).' expected '.var_export($wanted,true).PHP_EOL);exit(1);
}
$units=array('گرم'=>array('d'=>'m','f'=>1),'کیلو'=>array('d'=>'m','f'=>1000),'عدد'=>array('d'=>'n','f'=>1),'میلی‌لیتر'=>array('d'=>'v','f'=>1));
$ings=array('flour'=>array('unit'=>'کیلو','d'=>0.5,'each'=>0),'egg'=>array('unit'=>'عدد','d'=>0,'each'=>50));
$r=array('yq'=>2,'yu'=>'عدد','items'=>array(array('k'=>'flour','q'=>'۵۰۰','u'=>'گرم'),array('k'=>'egg','q'=>100,'u'=>'گرم')),'wage'=>10000,'hours'=>1,'oven'=>2000,'ovenh'=>2,'pack'=>3000,'packPer'=>'unit','extras'=>array(array('a'=>4000,'per'=>'batch')),'margin'=>25,'current'=>25000);
$s=sp_v1_radar_cost($r,array(),array('flour'=>40000,'egg'=>5000),$ings,$units);
expect($s['cost'],27000,'unit cost');expect($s['state'],'loss','negative margin');expect($s['recommended'],36000,'target margin');
$r['current']=40000;
$s=sp_v1_radar_cost($r,array('prices'=>array('flour'=>80000)),array('flour'=>40000,'egg'=>5000),$ings,$units);
expect($s['cost'],37000,'personal price precedence');expect($s['state'],'low','below target');
$s=sp_v1_radar_cost($r,array(),array('flour'=>40000),$ings,$units);expect($s['state'],'incomplete','missing reference price');
$r['current']=0;$s=sp_v1_radar_cost($r,array(),array('flour'=>40000,'egg'=>5000),$ings,$units);expect($s['state'],'unset','missing actual price');
expect(sp_v1_buy($ings['flour'],200,'میلی‌لیتر',$units),0.1,'density conversion');
expect(sp_v1_num('۱۲٬۳۴۵٫۵'),12345.5,'Persian number parsing');
$r['current']=50000;$s=sp_v1_radar_cost($r,array(),array('flour'=>40000,'egg'=>5000),$ings,$units);expect($s['state'],'good','profitable at target');
$b=null;sp_growth_add($b,true,true,false);sp_growth_add($b,false,false,true);expect($b['registered'],2,'unique cohort tally');expect($b['paid'],1,'paid tally');expect($b['activated'],1,'activation tally');
expect(sp_growth_rate(1,3),'33.3٪','rate precision');expect(sp_growth_rate(0,0),'—','undefined denominator');
echo "Phase-one arithmetic checks passed\n";

expect(sp_v1_margin(100000,75000),25,'25% sale margin, not 33.33% markup');
expect(sp_v1_margin(100000,120000),-20,'negative sale margin');
expect(sp_v1_margin(0,75000),null,'no division by zero');
echo "Sales menu margin checks passed\n";
