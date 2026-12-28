<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * The edit right that each history entry on a list page shows, against the real policy and the real SQL.
 *
 * Each row must show what the single-entry check gives for that entry, and a page must cost the same
 * number of statements whatever its size: the rights are settled once for the page.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-entries-service.php';

const G = 5;
const ADMIN = 1;
const MEMBER = 3;
const NAMED = 4;
const MANAGER = 5;

/** Counts the statements the code sends to the database and passes every call on to the fixture. */
final class Statement_Counting_DB {
	public int $statements = 0;

	public function __construct( private object $db ) {}

	public function __call( string $method, array $args ): mixed {
		if ( in_array( $method, [ 'query', 'get_var', 'get_row', 'get_results', 'get_col' ], true ) ) {
			$this->statements++;
		}
		return $this->db->{$method}( ...$args );
	}

	public function __get( string $name ): mixed {
		return $this->db->{$name};
	}

	public function __set( string $name, mixed $value ): void {
		$this->db->{$name} = $value;
	}
}

contacts_world();
contacts_group( G );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MEMBER );
contacts_member( G, NAMED );
contacts_member( G, MANAGER );
contacts_configure( G, [ 'entry_editing' => 'authors' ], [
	'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
	'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
	'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ],
] );

// A label that members may see but not edit, on some entries; authors differ across the record.
$locked = contacts_label( G, 'Locked', [ 'edit' => [ 'users' => [ ADMIN ] ] ] );
$record = contacts_record( G, 'Ada Lovelace' );
$open_own = $locked_own = 0;
for ( $number = 1; $number <= 60; $number++ ) {
	$fields = [
		'occurred_on' => sprintf( '2026-02-%02d', 1 + $number % 28 ),
		'created_by'  => 0 === $number % 3 ? NAMED : MEMBER,
	];
	if ( 0 === $number % 5 ) {
		$fields['label_id'] = $locked;
	}
	$id = contacts_entry( G, $record, "Note {$number}", $fields );
	if ( 4 === $number ) {
		$open_own = $id;
	}
	if ( 5 === $number ) {
		$locked_own = $id;
	}
}
$trashed_record = contacts_record( G, 'Trashed record', [ 'deleted_at' => IARF_Group_Contacts_Store::now() ] );
contacts_entry( G, $trashed_record, 'Written before the record was trashed', [ 'occurred_on' => '2026-03-01', 'created_by' => MEMBER ] );

$service = new IARF_Group_Contacts_Entries_Service();
$viewers = [ 'member' => MEMBER, 'named' => NAMED, 'manager' => MANAGER, 'admin' => ADMIN ];

foreach ( [ 'authors', 'editors' ] as $setting ) {
	contacts_configure( G, [ 'entry_editing' => $setting ] );
	foreach ( $viewers as $who => $user ) {
		$policy = contacts_policy( G, $user );
		$page = $service->list( $policy, $record, [ 'per_page' => 100 ] );
		check( ! is_wp_error( $page ), "{$who} lists the record ({$setting})" );
		$rows = is_wp_error( $page ) ? [] : $page['items'];
		check_same( 60, count( $rows ), "{$who} sees all sixty entries ({$setting})" );
		foreach ( $rows as $row ) {
			check_same(
				$policy->can_edit_entry( $row['id'], $row['contact_id'], $row['created_by'] ),
				$row['can']['edit'],
				"{$who} ({$setting}): the edit right on entry {$row['id']} is the one the entry gives"
			);
		}
		$by_id = array_column( $rows, null, 'id' );
		if ( MEMBER === $user ) {
			check_same( true, $by_id[ $open_own ]['can']['edit'], "a member may edit their own entry in a level nobody blocks ({$setting})" );
			check_same( false, $by_id[ $locked_own ]['can']['edit'], "a member may not edit their own entry in a label they may not edit ({$setting})" );
		}
		if ( MANAGER === $user ) {
			check_same( true, $by_id[ $locked_own ]['can']['edit'], "a manager may edit an entry in a label members may not edit ({$setting})" );
		}
	}

	// A trashed record's history is read-only for everyone, whatever their rights on its entries.
	$manager = contacts_policy( G, MANAGER );
	$trash = $service->list( $manager, $trashed_record, [ 'per_page' => 100 ] );
	check( ! is_wp_error( $trash ) && 1 === count( $trash['items'] ), "a manager reads the trashed record's history ({$setting})" );
	foreach ( is_wp_error( $trash ) ? [] : $trash['items'] as $row ) {
		check_same( false, $row['can']['edit'], "the history of a trashed record shows no edit right ({$setting})" );
	}
}

// The same page of each size costs the same number of statements: nothing is asked again for each entry.
// The first page of a person also reads the group's labels once, so each person is warmed up first.
$counting = new Statement_Counting_DB( $GLOBALS['wpdb'] );
$GLOBALS['wpdb'] = $counting;
contacts_configure( G, [ 'entry_editing' => 'authors' ] );
$statements = [];
foreach ( [ 'member' => MEMBER, 'manager' => MANAGER ] as $who => $user ) {
	$policy = contacts_policy( G, $user );
	$service->list( $policy, $record, [ 'per_page' => 1 ] );
	foreach ( [ 5, 50 ] as $per_page ) {
		$before = $counting->statements;
		$service->list( $policy, $record, [ 'per_page' => $per_page ] );
		$statements[ $who ][ $per_page ] = $counting->statements - $before;
	}
	check_same(
		$statements[ $who ][5],
		$statements[ $who ][50],
		"{$who}: a page of 50 entries costs the statements of a page of 5 (" . $statements[ $who ][50] . ' against ' . $statements[ $who ][5] . ')'
	);
}
finish( 'group_contacts_history_rights_test' );
