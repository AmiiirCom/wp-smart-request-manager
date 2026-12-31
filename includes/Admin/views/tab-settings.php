<?php
/**
 * Plugin settings, database health metrics, remote rules & plugin updater, and maintenance tools view.
 *
 * @package SmartRequestManager
 *
 * @var array<string, int>   $srm_settings
 * @var array<string, mixed> $srm_metrics
 * @var int                  $srm_internal_count
 * @var array<string, mixed> $srm_rules_info
 * @var array<string, mixed> $srm_rules_meta
 * @var array<string, mixed> $srm_update_status
 */

declare( strict_types=1 );

use SmartRequestManager\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$srm_table_name = Schema::table_name();
$srm_total_kb   = round( (float) $srm_metrics['table_kb'] + (float) $srm_metrics['index_kb'] + (float) $srm_metrics['settings_kb'], 2 );
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="srm-card">
	<input type="hidden" name="action" value="srm_action">
	<input type="hidden" name="srm_tab" value="settings">
	<?php wp_nonce_field( 'srm_admin_action', 'srm_nonce' ); ?>

	<h2 class="srm-card-title"><?php esc_html_e( 'تنظیمات عملکرد', 'smart-request-manager' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'درخواست‌های داخلی سایت (دامنه خود سایت، localhost و IPهای خصوصی) به‌صورت خودکار نادیده گرفته می‌شوند. تنظیمات ستون‌ها، تعداد ردیف و بخش‌های نمایشی در دکمه «تنظیمات صفحه» بالای صفحه قرار دارد.', 'smart-request-manager' ); ?>
	</p>

	<table class="form-table">
		<tr>
			<th scope="row"><?php esc_html_e( 'وضعیت افزونه', 'smart-request-manager' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $srm_settings['enabled'] ) ); ?>>
					<?php esc_html_e( 'فعال‌بودن رهگیری و اعمال قوانین روی درخواست‌های خارجی HTTP', 'smart-request-manager' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'حالت یادگیری', 'smart-request-manager' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="learning" value="1" <?php checked( ! empty( $srm_settings['learning'] ) ); ?>>
					<?php esc_html_e( 'ثبت خودکار درخواست‌های خارجی جدید با حالت پیش‌فرض «آزاد»', 'smart-request-manager' ); ?>
				</label>
				<p class="description">
					<?php esc_html_e( 'در صورت خاموش‌کردن، فقط قوانین قبلی اعمال و پایش می‌شوند و رکورد جدیدی ایجاد نمی‌گردد.', 'smart-request-manager' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'نمایش در نوار مدیریت', 'smart-request-manager' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="show_admin_bar" value="1" <?php checked( ! empty( $srm_settings['show_admin_bar'] ) ); ?>>
					<?php esc_html_e( 'نمایش یادآور در Admin Bar هنگام فعال‌بودن آزادسازی موقت', 'smart-request-manager' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-max-entries"><?php esc_html_e( 'سقف تعداد رکوردها', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-max-entries" type="number" min="50" max="2000" name="max_entries" value="<?php echo esc_attr( (string) $srm_settings['max_entries'] ); ?>" class="small-text">
				<p class="description">
					<?php esc_html_e( 'برای جلوگیری از رشد بی‌رویه جدول و کش قوانین (بین ۵۰ تا ۲۰۰۰، پیشنهاد: ۲۵۰).', 'smart-request-manager' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-throttle"><?php esc_html_e( 'فاصله ثبت آمار (ثانیه)', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-throttle" type="number" min="30" max="3600" name="throttle_seconds" value="<?php echo esc_attr( (string) $srm_settings['throttle_seconds'] ); ?>" class="small-text">
				<p class="description">
					<?php esc_html_e( 'حداقل فاصله زمانی بین دو نوشتن آمار تکراری در فرانت‌اند برای کاهش بار دیتابیس (بین ۳۰ تا ۳۶۰۰).', 'smart-request-manager' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-slow-ms"><?php esc_html_e( 'آستانه کندی (میلی‌ثانیه)', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-slow-ms" type="number" min="200" max="15000" name="slow_ms" value="<?php echo esc_attr( (string) $srm_settings['slow_ms'] ); ?>" class="small-text">
				<p class="description">
					<?php esc_html_e( 'درخواست‌هایی که سقف زمان پاسخ آن‌ها از این عدد بیشتر باشد به‌عنوان «کند» علامت می‌خورند.', 'smart-request-manager' ); ?>
				</p>
			</td>
		</tr>
	</table>

	<p class="submit">
		<button type="submit" name="srm_task" value="save_settings" class="button button-primary">
			<?php esc_html_e( 'ذخیره تنظیمات', 'smart-request-manager' ); ?>
		</button>
	</p>

	<hr class="srm-divider">

	<h2 class="srm-card-title"><?php esc_html_e( 'بروزرسانی امن از GitHub', 'smart-request-manager' ); ?></h2>
	<div class="srm-metrics-grid">
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'وضعیت بروزرسانی افزونه', 'smart-request-manager' ); ?></span>
			<span class="srm-metric-val">
				<?php if ( ! empty( $srm_update_status['has_update'] ) ) : ?>
					<strong><?php esc_html_e( 'بروزرسانی جدید آماده است', 'smart-request-manager' ); ?></strong>
				<?php elseif ( ! empty( $srm_update_status['checked_ok'] ) ) : ?>
					<?php esc_html_e( 'افزونه به‌روز است', 'smart-request-manager' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'آماده بررسی', 'smart-request-manager' ); ?>
				<?php endif; ?>
			</span>
			<?php if ( (int) $srm_update_status['last_check'] > 0 ) : ?>
				<span class="srm-metric-label">
					<?php
					printf(
						/* translators: %s: human readable diff. */
						esc_html__( 'آخرین بررسی: %s پیش', 'smart-request-manager' ),
						esc_html( human_time_diff( (int) $srm_update_status['last_check'], time() ) )
					);
					?>
				</span>
			<?php endif; ?>
			<?php if ( '' !== (string) $srm_update_status['last_error'] ) : ?>
				<span class="srm-metric-val srm-text-danger"><?php echo esc_html( (string) $srm_update_status['last_error'] ); ?></span>
			<?php endif; ?>
			<?php if ( ! empty( $srm_update_status['has_update'] ) ) : ?>
				<a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>" class="button button-small button-primary" style="align-self:flex-start;margin-top:4px;">
					<?php esc_html_e( 'رفتن به صفحه افزونه‌ها برای نصب', 'smart-request-manager' ); ?>
				</a>
			<?php endif; ?>
		</div>

		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'دیتابیس تحلیل و شناسایی', 'smart-request-manager' ); ?></span>
			<span class="srm-metric-val">
				<?php
				printf(
					/* translators: 1: rules count, 2: error patterns count. */
					esc_html__( '%1$d قاعده و %2$d الگوی خطا', 'smart-request-manager' ),
					(int) $srm_rules_info['rules_count'],
					(int) $srm_rules_info['errors_count']
				);
				?>
			</span>
			<span class="srm-metric-label">
				<?php
				echo esc_html(
					'remote' === $srm_rules_info['source']
						? __( 'منبع: ریموت GitHub (تأییدشده با Ed25519)', 'smart-request-manager' )
						: ( 'bundled' === $srm_rules_info['source']
							? __( 'منبع: نسخه پایه همراه افزونه', 'smart-request-manager' )
							: __( 'منبع: تحلیل کلیدواژه‌ای پیش‌فرض', 'smart-request-manager' ) )
				);
				?>
			</span>
			<code class="srm-metric-code"><?php echo esc_html( (string) $srm_rules_info['version'] ); ?></code>
			<?php if ( '' !== (string) $srm_rules_meta['last_error'] ) : ?>
				<span class="srm-metric-val srm-text-danger"><?php echo esc_html( (string) $srm_rules_meta['last_error'] ); ?></span>
			<?php endif; ?>
		</div>
	</div>
	<p class="srm-danger-actions">
		<button type="submit" name="srm_task" value="check_plugin_update" class="button">
			<?php esc_html_e( 'بررسی آپدیت افزونه', 'smart-request-manager' ); ?>
		</button>
		<button type="submit" name="srm_task" value="update_rules" class="button">
			<?php esc_html_e( 'بررسی و بروزرسانی دیتابیس تحلیل', 'smart-request-manager' ); ?>
		</button>
	</p>

	<hr class="srm-divider">

	<h2 class="srm-card-title"><?php esc_html_e( 'وضعیت ذخیره‌سازی دیتابیس', 'smart-request-manager' ); ?></h2>
	<div class="srm-metrics-grid">
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'جدول اختصاصی', 'smart-request-manager' ); ?></span>
			<code class="srm-metric-code"><?php echo esc_html( $srm_table_name ); ?></code>
			<span class="srm-metric-val">
				<?php
				printf(
					/* translators: 1: kilobytes, 2: row count. */
					esc_html__( '%1$s KB (%2$d رکورد)', 'smart-request-manager' ),
					esc_html( number_format_i18n( (float) $srm_metrics['table_kb'], 2 ) ),
					(int) $srm_metrics['rows']
				);
				?>
			</span>
		</div>
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'کش قوانین (بدون autoload)', 'smart-request-manager' ); ?></span>
			<code class="srm-metric-code"><?php echo esc_html( SRM_OPTION_RULE_INDEX ); ?></code>
			<span class="srm-metric-val"><?php echo esc_html( number_format_i18n( (float) $srm_metrics['index_kb'], 2 ) . ' KB' ); ?></span>
		</div>
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'تنظیمات (بدون autoload)', 'smart-request-manager' ); ?></span>
			<code class="srm-metric-code"><?php echo esc_html( SRM_OPTION_SETTINGS ); ?></code>
			<span class="srm-metric-val"><?php echo esc_html( number_format_i18n( (float) $srm_metrics['settings_kb'], 2 ) . ' KB' ); ?></span>
		</div>
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'مصرف کل', 'smart-request-manager' ); ?></span>
			<strong class="srm-metric-total"><?php echo esc_html( number_format_i18n( $srm_total_kb, 2 ) . ' KB' ); ?></strong>
			<span class="srm-metric-val"><?php esc_html_e( 'autoload: 0 B', 'smart-request-manager' ); ?></span>
		</div>
	</div>

	<hr class="srm-divider">

	<h2 class="srm-card-title"><?php esc_html_e( 'ابزارهای نگهداری و پاک‌سازی', 'smart-request-manager' ); ?></h2>
	<div class="srm-danger-actions">
		<?php if ( $srm_internal_count > 0 ) : ?>
			<button type="submit" name="srm_task" value="delete_internal" class="button">
				<?php
				printf(
					/* translators: %d: count of legacy internal rows. */
					esc_html__( 'پاک‌سازی رکوردهای داخلی قدیمی (%d)', 'smart-request-manager' ),
					(int) $srm_internal_count
				);
				?>
			</button>
		<?php endif; ?>

		<button type="submit" name="srm_task" value="refresh_all_origins" class="button" data-srm-confirm="<?php esc_attr_e( 'تمام درخواست‌های غیر دستی در اجرای بعدی مجدداً برای علت، هوک‌ها و Stack Trace بررسی شوند؟', 'smart-request-manager' ); ?>">
			<?php esc_html_e( 'بررسی مجدد منشأ همه رکوردها', 'smart-request-manager' ); ?>
		</button>

		<button type="submit" name="srm_task" value="reset_stats" class="button" data-srm-confirm="<?php esc_attr_e( 'آمار تعداد و زمان پاسخ بازنشانی شود؟ قوانین و اطلاعات منشأ حفظ می‌شوند.', 'smart-request-manager' ); ?>">
			<?php esc_html_e( 'بازنشانی آمارها', 'smart-request-manager' ); ?>
		</button>

		<button type="submit" name="srm_task" value="clear_registry" class="button srm-btn-danger" data-srm-confirm="<?php esc_attr_e( 'تمام رکوردها و قوانین ثبت‌شده پاک شوند؟ این عملیات قابل بازگشت نیست.', 'smart-request-manager' ); ?>">
			<?php esc_html_e( 'پاک‌سازی کل فهرست', 'smart-request-manager' ); ?>
		</button>

		<button type="submit" name="srm_task" value="purge_and_deactivate" class="button srm-btn-danger" data-srm-confirm="<?php esc_attr_e( 'جدول دیتابیس و تمام تنظیمات حذف شده و افزونه غیرفعال شود؟', 'smart-request-manager' ); ?>">
			<?php esc_html_e( 'حذف کامل داده‌ها و غیرفعال‌سازی', 'smart-request-manager' ); ?>
		</button>
	</div>
</form>