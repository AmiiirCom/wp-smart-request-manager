<?php
/**
 * Admin-only origin metadata presenter and real plugin/theme name resolver.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lazily resolves human-readable plugin, MU-plugin, theme, core, and trigger details in wp-admin.
 */
final class OriginPresenter {

	/**
	 * Cached plugin info mapped by directory or single-file slug.
	 *
	 * @var array<string, array{name: string, version: string}>|null
	 */
	private ?array $plugins_map = null;

	/**
	 * Cached MU-plugin info mapped by filename/directory slug.
	 *
	 * @var array<string, array{name: string, version: string}>|null
	 */
	private ?array $mu_plugins_map = null;

	/**
	 * Cached theme info keyed by stylesheet/template slug.
	 *
	 * @var array<string, array{name: string, version: string}>
	 */
	private array $themes_cache = array();

	/**
	 * Returns localized labels for all component types.
	 *
	 * @return array<string, string>
	 */
	public static function type_options(): array {
		return array(
			'plugin'       => __( 'افزونه', 'smart-request-manager' ),
			'mu_plugin'    => __( 'MU-Plugin', 'smart-request-manager' ),
			'child_theme'  => __( 'پوسته فرزند', 'smart-request-manager' ),
			'parent_theme' => __( 'پوسته مادر', 'smart-request-manager' ),
			'core'         => __( 'هسته وردپرس', 'smart-request-manager' ),
			'snippet'      => __( 'اسنیپت / eval', 'smart-request-manager' ),
			'dropin'       => __( 'Drop-in', 'smart-request-manager' ),
			'custom'       => __( 'کد سفارشی', 'smart-request-manager' ),
			'manual'       => __( 'تعریف دستی', 'smart-request-manager' ),
			'unknown'      => __( 'نامشخص', 'smart-request-manager' ),
		);
	}

	/**
	 * Returns localized label for a component type.
	 */
	public static function type_label( string $type ): string {
		$options = self::type_options();

		return $options[ $type ] ?? $options['unknown'];
	}

	/**
	 * Formats full origin and root-cause display metadata for a database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return array<string, mixed>
	 */
	public function present( array $row ): array {
		$type        = (string) ( $row['component_type'] ?? 'unknown' );
		$slug        = (string) ( $row['component_slug'] ?? '' );
		$file        = (string) ( $row['origin_file'] ?? '' );
		$line        = (int) ( $row['origin_line'] ?? 0 );
		$caller      = (string) ( $row['caller'] ?? '' );
		$hook        = (string) ( $row['hook_name'] ?? '' );
		$trigger_key = (string) ( $row['trigger_key'] ?? '' );

		$raw_trace = array();
		if ( ! empty( $row['origin_trace'] ) && is_string( $row['origin_trace'] ) ) {
			$decoded = json_decode( $row['origin_trace'], true );
			if ( is_array( $decoded ) ) {
				$raw_trace = $decoded;
			}
		}

		$meta = array();
		if ( ! empty( $row['origin_meta'] ) && is_string( $row['origin_meta'] ) ) {
			$decoded = json_decode( $row['origin_meta'], true );
			if ( is_array( $decoded ) ) {
				$meta = $decoded;
			}
		}

		$formatted_trace = array();
		foreach ( $raw_trace as $frame ) {
			if ( ! is_array( $frame ) ) {
				continue;
			}
			$ft  = (string) ( $frame['t'] ?? 'unknown' );
			$fs  = (string) ( $frame['s'] ?? '' );
			$ff  = (string) ( $frame['f'] ?? '' );
			$fl  = (int) ( $frame['l'] ?? 0 );
			$ffn = (string) ( $frame['fn'] ?? '' );
			$fv  = (string) ( $frame['v'] ?? '' );
			$loc = '' !== $ff ? ( $fl > 0 ? $ff . ':' . $fl : $ff ) : '';

			$formatted_trace[] = array(
				'type'       => $ft,
				'type_label' => self::type_label( $ft ),
				'name'       => $this->resolve_name( $ft, $fs ),
				'fn'         => $ffn,
				'location'   => $loc,
				'vendor'     => $fv,
			);
		}

		// Compare type + slug directly to highlight indirect callers accurately.
		$via_label = '';
		if ( isset( $meta['direct_diff'] ) && is_array( $meta['direct_diff'] ) ) {
			$d_type    = (string) ( $meta['direct_diff']['t'] ?? 'core' );
			$d_slug    = (string) ( $meta['direct_diff']['s'] ?? '' );
			$via_label = sprintf(
				/* translators: 1: component type label, 2: component name. */
				__( 'از طریق %1$s (%2$s)', 'smart-request-manager' ),
				self::type_label( $d_type ),
				$this->resolve_name( $d_type, $d_slug )
			);
		} elseif ( isset( $raw_trace[0] ) && is_array( $raw_trace[0] ) ) {
			$ft = (string) ( $raw_trace[0]['t'] ?? 'unknown' );
			$fs = (string) ( $raw_trace[0]['s'] ?? '' );
			if ( $ft !== $type || $fs !== $slug ) {
				$via_label = sprintf(
					/* translators: 1: component type label, 2: component name. */
					__( 'فراخوانی واسط: %1$s (%2$s)', 'smart-request-manager' ),
					self::type_label( $ft ),
					$this->resolve_name( $ft, $fs )
				);
			}
		}

		$initiator_label = '';
		if ( isset( $meta['initiator'] ) && is_array( $meta['initiator'] ) ) {
			$it              = (string) ( $meta['initiator']['t'] ?? 'unknown' );
			$is              = (string) ( $meta['initiator']['s'] ?? '' );
			$ifn             = (string) ( $meta['initiator']['fn'] ?? '' );
			$initiator_label = sprintf(
				'%s: %s%s',
				self::type_label( $it ),
				$this->resolve_name( $it, $is ),
				'' !== $ifn ? ' (' . $ifn . ')' : ''
			);
		}

		$hooks = array();
		if ( ! empty( $meta['hooks'] ) && is_array( $meta['hooks'] ) ) {
			foreach ( $meta['hooks'] as $h ) {
				if ( is_string( $h ) && '' !== $h ) {
					$hooks[] = $h;
				}
			}
		} elseif ( '' !== $hook ) {
			$hooks[] = $hook;
		}

		$info     = $this->resolve_info( $type, $slug );
		$location = '' !== $file ? ( $line > 0 ? $file . ':' . $line : $file ) : '';

		$payload_keys  = isset( $meta['payload_keys'] ) && is_array( $meta['payload_keys'] ) ? array_map( 'strval', $meta['payload_keys'] ) : array();
		$payload_bytes = isset( $meta['payload_bytes'] ) ? (int) $meta['payload_bytes'] : 0;

		return array(
			'type'          => $type,
			'type_label'    => self::type_label( $type ),
			'name'          => $info['name'],
			'version'       => $info['version'],
			'slug'          => $slug,
			'location'      => $location,
			'caller'        => $caller,
			'hook'          => $hook,
			'hooks'         => $hooks,
			'trigger'       => self::present_trigger( $trigger_key ),
			'vendor'        => (string) ( $meta['vendor'] ?? '' ),
			'via_label'     => $via_label,
			'initiator'     => $initiator_label,
			'payload_keys'  => $payload_keys,
			'payload_bytes' => $payload_bytes,
			'ua'            => (string) ( $meta['ua'] ?? '' ),
			'sslverify'     => array_key_exists( 'sslverify', $meta ) ? (bool) $meta['sslverify'] : true,
			'trace'         => $formatted_trace,
		);
	}

