<?php
/**
 * Main admin page layout wrapper.
 *
 * @package SmartRequestManager
 *
 * @var array<string, int>    $srm_settings
 * @var bool                  $srm_is_bypass
 * @var int                   $srm_left_min
 * @var array<string, int>    $srm_kpi
 * @var array<string, mixed>  $srm_metrics
 * @var int                   $srm_internal_count
 * @var string                $srm_base_url
 * @var string                $srm_current_url
 * @var string                $srm_tab
 * @var string                $srm_msg_key
 * @var array<string, string> $srm_messages
 * @var array<string, int>    $srm_prefs
 * @var array<string, string> $srm_columns
 * @var list<string>          $srm_hidden
 * @var array<string, mixed>  $srm_filters
 * @var array<string, mixed>  $srm_rules_info
 * @var array<string, mixed>  $srm_rules_meta
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$srm_active_status = $srm_filters['status'] ?? '';
$srm_total_kb      = round( (float) $srm_metrics['table_kb'] + (float) $srm_metrics['index_kb'] + (float) $srm_metrics['settings_kb'], 2 );
$srm_error_notices = array( 'invalid_host', 'internal_host', 'rules_update_failed', 'plugin_update_failed' );
$srm_wrap_classes  = 'wrap srm-wrap';
if ( ! empty( $srm_prefs['compact_mode'] ) ) {
	$srm_wrap_classes .= ' srm-compact';
}
?>
<div class="<?php echo esc_attr( $srm_wrap_classes ); ?>" id="srm-root">
	<header class="srm-header">
		<div class="srm-header-title">
			<h1><?php esc_html_e( 'مدیریت درخواست هوشمند', 'smart-request-manager' ); ?></h1>
			<p class="srm-subtitle">
				<?php esc_html_e( 'پایش و کنترل فقط درخواست‌های خروجی خارجی HTTP با ردیابی دقیق منشأ، علت و زنجیره هوک‌ها — درخواست‌های داخلی سایت نادیده گرفته می‌شوند.', 'smart-request-manager' ); ?>
			</p>
		</div>
		<div class="srm-header-meta">
			<span class="srm-db-chip">
				<span class="dashicons dashicons-database" aria-hidden="true"></span>
				<?php
				printf(
					/* translators: 1: total KB, 2: row count. */
					esc_html__( 'حجم کل: %1$s KB (%2$d رکورد) — autoload: 0 B', 'smart-request-manager' ),
					esc_html( number_format_i18n( $srm_total_kb, 2 ) ),
					(int) $srm_metrics['rows']
				);
				?>
			</span>
		</div>
	</header>

	<?php if ( '' !== $srm_msg_key && isset( $srm_messages[ $srm_msg_key ] ) ) : ?>
		<div class="notice <?php echo in_array( $srm_msg_key, $srm_error_notices, true ) ? 'notice-error' : 'notice-success'; ?> is-dismissible">
			<p><?php echo esc_html( $srm_messages[ $srm_msg_key ] ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( empty( $srm_settings['enabled'] ) ) : ?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'هشدار:', 'smart-request-manager' ); ?></strong>
				<?php esc_html_e( 'سوئیچ اصلی افزونه خاموش است؛ در حال حاضر هیچ درخواستی شناسایی یا محدود نمی‌شود.', 'smart-request-manager' ); ?>
			</p>
		</div>
	<?php elseif ( $srm_is_bypass ) : ?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'آزادسازی موقت فعال است:', 'smart-request-manager' ); ?></strong>
				<?php
				printf(
					/* translators: %d: remaining minutes. */
					esc_html__( 'تا حدود %d دقیقه دیگر تمام درخواست‌ها بدون مسدودسازی یا محدودیت تایم‌اوت اجرا می‌شوند.', 'smart-request-manager' ),
					(int) $srm_left_min
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<?php if ( $srm_internal_count > 0 ) : ?>
		<div class="notice notice-info srm-inline-notice">
			<p>
				<?php
				printf(
					/* translators: %d: count of legacy internal rows. */
					esc_html__( '%d رکورد داخلی قدیمی (از نسخه قبلی) در جدول وجود دارد. افزونه دیگر درخواست‌های داخلی را رهگیری نمی‌کند.', 'smart-request-manager' ),
					(int) $srm_internal_count
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="srm_action">
				<input type="hidden" name="srm_tab" value="<?php echo esc_attr( $srm_tab ); ?>">
				<input type="hidden" name="srm_return_url" value="<?php echo esc_url( $srm_current_url ); ?>">
				<?php wp_nonce_field( 'srm_admin_action', 'srm_nonce' ); ?>
				<button type="submit" name="srm_task" value="delete_internal" class="button button-small">
					<?php esc_html_e( 'پاک‌سازی رکوردهای داخلی قدیمی', 'smart-request-manager' ); ?>
				</button>
			</form>
		</div>
	<?php endif; ?>

	<?php if ( $srm_kpi['total'] >= $srm_settings['max_entries'] ) : ?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'سقف رکوردها تکمیل شده است:', 'smart-request-manager' ); ?></strong>
				<?php esc_html_e( 'درخواست‌های کاملاً جدید تا زمان حذف چند مورد یا افزایش سقف در تب تنظیمات ثبت نمی‌شوند.', 'smart-request-manager' ); ?>
			</p>
		</div>
	<?php endif; ?>

	<section class="srm-kpis" data-srm-section="show_kpis" <?php echo empty( $srm_prefs['show_kpis'] ) ? 'hidden' : ''; ?> aria-label="<?php esc_attr_e( 'خلاصه وضعیت درخواست‌ها', 'smart-request-manager' ); ?>">
		<a href="<?php echo esc_url( add_query_arg( 'srm_tab', 'rules', $srm_base_url ) ); ?>" class="srm-kpi srm-kpi-total <?php echo ( 'rules' === $srm_tab && '' === $srm_active_status ) ? 'is-active' : ''; ?>">
			<span class="srm-kpi-label"><?php esc_html_e( 'کل خارجی‌ها', 'smart-request-manager' ); ?></span>
			<strong class="srm-kpi-value"><?php echo esc_html( number_format_i18n( $srm_kpi['total'] ) ); ?></strong>
		</a>
		<a href="<?php echo esc_url( add_query_arg( array( 'srm_tab' => 'rules', 'srm_status' => 'new' ), $srm_base_url ) ); ?>" class="srm-kpi srm-kpi-new <?php echo 'new' === $srm_active_status ? 'is-active' : ''; ?>">
			<span class="srm-kpi-label"><?php esc_html_e( 'جدید / بررسی‌نشده', 'smart-request-manager' ); ?></span>
			<strong class="srm-kpi-value"><?php echo esc_html( number_format_i18n( $srm_kpi['new'] ) ); ?></strong>
		</a>
		<a href="<?php echo esc_url( add_query_arg( array( 'srm_tab' => 'rules', 'srm_status' => 'allow' ), $srm_base_url ) ); ?>" class="srm-kpi srm-kpi-allow <?php echo 'allow' === $srm_active_status ? 'is-active' : ''; ?>">
			<span class="srm-kpi-label"><?php esc_html_e( 'آزاد', 'smart-request-manager' ); ?></span>
			<strong class="srm-kpi-value"><?php echo esc_html( number_format_i18n( $srm_kpi['allow'] ) ); ?></strong>
		</a>
		<a href="<?php echo esc_url( add_query_arg( array( 'srm_tab' => 'rules', 'srm_status' => 'managed' ), $srm_base_url ) ); ?>" class="srm-kpi srm-kpi-block <?php echo 'managed' === $srm_active_status ? 'is-active' : ''; ?>">
			<span class="srm-kpi-label"><?php esc_html_e( 'مسدود / تایم‌اوت', 'smart-request-manager' ); ?></span>
			<strong class="srm-kpi-value"><?php echo esc_html( number_format_i18n( $srm_kpi['blocked'] + $srm_kpi['timeout'] ) ); ?></strong>
		</a>
		<a href="<?php echo esc_url( add_query_arg( array( 'srm_tab' => 'rules', 'srm_status' => 'issues' ), $srm_base_url ) ); ?>" class="srm-kpi srm-kpi-issue <?php echo 'issues' === $srm_active_status ? 'is-active' : ''; ?>">
			<span class="srm-kpi-label"><?php esc_html_e( 'کند یا خطادار', 'smart-request-manager' ); ?></span>
			<strong class="srm-kpi-value"><?php echo esc_html( number_format_i18n( $srm_kpi['issues'] ) ); ?></strong>
		</a>
		<a href="<?php echo esc_url( add_query_arg( array( 'srm_tab' => 'rules', 'srm_status' => 'burst' ), $srm_base_url ) ); ?>" class="srm-kpi srm-kpi-burst <?php echo 'burst' === $srm_active_status ? 'is-active' : ''; ?>">
			<span class="srm-kpi-label"><?php esc_html_e( 'تکرار زیاد (N+1)', 'smart-request-manager' ); ?></span>
			<strong class="srm-kpi-value"><?php echo esc_html( number_format_i18n( $srm_kpi['burst'] ) ); ?></strong>
		</a>
	</section>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="srm-quickbar" data-srm-section="show_quickbar" <?php echo empty( $srm_prefs['show_quickbar'] ) ? 'hidden' : ''; ?>>
		<input type="hidden" name="action" value="srm_action">
		<input type="hidden" name="srm_tab" value="<?php echo esc_attr( $srm_tab ); ?>">
		<input type="hidden" name="srm_return_url" value="<?php echo esc_url( $srm_current_url ); ?>">
		<?php wp_nonce_field( 'srm_admin_action', 'srm_nonce' ); ?>

		<div class="srm-quickbar-group">
			<span class="srm-quickbar-label"><?php esc_html_e( 'اقدامات سریع:', 'smart-request-manager' ); ?></span>
			<button type="submit" name="srm_task" value="bypass_30" class="button">
				<?php esc_html_e( 'آزادسازی موقت ۳۰ دقیقه', 'smart-request-manager' ); ?>
			</button>
			<button type="submit" name="srm_task" value="bypass_60" class="button">
				<?php esc_html_e( 'آزادسازی موقت ۱ ساعت', 'smart-request-manager' ); ?>
			</button>
			<?php if ( $srm_is_bypass ) : ?>
				<button type="submit" name="srm_task" value="bypass_off" class="button button-secondary">
					<?php esc_html_e( 'لغو آزادسازی موقت', 'smart-request-manager' ); ?>
				</button>
			<?php endif; ?>
		</div>

		<div class="srm-quickbar-group">
			<span class="srm-screen-hint">
				<?php esc_html_e( 'برای تنظیم ستون‌ها، امکانات و تعداد ردیف، دکمه «تنظیمات صفحه» در بالای همین صفحه را باز کنید.', 'smart-request-manager' ); ?>
			</span>
			<?php if ( $srm_kpi['new'] > 0 ) : ?>
				<button type="submit" name="srm_task" value="mark_all_seen" class="button">
					<?php
					printf(
						/* translators: %d: count of new items. */
						esc_html__( 'بررسی‌شدن همه جدیدها (%d)', 'smart-request-manager' ),
						(int) $srm_kpi['new']
					);
					?>
				</button>
			<?php endif; ?>
		</div>
	</form>

	<nav class="nav-tab-wrapper srm-tabs" aria-label="<?php esc_attr_e( 'بخش‌های مدیریت درخواست هوشمند', 'smart-request-manager' ); ?>">
		<a href="<?php echo esc_url( add_query_arg( 'srm_tab', 'rules', $srm_base_url ) ); ?>" class="nav-tab <?php echo 'rules' === $srm_tab ? 'nav-tab-active' : ''; ?>">
			<?php
			printf(
				/* translators: %d: total recorded endpoints. */
				esc_html__( 'فهرست درخواست‌ها (%d)', 'smart-request-manager' ),
				(int) $srm_kpi['total']
			);
			?>
		</a>
		<a href="<?php echo esc_url( add_query_arg( 'srm_tab', 'manual', $srm_base_url ) ); ?>" class="nav-tab <?php echo 'manual' === $srm_tab ? 'nav-tab-active' : ''; ?>">
			<?php esc_html_e( 'افزودن قانون دستی', 'smart-request-manager' ); ?>
		</a>
		<a href="<?php echo esc_url( add_query_arg( 'srm_tab', 'settings', $srm_base_url ) ); ?>" class="nav-tab <?php echo 'settings' === $srm_tab ? 'nav-tab-active' : ''; ?>">
			<?php esc_html_e( 'تنظیمات و نگهداری', 'smart-request-manager' ); ?>
		</a>
	</nav>

	<div class="srm-tab-content">
		<?php
		if ( 'manual' === $srm_tab ) {
			require SRM_DIR . 'includes/Admin/views/tab-manual.php';
		} elseif ( 'settings' === $srm_tab ) {
			require SRM_DIR . 'includes/Admin/views/tab-settings.php';
		} else {
			require SRM_DIR . 'includes/Admin/views/tab-rules.php';
		}
		?>
	</div>
</div>