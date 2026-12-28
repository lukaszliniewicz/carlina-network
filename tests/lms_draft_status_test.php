<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );

final class Draft_Status_Fake_DB {
    public string $prefix = 'wp_';
    /** @var array<int,array> */
    public array $courses = [];
    /** @var array<int,array> */
    public array $revisions = [];

    public function prepare( $sql, ...$args ): string {
        $bindings = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
        $index = 0;
        return (string) preg_replace_callback( '/%[ds]/', static function ( $match ) use ( $bindings, &$index ) {
            $value = $bindings[ $index++ ];
            return '%d' === $match[0] ? (string) (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, (string) $sql );
    }

    public function get_row( $sql, $output = null ) {
        if ( preg_match( '/FROM wp_iarf_lms_courses WHERE id = (\d+)/', (string) $sql, $match ) ) {
            return $this->courses[ (int) $match[1] ] ?? null;
        }
        throw new RuntimeException( 'Unexpected get_row SQL: ' . $sql );
    }

    public function get_var( $sql ) {
        $sql = (string) $sql;
        if ( preg_match( "/SELECT id FROM wp_iarf_lms_course_revisions WHERE course_id = (\d+) AND revision_state = 'candidate'/", $sql, $match ) ) {
            $newest = 0;
            foreach ( $this->revisions as $id => $row ) {
                if ( (int) ( $row['course_id'] ?? 0 ) === (int) $match[1] && 'candidate' === ( $row['revision_state'] ?? '' ) ) {
                    $newest = max( $newest, (int) $id );
                }
            }
            return $newest > 0 ? $newest : null;
        }
        if ( preg_match( '/SELECT content_revision FROM wp_iarf_lms_course_revisions WHERE id = (\d+) AND course_id = (\d+)/', $sql, $match ) ) {
            $revision = $this->revisions[ (int) $match[1] ] ?? null;
            if ( null === $revision || (int) ( $revision['course_id'] ?? 0 ) !== (int) $match[2] ) return null;
            return (string) $revision['content_revision'];
        }
        throw new RuntimeException( 'Unexpected get_var SQL: ' . $sql );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-draft-status.php';

function draft_status_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS draft status test failed: {$message}\n" );
        exit( 1 );
    }
}

function draft_status_fixture( array $courses, array $revisions = [] ): Draft_Status_Fake_DB {
    $wpdb = new Draft_Status_Fake_DB();
    $wpdb->courses = $courses;
    $wpdb->revisions = $revisions;
    $GLOBALS['wpdb'] = $wpdb;
    return $wpdb;
}

// Live: the working draft is the published revision.
draft_status_fixture(
    [ 55 => [ 'content_revision' => 4, 'status' => 'published', 'published_revision_id' => 7 ] ],
    [ 7 => [ 'id' => 7, 'course_id' => 55, 'content_revision' => 4, 'revision_state' => 'published' ] ]
);
$live = IARF_LMS_Draft_Status::for_course( 55 );
draft_status_assert(
    [
        'state' => 'live',
        'draft_content_revision' => 4,
        'live_content_revision' => 4,
        'live_revision_id' => 7,
        'publishing_revision_id' => 0,
        'message' => 'The working draft is live (content revision 4).',
    ] === $live,
    'a published, matching draft must report live'
);

// Draft ahead: the working draft advances past the live revision.
draft_status_fixture(
    [ 55 => [ 'content_revision' => 5, 'status' => 'published', 'published_revision_id' => 7 ] ],
    [ 7 => [ 'id' => 7, 'course_id' => 55, 'content_revision' => 4, 'revision_state' => 'published' ] ]
);
$draft_ahead = IARF_LMS_Draft_Status::for_course( 55 );
draft_status_assert( 'draft_ahead' === $draft_ahead['state'] && 5 === $draft_ahead['draft_content_revision'] && 4 === $draft_ahead['live_content_revision'], 'an advanced draft must report draft_ahead with both revisions' );
draft_status_assert( 'Saved to the working draft (content revision 5). Visitors still see content revision 4 until a publication request succeeds.' === $draft_ahead['message'], 'draft_ahead message must name both revisions' );
draft_status_assert( 7 === $draft_ahead['live_revision_id'] && 0 === $draft_ahead['publishing_revision_id'], 'draft_ahead must name the live revision and no publication' );

// Publishing: a candidate revision exists and wins over the draft state.
draft_status_fixture(
    [ 55 => [ 'content_revision' => 5, 'status' => 'published', 'published_revision_id' => 7 ] ],
    [
        7 => [ 'id' => 7, 'course_id' => 55, 'content_revision' => 4, 'revision_state' => 'published' ],
        9 => [ 'id' => 9, 'course_id' => 55, 'content_revision' => 5, 'revision_state' => 'candidate' ],
        11 => [ 'id' => 11, 'course_id' => 55, 'content_revision' => 6, 'revision_state' => 'superseded' ],
    ]
);
$publishing = IARF_LMS_Draft_Status::for_course( 55 );
draft_status_assert( 'publishing' === $publishing['state'] && 9 === $publishing['publishing_revision_id'], 'a candidate revision must report publishing with its newest revision' );
draft_status_assert( 5 === $publishing['draft_content_revision'] && 4 === $publishing['live_content_revision'] && 7 === $publishing['live_revision_id'], 'publishing must still name the working and live revisions' );
draft_status_assert( 'Publication of content revision 5 is in progress. Poll publication_status until it is terminal.' === $publishing['message'], 'publishing message must name the candidate content revision' );

// Unpublished: no live revision yet.
draft_status_fixture( [ 55 => [ 'content_revision' => 1, 'status' => 'draft', 'published_revision_id' => 0 ] ] );
$unpublished = IARF_LMS_Draft_Status::for_course( 55 );
draft_status_assert(
    [
        'state' => 'unpublished',
        'draft_content_revision' => 1,
        'live_content_revision' => null,
        'live_revision_id' => 0,
        'publishing_revision_id' => 0,
        'message' => 'Saved to the working draft (content revision 1). This course has no live revision.',
    ] === $unpublished,
    'a never-published course must report unpublished'
);

// A published pointer whose revision row is missing is not a live revision.
draft_status_fixture( [ 55 => [ 'content_revision' => 2, 'status' => 'published', 'published_revision_id' => 404 ] ] );
$dangling = IARF_LMS_Draft_Status::for_course( 55 );
draft_status_assert( 'unpublished' === $dangling['state'] && null === $dangling['live_content_revision'] && 404 === $dangling['live_revision_id'], 'an unknown published revision must fall back to unpublished' );

// Missing course.
draft_status_fixture( [] );
draft_status_assert( null === IARF_LMS_Draft_Status::for_course( 55 ), 'a missing course must yield no draft status' );
draft_status_assert( null === IARF_LMS_Draft_Status::for_course( 0 ), 'a non-positive course ID must yield no draft status' );

echo "LMS draft status test passed.\n";
