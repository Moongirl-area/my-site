<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
$inc = is_file(__DIR__ . '/../theme/inc/price-schema.php') ? __DIR__ . '/../theme/inc' : __DIR__;
require ($inc === __DIR__ ? __DIR__ . '/../site/theme/inc/price-schema.php' : $inc . '/price-schema.php');
require $inc . '/price-history-fresh-install.php';
require $inc . '/price-history-install-plan.php';
class PlanDb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public string $behavior = 'missing';
    public int $writes = 0;
    function prepare($sql,...$args){ return $sql; }
    function esc_like($s){ return $s; }
    function get_var($sql,...$args){ if ($this->behavior === 'error') { $this->last_error = 'read failed'; return null; } return $this->behavior === 'exists' ? 'wp_sp_price_history' : null; }
    function get_row($sql,...$args){ return array(); }
    function get_results($sql,...$args){ return array(); }
    function query($sql){ $this->writes++; throw new Exception('unexpected mutation'); }
    function get_charset_collate(){ return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
}
function verify($condition, $message){if (!$condition) {fwrite(STDERR,"FAIL $message\n"); exit(1);} echo "PASS $message\n";}
$db=new PlanDb();
$p=sp_history_fresh_install_plan($db);
verify($p['status']==='review_only','missing history yields review-only plan');
verify(array_keys($p['dbdelta_sql'])===['runs','observations','proposals'],'legacy history excluded from dbDelta plan');
verify(str_contains($p['history_sql'],'uniq_active_identity_key'),'fresh history DDL included');
verify(in_array('check_enforcement_unverified',$p['warnings'],true),'unverified enforcement disclosed');
$db->behavior='exists'; $p=sp_history_fresh_install_plan($db);
verify($p['status']==='blocked' && $p['reason']==='history_exists_requires_separate_review','existing table blocked');
$db->behavior='error'; $p=sp_history_fresh_install_plan($db);
verify($p['status']==='blocked','query error blocked');
verify($db->writes===0,'no write queries');
$inspector = new SP_Price_History_Fresh_Installer($db);
$method = new ReflectionMethod($inspector, 'evaluate_table_catalog_metadata');
$assessment = $method->invoke($inspector, [], [], [], []);
verify($assessment['verified'] === false && $assessment['inspection']['check_enforcement_verified'] === false, 'catalog alone cannot certify CHECK enforcement');
$db->behavior='missing';
$result=(new SP_Price_History_Fresh_Installer($db))->install();
verify($result['status']==='blocked' && $result['code']==='check_enforcement_unverified' && !$result['created_table'], 'install blocked before any DDL');
verify($db->writes===0,'blocked installer performs no writes');
