<?php
/**
 * Clean 6-column requests table with native WordPress Screen Options support
 * and one-click JSON rule template export for unknown endpoints.
 *
 * @package SmartRequestManager
 *
 * @var array<string, int>   $srm_settings
 * @var string               $srm_base_url
 * @var string               $srm_current_url
 * @var array<string, mixed> $srm_filters
 * @var array<string, int>   $srm_prefs
 * @var array<string, string> $srm_columns
 * @var list<string>         $srm_hidden
 * @var \SmartRequestManager\Admin\OriginPresenter $srm_presenter
 * @var array{items: list<array<string, mixed>>, total: int, total_pages: int, paged: int} $srm_result
 * @var list<array{component_type: string, component_slug: string}> $srm_components
 */

declare( strict_types=1 );

use SmartRequestManager\Admin\OriginPresenter;
use SmartRequestManager\ContextDetector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$srm_items         = $srm_result['items'];
$srm_total_items   = $srm_result['total'];
$srm_total_pages   = $srm_result['total_pages'];
$srm_paged         = $srm_result['paged'];
$srm_slow_ms       = (int) $srm_settings['slow_ms'];
$srm_scope_options = ContextDetector::scope_options();
$srm_type_options  = OriginPresenter::type_options();
$srm_col_count     = count( $srm_columns );

$srm_col_class = static function ( string $key ) use ( $srm_hidden ): string {
	return 'column-' . $key . ( in_array( $key, $srm_hidden, true ) ? ' hidden' : '' );
};

$srm_has_filters = '' !== $srm_filters['search']
	|| '' !== $srm_filters['status']
	|| '' !== $srm_filters['ctx']
	|| '' !== $srm_filters['risk']
	|| '' !== $srm_filters['type']
	|| '' !== $srm_filters['comp']
	|| 'default' !== $srm_filters['sort'];

$srm_pagination_base = add_query_arg(
	array_filter(
		array(
			'page'       => SRM_PAGE_SLUG,
			'srm_tab'    => 'rules',
			'srm_q'      => $srm_filters['search'],
			'srm_status' => $srm_filters['status'],
			'srm_ctx'    => $srm_filters['ctx'],
			'srm_risk'   => $srm_filters['risk'],
			'srm_type'   => $srm_filters['type'],
			'srm_comp'   => $srm_filters['comp'],
			'srm_sort'   => 'default' !== $srm_filters['sort'] ? $srm_filters['sort'] : '',
			'paged'      => '%#%',
		),
		static fn( $v ): bool => '' !== $v
	),
	admin_url( 'options-general.php' )
);
?>

