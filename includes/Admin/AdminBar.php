<?php
/**
 * Admin bar status indicator for temporary global bypass mode.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager\Admin;

use SmartRequestManager\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Displays a compact, emoji-free bypass reminder in the WordPress admin bar.
 */
final class AdminBar {

	private Settings $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public function register_hooks(): void {
		add_action( 'admin_bar_menu', array( $this, 'add_node' ), 100 );
	}

	/**
	 * Adds the bypass reminder node only for administrators while bypass is active.
	 *
	 * @param mixed $wp_admin_bar WP_Admin_Bar instance.
	 */
	public function add_node( $wp_admin_bar ): void {
		if ( ! $wp_admin_bar instanceof \WP_Admin_Bar ) {
			return;
		}

		if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = $this->settings->get();
		if ( empty( $settings['show_admin_bar'] ) || ! $this->settings->is_bypass_active( $settings ) ) {
			return;
		}

		$minutes = $this->settings->bypass_minutes_left( $settings );
		$title   = sprintf(
			'<span class="ab-icon dashicons dashicons-unlock" aria-hidden="true"></span><span class="ab-label">%s</span>',
			esc_html(
				sprintf(
					/* translators: %d: remaining bypass minutes. */
					__( 'درخواست هوشمند: آزاد موقت (%d دقیقه)', 'smart-request-manager' ),
					$minutes
				)
			)
		);

		$wp_admin_bar->add_node(
			array(
				'id'    => 'srm-bypass-notice',
				'title' => $title,
				'href'  => admin_url( 'options-general.php?page=' . SRM_PAGE_SLUG ),
			)
		);
	}
}