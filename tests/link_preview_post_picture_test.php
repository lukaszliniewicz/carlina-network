<?php

declare(strict_types=1);

// The picture of a link preview once a post carries it: the reference, the pending mark, the clean-up and the release
// when the card is edited out or the post is deleted. The real upload, bridge and access code run. WordPress,
// BuddyPress and the registry table are stand-ins.

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

const LP_AUTHOR = 7;
const LP_READER = 9;
const LP_COPY = 7001;
const LP_LOOSE_OLD = 7002;
const LP_LOOSE_NEW = 7003;

$GLOBALS['lp_hooks'] = [];
$GLOBALS['lp_attachments'] = [];
$GLOBALS['lp_post_meta'] = [];
$GLOBALS['lp_bp_meta'] = [];
$GLOBALS['lp_activities'] = [];
$GLOBALS['lp_current_user'] = 0;

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['lp_hooks'][ $hook ][] = [ 'priority' => $priority, 'callback' => $callback, 'accepted' => $accepted_args ];
    return true;
}
function add_filter( ...$args ): bool { unset( $args ); return true; }
function apply_filters( string $hook, $value, ...$args ) { unset( $hook, $args ); return $value; }
function do_action( string $hook, ...$args ): void {
    $callbacks = $GLOBALS['lp_hooks'][ $hook ] ?? [];
    usort( $callbacks, static fn( array $a, array $b ): int => $a['priority'] <=> $b['priority'] );
    foreach ( $callbacks as $entry ) {
        $entry['callback']( ...array_slice( $args, 0, $entry['accepted'] ) );
    }
}
function __( string $text, string $domain = 'default' ): string { unset( $domain ); return $text; }
function esc_url_raw( $url ): string { return (string) $url; }
function sanitize_key( $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) ?? ''; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, int $flags = 0 ): string { return (string) json_encode( $value, $flags ); }
function wp_parse_url( $url, int $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_basename( $path ): string { return basename( (string) $path ); }
function attachment_url_to_postid( $url ): int { unset( $url ); return 0; }
function get_current_user_id(): int { return (int) $GLOBALS['lp_current_user']; }
function user_can( $user_id, $capability ): bool { unset( $user_id, $capability ); return false; }

class WP_Error {
    public function __construct( private string $code = '', private string $message = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

function get_post( $attachment_id ) {
    $record = $GLOBALS['lp_attachments'][ (int) $attachment_id ] ?? null;
    if ( null === $record || $record['deleted'] ) {
        return null;
    }
    return (object) [ 'ID' => (int) $attachment_id, 'post_type' => 'attachment', 'post_author' => $record['author'], 'post_status' => 'inherit' ];
}
function get_post_type( $post_id ): string { return get_post( $post_id ) ? 'attachment' : ''; }
function get_post_field( string $field, $post_id ): string {
    $post = get_post( $post_id );
    return $post && 'post_author' === $field ? (string) $post->post_author : '';
}
function get_post_mime_type( $attachment_id ): string { return (string) ( $GLOBALS['lp_attachments'][ (int) $attachment_id ]['mime'] ?? '' ); }
function wp_attachment_is_image( $attachment_id ): bool { return str_starts_with( get_post_mime_type( $attachment_id ), 'image/' ); }
function get_attached_file( $attachment_id ): string { return (string) ( $GLOBALS['lp_attachments'][ (int) $attachment_id ]['file'] ?? '' ); }
function wp_get_attachment_url( $attachment_id ): string { return 'https://uploads.example.test/' . (int) $attachment_id . '.png'; }
function get_post_meta( $post_id, $key, $single = false ) {
    unset( $single );
    return $GLOBALS['lp_post_meta'][ (int) $post_id ][ $key ] ?? '';
}
function update_post_meta( $post_id, $key, $value ): bool {
    // WordPress keeps an array as an array, as it serialises it in the database, and a scalar as its string.
    $GLOBALS['lp_post_meta'][ (int) $post_id ][ $key ] = is_array( $value ) ? $value : (string) $value;
    return true;
}
function delete_post_meta( $post_id, $key, $value = '' ): bool {
    unset( $value, $GLOBALS['lp_post_meta'][ (int) $post_id ][ $key ] );
    return true;
}

// The clean-up asks for pending attachments older than a day, numerically. Any other clause would be a gap in this stand-in.
function get_posts( array $args = [] ): array {
    $ids = [];
    foreach ( $GLOBALS['lp_attachments'] as $attachment_id => $record ) {
        if ( $record['deleted'] || 'attachment' !== ( $args['post_type'] ?? '' ) ) {
            continue;
        }
        $matches = true;
        foreach ( $args['meta_query'] ?? [] as $clause ) {
            if ( '<' !== ( $clause['compare'] ?? '' ) || 'NUMERIC' !== ( $clause['type'] ?? '' ) ) {
                throw new LogicException( 'The stand-in answers only the numeric "<" clause that the clean-up uses.' );
            }
            $value = get_post_meta( $attachment_id, $clause['key'], true );
            $matches = $matches && '' !== $value && (float) $value < (float) $clause['value'];
        }
        if ( $matches ) {
            $ids[] = (int) $attachment_id;
        }
    }
    return array_slice( $ids, 0, (int) ( $args['posts_per_page'] ?? 10 ) );
}

function wp_delete_attachment( $attachment_id, $force_delete = false ) {
    unset( $force_delete );
    $id = (int) $attachment_id;
    if ( ! isset( $GLOBALS['lp_attachments'][ $id ] ) ) {
        return false;
    }
    $GLOBALS['lp_attachments'][ $id ]['deleted'] = true;
    return (object) [ 'ID' => $id ];
}

function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    unset( $single );
    return $GLOBALS['lp_bp_meta'][ (int) $activity_id ][ $key ] ?? '';
}
function bp_activity_update_meta( $activity_id, $key, $value ): bool {
    $GLOBALS['lp_bp_meta'][ (int) $activity_id ][ $key ] = $value;
    return true;
}
function bp_activity_delete_meta( $activity_id, $key, $value = '' ): bool {
    unset( $value, $GLOBALS['lp_bp_meta'][ (int) $activity_id ][ $key ] );
    return true;
}

// A row that is gone leaves the id empty, as BuddyPress leaves it.
class BP_Activity_Activity {
    public $id = 0;
    public $user_id = 0;
    public $type = '';
    public $component = 'activity';
    public $item_id = 0;
    public $content = '';
    public $is_spam = 0;

    public function __construct( $id = 0 ) {
        foreach ( $GLOBALS['lp_activities'][ (int) $id ] ?? [] as $property => $value ) {
            $this->$property = $value;
        }
    }
}

// Stands in for the members-only activity rule: a member may read any stored post.
function iarf_user_can_view_activity( $activity_id, $user_id ): bool {
    return (int) $user_id > 0 && isset( $GLOBALS['lp_activities'][ (int) $activity_id ] );
}

// Stands in for the registry table: objects, and the references that point at them.
final class IARF_Media_Registry {
    public static $objects = [];
    public static $references = [];
    private static $next_reference_id = 1;

    /** The row an upload gets when it is stored. */
    public static function seed_object( int $attachment_id, int $owner_user_id ): array {
        $object = [
            'id'                => count( self::$objects ) + 1,
            'attachment_id'     => $attachment_id,
            'owner_user_id'     => $owner_user_id,
            'policy_generation' => 1,
            'state'             => 'ready',
        ];
        self::$objects[ $object['id'] ] = $object;
        return $object;
    }

    public static function get_object_by_attachment_id( $attachment_id ) {
        foreach ( self::$objects as $object ) {
            if ( (int) $object['attachment_id'] === (int) $attachment_id ) {
                return $object;
            }
        }
        return null;
    }

    public static function get_object( $object_id ) {
        return self::$objects[ (int) $object_id ] ?? null;
    }

    public static function bump_policy_generation( $object_id ): int {
        return ++self::$objects[ (int) $object_id ]['policy_generation'];
    }

    public static function update_object( $object_id, array $fields ): array {
        self::$objects[ (int) $object_id ] = array_merge( self::$objects[ (int) $object_id ], $fields );
        return self::$objects[ (int) $object_id ];
    }

    public static function upsert_reference( $object_id, array $reference ): array {
        $row = [
            'object_id'        => (int) $object_id,
            'reference_type'   => (string) $reference['reference_type'],
            'reference_id'     => (int) $reference['reference_id'],
            'reference_sub_id' => (int) ( $reference['reference_sub_id'] ?? 0 ),
            'role'             => (string) ( $reference['role'] ?? '' ),
            'visibility'       => (string) ( $reference['visibility'] ?? 'user_private' ),
            'owner_user_id'    => (int) ( $reference['owner_user_id'] ?? 0 ),
            'group_id'         => (int) ( $reference['group_id'] ?? 0 ),
        ];
        foreach ( self::$references as $id => $stored ) {
            if ( self::same_slot( $stored, $row ) ) {
                $row['id'] = $id;
                self::$references[ $id ] = $row;
                return $row;
            }
        }
        $row['id'] = self::$next_reference_id++;
        self::$references[ $row['id'] ] = $row;
        return $row;
    }

    public static function get_references( $object_id ): array {
        return array_values( array_filter( self::$references, static fn( array $row ): bool => $row['object_id'] === (int) $object_id ) );
    }

    public static function delete_reference( $reference_id ): bool {
        unset( self::$references[ (int) $reference_id ] );
        return true;
    }

    private static function same_slot( array $stored, array $row ): bool {
        foreach ( [ 'object_id', 'reference_type', 'reference_id', 'reference_sub_id', 'role' ] as $field ) {
            if ( $stored[ $field ] !== $row[ $field ] ) {
                return false;
            }
        }
        return true;
    }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $plugin . '/inc/activity-uploads.php';
require $plugin . '/inc/services/class-media-attachment-bridge.php';
require $plugin . '/inc/services/class-media-access-policy.php';

/** A pending copy, stored the way the upload route stores it. */
function link_post_seed_copy( int $attachment_id, int $author, int $pending_at ): void {
    $GLOBALS['lp_attachments'][ $attachment_id ] = [
        'author'  => $author,
        'mime'    => 'image/png',
        'file'    => '/uploads/iarf-app-media/2026/12/link-preview-' . $attachment_id . '.png',
        'deleted' => false,
    ];
    update_post_meta( $attachment_id, '_iarf_app_media', '1' );
    update_post_meta( $attachment_id, '_wp_attached_file', 'iarf-app-media/2026/12/link-preview-' . $attachment_id . '.png' );
    update_post_meta( $attachment_id, IARF_ACTIVITY_UPLOAD_PENDING_META, $pending_at );
    IARF_Media_Registry::seed_object( $attachment_id, $author );
    iarf_network_update_attachment_media_metadata( $attachment_id, [
        'owner_user_id' => $author,
        'usage'         => 'activity_pending',
        'visibility'    => 'user_private',
        'group_id'      => 0,
        'object_id'     => 0,
    ] );
}

/** The picture as the composer writes it into a link card. */
function link_post_card( int $attachment_id ): string {
    return '<img src="https://uploads.example.test/' . $attachment_id . '.png" alt="" data-iarf-attachment-id="' . $attachment_id . '">';
}

/** Saves a post, or a reply to a post, as BuddyPress does, then runs the after-save hooks. */
function link_post_save( int $activity_id, int $author, string $content, string $type = 'activity_update', int $item_id = 0 ): void {
    $GLOBALS['lp_activities'][ $activity_id ] = [
        'id'        => $activity_id,
        'user_id'   => $author,
        'type'      => $type,
        'component' => 'activity',
        'item_id'   => $item_id,
        'content'   => $content,
        'is_spam'   => 0,
    ];
    do_action( 'bp_activity_after_save', new BP_Activity_Activity( $activity_id ) );
}

/**
 * Deletes a post in BuddyPress's order: the row goes, the after-delete hooks run, then the meta goes. The replies
 * follow the same way, as BuddyPress deletes them with a second delete once the post's own meta has gone.
 */
function link_post_delete( int $activity_id ): void {
    $row = new BP_Activity_Activity( $activity_id );
    $replies = array_keys( array_filter(
        $GLOBALS['lp_activities'],
        static fn( array $activity ): bool => 'activity_comment' === $activity['type'] && (int) $activity['item_id'] === $activity_id
    ) );
    unset( $GLOBALS['lp_activities'][ $activity_id ] );
    do_action( 'bp_activity_after_delete', [ $row ], [] );
    unset( $GLOBALS['lp_bp_meta'][ $activity_id ] );
    foreach ( $replies as $reply_id ) {
        link_post_delete( (int) $reply_id );
    }
}

function link_post_reference_ids( int $object_id, string $type ): array {
    $ids = [];
    foreach ( IARF_Media_Registry::get_references( $object_id ) as $reference ) {
        if ( $type === $reference['reference_type'] ) {
            $ids[] = $reference['reference_id'];
        }
    }
    sort( $ids );
    return $ids;
}

function link_post_reference( int $object_id, string $type, int $reference_id ): ?array {
    foreach ( IARF_Media_Registry::get_references( $object_id ) as $reference ) {
        if ( $type === $reference['reference_type'] && $reference_id === (int) $reference['reference_id'] ) {
            return $reference;
        }
    }
    return null;
}

$failures = [];
$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

// 1. A post saved with the card holds the picture, which is no longer pending and has no attachment list of its own.
$GLOBALS['lp_current_user'] = LP_AUTHOR;
link_post_seed_copy( LP_COPY, LP_AUTHOR, time() );
$object_id = (int) IARF_Media_Registry::get_object_by_attachment_id( LP_COPY )['id'];

link_post_save( 101, LP_AUTHOR, '<p>Look at this link.</p>' . link_post_card( LP_COPY ) );
$check( [ 101 ] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'a post saved with the card must hold its picture' );
$check( '' === get_post_meta( LP_COPY, IARF_ACTIVITY_UPLOAD_PENDING_META, true ), 'a picture that a post holds must lose its pending mark' );
$check( [] === iarf_get_activity_attachment_ids( 101 ), 'the post must have an empty attachment list, so the picture is not shown below the text' );
$check( [ 101 ] === link_post_reference_ids( $object_id, 'activity' ), 'the registry must hold an activity reference to the post' );
$check( [] === link_post_reference_ids( $object_id, 'activity_pending' ), 'the registry must not keep a pending reference once a post holds the picture' );
$check( 'members' === ( link_post_reference( $object_id, 'activity', 101 )['visibility'] ?? '' ), 'the activity reference must take the visibility of the post' );

$object = IARF_Media_Registry::get_object( $object_id );
$references = IARF_Media_Registry::get_references( $object_id );
$check( IARF_Media_Access_Policy::can_view_object( $object, $references, LP_READER ), 'a member who may read the post must be able to read its picture' );
$check( ! IARF_Media_Access_Policy::can_view_object( $object, $references, 0 ), 'a visitor who may not read the post must not read its picture' );

// 2. The clean-up leaves a picture that a post holds alone, even with a stale pending mark.
do_action( 'iarf_cleanup_pending_activity_uploads' );
$check( ! $GLOBALS['lp_attachments'][ LP_COPY ]['deleted'], 'the clean-up must leave the picture of a post alone' );
update_post_meta( LP_COPY, IARF_ACTIVITY_UPLOAD_PENDING_META, time() - 2 * DAY_IN_SECONDS );
do_action( 'iarf_cleanup_pending_activity_uploads' );
$check( ! $GLOBALS['lp_attachments'][ LP_COPY ]['deleted'], 'a stale pending mark must not get a picture that a post holds' );
delete_post_meta( LP_COPY, IARF_ACTIVITY_UPLOAD_PENDING_META );

// 3. A copy that no post takes stays pending, and the clean-up takes it after a day.
link_post_seed_copy( LP_LOOSE_OLD, LP_AUTHOR, time() - 2 * DAY_IN_SECONDS );
link_post_seed_copy( LP_LOOSE_NEW, LP_AUTHOR, time() );
do_action( 'iarf_cleanup_pending_activity_uploads' );
$check( $GLOBALS['lp_attachments'][ LP_LOOSE_OLD ]['deleted'], 'a copy that no post took must go in the clean-up after a day' );
$check( ! $GLOBALS['lp_attachments'][ LP_LOOSE_NEW ]['deleted'], 'a copy that no post took must stay for the first day' );

// 4. Editing the text and keeping the card keeps the picture.
link_post_save( 101, LP_AUTHOR, '<p>Edited the text.</p>' . link_post_card( LP_COPY ) );
$check( [ 101 ] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'editing the text and keeping the card must keep the picture' );
$check( [ 101 ] === link_post_reference_ids( $object_id, 'activity' ), 'editing the text and keeping the card must keep the registry reference' );

// 5. Removing the card from the text releases the picture.
link_post_save( 101, LP_AUTHOR, '<p>The card is gone.</p>' );
$check( [] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'removing the card must release the picture from the post' );
$check( [] === link_post_reference_ids( $object_id, 'activity' ), 'removing the card must drop the registry reference' );
$check( ! $GLOBALS['lp_attachments'][ LP_COPY ]['deleted'], 'a released picture must stay until the orphan sweep decides' );

// 6. Deleting a post releases its own reference, and the picture goes when no post holds it.
link_post_save( 102, LP_AUTHOR, '<p>Second post.</p>' . link_post_card( LP_COPY ) );
link_post_save( 103, LP_AUTHOR, '<p>Third post.</p>' . link_post_card( LP_COPY ) );
$check( [ 102, 103 ] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'two posts may share one picture' );

link_post_delete( 102 );
$check( [ 103 ] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'deleting a post must release only its own reference' );
$check( [ 103 ] === link_post_reference_ids( $object_id, 'activity' ), 'deleting a post must drop its registry reference and keep the other post\'s' );

link_post_delete( 103 );
$check( [] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'deleting the last post must release the picture' );
$check( [] === link_post_reference_ids( $object_id, 'activity' ), 'deleting the last post must drop the last registry reference' );
$check( ! $GLOBALS['lp_attachments'][ LP_COPY ]['deleted'], 'a picture released by a deleted post must stay until the orphan sweep decides' );

// 7. The address of the picture alone ties it, in the form the upload route answers with.
link_post_save( 104, LP_AUTHOR, '<img src="https://example.test/wp-json/iarf/v1/media/' . LP_COPY . '/file" alt="">' );
$check( [ 104 ] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'a card that carries only the address of the picture must tie it' );
link_post_delete( 104 );
$check( [] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'deleting that post must release the picture' );

// 8. A reply's picture is released with its post, as BuddyPress deletes the replies after the post.
link_post_save( 105, LP_AUTHOR, '<p>A post with a reply.</p>' );
link_post_save( 106, LP_AUTHOR, '<p>A reply with the picture.</p>' . link_post_card( LP_COPY ), 'activity_comment', 105 );
$check( [ 106 ] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'a reply that carries the picture must tie it' );
link_post_delete( 105 );
$check( [] === array_values( iarf_get_attachment_activity_refs( LP_COPY ) ), 'deleting a post must release the pictures of its replies' );
$check( [] === link_post_reference_ids( $object_id, 'activity' ), 'deleting a post must drop the registry references of its replies' );

if ( $failures ) {
    foreach ( $failures as $failure ) {
        fwrite( STDERR, 'FAILED: ' . $failure . PHP_EOL );
    }
    exit( 1 );
}

echo 'Link preview post picture test passed (' . $checks . " checks).\n";
