<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Follow-ups in the lead's personal calendar, and their neutral external copy.
 */
if ( PHP_SAPI !== 'cli' ) exit( 1 );

require_once __DIR__ . '/fixtures/group_contacts_backend.php';

if ( ! function_exists( 'wp_trim_words' ) ) {
    function wp_trim_words( $value, $num_words = 55, $more = null ) {
        $words = preg_split( '/\s+/', trim( (string) $value ) ) ?: [];
        $kept = implode( ' ', array_slice( $words, 0, (int) $num_words ) );
        return count( $words ) > (int) $num_words ? $kept . ( null === $more ? '&hellip;' : $more ) : $kept;
    }
}

if ( ! function_exists( 'add_query_arg' ) ) {
    function add_query_arg( $args, $url = '' ) {
        $args = array_filter( (array) $args, static function ( $value ) {
            return '' !== $value;
        } );
        return (string) $url . ( str_contains( (string) $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
    }
}

$contacts_plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once $contacts_plugin . '/contacts/class-group-contacts-calendar-provider.php';
require_once $contacts_plugin . '/services/class-personal-calendar-task-provider-registry.php';
require_once $contacts_plugin . '/services/class-personal-calendar-service.php';

$from = '2026-09-01 00:00:00';
$to = '2026-10-01 00:00:00';

function contacts_calendar_ids( array $rows ): array {
    $ids = array_map( static function ( $row ) {
        return (string) ( $row['external_id'] ?? '' );
    }, $rows );
    sort( $ids );
    return $ids;
}

function contacts_calendar_sorted( array $ids ): array {
    $ids = array_map( 'strval', $ids );
    sort( $ids );
    return $ids;
}

function contacts_calendar_rows( int $user_id, string $from, string $to ): array {
    return IARF_Group_Contacts_Calendar_Provider::list_for_range( $user_id, $from, $to );
}

contacts_world();
contacts_group( 11, [ 'name' => 'International Engagement', 'slug' => 'international-engagement' ] );
contacts_member( 11, 7, 'member' );
contacts_member( 11, 8, 'member' );
contacts_member( 11, 10, 'banned' );
contacts_member( 11, 15, 'member' );

// Another group with contacts on, and two that must stay silent.
contacts_group( 12, [ 'name' => 'Calendar off', 'slug' => 'calendar-off' ] );
contacts_member( 12, 7 );
contacts_configure( 12, [ 'calendar' => 'off' ] );
contacts_group( 13, [ 'name' => 'Contacts off', 'slug' => 'contacts-off', 'enabled' => false ] );
contacts_member( 13, 7 );
contacts_group( 15, [ 'name' => 'Second group', 'slug' => 'second-group' ] );
contacts_member( 15, 7 );

// A lead who leaves and a lead who is banned.
contacts_group( 16, [ 'name' => 'Former lead', 'slug' => 'former-lead' ] );
contacts_member( 16, 17 );
contacts_group( 18, [ 'name' => 'Banned lead', 'slug' => 'banned-lead' ] );
contacts_member( 18, 19, 'banned' );

$kept_label = contacts_label( 11, 'Internal only', [ 'kept_from_external' => true ] );

$due = contacts_record( 11, 'Amina Yusuf', [
    'lead_user_id'  => 7,
    'next_step'     => 'Send the draft agenda',
    'next_step_due' => '2026-09-10',
] );
contacts_record( 11, 'Later', [ 'lead_user_id' => 7, 'next_step_due' => '2026-12-01' ] );
contacts_record( 11, 'Undated', [ 'lead_user_id' => 7, 'next_step' => 'Ask about the venue' ] );
contacts_record( 11, 'Trashed', [
    'lead_user_id'  => 7,
    'next_step_due' => '2026-09-15',
    'deleted_at'    => IARF_Group_Contacts_Store::now(),
] );
contacts_record( 11, 'Restricted', [
    'lead_user_id'  => 7,
    'next_step_due' => '2026-09-16',
    'view'          => [ 'roles' => [ 'moderators' ], 'users' => [] ],
] );
$kept = contacts_record( 11, 'Kept person', [
    'lead_user_id'  => 7,
    'next_step'     => 'Call the office',
    'next_step_due' => '2026-09-20',
    'labels'        => [ $kept_label ],
] );
contacts_record( 11, 'Other lead', [ 'lead_user_id' => 8, 'next_step_due' => '2026-09-12' ] );
contacts_record( 12, 'Calendar off record', [ 'lead_user_id' => 7, 'next_step_due' => '2026-09-14' ] );
contacts_record( 13, 'Feature off record', [ 'lead_user_id' => 7, 'next_step_due' => '2026-09-18' ] );
$second = contacts_record( 15, 'Grace Mwangi', [
    'lead_user_id'  => 7,
    'next_step'     => 'Confirm the interpreter',
    'next_step_due' => '2026-09-22',
] );
$left = $left = contacts_record( 16, 'Left group', [ 'lead_user_id' => 17, 'next_step_due' => '2026-09-23' ] );
$banned = contacts_record( 18, 'Banned lead record', [ 'lead_user_id' => 19, 'next_step_due' => '2026-09-24' ] );
contacts_unmember( 16, 17 );

// --- The lead, and nobody else -----------------------------------------

$rows = contacts_calendar_rows( 7, $from, $to );
check_same(
    contacts_calendar_sorted( [ 'contact-' . $due, 'contact-' . $kept, 'contact-' . $second ] ),
    contacts_calendar_ids( $rows ),
    'the lead sees one row per live record they lead, due in range, in every group that allows it'
);
check_same( 3, count( $rows ), 'out-of-range, undated, trashed, restricted, feature-off and calendar-off records must not project' );

$projected = [];
foreach ( $rows as $row ) $projected[ $row['external_id'] ] = $row;
$first = $projected[ 'contact-' . $due ];
check_same( 'Follow up with Amina Yusuf', $first['title'], 'the title names the person' );
check_same( 'Send the draft agenda', $first['description'], 'the description is the next step, unchanged' );
check_same( '2026-09-10', $first['due_at'], 'the due date is the record date' );
check_same( true, $first['all_day'], 'a follow-up is an all-day item' );
check_same( 'open', $first['status'], 'a follow-up is open' );
check_same( 7, $first['user_id'], 'the item belongs to the lead' );
check_same(
    'https://example.invalid/network/groups/international-engagement/address-book/' . $due,
    $first['action_url'],
    'the item links to the record page in the app'
);

$other_ids = contacts_calendar_ids( contacts_calendar_rows( 8, $from, $to ) );
check( ! in_array( 'contact-' . $due, $other_ids, true ), 'another member does not see the lead\'s follow-ups' );
check_same( 1, count( $other_ids ), 'another member sees only the record they lead' );

check_same( [], contacts_calendar_rows( 9, $from, $to ), 'someone outside the group sees nothing' );
check_same( [], contacts_calendar_rows( 17, $from, $to ), 'a lead who left the group sees nothing' );
check_same( [], contacts_calendar_rows( 19, $from, $to ), 'a banned lead sees nothing' );
check( ! in_array( 'contact-' . $left, contacts_calendar_ids( contacts_calendar_rows( 7, $from, $to ) ), true ), 'a record led by someone else is not projected for this person' );
check( ! in_array( 'contact-' . $banned, contacts_calendar_ids( contacts_calendar_rows( 7, $from, $to ) ), true ), 'a banned member\'s record is not projected for this person' );

// Site switch off: no query, no rows.
update_option( IARF_Group_Contacts_Settings::SITE_OPTION, '0' );
check_same( [], contacts_calendar_rows( 7, $from, $to ), 'a site that never switched contacts on projects nothing' );
update_option( IARF_Group_Contacts_Settings::SITE_OPTION, '1' );

// --- Agents and API clients --------------------------------------------

IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::AGENT );
contacts_configure( 11, [ 'api_access' => 'off' ] );
contacts_configure( 15, [ 'api_access' => 'off' ] );
check_same( [], contacts_calendar_rows( 7, $from, $to ), 'a group closed to agents projects nothing to an agent' );

contacts_configure( 15, [ 'api_access' => 'read_write' ] );
contacts_configure( 11, [ 'api_access' => 'read' ] );
$agent_ids = contacts_calendar_ids( contacts_calendar_rows( 7, $from, $to ) );
check( in_array( 'contact-' . $due, $agent_ids, true ), 'a reading agent still sees records it may read' );
check( in_array( 'contact-' . $second, $agent_ids, true ), 'a reading agent sees every group that allows it' );
check( ! in_array( 'contact-' . $kept, $agent_ids, true ), 'a record the group keeps from external services never reaches an agent' );

contacts_configure( 11, [ 'api_access' => 'read_write' ] );
IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::APP );

