<?php
/**
 * Link list table.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Fixing\LinkFixer;
use LinkKeeper\Repository\InstanceRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\ReportQuery;
use LinkKeeper\Support\Languages;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * One row per URL, with the places where it is used.
 */
final class ReportTable extends \WP_List_Table {

	private const SOURCES_SHOWN = 3;

	/**
	 * Occurrences of the links on this page, by link ID.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private array $occurrences = array();

	/**
	 * Current filters.
	 *
	 * @var array<string, mixed>
	 */
	private array $filters;

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $links;

	/**
	 * Link occurrences.
	 *
	 * @var InstanceRepository
	 */
	private InstanceRepository $instances;

	/**
	 * Report query.
	 *
	 * @var ReportQuery
	 */
	private ReportQuery $query;

	/**
	 * Constructor.
	 *
	 * @param LinkRepository|null     $links Links.
	 * @param InstanceRepository|null $instances Link occurrences.
	 * @param ReportQuery|null        $query Report query.
	 */
	public function __construct( ?LinkRepository $links = null, ?InstanceRepository $instances = null, ?ReportQuery $query = null ) {
		parent::__construct(
			array(
				'singular' => 'link',
				'plural'   => 'links',
				'ajax'     => false,
			)
		);
		$this->filters   = self::current_filters();
		$this->links     = $links ?? new LinkRepository();
		$this->instances = $instances ?? new InstanceRepository();
		$this->query     = $query ?? new ReportQuery();
	}

