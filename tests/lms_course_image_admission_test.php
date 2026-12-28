<?php

declare(strict_types=1);

/**
 * Course image admission, run on the plugin's own classes.
 *
 * Only the WordPress and media-registry boundary is stubbed, from the fixture
 * below. The admission rule, the refusal answer, the publish guard and the
 * cover and session identity checks are the plugin's code.
 */

define( 'ABSPATH', __DIR__ . '/' );

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';

$GLOBALS['fx'] = [
    // Users: 1 is a course author for course 55; 2 is another member who owns
    // the private files; 3 is an administrator; 5 is an editor who may edit file 101
    // without being an administrator; 0 is a system context. current_user is the
    // person publishing in a check that sets it.
    'admins' => [ 3 ],
    'editable' => [ 5 => [ 101 ] ],
    'current_user' => 0,
    'course_workers' => [ 55 => [ 1 ], 77 => [ 4 ] ],
    'network' => [ 101, 102, 103, 104, 105, 106, 108, 109, 110, 111, 112, 113 ],
    'posts' => [
        101 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        102 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        103 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        104 => [ 'type' => 'attachment', 'mime' => 'application/pdf', 'author' => 2 ],
        105 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        106 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 1 ],
        107 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 3 ],
        108 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        109 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        110 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        111 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 1 ],
        112 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        113 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 2 ],
        114 => [ 'type' => 'attachment', 'mime' => 'image/jpeg', 'author' => 0 ],
    ],
    // Registered objects: a private file, a members-only file, a public file, a
    // non-image private file, a chat file, a course's working image, a group file.
    'objects_by_attachment' => [
        101 => [ 'id' => 1001, 'legacy_attachment_id' => 101, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        102 => [ 'id' => 1002, 'legacy_attachment_id' => 102, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        103 => [ 'id' => 1003, 'legacy_attachment_id' => 103, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        104 => [ 'id' => 1004, 'legacy_attachment_id' => 104, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        108 => [ 'id' => 1008, 'legacy_attachment_id' => 108, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        109 => [ 'id' => 1009, 'legacy_attachment_id' => 109, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        110 => [ 'id' => 1010, 'legacy_attachment_id' => 110, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        111 => [ 'id' => 1011, 'legacy_attachment_id' => 111, 'owner_user_id' => 1, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        112 => [ 'id' => 1012, 'legacy_attachment_id' => 112, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        113 => [ 'id' => 1013, 'legacy_attachment_id' => 113, 'owner_user_id' => 2, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
        114 => [ 'id' => 1014, 'legacy_attachment_id' => 114, 'owner_user_id' => 0, 'state' => 'ready', 'kind' => 'lms_image', 'source_generation' => 1 ],
    ],
    'references' => [
        1002 => [ [ 'object_id' => 1002, 'reference_type' => 'library_item', 'reference_id' => 5, 'reference_sub_id' => 0, 'role' => 'figure', 'visibility' => 'members', 'owner_user_id' => 2, 'group_id' => 0 ] ],
        1003 => [ [ 'object_id' => 1003, 'reference_type' => 'library_item', 'reference_id' => 6, 'reference_sub_id' => 0, 'role' => 'figure', 'visibility' => 'public', 'owner_user_id' => 2, 'group_id' => 0 ] ],
        1008 => [ [ 'object_id' => 1008, 'reference_type' => 'chat_thread', 'reference_id' => 12, 'reference_sub_id' => 44, 'role' => 'message_attachment', 'visibility' => 'chat_private', 'owner_user_id' => 2, 'group_id' => 0 ] ],
        1009 => [ [ 'object_id' => 1009, 'reference_type' => 'lms_course', 'reference_id' => 55, 'reference_sub_id' => 0, 'role' => 'image_working', 'visibility' => 'user_private', 'owner_user_id' => 2, 'group_id' => 0 ] ],
        1010 => [ [ 'object_id' => 1010, 'reference_type' => 'group', 'reference_id' => 9, 'reference_sub_id' => 0, 'role' => 'figure', 'visibility' => 'group_private', 'owner_user_id' => 2, 'group_id' => 9 ] ],
        1012 => [ [ 'object_id' => 1012, 'reference_type' => 'lms_course', 'reference_id' => 77, 'reference_sub_id' => 5, 'role' => 'image_published', 'visibility' => 'public', 'owner_user_id' => 2, 'group_id' => 0 ] ],
        1013 => [ [ 'object_id' => 1013, 'reference_type' => 'lms_course', 'reference_id' => 55, 'reference_sub_id' => 5, 'role' => 'image_published', 'visibility' => 'public', 'owner_user_id' => 2, 'group_id' => 0 ] ],
        1014 => [ [ 'object_id' => 1014, 'reference_type' => 'lms_course', 'reference_id' => 55, 'reference_sub_id' => 6, 'role' => 'image_published', 'visibility' => 'public', 'owner_user_id' => 0, 'group_id' => 0 ] ],
    ],
    'urls' => [ 'https://site.test/wp-content/uploads/private-101.jpg' => 101 ],
];

final class WP_Error {
    public string $code;
    public string $message;
    public array $data;

    public function __construct( string $code = '', string $message = '', $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = (array) $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function absint( $value ): int {
    return abs( (int) $value );
}

function sanitize_key( $value ): string {
    return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
}

function get_current_user_id(): int {
    return (int) ( $GLOBALS['fx']['current_user'] ?? 0 );
}

function get_post_type( $id ) {
    return $GLOBALS['fx']['posts'][ (int) $id ]['type'] ?? false;
}

function get_post_mime_type( $id ): string {
    return (string) ( $GLOBALS['fx']['posts'][ (int) $id ]['mime'] ?? '' );
}

function get_post_field( $field, $id ) {
    return $GLOBALS['fx']['posts'][ (int) $id ]['author'] ?? 0;
}

function user_can( $user, $capability, ...$args ): bool {
    $user = (int) $user;
    if ( $user < 1 ) {
        return false;
    }
    if ( 'manage_options' === $capability ) {
        return in_array( $user, $GLOBALS['fx']['admins'], true );
    }
    if ( 'edit_post' === $capability ) {
        $attachment = (int) ( $args[0] ?? 0 );
        return in_array( $user, $GLOBALS['fx']['admins'], true )
            || in_array( $attachment, $GLOBALS['fx']['editable'][ $user ] ?? [], true );
    }
    // WordPress lets a logged-in author read attachments and upload media. The
    // old refusal relied on exactly these two, so the fixture grants them.
    return in_array( $capability, [ 'read_post', 'upload_files' ], true );
}

function iarf_is_network_app_media_attachment( $attachment_id ): bool {
    return in_array( (int) $attachment_id, $GLOBALS['fx']['network'], true );
}

function wp_get_attachment_image_src( $attachment_id, $size = 'thumbnail' ) {
    return [ 'https://site.test/wp-content/uploads/' . (int) $attachment_id . '.jpg', 1200, 800 ];
}

function wp_get_attachment_url( $attachment_id ): string {
    return 'https://site.test/wp-content/uploads/' . (int) $attachment_id . '.jpg';
}

function wp_get_attachment_image_srcset( $attachment_id, $size = 'thumbnail' ): string {
    return '';
}

function wp_get_attachment_image_sizes( $attachment_id, $size = 'thumbnail' ): string {
    return '';
}

function wp_get_attachment_metadata( $attachment_id ): array {
    return [ 'width' => 1200, 'height' => 800, 'filesize' => 1 ];
}

function get_post_meta( $id, $key = '', $single = false ) {
    return '';
}

function get_the_title( $id ): string {
    return 'Title ' . (int) $id;
}

function get_attached_file( $id ): string {
    return '/uploads/' . (int) $id . '.jpg';
}

function esc_url_raw( $url, $protocols = null ): string {
    return (string) $url;
}

function wp_parse_url( $url, $component = -1 ) {
    return parse_url( (string) $url, $component );
}

function attachment_url_to_postid( $url ): int {
    return (int) ( $GLOBALS['fx']['urls'][ (string) $url ] ?? 0 );
}

function wp_json_encode( $value, $flags = 0 ) {
    return json_encode( $value, $flags );
}

final class IARF_Media_Registry {
    public static function get_object_by_attachment_id( $attachment_id ) {
        return $GLOBALS['fx']['objects_by_attachment'][ (int) $attachment_id ] ?? null;
    }

    public static function get_object_by_uuid( $uuid ) {
        return null;
    }

    public static function get_references( $object_id ): array {
        return $GLOBALS['fx']['references'][ (int) $object_id ] ?? [];
    }

    public static function get_variant( $object_id, $profile ) {
        return null;
    }
}

final class IARF_Media_Delivery_Service {
    public static function url_for( $object, $profile ): string {
        return 'https://media.test/' . (int) $object['id'] . '/' . $profile . '.jpg';
    }
}

final class IARF_LMS_Access_Policy {
    public static function can_work_with_course_id( $course_id, $user_id = null ): bool {
        return in_array( (int) $user_id, $GLOBALS['fx']['course_workers'][ (int) $course_id ] ?? [], true );
    }

    public static function course( $course_id ) {
        return null;
    }
}

require_once $plugin . '/inc/services/class-media-access-policy.php';
require_once $plugin . '/inc/lms/services/class-course-image-media-service.php';
require_once $plugin . '/inc/lms/services/class-course-image-import-service.php';

$failures = [];
$passed = 0;

function admission_check( string $name, callable $check ): void {
    global $failures, $passed;
    try {
        $result = $check();
    } catch ( Throwable $error ) {
        $failures[] = $name . ' (threw ' . get_class( $error ) . ': ' . $error->getMessage() . ')';
        return;
    }
    if ( true === $result ) {
        $passed++;
        return;
    }
    $failures[] = $name . ( is_string( $result ) ? ' (' . $result . ')' : '' );
}

// Runs a check as another person, so the publish guard sees that person as the publisher.
function with_current_user( int $user_id, callable $check ) {
    $GLOBALS['fx']['current_user'] = $user_id;
    try {
        return $check();
    } finally {
        $GLOBALS['fx']['current_user'] = 0;
    }
}

function admitted( $attachment_id, $actor ): bool {
    return IARF_LMS_Course_Image_Import_Service::may_use_as_course_image( $attachment_id, $actor );
}

function refusal_is_missing_answer( $error ): bool {
    $missing = ( new IARF_LMS_Course_Image_Import_Service() )->validate_existing_attachment( 999, 1 );
    return is_wp_error( $error ) && is_wp_error( $missing )
        && $error->get_error_code() === $missing->get_error_code()
        && $error->get_error_message() === $missing->get_error_message()
        && $error->get_error_data() === $missing->get_error_data();
}

function validate_error_code( $attachment_id, $actor ): string {
    $result = ( new IARF_LMS_Course_Image_Import_Service() )->validate_existing_attachment( $attachment_id, $actor );
    return is_wp_error( $result ) ? $result->get_error_code() : 'admitted';
}

// The admission rule: who may use an attachment as a course image.

admission_check( 'a private image of another member is refused to a course author', fn() => ! admitted( 101, 1 ) ?: 'it was admitted' );
admission_check( 'the owner may use their own private image', fn() => admitted( 101, 2 ) ?: 'owner refused' );
admission_check( 'an administrator may use a private image', fn() => admitted( 101, 3 ) ?: 'administrator refused' );
admission_check( 'a public image may be used by anyone', fn() => admitted( 103, 1 ) ?: 'public image refused' );
admission_check( 'a members-only image of another member is refused', fn() => ! admitted( 102, 1 ) ?: 'members-only image was admitted' );
admission_check( 'a chat file is refused to a course author', fn() => ! admitted( 108, 1 ) ?: 'chat file was admitted' );
admission_check( 'a group-private file is refused to a course author', fn() => ! admitted( 110, 1 ) ?: 'group-private file was admitted' );
admission_check( 'another course working image is not reusable by a course author', fn() => ! admitted( 109, 1 ) ?: 'working image of another course was admitted' );
admission_check( 'an unregistered Network file of another member is refused', fn() => ! admitted( 105, 1 ) ?: 'unregistered file was admitted' );
admission_check( 'an unregistered Network file of the actor is admitted to its author', fn() => admitted( 106, 1 ) ?: 'author refused' );
admission_check( 'a media-library file in the public uploads folder is public already', fn() => admitted( 107, 1 ) ?: 'public upload refused' );
admission_check( 'a missing attachment is not usable', fn() => ! admitted( 999, 1 ) ?: 'missing attachment admitted' );
admission_check( 'a system context may use only public images', fn() => ( ! admitted( 101, 0 ) && admitted( 103, 0 ) ) ?: 'system context rule differs' );

// The refusal answer: a refused id reads like an id that does not exist.

admission_check( 'a refused private image gets the missing-attachment answer', fn() => refusal_is_missing_answer( ( new IARF_LMS_Course_Image_Import_Service() )->validate_existing_attachment( 101, 1 ) ) ?: 'the refusal differs from a missing id: ' . validate_error_code( 101, 1 ) );
admission_check( 'a refused members-only image gets the missing-attachment answer', fn() => refusal_is_missing_answer( ( new IARF_LMS_Course_Image_Import_Service() )->validate_existing_attachment( 102, 1 ) ) ?: 'the refusal differs: ' . validate_error_code( 102, 1 ) );
admission_check( 'a refused private file that is not an image gets the missing-attachment answer', fn() => refusal_is_missing_answer( ( new IARF_LMS_Course_Image_Import_Service() )->validate_existing_attachment( 104, 1 ) ) ?: 'the refusal names the type: ' . validate_error_code( 104, 1 ) );
admission_check( 'an admitted image that is not an image still says so', fn() => validate_error_code( 104, 2 ) === 'course_image_invalid_type' ?: 'got ' . validate_error_code( 104, 2 ) );

// The publish guard: publishing may not make another member's private file public.

admission_check( 'publishing withholds a private file of another member', fn() => false === IARF_LMS_Course_Image_Media_Service::may_publish_object( $GLOBALS['fx']['objects_by_attachment'][101], 55 ) ?: 'it was published' );
admission_check( 'publishing a file of a course worker is allowed', fn() => true === IARF_LMS_Course_Image_Media_Service::may_publish_object( $GLOBALS['fx']['objects_by_attachment'][111], 55 ) ?: 'refused' );
admission_check( 'publishing a file already public is allowed', fn() => true === IARF_LMS_Course_Image_Media_Service::may_publish_object( $GLOBALS['fx']['objects_by_attachment'][103], 55 ) ?: 'refused' );
admission_check( 'a cover the course already published stays publishable when its owner has left the course', fn() => true === IARF_LMS_Course_Image_Media_Service::may_publish_object( $GLOBALS['fx']['objects_by_attachment'][113], 55 ) ?: 'withheld at the next publication' );
admission_check( 'a file public through another course is allowed', fn() => true === IARF_LMS_Course_Image_Media_Service::may_publish_object( $GLOBALS['fx']['objects_by_attachment'][112], 55 ) ?: 'refused' );
admission_check( 'a cover the course published stays publishable when it has no owner', fn() => true === IARF_LMS_Course_Image_Media_Service::may_publish_object( $GLOBALS['fx']['objects_by_attachment'][114], 55 ) ?: 'withheld at the next publication' );
admission_check( 'an author cannot publish a private file of another member that was never published', fn() => with_current_user( 1, fn() => false === IARF_LMS_Course_Image_Media_Service::may_publish_object( $GLOBALS['fx']['objects_by_attachment'][101], 55 ) ) ?: 'it was published' );
admission_check( "an editor who may edit another member's private file can publish it", fn() => with_current_user( 5, fn() => true === IARF_LMS_Course_Image_Media_Service::may_publish_object( $GLOBALS['fx']['objects_by_attachment'][101], 55 ) ) ?: 'refused' );

// The identity checks: only a changed identity is admitted.

$course_row = static fn( array $changes = [] ): object => (object) array_merge( [
    'image_attachment_id' => 0,
    'image_url' => '',
    'catalogue_image_attachment_id' => 0,
    'catalogue_image_url' => '',
    'instructor_image_attachment_id' => 0,
], $changes );

admission_check( 'a stored private cover kept on a re-save is not checked again', fn() => true === IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(
    $course_row( [ 'image_attachment_id' => 101 ] ),
    $course_row( [ 'image_attachment_id' => 101 ] ),
    1
) ?: 'an unchanged cover was refused' );
admission_check( 'a changed cover to another member\'s members-only image is refused', fn() => validate_error_code_from( IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(
    $course_row( [ 'image_attachment_id' => 0 ] ),
    $course_row( [ 'image_attachment_id' => 102 ] ),
    1
) ) === 'course_image_attachment_not_found' ?: 'the changed cover was not refused as missing' );
admission_check( 'a changed cover to a cover the author owns is admitted', fn() => true === IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(
    $course_row(),
    $course_row( [ 'image_attachment_id' => 111 ] ),
    1
) ?: 'the author\'s own image was refused' );
admission_check( 'a cover given as a URL to another member\'s private image is refused', fn() => validate_error_code_from( IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(
    $course_row(),
    $course_row( [ 'image_url' => 'https://site.test/wp-content/uploads/private-101.jpg' ] ),
    1
) ) === 'course_image_attachment_not_found' ?: 'the URL route admitted a private image' );
admission_check( 'a catalogue card given another member\'s private image is refused', fn() => validate_error_code_from( IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(
    $course_row(),
    $course_row( [ 'catalogue_image_attachment_id' => 101 ] ),
    1
) ) === 'course_image_attachment_not_found' ?: 'the catalogue card was admitted' );
admission_check( 'an author picture given another member\'s private image is refused', fn() => validate_error_code_from( IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(
    $course_row(),
    $course_row( [ 'instructor_image_attachment_id' => 101 ] ),
    1
) ) === 'course_image_attachment_not_found' ?: 'the author picture was admitted' );
admission_check( 'a new course with no image is admitted', fn() => true === IARF_LMS_Course_Image_Import_Service::admit_course_image_changes( (object) [], (object) [], 1 ) ?: 'refused' );

$session_items = static fn( array $item ): array => [ $item ];

admission_check( 'a stored session cover kept on a plan save is not checked again', fn() => true === IARF_LMS_Course_Image_Import_Service::admit_session_image_changes(
    [ 7 => 101 ],
    $session_items( [ 'id' => 7, 'image_attachment_id' => 101 ] ),
    1
) ?: 'an unchanged session cover was refused' );
admission_check( 'a session cover changed to another member\'s members-only image is refused', fn() => validate_error_code_from( IARF_LMS_Course_Image_Import_Service::admit_session_image_changes(
    [ 7 => 101 ],
    $session_items( [ 'id' => 7, 'image_attachment_id' => 102 ] ),
    1
) ) === 'course_image_attachment_not_found' ?: 'the session cover was not refused as missing' );
admission_check( 'a new session with another member\'s private image is refused', fn() => validate_error_code_from( IARF_LMS_Course_Image_Import_Service::admit_session_image_changes(
    [],
    $session_items( [ 'id' => null, 'image_attachment_id' => 101 ] ),
    1
) ) === 'course_image_attachment_not_found' ?: 'the new session cover was admitted' );
admission_check( 'an occurrence cover in a plan save is checked too', fn() => validate_error_code_from( IARF_LMS_Course_Image_Import_Service::admit_session_image_changes(
    [],
    $session_items( [ 'id' => 8, 'image_attachment_id' => 0, 'occurrences' => [ [ 'id' => null, 'image_attachment_id' => 101 ] ] ] ),
    1
) ) === 'course_image_attachment_not_found' ?: 'the occurrence cover was admitted' );
admission_check( 'a session cover that is not an integer is refused as invalid', fn() => validate_error_code_from( IARF_LMS_Course_Image_Import_Service::admit_session_image_changes(
    [],
    $session_items( [ 'id' => null, 'image_attachment_id' => '101' ] ),
    1
) ) === 'invalid_session_image' ?: 'a string id was not refused as invalid' );
admission_check( 'clearing a session cover needs no check', fn() => true === IARF_LMS_Course_Image_Import_Service::admit_session_image_changes(
    [ 7 => 101 ],
    $session_items( [ 'id' => 7, 'image_attachment_id' => 0 ] ),
    1
) ?: 'clearing was refused' );

function validate_error_code_from( $result ): string {
    return is_wp_error( $result ) ? $result->get_error_code() : 'admitted';
}

// Wiring the behaviour above depends on: the course, session and sync writers
// call these checks. The writers need the database, so their call sites are
// checked by reading their source.

$wiring = [
    'the course write checks its changed image identities' => [ 'inc/lms/services/class-course-draft-write-service.php', 'IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(' ],
    'the course create checks its image identities' => [ 'inc/lms/services/class-course-service.php', 'IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(' ],
    'the plan save checks its changed session covers' => [ 'inc/lms/services/class-course-draft-write-service.php', 'IARF_LMS_Course_Image_Import_Service::admit_session_image_changes(' ],
    'the publish reconciliation applies the publish guard' => [ 'inc/lms/services/class-course-image-media-service.php', 'self::may_publish_object( $object, $course_id )' ],
];
foreach ( $wiring as $name => [ $relative, $needle ] ) {
    $source = (string) file_get_contents( $plugin . '/' . $relative );
    admission_check( $name, fn() => str_contains( $source, $needle ) ?: 'no call to ' . $needle . ' in ' . $relative );
}

if ( $failures ) {
    fwrite( STDERR, "LMS course image admission failed:\n - " . implode( "\n - ", $failures ) . "\n" );
    exit( 1 );
}

echo 'LMS course image admission passed (' . $passed . " checks).\n";
