<?php
/**
 * URL parser, internal host filter, dynamic path normalizer, and sensitive query redactor.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalizes outbound external HTTP/HTTPS URLs into compact signatures without leaking secrets.
 */
final class UrlNormalizer {

	/**
	 * Cached list of normalized hosts belonging to the current site.
	 *
	 * @var list<string>|null
	 */
	private static ?array $site_hosts = null;

	/**
	 * Parses an external HTTP/HTTPS URL into normalized endpoint metadata.
	 *
	 * Returns null for invalid URLs, non-HTTP(S) schemes, or internal/loopback/private hosts.
	 *
	 * @param mixed $url Raw URL string.
	 * @return array{host: string, path: string, sig: string, sample_url: string}|null
	 */
	public static function parse_endpoint( mixed $url ): ?array {
		if ( ! is_string( $url ) ) {
			return null;
		}

		$trimmed = trim( $url );
		if ( '' === $trimmed ) {
			return null;
		}

		$parts = wp_parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}

		// Only intercept standard outbound HTTP/HTTPS requests.
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		$host = self::normalize_host( (string) $parts['host'] );
		if ( '' === $host || self::is_internal_host( $host ) ) {
			return null;
		}

		$path = self::substr( self::normalize_path( (string) ( $parts['path'] ?? '/' ) ), 240 );

