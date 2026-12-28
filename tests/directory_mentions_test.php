<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['mention_actions'] = [];
$GLOBALS['mention_deliveries'] = [];
$GLOBALS['mention_meta'] = [];
$GLOBALS['mention_role_calls'] = [];
$GLOBALS['mention_rows'] = [];

class MentionActivity {
    public array $fields = [];
    public function __construct( int $id ) {
        foreach ( $GLOBALS['mention_activities'][ $id ] ?? [] as $key => $value ) $this->{$key} = $value;
        if ( isset( $this->id ) ) $this->id = (int) $this->id;
    }
}
class_alias( 'MentionActivity', 'BP_Activity_Activity' );

final class MentionDatabase {
    public string $last_error = '';
    public string $users = 'wp_users';
    public bool $failing = false;
    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
    public function prepare( $sql, ...$args ) {
        $index = 0;
        return preg_replace_callback( '/%[ds]/', static function( $match ) use ( &$index, $args ) {
            $value = $args[ $index ] ?? null;
            $index++;
            if ( '%d' === $match[0] ) return (string) (int) $value;
            return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
        }, (string) $sql );
    }
    private function quoted( string $sql, int &$pos ): string {
        $pos++;
        $value = '';
        $length = strlen( $sql );
        while ( $pos < $length ) {
            $character = $sql[ $pos++ ];
            if ( '\\' === $character && $pos < $length ) { $value .= $sql[ $pos++ ]; continue; }
            if ( "'" === $character ) break;
            $value .= $character;
        }
        return $value;
    }
    private function like( string $pattern, string $value ): bool {
        $regex = '';
        for ( $i = 0, $length = strlen( $pattern ); $i < $length; $i++ ) {
            $character = $pattern[ $i ];
            if ( '\\' === $character && $i + 1 < $length ) {
                $regex .= preg_quote( $pattern[ ++$i ], '/' );
            } elseif ( '%' === $character ) {
                $regex .= '.*';
            } elseif ( '_' === $character ) {
                $regex .= '.';
            } else {
                $regex .= preg_quote( $character, '/' );
            }
        }
        return 1 === preg_match( '/^' . $regex . '$/s', $value );
    }
    public function get_col( $query ) {
        $this->last_error = $this->failing ? 'Synthetic failure' : '';
        if ( $this->failing || ! preg_match( '/d\.field_id = (\d+)/', (string) $query, $field_match ) ) return [];
        mention_assert( str_contains( (string) $query, 'IN (SELECT u.ID FROM wp_users u WHERE u.user_status = 0)' ), 'Accounts that are not active were mentioned' );
        $field_id = (int) $field_match[1];
        $predicates = [];
        $offset = 0;
        while ( false !== ( $position = strpos( (string) $query, 'd.value ', $offset ) ) ) {
            $position += strlen( 'd.value ' );
            if ( str_starts_with( substr( (string) $query, $position ), 'LIKE ' ) ) {
                $position += 5;
                if ( "'" === ( (string) $query )[ $position ] ) {
                    $predicates[] = [ 'like', $this->quoted( (string) $query, $position ) ];
                } else {
                    $predicates[] = [ 'like', '' ];
                }
            } elseif ( str_starts_with( substr( (string) $query, $position ), "= '" ) ) {
                $position += 2;
                $predicates[] = [ 'in', [ $this->quoted( (string) $query, $position ) ] ];
            } elseif ( str_starts_with( substr( (string) $query, $position ), 'IN (' ) ) {
                $position += 4;
                $values = [];
                while ( $position < strlen( (string) $query ) && ')' !== ( (string) $query )[ $position ] ) {
                    if ( "'" === ( (string) $query )[ $position ] ) $values[] = $this->quoted( (string) $query, $position );
                    else $position++;
                }
                $predicates[] = [ 'in', $values ];
            }
            $offset = $position;
        }
        $users = [];
        foreach ( $GLOBALS['mention_rows'][ $field_id ] ?? [] as $user_id => $stored ) {
            foreach ( $predicates as [ $type, $expected ] ) {
                if ( 'in' === $type && in_array( $stored, $expected, true ) ) { $users[] = (int) $user_id; break; }
                if ( 'like' === $type && $this->like( $expected, $stored ) ) { $users[] = (int) $user_id; break; }
            }
        }
        return array_values( array_unique( $users ) );
    }
}
$GLOBALS['wpdb'] = new MentionDatabase();

