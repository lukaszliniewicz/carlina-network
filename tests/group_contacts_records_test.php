<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * The records service: what a member lists, opens and changes, and what the
 * policy keeps out of every answer.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-records-service.php';

const G = 5;
const OTHER = 6;
const ADMIN = 1;
const MOD = 2;
const MEMBER = 3;
const NAMED = 4;
const MANAGER = 11;
const STRANGER = 8;

function service(): IARF_Group_Contacts_Records_Service {
    return new IARF_Group_Contacts_Records_Service();
}

/** @return int[] */
function item_ids( array $page ): array {
    return array_map( static function ( $item ) {
        return (int) $item['id'];
    }, $page['items'] );
}

function row( string $table, int $id ) {
    global $wpdb;
    return $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( $table ) . ' WHERE id = ' . (int) $id, ARRAY_A );
}

function count_rows( string $table, string $where ): int {
    global $wpdb;
    return $wpdb->count( IARF_Group_Contacts_Schema::table( $table ), $where );
}

/** @return string[] */
function log_rows( string $action = '' ): array {
    global $wpdb;
    $table = IARF_Group_Contacts_Schema::table( 'changes' );
    $sql = "SELECT action, changed_fields FROM {$table}";
    if ( '' !== $action ) $sql .= $wpdb->prepare( ' WHERE action = %s', $action );
    return array_map( static function ( $row ) {
        return (string) $row['changed_fields'];
    }, (array) $wpdb->get_results( $sql . ' ORDER BY id ASC', ARRAY_A ) );
}

// --- A world ---------------------------------------------------------------

contacts_world();
contacts_group( G );
contacts_group( OTHER );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MOD, 'mod' );
contacts_member( G, MEMBER );
contacts_member( G, NAMED );
contacts_member( G, MANAGER );
contacts_user( STRANGER );
contacts_configure( G, [], [
    'view'   => [ 'roles' => [ 'members' ] ],
    'edit'   => [ 'roles' => [ 'members' ] ],
    'manage' => [ 'users' => [ MANAGER ] ],
] );

$press     = contacts_label( G, 'Press' );
$sensitive = contacts_label( G, 'Sensitive', [ 'view' => [ 'users' => [ NAMED ] ], 'edit' => [ 'users' => [ NAMED ] ], 'kept_from_external' => true ] );
$offline   = contacts_label( G, 'Offline only', [ 'kept_from_external' => true ] );
$ghost     = contacts_label( G, 'Ghost' );
$editors   = contacts_label( G, 'Editors only', [ 'edit' => [ 'users' => [ NAMED ] ] ] );

$org = contacts_record( G, 'Acme Ltd', [ 'kind' => 'organisation', 'stage' => 'working_together' ] );
$open = contacts_record( G, 'Open person', [ 'stage' => 'contacted', 'lead_user_id' => MEMBER, 'labels' => [ $press ] ] );
$plain_named = contacts_record( G, 'Press contact', [ 'labels' => [ $press ] ] );
$secret = contacts_record( G, 'Secret person', [ 'labels' => [ $sensitive ] ] );
$hidden = contacts_record( G, 'Hidden person', [ 'view' => [ 'users' => [ NAMED ] ] ] );
$hidden_org = contacts_record( G, 'Quiet Foundation', [ 'kind' => 'organisation', 'view' => [ 'users' => [ NAMED ] ] ] );
$linked = contacts_record( G, 'Linked person' );
$moderated = contacts_record( G, 'Moderated person', [ 'labels' => [ $editors ] ] );
$percent = contacts_record( G, '100% Organic Co', [ 'kind' => 'organisation' ] );
$trashed = contacts_record( G, 'Trashed person', [ 'deleted_at' => IARF_Group_Contacts_Store::now(), 'deleted_by' => ADMIN ] );
$other = contacts_record( OTHER, 'Elsewhere person' );

$wpdb->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $open, 'group_id' => G, 'email' => 'open@example.org', 'label' => 'work', 'is_primary' => 0 ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $open, 'group_id' => G, 'email' => 'primary@example.org', 'label' => '', 'is_primary' => 1 ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $hidden, 'group_id' => G, 'email' => 'owner@hidden.example', 'label' => '', 'is_primary' => 1 ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $open, 'organisation_id' => $org, 'role_title' => 'Treasurer', 'is_current' => 1, 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $open, 'organisation_id' => $percent, 'role_title' => 'Former role', 'is_current' => 0, 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $linked, 'organisation_id' => $hidden_org, 'role_title' => 'Secretary', 'is_current' => 1, 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );

$admin = contacts_policy( G, ADMIN );
$manager = contacts_policy( G, MANAGER );
$member = contacts_policy( G, MEMBER );
$named = contacts_policy( G, NAMED );
$mod = contacts_policy( G, MOD );
$agent = contacts_policy( G, MANAGER, 'agent' );

// --- Listing ---------------------------------------------------------------

$page = service()->list( $member, [] );
check( ! is_wp_error( $page ), 'a member lists the directory' );
check_same( [ $org, $open, $plain_named, $linked, $percent ], item_ids( $page ) === [] ? [] : array_values( array_intersect( [ $org, $open, $plain_named, $linked, $percent ], item_ids( $page ) ) ), 'the visible records are there' );
check( ! in_array( $secret, item_ids( $page ), true ), 'a record behind a label the member fails is absent' );
check( ! in_array( $hidden, item_ids( $page ), true ), 'a record behind an audience the member fails is absent' );
check( ! in_array( $trashed, item_ids( $page ), true ), 'the trash is absent' );
check( ! in_array( $other, item_ids( $page ), true ), "another group's record is absent" );
check( ! in_array( $hidden_org, item_ids( $page ), true ), 'a hidden organisation is absent from its own list' );
check_same( 6, $page['total'], 'the total counts only what the member sees' );

$manager_page = service()->list( $manager, [] );
check( in_array( $secret, item_ids( $manager_page ), true ) && in_array( $hidden, item_ids( $manager_page ), true ) && in_array( $hidden_org, item_ids( $manager_page ), true ), 'a manager sees every live record' );
check( ! in_array( $trashed, item_ids( $manager_page ), true ), 'but not the trash unless asked' );

check_error( service()->list( contacts_policy( G, STRANGER ), [] ), 'contacts_forbidden', 'a stranger may not list' );
check_error( service()->list( $member, [ 'kind' => 'alien' ] ), 'contacts_invalid', 'an unknown kind is refused' );
check_error( service()->list( $member, [ 'stage' => 'someday' ] ), 'contacts_invalid', 'an unknown stage is refused' );

check_same( [ $secret ], item_ids( service()->list( $manager, [ 'kind' => 'person', 'label' => $sensitive ] ) ), 'a label filter works for someone who sees the label' );
check_same( 0, service()->list( $member, [ 'label' => $sensitive ] )['total'], 'a label the member cannot see filters like an unknown one' );
check_same( 0, service()->list( $member, [ 'label' => 98765 ] )['total'], 'and so does one that does not exist' );
check_same( [ $open, $plain_named ], item_ids( service()->list( $member, [ 'label' => $press ] ) ), 'a visible label selects its records' );
check_same( [ $percent, $org ], item_ids( service()->list( $member, [ 'kind' => 'organisation' ] ) ), 'kind filters the list' );
check_same( [ $open ], item_ids( service()->list( $member, [ 'stage' => 'contacted' ] ) ), 'stage filters the list' );
check_same( [ $open ], item_ids( service()->list( $member, [ 'lead' => MEMBER ] ) ), 'lead filters the list' );
check_same( [], item_ids( service()->list( $member, [ 'lead' => STRANGER ] ) ), 'a stranger is nobody\'s lead here' );

// --- Search -----------------------------------------------------------------

$found = item_ids( service()->list( $member, [ 'search' => 'open' ] ) );
check( in_array( $open, $found, true ), 'search matches a name' );
check( ! in_array( $secret, $found, true ), 'search never returns a hidden record' );
check( in_array( $open, item_ids( service()->list( $member, [ 'search' => 'primary@example' ] ) ), true ), 'search matches an address' );
check( in_array( $open, item_ids( service()->list( $member, [ 'search' => 'treasurer' ] ) ), true ), 'search matches the role in a visible affiliation' );
check( in_array( $open, item_ids( service()->list( $member, [ 'search' => 'acme' ] ) ), true ), 'search matches a visible organisation' );
check( in_array( $plain_named, item_ids( service()->list( $member, [ 'search' => 'press' ] ) ), true ), 'search matches a visible label' );
check( ! in_array( $linked, item_ids( service()->list( $member, [ 'search' => 'quiet foundation' ] ) ), true ), 'a hidden organisation never makes a record match' );
check( ! in_array( $linked, item_ids( service()->list( $member, [ 'search' => 'secretary' ] ) ), true ), 'nor does a role at a hidden organisation' );
check( ! in_array( $secret, item_ids( service()->list( $member, [ 'search' => 'sensitive' ] ) ), true ), 'a hidden label never makes a record match' );
check_same( [ $percent, $open ], item_ids( service()->list( $member, [ 'search' => '100%' ] ) ), 'wildcards in a search term are matched literally' );
check_same( item_ids( service()->list( $member, [] ) ), item_ids( service()->list( $member, [ 'search' => 'o' ] ) ), 'a search shorter than two characters is ignored' );

// --- Sorting and paging -----------------------------------------------------

