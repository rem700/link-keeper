<?php
/**
 * WP-CLI commands.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Cli;

use LinkKeeper\Audit\Auditor;
use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Plugin;
use LinkKeeper\Repository\ReportQuery;
use LinkKeeper\Report\DataExport;

defined( 'ABSPATH' ) || exit;

/**
 * Checks links and audits content from the command line.
 *
 * ## EXAMPLES
 *
 *     wp link-keeper status
 *     wp link-keeper run --batches=20
 *     wp link-keeper links --status=broken --format=csv > broken.csv
 *     wp link-keeper audit --check=orphan
 */
final class Command {

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->plugin = Plugin::instance();
	}

	/**
	 * Shows link counts, audit counts and the queue.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( $args, $assoc_args ): void {
		$status = ( new DataExport() )->status( $this->plugin->options );
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $status, JSON_PRETTY_PRINT ) );
			return;
		}
		$rows = array();
		foreach ( $status['links'] as $tab => $count ) {
			$rows[] = array(
				'group' => 'links',
				'name'  => $tab,
				'value' => $count,
			);
		}
		foreach ( $status['audit'] as $check => $count ) {
			$rows[] = array(
				'group' => 'audit',
				'name'  => $check,
				'value' => $count,
			);
		}
		foreach ( array( 'posts_queued', 'links_due', 'links_paused_host', 'paused', 'last_run', 'next_run', 'cron_disabled' ) as $key ) {
			$value  = $status[ $key ];
			$rows[] = array(
				'group' => 'queue',
				'name'  => $key,
				'value' => is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : $value,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'group', 'name', 'value' ) );
	}

	/**
	 * Runs background batches now (indexing, checking, audit).
	 *
	 * ## OPTIONS
	 *
	 * [--batches=<n>]
	 * : Maximum number of batches. Stops earlier when nothing is left.
	 * ---
	 * default: 10
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function run( $args, $assoc_args ): void {
		if ( $this->plugin->options->get( 'paused' ) ) {
			\WP_CLI::error( 'Scanning is paused. Run "wp link-keeper resume" first.' );
		}
		$max     = max( 1, (int) ( $assoc_args['batches'] ?? 10 ) );
		$indexed = 0;
		$checked = 0;
		for ( $i = 0; $i < $max; $i++ ) {
			$result = $this->plugin->scheduler->tick();
			if ( null === $result ) {
				\WP_CLI::warning( 'Another run holds the lock; try again in a minute.' );
				break;
			}
			$indexed += $result['indexed'];
			$checked += $result['checked'];
			if ( 0 === $result['indexed'] && 0 === $result['checked'] ) {
				break;
			}
		}
		\WP_CLI::success( sprintf( '%d posts indexed, %d links checked.', $indexed, $checked ) );
	}

	/**
	 * Queues all content for a full rescan.
	 */
	public function rescan(): void {
		$count = $this->plugin->indexer->enqueue_all();
		\WP_CLI::success( sprintf( '%d posts queued.', $count ) );
	}

	/**
	 * Makes links due for checking now.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Link IDs to check right away (within 30 seconds).
	 *
	 * [--status=<status>]
	 * : Queue all links with this status (broken, timeout, manual, suspect, redirect, ok, pending).
	 *
	 * [--all]
	 * : Queue every link except ignored ones.
	 *
	 * @param string[]              $args       Link IDs.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function recheck( $args, $assoc_args ): void {
		$links = $this->plugin->links();
		if ( array() !== $args ) {
			$ids     = array_filter( array_map( 'absint', $args ) );
			$checked = $this->plugin->checker->check_ids( $ids, microtime( true ) + 30 );
			\WP_CLI::success( sprintf( '%d of %d links checked.', $checked, count( $ids ) ) );
			return;
		}
		if ( isset( $assoc_args['all'] ) ) {
			\WP_CLI::success( sprintf( '%d links queued.', $links->schedule_all_now() ) );
			return;
		}
		$status = (string) ( $assoc_args['status'] ?? '' );
		$valid  = array( LinkStatus::BROKEN, LinkStatus::TIMEOUT, LinkStatus::MANUAL, LinkStatus::SUSPECT, LinkStatus::REDIRECT, LinkStatus::OK, LinkStatus::PENDING );
		if ( ! in_array( $status, $valid, true ) ) {
			\WP_CLI::error( 'Give link IDs, --status=<status> or --all.' );
		}
		\WP_CLI::success( sprintf( '%d links queued.', $links->schedule_status_now( $status ) ) );
	}

	/**
	 * Lists links.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<tab>]
	 * : problems, broken, manual, timeout, redirect, suspect, pending, ok, ignored, excluded or all.
	 * ---
	 * default: problems
	 * ---
	 *
	 * [--search=<text>]
	 * : Part of the URL.
	 *
	 * [--post_type=<type>]
	 * : Only links used in this post type.
	 *
	 * [--limit=<n>]
	 * : Maximum rows (0 = all).
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated columns.
	 * ---
	 * default: id,url,status,reason,posts
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function links( $args, $assoc_args ): void {
		$tab = (string) ( $assoc_args['status'] ?? 'problems' );
		if ( ! array_key_exists( $tab, ReportQuery::tabs() ) ) {
			\WP_CLI::error( 'Unknown status: ' . $tab );
		}
		$rows = ( new DataExport() )->links(
			array(
				'tab'       => $tab,
				'search'    => (string) ( $assoc_args['search'] ?? '' ),
				'post_type' => (string) ( $assoc_args['post_type'] ?? '' ),
			),
			(int) ( $assoc_args['limit'] ?? 0 )
		);
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, self::fields( $assoc_args, 'id,url,status,reason,posts' ) );
	}

	/**
	 * Lists content audit issues.
	 *
	 * ## OPTIONS
	 *
	 * [--check=<check>]
	 * : alt_missing, alt_empty, no_thumbnail, no_meta_description, orphan, dismissed or all.
	 * ---
	 * default: all
	 * ---
	 *
	 * [--post_type=<type>]
	 * : Only this post type.
	 *
	 * [--limit=<n>]
	 * : Maximum rows (0 = all).
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated columns.
	 * ---
	 * default: check,post_id,title,detail
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function audit( $args, $assoc_args ): void {
		$check = (string) ( $assoc_args['check'] ?? 'all' );
		if ( 'all' !== $check && 'dismissed' !== $check && ! in_array( $check, Auditor::all_checks(), true ) ) {
			\WP_CLI::error( 'Unknown check: ' . $check );
		}
		$rows = ( new DataExport() )->audit( $check, (string) ( $assoc_args['post_type'] ?? '' ), (int) ( $assoc_args['limit'] ?? 0 ) );
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, self::fields( $assoc_args, 'check,post_id,title,detail' ) );
	}

	/**
	 * Pauses background scanning.
	 */
	public function pause(): void {
		$this->plugin->options->update( array( 'paused' => true ) );
		\WP_CLI::success( 'Scanning paused.' );
	}

	/**
	 * Resumes background scanning.
	 */
	public function resume(): void {
		$this->plugin->options->update( array( 'paused' => false ) );
		\WP_CLI::success( 'Scanning resumed.' );
	}

	/**
	 * Sends the summary email now, or prints it.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Print the email instead of sending it.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function digest( $args, $assoc_args ): void {
		$digest = $this->plugin->digest;
		if ( isset( $assoc_args['dry-run'] ) ) {
			$message = $digest->build( (int) get_option( \LinkKeeper\Notifications\WeeklyDigest::LAST_OPTION, 0 ) );
			\WP_CLI::line( 'To: ' . $digest->recipient() );
			\WP_CLI::line( 'Subject: ' . $message['subject'] );
			\WP_CLI::line( '' );
			\WP_CLI::line( $message['body'] );
			return;
		}
		if ( ! $digest->send() ) {
			\WP_CLI::error( 'wp_mail() could not send the email.' );
		}
		\WP_CLI::success( 'Sent to ' . $digest->recipient() . '.' );
	}

	/**
	 * Requested columns.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @param string                $fallback   Default list.
	 * @return string[]
	 */
	private static function fields( array $assoc_args, string $fallback ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['fields'] ?? $fallback ) ) ) ) );
	}
}
