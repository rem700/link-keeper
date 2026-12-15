<?php
/**
 * Scan status screen.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Checking\SelfOverload;
use LinkKeeper\Plugin;
use LinkKeeper\Queue\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Shows what the background queue is doing and offers manual controls.
 */
final class StatusPage {

	public const ACTION = 'lkeeper_status';
	public const NONCE  = 'lkeeper_status';

	private const OPS = array( 'run', 'rescan', 'recheck_all', 'recheck_broken', 'pause', 'resume', 'digest' );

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
	 * Button handler (admin-post.php, POST).
	 */
	public function handle_action(): void {
		Admin::verify( self::NONCE );
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( ! in_array( $op, self::OPS, true ) ) {
			$op = '';
		}

		$args = array( 'lkeeper_msg' => 'nothing' );
		switch ( $op ) {
			case 'run':
				$result = $this->plugin->scheduler->tick();
				$busy   = SelfOverload::until() > 0 ? 'overloaded' : 'busy';
				$args   = null === $result
					? array( 'lkeeper_msg' => $busy )
					: array(
						'lkeeper_msg' => 'ran',
						'lkeeper_n'   => $result['indexed'],
						'lkeeper_m'   => $result['checked'],
					);
				break;
			case 'rescan':
				$args = array(
					'lkeeper_msg' => 'rescan',
					'lkeeper_n'   => $this->plugin->indexer->enqueue_all(),
				);
				Scheduler::ensure_scheduled();
				break;
			case 'recheck_all':
				$args = array(
					'lkeeper_msg' => 'recheck_all',
					'lkeeper_n'   => $this->plugin->links()->schedule_all_now(),
				);
				break;
			case 'recheck_broken':
				$links = $this->plugin->links();
				$count = 0;
				foreach ( array( LinkStatus::BROKEN, LinkStatus::TIMEOUT, LinkStatus::MANUAL, LinkStatus::SUSPECT ) as $status ) {
					$count += $links->schedule_status_now( $status );
				}
				$args = array(
					'lkeeper_msg' => 'recheck_all',
					'lkeeper_n'   => $count,
				);
				break;
			case 'pause':
				$this->plugin->options->update( array( 'paused' => true ) );
				$args = array( 'lkeeper_msg' => 'paused' );
				break;
			case 'digest':
				$args = array(
					'lkeeper_msg' => 'digest',
					'lkeeper_n'   => $this->plugin->digest->send() ? 1 : 0,
				);
				break;
			case 'resume':
				$this->plugin->options->update( array( 'paused' => false ) );
				SelfOverload::clear();
				Scheduler::ensure_scheduled();
				$args = array( 'lkeeper_msg' => 'resumed' );
				break;
		}

		wp_safe_redirect( add_query_arg( $args, Admin::url( Admin::SLUG_STATUS ) ) );
		exit;
	}

