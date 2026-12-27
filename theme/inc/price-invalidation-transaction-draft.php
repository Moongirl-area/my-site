<?php
/**
 * TEST-ONLY transaction coordinator. No concrete database driver is included.
 * Do not enable on a live site. A real pinned driver, trusted clock/provenance,
 * database schema installation, city isolation, and real concurrency tests are required.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

interface SP_Invalidation_Draft_Transaction_Driver {
    /** Must be one exclusive connection with no transparent reconnect, no caller transaction. */
    public function is_pinned_and_exclusive(): bool;
    /** Begin READ COMMITTED transaction; true only on confirmed start. */
    public function begin(): bool;
    /** Check the original session/transaction has not silently changed. */
    public function same_transaction(): bool;
    /** Lock run row FOR UPDATE; return ['ok'=>bool,'row'=>array|null]. */
    public function lock_run( int $run_id ): array;
    /** Lock/read the unique event identity using a current read; return ['ok'=>bool,'row'=>array|null]. */
    public function lock_event( array $row ): array;
    /** Insert one prepared row; result is inserted, duplicate or failed. Never reconnect/retry. */
    public function insert_event( array $row ): string;
    /** COMMIT once, true only if confirmed; a false/exception means outcome unknown. */
    public function commit(): bool;
    /** ROLLBACK once, true only if confirmed on the original connection. */
    public function rollback(): bool;
}

final class SP_Invalidation_Draft_Transaction {
    private SP_Invalidation_Draft_Transaction_Driver $driver;
    private bool $active = false;
    public function __construct( SP_Invalidation_Draft_Transaction_Driver $driver ) { $this->driver = $driver; }
    private function result( string $status, string $code ): array { return array( 'status' => $status, 'code' => $code, 'production_ready' => false ); }
    private function rollback_result( string $status, string $code ): array {
        try {
            if ( ! $this->driver->same_transaction() || ! $this->driver->rollback() ) {
                return $this->result( 'unknown', 'rollback_unconfirmed' );
            }
        } catch ( Throwable $e ) { return $this->result( 'unknown', 'rollback_unconfirmed' ); }
        return $this->result( $status, $code );
    }
    public function execute( int $run_id, array $event, array $audit, array $context ): array {
        // Explicit test-only gate: this code is not an installable production writer.
        if ( ! defined( 'SP_INVALIDATION_DRAFT_TEST_ONLY' ) || true !== SP_INVALIDATION_DRAFT_TEST_ONLY ) {
            return $this->result( 'blocked', 'test_mode_required' );
        }
        if ( $this->active ) { return $this->result( 'blocked', 'exclusive_pinned_connection_required' ); }
        try { $driver_ready = $this->driver->is_pinned_and_exclusive(); }
        catch ( Throwable $e ) { return $this->result( 'blocked', 'exclusive_pinned_connection_required' ); }
        if ( ! $driver_ready ) { return $this->result( 'blocked', 'exclusive_pinned_connection_required' ); }
        if ( ! function_exists( 'sp_prepare_invalidation_for_run_draft' ) || ! function_exists( 'sp_compare_invalidation_retry_rows' ) ) {
            return $this->result( 'blocked', 'missing_dependencies' );
        }
        $started = false;
        $committing = false;
        $this->active = true;
        try {
            if ( ! $this->driver->begin() ) { return $this->result( 'unknown', 'transaction_start_unconfirmed' ); }
            $started = true;
            if ( ! $this->driver->same_transaction() ) { return $this->result( 'unknown', 'connection_changed' ); }
            $locked = $this->driver->lock_run( $run_id );
            if ( ! $this->driver->same_transaction() ) { return $this->result( 'unknown', 'connection_changed' ); }
            if ( true !== ( $locked['ok'] ?? false ) ) { return $this->rollback_result( 'failed', 'run_read_failed' ); }
            if ( ! is_array( $locked['row'] ?? null ) ) { return $this->rollback_result( 'rejected', 'run_not_found' ); }
            $prepared = sp_prepare_invalidation_for_run_draft( $run_id, $event, $audit, $context, $locked['row'] );
            if ( true !== ( $prepared['ok'] ?? false ) || ! is_array( $prepared['row'] ?? null ) ) {
                return $this->rollback_result( 'rejected', (string) ( $prepared['reason'] ?? 'validation_failed' ) );
            }
            $row = $prepared['row'];
            $prior = $this->driver->lock_event( $row );
            if ( ! $this->driver->same_transaction() ) { return $this->result( 'unknown', 'connection_changed' ); }
            if ( true !== ( $prior['ok'] ?? false ) || ! array_key_exists( 'row', $prior ) || ( null !== $prior['row'] && ! is_array( $prior['row'] ) ) ) {
                return $this->rollback_result( 'failed', 'event_read_failed' );
            }
            if ( is_array( $prior['row'] ) ) { return $this->resolve_existing( $prior['row'], $row ); }
            $insert = $this->driver->insert_event( $row );
            if ( ! $this->driver->same_transaction() ) { return $this->result( 'unknown', 'connection_changed' ); }
            if ( 'duplicate' === $insert ) {
                $prior = $this->driver->lock_event( $row );
                if ( ! $this->driver->same_transaction() ) { return $this->result( 'unknown', 'connection_changed' ); }
                if ( true !== ( $prior['ok'] ?? false ) || ! is_array( $prior['row'] ?? null ) ) {
                    return $this->rollback_result( 'failed', 'duplicate_read_failed' );
                }
                return $this->resolve_existing( $prior['row'], $row );
            }
            if ( 'inserted' !== $insert ) { return $this->rollback_result( 'failed', 'event_insert_failed' ); }
            $committing = true;
            if ( ! $this->driver->commit() ) { return $this->result( 'unknown', 'commit_outcome_unknown' ); }
            return $this->result( 'inserted', 'commit_confirmed_test_only' );
        } catch ( Throwable $e ) {
            if ( $committing ) { return $this->result( 'unknown', 'commit_outcome_unknown' ); }
            if ( $started ) { return $this->rollback_result( 'failed', 'transaction_error' ); }
            return $this->result( 'unknown', 'transaction_start_unconfirmed' );
        } finally { $this->active = false; }
    }
    private function resolve_existing( array $existing, array $row ): array {
        $comparison = sp_compare_invalidation_retry_rows( $existing, $row );
        if ( 'matching_retry' === $comparison['status'] ) { return $this->rollback_result( 'duplicate', 'matching_retry' ); }
        if ( 'conflict' === $comparison['status'] ) { return $this->rollback_result( 'conflict', 'same_identity_different_facts' ); }
        return $this->rollback_result( 'failed', 'existing_event_mismatch' );
    }
}
