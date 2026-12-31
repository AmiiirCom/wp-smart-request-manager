<?php
/**
 * Local + verified remote rules database loader and deterministic matcher.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads the active analysis rules bundle (remote if newer and valid, otherwise bundled).
 *
 * Never executes on the frontend and stores zero autoloaded options.
 */
final class RulesStore {

	public const SCHEMA_VERSION = 1;

	public const OPTION_REMOTE_RULES = 'srm_remote_rules';

	public const OPTION_REMOTE_META = 'srm_remote_rules_meta';

	/**
	 * Cached active bundle for the current PHP request.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $active_bundle = null;

	/**
	 * Source label for the active bundle ('remote' | 'bundled' | 'fallback').
	 */
	private static string $active_source = 'fallback';

	/**
	 * Clears the per-request cache (call right after saving a new remote bundle).
	 */
	public static function reset_cache(): void {
		self::$active_bundle = null;
		self::$active_source = 'fallback';
	}

	/**
	 * Returns metadata describing the currently active rules bundle.
	 *
	 * @return array{source: string, version: string, updated_at: string, rules_count: int, errors_count: int, bundled_version: string, remote_version: string}
	 */
	public static function get_active_info(): array {
		$bundle  = self::load_active();
		$bundled = self::load_bundled();
		$remote  = self::load_remote();

		return array(
			'source'          => self::$active_source,
			'version'         => (string) ( $bundle['version'] ?? '0' ),
			'updated_at'      => (string) ( $bundle['updated_at'] ?? '' ),
			'rules_count'     => is_array( $bundle['rules'] ?? null ) ? count( $bundle['rules'] ) : 0,
			'errors_count'    => is_array( $bundle['errors'] ?? null ) ? count( $bundle['errors'] ) : 0,
			'bundled_version' => (string) ( $bundled['version'] ?? '0' ),
			'remote_version'  => (string) ( $remote['version'] ?? '' ),
		);
	}

