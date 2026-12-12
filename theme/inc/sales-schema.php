<?php
defined( 'ABSPATH' ) || exit;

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
	update_option( 'sp_sm_schema', '1', false );
}
add_action( 'init', 'sp_sm_install', 6 );
