<?php
/**
 * Custom table repository with compact non-autoloaded runtime rule cache.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists external request telemetry atomically and serves O(1) rule lookups at runtime.
 */
final class Repository {

	private Settings $settings;

	/**
	 * Compact per-request runtime rule index cache.
	 *
	 * Structure: [ sig => [ 's' => status, 'sc' => scope, 't' => timeout, 'c' => ctx_mask, 'ls' => last_saved, 'r' => refresh_origin ] ]
	 *
	 * @var array<string, array{s: string, sc: string, t: int, c: int, ls: int, r: int}>|null
	 */
	private ?array $index_cache = null;

	/**
	 * Counts how many times each signature executed during the current PHP request (detects N+1 HTTP calls).
	 *
	 * @var array<string, int>
	 */
	private array $req_counts = array();

	/**
	 * Pending newly discovered endpoints queued for shutdown flush.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $new_entries = array();

	/**
	 * Pending delta stat updates for known endpoints queued for shutdown flush.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $deltas = array();

	/**
	 * Pending origin refreshes queued for shutdown flush.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $origin_updates = array();

	private bool $shutdown_hooked = false;

	private bool $shutdown_done = false;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Loads the compact rule index from a non-autoloaded option (rebuilt if missing).
	 *
	 * @param bool $force_fresh Bypass in-memory cache when true.
	 * @return array<string, array{s: string, sc: string, t: int, c: int, ls: int, r: int}>
	 */
	public function get_rule_index( bool $force_fresh = false ): array {
		if ( ! $force_fresh && null !== $this->index_cache ) {
			return $this->index_cache;
		}

		$cached = get_option( SRM_OPTION_RULE_INDEX, false );
		if ( is_array( $cached ) ) {
			$this->index_cache = $cached;

			return $this->index_cache;
		}

		return $this->rebuild_rule_index();
	}

