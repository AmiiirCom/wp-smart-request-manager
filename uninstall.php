<?php
/**
 * Uninstall routine for Smart Request Manager.
 *
 * Removes the custom database table and all plugin options across
 * single-site and multisite installations.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Cleans up plugin data for the currently active site.
 */
$srm_cleanup_site = static function (): void {
	global $wpdb;

	$table = $wpdb->prefix . 'srm_requests';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );

	delete_option( 'srm_settings' );
	delete_option( 'srm_rule_index' );
	delete_option( 'srm_db_version' );
};

if ( is_multisite() ) {
	$srm_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $srm_site_ids as $srm_site_id ) {
		switch_to_blog( (int) $srm_site_id );
		$srm_cleanup_site();
		restore_current_blog();
	}
} else {
	$srm_cleanup_site();
}