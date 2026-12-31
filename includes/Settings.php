<?php
/**
 * Non-autoloaded plugin settings manager.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, validates, and persists plugin settings with autoload disabled.
 */
final class Settings {

	/**
	 * Per-request in-memory cache.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $cache = null;

	/**
	 * Returns default plugin settings.
	 *
	 * @return array<string, int>
	 */
	public static function defaults(): array {
		$defaults = array(
			'enabled'          => 1,
			'learning'         => 1,
			'max_entries'      => 250,
			'throttle_seconds' => 300,
			'slow_ms'          => 1000,
			'bypass_until'     => 0,
			'show_admin_bar'   => 1,
		);

		/**
		 * Filters default Smart Request Manager settings.
		 *
		 * @param array<string, int> $defaults Default settings map.
		 */
		$filtered = apply_filters( 'srm_default_settings', $defaults );

		return is_array( $filtered ) ? wp_parse_args( $filtered, $defaults ) : $defaults;
	}

	/**
	 * Retrieves settings, loading from database at most once per request.
	 *
	 * @param bool $force_fresh Bypass in-memory cache when true.
	 * @return array<string, int>
	 */
	public function get( bool $force_fresh = false ): array {
		if ( ! $force_fresh && null !== $this->cache ) {
			return $this->cache;
		}

		$saved    = get_option( SRM_OPTION_SETTINGS, array() );
		$defaults = self::defaults();
		$merged   = wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );

		$this->cache = $this->sanitize( $merged );

		return $this->cache;
	}

	/**
	 * Creates the settings option with autoload disabled if missing.
	 */
	public function ensure_exists(): void {
		if ( false === get_option( SRM_OPTION_SETTINGS, false ) ) {
			add_option( SRM_OPTION_SETTINGS, self::defaults(), '', false );
		} else {
			wp_set_option_autoload( SRM_OPTION_SETTINGS, false );
		}
	}

	/**
	 * Sanitizes and persists settings with autoload explicitly disabled.
	 *
	 * @param array<string, mixed> $values Raw settings array.
	 * @return array<string, int>
	 */
	public function save( array $values ): array {
		$clean = $this->sanitize( wp_parse_args( $values, self::defaults() ) );
		update_option( SRM_OPTION_SETTINGS, $clean, false );
		$this->cache = $clean;

		return $clean;
	}

	/**
	 * Checks whether temporary global bypass mode is currently active.
	 *
	 * @param array<string, int>|null $settings Optional preloaded settings array.
	 */
	public function is_bypass_active( ?array $settings = null ): bool {
		$settings ??= $this->get();

		return ! empty( $settings['bypass_until'] ) && (int) $settings['bypass_until'] > time();
	}

	/**
	 * Returns remaining bypass minutes, or 0 when inactive.
	 *
	 * @param array<string, int>|null $settings Optional preloaded settings array.
	 */
	public function bypass_minutes_left( ?array $settings = null ): int {
		$settings ??= $this->get();
		$diff       = (int) $settings['bypass_until'] - time();

		return $diff > 0 ? (int) ceil( $diff / 60 ) : 0;
	}

	/**
	 * Returns approximate serialized byte size of settings option.
	 */
	public function get_storage_bytes(): int {
		$saved = get_option( SRM_OPTION_SETTINGS, array() );

		return strlen( maybe_serialize( $saved ) );
	}

	/**
	 * Validates and clamps all setting values.
	 *
	 * @param array<string, mixed> $raw Raw input values.
	 * @return array<string, int>
	 */
	private function sanitize( array $raw ): array {
		return array(
			'enabled'          => empty( $raw['enabled'] ) ? 0 : 1,
			'learning'         => empty( $raw['learning'] ) ? 0 : 1,
			'show_admin_bar'   => empty( $raw['show_admin_bar'] ) ? 0 : 1,
			'max_entries'      => max( 50, min( 2000, (int) ( $raw['max_entries'] ?? 250 ) ) ),
			'throttle_seconds' => max( 30, min( 3600, (int) ( $raw['throttle_seconds'] ?? 300 ) ) ),
			'slow_ms'          => max( 200, min( 15000, (int) ( $raw['slow_ms'] ?? 1000 ) ) ),
			'bypass_until'     => max( 0, (int) ( $raw['bypass_until'] ?? 0 ) ),
		);
	}
}