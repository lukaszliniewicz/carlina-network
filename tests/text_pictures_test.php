<?php

declare(strict_types=1);

// A picture in an article, a group page, a group's own text or an event opens for whoever may read that text, by the
// text's rule of the moment, and for nobody else. A text cannot open a picture that belongs to neither its author nor
// the person who saves it.

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
const ADMIN = 1, ANNA = 9, BORIS = 15, CLARA = 16, EDITOR = 17;
const OPEN_GROUP = 4, CLOSED_GROUP = 8;

$GLOBALS['actor']   = 0;
$GLOBALS['posts']   = [];
$GLOBALS['meta']    = [];
$GLOBALS['events']  = [];
$GLOBALS['hooks']   = [];
$GLOBALS['members'] = [ OPEN_GROUP => [ ANNA ], CLOSED_GROUP => [ ANNA, BORIS, CLARA ] ];

function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function get_current_user_id() { return $GLOBALS['actor']; }
function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function get_post_thumbnail_id( $id ) { return $GLOBALS['meta'][ $id ]['_thumbnail_id'] ?? 0; }
function is_wp_error( $value ) { return false; }
function user_can( $user_id, $capability, $id = 0 ) {
    return ADMIN === $user_id || ( 'edit_post' === $capability && ( EDITOR === $user_id || (int) get_post( $id )->post_author === $user_id ) );
}
function groups_get_group( $args ) {
    $id = (int) $args['group_id'];
    return (object) [ 'id' => isset( $GLOBALS['members'][ $id ] ) ? $id : 0, 'status' => OPEN_GROUP === $id ? 'public' : 'private' ];
}
function groups_is_user_admin( $user_id, $group_id ) { return CLARA === $user_id && CLOSED_GROUP === $group_id; }
function iarf_user_has_full_group_access( $user_id, $group_id ) { return in_array( $user_id, $GLOBALS['members'][ $group_id ] ?? [], true ); }
function iarf_activity_inline_attachment_ids( $html ) {
    preg_match_all( '/data-iarf-attachment-id="(\d+)"/', (string) $html, $found );
    return array_map( 'intval', $found[1] );
}

class IARF_Cal_Database {
    public static function get_event( $id ) { return $GLOBALS['events'][ $id ] ?? null; }
    public static function user_can_view_event( $event, $user_id, $context = 'view' ) {
        if ( ! $event ) return false;
        return 'edit' === $context ? $event->created_by === $user_id || CLARA === $user_id : 'approved' === $event->status && in_array( $user_id, $event->guests, true );
    }
}

// The files of Anna (101) and Boris (102), and what is recorded of their use.
class IARF_Media_Registry {
    public static array $references = [];
    private static int $next = 0;
    public static function object( int $attachment_id ): array { return [ 'id' => $attachment_id + 1000, 'state' => 'ready', 'owner_user_id' => 101 === $attachment_id ? ANNA : BORIS ]; }
    public static function get_object_by_attachment_id( $id ) { return in_array( $id, [ 101, 102 ], true ) ? self::object( $id ) : null; }
    public static function get_references( $object_id ) { return array_values( array_filter( self::$references, static fn( $r ) => $r['object_id'] === $object_id ) ); }
    public static function upsert_reference( $object_id, $args ) {
        self::$references[ ++self::$next ] = [ 'id' => self::$next, 'object_id' => $object_id ] + $args;
        return self::$next;
    }
    public static function delete_reference( $id ) { unset( self::$references[ $id ] ); return true; }
    public static function delete_references_by_context( $type, $id ) {
        self::$references = array_filter( self::$references, static fn( $r ) => [ $r['reference_type'], $r['reference_id'] ] !== [ $type, $id ] );
        return true;
    }
}
$GLOBALS['wpdb'] = new class() {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public function prepare( $sql, ...$args ) { return $args; }
    public function get_results( $args, $format ) {
        [ , $type, $id, $role, $sub_id ] = $args;
        return array_values( array_filter( IARF_Media_Registry::$references, static fn( $r ) => [ $r['reference_type'], $r['reference_id'], $r['role'], $r['reference_sub_id'] ] === [ $type, $id, $role, $sub_id ] ) );
    }
};

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/';
require $services . 'class-media-access-policy.php';
require $services . 'class-text-picture-service.php';
IARF_Text_Picture_Service::register_hooks();

