<?php
/**
 * Advanced HTTP request origin, trigger, hook chain, and call stack resolver.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Inspects PHP backtrace, active hooks, and execution context only on new or flagged endpoints.
 *
 * Stores language-neutral identifiers so formatting happens lazily in wp-admin
 * with zero filesystem scanning on frontend requests.
 */
final class OriginResolver {

	/**
	 * Cached normalized base directories for fast path classification.
	 *
	 * @var array<string, list<string>>|null
	 */
	private static ?array $base_dirs = null;

	/**
	 * Known WordPress root core files.
	 *
	 * @var list<string>
	 */
	private const CORE_ROOT_FILES = array(
		'index.php',
		'wp-activate.php',
		'wp-blog-header.php',
		'wp-comments-post.php',
		'wp-cron.php',
		'wp-links-opml.php',
		'wp-load.php',
		'wp-login.php',
		'wp-mail.php',
		'wp-settings.php',
		'wp-signup.php',
		'wp-trackback.php',
		'xmlrpc.php',
	);

	/**
	 * Known WordPress drop-in filenames inside WP_CONTENT_DIR.
	 *
	 * @var list<string>
	 */
	private const DROPIN_FILES = array(
		'advanced-cache.php',
		'db.php',
		'db-error.php',
		'fatal-error-handler.php',
		'install.php',
		'maintenance.php',
		'object-cache.php',
		'php-error.php',
		'sunrise.php',
	);

	/**
	 * Functions skipped when walking back toward the true initiator.
	 *
	 * @var list<string>
	 */
	private const SKIP_FUNCTIONS = array(
		'apply_filters',
		'apply_filters_ref_array',
		'apply_filters_deprecated',
		'do_action',
		'do_action_ref_array',
		'do_action_deprecated',
		'call_user_func',
		'call_user_func_array',
		'wp_remote_get',
		'wp_remote_post',
		'wp_remote_head',
		'wp_remote_request',
		'wp_safe_remote_get',
		'wp_safe_remote_post',
		'wp_safe_remote_head',
		'wp_safe_remote_request',
		'_wp_http_get_object',
	);

	/**
	 * Transport and hook wrapper classes skipped during resolution.
	 *
	 * @var list<string>
	 */
	private const SKIP_CLASSES = array(
		'WP_Http',
		'WP_Hook',
		'WpOrg\\Requests\\Requests',
		'Requests',
	);

	/**
	 * Resolves originating component, file, line, caller, hook chain, trigger, and metadata.
	 *
	 * @param array<string, mixed> $request_meta Optional non-sensitive transport metadata (payload keys, blocking, timeout).
	 * @return array{
	 *     component_type: string,
	 *     component_slug: string,
	 *     origin_file: string,
	 *     origin_line: int,
	 *     caller: string,
	 *     hook_name: string,
	 *     trigger_key: string,
	 *     origin_trace: list<array{t: string, s: string, fn: string, f: string, l: int, v?: string}>,
	 *     origin_meta: array<string, mixed>
	 * }
	 */
	public static function resolve( array $request_meta = array() ): array {
		$raw_trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 60 );
		$srm_dirs  = self::normalize_pair( SRM_DIR );
		$frames    = array();

		foreach ( $raw_trace as $frame ) {
			$fn    = isset( $frame['function'] ) ? (string) $frame['function'] : '';
			$class = isset( $frame['class'] ) ? (string) $frame['class'] : '';
			$file  = isset( $frame['file'] ) ? wp_normalize_path( (string) $frame['file'] ) : '';
			$line  = isset( $frame['line'] ) ? (int) $frame['line'] : 0;

			// Skip frames inside this plugin.
			if ( str_starts_with( $class, 'SmartRequestManager\\' ) || self::matches_any_prefix( $file, $srm_dirs ) ) {
				continue;
			}

			// Skip WordPress HTTP transport and hook dispatcher internals.
			if (
				in_array( $fn, self::SKIP_FUNCTIONS, true ) ||
				( '' !== $class && in_array( $class, self::SKIP_CLASSES, true ) ) ||
				self::is_wp_transport_file( $file )
			) {
				continue;
			}

			$classified = self::classify_frame_file( $file, $line );
			$caller     = self::format_caller( $class, (string) ( $frame['type'] ?? '' ), $fn );

			$entry = array(
				't'  => $classified['type'],
				's'  => $classified['slug'],
				'fn' => UrlNormalizer::substr( $caller, 140 ),
				'f'  => UrlNormalizer::substr( $classified['relative_file'], 240 ),
				'l'  => $classified['line'],
			);

			if ( '' !== $classified['vendor'] ) {
				$entry['v'] = $classified['vendor'];
			}

			$frames[] = $entry;

			if ( count( $frames ) >= 12 ) {
				break;
			}
		}

