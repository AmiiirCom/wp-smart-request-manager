<?php
/**
 * Plugin settings, database health metrics, updater, and maintenance tools view.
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

	<h2 class="srm-card-title"><?php esc_html_e( 'تنظیمات عمومی', 'smart-request-manager' ); ?></h2>

	<table class="form-table">
		<tr>
			<th scope="row"><?php esc_html_e( 'فعال‌سازی افزونه', 'smart-request-manager' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $srm_settings['enabled'] ) ); ?>>
					<?php esc_html_e( 'پایش و اعمال قوانین روی درخواست‌های خارجی', 'smart-request-manager' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'ثبت خودکار', 'smart-request-manager' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="learning" value="1" <?php checked( ! empty( $srm_settings['learning'] ) ); ?>>
					<?php esc_html_e( 'افزودن خودکار درخواست‌های جدید به‌صورت مجاز', 'smart-request-manager' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'نوار مدیریت', 'smart-request-manager' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="show_admin_bar" value="1" <?php checked( ! empty( $srm_settings['show_admin_bar'] ) ); ?>>
					<?php esc_html_e( 'نمایش وضعیت آزادسازی موقت در نوار مدیریت', 'smart-request-manager' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-max-entries"><?php esc_html_e( 'سقف تعداد موارد', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-max-entries" type="number" min="50" max="2000" name="max_entries" value="<?php echo esc_attr( (string) $srm_settings['max_entries'] ); ?>" class="small-text">
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-throttle"><?php esc_html_e( 'فاصله ثبت آمار (ثانیه)', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-throttle" type="number" min="30" max="3600" name="throttle_seconds" value="<?php echo esc_attr( (string) $srm_settings['throttle_seconds'] ); ?>" class="small-text">
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-slow-ms"><?php esc_html_e( 'آستانه کندی (میلی‌ثانیه)', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-slow-ms" type="number" min="200" max="15000" name="slow_ms" value="<?php echo esc_attr( (string) $srm_settings['slow_ms'] ); ?>" class="small-text">
			</td>
		</tr>
	</table>

	<p class="submit">
		<button type="submit" name="srm_task" value="save_settings" class="button button-primary">
			<?php esc_html_e( 'ذخیره تنظیمات', 'smart-request-manager' ); ?>
		</button>
	</p>

	<hr class="srm-divider">

	<h2 class="srm-card-title"><?php esc_html_e( 'به‌روزرسانی', 'smart-request-manager' ); ?></h2>
	<div class="srm-metrics-grid">
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'وضعیت افزونه', 'smart-request-manager' ); ?></span>
			<span class="srm-metric-val">
				<?php if ( ! empty( $srm_update_status['has_update'] ) ) : ?>
					<strong><?php esc_html_e( 'به‌روزرسانی جدید موجود است', 'smart-request-manager' ); ?></strong>
				<?php elseif ( ! empty( $srm_update_status['checked_ok'] ) ) : ?>
					<?php esc_html_e( 'به‌روز است', 'smart-request-manager' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'بررسی نشده', 'smart-request-manager' ); ?>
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
					<?php esc_html_e( 'نصب از صفحه افزونه‌ها', 'smart-request-manager' ); ?>
				</a>
			<?php endif; ?>
		</div>

		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'پایگاه داده تحلیل', 'smart-request-manager' ); ?></span>
			<span class="srm-metric-val">
				<?php
				printf(
					/* translators: 1: rules count, 2: error patterns count. */
					esc_html__( '%1$d قاعده، %2$d الگوی خطا', 'smart-request-manager' ),
					(int) $srm_rules_info['rules_count'],
					(int) $srm_rules_info['errors_count']
				);
				?>
			</span>
			<span class="srm-metric-label">
				<?php
				echo esc_html(
					'remote' === $srm_rules_info['source']
						? __( 'منبع: گیتهاب (امضای معتبر)', 'smart-request-manager' )
						: ( 'bundled' === $srm_rules_info['source']
							? __( 'منبع: فایل داخلی افزونه', 'smart-request-manager' )
							: __( 'منبع: تحلیل پیش‌فرض', 'smart-request-manager' ) )
				);
				?>
			</span>
			<?php if ( '' !== (string) $srm_rules_meta['last_error'] ) : ?>
				<span class="srm-metric-val srm-text-danger"><?php echo esc_html( (string) $srm_rules_meta['last_error'] ); ?></span>
			<?php endif; ?>
		</div>
	</div>
	<p class="srm-danger-actions">
		<button type="submit" name="srm_task" value="check_plugin_update" class="button">
			<?php esc_html_e( 'بررسی به‌روزرسانی افزونه', 'smart-request-manager' ); ?>
		</button>
		<button type="submit" name="srm_task" value="update_rules" class="button">
			<?php esc_html_e( 'به‌روزرسانی پایگاه داده تحلیل', 'smart-request-manager' ); ?>
		</button>
	</p>

	<hr class="srm-divider">

	<h2 class="srm-card-title"><?php esc_html_e( 'فضای ذخیره‌سازی', 'smart-request-manager' ); ?></h2>
	<div class="srm-metrics-grid">
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'جدول افزونه', 'smart-request-manager' ); ?></span>
			<code class="srm-metric-code"><?php echo esc_html( $srm_table_name ); ?></code>
			<span class="srm-metric-val">
				<?php
				printf(
					/* translators: 1: kilobytes, 2: row count. */
					esc_html__( '%1$s کیلوبایت (%2$d مورد)', 'smart-request-manager' ),
					esc_html( number_format_i18n( (float) $srm_metrics['table_kb'], 2 ) ),
					(int) $srm_metrics['rows']
				);
				?>
			</span>
		</div>
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'حافظه موقت قوانین', 'smart-request-manager' ); ?></span>
			<code class="srm-metric-code"><?php echo esc_html( SRM_OPTION_RULE_INDEX ); ?></code>
			<span class="srm-metric-val">
				<?php
				printf(
					/* translators: %s: kilobytes. */
					esc_html__( '%s کیلوبایت', 'smart-request-manager' ),
					esc_html( number_format_i18n( (float) $srm_metrics['index_kb'], 2 ) )
				);
				?>
			</span>
		</div>
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'تنظیمات', 'smart-request-manager' ); ?></span>
			<code class="srm-metric-code"><?php echo esc_html( SRM_OPTION_SETTINGS ); ?></code>
			<span class="srm-metric-val">
				<?php
				printf(
					/* translators: %s: kilobytes. */
					esc_html__( '%s کیلوبایت', 'smart-request-manager' ),
					esc_html( number_format_i18n( (float) $srm_metrics['settings_kb'], 2 ) )
				);
				?>
			</span>
		</div>
		<div class="srm-metric-item">
			<span class="srm-metric-label"><?php esc_html_e( 'حجم کل', 'smart-request-manager' ); ?></span>
			<strong class="srm-metric-total">
				<?php
				printf(
					/* translators: %s: kilobytes. */
					esc_html__( '%s کیلوبایت', 'smart-request-manager' ),
					esc_html( number_format_i18n( $srm_total_kb, 2 ) )
				);
				?>
			</strong>
		</div>
	</div>

	<hr class="srm-divider">

	<h2 class="srm-card-title"><?php esc_html_e( 'نگهداری و پاک‌سازی', 'smart-request-manager' ); ?></h2>
	<div class="srm-danger-actions">
		<?php if ( $srm_internal_count > 0 ) : ?>
			<button type="submit" name="srm_task" value="delete_internal" class="button">
				<?php
				printf(
					/* translators: %d: count of legacy internal rows. */
					esc_html__( 'پاک‌سازی موارد داخلی (%d)', 'smart-request-manager' ),
					(int) $srm_internal_count
				);
				?>
			</button>
		<?php endif; ?>

		<button type="submit" name="srm_task" value="refresh_all_origins" class="button" data-srm-confirm="<?php esc_attr_e( 'همه موارد غیر دستی مجدداً بررسی شوند؟', 'smart-request-manager' ); ?>">
			<?php esc_html_e( 'بررسی مجدد منشأها', 'smart-request-manager' ); ?>
		</button>

		<button type="submit" name="srm_task" value="reset_stats" class="button" data-srm-confirm="<?php esc_attr_e( 'همه آمارها بازنشانی شوند؟', 'smart-request-manager' ); ?>">
			<?php esc_html_e( 'بازنشانی آمارها', 'smart-request-manager' ); ?>
		</button>

		<button type="submit" name="srm_task" value="clear_registry" class="button srm-btn-danger" data-srm-confirm="<?php esc_attr_e( 'کل فهرست پاک شود؟', 'smart-request-manager' ); ?>">
			<?php esc_html_e( 'پاک‌سازی فهرست', 'smart-request-manager' ); ?>
		</button>

		<button type="submit" name="srm_task" value="purge_and_deactivate" class="button srm-btn-danger" data-srm-confirm="<?php esc_attr_e( 'همه داده‌ها حذف و افزونه غیرفعال شود؟', 'smart-request-manager' ); ?>">
			<?php esc_html_e( 'حذف داده‌ها و غیرفعال‌سازی', 'smart-request-manager' ); ?>
		</button>
	</div>
</form>