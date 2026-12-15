<?php
/**
 * Content audit end to end.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Audit\Auditor;
use LinkKeeper\Audit\SeoMeta;
use LinkKeeper\Plugin;
use LinkKeeper\Repository\AuditRepository;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Audit\Auditor
 * @covers \LinkKeeper\Audit\SeoMeta
 * @covers \LinkKeeper\Repository\AuditRepository
 */
final class AuditTest extends TestCase {

	private AuditRepository $issues;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->issues = new AuditRepository();
		add_theme_support( 'post-thumbnails' );
	}

	public function tear_down(): void {
		remove_all_filters( 'lkeeper_seo_provider' );
		parent::tear_down();
	}

	/**
	 * Issue rows of one check, as "post_id:detail".
	 *
	 * @param string $check Check type.
	 * @return string[]
	 */
	private function rows( string $check ): array {
		$result = $this->issues->find(
			array(
				'check'    => $check,
				'per_page' => 200,
			)
		);
		$rows   = array();
		foreach ( $result['items'] as $item ) {
			$rows[] = $item['object_id'] . ':' . $item['detail'];
		}
		sort( $rows );
		return $rows;
	}

	public function test_alt_issues_are_found_when_indexing(): void {
		$id = self::factory()->post->create( array( 'post_content' => '<img src="/a.jpg"><img src="/b.jpg" alt="B"><img src="/c.jpg" alt="">' ) );
		$this->run_queue();

		$this->assertSame( array( $id . ':/a.jpg' ), $this->rows( Auditor::ALT_MISSING ) );
		$this->assertSame( array( $id . ':/c.jpg' ), $this->rows( Auditor::ALT_EMPTY ) );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<img src="/a.jpg" alt="Fixed">',
			)
		);
		$this->run_queue();
		$this->assertSame( array(), $this->rows( Auditor::ALT_MISSING ) );
	}

	public function test_dismissed_issue_stays_hidden_after_reindex(): void {
		$id = self::factory()->post->create( array( 'post_content' => '<img src="/a.jpg">' ) );
		$this->run_queue();
		$row = $this->issues->find( array( 'check' => Auditor::ALT_MISSING ) )['items'][0];

		$this->issues->set_dismissed( array( (int) $row['id'] ), true );
		Plugin::instance()->indexer->enqueue_all();
		$this->run_queue();

		$this->assertSame( array(), $this->rows( Auditor::ALT_MISSING ) );
		$this->assertSame( array( $id . ':/a.jpg' ), $this->rows( 'dismissed' ) );
		$this->assertSame( 1, $this->issues->counts()['dismissed'] );
	}

	public function test_featured_image(): void {
		$without = self::factory()->post->create();
		$with    = self::factory()->post->create();
		$image   = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			)
		);
		update_post_meta( $with, '_thumbnail_id', $image );
		self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->run_queue();

		$this->assertSame( array( $without . ':' ), $this->rows( Auditor::NO_THUMBNAIL ), 'Pages are not checked.' );
	}

	public function test_orphans(): void {
		$hub    = self::factory()->post->create( array( 'post_name' => 'hub' ) );
		$linked = self::factory()->post->create( array( 'post_name' => 'linked' ) );
		$lonely = self::factory()->post->create( array( 'post_name' => 'lonely' ) );
		wp_update_post(
			array(
				'ID'           => $hub,
				'post_content' => '<a href="' . get_permalink( $linked ) . '">linked</a> <a href="' . get_permalink( $hub ) . '">self</a>',
			)
		);
		$this->run_queue();

		$this->assertSame( array( $hub . ':', $lonely . ':' ), $this->rows( Auditor::ORPHAN ), 'A link to itself does not count.' );

		wp_update_post(
			array(
				'ID'           => $lonely,
				'post_content' => '<a href="' . get_permalink( $hub ) . '">hub</a>',
			)
		);
		$this->run_queue();
		$this->assertSame( array( $lonely . ':' ), $this->rows( Auditor::ORPHAN ) );
	}

	public function test_link_to_an_old_slug_counts(): void {
		$moved = self::factory()->post->create( array( 'post_name' => 'old-name' ) );
		wp_update_post(
			array(
				'ID'        => $moved,
				'post_name' => 'new-name',
			)
		);
		$this->assertSame( 'old-name', get_post_meta( $moved, '_wp_old_slug', true ) );
		self::factory()->post->create( array( 'post_content' => '<a href="' . home_url( '/old-name/' ) . '">moved</a>' ) );
		$this->run_queue();

		$this->assertNotContains( $moved . ':', $this->rows( Auditor::ORPHAN ), 'WordPress redirects the old slug to the post.' );
	}

	public function test_orphans_wait_for_indexing(): void {
		self::factory()->post->create();
		$this->assertFalse( Plugin::instance()->auditor->maybe_refresh_orphans( true ), 'Not while posts are waiting to be indexed.' );
	}

	public function test_front_page_is_not_an_orphan(): void {
		$front = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		$this->run_queue();
		$this->assertNotContains( $front . ':', $this->rows( Auditor::ORPHAN ) );
	}

	public function test_translated_front_pages_are_not_orphans(): void {
		$front = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$ua    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$other = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		// WPML's API, as a multilingual plugin answers it.
		$trid = static fn( $value, $id ) => in_array( (int) $id, array( $front, $ua ), true ) ? 7 : $value;
		$list = static fn( $value, $t ) => 7 === $t ? array( (object) array( 'element_id' => $front ), (object) array( 'element_id' => $ua ) ) : $value;
		add_filter( 'wpml_element_trid', $trid, 10, 2 );
		add_filter( 'wpml_get_element_translations', $list, 10, 2 );

		$this->run_queue();
		$orphans = $this->rows( Auditor::ORPHAN );

		remove_filter( 'wpml_element_trid', $trid );
		remove_filter( 'wpml_get_element_translations', $list );
		$this->assertNotContains( $ua . ':', $orphans, 'The front page in another language is a front page too.' );
		$this->assertContains( $other . ':', $orphans );
	}

	public function test_meta_description_with_yoast(): void {
		add_filter( 'lkeeper_seo_provider', static fn() => 'yoast' );
		delete_option( 'wpseo_titles' );
		$with    = self::factory()->post->create();
		$without = self::factory()->post->create();
		update_post_meta( $with, '_yoast_wpseo_metadesc', 'About dogs' );
		$this->run_queue();

		$this->assertSame( array( $without . ':' ), $this->rows( Auditor::NO_META ) );

		update_option( 'wpseo_titles', array( 'metadesc-post' => '%%excerpt%%' ) );
		$this->assertSame( SeoMeta::TEMPLATE, SeoMeta::status( get_post( $without ), 'yoast' ) );
	}

	public function test_meta_description_needs_an_seo_plugin(): void {
		add_filter( 'lkeeper_seo_provider', static fn() => '' );
		self::factory()->post->create();
		$this->run_queue();
		$this->assertNotContains( Auditor::NO_META, Plugin::instance()->auditor->enabled_checks() );
		$this->assertSame( array(), $this->rows( Auditor::NO_META ) );
	}

	public function test_switched_off_check_is_cleared(): void {
		self::factory()->post->create( array( 'post_content' => '<img src="/a.jpg">' ) );
		$this->run_queue();
		$this->assertCount( 1, $this->rows( Auditor::ALT_MISSING ) );

		Plugin::instance()->options->update( array( 'audit_checks' => array( 'orphan' ) ) );
		$this->run_queue();

		$this->assertSame( array(), $this->rows( Auditor::ALT_MISSING ) );
		$this->assertSame( array(), $this->rows( Auditor::NO_THUMBNAIL ) );
	}

	public function test_trashed_post_issues_are_removed(): void {
		$id = self::factory()->post->create( array( 'post_content' => '<img src="/a.jpg">' ) );
		$this->run_queue();
		wp_trash_post( $id );
		$this->run_queue();
		$this->assertSame( array(), $this->rows( Auditor::ALT_MISSING ) );
		$this->assertSame( array(), $this->rows( Auditor::ORPHAN ) );
	}
}