	/**
	 * Formats a stored trigger_key into a readable Persian badge label and code value.
	 *
	 * @return array{kind: string, label: string, value: string}
	 */
	public static function present_trigger( string $trigger_key ): array {
		if ( '' === $trigger_key || 'manual' === $trigger_key ) {
			return array(
				'kind'  => '',
				'label' => '',
				'value' => '',
			);
		}

		$parts = explode( ':', $trigger_key, 2 );
		$kind  = $parts[0];
		$value = $parts[1] ?? '';

		$label = match ( $kind ) {
			'ajax'    => __( 'اکشن AJAX', 'smart-request-manager' ),
			'wc_ajax' => __( 'WooCommerce AJAX', 'smart-request-manager' ),
			'admin'   => __( 'صفحه پیشخوان', 'smart-request-manager' ),
			'rest'    => __( 'مسیر REST', 'smart-request-manager' ),
			'cron'    => __( 'رویداد Cron', 'smart-request-manager' ),
			'front'   => __( 'مسیر سایت', 'smart-request-manager' ),
			'cli'     => __( 'دستور CLI', 'smart-request-manager' ),
			default   => __( 'نقطه اجرا', 'smart-request-manager' ),
		};

		return array(
			'kind'  => $kind,
			'label' => $label,
			'value' => $value,
		);
	}

	/**
	 * Resolves human-readable name for a component type and slug.
	 */
	public function resolve_name( string $type, string $slug ): string {
		return $this->resolve_info( $type, $slug )['name'];
	}

	/**
	 * Resolves display name and optional version string.
	 *
	 * @return array{name: string, version: string}
	 */
	private function resolve_info( string $type, string $slug ): array {
		if ( '' === $slug && 'core' !== $type && 'manual' !== $type ) {
			return array(
				'name'    => __( 'نامشخص', 'smart-request-manager' ),
				'version' => '',
			);
		}

		return match ( $type ) {
			'plugin'                      => $this->get_plugin_info( $slug ),
			'mu_plugin'                   => $this->get_mu_plugin_info( $slug ),
			'child_theme', 'parent_theme' => $this->get_theme_info( $slug ),
			'core'                        => array(
				'name'    => $this->get_core_subsystem_label( $slug ),
				'version' => '',
			),
			'snippet'                     => array(
				'name'    => $this->get_snippet_host_label( $slug ),
				'version' => '',
			),
			'manual'                      => array(
				'name'    => __( 'تنظیم دستی مدیر', 'smart-request-manager' ),
				'version' => '',
			),
			'dropin', 'custom'            => array(
				'name'    => $slug,
				'version' => '',
			),
			default                       => array(
				'name'    => '' !== $slug ? $slug : __( 'نامشخص', 'smart-request-manager' ),
				'version' => '',
			),
		};
	}

