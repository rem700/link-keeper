<?php
/**
 * Admin screens: permissions, nonces and redirects.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Admin\AuditPage;
use LinkKeeper\Admin\ReportPage;
use LinkKeeper\Admin\SettingsPage;
use LinkKeeper\Admin\StatusPage;
use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Plugin;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Tests\TestCase;

/**
 * Thrown instead of redirecting.
 */
final class RedirectException extends \Exception {}

/**
 * @covers \LinkKeeper\Admin\ReportPage
 * @covers \LinkKeeper\Admin\StatusPage
 * @covers \LinkKeeper\Admin\SettingsPage
 */
final class AdminTest extends TestCase {

	private int $link_id;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		self::factory()->post->create( array( 'post_content' => '<a href="https://some.example/">s</a>' ) );
		$this->run_queue();
		$this->link_id = (int) ( new LinkRepository() )->find_by_url( 'https://some.example/' )['id'];

		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RedirectException( (string) $location );
			}
		);
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	private function request( array $values ): void {
		$_GET     = $values;
		$_POST    = $values;
		$_REQUEST = $values;
	}

	public function test_ignore_requires_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->request(
			array(
				'op'       => 'ignore',
				'link_ids' => (string) $this->link_id,
				'_wpnonce' => wp_create_nonce( ReportPage::NONCE_LINK ),
			)
		);

		$this->expectException( \WPDieException::class );
		( new ReportPage( Plugin::instance() ) )->handle_link_action();
	}

	public function test_ignore_requires_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->request(
			array(
				'op'       => 'ignore',
				'link_ids' => (string) $this->link_id,
				'_wpnonce' => 'invalid',
			)
		);

		$this->expectException( \WPDieException::class );
		( new ReportPage( Plugin::instance() ) )->handle_link_action();
	}

	public function test_ignore_redirects_with_notice(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->request(
			array(
				'op'       => 'ignore',
				'link_ids' => (string) $this->link_id,
				'_wpnonce' => wp_create_nonce( ReportPage::NONCE_LINK ),
			)
		);

		try {
			( new ReportPage( Plugin::instance() ) )->handle_link_action();
			$this->fail( 'No redirect.' );
		} catch ( RedirectException $e ) {
			$this->assertStringContainsString( 'lkeeper_msg=ignore', $e->getMessage() );
		}
		$this->assertSame( LinkStatus::IGNORED, ( new LinkRepository() )->find( $this->link_id )['status'] );
	}

	public function test_capability_filter(): void {
		add_filter( 'lkeeper_capability', static fn() => 'edit_others_posts' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->request(
			array(
				'op'       => 'pause',
				'_wpnonce' => wp_create_nonce( StatusPage::NONCE ),
			)
		);

		try {
			( new StatusPage( Plugin::instance() ) )->handle_action();
		} catch ( RedirectException $e ) {
			$this->assertStringContainsString( 'lkeeper_msg=paused', $e->getMessage() );
		}
		$this->assertTrue( Plugin::instance()->options->get( 'paused' ) );
	}

	public function test_settings_form_keeps_hidden_keys(): void {
		Plugin::instance()->options->update( array( 'paused' => true ) );
		$page = new SettingsPage( Plugin::instance() );

		$clean = $page->sanitize(
			array(
				'_form'         => '1',
				'paused'        => '0',
				'scan_comments' => '1',
				'post_types'    => array( 'post', 'not_a_type' ),
				'exclusions'    => "example.com\n\nfoo.example/*",
			)
		);

		$this->assertTrue( $clean['paused'], 'The form cannot change keys it does not show.' );
		$this->assertTrue( $clean['scan_comments'] );
		$this->assertSame( array( 'post' ), $clean['post_types'] );
		$this->assertSame( array( 'example.com', 'foo.example/*' ), $clean['exclusions'] );
	}

	public function test_report_renders_for_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'toplevel_page_link-keeper' );
		$this->request(
			array(
				'page' => 'link-keeper',
				'tab'  => 'all',
			)
		);

		ob_start();
		( new ReportPage( Plugin::instance() ) )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'https://some.example/', $html );
	}

	public function test_confirm_view_does_not_change_content(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'toplevel_page_link-keeper' );
		$this->request(
			array(
				'page' => 'link-keeper',
				'view' => 'confirm',
				'op'   => 'unlink',
				'ids'  => (string) $this->link_id,
			)
		);

		ob_start();
		( new ReportPage( Plugin::instance() ) )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( ReportPage::ACTION_APPLY, $html );
		$this->assertNotNull( ( new LinkRepository() )->find( $this->link_id ) );
	}

	public function test_status_page_renders_the_shared_figures(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$status = Plugin::instance()->status_report()->collect();

		ob_start();
		( new StatusPage( Plugin::instance() ) )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'lkeeper-status-table', $html );
		$this->assertSame( 1, $status['tabs']['all'] );
		$this->assertGreaterThan( 0, $status['instances'] );
		$this->assertSame( $status['tabs'], Plugin::instance()->export()->status( Plugin::instance()->options )['links'] );
	}

	public function test_audit_page_renders(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'link-keeper_page_link-keeper-audit' );
		$this->request( array( 'page' => 'link-keeper-audit' ) );

		ob_start();
		( new AuditPage( Plugin::instance() ) )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'wrap lkeeper', $html );
	}
}
