<?php
/** Behaviour contract for meeting descriptions: the stored text stays plain, and its paragraphs are made once, where the meeting leaves the server. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '' ) {}
    public function get_error_code(): string { return $this->code; }
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function wp_kses_post( mixed $value ): string { return (string) $value; }
/** Stand-in for WordPress's paragraph function: blank lines split paragraphs, and text that is already a paragraph is left as it is. */
function wpautop( string $text ): string {
    if ( str_starts_with( trim( $text ), '<p' ) ) return $text;
    $paragraphs = preg_split( "/\n\s*\n/", trim( $text ) ) ?: [];
    return implode( "\n", array_map( static fn( string $paragraph ): string => '<p>' . $paragraph . '</p>', $paragraphs ) );
}
function iarf_meetings_user_can_manage_group( int $user_id, int $group_id ): bool { unset( $user_id, $group_id ); return false; }
function get_current_user_id(): int { return 0; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';

function description_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Meeting description test failed: {$message}\n" );
        exit( 1 );
    }
}

/** A meeting row with the columns the read store returns. */
function description_row( ?string $description ): object {
    return (object) [
        'id' => 7, 'group_id' => 42, 'type_id' => 0, 'title' => 'Quarterly planning', 'description' => $description,
        'announcement' => '', 'status' => 'scheduled', 'start_at' => '2027-01-15 12:00:00', 'timezone' => 'Europe/Warsaw',
        'duration_minutes' => 60, 'scheduling_poll_id' => 0, 'scheduled_poll_option' => '', 'zoom_meeting_id' => null,
        'zoom_join_url' => null, 'zoom_passcode' => null, 'zoom_created' => 0, 'storage_provider' => 'local',
        'gdrive_parent_id' => null, 'gdrive_folder_id' => null, 'gdrive_folder_name' => null, 'activity_id' => 0,
        'calendar_event_id' => 0, 'calendar_category_id' => 0, 'export_to_calendar' => 0, 'calendar_audience' => 'network_members',
        'share_zoom_with_calendar' => 0, 'notify_all' => 0, 'created_by' => 1, 'created_at' => '2026-12-01 10:00:00',
        'updated_at' => '2026-12-01 10:00:00',
    ];
}

$format = new ReflectionMethod( IARF_Meetings_Service::class, 'format_meeting' );
$service = new IARF_Meetings_Service();
$stored = "Agenda:\nItem one\n\nItem two";
$meeting = $format->invoke( $service, description_row( $stored ), false );

description_assert( $stored === $meeting['description'], 'the stored description is returned as it was typed' );
description_assert( "<p>Agenda:\nItem one</p>\n<p>Item two</p>" === $meeting['description_html'], 'the paragraphs of the description are made once for the page' );

$empty = $format->invoke( $service, description_row( '' ), false );
description_assert( '' === $empty['description_html'], 'an empty description has no paragraphs' );

echo "Meeting description tests passed.\n";