// --- The two keys through the registry ---------------------------------

IARF_Group_Contacts_Calendar_Provider::register_hooks();
$normalized = IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 7, $from, $to );
check( 3 === count( $normalized ), 'the registry passes every authorised row through' );
$by_external = [];
foreach ( $normalized as $row ) $by_external[ $row['external_id'] ] = $row;
check( isset( $by_external[ 'contact-' . $due ] ), 'the due record reached the registry' );
check_same( 'Contact follow-up due', $by_external[ 'contact-' . $due ]['external_title'], 'the neutral title survives normalization' );
check_same( false, $by_external[ 'contact-' . $due ]['external_hidden'], 'an ordinary record is not hidden externally' );
check_same( true, $by_external[ 'contact-' . $kept ]['external_hidden'], 'a kept-from-external record is flagged for external copies' );
check_same( 'task:group-contacts:contact-' . $due, $by_external[ 'contact-' . $due ]['id'], 'the provider key identifies the row' );
// --- External copies ---------------------------------------------------

$service = new IARF_Personal_Calendar_Service();
$item_method = new ReflectionMethod( $service, 'task_deadline_item' );
$item_method->setAccessible( true );
$ics_method = new ReflectionMethod( $service, 'calendar_to_ics' );
$ics_method->setAccessible( true );
$google_method = new ReflectionMethod( $service, 'google_calendar_url' );
$google_method->setAccessible( true );