$checks = 0;
$expect = static function ( bool $condition, string $what ) use ( &$checks ): void {
    ++$checks;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: $what\n" );
        exit( 1 );
    }
};
/** Who of the usual people may open a picture: v(isitor), a(nna), b(oris), c(lara), e(ditor). */
$opens = static function ( int $attachment_id ): string {
    $object = IARF_Media_Registry::object( $attachment_id );
    $answer = '';
    foreach ( [ 'v' => 0, 'a' => ANNA, 'b' => BORIS, 'c' => CLARA, 'e' => EDITOR ] as $letter => $user_id ) {
        if ( IARF_Media_Access_Policy::can_view_object( $object, IARF_Media_Registry::get_references( $object['id'] ), $user_id ) ) $answer .= $letter;
    }
    return $answer;
};
$picture = static fn( int $id ): string => "<p>Text</p><img src=\"x\" data-iarf-attachment-id=\"$id\">";
$save = static function ( int $actor, int $id, array $fields ): void {
    $GLOBALS['actor'] = $actor;
    $GLOBALS['posts'][ $id ] = (object) ( $fields + (array) ( $GLOBALS['posts'][ $id ] ?? [ 'ID' => $id, 'post_type' => 'post', 'post_status' => 'publish', 'post_password' => '', 'post_author' => $actor, 'post_content' => '' ] ) );
    ( $GLOBALS['hooks']['wp_after_insert_post'] )( $id, $GLOBALS['posts'][ $id ] );
};

$expect( 'a' === $opens( 101 ), 'an uploaded picture is its owner\'s' );

// An article: submitted as a draft, looked at by an editor, published, withdrawn.
$save( ANNA, 30, [ 'post_status' => 'draft', 'post_content' => $picture( 101 ) ] );
$expect( 'ae' === $opens( 101 ), 'a draft shows its pictures to its author and to who may edit it' );
$save( ADMIN, 30, [ 'post_status' => 'publish' ] );
$expect( 'vabce' === $opens( 101 ), 'a published article shows them to everybody' );
$GLOBALS['posts'][30]->post_password = 'secret';
$expect( 'ae' === $opens( 101 ), 'a password closes them again' );
$GLOBALS['posts'][30]->post_password = '';
$GLOBALS['posts'][30]->post_status = 'trash';
$expect( 'ae' === $opens( 101 ), 'so does the bin, without another save' );
( $GLOBALS['hooks']['deleted_post'] )( 30, $GLOBALS['posts'][30] );
$expect( [] === IARF_Media_Registry::$references, 'a deleted article leaves no record' );

// The picture above an article counts like those in it.
$GLOBALS['meta'][34]['_thumbnail_id'] = 101;
$save( ANNA, 34, [] );
$expect( 'vabce' === $opens( 101 ), 'an article shows its featured picture' );
$GLOBALS['meta'][34]['_thumbnail_id'] = 0;
$save( ANNA, 34, [] );
$expect( 'a' === $opens( 101 ), 'and not once another has taken its place' );

