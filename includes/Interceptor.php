<?php
/**
 * WordPress HTTP API interceptor for external requests only.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks into WP_Http lifecycle filters with recursion guards, internal-host exclusion,
 * and silent bypass for this plugin's own GitHub update and rules-sync requests.
 */
final class Interceptor {

	/**
	 * Nesting counter for silencing this plugin's own outbound HTTP requests.
	 */
	private static int $paused_depth = 0;

	/**
	 * URL prefixes belonging strictly to this plugin's own GitHub repository.
	 *
	 * @var list<string>
	 */
	private const SELF_URL_PREFIXES = array(
		'https://github.com/amiiircom/wp-smart-request-manager/',
		'https://raw.githubusercontent.com/amiiircom/wp-smart-request-manager/',
		'https://api.github.com/repos/amiiircom/wp-smart-request-manager/',
	);

	private Settings $settings;

	private Repository $repository;

	private bool $in_hook = false;

	/**
	 * @var array<string, list<float>>
	 */
	private array $starts = array();

	/**
	 * @var array<string, bool>
	 */
	private array $decision_cache = array();

	/**
	 * @var array<string, int>
	 */
	private array $skip_debug = array();

	public function __construct( Settings $settings, Repository $repository ) {
		$this->settings   = $settings;
		$this->repository = $repository;
	}

	/**
	 * Executes a callback while suppressing SRM interception for its HTTP requests.
	 *
	 * @param callable $callback Callback performing plugin self-update or rules-sync requests.
	 * @return mixed
	 */
	public static function run_silently( callable $callback ): mixed {
		self::$paused_depth++;
		try {
			return $callback();
		} finally {
			self::$paused_depth--;
		}
	}

	/**
	 * Attaches HTTP lifecycle hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'http_request_args', array( $this, 'on_request_args' ), 999, 2 );
		add_filter( 'pre_http_request', array( $this, 'on_pre_request' ), 999, 3 );
		add_action( 'http_api_debug', array( $this, 'on_debug' ), 20, 5 );
	}

	/**
	 * Records start timestamp and applies timeout caps without extending shorter timeouts.
	 *
	 * @param mixed $args Request arguments.
	 * @param mixed $url  Target URL.
	 * @return mixed
	 */
	public function on_request_args( $args, $url ) {
		if ( $this->in_hook || self::$paused_depth > 0 || ! is_array( $args ) ) {
			return $args;
		}

		if ( self::is_self_update_url( $url ) ) {
			return $args;
		}

		$settings = $this->settings->get();
		if ( empty( $settings['enabled'] ) ) {
			return $args;
		}

		$endpoint = UrlNormalizer::parse_endpoint( $url );
		if ( null === $endpoint ) {
			return $args;
		}

		$method  = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$req_key = $this->request_key( (string) $url, $method );

		if ( ! $this->should_intercept( $req_key, (string) $url, $args ) ) {
			return $args;
		}

		$this->starts[ $req_key ][] = microtime( true );
		if ( count( $this->starts[ $req_key ] ) > 20 ) {
			array_shift( $this->starts[ $req_key ] );
		}

		if ( ! $this->settings->is_bypass_active( $settings ) && ( $args['blocking'] ?? true ) !== false ) {
			$matched = $this->repository->find_rule( $endpoint['host'], $endpoint['path'] );
			if ( null !== $matched && 'timeout' === $matched['rule']['s'] ) {
				$context = ContextDetector::detect();
				if ( ContextDetector::scope_matches( $matched['rule']['sc'], $context ) ) {
					$limit   = (float) max( 1, min( 15, $matched['rule']['t'] ) );
					$current = isset( $args['timeout'] ) ? (float) $args['timeout'] : 5.0;
					if ( $current > $limit ) {
						$args['timeout'] = $limit;
					}
				}
			}
		}

		return $args;
	}