$items = [];
foreach ( $normalized as $row ) {
    $item = $item_method->invoke( $service, $row );
    if ( $item ) $items[ $item['id'] ] = $item;
}
check( 3 === count( $items ), 'every registry row becomes a calendar item' );
$item = $items[ 'task:group-contacts:contact-' . $due ];
check_same( 'Follow up with Amina Yusuf', $item['title'], 'the app item keeps the real title' );
check_same( 'Send the draft agenda', $item['description'], 'the app item keeps the real description' );
check_same( 'Contact follow-up due', $item['external_title'], 'the item carries the neutral external title' );
check_same( 'Follow up with Kept person', $items[ 'task:group-contacts:contact-' . $kept ]['title'], 'a kept-from-external record still appears in the owner\'s own calendar' );

$ics = $ics_method->invoke( $service, array_values( $items ), 'Contacts calendar', true );
check( str_contains( $ics, 'SUMMARY:Contact follow-up due' ), 'an external copy says only that a contact follow-up is due' );
check( ! str_contains( $ics, 'Amina Yusuf' ), 'a subscription never carries the contact name' );
check( ! str_contains( $ics, 'Send the draft agenda' ), 'a subscription never carries the next step' );
check( ! str_contains( $ics, '/network/groups/' ), 'a subscription never carries the record link' );
check( ! str_contains( $ics, 'DTSTART;VALUE=DATE:20260920' ), 'records kept from external services stay out of the subscription' );
check_same( 2, substr_count( $ics, 'BEGIN:VEVENT' ), 'only the two visible records are written' );
check( str_contains( $ics, 'DTSTART;VALUE=DATE:20260910' ) && str_contains( $ics, 'DTSTART;VALUE=DATE:20260922' ), 'the visible follow-ups are dated' );

$google = $google_method->invoke( $service, $item );
check( '' !== $google, 'a visible follow-up offers a Google calendar link' );
parse_str( (string) parse_url( $google, PHP_URL_QUERY ), $google_query );
check_same( 'Contact follow-up due', $google_query['text'] ?? '', 'the Google link uses the neutral title' );
check( ! isset( $google_query['details'] ), 'the Google link sends no details' );
check( ! str_contains( $google, 'Amina' ) && ! str_contains( $google, urlencode( 'Send the draft agenda' ) ), 'the Google link carries neither name nor next step' );

check_same( '', $google_method->invoke( $service, $items[ 'task:group-contacts:contact-' . $kept ] ), 'a kept-from-external record offers no Google link at all' );

// --- A level kept through a lower one -------------------------------------

$kept_level = contacts_label( 15, 'Confidential', [ 'rank' => 1, 'kept_from_external' => true ] );
$higher_level = contacts_label( 15, 'Secret', [ 'rank' => 2 ] );
$levelled = contacts_record( 15, 'Levelled person', [
    'lead_user_id'  => 7,
    'next_step_due' => '2026-09-25',
    'labels'        => [ $higher_level ],
] );
$level_rows = [];
foreach ( IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 7, $from, $to ) as $row ) $level_rows[ $row['external_id'] ] = $row;
check( isset( $level_rows[ 'contact-' . $levelled ] ), 'a record above a kept level still reaches its lead in the app' );
check_same( true, $level_rows[ 'contact-' . $levelled ]['external_hidden'] ?? null, 'and is hidden from external copies: the flag on level 1 keeps level 2 too' );
check_same( false, $level_rows[ 'contact-' . $second ]['external_hidden'] ?? null, 'while a record of the same group without a level is not' );
IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::AGENT );
check( ! in_array( 'contact-' . $levelled, contacts_calendar_ids( contacts_calendar_rows( 7, $from, $to ) ), true ), 'and never reaches an agent' );
IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::APP );

// --- An incomplete schema (review, 5 December) ------------------------------

update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '1' );
$closed_from = count( $GLOBALS['wpdb']->statements );
check_same( [], contacts_calendar_rows( 7, $from, $to ), 'review: while the schema is not at this version the lead is given nothing' );
check_same( [], array_slice( $GLOBALS['wpdb']->statements, $closed_from ), 'review: and nothing is read' );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, IARF_Group_Contacts_Schema::DB_VERSION );
check( in_array( 'contact-' . $second, contacts_calendar_ids( contacts_calendar_rows( 7, $from, $to ) ), true ), 'review: and the follow-ups come back with it' );

finish( 'group_contacts_calendar_test' );
