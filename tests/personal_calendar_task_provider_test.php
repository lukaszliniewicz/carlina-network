<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );

function absint( $value ) { return abs( (int) $value ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
// Like WordPress: a trimmed text ends with $more, which defaults to the HTML entity &hellip;.
function wp_trim_words( $value, $num_words = 55, $more = null ) {
    $words = preg_split( '/\s+/', trim( (string) $value ) ) ?: array();
    $kept  = implode( ' ', array_slice( $words, 0, (int) $num_words ) );
    return count( $words ) > (int) $num_words ? $kept . ( null === $more ? '&hellip;' : $more ) : $kept;
}
function esc_url_raw( $value ) { return (string) $value; }
function home_url( $path = '/' ) { return 'https://network.example.test' . $path; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function do_action( ...$args ) { unset( $args ); }
function apply_filters( $tag, $value ) { unset( $tag ); return $value; }
class WP_Error {}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-task-provider-registry.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php';

$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Personal calendar task provider test failed: {$message}\n" );
        exit( 1 );
    }
};

$capabilities = IARF_Personal_Calendar_Task_Provider_Registry::capabilities();
$assert( false === $capabilities['available'], 'an absent optional provider must be a healthy unavailable capability' );
$assert( [] === $capabilities['providers'], 'an absent optional provider must not invent provider names' );

$seen_actor = 0;
$registered = IARF_Personal_Calendar_Task_Provider_Registry::register_provider( 'fake_tasks', array(
    'label' => 'Fake tasks',
    'list_callback' => static function ( $user_id, $from, $to ) use ( &$seen_actor ) {
        $seen_actor = (int) $user_id;
        return array(
            array(
                'external_id' => 'open-1',
                'title' => 'Open task',
                'description' => 'Actor-owned task ' . str_repeat( 'with a long description ', 10 ),
                'status' => 'open',
                'due_at' => '2026-09-10 12:00:00',
                'timezone' => 'UTC',
                'action_url' => 'https://example.test/tasks/open-1',
            ),
            array(
                'external_id' => 'progress-1',
                'title' => 'In progress task',
                'status' => 'in-progress',
                'due_at' => '2026-09-11',
                'timezone' => 'UTC',
                'all_day' => true,
            ),
            array(
                'external_id' => 'other-actor',
                'user_id' => 88,
                'title' => 'Other actor task',
                'status' => 'open',
                'due_at' => '2026-09-10 12:00:00',
                'timezone' => 'UTC',
            ),
            array(
                'external_id' => 'closed-1',
                'title' => 'Closed task',
                'status' => 'completed',
                'due_at' => '2026-09-10 12:00:00',
                'timezone' => 'UTC',
            ),
            array(
                'external_id' => 'outside-range',
                'title' => 'Later task',
                'status' => 'open',
                'due_at' => '2027-01-01 12:00:00',
                'timezone' => 'UTC',
            ),
        );
    },
) );
$assert( true === $registered, 'a provider with an explicit list callback should register' );

$rows = IARF_Personal_Calendar_Task_Provider_Registry::list_for_range(
    7,
    '2026-09-01 00:00:00',
    '2026-10-01 00:00:00'
);
$assert( 7 === $seen_actor, 'providers receive the actor whose calendar is being projected' );
$assert( 2 === count( $rows ), 'only dated open and in-progress tasks in range should project' );
$assert( 'task:fake_tasks:open-1' === $rows[0]['id'], 'task IDs must include provider and external identity' );
$assert( 'task:fake_tasks:progress-1' === $rows[1]['id'], 'in-progress tasks should remain eligible' );
$assert( 'in_progress' === $rows[1]['status'], 'status spelling must be normalized' );
$assert( true === $rows[1]['all_day'], 'all-day capability must be preserved' );
$assert( 'open-1' === $rows[0]['external_id'], 'external IDs must survive normalization' );
$assert(
    str_ends_with( $rows[0]['description'], '…' ) && ! str_contains( $rows[0]['description'], '&hellip;' ),
    'a trimmed description ends with a plain ellipsis, not an HTML entity the calendar shows as text'
);

$capabilities = IARF_Personal_Calendar_Task_Provider_Registry::capabilities();
$assert( true === $capabilities['available'], 'registered providers must advertise availability' );
$assert( [ 'fake_tasks' ] === $capabilities['providers'], 'capability metadata must expose only registered providers' );

$calendar_service = new IARF_Personal_Calendar_Service();
$personal_item_method = new ReflectionMethod( $calendar_service, 'personal_event_item' );
$personal_item_method->setAccessible( true );
$personal = $personal_item_method->invoke( $calendar_service, array(
    'id' => 41,
    'revision' => 3,
    'title' => 'Private planning',
    'description' => 'Only the owner can see this.',
    'location' => 'Home office',
    'all_day' => false,
    'starts_at' => '2026-09-12T10:00:00Z',
    'ends_at' => '2026-09-12T11:00:00Z',
    'timezone' => 'UTC',
) );
$assert( 'personal:41' === $personal['id'], 'personal item IDs must be actor-private identities' );
$assert( [ 'personal' ] === $personal['sources'], 'personal items must not acquire shared source labels' );
$assert( true === $personal['owner_actions']['can_edit'] && 3 === $personal['owner_actions']['revision'], 'personal items must expose revision-guarded owner actions' );
$assert( '' === $personal['action_url'], 'personal items must not navigate away from their private calendar surface' );

$task_item_method = new ReflectionMethod( $calendar_service, 'task_deadline_item' );
$task_item_method->setAccessible( true );
$task = $task_item_method->invoke( $calendar_service, $rows[0] );
$assert( 'task:fake_tasks:open-1' === $task['id'] && false === $task['reminder_supported'], 'task items must be stable and reminder-disabled' );

echo "Personal calendar task provider tests passed (" . count( $rows ) . " projected rows).\n";
