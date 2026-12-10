<?php
/**
 * Content audit list table.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Audit\Auditor;
use LinkKeeper\Repository\AuditRepository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * One row per issue.
 */
final class AuditTable extends \WP_List_Table {

	/**
	 * Tabs that can be shown.
	 *
	 * @var string[]
	 */
	private array $tabs;

	/**
	 * Current filters.
	 *
	 * @var array<string, string>
	 */
	private array $filters;

	/**
	 * Content audit issues.
	 *
	 * @var AuditRepository
	 */
	private AuditRepository $issues;

	/**
	 * Constructor.
	 *
	 * @param string[]             $tabs Enabled checks plus 'dismissed'.
	 * @param AuditRepository|null $issues Content audit issues.
	 */
	public function __construct( array $tabs, ?AuditRepository $issues = null ) {
		parent::__construct(
			array(
				'singular' => 'issue',
				'plural'   => 'issues',
				'ajax'     => false,
			)
		);
		$this->tabs    = $tabs;
		$this->filters = self::current_filters( $tabs );
		$this->issues  = $issues ?? new AuditRepository();
	}

	/**
	 * Filters from the request.
	 *
	 * @param string[] $tabs Allowed tabs.
	 * @return array<string, string>
	 */
	public static function current_filters( array $tabs ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$check     = isset( $_GET['check'] ) ? sanitize_key( wp_unslash( $_GET['check'] ) ) : '';
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		$search    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:enable
		return array(
			'check'     => in_array( $check, $tabs, true ) ? $check : (string) ( $tabs[0] ?? 'dismissed' ),
			'post_type' => $post_type,
			'search'    => $search,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_columns() {
		$columns = array(
			'cb'    => '<input type="checkbox" />',
			'title' => __( 'Post', 'link-keeper' ),
		);
		if ( in_array( $this->filters['check'], array( Auditor::ALT_MISSING, Auditor::ALT_EMPTY, 'dismissed' ), true ) ) {
			$columns['detail'] = __( 'Details', 'link-keeper' );
		}
		$columns['type'] = __( 'Post type', 'link-keeper' );
		$columns['date'] = __( 'Date', 'link-keeper' );
		return $columns;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_bulk_actions() {
		if ( 'dismissed' === $this->filters['check'] ) {
			return array( 'restore' => __( 'Show again', 'link-keeper' ) );
		}
		return array( 'dismiss' => __( 'Hide', 'link-keeper' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function prepare_items(): void {
		$per_page    = $this->get_items_per_page( 'lkeeper_per_page', 20 );
		$result      = $this->issues->find(
			array_merge(
				$this->filters,
				array(
					'per_page' => $per_page,
					'paged'    => $this->get_pagenum(),
				)
			)
		);
		$this->items = $result['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), array() );
	}

	/**
	 * Tabs with counts.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$counts = $this->issues->counts();
		$views  = array();
		foreach ( $this->tabs as $tab ) {
			$views[ $tab ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( Admin::url( Admin::SLUG_AUDIT, array( 'check' => $tab ) ) ),
				$tab === $this->filters['check'] ? ' class="current" aria-current="page"' : '',
				esc_html( Labels::audit_check( $tab ) ),
				esc_html( number_format_i18n( (int) ( $counts[ $tab ] ?? 0 ) ) )
			);
		}
		return $views;
	}

	/**
	 * Post type filter.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="lkeeper-audit-post-type">' . esc_html__( 'Post type', 'link-keeper' ) . '</label>';
		echo '<select name="post_type" id="lkeeper-audit-post-type"><option value="">' . esc_html__( 'All post types', 'link-keeper' ) . '</option>';
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $type->name ), selected( $this->filters['post_type'], $type->name, false ), esc_html( $type->labels->singular_name ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'link-keeper' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * {@inheritDoc}
	 */
	public function no_items(): void {
		esc_html_e( 'Nothing found.', 'link-keeper' );
	}

	/**
	 * Checkbox.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="issue_ids[]" value="%d" />', (int) $item['id'] );
	}

	/**
	 * Post title with actions.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_title( $item ): string {
		$id    = (int) $item['object_id'];
		$title = '' !== (string) $item['post_title'] ? (string) $item['post_title'] : '#' . $id;
		$edit  = get_edit_post_link( $id );
		$out   = $edit ? sprintf( '<strong><a href="%1$s">%2$s</a></strong>', esc_url( $edit ), esc_html( $title ) ) : '<strong>' . esc_html( $title ) . '</strong>';

		$actions = array();
		if ( $edit ) {
			$actions['edit'] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $edit ), esc_html__( 'Edit', 'link-keeper' ) );
		}
		$view = get_permalink( $id );
		if ( $view ) {
			$actions['view'] = sprintf( '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $view ), esc_html__( 'View', 'link-keeper' ) );
		}
		if ( Auditor::ORPHAN === $item['check_type'] ) {
			$actions['links'] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url(
					Admin::url(
						Admin::SLUG,
						array(
							'tab'    => 'all',
							'source' => 'post:' . $id,
						)
					)
				),
				esc_html__( 'Its outgoing links', 'link-keeper' )
			);
		}
		$op             = (int) $item['dismissed'] ? 'restore' : 'dismiss';
		$actions[ $op ] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action'    => AuditPage::ACTION,
							'op'        => $op,
							'issue_ids' => (int) $item['id'],
							'check'     => $this->filters['check'],
						),
						admin_url( 'admin-post.php' )
					),
					AuditPage::NONCE
				)
			),
			'restore' === $op ? esc_html__( 'Show again', 'link-keeper' ) : esc_html__( 'Hide', 'link-keeper' )
		);
		return $out . $this->row_actions( $actions );
	}

	/**
	 * Image URL, or the issue type on the hidden tab.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_detail( $item ): string {
		$out = '';
		if ( 'dismissed' === $this->filters['check'] ) {
			$out .= '<span class="lkeeper-badge">' . esc_html( Labels::audit_check( (string) $item['check_type'] ) ) . '</span> ';
		}
		$detail = (string) $item['detail'];
		if ( '' !== $detail ) {
			$out .= sprintf( '<a class="lkeeper-url" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( $detail ), esc_html( wp_basename( (string) wp_parse_url( $detail, PHP_URL_PATH ) ) ) );
		}
		return $out;
	}

	/**
	 * Post type.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_type( $item ): string {
		$type = get_post_type_object( (string) $item['post_type'] );
		return esc_html( $type ? $type->labels->singular_name : (string) $item['post_type'] );
	}

	/**
	 * Publication date.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_date( $item ): string {
		return esc_html( mysql2date( (string) get_option( 'date_format' ), (string) $item['post_date'] ) );
	}
}
