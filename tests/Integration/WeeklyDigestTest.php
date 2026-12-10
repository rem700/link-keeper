<?php
/**
 * Weekly email summary.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Notifications\WeeklyDigest;
use LinkKeeper\Plugin;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Notifications\WeeklyDigest
 */
final class WeeklyDigestTest extends TestCase {

	/**
	 * Captured emails.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $result, $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		delete_option( WeeklyDigest::LAST_OPTION );
	}

	/**
	 * Unix time of the next given weekday at noon (site time).
	 *
	 * @param int $weekday 0 = Sunday.
	 */
	private static function day( int $weekday ): int {
		$time = strtotime( 'next ' . array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' )[ $weekday ] . ' 12:00', time() ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
		return (int) $time;
	}

	public function test_off_by_default(): void {
		$this->assertFalse( Plugin::instance()->digest->maybe_send( self::day( 1 ) ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_sent_once_on_the_chosen_day(): void {
		Plugin::instance()->options->update(
			array(
				'email_digest' => true,
				'email_day'    => 3,
				'email_to'     => 'owner@example.com',
			)
		);
		$digest = Plugin::instance()->digest;

		$this->assertFalse( $digest->maybe_send( self::day( 2 ) ), 'Wrong weekday.' );
		$this->assertTrue( $digest->maybe_send( self::day( 3 ) ) );
		$this->assertFalse( $digest->maybe_send( self::day( 3 ) + HOUR_IN_SECONDS ), 'Not twice in a week.' );
		$this->assertTrue( $digest->maybe_send( self::day( 3 ) + WEEK_IN_SECONDS ) );

		$this->assertCount( 2, $this->mails );
		$this->assertSame( 'owner@example.com', $this->mails[0]['to'] );
	}

	public function test_content_lists_broken_links(): void {
		$this->http_routes['https://gone.example/'] = self::response( 404 );
		self::factory()->post->create(
			array(
				'post_title'   => 'Dog breeds -- "war" dogs',
				'post_content' => '<a href="https://gone.example/a">a</a>',
			)
		);
		$this->run_queue();
		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}lkeeper_links SET next_check_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE" ); // phpcs:ignore WordPress.DB
		$this->run_queue();

		$message = Plugin::instance()->digest->build( 0 );

		$this->assertStringContainsString( '1 broken link', $message['subject'] );
		$this->assertStringContainsString( 'https://gone.example/a', $message['body'] );
		$this->assertStringContainsString( 'Dog breeds — “war” dogs', $message['body'], 'Plain text, no HTML entities.' );
		$this->assertStringNotContainsString( '&#', $message['body'] );
		$this->assertStringContainsString( 'page=link-keeper', $message['body'] );
	}

	public function test_recipient_falls_back_to_admin_email(): void {
		update_option( 'admin_email', 'admin@example.com' );
		$this->assertSame( 'admin@example.com', Plugin::instance()->digest->recipient() );
	}
}
