<?php
/**
 * Validates, merges, compiles, and Ed25519-signs SRM rule JSON files.
 *
 * Intended to run inside GitHub Actions with PHP 8.1+ and ext-sodium.
 */

declare( strict_types=1 );

$root_dir   = dirname( __DIR__ );
$rules_dir  = $root_dir . '/rules';
$dist_dir   = $root_dir . '/dist';
$secret_b64 = trim( (string) getenv( 'SRM_SIGNING_PRIVATE_KEY' ) );

function fail( string $message ): never {
	fwrite( STDERR, "[ERROR] {$message}\n" );
	exit( 1 );
}

if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
	fail( 'PHP sodium extension is required.' );
}

if ( '' === $secret_b64 ) {
	fail( 'SRM_SIGNING_PRIVATE_KEY environment variable is empty.' );
}

$secret_b64 = (string) preg_replace( '/\s+/', '', $secret_b64 );
$secret_key = base64_decode( $secret_b64, true );
if ( false === $secret_key ) {
	fail( 'SRM_SIGNING_PRIVATE_KEY is not valid base64 (cleaned length: ' . strlen( $secret_b64 ) . ' chars, expected: 88).' );
}
if ( SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret_key ) ) {
	fail( 'SRM_SIGNING_PRIVATE_KEY decoded to ' . strlen( $secret_key ) . ' bytes (expected: ' . SODIUM_CRYPTO_SIGN_SECRETKEYBYTES . ').' );
}

if ( ! is_dir( $rules_dir ) ) {
	fail( 'rules/ directory not found.' );
}

$files = glob( $rules_dir . '/*.json' );
if ( ! is_array( $files ) || array() === $files ) {
	fail( 'No JSON files found inside rules/.' );
}
sort( $files );

$allowed_risks   = array( 'critical', 'caution', 'safe' );
$allowed_status  = array( 'allow', 'timeout', 'block' );
$allowed_scopes  = array( 'all', 'admin', 'frontend', 'cron', 'rest' );
$allowed_match   = array(
	'host_exact',
	'host_suffix',
	'host_contains',
	'host_regex',
	'path_prefix',
	'path_contains',
	'sample_contains',
	'component_slug',
);

$merged_rules  = array();
$merged_errors = array();
$seen_ids      = array();

foreach ( $files as $file ) {
	$base = basename( $file );
	$raw  = file_get_contents( $file );
	if ( false === $raw ) {
		fail( "Cannot read {$base}" );
	}

	try {
		$doc = json_decode( $raw, true, 16, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		fail( "Invalid JSON in {$base}: " . $e->getMessage() );
	}

	if ( ! is_array( $doc ) || ! isset( $doc['type'] ) ) {
		fail( "Missing 'type' field in {$base}." );
	}

	if ( 'errors' === $doc['type'] ) {
		if ( ! isset( $doc['errors'] ) || ! is_array( $doc['errors'] ) ) {
			fail( "Invalid 'errors' map in {$base}." );
		}
		foreach ( $doc['errors'] as $code => $entry ) {
			$norm_code = strtoupper( trim( (string) $code ) );
			if ( '' === $norm_code || ! is_array( $entry ) || empty( $entry['fa'] ) || ! is_string( $entry['fa'] ) ) {
				fail( "Invalid error entry '{$code}' in {$base}." );
			}
			$merged_errors[ $norm_code ] = array( 'fa' => trim( $entry['fa'] ) );
		}
		continue;
	}

	if ( 'rules' !== $doc['type'] || ! isset( $doc['rules'] ) || ! is_array( $doc['rules'] ) ) {
		fail( "Unsupported file type or missing 'rules' array in {$base}." );
	}

	foreach ( $doc['rules'] as $idx => $rule ) {
		$ctx = "{$base} rule #{$idx}";
		if ( ! is_array( $rule ) ) {
			fail( "{$ctx}: rule must be an object." );
		}

		$id = trim( (string) ( $rule['id'] ?? '' ) );
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{1,63}$/', $id ) ) {
			fail( "{$ctx}: invalid rule id '{$id}'." );
		}
		if ( isset( $seen_ids[ $id ] ) ) {
			fail( "{$ctx}: duplicate rule id '{$id}'." );
		}
		$seen_ids[ $id ] = true;

		$risk = (string) ( $rule['risk'] ?? '' );
		if ( ! in_array( $risk, $allowed_risks, true ) ) {
			fail( "{$ctx} ({$id}): invalid risk '{$risk}'." );
		}

		$match = $rule['match'] ?? null;
		if ( ! is_array( $match ) || array() === $match ) {
			fail( "{$ctx} ({$id}): match must be a non-empty object." );
		}

		$clean_match = array();
		foreach ( $match as $m_key => $m_val ) {
			if ( ! in_array( $m_key, $allowed_match, true ) ) {
				fail( "{$ctx} ({$id}): unknown match key '{$m_key}'." );
			}

			if ( 'host_regex' === $m_key ) {
				if ( ! is_string( $m_val ) || strlen( $m_val ) > 180 ) {
					fail( "{$ctx} ({$id}): host_regex must be a string <= 180 chars." );
				}
				if ( '' !== $m_val ) {
					if ( false === @preg_match( '~' . $m_val . '~i', 'example.com' ) ) {
						fail( "{$ctx} ({$id}): invalid host_regex syntax." );
					}
					$clean_match['host_regex'] = $m_val;
				}
				continue;
			}

			if ( ! is_array( $m_val ) ) {
				fail( "{$ctx} ({$id}): match.{$m_key} must be an array." );
			}

			$items = array();
			foreach ( $m_val as $item ) {
				if ( ! is_string( $item ) ) {
					fail( "{$ctx} ({$id}): match.{$m_key} items must be strings." );
				}
				$norm = strtolower( trim( $item ) );
				if ( '' !== $norm ) {
					$items[] = $norm;
				}
			}

			if ( array() !== $items ) {
				$clean_match[ $m_key ] = array_values( array_unique( $items ) );
			}
		}

		if ( array() === $clean_match ) {
			fail( "{$ctx} ({$id}): match has no usable conditions." );
		}

		foreach ( array( 'title', 'desc', 'hint' ) as $txt_field ) {
			if ( ! isset( $rule[ $txt_field ]['fa'] ) || ! is_string( $rule[ $txt_field ]['fa'] ) || '' === trim( $rule[ $txt_field ]['fa'] ) ) {
				fail( "{$ctx} ({$id}): missing {$txt_field}.fa text." );
			}
		}

		$rec        = isset( $rule['recommend'] ) && is_array( $rule['recommend'] ) ? $rule['recommend'] : array();
		$rec_status = (string) ( $rec['status'] ?? 'allow' );
		$rec_scope  = (string) ( $rec['scope'] ?? 'all' );
		$rec_to     = max( 0, min( 15, (int) ( $rec['timeout_sec'] ?? 0 ) ) );

		if ( ! in_array( $rec_status, $allowed_status, true ) ) {
			fail( "{$ctx} ({$id}): invalid recommend.status '{$rec_status}'." );
		}
		if ( ! in_array( $rec_scope, $allowed_scopes, true ) ) {
			fail( "{$ctx} ({$id}): invalid recommend.scope '{$rec_scope}'." );
		}

		$merged_rules[] = array(
			'id'        => $id,
			'priority'  => max( 1, min( 999, (int) ( $rule['priority'] ?? 50 ) ) ),
			'match'     => $clean_match,
			'category'  => preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) ( $rule['category'] ?? 'general' ) ) ),
			'risk'      => $risk,
			'recommend' => array(
				'status'      => $rec_status,
				'scope'       => $rec_scope,
				'timeout_sec' => $rec_to,
			),
			'title'     => array( 'fa' => trim( $rule['title']['fa'] ) ),
			'desc'      => array( 'fa' => trim( $rule['desc']['fa'] ) ),
			'hint'      => array( 'fa' => trim( $rule['hint']['fa'] ) ),
		);
	}
}

