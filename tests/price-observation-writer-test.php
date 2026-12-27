<?php
/** Standalone transaction fault tests. This adapter simulates a single wpdb session. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../theme/inc/price-observation-writer.php';

final class SP_Test_Writer_DB {
	public $prefix = 'test_4_';
	public $last_error = '';
	public $insert_id = 0;
	public $session = 27;
	public $active = false;
	public $rows = array();
	public $before = array();
	public $commands = array();
	public $fault = '';
	public $run = array( 'id' => 1, 'status' => 'running', 'geographic_scope' => 'unspecified', 'sources_attempted' => '["digikala_fresh"]' );
	private $args;

	public function prepare( $sql, ...$args ) {
		$this->args = $args;
		return $sql;
	}
	public function get_var( $sql ) {
		return $this->session;
	}
	public function get_row( $sql, $format ) {
		if ( ! $this->active || ! str_contains( $sql, 'test_4_sp_price_runs' ) || ! str_ends_with( $sql, 'FOR UPDATE' ) ) {
			throw new RuntimeException( 'No run lock' );
		}
		return $this->run;
	}
	public function get_results( $sql, $format ) {
		return array_values( array_intersect_key( $this->rows, array_flip( $this->args ) ) );
	}
	public function query( $sql ) {
		$this->commands[] = $sql;
		if ( $this->fault === $sql ) {
			return false;
		}
		if ( str_starts_with( $sql, 'SET TRANSACTION' ) ) {
			return ! $this->active;
		}
		if ( 'START TRANSACTION' === $sql ) {
			$this->before = $this->rows;
			$this->active = true;
			return true;
		}
		if ( 'ROLLBACK' === $sql ) {
			$this->active = false;
			$this->rows = $this->before;
			return true;
		}
		if ( 'COMMIT' === $sql ) {
			$this->active = false;
			if ( 'lost_ack' === $this->fault ) {
				++$this->session;
			}
			return true;
		}
		if ( ! $this->active || ! str_starts_with( $sql, 'INSERT INTO test_4_sp_price_observations' ) ) {
			throw new RuntimeException( 'Unexpected DML' );
		}
		if ( 'disconnect' === $this->fault ) {
			++$this->session;
		}
		if ( end( $this->args ) !== $this->session || ! str_contains( $sql, 'WHERE CONNECTION_ID() = %d' ) ) {
			return 0;
		}
		if ( 'ROLLBACK' === $this->fault || ( 'write' === $this->fault && $this->rows ) ) {
			$this->last_error = 'sensitive SQL';
			return false;
		}
		if ( 'exception' === $this->fault && $this->rows ) {
			throw new RuntimeException( 'sensitive SQL' );
		}
		$hash = $this->args[1];
		$this->rows[ $hash ] = array( 'id' => ++$this->insert_id, 'observation_hash' => $hash );
		return 1;
	}
}

$n = 0;
$test = static function ( $ok, $case ) use ( &$n ) {
	if ( ! $ok ) {
		throw new RuntimeException( $case );
	}
	++$n;
};
$context = array( 'now' => '2026-12-17T12:00:00Z', 'ingredients' => array( 'egg' => array( 'unit' => 'عدد' ) ) );
$options = array( 'context' => $context );
$egg = array(
	'ingredient_key' => 'egg', 'product_id' => '123', 'source' => 'digikala_fresh',
	'observed_at' => $context['now'], 'unit' => 'عدد', 'title' => 'تخم مرغ بسته ۱۲ عددی',
	'package_price' => 500000, 'package_quantity' => 12, 'regular_price_verified' => true, 'available' => true,
);
$changed = array( 'package_price' => 510000 ) + $egg;
$items = array( 'one' => $egg, 8 => $egg, 2 => $changed, 'stock' => array( 'available' => false ) + $egg, 'bad' => array() );
$db = new SP_Test_Writer_DB();
$writer = new SP_Price_Observation_Writer( $db );
$r = $writer->insert_observations_batch( 1, $items, $options );
$test( 'partial' === $r['status'] && $r['ok'], 'partial' );
$test( array_keys( $items ) === array_keys( $r['results'] ), 'order' );
$test( array( 'one', 2, 'stock' ) === $r['indexes']['inserted'], 'price and availability conflicts' );
$test( array( 8 ) === $r['indexes']['duplicate'] && 1 === $r['results'][8]['observation_id'], 'duplicate identity' );
$test( array( 'bad' ) === $r['indexes']['rejected'], 'validation rejected' );
$test( 'unavailable' === $r['results']['stock']['observation_status'], 'stock only' );
$test( 'duplicate' === $writer->insert_observation( 1, $egg, null, $context )['status'], 'database retry' );
$test( 3 === count( $db->rows ), 'stable row count' );
$test( 'batch_size_exceeded' === $writer->insert_observations_batch( 1, array_fill( 0, 101, $egg ) )['code'], 'default size' );
$test( 'invalid_batch_size' === $writer->insert_observations_batch( 1, $items, array( 'batch_size' => 251 ) )['code'], 'hard limit' );
$test( 'empty_batch' === $writer->insert_observations_batch( 1, array() )['code'], 'empty' );
$test( 'unmatched_audit' === $writer->insert_observations_batch( 1, $items, array( 'audits' => array( 11 => array() ) ) )['code'], 'unmatched audit' );
$db->run['status'] = 'completed';
$test( 'run_not_running' === $writer->insert_observation( 1, $egg, null, $context )['code'], 'terminal run' );
$db->run['status'] = 'running';
$db->run['sources_attempted'] = '["snapp_market"]';
$test( 'source_not_in_run' === $writer->insert_observation( 1, $egg, null, $context )['code'], 'source' );
$db->run['sources_attempted'] = '{}';
$test( 'invalid_run_metadata' === $writer->insert_observation( 1, $egg, null, $context )['code'], 'corrupt list' );
$db->run['sources_attempted'] = null;
$db->run['geographic_scope'] = 'tehran';
$test( 'unverified_geographic_scope' === $writer->insert_observation( 1, $egg, null, $context )['code'], 'no inferred city' );
$loc = array( 'location' => array( 'verified' => true, 'city' => 'karaj' ) );
$test( 'geographic_scope_conflict' === $writer->insert_observation( 1, $egg, $loc, $context )['code'], 'wrong city' );
$loc['location']['city'] = 'tehran';
$test( 'inserted' === $writer->insert_observation( 1, $egg, $loc, $context )['status'], 'verified city' );

foreach ( array(
	'START TRANSACTION' => 'transaction_start_failed', 'write' => 'database_error',
	'exception' => 'database_error', 'ROLLBACK' => 'transaction_rollback_failed',
	'COMMIT' => 'commit_outcome_unknown', 'lost_ack' => 'commit_outcome_unknown',
	'disconnect' => 'transaction_rollback_failed',
) as $fault => $code ) {
	$db = new SP_Test_Writer_DB();
	$db->fault = $fault;
	$writer = new SP_Price_Observation_Writer( $db );
	$r = $writer->insert_observations_batch( 1, $items, $options );
	$test( ! $r['ok'] && $code === $r['code'], $fault );
	$test( 0 === $r['counts']['inserted'] && 4 === $r['counts']['failed'], 'no false success ' . $fault );
	$test( $r['rolled_back'] === in_array( $fault, array( 'write', 'exception' ), true ), 'rollback state ' . $fault );
	$test( ! str_contains( json_encode( $r ), 'sensitive SQL' ), 'redaction' );
	$test( count( $db->rows ) === ( 'lost_ack' === $fault ? 3 : 0 ), 'row count ' . $fault );
}
$db = new SP_Test_Writer_DB();
$db->active = true;
$writer = new SP_Price_Observation_Writer( $db );
$test( ! $writer->insert_observation( 1, $egg, null, $context )['ok'], 'outer transaction guarded' );
$test( $db->active && 1 === count( $db->commands ), 'caller transaction untouched' );
echo "Writer passed $n checks (simulated database).\n";