$by_name = service()->list( $manager, [ 'sort' => 'name' ] )['items'];
$names = array_map( static function ( $item ) {
    return strtolower( $item['sort_name'] );
}, $by_name );
$sorted = $names;
sort( $sorted );
check_same( $sorted, $names, 'the default sort is by lower-cased sort name' );

$wpdb->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'next_step_due' => '2026-01-01' ], [ 'id' => $linked ] );
$due = item_ids( service()->list( $manager, [ 'sort' => 'due' ] ) );
check_same( $linked, $due[0], 'the earliest due date comes first' );
check( end( $due ) !== $linked, 'records without a due date come last' );
check_same( [ $linked ], item_ids( service()->list( $manager, [ 'due' => true ] ) ), 'the due filter selects only what is due' );

$first = service()->list( $manager, [ 'per_page' => 5, 'page' => 1 ] );
check_same( 5, count( $first['items'] ), 'a page holds what was asked for' );
check_same( true, $first['has_more'], 'and says there is more' );
check_same( 5, $first['per_page'], 'per_page is echoed' );
$second = service()->list( $manager, [ 'per_page' => 5, 'page' => 2 ] );
check_same( 4, count( $second['items'] ), 'the second page is still a page' );
check_same( false, $second['has_more'], 'the last page says so' );
check( empty( array_intersect( item_ids( $first ), item_ids( $second ) ) ), 'pages do not overlap' );

$wpdb->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'updated_at' => '2030-01-01 00:00:00' ], [ 'id' => $percent ] );
check_same( $percent, item_ids( service()->list( $member, [ 'sort' => 'updated' ] ) )[0], 'the most recently updated record comes first' );

$leads = service()->list( $member, [ 'lead' => MEMBER ] )['people'];
check( isset( $leads[ MEMBER ] ) && true === $leads[ MEMBER ]['member'], 'people names the leads of the page' );

// --- The trash in a list ----------------------------------------------------

check_error( service()->list( $member, [ 'trash' => true ] ), 'contacts_forbidden', 'an editor may not list the trash' );
check_same( [ $trashed ], item_ids( service()->list( $manager, [ 'trash' => true ] ) ), 'a manager lists the trash only' );

// --- One record -------------------------------------------------------------

check_error( service()->get( $member, $secret ), 'contacts_not_found', 'a record behind a label answers 404' );
check_error( service()->get( $member, $hidden ), 'contacts_not_found', 'a record behind an audience answers 404' );
check_error( service()->get( $member, $other ), 'contacts_not_found', "another group's record answers 404" );
check_error( service()->get( $member, $trashed ), 'contacts_not_found', 'a trashed record answers 404 to an editor' );
check_error( service()->get( $member, 999999 ), 'contacts_not_found', 'a missing record answers 404' );
check_same( $trashed, (int) service()->get( $manager, $trashed )['id'], 'a manager opens the trashed record' );
check( null !== service()->get( $manager, $trashed )['deleted_at'], 'and sees that it is in the trash' );

$record = service()->get( $member, $open );
check_same( [ 'primary@example.org', 'open@example.org' ], array_column( $record['emails'], 'email' ), 'the primary address comes first' );
check_same( true, $record['emails'][0]['is_primary'], 'and is marked primary' );
check_same( 'Acme Ltd', $record['affiliations'][0]['organisation']['display_name'], 'the record lists its affiliations first' );
check_same( 'Treasurer', $record['affiliations'][0]['role_title'], 'with the role' );
check_same( [ $press ], $record['labels'], 'a visible label is listed' );
check_same( null, $record['restrictions']['view'], 'an unrestricted record says so' );
check_same( true, $record['can']['edit'], 'a member who passes the audiences may edit' );
check_same( false, $record['can']['loosen'], 'only a manager may loosen' );

$summary_list = service()->list( $member, [ 'search' => 'open person' ] )['items'];
check_same( 'Acme Ltd', $summary_list[0]['affiliation']['organisation']['display_name'], 'a summary carries the first visible current affiliation' );
check_same( 'primary@example.org', $summary_list[0]['primary_email'], 'and the primary address' );

$named_record = service()->get( $named, $secret );
check_same( [ $sensitive ], $named_record['labels'], 'the record lists the restricting label to someone who passes it' );
check_same( true, $named_record['restricted'], 'and says it is restricted' );

$member_open = service()->get( $member, $open );
check( isset( $member_open['people'][ MEMBER ] ), 'people names the lead' );
check( isset( $member_open['who_can_see'] ), 'the record explains who can see it' );

// A parent the caller cannot see is reported as no parent.
$child = contacts_record( G, 'Child organisation', [ 'kind' => 'organisation', 'parent_id' => $hidden_org ] );
check_same( null, service()->get( $member, $child )['parent'], 'a hidden parent is not named' );
check_same( $hidden_org, service()->get( $named, $child )['parent']['id'], 'a parent the caller can see is named' );

// Affiliations whose other end is hidden are not listed.
check_same( [], service()->get( $member, $linked )['affiliations'], 'a hidden affiliation is absent from the record' );
check_same( $hidden_org, service()->get( $named, $linked )['affiliations'][0]['organisation']['id'], 'and appears for someone who sees it' );

// --- Creating ---------------------------------------------------------------

check_error( service()->create( $member, [ 'display_name' => '' ] ), 'contacts_invalid', 'a record needs a name' );
check_error( service()->create( $member, [ 'display_name' => 'X', 'stage' => 'someday' ] ), 'contacts_invalid', 'an unknown stage is refused' );
check_error( service()->create( $member, [ 'display_name' => 'X', 'website' => 'ftp://example.org' ] ), 'contacts_invalid', 'a website must be http or https' );
check_error( service()->create( $member, [ 'display_name' => 'X', 'emails' => [ [ 'email' => 'not-an-address' ] ] ] ), 'contacts_invalid', 'an invalid address is refused' );
check_error( service()->create( $member, [ 'display_name' => 'X', 'verified_month' => '2026-13' ] ), 'contacts_invalid', 'a month must be a month' );
check_error( service()->create( $member, [ 'display_name' => 'X', 'lead_user_id' => STRANGER ] ), 'contacts_reference_unknown', 'the lead must be a current member' );
check_error( service()->create( contacts_policy( G, STRANGER ), [ 'display_name' => 'X' ] ), 'contacts_forbidden', 'a stranger may not create' );

$before = count_rows( 'contacts', 'group_id = ' . G );
$created = service()->create( $member, [
    'display_name'     => 'New Person',
    'emails'           => [
        [ 'email' => 'First@Example.org', 'label' => 'work', 'is_primary' => false ],
        [ 'email' => 'first@example.org', 'label' => 'again' ],
        [ 'email' => 'second@example.org', 'is_primary' => true ],
    ],
    'phones'           => [ [ 'number' => '+44 20 0000 0000', 'label' => 'office' ] ],
    'web_profiles'     => [ [ 'url' => 'https://example.org/profile', 'label' => 'site' ] ],
    'languages'        => [ 'en', 'pt-BR' ],
    'labels'           => [ $press ],
    'affiliations'     => [ [ 'organisation_id' => $org, 'role_title' => 'Advisor', 'note' => 'met in March' ] ],
    'lead_user_id'     => MEMBER,
    'known_by'         => [ NAMED ],
    'next_step_due'    => '2026-12-20',
    'verified_month'   => '2026-11',
    'restrictions'     => [ 'view' => [ 'roles' => [ 'members' ] ] ],
] );
check( ! is_wp_error( $created ), 'a member creates a record: ' . ( is_wp_error( $created ) ? $created->get_error_message() : '' ) );
check_same( true, $created['visible'], 'the creator still sees it' );
check_same( 1, $created['revision'], 'a new record starts at revision 1' );
check_same( null, $created['notice'], 'and needs no notice' );
check_same( count_rows( 'contacts', 'group_id = ' . G ), $before + 1, 'exactly one record is written' );
$new_id = (int) $created['id'];
check_same( 2, count_rows( 'emails', 'contact_id = ' . $new_id ), 'duplicate addresses collapse' );
check_same( 'second@example.org', (string) $wpdb->get_var( 'SELECT email FROM ' . IARF_Group_Contacts_Schema::table( 'emails' ) . ' WHERE contact_id = ' . $new_id . ' AND is_primary = 1' ), 'the first flagged address is primary' );
check_same( [ 'Advisor' ], array_column( $created['record']['affiliations'], 'role_title' ), 'the affiliation is written' );
check_same( [ $press ], $created['record']['labels'], 'the requested label is written' );
check_same( [ 'en', 'pt-BR' ], $created['record']['languages'], 'languages are stored as a JSON list' );
check_same( [ 'roles' => [ 'members' ], 'users' => [] ], $created['record']['restrictions']['view'], 'the restriction is written and reported' );
check_same( true, $created['record']['can']['restrict'], 'the member may add restrictions here' );
check( in_array( $new_id, item_ids( service()->list( $member, [ 'search' => 'new person' ] ) ), true ), 'and it is in the list' );
check_same( [ [ 'number' => '+44 20 0000 0000', 'label' => 'office' ] ], $created['record']['phones'], 'phones are stored as a JSON list' );
check_same( [ [ 'url' => 'https://example.org/profile', 'label' => 'site' ] ], $created['record']['web_profiles'], 'web profiles are stored as a JSON list' );
check_same( [ $new_id ], item_ids( service()->list( $member, [ 'language' => 'pt-BR' ] ) ), 'the language filter finds one entry of the list' );
check_same( [], item_ids( service()->list( $member, [ 'language' => 'de' ] ) ), 'and nothing for a language nobody has' );

