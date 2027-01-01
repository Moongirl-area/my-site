<?php
// Standalone regression test, no WordPress or customer data needed.
define( 'ABSPATH', __DIR__ );
define( 'SP_URI', 'https://example.test/theme' );
function add_action(...$args) {}
class WP_Error {
	public $message;
	function __construct($code,$message,$data) {$this->message=$message;}
}
function is_wp_error($x) {return $x instanceof WP_Error;}
function esc_html($x) {return htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8');}
function esc_attr($x) {return esc_html($x);}
function esc_url($x) {return esc_html($x);}
function home_url($path) {return 'https://example.test'.$path;}
function add_query_arg($k,$v,$u) {return $u.'?'.$k.'='.$v;}
function sp_fa($v) {return strtr((string)$v,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);}
function sp_icon(...$args) {return '';}
require __DIR__.'/../theme/inc/sales-menu.php';
function check($ok,$msg) {if (!$ok) throw new RuntimeException($msg);echo "PASS $msg\n";}
check(count(sp_sm_themes())===24,'24 allowlisted themes');
foreach(sp_sm_themes() as $k=>$t) {
	check(sp_sm_theme_key($k)===$k && preg_match('/^#[0-9A-F]{6}$/',$t['ink']) && preg_match('/^#[0-9A-F]{6}$/',$t['wash']) && preg_match('/^#[0-9A-F]{6}$/',$t['accent']),'palette '.$k.' safe');
}
function menu_lum($hex) {
	$rgb=array_map(function($v){$v=hexdec($v)/255;return $v<=.04045?$v/12.92:pow(($v+.055)/1.055,2.4);},str_split(substr($hex,1),2));
	return .2126*$rgb[0]+.7152*$rgb[1]+.0722*$rgb[2];
}
function menu_contrast($a,$b) {
	$a=menu_lum($a);$b=menu_lum($b);return (max($a,$b)+.05)/(min($a,$b)+.05);
}
$dark=0; $washes=[];
foreach(sp_sm_themes() as $k=>$t) {
	$washes[]=$t['wash'];
	if($t['dark']) {
		$dark++;
		check(menu_contrast($t['wash'],'#FAF7F2')>=4.5 && menu_contrast($t['ink'],'#DBD3CD')>=4.5 && menu_contrast($t['accent'],'#111111')>=4.5,'dark contrast '.$k);
	} else {
		check(menu_contrast($t['wash'],$t['ink'])>=4.5 && menu_contrast($t['ink'],'#FFFFFF')>=4.5,'light contrast '.$k);
	}
}
check($dark===6 && count(array_unique($washes))===24,'six dark themes and 24 distinct backgrounds');
check(sp_sm_theme_key('x";alert(1)')==='classic' && sp_sm_theme_key([])==='classic','invalid theme defaults safely');
check(sp_sm_stock(['available'=>true])===['available'=>true,'stock'=>null],'legacy available preserved');
check(sp_sm_stock(['available'=>false])===['available'=>false,'stock'=>null],'legacy unavailable preserved');
check(sp_sm_stock(['available'=>true,'stock'=>5])===['available'=>true,'stock'=>5],'five units available');
check(sp_sm_stock(['available'=>true,'stock'=>0])===['available'=>false,'stock'=>0],'zero forces unavailable');
check(sp_sm_stock(['available'=>false,'stock'=>4])===['available'=>false,'stock'=>0],'unavailable with quantity normalized');
foreach([-1,100000,2.5,'3',[],false] as $invalid) check(is_wp_error(sp_sm_stock(['available'=>true,'stock'=>$invalid])),'invalid stock rejected');
$p=['name'=>'کیک شکلاتی','description'=>'کیک تازه','category'=>'کیک','image'=>'','price'=>400000,'unit'=>'عدد','available'=>true,'stock'=>5,'hidden'=>false,'recipe'=>'private-recipe'];
$draft=['name'=>'شیرینی خانه','bio'=>'سفارش خانگی','city'=>'تهران','terms'=>'','cover'=>'','logo'=>'','slug'=>'shop-test','theme'=>'berry','phone'=>'','channel'=>'tel','instagram'=>'shop','showPhone'=>false,'showInstagram'=>true,'products'=>[$p,array_merge($p,['name'=>'کوکی','available'=>false,'stock'=>0]),array_merge($p,['name'=>'private hidden','hidden'=>true])]];
$public=sp_sm_snapshot($draft);
check($public['theme']==='berry' && count($public['products'])===2 && $public['products'][0]['stock']===5 && !isset($public['products'][0]['recipe']),'snapshot includes only public theme and visible stock');
$public['logo']='1234567890abcdef1234567890abcdef';
ob_start();sp_sm_render($public);$html=ob_get_clean();
check(strpos($html,'--sm-ink:#9E2F45')!==false && strpos($html,'۵ عدد موجود')!==false && strpos($html,'ناموجود')!==false,'live rendered selected style and quantities');
check(strpos($html,'data-stock-filter')!==false && strpos($html,'data-in-stock="0"')!==false && strpos($html,'data-in-stock="1"')!==false,'customer filter gets both statuses');
check(strpos($html,'private-recipe')===false && strpos($html,'private hidden')===false,'no hidden or private recipe data');
$public['theme']='noir';
ob_start();sp_sm_render($public);$darkHtml=ob_get_clean();
check(strpos($darkHtml,'sm-store sm-dark')!==false && strpos($darkHtml,'--sm-wash:#111111')!==false,'dark storefront renders actual dark mode');
unset($public['theme'],$public['products'][0]['stock']);
ob_start();sp_sm_render($public,true);$legacy=ob_get_clean();
check(strpos($legacy,'--sm-ink:#70412D')!==false && strpos($legacy,'>موجود<')!==false,'legacy menu defaults without republishing');
// Published legacy WhatsApp menus remain WhatsApp-only, not a phone link.
$legacyDraft=array_merge($draft,['showInstagram'=>false,'showPhone'=>true,'phone'=>'09121234567','channel'=>'whatsapp']);
$legacyPublic=sp_sm_snapshot($legacyDraft);
check($legacyPublic['phone']==='' && $legacyPublic['whatsapp']==='09121234567' && $legacyPublic['instagram']==='','legacy WhatsApp consent preserved');
$legacySnapshot=$legacyPublic;
unset($legacySnapshot['whatsapp'],$legacySnapshot['telegram'],$legacySnapshot['bale'],$legacySnapshot['other'],$legacySnapshot['others']);
$legacySnapshot['phone']='09121234567';$legacySnapshot['channel']='whatsapp';
check(sp_sm_normalize_snapshot($legacySnapshot)===sp_sm_normalize_snapshot($legacyPublic),'legacy published state compares identically');
$legacySnapshot['logo']='1234567890abcdef1234567890abcdef';
ob_start();sp_sm_render($legacySnapshot);$legacyWa=ob_get_clean();
check(strpos($legacyWa,'https://wa.me/989121234567')!==false && strpos($legacyWa,'href="tel:')===false,'legacy live menu keeps WhatsApp only');
$multi=array_merge($draft,['showPhone'=>true,'phone'=>'09121234567','showTelegram'=>true,'telegram'=>'shop_tg','showBale'=>true,'bale'=>'shop_bale','showWhatsapp'=>true,'whatsapp'=>'09129876543','showOther'=>true,'other'=>'<unsafe>& متن']);
$multiPublic=sp_sm_snapshot($multi);
$multiPublic['logo']='1234567890abcdef1234567890abcdef';
ob_start();sp_sm_render($multiPublic);$contactsHtml=ob_get_clean();
$links=['https://www.instagram.com/shop/','tel:09121234567','https://t.me/shop_tg','https://ble.ir/shop_bale','https://wa.me/989129876543'];
$position=-1;
foreach($links as $href){$next=strpos($contactsHtml,'href="'.$href.'"');check($next!==false && $next>$position,'ordered contact link '.$href);$position=$next;}
$visible=['@shop','09121234567','@shop_tg','@shop_bale','09129876543'];
foreach($links as $i=>$href){$pattern='~<a[^>]*href="'.preg_quote($href,'~').'"[^>]*>.*?<bdi class="sm-contact-value" dir="ltr">'.preg_quote($visible[$i],'~').'</bdi>.*?</a>~s';check(preg_match($pattern,$contactsHtml)===1,'contact value within clickable card '.$href);}
check(strpos($contactsHtml,'&lt;unsafe&gt;&amp;')!==false && strpos($contactsHtml,'<unsafe>')===false,'other method is escaped as plain text');
$multi['showPhone']=false;$multi['showWhatsapp']=false;$multi['showTelegram']=false;$multi['showBale']=false;$multi['showOther']=false;
$privatePublic=sp_sm_snapshot($multi);
check($privatePublic['phone']==='' && $privatePublic['whatsapp']==='' && $privatePublic['telegram']==='' && $privatePublic['bale']==='' && $privatePublic['other']==='','unchecked methods never included in public snapshot');
$legacyOther=$multiPublic;
unset($legacyOther['others']); $legacyOther['other']='سفارش با ایمیل';
$canonicalOther=$legacyOther; $canonicalOther['others']=['سفارش با ایمیل'];
check(sp_sm_normalize_snapshot($legacyOther)===sp_sm_normalize_snapshot($canonicalOther),'single other contact remains compatible');
$multi['showOther']=true;$multi['other']='stale ignored';$multi['others']=['روش نخست <script>','روش دوم & ایمیل'];
$listPublic=sp_sm_snapshot($multi);
$listPublic['logo']='1234567890abcdef1234567890abcdef';
check($listPublic['others']===$multi['others'] && $listPublic['other']===$multi['others'][0],'multiple other contacts retained independently');
ob_start();sp_sm_render($listPublic);$listHtml=ob_get_clean();
check(strpos($listHtml,'روش نخست &lt;script&gt;')!==false && strpos($listHtml,'روش دوم &amp; ایمیل')!==false && strpos($listHtml,'stale ignored')===false,'all other contacts rendered safely');
$multi['showOther']=false; $listHidden=sp_sm_snapshot($multi);
check($listHidden['others']===[] && $listHidden['other']==='','unchecked list not public');
$listPublic['products'][0]['unit']='بسته ۶ عددی';
$listPublic['products'][1]['unit']='قیمت توافقی';
$listPublic['products'][1]['price']=0;
ob_start();sp_sm_render($listPublic);$unitHtml=ob_get_clean();
check(strpos($unitHtml,'/ هر بسته ۶ عددی')!==false && strpos($unitHtml,'<b>قیمت توافقی</b>')!==false,'custom unit shown and old unpriced snapshot preserved');
echo "All sales-menu theme, stock and contact checks passed.\n";
