<?php
/**
 * Wires services and hooks.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper;

use LinkKeeper\Abilities\Abilities;
use LinkKeeper\Admin\Admin;
use LinkKeeper\Audit\Auditor;
use LinkKeeper\Checking\LinkChecker;
use LinkKeeper\Database\Migrator;
use LinkKeeper\Extraction\Indexer;
use LinkKeeper\Fixing\LinkFixer;
use LinkKeeper\Notifications\WeeklyDigest;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Report\DataExport;
use LinkKeeper\Report\StatusReport;
use LinkKeeper\Repository\AuditRepository;
use LinkKeeper\Repository\HostRepository;
use LinkKeeper\Repository\InstanceRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Settings\Options;
use LinkKeeper\Support\Sites;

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
	 * Content auditor.
	 *
	 * @var Auditor
	 */
	public Auditor $auditor;

	/**
	 * Weekly email.
	 *
	 * @var WeeklyDigest
	 */
	public WeeklyDigest $digest;

	/**
	 * Links table.
	 *
	 * @var LinkRepository
	 */
	public LinkRepository $links;

	/**
	 * Link occurrences table.
	 *
	 * @var InstanceRepository
	 */
	public InstanceRepository $instances;

	/**
	 * Index queue table.
	 *
	 * @var SourceRepository
	 */
	public SourceRepository $sources;

	/**
	 * Content audit table.
	 *
	 * @var AuditRepository
	 */
	public AuditRepository $issues;

	/**
	 * Link fixer (lazy).
	 *
	 * @var LinkFixer|null
	 */
	private ?LinkFixer $fixer = null;

	/**
	 * Builds services.
	 */
	private function __construct() {
		$this->options   = new Options();
		$this->links     = new LinkRepository();
		$this->instances = new InstanceRepository();
		$this->sources   = new SourceRepository();
		$this->issues    = new AuditRepository();
		$hosts           = new HostRepository();

		$this->indexer   = new Indexer( $this->options, $this->sources, $this->links, $this->instances );
		$this->checker   = new LinkChecker( $this->options, $this->links, $hosts );
		$this->auditor   = new Auditor( $this->options, $this->issues, $this->sources, $this->links );
		$this->scheduler = new Scheduler( $this->options, $this->indexer, $this->checker, $this->auditor, $this->sources, $this->links );
		$this->digest    = new WeeklyDigest( $this->options, $this->links, $this->issues );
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

		add_action( 'update_option_' . Options::OPTION, array( $this, 'on_settings_changed' ), 10, 2 );

		$this->indexer->register_hooks();
		$this->scheduler->register_hooks();
		$this->auditor->register_hooks();
		$this->digest->register_hooks();
		( new Abilities( $this ) )->register_hooks();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'link-keeper', Cli\Command::class );
		}

		if ( is_admin() ) {
			( new Admin( $this ) )->register_hooks();
		}
	}

	/**
	 * Link repository.
	 */
	public function links(): LinkRepository {
		return $this->links;
	}

	/**
	 * Link fixer.
	 */
	public function fixer(): LinkFixer {
		if ( null === $this->fixer ) {
			$this->fixer = new LinkFixer( $this->indexer, $this->links, $this->instances );
		}
		return $this->fixer;
	}

	/**
	 * Report rows and status for CSV, WP-CLI and abilities.
	 */
	public function export(): DataExport {
		return new DataExport( $this->links, $this->instances, $this->sources, $this->issues );
	}

	/**
	 * Scan status figures.
	 */
	public function status_report(): StatusReport {
		return new StatusReport( $this->options, $this->links, $this->instances, $this->sources, $this->issues );
	}

	/**
	 * Reacts to saved settings: rescan when the scanned content changes,
	 * apply exclusion rules to stored links at once.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value     New settings.
	 */
	public function on_settings_changed( $old_value, $value ): void {
		$old = array_merge( Options::defaults(), is_array( $old_value ) ? $old_value : array() );
		$new = array_merge( Options::defaults(), is_array( $value ) ? $value : array() );

		foreach ( array( 'post_types', 'post_statuses', 'scan_comments', 'audit_checks' ) as $key ) {
			if ( $old[ $key ] != $new[ $key ] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- arrays compared by value.
				$this->indexer->enqueue_all();
				update_option( Auditor::ORPHANS_DIRTY, 1, false );
				break;
			}
		}
		if ( $old['exclusions'] != $new['exclusions'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- arrays compared by value.
			$this->checker->sync_exclusions();
		}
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
		Sites::each( array( self::class, 'activate_site' ), (bool) $network_wide );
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
		WeeklyDigest::ensure_scheduled();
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
		Sites::each( array( Scheduler::class, 'unschedule' ), (bool) $network_wide );
	}
}