<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>" class="srm-filters" data-srm-section="show_filters" <?php echo empty( $srm_prefs['show_filters'] ) ? 'hidden' : ''; ?>>
	<input type="hidden" name="page" value="<?php echo esc_attr( SRM_PAGE_SLUG ); ?>">
	<input type="hidden" name="srm_tab" value="rules">

	<input type="search" name="srm_q" value="<?php echo esc_attr( $srm_filters['search'] ); ?>" class="srm-filter-search" placeholder="<?php esc_attr_e( 'جستجو: دامنه، مسیر، فایل، هوک، اکشن، خطای cURL...', 'smart-request-manager' ); ?>">

	<select name="srm_status">
		<option value=""><?php esc_html_e( 'همه وضعیت‌ها', 'smart-request-manager' ); ?></option>
		<option value="new" <?php selected( $srm_filters['status'], 'new' ); ?>><?php esc_html_e( 'جدید / بررسی‌نشده', 'smart-request-manager' ); ?></option>
		<option value="allow" <?php selected( $srm_filters['status'], 'allow' ); ?>><?php esc_html_e( 'آزاد', 'smart-request-manager' ); ?></option>
		<option value="block" <?php selected( $srm_filters['status'], 'block' ); ?>><?php esc_html_e( 'مسدود', 'smart-request-manager' ); ?></option>
		<option value="timeout" <?php selected( $srm_filters['status'], 'timeout' ); ?>><?php esc_html_e( 'تایم‌اوت محدود', 'smart-request-manager' ); ?></option>
		<option value="managed" <?php selected( $srm_filters['status'], 'managed' ); ?>><?php esc_html_e( 'مسدود یا تایم‌اوت', 'smart-request-manager' ); ?></option>
		<option value="issues" <?php selected( $srm_filters['status'], 'issues' ); ?>><?php esc_html_e( 'کند یا خطادار', 'smart-request-manager' ); ?></option>
		<option value="burst" <?php selected( $srm_filters['status'], 'burst' ); ?>><?php esc_html_e( 'تکرار زیاد (N+1)', 'smart-request-manager' ); ?></option>
		<option value="nonblocking" <?php selected( $srm_filters['status'], 'nonblocking' ); ?>><?php esc_html_e( 'غیرمسدودکننده', 'smart-request-manager' ); ?></option>
	</select>

	<select name="srm_type">
		<option value=""><?php esc_html_e( 'همه انواع منشأ', 'smart-request-manager' ); ?></option>
		<?php foreach ( $srm_type_options as $srm_t_key => $srm_t_label ) : ?>
			<option value="<?php echo esc_attr( $srm_t_key ); ?>" <?php selected( $srm_filters['type'], $srm_t_key ); ?>>
				<?php echo esc_html( $srm_t_label ); ?>
			</option>
		<?php endforeach; ?>
	</select>

	<select name="srm_comp">
		<option value=""><?php esc_html_e( 'همه منابع (افزونه / پوسته)', 'smart-request-manager' ); ?></option>
		<?php foreach ( $srm_components as $srm_comp_row ) : ?>
			<?php
			$srm_c_type = (string) $srm_comp_row['component_type'];
			$srm_c_slug = (string) $srm_comp_row['component_slug'];
			$srm_c_val  = $srm_c_type . ':' . $srm_c_slug;
			$srm_c_name = $srm_presenter->resolve_name( $srm_c_type, $srm_c_slug );
			?>
			<option value="<?php echo esc_attr( $srm_c_val ); ?>" <?php selected( $srm_filters['comp'], $srm_c_val ); ?>>
				<?php echo esc_html( OriginPresenter::type_label( $srm_c_type ) . ': ' . $srm_c_name ); ?>
			</option>
		<?php endforeach; ?>
	</select>

	<select name="srm_ctx">
		<option value=""><?php esc_html_e( 'همه بخش‌های اجرا', 'smart-request-manager' ); ?></option>
		<option value="admin_group" <?php selected( $srm_filters['ctx'], 'admin_group' ); ?>><?php esc_html_e( 'پیشخوان / AJAX مدیریت', 'smart-request-manager' ); ?></option>
		<option value="front_group" <?php selected( $srm_filters['ctx'], 'front_group' ); ?>><?php esc_html_e( 'فرانت‌اند / AJAX مشتری', 'smart-request-manager' ); ?></option>
		<option value="rest" <?php selected( $srm_filters['ctx'], 'rest' ); ?>><?php esc_html_e( 'REST API', 'smart-request-manager' ); ?></option>
		<option value="cron" <?php selected( $srm_filters['ctx'], 'cron' ); ?>><?php esc_html_e( 'Cron پس‌زمینه', 'smart-request-manager' ); ?></option>
	</select>

	<select name="srm_risk">
		<option value=""><?php esc_html_e( 'همه سطوح ریسک', 'smart-request-manager' ); ?></option>
		<option value="critical" <?php selected( $srm_filters['risk'], 'critical' ); ?>><?php esc_html_e( 'حیاتی', 'smart-request-manager' ); ?></option>
		<option value="caution" <?php selected( $srm_filters['risk'], 'caution' ); ?>><?php esc_html_e( 'احتیاط', 'smart-request-manager' ); ?></option>
		<option value="safe" <?php selected( $srm_filters['risk'], 'safe' ); ?>><?php esc_html_e( 'کم‌ریسک', 'smart-request-manager' ); ?></option>
		<option value="unknown" <?php selected( $srm_filters['risk'], 'unknown' ); ?>><?php esc_html_e( 'ناشناخته', 'smart-request-manager' ); ?></option>
	</select>

	<select name="srm_sort">
		<option value="default" <?php selected( $srm_filters['sort'], 'default' ); ?>><?php esc_html_e( 'مرتب‌سازی: جدیدترین‌ها', 'smart-request-manager' ); ?></option>
		<option value="slowest_max" <?php selected( $srm_filters['sort'], 'slowest_max' ); ?>><?php esc_html_e( 'کندترین (سقف تأخیر)', 'smart-request-manager' ); ?></option>
		<option value="slowest_avg" <?php selected( $srm_filters['sort'], 'slowest_avg' ); ?>><?php esc_html_e( 'کندترین (میانگین)', 'smart-request-manager' ); ?></option>
		<option value="hits_desc" <?php selected( $srm_filters['sort'], 'hits_desc' ); ?>><?php esc_html_e( 'پرتکرارترین', 'smart-request-manager' ); ?></option>
		<option value="burst_desc" <?php selected( $srm_filters['sort'], 'burst_desc' ); ?>><?php esc_html_e( 'بیشترین تکرار در یک صفحه', 'smart-request-manager' ); ?></option>
		<option value="errors_desc" <?php selected( $srm_filters['sort'], 'errors_desc' ); ?>><?php esc_html_e( 'بیشترین خطا', 'smart-request-manager' ); ?></option>
		<option value="blocked_desc" <?php selected( $srm_filters['sort'], 'blocked_desc' ); ?>><?php esc_html_e( 'بیشترین مسدودسازی', 'smart-request-manager' ); ?></option>
		<option value="host_asc" <?php selected( $srm_filters['sort'], 'host_asc' ); ?>><?php esc_html_e( 'نام دامنه (A-Z)', 'smart-request-manager' ); ?></option>
	</select>

	<button type="submit" class="button"><?php esc_html_e( 'اعمال', 'smart-request-manager' ); ?></button>

	<?php if ( $srm_has_filters ) : ?>
		<a href="<?php echo esc_url( add_query_arg( 'srm_tab', 'rules', $srm_base_url ) ); ?>" class="button-link srm-clear-link">
			<?php esc_html_e( 'حذف فیلترها', 'smart-request-manager' ); ?>
		</a>
	<?php endif; ?>