// Default labels apply to whoever creates the record.
$unreviewed = contacts_label( G, 'Unreviewed', [ 'view' => [], 'default_person' => true ] );
$restricted_new = service()->create( contacts_policy( G, MEMBER ), [ 'display_name' => 'Waiting for review' ] );
check_same( false, $restricted_new['visible'], 'a default label can hide a new record from its creator' );
check_same( null, $restricted_new['record'], 'the creator is not handed it back' );
check( is_string( $restricted_new['notice'] ) && '' !== $restricted_new['notice'], 'and is told why' );
check_same( 1, count_rows( 'label_map', 'contact_id = ' . (int) $restricted_new['id'] . ' AND label_id = ' . $unreviewed ), 'the default label is on the record even though the creator cannot see it' );
// Take the default away again so the rest of the world is not hidden by it.
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'default_person' => 0 ], [ 'id' => $unreviewed ] );

// A new organisation in the same step.
$with_org = service()->create( $member, [
    'display_name'     => 'Person At A New Place',
    'new_organisation' => [ 'display_name' => 'Brand New Org' ],
] );
check( ! is_wp_error( $with_org ), 'a person may bring a new organisation' );
check( isset( $with_org['organisation_id'] ), 'the response names the organisation the caller can see' );
$new_org = row( 'contacts', (int) $with_org['organisation_id'] );
check_same( 'organisation', $new_org['kind'], 'the new organisation is an organisation' );
check_same( $with_org['organisation_id'], (int) $with_org['record']['affiliations'][0]['organisation']['id'], 'and the person is affiliated to it' );

// A lead who could not see the record stops the save.
$posts = count_rows( 'contacts', 'group_id = ' . G );
$refused = service()->create( $member, [
    'display_name'  => 'Lead cannot see this',
    'lead_user_id'  => MEMBER,
    'restrictions'  => [ 'view' => [ 'users' => [ NAMED ] ] ],
] );
check_error( $refused, 'contacts_restriction_excludes_you', 'a member cannot restrict a record away from themselves' );
check_same( $posts, count_rows( 'contacts', 'group_id = ' . G ), 'a refused create writes nothing' );

// A manager may restrict away from themselves, but then the lead check complains.
$refused = service()->create( $manager, [
    'display_name'  => 'Lead cannot see this either',
    'lead_user_id'  => MEMBER,
    'restrictions'  => [ 'view' => [ 'users' => [ NAMED ] ] ],
] );
check_error( $refused, 'contacts_lead_cannot_see', 'a lead who cannot see the record stops the save' );
check_same( $posts, count_rows( 'contacts', 'group_id = ' . G ), 'and nothing is written' );

// --- Addresses ---------------------------------------------------------------

function fresh_count(): int {
    return count_rows( 'contacts', 'group_id = ' . G );
}

$logged = count( log_rows( 'address_refused' ) );
$orphan_before = fresh_count();
$refused = service()->create( $member, [ 'display_name' => 'Uses a hidden address', 'emails' => [ [ 'email' => 'owner@hidden.example' ] ] ] );
check_error( $refused, 'contacts_address_unavailable', 'an address on a record the caller cannot see is refused' );
check_same( $orphan_before, fresh_count(), 'and nothing is written' );
check_same( $logged + 1, count( log_rows( 'address_refused' ) ), 'the refusal is logged' );
check( ! in_array( 'owner@hidden.example', log_rows(), true ), 'the log never holds the address' );

IARF_Group_Contacts_Suppression::suppress( G, 'asked@example.org', IARF_Group_Contacts_Suppression::OBJECTED );
$refused = service()->create( $member, [ 'display_name' => 'Uses a suppressed address', 'emails' => [ [ 'email' => 'Asked@Example.org' ] ] ] );
check_error( $refused, 'contacts_address_unavailable', 'a suppressed address is refused with the same answer' );
check_same( $orphan_before, fresh_count(), 'and nothing is written either' );

// The trash hides its addresses from an editor but not from a manager.
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $trashed, 'group_id' => G, 'email' => 'trashed@example.org', 'label' => '', 'is_primary' => 1 ] );
$refused = service()->create( $member, [ 'display_name' => 'Uses a trashed address', 'emails' => [ [ 'email' => 'trashed@example.org' ] ] ] );
check_error( $refused, 'contacts_address_unavailable', 'an address on a trashed record is refused to an editor' );
$trash_address = service()->create( $manager, [ 'display_name' => 'Manager reuses it', 'emails' => [ [ 'email' => 'trashed@example.org' ] ] ] );
check( ! is_wp_error( $trash_address ), 'a manager may reuse an address from the trash' );

// An address on a visible record is advice, not a rule.
$duplicate = service()->create( $member, [ 'display_name' => 'Same address again', 'emails' => [ [ 'email' => 'open@example.org' ] ] ] );
check( ! is_wp_error( $duplicate ), 'a duplicate on a visible record is allowed' );

// --- Editing ----------------------------------------------------------------

$edit_id = (int) $duplicate['id'];
$updated = service()->update( $member, $edit_id, 1, [ 'display_name' => 'Renamed only' ] );
check( ! is_wp_error( $updated ), 'a member edits a record: ' . ( is_wp_error( $updated ) ? $updated->get_error_message() : '' ) );
check_same( 'Renamed only', $updated['display_name'], 'the name changed' );
check_same( 'open@example.org', $updated['emails'][0]['email'], 'the parts that were not sent did not change' );
check_same( 2, $updated['revision'], 'the revision advanced' );

check_error( service()->update( $member, $edit_id, 1, [ 'display_name' => 'Stale' ] ), 'contacts_conflict', 'a stale revision is a conflict' );
$conflict = service()->update( $member, $edit_id, 1, [ 'display_name' => 'Stale' ] );
check_same( 2, $conflict->get_error_data()['current_revision'], 'and the conflict carries the current revision' );
check_error( service()->update( $member, $secret, 1, [ 'display_name' => 'Nope' ] ), 'contacts_not_found', 'a hidden record answers 404 even to a stale save' );
check_error( service()->update( $member, $other, 1, [ 'display_name' => 'Nope' ] ), 'contacts_not_found', "another group's record answers 404" );
check_error( service()->update( $mod, $moderated, 1, [ 'display_name' => 'Nope' ] ), 'contacts_forbidden', 'someone who may see but not edit is refused' );

// Labels: a label the member cannot see cannot be named.
$labelled = service()->update( $member, $edit_id, 2, [ 'labels' => [ $press ] ] );
check( ! is_wp_error( $labelled ), 'the member replaces the labels: ' . ( is_wp_error( $labelled ) ? $labelled->get_error_message() : '' ) );
$stored_labels = array_map( 'intval', (array) $wpdb->get_col( 'SELECT label_id FROM ' . IARF_Group_Contacts_Schema::table( 'label_map' ) . ' WHERE contact_id = ' . $edit_id . ' ORDER BY label_id' ) );
check_same( [ $press ], $stored_labels, 'the requested label replaces the old ones' );
check_error( service()->update( $member, $edit_id, (int) $labelled['revision'], [ 'labels' => [ $press, $sensitive ] ] ), 'contacts_label_unknown', 'a label the member cannot see cannot be applied' );

// A label added by someone else during this request is not in the caller's
// label snapshot: it must stay on the record even though they cannot name it.
$late_policy = contacts_policy( G, MEMBER );
$late_policy->visible_label_ids();
$late = contacts_label( G, 'Added meanwhile' );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'contact_id' => $edit_id, 'label_id' => $late ] );
$rev = (int) service()->get( $member, $edit_id )['revision'];
$labelled = service()->update( $late_policy, $edit_id, $rev, [ 'labels' => [] ] );
check( ! is_wp_error( $labelled ), 'the update still works with a label the caller cannot see on the record' );
$stored_labels = array_map( 'intval', (array) $wpdb->get_col( 'SELECT label_id FROM ' . IARF_Group_Contacts_Schema::table( 'label_map' ) . ' WHERE contact_id = ' . $edit_id . ' ORDER BY label_id' ) );
check_same( [ $late ], $stored_labels, 'the label the caller could not see stays, and the one they removed is gone' );

// Leaving out a restricting label the caller can see is refused, not ignored.
$secret_record = service()->get( $named, $secret );
$refused = service()->update( $named, $secret, $secret_record['revision'], [ 'labels' => [] ] );
check_error( $refused, 'contacts_restriction_forbidden', 'an editor cannot drop a restricting label' );
check_error( $named->check_label_change( [ $sensitive ], [] ), 'contacts_restriction_forbidden', 'the policy and the service agree' );