// Somebody else's picture.
$save( ANNA, 31, [ 'post_status' => 'draft', 'post_content' => $picture( 102 ) ] );
$save( ADMIN, 31, [ 'post_status' => 'publish' ] );
$expect( 'b' === $opens( 102 ), 'a picture of another member stays closed, whoever approves the text that names it' );
$save( BORIS, 31, [] );
$expect( 'b' === $opens( 102 ), 'its owner too, who approves the text and did not put the picture there' );
$GLOBALS['meta'][35]['_thumbnail_id'] = 102;
$save( ANNA, 35, [ 'post_status' => 'pending' ] );
$save( BORIS, 35, [ 'post_status' => 'publish' ] );
$expect( 'b' === $opens( 102 ), 'nor does naming it as the featured picture open it' );
$save( BORIS, 31, [ 'post_content' => '' ] );
$save( BORIS, 31, [ 'post_content' => $picture( 102 ) ] );
$expect( 'vabce' === $opens( 102 ), 'the owner may put it in afresh' );
IARF_Media_Registry::$references = [];
$save( ANNA, 32, [ 'post_type' => 'revision', 'post_content' => $picture( 101 ) ] );
$expect( 'a' === $opens( 101 ), 'a revision opens nothing' );

// A group page.
$GLOBALS['meta'][40]['_bp_group_id'] = CLOSED_GROUP;
$save( ANNA, 40, [ 'post_type' => 'bp_group_page', 'post_content' => $picture( 101 ) ] );
$expect( 'abc' === $opens( 101 ), 'a page of a closed group shows its pictures to the group' );
$save( CLARA, 40, [ 'post_content' => $picture( 101 ) . '<p>More</p>' ] );
$expect( 'abc' === $opens( 101 ), 'another editor of the page keeps the picture that is there' );
$GLOBALS['posts'][40]->post_status = 'draft';
$expect( 'ac' === $opens( 101 ), 'an unpublished page shows them to those who run the group' );
$GLOBALS['posts'][40]->post_status = 'publish';
$GLOBALS['meta'][40]['_bp_group_id'] = OPEN_GROUP;
$expect( 'vabce' === $opens( 101 ), 'a page of an open group shows them to everybody' );
$save( CLARA, 40, [ 'post_content' => '<p>No picture any more</p>' ] );
$expect( 'a' === $opens( 101 ), 'a picture taken out of the page is closed again' );

// A group's own texts are recorded apart from each other.
$GLOBALS['actor'] = ANNA;
( $GLOBALS['hooks']['groups_group_after_save'] )( (object) [ 'id' => CLOSED_GROUP, 'description' => $picture( 101 ), 'creator_id' => CLARA ] );
IARF_Text_Picture_Service::record( IARF_Text_Picture_Service::IN_GROUP, CLOSED_GROUP, [], 0, 'meetings_intro' );
$expect( 'abc' === $opens( 101 ), 'an empty introduction does not close the picture in the description' );
( $GLOBALS['hooks']['groups_delete_group'] )( CLOSED_GROUP );
$expect( 'a' === $opens( 101 ), 'a deleted group closes its pictures' );

// An event.
$GLOBALS['events'][50] = (object) [ 'description' => $picture( 101 ), 'created_by' => ANNA, 'status' => 'pending', 'guests' => [ 0, BORIS ] ];
( $GLOBALS['hooks']['iarf_calendar_event_changed'] )( 50 );
$expect( 'ac' === $opens( 101 ), 'a waiting event shows its pictures to those who may edit it' );
$GLOBALS['events'][50]->status = 'approved';
$expect( 'vabc' === $opens( 101 ), 'an approved one to those it is open to' );
$GLOBALS['events'][50]->guests = [ BORIS ];
$expect( 'abc' === $opens( 101 ), 'and no longer to a visitor once it is restricted' );
unset( $GLOBALS['events'][50] );
( $GLOBALS['hooks']['iarf_calendar_event_changed'] )( 50 );
$expect( [] === IARF_Media_Registry::$references, 'a deleted event leaves no record' );

// A record that could not be read is not taken for an empty one.
$save( ANNA, 33, [ 'post_content' => $picture( 101 ) ] );
$GLOBALS['wpdb']->last_error = 'gone away';
$save( ANNA, 33, [ 'post_content' => '' ] );
$expect( 1 === count( IARF_Media_Registry::$references ), 'a failed read changes nothing' );

echo "Text pictures: $checks checks passed.\n";
