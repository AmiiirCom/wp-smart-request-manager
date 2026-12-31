<?php
/**
 * Secure remote rules database updater backed by GitHub rules-data branch.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager\Update;

use SmartRequestManager\RulesStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches, verifies (SHA-256 + Ed25519 + Schema), and atomically stores remote rules.json.
 */
final class RulesUpdater {

	public const MANIFEST_URL = 'https://raw.githubusercontent.com/AmiiirCom/wp-smart-request-manager/rules-data/dist/rules-manifest.json';

	private const MAX_BYTES = 524288; // 512 KB hard cap.

	private const CHECK_INTERVAL = 12 * HOUR_IN_SECONDS;

	private const ERROR_BACKOFF = HOUR_IN_SECONDS;

	/**
	 * Reads stored metadata for the remote rules updater (non-autoloaded).
	 *
	 * @return array{last_check: int, last_success: int, manifest_etag: string, version: string, last_error: string}
	 */
	public static function get_meta(): array {
		$saved = get_option( RulesStore::OPTION_REMOTE_META, array() );
		$saved = is_array( $saved ) ? $saved : array();

		return array(
			'last_check'    => (int) ( $saved['last_check'] ?? 0 ),
			'last_success'  => (int) ( $saved['last_success'] ?? 0 ),
			'manifest_etag' => (string) ( $saved['manifest_etag'] ?? '' ),
			'version'       => (string) ( $saved['version'] ?? '' ),
			'last_error'    => (string) ( $saved['last_error'] ?? '' ),
		);
	}

	/**
	 * Runs a throttled background check only when the admin visits SRM's settings page.
	 */
	public static function maybe_auto_check(): void {
		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		$meta     = self::get_meta();
		$interval = '' !== $meta['last_error'] ? self::ERROR_BACKOFF : self::CHECK_INTERVAL;

		if ( $meta['last_check'] > 0 && ( time() - $meta['last_check'] ) < $interval ) {
			return;
		}

		self::check_and_update( false );
	}

