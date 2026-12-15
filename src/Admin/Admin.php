<?php
/**
 * Admin menu, assets and shared helpers.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the admin screens. Nothing is shown outside the plugin's own pages.
 */
final class Admin {

	public const SLUG          = 'link-keeper';
	public const SLUG_STATUS   = 'link-keeper-status';
	public const SLUG_SETTINGS = 'link-keeper-settings';
	public const SLUG_AUDIT    = 'link-keeper-audit';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Report page.
	 *
	 * @var ReportPage
	 */
	private ReportPage $report;

	/**
	 * Status page.
	 *
	 * @var StatusPage
	 */
	private StatusPage $status;

	/**
	 * Settings page.
	 *
	 * @var SettingsPage
	 */
	private SettingsPage $settings;

	/**
	 * Audit page.
	 *
	 * @var AuditPage
	 */
	private AuditPage $audit;

	/**
	 * Page hook suffixes.
	 *
	 * @var string[]
	 */
	private array $hooks = array();

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin   = $plugin;
		$this->report   = new ReportPage( $plugin );
		$this->status   = new StatusPage( $plugin );
		$this->settings = new SettingsPage( $plugin );
		$this->audit    = new AuditPage( $plugin );
	}

	/**
	 * Capability needed for every screen and action.
	 */
	public static function capability(): string {
		/**
		 * Filters the capability required to use Link Keeper.
		 *
		 * @param string $capability Default manage_options.
		 */
		return (string) apply_filters( 'lkeeper_capability', 'manage_options' );
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_init', array( $this->settings, 'register' ) );
		add_action( 'admin_post_' . ReportPage::ACTION_LINK, array( $this->report, 'handle_link_action' ) );
		add_action( 'admin_post_' . ReportPage::ACTION_APPLY, array( $this->report, 'handle_apply' ) );
		add_action( 'admin_post_' . StatusPage::ACTION, array( $this->status, 'handle_action' ) );
		add_action( 'admin_post_' . AuditPage::ACTION, array( $this->audit, 'handle_action' ) );
		add_action( 'admin_post_' . ReportPage::ACTION_WAYBACK, array( $this->report, 'handle_wayback' ) );
		add_action( 'admin_post_' . CsvExport::ACTION, array( new CsvExport( $this->plugin ), 'handle' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LKEEPER_FILE ), array( $this, 'action_links' ) );
		add_filter( 'set_screen_option_lkeeper_per_page', array( self::class, 'save_per_page' ), 10, 3 );
	}

	/**
	 * Saves the "rows per page" screen option.
	 *
	 * @param mixed  $status Default false.
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return int
	 */
	public static function save_per_page( $status, $option, $value ): int {
		return min( 200, max( 1, (int) $value ) );
	}

	/**
	 * Menu entries.
	 */
	public function menu(): void {
		$cap = self::capability();

		$problems = $this->plugin->links()->count_by_status();
		$count    = (int) ( $problems['broken'] ?? 0 );
		$bubble   = $count > 0 ? ' <span class="awaiting-mod count-' . $count . '"><span class="pending-count">' . number_format_i18n( $count ) . '</span></span>' : '';

		$this->hooks[] = (string) add_menu_page(
			__( 'Link Keeper', 'link-keeper' ),
			__( 'Link Keeper', 'link-keeper' ) . $bubble,
			$cap,
			self::SLUG,
			array( $this->report, 'render' ),
			'dashicons-admin-links',
			81
		);
		$report_hook   = (string) add_submenu_page( self::SLUG, __( 'Link report', 'link-keeper' ), __( 'Link report', 'link-keeper' ), $cap, self::SLUG, array( $this->report, 'render' ) );
		$this->hooks[] = $report_hook;
		$audit_hook    = (string) add_submenu_page( self::SLUG, __( 'Content audit', 'link-keeper' ), __( 'Content audit', 'link-keeper' ), $cap, self::SLUG_AUDIT, array( $this->audit, 'render' ) );
		$this->hooks[] = $audit_hook;
		$this->hooks[] = (string) add_submenu_page( self::SLUG, __( 'Scan status', 'link-keeper' ), __( 'Status', 'link-keeper' ), $cap, self::SLUG_STATUS, array( $this->status, 'render' ) );
		$this->hooks[] = (string) add_submenu_page( self::SLUG, __( 'Link Keeper settings', 'link-keeper' ), __( 'Settings', 'link-keeper' ), $cap, self::SLUG_SETTINGS, array( $this->settings, 'render' ) );

		add_action( 'load-' . $report_hook, array( $this->report, 'load' ) );
		add_action( 'load-' . $audit_hook, array( $this->audit, 'load' ) );
	}

	/**
	 * Styles on the plugin's own pages only.
	 *
	 * @param string $hook Current page hook.
	 */
	public function assets( $hook ): void {
		if ( ! in_array( (string) $hook, $this->hooks, true ) ) {
			return;
		}
		wp_enqueue_style( 'link-keeper-admin', plugins_url( 'assets/admin.css', LKEEPER_FILE ), array(), LKEEPER_VERSION );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( $links ): array {
		$links   = (array) $links;
		$links[] = '<a href="' . esc_url( self::url( self::SLUG_SETTINGS ) ) . '">' . esc_html__( 'Settings', 'link-keeper' ) . '</a>';
		return $links;
	}

	/**
	 * URL of a plugin page.
	 *
	 * @param string               $page Page slug.
	 * @param array<string, mixed> $args Query args.
	 */
	public static function url( string $page = self::SLUG, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Stops unless the current user may use the plugin and the nonce is valid.
	 *
	 * @param string $nonce_action Nonce action.
	 */
	public static function verify( string $nonce_action ): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'link-keeper' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	/**
	 * Prints a notice passed through the lkeeper_msg query arg.
	 */
	public static function print_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$msg = isset( $_GET['lkeeper_msg'] ) ? sanitize_key( wp_unslash( $_GET['lkeeper_msg'] ) ) : '';
		$n   = isset( $_GET['lkeeper_n'] ) ? absint( $_GET['lkeeper_n'] ) : 0;
		$m   = isset( $_GET['lkeeper_m'] ) ? absint( $_GET['lkeeper_m'] ) : 0;
		// phpcs:enable
		if ( '' === $msg ) {
			return;
		}

		$type = 'success';
		switch ( $msg ) {
			case 'recheck':
				/* translators: %d: number of links. */
				$text = sprintf( _n( '%d link checked.', '%d links checked.', $n, 'link-keeper' ), $n );
				if ( $m > 0 ) {
					/* translators: %d: number of links. */
					$text .= ' ' . sprintf( _n( '%d more will be checked in the background.', '%d more will be checked in the background.', $m, 'link-keeper' ), $m );
				}
				break;
			case 'ignore':
				/* translators: %d: number of links. */
				$text = sprintf( _n( '%d link ignored.', '%d links ignored.', $n, 'link-keeper' ), $n );
				break;
			case 'unignore':
				/* translators: %d: number of links. */
				$text = sprintf( _n( '%d link returned to checking.', '%d links returned to checking.', $n, 'link-keeper' ), $n );
				break;
			case 'fixed':
				/* translators: %d: number of posts. */
				$text = sprintf( _n( '%d post updated. A revision was saved.', '%d posts updated. Revisions were saved.', $n, 'link-keeper' ), $n );
				if ( $m > 0 ) {
					$type = 'warning';
					/* translators: %d: number of posts. */
					$text .= ' ' . sprintf( _n( '%d post was not changed.', '%d posts were not changed.', $m, 'link-keeper' ), $m );
				}
				break;
			case 'nothing':
				$type = 'warning';
				$text = __( 'Nothing selected.', 'link-keeper' );
				break;
			case 'ran':
				/* translators: 1: number of posts indexed, 2: number of links checked. */
				$text = sprintf( __( 'Run finished: %1$d posts indexed, %2$d links checked.', 'link-keeper' ), $n, $m );
				break;
			case 'overloaded':
				$type = 'warning';
				$text = __( 'Your site seems overloaded, so scanning waits for a while. See the note below.', 'link-keeper' );
				break;
			case 'busy':
				$type = 'warning';
				$text = __( 'A background run is in progress or scanning is paused. Try again in a minute.', 'link-keeper' );
				break;
			case 'rescan':
				/* translators: %d: number of posts. */
				$text = sprintf( _n( '%d post queued for a full rescan.', '%d posts queued for a full rescan.', $n, 'link-keeper' ), $n );
				break;
			case 'recheck_all':
				/* translators: %d: number of links. */
				$text = sprintf( _n( '%d link queued for checking.', '%d links queued for checking.', $n, 'link-keeper' ), $n );
				break;
			case 'paused':
				$text = __( 'Scanning paused.', 'link-keeper' );
				break;
			case 'resumed':
				$text = __( 'Scanning resumed.', 'link-keeper' );
				break;
			case 'dismissed':
				/* translators: %d: number of issues. */
				$text = sprintf( _n( '%d issue hidden.', '%d issues hidden.', $n, 'link-keeper' ), $n );
				break;
			case 'restored':
				/* translators: %d: number of issues. */
				$text = sprintf( _n( '%d issue shown again.', '%d issues shown again.', $n, 'link-keeper' ), $n );
				break;
			case 'wayback':
				$text = __( 'A saved copy was found in the Web Archive. Check it, then apply the replacement below.', 'link-keeper' );
				break;
			case 'wayback_none':
				$type = 'warning';
				$text = __( 'The Web Archive has no saved copy of this URL.', 'link-keeper' );
				break;
			case 'wayback_error':
				$type = 'error';
				$text = __( 'The Web Archive could not be reached. Try again later.', 'link-keeper' );
				break;
			case 'digest':
				$type = $n ? 'success' : 'error';
				$text = $n ? __( 'Summary email sent.', 'link-keeper' ) : __( 'The summary email could not be sent. Check that this site can send email.', 'link-keeper' );
				break;
			default:
				return;
		}

		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}
}
