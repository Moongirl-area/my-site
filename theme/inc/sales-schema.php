<?php
defined( 'ABSPATH' ) || exit;

/** Pick a fixed cohort once. Later activity or admin changes must not rotate access. */
function sp_sm_initial_pilot() {
	$admins = get_users( array( 'role'=>'administrator', 'fields'=>'ID' ) );
	$owners = array();
	$size = 40;
	$page = 1;
	do {
		$ids = get_users( array(
			'fields'=>'ID', 'role__not_in'=>array( 'administrator' ),
			'meta_key'=>'_sp_ua_last_active', 'orderby'=>array( 'meta_value_num'=>'DESC', 'ID'=>'DESC' ),
			'meta_query'=>array( array( 'key'=>'sp_calc_store', 'compare'=>'EXISTS' ) ),
			'number'=>$size, 'paged'=>$page++,
		) );
		foreach ( $ids as $uid ) {
			$recipes = sp_user_store( $uid )['recipes'] ?? array();
			if ( ! is_array( $recipes ) || ! $recipes ) continue;
			$owners[] = (int) $uid;
			if ( count( $owners ) === $size ) break 2;
		}
	} while ( count( $ids ) === $size );
	return array( 'mode'=>'pilot', 'owners'=>array_merge( array_map( 'intval', $admins ), $owners ) );
}

function sp_sm_install() {
	global $wpdb;
	if ( '1' === get_option( 'sp_sm_schema' ) ) return;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	$menus = $wpdb->prefix . 'sp_sales_menus';
	$images = $wpdb->prefix . 'sp_sales_images';
	dbDelta( "CREATE TABLE $menus (
		owner bigint(20) unsigned NOT NULL,
		slug varchar(48) NOT NULL,
		revision bigint(20) unsigned NOT NULL DEFAULT 1,
		draft longtext NOT NULL,
		snapshot longtext NULL,
		baseline longtext NULL,
		active tinyint NOT NULL DEFAULT 0,
		blocked tinyint NOT NULL DEFAULT 0,
		indexable tinyint NOT NULL DEFAULT 0,
		reports int unsigned NOT NULL DEFAULT 0,
		rating tinyint NOT NULL DEFAULT 0,
		feedback text NULL,
		created datetime NOT NULL,
		PRIMARY KEY  (owner),
		UNIQUE KEY slug (slug)
	) $charset;" );
	dbDelta( "CREATE TABLE $images (
		token char(32) NOT NULL,
		owner bigint(20) unsigned NOT NULL,
		created datetime NOT NULL,
		jpeg mediumblob NOT NULL,
		PRIMARY KEY  (token),
		KEY owner (owner)
	) $charset;" );
	foreach ( array( $menus, $images ) as $table ) {
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) return;
	}
	// First rollout only. Never replace an existing off switch or administrator selection.
	if ( false === get_option( 'sp_sm_config' ) && in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'soodpaz.com', 'www.soodpaz.com' ), true ) ) {
		add_option( 'sp_sm_config', sp_sm_initial_pilot(), '', false );
	}
	update_option( 'sp_sm_schema', '1', false );
}
add_action( 'init', 'sp_sm_install', 6 );