		// Prefer the first non-core, non-unknown frame as primary owner.
		$primary       = null;
		$primary_index = 0;
		foreach ( $frames as $idx => $candidate ) {
			if ( 'core' !== $candidate['t'] && 'unknown' !== $candidate['t'] ) {
				$primary       = $candidate;
				$primary_index = $idx;
				break;
			}
		}

		// If primary is a snippet/vendor inside a plugin, keep primary accurate and inspect initiator.
		if ( null === $primary ) {
			$primary = $frames[0] ?? array(
				't'  => 'unknown',
				's'  => '',
				'fn' => 'unknown',
				'f'  => '',
				'l'  => 0,
			);
		}

		// Look further up the stack for a different component that triggered the primary owner.
		$initiator = null;
		foreach ( $frames as $idx => $candidate ) {
			if ( $idx <= $primary_index ) {
				continue;
			}
			if ( 'core' === $candidate['t'] || 'unknown' === $candidate['t'] ) {
				continue;
			}
			if ( $candidate['t'] !== $primary['t'] || $candidate['s'] !== $primary['s'] ) {
				$initiator = array(
					't'  => $candidate['t'],
					's'  => $candidate['s'],
					'fn' => $candidate['fn'],
					'f'  => $candidate['f'],
					'l'  => $candidate['l'],
				);
				break;
			}
		}

		$hook_chain  = self::detect_hook_chain();
		$hook_name   = '' !== end( $hook_chain ) && is_string( end( $hook_chain ) ) ? end( $hook_chain ) : '';
		$trigger_key = ContextDetector::detect_trigger( $hook_name );

		$meta = array(
			'hooks'       => $hook_chain,
			'vendor'      => $primary['v'] ?? '',
			'direct_diff' => ( $primary_index > 0 && isset( $frames[0] ) && ( $frames[0]['t'] !== $primary['t'] || $frames[0]['s'] !== $primary['s'] ) )
				? array(
					't'  => $frames[0]['t'],
					's'  => $frames[0]['s'],
					'fn' => $frames[0]['fn'],
				)
				: null,
			'initiator'   => $initiator,
		);

		if ( isset( $request_meta['payload_keys'] ) && is_array( $request_meta['payload_keys'] ) && array() !== $request_meta['payload_keys'] ) {
			$meta['payload_keys'] = array_slice( $request_meta['payload_keys'], 0, 10 );
		}
		if ( isset( $request_meta['payload_bytes'] ) && (int) $request_meta['payload_bytes'] > 0 ) {
			$meta['payload_bytes'] = (int) $request_meta['payload_bytes'];
		}
		if ( isset( $request_meta['user_agent'] ) && is_string( $request_meta['user_agent'] ) && '' !== $request_meta['user_agent'] ) {
			$meta['ua'] = UrlNormalizer::substr( $request_meta['user_agent'], 90 );
		}
		if ( isset( $request_meta['redirection'] ) ) {
			$meta['redirection'] = (int) $request_meta['redirection'];
		}
		if ( isset( $request_meta['sslverify'] ) ) {
			$meta['sslverify'] = (bool) $request_meta['sslverify'];
		}

		$result = array(
			'component_type' => $primary['t'],
			'component_slug' => UrlNormalizer::substr( $primary['s'], 120 ),
			'origin_file'    => UrlNormalizer::substr( $primary['f'], 250 ),
			'origin_line'    => max( 0, (int) $primary['l'] ),
			'caller'         => UrlNormalizer::substr( $primary['fn'], 190 ),
			'hook_name'      => UrlNormalizer::substr( $hook_name, 120 ),
			'trigger_key'    => UrlNormalizer::substr( $trigger_key, 140 ),
			'origin_trace'   => $frames,
			'origin_meta'    => $meta,
		);

		/**
		 * Filters resolved origin metadata before persistence.
		 *
		 * @param array<string, mixed> $result Resolved origin details.
		 */
		$filtered = apply_filters( 'srm_origin_resolved', $result );

