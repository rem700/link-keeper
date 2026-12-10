<?php
/**
 * Content audit screen.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Audit\Auditor;
use LinkKeeper\Audit\SeoMeta;
use LinkKeeper\Plugin;
use LinkKeeper\Repository\AuditRepository;
use LinkKeeper\Repository\SourceRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Lists audit issues. The only action is hiding an issue (or showing it
 * again); content is never changed from here.
 */
final class AuditPage {

	public const ACTION = 'lkeeper_audit';
	public const NONCE  = 'lkeeper_audit';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Tabs: enabled checks plus hidden issues.
	 *
	 * @return string[]
	 */
	public function tabs(): array {
		$tabs   = $this->plugin->auditor->enabled_checks();
		$tabs[] = 'dismissed';
		return $tabs;
	}

	/**
	 * Before output: bulk actions from the list form.
	 */
	public function load(): void {
		add_screen_option(
			'per_page',
			array(
				'default' => 20,
				'option'  => 'lkeeper_per_page',
			)
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is checked before anything changes.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( '' === $action || '-1' === $action ) {
			$action = isset( $_GET['action2'] ) ? sanitize_key( wp_unslash( $_GET['action2'] ) ) : '';
		}
		if ( isset( $_GET['filter_action'] ) || ! in_array( $action, array( 'dismiss', 'restore' ), true ) ) {
			return;
		}
		$ids = isset( $_GET['issue_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['issue_ids'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint.
		// phpcs:enable
		Admin::verify( 'bulk-issues' );
		$this->apply( $action, $ids );
	}

	/**
	 * Row action handler (admin-post.php).
	 */
	public function handle_action(): void {
		Admin::verify( self::NONCE );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified above.
		$op  = isset( $_GET['op'] ) ? sanitize_key( wp_unslash( $_GET['op'] ) ) : '';
		$ids = isset( $_GET['issue_ids'] ) ? array_map( 'absint', explode( ',', (string) wp_unslash( $_GET['issue_ids'] ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint.
		// phpcs:enable
		$this->apply( $op, $ids );
	}

	/**
	 * Hides or restores issues, then redirects back.
	 *
	 * @param string $op  dismiss or restore.
	 * @param int[]  $ids Issue IDs.
	 */
	private function apply( string $op, array $ids ): void {
		$args = array( 'lkeeper_msg' => 'nothing' );
		if ( in_array( $op, array( 'dismiss', 'restore' ), true ) && array() !== array_filter( $ids ) ) {
			$args = array(
				'lkeeper_msg' => 'dismiss' === $op ? 'dismissed' : 'restored',
				'lkeeper_n'   => ( new AuditRepository() )->set_dismissed( $ids, 'dismiss' === $op ),
			);
		}

		// Return to the tab the user acted on, even when the browser sends no referrer.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, the nonce was checked.
		$check   = isset( $_REQUEST['check'] ) ? sanitize_key( wp_unslash( $_REQUEST['check'] ) ) : '';
		$base    = Admin::url( Admin::SLUG_AUDIT, '' !== $check ? array( 'check' => $check ) : array() );
		$referer = wp_get_referer();
		if ( is_string( $referer ) && false !== strpos( $referer, 'page=' . Admin::SLUG_AUDIT ) ) {
			$base = $referer;
		}
		$base = remove_query_arg( array( 'lkeeper_msg', 'lkeeper_n', 'lkeeper_m', 'action', 'action2', 'issue_ids', '_wpnonce', '_wp_http_referer', 'paged' ), $base );
		if ( '' !== $check ) {
			$base = add_query_arg( 'check', $check, $base );
		}
		wp_safe_redirect( add_query_arg( $args, $base ) );
		exit;
	}

	/**
	 * Page output.
	 */
	public function render(): void {
		if ( ! current_user_can( Admin::capability() ) ) {
			return;
		}
		$tabs    = $this->tabs();
		$table   = new AuditTable( $tabs );
		$filters = AuditTable::current_filters( $tabs );
		$table->prepare_items();

		echo '<div class="wrap lkeeper">';
		echo '<h1>' . esc_html__( 'Content audit', 'link-keeper' ) . '</h1>';
		Admin::print_notice();

		if ( ( new SourceRepository() )->count_dirty() > 0 ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Content is still being scanned in the background, so these numbers are not final yet.', 'link-keeper' ) . '</p></div>';
		}
		$provider = SeoMeta::provider();
		if ( '' === $provider && in_array( 'no_meta_description', (array) $this->plugin->options->get( 'audit_checks' ), true ) ) {
			echo '<p class="description">' . esc_html__( 'No supported SEO plugin (Yoast SEO, Rank Math, SEOPress, All in One SEO) is active, so meta descriptions are not checked.', 'link-keeper' ) . '</p>';
		}

		$table->views();
		printf(
			'<p class="lkeeper-export"><a class="button" href="%1$s">%2$s</a></p>',
			esc_url(
				CsvExport::url(
					'audit',
					array(
						'check'     => $filters['check'],
						'post_type' => $filters['post_type'],
						's'         => $filters['search'],
					)
				)
			),
			esc_html__( 'Download CSV', 'link-keeper' )
		);
		$help = Labels::audit_help( $filters['check'] );
		if ( Auditor::NO_META === $filters['check'] && '' !== $provider ) {
			/* translators: %s: SEO plugin name. */
			$help .= ' ' . sprintf( __( 'Read from %s.', 'link-keeper' ), SeoMeta::name( $provider ) );
		}
		if ( '' !== $help ) {
			echo '<p class="description lkeeper-help">' . esc_html( $help ) . '</p>';
		}

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( Admin::SLUG_AUDIT ) );
		printf( '<input type="hidden" name="check" value="%s" />', esc_attr( $filters['check'] ) );
		$table->search_box( __( 'Search', 'link-keeper' ), 'lkeeper-audit-search' );
		$table->display();
		echo '</form></div>';
	}
}
