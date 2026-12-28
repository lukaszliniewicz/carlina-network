<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['notification_formatter_calls'] = [];
$GLOBALS['notification_formatter_result'] = null;
$GLOBALS['notification_manual_result'] = false;
$GLOBALS['notification_bp'] = new stdClass();

function add_filter( ...$args ): void {}
function buddypress(): object { return $GLOBALS['notification_bp']; }
function iarf_format_notification_manual( ...$args ) { return $GLOBALS['notification_manual_result']; }
function iarf_format_notification_for_reader( ...$args ) { return iarf_format_notification_manual( ...$args ); }
function apply_filters( string $hook, ...$args ) {
    $GLOBALS['notification_formatter_calls'][] = [ $hook, ...$args ];
    return $GLOBALS['notification_formatter_result'] ?? $args[0];
}

class Notification_Formatting_Response {
    public function __construct( private array $data ) {}
    public function get_data(): array { return $this->data; }
    public function set_data( array $data ): void { $this->data = $data; }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php';

function notification_formatting_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

$enrichment = IARF_API_Enrichment::instance();
$project = static function ( string $component, string $action, array $extra = [] ) use ( $enrichment ): array {
    $data = array_merge( [ 'id' => 51, 'component' => $component, 'action' => $action, 'is_new' => true ], $extra );
    $response = new Notification_Formatting_Response( $data );
    $object = (object) [
        'id' => 51, 'component_name' => $component, 'component_action' => $action,
        'item_id' => 72, 'secondary_item_id' => 93,
    ];
    $result = $enrichment->enrich_notification( $response, null, $object )->get_data();
    notification_formatting_assert( 51 === $result['id'] && true === $result['is_new'], 'Formatting must preserve notification identity and unread state.' );
    return $result;
};

// These are the two live missing-text shapes and the previously supported
// external component. All use the same producer-owned formatting contract.
foreach ( [
    [ 'pandatask', 'task_deadline' ],
    [ 'free_library', 'new_library_comment_rating' ],
    [ 'community_tour', 'tour_updated' ],
] as [ $component, $action ] ) {
    $GLOBALS['notification_formatter_calls'] = [];
    $GLOBALS['notification_formatter_result'] = [ 'text' => 'An event with its original title', 'link' => 'https://example.test/item/72#comment-93' ];
    $result = $project( $component, $action );
    notification_formatting_assert( $GLOBALS['notification_formatter_result'] === $result['bp_formatted'], "{$component}: producer text and exact destination must survive." );
    notification_formatting_assert(
        [ [ 'bp_notifications_get_notifications_for_user', $action, 72, 93, 1, 'array', $action, $component, 51 ] ] === $GLOBALS['notification_formatter_calls'],
        "{$component}: dispatch must carry all eight BuddyPress arguments in order."
    );
}

$GLOBALS['notification_formatter_calls'] = [];
$GLOBALS['notification_manual_result'] = [ 'text' => 'A meeting was scheduled', 'link' => '/network/groups/example/meetings/72' ];
$result = $project( 'activity', 'new_group_update' );
notification_formatting_assert( $GLOBALS['notification_manual_result'] === $result['bp_formatted'], 'Network meeting text and app destination must take precedence.' );
notification_formatting_assert( [] === $GLOBALS['notification_formatter_calls'], 'Resolved Network events must not invoke a competing provider.' );

$GLOBALS['notification_manual_result'] = false;
$existing = [ 'text' => 'Already formatted', 'link' => '/original' ];
$result = $project( 'pandatask', 'task_deadline', [ 'bp_formatted' => $existing ] );
notification_formatting_assert( $existing === $result['bp_formatted'], 'Existing complete formatting must be preserved.' );
notification_formatting_assert( [] === $GLOBALS['notification_formatter_calls'], 'Complete formatting must not be recomputed.' );

$result = $project( 'pandatask', 'task_deadline', [ 'bp_formatted' => [ 'text' => '', 'link' => '/partial' ] ] );
notification_formatting_assert( $GLOBALS['notification_formatter_result'] === $result['bp_formatted'], 'A link without text must still invoke the producer.' );

foreach ( [ null, false, [ 'text' => '' ], [ 'text' => '   ' ], [ 'text' => [ 'invalid' ] ] ] as $invalid ) {
    $GLOBALS['notification_formatter_result'] = $invalid;
    $result = $project( 'retired_plugin', 'internal_event_code' );
    notification_formatting_assert( ! isset( $result['bp_formatted'] ), 'Missing or malformed provider output must not become a fake label.' );
}

$GLOBALS['notification_formatter_result'] = 'A legacy formatted message';
$result = $project( 'legacy_plugin', 'internal_event_code' );
notification_formatting_assert( [ 'text' => 'A legacy formatted message', 'link' => '' ] === $result['bp_formatted'], 'A real string response may supply text, without guessing a destination.' );

$GLOBALS['notification_formatter_result'] = [ 'text' => 'Text only', 'link' => [ 'invalid' ] ];
$result = $project( 'external_plugin', 'event' );
notification_formatting_assert( '' === $result['bp_formatted']['link'], 'Malformed provider links must not reach the navigation contract.' );

$GLOBALS['notification_formatter_calls'] = [];
$native_calls = [];
$GLOBALS['notification_bp']->profile = (object) [
    'notification_callback' => static function ( ...$args ) use ( &$native_calls ): array {
        $native_calls[] = $args;
        return [ 'text' => 'Your profile was updated', 'link' => '/network/members/me' ];
    },
];
$result = $project( 'xprofile', 'profile_updated' );
notification_formatting_assert( 'Your profile was updated' === $result['bp_formatted']['text'], 'Registered native component callbacks must be honored.' );
notification_formatting_assert( [ [ 'profile_updated', 72, 93, 1, 'array', 51 ] ] === $native_calls, 'Native callbacks require the six-argument contract and xprofile alias.' );
notification_formatting_assert( [] === $GLOBALS['notification_formatter_calls'], 'Native component callbacks must not also dispatch external filters.' );

echo "Notification REST formatting tests passed.\n";