	/**
	 * Rebuilds the compact runtime rule index straight from the authoritative DB table.
	 *
	 * @return array<string, array{s: string, sc: string, t: int, c: int, ls: int, r: int}>
	 */
	public function rebuild_rule_index(): array {
		global $wpdb;

		$table = Schema::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results(
			"SELECT signature, status, scope, timeout_sec, contexts_mask, last_saved, refresh_origin FROM `{$table}`",
			ARRAY_A
		);

		$index = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$sig = (string) ( $row['signature'] ?? '' );
				if ( '' === $sig ) {
					continue;
				}
				$index[ $sig ] = array(
					's'  => (string) ( $row['status'] ?? 'allow' ),
					'sc' => (string) ( $row['scope'] ?? 'all' ),
					't'  => max( 1, min( 15, (int) ( $row['timeout_sec'] ?? 2 ) ) ),
					'c'  => (int) ( $row['contexts_mask'] ?? 0 ),
					'ls' => (int) ( $row['last_saved'] ?? 0 ),
					'r'  => (int) ( $row['refresh_origin'] ?? 0 ),
				);
			}
		}

		if ( false === get_option( SRM_OPTION_RULE_INDEX, false ) ) {
			add_option( SRM_OPTION_RULE_INDEX, $index, '', false );
		} else {
			update_option( SRM_OPTION_RULE_INDEX, $index, false );
		}

		$this->index_cache = $index;

		return $index;
	}

	/**
	 * Finds the matching rule (exact path first, then prefix wildcards like /api/v1/*, then *).
	 *
	 * @return array{sig: string, rule: array{s: string, sc: string, t: int, c: int, ls: int, r: int}}|null
	 */
	public function find_rule( string $host, string $path ): ?array {
		$index     = $this->get_rule_index();
		$exact_sig = UrlNormalizer::signature( $host, $path );

		if ( isset( $index[ $exact_sig ] ) ) {
			return array(
				'sig'  => $exact_sig,
				'rule' => $index[ $exact_sig ],
			);
		}

		foreach ( UrlNormalizer::wildcard_candidates( $path ) as $pattern ) {
			$wild_sig = UrlNormalizer::signature( $host, $pattern );
			if ( isset( $index[ $wild_sig ] ) ) {
				return array(
					'sig'  => $wild_sig,
					'rule' => $index[ $wild_sig ],
				);
			}
		}

		return null;
	}

	/**
	 * Queues a request discovery, origin refresh, or throttled stat delta in memory.
	 *
	 * @param array{host: string, path: string, sig: string, sample_url: string} $endpoint     Endpoint metadata.
	 * @param array<string, mixed>                                               $request_meta Non-sensitive transport metadata.
	 */
	public function queue_event(
		array $endpoint,
		string $method,
		string $context,
		string $status_label,
		string $error_code,
		int $time_ms,
		int $resp_bytes,
		bool $is_blocked,
		bool $is_error,
		array $request_meta = array(),
		?string $matched_sig = null
	): void {
		$settings = $this->settings->get();
		$index    = $this->get_rule_index();
		$now      = time();
		$ctx_bit  = ContextDetector::to_bit( $context );
		$is_admin = in_array( $context, array( 'admin', 'admin_ajax' ), true );

		$sig = null;
		if ( null !== $matched_sig && isset( $index[ $matched_sig ] ) ) {
			$sig = $matched_sig;
		} elseif ( isset( $index[ $endpoint['sig'] ] ) ) {
			$sig = $endpoint['sig'];
		}

		$count_key                      = $sig ?? $endpoint['sig'];
		$this->req_counts[ $count_key ] = ( $this->req_counts[ $count_key ] ?? 0 ) + 1;
		$per_req_count                  = $this->req_counts[ $count_key ];

		$is_blocking = isset( $request_meta['is_blocking'] ) ? (int) $request_meta['is_blocking'] : 1;
		$req_timeout = isset( $request_meta['req_timeout'] ) ? (int) $request_meta['req_timeout'] : 0;

		// Handle newly discovered endpoint.
		if ( null === $sig ) {
			if ( empty( $settings['learning'] ) ) {
				return;
			}

			$new_sig = $endpoint['sig'];
			if ( isset( $this->new_entries[ $new_sig ] ) ) {
				$entry                  =& $this->new_entries[ $new_sig ];
				$entry['contexts_mask'] |= $ctx_bit;
				$entry['hits']++;
				$entry['max_per_req'] = max( (int) $entry['max_per_req'], $per_req_count );
				if ( $is_blocked ) {
					$entry['blocked_hits']++;
				} else {
					$entry['timed_hits']++;
					$entry['time_total_ms'] += $time_ms;
				}
				if ( $is_error ) {
					$entry['error_hits']++;
				}
				if ( $resp_bytes > 0 ) {
					$entry['resp_bytes'] = $resp_bytes;
				}
				if ( '' !== $error_code ) {
					$entry['last_error_code'] = UrlNormalizer::substr( $error_code, 32 );
				}
				$entry['last_status']  = UrlNormalizer::substr( $status_label, 80 );
				$entry['last_time_ms'] = $time_ms;
				$entry['max_time_ms']  = max( (int) $entry['max_time_ms'], $time_ms );
				$entry['req_timeout']  = max( (int) $entry['req_timeout'], $req_timeout );
				$entry['last_seen']    = $now;
				$this->schedule_flush();
				return;
			}

			if ( ( count( $index ) + count( $this->new_entries ) ) >= (int) $settings['max_entries'] ) {
				return;
			}

			$origin = OriginResolver::resolve( $request_meta );

			$this->new_entries[ $new_sig ] = array(
				'signature'       => $new_sig,
				'host'            => $endpoint['host'],
				'path'            => $endpoint['path'],
				'sample_url'      => $endpoint['sample_url'],
				'method'          => UrlNormalizer::substr( $method, 12 ),
				'contexts_mask'   => $ctx_bit,
				'component_type'  => $origin['component_type'],
				'component_slug'  => $origin['component_slug'],
				'origin_file'     => $origin['origin_file'],
				'origin_line'     => $origin['origin_line'],
				'caller'          => $origin['caller'],
				'hook_name'       => $origin['hook_name'],
				'trigger_key'     => $origin['trigger_key'],
				'origin_trace'    => wp_json_encode( $origin['origin_trace'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'origin_meta'     => wp_json_encode( $origin['origin_meta'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'is_blocking'     => $is_blocking,
				'req_timeout'     => $req_timeout,
				'hits'            => 1,
				'blocked_hits'    => $is_blocked ? 1 : 0,
				'error_hits'      => $is_error ? 1 : 0,
				'timed_hits'      => $is_blocked ? 0 : 1,
				'time_total_ms'   => $is_blocked ? 0 : $time_ms,
				'max_per_req'     => $per_req_count,
				'resp_bytes'      => $resp_bytes,
				'last_error_code' => UrlNormalizer::substr( $error_code, 32 ),
				'last_status'     => UrlNormalizer::substr( $status_label, 80 ),
				'last_time_ms'    => $time_ms,
				'avg_time_ms'     => $is_blocked ? 0 : $time_ms,
				'max_time_ms'     => $time_ms,
				'first_seen'      => $now,
				'last_seen'       => $now,
				'last_saved'      => $now,
			);

			// Add to in-memory cache so subsequent calls in this same request aggregate cleanly.
			$this->index_cache[ $new_sig ] = array(
				's'  => 'allow',
				'sc' => 'all',
				't'  => 2,
				'c'  => $ctx_bit,
				'ls' => $now,
				'r'  => 0,
			);

			/**
			 * Fires when a new outbound external endpoint is discovered during a request.
			 *
			 * @param array<string, mixed> $entry Discovered endpoint row data.
			 */
			do_action( 'srm_new_request_discovered', $this->new_entries[ $new_sig ] );

			$this->schedule_flush();
			return;
		}

		$rule          = $index[ $sig ];
		$need_origin   = ( 1 === (int) ( $rule['r'] ?? 0 ) ) && ! isset( $this->origin_updates[ $sig ] );
		$new_ctx       = ( ( $rule['c'] & $ctx_bit ) !== $ctx_bit );
		$last_saved    = (int) ( $rule['ls'] ?? 0 );
		$throttle      = max( 30, (int) $settings['throttle_seconds'] );
		$elapsed_since = $now - $last_saved;

		// Re-inspect origin immediately when requested by the administrator.
		if ( $need_origin ) {
			$origin                       = OriginResolver::resolve( $request_meta );
			$this->origin_updates[ $sig ] = array(
				'component_type' => $origin['component_type'],
				'component_slug' => $origin['component_slug'],
				'origin_file'    => $origin['origin_file'],
				'origin_line'    => $origin['origin_line'],
				'caller'         => $origin['caller'],
				'hook_name'      => $origin['hook_name'],
				'trigger_key'    => $origin['trigger_key'],
				'origin_trace'   => wp_json_encode( $origin['origin_trace'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'origin_meta'    => wp_json_encode( $origin['origin_meta'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'is_blocking'    => $is_blocking,
				'req_timeout'    => $req_timeout,
				'sample_url'     => $endpoint['sample_url'],
				'method'         => UrlNormalizer::substr( $method, 12 ),
			);
			$this->index_cache[ $sig ]['r'] = 0;
		}

		$need_flush = $need_origin
			|| $new_ctx
			|| ( $per_req_count >= 2 )
			|| ( $is_blocked && $is_admin )
			|| ( $is_error && $elapsed_since >= 30 )
			|| ( $elapsed_since >= ( $is_admin ? 30 : $throttle ) );

		if ( ! $need_flush ) {
			return;
		}

		if ( ! isset( $this->deltas[ $sig ] ) ) {
			$this->deltas[ $sig ] = array(
				'hits'            => 0,
				'blocked_hits'    => 0,
				'error_hits'      => 0,
				'timed_hits'      => 0,
				'time_total_ms'   => 0,
				'contexts_mask'   => 0,
				'max_per_req'     => $per_req_count,
				'resp_bytes'      => $resp_bytes,
				'is_blocking'     => $is_blocking,
				'req_timeout'     => $req_timeout,
				'last_error_code' => UrlNormalizer::substr( $error_code, 32 ),
				'last_status'     => UrlNormalizer::substr( $status_label, 80 ),
				'last_time_ms'    => $time_ms,
				'max_time_ms'     => $time_ms,
				'last_seen'       => $now,
				'sample_url'      => $endpoint['sample_url'],
				'method'          => UrlNormalizer::substr( $method, 12 ),
			);
		}

		$delta                  =& $this->deltas[ $sig ];
		$delta['hits']++;
		$delta['contexts_mask'] |= $ctx_bit;
		$delta['max_per_req']    = max( (int) $delta['max_per_req'], $per_req_count );
		$delta['req_timeout']    = max( (int) $delta['req_timeout'], $req_timeout );
		$delta['is_blocking']    = $is_blocking;

		if ( $is_blocked ) {
			$delta['blocked_hits']++;
		} else {
			$delta['timed_hits']++;
			$delta['time_total_ms'] += $time_ms;
		}

		if ( $is_error ) {
			$delta['error_hits']++;
		}

		if ( $resp_bytes > 0 ) {
			$delta['resp_bytes'] = $resp_bytes;
		}

		$delta['last_error_code'] = UrlNormalizer::substr( $error_code, 32 );
		$delta['last_status']     = UrlNormalizer::substr( $status_label, 80 );
		$delta['last_time_ms']    = $time_ms;
		$delta['max_time_ms']     = max( (int) $delta['max_time_ms'], $time_ms );
		$delta['last_seen']       = $now;

		$this->schedule_flush();
	}

	/**
	 * Flushes queued new entries, origin updates, and atomic stat deltas on shutdown.
	 */
	public function flush(): void {
		$this->shutdown_done = true;

		if ( array() === $this->new_entries && array() === $this->deltas && array() === $this->origin_updates ) {
			return;
		}

		global $wpdb;

		$table       = Schema::table_name();
		$now         = time();
		$max_entries = (int) $this->settings->get()['max_entries'];
		$rebuild     = false;
		$touch_index = false;

		$new_entries    = $this->new_entries;
		$deltas         = $this->deltas;
		$origin_updates = $this->origin_updates;

		$this->new_entries    = array();
		$this->deltas         = array();
		$this->origin_updates = array();

		// 1. Insert brand new endpoints while honoring max_entries.
		if ( array() !== $new_entries ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$current_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );

			foreach ( $new_entries as $entry ) {
				if ( $current_count >= $max_entries ) {
					break;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$sql = $wpdb->prepare(
					"INSERT IGNORE INTO `{$table}` (
						signature, host, path, sample_url, method, contexts_mask,
						component_type, component_slug, origin_file, origin_line, caller, hook_name, trigger_key, origin_trace, origin_meta,
						status, scope, timeout_sec, is_blocking, req_timeout, is_manual, is_new, refresh_origin, note,
						hits, blocked_hits, error_hits, timed_hits, time_total_ms, max_per_req, resp_bytes,
						last_error_code, last_status, last_time_ms, avg_time_ms, max_time_ms,
						first_seen, last_seen, last_saved
					) VALUES (
						%s, %s, %s, %s, %s, %d,
						%s, %s, %s, %d, %s, %s, %s, %s, %s,
						'allow', 'all', 2, %d, %d, 0, 1, 0, '',
						%d, %d, %d, %d, %d, %d, %d,
						%s, %s, %d, %d, %d,
						%d, %d, %d
					)",
					$entry['signature'],
					$entry['host'],
					$entry['path'],
					$entry['sample_url'],
					$entry['method'],
					$entry['contexts_mask'],
					$entry['component_type'],
					$entry['component_slug'],
					$entry['origin_file'],
					$entry['origin_line'],
					$entry['caller'],
					$entry['hook_name'],
					$entry['trigger_key'],
					is_string( $entry['origin_trace'] ) ? $entry['origin_trace'] : '[]',
					is_string( $entry['origin_meta'] ) ? $entry['origin_meta'] : '{}',
					$entry['is_blocking'],
					$entry['req_timeout'],
					$entry['hits'],
					$entry['blocked_hits'],
					$entry['error_hits'],
					$entry['timed_hits'],
					$entry['time_total_ms'],
					$entry['max_per_req'],
					$entry['resp_bytes'],
					$entry['last_error_code'],
					$entry['last_status'],
					$entry['last_time_ms'],
					$entry['avg_time_ms'],
					$entry['max_time_ms'],
					$entry['first_seen'],
					$entry['last_seen'],
					$entry['last_saved']
				);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				if ( $wpdb->query( $sql ) ) {
					$current_count++;
					$rebuild = true;
				}
			}
		}

		// 2. Apply atomic stat deltas without overwriting admin rule decisions.
		$cached_option = null;
		foreach ( $deltas as $sig => $d ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$sql = $wpdb->prepare(
				"UPDATE `{$table}` SET
					avg_time_ms = IF((timed_hits + %d) > 0, ROUND((time_total_ms + %d) / (timed_hits + %d)), 0),
					hits = hits + %d,
					blocked_hits = blocked_hits + %d,
					error_hits = error_hits + %d,
					timed_hits = timed_hits + %d,
					time_total_ms = time_total_ms + %d,
					max_per_req = GREATEST(max_per_req, %d),
					resp_bytes = IF(%d > 0, %d, resp_bytes),
					is_blocking = %d,
					req_timeout = GREATEST(req_timeout, %d),
					contexts_mask = contexts_mask | %d,
					last_error_code = %s,
					last_status = %s,
					last_time_ms = %d,
					max_time_ms = GREATEST(max_time_ms, %d),
					last_seen = %d,
					last_saved = %d,
					sample_url = IF(sample_url = '', %s, sample_url),
					method = IF(method = '' OR method = 'ANY', %s, method)
				WHERE signature = %s",
				$d['timed_hits'],
				$d['time_total_ms'],
				$d['timed_hits'],
				$d['hits'],
				$d['blocked_hits'],
				$d['error_hits'],
				$d['timed_hits'],
				$d['time_total_ms'],
				$d['max_per_req'],
				$d['resp_bytes'],
				$d['resp_bytes'],
				$d['is_blocking'],
				$d['req_timeout'],
				$d['contexts_mask'],
				$d['last_error_code'],
				$d['last_status'],
				$d['last_time_ms'],
				$d['max_time_ms'],
				$d['last_seen'],
				$now,
				$d['sample_url'],
				$d['method'],
				$sig
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $sql );

			// Patch only metadata fields in rule index instead of full table rebuild.
			if ( ! $rebuild ) {
				if ( null === $cached_option ) {
					$raw           = get_option( SRM_OPTION_RULE_INDEX, false );
					$cached_option = is_array( $raw ) ? $raw : null;
				}
				if ( is_array( $cached_option ) && isset( $cached_option[ $sig ] ) ) {
					$cached_option[ $sig ]['c']  = (int) $cached_option[ $sig ]['c'] | (int) $d['contexts_mask'];
					$cached_option[ $sig ]['ls'] = $now;
					$touch_index                 = true;
				} else {
					$rebuild = true;
				}
			}
		}

		// 3. Persist refreshed origin snapshots requested by the administrator.
		foreach ( $origin_updates as $sig => $orig ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$sql = $wpdb->prepare(
				"UPDATE `{$table}` SET
					component_type = %s,
					component_slug = %s,
					origin_file = %s,
					origin_line = %d,
					caller = %s,
					hook_name = %s,
					trigger_key = %s,
					origin_trace = %s,
					origin_meta = %s,
					is_blocking = %d,
					req_timeout = GREATEST(req_timeout, %d),
					sample_url = IF(%s != '', %s, sample_url),
					method = IF(method = 'ANY' OR method = '', %s, method),
					refresh_origin = 0
				WHERE signature = %s",
				$orig['component_type'],
				$orig['component_slug'],
				$orig['origin_file'],
				$orig['origin_line'],
				$orig['caller'],
				$orig['hook_name'],
				$orig['trigger_key'],
				is_string( $orig['origin_trace'] ) ? $orig['origin_trace'] : '[]',
				is_string( $orig['origin_meta'] ) ? $orig['origin_meta'] : '{}',
				$orig['is_blocking'],
				$orig['req_timeout'],
				$orig['sample_url'],
				$orig['sample_url'],
				$orig['method'],
				$sig
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $sql );
			$rebuild = true;
		}

		if ( $rebuild ) {
			$this->rebuild_rule_index();
		} elseif ( $touch_index && is_array( $cached_option ) ) {
			update_option( SRM_OPTION_RULE_INDEX, $cached_option, false );
			$this->index_cache = $cached_option;
		}
	}

	/**
	 * Queries records with filtering, sorting, and pagination for the admin screen.
	 *
	 * @param array{
	 *     search?: string,
	 *     status?: string,
	 *     ctx?: string,
	 *     risk?: string,
	 *     type?: string,
	 *     comp?: string,
	 *     sort?: string,
	 *     paged?: int,
	 *     per_page?: int
	 * } $args Query parameters.
	 * @return array{items: list<array<string, mixed>>, total: int, total_pages: int, paged: int}
	 */
	public function query_requests( array $args ): array {
		global $wpdb;

		$table    = Schema::table_name();
		$slow_ms  = (int) $this->settings->get()['slow_ms'];
		$where    = array( '1=1' );
		$params   = array();
		$per_page = max( 5, min( 200, (int) ( $args['per_page'] ?? 25 ) ) );
		$paged    = max( 1, (int) ( $args['paged'] ?? 1 ) );

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(host LIKE %s OR path LIKE %s OR component_slug LIKE %s OR caller LIKE %s OR origin_file LIKE %s OR hook_name LIKE %s OR trigger_key LIKE %s OR last_error_code LIKE %s OR note LIKE %s)';
			$params  = array_merge( $params, array( $like, $like, $like, $like, $like, $like, $like, $like, $like ) );
		}

		$status = (string) ( $args['status'] ?? '' );
		if ( 'new' === $status ) {
			$where[] = 'is_new = 1';
		} elseif ( 'issues' === $status ) {
			$where[]  = '(error_hits > 0 OR max_time_ms >= %d)';
			$params[] = $slow_ms;
		} elseif ( 'managed' === $status ) {
			$where[] = "status IN ('block', 'timeout')";
		} elseif ( 'burst' === $status ) {
			$where[] = 'max_per_req >= 3';
		} elseif ( 'nonblocking' === $status ) {
			$where[] = 'is_blocking = 0';
		} elseif ( in_array( $status, array( 'allow', 'block', 'timeout' ), true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$ctx_mask = ContextDetector::filter_group_mask( (string) ( $args['ctx'] ?? '' ) );
		if ( $ctx_mask > 0 ) {
			$where[]  = '(contexts_mask & %d) > 0';
			$params[] = $ctx_mask;
		}

		$comp_type = (string) ( $args['type'] ?? '' );
		if ( '' !== $comp_type ) {
			$where[]  = 'component_type = %s';
			$params[] = $comp_type;
		}

		// Supports exact "type:slug" filtering (and falls back to legacy slug-only query param).
		$comp = trim( (string) ( $args['comp'] ?? '' ) );
		if ( '' !== $comp ) {
			if ( str_contains( $comp, ':' ) ) {
				list( $c_type, $c_slug ) = explode( ':', $comp, 2 );
				$where[]                 = '(component_type = %s AND component_slug = %s)';
				$params[]                = sanitize_key( $c_type );
				$params[]                = $c_slug;
			} else {
				$where[]  = 'component_slug = %s';
				$params[] = $comp;
			}
		}

		$order_by = match ( (string) ( $args['sort'] ?? 'default' ) ) {
			'hits_desc'    => 'hits DESC, last_seen DESC, id DESC',
			'slowest_avg'  => 'avg_time_ms DESC, max_time_ms DESC, id DESC',
			'slowest_max'  => 'max_time_ms DESC, avg_time_ms DESC, id DESC',
			'errors_desc'  => 'error_hits DESC, last_seen DESC, id DESC',
			'blocked_desc' => 'blocked_hits DESC, last_seen DESC, id DESC',
			'burst_desc'   => 'max_per_req DESC, hits DESC, id DESC',
			'host_asc'     => 'host ASC, path ASC, id DESC',
			'newest'       => 'last_seen DESC, id DESC',
			default        => 'is_new DESC, last_seen DESC, id DESC',
		};

		$where_sql = implode( ' AND ', $where );
		$risk      = (string) ( $args['risk'] ?? '' );

		// When risk filter is active, evaluate dynamic HintEngine results in PHP.
		if ( '' !== $risk ) {
			$sql = "SELECT * FROM `{$table}` WHERE {$where_sql} ORDER BY {$order_by} LIMIT 2000";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$rows = array() !== $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );

			$filtered = array();
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$hint = HintEngine::explain( $row );
					if ( $hint['risk'] === $risk ) {
						$row['_hint'] = $hint;
						$filtered[]   = $row;
					}
				}
			}

			$total       = count( $filtered );
			$total_pages = max( 1, (int) ceil( $total / $per_page ) );
			$paged       = min( $paged, $total_pages );
			$items       = array_slice( $filtered, ( $paged - 1 ) * $per_page, $per_page );

			return array(
				'items'       => $items,
				'total'       => $total,
				'total_pages' => $total_pages,
				'paged'       => $paged,
			);
		}

		// Standard SQL pagination when risk filter is unused.
		$count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where_sql}";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) ( array() !== $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );

		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		$paged       = min( $paged, $total_pages );
		$offset      = ( $paged - 1 ) * $per_page;

		$list_params = array_merge( $params, array( $per_page, $offset ) );
		$list_sql    = "SELECT * FROM `{$table}` WHERE {$where_sql} ORDER BY {$order_by} LIMIT %d OFFSET %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ), ARRAY_A );
		$items = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$row['_hint'] = HintEngine::explain( $row );
				$items[]      = $row;
			}
		}

		return array(
			'items'       => $items,
			'total'       => $total,
			'total_pages' => $total_pages,
			'paged'       => $paged,
		);
	}

	/**
	 * Computes aggregate KPI counters in a single SQL query.
	 *
	 * @return array{total: int, new: int, allow: int, blocked: int, timeout: int, issues: int, burst: int}
	 */
	public function get_summary(): array {
		global $wpdb;

		$table   = Schema::table_name();
		$slow_ms = (int) $this->settings->get()['slow_ms'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = $wpdb->prepare(
			"SELECT
				COUNT(*) AS total,
				COALESCE(SUM(CASE WHEN is_new = 1 THEN 1 ELSE 0 END), 0) AS new_count,
				COALESCE(SUM(CASE WHEN status = 'allow' THEN 1 ELSE 0 END), 0) AS allow_count,
				COALESCE(SUM(CASE WHEN status = 'block' THEN 1 ELSE 0 END), 0) AS block_count,
				COALESCE(SUM(CASE WHEN status = 'timeout' THEN 1 ELSE 0 END), 0) AS timeout_count,
				COALESCE(SUM(CASE WHEN error_hits > 0 OR max_time_ms >= %d THEN 1 ELSE 0 END), 0) AS issue_count,
				COALESCE(SUM(CASE WHEN max_per_req >= 3 THEN 1 ELSE 0 END), 0) AS burst_count
			FROM `{$table}`",
			$slow_ms
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$row = $wpdb->get_row( $sql, ARRAY_A );

		return array(
			'total'   => (int) ( $row['total'] ?? 0 ),
			'new'     => (int) ( $row['new_count'] ?? 0 ),
			'allow'   => (int) ( $row['allow_count'] ?? 0 ),
			'blocked' => (int) ( $row['block_count'] ?? 0 ),
			'timeout' => (int) ( $row['timeout_count'] ?? 0 ),
			'issues'  => (int) ( $row['issue_count'] ?? 0 ),
			'burst'   => (int) ( $row['burst_count'] ?? 0 ),
		);
	}

	/**
	 * Counts legacy internal/loopback rows saved before internal-host exclusion was enabled.
	 */
	public function count_internal_rows(): int {
		return count( $this->find_internal_signatures() );
	}

	/**
	 * Deletes legacy internal/loopback rows and rebuilds the rule index.
	 */
	public function delete_internal_rows(): int {
		global $wpdb;

		$sigs = $this->find_internal_signatures();
		if ( array() === $sigs ) {
			return 0;
		}

		$table        = Schema::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $sigs ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql          = $wpdb->prepare( "DELETE FROM `{$table}` WHERE signature IN ({$placeholders})", $sigs );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$deleted      = (int) $wpdb->query( $sql );

		$this->rebuild_rule_index();

		return $deleted;
	}

	/**
	 * Returns distinct (component_type, component_slug) pairs for filter dropdowns.
	 *
	 * @return list<array{component_type: string, component_slug: string}>
	 */
	public function get_distinct_components(): array {
		global $wpdb;

		$table = Schema::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results(
			"SELECT DISTINCT component_type, component_slug FROM `{$table}` WHERE component_slug != '' ORDER BY component_type ASC, component_slug ASC",
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Bulk-saves rule decisions submitted from the current admin page.
	 *
	 * Safely preserves any omitted fields (e.g. if a column was hidden).
	 *
	 * @param array<string, array<string, mixed>> $rules Rules keyed by signature.
	 */
	public function save_rules( array $rules ): void {
		global $wpdb;

		$table = Schema::table_name();
		foreach ( $rules as $sig => $fields ) {
			if ( ! is_array( $fields ) ) {
				continue;
			}

			$clean_sig = sanitize_key( (string) $sig );
			if ( 32 !== strlen( $clean_sig ) ) {
				continue;
			}

			$data    = array( 'is_new' => 0 );
			$formats = array( '%d' );

			if ( array_key_exists( 'status', $fields ) ) {
				$status    = sanitize_key( (string) $fields['status'] );
				$data['status'] = in_array( $status, array( 'allow', 'block', 'timeout' ), true ) ? $status : 'allow';
				$formats[] = '%s';
			}

			if ( array_key_exists( 'scope', $fields ) ) {
				$scope         = sanitize_key( (string) $fields['scope'] );
				$data['scope'] = in_array( $scope, array( 'all', 'admin', 'frontend', 'cron', 'rest' ), true ) ? $scope : 'all';
				$formats[]     = '%s';
			}

			if ( array_key_exists( 'timeout', $fields ) ) {
				$data['timeout_sec'] = max( 1, min( 15, (int) $fields['timeout'] ) );
				$formats[]           = '%d';
			}

			if ( array_key_exists( 'note', $fields ) ) {
				$data['note'] = UrlNormalizer::substr( sanitize_text_field( (string) $fields['note'] ), 250 );
				$formats[]    = '%s';
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				$data,
				array( 'signature' => $clean_sig ),
				$formats,
				array( '%s' )
			);
		}

		$this->rebuild_rule_index();
	}

	/**
	 * Inserts or updates a manually defined external domain/path rule.
	 */
	public function upsert_manual_rule(
		string $host,
		string $path,
		string $status,
		string $scope,
		int $timeout,
		string $note
	): void {
		global $wpdb;

		$table      = Schema::table_name();
		$sig        = UrlNormalizer::signature( $host, $path );
		$sample_url = 'https://' . $host . ( '*' === $path ? '/' : $path );
		$now        = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = $wpdb->prepare(
			"INSERT INTO `{$table}` (
				signature, host, path, sample_url, method, contexts_mask,
				component_type, component_slug, origin_file, origin_line, caller, hook_name, trigger_key, origin_trace, origin_meta,
				status, scope, timeout_sec, is_manual, is_new, refresh_origin, note,
				last_status, first_seen, last_seen, last_saved
			) VALUES (
				%s, %s, %s, %s, 'ANY', 0,
				'manual', 'manual', '', 0, 'manual_rule', '', 'manual', '[]', '{}',
				%s, %s, %d, 1, 0, 0, %s,
				'MANUAL', %d, %d, %d
			)
			ON DUPLICATE KEY UPDATE
				status = %s,
				scope = %s,
				timeout_sec = %d,
				note = %s,
				is_manual = 1,
				is_new = 0",
			$sig,
			$host,
			$path,
			$sample_url,
			$status,
			$scope,
			$timeout,
			$note,
			$now,
			$now,
			$now,
			$status,
			$scope,
			$timeout,
			$note
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $sql );
		$this->rebuild_rule_index();
	}

	/**
	 * Flags a single endpoint so its full origin trace & cause metadata are recaptured on next hit.
	 */
	public function flag_refresh_origin( string $signature ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Schema::table_name(),
			array( 'refresh_origin' => 1 ),
			array( 'signature' => $signature ),
			array( '%d' ),
			array( '%s' )
		);

		$this->rebuild_rule_index();
	}

	/**
	 * Flags all non-manual endpoints for fresh advanced origin/cause capture on their next execution.
	 */
	public function flag_refresh_all_origins(): void {
		global $wpdb;

		$table = Schema::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE `{$table}` SET refresh_origin = 1 WHERE is_manual = 0" );
		$this->rebuild_rule_index();
	}

	/**
	 * Deletes a single endpoint record by signature.
	 */
	public function delete_by_signature( string $signature ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			Schema::table_name(),
			array( 'signature' => $signature ),
			array( '%s' )
		);

		$this->rebuild_rule_index();
	}

	/**
	 * Marks all newly discovered records as reviewed.
	 */
	public function mark_all_seen(): void {
		global $wpdb;

		$table = Schema::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE `{$table}` SET is_new = 0 WHERE is_new = 1" );
	}

	/**
	 * Resets counters and response timing statistics while preserving rules and origin info.
	 */
	public function reset_stats(): void {
		global $wpdb;

		$table = Schema::table_name();
		$now   = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = $wpdb->prepare(
			"UPDATE `{$table}` SET
				hits = 0,
				blocked_hits = 0,
				error_hits = 0,
				timed_hits = 0,
				time_total_ms = 0,
				max_per_req = 1,
				resp_bytes = 0,
				last_error_code = '',
				last_status = '',
				last_time_ms = 0,
				avg_time_ms = 0,
				max_time_ms = 0,
				last_saved = %d",
			$now
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $sql );
		$this->rebuild_rule_index();
	}

	/**
	 * Deletes all records from the table and resets the runtime rule index.
	 */
	public function clear_all(): void {
		global $wpdb;

		$table = Schema::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE `{$table}`" );
		$this->rebuild_rule_index();
	}

	/**
	 * Returns storage metrics for display on the settings screen only.
	 *
	 * @return array{table_kb: float, index_kb: float, settings_kb: float, rows: int}
	 */
	public function get_storage_metrics(): array {
		global $wpdb;

		$table = Schema::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $table ), ARRAY_A );
		$data   = (int) ( $status['Data_length'] ?? 0 ) + (int) ( $status['Index_length'] ?? 0 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		$rule_index = get_option( SRM_OPTION_RULE_INDEX, array() );

		return array(
			'table_kb'    => round( $data / 1024, 2 ),
			'index_kb'    => round( strlen( maybe_serialize( $rule_index ) ) / 1024, 2 ),
			'settings_kb' => round( $this->settings->get_storage_bytes() / 1024, 2 ),
			'rows'        => $rows,
		);
	}

	/**
	 * Returns signatures of any rows whose host is now considered internal.
	 *
	 * @return list<string>
	 */
	private function find_internal_signatures(): array {
		global $wpdb;

		$table = Schema::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( "SELECT signature, host FROM `{$table}`", ARRAY_A );
		$found = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( UrlNormalizer::is_internal_host( (string) ( $row['host'] ?? '' ) ) ) {
					$found[] = (string) $row['signature'];
				}
			}
		}

		return $found;
	}

	/**
	 * Registers shutdown flush once per request, or flushes immediately if already past shutdown.
	 */
	private function schedule_flush(): void {
		if ( $this->shutdown_done ) {
			$this->flush();
			return;
		}

		if ( $this->shutdown_hooked ) {
			return;
		}

		$this->shutdown_hooked = true;
		add_action( 'shutdown', array( $this, 'flush' ), 99 );
	}
}