	/**
	 * Checks GitHub for a newer signed rules bundle and stores it atomically if valid.
	 *
	 * @param bool $force Bypass ETag conditional check when true.
	 * @return string|\WP_Error 'updated' | 'up_to_date' | 'not_modified' | WP_Error
	 */
	public static function check_and_update( bool $force = false ): string|\WP_Error {
		$meta = self::get_meta();
		$now  = time();

		if ( ! SignatureVerifier::is_allowed_url( self::MANIFEST_URL ) ) {
			$err = new \WP_Error( 'srm_blocked_url', __( 'آدرس مانیفست قوانین مجاز نیست.', 'smart-request-manager' ) );
			self::record_error( $meta, $now, $err->get_error_message() );
			return $err;
		}

		$headers = array(
			'Accept' => 'application/json',
		);
		if ( ! $force && '' !== $meta['manifest_etag'] ) {
			$headers['If-None-Match'] = $meta['manifest_etag'];
		}

		$manifest_res = wp_remote_get(
			self::MANIFEST_URL,
			array(
				'timeout'             => 5,
				'redirection'         => 2,
				'sslverify'           => true,
				'limit_response_size' => 16384,
				'headers'             => $headers,
			)
		);

		if ( is_wp_error( $manifest_res ) ) {
			self::record_error( $meta, $now, $manifest_res->get_error_message() );
			return $manifest_res;
		}

		$code = (int) wp_remote_retrieve_response_code( $manifest_res );
		if ( 304 === $code ) {
			$meta['last_check'] = $now;
			$meta['last_error'] = '';
			self::save_meta( $meta );
			return 'not_modified';
		}

		if ( 200 !== $code ) {
			$err = new \WP_Error(
				'srm_manifest_http',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'دریافت مانیفست قوانین ناموفق بود (HTTP %d).', 'smart-request-manager' ),
					$code
				)
			);
			self::record_error( $meta, $now, $err->get_error_message() );
			return $err;
		}

		$manifest_body = (string) wp_remote_retrieve_body( $manifest_res );
		$manifest      = json_decode( $manifest_body, true );
		$etag          = (string) wp_remote_retrieve_header( $manifest_res, 'etag' );

		if (
			! is_array( $manifest ) ||
			(int) ( $manifest['schema_version'] ?? 0 ) !== RulesStore::SCHEMA_VERSION ||
			empty( $manifest['version'] ) || ! is_string( $manifest['version'] ) ||
			empty( $manifest['sha256'] ) || ! is_string( $manifest['sha256'] ) ||
			empty( $manifest['signature'] ) || ! is_string( $manifest['signature'] ) ||
			empty( $manifest['url'] ) || ! is_string( $manifest['url'] )
		) {
			$err = new \WP_Error( 'srm_manifest_invalid', __( 'ساختار مانیفست قوانین معتبر یا سازگار نیست.', 'smart-request-manager' ) );
			self::record_error( $meta, $now, $err->get_error_message() );
			return $err;
		}

		if ( ! SignatureVerifier::is_allowed_url( $manifest['url'] ) ) {
			$err = new \WP_Error( 'srm_rules_url_blocked', __( 'آدرس فایل قوانین در لیست مجاز GitHub نیست.', 'smart-request-manager' ) );
			self::record_error( $meta, $now, $err->get_error_message() );
			return $err;
		}

		$active = RulesStore::get_active_info();
		if ( ! version_compare( $manifest['version'], $active['version'], '>' ) ) {
			$meta['last_check'] = $now;
			$meta['last_error'] = '';
			if ( '' !== $etag ) {
				$meta['manifest_etag'] = $etag;
			}
			self::save_meta( $meta );
			return 'up_to_date';
		}

		// Download the actual rules.json bundle.
		$rules_res = wp_remote_get(
			$manifest['url'],
			array(
				'timeout'             => 8,
				'redirection'         => 2,
				'sslverify'           => true,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $rules_res ) ) {
			self::record_error( $meta, $now, $rules_res->get_error_message() );
			return $rules_res;
		}

		$rules_code = (int) wp_remote_retrieve_response_code( $rules_res );
		if ( 200 !== $rules_code ) {
			$err = new \WP_Error(
				'srm_rules_http',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'دانلود فایل قوانین ناموفق بود (HTTP %d).', 'smart-request-manager' ),
					$rules_code
				)
			);
			self::record_error( $meta, $now, $err->get_error_message() );
			return $err;
		}

		$rules_body = (string) wp_remote_retrieve_body( $rules_res );
		if ( '' === $rules_body || strlen( $rules_body ) > self::MAX_BYTES ) {
			$err = new \WP_Error( 'srm_rules_size', __( 'اندازه فایل قوانین خارج از محدوده مجاز است.', 'smart-request-manager' ) );
			self::record_error( $meta, $now, $err->get_error_message() );
			return $err;
		}

		// Cryptographic verification: SHA-256 + Ed25519 signature.
		$verified = SignatureVerifier::verify_bytes( $rules_body, $manifest['sha256'], $manifest['signature'] );
		if ( is_wp_error( $verified ) ) {
			self::record_error( $meta, $now, $verified->get_error_message() );
			return $verified;
		}

		// Structural and regex safety validation.
		$decoded = json_decode( $rules_body, true );
		if ( ! RulesStore::is_valid_bundle( $decoded ) ) {
			$err = new \WP_Error( 'srm_rules_schema', __( 'فایل قوانین دریافت‌شده معتبر یا سازگار با این نسخه نیست.', 'smart-request-manager' ) );
			self::record_error( $meta, $now, $err->get_error_message() );
			return $err;
		}

		// Ensure the signed bundle version matches the manifest version.
		if ( (string) $decoded['version'] !== $manifest['version'] ) {
			$err = new \WP_Error( 'srm_rules_version_mismatch', __( 'نسخه فایل قوانین با مانیفست مطابقت ندارد.', 'smart-request-manager' ) );
			self::record_error( $meta, $now, $err->get_error_message() );
			return $err;
		}

		// Atomic write with autoload explicitly disabled.
		if ( false === get_option( RulesStore::OPTION_REMOTE_RULES, false ) ) {
			add_option( RulesStore::OPTION_REMOTE_RULES, $rules_body, '', false );
		} else {
			update_option( RulesStore::OPTION_REMOTE_RULES, $rules_body, false );
		}

		RulesStore::reset_cache();

		$meta['last_check']    = $now;
		$meta['last_success']  = $now;
		$meta['version']       = $manifest['version'];
		$meta['manifest_etag'] = $etag;
		$meta['last_error']    = '';
		self::save_meta( $meta );

		return 'updated';
	}

	/**
	 * @param array{last_check: int, last_success: int, manifest_etag: string, version: string, last_error: string} $meta
	 */
	private static function record_error( array $meta, int $now, string $message ): void {
		$meta['last_check'] = $now;
		$meta['last_error'] = sanitize_text_field( $message );
		self::save_meta( $meta );
	}

	/**
	 * @param array{last_check: int, last_success: int, manifest_etag: string, version: string, last_error: string} $meta
	 */
	private static function save_meta( array $meta ): void {
		if ( false === get_option( RulesStore::OPTION_REMOTE_META, false ) ) {
			add_option( RulesStore::OPTION_REMOTE_META, $meta, '', false );
		} else {
			update_option( RulesStore::OPTION_REMOTE_META, $meta, false );
		}
	}
}