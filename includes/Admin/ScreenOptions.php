<?php
/**
 * Native WordPress Screen Options integration for columns, rows per page, and UI features.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrates seamlessly with WP_Screen so each administrator can customize
 * visible columns, pagination row count, and UI features from WordPress Screen Options.
 */
final class ScreenOptions {

	public const OPTION_PER_PAGE = 'srm_requests_per_page';

	public const META_PREFS = 'srm_screen_prefs';

	public const DEFAULT_PER_PAGE = 25;

	private string $page_hook = '';

	/**
	 * Registers global WordPress screen option save filters early.
	 */
	public function register_hooks(): void {
		add_filter( 'set_screen_option_' . self::OPTION_PER_PAGE, array( $this, 'save_per_page_and_prefs' ), 10, 3 );
		add_filter( 'set-screen-option', array( $this, 'save_per_page_legacy' ), 10, 3 );
		add_filter( 'screen_settings', array( $this, 'render_feature_options' ), 10, 2 );
	}

	/**
	 * Attaches Screen Options configuration to the plugin's admin screen hook.
	 */
	public function bind_page_hook( string $page_hook ): void {
		if ( '' === $page_hook ) {
			return;
		}
		$this->page_hook = $page_hook;

		add_action( 'load-' . $page_hook, array( $this, 'register_screen_options' ) );
		add_filter( 'manage_' . $page_hook . '_columns', array( $this, 'get_columns' ) );
	}

