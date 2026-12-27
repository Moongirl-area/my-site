<?php
/** Read-only planning aid. Does not install, update options, or authorize deployment. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sp_history_fresh_install_plan( object $db, ?string $prefix = null, ?string $charset = null ): array {
    if ( ! function_exists( 'sp_price_schema_sql' ) || ! class_exists( 'SP_Price_History_Fresh_Installer' ) ) {
        return array( 'status' => 'blocked', 'reason' => 'missing_dependencies' );
    }
    try {
        $sql = sp_price_schema_sql( $prefix, $charset, $db );
        if ( array_keys( $sql ) !== array( 'runs', 'observations', 'proposals', 'history' ) ) {
            return array( 'status' => 'blocked', 'reason' => 'unexpected_schema_contract' );
        }
        $installer = new SP_Price_History_Fresh_Installer( $db, $prefix, $charset );
        $probe = $installer->dry_run();
        if ( ! is_array( $probe ) || ! isset( $probe['status'], $probe['ok'], $probe['table_exists'] ) ) {
            return array( 'status' => 'blocked', 'reason' => 'invalid_probe_result' );
        }
        if ( 'already_exists' === $probe['status'] && true === $probe['table_exists'] ) {
            return array( 'status' => 'blocked', 'reason' => 'history_exists_requires_separate_review', 'table' => $probe['table_name'] ?? null );
        }
        if ( 'dry_run_ready' !== $probe['status'] || true !== $probe['ok'] || false !== $probe['table_exists'] || ! is_string( $probe['sql'] ?? null ) ) {
            return array( 'status' => 'blocked', 'reason' => 'history_probe_failed', 'probe_status' => $probe['status'] );
        }
        unset( $sql['history'] );
        return array(
            'status' => 'review_only', 'reason' => 'installation_not_authorized_by_plan',
            'dbdelta_sql' => $sql, 'history_sql' => $probe['sql'],
            'warnings' => array( 'check_enforcement_unverified', 'history_writer_missing', 'schema_migrate_not_integrated' ),
        );
    } catch ( Throwable $e ) {
        return array( 'status' => 'blocked', 'reason' => 'inspection_failed' );
    }
}