		return array(
			'host'       => self::substr( $host, 190 ),
			'path'       => $path,
			'sig'        => self::signature( $host, $path ),
			'sample_url' => self::sanitize_url( $trimmed ),
		);
	}

	/**
	 * Normalizes a hostname (lowercase, trims whitespace/dots/brackets).
	 */
	public static function normalize_host( string $host ): string {
		$host = strtolower( trim( $host ) );
		$host = rtrim( $host, '.' );

		// Handle raw URLs or host:port passed manually.
		if ( str_contains( $host, '://' ) ) {
			$parsed = wp_parse_url( $host, PHP_URL_HOST );
			$host   = is_string( $parsed ) ? strtolower( rtrim( $parsed, '.' ) ) : '';
		} elseif ( ! str_starts_with( $host, '[' ) && substr_count( $host, ':' ) === 1 ) {
			$pieces = explode( ':', $host, 2 );
			$host   = $pieces[0];
		}

		return trim( $host );
	}

	/**
	 * Determines whether a hostname or IP refers to the current site, loopback, or private network.
	 */
	public static function is_internal_host( string $host ): bool {
		$normalized = self::normalize_host( $host );
		if ( '' === $normalized ) {
			return true;
		}

		$unbracketed = trim( $normalized, '[]' );
		$bare_host   = self::strip_www( $normalized );
		$is_internal = false;

		// 1. Direct loopback / local domain conventions.
		if (
			in_array( $normalized, array( 'localhost', 'ip6-localhost', 'ip6-loopback' ), true ) ||
			str_ends_with( $normalized, '.localhost' ) ||
			str_ends_with( $normalized, '.local' ) ||
			str_ends_with( $normalized, '.test' ) ||
			str_ends_with( $normalized, '.invalid' ) ||
			str_ends_with( $normalized, '.internal' ) ||
			str_ends_with( $normalized, '.lan' )
		) {
			$is_internal = true;
		}
		// 2. Literal IPv4/IPv6 check: reject loopback, private, link-local, and reserved ranges.
		elseif ( false !== filter_var( $unbracketed, FILTER_VALIDATE_IP ) ) {
			if ( false === filter_var( $unbracketed, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				$is_internal = true;
			}
		}
		// 3. Single-label hostnames without dots (e.g. Docker/K8s internal services: redis, php, db).
		elseif ( ! str_contains( $normalized, '.' ) ) {
			$is_internal = true;
		}
		// 4. Match current site hosts (home_url, site_url, WP_HOME, WP_SITEURL, SERVER_NAME, HTTP_HOST).
		else {
			foreach ( self::get_site_hosts() as $site_host ) {
				if ( $bare_host === $site_host || $normalized === $site_host ) {
					$is_internal = true;
					break;
				}
			}
		}

		/**
		 * Filters whether a destination host is classified as internal and skipped by SRM.
		 *
		 * @param bool   $is_internal True if internal and should be ignored.
		 * @param string $normalized  Normalized destination hostname.
		 */
		return (bool) apply_filters( 'srm_is_internal_host', $is_internal, $normalized );
	}

	/**
	 * Computes deterministic endpoint signature hash.
	 */
	public static function signature( string $host, string $path ): string {
		return md5( self::normalize_host( $host ) . '|' . $path );
	}

	/**
	 * Collapses dynamic path segments (IDs, UUIDs, tokens/hashes) to placeholders.
	 */
	public static function normalize_path( string $path ): string {
		$path = trim( $path );
		if ( '' === $path || '/' === $path ) {
			return '/';
		}
		if ( '*' === $path ) {
			return '*';
		}

		$leading  = str_starts_with( $path, '/' ) ? '/' : '';
		$trailing = str_ends_with( $path, '/' ) ? '/' : '';
		$parts    = explode( '/', trim( $path, '/' ) );
		$norm     = array();

		foreach ( $parts as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			if ( '*' === $segment ) {
				$norm[] = '*';
				break;
			}

			$len = strlen( $segment );
			if ( 1 === preg_match( '/^\d+$/', $segment ) ) {
				$norm[] = '{id}';
			} elseif ( 1 === preg_match( '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $segment ) ) {
				$norm[] = '{uuid}';
			} elseif ( $len >= 16 && 1 === preg_match( '/^[0-9a-fA-F]+$/', $segment ) ) {
				$norm[] = '{hash}';
			} elseif ( $len >= 24 && 1 === preg_match( '/[0-9]/', $segment ) && 1 === preg_match( '/[A-Za-z]/', $segment ) && 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $segment ) ) {
				$norm[] = '{hash}';
			} else {
				$norm[] = $segment;
			}
		}

		return $leading . implode( '/', $norm ) . ( array() !== $norm && ! str_ends_with( end( $norm ), '*' ) ? $trailing : '' );
	}

	/**
	 * Generates candidate wildcard patterns from most-specific to least-specific.
	 *
	 * Example for "/v1/orders/list/": [ "/v1/orders/*", "/v1/*", "*" ]
	 *
	 * @return list<string>
	 */
	public static function wildcard_candidates( string $path ): array {
		$candidates = array();
		$trimmed    = trim( $path, '/' );

		if ( '' !== $trimmed && '*' !== $trimmed ) {
			$parts = explode( '/', $trimmed );
			while ( count( $parts ) > 1 ) {
				array_pop( $parts );
				$candidates[] = '/' . implode( '/', $parts ) . '/*';
			}
		}

		$candidates[] = '*';

		return $candidates;
	}

	/**
	 * Strips userinfo, fragments, default ports, and redacts sensitive query parameters.
	 */
	public static function sanitize_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return self::substr( $url, 480 );
		}

		$scheme = ! empty( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'https';
		$host   = self::normalize_host( (string) $parts['host'] );
		$port   = '';

		if ( ! empty( $parts['port'] ) ) {
			$p = (int) $parts['port'];
			if ( ! ( ( 'http' === $scheme && 80 === $p ) || ( 'https' === $scheme && 443 === $p ) ) ) {
				$port = ':' . $p;
			}
		}

		$path  = isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';
		$clean = $scheme . '://' . $host . $port . $path;

		if ( ! empty( $parts['query'] ) ) {
			$params = array();
			parse_str( (string) $parts['query'], $params );
			if ( array() !== $params ) {
				$clean .= '?' . http_build_query( self::redact_query_array( $params ) );
			}
		}

		return self::substr( $clean, 480 );
	}

	/**
	 * Safely truncates a UTF-8 string across environments.
	 */
	public static function substr( string $text, int $length ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $length, 'UTF-8' );
		}

		return substr( $text, 0, $length );
	}

	/**
	 * Returns cached normalized hostnames representing the current WordPress site.
	 *
	 * @return list<string>
	 */
	private static function get_site_hosts(): array {
		if ( null !== self::$site_hosts ) {
			return self::$site_hosts;
		}

		$raw_urls = array(
			function_exists( 'home_url' ) ? home_url() : '',
			function_exists( 'site_url' ) ? site_url() : '',
			defined( 'WP_HOME' ) ? (string) WP_HOME : '',
			defined( 'WP_SITEURL' ) ? (string) WP_SITEURL : '',
		);

		$hosts = array();
		foreach ( $raw_urls as $u ) {
			if ( '' === $u ) {
				continue;
			}
			$h = wp_parse_url( $u, PHP_URL_HOST );
			if ( is_string( $h ) && '' !== $h ) {
				$norm    = self::normalize_host( $h );
				$hosts[] = $norm;
				$hosts[] = self::strip_www( $norm );
			}
		}

		foreach ( array( 'HTTP_HOST', 'SERVER_NAME' ) as $server_key ) {
			if ( ! empty( $_SERVER[ $server_key ] ) && is_string( $_SERVER[ $server_key ] ) ) {
				$norm = self::normalize_host( wp_unslash( $_SERVER[ $server_key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				if ( '' !== $norm && str_contains( $norm, '.' ) ) {
					$hosts[] = $norm;
					$hosts[] = self::strip_www( $norm );
				}
			}
		}

		self::$site_hosts = array_values( array_unique( array_filter( $hosts ) ) );

		return self::$site_hosts;
	}

	private static function strip_www( string $host ): string {
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Recursively masks values whose parameter names look sensitive.
	 *
	 * @param array<mixed> $arr   Parsed query array.
	 * @param int          $depth Recursion depth guard.
	 * @return array<mixed>
	 */
	private static function redact_query_array( array $arr, int $depth = 0 ): array {
		if ( $depth > 4 ) {
			return array( '[nested]' );
		}

		static $sensitive = null;
		if ( null === $sensitive ) {
			$defaults = array(
				'key',
				'api_key',
				'apikey',
				'api-key',
				'token',
				'access_token',
				'secret',
				'client_secret',
				'consumer_key',
				'consumer_secret',
				'password',
				'pass',
				'pwd',
				'auth',
				'authorization',
				'bearer',
				'signature',
				'sig',
				'license',
				'license_key',
				'pin',
				'otp',
				'merchant',
				'email',
				'phone',
				'mobile',
				'card',
				'nonce',
				'code',
				'username',
				'user',
				'hash',
				'national_code',
				'iban',
				'sheba',
			);

			/**
			 * Filters query parameter substrings whose values are redacted in sample URLs.
			 *
			 * @param list<string> $defaults Sensitive key substrings.
			 */
			$filtered  = apply_filters( 'srm_sensitive_query_keys', $defaults );
			$sensitive = is_array( $filtered ) ? $filtered : $defaults;
		}

		$out = array();
		foreach ( $arr as $key => $value ) {
			$key_lower = strtolower( (string) $key );
			$is_secret = false;

			foreach ( $sensitive as $needle ) {
				if ( '' !== $needle && str_contains( $key_lower, strtolower( (string) $needle ) ) ) {
					$is_secret = true;
					break;
				}
			}

			if ( $is_secret ) {
				$out[ $key ] = '***';
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = self::redact_query_array( $value, $depth + 1 );
			} else {
				$out[ $key ] = self::substr( (string) $value, 60 );
			}
		}

		return $out;
	}
}