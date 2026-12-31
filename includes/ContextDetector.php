<?php
/**
 * WordPress execution context detector, trigger identifier, and scope matcher.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Identifies where and why an HTTP request executes and evaluates scope rules.
 */
final class ContextDetector {

	/**
	 * Bitmask definitions for compact storage in MySQL and runtime cache.
	 *
	 * @var array<string, int>
	 */
	public const BITS = array(
		'admin'      => 1,
		'admin_ajax' => 2,
		'frontend'   => 4,
		'front_ajax' => 8,
		'rest'       => 16,
		'cron'       => 32,
		'cli'        => 64,
	);

	/**
	 * Detects the current WordPress execution context.
	 */
	public static function detect(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}

		if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return 'cron';
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			$referer = function_exists( 'wp_get_referer' ) ? wp_get_referer() : false;
			if ( ! is_string( $referer ) && isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ) {
				$referer = $_SERVER['HTTP_REFERER'];
			}

			if ( is_string( $referer ) && str_contains( $referer, '/wp-admin/' ) ) {
				return 'admin_ajax';
			}

			return 'front_ajax';
		}

		// WooCommerce custom AJAX endpoint (e.g., ?wc-ajax=checkout).
		if ( isset( $_GET['wc-ajax'] ) && is_string( $_GET['wc-ajax'] ) && '' !== $_GET['wc-ajax'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return 'front_ajax';
		}

		if ( is_admin() ) {
			return 'admin';
		}

		return 'frontend';
	}

	/**
	 * Returns a concise, secret-free identifier describing what triggered the current PHP request.
	 *
	 * Examples:
	 * - "ajax:heartbeat"
	 * - "wc_ajax:checkout"
	 * - "admin:options-general.php?page=rank-math"
	 * - "rest:/wp-json/wc/v3/orders"
	 * - "cron:wp_update_plugins"
	 * - "front:/shop/"
	 */
	public static function detect_trigger( string $hook_name = '' ): string {
		$context = self::detect();

		if ( 'cli' === $context ) {
			$argv = isset( $_SERVER['argv'] ) && is_array( $_SERVER['argv'] ) ? array_slice( $_SERVER['argv'], 1, 3 ) : array();
			$cmd  = implode( ' ', array_map( static fn( $a ): string => preg_replace( '/[^A-Za-z0-9_.:=-]/', '', (string) $a ) ?? '', $argv ) );
			return UrlNormalizer::substr( 'cli:' . ( '' !== $cmd ? $cmd : 'command' ), 135 );
		}

		if ( 'cron' === $context ) {
			$label = '' !== $hook_name ? $hook_name : 'wp-cron';
			return UrlNormalizer::substr( 'cron:' . $label, 135 );
		}

		if ( isset( $_GET['wc-ajax'] ) && is_string( $_GET['wc-ajax'] ) && '' !== $_GET['wc-ajax'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$action = sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return UrlNormalizer::substr( 'wc_ajax:' . $action, 135 );
		}

		if ( 'admin_ajax' === $context || 'front_ajax' === $context ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				: 'unknown';
			return UrlNormalizer::substr( 'ajax:' . $action, 135 );
		}

		if ( 'rest' === $context ) {
			$route = '';
			if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) && is_string( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
				$route = $GLOBALS['wp']->query_vars['rest_route'];
			} elseif ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
				$parsed = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$route  = is_string( $parsed ) ? $parsed : '';
			}
			$route = UrlNormalizer::normalize_path( $route );
			return UrlNormalizer::substr( 'rest:' . $route, 135 );
		}

		if ( 'admin' === $context ) {
			global $pagenow;
			$screen = is_string( $pagenow ) && '' !== $pagenow ? sanitize_file_name( $pagenow ) : 'index.php';
			$parts  = array();

			if ( isset( $_GET['page'] ) && is_string( $_GET['page'] ) && '' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$parts[] = 'page=' . sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			if ( isset( $_GET['post_type'] ) && is_string( $_GET['post_type'] ) && '' !== $_GET['post_type'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$parts[] = 'post_type=' . sanitize_key( wp_unslash( $_GET['post_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			if ( isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) && '' !== $_GET['tab'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$parts[] = 'tab=' . sanitize_key( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}

			$suffix = array() !== $parts ? '?' . implode( '&', $parts ) : '';
			return UrlNormalizer::substr( 'admin:' . $screen . $suffix, 135 );
		}

		// Frontend path only (never includes query string values that may contain user data).
		$path = '/';
		if ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			$parsed = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( is_string( $parsed ) ) {
				$path = UrlNormalizer::normalize_path( $parsed );
			}
		}

		return UrlNormalizer::substr( 'front:' . $path, 135 );
	}

	/**
	 * Converts a context key to its bitmask value.
	 */
	public static function to_bit( string $context ): int {
		return self::BITS[ $context ] ?? 0;
	}

	/**
	 * Expands a stored bitmask back into context keys.
	 *
	 * @return list<string>
	 */
	public static function from_mask( int $mask ): array {
		$contexts = array();
		foreach ( self::BITS as $key => $bit ) {
			if ( ( $mask & $bit ) === $bit ) {
				$contexts[] = $key;
			}
		}

		return $contexts;
	}

	/**
	 * Returns a bitmask matching a UI filter group.
	 */
	public static function filter_group_mask( string $group ): int {
		return match ( $group ) {
			'admin_group' => self::BITS['admin'] | self::BITS['admin_ajax'],
			'front_group' => self::BITS['frontend'] | self::BITS['front_ajax'],
			'rest'        => self::BITS['rest'],
			'cron'        => self::BITS['cron'],
			'cli'         => self::BITS['cli'],
			default       => 0,
		};
	}

	/**
	 * Checks whether a rule scope applies to the given execution context.
	 */
	public static function scope_matches( string $scope, string $context ): bool {
		return match ( $scope ) {
			'admin'    => in_array( $context, array( 'admin', 'admin_ajax' ), true ),
			'frontend' => in_array( $context, array( 'frontend', 'front_ajax' ), true ),
			'cron'     => 'cron' === $context,
			'rest'     => 'rest' === $context,
			default    => true,
		};
	}

	/**
	 * Returns localized label for a context key (call at init or later).
	 */
	public static function label( string $context ): string {
		return match ( $context ) {
			'admin'      => __( 'پیشخوان', 'smart-request-manager' ),
			'admin_ajax' => __( 'AJAX مدیریت', 'smart-request-manager' ),
			'frontend'   => __( 'فرانت‌اند', 'smart-request-manager' ),
			'front_ajax' => __( 'AJAX مشتری', 'smart-request-manager' ),
			'rest'       => __( 'REST API', 'smart-request-manager' ),
			'cron'       => __( 'Cron', 'smart-request-manager' ),
			'cli'        => __( 'WP-CLI', 'smart-request-manager' ),
			default      => $context,
		};
	}

	/**
	 * Returns localized labels for rule scopes (call at init or later).
	 *
	 * @return array<string, string>
	 */
	public static function scope_options(): array {
		return array(
			'all'      => __( 'همه بخش‌ها', 'smart-request-manager' ),
			'admin'    => __( 'فقط پیشخوان و AJAX مدیریت', 'smart-request-manager' ),
			'frontend' => __( 'فقط فرانت‌اند و AJAX مشتری', 'smart-request-manager' ),
			'cron'     => __( 'فقط Cron پس‌زمینه', 'smart-request-manager' ),
			'rest'     => __( 'فقط REST API', 'smart-request-manager' ),
		);
	}
}