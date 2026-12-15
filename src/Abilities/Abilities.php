<?php
/**
 * Abilities API (WordPress 6.9+).
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Abilities;

use LinkKeeper\Admin\Admin;
use LinkKeeper\Audit\Auditor;
use LinkKeeper\Plugin;
use LinkKeeper\Repository\ReportQuery;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes read-only reports and the "recheck" action as abilities, so AI
 * assistants and automation tools on the site can use them with the
 * permissions of the logged-in user. No ability changes post content:
 * content edits always go through the preview screen.
 */
final class Abilities {

	public const CATEGORY = 'link-keeper';

	private const MAX_ROWS = 500;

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
	 * Hooks (only when the Abilities API exists).
	 */
	public function register_hooks(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Category.
	 */
	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Link Keeper', 'link-keeper' ),
				'description' => __( 'Broken links and content audit of this site.', 'link-keeper' ),
			)
		);
	}

	/**
	 * Whether the current user may use Link Keeper.
	 */
	public function can_use(): bool {
		return current_user_can( Admin::capability() );
	}

	/**
	 * Annotations for the ability meta.
	 *
	 * @param bool $read_only  Read-only.
	 * @param bool $idempotent Same result when repeated.
	 * @return array<string, mixed>
	 */
	private static function meta( bool $read_only, bool $idempotent ): array {
		return array(
			// WordPress 7.1+: generally available to clients such as the MCP Adapter.
			// Exposure is not permission: every ability still checks the capability.
			'public'       => true,
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'    => $read_only,
				'destructive' => false,
				'idempotent'  => $idempotent,
			),
		);
	}

	/**
	 * Schema of a list of rows.
	 *
	 * @param array<string, array<string, mixed>> $properties Row fields.
	 * @return array<string, mixed>
	 */
	private static function rows_schema( array $properties ): array {
		return array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => $properties,
			),
		);
	}

	/**
	 * Abilities.
	 */
	public function register_abilities(): void {
		$link_rows  = self::rows_schema(
			array(
				'id'           => array( 'type' => 'integer' ),
				'url'          => array( 'type' => 'string' ),
				'status'       => array(
					'type'        => 'string',
					'description' => 'pending, ok, redirect, suspect, broken, timeout, manual, ignored or excluded.',
				),
				'reason'       => array(
					'type'        => 'string',
					'description' => 'Why the link has this status, in the site language.',
				),
				'http_code'    => array(
					'type'        => array( 'integer', 'string' ),
					'description' => 'Last HTTP status code; empty string when there was no HTTP answer.',
				),
				'final_url'    => array(
					'type'        => 'string',
					'description' => 'Where redirects end; empty when the link does not redirect.',
				),
				'internal'     => array(
					'type' => 'string',
					'enum' => array( 'yes', 'no' ),
				),
				'elements'     => array(
					'type'        => 'string',
					'description' => 'Comma-separated HTML elements the URL appears in (a, img, iframe, embed...).',
				),
				'post_ids'     => array(
					'type'        => 'string',
					'description' => 'Comma-separated IDs of the posts that use the link.',
				),
				'posts'        => array(
					'type'        => 'string',
					'description' => 'Titles of those posts, separated by " | ".',
				),
				'last_checked' => array(
					'type'        => 'string',
					'description' => 'Time of the last check (UTC, Y-m-d H:i:s); empty if never checked.',
				),
			)
		);
		$audit_rows = self::rows_schema(
			array(
				'id'        => array( 'type' => 'integer' ),
				'check'     => array( 'type' => 'string' ),
				'post_id'   => array( 'type' => 'integer' ),
				'title'     => array( 'type' => 'string' ),
				'post_type' => array( 'type' => 'string' ),
				'detail'    => array( 'type' => 'string' ),
				'edit_url'  => array( 'type' => 'string' ),
			)
		);
		$counts     = array(
			'type'                 => 'object',
			'additionalProperties' => array( 'type' => 'integer' ),
		);

		wp_register_ability(
			'link-keeper/get-scan-status',
			array(
				'label'               => __( 'Get link scan status', 'link-keeper' ),
				'description'         => __( 'Counts of links by status, open content audit issues by check, and the state of the background queue.', 'link-keeper' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'links'             => $counts + array( 'description' => 'Links per report tab.' ),
						'audit'             => $counts + array( 'description' => 'Open audit issues per check.' ),
						'posts_queued'      => array( 'type' => 'integer' ),
						'links_due'         => array( 'type' => 'integer' ),
						'links_paused_host' => array(
							'type'        => 'integer',
							'description' => 'Due links waiting for a rate-limited domain.',
						),
						'paused'            => array( 'type' => 'boolean' ),
						'last_run'          => array(
							'type'        => 'string',
							'description' => 'ISO 8601 time of the last background run; empty if none yet.',
						),
						'next_run'          => array(
							'type'        => 'string',
							'description' => 'ISO 8601 time of the next scheduled run; empty if none.',
						),
						'cron_disabled'     => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => function () {
					return $this->plugin->export()->status( $this->plugin->options );
				},
				'permission_callback' => array( $this, 'can_use' ),
				'meta'                => self::meta( true, true ),
			)
		);

		wp_register_ability(
			'link-keeper/list-links',
			array(
				'label'               => __( 'List checked links', 'link-keeper' ),
				'description'         => __( 'Links found in posts with their check status, reason and the posts that use them. A link is reported broken only after a repeated failed check.', 'link-keeper' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'status'    => array(
							'type'        => 'string',
							'enum'        => array_keys( ReportQuery::tabs() ),
							'default'     => 'problems',
							'description' => 'problems = broken, timeout and needs manual check.',
						),
						'search'    => array(
							'type'        => 'string',
							'description' => 'Part of the URL.',
						),
						'post_type' => array( 'type' => 'string' ),
						'limit'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_ROWS,
							'default' => 50,
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => $link_rows,
				'execute_callback'    => function ( $input = array() ) {
					$input = is_array( $input ) ? $input : array();
					return $this->plugin->export()->links(
						array(
							'tab'       => (string) ( $input['status'] ?? 'problems' ),
							'search'    => (string) ( $input['search'] ?? '' ),
							'post_type' => (string) ( $input['post_type'] ?? '' ),
						),
						min( self::MAX_ROWS, max( 1, (int) ( $input['limit'] ?? 50 ) ) )
					);
				},
				'permission_callback' => array( $this, 'can_use' ),
				'meta'                => self::meta( true, true ),
			)
		);

		$checks   = Auditor::all_checks();
		$checks[] = 'all';
		wp_register_ability(
			'link-keeper/list-audit-issues',
			array(
				'label'               => __( 'List content audit issues', 'link-keeper' ),
				'description'         => __( 'Posts with images without alt text, no featured image, no meta description, or no internal links pointing to them (orphans). Hidden issues are not included.', 'link-keeper' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'check'     => array(
							'type'    => 'string',
							'enum'    => $checks,
							'default' => 'all',
						),
						'post_type' => array( 'type' => 'string' ),
						'limit'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_ROWS,
							'default' => 50,
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => $audit_rows,
				'execute_callback'    => function ( $input = array() ) {
					$input = is_array( $input ) ? $input : array();
					return $this->plugin->export()->audit(
						(string) ( $input['check'] ?? 'all' ),
						(string) ( $input['post_type'] ?? '' ),
						min( self::MAX_ROWS, max( 1, (int) ( $input['limit'] ?? 50 ) ) )
					);
				},
				'permission_callback' => array( $this, 'can_use' ),
				'meta'                => self::meta( true, true ),
			)
		);

		wp_register_ability(
			'link-keeper/recheck-links',
			array(
				'label'               => __( 'Recheck links now', 'link-keeper' ),
				'description'         => __( 'Checks the given links right away (up to 15 seconds); the rest are checked in the background. Does not change any content.', 'link-keeper' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'link_ids' => array(
							'type'     => 'array',
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems' => 1,
							'maxItems' => 50,
						),
					),
					'required'             => array( 'link_ids' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'checked'    => array( 'type' => 'integer' ),
						'background' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => function ( $input = array() ) {
					$ids     = array_values( array_filter( array_map( 'absint', (array) ( $input['link_ids'] ?? array() ) ) ) );
					$checked = $this->plugin->checker->check_ids( $ids, microtime( true ) + 15 );
					return array(
						'checked'    => $checked,
						'background' => max( 0, count( $ids ) - $checked ),
					);
				},
				'permission_callback' => array( $this, 'can_use' ),
				'meta'                => self::meta( false, true ),
			)
		);
	}
}
