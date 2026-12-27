<?php
declare(strict_types=1);
define('ABSPATH',__DIR__);
require __DIR__.'/../theme/inc/price-invalidation-transaction-draft.php';
class DisabledDriver implements SP_Invalidation_Draft_Transaction_Driver {
 public function is_pinned_and_exclusive():bool{throw new RuntimeException('must not inspect');}
 public function begin():bool{throw new RuntimeException('must not begin');}
 public function same_transaction():bool{return false;}
 public function lock_run(int $run_id):array{return [];}
 public function lock_event(array $row):array{return [];}
 public function insert_event(array $row):string{return 'failed';}
 public function commit():bool{return false;}
 public function rollback():bool{return false;}
}
$r=(new SP_Invalidation_Draft_Transaction(new DisabledDriver()))->execute(1,[],[],[]);
if($r['status']!=='blocked' || $r['code']!=='test_mode_required'){fwrite(STDERR,"FAIL disabled gate\n");exit(1);}
echo "PASS disabled test-only gate\n";
