<?php
/**
 * Link report screen and link actions.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Fixing\LinkFixer;
use LinkKeeper\Fixing\Wayback;
use LinkKeeper\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The report (list of links) and the confirmation screen for content changes.
 *
 * Actions that only touch the plugin's own tables (recheck, ignore) run at once.
 * Actions that change posts (remove link, replace URL) always show a preview
 * first and are applied by a separate POST request.
 */
final class ReportPage {

	public const ACTION_LINK  = 'lkeeper_link';
	public const ACTION_APPLY = 'lkeeper_apply';
	public const NONCE_LINK   = 'lkeeper_link';
	public const NONCE_APPLY  = 'lkeeper_apply';

	public const ACTION_WAYBACK = 'lkeeper_wayback';
	public const NONCE_WAYBACK  = 'lkeeper_wayback';

	private const IMMEDIATE = array( 'recheck', 'ignore', 'unignore' );
	private const CONFIRMED = array( LinkFixer::OP_UNLINK, LinkFixer::OP_REPLACE, LinkFixer::OP_FINAL );

	/**
	 * Seconds a "Recheck now" request may spend on HTTP checks.
	 */
	private const RECHECK_SECONDS = 15;

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Table, built in load().
	 *
	 * @var ReportTable|null
	 */
	private ?ReportTable $table = null;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * URL of the confirmation screen.
	 *
	 * @param string $op  Operation.
	 * @param int[]  $ids Link IDs.
	 */
	public static function confirm_url( string $op, array $ids ): string {
		return Admin::url(
			Admin::SLUG,
			array(
				'view' => 'confirm',
				'op'   => $op,
				'ids'  => implode( ',', array_map( 'intval', $ids ) ),
			)
		);
	}

	/**
	 * Parses a list of IDs ("1,2,3" or an array).
	 *
	 * @param mixed $raw Raw value.
	 * @return int[]
	 */
	public static function parse_ids( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		$ids = array_filter( array_map( 'absint', (array) $raw ) );
		return array_slice( array_values( array_unique( $ids ) ), 0, LinkFixer::MAX_LINKS );
	}

