<?php
/**
 * Smart risk assessment and root-cause diagnostic engine backed by RulesStore JSON.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates contextual explanations, risk levels, and live behavioral warnings.
 */
final class HintEngine {

	/**
	 * Explains the purpose, risk level, and recommended action for a request row.
	 *
	 * @param array<string, mixed> $row Database row from srm_requests.
	 * @return array<string, mixed>
	 */
	public static function explain( array $row ): array {
		$host        = strtolower( (string) ( $row['host'] ?? '' ) );
		$path        = strtolower( (string) ( $row['path'] ?? '/' ) );
		$sample      = strtolower( (string) ( $row['sample_url'] ?? '' ) );
		$comp_slug   = (string) ( $row['component_slug'] ?? '' );
		$last_stat   = (string) ( $row['last_status'] ?? '' );
		$error_code  = (string) ( $row['last_error_code'] ?? '' );
		$is_blocking = isset( $row['is_blocking'] ) ? (int) $row['is_blocking'] : 1;
		$req_timeout = (int) ( $row['req_timeout'] ?? 0 );
		$max_per_req = (int) ( $row['max_per_req'] ?? 1 );

		$result = null;

		// 1. Legacy internal rows created before internal exclusion was enabled.
		if ( UrlNormalizer::is_internal_host( $host ) ) {
			$result = array(
				'rule_id'   => 'legacy-internal',
				'title'     => __( 'درخواست داخلی قدیمی (دیگر رهگیری نمی‌شود)', 'smart-request-manager' ),
				'desc'      => __( 'این رکورد مربوط به نسخه قبلی است. درخواست‌های داخلی سایت دیگر توسط افزونه شناسایی یا محدود نمی‌شوند.', 'smart-request-manager' ),
				'hint'      => __( 'می‌توانید این رکورد را حذف کنید یا از تب تنظیمات، تمام رکوردهای داخلی قدیمی را پاک‌سازی نمایید.', 'smart-request-manager' ),
				'risk'      => 'safe',
				'recommend' => null,
			);
		}
		// 2. Match against verified remote or bundled JSON rules database.
		else {
			$matched = RulesStore::match_rule( $row );
			if ( null !== $matched ) {
				$result = $matched;
			}
		}

		// 3. Dynamic keyword heuristic fallback for unknown endpoints.
		if ( null === $result ) {
			$result = self::explain_by_keywords( $host . ' ' . $path . ' ' . $sample, $comp_slug );
		}

		// Append live root-cause diagnostic notes & behavioral warnings.
		$note_status = RulesStore::diagnose_error( $error_code, $last_stat );
		$warnings    = array();

		if ( $max_per_req >= 3 ) {
			$warnings[] = sprintf(
				/* translators: %d: maximum calls in a single PHP request. */
				__( 'تکرار زیاد (N+1): تا %d بار در یک بارگذاری صفحه صدا زده شده است.', 'smart-request-manager' ),
				$max_per_req
			);
		}

		if ( 0 === $is_blocking ) {
			$warnings[] = __( 'غیرمسدودکننده (Non-blocking): معمولاً باعث کندی مستقیم لود صفحه نمی‌شود.', 'smart-request-manager' );
		} elseif ( $req_timeout >= 15 ) {
			$warnings[] = sprintf(
				/* translators: %d: requested timeout seconds. */
				__( 'تایم‌اوت سنگین: درخواست‌کننده سقف انتظار %d ثانیه تعریف کرده است.', 'smart-request-manager' ),
				$req_timeout
			);
		}

		$result['note_status'] = $note_status;
		$result['warnings']    = $warnings;
		$result['risk_label']  = self::risk_label( (string) $result['risk'] );

		/**
		 * Filters the hint and risk explanation generated for a request row.
		 *
		 * @param array<string, mixed> $result Explanation data.
		 * @param array<string, mixed> $row    Request database row.
		 */
		$filtered = apply_filters( 'srm_hint_explanation', $result, $row );

		return is_array( $filtered ) ? $filtered : $result;
	}

	/**
	 * Returns localized risk label.
	 */
	public static function risk_label( string $risk ): string {
		return match ( $risk ) {
			'critical' => __( 'حیاتی', 'smart-request-manager' ),
			'caution'  => __( 'احتیاط', 'smart-request-manager' ),
			'safe'     => __( 'کم‌ریسک', 'smart-request-manager' ),
			default    => __( 'ناشناخته', 'smart-request-manager' ),
		};
	}

