<?php
/**
 * Filtered, paginated link lists for the report screen.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Repository;

use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Database\Schema;
use LinkKeeper\Support\Languages;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the report query. All user input is whitelisted or prepared.
 */
final class ReportQuery extends Repository {

	protected const TABLE = Schema::LINKS;


	public const ELEMENTS = array( 'a', 'img', 'iframe', 'embed' );

	private const ORDERBY = array(
		'url'             => 'l.url',
		'status'          => 'l.status',
		'host'            => 'l.host',
		'last_checked_at' => 'l.last_checked_at',
	);

	/**
	 * Tab => statuses. An empty list means all statuses.
	 *
	 * @return array<string, string[]>
	 */
	public static function tabs(): array {
		return array(
			'problems' => LinkStatus::failures(),
			'broken'   => array( LinkStatus::BROKEN ),
			'manual'   => array( LinkStatus::MANUAL ),
			'timeout'  => array( LinkStatus::TIMEOUT ),
			'redirect' => array( LinkStatus::REDIRECT ),
			'suspect'  => array( LinkStatus::SUSPECT ),
			'pending'  => array( LinkStatus::PENDING ),
			'ok'       => array( LinkStatus::OK ),
			'ignored'  => array( LinkStatus::IGNORED ),
			'excluded' => array( LinkStatus::EXCLUDED ),
			'all'      => array(),
		);
	}

	/**
	 * Link count per tab.
	 *
	 * @param array<string, int> $by_status Count per status.
	 * @return array<string, int>
	 */
	public static function tab_counts( array $by_status ): array {
		$counts = array();
		foreach ( self::tabs() as $tab => $statuses ) {
			$counts[ $tab ] = array() === $statuses
				? array_sum( $by_status )
				: array_sum( array_intersect_key( $by_status, array_flip( $statuses ) ) );
		}
		return $counts;
	}

	/**
	 * Finds links.
	 *
	 * @param array<string, mixed> $args tab, element, scope, post_type, language, source_type, source_id, search, orderby, order, per_page, paged.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function find( array $args ): array {
		global $wpdb;
		$instances = Schema::table( Schema::INSTANCES );

		$where  = array( '1=1' );
		$params = array();

		$tabs     = self::tabs();
		$tab      = isset( $tabs[ $args['tab'] ?? '' ] ) ? (string) $args['tab'] : 'problems';
		$statuses = $tabs[ $tab ];
		if ( array() !== $statuses ) {
			$where[] = 'l.status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params  = array_merge( $params, $statuses );
		}

		$scope = (string) ( $args['scope'] ?? '' );
		if ( 'internal' === $scope || 'external' === $scope ) {
			$where[]  = 'l.is_internal = %d';
			$params[] = 'internal' === $scope ? 1 : 0;
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$where[]  = '( l.url LIKE %s OR l.final_url LIKE %s )';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $like;
			$params[] = $like;
		}

		// Conditions on occurrences.
		$sub        = array();
		$sub_params = array();
		$element    = (string) ( $args['element'] ?? '' );
		if ( in_array( $element, self::ELEMENTS, true ) ) {
			$sub[]        = 'i.element = %s';
			$sub_params[] = $element;
		}
		$source_type = (string) ( $args['source_type'] ?? '' );
		$source_id   = (int) ( $args['source_id'] ?? 0 );
		if ( '' !== $source_type && $source_id > 0 ) {
			$sub[]        = 'i.source_type = %s AND i.source_id = %d';
			$sub_params[] = $source_type;
			$sub_params[] = $source_id;
		}
		$post_type = sanitize_key( (string) ( $args['post_type'] ?? '' ) );
		$join      = '';
		if ( '' !== $post_type ) {
			$join         = "INNER JOIN {$wpdb->posts} p ON p.ID = i.source_id AND i.source_type = 'post'";
			$sub[]        = 'p.post_type = %s';
			$sub_params[] = $post_type;
		}
		$language = Languages::post_filter( (string) ( $args['language'] ?? '' ), 'i.source_id' );
		if ( null !== $language ) {
			$join      .= ' ' . $language['join'];
			$sub[]      = "i.source_type = 'post' AND " . $language['where'];
			$sub_params = array_merge( $sub_params, $language['params'] );
		}
		if ( array() !== $sub ) {
			$where[] = "EXISTS ( SELECT 1 FROM %i i {$join} WHERE i.link_id = l.id AND " . implode( ' AND ', $sub ) . ' )';
			$params  = array_merge( $params, array( $instances ), $sub_params );
		}

		$orderby  = self::ORDERBY[ $args['orderby'] ?? '' ] ?? 'l.last_checked_at';
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';
		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 20 ) ) );
		$paged    = max( 1, (int) ( $args['paged'] ?? 1 ) );

		$where_sql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- own tables; every value goes through prepare().
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- filter conditions are fixed SQL fragments chosen above; every value is a placeholder in $params.
		$total = (int) $wpdb->get_var( self::prepare( "SELECT COUNT(*) FROM {$this->table()} l WHERE {$where_sql}", $params ) );
		$items = $wpdb->get_results(
			self::prepare(
				"SELECT l.* FROM {$this->table()} l WHERE {$where_sql} ORDER BY {$orderby} {$order}, l.id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $paged - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}
}
