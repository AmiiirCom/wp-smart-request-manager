<?php
/**
 * Custom database table installer and schema manager.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages installation, upgrades, and removal of the srm_requests table.
 */
final class Schema {

	/**
	 * Returns the prefixed database table name.
	 */
	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . SRM_TABLE_SUFFIX;
	}

	/**
	 * Returns true when the installed schema matches the current plugin DB version.
	 */
	public static function is_current(): bool {
		return SRM_DB_VERSION === get_option( SRM_OPTION_DB_VERSION, '' );
	}

	/**
	 * Creates or upgrades the custom database table via dbDelta.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			signature char(32) NOT NULL,
			host varchar(191) NOT NULL,
			path varchar(255) NOT NULL,
			sample_url varchar(500) NOT NULL DEFAULT '',
			method varchar(12) NOT NULL DEFAULT 'GET',
			contexts_mask smallint(5) unsigned NOT NULL DEFAULT 0,
			component_type varchar(24) NOT NULL DEFAULT 'unknown',
			component_slug varchar(120) NOT NULL DEFAULT '',
			origin_file varchar(255) NOT NULL DEFAULT '',
			origin_line int(10) unsigned NOT NULL DEFAULT 0,
			caller varchar(191) NOT NULL DEFAULT '',
			hook_name varchar(120) NOT NULL DEFAULT '',
			trigger_key varchar(140) NOT NULL DEFAULT '',
			origin_trace longtext NULL,
			origin_meta longtext NULL,
			status varchar(12) NOT NULL DEFAULT 'allow',
			scope varchar(16) NOT NULL DEFAULT 'all',
			timeout_sec tinyint(3) unsigned NOT NULL DEFAULT 2,
			is_blocking tinyint(1) unsigned NOT NULL DEFAULT 1,
			req_timeout smallint(5) unsigned NOT NULL DEFAULT 0,
			is_manual tinyint(1) unsigned NOT NULL DEFAULT 0,
			is_new tinyint(1) unsigned NOT NULL DEFAULT 1,
			refresh_origin tinyint(1) unsigned NOT NULL DEFAULT 0,
			note varchar(255) NOT NULL DEFAULT '',
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			blocked_hits bigint(20) unsigned NOT NULL DEFAULT 0,
			error_hits bigint(20) unsigned NOT NULL DEFAULT 0,
			timed_hits bigint(20) unsigned NOT NULL DEFAULT 0,
			time_total_ms bigint(20) unsigned NOT NULL DEFAULT 0,
			max_per_req smallint(5) unsigned NOT NULL DEFAULT 1,
			resp_bytes int(10) unsigned NOT NULL DEFAULT 0,
			last_error_code varchar(32) NOT NULL DEFAULT '',
			last_status varchar(80) NOT NULL DEFAULT '',
			last_time_ms int(10) unsigned NOT NULL DEFAULT 0,
			avg_time_ms int(10) unsigned NOT NULL DEFAULT 0,
			max_time_ms int(10) unsigned NOT NULL DEFAULT 0,
			first_seen int(10) unsigned NOT NULL DEFAULT 0,
			last_seen int(10) unsigned NOT NULL DEFAULT 0,
			last_saved int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY signature (signature),
			KEY status_new (status, is_new),
			KEY component_lookup (component_type, component_slug),
			KEY host_lookup (host),
			KEY last_seen (last_seen),
			KEY error_perf (error_hits, max_time_ms)
		) {$charset_collate};";

		dbDelta( $sql );

		if ( false === get_option( SRM_OPTION_DB_VERSION, false ) ) {
			add_option( SRM_OPTION_DB_VERSION, SRM_DB_VERSION, '', false );
		} else {
			update_option( SRM_OPTION_DB_VERSION, SRM_DB_VERSION, false );
		}
	}

	/**
	 * Drops the custom table and deletes all plugin options and update transients.
	 */
	public static function purge_all(): void {
		global $wpdb;

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );

		delete_option( SRM_OPTION_SETTINGS );
		delete_option( SRM_OPTION_RULE_INDEX );
		delete_option( SRM_OPTION_DB_VERSION );
		delete_option( RulesStore::OPTION_REMOTE_RULES );
		delete_option( RulesStore::OPTION_REMOTE_META );
		delete_site_transient( 'srm_plugin_update_cache' );
	}
}