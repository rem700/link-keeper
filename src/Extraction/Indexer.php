<?php
/**
 * Keeps the link tables in sync with content.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Extraction;

use LinkKeeper\Extraction\Sources\CommentSource;
use LinkKeeper\Extraction\Sources\PostSource;
use LinkKeeper\Extraction\Sources\Source;
use LinkKeeper\Repository\InstanceRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Content hooks only mark objects "dirty" (cheap). The real work happens in
 * background batches (see Scheduler), never while the editor is saving.
 */
final class Indexer {

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * Source states.
	 *
	 * @var SourceRepository
	 */
	private SourceRepository $sources;

	/**
	 * URLs.
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $links;

	/**
	 * Occurrences.
	 *
	 * @var InstanceRepository
	 */
	private InstanceRepository $instances;

	/**
	 * Normalizer.
	 *
	 * @var UrlNormalizer
	 */
	private UrlNormalizer $normalizer;

	/**
	 * Extractor.
	 *
	 * @var HtmlExtractor
	 */
	private HtmlExtractor $extractor;

	/**
	 * Type => content provider.
	 *
	 * @var array<string, Source>
	 */
	private array $providers;

	/**
	 * Constructor.
	 *
	 * @param Options                 $options    Settings.
	 * @param SourceRepository|null   $sources    Source states.
	 * @param LinkRepository|null     $links      URLs.
	 * @param InstanceRepository|null $instances  Occurrences.
	 * @param UrlNormalizer|null      $normalizer Normalizer.
	 * @param HtmlExtractor|null      $extractor  Extractor.
	 */
	public function __construct(
		Options $options,
		?SourceRepository $sources = null,
		?LinkRepository $links = null,
		?InstanceRepository $instances = null,
		?UrlNormalizer $normalizer = null,
		?HtmlExtractor $extractor = null
	) {
		$this->options    = $options;
		$this->sources    = $sources ?? new SourceRepository();
		$this->links      = $links ?? new LinkRepository();
		$this->instances  = $instances ?? new InstanceRepository();
		$this->normalizer = $normalizer ?? new UrlNormalizer();
		$this->extractor  = $extractor ?? new HtmlExtractor();

		$post_source    = new PostSource( $options );
		$comment_source = new CommentSource( $options );

		$this->providers = array(
			$post_source->type()    => $post_source,
			$comment_source->type() => $comment_source,
		);
	}

	/**
	 * Content provider for a source type.
	 *
	 * @param string $type Source type (post, comment).
	 */
	public function source( string $type ): ?Source {
		return $this->providers[ $type ] ?? null;
	}

	/**
	 * Hooks that mark content dirty.
	 */
	public function register_hooks(): void {
		add_action( 'save_post', array( $this, 'on_save_post' ), 20, 2 );
		add_action( 'deleted_post', array( $this, 'on_deleted_post' ) );
		add_action( 'wp_insert_comment', array( $this, 'on_comment_changed' ) );
		add_action( 'edit_comment', array( $this, 'on_comment_changed' ) );
		add_action( 'wp_set_comment_status', array( $this, 'on_comment_changed' ) );
		add_action( 'deleted_comment', array( $this, 'on_deleted_comment' ) );
	}

	/**
	 * Post saved (also fires on status changes, including trash).
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function on_save_post( $post_id, $post ): void {
		$post_id = (int) $post_id;
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post instanceof \WP_Post ) {
			return;
		}
		// Ignore types we do not scan, unless the post was indexed before and needs cleanup.
		if ( in_array( $post->post_type, $this->options->post_types(), true ) || $this->sources->exists( PostSource::TYPE, $post_id ) ) {
			$this->sources->mark_dirty( PostSource::TYPE, $post_id );
		}
	}

	/**
	 * Post deleted permanently.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_deleted_post( $post_id ): void {
		$this->remove_source( PostSource::TYPE, (int) $post_id );
	}

	/**
	 * Comment added, edited or moderated.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public function on_comment_changed( $comment_id ): void {
		$comment_id = (int) $comment_id;
		if ( $this->options->scan_comments() || $this->sources->exists( CommentSource::TYPE, $comment_id ) ) {
			$this->sources->mark_dirty( CommentSource::TYPE, $comment_id );
		}
	}

	/**
	 * Comment deleted permanently.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public function on_deleted_comment( $comment_id ): void {
		$this->remove_source( CommentSource::TYPE, (int) $comment_id );
	}

	/**
	 * Queues a full rescan of all content.
	 *
	 * @return int Number of objects queued.
	 */
	public function enqueue_all(): int {
		$this->sources->mark_all_dirty();
		$count = $this->sources->enqueue_posts( $this->options->post_types(), $this->options->post_statuses() );
		if ( $this->options->scan_comments() ) {
			$count += $this->sources->enqueue_comments();
		}
		return $count;
	}

