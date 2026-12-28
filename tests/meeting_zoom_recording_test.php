<?php
/** Each Zoom recording of a meeting is kept as its own artefact; a repeated event leaves a manager's title and sharing choice alone. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

function add_action( mixed ...$args ): void {}
function add_filter( mixed ...$args ): void {}
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function esc_url_raw( mixed $value ): string { return preg_match( '~^https?://~', (string) $value ) ? (string) $value : ''; }
function current_time( string $type ): string { unset( $type ); return '2026-12-25 10:00:00'; }

/** Rows of the two meeting tables; prepared arguments are matched in order, as the queries bind them. */
final class Zoom_Recording_Test_WPDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $meetings = [];
    public array $artifacts = [];
    private int $next_id = 1;

    public function prepare( string $query, mixed ...$args ): array { return [ 'query' => $query, 'args' => $args ]; }
    public function get_row( mixed $prepared ): ?object {
        foreach ( $this->meetings as $row ) {
            if ( (string) $row['zoom_meeting_id'] === (string) $prepared['args'][0] ) return (object) $row;
        }
        return null;
    }
    public function get_var( mixed $prepared ): int {
        $args = $prepared['args'];
        foreach ( $this->artifacts as $row ) {
            if ( (int) $row['meeting_id'] !== (int) $args[0] || 'recording' !== $row['kind'] || 'zoom_webhook' !== $row['origin'] ) continue;
            if ( isset( $args[1] ) && $row['url'] !== $args[1] ) continue;
            return (int) $row['id'];
        }
        return 0;
    }
    public function insert( string $table, array $data ): int {
        unset( $table );
        $this->insert_id = $this->next_id++;
        $this->artifacts[ $this->insert_id ] = array_merge( [ 'id' => $this->insert_id ], $data );
        return 1;
    }
    public function update( string $table, array $data, array $where ): int {
        unset( $table );
        $id = (int) $where['id'];
        if ( ! isset( $this->artifacts[ $id ] ) ) return 0;
        $this->artifacts[ $id ] = array_merge( $this->artifacts[ $id ], $data );
        return 1;
    }
}

$GLOBALS['wpdb'] = new Zoom_Recording_Test_WPDB();
$GLOBALS['wpdb']->meetings = [
    5 => [ 'id' => 5, 'group_id' => 42, 'zoom_meeting_id' => '98765', 'title' => 'Board' ],
];
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/meetings-core.php';

function zoom_recording_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Zoom recording test failed: {$message}\n" );
        exit( 1 );
    }
}

$one = 'https://zoom.example.test/rec/one';
$two = 'https://zoom.example.test/rec/two';

iarf_meetings_handle_zoom_recording_completed( '98765', $one );
zoom_recording_assert( 1 === count( $GLOBALS['wpdb']->artifacts ), 'the first recording is stored' );
zoom_recording_assert( 'Zoom Recording' === $GLOBALS['wpdb']->artifacts[1]['title'] && 0 === (int) $GLOBALS['wpdb']->artifacts[1]['shared_with_calendar'], 'a new recording starts with the default title and no calendar sharing' );

// A manager names the recording and shares it with the calendar.
$GLOBALS['wpdb']->artifacts[1]['title'] = 'Board recording';
$GLOBALS['wpdb']->artifacts[1]['shared_with_calendar'] = 1;

iarf_meetings_handle_zoom_recording_completed( '98765', $one );
zoom_recording_assert( 1 === count( $GLOBALS['wpdb']->artifacts ), 'Zoom sending the same recording again adds no second row' );
zoom_recording_assert( 'Board recording' === $GLOBALS['wpdb']->artifacts[1]['title'] && 1 === (int) $GLOBALS['wpdb']->artifacts[1]['shared_with_calendar'], 'a repeated event keeps the title and sharing choice' );

// The meeting is stopped and started again: its second recording is kept beside the first.
iarf_meetings_handle_zoom_recording_completed( '98765', $two );
zoom_recording_assert( 2 === count( $GLOBALS['wpdb']->artifacts ), 'a second recording of the meeting is stored as its own row' );
zoom_recording_assert( $one === $GLOBALS['wpdb']->artifacts[1]['url'] && 'Board recording' === $GLOBALS['wpdb']->artifacts[1]['title'] && 1 === (int) $GLOBALS['wpdb']->artifacts[1]['shared_with_calendar'], 'the first recording keeps its link, title and sharing choice' );
zoom_recording_assert( $two === $GLOBALS['wpdb']->artifacts[2]['url'] && 'Zoom Recording' === $GLOBALS['wpdb']->artifacts[2]['title'], 'the second recording has its own link' );

iarf_meetings_handle_zoom_recording_completed( '00000', $two );
zoom_recording_assert( 2 === count( $GLOBALS['wpdb']->artifacts ), 'a recording for an unknown Zoom meeting is ignored' );

echo "Zoom recording tests passed.\n";
