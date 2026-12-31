<?php
/**
 * Builds a clean WordPress plugin ZIP, computes SHA-256, Ed25519-signs it,
 * and generates update.json for GitHub Releases distribution.
 *
 * Intended to run inside GitHub Actions with PHP 8.1+ and ext-sodium + ext-zip.
 */

declare( strict_types=1 );

$repo_root  = dirname( __DIR__ );
$build_dir  = $repo_root . '/build';
$slug       = 'smart-request-manager';
$secret_b64 = (string) preg_replace( '/\s+/', '', (string) getenv( 'SRM_SIGNING_PRIVATE_KEY' ) );
$tag_name   = trim( (string) getenv( 'GITHUB_REF_NAME' ) );
$repo_name  = trim( (string) getenv( 'GITHUB_REPOSITORY' ) );
$changelog  = trim( (string) getenv( 'SRM_CHANGELOG' ) );

function fail( string $message ): never {
	fwrite( STDERR, "[ERROR] {$message}\n" );
	exit( 1 );
}

if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
	fail( 'PHP sodium extension is required.' );
}
if ( ! class_exists( ZipArchive::class ) ) {
	fail( 'PHP zip extension is required.' );
}
if ( '' === $secret_b64 ) {
	fail( 'SRM_SIGNING_PRIVATE_KEY environment variable is empty.' );
}

$secret_key = base64_decode( $secret_b64, true );
if ( false === $secret_key || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret_key ) ) {
	fail( 'SRM_SIGNING_PRIVATE_KEY is not a valid base64-encoded Ed25519 secret key.' );
}

// Support both repo layouts: files at repo root OR inside smart-request-manager/ subfolder.
if ( is_file( $repo_root . '/smart-request-manager.php' ) ) {
	$plugin_root = $repo_root;
} elseif ( is_file( $repo_root . '/' . $slug . '/smart-request-manager.php' ) ) {
	$plugin_root = $repo_root . '/' . $slug;
} else {
	fail( 'smart-request-manager.php not found at repository root or inside smart-request-manager/.' );
}

$header = (string) file_get_contents( $plugin_root . '/smart-request-manager.php' );

$extract_header = static function ( string $key ) use ( $header ): string {
	if ( 1 === preg_match( '/^\s*\*\s*' . preg_quote( $key, '/' ) . ':\s*(.+?)\s*$/mi', $header, $m ) ) {
		return trim( $m[1] );
	}
	return '';
};

$version      = $extract_header( 'Version' );
$requires_wp  = $extract_header( 'Requires at least' ) ?: '6.6';
$requires_php = $extract_header( 'Requires PHP' ) ?: '8.1';
$plugin_name  = $extract_header( 'Plugin Name' ) ?: 'Smart Request Manager';

if ( '' === $version ) {
	fail( 'Could not read Version header from smart-request-manager.php.' );
}

if ( '' !== $tag_name ) {
	$tag_ver = ltrim( $tag_name, 'vV' );
	if ( $tag_ver !== $version ) {
		fail( "Git tag '{$tag_name}' does not match plugin Version header '{$version}'." );
	}
} else {
	$tag_name = 'v' . $version;
}

if ( '' === $repo_name ) {
	$repo_name = 'AmiiirCom/wp-smart-request-manager';
}

if ( ! is_dir( $build_dir ) && ! mkdir( $build_dir, 0755, true ) ) {
	fail( 'Failed to create build/ directory.' );
}

$zip_path = $build_dir . '/' . $slug . '.zip';
if ( is_file( $zip_path ) ) {
	unlink( $zip_path );
}

$zip = new ZipArchive();
if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	fail( 'Failed to create ZIP archive.' );
}

$exclude_top_dirs = array( '.git', '.github', 'build', 'dist', 'rules', 'scripts', 'node_modules', 'tests' );
$exclude_files    = array( '.gitignore', '.gitattributes', 'README.md', 'CHANGELOG.md', 'composer.json', 'composer.lock', 'phpcs.xml', 'phpcs.xml.dist', 'phpunit.xml', 'phpunit.xml.dist' );

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $plugin_root, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::SELF_FIRST
);

$root_len = strlen( $plugin_root ) + 1;
$added    = 0;

foreach ( $iterator as $item ) {
	/** @var SplFileInfo $item */
	$full_path = $item->getPathname();
	if ( $item->isLink() ) {
		continue;
	}

	$rel = str_replace( '\\', '/', substr( $full_path, $root_len ) );
	if ( '' === $rel ) {
		continue;
	}

	$parts     = explode( '/', $rel );
	$top_entry = $parts[0];

	if ( in_array( $top_entry, $exclude_top_dirs, true ) ) {
		continue;
	}
	if ( 1 === count( $parts ) && in_array( $top_entry, $exclude_files, true ) ) {
		continue;
	}
	if ( str_ends_with( $rel, '.DS_Store' ) || str_ends_with( $rel, '.log' ) || str_ends_with( $rel, '.bak' ) ) {
		continue;
	}

	$zip_entry = $slug . '/' . $rel;
	if ( $item->isDir() ) {
		$zip->addEmptyDir( $zip_entry );
	} else {
		$zip->addFile( $full_path, $zip_entry );
		$added++;
	}
}

$zip->close();

if ( 0 === $added || ! is_file( $zip_path ) ) {
	fail( 'ZIP archive contains no files.' );
}

$zip_bytes = file_get_contents( $zip_path );
if ( false === $zip_bytes ) {
	fail( 'Failed to read created ZIP file.' );
}

$sha256    = hash( 'sha256', $zip_bytes );
$signature = base64_encode( sodium_crypto_sign_detached( $zip_bytes, $secret_key ) );

// Self-verify signature before publishing.
$public_key = sodium_crypto_sign_publickey_from_secretkey( $secret_key );
if ( ! sodium_crypto_sign_verify_detached( base64_decode( $signature, true ), $zip_bytes, $public_key ) ) {
	fail( 'Release ZIP signature self-verification failed.' );
}

$manifest = array(
	'schema_version' => 1,
	'name'           => $plugin_name,
	'slug'           => $slug,
	'version'        => $version,
	'requires_wp'    => $requires_wp,
	'requires_php'   => $requires_php,
	'tested'         => '7.0',
	'homepage'       => 'https://github.com/' . $repo_name,
	'download_url'   => 'https://github.com/' . $repo_name . '/releases/download/' . rawurlencode( $tag_name ) . '/' . $slug . '.zip',
	'bytes'          => strlen( $zip_bytes ),
	'sha256'         => $sha256,
	'signature'      => $signature,
	'changelog'      => '' !== $changelog ? $changelog : "Release {$tag_name}",
	'released_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
);

file_put_contents(
	$build_dir . '/update.json',
	json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n"
);

echo "Built {$slug}.zip v{$version} ({$added} files, " . strlen( $zip_bytes ) . " bytes)\n";
echo "SHA-256: {$sha256}\n";