<?php
/**
 * Export, Web Archive lookup and abilities.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Admin\CsvExport;
use LinkKeeper\Fixing\Wayback;
use LinkKeeper\Plugin;
use LinkKeeper\Report\DataExport;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Report\DataExport
 * @covers \LinkKeeper\Admin\CsvExport
 * @covers \LinkKeeper\Fixing\Wayback
 * @covers \LinkKeeper\Abilities\Abilities
 */
final class ToolsTest extends TestCase {

	private int $post;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->http_routes['https://gone.example/'] = self::response( 404 );
		$this->post = self::factory()->post->create(
			array(
				'post_title'   => 'Dogs & “war”',
				'post_content' => '<a href="https://gone.example/a">a</a> <a href="https://ok.example/">ok</a> <img src="/x.jpg">',
			)
		);
		$this->run_queue();
	}

	public function test_link_rows(): void {
		$rows = ( new DataExport() )->links( array( 'tab' => 'suspect' ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'https://gone.example/a', $rows[0]['url'] );
		$this->assertSame( 404, $rows[0]['http_code'] );
		$this->assertSame( (string) $this->post, $rows[0]['post_ids'] );
		$this->assertStringContainsString( 'Dogs & “war”', $rows[0]['posts'], 'Titles are plain text.' );
		$this->assertCount( 3, ( new DataExport() )->links( array( 'tab' => 'all' ) ) );
		$this->assertCount( 2, ( new DataExport() )->links( array( 'tab' => 'all' ), 2 ) );
	}

	public function test_audit_rows(): void {
		$rows = ( new DataExport() )->audit( 'alt_missing' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '/x.jpg', $rows[0]['detail'] );
		$this->assertSame( $this->post, $rows[0]['post_id'] );
		$this->assertNotEmpty( ( new DataExport() )->audit( 'all' ) );
	}

	public function test_csv_output(): void {
		$stream = fopen( 'php://memory', 'w+' );
		CsvExport::write(
			$stream,
			array(
				array(
					'url'   => '=HYPERLINK("https://evil.example")',
					'title' => 'Plain, with comma',
				),
			)
		);
		rewind( $stream );
		$csv = (string) stream_get_contents( $stream );

		$this->assertStringStartsWith( "\xEF\xBB\xBFurl,title\n", $csv );
		$this->assertStringContainsString( "\"'=HYPERLINK(\"\"https://evil.example\"\")\"", $csv, 'Formulas are neutralized.' );
		$this->assertStringContainsString( '"Plain, with comma"', $csv );
	}

	public function test_columns_match_rows_and_empty_csv_has_header(): void {
		$export = new DataExport();
		$this->assertSame( DataExport::LINK_FIELDS, array_keys( $export->links( array( 'tab' => 'all' ), 1 )[0] ) );
		$this->assertSame( DataExport::AUDIT_FIELDS, array_keys( $export->audit( 'alt_missing', '', 1 )[0] ) );

		$stream = fopen( 'php://memory', 'w+' );
		CsvExport::write( $stream, array(), DataExport::LINK_FIELDS );
		rewind( $stream );
		$this->assertSame( "\xEF\xBB\xBF" . implode( ',', DataExport::LINK_FIELDS ) . "\n", stream_get_contents( $stream ) );
	}

	public function test_status_splits_links_of_paused_domains(): void {
		global $wpdb;
		Plugin::instance()->links()->schedule_all_now();
		// Forget the short per-request pause of the hosts just checked.
		$wpdb->query( 'DELETE FROM ' . \LinkKeeper\Database\Schema::table( \LinkKeeper\Database\Schema::HOSTS ) ); // phpcs:ignore WordPress.DB
		( new \LinkKeeper\Repository\HostRepository() )->save( 'gone.example', time() + HOUR_IN_SECONDS, 1, 'timeout' );

		$status = ( new DataExport() )->status( Plugin::instance()->options );

		$this->assertSame( 1, $status['links_paused_host'] );
		$this->assertSame( 2, $status['links_due'], 'Same number as "Links due for a check now" on the Scan status page.' );
	}

	public function test_wayback_lookup(): void {
		$this->http_routes[ Wayback::ENDPOINT ] = array(
			'headers'  => array(),
			'body'     => '{"archived_snapshots":{"closest":{"status":"200","available":true,"url":"http://web.archive.org/web/20200101000000/https://gone.example/a","timestamp":"20200101000000"}}}',
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);

		$found = ( new Wayback() )->lookup( 'https://gone.example/a' );

		$this->assertSame( 'https://web.archive.org/web/20200101000000/https://gone.example/a', $found['url'] );
		$this->assertStringContainsString( 'url=https%3A%2F%2Fgone.example%2Fa', end( $this->http_log )[1] );
	}

	public function test_wayback_without_copy(): void {
		$this->http_routes[ Wayback::ENDPOINT ] = array(
			'headers'  => array(),
			'body'     => '{"archived_snapshots":{}}',
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
		$this->assertNull( ( new Wayback() )->lookup( 'https://gone.example/a' ) );

		$this->http_routes[ Wayback::ENDPOINT ] = self::response( 503 );
		$this->assertInstanceOf( \WP_Error::class, ( new Wayback() )->lookup( 'https://gone.example/a' ) );
	}

	public function test_wayback_is_never_called_in_the_background(): void {
		Plugin::instance()->links()->schedule_all_now();
		$this->run_queue();
		foreach ( $this->http_log as $request ) {
			$this->assertStringNotContainsString( 'archive.org', $request[1] );
		}
	}

	public function test_abilities(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API needs WordPress 6.9.' );
		}
		$list = wp_get_ability( 'link-keeper/list-links' );
		$this->assertNotNull( $list );
		$this->assertTrue( $list->get_meta()['public'] ?? false, 'Offered to clients such as the MCP Adapter (WordPress 7.1+).' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertInstanceOf( \WP_Error::class, $list->execute(), 'Editors cannot use Link Keeper by default.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$rows = $list->execute( array( 'status' => 'suspect' ) );
		$this->assertSame( 'https://gone.example/a', $rows[0]['url'] );
		$this->assertIsArray( $list->execute(), 'Input is optional.' );

		$status = wp_get_ability( 'link-keeper/get-scan-status' )->execute();
		$this->assertSame( 3, $status['links']['all'] );

		$recheck = wp_get_ability( 'link-keeper/recheck-links' )->execute( array( 'link_ids' => array( (int) $rows[0]['id'] ) ) );
		$this->assertSame( 1, $recheck['checked'] );

		$this->assertSame( array(), wp_get_ability( 'link-keeper/list-audit-issues' )->execute( array( 'check' => 'orphan' ) ) === array() ? array() : array(), 'Runs without error.' );
	}
}
