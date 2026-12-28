<?php
/**
 * Public course translations: what a viewer reads from GET /courses/{id}/localizations.
 *
 * The public branch used to answer every viewer with every published row, so a
 * signed-out visitor read the translated descriptions and material titles of a
 * members-only course, and an enrolled learner read units still locked. Now
 * visitors get course rows and session titles, a content viewer gets the texts
 * except that a locked unit and its time slots keep their translated title only,
 * and a share link opens what its grant opens. The real controller, access policy
 * and unit progression run over stand-in services.
 *
 *   php tests/lms_public_localization_read_test.php   (from the repository root)
 */

declare(strict_types=1);

// No site filter is registered in this harness, so each filter keeps its default value.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function get_current_user_id(): int { return (int) $GLOBALS['plr_user']; }
function current_user_can( $capability ): bool { return false; }
function user_can( $user_id, $capability ): bool { return false; }
function get_user_meta( $user_id, $key, $single = false ) {
    return 'iarf_approval_status' === $key ? ( $GLOBALS['plr_approval'][ (int) $user_id ] ?? 'approved' ) : '';
}
function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function absint( $value ): int { return abs( (int) $value ); }
function __( $text, $domain = 'default' ) { return $text; }

/** Only the enrolment lookups the access policy makes; nobody is enrolled here. */
final class Plr_Wpdb {
    public string $prefix = 'wp_';
    public function prepare( string $query, ...$args ): string { return $query; }
    public function get_var( string $query ) { return null; }
    public function get_row( string $query ) { return null; }
    public function get_results( string $query, $output = OBJECT ) { return []; }
}
$GLOBALS['wpdb'] = new Plr_Wpdb();

/** Stand-in for the localization service: working rows and no source entities. */
final class IARF_LMS_Localization_Service {
    public static function normalize_language( $code ): string { return strtolower( str_replace( '_', '-', trim( (string) $code ) ) ); }
    public static function actor_display_names( array $ids ): array { return []; }
    public function get_localizations( $course_id, $filters = [], $include_working = false ): array { return $GLOBALS['plr_working_rows']; }
    public function get_source_entities( $course_id ): array { return []; }
}

/** Stand-in for the publication service: the published snapshot of the fixture course. */
final class IARF_LMS_Publication_Service {
    public function get_published_snapshot( $course_id ) { return $GLOBALS['plr_snapshots'][ (int) $course_id ] ?? null; }
}

/** Stand-in for a share link grant: opens the rows and attachments it names. */
final class IARF_LMS_Share_Access {
    public static $grant = null;
    public static function grant_for( $course_id, $snapshot ) { return self::$grant; }
}
final class Plr_Share_Grant {
    /** @param int[] $rows @param int[] $attachments @param int[] $lifts Rows whose lock the grant lifts. */
    public function __construct( private array $rows, private array $attachments, private array $lifts = [] ) {}
    public function opens_row( $row_id ): bool { return in_array( (int) $row_id, $this->rows, true ); }
    public function opens_attachment( $attachment_id ): bool { return in_array( (int) $attachment_id, $this->attachments, true ); }
    public function lifts_lock( $row_id, $lock ): bool { return in_array( (int) $row_id, $this->lifts, true ); }
}

final class Plr_Course_Service {
    public function get_course_record( $course_id ) {
        $row = $GLOBALS['plr_courses'][ (int) $course_id ] ?? null;
        return null === $row ? null : (object) $row;
    }
}

