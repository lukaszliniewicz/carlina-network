<?php
/**
 * A native tab's name is the reader's language unless an administrator chose another name.
 *
 * Checked on the real navigation classes over the shared navigation stand-ins:
 *  - the English defaults of the native tabs are unchanged, and each one is built through the reader's translation;
 *  - a stored name equal to a native tab's English default does not pin English, and a chosen name still shows;
 *  - a navigation save keeps only the names an administrator chose: a default, in English or in the saving reader's
 *    language, and an empty name are dropped.
 */

declare(strict_types=1);

require __DIR__ . '/stubs/group_navigation_stubs.php';

function group_tab_names_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Group tab names test failed: {$message}\n" );
		exit( 1 );
	}
}

/** The navigation save's request, as the REST route hands it over. */
final class Group_Tab_Names_Save_Request implements ArrayAccess {
	public function __construct( private array $params, private int $group_id ) {}
	public function get_json_params(): array { return $this->params; }
	public function offsetExists( mixed $offset ): bool { return 'id' === $offset; }
	public function offsetGet( mixed $offset ): mixed { return 'id' === $offset ? $this->group_id : null; }
	public function offsetSet( mixed $offset, mixed $value ): void {}
	public function offsetUnset( mixed $offset ): void {}
}

$GLOBALS['group_tab_names_saved'] = [];
function groups_update_groupmeta( $group_id, $key, $value ): bool {
	$GLOBALS['group_tab_names_saved'][ (int) $group_id ][ $key ] = $value;
	return true;
}

$translate_fr = static fn( string $text, string $domain ): string => 'fr:' . $text;

/** @return array<string, array<string, mixed>> */
$tabs_of = static function ( int $group_id ): array {
	$response = IARF_API_Enrichment::instance()->enrich_group(
		new Group_Page_Navigation_Test_Response( [ 'id' => $group_id ] ),
		new Group_Page_Navigation_Test_Request(),
		(object) [ 'id' => $group_id ]
	)->get_data();
	$indexed = [];
	foreach ( $response['nav_items'] as $item ) {
		$indexed[ $item['slug'] ] = $item;
	}
	return $indexed;
};

// The English defaults are unchanged, and each label is built through the reader's translation when it is built.
$GLOBALS['group_navigation_translate'] = null;
foreach ( IARF_Group_Service::NATIVE_TAB_ENGLISH as $slug => $english ) {
	group_tab_names_assert( IARF_Group_Service::native_tab_name( (string) $slug ) === $english, "the English reader sees {$english} for {$slug}" );
}
group_tab_names_assert( null === IARF_Group_Service::native_tab_name( 'custom-page' ), 'a slug that is not a native tab has no default name' );
$GLOBALS['group_navigation_translate'] = $translate_fr;
group_tab_names_assert( 'fr:Events' === IARF_Group_Service::native_tab_name( 'events' ), 'a default tab name follows the reader\'s language' );

// A stored name equal to an English default was saved without a choice: it does not pin English. A chosen name shows.
$GLOBALS['group_page_navigation_groupmeta'][77] = [
	'iarf_group_tab_names' => [ 'home' => 'Home', 'members' => 'Membres' ],
];
$french = $tabs_of( 77 );
group_tab_names_assert( 'fr:Home' === $french['home']['name'] && ! isset( $french['home']['renamed'] ), 'a stored English default does not hold English on a French screen' );
group_tab_names_assert( 'Membres' === $french['members']['name'] && true === $french['members']['renamed'], 'a name an administrator chose still shows' );

$GLOBALS['group_navigation_translate'] = null;
$english = $tabs_of( 77 );
group_tab_names_assert( 'Home' === $english['home']['name'], 'the English reader keeps the English default' );

// A navigation save keeps only the names an administrator chose, whatever language the saving reader uses.
$GLOBALS['group_navigation_translate'] = $translate_fr;
( new IARF_Group_Service() )->update_group_nav_order( new Group_Tab_Names_Save_Request( [
	'order' => [ 'home', 'members', 'events', 'tasks' ],
	'names' => [
		'home'          => 'fr:Home',
		'members'       => 'Membres',
		'events'        => 'Events',
		'tasks'         => 'Tâches',
		'meetings'      => '',
		'private-notes' => 'Notes',
	],
], 78 ) );
group_tab_names_assert(
	[ 'members' => 'Membres', 'tasks' => 'Tâches', 'private-notes' => 'Notes' ] === $GLOBALS['group_tab_names_saved'][78]['iarf_group_tab_names'],
	'a save from a French screen keeps the chosen names and no default name'
);

$GLOBALS['group_navigation_translate'] = null;
( new IARF_Group_Service() )->update_group_nav_order( new Group_Tab_Names_Save_Request( [
	'order' => [ 'home' ],
	'names' => [ 'home' => 'Home', 'members' => 'Membres' ],
], 79 ) );
group_tab_names_assert(
	[ 'members' => 'Membres' ] === $GLOBALS['group_tab_names_saved'][79]['iarf_group_tab_names'],
	'a save from an English screen drops the English default'
);

fwrite( STDOUT, "Group tab names test passed.\n" );