function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function user_can( $user_id, $capability ) { return 'manage_options' === $capability && 99 === (int) $user_id; }
function bp_activity_get_meta( $activity_id, $key, $single = true ) { return $GLOBALS['mention_meta'][ (int) $activity_id ][ $key ] ?? ''; }
function bp_activity_update_meta( $activity_id, $key, $value ) { $GLOBALS['mention_meta'][ (int) $activity_id ][ $key ] = $value; return true; }
function bp_activity_find_mentions( $content ) { return []; }
function buddypress() { return (object) [ 'profile' => (object) [ 'table_name_data' => 'wp_bp_xprofile_data' ] ]; }
function iarf_notification_activity_is_force_notify_all( $activity ) { return false; }
function iarf_notification_schedule_action( $hook, $args, $delay = 0 ) { $GLOBALS['mention_actions'][] = [ $hook, $args, $delay ]; return true; }
function iarf_notification_defer_until_activity_quiet( $activity_id, $hook, $args ) {
    if ( 'iarf_async_notify_cohort_batch' === $hook ) {
        $GLOBALS['mention_deliveries'][] = $args;
        return 'deferred';
    }
    return 'ready';
}
function iarf_get_profile_field_id( string $role, array $aliases = [] ): int {
    $GLOBALS['mention_role_calls'][] = [ $role, $aliases ];
    return [ 'country' => 101, 'chapter' => 102, 'organisation' => 103 ][ $role ] ?? 0;
}
function is_wp_error( $value ) { return false; }
function bp_core_get_status_sql( string $prefix = '' ): string { return $prefix . 'user_status = 0'; }
function iarf_notification_schedule_retry( $hook, $args, $attempt ) { return $attempt < 5 && iarf_notification_schedule_action( $hook, $args, 30 ); }
/** A planning run only queues its cohorts. This sends them as the scheduler would, then forgets them. */
function run_queued_cohorts(): void {
    foreach ( $GLOBALS['mention_actions'] as [ $hook, $args ] ) {
        if ( 'iarf_async_notify_cohort_batch' === $hook ) {
            iarf_notify_cohort( $args[0], $args[1], new BP_Activity_Activity( (int) $args[2] ), $args[3], $args[4], $args[5], '', null, $args[7] );
        }
    }
    $GLOBALS['mention_actions'] = array_values( array_filter( $GLOBALS['mention_actions'], static fn( $job ) => 'iarf_async_notify_cohort_batch' !== $job[0] ) );
}
function __( $text, $domain = '' ) { return $text; }

final class IARF_Profile_Manager_Module {
    public function directory_settings(): object {
        return new class {
            public function current(): array {
                return [
                    'composition' => [
                        'value_rules' => [
                            [
                                'field_key' => 'profile.organisation',
                                'excluded_values' => [ "I'm an individual member", 'Patron' ],
                                'labels' => [],
                                'badges' => [
                                    [ 'value' => "I'm an individual member", 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ],
                                    [ 'value' => 'Patron', 'id' => 'patron', 'label' => 'Patrons', 'icon' => 'heart' ],
                                ],
                            ],
                        ],
                    ],
                    'catalogue' => [
                        'fields' => [
                            'profile.country' => [ 'semantic_role' => 'country', 'kind' => 'single_choice', 'source' => [ 'field_id' => 101 ] ],
                            'profile.chapter' => [ 'semantic_role' => 'chapter', 'kind' => 'multi_choice', 'source' => [ 'field_id' => 102 ] ],
                            'profile.organisation' => [ 'semantic_role' => 'organisation', 'kind' => 'single_choice', 'source' => [ 'field_id' => 103 ] ],
                        ],
                    ],
                ];
            }
        };
    }
}

