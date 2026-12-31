<?php
/**
 * Secure native WordPress updater backed by signed GitHub Releases.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager\Update;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrates GitHub Releases update.json with WordPress's built-in plugin upgrader.
 *
 * Enforces HTTPS GitHub host allowlist, SHA-256 digest, Ed25519 signature verification,
 * PHP/WP compatibility checks, and downgrade protection.
 */
final class PluginUpdater {

	public const UPDATE_URL = 'https://github.com/AmiiirCom/wp-smart-request-manager/releases/latest/download/update.json';

	public const TRANSIENT_KEY = 'srm_plugin_update_cache';

	private const RELEASE_PREFIX = 'https://github.com/AmiiirCom/wp-smart-request-manager/releases/';

	private const CHECK_INTERVAL = 12 * HOUR_IN_SECONDS;

	private const ERROR_BACKOFF = HOUR_IN_SECONDS;

	private const SLUG = 'smart-request-manager';

	/**
	 * Registers WordPress native update and upgrader security hooks (wp-admin only).
	 */
	public function register_hooks(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'verify_package_download' ), 10, 4 );
		add_filter( 'upgrader_source_selection', array( $this, 'normalize_source_dir' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_after_upgrade' ), 10, 2 );
	}

	/**
	 * Returns cached update status for the settings screen (without exposing plugin version).
	 *
	 * @return array{has_update: bool, last_check: int, last_error: string, checked_ok: bool}
	 */
	public static function get_status(): array {
		$cache = self::read_cache();
		$has   = false;

		if (
			isset( $cache['manifest'] ) &&
			is_array( $cache['manifest'] ) &&
			self::is_installable_update( $cache['manifest'] )
		) {
			$has = true;
		}

		return array(
			'has_update' => $has,
			'last_check' => (int) ( $cache['last_check'] ?? 0 ),
			'last_error' => (string) ( $cache['last_error'] ?? '' ),
			'checked_ok' => '' === (string) ( $cache['last_error'] ?? '' ) && (int) ( $cache['last_check'] ?? 0 ) > 0,
		);
	}

	/**
	 * Forces an immediate remote check for a newer signed release.
	 *
	 * @return string|\WP_Error 'available' | 'up_to_date' | WP_Error
	 */
	public static function check_now(): string|\WP_Error {
		$manifest = self::fetch_manifest( true );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		// Clear WordPress core plugin update transient so plugins.php reflects changes immediately.
		delete_site_transient( 'update_plugins' );

		return self::is_installable_update( $manifest ) ? 'available' : 'up_to_date';
	}

	/**
	 * Clears the updater cache transient.
	 */
	public static function clear_cache(): void {
		delete_site_transient( self::TRANSIENT_KEY );
	}

	/**
	 * Injects verified release metadata into WordPress's plugin update transient.
	 *
	 * @param mixed $transient Update transient object.
	 * @return mixed
	 */
	public function inject_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) || ! is_array( $transient->checked ) ) {
			return $transient;
		}

		$manifest = self::fetch_manifest( false );
		if ( is_wp_error( $manifest ) || ! is_array( $manifest ) ) {
			return $transient;
		}

		$item = (object) array(
			'id'            => 'https://github.com/AmiiirCom/wp-smart-request-manager',
			'slug'          => self::SLUG,
			'plugin'        => SRM_BASENAME,
			'new_version'   => (string) $manifest['version'],
			'url'           => (string) ( $manifest['homepage'] ?? 'https://github.com/AmiiirCom/wp-smart-request-manager' ),
			'package'       => (string) $manifest['download_url'],
			'requires'      => (string) ( $manifest['requires_wp'] ?? '6.6' ),
			'requires_php'  => (string) ( $manifest['requires_php'] ?? '8.1' ),
			'tested'        => (string) ( $manifest['tested'] ?? '7.0' ),
			'compatibility' => new \stdClass(),
		);

		if ( self::is_installable_update( $manifest ) ) {
			$transient->response[ SRM_BASENAME ] = $item;
			unset( $transient->no_update[ SRM_BASENAME ] );
		} else {
			$transient->no_update[ SRM_BASENAME ] = $item;
			unset( $transient->response[ SRM_BASENAME ] );
		}

		return $transient;
	}

	/**
	 * Populates the native WordPress "View details" modal for this plugin.
	 *
	 * @param mixed $result Existing API result.
	 * @param mixed $action API action name.
	 * @param mixed $args   API request args.
	 * @return mixed
	 */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? '' ) !== self::SLUG ) {
			return $result;
		}

		$cache    = self::read_cache();
		$manifest = isset( $cache['manifest'] ) && is_array( $cache['manifest'] ) ? $cache['manifest'] : null;

		if ( null === $manifest ) {
			$fetched = self::fetch_manifest( false );
			if ( is_wp_error( $fetched ) ) {
				return $result;
			}
			$manifest = $fetched;
		}

		$changelog = nl2br( esc_html( (string) ( $manifest['changelog'] ?? '' ) ) );

		return (object) array(
			'name'          => (string) ( $manifest['name'] ?? __( 'مدیریت درخواست هوشمند', 'smart-request-manager' ) ),
			'slug'          => self::SLUG,
			'version'       => (string) $manifest['version'],
			'author'        => '<a href="https://itamir7.ir">Amir Esmaeili</a>',
			'homepage'      => esc_url_raw( (string) ( $manifest['homepage'] ?? 'https://github.com/AmiiirCom/wp-smart-request-manager' ) ),
			'download_link' => esc_url_raw( (string) $manifest['download_url'] ),
			'requires'      => (string) ( $manifest['requires_wp'] ?? '6.6' ),
			'requires_php'  => (string) ( $manifest['requires_php'] ?? '8.1' ),
			'tested'        => (string) ( $manifest['tested'] ?? '7.0' ),
			'last_updated'  => (string) ( $manifest['released_at'] ?? '' ),
			'sections'      => array(
				'description' => esc_html__( 'پایش، ردیابی دقیق منشأ و علت، و کنترل درخواست‌های خروجی خارجی HTTP در وردپرس بدون ایجاد autoload.', 'smart-request-manager' ),
				'changelog'   => '' !== $changelog ? $changelog : esc_html__( 'جزئیات تغییرات در صفحه Releases گیتهاب موجود است.', 'smart-request-manager' ),
			),
		);
	}

	/**
	 * Downloads and cryptographically verifies the release ZIP BEFORE WordPress extracts it.
	 *
	 * @param mixed  $reply      Existing reply or false.
	 * @param mixed  $package    Package URL.
	 * @param mixed  $upgrader   WP_Upgrader instance.
	 * @param mixed  $hook_extra Extra context args.
	 * @return mixed Local verified temp file path, WP_Error, or original $reply.
	 */
	public function verify_package_download( $reply, $package, $upgrader, $hook_extra = array() ) {
		if ( false !== $reply || ! is_string( $package ) || '' === $package ) {
			return $reply;
		}

		$is_our_plugin = ( is_array( $hook_extra ) && ( $hook_extra['plugin'] ?? '' ) === SRM_BASENAME )
			|| str_starts_with( $package, self::RELEASE_PREFIX );

		if ( ! $is_our_plugin ) {
			return $reply;
		}

		if ( ! SignatureVerifier::is_allowed_url( $package ) ) {
			return new \WP_Error( 'srm_package_url_blocked', __( 'آدرس دانلود بسته بروزرسانی مجاز نیست.', 'smart-request-manager' ) );
		}

		$manifest = self::fetch_manifest( false );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		// Ensure the package URL matches the exact signed manifest download URL.
		if ( ! hash_equals( (string) $manifest['download_url'], $package ) ) {
			return new \WP_Error( 'srm_package_url_mismatch', __( 'آدرس بسته با مانیفست امضاشده مطابقت ندارد.', 'smart-request-manager' ) );
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp_file = download_url( $package, 30 );
		if ( is_wp_error( $tmp_file ) ) {
			return $tmp_file;
		}

		$verified = SignatureVerifier::verify_file(
			$tmp_file,
			(string) $manifest['sha256'],
			(string) $manifest['signature']
		);

		if ( is_wp_error( $verified ) ) {
			@unlink( $tmp_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return $verified;
		}

		return $tmp_file;
	}

	/**
	 * Guarantees the extracted plugin directory matches smart-request-manager.
	 *
	 * @param mixed $source        Extracted source directory.
	 * @param mixed $remote_source Remote source base path.
	 * @param mixed $upgrader      WP_Upgrader instance.
	 * @param mixed $hook_extra    Extra context args.
	 * @return mixed
	 */
	public function normalize_source_dir( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( ! is_string( $source ) || ! is_string( $remote_source ) || ! is_array( $hook_extra ) ) {
			return $source;
		}

		if ( ( $hook_extra['plugin'] ?? '' ) !== SRM_BASENAME ) {
			return $source;
		}

		$expected_slug = dirname( SRM_BASENAME );
		if ( '.' === $expected_slug || '' === $expected_slug ) {
			return $source;
		}

		$current_folder = basename( untrailingslashit( $source ) );
		if ( $current_folder === $expected_slug ) {
			return $source;
		}

		global $wp_filesystem;
		if ( ! $wp_filesystem instanceof \WP_Filesystem_Base ) {
			return $source;
		}

		$corrected = trailingslashit( $remote_source ) . $expected_slug . '/';
		if ( $wp_filesystem->move( $source, $corrected, true ) ) {
			return $corrected;
		}

		return $source;
	}

	/**
	 * Clears cached update metadata right after our plugin finishes upgrading.
	 *
	 * @param mixed $upgrader WP_Upgrader instance.
	 * @param mixed $options  Upgrade options array.
	 */
	public function clear_after_upgrade( $upgrader, $options ): void {
		if ( ! is_array( $options ) || 'update' !== ( $options['action'] ?? '' ) || 'plugin' !== ( $options['type'] ?? '' ) ) {
			return;
		}

		$plugins = $options['plugins'] ?? array();
		if ( is_array( $plugins ) && in_array( SRM_BASENAME, $plugins, true ) ) {
			self::clear_cache();
		}
	}

	/**
	 * Fetches and caches update.json from GitHub Releases (no API rate limits).
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function fetch_manifest( bool $force ): array|\WP_Error {
		$cache = self::read_cache();
		$now   = time();

		if ( ! $force && ! empty( $cache['last_check'] ) ) {
			$interval = '' !== (string) ( $cache['last_error'] ?? '' ) ? self::ERROR_BACKOFF : self::CHECK_INTERVAL;
			if ( ( $now - (int) $cache['last_check'] ) < $interval ) {
				if ( isset( $cache['manifest'] ) && is_array( $cache['manifest'] ) ) {
					return $cache['manifest'];
				}
				return new \WP_Error( 'srm_update_backoff', (string) ( $cache['last_error'] ?? __( 'خطای موقت در بررسی آپدیت.', 'smart-request-manager' ) ) );
			}
		}

		if ( ! SignatureVerifier::is_allowed_url( self::UPDATE_URL ) ) {
			$err = new \WP_Error( 'srm_update_url_blocked', __( 'آدرس بررسی آپدیت مجاز نیست.', 'smart-request-manager' ) );
			self::save_cache( $now, null, $err->get_error_message() );
			return $err;
		}

		$res = wp_remote_get(
			self::UPDATE_URL,
			array(
				'timeout'             => 5,
				'redirection'         => 5,
				'sslverify'           => true,
				'limit_response_size' => 32768,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $res ) ) {
			self::save_cache( $now, $cache['manifest'] ?? null, $res->get_error_message() );
			return $res;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			$msg = 404 === $code
				? __( 'هنوز هیچ Release منتشرشده‌ای در GitHub یافت نشد.', 'smart-request-manager' )
				: sprintf(
					/* translators: %d: HTTP status code. */
					__( 'بررسی آپدیت ناموفق بود (HTTP %d).', 'smart-request-manager' ),
					$code
				);
			$err = new \WP_Error( 'srm_update_http', $msg );
			self::save_cache( $now, $cache['manifest'] ?? null, $msg );
			return $err;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );

		if (
			! is_array( $data ) ||
			1 !== (int) ( $data['schema_version'] ?? 0 ) ||
			empty( $data['version'] ) || ! is_string( $data['version'] ) ||
			empty( $data['download_url'] ) || ! is_string( $data['download_url'] ) ||
			empty( $data['sha256'] ) || ! is_string( $data['sha256'] ) ||
			empty( $data['signature'] ) || ! is_string( $data['signature'] ) ||
			! SignatureVerifier::is_allowed_url( $data['download_url'] )
		) {
			$err = new \WP_Error( 'srm_update_invalid', __( 'فایل update.json نامعتبر یا ناسازگار است.', 'smart-request-manager' ) );
			self::save_cache( $now, $cache['manifest'] ?? null, $err->get_error_message() );
			return $err;
		}

		self::save_cache( $now, $data, '' );

		return $data;
	}

	/**
	 * Checks version ordering (no downgrades) plus WP/PHP compatibility.
	 *
	 * @param array<string, mixed> $manifest Validated release manifest.
	 */
	private static function is_installable_update( array $manifest ): bool {
		$remote_ver = (string) ( $manifest['version'] ?? '' );
		if ( '' === $remote_ver || ! version_compare( $remote_ver, SRM_VERSION, '>' ) ) {
			return false;
		}

		$req_php = (string) ( $manifest['requires_php'] ?? '8.1' );
		$req_wp  = (string) ( $manifest['requires_wp'] ?? '6.6' );

		if ( version_compare( PHP_VERSION, $req_php, '<' ) ) {
			return false;
		}

		if ( version_compare( get_bloginfo( 'version' ), $req_wp, '<' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function read_cache(): array {
		$raw = get_site_transient( self::TRANSIENT_KEY );

		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * @param array<string, mixed>|null $manifest Manifest array or null.
	 */
	private static function save_cache( int $last_check, ?array $manifest, string $last_error ): void {
		set_site_transient(
			self::TRANSIENT_KEY,
			array(
				'last_check' => $last_check,
				'manifest'   => $manifest,
				'last_error' => sanitize_text_field( $last_error ),
			),
			self::CHECK_INTERVAL
		);
	}
}