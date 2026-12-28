<?php
/**
 * Tables on a long-lived site can have different collations: WordPress's own from its first
 * version, a plugin's from a later one. The database refuses to compare text between them, so a
 * query that joins or matches two tables on a text column has to compare as BINARY or name a
 * collation. A new installation has one collation throughout and does not show the fault.
 */
declare(strict_types=1);

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
$text_column = '(?:\w+|\{\$\w+(?:->\w+)?\})\.(?:user_email|email|user_login|user_nicename|slug|token|meta_key|meta_value|item_key)\b';
$comparison = '/(?:LOWER\(\s*)?' . $text_column . '\s*\)?\s*(?:=|<>|!=)\s*(?:LOWER\(\s*)?' . $text_column . '/';

$found = [];
$files = 0;
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	if ( 'php' !== $file->getExtension() || preg_match( '#/(?:node_modules|vendor)/#', $file->getPathname() ) ) {
		continue;
	}
	++$files;
	foreach ( file( $file->getPathname() ) as $number => $line ) {
		if ( preg_match( $comparison, $line ) && ! preg_match( '/\b(?:BINARY|COLLATE)\b/', $line ) ) {
			$found[] = substr( $file->getPathname(), strlen( $root ) + 1 ) . ':' . ( $number + 1 ) . ' ' . trim( $line );
		}
	}
}

if ( ! preg_match( $comparison, 'n.email = u.user_email' ) || ! preg_match( $comparison, 'ON LOWER(u.user_email) = LOWER(s.email)' ) || $files < 100 ) {
	fwrite( STDERR, "The check does not recognise a comparison, or did not find the plugin's files.\n" );
	exit( 1 );
}
if ( $found ) {
	fwrite( STDERR, "Text columns of two tables are compared without BINARY or COLLATE:\n- " . implode( "\n- ", $found ) . "\n" );
	exit( 1 );
}
echo "Cross-table text comparison test passed ({$files} files).\n";
