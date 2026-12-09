<?php
/**
 * Wires services and hooks.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper;

use LinkKeeper\Checking\LinkChecker;
use LinkKeeper\Database\Migrator;
use LinkKeeper\Extraction\Indexer;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin entry point.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	public Options $options;

	/**
	 * Indexer.
	 *
	 * @var Indexer
	 */
	public Indexer $indexer;

	/**
	 * Link checker.
	 *
	 * @var LinkChecker
	 */
	public LinkChecker $checker;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	public Scheduler $scheduler;

	/**
	 * Builds services.
	 */
	private function __construct() {
		$this->options   = new Options();
		$this->indexer   = new Indexer( $this->options );
		$this->checker   = new LinkChecker( $this->options );
		$this->scheduler = new Scheduler( $this->options, $this->indexer, $this->checker );
	}

	/**
	 * Returns the plugin instance, booting it on first call.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Registers hooks.
	 */
	private function boot(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_init', array( self::class, 'maybe_migrate' ) );
		add_action( 'admin_notices', array( self::class, 'migration_error_notice' ) );
		add_action( 'wp_initialize_site', array( self::class, 'on_new_site' ), 200 );

		$this->indexer->register_hooks();
		$this->scheduler->register_hooks();
	}

	/**
	 * Loads bundled translations (WordPress.org language packs take priority).
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'link-keeper', false, dirname( plugin_basename( LKEEPER_FILE ) ) . '/languages' );
	}

	/**
	 * Applies pending migrations after a plugin update.
	 */
	public static function maybe_migrate(): void {
		if ( Migrator::needs_migration() ) {
			Migrator::migrate();
		}
	}

	/**
	 * Shows a migration error on the Plugins screen only.
	 */
	public static function migration_error_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$error  = Migrator::last_error();
		if ( null === $error || ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p><p><code>%s</code></p></div>',
			esc_html__( 'Link Keeper could not update its database tables. Scanning is paused; your content and data are safe. Please contact support with the message below.', 'link-keeper' ),
			esc_html( $error['message'] )
		);
	}

	/**
	 * Activation (per site, or every site on network activation).
	 *
	 * @param bool $network_wide Network activation.
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}
		self::activate_site();
	}

	/**
	 * Sets up one site.
	 */
	public static function activate_site(): void {
		Options::install();
		if ( ! Migrator::migrate() ) {
			return;
		}
		( new Indexer( new Options() ) )->enqueue_all();
		Scheduler::ensure_scheduled();
	}

	/**
	 * A site was added to a network where the plugin is network-active.
	 *
	 * @param \WP_Site $site New site.
	 */
	public static function on_new_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! $site instanceof \WP_Site || ! is_plugin_active_for_network( plugin_basename( LKEEPER_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::activate_site();
		restore_current_blog();
	}

	/**
	 * Deactivation: stop background work, keep data.
	 *
	 * @param bool $network_wide Network deactivation.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				Scheduler::unschedule();
				restore_current_blog();
			}
			return;
		}
		Scheduler::unschedule();
	}
}