	/**
	 * Filters from the request, whitelisted.
	 *
	 * @return array<string, mixed>
	 */
	public static function current_filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$get    = static function ( string $key ): string {
			return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		};
		$source = $get( 'source' ); // "post:123".
		// phpcs:enable
		$source_type = '';
		$source_id   = 0;
		if ( preg_match( '/^(post|comment):(\d+)$/', $source, $m ) ) {
			$source_type = $m[1];
			$source_id   = (int) $m[2];
		}
		$tab = $get( 'tab' );
		return array(
			'tab'         => array_key_exists( $tab, ReportQuery::tabs() ) ? $tab : 'problems',
			'element'     => in_array( $get( 'element' ), ReportQuery::ELEMENTS, true ) ? $get( 'element' ) : '',
			'scope'       => in_array( $get( 'scope' ), array( 'internal', 'external' ), true ) ? $get( 'scope' ) : '',
			'post_type'   => sanitize_key( $get( 'post_type' ) ),
			'language'    => array_key_exists( $get( 'lang_filter' ), Languages::options() ) ? $get( 'lang_filter' ) : '',
			'source_type' => $source_type,
			'source_id'   => $source_id,
			'search'      => $get( 's' ),
			'orderby'     => sanitize_key( $get( 'orderby' ) ),
			'order'       => 'asc' === strtolower( $get( 'order' ) ) ? 'asc' : 'desc',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_columns() {
		return array(
			'cb'      => '<input type="checkbox" />',
			'url'     => __( 'URL', 'link-keeper' ),
			'status'  => __( 'Status', 'link-keeper' ),
			'sources' => __( 'Found in', 'link-keeper' ),
			'checked' => __( 'Last check', 'link-keeper' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_sortable_columns() {
		return array(
			'url'     => array( 'url', false ),
			'status'  => array( 'status', false ),
			'checked' => array( 'last_checked_at', true ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_bulk_actions() {
		return array(
			'recheck'  => __( 'Recheck now', 'link-keeper' ),
			'ignore'   => __( 'Ignore', 'link-keeper' ),
			'unignore' => __( 'Stop ignoring', 'link-keeper' ),
			'unlink'   => __( 'Remove link (keep text)…', 'link-keeper' ),
			'final'    => __( 'Use final URL of redirect…', 'link-keeper' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function prepare_items(): void {
		$per_page = $this->get_items_per_page( 'lkeeper_per_page', 20 );
		$result   = $this->query->find(
			array_merge(
				$this->filters,
				array(
					'per_page' => $per_page,
					'paged'    => $this->get_pagenum(),
				)
			)
		);

		$this->items       = $result['items'];
		$this->occurrences = $this->instances->for_links( array_map( 'intval', array_column( $this->items, 'id' ) ) );

		$post_ids = array();
		foreach ( $this->occurrences as $rows ) {
			foreach ( $rows as $row ) {
				if ( 'post' === $row['source_type'] ) {
					$post_ids[] = (int) $row['source_id'];
				}
			}
		}
		if ( array() !== $post_ids ) {
			_prime_post_caches( array_unique( $post_ids ), false, false );
		}

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
	}

	/**
	 * Status tabs with counts.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$counts = ReportQuery::tab_counts( $this->links->count_by_status() );
		$views  = array();
		foreach ( array_keys( ReportQuery::tabs() ) as $tab ) {
			if ( 0 === $counts[ $tab ] && ! in_array( $tab, array( 'problems', 'all' ), true ) ) {
				continue;
			}
			$views[ $tab ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( Admin::url( Admin::SLUG, array( 'tab' => $tab ) ) ),
				$tab === $this->filters['tab'] ? ' class="current" aria-current="page"' : '',
				esc_html( Labels::tab( $tab ) ),
				esc_html( number_format_i18n( $counts[ $tab ] ) )
			);
		}
		return $views;
	}

	/**
	 * Filter dropdowns.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';

		echo '<label class="screen-reader-text" for="lkeeper-element">' . esc_html__( 'Type', 'link-keeper' ) . '</label>';
		echo '<select name="element" id="lkeeper-element"><option value="">' . esc_html__( 'All types', 'link-keeper' ) . '</option>';
		foreach ( ReportQuery::ELEMENTS as $element ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $element ), selected( $this->filters['element'], $element, false ), esc_html( Labels::element( $element ) ) );
		}
		echo '</select>';

		echo '<label class="screen-reader-text" for="lkeeper-scope">' . esc_html__( 'Internal or external', 'link-keeper' ) . '</label>';
		echo '<select name="scope" id="lkeeper-scope">';
		foreach (
			array(
				''         => __( 'Internal and external', 'link-keeper' ),
				'internal' => __( 'Internal', 'link-keeper' ),
				'external' => __( 'External', 'link-keeper' ),
			) as $value => $label
		) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $this->filters['scope'], $value, false ), esc_html( $label ) );
		}
		echo '</select>';

		echo '<label class="screen-reader-text" for="lkeeper-post-type">' . esc_html__( 'Post type', 'link-keeper' ) . '</label>';
		echo '<select name="post_type" id="lkeeper-post-type"><option value="">' . esc_html__( 'All post types', 'link-keeper' ) . '</option>';
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $type->name ), selected( $this->filters['post_type'], $type->name, false ), esc_html( $type->labels->singular_name ) );
		}
		echo '</select>';

		$languages = Languages::options();
		if ( array() !== $languages ) {
			echo '<label class="screen-reader-text" for="lkeeper-language">' . esc_html__( 'Language', 'link-keeper' ) . '</label>';
			echo '<select name="lang_filter" id="lkeeper-language"><option value="">' . esc_html__( 'All languages', 'link-keeper' ) . '</option>';
			foreach ( $languages as $code => $name ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $code ), selected( $this->filters['language'], $code, false ), esc_html( $name ) );
			}
			echo '</select>';
		}

		if ( $this->filters['source_id'] > 0 ) {
			printf( '<input type="hidden" name="source" value="%s" />', esc_attr( $this->filters['source_type'] . ':' . $this->filters['source_id'] ) );
		}

		submit_button( __( 'Filter', 'link-keeper' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * {@inheritDoc}
	 */
	public function no_items(): void {
		if ( 'problems' === $this->filters['tab'] ) {
			esc_html_e( 'No problems found. Links that fail once are rechecked before they show up here.', 'link-keeper' );
			return;
		}
		esc_html_e( 'No links found.', 'link-keeper' );
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="link_ids[]" value="%d" />', (int) $item['id'] );
	}

	/**
	 * URL column with row actions.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_url( $item ): string {
		$id  = (int) $item['id'];
		$url = (string) $item['url'];

		$out = sprintf( '<a class="lkeeper-url" href="%1$s" target="_blank" rel="noopener noreferrer nofollow">%2$s</a>', esc_url( $url ), esc_html( $url ) );
		if ( ! empty( $item['final_url'] ) && $item['final_url'] !== $url ) {
			$out .= sprintf(
				'<div class="lkeeper-final">&rarr; <a href="%1$s" target="_blank" rel="noopener noreferrer nofollow">%2$s</a></div>',
				esc_url( (string) $item['final_url'] ),
				esc_html( (string) $item['final_url'] )
			);
		}

		$elements = array_unique( array_column( $this->occurrences[ $id ] ?? array(), 'element' ) );
		$badges   = array();
		foreach ( $elements as $element ) {
			$badges[] = '<span class="lkeeper-badge">' . esc_html( Labels::element( (string) $element ) ) . '</span>';
		}
		if ( (int) $item['is_internal'] ) {
			$badges[] = '<span class="lkeeper-badge">' . esc_html__( 'Internal link', 'link-keeper' ) . '</span>';
		}
		$out .= '<div class="lkeeper-badges">' . implode( ' ', $badges ) . '</div>';

		$actions = array(
			'recheck' => $this->action_link( 'recheck', $id, __( 'Recheck', 'link-keeper' ) ),
		);
		if ( LinkStatus::IGNORED === $item['status'] ) {
			$actions['unignore'] = $this->action_link( 'unignore', $id, __( 'Stop ignoring', 'link-keeper' ) );
		} else {
			$actions['ignore'] = $this->action_link( 'ignore', $id, __( 'Ignore', 'link-keeper' ) );
		}
		if ( in_array( 'a', $elements, true ) ) {
			$actions['unlink'] = $this->confirm_link( LinkFixer::OP_UNLINK, $id, __( 'Remove link', 'link-keeper' ) );
		}
		$actions['replace'] = $this->confirm_link( LinkFixer::OP_REPLACE, $id, __( 'Replace URL', 'link-keeper' ) );
		if ( in_array( $item['status'], LinkStatus::failures(), true ) && ! (int) $item['is_internal'] ) {
			$actions['wayback'] = sprintf(
				'<a href="%1$s" title="%2$s">%3$s</a>',
				esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'action'   => ReportPage::ACTION_WAYBACK,
								'link_ids' => $id,
							),
							admin_url( 'admin-post.php' )
						),
						ReportPage::NONCE_WAYBACK
					)
				),
				esc_attr__( 'Sends this URL to archive.org to find a saved copy', 'link-keeper' ),
				esc_html__( 'Find in Web Archive', 'link-keeper' )
			);
		}
		if ( ! empty( $item['final_url'] ) && LinkStatus::REDIRECT === $item['status'] ) {
			$actions['final'] = $this->confirm_link( LinkFixer::OP_FINAL, $id, __( 'Use final URL', 'link-keeper' ) );
		}

		return $out . $this->row_actions( $actions );
	}

	/**
	 * Status column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_status( $item ): string {
		$status = (string) $item['status'];
		$reason = Labels::reason(
			null === $item['error_code'] ? null : (string) $item['error_code'],
			null === $item['http_code'] ? null : (int) $item['http_code']
		);
		$out    = sprintf( '<span class="lkeeper-status lkeeper-status-%1$s">%2$s</span>', esc_attr( $status ), esc_html( Labels::status( $status ) ) );
		if ( '' !== $reason ) {
			$out .= '<div class="lkeeper-reason">' . esc_html( $reason ) . '</div>';
		}
		if ( LinkStatus::SUSPECT === $status && ! empty( $item['next_check_at'] ) ) {
			$out .= '<div class="lkeeper-reason">' . esc_html(
				sprintf(
					/* translators: %s: time, e.g. "5 hours". */
					__( 'Time to next check: %s', 'link-keeper' ),
					human_time_diff( time(), (int) strtotime( $item['next_check_at'] . ' UTC' ) )
				)
			) . '</div>';
		}
		return $out;
	}

	/**
	 * Where the URL is used.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_sources( $item ): string {
		$rows    = $this->occurrences[ (int) $item['id'] ] ?? array();
		$sources = array();
		foreach ( $rows as $row ) {
			$key = $row['source_type'] . ':' . $row['source_id'];
			if ( ! isset( $sources[ $key ] ) ) {
				$sources[ $key ] = $row;
			}
		}

		$out   = array();
		$shown = 0;
		foreach ( $sources as $key => $row ) {
			if ( $shown >= self::SOURCES_SHOWN ) {
				break;
			}
			$out[] = $this->source_html( $row );
			++$shown;
		}
		$more = count( $sources ) - $shown;
		if ( $more > 0 ) {
			/* translators: %d: number of other posts. */
			$out[] = '<span class="lkeeper-more">' . esc_html( sprintf( _n( 'and %d more', 'and %d more', $more, 'link-keeper' ), $more ) ) . '</span>';
		}
		return implode( '', $out );
	}

	/**
	 * Last check column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_checked( $item ): string {
		if ( empty( $item['last_checked_at'] ) ) {
			return '&mdash;';
		}
		$time = (int) strtotime( $item['last_checked_at'] . ' UTC' );
		return sprintf(
			'<span title="%1$s">%2$s</span>',
			esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) ),
			/* translators: %s: time difference, e.g. "5 mins". */
			esc_html( sprintf( __( '%s ago', 'link-keeper' ), human_time_diff( $time ) ) )
		);
	}

	/**
	 * One "found in" entry.
	 *
	 * @param array<string, mixed> $row Occurrence.
	 */
	private function source_html( array $row ): string {
		$id     = (int) $row['source_id'];
		$filter = Admin::url(
			Admin::SLUG,
			array(
				'tab'    => 'all',
				'source' => $row['source_type'] . ':' . $id,
			)
		);
		if ( 'post' === $row['source_type'] ) {
			$title = get_the_title( $id );
			$title = '' !== $title ? $title : '#' . $id;
			$edit  = get_edit_post_link( $id );
		} else {
			$comment = get_comment( $id );
			/* translators: %s: post title. */
			$title = $comment ? sprintf( __( 'Comment on “%s”', 'link-keeper' ), get_the_title( (int) $comment->comment_post_ID ) ) : '#' . $id;
			$edit  = get_edit_comment_link( $id );
		}

		$html  = '<div class="lkeeper-source">';
		$html .= $edit ? sprintf( '<a href="%1$s">%2$s</a>', esc_url( $edit ), esc_html( $title ) ) : esc_html( $title );
		if ( '' !== (string) $row['anchor_text'] ) {
			$html .= ' <span class="lkeeper-anchor">«' . esc_html( wp_html_excerpt( (string) $row['anchor_text'], 60, '…' ) ) . '»</span>';
		}
		$html .= sprintf( ' <a class="lkeeper-filter" href="%1$s" title="%2$s">&#9776;</a>', esc_url( $filter ), esc_attr__( 'All links in this post', 'link-keeper' ) );
		return $html . '</div>';
	}

	/**
	 * Row action that runs immediately.
	 *
	 * @param string $op    Operation.
	 * @param int    $id    Link ID.
	 * @param string $label Label.
	 */
	private function action_link( string $op, int $id, string $label ): string {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => ReportPage::ACTION_LINK,
					'op'       => $op,
					'link_ids' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			ReportPage::NONCE_LINK
		);
		return sprintf( '<a href="%1$s">%2$s</a>', esc_url( $url ), esc_html( $label ) );
	}

	/**
	 * Row action that opens the confirmation screen.
	 *
	 * @param string $op    Operation.
	 * @param int    $id    Link ID.
	 * @param string $label Label.
	 */
	private function confirm_link( string $op, int $id, string $label ): string {
		return sprintf( '<a href="%1$s">%2$s</a>', esc_url( ReportPage::confirm_url( $op, array( $id ) ) ), esc_html( $label ) );
	}
}