	/**
	 * Indexes dirty sources until the limit or the deadline is reached.
	 *
	 * @param int   $limit    Max sources.
	 * @param float $deadline microtime(true) value to stop at.
	 * @return int Sources processed.
	 */
	public function process_batch( int $limit, float $deadline ): int {
		$done = 0;
		foreach ( $this->sources->claim_dirty( $limit ) as $row ) {
			if ( $done > 0 && microtime( true ) >= $deadline ) {
				// Leave the rest in "processing"; the next run picks them up first.
				break;
			}
			$this->index_source( $row['source_type'], $row['source_id'], $row['content_hash'] );
			++$done;
		}
		// Each source already removed the links it stopped using; this sweep only
		// catches leftovers (e.g. from older versions) once the queue is empty.
		if ( $done > 0 && 0 === $this->sources->count_dirty() ) {
			$this->links->delete_orphans();
		}
		return $done;
	}

	/**
	 * Indexes one object.
	 *
	 * @param string $type          Source type.
	 * @param int    $id            Object ID.
	 * @param string $previous_hash Stored hash; when equal, the content is not parsed again.
	 */
	public function index_source( string $type, int $id, string $previous_hash = '' ): void {
		$provider = $this->providers[ $type ] ?? null;
		$content  = null === $provider ? null : $provider->content( $id );

		if ( null === $content ) {
			$this->remove_source( $type, $id );
			return;
		}

		$base = $provider->base_url( $id );
		$hash = sha1( HtmlExtractor::VERSION . "\n" . $base . "\n" . $content );

		if ( '' !== $previous_hash && hash_equals( $previous_hash, $hash ) ) {
			$this->sources->mark_parsed( $type, $id, $hash );
			/** This action is documented below. */
			do_action( 'lkeeper_source_indexed', $type, $id, $content );
			return;
		}

		$items = array();
		foreach ( $this->extractor->extract( $content ) as $item ) {
			$url = $this->normalizer->normalize( $item['raw_url'], $base );
			if ( null !== $url ) {
				$items[] = array( $url, UrlNormalizer::hash( $url ), $item );
			}
		}
		$known = $this->links->ids_by_hash( array_column( $items, 1 ) );
		$old   = $this->instances->link_ids_for_source( $type, $id );

		$rows = array();
		foreach ( $items as list( $url, $url_hash, $item ) ) {
			$rows[] = array(
				'link_id'     => $known[ $url_hash ] ?? $this->links->find_or_create(
					$url,
					$this->normalizer->host( $url ),
					$this->normalizer->is_internal( $url ),
					array( self::class, 'resolve_target' )
				),
				'element'     => $item['element'],
				'attr'        => $item['attr'],
				'raw_url'     => $item['raw_url'],
				'anchor_text' => $item['anchor_text'],
				'occurrence'  => $item['occurrence'],
			);
		}

		$this->instances->replace_for_source( $type, $id, $rows );
		$this->links->delete_unused( array_diff( $old, array_column( $rows, 'link_id' ) ) );
		$this->sources->mark_parsed( $type, $id, $hash );

		/**
		 * A post or comment was indexed (also when its content did not change,
		 * so that checks based on post meta run again).
		 *
		 * @param string $type    Source type.
		 * @param int    $id      Object ID.
		 * @param string $content Content.
		 */
		do_action( 'lkeeper_source_indexed', $type, $id, $content );
	}

	/**
	 * Forgets a source and its occurrences.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 */
	public function remove_source( string $type, int $id ): void {
		$old = $this->instances->link_ids_for_source( $type, $id );
		$this->instances->delete_for_source( $type, $id );
		$this->links->delete_unused( $old );
		$this->sources->delete( $type, $id );

		/**
		 * A post or comment left the scan (deleted, unpublished, type no longer scanned).
		 *
		 * @param string $type Source type.
		 * @param int    $id   Object ID.
		 */
		do_action( 'lkeeper_source_removed', $type, $id );
	}

	/**
	 * Post ID an internal URL points to, 0 when unknown.
	 *
	 * Uploads are resolved to their attachment whatever element the URL was
	 * first seen in: a full-size image is usually linked by an <a> around its
	 * thumbnail before the <img> itself. Sized variants (photo-300x200.jpg) and
	 * percent-encoded file names are mapped to the original file.
	 *
	 * @param string $url Normalized internal URL.
	 */
	public static function resolve_target( string $url ): int {
		$post_id = url_to_postid( $url );
		if ( 0 !== $post_id ) {
			return (int) $post_id;
		}

		$candidates = array( $url );
		$decoded    = rawurldecode( $url );
		if ( $decoded !== $url ) {
			$candidates[] = $decoded;
		}
		foreach ( $candidates as $candidate ) {
			$original = preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $candidate );
			if ( is_string( $original ) && $original !== $candidate ) {
				$candidates[] = $original;
			}
		}

		foreach ( array_unique( $candidates ) as $candidate ) {
			$post_id = attachment_url_to_postid( $candidate );
			if ( $post_id > 0 ) {
				return (int) $post_id;
			}
		}
		return 0;
	}
}