	/**
	 * Defines the clean, readable 6-column table structure exposed to Screen Options.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'endpoint' => __( 'مقصد (دامنه و مسیر)', 'smart-request-manager' ),
			'origin'   => __( 'منشأ و فایل', 'smart-request-manager' ),
			'cause'    => __( 'علت و فراخوانی', 'smart-request-manager' ),
			'analysis' => __( 'تحلیل و ریسک', 'smart-request-manager' ),
			'stats'    => __( 'آمار و کارایی', 'smart-request-manager' ),
			'controls' => __( 'تصمیم و کنترل', 'smart-request-manager' ),
		);
	}

	/**
	 * Registers per_page option and column headers when loading the plugin page.
	 */
	public function register_screen_options(): void {
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}

		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'تعداد ردیف‌ها در هر صفحه', 'smart-request-manager' ),
				'default' => self::DEFAULT_PER_PAGE,
				'option'  => self::OPTION_PER_PAGE,
			)
		);

		// Ensures column checkboxes appear inside the native Screen Options panel.
		get_column_headers( $screen );
	}

	/**
	 * Returns default per-user UI feature flags.
	 *
	 * @return array<string, int>
	 */
	public static function default_prefs(): array {
		return array(
			'show_kpis'       => 1,
			'show_quickbar'   => 1,
			'show_filters'    => 1,
			'show_sample_url' => 1,
			'show_trace'      => 1,
			'show_hook_chain' => 1,
			'show_hints'      => 1,
			'compact_mode'    => 0,
		);
	}

	/**
	 * Returns localized labels for toggleable UI features inside Screen Options.
	 *
	 * @return array<string, string>
	 */
	public static function pref_labels(): array {
		return array(
			'show_kpis'       => __( 'کارت‌های خلاصه آمار (KPI)', 'smart-request-manager' ),
			'show_quickbar'   => __( 'نوار اقدامات سریع (آزادسازی موقت)', 'smart-request-manager' ),
			'show_filters'    => __( 'نوار جستجو و فیلترها', 'smart-request-manager' ),
			'show_sample_url' => __( 'نمونه نشانی کامل', 'smart-request-manager' ),
			'show_trace'      => __( 'مسیر کامل فراخوانی (Stack Trace)', 'smart-request-manager' ),
			'show_hook_chain' => __( 'زنجیره هوک‌ها در ستون علت', 'smart-request-manager' ),
			'show_hints'      => __( 'کادر راهنما و تحلیل تکمیلی', 'smart-request-manager' ),
			'compact_mode'    => __( 'حالت فشرده ردیف‌ها (چگالی بیشتر)', 'smart-request-manager' ),
		);
	}

	/**
	 * Reads current user's saved per-page row limit.
	 */
	public function get_per_page(): int {
		$value = (int) get_user_option( self::OPTION_PER_PAGE );
		if ( $value < 5 ) {
			return self::DEFAULT_PER_PAGE;
		}

		return min( 200, $value );
	}

	/**
	 * Reads current user's UI feature preferences merged with defaults.
	 *
	 * @return array<string, int>
	 */
	public function get_prefs(): array {
		$saved    = get_user_meta( get_current_user_id(), self::META_PREFS, true );
		$defaults = self::default_prefs();
		$out      = array();

		foreach ( $defaults as $key => $default ) {
			$out[ $key ] = is_array( $saved ) && array_key_exists( $key, $saved )
				? ( empty( $saved[ $key ] ) ? 0 : 1 )
				: $default;
		}

		return $out;
	}

	/**
	 * Returns list of hidden column keys for the current screen and user.
	 *
	 * @return list<string>
	 */
	public function get_hidden_columns(): array {
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return array();
		}

		$hidden = get_hidden_columns( $screen );

		return is_array( $hidden ) ? array_values( array_map( 'strval', $hidden ) ) : array();
	}

	/**
	 * Renders custom UI feature checkboxes inside WordPress's native Screen Options drawer.
	 *
	 * @param string     $settings Existing HTML.
	 * @param \WP_Screen $screen   Current screen object.
	 */
	public function render_feature_options( string $settings, \WP_Screen $screen ): string {
		if ( '' === $this->page_hook || $screen->id !== $this->page_hook ) {
			return $settings;
		}

		$prefs  = $this->get_prefs();
		$labels = self::pref_labels();

		ob_start();
		?>
		<fieldset class="srm-screen-prefs">
			<legend><?php esc_html_e( 'امکانات و بخش‌های نمایشی', 'smart-request-manager' ); ?></legend>
			<input type="hidden" name="srm_screen_prefs_present" value="1">
			<div class="srm-screen-prefs-grid">
				<?php foreach ( $labels as $key => $label ) : ?>
					<label>
						<input
							type="checkbox"
							name="srm_screen_prefs[<?php echo esc_attr( $key ); ?>]"
							value="1"
							<?php checked( ! empty( $prefs[ $key ] ) ); ?>
							data-srm-pref="<?php echo esc_attr( $key ); ?>"
						>
						<?php echo esc_html( $label ); ?>
					</label>
				<?php endforeach; ?>
			</div>
		</fieldset>
		<?php

		return $settings . (string) ob_get_clean();
	}

	/**
	 * Saves per_page option and our custom feature checkboxes when Apply is clicked.
	 *
	 * @param mixed  $status Default false to reject saving.
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 */
	public function save_per_page_and_prefs( $status, string $option, $value ): int {
		$clean_per_page = max( 5, min( 200, (int) $value ) );

		// Save custom feature checkboxes submitted in the same nonce-verified Screen Options form.
		if (
			isset( $_POST['srm_screen_prefs_present'], $_POST['screenoptionnonce'] ) &&
			wp_verify_nonce( sanitize_text_field( (string) wp_unslash( $_POST['screenoptionnonce'] ) ), 'screen-options-nonce' )
		) {
			$raw   = isset( $_POST['srm_screen_prefs'] ) && is_array( $_POST['srm_screen_prefs'] )
				? wp_unslash( $_POST['srm_screen_prefs'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				: array();
			$clean = array();

			foreach ( array_keys( self::default_prefs() ) as $key ) {
				$clean[ $key ] = empty( $raw[ $key ] ) ? 0 : 1;
			}

			update_user_meta( get_current_user_id(), self::META_PREFS, $clean );
		}

		return $clean_per_page;
	}

	/**
	 * Fallback filter for older WordPress screen option hook naming.
	 *
	 * @param mixed  $status Existing decision.
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return mixed
	 */
	public function save_per_page_legacy( $status, string $option, $value ) {
		if ( self::OPTION_PER_PAGE !== $option ) {
			return $status;
		}

		return $this->save_per_page_and_prefs( $status, $option, $value );
	}
}