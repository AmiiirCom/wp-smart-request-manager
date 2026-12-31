<?php
/**
 * Manual external rule creation form view.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

use SmartRequestManager\ContextDetector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$srm_scope_options = ContextDetector::scope_options();
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="srm-card">
	<input type="hidden" name="action" value="srm_action">
	<input type="hidden" name="srm_tab" value="manual">
	<input type="hidden" name="srm_task" value="add_manual">
	<?php wp_nonce_field( 'srm_admin_action', 'srm_nonce' ); ?>

	<h2 class="srm-card-title"><?php esc_html_e( 'افزودن قانون دستی', 'smart-request-manager' ); ?></h2>

	<table class="form-table">
		<tr>
			<th scope="row">
				<label for="srm-manual-host"><?php esc_html_e( 'دامنه یا نشانی IP', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-manual-host" type="text" name="manual_host" class="regular-text" dir="ltr" placeholder="api.example.com" required>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-manual-path"><?php esc_html_e( 'مسیر', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-manual-path" type="text" name="manual_path" class="regular-text" dir="ltr" value="*">
				<p class="description"><?php esc_html_e( 'مقدار * برای کل دامنه یا مانند /api/v1/*', 'smart-request-manager' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-manual-status"><?php esc_html_e( 'وضعیت', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<select id="srm-manual-status" name="manual_status" class="srm-status-select" data-srm-sig="manual">
					<option value="allow"><?php esc_html_e( 'مجاز', 'smart-request-manager' ); ?></option>
					<option value="block"><?php esc_html_e( 'مسدود', 'smart-request-manager' ); ?></option>
					<option value="timeout"><?php esc_html_e( 'مهلت انتظار محدود', 'smart-request-manager' ); ?></option>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-manual-scope"><?php esc_html_e( 'محدوده اعمال', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<select id="srm-manual-scope" name="manual_scope">
					<?php foreach ( $srm_scope_options as $srm_sc_key => $srm_sc_label ) : ?>
						<option value="<?php echo esc_attr( $srm_sc_key ); ?>"><?php echo esc_html( $srm_sc_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr id="srm-to-manual" hidden>
			<th scope="row">
				<label for="srm-manual-timeout"><?php esc_html_e( 'حداکثر زمان انتظار (ثانیه)', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-manual-timeout" type="number" min="1" max="15" name="manual_timeout" value="2" class="small-text">
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="srm-manual-note"><?php esc_html_e( 'یادداشت', 'smart-request-manager' ); ?></label>
			</th>
			<td>
				<input id="srm-manual-note" type="text" name="manual_note" class="regular-text">
			</td>
		</tr>
	</table>

	<p class="submit">
		<button type="submit" class="button button-primary"><?php esc_html_e( 'ثبت قانون', 'smart-request-manager' ); ?></button>
	</p>
</form>