// Affiliations: only the visible ones are replaced.
$linked_id = $linked;
$updated = service()->update( $member, $linked_id, (int) service()->get( $member, $linked_id )['revision'], [
    'affiliations' => [ [ 'organisation_id' => $org, 'role_title' => 'Board member' ] ],
] );
check( ! is_wp_error( $updated ), 'the member replaces the affiliations they can see: ' . ( is_wp_error( $updated ) ? $updated->get_error_message() : '' ) );
$affiliations = $wpdb->get_results( 'SELECT organisation_id, role_title FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . ' WHERE person_id = ' . $linked_id . ' ORDER BY organisation_id', ARRAY_A );
check_same( 2, count( $affiliations ), 'the hidden affiliation survives beside the new one' );
$by_org = [];
foreach ( $affiliations as $affiliation ) $by_org[ (int) $affiliation['organisation_id'] ] = $affiliation['role_title'];
check_same( 'Secretary', $by_org[ $hidden_org ] ?? null, 'the hidden affiliation is untouched' );
check_same( 'Board member', $by_org[ $org ] ?? null, 'the visible one is replaced' );
$hidden_affiliation = (int) $wpdb->get_var( 'SELECT id FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . ' WHERE person_id = ' . $linked_id . ' AND organisation_id = ' . $hidden_org );
check_error( service()->update( $member, $linked_id, (int) service()->get( $member, $linked_id )['revision'], [
    'affiliations' => [ [ 'id' => $hidden_affiliation, 'organisation_id' => $org, 'role_title' => 'X' ] ],
] ), 'contacts_reference_unknown', 'an affiliation the caller cannot see cannot be named by id' );

// --- Editing: addresses, nullable fields and cross-group references ----------

$extra = service()->create( $member, [
    'display_name'  => 'Extra person',
    'emails'        => [ [ 'email' => 'extra@example.org' ] ],
    'lead_user_id'  => MEMBER,
    'next_step_due' => '2026-12-31',
] );
$extra_id = (int) $extra['id'];
$revision = (int) service()->get( $member, $extra_id )['revision'];
$logged = count( log_rows( 'address_refused' ) );
check_error( service()->update( $member, $extra_id, $revision, [ 'emails' => [ [ 'email' => 'owner@hidden.example' ] ] ] ), 'contacts_address_unavailable', 'an update cannot take an address from a hidden record' );
check_same( 1, count_rows( 'emails', 'contact_id = ' . $extra_id ), 'and writes nothing' );
check_same( $logged + 1, count( log_rows( 'address_refused' ) ), 'and logs the refusal' );
$kept = service()->update( $member, $extra_id, $revision, [ 'emails' => [ [ 'email' => 'extra@example.org' ], [ 'email' => 'added@example.org' ] ] ] );
check( ! is_wp_error( $kept ), 'an address already on the record may stay while another is added' );
check_same( 2, count_rows( 'emails', 'contact_id = ' . $extra_id ), 'both addresses are stored' );

$cleared = service()->update( $member, $extra_id, (int) $kept['revision'], [ 'lead_user_id' => null, 'next_step_due' => null ] );
check( ! is_wp_error( $cleared ), 'the lead and the due date may be cleared' );
$cleared_row = row( 'contacts', $extra_id );
check_same( null, $cleared_row['lead_user_id'], 'the lead is stored as NULL, not zero' );
check_same( null, $cleared_row['next_step_due'], 'the due date is stored as NULL, not an empty string' );

// An edit that names no field changes nothing: no new revision, nothing logged.
$updates_logged = count( log_rows( 'update' ) );
$nothing = service()->update( $member, $extra_id, (int) $cleared['revision'], [] );
check( ! is_wp_error( $nothing ) && (int) $cleared['revision'] === (int) $nothing['revision'], 'an edit that names no field leaves the revision alone' );
check_same( $cleared_row['updated_at'], row( 'contacts', $extra_id )['updated_at'], 'and the time of the last change' );
check_same( $updates_logged, count( log_rows( 'update' ) ), 'and logs nothing' );
check_error( service()->update( $member, $extra_id, (int) $cleared['revision'] - 1, [] ), 'contacts_conflict', 'but still says when the record has moved on' );

// The column holds 190 characters: a longer address is refused in words.
$long_address = str_repeat( 'a', 60 ) . '@' . str_repeat( 'b', 60 ) . '.' . str_repeat( 'c', 60 ) . '.' . str_repeat( 'd', 20 ) . '.example';
check( is_email( $long_address ) && strlen( $long_address ) > 190, 'the fixture address is valid and too long' );
$too_long = service()->update( $member, $extra_id, (int) $cleared['revision'], [ 'emails' => [ [ 'email' => $long_address ] ] ] );
check_error( $too_long, 'contacts_invalid', 'an address longer than its column is refused' );
check_same( 'emails', $too_long->get_error_data()['field'], 'and the refusal names the field' );
check_same( 2, count_rows( 'emails', 'contact_id = ' . $extra_id ), 'and the stored addresses stay' );

check_error( service()->update( $member, $extra_id, (int) $cleared['revision'], [ 'kind' => 'organisation' ] ), 'contacts_invalid', 'a record cannot change kind' );
check_error( service()->update( $member, $extra_id, (int) $cleared['revision'], [ 'new_organisation' => [ 'display_name' => 'X' ] ] ), 'contacts_invalid', 'a new organisation is only for creating' );
check_error( service()->create( $member, [ 'display_name' => 'Foreign link', 'affiliations' => [ [ 'organisation_id' => $other, 'role_title' => 'X' ] ] ] ), 'contacts_reference_unknown', "another group's record cannot be affiliated" );
check_error( service()->create( $member, [ 'display_name' => 'Child person', 'parent_id' => $org ] ), 'contacts_invalid', 'a person cannot sit under an organisation' );
check_error( service()->create( $member, [ 'display_name' => 'Labelled', 'labels' => [ $sensitive ] ] ), 'contacts_label_unknown', 'a label the member cannot see cannot be applied' );

// --- Parents ----------------------------------------------------------------

$parent_a = contacts_record( G, 'Parent A', [ 'kind' => 'organisation' ] );
$parent_b = contacts_record( G, 'Parent B', [ 'kind' => 'organisation' ] );
$child_org = contacts_record( G, 'Child C', [ 'kind' => 'organisation' ] );

$moved = service()->update( $manager, $child_org, (int) service()->get( $manager, $child_org )['revision'], [ 'parent_id' => $parent_a ] );
check( ! is_wp_error( $moved ) && $parent_a === $moved['parent']['id'], 'an organisation takes a parent it can see' );
$cycle = service()->update( $manager, $parent_a, (int) service()->get( $manager, $parent_a )['revision'], [ 'parent_id' => $parent_a ] );
check_error( $cycle, 'contacts_invalid', 'an organisation cannot sit under itself' );
check( false === strpos( $cycle->get_error_message(), 'Parent A' ), 'the message never names a record' );
$cycle = service()->update( $manager, $parent_a, (int) service()->get( $manager, $parent_a )['revision'], [ 'parent_id' => $child_org ] );
check_error( $cycle, 'contacts_invalid', 'a cycle is refused' );

// A chain longer than the check can walk is refused, not taken as free of loops.
$chain_root = contacts_record( G, 'Chain 0', [ 'kind' => 'organisation' ] );
$chain_tip = $chain_root;
for ( $level = 1; $level <= 25; $level++ ) {
    $chain_tip = contacts_record( G, 'Chain ' . $level, [ 'kind' => 'organisation', 'parent_id' => $chain_tip ] );
}
$closed = service()->update( $manager, $chain_root, (int) service()->get( $manager, $chain_root )['revision'], [ 'parent_id' => $chain_tip ] );
check_error( $closed, 'contacts_invalid', 'the top of a long chain cannot be put under its own deepest descendant' );
check_same( null, row( 'contacts', $chain_root )['parent_id'], 'and stays at the top' );
check_error( service()->update( $manager, $child_org, (int) service()->get( $manager, $child_org )['revision'], [ 'parent_id' => $other ] ), 'contacts_reference_unknown', "another group's organisation is not a parent" );
check_error( service()->update( $member, $linked_id, (int) service()->get( $member, $linked_id )['revision'], [ 'parent_id' => $parent_a ] ), 'contacts_invalid', 'a person cannot sit under an organisation' );

// A hidden parent is neither named nor moved by someone who cannot see it.
$hidden_child = contacts_record( G, 'Hidden child', [ 'kind' => 'organisation', 'parent_id' => $hidden_org ] );
$unchanged = service()->update( $member, $hidden_child, (int) service()->get( $member, $hidden_child )['revision'], [ 'parent_id' => null ] );
check( ! is_wp_error( $unchanged ), 'asking for no parent changes nothing when the parent is hidden' );
check_same( $hidden_org, (int) $wpdb->get_var( 'SELECT parent_id FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $hidden_child ), 'the hidden parent stays' );
check_error( service()->update( $member, $hidden_child, (int) service()->get( $member, $hidden_child )['revision'], [ 'parent_id' => $org ] ), 'contacts_reference_unknown', 'and cannot be swapped by someone who cannot see it' );

// --- Restrictions and agents ------------------------------------------------

$controlled = service()->create( $member, [ 'display_name' => 'Controlled record' ] );
$restricted = service()->update( $member, (int) $controlled['id'], 1, [ 'restrictions' => [ 'view' => [ 'users' => [ MEMBER, NAMED ] ] ] ] );
check( ! is_wp_error( $restricted ), 'an editor adds a restriction that includes them' );
check_same( [ 'roles' => [], 'users' => [ MEMBER, NAMED ] ], $restricted['restrictions']['view'], 'the audience is written' );
check_same( true, $restricted['restricted'], 'and the record reports itself restricted' );
check_error( service()->get( $mod, (int) $controlled['id'] ), 'contacts_not_found', 'someone left out by the new audience no longer sees it' );
check_error( service()->update( $member, (int) $controlled['id'], (int) $restricted['revision'], [ 'restrictions' => [ 'view' => null ] ] ), 'contacts_restriction_forbidden', 'an editor cannot lift what they added' );

$agent_restricted = service()->update( $agent, (int) $controlled['id'], (int) $restricted['revision'], [ 'restrictions' => [ 'edit' => [ 'users' => [ MANAGER ] ] ] ] );
check( ! is_wp_error( $agent_restricted ), 'an agent may tighten a restriction' );
check_error( service()->update( $agent, (int) $controlled['id'], (int) $agent_restricted['revision'], [ 'restrictions' => [ 'edit' => null ] ] ), 'contacts_restriction_forbidden', 'an agent never lifts one' );

// An agent never sees a record kept from external services.
$offline_record = contacts_record( G, 'Kept offline', [ 'labels' => [ $offline ] ] );
check( ! in_array( $offline_record, item_ids( service()->list( $agent, [] ) ), true ), 'an agent does not list a record with a label kept from external services' );
check_error( service()->get( $agent, $offline_record ), 'contacts_not_found', 'an agent cannot open it either' );
check( ! in_array( $offline_record, item_ids( service()->list( $agent, [ 'search' => 'offline' ] ) ), true ), 'an agent never matches such a record' );
check( in_array( $offline_record, item_ids( service()->list( $member, [] ) ), true ), 'the app still shows it to a member' );

// --- Deleting, restoring and purging ----------------------------------------

$doomed = service()->create( $member, [ 'display_name' => 'Doomed record', 'emails' => [ [ 'email' => 'doomed@example.org' ] ] ] );
$trashed_result = service()->delete( $member, (int) $doomed['id'], 1 );
check( ! is_wp_error( $trashed_result ) && true === $trashed_result['deleted'], 'a member trashes a record they may edit' );
check_same( 2, $trashed_result['revision'], 'the revision advanced' );
check_error( service()->get( $member, (int) $doomed['id'] ), 'contacts_not_found', 'and it is gone from the live directory' );
check_same( 1, count_rows( 'contacts', 'id = ' . (int) $doomed['id'] . ' AND deleted_at IS NOT NULL' ), 'the row stays in the trash' );
check( in_array( 'trash', array_map( static function ( $row ) {
    return (string) $row['action'];
}, (array) $wpdb->get_results( 'SELECT action FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ), ARRAY_A ) ), true ), 'the trash is logged' );

$other_doomed = service()->create( $member, [ 'display_name' => 'Second doomed record' ] );
service()->update( $member, (int) $other_doomed['id'], 1, [ 'notes' => 'changed' ] );
check_error( service()->delete( $manager, (int) $other_doomed['id'], 1 ), 'contacts_conflict', 'a stale delete is a conflict' );
check_error( service()->delete( $member, $secret, 9, false ), 'contacts_not_found', 'a hidden record answers 404 to delete even with a stale revision' );
check_error( service()->restore( $member, (int) $doomed['id'] ), 'contacts_forbidden', 'an editor cannot restore' );
check_error( service()->restore( $agent, (int) $doomed['id'] ), 'contacts_forbidden', 'an agent cannot restore' );
check_error( service()->restore( $admin, $open ), 'contacts_not_found', 'a live record is not in the trash' );
$restored = service()->restore( $admin, (int) $doomed['id'] );
check( ! is_wp_error( $restored ) && null === $restored['deleted_at'], 'a manager restores it' );
check_same( 3, $restored['revision'], 'the restore advances the revision' );

// "Never record again": managers in the app only.
$objected = service()->create( $manager, [ 'display_name' => 'Asked to be forgotten', 'emails' => [ [ 'email' => 'forget@example.org' ] ] ] );
check_error( service()->delete( $members = contacts_policy( G, NAMED ), (int) $objected['id'], 1, true ), 'contacts_forbidden', 'an editor cannot purge' );
check_error( service()->delete( $agent, (int) $objected['id'], 1, true ), 'contacts_app_only', 'an agent cannot purge: it cannot be undone, so it stays with the app' );
$purged = service()->delete( $manager, (int) $objected['id'], 1, true );
check( ! is_wp_error( $purged ) && true === $purged['purged'], 'a manager purges a record someone asked to forget' );
check_same( 0, count_rows( 'contacts', 'id = ' . (int) $objected['id'] ), 'the record is gone' );
check_same( 0, count_rows( 'emails', 'contact_id = ' . (int) $objected['id'] ), 'with its addresses' );
check_same( true, IARF_Group_Contacts_Suppression::is_suppressed( G, 'forget@example.org' ), 'and its address is suppressed' );
check( in_array( 'purge', array_map( static function ( $row ) {
    return (string) $row['action'];
}, (array) $wpdb->get_results( 'SELECT action FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ), ARRAY_A ) ), true ), 'the purge is logged' );
check_error( service()->create( $member, [ 'display_name' => 'Forget again', 'emails' => [ [ 'email' => 'forget@example.org' ] ] ] ), 'contacts_address_unavailable', 'and the address cannot be recorded again' );

// Forgetting keeps an address out, so a record with none can only be deleted for good, and says nothing more.
$bare_id = (int) service()->create( $manager, [ 'display_name' => 'Nobody by address' ] )['id'];
$addressed_id = (int) service()->create( $manager, [ 'display_name' => 'Has an address', 'emails' => [ [ 'email' => 'has-address@example.org' ] ] ] )['id'];
check_error( service()->delete( $manager, $bare_id, 1, true ), 'contacts_no_address_to_keep_out', 'a record with no address cannot be forgotten' );
check_same( 1, count_rows( 'contacts', 'id = ' . $bare_id ), 'and it stays where it is' );
check_error( service()->delete( $manager, $addressed_id, 1, false, true ), 'contacts_address_to_keep_out', 'a record with an address cannot be deleted without keeping its address out' );
check_error( service()->delete( $member, $bare_id, 1, false, true ), 'contacts_forbidden', 'an editor cannot delete a record for good' );
check_error( service()->delete( $agent, $bare_id, 1, false, true ), 'contacts_app_only', 'an agent cannot delete a record for good' );
$suppressions_before = $wpdb->count( IARF_Group_Contacts_Schema::table( 'suppressions' ) );
$deleted_for_good = service()->delete( $manager, $bare_id, 1, false, true );
check( ! is_wp_error( $deleted_for_good ) && true === $deleted_for_good['purged'], 'a manager deletes a record with no address for good' );
check_same( 0, count_rows( 'contacts', 'id = ' . $bare_id ), 'the record is gone' );
check_same( $suppressions_before, $wpdb->count( IARF_Group_Contacts_Schema::table( 'suppressions' ) ), 'and nothing is kept out, so nothing is promised' );
check( ! is_wp_error( service()->create( $member, [ 'display_name' => 'Nobody by address' ] ) ), 'the same person can be entered again' );

// Without the list of refused addresses the promise cannot be kept, so it is not made.
$kept = service()->create( $manager, [ 'display_name' => 'Asked while the list is off', 'emails' => [ [ 'email' => 'list-off@example.org' ] ] ] );
$GLOBALS['fixture_options'][ IARF_Group_Contacts_Settings::SUPPRESSION_OPTION ] = '0';
check_error( service()->delete( $manager, (int) $kept['id'], 1, true ), 'contacts_suppression_unavailable', 'with suppression off, "never record again" is refused' );
check_same( 1, count_rows( 'contacts', 'id = ' . (int) $kept['id'] . ' AND deleted_at IS NULL' ), 'and the record stays as it was' );
unset( $GLOBALS['fixture_options'][ IARF_Group_Contacts_Settings::SUPPRESSION_OPTION ] );

// A hidden person's role never surfaces the organisation they belong to.
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $hidden, 'organisation_id' => $org, 'role_title' => 'Chancellor', 'is_current' => 1, 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );
check( ! in_array( $org, item_ids( service()->list( $member, [ 'search' => 'chancellor' ] ) ), true ), 'a hidden person\'s role does not make their organisation match' );
check( in_array( $org, item_ids( service()->list( contacts_policy( G, NAMED ), [ 'search' => 'chancellor' ] ) ), true ), 'while someone who sees that person finds the organisation by it' );

// --- The duplicate check -----------------------------------------------------

$match = service()->matches( $member, [ 'emails' => [ 'OWNER@hidden.example' ] ] );
check_same( true, $match['unavailable'], 'an address on a hidden record reports itself unavailable' );
check_same( [], $match['matches'], 'and never names the record' );
$match = service()->matches( $member, [ 'emails' => [ 'primary@example.org' ] ] );
check_same( false, $match['unavailable'], 'an address on a visible record is not refused' );
check_same( [ $open ], item_ids( [ 'items' => $match['matches'] ] ), 'an exact address match comes back' );
IARF_Group_Contacts_Suppression::suppress( G, 'matched-suppressed@example.org', IARF_Group_Contacts_Suppression::ERASED );
$match = service()->matches( $member, [ 'emails' => [ 'matched-suppressed@example.org' ] ] );
check_same( true, $match['unavailable'], 'a suppressed address reports itself unavailable' );
check_same( [], $match['matches'], 'and names nobody' );
$match = service()->matches( $member, [ 'name' => 'Open person' ] );
check( in_array( $open, item_ids( [ 'items' => $match['matches'] ] ), true ), 'a name match comes back' );
check( ! in_array( $secret, item_ids( [ 'items' => $match['matches'] ] ), true ), 'a hidden record never comes back' );
check_same( [], service()->matches( $member, [ 'name' => 'Hidden person' ] )['matches'], 'a hidden record never comes back by name either' );
check_same( [], service()->matches( $member, [ 'name' => 'Op' ] )['matches'], 'a name shorter than three characters is ignored' );
check_error( service()->matches( contacts_policy( G, STRANGER ), [ 'name' => 'Open' ] ), 'contacts_forbidden', 'a stranger may not run the duplicate check' );

// --- Purging the trash -------------------------------------------------------

$old = contacts_record( G, 'Old trash', [ 'deleted_at' => '2020-01-01 00:00:00', 'deleted_by' => ADMIN ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $old, 'group_id' => G, 'email' => 'old@example.org', 'label' => '', 'is_primary' => 1 ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $old, 'organisation_id' => $org, 'role_title' => 'Old', 'is_current' => 1, 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );
$recent = contacts_record( G, 'Recent trash', [ 'deleted_at' => IARF_Group_Contacts_Store::now(), 'deleted_by' => ADMIN ] );
$old_entry = contacts_entry( G, $open, 'Old entry', [ 'deleted_at' => '2020-01-01 00:00:00' ] );
$recent_entry = contacts_entry( G, $open, 'Recent entry', [ 'deleted_at' => IARF_Group_Contacts_Store::now() ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [ 'group_id' => G, 'owner_type' => 'entry', 'owner_id' => $old_entry, 'target_type' => 'url', 'target_ref' => 'https://example.org', 'created_at' => IARF_Group_Contacts_Store::now() ] );
IARF_Group_Contacts_Store::replace_audience( G, 'entry', $old_entry, 'view', [ 'users' => [ NAMED ] ] );

$purge_count = service()->purge_trash( 30 );
check_same( 1, $purge_count, 'only the old record is purged' );
check_same( 0, count_rows( 'contacts', 'id = ' . $old ), 'the old record is gone' );
check_same( 0, count_rows( 'emails', 'contact_id = ' . $old ), 'with its addresses' );
check_same( 0, count_rows( 'affiliations', 'person_id = ' . $old ), 'and its affiliations' );
check_same( 1, count_rows( 'contacts', 'id = ' . $recent ), 'the recent one stays' );
check_same( 0, count_rows( 'entries', 'id = ' . $old_entry ), 'the old entry is gone' );
check_same( 0, count_rows( 'links', "owner_type = 'entry' AND owner_id = " . $old_entry ), 'with its links' );
check_same( 0, count_rows( 'audiences', "object_type = 'entry' AND object_id = " . $old_entry ), 'and its audiences' );
check_same( 1, count_rows( 'entries', 'id = ' . $recent_entry ), 'the recent entry stays' );
$system = $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, via FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . ' WHERE action = %s AND object_id = %d', 'purge', $old ), ARRAY_A );
check_same( '0', (string) $system['user_id'], 'the purge is logged as the system' );
check_same( 'system', $system['via'], 'and by the system' );

// --- The change log holds names, never values --------------------------------

$forbidden_text = [ 'Renamed only', 'New Person', 'Advisor', 'met in March', 'open@example.org', 'first@example.org', 'second@example.org' ];
$leaked = [];
foreach ( log_rows() as $fields ) {
    foreach ( $forbidden_text as $text ) {
        if ( '' !== $fields && false !== strpos( $fields, $text ) ) $leaked[] = $text;
    }
}
check_same( [], array_values( array_unique( $leaked ) ), 'no name, note or address reaches the change log' );
check( ! empty( log_rows( 'create' ) ) && ! empty( log_rows( 'update' ) ), 'the log records creates and updates' );


// --- People named, parents in the trash, leads who left, never record again --

contacts_world();
contacts_group( G );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MEMBER );
contacts_member( G, NAMED );
contacts_user( 70, 'Pending applicant', [], '', 'pending' );
contacts_user( 71, 'Suspended account', [], '', 'suspended' );
contacts_user( 72, 'Approved, not a member' );
contacts_configure( G, [], [ 'view' => [ 'roles' => [ 'members' ] ], 'edit' => [ 'roles' => [ 'members' ] ] ] );
$admin = contacts_policy( G, ADMIN );
$member = contacts_policy( G, MEMBER );

// Only approved accounts can be named, and a refusal names nobody.
$applicant = service()->create( $member, [ 'display_name' => 'Known by an applicant', 'known_by' => [ 70 ] ] );
check_error( $applicant, 'contacts_reference_unknown', 'an applicant cannot be named as knowing someone' );
check( false === strpos( json_encode( $applicant->get_error_data() ) . $applicant->get_error_message(), 'applicant' ), 'and the refusal does not name them' );
check_same( $applicant->get_error_message(), service()->create( $member, [ 'display_name' => 'Known by nobody', 'known_by' => [ 9999 ] ] )->get_error_message(), 'an applicant answers exactly like an id with no account' );
check_error( service()->create( $member, [ 'display_name' => 'Known by a suspended account', 'known_by' => [ 71 ] ] ), 'contacts_reference_unknown', 'nor can a suspended account be named' );
$known = service()->create( $member, [ 'display_name' => 'Known by two people', 'known_by' => [ NAMED, 72 ] ] );
check( ! is_wp_error( $known ), 'any approved account may be named, member or not' );
$GLOBALS['fixture_users'][72]['approval'] = 'suspended';
$kept = service()->update( $member, (int) $known['id'], (int) $known['revision'], [ 'known_by' => [ 72 ] ] );
check( ! is_wp_error( $kept ), 'someone already named stays when the list is saved again after their account changed' );
check_error( service()->update( $member, (int) $known['id'], (int) $kept['revision'], [ 'known_by' => [ 72, 71 ] ] ), 'contacts_reference_unknown', 'but nobody new who is not approved can join them' );

// A parent in the trash holds nothing in place.
$old_parent = contacts_record( G, 'Old parent', [ 'kind' => 'organisation' ] );
$new_parent = contacts_record( G, 'New parent', [ 'kind' => 'organisation' ] );
$moving_child = contacts_record( G, 'Child to move', [ 'kind' => 'organisation', 'parent_id' => $old_parent ] );
$clearing_child = contacts_record( G, 'Child to take out', [ 'kind' => 'organisation', 'parent_id' => $old_parent ] );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'deleted_at' => IARF_Group_Contacts_Store::now(), 'deleted_by' => ADMIN ], [ 'id' => $old_parent ] );
$moved = service()->update( $member, $moving_child, (int) service()->get( $member, $moving_child )['revision'], [ 'parent_id' => $new_parent ] );
check( ! is_wp_error( $moved ) && $new_parent === (int) $moved['parent']['id'], 'a record whose parent is in the trash can be moved under another' );
$taken_out = service()->update( $member, $clearing_child, (int) service()->get( $member, $clearing_child )['revision'], [ 'parent_id' => null ] );
check( ! is_wp_error( $taken_out ), 'and one can be taken out from under it' );
check_same( null, row( 'contacts', $clearing_child )['parent_id'], 'which really clears the stored parent, rather than reporting a change it did not make' );

// A lead who has left freezes nothing.
$led = service()->create( $admin, [ 'display_name' => 'Led by someone who leaves', 'lead_user_id' => NAMED ] );
contacts_unmember( G, NAMED );
$admin = contacts_policy( G, ADMIN );
$still_edited = service()->update( $admin, (int) $led['id'], (int) $led['revision'], [ 'notes' => 'Still worked on.' ] );
check( ! is_wp_error( $still_edited ), 'a record whose lead has left can still be edited' );
check_same( NAMED, (int) $still_edited['lead_user_id'], 'and keeps that lead until someone reassigns it' );
check_same( false, $still_edited['people'][ NAMED ]['member'] ?? null, 'who shows as a former member' );
check_error( service()->update( $admin, (int) $led['id'], (int) $still_edited['revision'], [ 'lead_user_id' => NAMED ] ), 'contacts_reference_unknown', 'but a former member cannot be chosen as lead again' );
$reassigned = service()->update( $admin, (int) $led['id'], (int) $still_edited['revision'], [ 'lead_user_id' => MEMBER ] );
check( ! is_wp_error( $reassigned ) && MEMBER === (int) $reassigned['lead_user_id'], 'and the record can be given to a current member' );

// "Never record again" only when no other record here keeps the address.
$asked = service()->create( $admin, [ 'display_name' => 'Asked not to be recorded', 'emails' => [ [ 'email' => 'asked-not@example.org' ] ] ] );
$copy = service()->create( $admin, [ 'display_name' => 'The same person again', 'emails' => [ [ 'email' => 'asked-not@example.org' ] ] ] );
$held = service()->delete( $admin, (int) $asked['id'], (int) $asked['revision'], true );
check_error( $held, 'contacts_address_held_elsewhere', 'never record again is refused while another record here keeps the address' );
check( null !== row( 'contacts', (int) $asked['id'] ), 'and nothing is purged' );
check_same( false, IARF_Group_Contacts_Suppression::is_suppressed( G, 'asked-not@example.org' ), 'or suppressed' );
$trashed_copy = service()->delete( $admin, (int) $copy['id'], (int) $copy['revision'] );
check( ! is_wp_error( $trashed_copy ), 'the copy goes to the trash' );
check_error( service()->delete( $admin, (int) $asked['id'], (int) $asked['revision'], true ), 'contacts_address_held_elsewhere', 'and a copy in the trash still counts' );
IARF_Group_Contacts_Store::purge_contacts( [ (int) $copy['id'] ] );
$forgotten = service()->delete( $admin, (int) $asked['id'], (int) $asked['revision'], true );
check( ! is_wp_error( $forgotten ) && ! empty( $forgotten['purged'] ), 'once no other record keeps the address, the record is purged' );
check_same( true, IARF_Group_Contacts_Suppression::is_suppressed( G, 'asked-not@example.org' ), 'and the address is refused from then on' );

// --- Levels on records --------------------------------------------------------

const RL = 30;
contacts_group( RL );
contacts_member( RL, ADMIN, 'admin' );
contacts_member( RL, MEMBER );
contacts_member( RL, NAMED );
contacts_member( RL, MANAGER );
contacts_configure( RL, [], [
    'view'   => [ 'roles' => [ 'members' ] ],
    'edit'   => [ 'roles' => [ 'members' ] ],
    'manage' => [ 'users' => [ MANAGER ] ],
] );
$rl1 = contacts_label( RL, 'Confidential', [ 'rank' => 1, 'default_person' => true, 'view' => [ 'users' => [ MEMBER, NAMED ] ] ] );
$rl2 = contacts_label( RL, 'Secret', [ 'rank' => 2, 'default_organisation' => true, 'view' => [ 'users' => [ NAMED ] ] ] );
$rl_press = contacts_label( RL, 'Press' );
$named_rl = contacts_policy( RL, NAMED );
$member_rl = contacts_policy( RL, MEMBER );
$level_of = static fn( $created ) => is_array( $created ) ? ( $created['record']['level'] ?? null ) : $created;

$defaulted = service()->create( $named_rl, [ 'display_name' => 'Given the default level' ] );
check_same( [ 'id' => $rl1, 'name' => 'Confidential', 'rank' => 1 ], $level_of( $defaulted ), 'a new person receives the default level' );
$raised_at_create = service()->create( $named_rl, [ 'display_name' => 'Sent a higher level', 'labels' => [ $rl2, $rl_press ] ] );
check_same( $rl2, $level_of( $raised_at_create )['id'] ?? null, 'a level sent with a new person wins over a lower default' );
check_same( [ $rl2, $rl_press ], $raised_at_create['record']['labels'] ?? null, 'and the lower default is not applied' );
$org_default = service()->create( $named_rl, [ 'display_name' => 'Organisation sent lower', 'kind' => 'organisation', 'labels' => [ $rl1 ] ] );
check_same( $rl2, $level_of( $org_default )['id'] ?? null, 'a higher default wins over a lower level sent with a new organisation' );
check_same( 1, count_rows( 'label_map', 'contact_id = ' . (int) $org_default['id'] ), 'which then carries one level only' );
check_error( service()->create( $named_rl, [ 'display_name' => 'Two levels', 'labels' => [ $rl1, $rl2 ] ] ), 'contacts_one_level', 'a record cannot be sent with two levels' );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'default_person' => 0 ], [ 'id' => $rl1 ] );
$general = service()->create( contacts_policy( RL, NAMED ), [ 'display_name' => 'General person' ] );
check_same( null, $level_of( $general ), 'without a default level a record is General' );

// An editor raises a record's level, and never lowers or removes it.
$named_rl = contacts_policy( RL, NAMED );
$raised = service()->update( $named_rl, (int) $defaulted['id'], (int) $defaulted['revision'], [ 'labels' => [ $rl2 ] ] );
check( ! is_wp_error( $raised ), 'an editor raises a record from level 1 to level 2' );
check_same( $rl2, $raised['level']['id'] ?? null, 'and the record carries level 2 alone' );
check_error( service()->update( $named_rl, (int) $defaulted['id'], (int) $raised['revision'], [ 'labels' => [ $rl1 ] ] ), 'contacts_restriction_forbidden', 'lowering it takes a manager' );
check_error( service()->update( $named_rl, (int) $defaulted['id'], (int) $raised['revision'], [ 'labels' => [] ] ), 'contacts_restriction_forbidden', 'and so does removing it' );
check_error( service()->update( $named_rl, (int) $defaulted['id'], (int) $raised['revision'], [ 'labels' => [ $rl1, $rl2 ] ] ), 'contacts_one_level', 'two levels are refused on an update too' );
$lowered = service()->update( contacts_policy( RL, MANAGER ), (int) $defaulted['id'], (int) $raised['revision'], [ 'labels' => [ $rl1 ] ] );
check_same( $rl1, $lowered['level']['id'] ?? null, 'a manager lowers it in the app' );

// Lists and details carry the level, from one query for the page.
$named_page = service()->list( contacts_policy( RL, NAMED ), [] );
$levels_by_id = array_column( array_map( static fn( $item ) => [ 'id' => $item['id'], 'rank' => $item['level']['rank'] ?? 0 ], $named_page['items'] ), 'rank', 'id' );
check_same( 2, $levels_by_id[ (int) $raised_at_create['id'] ] ?? null, 'a list item carries its level' );
check_same( 0, $levels_by_id[ (int) $general['id'] ] ?? null, 'and null for General' );
check( array_key_exists( 'level', $named_page['items'][0] ), 'every list item has the key' );
$member_page = service()->list( contacts_policy( RL, MEMBER ), [] );
check( ! in_array( (int) $raised_at_create['id'], item_ids( $member_page ), true ), 'a member who fails level 2 does not see a level 2 record' );
check_same( [ 'id' => $rl1, 'name' => 'Confidential', 'rank' => 1 ], service()->get( contacts_policy( RL, MEMBER ), (int) $defaulted['id'] )['level'] ?? null, 'a record detail carries its level' );

// Agents: never record again stays with the app; restore needs full rights.
$doomed_rl = service()->create( contacts_policy( RL, MANAGER ), [ 'display_name' => 'Trashed then restored' ] );
service()->delete( contacts_policy( RL, MANAGER ), (int) $doomed_rl['id'], (int) $doomed_rl['revision'] );
check_error( service()->restore( contacts_policy( RL, MANAGER, 'agent' ), (int) $doomed_rl['id'] ), 'contacts_forbidden', 'an agent with read and write cannot restore' );
contacts_configure( RL, [ 'api_access' => 'full', 'api_full_until' => null ] );
$agent_restored = service()->restore( contacts_policy( RL, MANAGER, 'api' ), (int) $doomed_rl['id'] );
check( ! is_wp_error( $agent_restored ) && null === $agent_restored['deleted_at'], 'an API client with full rights restores for a manager' );
$asked_rl = service()->create( contacts_policy( RL, MANAGER ), [ 'display_name' => 'Asked to be forgotten by an agent', 'emails' => [ [ 'email' => 'agent-forget@example.org' ] ] ] );
foreach ( [ 'agent', 'api' ] as $via ) {
    $refused = service()->delete( contacts_policy( RL, ADMIN, $via ), (int) $asked_rl['id'], (int) $asked_rl['revision'], true );
    check_error( $refused, 'contacts_app_only', "{$via}: never record again stays with the app, even with full rights" );
    check_same( 403, is_wp_error( $refused ) ? $refused->get_error_data()['status'] : null, "{$via}: as a 403" );
}
check( null !== row( 'contacts', (int) $asked_rl['id'] ) && false === IARF_Group_Contacts_Suppression::is_suppressed( RL, 'agent-forget@example.org' ), 'and nothing was purged or suppressed' );
$agent_trash = service()->delete( contacts_policy( RL, ADMIN, 'agent' ), (int) $asked_rl['id'], (int) $asked_rl['revision'] );
check( ! is_wp_error( $agent_trash ), 'an agent may still move the record to the trash' );

// --- Second review: no agent loosens anything in a protected group (poc4) ---

const PR = 80;
/**
 * A group that gives agents everything and keeps a level from them, read by
 * MEMBER and NAMED; Core team, an ordinary label, is read by MEMBER only.
 *
 * @return array{0:int,1:int,2:int} The kept level, Core team, and an open level below the kept one.
 */
function protected_review_group(): array {
    contacts_world();
    contacts_group( PR );
    contacts_member( PR, ADMIN, 'admin' );
    contacts_member( PR, MEMBER );
    contacts_member( PR, NAMED );
    contacts_configure( PR, [ 'api_access' => 'full', 'api_full_until' => null ], [
        'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
        'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
        'manage' => [ 'roles' => [], 'users' => [] ],
    ] );
    return [
        contacts_label( PR, 'Confidential', [ 'rank' => 2, 'kept_from_external' => true, 'view' => [ 'roles' => [], 'users' => [ MEMBER, NAMED ] ] ] ),
        contacts_label( PR, 'Core team', [ 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] ),
        contacts_label( PR, 'Restricted', [ 'rank' => 1 ] ),
    ];
}

/** @param mixed $result */
function refused_for_protection( $result, string $code, string $what ): void {
    check_error( $result, $code, "review 2: an agent with everything may not {$what} in a protected group" );
    check_same( 'protected_group', $result instanceof WP_Error ? ( $result->get_error_data()['reason'] ?? null ) : null, "review 2: and is told the protection is why ({$what})" );
}

// (a) Lifting the record's own audience.
[ $pr_kept ] = protected_review_group();
$pr_record = contacts_record( PR, 'Ordinary contact', [ 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
$pr_entry = contacts_entry( PR, $pr_record, 'Gave evidence on case X', [ 'label_id' => $pr_kept ] );
check_same( false, contacts_policy( PR, NAMED )->can_view_entry( $pr_entry ), 'review 2: NAMED cannot read the kept entry on a record restricted to MEMBER' );
refused_for_protection( service()->update( contacts_policy( PR, ADMIN, 'agent' ), $pr_record, 1, [ 'restrictions' => [ 'view' => null ] ] ), 'contacts_restriction_forbidden', 'lift a record\'s audience' );
refused_for_protection( service()->update( contacts_policy( PR, ADMIN, 'api' ), $pr_record, 1, [ 'restrictions' => [ 'view' => [ 'roles' => [], 'users' => [ MEMBER, NAMED ] ] ] ] ), 'contacts_restriction_forbidden', 'widen a record\'s audience' );
check_same( false, contacts_policy( PR, NAMED )->can_view_entry( $pr_entry ), 'review 2: so NAMED still cannot read it' );
check( ! is_wp_error( service()->update( contacts_policy( PR, ADMIN ), $pr_record, 1, [ 'restrictions' => [ 'view' => null ] ] ) ), 'review 2: the app may lift it' );

// (b) Removing a restricting label, and lowering the record's level.
[ $pr_kept, $pr_team, $pr_level ] = protected_review_group();
$pr_record = contacts_record( PR, 'Ordinary contact', [ 'labels' => [ $pr_team ] ] );
$pr_entry = contacts_entry( PR, $pr_record, 'Gave evidence on case X', [ 'label_id' => $pr_kept ] );
refused_for_protection( service()->update( contacts_policy( PR, ADMIN, 'agent' ), $pr_record, 1, [ 'labels' => [] ] ), 'contacts_restriction_forbidden', 'remove a restricting label' );
check_same( false, contacts_policy( PR, NAMED )->can_view_entry( $pr_entry ), 'review 2: and NAMED still cannot read the kept entry' );
$pr_levelled = contacts_record( PR, 'Levelled contact', [ 'labels' => [ $pr_level ] ] );
refused_for_protection( service()->update( contacts_policy( PR, ADMIN, 'agent' ), $pr_levelled, 1, [ 'labels' => [] ] ), 'contacts_restriction_forbidden', 'lower a record\'s level' );
check( ! is_wp_error( service()->update( contacts_policy( PR, ADMIN, 'agent' ), $pr_levelled, 1, [ 'labels' => [ $pr_level, $pr_team ] ] ) ), 'review 2: adding a restriction stays open to it' );

// (c) Restoring from the trash.
[ $pr_kept ] = protected_review_group();
$pr_record = contacts_record( PR, 'Ordinary contact', [ 'deleted_at' => IARF_Group_Contacts_Store::now(), 'deleted_by' => ADMIN ] );
$pr_entry = contacts_entry( PR, $pr_record, 'Gave evidence on case X', [ 'label_id' => $pr_kept ] );
refused_for_protection( service()->restore( contacts_policy( PR, ADMIN, 'agent' ), $pr_record ), 'contacts_forbidden', 'restore a record' );
check_same( false, contacts_policy( PR, NAMED )->can_view_entry( $pr_entry ), 'review 2: and the record stays in the trash' );
check( ! is_wp_error( service()->restore( contacts_policy( PR, ADMIN ), $pr_record ) ), 'review 2: the app may restore it' );

// Where nothing is kept, an agent with everything still loosens.
contacts_world();
contacts_group( PR );
contacts_member( PR, ADMIN, 'admin' );
contacts_member( PR, MEMBER );
contacts_configure( PR, [ 'api_access' => 'full', 'api_full_until' => null ] );
$open_record = contacts_record( PR, 'Ordinary contact', [ 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
check( ! is_wp_error( service()->update( contacts_policy( PR, ADMIN, 'agent' ), $open_record, 1, [ 'restrictions' => [ 'view' => null ] ] ) ), 'review 2: with nothing kept an agent with everything lifts an audience' );
$open_trashed = contacts_record( PR, 'Trashed contact', [ 'deleted_at' => IARF_Group_Contacts_Store::now(), 'deleted_by' => ADMIN ] );
check( ! is_wp_error( service()->restore( contacts_policy( PR, ADMIN, 'agent' ), $open_trashed ) ), 'review 2: and restores' );

// --- Text as typed ------------------------------------------------------------

check_same( 'From: Jane <jane@example.org> hello', IARF_Group_Contacts_Store::clean_text( 'From: Jane <jane@example.org> hello', 200, 'notes' ), 'an address in angle brackets is kept' );
check_same( "< 5 people, can't", IARF_Group_Contacts_Store::clean_text( "< 5 people, can't", 200, 'notes' ), 'a lone angle bracket and an apostrophe are kept' );
check_same( '/a%20b/café', IARF_Group_Contacts_Store::clean_text( '/a%20b/café', 200, 'notes' ), 'percent escapes and accented letters are kept' );
check_same( "first\nsecond", IARF_Group_Contacts_Store::clean_text( "  first\r\nsecond\r  ", 200, 'notes' ), 'line ends become line feeds, and the ends are trimmed' );
check_same( "a\tb\nc", IARF_Group_Contacts_Store::clean_text( "a\x00\x07\tb\nc\x7f", 200, 'notes' ), 'control characters go, while tab and line feed stay' );
check_error( IARF_Group_Contacts_Store::clean_text( str_repeat( 'é', 5 ), 4, 'notes' ), 'contacts_invalid', 'the length limit still applies to the cleaned text' );

$typed = service()->create( $member, [ 'display_name' => 'Typed as written', 'notes' => "From: Jane <jane@example.org> hello\r\nCan't, see /a%20b/café", 'next_step' => 'Call <Jane>' ] );
check( ! is_wp_error( $typed ), 'a record with text as typed is created' );
check_same( "From: Jane <jane@example.org> hello\nCan't, see /a%20b/café", row( 'contacts', (int) $typed['id'] )['notes'], 'its notes are stored as typed' );
check_same( 'Call <Jane>', row( 'contacts', (int) $typed['id'] )['next_step'], 'and its next step' );
$typed_update = service()->update( $member, (int) $typed['id'], (int) row( 'contacts', (int) $typed['id'] )['revision'], [ 'notes' => 'Tom & Jerry <3' ] );
check( ! is_wp_error( $typed_update ), 'an update with text as typed is saved' );
check_same( 'Tom & Jerry <3', row( 'contacts', (int) $typed['id'] )['notes'], 'and stores the text as typed' );

// --- A lead who has not accepted the statement keeps the records they lead ---

contacts_world();
const SG = 40;
contacts_group( SG );
contacts_member( SG, ADMIN, 'admin' );
contacts_member( SG, MEMBER );
contacts_member( SG, NAMED );
contacts_configure( SG, [ 'statement' => 'Write only what helps the work.', 'statement_required' => true, 'statement_version' => 1 ], [
    'view' => [ 'roles' => [ 'members' ] ],
    'edit' => [ 'roles' => [ 'members' ] ],
] );
IARF_Group_Contacts_Store::accept_statement( SG, IARF_Group_Contacts_Settings::STATEMENT_FEATURE, ADMIN, 1 );
$sg_sensitive = contacts_label( SG, 'Sensitive', [ 'view' => [ 'users' => [ NAMED ] ] ] );
check_same( [ true, false ], [ contacts_policy( SG, MEMBER )->needs_statement(), contacts_policy( SG, MEMBER )->can_view() ], 'the lead has not accepted the statement, so may read nothing' );

$led = service()->create( contacts_policy( SG, ADMIN ), [ 'display_name' => 'Led by someone who has not accepted', 'lead_user_id' => MEMBER ] );
check( ! is_wp_error( $led ), 'a new record may name a member who has not accepted the statement as its lead, when that member would see it' );

$edited = contacts_record( SG, 'Led and then edited', [ 'lead_user_id' => MEMBER ] );
check( ! is_wp_error( service()->update( contacts_policy( SG, ADMIN ), $edited, 1, [ 'notes' => 'Followed up by phone' ] ) ), 'an edit to a record led by such a member is saved' );
check_error( service()->get( contacts_policy( SG, MEMBER ), $edited ), 'contacts_not_found', 'while the statement still keeps that member from reading it' );

$chosen = contacts_record( SG, 'Lead chosen later' );
check( ! is_wp_error( service()->update( contacts_policy( SG, ADMIN ), $chosen, 1, [ 'lead_user_id' => MEMBER ] ) ), 'a member who has not accepted the statement may be chosen as lead of an existing record' );

$hidden = contacts_record( SG, 'Hidden from its lead', [ 'lead_user_id' => MEMBER ] );
check_error( service()->update( contacts_policy( SG, ADMIN ), $hidden, 1, [ 'restrictions' => [ 'view' => [ 'users' => [ NAMED ] ] ] ] ), 'contacts_lead_cannot_see', 'a restriction that really hides the record from its lead is still refused' );
check_error( service()->update( contacts_policy( SG, ADMIN ), $hidden, 1, [ 'labels' => [ $sg_sensitive ] ] ), 'contacts_lead_cannot_see', 'and so is a label that hides it from its lead' );
check_error( service()->create( contacts_policy( SG, ADMIN ), [ 'display_name' => 'Hidden from its lead', 'lead_user_id' => MEMBER, 'labels' => [ $sg_sensitive ] ] ), 'contacts_lead_cannot_see', 'and a new record that a label hides from its lead is refused' );

finish( 'group_contacts_records_test' );