	/**
	 * Matches a request row against the active rules list (highest priority first).
	 *
	 * @param array<string, mixed> $row Database row from srm_requests.
	 * @return array{rule_id: string, title: string, desc: string, hint: string, risk: string, recommend: array{status: string, scope: string, timeout_sec: int}}|null
	 */
	public static function match_rule( array $row ): ?array {
		$bundle = self::load_active();
		$rules  = $bundle['rules'] ?? array();
		if ( ! is_array( $rules ) || array() === $rules ) {
			return null;
		}

		$host      = strtolower( (string) ( $row['host'] ?? '' ) );
		$path      = strtolower( (string) ( $row['path'] ?? '/' ) );
		$sample    = strtolower( (string) ( $row['sample_url'] ?? '' ) );
		$comp_slug = strtolower( (string) ( $row['component_slug'] ?? '' ) );

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['match'] ) || ! is_array( $rule['match'] ) ) {
				continue;
			}

			if ( ! self::matches_conditions( $rule['match'], $host, $path, $sample, $comp_slug ) ) {
				continue;
			}

			$risk = (string) ( $rule['risk'] ?? 'unknown' );
			if ( ! in_array( $risk, array( 'critical', 'caution', 'safe' ), true ) ) {
				$risk = 'unknown';
			}

			$rec = is_array( $rule['recommend'] ?? null ) ? $rule['recommend'] : array();

			return array(
				'rule_id'   => (string) ( $rule['id'] ?? '' ),
				'title'     => self::pick_text( $rule['title'] ?? null ),
				'desc'      => self::pick_text( $rule['desc'] ?? null ),
				'hint'      => self::pick_text( $rule['hint'] ?? null ),
				'risk'      => $risk,
				'recommend' => array(
					'status'      => (string) ( $rec['status'] ?? 'allow' ),
					'scope'       => (string) ( $rec['scope'] ?? 'all' ),
					'timeout_sec' => max( 0, min( 15, (int) ( $rec['timeout_sec'] ?? 0 ) ) ),
				),
			);
		}

		return null;
	}

	/**
	 * Resolves a human-readable root-cause message for cURL / HTTP error codes.
	 */
	public static function diagnose_error( string $error_code, string $last_stat ): string {
		$bundle = self::load_active();
		$errors = is_array( $bundle['errors'] ?? null ) ? $bundle['errors'] : array();

		$code = strtoupper( trim( $error_code ) );
		if ( '' !== $code && isset( $errors[ $code ] ) ) {
			return self::pick_text( $errors[ $code ] );
		}

		// Match cURL error codes inside last_status if last_error_code wasn't stored.
		if ( 1 === preg_match( '/cURL\s+(\d+)/i', $last_stat, $m ) ) {
			$curl_key = 'CURL ' . (int) $m[1];
			if ( isset( $errors[ $curl_key ] ) ) {
				return self::pick_text( $errors[ $curl_key ] );
			}
		}

		if ( false !== stripos( $last_stat, 'Timeout' ) && isset( $errors['CURL 28'] ) ) {
			return self::pick_text( $errors['CURL 28'] );
		}

		$stat_upper = strtoupper( trim( $last_stat ) );
		if ( isset( $errors[ $stat_upper ] ) ) {
			return self::pick_text( $errors[ $stat_upper ] );
		}

		if ( 1 === preg_match( '/^HTTP 5\d\d$/', $stat_upper ) && isset( $errors['HTTP 5XX'] ) ) {
			return self::pick_text( $errors['HTTP 5XX'] );
		}

		return '';
	}

	/**
	 * Validates a decoded rules bundle structure before caching or using it.
	 *
	 * @param mixed $data Decoded JSON value.
	 */
	public static function is_valid_bundle( mixed $data ): bool {
		if ( ! is_array( $data ) ) {
			return false;
		}
		if ( (int) ( $data['schema_version'] ?? 0 ) !== self::SCHEMA_VERSION ) {
			return false;
		}
		if ( empty( $data['version'] ) || ! is_string( $data['version'] ) ) {
			return false;
		}
		if ( empty( $data['rules'] ) || ! is_array( $data['rules'] ) ) {
			return false;
		}
		if ( isset( $data['errors'] ) && ! is_array( $data['errors'] ) ) {
			return false;
		}

		$allowed_risks  = array( 'critical', 'caution', 'safe' );
		$allowed_status = array( 'allow', 'timeout', 'block' );
		$allowed_scopes = array( 'all', 'admin', 'frontend', 'cron', 'rest' );

		foreach ( $data['rules'] as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['id'] ) || empty( $rule['match'] ) || ! is_array( $rule['match'] ) ) {
				return false;
			}
			if ( ! in_array( (string) ( $rule['risk'] ?? '' ), $allowed_risks, true ) ) {
				return false;
			}
			if ( isset( $rule['match']['host_regex'] ) ) {
				$rx = $rule['match']['host_regex'];
				if ( ! is_string( $rx ) || strlen( $rx ) > 180 || ( '' !== $rx && false === @preg_match( '~' . $rx . '~i', 'example.com' ) ) ) {
					return false;
				}
			}
			if ( isset( $rule['recommend'] ) && is_array( $rule['recommend'] ) ) {
				$st = (string) ( $rule['recommend']['status'] ?? 'allow' );
				$sc = (string) ( $rule['recommend']['scope'] ?? 'all' );
				if ( ! in_array( $st, $allowed_status, true ) || ! in_array( $sc, $allowed_scopes, true ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Loads the newest valid bundle between remote cache and bundled fallback.
	 *
	 * @return array<string, mixed>
	 */
	private static function load_active(): array {
		if ( null !== self::$active_bundle ) {
			return self::$active_bundle;
		}

		$bundled = self::load_bundled();
		$remote  = self::load_remote();

		$bundled_ver = is_array( $bundled ) ? (string) ( $bundled['version'] ?? '0' ) : '0';
		$remote_ver  = is_array( $remote ) ? (string) ( $remote['version'] ?? '0' ) : '0';

		if ( null !== $remote && version_compare( $remote_ver, $bundled_ver, '>' ) ) {
			self::$active_bundle = $remote;
			self::$active_source = 'remote';
			return self::$active_bundle;
		}

		if ( null !== $bundled ) {
			self::$active_bundle = $bundled;
			self::$active_source = 'bundled';
			return self::$active_bundle;
		}

		self::$active_bundle = array(
			'version'    => '0',
			'updated_at' => '',
			'rules'      => array(),
			'errors'     => array(),
		);
		self::$active_source = 'fallback';

		return self::$active_bundle;
	}

	/**
	 * Reads bundled baseline data/rules.json shipped inside the plugin directory.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function load_bundled(): ?array {
		$path = SRM_DIR . 'data/rules.json';
		if ( ! is_readable( $path ) ) {
			return null;
		}

		$raw = file_get_contents( $path );
		if ( false === $raw || '' === $raw ) {
			return null;
		}

		$decoded = json_decode( $raw, true );

		return self::is_valid_bundle( $decoded ) ? $decoded : null;
	}

	/**
	 * Reads verified remote rules JSON from non-autoloaded option.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function load_remote(): ?array {
		$raw = get_option( self::OPTION_REMOTE_RULES, false );
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			return self::is_valid_bundle( $decoded ) ? $decoded : null;
		}

		return null;
	}

	/**
	 * Evaluates all present condition keys with AND semantics across keys and OR within each array.
	 *
	 * @param array<string, mixed> $match Match definition.
	 */
	private static function matches_conditions( array $match, string $host, string $path, string $sample, string $comp_slug ): bool {
		if ( ! empty( $match['host_exact'] ) && is_array( $match['host_exact'] ) ) {
			if ( ! in_array( $host, $match['host_exact'], true ) ) {
				return false;
			}
		}

		if ( ! empty( $match['host_suffix'] ) && is_array( $match['host_suffix'] ) ) {
			$ok = false;
			foreach ( $match['host_suffix'] as $suffix ) {
				if ( is_string( $suffix ) && ( $host === $suffix || str_ends_with( $host, '.' . $suffix ) ) ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return false;
			}
		}

		if ( ! empty( $match['host_contains'] ) && is_array( $match['host_contains'] ) ) {
			$ok = false;
			foreach ( $match['host_contains'] as $needle ) {
				if ( is_string( $needle ) && '' !== $needle && str_contains( $host, $needle ) ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return false;
			}
		}

		if ( ! empty( $match['host_regex'] ) && is_string( $match['host_regex'] ) ) {
			if ( 1 !== @preg_match( '~' . $match['host_regex'] . '~i', $host ) ) {
				return false;
			}
		}

		if ( ! empty( $match['path_prefix'] ) && is_array( $match['path_prefix'] ) ) {
			$ok = false;
			foreach ( $match['path_prefix'] as $prefix ) {
				if ( is_string( $prefix ) && '' !== $prefix && str_starts_with( $path, $prefix ) ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return false;
			}
		}

		if ( ! empty( $match['path_contains'] ) && is_array( $match['path_contains'] ) ) {
			$ok = false;
			foreach ( $match['path_contains'] as $needle ) {
				if ( is_string( $needle ) && '' !== $needle && str_contains( $path, $needle ) ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return false;
			}
		}

		if ( ! empty( $match['sample_contains'] ) && is_array( $match['sample_contains'] ) ) {
			$ok = false;
			foreach ( $match['sample_contains'] as $needle ) {
				if ( is_string( $needle ) && '' !== $needle && str_contains( $sample, $needle ) ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return false;
			}
		}

		if ( ! empty( $match['component_slug'] ) && is_array( $match['component_slug'] ) ) {
			if ( ! in_array( $comp_slug, $match['component_slug'], true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Extracts localized string (defaults to Persian).
	 */
	private static function pick_text( mixed $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_array( $value ) ) {
			if ( isset( $value['fa'] ) && is_string( $value['fa'] ) ) {
				return $value['fa'];
			}
			$first = reset( $value );
			if ( is_string( $first ) ) {
				return $first;
			}
		}

		return '';
	}
}