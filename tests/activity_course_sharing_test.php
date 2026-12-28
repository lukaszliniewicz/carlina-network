<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['share_actor'] = 7;
$GLOBALS['share_rows'] = [];
$GLOBALS['share_meta'] = [];
$GLOBALS['share_courses'] = [
    1 => (object) [ 'id' => 1, 'users' => [ 7, 99 ], 'managers' => [ 99 ] ],
    10 => (object) [ 'id' => 10, 'users' => [ 8, 99 ] ],
];
$GLOBALS['share_checks'] = 0;

final class WP_Error {
    public function __construct( private string $code, private string $message, private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
final class WP_REST_Response {
    public array $headers = [];
    public function __construct( private array $data ) {}
    public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
    public function get_data(): array { return $this->data; }
    public function set_data( array $data ): void { $this->data = $data; }
}
final class ShareRequest extends ArrayObject {
    public function get_param( string $name ): mixed { return $this[$name] ?? null; }
    public function get_json_params(): array { return $this->getArrayCopy(); }
}
#[AllowDynamicProperties]
final class BP_Activity_Activity {
    public int $id = 0;
    public function __construct( int $id ) {
        foreach ( $GLOBALS['share_rows'][$id] ?? [] as $key => $value ) $this->{$key} = $value;
    }
    public function save(): bool {
        if ( $this->id > 0 ) $GLOBALS['share_rows'][$this->id] = get_object_vars( $this );
        return true;
    }
}
final class ShareDatabase {
    public string $prefix = 'wp_';
    public function prepare( $sql, ...$args ): array { return [ 'sql' => $sql, 'args' => $args ]; }
    public function get_row( array $query ): ?object { return $GLOBALS['share_courses'][(int) $query['args'][0]] ?? null; }
    public function get_var( $query ) { return null; }
}
$GLOBALS['wpdb'] = new ShareDatabase();

// Course policy fixtures isolate the activity boundary; the real policy has its own suite.
final class IARF_LMS_Access_Policy {
    public static function course( $id ): ?object { return $GLOBALS['share_courses'][(int) $id] ?? null; }
    public static function can_read_discussion( $course, $user ): bool { return in_array( (int) $user, $course->readers ?? $course->users, true ); }
    public static function can_join_discussion( $course, $user ): bool { return in_array( (int) $user, $course->posters ?? $course->users, true ); }
    public static function can_manage_course_id( $course_id, $user ): bool { return in_array( (int) $user, $GLOBALS['share_courses'][(int) $course_id]->managers ?? [], true ); }
}
function absint( $value ): int { return abs( (int) $value ); }
function __( $text, $domain = '' ): string { return $text; }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function get_current_user_id(): int { return $GLOBALS['share_actor']; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function current_user_can( $capability ): bool { return get_current_user_id() === 99; }
function user_can( $user, $capability ): bool { return (int) $user === 99; }
function is_super_admin( $user = null ): bool { return (int) $user === 99; }
function iarf_user_is_approved( $user ): bool { return (int) $user > 0; }
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function get_option( $key, $default = false ) { return $default; }
function apply_filters( $name, $value, ...$args ) { return str_replace( '[card]', '<strong>Card</strong>', $value ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0 ): string { return json_encode( $value, $flags ); }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function groups_get_group( $args ): object { return (object) [ 'id' => $args['group_id'], 'status' => 'private', 'slug' => 'private-group', 'name' => 'Faith &amp; Reason' ]; }
function wp_specialchars_decode( $text, $quote_style = ENT_QUOTES ): string { return html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function groups_get_groupmeta( ...$args ) { return ''; }
function groups_is_user_member( $user, $group ): bool { return (int) $user === 7 && (int) $group === 20; }
function groups_is_user_admin( ...$args ): bool { return false; }
function groups_is_user_mod( ...$args ): bool { return false; }
function bp_activity_get_meta( $id, $key, $single = true ) { return $GLOBALS['share_meta'][(int) $id][$key] ?? ''; }
function bp_activity_update_meta( $id, $key, $value ): bool { $GLOBALS['share_meta'][(int) $id][$key] = $value; return true; }
function bp_activity_delete_meta( $id, $key ): bool { unset( $GLOBALS['share_meta'][(int) $id][$key] ); return true; }
function delete_transient( $key ): bool { unset( $key ); return true; }
function remove_filter( ...$args ): void {}
function bp_activity_get_user_favorites( $user ): array { return []; }
function get_userdata( $user ): object { return (object) [ 'display_name' => "Member {$user}", 'user_nicename' => "member-{$user}" ]; }
function bp_core_get_user_displayname( $user ): string { return "Member {$user}"; }
function bp_core_fetch_avatar( $args ): string { return '/avatar/' . $args['item_id']; }
function get_avatar_url( $id, $args = [] ): string { return '/avatar/' . $id; }
function iarf_get_activity_attachments( $id ): array { return [ [ 'id' => (int) $id + 1000, 'name' => 'Attachment' ] ]; }
function iarf_authorize_activity_inline_media_html( $html ): string { return str_replace( 'protected-media', 'redacted-media', $html ); }
function bp_activity_get_permalink( $activity_id, $activity = null ): string { unset( $activity ); return 'https://example.test/network/activity/' . (int) $activity_id . '/'; }
function rest_ensure_response( $data ) { return $data; }
function bp_activity_get( array $args ): array {
    $GLOBALS['share_feed_query'] = $args;
    $filter = $args['meta_query'][0];
    $rows = [];
    foreach ( $GLOBALS['share_rows'] as $id => $row ) {
        $tags = bp_activity_get_meta( $id, 'iarf_activity_tags' );
        if ( is_array( $tags ) ) $tags = implode( ',', $tags );
        $matches = 'REGEXP' === $filter['compare']
            ? preg_match( '~' . $filter['value'] . '~', $tags ) === 1
            : str_contains( $tags, $filter['value'] );
        if ( $matches ) $rows[] = new BP_Activity_Activity( $id );
    }
    return [ 'activities' => $rows ];
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $plugin . 'topic-access-core.php';
require $plugin . 'class-activity-write-contract.php';
require $plugin . 'services/class-activity-service.php';
require $plugin . 'api/class-activity-controller.php';
require $plugin . 'api/class-api-enrichment.php';
require $plugin . 'lms/api/class-lms-api-controller.php';

function share_assert( bool $condition, string $message ): void {
    ++$GLOBALS['share_checks'];
    if ( ! $condition ) throw new RuntimeException( $message );
}
function share_row( int $id, array $fields = [], string|array $tags = '' ): BP_Activity_Activity {
    $GLOBALS['share_rows'][$id] = array_merge( [
        'id' => $id, 'type' => 'activity_update', 'component' => 'activity', 'user_id' => 9,
        'item_id' => 0, 'secondary_item_id' => 0, 'hide_sitewide' => 0, 'is_spam' => 0,
        'content' => 'Original [card] protected-media', 'action' => 'Posted an update',
        'date_recorded' => '2026-09-05 04:00:00', 'children' => [],
    ], $fields );
    $GLOBALS['share_meta'][$id]['iarf_activity_tags'] = $tags;
    return new BP_Activity_Activity( $id );
}

$public = share_row( 100 );
$private = share_row( 110, [ 'component' => 'groups', 'item_id' => 20, 'hide_sitewide' => 1 ] );
$course_post = share_row( 200, [ 'user_id' => 7, 'hide_sitewide' => 1 ], 'course-1,type:discussion' );
$share = share_row( 201, [ 'type' => 'activity_share', 'secondary_item_id' => 100, 'hide_sitewide' => 1 ], 'course-1,type:discussion' );
share_row( 210, [ 'hide_sitewide' => 1 ], 'course-10,type:discussion' );

share_assert( iarf_user_can_view_activity( $course_post, 7 ), 'A course participant can see hidden course activity.' );
share_assert( ! iarf_user_can_view_activity( $course_post, 8 ), 'Other course participants cannot cross course boundaries.' );
share_assert( ! iarf_user_can_view_activity( $course_post, 0 ), 'Course discussions require an account.' );
$GLOBALS['share_courses'][1]->users = [ 99 ];
share_assert( ! iarf_user_can_view_activity( $course_post, 7 ), 'Revoked enrollment also removes the author shortcut.' );
$GLOBALS['share_courses'][1]->users = [ 7, 99 ];
$multiple = share_row( 220, [ 'hide_sitewide' => 1 ], [ 'course-1', 'course-10' ] );
share_assert( ! iarf_user_can_view_activity( $multiple, 7 ), 'All course tags must be authorized.' );
share_assert( iarf_user_can_view_activity( $multiple, 99 ), 'A viewer authorized for both courses can see a multi-course item.' );
$mixed = share_row( 230, [ 'component' => 'groups', 'item_id' => 30, 'hide_sitewide' => 1 ], 'course-1' );
share_assert( ! iarf_user_can_view_activity( $mixed, 7 ), 'Course access does not grant access to a private source group.' );
$reply = share_row( 240, [ 'type' => 'activity_comment', 'item_id' => 200 ] );
share_assert( iarf_user_can_view_activity( $reply, 7 ), 'Replies inherit the authorized course root.' );
share_assert( ! iarf_user_can_view_activity( $reply, 8 ), 'Replies inherit the restricted course root.' );

$params = [ 'type' => 'activity_share', 'secondary_item_id' => 100, 'tags' => 'course-1,type:discussion', 'hide_sitewide' => false ];
$normalized = IARF_Activity_Write_Contract::normalize( $params );
share_assert( $normalized['hide_sitewide'] === true, 'The server forces course posts to remain hidden sitewide.' );
$service = new IARF_Activity_Service();
share_assert( $service->check_create_activity_permissions( $params ) === true, 'An authorized participant may share to a course.' );
share_assert( $service->check_create_activity_permissions( array_merge( $params, [ 'tags' => 'course-10' ] ) ) === false, 'An unauthorized course share is rejected.' );
share_assert( $service->check_create_activity_permissions( array_merge( $params, [ 'tags' => 'course-10', 'component' => 'groups', 'item_id' => 20 ] ) ) === false, 'A group destination cannot bypass course permissions.' );
share_assert( $service->check_create_activity_permissions( array_merge( $params, [ 'tags' => 'course-<b>10</b>' ] ) ) === false, 'Permissions use the sanitized tag that will be saved.' );
share_assert( $service->check_create_activity_permissions( array_merge( $params, [ 'tags' => 'course-999' ] ) ) === false, 'Nonexistent courses are rejected.' );
$invalid_tags = IARF_Activity_Write_Contract::normalize( array_merge( $params, [ 'tags' => [ [ 'course-1' ] ] ] ) );
share_assert( is_wp_error( $invalid_tags ) && $invalid_tags->get_error_code() === 'invalid_activity_tags', 'Malformed tag arrays return a validation error.' );

// A course is named only by a whole tag, in any letter case: a tag that merely contains one is an ordinary post.
$ordinary = [ 'type' => 'activity_update', 'component' => 'activity', 'item_id' => 0, 'tags' => 'xcourse-10' ];
share_assert( $service->check_create_activity_permissions( $ordinary ) === true, 'A tag that ends in course-10 is an ordinary post.' );
share_assert( $service->check_create_activity_permissions( array_merge( $ordinary, [ 'tags' => 'my-course-10-notes' ] ) ) === true, 'A tag with words around course-10 is an ordinary post.' );
share_assert( $service->check_create_activity_permissions( array_merge( $ordinary, [ 'tags' => 'COURSE-10' ] ) ) === false, 'An upper-case course tag is still a course tag.' );
share_assert( $service->check_create_activity_permissions( array_merge( $ordinary, [ 'tags' => 'COURSE-1' ] ) ) === true, 'An upper-case course tag is allowed to its participants.' );
share_assert( IARF_Activity_Write_Contract::normalize( array_merge( $params, [ 'tags' => 'xcourse-1' ] ) )['hide_sitewide'] === false, 'A tag that ends in course-1 does not hide the post.' );
share_assert( IARF_Activity_Write_Contract::normalize( array_merge( $params, [ 'tags' => 'COURSE-1' ] ) )['hide_sitewide'] === true, 'An upper-case course tag hides the post sitewide.' );

// The announcement label stays only with a manager of every course the post names; saving drops it otherwise.
share_row( 801, [ 'user_id' => 7 ], 'course-1,type:announcement' );
$service->save_activity_tags_meta( 801, 'course-1,type:announcement' );
share_assert( $GLOBALS['share_meta'][801]['iarf_activity_tags'] === 'course-1', 'A participant who does not manage the course cannot label the post an announcement.' );
share_row( 802, [ 'user_id' => 99 ], 'course-1,type:announcement' );
$service->save_activity_tags_meta( 802, 'course-1,type:announcement' );
share_assert( $GLOBALS['share_meta'][802]['iarf_activity_tags'] === 'course-1,type:announcement', 'A manager of the course may label the post an announcement.' );
share_row( 803, [ 'user_id' => 7 ], 'type:announcement' );
$service->save_activity_tags_meta( 803, 'type:announcement', true );
share_assert( ! isset( $GLOBALS['share_meta'][803]['iarf_activity_tags'] ), 'An announcement label with no course is removed on edit.' );
$GLOBALS['share_actor'] = 0;
share_assert( $service->check_create_activity_permissions( $params ) === false, 'Anonymous shares are rejected.' );
$GLOBALS['share_actor'] = 7;

$enrichment = IARF_API_Enrichment::instance();
$preview = $enrichment->shared_activity_for_response( $share );
share_assert( $preview['id'] === 100, 'A share contains its original post reference.' );
share_assert( str_contains( $preview['content']['rendered'], '<strong>Card</strong>' ), 'Original content passes through the activity renderer.' );
share_assert( ! str_contains( $preview['content']['rendered'], 'protected-media' ), 'Inline media are authorized before projection.' );
share_assert( $preview['iarf_attachments'][0]['id'] === 1100, 'Original attachments are included after authorization.' );
share_assert( $preview['user_nicename'] === 'member-9', 'The shared original carries its author nicename for client-built headlines.' );
$private_share = share_row( 202, [ 'type' => 'activity_share', 'secondary_item_id' => 110, 'hide_sitewide' => 1 ], 'course-1' );
share_assert( $enrichment->shared_activity_for_response( $private_share )['id'] === 110, 'An authorized group member receives the private original.' );
$GLOBALS['share_actor'] = 8;
share_assert( $enrichment->shared_activity_for_response( $private_share ) === null, 'Sharing does not grant access to a private original.' );
$response = $enrichment->enrich_activity( new WP_REST_Response( [ 'date' => '2026-09-05', 'shared_activity' => [ 'content' => 'stale secret' ] ] ), null, $private_share );
share_assert( $response->get_data()['shared_activity'] === null, 'REST enrichment clears stale original content when access is denied.' );
$group_response = $enrichment->enrich_activity( new WP_REST_Response( [ 'date' => '2026-09-05' ] ), null, $private )->get_data();
share_assert( ( $group_response['group_slug'] ?? null ) === 'private-group', 'The feed payload carries the group slug.' );
share_assert( ( $group_response['group_name'] ?? null ) === 'Faith & Reason', 'Group names reach the feed as decoded plain text, not stored entities.' );
$GLOBALS['share_actor'] = 7;
$missing = share_row( 250, [ 'type' => 'activity_share', 'secondary_item_id' => 99999 ] );
share_assert( $enrichment->shared_activity_for_response( $missing ) === null, 'Deleted originals have no preview.' );
$spam = share_row( 251, [ 'is_spam' => 1 ] );
$spam_share = share_row( 252, [ 'type' => 'activity_share', 'secondary_item_id' => $spam->id ] );
share_assert( $enrichment->shared_activity_for_response( $spam_share ) === null, 'Spam originals have no preview.' );

$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
( new ReflectionProperty( $controller, 'course_service' ) )->setValue( $controller, new class {
    public function get_course_record( $id ) { return IARF_LMS_Access_Policy::course( $id ); }
} );
$feed = $controller->get_course_activity( new ShareRequest( [ 'id' => 1 ] ) )->get_data();
$ids = array_column( $feed, 'id' );
share_assert( in_array( 201, $ids, true ), 'The LMS feed includes shared posts.' );
share_assert( ! in_array( 210, $ids, true ), 'Course 1 does not match course 10.' );
share_assert( ! in_array( 220, $ids, true ) && ! in_array( 230, $ids, true ), 'The LMS feed drops unauthorized mixed-scope rows.' );
$feed_share = array_values( array_filter( $feed, static fn( array $item ): bool => $item['id'] === 201 ) )[0];
share_assert( $feed_share['shared_activity']['id'] === 100, 'The LMS formatter supplies the shared card instead of an unavailable placeholder.' );
share_assert( 'REGEXP' === $GLOBALS['share_feed_query']['meta_query'][0]['compare'], 'Course matching is exact at the database query boundary.' );
$tree = ( new ReflectionMethod( $service, 'format_activity_tree_for_response' ) )->invoke( $service, $share );
share_assert( $tree['shared_activity']['id'] === 100, 'Standalone activity responses use the same authorized preview.' );
$GLOBALS['share_actor'] = 8;
$denied_feed = $controller->get_course_activity( new ShareRequest( [ 'id' => 1 ] ) );
share_assert( is_wp_error( $denied_feed ) && $denied_feed->get_error_data()['status'] === 403, 'The LMS feed endpoint denies unauthorized readers.' );

// A read-only course reader (the analyst case: in readers, not posters) reads
// through every read path but is refused at every posting path.
$share_course            = $GLOBALS['share_courses'][1];
$share_course->readers   = [ 7, 8, 99 ];
$share_course->posters   = [ 7, 99 ];
share_assert( iarf_user_can_view_activity( $course_post, 8 ), 'A read-only course reader can view hidden course activity.' );
share_assert( ! iarf_user_can_reply_to_activity( $course_post, 8 ), 'A read-only course reader cannot reply to hidden course activity.' );
share_assert( iarf_user_can_reply_to_activity( $course_post, 7 ), 'A course participant can still reply to hidden course activity.' );
share_assert( iarf_user_can_participate_in_activity( $course_post, 7 ), 'A course participant may take part in hidden course activity.' );
share_assert( ! iarf_user_can_participate_in_activity( $course_post, 8 ), 'A read-only course reader may not take part in hidden course activity.' );
share_assert( ! iarf_user_can_participate_in_activity( $reply, 8 ), 'A reply inherits its root course participation rule.' );
share_assert( iarf_user_can_participate_in_activity( $reply, 7 ), 'A participant reply inherits the posting right.' );
share_assert( iarf_user_can_participate_in_activity( $public, 8 ), 'Non-course activity participation is unaffected by the course rule.' );
$GLOBALS['share_actor'] = 8;
$reader_feed = $controller->get_course_activity( new ShareRequest( [ 'id' => 1 ] ) )->get_data();
share_assert( is_array( $reader_feed ), 'The LMS feed endpoint admits a read-only course reader.' );
share_assert( in_array( 200, array_column( $reader_feed, 'id' ), true ), 'The LMS feed includes course posts for a read-only reader.' );
share_assert( $service->check_create_activity_permissions( $params ) === false, 'A read-only course reader cannot create course activity.' );
$GLOBALS['share_actor'] = 7;
share_assert( $service->check_create_activity_permissions( $params ) === true, 'A posting participant can still create course activity.' );
unset( $share_course->readers, $share_course->posters );

// Retagging an existing post into a course discussion follows the same
// posting rule as creating one: an analyst-like reader is refused before
// anything is saved, a participant may retag, and the public wrapper agrees.
$share_course->readers = [ 7, 8, 99 ];
$share_course->posters = [ 7, 99 ];
share_assert( $service->user_can_post_to_course_discussions( 'course-1', 8 ) === false, 'The public course-tag wrapper refuses a read-only course reader.' );
share_assert( $service->user_can_post_to_course_discussions( 'course-1', 7 ) === true, 'The public course-tag wrapper admits a course participant.' );
$own_untagged = share_row( 260, [ 'user_id' => 8 ] );
$GLOBALS['share_actor'] = 8;
$update_admitted = new ReflectionMethod( $service, 'update_activity_admitted' );
$refused_retag = $update_admitted->invoke( $service, new ShareRequest( [ 'id' => 260, 'content' => 'Retagged content', 'tags' => 'course-1' ] ) );
share_assert( is_wp_error( $refused_retag ) && $refused_retag->get_error_code() === 'rest_forbidden' && $refused_retag->get_error_data()['status'] === 403, 'A read-only course reader cannot retag a post into the course discussion.' );
share_assert( ( $GLOBALS['share_meta'][260]['iarf_activity_tags'] ?? '' ) === '' && $GLOBALS['share_rows'][260]['content'] === 'Original [card] protected-media', 'A refused retag saves neither the tags nor the content.' );
$refused_dirty_retag = $update_admitted->invoke( $service, new ShareRequest( [ 'id' => 260, 'content' => 'Retagged content', 'tags' => 'course-<b>1</b>' ] ) );
share_assert( is_wp_error( $refused_dirty_retag ) && $refused_dirty_retag->get_error_data()['status'] === 403, 'Retag permissions use the sanitised tag that will be saved.' );
$GLOBALS['share_actor'] = 7;
$own_post = share_row( 261, [ 'user_id' => 7 ] );
$allowed_retag = $update_admitted->invoke( $service, new ShareRequest( [ 'id' => 261, 'content' => 'Now in the course', 'tags' => 'course-1' ] ) );
share_assert( $allowed_retag instanceof WP_REST_Response, 'A course participant can retag their own post into the course discussion.' );
share_assert( ( $GLOBALS['share_meta'][261]['iarf_activity_tags'] ?? '' ) === 'course-1', 'An allowed retag saves the course tag.' );
unset( $share_course->readers, $share_course->posters );

$notice_source = file_get_contents( $plugin . 'lms/services/class-notification-service.php' );
share_assert( str_contains( $notice_source, 'iarf_shared_post_notification_payload( $activity, $target_id )' ), 'Course shares resolve original content for the recipient.' );
share_assert( str_contains( $notice_source, "\$snippet = wp_trim_words( \$shared_payload['text']" ), 'Push and email previews use the original post text.' );
$group_notice_source = file_get_contents( $plugin . 'notifications/handlers-activity.php' );
share_assert( str_contains( $group_notice_source, 'iarf_shared_post_notification_payload( $activity, $recipient_id )' ), 'Group emails resolve originals per recipient rather than sharing privileged HTML.' );
share_assert( str_contains( $feed_share['title'], 'shared to a course.' ), 'Existing course-feed shares get the course-specific action.' );
share_assert( str_contains( $tree['title'], 'shared to a course.' ), 'Standalone shares use the same course-specific action.' );
share_assert( iarf_activity_course_id_from_tags( 'not-course-1,course-10-extra' ) === 0, 'Course action matching requires a complete tag.' );
share_assert( iarf_activity_course_id_from_tags( [ 'type:discussion', 'course-10' ] ) === 10, 'Course action matching accepts array metadata.' );
$write_source = file_get_contents( $plugin . 'services/activity/traits/trait-activity-write-operations.php' );
share_assert( str_contains( $write_source, '! iarf_user_can_view_activity( $original_activity, $user_id )' ), 'Live share writes validate source access, not just preview requests.' );

// The discussion feed pages the way its route declares: page from 1, per_page from 1 to 50, with the same defaults as before.
$feed_controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
( new ReflectionProperty( $feed_controller, 'course_service' ) )->setValue( $feed_controller, new class {
    public function get_course_record( $id ) { return IARF_LMS_Access_Policy::course( $id ); }
} );
$feed_controller->get_course_activity( new ShareRequest( [ 'id' => 1 ] ) );
share_assert( 1 === $GLOBALS['share_feed_query']['page'] && 10 === $GLOBALS['share_feed_query']['per_page'], 'the feed without paging parameters reads page 1 of 10 posts' );
$feed_controller->get_course_activity( new ShareRequest( [ 'id' => 1, 'page' => 2, 'per_page' => 50 ] ) );
share_assert( 2 === $GLOBALS['share_feed_query']['page'] && 50 === $GLOBALS['share_feed_query']['per_page'], 'the feed passes its paging parameters to the activity read' );
$feed_route_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
share_assert( str_contains( $feed_route_source, "'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10 ]" ), 'the feed route declares per_page as an integer from 1 to 50' );
$feed_inventory = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true );
$feed_entries = array_values( array_filter( $feed_inventory['routes'] ?? [], static function ( $route ) {
    return '/iarf-lms/v1/courses/(?P<id>\\d+)/activity' === ( $route['path'] ?? '' ) && in_array( 'GET', (array) ( $route['methods'] ?? [] ), true );
} ) );
share_assert( 1 === count( $feed_entries ), 'the inventory lists the discussion feed once' );
$feed_request = $feed_entries[0]['schema']['request'] ?? [];
share_assert( [ 'required' => false, 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ] === ( $feed_request['per_page'] ?? null ), 'the inventory records per_page as an integer from 1 to 50' );
share_assert( [ 'required' => false, 'type' => 'integer', 'minimum' => 1 ] === ( $feed_request['page'] ?? null ), 'the inventory records page as an integer from 1' );

echo 'Course activity sharing tests passed (' . $GLOBALS['share_checks'] . " checks).\n";