	/**
	 * Enforces block rules and logs requests preempted by other plugins.
	 *
	 * @param mixed $preempt     Preempted response or false.
	 * @param mixed $parsed_args Parsed HTTP request arguments.
	 * @param mixed $url         Target URL.
	 * @return mixed
	 */
	public function on_pre_request( $preempt, $parsed_args, $url ) {
		if ( $this->in_hook || self::$paused_depth > 0 ) {
			return $preempt;
		}

		if ( self::is_self_update_url( $url ) ) {
			return $preempt;
		}

		$settings = $this->settings->get();
		if ( empty( $settings['enabled'] ) ) {
			return $preempt;
		}

		$endpoint = UrlNormalizer::parse_endpoint( $url );
		if ( null === $endpoint ) {
			return $preempt;
		}

		$args    = is_array( $parsed_args ) ? $parsed_args : array();
		$method  = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$req_key = $this->request_key( (string) $url, $method );

		if ( ! $this->should_intercept( $req_key, (string) $url, $args ) ) {
			return $preempt;
		}

		$this->in_hook = true;

		try {
			$context = ContextDetector::detect();
			$matched = $this->repository->find_rule( $endpoint['host'], $endpoint['path'] );
			$meta    = $this->extract_request_meta( $args );

			if ( false !== $preempt ) {
				$this->pop_start( $req_key );
				$this->increment_skip( $req_key );
				$this->repository->queue_event(
					$endpoint,
					$method,
					$context,
					'PREEMPTED',
					'',
					0,
					0,
					true,
					false,
					$meta,
					$matched['sig'] ?? null
				);
				return $preempt;
			}

			if (
				null !== $matched &&
				'block' === $matched['rule']['s'] &&
				! $this->settings->is_bypass_active( $settings ) &&
				ContextDetector::scope_matches( $matched['rule']['sc'], $context )
			) {
				$this->pop_start( $req_key );
				$this->increment_skip( $req_key );
				$this->repository->queue_event(
					$endpoint,
					$method,
					$context,
					'BLOCKED',
					'BLOCKED',
					0,
					0,
					true,
					false,
					$meta,
					$matched['sig']
				);

				/**
				 * Fires right before an outbound external request is blocked by Smart Request Manager.
				 *
				 * @param array  $endpoint Normalized endpoint metadata.
				 * @param string $context  Current WordPress context.
				 * @param array  $args     Parsed HTTP request arguments.
				 */
				do_action( 'srm_request_blocked', $endpoint, $context, $args );

				$message = did_action( 'init' )
					? sprintf(
						/* translators: %s: blocked destination hostname. */
						__( 'درخواست به %s مسدود شد.', 'smart-request-manager' ),
						$endpoint['host']
					)
					: sprintf( 'Request to %s was blocked.', $endpoint['host'] );

				return new \WP_Error( 'srm_request_blocked', $message );
			}
		} finally {
			$this->in_hook = false;
		}

		return $preempt;
	}

	/**
	 * Records final HTTP status code, cURL error code, response size, and elapsed duration.
	 *
	 * @param mixed $response      HTTP response array or WP_Error.
	 * @param mixed $debug_context Debug context name.
	 * @param mixed $class         Transport class name.
	 * @param mixed $parsed_args   Parsed HTTP arguments.
	 * @param mixed $url           Target URL.
	 */
	public function on_debug( $response, $debug_context, $class, $parsed_args, $url ): void {
		if ( 'response' !== $debug_context || $this->in_hook || self::$paused_depth > 0 ) {
			return;
		}

		if ( self::is_self_update_url( $url ) ) {
			return;
		}

		$settings = $this->settings->get();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		$args    = is_array( $parsed_args ) ? $parsed_args : array();
		$method  = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$req_key = $this->request_key( (string) $url, $method );

		if ( ! empty( $this->skip_debug[ $req_key ] ) ) {
			$this->skip_debug[ $req_key ]--;
			return;
		}

		$endpoint = UrlNormalizer::parse_endpoint( $url );
		if ( null === $endpoint ) {
			return;
		}

		if ( ! $this->should_intercept( $req_key, (string) $url, $args ) ) {
			return;
		}

		$this->in_hook = true;

		try {
			$elapsed_ms = 0;
			$started    = $this->pop_start( $req_key );
			if ( null !== $started ) {
				$elapsed_ms = (int) max( 0, round( ( microtime( true ) - $started ) * 1000 ) );
			}

			$is_error     = false;
			$status_label = 'UNKNOWN';
			$error_code   = '';
			$resp_bytes   = 0;

			if ( is_wp_error( $response ) ) {
				$is_error = true;
				$msg      = (string) $response->get_error_message();
				$parsed   = $this->classify_wp_error( $msg );

				$status_label = $parsed['label'];
				$error_code   = $parsed['code'];
			} elseif ( is_array( $response ) ) {
				$code         = (int) wp_remote_retrieve_response_code( $response );
				$status_label = $code > 0 ? 'HTTP ' . $code : 'UNKNOWN';
				$is_error     = ( $code >= 400 || 0 === $code );
				$error_code   = $is_error && $code > 0 ? 'HTTP ' . $code : '';

				$len_header = wp_remote_retrieve_header( $response, 'content-length' );
				if ( is_numeric( $len_header ) && (int) $len_header > 0 ) {
					$resp_bytes = (int) $len_header;
				} elseif ( isset( $response['body'] ) && is_string( $response['body'] ) ) {
					$resp_bytes = strlen( $response['body'] );
				}
			}

			$context = ContextDetector::detect();
			$matched = $this->repository->find_rule( $endpoint['host'], $endpoint['path'] );
			$meta    = $this->extract_request_meta( $args );

			$this->repository->queue_event(
				$endpoint,
				$method,
				$context,
				$status_label,
				$error_code,
				$elapsed_ms,
				$resp_bytes,
				false,
				$is_error,
				$meta,
				$matched['sig'] ?? null
			);
		} finally {
			$this->in_hook = false;
		}
	}

