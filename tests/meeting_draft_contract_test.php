<?php
/** Isolated behavior checks for the meeting draft payload contract. */

if ( PHP_SAPI !== 'cli' ) exit( 1 );
define( 'ABSPATH', __DIR__ . '/' );
define( 'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH', 5000 );
define( 'IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH', 160 );

final class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function __( string $text, string $domain = 'default' ): string { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function wp_kses_post( $value ) {
    $value = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value );
    return strip_tags( $value, '<p><br><strong><em><a><ul><ol><li>' );
}
function esc_url_raw( $value ) {
    $value = trim( (string) $value );
    if ( '' === $value || preg_match( '/^\s*(?:javascript|data):/i', $value ) ) return '';
    return filter_var( $value, FILTER_SANITIZE_URL );
}
function iarf_is_valid_iana_timezone( $timezone ) {
    return is_string( $timezone ) && ( 'UTC' === $timezone || in_array( $timezone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) );
}
function iarf_meetings_sanitize_audience( $audience ) { return in_array( $audience, [ 'network_members', 'public' ], true ) ? $audience : 'network_members'; }
function iarf_meetings_sanitize_artifact_kind( $kind ) {
    return in_array( $kind, [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ], true ) ? $kind : 'other';
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meeting-draft-contract.php';

function draft_contract_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function draft_contract_invalid( $value, string $path ): void {
    draft_contract_assert( is_wp_error( $value ), "Expected invalid payload at {$path}." );
    draft_contract_assert( 'meeting_draft_invalid' === $value->get_error_code(), "Expected meeting_draft_invalid at {$path}." );
    draft_contract_assert( 'Invalid meeting draft.' === $value->get_error_message(), "Expected the shared invalid-data message at {$path}." );
    draft_contract_assert( 400 === ( $value->get_error_data()['status'] ?? null ), "Expected status 400 at {$path}." );
    draft_contract_assert( $path === ( $value->get_error_data()['path'] ?? null ), "Expected field path {$path}." );
}

$defaults = IARF_Meeting_Draft_Contract::defaults();
draft_contract_assert( '' === $defaults['title'] && '' === $defaults['description'] && '' === $defaults['announcement'], 'Text defaults must be empty.' );
draft_contract_assert( null === $defaults['start_at'] && 'UTC' === $defaults['timezone'] && 60 === $defaults['duration_minutes'], 'Scheduling defaults must allow an incomplete draft.' );
draft_contract_assert( 'gdrive' === $defaults['storage_provider'] && false === $defaults['export_to_calendar'], 'Storage and calendar defaults must match the contract.' );
draft_contract_assert( false === $defaults['create_agenda'] && false === $defaults['generate_zoom'] && false === $defaults['notify_all'], 'Optional setup defaults must be off.' );
draft_contract_assert( true === $defaults['share_zoom_with_calendar'] && true === $defaults['publish_activity'] && true === $defaults['send_notifications'] && true === $defaults['send_email_notifications'], 'Publication preference defaults must match the contract.' );
draft_contract_assert( 'undecided' === $defaults['schedule_mode'] && [] === $defaults['participant_user_ids'] && [] === $defaults['artifacts'], 'Incomplete scheduling and empty collections must be valid defaults.' );
draft_contract_assert( [] === $defaults['poll']['poll_options'], 'Poll options must default to empty.' );

$first = IARF_Meeting_Draft_Contract::normalize( [
    'title' => '  <b>Planning</b>  ',
    'description' => '<p>Useful <script>bad()</script><strong>notes</strong></p>',
    'announcement' => '<p>Next meeting</p>',
    'start_at' => '2026-11-05T13:00:00+01:00',
    'timezone' => 'Europe/Warsaw',
    'schedule_mode' => 'date',
    'participant_user_ids' => [ 12, '12', 18 ],
    'poll' => [ 'title' => 'Find a time', 'poll_options' => [ '2026-11-05 13:00', [ 'label' => 'Alternative' ] ] ],
    'artifacts' => [ [ 'kind' => 'agenda', 'title' => 'Agenda', 'create_google_file' => true, 'google_type' => 'doc' ] ],
] );
draft_contract_assert( ! is_wp_error( $first ), 'A partial draft with a date, poll intent and document instruction should normalize.' );
draft_contract_assert( 'Planning' === $first['title'], 'Title must be sanitized as plain text.' );
draft_contract_assert( '<p>Useful <strong>notes</strong></p>' === $first['description'], 'Description must retain safe post HTML and remove unsafe tags.' );
draft_contract_assert( '2026-11-05T12:00:00+00:00' === $first['start_at'], 'A supplied date must be normalized to UTC ISO-8601.' );
draft_contract_assert( [ 12, 18 ] === $first['participant_user_ids'], 'Participant IDs must be positive and unique.' );
draft_contract_assert( 2 === count( $first['poll']['poll_options'] ), 'Poll options must be preserved as supplied.' );
draft_contract_assert( true === $first['artifacts'][0]['create_google_file'], 'Known artifact creation instructions must be preserved.' );

$partial = IARF_Meeting_Draft_Contract::normalize( [ 'announcement' => 'Updated copy' ], $first );
draft_contract_assert( ! is_wp_error( $partial ), 'A partial update should normalize.' );
draft_contract_assert( 'Planning' === $partial['title'] && [ 12, 18 ] === $partial['participant_user_ids'], 'Omitted fields must survive a partial update.' );
draft_contract_assert( $first['artifacts'] === $partial['artifacts'] && $first['poll']['poll_options'] === $partial['poll']['poll_options'], 'Omitted collections must survive a partial update.' );
draft_contract_assert( 'Updated copy' === $partial['announcement'], 'Supplied text must replace its previous value.' );

$replaced = IARF_Meeting_Draft_Contract::normalize( [
    'participant_user_ids' => [],
    'artifacts' => [],
    'poll' => [ 'poll_options' => [] ],
], $first );
draft_contract_assert( ! is_wp_error( $replaced ), 'Empty replacement collections are allowed.' );
draft_contract_assert( [] === $replaced['participant_user_ids'] && [] === $replaced['artifacts'] && [] === $replaced['poll']['poll_options'], 'Supplied collections must replace completely, including with empty arrays.' );
draft_contract_assert( 'Find a time' === $replaced['poll']['title'], 'A partial poll-object update must preserve omitted poll properties.' );

$empty = IARF_Meeting_Draft_Contract::normalize( [] );
draft_contract_assert( ! is_wp_error( $empty ) && '' === $empty['title'] && null === $empty['start_at'] && [] === $empty['poll']['poll_options'], 'An incomplete draft is a valid normalized payload.' );
$selected = IARF_Meeting_Draft_Contract::normalize( [ 'notification_audience' => 'selected', 'participant_user_ids' => [] ] );
draft_contract_assert( ! is_wp_error( $selected ) && 'selected' === $selected['notification_audience'], 'Selected audience may be saved without selected participants.' );
$poll_mode = IARF_Meeting_Draft_Contract::normalize( [ 'schedule_mode' => 'poll', 'poll' => [ 'poll_options' => [] ] ] );
draft_contract_assert( ! is_wp_error( $poll_mode ) && 'poll' === $poll_mode['schedule_mode'], 'A poll may be saved before it has options.' );

draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'state' => 'published' ] ), '/state' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'expected_revision' => 2 ] ), '/expected_revision' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'title' => [ 'injected' ] ] ), '/title' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'duration_minutes' => 0 ] ), '/duration_minutes' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'duration_minutes' => 1441 ] ), '/duration_minutes' );
$whole_day = IARF_Meeting_Draft_Contract::normalize( [ 'duration_minutes' => 1440 ] );
draft_contract_assert( ! is_wp_error( $whole_day ) && 1440 === $whole_day['duration_minutes'], 'A meeting may last a whole day.' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'timezone' => 'Mars/Olympus' ] ), '/timezone' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'start_at' => 'not a date at all ???' ] ), '/start_at' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'announcement' => str_repeat( 'x', 5001 ) ] ), '/announcement' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'notification_subject' => str_repeat( 'x', 161 ) ] ), '/notification_subject' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'zoom_join_url' => 'javascript:alert(1)' ] ), '/zoom_join_url' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'artifacts' => [ [ 'path' => '/private/file' ] ] ] ), '/artifacts/0/path' );
draft_contract_invalid( IARF_Meeting_Draft_Contract::normalize( [ 'poll' => [ 'settings' => [ 'token' => 'attacker-controlled' ] ] ] ), '/poll/settings/token' );

fwrite( STDOUT, "meeting_draft_contract_test: PASS\n" );