</form>

<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="srm_action">
	<input type="hidden" name="srm_tab" value="rules">
	<input type="hidden" name="srm_return_url" value="<?php echo esc_url( $srm_current_url ); ?>">
	<?php wp_nonce_field( 'srm_admin_action', 'srm_nonce' ); ?>

	<div class="srm-table-toolbar">
		<button type="submit" name="srm_task" value="save_rules" class="button button-primary" <?php disabled( array() === $srm_items ); ?>>
			<?php esc_html_e( 'ذخیره تغییرات این صفحه', 'smart-request-manager' ); ?>
		</button>
		<span class="srm-table-count">
			<?php
			printf(
				/* translators: 1: displayed items, 2: total items, 3: current page, 4: total pages. */
				esc_html__( 'نمایش %1$d از %2$d مورد (صفحه %3$d از %4$d)', 'smart-request-manager' ),
				count( $srm_items ),
				(int) $srm_total_items,
				(int) $srm_paged,
				(int) $srm_total_pages
			);
			?>
		</span>
	</div>

	<div class="srm-table-wrap">
		<table class="widefat wp-list-table fixed srm-table">
			<thead>
				<tr>
					<?php foreach ( $srm_columns as $srm_col_key => $srm_col_label ) : ?>
						<th scope="col" id="<?php echo esc_attr( $srm_col_key ); ?>" class="manage-column <?php echo esc_attr( $srm_col_class( $srm_col_key ) ); ?> srm-col-<?php echo esc_attr( $srm_col_key ); ?>">
							<?php echo esc_html( $srm_col_label ); ?>
						</th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
			<?php if ( array() === $srm_items ) : ?>
				<tr>
					<td colspan="<?php echo esc_attr( (string) $srm_col_count ); ?>" class="srm-empty-state colspanchange">
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<p><?php esc_html_e( 'هنوز درخواست خارجی مطابق این فیلتر ثبت نشده است. با مرور پیشخوان یا فرانت‌اند، درخواست‌های خارجی به‌صورت خودکار اینجا ثبت می‌شوند.', 'smart-request-manager' ); ?></p>
					</td>
				</tr>
			<?php else : ?>
				<?php foreach ( $srm_items as $srm_row ) : ?>
					<?php
					$srm_sig         = (string) $srm_row['signature'];
					$srm_hint        = $srm_row['_hint'];
					$srm_origin      = $srm_presenter->present( $srm_row );
					$srm_ctxs        = ContextDetector::from_mask( (int) $srm_row['contexts_mask'] );
					$srm_status      = (string) $srm_row['status'];
					$srm_scope       = (string) $srm_row['scope'];
					$srm_timeout     = (int) $srm_row['timeout_sec'];
					$srm_hits        = (int) $srm_row['hits'];
					$srm_blocked     = (int) $srm_row['blocked_hits'];
					$srm_errors      = (int) $srm_row['error_hits'];
					$srm_avg_ms      = (int) $srm_row['avg_time_ms'];
					$srm_max_ms      = (int) $srm_row['max_time_ms'];
					$srm_last_st     = (string) $srm_row['last_status'];
					$srm_last_ts     = (int) $srm_row['last_seen'];
					$srm_is_blocking = isset( $srm_row['is_blocking'] ) ? (int) $srm_row['is_blocking'] : 1;
					$srm_req_timeout = (int) ( $srm_row['req_timeout'] ?? 0 );
					$srm_max_per_req = (int) ( $srm_row['max_per_req'] ?? 1 );
					$srm_resp_bytes  = (int) ( $srm_row['resp_bytes'] ?? 0 );
					$srm_is_slow     = $srm_max_ms >= $srm_slow_ms;
					$srm_is_err      = str_starts_with( $srm_last_st, 'ERR:' ) || 1 === preg_match( '/^HTTP [45]/', $srm_last_st );
					$srm_has_rule    = '' !== (string) ( $srm_hint['rule_id'] ?? '' );

					$srm_json_tpl = '';
					if ( ! $srm_has_rule && empty( $srm_row['is_manual'] ) ) {
						$srm_rule_id_raw = strtolower( (string) preg_replace( '/[^a-z0-9]+/i', '-', (string) $srm_row['host'] ) );
						$srm_rule_id     = trim( (string) preg_replace( '/-+/', '-', $srm_rule_id_raw ), '-' );
						if ( '' === $srm_rule_id || 1 !== preg_match( '/^[a-z0-9]/', $srm_rule_id ) ) {
							$srm_rule_id = 'rule-' . substr( $srm_sig, 0, 8 );
						}
						$srm_rule_id  = substr( $srm_rule_id, 0, 60 );
						$srm_tpl_arr  = array(
							'id'        => $srm_rule_id,
							'priority'  => 90,
							'match'     => array(
								'host_exact' => array( strtolower( (string) $srm_row['host'] ) ),
							),
							'category'  => 'general',
							'risk'      => in_array( (string) $srm_hint['risk'], array( 'critical', 'caution', 'safe' ), true ) ? (string) $srm_hint['risk'] : 'caution',
							'recommend' => array(
								'status'      => 'allow',
								'scope'       => 'all',
								'timeout_sec' => 0,
							),
							'title'     => array( 'fa' => (string) $srm_hint['title'] ),
							'desc'      => array( 'fa' => 'توضیح کوتاه درباره کاربرد این سرویس خارجی.' ),
							'hint'      => array( 'fa' => 'توصیه مدیریتی برای آزاد، محدود یا مسدود کردن این درخواست.' ),
						);
						$srm_json_tpl = (string) wp_json_encode( $srm_tpl_arr, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					}
					?>
					<tr class="<?php echo ! empty( $srm_row['is_new'] ) ? 'srm-row-new' : ''; ?>">
						<!-- 1. Endpoint -->
						<td class="<?php echo esc_attr( $srm_col_class( 'endpoint' ) ); ?>">
							<div class="srm-endpoint-head">
								<span class="srm-status-dot srm-dot-<?php echo esc_attr( $srm_status ); ?>" aria-hidden="true"></span>
								<strong class="srm-host"><?php echo esc_html( (string) $srm_row['host'] ); ?></strong>
							</div>
							<div class="srm-path-line">
								<span class="srm-method srm-method-<?php echo esc_attr( strtolower( (string) $srm_row['method'] ) ); ?>"><?php echo esc_html( (string) $srm_row['method'] ); ?></span>
								<code class="srm-path"><?php echo esc_html( (string) $srm_row['path'] ); ?></code>
							</div>
							<div class="srm-badges-inline">
								<?php if ( ! empty( $srm_row['is_new'] ) ) : ?>
									<span class="srm-pill srm-pill-new"><?php esc_html_e( 'جدید', 'smart-request-manager' ); ?></span>
								<?php endif; ?>
								<?php if ( ! empty( $srm_row['is_manual'] ) ) : ?>
									<span class="srm-pill srm-pill-manual"><?php esc_html_e( 'دستی', 'smart-request-manager' ); ?></span>
								<?php endif; ?>
								<?php if ( ! empty( $srm_row['refresh_origin'] ) ) : ?>
									<span class="srm-pill srm-pill-pending"><?php esc_html_e( 'در انتظار ردیابی', 'smart-request-manager' ); ?></span>
								<?php endif; ?>
								<?php if ( 0 === $srm_is_blocking ) : ?>
									<span class="srm-pill srm-pill-async"><?php esc_html_e( 'Non-blocking', 'smart-request-manager' ); ?></span>
								<?php endif; ?>
								<?php if ( false === $srm_origin['sslverify'] ) : ?>
									<span class="srm-pill srm-pill-warn"><?php esc_html_e( 'SSL verify off', 'smart-request-manager' ); ?></span>
								<?php endif; ?>
							</div>
							<?php if ( ! empty( $srm_row['sample_url'] ) ) : ?>
								<details class="srm-details" data-srm-section="show_sample_url" <?php echo empty( $srm_prefs['show_sample_url'] ) ? 'hidden' : ''; ?>>
									<summary><?php esc_html_e( 'نمونه نشانی کامل', 'smart-request-manager' ); ?></summary>
									<code class="srm-sample-url"><?php echo esc_html( (string) $srm_row['sample_url'] ); ?></code>
								</details>
							<?php endif; ?>
						</td>

						<!-- 2. Origin -->
						<td class="<?php echo esc_attr( $srm_col_class( 'origin' ) ); ?>">
							<div class="srm-origin-head">
								<span class="srm-type-badge srm-type-<?php echo esc_attr( $srm_origin['type'] ); ?>">
									<?php echo esc_html( $srm_origin['type_label'] ); ?>
								</span>
								<strong class="srm-origin-name"><?php echo esc_html( $srm_origin['name'] ); ?></strong>
								<?php if ( '' !== $srm_origin['version'] ) : ?>
									<span class="srm-origin-ver">v<?php echo esc_html( $srm_origin['version'] ); ?></span>
								<?php endif; ?>
							</div>

							<?php if ( '' !== $srm_origin['slug'] && $srm_origin['slug'] !== $srm_origin['name'] && ! in_array( $srm_origin['type'], array( 'core', 'manual' ), true ) ) : ?>
								<div class="srm-origin-slug"><code><?php echo esc_html( $srm_origin['slug'] ); ?></code></div>
							<?php endif; ?>

							<?php if ( '' !== $srm_origin['vendor'] ) : ?>
								<div class="srm-vendor-tag">
									<?php esc_html_e( 'کتابخانه:', 'smart-request-manager' ); ?>
									<code><?php echo esc_html( $srm_origin['vendor'] ); ?></code>
								</div>
							<?php endif; ?>

							<?php if ( '' !== $srm_origin['location'] ) : ?>
								<div class="srm-origin-loc">
									<code class="srm-loc-code"><?php echo esc_html( $srm_origin['location'] ); ?></code>
									<button type="button" class="srm-copy-btn" data-srm-copy="<?php echo esc_attr( $srm_origin['location'] ); ?>" title="<?php esc_attr_e( 'کپی مسیر فایل و خط', 'smart-request-manager' ); ?>">
										<?php esc_html_e( 'کپی', 'smart-request-manager' ); ?>
									</button>
								</div>
							<?php endif; ?>

							<?php if ( array() !== $srm_ctxs ) : ?>
								<div class="srm-ctxs">
									<?php foreach ( $srm_ctxs as $srm_ctx_key ) : ?>
										<span class="srm-ctx srm-ctx-<?php echo esc_attr( $srm_ctx_key ); ?>">
											<?php echo esc_html( ContextDetector::label( $srm_ctx_key ) ); ?>
										</span>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>
						</td>

						<!-- 3. Cause & Call Chain -->
						<td class="<?php echo esc_attr( $srm_col_class( 'cause' ) ); ?>">
							<?php if ( '' !== $srm_origin['trigger']['value'] ) : ?>
								<div class="srm-trigger-box">
									<span class="srm-trigger-kind srm-trig-<?php echo esc_attr( $srm_origin['trigger']['kind'] ); ?>">
										<?php echo esc_html( $srm_origin['trigger']['label'] ); ?>
									</span>
									<code class="srm-trigger-val"><?php echo esc_html( $srm_origin['trigger']['value'] ); ?></code>
								</div>
							<?php endif; ?>

							<?php if ( '' !== $srm_origin['caller'] ) : ?>
								<div class="srm-origin-meta">
									<span class="srm-meta-label"><?php esc_html_e( 'تابع:', 'smart-request-manager' ); ?></span>
									<code class="srm-caller"><?php echo esc_html( $srm_origin['caller'] ); ?></code>
								</div>
							<?php endif; ?>

							<?php if ( '' !== $srm_origin['initiator'] ) : ?>
								<div class="srm-origin-via srm-via-init">
									<strong><?php esc_html_e( 'آغازگر:', 'smart-request-manager' ); ?></strong>
									<?php echo esc_html( $srm_origin['initiator'] ); ?>
								</div>
							<?php elseif ( '' !== $srm_origin['via_label'] ) : ?>
								<div class="srm-origin-via"><?php echo esc_html( $srm_origin['via_label'] ); ?></div>
							<?php endif; ?>

							<?php if ( array() !== $srm_origin['hooks'] ) : ?>
								<div class="srm-hook-chain" data-srm-section="show_hook_chain" <?php echo empty( $srm_prefs['show_hook_chain'] ) ? 'hidden' : ''; ?>>
									<span class="srm-meta-label"><?php esc_html_e( 'هوک‌ها:', 'smart-request-manager' ); ?></span>
									<?php foreach ( $srm_origin['hooks'] as $srm_h_idx => $srm_h_name ) : ?>
										<?php if ( $srm_h_idx > 0 ) : ?><span class="srm-hook-sep" aria-hidden="true">→</span><?php endif; ?>
										<code class="srm-hook"><?php echo esc_html( $srm_h_name ); ?></code>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>

							<?php if ( array() !== $srm_origin['payload_keys'] || $srm_origin['payload_bytes'] > 0 ) : ?>
								<div class="srm-origin-meta">
									<span class="srm-meta-label"><?php esc_html_e( 'داده ارسالی:', 'smart-request-manager' ); ?></span>
									<?php if ( array() !== $srm_origin['payload_keys'] ) : ?>
										<code class="srm-payload"><?php echo esc_html( implode( ', ', $srm_origin['payload_keys'] ) ); ?></code>
									<?php endif; ?>
									<?php if ( $srm_origin['payload_bytes'] > 0 ) : ?>
										<span class="srm-bytes">(<?php echo esc_html( size_format( $srm_origin['payload_bytes'] ) ); ?>)</span>
									<?php endif; ?>
								</div>
							<?php endif; ?>

							<?php if ( array() !== $srm_origin['trace'] ) : ?>
								<details class="srm-details srm-trace-details" data-srm-section="show_trace" <?php echo empty( $srm_prefs['show_trace'] ) ? 'hidden' : ''; ?>>
									<summary>
										<?php
										printf(
											/* translators: %d: stack frame count. */
											esc_html__( 'مسیر کامل فراخوانی (%d فریم)', 'smart-request-manager' ),
											count( $srm_origin['trace'] )
										);
										?>
									</summary>
									<ol class="srm-trace-list">
										<?php foreach ( $srm_origin['trace'] as $srm_frame ) : ?>
											<li>
												<span class="srm-type-badge srm-type-sm srm-type-<?php echo esc_attr( $srm_frame['type'] ); ?>">
													<?php echo esc_html( $srm_frame['type_label'] ); ?>
												</span>
												<span class="srm-trace-name"><?php echo esc_html( $srm_frame['name'] ); ?></span>
												<?php if ( ! empty( $srm_frame['vendor'] ) ) : ?>
													<span class="srm-trace-vendor">[<?php echo esc_html( $srm_frame['vendor'] ); ?>]</span>
												<?php endif; ?>
												<?php if ( '' !== $srm_frame['fn'] ) : ?>
													<code class="srm-trace-fn"><?php echo esc_html( $srm_frame['fn'] ); ?></code>
												<?php endif; ?>
												<?php if ( '' !== $srm_frame['location'] ) : ?>
													<code class="srm-trace-loc"><?php echo esc_html( $srm_frame['location'] ); ?></code>
												<?php endif; ?>
											</li>
										<?php endforeach; ?>
									</ol>
								</details>
							<?php endif; ?>
						</td>

						<!-- 4. Analysis & Risk -->
						<td class="<?php echo esc_attr( $srm_col_class( 'analysis' ) ); ?>">
							<div class="srm-hint-head">
								<span class="srm-risk srm-risk-<?php echo esc_attr( $srm_hint['risk'] ); ?>">
									<?php echo esc_html( $srm_hint['risk_label'] ); ?>
								</span>
								<strong class="srm-hint-title"><?php echo esc_html( $srm_hint['title'] ); ?></strong>
							</div>
							<p class="srm-hint-desc"><?php echo esc_html( $srm_hint['desc'] ); ?></p>
							<div class="srm-hint-box" data-srm-section="show_hints" <?php echo empty( $srm_prefs['show_hints'] ) ? 'hidden' : ''; ?>>
								<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
								<span><?php echo esc_html( $srm_hint['hint'] ); ?></span>
							</div>
							<?php if ( ! empty( $srm_hint['note_status'] ) ) : ?>
								<div class="srm-hint-alert">
									<span class="dashicons dashicons-warning" aria-hidden="true"></span>
									<span><?php echo esc_html( $srm_hint['note_status'] ); ?></span>
								</div>
							<?php endif; ?>
							<?php if ( ! empty( $srm_hint['warnings'] ) ) : ?>
								<?php foreach ( $srm_hint['warnings'] as $srm_warn_msg ) : ?>
									<div class="srm-hint-chip"><?php echo esc_html( $srm_warn_msg ); ?></div>
								<?php endforeach; ?>
							<?php endif; ?>
							<?php if ( '' !== $srm_json_tpl ) : ?>
								<div style="margin-top:6px;">
									<button type="button" class="srm-copy-btn" data-srm-copy="<?php echo esc_attr( $srm_json_tpl ); ?>" title="<?php esc_attr_e( 'کپی قالب آماده برای افزودن به فایل rules/*.json روی گیتهاب', 'smart-request-manager' ); ?>">
										<?php esc_html_e( 'کپی الگوی JSON', 'smart-request-manager' ); ?>
									</button>
								</div>
							<?php endif; ?>
						</td>

						<!-- 5. Stats & Performance -->
						<td class="<?php echo esc_attr( $srm_col_class( 'stats' ) ); ?> srm-stats-cell">
							<div class="srm-stat-status">
								<code class="srm-http-badge <?php echo $srm_is_err ? 'is-err' : ( 'BLOCKED' === $srm_last_st ? 'is-blocked' : '' ); ?>">
									<?php echo esc_html( '' !== $srm_last_st ? $srm_last_st : '-' ); ?>
								</code>
							</div>
							<div class="srm-stat-row">
								<span><?php esc_html_e( 'کل:', 'smart-request-manager' ); ?></span>
								<strong><?php echo esc_html( number_format_i18n( $srm_hits ) ); ?></strong>
							</div>
							<?php if ( $srm_max_per_req >= 2 ) : ?>
								<div class="srm-stat-row <?php echo $srm_max_per_req >= 3 ? 'srm-text-danger' : ''; ?>">
									<span><?php esc_html_e( 'در یک صفحه:', 'smart-request-manager' ); ?></span>
									<strong><?php echo esc_html( number_format_i18n( $srm_max_per_req ) ); ?>×</strong>
								</div>
							<?php endif; ?>
							<?php if ( $srm_blocked > 0 ) : ?>
								<div class="srm-stat-row srm-text-purple">
									<span><?php esc_html_e( 'مسدود:', 'smart-request-manager' ); ?></span>
									<strong><?php echo esc_html( number_format_i18n( $srm_blocked ) ); ?></strong>
								</div>
							<?php endif; ?>
							<?php if ( $srm_errors > 0 ) : ?>
								<div class="srm-stat-row srm-text-warning">
									<span><?php esc_html_e( 'خطا:', 'smart-request-manager' ); ?></span>
									<strong><?php echo esc_html( number_format_i18n( $srm_errors ) ); ?></strong>
								</div>
							<?php endif; ?>
							<div class="srm-stat-divider"></div>
							<div class="srm-stat-time <?php echo $srm_is_slow ? 'srm-text-danger' : ''; ?>">
								<div><?php printf( esc_html__( 'میانگین: %d ms', 'smart-request-manager' ), $srm_avg_ms ); ?></div>
								<div><?php printf( esc_html__( 'سقف: %d ms', 'smart-request-manager' ), $srm_max_ms ); ?></div>
							</div>
							<?php if ( $srm_req_timeout > 0 ) : ?>
								<div class="srm-stat-meta <?php echo $srm_req_timeout >= 15 ? 'srm-text-warning' : ''; ?>">
									<?php printf( esc_html__( 'تایم‌اوت کد: %d s', 'smart-request-manager' ), $srm_req_timeout ); ?>
								</div>
							<?php endif; ?>
							<?php if ( $srm_resp_bytes > 0 ) : ?>
								<div class="srm-stat-meta">
									<?php printf( esc_html__( 'پاسخ: %s', 'smart-request-manager' ), esc_html( size_format( $srm_resp_bytes ) ) ); ?>
								</div>
							<?php endif; ?>
							<?php if ( $srm_last_ts > 0 ) : ?>
								<div class="srm-stat-ago">
									<?php printf( esc_html__( '%s پیش', 'smart-request-manager' ), esc_html( human_time_diff( $srm_last_ts, time() ) ) ); ?>
								</div>
							<?php endif; ?>
						</td>

						<!-- 6. Controls -->
						<td class="<?php echo esc_attr( $srm_col_class( 'controls' ) ); ?>">
							<div class="srm-controls">
								<select name="srm_rules[<?php echo esc_attr( $srm_sig ); ?>][status]" class="srm-status-select" data-srm-sig="<?php echo esc_attr( $srm_sig ); ?>">
									<option value="allow" <?php selected( $srm_status, 'allow' ); ?>><?php esc_html_e( 'آزاد (اجازه عبور)', 'smart-request-manager' ); ?></option>
									<option value="block" <?php selected( $srm_status, 'block' ); ?>><?php esc_html_e( 'مسدود', 'smart-request-manager' ); ?></option>
									<option value="timeout" <?php selected( $srm_status, 'timeout' ); ?>><?php esc_html_e( 'تایم‌اوت محدود', 'smart-request-manager' ); ?></option>
								</select>

								<select name="srm_rules[<?php echo esc_attr( $srm_sig ); ?>][scope]">
									<?php foreach ( $srm_scope_options as $srm_sc_key => $srm_sc_label ) : ?>
										<option value="<?php echo esc_attr( $srm_sc_key ); ?>" <?php selected( $srm_scope, $srm_sc_key ); ?>>
											<?php echo esc_html( $srm_sc_label ); ?>
										</option>
									<?php endforeach; ?>
								</select>

								<div class="srm-timeout-wrap" id="srm-to-<?php echo esc_attr( $srm_sig ); ?>" <?php echo 'timeout' === $srm_status ? '' : 'hidden'; ?>>
									<label>
										<span><?php esc_html_e( 'سقف (ثانیه):', 'smart-request-manager' ); ?></span>
										<input type="number" min="1" max="15" name="srm_rules[<?php echo esc_attr( $srm_sig ); ?>][timeout]" value="<?php echo esc_attr( (string) $srm_timeout ); ?>" class="small-text">
									</label>
								</div>

								<input type="text" name="srm_rules[<?php echo esc_attr( $srm_sig ); ?>][note]" value="<?php echo esc_attr( (string) $srm_row['note'] ); ?>" placeholder="<?php esc_attr_e( 'یادداشت مدیریتی...', 'smart-request-manager' ); ?>">

								<div class="srm-row-actions">
									<?php if ( empty( $srm_row['is_manual'] ) ) : ?>
										<button type="submit" name="srm_refresh_sig" value="<?php echo esc_attr( $srm_sig ); ?>" class="button-link srm-link-muted">
											<?php esc_html_e( 'بررسی مجدد علت', 'smart-request-manager' ); ?>
										</button>
									<?php endif; ?>
									<button type="submit" name="srm_delete_sig" value="<?php echo esc_attr( $srm_sig ); ?>" class="button-link-delete" data-srm-confirm="<?php esc_attr_e( 'این رکورد از فهرست حذف شود؟', 'smart-request-manager' ); ?>">
										<?php esc_html_e( 'حذف', 'smart-request-manager' ); ?>
									</button>
								</div>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
	</div>

	<?php if ( array() !== $srm_items ) : ?>
		<div class="srm-table-toolbar srm-table-footer">
			<button type="submit" name="srm_task" value="save_rules" class="button button-primary">
				<?php esc_html_e( 'ذخیره تغییرات این صفحه', 'smart-request-manager' ); ?>
			</button>
			<?php if ( $srm_total_pages > 1 ) : ?>
				<div class="srm-pagination">
					<?php
					echo wp_kses_post(
						(string) paginate_links(
							array(
								'base'      => $srm_pagination_base,
								'format'    => '',
								'current'   => $srm_paged,
								'total'     => $srm_total_pages,
								'prev_text' => __( 'قبلی', 'smart-request-manager' ),
								'next_text' => __( 'بعدی', 'smart-request-manager' ),
							)
						)
					);
					?>
				</div>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</form>