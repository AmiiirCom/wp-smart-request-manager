<?php
/**
 * Core plugin bootstrap and dependency coordinator.
 *
 * @package SmartRequestManager
 */

declare( strict_types=1 );

namespace SmartRequestManager;

use SmartRequestManager\Admin\AdminBar;
use SmartRequestManager\Admin\AdminController;
use SmartRequestManager\Update\PluginUpdater;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Orchestrates lifecycle hooks with minimal runtime overhead.
 */
final class Plugin {

	private static ?self $instance = null;

	private bool $booted = false;

	private Settings $settings;

	private Repository $repository;

	private Interceptor $interceptor;

	private ?AdminController $admin = null;

	private function __construct() {
		$this->settings    = new Settings();
		$this->repository  = new Repository( $this->settings );
		$this->interceptor = new Interceptor( $this->settings, $this->repository );
	}

	/**
	 * Returns the singleton plugin instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Runs plugin activation tasks.
	 */
	public static function activate(): void {
		Schema::install();
		( new Settings() )->ensure_exists();

		$repo = new Repository( new Settings() );
		$repo->rebuild_rule_index();
	}

	/**
	 * Runs plugin deactivation tasks without deleting user rules.
	 */
	public static function deactivate(): void {
		// Rules and history are preserved on deactivation; uninstall.php cleans them up.
	}

	/**
	 * Registers all plugin hooks.
	 *
	 * Does not execute any database queries on requests without outgoing HTTP calls.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Load translations on init to comply with WordPress 6.7+ and 7.0 timing rules.
		add_action( 'init', array( $this, 'load_textdomain' ), 1 );

		// Register HTTP interceptor early so requests triggered before init are tracked.
		$this->interceptor->register_hooks();

		// Admin bar indicator only runs when the admin bar is actually displayed.
		( new AdminBar( $this->settings ) )->register_hooks();

		// Lazy-load admin & updater classes exclusively inside wp-admin.
		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'maybe_upgrade_db' ), 5 );
			( new PluginUpdater() )->register_hooks();
			$this->admin = new AdminController( $this->settings, $this->repository );
			$this->admin->register_hooks();
		}
	}

	/**
	 * Loads the plugin text domain for localization.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			SRM_TEXT_DOMAIN,
			false,
			dirname( SRM_BASENAME ) . '/languages'
		);
	}

	/**
	 * Ensures schema and options are up to date (runs in wp-admin only).
	 */
	public function maybe_upgrade_db(): void {
		$installed = get_option( SRM_OPTION_DB_VERSION, '' );
		if ( SRM_DB_VERSION === $installed ) {
			return;
		}

		Schema::install();
		$this->settings->ensure_exists();
		$this->repository->rebuild_rule_index();
	}

	public function settings(): Settings {
		return $this->settings;
	}

	public function repository(): Repository {
		return $this->repository;
	}
}