	/**
	 * Page output.
	 */
	public function render(): void {
		if ( ! current_user_can( Admin::capability() ) ) {
			return;
		}

		$status    = $this->plugin->status_report()->collect();
		$tabs      = $status['tabs'];
		$dirty     = $status['posts_queued'];
		$due       = $status['links_due'];
		$host_wait = $status['links_paused_host'];
		$instances = $status['instances'];
		$paused    = $status['paused'];
		$last      = $status['last_run'];
		$next      = $status['next_run'];

		echo '<div class="wrap lkeeper">';
		echo '<h1>' . esc_html__( 'Scan status', 'link-keeper' ) . '</h1>';
		Admin::print_notice();

		if ( $status['cron_disabled'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'WP-Cron is disabled on this site (DISABLE_WP_CRON). Scanning works only if a server cron job calls wp-cron.php regularly.', 'link-keeper' ) . '</p></div>';
		}
		if ( $paused ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Scanning is paused. Nothing is indexed or checked in the background.', 'link-keeper' ) . '</p></div>';
		}
		$overload = SelfOverload::until();
		if ( $overload > 0 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: local time. */
					__( 'Your site answered slowly or with an overload error (503, 508 or 429), so scanning waits until %s to spare the server. If this happens often, turn on gentle mode in the settings.', 'link-keeper' ),
					wp_date( (string) get_option( 'time_format' ), $overload )
				)
			) . '</p></div>';
			$paused = true; // Offers "Resume" to lift the wait early.
		}

		echo '<table class="widefat striped lkeeper-status-table"><tbody>';
		$this->row( __( 'Links found', 'link-keeper' ), number_format_i18n( $tabs['all'] ) );
		$this->row( __( 'Places where links are used', 'link-keeper' ), number_format_i18n( $instances ) );
		foreach ( array( 'broken', 'manual', 'timeout', 'redirect', 'suspect', 'pending', 'ok', 'ignored', 'excluded' ) as $tab ) {
			$this->row(
				Labels::tab( $tab ),
				sprintf( '<a href="%1$s">%2$s</a>', esc_url( Admin::url( Admin::SLUG, array( 'tab' => $tab ) ) ), esc_html( number_format_i18n( $tabs[ $tab ] ) ) ),
				true
			);
		}
		$this->row( __( 'Posts waiting to be scanned', 'link-keeper' ), number_format_i18n( $dirty ) );
		$this->row( __( 'Links due for a check now', 'link-keeper' ), number_format_i18n( $due ) );
		if ( $host_wait > 0 ) {
			$this->row( __( 'Links waiting for a paused domain', 'link-keeper' ), number_format_i18n( $host_wait ) . ' — ' . __( 'the site asked to slow down (HTTP 429), they are checked later', 'link-keeper' ) );
		}

		if ( null !== $last ) {
			$this->row(
				__( 'Last background run', 'link-keeper' ),
				sprintf(
					/* translators: 1: time ago, 2: posts scanned, 3: links checked, 4: seconds. */
					__( '%1$s ago: %2$d posts scanned, %3$d links checked, %4$s s', 'link-keeper' ),
					human_time_diff( (int) $last['time'] ),
					(int) $last['indexed'],
					(int) $last['checked'],
					number_format_i18n( (float) $last['duration'], 1 )
				)
			);
		} else {
			$this->row( __( 'Last background run', 'link-keeper' ), __( 'Not yet', 'link-keeper' ) );
		}
		if ( null !== $next ) {
			$this->row(
				__( 'Next background run', 'link-keeper' ),
				$next <= time()
					? __( 'Due now (runs on the next page visit)', 'link-keeper' )
					/* translators: 1: time difference, 2: local time. */
					: sprintf( __( 'Time left: %1$s (at %2$s)', 'link-keeper' ), human_time_diff( time(), $next ), wp_date( (string) get_option( 'time_format' ), $next ) )
			);
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Actions', 'link-keeper' ) . '</h2>';
		echo '<div class="lkeeper-actions">';
		$this->button( 'run', __( 'Run one batch now', 'link-keeper' ), __( 'Scans and checks a small batch right away, the same work a background run does.', 'link-keeper' ), $paused );
		$this->button( 'recheck_broken', __( 'Recheck problem links', 'link-keeper' ), __( 'Broken, timeout, check-manually and suspect links are checked again in the background.', 'link-keeper' ) );
		$this->button( 'recheck_all', __( 'Recheck all links', 'link-keeper' ), __( 'All links are checked again in the background. On a large site this takes a while.', 'link-keeper' ) );
		$this->button( 'rescan', __( 'Rescan all content', 'link-keeper' ), __( 'Reads all posts again to find links. Use it after changing what is scanned.', 'link-keeper' ) );
		if ( $this->plugin->options->get( 'email_digest' ) ) {
			/* translators: %s: email address. */
			$this->button( 'digest', __( 'Send the summary email now', 'link-keeper' ), sprintf( __( 'To %s.', 'link-keeper' ), $this->plugin->digest->recipient() ) );
		}
		if ( $paused ) {
			$this->button( 'resume', __( 'Resume scanning', 'link-keeper' ), '' );
		} else {
			$this->button( 'pause', __( 'Pause scanning', 'link-keeper' ), __( 'Stops background work until you resume it. Data is kept.', 'link-keeper' ) );
		}
		echo '</div></div>';
	}

	/**
	 * One table row.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param bool   $html  Value is already escaped HTML.
	 */
	private function row( string $label, string $value, bool $html = false ): void {
		printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html( $label ), $html ? wp_kses_post( $value ) : esc_html( $value ) );
	}

	/**
	 * One action button in its own form.
	 *
	 * @param string $op          Operation.
	 * @param string $label       Button text.
	 * @param string $description Help text.
	 * @param bool   $disabled    Disable the button.
	 */
	private function button( string $op, string $label, string $description, bool $disabled = false ): void {
		printf( '<form method="post" action="%s" class="lkeeper-action">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( self::NONCE );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
		printf( '<input type="hidden" name="op" value="%s" />', esc_attr( $op ) );
		submit_button( $label, 'secondary', 'submit', false, $disabled ? array( 'disabled' => 'disabled' ) : array() );
		if ( '' !== $description ) {
			echo ' <span class="description">' . esc_html( $description ) . '</span>';
		}
		echo '</form>';
	}
}
