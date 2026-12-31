<?php
/**
 * Admin menu, asset loader, form action handler, and view renderer.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager\Admin;

use SmartRequestManager\Repository;
use SmartRequestManager\RulesStore;
use SmartRequestManager\Schema;
use SmartRequestManager\Settings;
use SmartRequestManager\Update\PluginUpdater;
use SmartRequestManager\Update\RulesUpdater;
use SmartRequestManager\UrlNormalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles all wp-admin screens and POST actions for Smart Request Manager.
 */
final class AdminController {

	private Settings $settings;

	private Repository $repository;

	private ScreenOptions $screen_options;

	private string $page_hook = '';

	public function __construct( Settings $settings, Repository $repository ) {
		$this->settings       = $settings;
		$this->repository     = $repository;
		$this->screen_options = new ScreenOptions();
	}

	public function register_hooks(): void {
		$this->screen_options->register_hooks();
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_srm_action', array( $this, 'handle_post' ) );
	}

	/**
	 * Registers the Settings submenu page with a pending counter badge when schema is ready.
	 */
	public function register_menu(): void {
		$title = __( 'مدیریت درخواست هوشمند', 'smart-request-manager' );

		// Guard against manual plugin upgrades before admin_init runs Schema::install().
		if ( Schema::is_current() ) {
			$summary = $this->repository->get_summary();
			if ( $summary['new'] > 0 ) {
				$title .= sprintf(
					' <span class="awaiting-mod count-%1$d"><span class="pending-count">%1$d</span></span>',
					(int) $summary['new']
				);
			}
		}

		$hook = add_options_page(
			__( 'مدیریت درخواست هوشمند', 'smart-request-manager' ),
			$title,
			'manage_options',
			SRM_PAGE_SLUG,
			array( $this, 'render_page' )
		);

		$this->page_hook = is_string( $hook ) ? $hook : '';
		$this->screen_options->bind_page_hook( $this->page_hook );
	}

