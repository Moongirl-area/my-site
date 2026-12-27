<?php
/** Standalone SQL tests with a wpdb-style adapter over in-memory PDO SQLite. */
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../theme/inc/price-run-repository.php';

final class SP_Run_Test_DB {
	public string $prefix = 'test_4_';
	public string $last_error = '';
	public int $insert_id = 0;
	public PDO $pdo;
	public bool $bad_prepare = false;
	public bool $fail_read = false;
	public bool $fail_write = false;
	public $before_write = null;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->exec( 'CREATE TABLE test_4_sp_price_runs (
			id INTEGER PRIMARY KEY, run_uuid TEXT UNIQUE, trigger_type TEXT, status TEXT,
			geographic_scope TEXT, sources_attempted TEXT, summary_json TEXT,
			started_at_utc TEXT, finished_at_utc TEXT)' );
	}

	public function prepare( $sql, ...$args ) {
		if ( $this->bad_prepare ) {
			return null;
		}
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$args ) {
			$v = array_shift( $args );
			return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( $v );
		}, $sql );
	}

	public function get_row( $sql, $format ) {
		if ( $this->fail_read ) {
			$this->last_error = 'private database details';
			return null;
		}
		return $this->pdo->query( $sql )->fetch( PDO::FETCH_ASSOC ) ?: null;
	}

	public function query( $sql ) {
		if ( $this->fail_write ) {
			$this->last_error = 'private database details';
			return false;
		}
		if ( $this->before_write ) {
			$callback = $this->before_write;
			$this->before_write = null;
			$callback();
		}
		try {
			$n = $this->pdo->exec( $sql );
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return $n;
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}
}

$count = 0;
function sp_run_check( $actual, $expected, $name ) {
	global $count;
	if ( $actual !== $expected ) {
		throw new RuntimeException( $name . ' got ' . var_export( $actual, true ) );
	}
	++$count;
}
$db   = new SP_Run_Test_DB();
$repo = new SP_Price_Run_Repository( $db );
$args = array(
	'run_uuid'         => 'cda6e53c-a374-42dd-9bf5-976ac0156236',
	'started_at_utc'   => '2026-01-02T10:00:00Z',
	'geographic_scope' => 'تهران',
	'sources_attempted'=> array( 'DIGIKALA_FRESH', 'digikala_fresh' ),
	'summary'          => array( 'note' => "قیمت 'تخم مرغ' 100%" ),
);
$r = $repo->create_run( $args );
sp_run_check( $r['status'], 'created', 'creation' );
sp_run_check( $r['run']['geographic_scope'], 'tehran', 'city' );
sp_run_check( $r['run']['sources_attempted'], array( 'digikala_fresh' ), 'normalized sources' );
sp_run_check( $r['run']['summary'], $args['summary'], 'quoted JSON' );
sp_run_check( $repo->create_run( $args )['status'], 'existing', 'retry' );
$retry = $args;
unset( $retry['started_at_utc'] );
sp_run_check( $repo->create_run( $retry )['status'], 'existing', 'later retry' );
foreach ( array( 'trigger_type' => 'cli', 'geographic_scope' => 'karaj', 'sources_attempted' => array( 'snapp_market' ), 'started_at_utc' => '2026-01-02 10:00:01' ) as $k => $v ) {
	sp_run_check( $repo->create_run( array( $k => $v ) + $args )['code'], 'uuid_conflict', $k );
}
foreach ( array( 'torob', 'emalls', 'municipal', 'wholesale', 'other' ) as $source ) {
	sp_run_check( $repo->create_run( array( 'sources' => array( $source ) ) )['code'], 'prohibited_price_source', $source );
}
foreach ( array( '2026-02-30 00:00:00', '2026-01-02T10:00:00+03:30', 'tomorrow', new DateTimeImmutable( '9999-01-01T00:00:00Z' ) ) as $bad ) {
	sp_run_check( $repo->create_run( array( 'started_at_utc' => $bad ) )['code'], 'invalid_started_at_utc', 'bad start' );
}
sp_run_check( $repo->create_run( array( 'run_uuid' => '' ) )['code'], 'invalid_run_uuid', 'blank UUID' );
sp_run_check( $repo->create_run( array( 'summary' => array( NAN ) ) )['code'], 'invalid_json_metadata', 'NaN' );
sp_run_check( $repo->create_run( array( 'summary' => array( str_repeat( 'x', 65536 ) ) ) )['code'], 'metadata_too_large', 'size' );
sp_run_check( $repo->get_run( 2 )['code'], 'run_not_found', 'no extra rows' );
sp_run_check( $repo->finish_run( 1, null, '2026-01-02 09:59:59' )['code'], 'finish_before_start', 'backwards' );
sp_run_check( $repo->finish_run( 1, array( 'count' => 3 ), '2026-01-02 11:00:00' )['status'], 'completed', 'finish' );
sp_run_check( $repo->create_run( $retry )['run']['summary'], array( 'count' => 3 ), 'preserve terminal summary' );
sp_run_check( $repo->fail_run( 1 )['code'], 'invalid_status_transition', 'cannot reopen' );
$second = $repo->create_run();
sp_run_check( $repo->get_run_by_uuid( $second['run']['run_uuid'] )['run']['id'], 2, 'generated UUID' );
$db->before_write = function () use ( $repo ) {
	sp_run_check( $repo->fail_run( 2 )['status'], 'failed', 'racing failure' );
};
sp_run_check( $repo->finish_run( 2 )['code'], 'invalid_status_transition', 'concurrent update' );
sp_run_check( $repo->get_run( 2 )['run']['status'], 'failed', 'winner preserved' );
$args['run_uuid'] = '8e9879e6-730a-4f86-a378-3de1dff627ae';
$db->before_write = function () use ( $repo, $args ) {
	sp_run_check( $repo->create_run( $args )['status'], 'created', 'racing insert' );
};
sp_run_check( $repo->create_run( $args )['status'], 'existing', 'duplicate race' );
$db->bad_prepare = true;
sp_run_check( $repo->get_run( 1 )['code'], 'database_error', 'prepare' );
$db->bad_prepare = false;
$db->fail_write = true;
sp_run_check( $repo->finish_run( 3 )['code'], 'database_error', 'write' );
$db->fail_write = false;
$db->fail_read = true;
sp_run_check( $repo->get_run( 1 )['code'], 'database_error', 'read' );
$db->fail_read = false;
$db->pdo->exec( "UPDATE test_4_sp_price_runs SET summary_json='{' WHERE id=3" );
sp_run_check( $repo->get_run( 3 )['code'], 'invalid_stored_metadata', 'corrupt summary' );
sp_run_check( ( new SP_Price_Run_Repository( $db, 'bad prefix' ) )->get_run( 1 )['code'], 'invalid_table_schema', 'prefix' );
echo "Run repository passed $count checks (SQLite).\n";