	/**
	 * Runs before output: screen options and bulk actions from the list form.
	 */
	public function load(): void {
		add_screen_option(
			'per_page',
			array(
				'default' => 20,
				'option'  => 'lkeeper_per_page',
			)
		);

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is checked below before anything changes.
		if ( isset( $_GET['view'] ) && 'confirm' === $_GET['view'] ) {
			return;
		}

		$this->table = new ReportTable( $this->plugin->links, $this->plugin->instances );
		$op          = (string) $this->table->current_action();
		$ids         = isset( $_GET['link_ids'] ) ? self::parse_ids( wp_unslash( $_GET['link_ids'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint in parse_ids.
		// phpcs:enable

		if ( '' === $op || ! in_array( $op, array_merge( self::IMMEDIATE, self::CONFIRMED ), true ) ) {
			$this->strip_referer_args();
			return;
		}

		Admin::verify( 'bulk-links' );

		if ( array() === $ids ) {
			$this->redirect( array( 'lkeeper_msg' => 'nothing' ) );
		}
		if ( in_array( $op, self::CONFIRMED, true ) ) {
			wp_safe_redirect( self::confirm_url( $op, $ids ) );
			exit;
		}
		$this->redirect( $this->run_immediate( $op, $ids ) );
	}

	/**
	 * Row action handler (admin-post.php).
	 */
	public function handle_link_action(): void {
		Admin::verify( self::NONCE_LINK );
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Recommended -- nonce checked in Admin::verify(); absint / whitelist below.
		$op  = isset( $_REQUEST['op'] ) ? sanitize_key( wp_unslash( $_REQUEST['op'] ) ) : '';
		$ids = isset( $_REQUEST['link_ids'] ) ? self::parse_ids( wp_unslash( $_REQUEST['link_ids'] ) ) : array();
		// phpcs:enable
		if ( ! in_array( $op, self::IMMEDIATE, true ) || array() === $ids ) {
			$this->redirect( array( 'lkeeper_msg' => 'nothing' ) );
		}
		$this->redirect( $this->run_immediate( $op, $ids ) );
	}

	/**
	 * "Find in Web Archive" (admin-post.php): one lookup for one link, then the
	 * usual Replace URL preview with the snapshot filled in. Nothing is saved here.
	 */
	public function handle_wayback(): void {
		Admin::verify( self::NONCE_WAYBACK );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified above; absint in parse_ids.
		$ids = isset( $_GET['link_ids'] ) ? self::parse_ids( wp_unslash( $_GET['link_ids'] ) ) : array();
		$row = array() === $ids ? null : $this->plugin->links()->find( $ids[0] );
		if ( null === $row ) {
			$this->redirect( array( 'lkeeper_msg' => 'nothing' ) );
		}

		$found = ( new Wayback() )->lookup( (string) $row['url'] );
		if ( is_wp_error( $found ) ) {
			$this->redirect( array( 'lkeeper_msg' => 'wayback_error' ) );
		}
		if ( null === $found ) {
			$this->redirect( array( 'lkeeper_msg' => 'wayback_none' ) );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'new_url'     => rawurlencode( $found['url'] ),
					'lkeeper_msg' => 'wayback',
				),
				self::confirm_url( LinkFixer::OP_REPLACE, array( (int) $row['id'] ) )
			)
		);
		exit;
	}

	/**
	 * Applies a confirmed change (admin-post.php, POST).
	 */
	public function handle_apply(): void {
		Admin::verify( self::NONCE_APPLY );
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- nonce checked in Admin::verify(); validated below.
		$op      = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$ids     = isset( $_POST['ids'] ) ? self::parse_ids( wp_unslash( $_POST['ids'] ) ) : array();
		$new_url = isset( $_POST['new_url'] ) ? trim( (string) wp_unslash( $_POST['new_url'] ) ) : '';
		// phpcs:enable

		if ( ! in_array( $op, self::CONFIRMED, true ) || array() === $ids ) {
			$this->redirect( array( 'lkeeper_msg' => 'nothing' ), false );
		}

		$saved  = 0;
		$failed = 0;
		foreach ( $this->plugin->fixer()->apply( $ids, $op, $new_url ) as $entry ) {
			if ( ! empty( $entry['saved'] ) ) {
				++$saved;
			} elseif ( isset( $entry['source_type'] ) && ( null !== $entry['error'] || array() !== $entry['skipped'] ) ) {
				++$failed;
			}
		}

		$this->redirect(
			0 === $saved && 0 === $failed
				? array( 'lkeeper_msg' => 'nothing' )
				: array(
					'lkeeper_msg' => 'fixed',
					'lkeeper_n'   => $saved,
					'lkeeper_m'   => $failed,
				),
			false
		);
	}

	/**
	 * Recheck, ignore or unignore.
	 *
	 * @param string $op  Operation.
	 * @param int[]  $ids Link IDs.
	 * @return array<string, mixed> Notice args.
	 */
	private function run_immediate( string $op, array $ids ): array {
		$links = $this->plugin->links();
		switch ( $op ) {
			case 'ignore':
				return array(
					'lkeeper_msg' => 'ignore',
					'lkeeper_n'   => $links->ignore( $ids ),
				);
			case 'unignore':
				return array(
					'lkeeper_msg' => 'unignore',
					'lkeeper_n'   => $links->unignore( $ids ),
				);
		}

		$checked = $this->plugin->checker->check_ids( $ids, microtime( true ) + self::RECHECK_SECONDS );
		return array(
			'lkeeper_msg' => 'recheck',
			'lkeeper_n'   => $checked,
			'lkeeper_m'   => max( 0, count( $ids ) - $checked ),
		);
	}

	/**
	 * Redirects back to the report with a notice and stops.
	 *
	 * @param array<string, mixed> $args         Notice args.
	 * @param bool                 $use_referrer Return to the filtered list the user came from.
	 */
	private function redirect( array $args, bool $use_referrer = true ): void {
		$base = Admin::url( Admin::SLUG );
		if ( $use_referrer ) {
			$referer = wp_get_referer();
			if ( is_string( $referer ) && false !== strpos( $referer, 'page=' . Admin::SLUG ) && false === strpos( $referer, 'view=confirm' ) ) {
				$base = $referer;
			}
		}
		$base = remove_query_arg( array( 'lkeeper_msg', 'lkeeper_n', 'lkeeper_m', 'action', 'action2', 'link_ids', '_wpnonce', '_wp_http_referer' ), $base );
		wp_safe_redirect( add_query_arg( $args, $base ) );
		exit;
	}

	/**
	 * Removes the nonce and referrer that the filter form adds to the URL.
	 */
	private function strip_referer_args(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only cleans the URL.
		if ( empty( $_GET['_wp_http_referer'] ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$uri = remove_query_arg( array( '_wp_http_referer', '_wpnonce', 'action', 'action2', 'filter_action' ), esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
		wp_safe_redirect( $uri );
		exit;
	}

	/**
	 * Page output.
	 */
	public function render(): void {
		if ( ! current_user_can( Admin::capability() ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view switch only.
		if ( isset( $_GET['view'] ) && 'confirm' === $_GET['view'] ) {
			$this->render_confirm();
			return;
		}
		$this->render_list();
	}

	/**
	 * The link list.
	 */
	private function render_list(): void {
		$table = $this->table ?? new ReportTable( $this->plugin->links, $this->plugin->instances );
		$table->prepare_items();
		$filters = ReportTable::current_filters();

		echo '<div class="wrap lkeeper">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Link report', 'link-keeper' ) . '</h1>';
		if ( '' !== $filters['search'] ) {
			/* translators: %s: search query. */
			echo '<span class="subtitle">' . esc_html( sprintf( __( 'Search results for: %s', 'link-keeper' ), $filters['search'] ) ) . '</span>';
		}
		echo '<hr class="wp-header-end" />';

		Admin::print_notice();
		$this->print_state_line();

		if ( $filters['source_id'] > 0 ) {
			printf(
				'<p class="lkeeper-source-filter">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html( $this->source_label( (string) $filters['source_type'], (int) $filters['source_id'] ) ),
				esc_url( Admin::url( Admin::SLUG, array( 'tab' => $filters['tab'] ) ) ),
				esc_html__( 'Show all posts', 'link-keeper' )
			);
		}

		$table->views();
		printf(
			'<p class="lkeeper-export"><a class="button" href="%1$s">%2$s</a></p>',
			esc_url(
				CsvExport::url(
					'links',
					array(
						'tab'       => $filters['tab'],
						'element'   => $filters['element'],
						'scope'     => $filters['scope'],
						'post_type' => $filters['post_type'],
						'source'    => $filters['source_id'] > 0 ? $filters['source_type'] . ':' . $filters['source_id'] : '',
						's'         => $filters['search'],
					)
				)
			),
			esc_html__( 'Download CSV', 'link-keeper' )
		);
		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( Admin::SLUG ) );
		printf( '<input type="hidden" name="tab" value="%s" />', esc_attr( $filters['tab'] ) );
		$table->search_box( __( 'Search URLs', 'link-keeper' ), 'lkeeper-search' );
		$table->display();
		echo '</form></div>';
	}

	/**
	 * One line about the background state: paused, or still scanning.
	 */
	private function print_state_line(): void {
		$status_url = Admin::url( Admin::SLUG_STATUS );
		if ( $this->plugin->options->get( 'paused' ) ) {
			printf(
				'<div class="notice notice-warning inline"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'Scanning is paused.', 'link-keeper' ),
				esc_url( $status_url ),
				esc_html__( 'Open status', 'link-keeper' )
			);
			return;
		}
		$counts  = $this->plugin->links()->count_by_status();
		$pending = (int) ( $counts['pending'] ?? 0 );
		if ( $pending > 0 ) {
			printf(
				'<p class="lkeeper-state">%1$s <a href="%2$s">%3$s</a></p>',
				/* translators: %s: number of links. */
				esc_html( sprintf( _n( '%s link is waiting for its first check.', '%s links are waiting for their first check.', $pending, 'link-keeper' ), number_format_i18n( $pending ) ) ),
				esc_url( $status_url ),
				esc_html__( 'Status', 'link-keeper' )
			);
		}
	}

	/**
	 * Human label for a post or comment.
	 *
	 * @param string $type Source type.
	 * @param int    $id   ID.
	 */
	private function source_label( string $type, int $id ): string {
		if ( 'post' === $type ) {
			$title = get_the_title( $id );
			/* translators: %s: post title. */
			return sprintf( __( 'Links in “%s”.', 'link-keeper' ), '' !== $title ? $title : '#' . $id );
		}
		/* translators: %d: comment ID. */
		return sprintf( __( 'Links in comment #%d.', 'link-keeper' ), $id );
	}

	/**
	 * Preview of a content change, with the Apply button.
	 */
	private function render_confirm(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only preview; values are validated.
		$op      = isset( $_GET['op'] ) ? sanitize_key( wp_unslash( $_GET['op'] ) ) : '';
		$ids     = isset( $_GET['ids'] ) ? self::parse_ids( wp_unslash( $_GET['ids'] ) ) : array();
		$new_url = isset( $_GET['new_url'] ) ? trim( (string) wp_unslash( $_GET['new_url'] ) ) : '';
		// phpcs:enable

		$back = Admin::url( Admin::SLUG );
		echo '<div class="wrap lkeeper">';
		Admin::print_notice();

		if ( ! in_array( $op, self::CONFIRMED, true ) || array() === $ids ) {
			echo '<h1>' . esc_html__( 'Link report', 'link-keeper' ) . '</h1>';
			echo '<p>' . esc_html__( 'Nothing selected.', 'link-keeper' ) . ' <a href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the report', 'link-keeper' ) . '</a></p></div>';
			return;
		}

		$titles = array(
			LinkFixer::OP_UNLINK  => __( 'Remove links, keep the text', 'link-keeper' ),
			LinkFixer::OP_REPLACE => __( 'Replace URL', 'link-keeper' ),
			LinkFixer::OP_FINAL   => __( 'Use the final URL of the redirect', 'link-keeper' ),
		);
		echo '<h1>' . esc_html( $titles[ $op ] ) . '</h1>';

		$links = array();
		foreach ( $ids as $id ) {
			$row = $this->plugin->links()->find( $id );
			if ( null !== $row ) {
				$links[] = $row;
			}
		}
		echo '<ul class="lkeeper-selected">';
		foreach ( $links as $row ) {
			echo '<li><code>' . esc_html( (string) $row['url'] ) . '</code>';
			if ( LinkFixer::OP_FINAL === $op && ! empty( $row['final_url'] ) ) {
				echo ' &rarr; <code>' . esc_html( (string) $row['final_url'] ) . '</code>';
			}
			echo '</li>';
		}
		echo '</ul>';

		$url_ok = LinkFixer::OP_REPLACE !== $op || null !== LinkFixer::sanitize_new_url( $new_url );
		if ( LinkFixer::OP_REPLACE === $op ) {
			$this->replace_form( $ids, $new_url, '' !== $new_url && ! $url_ok );
			if ( ! $url_ok ) {
				echo '<p><a href="' . esc_url( $back ) . '">' . esc_html__( 'Cancel', 'link-keeper' ) . '</a></p></div>';
				return;
			}
		}

		$plan    = $this->plugin->fixer()->plan( $ids, $op, $new_url );
		$changes = 0;
		foreach ( $plan as $entry ) {
			$changes += (int) ( $entry['changed'] ?? 0 );
		}

		$this->preview_table( $plan );

		if ( 0 === $changes ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Nothing can be changed automatically. Use the edit links above to fix these places by hand.', 'link-keeper' ) . '</p></div>';
			echo '<p><a class="button" href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the report', 'link-keeper' ) . '</a></p></div>';
			return;
		}

		echo '<p class="description">' . esc_html__( 'Each post is saved with a revision, so the change can be undone from the editor. Comments have no revisions.', 'link-keeper' ) . '</p>';
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( self::NONCE_APPLY );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION_APPLY ) );
		printf( '<input type="hidden" name="op" value="%s" />', esc_attr( $op ) );
		printf( '<input type="hidden" name="ids" value="%s" />', esc_attr( implode( ',', $ids ) ) );
		printf( '<input type="hidden" name="new_url" value="%s" />', esc_attr( $new_url ) );
		echo '<p>';
		submit_button( __( 'Apply changes', 'link-keeper' ), 'primary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( $back ) . '">' . esc_html__( 'Cancel', 'link-keeper' ) . '</a></p>';
		echo '</form></div>';
	}

	/**
	 * Field for the new URL.
	 *
	 * @param int[]  $ids     Link IDs.
	 * @param string $new_url Current value.
	 * @param bool   $invalid Show an error.
	 */
	private function replace_form( array $ids, string $new_url, bool $invalid ): void {
		echo '<form method="get" class="lkeeper-replace">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( Admin::SLUG ) );
		echo '<input type="hidden" name="view" value="confirm" />';
		printf( '<input type="hidden" name="op" value="%s" />', esc_attr( LinkFixer::OP_REPLACE ) );
		printf( '<input type="hidden" name="ids" value="%s" />', esc_attr( implode( ',', $ids ) ) );
		echo '<p><label for="lkeeper-new-url">' . esc_html__( 'New URL', 'link-keeper' ) . '</label><br />';
		printf( '<input type="url" class="regular-text code" id="lkeeper-new-url" name="new_url" value="%s" placeholder="https://" required /> ', esc_attr( $new_url ) );
		submit_button( __( 'Preview', 'link-keeper' ), 'secondary', '', false );
		echo '</p>';
		if ( $invalid ) {
			echo '<p class="lkeeper-error">' . esc_html__( 'Enter a full URL starting with http:// or https://, or a path starting with /.', 'link-keeper' ) . '</p>';
		}
		echo '</form>';
	}

	/**
	 * What will change in each post.
	 *
	 * @param array<int, array<string, mixed>> $plan Plan from LinkFixer.
	 */
	private function preview_table( array $plan ): void {
		if ( array() === $plan ) {
			echo '<p>' . esc_html__( 'These links are not used in any post or comment anymore.', 'link-keeper' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped lkeeper-preview"><thead><tr>';
		echo '<th>' . esc_html__( 'Post', 'link-keeper' ) . '</th>';
		echo '<th>' . esc_html__( 'Before', 'link-keeper' ) . '</th>';
		echo '<th>' . esc_html__( 'After', 'link-keeper' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $plan as $entry ) {
			echo '<tr>';
			if ( ! isset( $entry['source_type'] ) ) {
				// A link that cannot be processed at all.
				printf(
					'<td colspan="3"><code>%1$s</code> — %2$s</td></tr>',
					esc_html( (string) ( $entry['link']['url'] ?? '' ) ),
					esc_html( Labels::skip( (string) $entry['error'] ) )
				);
				continue;
			}

			echo '<td>';
			if ( '' !== $entry['edit_url'] ) {
				printf( '<a href="%1$s">%2$s</a>', esc_url( (string) $entry['edit_url'] ), esc_html( (string) $entry['title'] ) );
			} else {
				echo esc_html( '' !== $entry['title'] ? (string) $entry['title'] : '#' . (int) $entry['source_id'] );
			}
			if ( (int) $entry['changed'] > 0 ) {
				/* translators: %d: number of changes. */
				echo '<div class="lkeeper-reason">' . esc_html( sprintf( _n( '%d change', '%d changes', (int) $entry['changed'], 'link-keeper' ), (int) $entry['changed'] ) ) . '</div>';
			}
			$notes = (array) $entry['skipped'];
			if ( null !== $entry['error'] ) {
				$notes[] = (string) $entry['error'];
			}
			foreach ( $notes as $code ) {
				echo '<div class="lkeeper-skip">' . esc_html( Labels::skip( (string) $code ) ) . '</div>';
			}
			echo '</td>';

			if ( '' === $entry['before'] ) {
				echo '<td colspan="2">&mdash;</td>';
			} else {
				echo '<td><pre class="lkeeper-diff">' . esc_html( (string) $entry['before'] ) . '</pre></td>';
				echo '<td><pre class="lkeeper-diff">' . esc_html( (string) $entry['after'] ) . '</pre></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}
