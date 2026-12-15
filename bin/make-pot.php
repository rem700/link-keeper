<?php
/**
 * Builds languages/link-keeper.pot from the plugin sources (no WP-CLI needed).
 *
 * Usage: php bin/make-pot.php
 *
 * @package LinkKeeper
 */

// phpcs:ignoreFile -- developer tool, not part of the plugin.

if ( 'cli' !== PHP_SAPI ) {
	exit; // Command line only; never run through the web server.
}

$root    = dirname( __DIR__ );
$domain  = 'link-keeper';
$funcs   = array(
	'__'         => array( 's' ),
	'_e'         => array( 's' ),
	'esc_html__' => array( 's' ),
	'esc_html_e' => array( 's' ),
	'esc_attr__' => array( 's' ),
	'esc_attr_e' => array( 's' ),
	'_x'         => array( 's', 'c' ),
	'esc_html_x' => array( 's', 'c' ),
	'esc_attr_x' => array( 's', 'c' ),
	'_n'         => array( 's', 'p', null ),
	'_nx'        => array( 's', 'p', null, 'c' ),
);
$files = array( $root . '/link-keeper.php' );
$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src' ) );
foreach ( $it as $file ) {
	if ( $file->isFile() && 'php' === $file->getExtension() ) {
		$files[] = $file->getPathname();
	}
}
sort( $files );

$entries = array(); // key => [msgid, plural, context, refs[], comments[]].

foreach ( $files as $path ) {
	$rel     = ltrim( substr( $path, strlen( $root ) ), '/' );
	$tokens  = token_get_all( (string) file_get_contents( $path ) );
	$comment = null;
	$count   = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( is_array( $t ) && T_COMMENT === $t[0] && false !== stripos( $t[1], 'translators:' ) ) {
			$comment = trim( preg_replace( '~^/\*+|\*+/$|^//~', '', $t[1] ) );
			$comment = trim( preg_replace( '~\s+~', ' ', $comment ) );
			continue;
		}
		if ( ! is_array( $t ) || T_STRING !== $t[0] || ! isset( $funcs[ $t[1] ] ) ) {
			continue;
		}
		$j = $i + 1;
		while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			++$j;
		}
		if ( '(' !== $tokens[ $j ] ) {
			continue;
		}
		// Collect top-level arguments.
		$args  = array( array() );
		$depth = 0;
		for ( $k = $j + 1; $k < $count; $k++ ) {
			$tk = $tokens[ $k ];
			if ( '(' === $tk || '[' === $tk ) {
				++$depth;
			} elseif ( ')' === $tk || ']' === $tk ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
			} elseif ( ',' === $tk && 0 === $depth ) {
				$args[] = array();
				continue;
			}
			if ( is_array( $tk ) && in_array( $tk[0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
				continue;
			}
			$args[ count( $args ) - 1 ][] = $tk;
		}
		$values = array();
		foreach ( $args as $arg ) {
			$values[] = ( 1 === count( $arg ) && is_array( $arg[0] ) && T_CONSTANT_ENCAPSED_STRING === $arg[0][0] ) ? eval( 'return ' . $arg[0][1] . ';' ) : null;
		}
		$spec = $funcs[ $t[1] ];
		$dom  = $values[ count( $spec ) ] ?? null;
		if ( $domain !== $dom ) {
			echo "Skipped (domain) in $rel:{$t[2]}\n";
			$comment = null;
			continue;
		}
		$msg = array(
			's' => null,
			'p' => null,
			'c' => null,
		);
		foreach ( $spec as $n => $key ) {
			if ( null !== $key ) {
				$msg[ $key ] = $values[ $n ];
			}
		}
		if ( null === $msg['s'] ) {
			echo "Non-literal string in $rel:{$t[2]}\n";
			continue;
		}
		$key = ( $msg['c'] ?? '' ) . "\4" . $msg['s'];
		if ( ! isset( $entries[ $key ] ) ) {
			$entries[ $key ] = array(
				's'        => $msg['s'],
				'p'        => $msg['p'],
				'c'        => $msg['c'],
				'refs'     => array(),
				'comments' => array(),
			);
		}
		$entries[ $key ]['refs'][] = $rel . ':' . $t[2];
		if ( null !== $comment ) {
			$entries[ $key ]['comments'][ $comment ] = true;
			$comment                                = null;
		}
	}
}

// Plugin header strings.
$header = (string) file_get_contents( $root . '/link-keeper.php' );
foreach ( array( 'Plugin Name', 'Description' ) as $field ) {
	if ( preg_match( '~^[ \t/*#@]*' . $field . ':\s*(.+)$~mi', $header, $m ) ) {
		$s = trim( $m[1] );
		$entries[ "\4" . $s ]['s']          = $s;
		$entries[ "\4" . $s ]['p']          = null;
		$entries[ "\4" . $s ]['c']          = null;
		$entries[ "\4" . $s ]['refs'][]     = 'link-keeper.php';
		$entries[ "\4" . $s ]['comments'][ $field . ' of the plugin' ] = true;
	}
}

function lk_po_string( string $s ): string {
	$s = addcslashes( $s, "\\\"\t" );
	$s = str_replace( "\n", '\n', $s );
	return '"' . $s . '"';
}

preg_match( '~Version:\s*(\S+)~', $header, $vm );
$out  = "# Copyright (C) " . gmdate( 'Y' ) . " Link Keeper\n";
$out .= "# This file is distributed under the GPL-2.0-or-later.\n";
$out .= "msgid \"\"\nmsgstr \"\"\n";
$out .= "\"Project-Id-Version: Link Keeper " . ( $vm[1] ?? '' ) . "\\n\"\n";
$out .= "\"Report-Msgid-Bugs-To: https://wordpress.org/support/plugin/link-keeper\\n\"\n";
$out .= "\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n";
$out .= "\"X-Domain: link-keeper\\n\"\n";

foreach ( $entries as $e ) {
	$out .= "\n";
	foreach ( array_keys( $e['comments'] ) as $c ) {
		$out .= '#. ' . $c . "\n";
	}
	$out .= '#: ' . implode( ' ', array_unique( $e['refs'] ) ) . "\n";
	if ( preg_match( '~%(\d\$)?[sdf]~', $e['s'] . ( $e['p'] ?? '' ) ) ) {
		$out .= "#, php-format\n";
	}
	if ( null !== $e['c'] ) {
		$out .= 'msgctxt ' . lk_po_string( $e['c'] ) . "\n";
	}
	$out .= 'msgid ' . lk_po_string( $e['s'] ) . "\n";
	if ( null !== $e['p'] ) {
		$out .= 'msgid_plural ' . lk_po_string( $e['p'] ) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n";
	} else {
		$out .= "msgstr \"\"\n";
	}
}

file_put_contents( $root . '/languages/link-keeper.pot', $out );
echo count( $entries ) . " strings written to languages/link-keeper.pot\n";
