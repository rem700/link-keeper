<?php
/**
 * Site Health integration: a background-queue test and a debug section.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Health;

use LinkKeeper\Admin\Admin;
use LinkKeeper\Checking\SelfOverload;
use LinkKeeper\Database\Migrator;
use LinkKeeper\Plugin;
use LinkKeeper\Support\Time;

defined( 'ABSPATH' ) || exit;

/**
 * Adds Link Keeper to Tools → Site Health.
 */
final class SiteHealth {

	/**
	 * A queue with work that has not run for this long is reported as stalled.
	 */
	public const STALL_SECONDS = 30 * MINUTE_IN_SECONDS;

	/**
	 * Test id.
	 */
	public const TEST = 'lkeeper_background_queue';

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
	 * Registers the filters (Site Health also runs its tests from cron).
	 */
	public function register_hooks(): void {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'add_debug_information' ) );
	}

	/**
	 * Adds the background queue test.
	 *
	 * @param mixed $tests Tests by type.
	 * @return array<string, mixed>
	 */
	public function add_tests( $tests ): array {
		$tests                         = is_array( $tests ) ? $tests : array();
		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Link Keeper background checks', 'link-keeper' ),
			'test'  => array( $this, 'queue_test' ),
		);
		return $tests;
	}

	/**
	 * Is the background queue running?
	 *
	 * @return array<string, mixed>
	 */
	public function queue_test(): array {
		$status = $this->plugin->status_report()->collect();
		$result = array(
			'label'       => __( 'Link Keeper checks links in the background', 'link-keeper' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Performance', 'link-keeper' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'The background queue runs on schedule.', 'link-keeper' ) . '</p>',
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( Admin::url( Admin::SLUG_STATUS ) ),
				esc_html__( 'Open the Link Keeper status page', 'link-keeper' )
			),
			'test'        => self::TEST,
		);

		$verdict = self::verdict( $status, SelfOverload::until(), Migrator::last_error(), time() );
		if ( 'good' === $verdict ) {
			return $result;
		}

		$result['status'] = 'recommended';
		switch ( $verdict ) {
			case 'migration':
				$result['label']       = __( 'Link Keeper could not update its database tables', 'link-keeper' );
				$result['description'] = '<p>' . esc_html__( 'Scanning is paused until the tables are updated. Your content is safe. Deactivating and activating the plugin retries the update.', 'link-keeper' ) . '</p>';
				break;
			case 'overload':
				$result['label']       = __( 'Link Keeper paused itself because the site was overloaded', 'link-keeper' );
				$result['description'] = '<p>' . esc_html(
					sprintf(
						/* translators: %s: date and time. */
						__( 'While checking links to this site, the server answered with an overload error or timed out. Checks resume automatically at %s. If this happens again, turn on gentle mode in the Link Keeper settings.', 'link-keeper' ),
						Time::format( SelfOverload::until() )
					)
				) . '</p>';
				break;
			case 'paused':
				$result['label']       = __( 'Link Keeper checks are paused', 'link-keeper' );
				$result['description'] = '<p>' . esc_html__( 'Links are not being checked. Resume the checks on the Link Keeper status page.', 'link-keeper' ) . '</p>';
				break;
			default: // Stalled.
				$result['label']       = __( 'Link Keeper background checks are not running', 'link-keeper' );
				$result['description'] = '<p>' . esc_html__( 'There are posts or links waiting to be checked, but the background queue has not run for more than 30 minutes.', 'link-keeper' ) . '</p><p>' . esc_html(
					$status['cron_disabled']
						? __( 'WP-Cron is turned off on this site (DISABLE_WP_CRON). Make sure a server cron job calls wp-cron.php regularly, for example every 5 minutes.', 'link-keeper' )
						: __( 'WordPress runs scheduled tasks when someone visits the site. On a site with few visitors, or when loopback requests fail, ask your host to set up a server cron job for wp-cron.php.', 'link-keeper' )
				) . '</p>';
				break;
		}
		return $result;
	}

	/**
	 * Decides the test result.
	 *
	 * @param array<string, mixed>      $status         Status report figures.
	 * @param int                       $overload_until Self-overload pause end, or 0.
	 * @param array<string, mixed>|null $migration      Last migration error.
	 * @param int                       $now            Current time.
	 * @return string good, migration, overload, paused or stalled.
	 */
	public static function verdict( array $status, int $overload_until, ?array $migration, int $now ): string {
		if ( null !== $migration ) {
			return 'migration';
		}
		if ( $overload_until > 0 ) {
			return 'overload';
		}
		if ( ! empty( $status['paused'] ) ) {
			return 'paused';
		}
		if ( (int) $status['posts_queued'] + (int) $status['links_due'] <= 0 ) {
			return 'good';
		}
		$last = is_array( $status['last_run'] ) ? (int) $status['last_run']['time'] : 0;
		$next = null === $status['next_run'] ? 0 : (int) $status['next_run'];
		// Never run yet: stalled only once the first run is long overdue.
		$since = $last > 0 ? $last : ( $next > 0 ? $next : $now );
		return $now - $since > self::STALL_SECONDS ? 'stalled' : 'good';
	}

	/**
	 * Adds a Link Keeper section to Site Health → Info (and its copy-to-clipboard text).
	 *
	 * @param mixed $info Sections.
	 * @return array<string, mixed>
	 */
	public function add_debug_information( $info ): array {
		$info    = is_array( $info ) ? $info : array();
		$options = $this->plugin->options;
		$status  = $this->plugin->status_report()->collect();
		$yes     = __( 'Yes', 'link-keeper' );
		$no      = __( 'No', 'link-keeper' );
		$never   = __( 'Never', 'link-keeper' );
		$last    = $status['last_run'];
		$links   = (int) array_sum( array_map( 'intval', $status['tabs'] ) );

		$info['link-keeper'] = array(
			'label'  => __( 'Link Keeper', 'link-keeper' ),
			'fields' => array(
				'version'       => array(
					'label' => __( 'Version', 'link-keeper' ),
					'value' => defined( 'LKEEPER_VERSION' ) ? LKEEPER_VERSION : '',
				),
				'db_version'    => array(
					'label' => __( 'Database schema', 'link-keeper' ),
					'value' => Migrator::current_version() . ' / ' . Migrator::target_version(),
				),
				'paused'        => array(
					'label' => __( 'Checks paused', 'link-keeper' ),
					'value' => $status['paused'] ? $yes : $no,
					'debug' => $status['paused'],
				),
				'gentle'        => array(
					'label' => __( 'Gentle mode', 'link-keeper' ),
					'value' => $options->gentle() ? $yes : $no,
					'debug' => $options->gentle(),
				),
				'overload'      => array(
					'label' => __( 'Paused after overload until', 'link-keeper' ),
					'value' => SelfOverload::until() > 0 ? Time::format( SelfOverload::until() ) : $no,
				),
				'cron_disabled' => array(
					'label' => __( 'WP-Cron disabled (DISABLE_WP_CRON)', 'link-keeper' ),
					'value' => $status['cron_disabled'] ? $yes : $no,
					'debug' => $status['cron_disabled'],
				),
				'last_run'      => array(
					'label' => __( 'Last background run', 'link-keeper' ),
					'value' => is_array( $last ) ? sprintf(
						/* translators: 1: date and time, 2: posts indexed, 3: links checked, 4: seconds. */
						__( '%1$s: %2$d posts indexed, %3$d links checked, %4$s s', 'link-keeper' ),
						Time::format( (int) $last['time'] ),
						(int) ( $last['indexed'] ?? 0 ),
						(int) ( $last['checked'] ?? 0 ),
						(string) ( $last['duration'] ?? '' )
					) : $never,
				),
				'next_run'      => array(
					'label' => __( 'Next background run', 'link-keeper' ),
					'value' => null === $status['next_run'] ? $never : Time::format( (int) $status['next_run'] ),
				),
				'links'         => array(
					'label' => __( 'Links', 'link-keeper' ),
					'value' => $links,
				),
				'posts_queued'  => array(
					'label' => __( 'Posts waiting to be scanned', 'link-keeper' ),
					'value' => (int) $status['posts_queued'],
				),
				'links_due'     => array(
					'label' => __( 'Links due for a check', 'link-keeper' ),
					'value' => (int) $status['links_due'] + (int) $status['links_paused_host'],
				),
				'batch'         => array(
					'label' => __( 'Batch size and time budget', 'link-keeper' ),
					'value' => sprintf( '%d / %d / %d s', $options->index_batch_size(), $options->check_batch_size(), $options->time_budget() ),
				),
			),
		);
		return $info;
	}
}
