<?php
declare(strict_types=1);
require __DIR__.'/price-history-migration-preflight-test.php';
$method=new ReflectionMethod($p,'inspect_history_migration_columns');
function column_probe($method,$p,$type,$nullable,$ddl,$keytype='char(64)',$extra='stored generated') {
    $report=['columns'=>['identity_hash'=>['type'=>$type,'nullable'=>$nullable], 'active_identity_key'=>['type'=>$keytype,'nullable'=>true,'extra'=>$extra]],'migration_columns'=>[]];
    $blockers=[]; $args=[&$report,$ddl,'test_sp_price_history',&$blockers]; $method->invokeArgs($p,$args);
    return [$report['migration_columns'],$blockers];
}
$ddl='CREATE TABLE t (`active_identity_key` char(64) GENERATED ALWAYS AS (if(`is_current` = 0,NULL,`identity_hash`)) STORED)';
[$cols,$blocks]=column_probe($method,$p,'varchar(64)',false,$ddl);
pre_assert($cols['identity_hash']['valid'] && $cols['active_identity_key']['expression_verified'] && $blocks===[], 'varchar generated schema recognized');
[$cols,$blocks]=column_probe($method,$p,'char(64)',false,$ddl);
pre_assert($cols['identity_hash']['valid'] && !$blocks, 'legacy char recognized without certifying readiness');
[$cols,$blocks]=column_probe($method,$p,'varchar(64)',true,$ddl);
pre_assert(!$cols['identity_hash']['valid'], 'nullable hash not valid');
[$cols,$blocks]=column_probe($method,$p,'varchar(32)',false,$ddl);
pre_assert(!$cols['identity_hash']['valid'] && count($blocks)>0, 'incorrect length blocked');
[$cols,$blocks]=column_probe($method,$p,'varchar(64)',false,str_replace('= 0','= 1',$ddl));
pre_assert(!$cols['active_identity_key']['expression_verified'] && count($blocks)>0, 'wrong expression blocked');
[$cols,$blocks]=column_probe($method,$p,'varchar(64)',false,$ddl,'char(64)','virtual generated');
pre_assert(!$cols['active_identity_key']['valid'] && count($blocks)>0, 'virtual column blocked');
$state=$init->invoke($p); $state['already_migrated']=true;
$summary=$final->invoke($p,'complete',null,'ok',$state);
pre_assert($summary['target_structure_detected'] && !$summary['migration_ready'] && !$summary['already_migrated'], 'schema shape does not authorize migration');
echo "Migration-column tests passed 7 additional checks.\n";
require __DIR__.'/../theme/inc/price-history-fresh-install.php';
$actual_ddl = sp_price_history_fresh_install_sql('test_');
[$cols,$blocks]=column_probe($method,$p,'varchar(64)',false,$actual_ddl);
pre_assert($cols['identity_hash']['valid'] && $cols['active_identity_key']['expression_verified'] && $blocks===[], 'generated installer DDL recognized');
echo "Installer DDL recognized.\n";