	/**
	 * Classifies unknown endpoints via path/URL keyword heuristics.
	 *
	 * @return array<string, mixed>
	 */
	private static function explain_by_keywords( string $haystack, string $comp_slug ): array {
		$source = '' !== $comp_slug ? $comp_slug : __( 'نامشخص', 'smart-request-manager' );

		if ( 1 === preg_match( '/(pay|bank|verify|callback|checkout|gateway|invoice|transaction)/', $haystack ) ) {
			return array(
				'rule_id'   => '',
				'title'     => __( 'احتمالاً سرویس مالی یا پرداخت', 'smart-request-manager' ),
				'desc'      => sprintf(
					/* translators: %s: component slug. */
					__( 'درخواست ناشناخته از %s که کلیدواژه‌های مالی یا تراکنش در آدرس آن وجود دارد.', 'smart-request-manager' ),
					$source
				),
				'hint'      => __( 'پیش از اطمینان کامل از ماهیت آن مسدود نکنید.', 'smart-request-manager' ),
				'risk'      => 'critical',
				'recommend' => null,
			);
		}

		if ( 1 === preg_match( '/(license|licence|update|version|patch|checker|activation)/', $haystack ) ) {
			return array(
				'rule_id'   => '',
				'title'     => __( 'بررسی نسخه یا لایسنس', 'smart-request-manager' ),
				'desc'      => sprintf(
					/* translators: %s: component slug. */
					__( 'درخواست از %s که به نظر می‌رسد برای بررسی به‌روزرسانی یا لایسنس ارسال می‌شود.', 'smart-request-manager' ),
					$source
				),
				'hint'      => __( 'در کارکرد عادی فرانت‌اند نقشی ندارد؛ در صورت کندی قابل محدودسازی در پیشخوان است.', 'smart-request-manager' ),
				'risk'      => 'safe',
				'recommend' => null,
			);
		}

		if ( 1 === preg_match( '/(telemetry|tracking|analytics|stats|usage|log|collect|beacon|pixel)/', $haystack ) ) {
			return array(
				'rule_id'   => '',
				'title'     => __( 'آمارگیری یا تله‌متری', 'smart-request-manager' ),
				'desc'      => sprintf(
					/* translators: %s: component slug. */
					__( 'درخواست از %s احتمالاً برای ارسال آمار استفاده یا لاگ به سرور سازنده.', 'smart-request-manager' ),
					$source
				),
				'hint'      => __( 'معمولاً بدون آسیب قابل مسدودسازی است، مگر آنکه به تحلیل مورد نظر نیاز داشته باشید.', 'smart-request-manager' ),
				'risk'      => 'safe',
				'recommend' => null,
			);
		}

		if ( 1 === preg_match( '/(webhook|sync|stock|inventory|order|api\/v)/', $haystack ) ) {
			return array(
				'rule_id'   => '',
				'title'     => __( 'ارتباط API یا همگام‌سازی داده', 'smart-request-manager' ),
				'desc'      => sprintf(
					/* translators: %s: component slug. */
					__( 'درخواست از %s برای تبادل داده یا همگام‌سازی با سرویس خارجی.', 'smart-request-manager' ),
					$source
				),
				'hint'      => __( 'پیش از مسدودسازی، فایل و علت فراخوانی را بررسی کنید تا سرویس‌های حیاتی قطع نشوند.', 'smart-request-manager' ),
				'risk'      => 'caution',
				'recommend' => null,
			);
		}

		return array(
			'rule_id'   => '',
			'title'     => __( 'درخواست خارجی ناشناخته', 'smart-request-manager' ),
			'desc'      => sprintf(
				/* translators: %s: component slug. */
				__( 'درخواست ثبت‌شده با منشأ %s نیازمند بررسی مدیر است.', 'smart-request-manager' ),
				$source
			),
			'hint'      => __( 'به‌صورت پیش‌فرض آزاد است. ستون‌های منشأ، علت فراخوانی و Stack Trace را بررسی کنید.', 'smart-request-manager' ),
			'risk'      => 'unknown',
			'recommend' => null,
		);
	}
}