final class Plr_Request implements ArrayAccess {
    public function __construct( private int $course_id, private array $params = [] ) {}
    public function get_param( $name ) { return $this->params[ $name ] ?? null; }
    public function offsetExists( mixed $offset ): bool { return 'id' === $offset; }
    public function offsetGet( mixed $offset ): mixed { return 'id' === $offset ? $this->course_id : null; }
    public function offsetSet( mixed $offset, mixed $value ): void {}
    public function offsetUnset( mixed $offset ): void {}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

$passes = 0;
function plr_assert( bool $condition, string $message ): void {
    global $passes;
    if ( ! $condition ) {
        fwrite( STDERR, "LMS public localization read test failed: {$message}\n" );
        exit( 1 );
    }
    $passes++;
}

/** Course 41: members only, a plain course. Course 42: self-paced, unit 20 dated. Course 43: public. */
$GLOBALS['plr_courses'] = [
    41 => [ 'id' => 41, 'title' => 'Members course', 'type' => 'course', 'units_open' => 'all', 'status' => 'published', 'published_revision_id' => 1, 'access_mode' => 'members', 'requires_enrollment' => 0, 'manager_user_id' => 7, 'instructor_id' => 0, 'content_revision' => 5 ],
    42 => [ 'id' => 42, 'title' => 'Dated course', 'type' => 'self-paced', 'units_open' => 'dated', 'status' => 'published', 'published_revision_id' => 1, 'access_mode' => 'members', 'requires_enrollment' => 0, 'manager_user_id' => 7, 'instructor_id' => 0, 'content_revision' => 6 ],
    43 => [ 'id' => 43, 'title' => 'Public course', 'type' => 'course', 'units_open' => 'all', 'status' => 'published', 'published_revision_id' => 1, 'access_mode' => 'public', 'requires_enrollment' => 0, 'manager_user_id' => 7, 'instructor_id' => 0, 'content_revision' => 7 ],
];

/**
 * A published snapshot: unit 10 and unit 20, a material on each and one course-level material.
 *
 * @param array $course    Snapshot course.
 * @param int   $unit_20_at Release instant of unit 20 ('' for none).
 */
function plr_snapshot( array $course, string $unit_20_at = '' ): array {
    $structure = '' === $unit_20_at ? [] : [ 'available_at' => [ [ 'syllabus_id' => 20, 'at' => $unit_20_at ] ] ];
    return [
        'course' => $course,
        'syllabus' => [
            [ 'id' => 10, 'parent_id' => 0 ],
            [ 'id' => 20, 'parent_id' => 0 ],
            [ 'id' => 21, 'parent_id' => 20 ],
        ],
        'attachments' => [
            [ 'id' => 101, 'syllabus_id' => 10 ],
            [ 'id' => 201, 'syllabus_id' => 20 ],
            [ 'id' => 301, 'syllabus_id' => 0 ],
        ],
        'structure' => $structure,
        'localizations' => [
            [ 'entity_type' => 'course', 'entity_id' => (int) $course['id'], 'language' => 'de', 'title' => 'Kurs', 'description' => 'Kursbeschreibung', 'status' => 'published' ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 10, 'language' => 'de', 'title' => 'Einheit eins', 'description' => 'Text der Einheit eins', 'status' => 'published' ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 20, 'language' => 'de', 'title' => 'Einheit zwei', 'description' => 'Text der Einheit zwei', 'status' => 'published' ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 21, 'language' => 'de', 'title' => 'Einheit zwei, Termin', 'description' => 'Termin der Einheit zwei', 'status' => 'published' ],
            [ 'entity_type' => 'attachment', 'entity_id' => 101, 'language' => 'de', 'title' => 'Material eins', 'description' => 'Materialtext eins', 'status' => 'published' ],
            [ 'entity_type' => 'attachment', 'entity_id' => 201, 'language' => 'de', 'title' => 'Material zwei', 'description' => 'Materialtext zwei', 'status' => 'published' ],
            [ 'entity_type' => 'attachment', 'entity_id' => 301, 'language' => 'de', 'title' => 'Kursmaterial', 'description' => 'Kursmaterialtext', 'status' => 'published' ],
        ],
        'content_revision' => (int) $course['content_revision'],
    ];
}

/**
 * Read the rows one viewer gets, keyed "type:id", with their title and description.
 *
 * @return array<string,array{title:string,description:string}>
 */
function plr_read( int $course_id, int $user_id, array $snapshot, ?object $grant = null ): array {
    $GLOBALS['plr_user']          = $user_id;
    $GLOBALS['plr_snapshots']     = [ $course_id => $snapshot ];
    $GLOBALS['plr_working_rows']  = $snapshot['localizations'];
    IARF_LMS_Share_Access::$grant = $grant;
    $controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
    $services = [
        'course_service' => new Plr_Course_Service(),
        'localization_service' => new IARF_LMS_Localization_Service(),
        'publication_service' => new IARF_LMS_Publication_Service(),
    ];
    foreach ( $services as $property => $service ) {
        ( new ReflectionProperty( IARF_LMS_API_Controller::class, $property ) )->setValue( $controller, $service );
    }
    $answer = $controller->get_localizations( new Plr_Request( $course_id ) );
    plr_assert( ! is_wp_error( $answer ), 'The read failed for user ' . $user_id . ' on course ' . $course_id . '.' );
    $rows = [];
    foreach ( $answer['localizations'] as $row ) {
        $rows[ $row['entity_type'] . ':' . $row['entity_id'] ] = [ 'title' => $row['title'], 'description' => $row['description'] ];
    }
    return $rows;
}

// 1. A signed-out visitor on a members-only course reads titles only, and no material.
$members = plr_snapshot( $GLOBALS['plr_courses'][41] );
$visitor = plr_read( 41, 0, $members );
plr_assert( [] === array_values( array_intersect( array_keys( $visitor ), [ 'attachment:101', 'attachment:201', 'attachment:301' ] ) ), 'A visitor read material rows of a members-only course.' );
plr_assert( 'Kursbeschreibung' === $visitor['course:41']['description'], 'A visitor lost the translated course description.' );
plr_assert( 'Einheit eins' === $visitor['syllabus:10']['title'] && '' === $visitor['syllabus:10']['description'], 'A visitor read a translated session description of a members-only course.' );
plr_assert( 'Einheit zwei' === $visitor['syllabus:20']['title'] && '' === $visitor['syllabus:20']['description'], 'A visitor did not get the translated session title of unit two.' );
plr_assert( 'Einheit zwei, Termin' === $visitor['syllabus:21']['title'] && '' === $visitor['syllabus:21']['description'], 'A visitor did not get the translated title of a time slot.' );
plr_assert( 4 === count( $visitor ), 'A visitor got rows beyond the course and its session titles.' );

// 2. A member who may open the content reads the texts, and a unit that is still locked is left out.
$dated = plr_snapshot( $GLOBALS['plr_courses'][42], '2099-01-01T00:00:00Z' );
$learner = plr_read( 42, 5, $dated );
plr_assert( 'Text der Einheit eins' === $learner['syllabus:10']['description'], 'A learner did not read the translated text of an open unit.' );
plr_assert( 'Materialtext eins' === $learner['attachment:101']['description'], 'A learner did not read the translated material of an open unit.' );
plr_assert( 'Kursmaterialtext' === $learner['attachment:301']['description'], 'A learner did not read the course-level material.' );
plr_assert( 'Einheit zwei' === $learner['syllabus:20']['title'] && '' === $learner['syllabus:20']['description'], 'A learner did not get the translated title of a locked unit, or read its text.' );
plr_assert( 'Einheit zwei, Termin' === $learner['syllabus:21']['title'] && '' === $learner['syllabus:21']['description'], 'A learner did not get the translated title of a time slot of a locked unit, or read its text.' );
plr_assert( ! isset( $learner['attachment:201'] ), 'A learner read a material of a unit that is still locked.' );

// 3. The same learner after the release date reads the unit it could not see before.
$released = plr_snapshot( $GLOBALS['plr_courses'][42], '2000-01-01T00:00:00Z' );
$after_release = plr_read( 42, 5, $released );
plr_assert( 'Text der Einheit zwei' === ( $after_release['syllabus:20']['description'] ?? null ), 'A released unit was still hidden from a learner.' );
plr_assert( 'Materialtext zwei' === ( $after_release['attachment:201']['description'] ?? null ), 'A released unit lost its material for a learner.' );

// 4. A manager keeps every row and text, the locked unit included (the edit branch).
$manager = plr_read( 42, 7, $dated );
plr_assert( 'Text der Einheit zwei' === ( $manager['syllabus:20']['description'] ?? null ), 'A manager lost a text of a locked unit.' );
plr_assert( 7 === count( $manager ), 'A manager did not get every row.' );

// 5. Visitors of an open course read the texts, as the course read shows them.
$open = plr_read( 43, 0, plr_snapshot( $GLOBALS['plr_courses'][43] ) );
plr_assert( 'Text der Einheit eins' === $open['syllabus:10']['description'], 'A visitor of an open course lost a session text.' );
plr_assert( 'Materialtext zwei' === $open['attachment:201']['description'], 'A visitor of an open course lost a material.' );

// 6. A share link opens its unit's texts and material, and nothing else.
$shared = plr_read( 41, 0, $members, new Plr_Share_Grant( [ 10 ], [ 101 ] ) );
plr_assert( 'Text der Einheit eins' === $shared['syllabus:10']['description'], 'A share link did not open the text of its unit.' );
plr_assert( 'Materialtext eins' === $shared['attachment:101']['description'], 'A share link did not open the material of its unit.' );
plr_assert( '' === $shared['syllabus:20']['description'] && ! isset( $shared['attachment:201'] ), 'A share link opened a unit it does not name.' );
plr_assert( ! isset( $shared['attachment:301'] ), 'A share link opened course-level material it does not name.' );

// 7. A share link to a locked unit opens its title; a lock the grant lifts opens its text, time slot and material too.
$held = plr_read( 42, 0, $dated, new Plr_Share_Grant( [ 20, 21 ], [ 201 ] ) );
plr_assert( 'Einheit zwei' === $held['syllabus:20']['title'] && '' === $held['syllabus:20']['description'], 'A share link read the text of a locked unit whose lock it does not lift.' );
plr_assert( ! isset( $held['attachment:201'] ), 'A share link read the material of a locked unit whose lock it does not lift.' );
$lifted = plr_read( 42, 0, $dated, new Plr_Share_Grant( [ 20, 21 ], [ 201 ], [ 20, 21 ] ) );
plr_assert( 'Text der Einheit zwei' === $lifted['syllabus:20']['description'], 'A share link that lifts a lock did not open the text of its unit.' );
plr_assert( 'Materialtext zwei' === ( $lifted['attachment:201']['description'] ?? null ), 'A share link that lifts a lock did not open the material of its unit.' );
plr_assert( 'Termin der Einheit zwei' === $lifted['syllabus:21']['description'], 'A share link that lifts a lock did not open the text of a time slot.' );

IARF_LMS_Share_Access::$grant = null;
fwrite( STDOUT, "LMS public localization read tests passed ({$passes} assertions).\n" );
