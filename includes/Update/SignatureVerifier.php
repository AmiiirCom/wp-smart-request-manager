<?php
/**
 * Shared Ed25519 digital signature and SHA-256 verifier for remote updates.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager\Update;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifies download host allowlist, SHA-256 digest, and Ed25519 detached signatures.
 */
final class SignatureVerifier {

	/**
	 * Base64-encoded Ed25519 public key matching SRM_SIGNING_PRIVATE_KEY in GitHub Secrets.
	 */
	public const PUBLIC_KEY_B64 = 'masD5RoluRX2Z7J+afaPc98w7AZuJD/FDgsPZRSpEmQ=';

	/**
	 * Strictly allow HTTPS downloads only from official GitHub origins.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_HOSTS = array(
		'raw.githubusercontent.com',
		'github.com',
		'objects.githubusercontent.com',
		'api.github.com',
	);

	/**
	 * Checks whether a remote URL uses HTTPS and belongs to an allowlisted GitHub host.
	 */
	public static function is_allowed_url( string $url ): bool {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return false;
		}

		$host = strtolower( rtrim( (string) $parts['host'], '.' ) );

		return in_array( $host, self::ALLOWED_HOSTS, true );
	}

	/**
	 * Verifies SHA-256 digest and detached Ed25519 signature for an in-memory payload.
	 *
	 * @return bool|\WP_Error True when valid, WP_Error otherwise.
	 */
	public static function verify_bytes( string $payload, string $expected_sha256, string $signature_b64 ): bool|\WP_Error {
		$expected_sha256 = strtolower( trim( $expected_sha256 ) );
		if ( 64 !== strlen( $expected_sha256 ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $expected_sha256 ) ) {
			return new \WP_Error( 'srm_bad_sha256', __( 'مقدار SHA-256 در فایل مانیفست معتبر نیست.', 'smart-request-manager' ) );
		}

		$actual_sha256 = hash( 'sha256', $payload );
		if ( ! hash_equals( $expected_sha256, $actual_sha256 ) ) {
			return new \WP_Error( 'srm_sha256_mismatch', __( 'هش SHA-256 فایل دریافت‌شده مطابقت ندارد؛ فایل رد شد.', 'smart-request-manager' ) );
		}

		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return new \WP_Error( 'srm_sodium_missing', __( 'افزونه PHP sodium روی سرور فعال نیست و امکان تأیید امضای دیجیتال وجود ندارد.', 'smart-request-manager' ) );
		}

		$public_key = base64_decode( self::PUBLIC_KEY_B64, true );
		$signature  = base64_decode( trim( $signature_b64 ), true );

		if ( false === $public_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
			return new \WP_Error( 'srm_bad_pubkey', __( 'کلید عمومی امضا در افزونه نامعتبر است.', 'smart-request-manager' ) );
		}

		if ( false === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
			return new \WP_Error( 'srm_bad_signature', __( 'ساختار امضای دیجیتال معتبر نیست.', 'smart-request-manager' ) );
		}

		if ( ! sodium_crypto_sign_verify_detached( $signature, $payload, $public_key ) ) {
			return new \WP_Error( 'srm_invalid_signature', __( 'امضای دیجیتال Ed25519 نامعتبر است؛ فایل رد شد.', 'smart-request-manager' ) );
		}

		return true;
	}

	/**
	 * Verifies SHA-256 digest and detached Ed25519 signature for a downloaded file on disk.
	 *
	 * @return bool|\WP_Error True when valid, WP_Error otherwise.
	 */
	public static function verify_file( string $file_path, string $expected_sha256, string $signature_b64 ): bool|\WP_Error {
		if ( ! is_readable( $file_path ) ) {
			return new \WP_Error( 'srm_file_unreadable', __( 'فایل دانلودشده قابل خواندن نیست.', 'smart-request-manager' ) );
		}

		$payload = file_get_contents( $file_path );
		if ( false === $payload ) {
			return new \WP_Error( 'srm_file_read_failed', __( 'خواندن فایل دانلودشده ناموفق بود.', 'smart-request-manager' ) );
		}

		return self::verify_bytes( $payload, $expected_sha256, $signature_b64 );
	}
}