	/**
	 * @return array{name: string, version: string}
	 */
	private function get_plugin_info( string $slug ): array {
		if ( null === $this->plugins_map ) {
			$this->plugins_map = array();
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			foreach ( get_plugins() as $file => $data ) {
				$key = explode( '/', (string) $file, 2 )[0];
				if ( '' !== $key && ! empty( $data['Name'] ) ) {
					$this->plugins_map[ $key ] = array(
						'name'    => (string) $data['Name'],
						'version' => (string) ( $data['Version'] ?? '' ),
					);
				}
			}
		}

		return $this->plugins_map[ $slug ] ?? array(
			'name'    => $slug,
			'version' => '',
		);
	}

	/**
	 * @return array{name: string, version: string}
	 */
	private function get_mu_plugin_info( string $slug ): array {
		if ( null === $this->mu_plugins_map ) {
			$this->mu_plugins_map = array();
			if ( ! function_exists( 'get_mu_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			foreach ( get_mu_plugins() as $file => $data ) {
				$key = explode( '/', (string) $file, 2 )[0];
				if ( '' !== $key && ! empty( $data['Name'] ) ) {
					$this->mu_plugins_map[ $key ] = array(
						'name'    => (string) $data['Name'],
						'version' => (string) ( $data['Version'] ?? '' ),
					);
				}
			}
		}

		return $this->mu_plugins_map[ $slug ] ?? array(
			'name'    => $slug,
			'version' => '',
		);
	}

	/**
	 * @return array{name: string, version: string}
	 */
	private function get_theme_info( string $slug ): array {
		if ( ! isset( $this->themes_cache[ $slug ] ) ) {
			$theme = wp_get_theme( $slug );
			$name  = $theme->exists() ? (string) $theme->get( 'Name' ) : '';
			$ver   = $theme->exists() ? (string) $theme->get( 'Version' ) : '';

			$this->themes_cache[ $slug ] = array(
				'name'    => '' !== $name ? $name : $slug,
				'version' => $ver,
			);
		}

		return $this->themes_cache[ $slug ];
	}

	private function get_core_subsystem_label( string $slug ): string {
		return match ( $slug ) {
			'updates'      => __( 'هسته وردپرس (به‌روزرسانی‌ها)', 'smart-request-manager' ),
			'cron'         => __( 'هسته وردپرس (Cron)', 'smart-request-manager' ),
			'site-health'  => __( 'هسته وردپرس (سلامت سایت)', 'smart-request-manager' ),
			'rest-api'     => __( 'هسته وردپرس (REST API)', 'smart-request-manager' ),
			'dashboard'    => __( 'هسته وردپرس (پیشخوان)', 'smart-request-manager' ),
			'feed'         => __( 'هسته وردپرس (فید RSS)', 'smart-request-manager' ),
			'oembed'       => __( 'هسته وردپرس (oEmbed)', 'smart-request-manager' ),
			'plugins'      => __( 'هسته وردپرس (بخش افزونه‌ها)', 'smart-request-manager' ),
			'themes'       => __( 'هسته وردپرس (بخش پوسته‌ها)', 'smart-request-manager' ),
			'translations' => __( 'هسته وردپرس (ترجمه‌ها)', 'smart-request-manager' ),
			'block-editor' => __( 'هسته وردپرس (ویرایشگر بلوک)', 'smart-request-manager' ),
			'ai'           => __( 'هسته وردپرس (هوش مصنوعی)', 'smart-request-manager' ),
			'http'         => __( 'هسته وردپرس (کلاینت HTTP)', 'smart-request-manager' ),
			default        => __( 'هسته وردپرس', 'smart-request-manager' ),
		};
	}

	private function get_snippet_host_label( string $slug ): string {
		return match ( $slug ) {
			'wpcode'          => __( 'اسنیپت WPCode', 'smart-request-manager' ),
			'code-snippets'   => __( 'اسنیپت Code Snippets', 'smart-request-manager' ),
			'fluent-snippets' => __( 'اسنیپت FluentSnippets', 'smart-request-manager' ),
			'woody-snippets'  => __( 'اسنیپت Woody', 'smart-request-manager' ),
			'xyz-php-code'    => __( 'اسنیپت XYZ PHP Code', 'smart-request-manager' ),
			'elementor-code'  => __( 'کد سفارشی Elementor', 'smart-request-manager' ),
			default           => __( 'کد پویا (eval)', 'smart-request-manager' ),
		};
	}
}