function mention_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Directory mentions test failed: {$message}\n" );
        exit( 1 );
    }
}

// The watchdog helpers live in delivery.php, which this harness does not load. Stubbed as not queued, they leave each run to its own work.
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) { return false; }
function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {}
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';

$content = '<p><span data-id="country:Poland">Poland</span> '
    . '<span data-id="chapter:British Chapter">British Chapter</span> '
    . '<span data-id="chapter:Norwegian">Norwegian</span> '
    . '<span data-id="org:R&amp;D">R&amp;D</span> '
    . '<span data-id="type:individual">Individual</span> '
    . '<span data-id="badge:patron">Patron</span></p>';
$GLOBALS['mention_activities'][50] = [
    'id' => 50,
    'user_id' => 99,
    'content' => $content,
    'component' => 'activity',
    'type' => 'activity_update',
    'item_id' => 0,
    'secondary_item_id' => 0,
];
$GLOBALS['mention_rows'] = [
    101 => [ 1 => 'Poland', 2 => 'Norway', 3 => 'Poland' ],
    102 => [ 1 => serialize( [ 'British Chapter' ] ), 2 => serialize( [ 'British Chapter Extra' ] ), 3 => serialize( [ 'Norwegian', 'Côte d’Ivoire' ] ), 4 => serialize( [ 'Norwegian Nynorsk' ] ) ],
    103 => [ 4 => 'R&amp;D', 5 => "I'm an individual member", 6 => 'Patron' ],
];

iarf_handle_mentions( new BP_Activity_Activity( 50 ) );
$scheduled = [];
foreach ( $GLOBALS['mention_actions'] as [ $hook, $args ] ) {
    if ( 'iarf_async_mention_processing' === $hook ) $scheduled[] = [ $args[1], $args[2] ?? null ];
}
mention_assert( in_array( [ 'country', 'Poland' ], $scheduled, true ), 'Country marker was not scheduled' );
mention_assert( in_array( [ 'chapter', 'British Chapter' ], $scheduled, true ), 'Chapter marker was not scheduled' );
mention_assert( in_array( [ 'chapter', 'Norwegian' ], $scheduled, true ), 'Chapter marker was not scheduled' );
mention_assert( in_array( [ 'org', 'R&amp;D' ], $scheduled, true ), 'Organisation marker was not scheduled' );
mention_assert( in_array( [ 'badge', 'individual' ], $scheduled, true ), 'Legacy type:individual was not read as badge:individual' );
mention_assert( in_array( [ 'badge', 'patron' ], $scheduled, true ), 'Badge marker was not scheduled' );
mention_assert( ! in_array( [ 'individual', null ], $scheduled, true ), 'Legacy individual marker was scheduled under its old name' );
$processed = $GLOBALS['mention_meta'][50]['iarf_processed_mentions'] ?? [];
mention_assert( in_array( 'country:Poland', $processed, true ) && in_array( 'badge:individual', $processed, true ) && in_array( 'badge:patron', $processed, true ) && ! in_array( 'individual', $processed, true ), 'Processed marker names did not use badge:<id>' );

$expected = [
    [ 'country', 'Poland', [ 1, 3 ] ],
    [ 'chapter', 'British Chapter', [ 1 ] ],
    [ 'chapter', 'Norwegian', [ 3 ] ],
    [ 'org', 'R&amp;D', [ 4 ] ],
    [ 'badge', 'individual', [ 5 ] ],
    [ 'badge', 'patron', [ 6 ] ],
];
foreach ( $expected as [ $type, $value, $ids ] ) {
    $GLOBALS['mention_deliveries'] = [];
    iarf_process_mention_notification( 50, $type, $value );
    run_queued_cohorts();
    mention_assert( isset( $GLOBALS['mention_deliveries'][0] ), 'Mention processing did not deliver: ' . $type . ' ' . $value );
    mention_assert( $ids === $GLOBALS['mention_deliveries'][0][0], 'Mention matched wrong members for ' . $type . ' ' . $value . ': ' . json_encode( $GLOBALS['mention_deliveries'][0][0] ) );
}
$GLOBALS['mention_deliveries'] = [];
iarf_process_mention_notification( 50, 'badge', 'patron' );
run_queued_cohorts();
mention_assert( 'Patrons' === $GLOBALS['mention_deliveries'][0][7]['mention_value'] && 'patron' === $GLOBALS['mention_deliveries'][0][7]['mention_badge'], 'Badge mention detail lost its configured label' );
foreach ( $GLOBALS['mention_role_calls'] as [ $role, $aliases ] ) {
    mention_assert( [] === $aliases, 'Mention lookup used name aliases for ' . $role );
}

