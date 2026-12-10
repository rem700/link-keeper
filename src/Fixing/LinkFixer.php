<?php
/**
 * Applies link fixes to posts and comments.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Fixing;

use LinkKeeper\Extraction\Indexer;
use LinkKeeper\Repository\InstanceRepository;
use LinkKeeper\Repository\LinkRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Plans (preview) and applies operations for selected links.
 *
 * Operations: unlink, replace (with a URL typed by the user), final (replace
 * with the end of the redirect chain). Saving goes through wp_update_post(),
 * so a revision is created and the change can be undone from the editor.
 */
final class LinkFixer {

	public const OP_UNLINK  = 'unlink';
	public const OP_REPLACE = 'replace';
	public const OP_FINAL   = 'final';

	public const MAX_LINKS = 50;

	/**
	 * Links.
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
	 * Editor.
	 *
	 * @var ContentEditor
	 */
	private ContentEditor $editor;

	/**
	 * Indexer, to refresh the tables right after a change.
	 *
	 * @var Indexer
	 */
	private Indexer $indexer;

	/**
	 * Constructor.
	 *
	 * @param Indexer                 $indexer   Indexer.
	 * @param LinkRepository|null     $links     Links.
	 * @param InstanceRepository|null $instances Occurrences.
	 * @param ContentEditor|null      $editor    Editor.
	 */
	public function __construct( Indexer $indexer, ?LinkRepository $links = null, ?InstanceRepository $instances = null, ?ContentEditor $editor = null ) {
		$this->indexer   = $indexer;
		$this->links     = $links ?? new LinkRepository();
		$this->instances = $instances ?? new InstanceRepository();
		$this->editor    = $editor ?? new ContentEditor();
	}

