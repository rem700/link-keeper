<?php
/**
 * Compiles languages/*.po into .mo files (no gettext tools needed).
 *
 * Usage: php bin/make-mo.php
 *
 * @package LinkKeeper
 */

// phpcs:ignoreFile -- developer tool, not part of the plugin.

if ( 'cli' !== PHP_SAPI ) {
	exit; // Command line only; never run through the web server.
}

/**
 * Reads a .po file.
 *
 * @return array<string, string> key (ctx\4id or id\0plural) => translation (plural forms joined by \0).
 */
function lk_read_po( string $path ): array {
	$entries = array();
	$cur     = array();
	$field   = null;
	$flush   = static function () use ( &$cur, &$entries ) {
		if ( isset( $cur['msgid'] ) ) {
			$key = $cur['msgid'];
			if ( isset( $cur['msgid_plural'] ) ) {
				$key .= "\0" . $cur['msgid_plural'];
			}
			if ( isset( $cur['msgctxt'] ) ) {
				$key = $cur['msgctxt'] . "\4" . $key;
			}
			if ( isset( $cur['msgstr'] ) ) {
				$value = $cur['msgstr'];
			} else {
				ksort( $cur['plural'] );
				$value = implode( "\0", $cur['plural'] ?? array() );
			}
			if ( '' !== str_replace( "\0", '', $value ) ) {
				$entries[ $key ] = $value;
			}
		}
		$cur = array();
	};
	$unquote = static function ( string $s ): string {
		return stripcslashes( substr( $s, 1, -1 ) );
	};

	foreach ( file( $path, FILE_IGNORE_NEW_LINES ) as $line ) {
		$line = trim( $line );
		if ( '' === $line || '#' === $line[0] ) {
			continue;
		}
		if ( preg_match( '/^(msgctxt|msgid_plural|msgid|msgstr)(?:\[(\d+)\])?\s+(".*")$/', $line, $m ) ) {
			if ( 'msgctxt' === $m[1] || ( 'msgid' === $m[1] && isset( $cur['msgid'] ) ) ) {
				if ( isset( $cur['msgid'] ) ) {
					$flush();
				}
			}
			if ( '' !== $m[2] ) {
				$field                         = array( 'plural', (int) $m[2] );
				$cur['plural'][ (int) $m[2] ] = $unquote( $m[3] );
			} else {
				$field         = $m[1];
				$cur[ $m[1] ] = $unquote( $m[3] );
			}
			continue;
		}
		if ( '"' === $line[0] && null !== $field ) {
			if ( is_array( $field ) ) {
				$cur['plural'][ $field[1] ] .= $unquote( $line );
			} else {
				$cur[ $field ] .= $unquote( $line );
			}
		}
	}
	$flush();
	return $entries;
}

/**
 * Writes a .mo file.
 *
 * @param array<string, string> $entries Entries including the header ("" key).
 */
function lk_write_mo( string $path, array $entries ): void {
	ksort( $entries, SORT_STRING );
	$n        = count( $entries );
	$ids      = '';
	$strs     = '';
	$id_tab   = array();
	$str_tab  = array();
	foreach ( $entries as $id => $str ) {
		$id_tab[]  = array( strlen( (string) $id ), strlen( $ids ) );
		$ids      .= $id . "\0";
		$str_tab[] = array( strlen( $str ), strlen( $strs ) );
		$strs     .= $str . "\0";
	}
	$ids_start  = 28 + 16 * $n;
	$strs_start = $ids_start + strlen( $ids );
	$out        = pack( 'V7', 0x950412de, 0, $n, 28, 28 + 8 * $n, 0, $ids_start + strlen( $ids ) + strlen( $strs ) );
	foreach ( $id_tab as $e ) {
		$out .= pack( 'V2', $e[0], $ids_start + $e[1] );
	}
	foreach ( $str_tab as $e ) {
		$out .= pack( 'V2', $e[0], $strs_start + $e[1] );
	}
	file_put_contents( $path, $out . $ids . $strs );
}

$dir = dirname( __DIR__ ) . '/languages';
foreach ( glob( $dir . '/*.po' ) as $po ) {
	$entries = lk_read_po( $po );
	lk_write_mo( substr( $po, 0, -3 ) . '.mo', $entries );
	echo basename( $po ) . ': ' . ( count( $entries ) - 1 ) . " translations\n";
}
