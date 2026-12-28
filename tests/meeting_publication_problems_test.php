<?php
/** Behaviour contract for publication problems: each one has its own translated sentence and names its field. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = 'default' ): string {
    $GLOBALS['publication_problem_translations'][] = [ 'text' => $text, 'domain' => $domain ];
    return $text;
}
function absint( mixed $value ): int { return abs( (int) $value ); }
function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_userdata( int $user_id ): object|false { return $user_id > 0 ? (object) [ 'ID' => $user_id ] : false; }
function iarf_default_iana_timezone(): string { return 'UTC'; }
function iarf_is_valid_iana_timezone( string $timezone ): bool { return in_array( $timezone, [ 'UTC', 'Europe/Warsaw' ], true ); }
function groups_get_group( mixed $args = [] ): object { unset( $args ); return (object) [ 'id' => 42, 'slug' => 'trustees', 'name' => 'Trustees', 'status' => 'public' ]; }
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): mixed { unset( $group_id, $key, $single ); return ''; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-publication-plan.php';

function publication_problem_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Publication problems test failed: {$message}\n" );
        exit( 1 );
    }
}

/** A draft that is not ready, with the payload shape the draft store keeps. */
function publication_problem_report( array $payload ): array {
    $report = ( new IARF_Meeting_Publication_Plan() )->preview( 42, array_merge( [ 'title' => 'Trustees', 'timezone' => 'UTC', 'schedule_mode' => 'undecided' ], $payload ) );
    publication_problem_assert( is_array( $report ), 'the preview returned no report' );
    return $report;
}

function publication_problem_find( array $problems, string $code ): ?array {
    foreach ( $problems as $problem ) {
        if ( $code === ( $problem['code'] ?? null ) ) return $problem;
    }
    return null;
}

$undecided = publication_problem_report( [ 'storage_provider' => 'local' ] );
$schedule = publication_problem_find( $undecided['errors'], 'missing_schedule' );
publication_problem_assert( null !== $schedule, 'an undecided schedule did not report its own problem code' );
publication_problem_assert( [ 'code', 'field', 'message' ] === array_keys( $schedule ), 'a problem does not carry exactly code, field and message' );
publication_problem_assert( 'schedule_mode' === $schedule['field'], 'the undecided schedule does not name its field' );
publication_problem_assert( 'Choose a date or a scheduling poll before publishing.' === $schedule['message'], 'the undecided schedule has the wrong sentence' );
publication_problem_assert( $undecided['blockers'] === $undecided['errors'], 'the preview does not list its problems as blockers' );

$drive = publication_problem_report( [ 'schedule_mode' => 'date', 'start_at' => '2030-01-10T18:00', 'storage_provider' => 'gdrive' ] );
$folder = publication_problem_find( $drive['errors'], 'missing_drive_folder' );
publication_problem_assert( null !== $folder && 'gdrive_parent_id' === $folder['field'], 'a Drive meeting without a folder does not name the folder field' );
publication_problem_assert( 'Choose a Google Drive folder for this meeting, or store its files on this site.' === $folder['message'], 'the missing folder has the wrong sentence' );

$agenda = publication_problem_report( [ 'schedule_mode' => 'date', 'start_at' => '2030-01-10T18:00', 'storage_provider' => 'local', 'create_agenda' => true ] );
$agendaProblem = publication_problem_find( $agenda['errors'], 'agenda_needs_drive' );
publication_problem_assert( null !== $agendaProblem && 'create_agenda' === $agendaProblem['field'], 'an agenda without Drive does not name its field' );

$poll = publication_problem_report( [ 'schedule_mode' => 'poll', 'storage_provider' => 'local', 'poll' => [ 'poll_options' => [ 'not a date', '2030-01-10 18:00' ] ] ] );
$option = publication_problem_find( $poll['errors'], 'invalid_option' );
publication_problem_assert( null !== $option && 'poll.poll_options.0' === $option['field'], 'an invalid poll option does not name its field' );
publication_problem_assert( 'Scheduling poll option 1 is not a valid date and time.' === $option['message'], 'an invalid poll option does not name its position' );

$sentenceByCode = [];
foreach ( array_merge( $undecided['errors'], $drive['errors'], $agenda['errors'], $poll['errors'] ) as $problem ) {
    publication_problem_assert( isset( $sentenceByCode[ $problem['code'] ] ) ? $sentenceByCode[ $problem['code'] ] === $problem['message'] : true, "a problem code has two sentences: {$problem['code']}" );
    $sentenceByCode[ $problem['code'] ] = $problem['message'];
}
publication_problem_assert( count( $sentenceByCode ) === count( array_unique( $sentenceByCode ) ), 'two different problems share one sentence' );

$translated = array_column( $GLOBALS['publication_problem_translations'] ?? [], 'domain', 'text' );
foreach ( $sentenceByCode as $message ) {
    $templates = array_values( array_filter( array_keys( $translated ), static fn( string $template ): bool => $template === $message || sprintf( $template, 1 ) === $message ) );
    publication_problem_assert( [] !== $templates && 'iarf-network' === $translated[ $templates[0] ], "a problem sentence bypassed translation: {$message}" );
}

echo "Publication problems tests passed.\n";
