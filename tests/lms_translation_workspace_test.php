<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Error {
    private string $code;
    private string $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function wp_json_encode( $value, $flags = 0 ) {
    return json_encode( $value, (int) $flags );
}
function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function translation_workspace_assert( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS translation workspace test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

/* A draft save returns revisions and statuses, never translated text ------ */
$reply = IARF_LMS_API_Controller::project_translation_drafts_reply( [
    'localizations' => [
        [ 'id' => 5, 'entity_type' => 'course', 'entity_id' => 7, 'title' => 'Tytuł', 'description' => '<p>Treść</p>', 'language_code' => 'pl', 'language' => 'pl', 'status' => 'draft', 'workflow_status' => 'draft', 'revision' => 3, 'is_stale' => false ],
        [ 'id' => 6, 'entity_type' => 'syllabus', 'entity_id' => 9, 'title' => 'Inny', 'description' => 'desc', 'status' => 'draft', 'revision' => 1, 'is_stale' => true ],
    ],
    'updated' => 2,
    'unchanged' => 0,
    'content_revision' => 12,
] );
translation_workspace_assert( ! isset( $reply['localizations'][0]['title'] ) && ! isset( $reply['localizations'][0]['description'] ), 'a draft save returns no translated text' );
translation_workspace_assert( [ 'entity_type', 'entity_id', 'status', 'revision', 'is_stale' ] === array_keys( $reply['localizations'][0] ), 'the projection keeps only identity, status and revision' );
translation_workspace_assert( 'course' === $reply['localizations'][0]['entity_type'] && 7 === $reply['localizations'][0]['entity_id'] && 3 === $reply['localizations'][0]['revision'] && false === $reply['localizations'][0]['is_stale'], 'the first row keeps its identity and revision' );
translation_workspace_assert( 'syllabus' === $reply['localizations'][1]['entity_type'] && true === $reply['localizations'][1]['is_stale'], 'later rows keep the request order and staleness' );
translation_workspace_assert( 2 === $reply['updated'] && 0 === $reply['unchanged'] && 12 === $reply['content_revision'], 'the batch counters survive' );
translation_workspace_assert( ! str_contains( (string) json_encode( $reply ), 'Tytuł' ) && ! str_contains( (string) json_encode( $reply ), 'Treść' ), 'no translated title or description escapes' );

$service = new IARF_LMS_Localization_Service();
$normalize = new ReflectionMethod( IARF_LMS_Localization_Service::class, 'normalize_translation_batch_units' );
$normalize->setAccessible( true );

$source_hash = str_repeat( 'a', 64 );
$drafts = $normalize->invoke(
    $service,
    [
        [
            'entity_type' => 'syllabus',
            'entity_id' => 42,
            'source_hash' => strtoupper( $source_hash ),
            'title' => 'Translated title',
        ],
    ],
    true
);
translation_workspace_assert( ! is_wp_error( $drafts ), 'valid draft unit was rejected' );
translation_workspace_assert( $drafts[0]['source_hash'] === $source_hash, 'source hash was not normalized' );

$duplicate = $normalize->invoke(
    $service,
    [
        [ 'entity_type' => 'course', 'entity_id' => 7, 'source_hash' => $source_hash, 'title' => 'One' ],
        [ 'entity_type' => 'course', 'entity_id' => 7, 'source_hash' => $source_hash, 'description' => 'Two' ],
    ],
    true
);
translation_workspace_assert( is_wp_error( $duplicate ) && $duplicate->get_error_code() === 'duplicate_translation_unit', 'duplicate identities were accepted' );

$missing_text = $normalize->invoke(
    $service,
    [ [ 'entity_type' => 'course', 'entity_id' => 7, 'source_hash' => $source_hash ] ],
    true
);
translation_workspace_assert( is_wp_error( $missing_text ) && $missing_text->get_error_code() === 'translation_text_required', 'draft without title/description was accepted' );

$transition = $normalize->invoke(
    $service,
    [ [ 'entity_type' => 'course', 'entity_id' => 7, 'source_hash' => $source_hash ] ],
    false
);
translation_workspace_assert( ! is_wp_error( $transition ), 'identity-only review transition was rejected' );

// Canonical source/material hashes are exercised through real source reads in
// lms_translation_source_reader_test.php rather than a private hash helper.

echo "LMS translation workspace test passed.\n";
