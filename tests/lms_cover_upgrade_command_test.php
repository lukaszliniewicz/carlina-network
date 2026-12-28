<?php

declare(strict_types=1);

/**
 * `wp iarf-lms covers upgrade`, run on the plugin's own command class.
 *
 * Only the WordPress, WP-CLI and Free Library boundary is stubbed. The course rows have the
 * columns the import writes (library_item_id, image_url). The Library item rows have the
 * columns the command reads (id, thumbnail_path, og_image_path, visibility). The URL stub
 * follows free_library_get_local_file_url() in free-library/includes/free-library-helpers.php
 * (243-257). The token route, free_library_get_item_cover_url() (312), is stubbed only to
 * record that a dry run never reaches it.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-cover-upgrade-command.php';

$GLOBALS['cover_fx'] = array(
	'courses'     => array(
		array( 'id' => 1, 'library_item_id' => 10, 'image_url' => 'https://site.test/uploads/cover-thumb-10.webp' ),
		array( 'id' => 2, 'library_item_id' => 11, 'image_url' => 'https://site.test/uploads/cover-og-11.webp' ),
		array( 'id' => 3, 'library_item_id' => 12, 'image_url' => 'https://site.test/uploads/cover-thumb-12.webp' ),
		array( 'id' => 4, 'library_item_id' => 13, 'image_url' => 'https://example.test/own-picture.jpg' ),
		array( 'id' => 5, 'library_item_id' => 99, 'image_url' => 'https://site.test/uploads/cover-thumb-99.webp' ),
		array( 'id' => 6, 'library_item_id' => 14, 'image_url' => 'https://site.test/uploads/cover-thumb-14.webp' ),
	),
	'items'       => array(
		array( 'id' => 10, 'thumbnail_path' => 'cover-thumb-10.webp', 'og_image_path' => 'cover-og-10.webp', 'visibility' => 'public' ),
		array( 'id' => 11, 'thumbnail_path' => 'cover-thumb-11.webp', 'og_image_path' => 'cover-og-11.webp', 'visibility' => 'public' ),
		array( 'id' => 12, 'thumbnail_path' => 'cover-thumb-12.webp', 'og_image_path' => '', 'visibility' => 'public' ),
		array( 'id' => 13, 'thumbnail_path' => 'cover-thumb-13.webp', 'og_image_path' => 'cover-og-13.webp', 'visibility' => 'public' ),
		array( 'id' => 14, 'thumbnail_path' => 'cover-thumb-14.webp', 'og_image_path' => 'cover-og-14.webp', 'visibility' => 'private' ),
	),
	'lines'       => array(),
	'success'     => array(),
	'token_calls' => array(),
);

final class WP_CLI {
	public static function line( string $message ): void {
		$GLOBALS['cover_fx']['lines'][] = $message;
	}

	public static function success( string $message ): void {
		$GLOBALS['cover_fx']['success'][] = $message;
	}

	public static function error( string $message ): void {
		throw new RuntimeException( $message );
	}
}

final class Cover_Upgrade_Test_DB {
	public string $prefix = 'wp_';
	/** @var array<int, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> */
	public array $updates = array();

	public function get_results( string $query, $output = ARRAY_A ) {
		if ( str_contains( $query, 'iarf_lms_courses' ) ) {
			return $GLOBALS['cover_fx']['courses'];
		}
		return array_map( static fn( array $row ): object => (object) $row, $GLOBALS['cover_fx']['items'] );
	}

	public function update( string $table, array $data, array $where ) {
		$this->updates[] = array( $table, $data, $where );
		return 1;
	}
}

final class Free_Library_Database {
	public static function instance(): self {
		return new self();
	}

	public function get_table_name( string $name ): string {
		return 'wp_free_library_' . $name;
	}
}

/** Mirrors free_library_get_local_file_url(): an uploads address, empty for an empty reference. */
function free_library_get_local_file_url( $relative_path ): string {
	if ( empty( $relative_path ) || ! is_string( $relative_path ) ) {
		return '';
	}
	return 'https://site.test/uploads/' . ltrim( $relative_path, '/' );
}

/** The token route. A dry run must never reach it, because each call mints a capability. */
function free_library_get_item_cover_url( $item, $profile = 'thumbnail', $share_token = '' ): string {
	$GLOBALS['cover_fx']['token_calls'][] = (int) $item->id;
	return 'https://site.test/wp-json/free-library/v1/media/items/' . (int) $item->id . '/cover/' . $profile . '?media_cap=token';
}

function wp_json_encode( $value, int $flags = 0 ) {
	return json_encode( $value, $flags );
}

$failures = array();
$check    = static function ( bool $ok, string $message ) use ( &$failures ): void {
	if ( ! $ok ) {
		$failures[] = $message;
	}
};

$GLOBALS['wpdb'] = new Cover_Upgrade_Test_DB();
( new IARF_LMS_Cover_Upgrade_Command() )->upgrade( array(), array() );
$report = json_decode( (string) $GLOBALS['cover_fx']['lines'][0], true );
$check( is_array( $report ) && 6 === $report['courses'] && 2 === $report['thumbnail'] && 1 === $report['upgradable'] && 1 === $report['no_library'] && 0 === $report['updated'], 'the dry run did not count the thumbnail courses that the Library can upgrade' );
$check( array() === $GLOBALS['wpdb']->updates, 'the dry run changed a course picture' );
$check( array() === $GLOBALS['cover_fx']['token_calls'], 'the dry run asked the Library for access tokens' );

$GLOBALS['cover_fx']['lines'] = array();
$GLOBALS['wpdb']              = new Cover_Upgrade_Test_DB();
( new IARF_LMS_Cover_Upgrade_Command() )->upgrade( array(), array( 'apply' => true ) );
$applied = json_decode( (string) $GLOBALS['cover_fx']['lines'][0], true );
$check( is_array( $applied ) && 1 === $applied['updated'], 'the apply run did not report the one course it changed' );
$cover_updates = $GLOBALS['wpdb']->updates;
$cover_stamp   = $cover_updates[0][1]['updated_at'] ?? null;
unset( $cover_updates[0][1]['updated_at'] );
$check(
	array( array( 'wp_iarf_lms_courses', array( 'image_url' => 'https://site.test/uploads/cover-og-10.webp' ), array( 'id' => 1 ) ) ) === $cover_updates
	&& is_string( $cover_stamp ) && abs( strtotime( $cover_stamp . ' UTC' ) - time() ) <= 120,
	'the apply run did not replace only the thumbnail picture of course 1 with the full cover, stamped in UTC'
);

if ( $failures ) {
	fwrite( STDERR, "LMS cover upgrade command failed:\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}

echo "LMS cover upgrade command passed (5 checks).\n";