	/**
	 * Checks whether the URL belongs to this plugin's own GitHub repository.
	 *
	 * @param mixed $url Raw request URL.
	 */
	private static function is_self_update_url( $url ): bool {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		$lower = strtolower( trim( $url ) );
		foreach ( self::SELF_URL_PREFIXES as $prefix ) {
			if ( str_starts_with( $lower, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $args HTTP request args.
	 */
	private function should_intercept( string $req_key, string $url, array $args ): bool {
		if ( array_key_exists( $req_key, $this->decision_cache ) ) {
			return $this->decision_cache[ $req_key ];
		}

		$decision                           = (bool) apply_filters( 'srm_should_intercept', true, $url, $args );
		$this->decision_cache[ $req_key ] = $decision;

		return $decision;
	}

	/**
	 * @param array<string, mixed> $args Request args.
	 * @return array<string, mixed>
	 */
	private function extract_request_meta( array $args ): array {
		$blocking    = ( $args['blocking'] ?? true ) !== false;
		$req_timeout = isset( $args['timeout'] ) ? max( 0, min( 600, (int) round( (float) $args['timeout'] ) ) ) : 5;
		$meta        = array(
			'is_blocking' => $blocking ? 1 : 0,
			'req_timeout' => $req_timeout,
			'redirection' => isset( $args['redirection'] ) ? (int) $args['redirection'] : 5,
			'sslverify'   => ( $args['sslverify'] ?? true ) !== false,
		);

		if ( isset( $args['user-agent'] ) && is_string( $args['user-agent'] ) ) {
			$meta['user_agent'] = UrlNormalizer::substr( $args['user-agent'], 90 );
		}

		if ( ! empty( $args['body'] ) ) {
			if ( is_array( $args['body'] ) ) {
				$keys = array();
				foreach ( array_keys( $args['body'] ) as $k ) {
					$clean = preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) $k );
					if ( is_string( $clean ) && '' !== $clean ) {
						$keys[] = UrlNormalizer::substr( $clean, 32 );
					}
					if ( count( $keys ) >= 10 ) {
						break;
					}
				}
				$meta['payload_keys'] = $keys;
			} elseif ( is_string( $args['body'] ) ) {
				$meta['payload_bytes'] = strlen( $args['body'] );
				$trimmed               = ltrim( $args['body'] );
				if ( str_starts_with( $trimmed, '{' ) ) {
					$decoded = json_decode( $args['body'], true );
					if ( is_array( $decoded ) ) {
						$keys = array();
						foreach ( array_keys( $decoded ) as $k ) {
							$clean = preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) $k );
							if ( is_string( $clean ) && '' !== $clean ) {
								$keys[] = UrlNormalizer::substr( $clean, 32 );
							}
							if ( count( $keys ) >= 10 ) {
								break;
							}
						}
						$meta['payload_keys'] = $keys;
					}
				}
			}
		}

		return $meta;
	}

	/**
	 * @return array{code: string, label: string}
	 */
	private function classify_wp_error( string $msg ): array {
		if ( 1 === preg_match( '/cURL error (\d+)/i', $msg, $m ) ) {
			$num = (int) $m[1];
			return array(
				'code'  => 'cURL ' . $num,
				'label' => match ( $num ) {
					6       => 'ERR: DNS (cURL 6)',
					7       => 'ERR: Connect (cURL 7)',
					28      => 'ERR: Timeout (cURL 28)',
					35      => 'ERR: SSL Handshake (cURL 35)',
					52      => 'ERR: Empty Reply (cURL 52)',
					56      => 'ERR: Recv Fail (cURL 56)',
					60      => 'ERR: SSL Cert (cURL 60)',
					default => 'ERR: cURL ' . $num,
				},
			);
		}

		if ( false !== stripos( $msg, 'timed out' ) ) {
			return array(
				'code'  => 'cURL 28',
				'label' => 'ERR: Timeout (cURL 28)',
			);
		}

		return array(
			'code'  => 'ERR',
			'label' => 'ERR: ' . UrlNormalizer::substr( $msg, 55 ),
		);
	}

	private function request_key( string $url, string $method ): string {
		return md5( $url . '|' . $method );
	}

	private function pop_start( string $req_key ): ?float {
		if ( empty( $this->starts[ $req_key ] ) ) {
			return null;
		}

		return array_shift( $this->starts[ $req_key ] );
	}

	private function increment_skip( string $req_key ): void {
		$this->skip_debug[ $req_key ] = ( $this->skip_debug[ $req_key ] ?? 0 ) + 1;
	}
}