	/**
	 * Validates a URL typed by the user.
	 *
	 * @param string $url Raw input.
	 * @return string|null Clean URL, or null when not acceptable.
	 */
	public static function sanitize_new_url( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url || preg_match( '~[\s<>"\']~', $url ) ) {
			return null;
		}
		if ( ! preg_match( '~^(https?://|/)~i', $url ) ) {
			return null;
		}
		$clean = esc_url_raw( $url, array( 'http', 'https' ) );
		return '' === $clean ? null : $clean;
	}

	/**
	 * Computes what would change, without saving.
	 *
	 * @param int[]  $link_ids Link IDs.
	 * @param string $op       Operation.
	 * @param string $new_url  New URL for OP_REPLACE.
	 * @return array<int, array<string, mixed>> One entry per affected post/comment.
	 */
	public function plan( array $link_ids, string $op, string $new_url = '' ): array {
		return $this->run( $link_ids, $op, $new_url, false );
	}

	/**
	 * Applies the operation and saves.
	 *
	 * @param int[]  $link_ids Link IDs.
	 * @param string $op       Operation.
	 * @param string $new_url  New URL for OP_REPLACE.
	 * @return array<int, array<string, mixed>> One entry per affected post/comment, with 'saved' and 'error'.
	 */
	public function apply( array $link_ids, string $op, string $new_url = '' ): array {
		return $this->run( $link_ids, $op, $new_url, true );
	}

	/**
	 * Shared logic for plan() and apply().
	 *
	 * @param int[]  $link_ids Link IDs.
	 * @param string $op       Operation.
	 * @param string $new_url  New URL.
	 * @param bool   $save     Save changes.
	 * @return array<int, array<string, mixed>>
	 */
	private function run( array $link_ids, string $op, string $new_url, bool $save ): array {
		$by_source = array(); // "type:id" => list of [target, editor op, new url].
		$notes     = array();

		foreach ( array_slice( array_unique( array_map( 'intval', $link_ids ) ), 0, self::MAX_LINKS ) as $link_id ) {
			$link = $this->links->find( $link_id );
			if ( null === $link ) {
				continue;
			}
			$step = $this->step_for( $link, $op, $new_url );
			if ( null === $step ) {
				$notes[] = array(
					'link'  => $link,
					'error' => self::OP_FINAL === $op ? 'no_final_url' : 'invalid_url',
				);
				continue;
			}
			foreach ( $this->instances->sources_for_link( $link_id ) as $source ) {
				$key                 = $source['source_type'] . ':' . $source['source_id'];
				$by_source[ $key ][] = array_merge( $step, array( 'link' => $link ) );
			}
		}

		$results = array();
		foreach ( $by_source as $key => $steps ) {
			list( $type, $id ) = explode( ':', $key );
			$results[]         = $this->process_source( $type, (int) $id, $steps, $save );
		}

		if ( $save && array() !== $results ) {
			$this->links->delete_orphans();
		}

		return array_merge( $results, $notes );
	}

	/**
	 * Editor step for a link, or null when the operation is not possible.
	 *
	 * @param array<string, mixed> $link    Link row.
	 * @param string               $op      Operation.
	 * @param string               $new_url New URL.
	 * @return array{target:string, op:string, new_url:string}|null
	 */
	private function step_for( array $link, string $op, string $new_url ): ?array {
		$target = (string) $link['url'];
		switch ( $op ) {
			case self::OP_UNLINK:
				return array(
					'target'  => $target,
					'op'      => ContentEditor::UNLINK,
					'new_url' => '',
				);
			case self::OP_FINAL:
				$final = (string) ( $link['final_url'] ?? '' );
				if ( '' === $final || $final === $target ) {
					return null;
				}
				return array(
					'target'  => $target,
					'op'      => ContentEditor::REPLACE,
					'new_url' => $final,
				);
			case self::OP_REPLACE:
				$clean = self::sanitize_new_url( $new_url );
				if ( null === $clean ) {
					return null;
				}
				return array(
					'target'  => $target,
					'op'      => ContentEditor::REPLACE,
					'new_url' => $clean,
				);
		}
		return null;
	}

	/**
	 * Applies all steps to one post or comment.
	 *
	 * @param string                           $type  Source type.
	 * @param int                              $id    Object ID.
	 * @param array<int, array<string, mixed>> $steps Steps.
	 * @param bool                             $save  Save.
	 * @return array<string, mixed>
	 */
	private function process_source( string $type, int $id, array $steps, bool $save ): array {
		$entry = array(
			'source_type' => $type,
			'source_id'   => $id,
			'title'       => '',
			'edit_url'    => '',
			'changed'     => 0,
			'skipped'     => array(),
			'before'      => '',
			'after'       => '',
			'saved'       => false,
			'error'       => null,
			'links'       => array_map(
				static function ( array $step ): string {
					return (string) $step['link']['url'];
				},
				$steps
			),
		);

		$loaded = $this->load( $type, $id );
		if ( null === $loaded ) {
			$entry['error'] = 'missing';
			return $entry;
		}
		$entry['title']    = $loaded['title'];
		$entry['edit_url'] = $loaded['edit_url'];

		$html = $loaded['html'];
		foreach ( $steps as $step ) {
			$result            = $this->editor->transform( $html, $loaded['base'], $step['target'], $step['op'], $step['new_url'] );
			$html              = $result['html'];
			$entry['changed'] += $result['changed'];
			$entry['skipped']  = array_merge( $entry['skipped'], $result['skipped'] );
		}
		$entry['skipped'] = array_values( array_unique( $entry['skipped'] ) );

		list( $entry['before'], $entry['after'] ) = self::diff_snippet( $loaded['html'], $html );

		if ( ! $save || 0 === $entry['changed'] ) {
			return $entry;
		}

		$error = $this->store( $type, $id, $html, $loaded['version'] );
		if ( null !== $error ) {
			$entry['error'] = $error;
			return $entry;
		}

		$entry['saved'] = true;
		$this->indexer->index_source( $type, $id );
		return $entry;
	}

	/**
	 * Reads content of a post or comment for editing.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 * @return array{html:string, base:string, title:string, edit_url:string, version:string}|null
	 */
	private function load( string $type, int $id ): ?array {
		$source = $this->indexer->source( $type );
		return null === $source ? null : $source->load( $id );
	}

	/**
	 * Saves new content, unless it was changed since it was read.
	 *
	 * @param string $type    Source type.
	 * @param int    $id      Object ID.
	 * @param string $html    New content.
	 * @param string $version Version marker read by load().
	 * @return string|null Error code, or null on success.
	 */
	private function store( string $type, int $id, string $html, string $version ): ?string {
		$source = $this->indexer->source( $type );
		if ( null === $source ) {
			return 'missing';
		}
		// KSES must not run here: for users without unfiltered_html (e.g. multisite
		// admins) it would strip iframes or scripts that the author put in the post.
		// Only the URL is changed, and the new URL is validated above.
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		try {
			return $source->save( $id, $html, $version );
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Short before/after excerpts around the changed part.
	 *
	 * @param string $before Old HTML.
	 * @param string $after  New HTML.
	 * @return array{0:string, 1:string}
	 */
	public static function diff_snippet( string $before, string $after ): array {
		if ( $before === $after ) {
			return array( '', '' );
		}
		$max_prefix = min( strlen( $before ), strlen( $after ) );
		$start      = 0;
		while ( $start < $max_prefix && $before[ $start ] === $after[ $start ] ) {
			++$start;
		}
		$end_b = strlen( $before );
		$end_a = strlen( $after );
		while ( $end_b > $start && $end_a > $start && $before[ $end_b - 1 ] === $after[ $end_a - 1 ] ) {
			--$end_b;
			--$end_a;
		}

		$context = 60;
		$from    = max( 0, $start - $context );
		$cut     = static function ( string $html, int $from, int $to ) use ( $context ): string {
			$to = min( strlen( $html ), $to + $context );
			// mb_strcut() cuts by bytes but never inside a multibyte character.
			$snippet = mb_strcut( $html, $from, $to - $from, 'UTF-8' );
			if ( strlen( $snippet ) > 600 ) {
				$snippet = mb_strcut( $snippet, 0, 300, 'UTF-8' ) . ' … ' . mb_strcut( $snippet, strlen( $snippet ) - 300, null, 'UTF-8' );
			}
			return ( $from > 0 ? '…' : '' ) . $snippet . ( $to < strlen( $html ) ? '…' : '' );
		};

		return array( $cut( $before, $from, $end_b ), $cut( $after, $from, $end_a ) );
	}
}