if ( array() === $merged_rules ) {
	fail( 'Compiled rules list is empty.' );
}

// Deterministic ordering: highest priority first, then ID ascending.
usort(
	$merged_rules,
	static function ( array $a, array $b ): int {
		if ( $a['priority'] !== $b['priority'] ) {
			return $b['priority'] <=> $a['priority'];
		}
		return strcmp( $a['id'], $b['id'] );
	}
);
ksort( $merged_errors );

$version    = gmdate( 'Y.m.d.His' );
$updated_at = gmdate( 'Y-m-d\TH:i:s\Z' );

$bundle = array(
	'schema_version' => 1,
	'version'        => $version,
	'updated_at'     => $updated_at,
	'rules'          => $merged_rules,
	'errors'         => $merged_errors,
);

$json_bytes = json_encode(
	$bundle,
	JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);

$sha256    = hash( 'sha256', $json_bytes );
$signature = base64_encode( sodium_crypto_sign_detached( $json_bytes, $secret_key ) );

// Self-verify signature before writing output.
$public_key = sodium_crypto_sign_publickey_from_secretkey( $secret_key );
if ( ! sodium_crypto_sign_verify_detached( base64_decode( $signature, true ), $json_bytes, $public_key ) ) {
	fail( 'Signature self-verification failed.' );
}

$manifest = array(
	'schema_version' => 1,
	'version'        => $version,
	'updated_at'     => $updated_at,
	'rules_count'    => count( $merged_rules ),
	'errors_count'   => count( $merged_errors ),
	'bytes'          => strlen( $json_bytes ),
	'sha256'         => $sha256,
	'signature'      => $signature,
	'url'            => 'https://raw.githubusercontent.com/AmiiirCom/wp-smart-request-manager/rules-data/dist/rules.json',
);

if ( ! is_dir( $dist_dir ) && ! mkdir( $dist_dir, 0755, true ) ) {
	fail( 'Failed to create dist/ directory.' );
}

file_put_contents( $dist_dir . '/rules.json', $json_bytes );
file_put_contents(
	$dist_dir . '/rules-manifest.json',
	json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n"
);

echo "Built dist/rules.json v{$version} (" . count( $merged_rules ) . " rules, " . count( $merged_errors ) . " errors, " . strlen( $json_bytes ) . " bytes)\n";
