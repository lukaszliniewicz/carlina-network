<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'MB_IN_BYTES', 1048576 );

$GLOBALS['activity_attachment_names_meta'] = [];
$GLOBALS['activity_attachment_names_post_meta'] = [];

function add_action( ...$args ): void { unset( $args ); }
function add_filter( ...$args ): void { unset( $args ); }
function attachment_url_to_postid( $url ): int { return str_contains( (string) $url, '/101/' ) ? 101 : 0; }
function get_post_type( $attachment_id ): string { return in_array( (int) $attachment_id, [ 101, 102 ], true ) ? 'attachment' : ''; }
function get_post( $attachment_id ): ?object {
    $attachment_id = (int) $attachment_id;
    if ( ! in_array( $attachment_id, [ 101, 102 ], true ) ) return null;
    return (object) [
        'ID'          => $attachment_id,
        'post_type'   => 'attachment',
        'post_author' => 7,
        'post_title'  => 102 === $attachment_id ? 'Staging file' : 'Registry file',
        'post_excerpt' => '',
    ];
}
function get_post_meta( $attachment_id, $key, $single = false ) {
    unset( $single );
    return $GLOBALS['activity_attachment_names_post_meta'][ (int) $attachment_id ][ $key ] ?? '';
}
function update_post_meta( $attachment_id, $key, $value ): bool {
    $GLOBALS['activity_attachment_names_post_meta'][ (int) $attachment_id ][ $key ] = $value;
    return true;
}
function delete_post_meta( $attachment_id, $key ): bool {
    unset( $GLOBALS['activity_attachment_names_post_meta'][ (int) $attachment_id ][ $key ] );
    return true;
}
function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    unset( $single );
    return $GLOBALS['activity_attachment_names_meta'][ (int) $activity_id ][ $key ] ?? '';
}
function bp_activity_update_meta( $activity_id, $key, $value ): bool {
    $GLOBALS['activity_attachment_names_meta'][ (int) $activity_id ][ $key ] = $value;
    return true;
}
function bp_activity_delete_meta( $activity_id, $key ): bool {
    unset( $GLOBALS['activity_attachment_names_meta'][ (int) $activity_id ][ $key ] );
    return true;
}
function get_attached_file( $attachment_id ): string {
    return 101 === (int) $attachment_id ? '/tmp/staging-file.pdf' : '/tmp/fallback-file.pdf';
}
function wp_basename( $path ): string { return basename( (string) $path ); }
function wp_get_attachment_url( $attachment_id ): string { return 'https://example.test/uploads/' . (int) $attachment_id . '.pdf'; }
function get_post_mime_type( $attachment_id ): string { return 'application/pdf'; }
function wp_attachment_is_image( $attachment_id ): bool { unset( $attachment_id ); return false; }
function esc_url_raw( $url ): string { return (string) $url; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ) ?? ''; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0 ): string { return (string) json_encode( $value, (int) $flags ); }

final class IARF_Media_Registry {
    public static function get_object_by_attachment_id( int $attachment_id ): array {
        return 101 === $attachment_id ? [ 'original_name' => 'meeting-agenda.pdf' ] : [ 'original_name' => '' ];
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-uploads.php';

function activity_attachment_names_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Activity attachment names test failed: {$message}\n" );
        exit( 1 );
    }
}

$canonical = iarf_prepare_activity_attachment( 101 );
$fallback = iarf_prepare_activity_attachment( 102 );
activity_attachment_names_assert( 'meeting-agenda.pdf' === $canonical['name'], 'registry original_name must win over staging basename' );
activity_attachment_names_assert( 'meeting-agenda.pdf' === $canonical['filename'], 'filename must expose the canonical registry name' );
activity_attachment_names_assert( 'fallback-file.pdf' === $fallback['name'], 'basename must remain the fallback name' );

iarf_set_activity_attachments( 10, [ 101 ], [ [ 'attachment_id' => 101, 'name' => 'Agenda for members' ] ] );
$labeled = iarf_get_activity_attachments( 10 );
activity_attachment_names_assert( 'Agenda for members' === $labeled[0]['name'], 'an activity label must overlay the canonical display name' );
activity_attachment_names_assert( 'meeting-agenda.pdf' === $labeled[0]['filename'], 'an activity label must not replace filename' );

// A shared attachment gets independent labels because labels live in activity meta.
iarf_set_activity_attachments( 11, [ 101 ], null );
$shared = iarf_get_activity_attachments( 11 );
activity_attachment_names_assert( 'meeting-agenda.pdf' === $shared[0]['name'], 'a second activity must retain the canonical name' );

// Omitted labels preserve an existing override; blank labels clear it.
iarf_set_activity_attachments( 10, [ 101 ], [ [ 'attachment_id' => 101 ] ] );
activity_attachment_names_assert( 'Agenda for members' === iarf_get_activity_attachments( 10 )[0]['name'], 'omitted name must preserve an existing label' );
iarf_set_activity_attachments( 10, [ 101 ], [ [ 'id' => 101, 'name' => '   ' ] ] );
activity_attachment_names_assert( 'meeting-agenda.pdf' === iarf_get_activity_attachments( 10 )[0]['name'], 'blank name must clear an existing label' );

// URL resolution and non-string names are handled defensively.
iarf_set_activity_attachments( 10, [ 101 ], [ [ 'url' => 'https://example.test/iarf/v1/media/101/file', 'name' => 'URL label' ] ] );
activity_attachment_names_assert( 'URL label' === iarf_get_activity_attachments( 10 )[0]['name'], 'URL attachment references must resolve through the existing resolver' );
iarf_set_activity_attachments( 10, [ 101 ], [ [ 'attachment_id' => 101, 'name' => [ 'invalid' ] ] ] );
activity_attachment_names_assert( 'URL label' === iarf_get_activity_attachments( 10 )[0]['name'], 'non-string labels must be ignored without changing an existing label' );

// Removed IDs are pruned, and raw entries cannot label an ID absent from the validated set.
iarf_set_activity_attachments( 10, [ 101, 102 ], [
    [ 'attachment_id' => 101, 'name' => 'Keep this' ],
    [ 'attachment_id' => 102, 'name' => 'Remove this' ],
] );
iarf_set_activity_attachments( 10, [ 101 ], null );
$pruned = bp_activity_get_meta( 10, IARF_ACTIVITY_ATTACHMENT_NAMES_META, true );
activity_attachment_names_assert( isset( $pruned[101] ) && ! isset( $pruned[102] ), 'removed attachment labels must be pruned' );
iarf_set_activity_attachments( 10, [ 101 ], [ [ 'attachment_id' => 102, 'name' => 'Unvalidated' ] ] );
$filtered = bp_activity_get_meta( 10, IARF_ACTIVITY_ATTACHMENT_NAMES_META, true );
activity_attachment_names_assert( ! isset( $filtered[102] ), 'unvalidated raw IDs must not gain labels' );

echo "Activity attachment names test passed.\n";
