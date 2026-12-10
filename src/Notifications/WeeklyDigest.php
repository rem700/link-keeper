<?php
/**
 * Weekly email summary.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Notifications;

use LinkKeeper\Admin\Admin;
use LinkKeeper\Admin\Labels;
use LinkKeeper\Audit\Auditor;
use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Database\Schema;
use LinkKeeper\Repository\AuditRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Settings\Options;
use LinkKeeper\Support\Time;

defined( 'ABSPATH' ) || exit;

/**
 * A plain-text email once a week, sent with wp_mail() by the site itself.
 * A daily cron event checks the weekday, so a missed day does not send twice.
 */
final class WeeklyDigest {

	public const HOOK        = 'lkeeper_digest';
	public const LAST_OPTION = 'lkeeper_digest_last';

	private const LIST_LIMIT = 10;

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $links;

	/**
	 * Content audit issues.
	 *
	 * @var AuditRepository
	 */
	private AuditRepository $issues;

	/**
	 * Constructor.
	 *
	 * @param Options              $options Settings.
	 * @param LinkRepository|null  $links Links.
	 * @param AuditRepository|null $issues Content audit issues.
	 */
	public function __construct( Options $options, ?LinkRepository $links = null, ?AuditRepository $issues = null ) {
		$this->options = $options;
		$this->links   = $links ?? new LinkRepository();
		$this->issues  = $issues ?? new AuditRepository();
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'admin_init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Daily event (self-healing like the tick).
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Removes the event.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Recipient: the address from the settings, else the site admin email.
	 */
	public function recipient(): string {
		$to = (string) $this->options->get( 'email_to' );
		return is_email( $to ) ? $to : (string) get_option( 'admin_email' );
	}

	/**
	 * Cron callback (actions must not return a value).
	 */
	public function run(): void {
		$this->maybe_send();
	}

	/**
	 * Sends the summary when it is enabled, it is the chosen weekday and
	 * nothing was sent in the last six days.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return bool Whether an email was sent.
	 */
	public function maybe_send( $now = null ): bool {
		$now = is_int( $now ) ? $now : time();
		if ( ! $this->options->get( 'email_digest' ) ) {
			return false;
		}
		if ( (int) wp_date( 'w', $now ) !== (int) $this->options->get( 'email_day' ) ) {
			return false;
		}
		$last = (int) get_option( self::LAST_OPTION, 0 );
		if ( $last > 0 && $now - $last < 6 * DAY_IN_SECONDS ) {
			return false;
		}
		return $this->send( $now );
	}

	/**
	 * Builds and sends the summary now.
	 *
	 * @param int|null $now Unix time.
	 * @return bool Whether wp_mail() accepted it.
	 */
	public function send( $now = null ): bool {
		$now     = is_int( $now ) ? $now : time();
		$message = $this->build( (int) get_option( self::LAST_OPTION, 0 ) );
		$sent    = wp_mail( $this->recipient(), $message['subject'], $message['body'] );
		if ( $sent ) {
			update_option( self::LAST_OPTION, $now, false );
		}
		return $sent;
	}

	/**
	 * Subject and body.
	 *
	 * @param int $since Time of the previous summary (0 = never).
	 * @return array{subject:string, body:string}
	 */
	public function build( int $since ): array {
		$counts  = $this->links->count_by_status();
		$broken  = (int) ( $counts[ LinkStatus::BROKEN ] ?? 0 );
		$manual  = (int) ( $counts[ LinkStatus::MANUAL ] ?? 0 ) + (int) ( $counts[ LinkStatus::TIMEOUT ] ?? 0 );
		$total   = array_sum( $counts );
		$site    = self::plain( (string) get_bloginfo( 'name' ) );
		$lines   = array();
		$lines[] = sprintf(
			/* translators: %s: site name. */
			__( 'Link Keeper summary for %s', 'link-keeper' ),
			$site
		);
		$lines[] = '';
		/* translators: %s: number of links. */
		$lines[] = sprintf( __( 'Links found: %s', 'link-keeper' ), number_format_i18n( $total ) );
		foreach ( array( LinkStatus::BROKEN, LinkStatus::TIMEOUT, LinkStatus::MANUAL, LinkStatus::REDIRECT, LinkStatus::SUSPECT ) as $status ) {
			$lines[] = '  ' . Labels::status( $status ) . ': ' . number_format_i18n( (int) ( $counts[ $status ] ?? 0 ) );
		}

		$new = $this->new_broken( $since );
		if ( array() !== $new ) {
			$lines[] = '';
			$lines[] = $since > 0 ? __( 'Newly broken since the last summary:', 'link-keeper' ) : __( 'Broken links:', 'link-keeper' );
			foreach ( $new as $row ) {
				$lines[] = '  ' . $row['url'];
				if ( '' !== $row['title'] ) {
					/* translators: %s: post title. */
					$lines[] = '    ' . sprintf( __( 'in “%s”', 'link-keeper' ), $row['title'] );
				}
			}
		}

		$audit  = $this->issues->counts();
		$checks = array_values( array_diff( Auditor::all_checks(), array( Auditor::ALT_EMPTY ) ) );
		$rows   = array();
		foreach ( $checks as $check ) {
			if ( isset( $audit[ $check ] ) ) {
				$rows[] = '  ' . Labels::audit_check( $check ) . ': ' . number_format_i18n( $audit[ $check ] );
			}
		}
		if ( array() !== $rows ) {
			$lines[] = '';
			$lines[] = __( 'Content audit:', 'link-keeper' );
			$lines   = array_merge( $lines, $rows );
		}

		$lines[] = '';
		/* translators: %s: URL of the report. */
		$lines[] = sprintf( __( 'Open the report: %s', 'link-keeper' ), Admin::url( Admin::SLUG ) );
		$lines[] = '';
		$lines[] = __( 'This email was sent by the Link Keeper plugin on your site. You can turn it off in Link Keeper → Settings.', 'link-keeper' );

		if ( $broken > 0 ) {
			/* translators: 1: site name, 2: number of broken links. */
			$subject = sprintf( _n( '[%1$s] %2$s broken link', '[%1$s] %2$s broken links', $broken, 'link-keeper' ), $site, number_format_i18n( $broken ) );
		} elseif ( $manual > 0 ) {
			/* translators: 1: site name, 2: number of links. */
			$subject = sprintf( _n( '[%1$s] %2$s link needs a manual check', '[%1$s] %2$s links need a manual check', $manual, 'link-keeper' ), $site, number_format_i18n( $manual ) );
		} else {
			/* translators: %s: site name. */
			$subject = sprintf( __( '[%s] No broken links this week', 'link-keeper' ), $site );
		}

		return array(
			'subject' => $subject,
			'body'    => implode( "\n", $lines ) . "\n",
		);
	}

	/**
	 * Broken links that first failed after $since, with one post that uses them.
	 *
	 * @param int $since Unix time, 0 for all.
	 * @return array<int, array{url:string, title:string}>
	 */
	private function new_broken( int $since ): array {
		global $wpdb;
		$links     = Schema::table( Schema::LINKS );
		$instances = Schema::table( Schema::INSTANCES );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.url, ( SELECT i.source_id FROM {$instances} i WHERE i.link_id = l.id AND i.source_type = 'post' LIMIT 1 ) AS post_id
				FROM {$links} l WHERE l.status = %s AND ( l.first_failed_at IS NULL OR l.first_failed_at >= %s )
				ORDER BY l.first_failed_at DESC LIMIT %d",
				LinkStatus::BROKEN,
				Time::mysql( $since ),
				self::LIST_LIMIT
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'url'   => (string) $row['url'],
				'title' => empty( $row['post_id'] ) ? '' : self::plain( get_the_title( (int) $row['post_id'] ) ),
			);
		}
		return $out;
	}

	/**
	 * Text for a plain-text email: get_the_title() and the site name come with
	 * HTML entities from wptexturize (&#171; &#8212;), which mail shows as is.
	 *
	 * @param string $text Text with HTML entities.
	 */
	private static function plain( string $text ): string {
		return html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