$GLOBALS['mention_actions'] = [];
$GLOBALS['mention_meta'][51] = [ 'iarf_processed_mentions' => [ 'individual' ] ];
$GLOBALS['mention_activities'][51] = array_merge( $GLOBALS['mention_activities'][50], [ 'id' => 51, 'content' => '<span data-id="type:individual">Legacy</span>' ] );
iarf_handle_mentions( new BP_Activity_Activity( 51 ) );
mention_assert( [] === $GLOBALS['mention_actions'], 'An old processed individual marker was scheduled again' );

// The mention is marked as dealt with before people are looked up, so a failed look-up has to come back.
foreach ( [ [ 'country', 'Poland' ], [ 'badge', 'patron' ] ] as [ $type, $value ] ) {
    $GLOBALS['wpdb']->failing = true;
    $GLOBALS['mention_actions'] = $GLOBALS['mention_deliveries'] = [];
    iarf_process_mention_notification( 50, $type, $value );
    mention_assert( [] === $GLOBALS['mention_deliveries'] && [ 'iarf_async_mention_processing', [ 50, $type, $value, 1 ], 30 ] === ( $GLOBALS['mention_actions'][0] ?? null ), 'A failed look-up was not tried again: ' . $type );
    $GLOBALS['wpdb']->failing = false;
    iarf_process_mention_notification( ...$GLOBALS['mention_actions'][0][1] );
    run_queued_cohorts();
    mention_assert( 1 === count( $GLOBALS['mention_deliveries'] ), 'The second look-up did not deliver: ' . $type );
}

// A long list of people is sent in batches. Each is still for them while the mention stands.
$standing = [
    [ 'country', 'Poland', [ 'mention_kind' => 'country', 'mention_value' => 'Poland' ] ],
    [ 'org', 'R&amp;D', [ 'mention_kind' => 'org', 'mention_value' => 'R&amp;D' ] ],
    [ 'badge', 'patron', [ 'mention_kind' => 'badge', 'mention_value' => 'Patrons', 'mention_badge' => 'patron' ] ],
    [ 'badge', 'individual', [ 'mention_kind' => 'badge', 'mention_value' => 'Individual', 'mention_badge' => 'individual' ] ],
    [ 'everyone', '', [ 'mention_kind' => 'everyone', 'mention_value' => '' ] ],
];
foreach ( $standing as [ $kind, $value, $detail ] ) {
    $body = 'everyone' === $kind ? '<span data-id="everyone">Everyone</span>' : $content;
    $GLOBALS['mention_activities'][52] = array_merge( $GLOBALS['mention_activities'][50], [ 'id' => 52, 'content' => $body ] );
    mention_assert( [ 61, 62 ] === iarf_mention_batch_targets_current( new BP_Activity_Activity( 52 ), [ 61, 62 ], 'new_at_mention', $detail ), 'A later batch was dropped: ' . $kind . ' ' . $value );
    $GLOBALS['mention_activities'][52]['content'] = 'The mention was taken back';
    mention_assert( [] === iarf_mention_batch_targets_current( new BP_Activity_Activity( 52 ), [ 61, 62 ], 'new_at_mention', $detail ), 'A mention that was taken back was sent: ' . $kind . ' ' . $value );
}

echo "Directory mentions test passed.\n";
