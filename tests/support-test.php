<?php
// Synthetic fixtures only: no emails, members, or production database.
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
$hooks=[]; $posts=[]; $meta=[]; $mail=[]; $trans=[]; $uid=0; $admin=false; $mailOk=true; $insertOk=true; $seq=0;
function add_action($hook,$cb,...$args){global $hooks;$hooks[$hook][]=$cb;}
function add_filter($hook,$cb,...$args){add_action($hook,$cb);}
function check($v,$m){if(!$v)throw new RuntimeException($m);echo "PASS $m\n";}
function wp_unslash($s){return $s;}
function wp_slash($s){return $s;}
function sanitize_text_field($s){return trim(strip_tags($s));}
function sanitize_textarea_field($s){return trim(strip_tags($s));}
function sanitize_key($s){return preg_replace('/[^a-z0-9_-]/','',strtolower($s));}
function sanitize_email($s){return $s;}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
function sp_norm_mobile($s){$s=preg_replace('/[^0-9]/','',$s);return preg_match('/^09\d{9}$/',$s)?$s:'';}
function wp_verify_nonce($s,$action){return $s===$action;}
function get_current_user_id(){global $uid;return $uid;}
function wp_get_current_user(){return (object)['display_name'=>'Fixture Member'];}
function get_userdata($id){return $id===7||$id===8?(object)['ID'=>$id]:false;}
function current_user_can($cap){global $admin;return $admin&&$cap==='manage_options';}
function wp_hash($s){return hash('sha256',$s);}
function get_transient($key){global $trans;return $trans[$key]??false;}
function set_transient($key,$value,$ttl){global $trans;$trans[$key]=$value;}
function wp_insert_post($args,$error){global $posts,$insertOk;if(!$insertOk)return 0;$id=count($posts)+1;$posts[$id]=(object)($args+['ID'=>$id]);return $id;}
function wp_delete_post($id,$force){global $posts,$meta;unset($posts[$id],$meta[$id]);}
function is_wp_error($s){return false;}
function get_post_meta($id,$key,$single=true){global $meta;$v=$meta[$id][$key]??[];return $single?($v[0]??''):$v;}
function update_post_meta($id,$key,$value){global $meta;$meta[$id][$key]=[$value];return true;}
function add_post_meta($id,$key,$value){global $meta,$seq;$meta[$id][$key][]=$value;return ++$seq;}
function delete_metadata_by_mid($type,$record){global $meta,$editId;array_pop($meta[$editId]['_sp_support_reply']);}
function get_option($k){return 'admin@example.test';}
function wp_mail($address,$subject,$body){global $mail,$mailOk;$mail[]=[$address,$subject,$body];return $mailOk;}
function admin_url($path){return 'https://example.test/wp-admin/'.$path;}
function sp_url($s){return 'https://example.test/'.$s.'/';}
function sp_dash_url(){return sp_url('dashboard');}
function add_query_arg($key,$value,$url){return $url.'?'.$key.'='.$value;}
function wp_safe_redirect($url,$code){throw new RuntimeException($url);}
function wp_is_post_revision($id){return false;}
function wp_is_post_autosave($id){return false;}
function sp_um_notifications_table(){return 'fixture_notifications';}
function current_time($type){return '2026-12-31 15:00:00';}
function absint($x){return abs((int)$x);}
function esc_html($x){return htmlspecialchars((string)$x,ENT_QUOTES);}
function esc_attr($x){return esc_html($x);}
function esc_url($x){return esc_html($x);}
function get_the_date($format,$p){return '2026-12-31';}
function sp_fa($x){return (string)$x;}
function sp_icon($x,$size){return '<svg></svg>';}
class WP_Query { public $posts,$max_num_pages=1; function __construct($args){global $posts;$this->posts=array_values(array_filter($posts,function($p)use($args){return sp_support_owner($p->ID)===(int)$args['meta_value'];}));}}
$wpdb=new class {public $rows=[];function insert($table,$row,$formats){$this->rows[]=$row;return 1;}};
require __DIR__.'/../theme/inc/contact.php';
function submit($data){$_POST=$data;try{sp_handle_contact_form();}catch(RuntimeException $e){return $e->getMessage();}throw new RuntimeException('No redirect');}
$base=['sp_nonce'=>'sp_contact','name'=>'Guest','email'=>'guest@example.test','mobile'=>'09121234567','topic'=>'question','message'=>'Guest question'];
check(str_contains(submit($base),'sp=sent'),'guest message saved');
check(sp_support_owner(1)===0&&sp_support_email(1)==='guest@example.test'&&sp_support_phone(1)==='09121234567','guest stays unbound to member account');
$uid=7;
check(str_contains(submit(array_replace($base,['email'=>'other@example.test','name'=>'Spoof Name','message'=>'Member one private message'])),'sp=sent'),'member submission accepted');
check(sp_support_owner(2)===7&&$posts[2]->post_title==='Fixture Member'&&get_post_meta(2,'_sp_mobile',true)===''&&sp_support_email(2)==='','owner established by session only');
$uid=8;submit(array_replace($base,['message'=>'Member two secret']));
$uid=0; $invalid=array_replace($base,['email'=>'random text']);
check(str_contains(submit($invalid),'sp=invalid')&&count($posts)===3,'invalid guest email rejected even with valid phone');
check(str_contains(submit(array_replace($base,['email'=>''])),'sp=invalid')&&count($posts)===3,'missing email rejected with phone supplied');
check(str_contains(submit(array_replace($base,['mobile'=>'not-a-number'])),'sp=mobile_invalid')&&count($posts)===3,'invalid optional mobile rejected');
$insertOk=false;check(str_contains(submit($base),'sp=error'),'no false success on failed insertion');$insertOk=true;
check(str_contains(submit(array_replace($base,['sp_nonce'=>'wrong'])),'sp=expired'),'invalid nonce rejected');
function reply_to($id,$body,$nonce=null){global $hooks,$posts,$editId;$editId=$id;$_POST=['sp_support_status'=>'pending','sp_support_send'=>'1','sp_support_reply'=>$body,'sp_support_reply_nonce'=>$nonce??'sp_support_reply_'.$id];$hooks['save_post_sp_msg'][0]($id,$posts[$id]);}
$admin=false;reply_to(2,'unauthorized');check(!sp_support_replies(2),'non-admin cannot reply');
$admin=true;$uid=99;reply_to(2,'wrong nonce','bad');check(!sp_support_replies(2),'reply requires nonce');
reply_to(2,'Private member answer');check(sp_support_status(2)==='answered'&&count(sp_support_replies(2))===1,'private answer saved');
check(count($wpdb->rows)===1&&$wpdb->rows[0]['recipient_id']===7&&$wpdb->rows[0]['url']==='https://example.test/dashboard/#support','notification targets owner only');
reply_to(2,'Private member answer');check(count(sp_support_replies(2))===1&&count($wpdb->rows)===1,'duplicate submit ignored');
$mailOk=false;reply_to(1,'Guest answer');check(!sp_support_replies(1)&&sp_support_status(1)==='new','failed guest email does not claim success');
$mailOk=true;reply_to(1,'Guest answer');check(sp_support_status(1)==='answered'&&end($mail)[0]==='guest@example.test','guest email goes only to given address');
$uid=7;ob_start();sp_support_render_inbox();$html=ob_get_clean();
check(str_contains($html,'Member one private message')&&str_contains($html,'Private member answer')&&!str_contains($html,'Member two secret')&&!str_contains($html,'Guest question'),'member inbox only own content');
$uid=8;ob_start();sp_support_render_inbox();$html=ob_get_clean();
check(str_contains($html,'Member two secret')&&!str_contains($html,'Private member answer'),'other member cannot see reply');
check(sp_support_status(999)==='new'&&sp_support_owner(999)===0,'legacy records default to new and unbound');
update_post_meta(999,'_sp_mobile','old@example.test');
check(sp_support_email(999)==='old@example.test'&&sp_support_phone(999)==='','legacy email still works');
$uid=0;check(str_contains(submit(array_replace($base,['mobile'=>'','message'=>'No phone'])),'sp=sent'),'valid email alone accepted');
check(sp_support_email(4)==='guest@example.test'&&sp_support_phone(4)==='','optional phone left empty');
function get_header(){}
function get_footer(){}
function is_user_logged_in(){return get_current_user_id()>0;}
function wp_create_nonce($a){return $a;}
function checked($a,$b){if($a===$b)echo ' checked="checked"';}
function have_posts(){return false;}
$uid=0;$_GET=[];ob_start();include __DIR__.'/../theme/page-contact.php';$html=ob_get_clean();
check(str_contains($html,'name="email" type="email" required')&&str_contains($html,'name="mobile" type="tel" maxlength=')&&substr_count($html,'name="topic"')===6&&str_contains($html,'name="sp_nonce"'),'guest form has six topics and contact fields');
$uid=7;ob_start();include __DIR__.'/../theme/page-contact.php';$html=ob_get_clean();
check(!str_contains($html,'name="email"')&&!str_contains($html,'name="mobile"')&&str_contains($html,'Fixture Member')&&str_contains($html,'dashboard/#support'),'member form uses signed-in identity and inbox link');