		return is_array( $filtered ) ? $filtered : $result;
	}

	/**
	 * Classifies a file path into component type, slug, relative path, line, and optional vendor package.
	 *
	 * @return array{type: string, slug: string, relative_file: string, line: int, vendor: string}
	 */
	private static function classify_frame_file( string $file, int $line ): array {
		if ( '' === $file ) {
			return array(
				'type'          => 'unknown',
				'slug'          => '',
				'relative_file' => '',
				'line'          => $line,
				'vendor'        => '',
			);
		}

		// Detect eval()'d code from snippet managers or dynamic PHP evaluation.
		if ( 1 === preg_match( "/^(.*?)\\((\\d+)\\)\\s*:\\s*eval\\(\\)'d code$/", $file, $matches ) ) {
			$enclosing     = wp_normalize_path( $matches[1] );
			$eval_line     = (int) $matches[2];
			$enclosing_rel = self::to_relative_path( $enclosing );
			$host_slug     = self::detect_snippet_host( $enclosing_rel );

			return array(
				'type'          => 'snippet',
				'slug'          => $host_slug,
				'relative_file' => $enclosing_rel . ' (eval)',
				'line'          => $eval_line > 0 ? $eval_line : $line,
				'vendor'        => '',
			);
		}

		$dirs   = self::get_base_dirs();
		$vendor = self::extract_vendor_package( $file );

		// 1. Must-use plugins.
		$rel = self::strip_any_prefix( $file, $dirs['mu_plugin'] );
		if ( null !== $rel ) {
			return array(
				'type'          => 'mu_plugin',
				'slug'          => self::extract_slug( $rel ),
				'relative_file' => self::to_relative_path( $file ),
				'line'          => $line,
				'vendor'        => $vendor,
			);
		}

		// 2. Standard plugins.
		$rel = self::strip_any_prefix( $file, $dirs['plugin'] );
		if ( null !== $rel ) {
			return array(
				'type'          => 'plugin',
				'slug'          => self::extract_slug( $rel ),
				'relative_file' => self::to_relative_path( $file ),
				'line'          => $line,
				'vendor'        => $vendor,
			);
		}

		// 3. Child theme (checked before parent theme).
		if ( array() !== $dirs['child_theme'] ) {
			$rel = self::strip_any_prefix( $file, $dirs['child_theme'] );
			if ( null !== $rel ) {
				return array(
					'type'          => 'child_theme',
					'slug'          => (string) get_stylesheet(),
					'relative_file' => self::to_relative_path( $file ),
					'line'          => $line,
					'vendor'        => $vendor,
				);
			}
		}

		// 4. Parent theme.
		$rel = self::strip_any_prefix( $file, $dirs['parent_theme'] );
		if ( null !== $rel ) {
			return array(
				'type'          => 'parent_theme',
				'slug'          => (string) get_template(),
				'relative_file' => self::to_relative_path( $file ),
				'line'          => $line,
				'vendor'        => $vendor,
			);
		}

		// 5. Drop-ins in wp-content root.
		$rel = self::strip_any_prefix( $file, $dirs['wp_content'] );
		if ( null !== $rel ) {
			if ( ! str_contains( $rel, '/' ) && in_array( $rel, self::DROPIN_FILES, true ) ) {
				return array(
					'type'          => 'dropin',
					'slug'          => $rel,
					'relative_file' => self::to_relative_path( $file ),
					'line'          => $line,
					'vendor'        => $vendor,
				);
			}

			return array(
				'type'          => 'custom',
				'slug'          => self::extract_slug( $rel ),
				'relative_file' => self::to_relative_path( $file ),
				'line'          => $line,
				'vendor'        => $vendor,
			);
		}

		// 6. WordPress core directories (wp-admin, wp-includes).
		$rel_admin = self::strip_any_prefix( $file, $dirs['wp_admin'] );
		if ( null !== $rel_admin ) {
			return array(
				'type'          => 'core',
				'slug'          => self::detect_core_subsystem( 'wp-admin/' . $rel_admin ),
				'relative_file' => 'wp-admin/' . $rel_admin,
				'line'          => $line,
				'vendor'        => '',
			);
		}

		$rel_inc = self::strip_any_prefix( $file, $dirs['wp_includes'] );
		if ( null !== $rel_inc ) {
			return array(
				'type'          => 'core',
				'slug'          => self::detect_core_subsystem( 'wp-includes/' . $rel_inc ),
				'relative_file' => 'wp-includes/' . $rel_inc,
				'line'          => $line,
				'vendor'        => '',
			);
		}

		// 7. Root WordPress files vs custom scripts inside ABSPATH.
		$rel_abs = self::strip_any_prefix( $file, $dirs['abspath'] );
		if ( null !== $rel_abs ) {
			if ( ! str_contains( $rel_abs, '/' ) && in_array( $rel_abs, self::CORE_ROOT_FILES, true ) ) {
				return array(
					'type'          => 'core',
					'slug'          => self::detect_core_subsystem( $rel_abs ),
					'relative_file' => $rel_abs,
					'line'          => $line,
					'vendor'        => '',
				);
			}

			return array(
				'type'          => 'custom',
				'slug'          => self::extract_slug( $rel_abs ),
				'relative_file' => $rel_abs,
				'line'          => $line,
				'vendor'        => $vendor,
			);
		}

		return array(
			'type'          => 'custom',
			'slug'          => basename( $file ),
			'relative_file' => basename( $file ),
			'line'          => $line,
			'vendor'        => $vendor,
		);
	}

	/**
	 * Extracts composer vendor package name if the file resides inside a /vendor/ directory.
	 */
	private static function extract_vendor_package( string $file ): string {
		if ( 1 === preg_match( '#/vendor/([^/]+/[^/]+)/#', $file, $m ) ) {
			return UrlNormalizer::substr( $m[1], 60 );
		}

		if ( str_contains( $file, '/action-scheduler/' ) ) {
			return 'action-scheduler';
		}

		return '';
	}

	/**
	 * Maps known WordPress core relative paths to concise subsystem keys.
	 */
	private static function detect_core_subsystem( string $relative_path ): string {
		$lower = strtolower( $relative_path );

		return match ( true ) {
			str_contains( $lower, 'update.php' ) || str_contains( $lower, 'upgrader' )           => 'updates',
			str_contains( $lower, 'cron.php' )                                                   => 'cron',
			str_contains( $lower, 'site-health' )                                                => 'site-health',
			str_contains( $lower, 'rest-api' )                                                   => 'rest-api',
			str_contains( $lower, 'dashboard.php' )                                              => 'dashboard',
			str_contains( $lower, 'feed' )                                                       => 'feed',
			str_contains( $lower, 'oembed' )                                                     => 'oembed',
			str_contains( $lower, 'plugin-install.php' ) || str_contains( $lower, 'plugin.php' ) => 'plugins',
			str_contains( $lower, 'theme-install.php' ) || str_contains( $lower, 'theme.php' )   => 'themes',
			str_contains( $lower, 'translation' ) || str_contains( $lower, 'l10n' )              => 'translations',
			str_contains( $lower, 'block' ) || str_contains( $lower, 'pattern' )                 => 'block-editor',
			str_contains( $lower, 'ai-client' ) || str_contains( $lower, 'connectors' )          => 'ai',
			str_contains( $lower, 'http' )                                                       => 'http',
			default                                                                              => 'core',
		};
	}

	/**
	 * Identifies snippet manager plugins from the enclosing eval file path.
	 */
	private static function detect_snippet_host( string $relative_file ): string {
		$lower = strtolower( $relative_file );

		return match ( true ) {
			str_contains( $lower, 'insert-headers-and-footers' ) || str_contains( $lower, 'wpcode' ) => 'wpcode',
			str_contains( $lower, 'code-snippets' )                                                  => 'code-snippets',
			str_contains( $lower, 'fluent-snippets' )                                                => 'fluent-snippets',
			str_contains( $lower, 'insert-php' ) || str_contains( $lower, 'woody' )                  => 'woody-snippets',
			str_contains( $lower, 'xyz-php-code' )                                                   => 'xyz-php-code',
			str_contains( $lower, 'elementor' )                                                      => 'elementor-code',
			default                                                                                  => 'eval',
		};
	}

	/**
	 * Captures up to the last 6 active non-HTTP WordPress hooks from $wp_current_filter.
	 *
	 * @return list<string>
	 */
	private static function detect_hook_chain(): array {
		global $wp_current_filter;

		if ( ! is_array( $wp_current_filter ) || array() === $wp_current_filter ) {
			return array();
		}

		$ignore = array( 'http_request_args', 'pre_http_request', 'http_api_debug', 'http_api_curl', 'requests-requests.before_request' );
		$chain  = array();

		foreach ( $wp_current_filter as $hook ) {
			if ( ! is_string( $hook ) || '' === $hook || in_array( $hook, $ignore, true ) ) {
				continue;
			}
			$clean = preg_replace( '/[^A-Za-z0-9_.:\/-]/', '', $hook );
			if ( is_string( $clean ) && '' !== $clean ) {
				$chain[] = UrlNormalizer::substr( $clean, 80 );
			}
		}

		// Keep unique consecutive entries and last 6 hooks.
		$dedup = array();
		foreach ( $chain as $item ) {
			if ( end( $dedup ) !== $item ) {
				$dedup[] = $item;
			}
		}

		return array_slice( $dedup, -6 );
	}

	/**
	 * Formats a backtrace caller string without leaking server paths from anonymous classes.
	 */
	private static function format_caller( string $class, string $type, string $fn ): string {
		if ( '' !== $class ) {
			if ( str_contains( $class, '@anonymous' ) ) {
				$class = 'anonymous_class';
			}

			return $class . ( '' !== $type ? $type : '->' ) . $fn . '()';
		}

		if ( '' === $fn ) {
			return '(file_scope)';
		}

		if ( in_array( $fn, array( 'require', 'require_once', 'include', 'include_once' ), true ) ) {
			return $fn;
		}

		return $fn . '()';
	}

	/**
	 * Returns true if the file belongs to WordPress HTTP or hook dispatch internals.
	 */
	private static function is_wp_transport_file( string $file ): bool {
		if ( '' === $file ) {
			return false;
		}

		return str_contains( $file, '/wp-includes/class-wp-http' )
			|| str_contains( $file, '/wp-includes/http.php' )
			|| str_contains( $file, '/wp-includes/class-wp-hook.php' )
			|| str_contains( $file, '/wp-includes/plugin.php' )
			|| str_contains( $file, '/wp-includes/Requests/' );
	}

	/**
	 * Lazily computes normalized and realpath base directories for path classification.
	 *
	 * @return array<string, list<string>>
	 */
	private static function get_base_dirs(): array {
		if ( null !== self::$base_dirs ) {
			return self::$base_dirs;
		}

		$template_dir   = get_template_directory();
		$stylesheet_dir = get_stylesheet_directory();
		$is_child       = wp_normalize_path( $template_dir ) !== wp_normalize_path( $stylesheet_dir );

		self::$base_dirs = array(
			'mu_plugin'    => self::normalize_pair( WPMU_PLUGIN_DIR ),
			'plugin'       => self::normalize_pair( WP_PLUGIN_DIR ),
			'child_theme'  => $is_child ? self::normalize_pair( $stylesheet_dir ) : array(),
			'parent_theme' => self::normalize_pair( $template_dir ),
			'wp_content'   => self::normalize_pair( WP_CONTENT_DIR ),
			'wp_admin'     => self::normalize_pair( ABSPATH . 'wp-admin' ),
			'wp_includes'  => self::normalize_pair( ABSPATH . 'wp-includes' ),
			'abspath'      => self::normalize_pair( ABSPATH ),
		);

		return self::$base_dirs;
	}

	/**
	 * Returns normalized directory path and its resolved symlink target if different.
	 *
	 * @return list<string>
	 */
	private static function normalize_pair( string $dir ): array {
		$norm  = trailingslashit( wp_normalize_path( $dir ) );
		$paths = array( $norm );

		$real = realpath( $dir );
		if ( is_string( $real ) && '' !== $real ) {
			$real_norm = trailingslashit( wp_normalize_path( $real ) );
			if ( $real_norm !== $norm ) {
				$paths[] = $real_norm;
			}
		}

		return $paths;
	}

	/**
	 * @param list<string> $prefixes Directory prefixes.
	 */
	private static function matches_any_prefix( string $path, array $prefixes ): bool {
		return null !== self::strip_any_prefix( $path, $prefixes );
	}

	/**
	 * @param list<string> $prefixes Directory prefixes.
	 */
	private static function strip_any_prefix( string $path, array $prefixes ): ?string {
		foreach ( $prefixes as $prefix ) {
			if ( '' !== $prefix && str_starts_with( $path, $prefix ) ) {
				return ltrim( substr( $path, strlen( $prefix ) ), '/' );
			}
		}

		return null;
	}

	private static function to_relative_path( string $path ): string {
		$dirs = self::get_base_dirs();
		$rel  = self::strip_any_prefix( $path, $dirs['abspath'] );

		return null !== $rel ? $rel : basename( $path );
	}

	private static function extract_slug( string $relative ): string {
		$parts = explode( '/', ltrim( $relative, '/' ) );

		return (string) ( $parts[0] ?? '' );
	}
}