	/**
	 * Enqueues plugin CSS and JS strictly on our own settings screen.
	 *
	 * @param mixed $hook_suffix Current admin screen hook suffix.
	 */
	public function enqueue_assets( $hook_suffix ): void {
		if ( '' === $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style(
			'srm-admin-css',
			SRM_URL . 'assets/css/admin.css',
			array(),
			SRM_VERSION
		);

		wp_enqueue_script(
			'srm-admin-js',
			SRM_URL . 'assets/js/admin.js',
			array(),
			SRM_VERSION,
			true
		);

		wp_localize_script(
			'srm-admin-js',
			'srmAdminL10n',
			array(
				'copied'     => __( 'کپی شد', 'smart-request-manager' ),
				'copyFailed' => __( 'خطا در کپی', 'smart-request-manager' ),
			)
		);
	}

	/**
	 * Processes all authenticated POST actions using the Post/Redirect/Get pattern.
	 */
	public function handle_post(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما دسترسی لازم برای انجام این عملیات را ندارید.', 'smart-request-manager' ) );
		}

		check_admin_referer( 'srm_admin_action', 'srm_nonce' );

		$tab        = isset( $_POST['srm_tab'] ) ? sanitize_key( (string) wp_unslash( $_POST['srm_tab'] ) ) : 'rules';
		$return_url = isset( $_POST['srm_return_url'] ) ? (string) wp_unslash( $_POST['srm_return_url'] ) : '';
		$notice     = 'rules_saved';

		if ( ! in_array( $tab, array( 'rules', 'manual', 'settings' ), true ) ) {
			$tab = 'rules';
		}

		// Single-row actions bypass the task switch.
		if ( ! empty( $_POST['srm_delete_sig'] ) ) {
			$sig = sanitize_key( (string) wp_unslash( $_POST['srm_delete_sig'] ) );
			if ( 32 === strlen( $sig ) ) {
				$this->repository->delete_by_signature( $sig );
			}
			$this->redirect( $tab, 'deleted', $return_url );
		}

		if ( ! empty( $_POST['srm_refresh_sig'] ) ) {
			$sig = sanitize_key( (string) wp_unslash( $_POST['srm_refresh_sig'] ) );
			if ( 32 === strlen( $sig ) ) {
				$this->repository->flag_refresh_origin( $sig );
			}
			$this->redirect( $tab, 'origin_queued', $return_url );
		}

		$task     = isset( $_POST['srm_task'] ) ? sanitize_key( (string) wp_unslash( $_POST['srm_task'] ) ) : '';
		$settings = $this->settings->get( true );

		switch ( $task ) {
			case 'save_rules':
				$raw_rules = isset( $_POST['srm_rules'] ) && is_array( $_POST['srm_rules'] )
					? wp_unslash( $_POST['srm_rules'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					: array();
				$this->repository->save_rules( $raw_rules );
				$notice = 'rules_saved';
				break;

			case 'add_manual':
				$notice = $this->handle_add_manual();
				if ( in_array( $notice, array( 'invalid_host', 'internal_host' ), true ) ) {
					$this->redirect( 'manual', $notice );
				}
				$this->redirect( 'rules', $notice );
				break;

			case 'mark_all_seen':
				$this->repository->mark_all_seen();
				$notice = 'marked_seen';
				break;

			case 'bypass_30':
				$settings['bypass_until'] = time() + ( 30 * MINUTE_IN_SECONDS );
				$this->settings->save( $settings );
				$notice = 'bypass_on';
				break;

			case 'bypass_60':
				$settings['bypass_until'] = time() + ( 60 * MINUTE_IN_SECONDS );
				$this->settings->save( $settings );
				$notice = 'bypass_on';
				break;

			case 'bypass_off':
				$settings['bypass_until'] = 0;
				$this->settings->save( $settings );
				$notice = 'bypass_off';
				break;

			case 'save_settings':
				$this->settings->save(
					array(
						'enabled'          => empty( $_POST['enabled'] ) ? 0 : 1,
						'learning'         => empty( $_POST['learning'] ) ? 0 : 1,
						'show_admin_bar'   => empty( $_POST['show_admin_bar'] ) ? 0 : 1,
						'max_entries'      => isset( $_POST['max_entries'] ) ? absint( wp_unslash( $_POST['max_entries'] ) ) : 250,
						'throttle_seconds' => isset( $_POST['throttle_seconds'] ) ? absint( wp_unslash( $_POST['throttle_seconds'] ) ) : 300,
						'slow_ms'          => isset( $_POST['slow_ms'] ) ? absint( wp_unslash( $_POST['slow_ms'] ) ) : 1000,
						'bypass_until'     => $settings['bypass_until'],
					)
				);
				$notice = 'settings_saved';
				$tab    = 'settings';
				break;

			case 'update_rules':
				$res = RulesUpdater::check_and_update( true );
				if ( is_wp_error( $res ) ) {
					$notice = 'rules_update_failed';
				} elseif ( 'updated' === $res ) {
					$notice = 'rules_updated';
				} else {
					$notice = 'rules_up_to_date';
				}
				$tab = 'settings';
				break;

			case 'check_plugin_update':
				$res = PluginUpdater::check_now();
				if ( is_wp_error( $res ) ) {
					$notice = 'plugin_update_failed';
				} elseif ( 'available' === $res ) {
					$notice = 'plugin_update_available';
				} else {
					$notice = 'plugin_up_to_date';
				}
				$tab = 'settings';
				break;

			case 'delete_internal':
				$this->repository->delete_internal_rows();
				$notice = 'internal_cleaned';
				break;

			case 'refresh_all_origins':
				$this->repository->flag_refresh_all_origins();
				$notice = 'all_origins_queued';
				$tab    = 'settings';
				break;

			case 'reset_stats':
				$this->repository->reset_stats();
				$notice = 'stats_reset';
				$tab    = 'settings';
				break;

			case 'clear_registry':
				$this->repository->clear_all();
				$notice = 'registry_cleared';
				$tab    = 'settings';
				break;

			case 'purge_and_deactivate':
				if ( ! function_exists( 'deactivate_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				Schema::purge_all();
				deactivate_plugins( SRM_BASENAME );
				wp_safe_redirect( admin_url( 'plugins.php?deactivate=true' ) );
				exit;
		}

		$this->redirect( $tab, $notice, $return_url );
	}

	/**
	 * Renders the main plugin management screen.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما دسترسی لازم برای مشاهده این صفحه را ندارید.', 'smart-request-manager' ) );
		}

		$srm_settings       = $this->settings->get( true );
		$srm_is_bypass      = $this->settings->is_bypass_active( $srm_settings );
		$srm_left_min       = $this->settings->bypass_minutes_left( $srm_settings );
		$srm_kpi            = $this->repository->get_summary();
		$srm_metrics        = $this->repository->get_storage_metrics();
		$srm_internal_count = $this->repository->count_internal_rows();
		$srm_base_url       = admin_url( 'options-general.php?page=' . SRM_PAGE_SLUG );

		$srm_prefs   = $this->screen_options->get_prefs();
		$srm_columns = $this->screen_options->get_columns();
		$srm_hidden  = $this->screen_options->get_hidden_columns();
		$srm_per_pg  = $this->screen_options->get_per_page();

		$srm_tab = isset( $_GET['srm_tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['srm_tab'] ) ) : 'rules';
		if ( ! in_array( $srm_tab, array( 'rules', 'manual', 'settings' ), true ) ) {
			$srm_tab = 'rules';
		}

		if ( 'settings' === $srm_tab ) {
			RulesUpdater::maybe_auto_check();
		}

		$srm_rules_info    = RulesStore::get_active_info();
		$srm_rules_meta    = RulesUpdater::get_meta();
		$srm_update_status = PluginUpdater::get_status();

		$srm_msg_key  = isset( $_GET['srm_msg'] ) ? sanitize_key( (string) wp_unslash( $_GET['srm_msg'] ) ) : '';
		$srm_messages = $this->notice_messages();

		$srm_filters = array(
			'search' => isset( $_GET['srm_q'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_GET['srm_q'] ) ) ) : '',
			'status' => isset( $_GET['srm_status'] ) ? sanitize_key( (string) wp_unslash( $_GET['srm_status'] ) ) : '',
			'ctx'    => isset( $_GET['srm_ctx'] ) ? sanitize_key( (string) wp_unslash( $_GET['srm_ctx'] ) ) : '',
			'risk'   => isset( $_GET['srm_risk'] ) ? sanitize_key( (string) wp_unslash( $_GET['srm_risk'] ) ) : '',
			'type'   => isset( $_GET['srm_type'] ) ? sanitize_key( (string) wp_unslash( $_GET['srm_type'] ) ) : '',
			'comp'   => isset( $_GET['srm_comp'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['srm_comp'] ) ) : '',
			'sort'   => isset( $_GET['srm_sort'] ) ? sanitize_key( (string) wp_unslash( $_GET['srm_sort'] ) ) : 'default',
			'paged'  => isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1,
		);

		$srm_current_url = add_query_arg(
			array_filter(
				array(
					'page'       => SRM_PAGE_SLUG,
					'srm_tab'    => $srm_tab,
					'srm_q'      => $srm_filters['search'],
					'srm_status' => $srm_filters['status'],
					'srm_ctx'    => $srm_filters['ctx'],
					'srm_risk'   => $srm_filters['risk'],
					'srm_type'   => $srm_filters['type'],
					'srm_comp'   => $srm_filters['comp'],
					'srm_sort'   => 'default' !== $srm_filters['sort'] ? $srm_filters['sort'] : '',
					'paged'      => $srm_filters['paged'] > 1 ? $srm_filters['paged'] : '',
				),
				static fn( $v ): bool => '' !== $v
			),
			admin_url( 'options-general.php' )
		);

		$srm_presenter  = null;
		$srm_result     = null;
		$srm_components = array();

		if ( 'rules' === $srm_tab ) {
			$srm_presenter  = new OriginPresenter();
			$srm_result     = $this->repository->query_requests(
				array_merge( $srm_filters, array( 'per_page' => $srm_per_pg ) )
			);
			$srm_components = $this->repository->get_distinct_components();
		}

		require SRM_DIR . 'includes/Admin/views/page-layout.php';
	}

	/**
	 * Validates and inserts a manual external domain/path rule.
	 */
	private function handle_add_manual(): string {
		$raw_host   = isset( $_POST['manual_host'] ) ? trim( (string) wp_unslash( $_POST['manual_host'] ) ) : '';
		$raw_host   = (string) preg_replace( '#^https?://#i', '', $raw_host );
		$host_parts = explode( '/', $raw_host );
		$host       = UrlNormalizer::normalize_host( sanitize_text_field( $host_parts[0] ) );

		$is_valid_host = '' !== $host && (
			1 === preg_match( '/^[a-z0-9.-]+$/', $host ) ||
			false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP )
		);

		if ( ! $is_valid_host ) {
			return 'invalid_host';
		}

		if ( UrlNormalizer::is_internal_host( $host ) ) {
			return 'internal_host';
		}

		$raw_path = isset( $_POST['manual_path'] ) ? trim( (string) wp_unslash( $_POST['manual_path'] ) ) : '*';
		$path     = ( '' === $raw_path || '*' === $raw_path ) ? '*' : UrlNormalizer::normalize_path( $raw_path );
		$path     = UrlNormalizer::substr( $path, 240 );

		$status = isset( $_POST['manual_status'] ) ? sanitize_key( (string) wp_unslash( $_POST['manual_status'] ) ) : 'allow';
		if ( ! in_array( $status, array( 'allow', 'block', 'timeout' ), true ) ) {
			$status = 'allow';
		}

		$scope = isset( $_POST['manual_scope'] ) ? sanitize_key( (string) wp_unslash( $_POST['manual_scope'] ) ) : 'all';
		if ( ! in_array( $scope, array( 'all', 'admin', 'frontend', 'cron', 'rest' ), true ) ) {
			$scope = 'all';
		}

		$timeout = isset( $_POST['manual_timeout'] ) ? max( 1, min( 15, absint( wp_unslash( $_POST['manual_timeout'] ) ) ) ) : 2;
		$note    = isset( $_POST['manual_note'] ) ? UrlNormalizer::substr( sanitize_text_field( (string) wp_unslash( $_POST['manual_note'] ) ), 250 ) : '';

		$this->repository->upsert_manual_rule( $host, $path, $status, $scope, $timeout, $note );

		return 'manual_added';
	}

	/**
	 * Redirects back to the exact filtered/paginated screen when possible.
	 */
	private function redirect( string $tab, string $notice, string $return_url = '' ): void {
		$fallback = add_query_arg(
			array(
				'page'    => SRM_PAGE_SLUG,
				'srm_tab' => $tab,
			),
			admin_url( 'options-general.php' )
		);

		$target = '' !== $return_url ? wp_validate_redirect( $return_url, $fallback ) : $fallback;
		$target = remove_query_arg( 'srm_msg', $target );
		$target = add_query_arg( 'srm_msg', $notice, $target );

		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Returns localized feedback notices.
	 *
	 * @return array<string, string>
	 */
	private function notice_messages(): array {
		return array(
			'rules_saved'             => __( 'تغییرات قوانین با موفقیت ذخیره شد.', 'smart-request-manager' ),
			'manual_added'            => __( 'قانون دستی ثبت شد.', 'smart-request-manager' ),
			'invalid_host'            => __( 'دامنه یا نشانی IP واردشده معتبر نیست.', 'smart-request-manager' ),
			'internal_host'           => __( 'درخواست‌های داخلی سایت (دامنه خود سایت، localhost یا IP محلی) توسط افزونه نادیده گرفته می‌شوند و امکان ثبت قانون برای آن‌ها وجود ندارد.', 'smart-request-manager' ),
			'deleted'                 => __( 'رکورد از فهرست حذف شد (در صورت فراخوانی مجدد دوباره ثبت خواهد شد).', 'smart-request-manager' ),
			'origin_queued'           => __( 'این درخواست برای بررسی مجدد منشأ و علت علامت‌گذاری شد. با اجرای بعدی آن، اطلاعات به‌روزرسانی می‌شود.', 'smart-request-manager' ),
			'all_origins_queued'      => __( 'تمام درخواست‌های غیر دستی برای ردیابی پیشرفته مجدد (علت، زنجیره هوک و Stack Trace) صف‌بندی شدند.', 'smart-request-manager' ),
			'internal_cleaned'        => __( 'رکوردهای داخلی قدیمی با موفقیت پاک‌سازی شدند.', 'smart-request-manager' ),
			'marked_seen'             => __( 'تمام درخواست‌های جدید به‌عنوان بررسی‌شده علامت خوردند.', 'smart-request-manager' ),
			'bypass_on'               => __( 'آزادسازی موقت فعال شد. تا پایان مدت تعیین‌شده همه درخواست‌ها بدون محدودیت عبور می‌کنند.', 'smart-request-manager' ),
			'bypass_off'              => __( 'آزادسازی موقت لغو شد و قوانین دوباره اعمال می‌شوند.', 'smart-request-manager' ),
			'settings_saved'          => __( 'تنظیمات افزونه ذخیره شد.', 'smart-request-manager' ),
			'rules_updated'           => __( 'دیتابیس تحلیل و شناسایی با موفقیت به آخرین نسخه امضاشده بروزرسانی شد.', 'smart-request-manager' ),
			'rules_up_to_date'        => __( 'دیتابیس تحلیل و شناسایی در حال حاضر کاملاً به‌روز است.', 'smart-request-manager' ),
			'rules_update_failed'     => __( 'بروزرسانی دیتابیس تحلیل ناموفق بود؛ جزئیات خطا در تب تنظیمات نمایش داده شده است.', 'smart-request-manager' ),
			'plugin_update_available' => __( 'بروزرسانی جدیدی برای افزونه موجود است. می‌توانید از صفحه افزونه‌های وردپرس آن را نصب کنید.', 'smart-request-manager' ),
			'plugin_up_to_date'       => __( 'افزونه در حال حاضر به‌روز است.', 'smart-request-manager' ),
			'plugin_update_failed'    => __( 'بررسی بروزرسانی افزونه ناموفق بود؛ جزئیات خطا در تب تنظیمات نمایش داده شده است.', 'smart-request-manager' ),
			'stats_reset'             => __( 'آمار تعداد و زمان پاسخ بازنشانی شد. قوانین و اطلاعات منشأ حفظ شدند.', 'smart-request-manager' ),
			'registry_cleared'        => __( 'تمام رکوردهای ثبت‌شده پاک‌سازی شدند.', 'smart-request-manager' ),
		);
	}
}