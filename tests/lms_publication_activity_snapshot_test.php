<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
function iarf_network_short_name(): string { return 'IARF'; }
final class WP_Error {
    public function __construct( public string $code, public string $message = '' ) {}
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $value, $domain = '' ) { return $value; }
function _x( $value, $context, $domain = '' ) { return $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
final class IARF_LMS_Contributor_Service {
    public function public_actor_user_id( $course_id ) { return 0; }
}
final class ActivitySnapshotDatabase {
    public string $prefix = 'wp_';
    public function prepare( $query, ...$args ) { return $query; }
    public function get_row( $query ) {
        return (object) [ 'id' => 77, 'title' => 'A later draft', 'description' => '<p>Unpublished draft text</p>', 'status' => 'published' ];
    }
}
$GLOBALS['wpdb'] = new ActivitySnapshotDatabase();
$GLOBALS['existing_activity'] = 90;
$GLOBALS['activity_creates'] = [];
$GLOBALS['activity_updates'] = [];
function iarf_find_resource_activity_id( $type, $id ) { return $GLOBALS['existing_activity']; }
function iarf_ensure_resource_activity( $params ) { $GLOBALS['activity_creates'][] = $params; return 91; }
function iarf_sync_resource_activity( $type, $id, $params ) { $GLOBALS['activity_updates'][] = $params; return true; }
function snapshot_activity_assert( $condition, $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';
$service = new IARF_Course_Service();
$snapshot = [ 'course' => [ 'id' => 77, 'description' => '<p>Published description</p>' ] ];
$service->sync_publication_activity( 77, $snapshot );
snapshot_activity_assert( [] === $GLOBALS['activity_creates'], 'Quiet sync created an announcement.' );
snapshot_activity_assert( '<p>Published description</p>' === $GLOBALS['activity_updates'][0]['content'], 'A later draft leaked into the published activity.' );
$GLOBALS['existing_activity'] = 0;
$service->sync_publication_activity( 77, $snapshot );
snapshot_activity_assert( 1 === count( $GLOBALS['activity_updates'] ), 'Quiet sync created a missing card.' );
$service->resync_publication_activity( 77, $snapshot );
snapshot_activity_assert( '<p>Published description</p>' === $GLOBALS['activity_creates'][0]['content'], 'First publication used mutable draft content.' );
$before = count( $GLOBALS['activity_updates'] );
$foreign = $service->sync_publication_activity( 77, [ 'course' => [ 'id' => 78, 'description' => 'Foreign' ] ] );
snapshot_activity_assert( is_wp_error( $foreign ) && $before === count( $GLOBALS['activity_updates'] ), 'A foreign published snapshot changed activity content.' );
// Without a snapshot, the card reads the course's published revision, and a course without one keeps its card.
final class IARF_LMS_Publication_Service {
    /** @var array|null The published revision this test reads. */
    public static $published = null;
    public function get_published_snapshot( $course_id ) { return self::$published; }
}
$GLOBALS['existing_activity'] = 90;
IARF_LMS_Publication_Service::$published = null;
$before = count( $GLOBALS['activity_updates'] );
$service->sync_publication_activity( 77 );
snapshot_activity_assert( $before === count( $GLOBALS['activity_updates'] ), 'A course without a published revision had its working text written to the card.' );
IARF_LMS_Publication_Service::$published = $snapshot;
$service->sync_publication_activity( 77 );
$last = end( $GLOBALS['activity_updates'] );
snapshot_activity_assert( '<p>Published description</p>' === $last['content'], 'A card without a snapshot did not show the published revision.' );

echo "LMS publication activity snapshot test passed.\n";
