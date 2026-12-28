<?php
/**
 * A roster share link reaches what it names and nothing else: it lists that roster's items and proposes to it,
 * and an item's edit link reads and changes that one item. Checked through the real policy repository and
 * kernel, with the route entries of the committed inventory, for private, hidden and public groups.
 */
declare(strict_types=1);

require __DIR__ . '/fixtures/roster_server_support.php';
roster_test_load_classes();

$security = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/';
foreach ( [
    'class-access-context.php',
    'class-policy-action.php',
    'class-policy-decision.php',
    'class-resource-reference.php',
    'class-service-authentication-context.php',
    'class-policy-kernel.php',
    'class-policy-repository.php',
] as $file ) {
    require_once $security . $file;
}

$db = new Roster_Test_WPDB();
$GLOBALS['wpdb'] = $db;
$db->tables['rosters'] = [
    75 => [ 'id' => 75, 'group_id' => 31, 'share_token' => 'token-public', 'name' => 'Public duty' ],
    76 => [ 'id' => 76, 'group_id' => 30, 'share_token' => 'token-private', 'name' => 'Private duty' ],
    77 => [ 'id' => 77, 'group_id' => 32, 'share_token' => 'token-hidden', 'name' => 'Hidden duty' ],
    78 => [ 'id' => 78, 'group_id' => 30, 'share_token' => null, 'name' => 'Links off' ],
];
$db->tables['items'] = [
    301 => [ 'id' => 301, 'roster_id' => 76, 'manager_id' => 9, 'edit_token' => 'item-token-private', 'item_type' => 'single', 'name' => 'Proposal' ],
    302 => [ 'id' => 302, 'roster_id' => 75, 'manager_id' => 9, 'edit_token' => null, 'item_type' => 'single', 'name' => 'Public shift' ],
];

// The roster and item facts come from the test rows; the token facts come from the real database helpers.
$repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn() => (int) $GLOBALS['roster_test_user_id'],
    'roster'          => static function ( $roster_id ) use ( $db ) {
        $row = $db->tables['rosters'][ (int) $roster_id ] ?? null;
        return $row ? [ 'exists' => true, 'group_id' => (int) $row['group_id'], 'visibility' => 'relationship' ] : null;
    },
    'roster_item'     => static function ( $item_id ) use ( $db ) {
        $item = $db->tables['items'][ (int) $item_id ] ?? null;
        $roster = $item ? ( $db->tables['rosters'][ (int) $item['roster_id'] ] ?? null ) : null;
        return $roster ? [
            'exists'     => true,
            'owner_id'   => (int) $item['manager_id'],
            'group_id'   => (int) $roster['group_id'],
            'visibility' => 'relationship',
        ] : null;
    },
] );
$kernel = new IARF_Policy_Kernel();

$inventory = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
$entry_for = static function ( string $callback, string $method ) use ( $inventory ): array {
    foreach ( $inventory['routes'] as $route ) {
        if ( ( $route['callback'] ?? '' ) === $callback && in_array( $method, (array) ( $route['methods'] ?? [] ), true ) ) {
            return $route;
        }
    }
    throw new RuntimeException( "No inventory route for {$method} {$callback}" );
};

const LIST_ITEMS = 'IARF_Cal_REST_Roster_Controller::get_items';
const CREATE_ITEM = 'IARF_Cal_REST_Roster_Controller::create_item';
const GET_ROSTER = 'IARF_Cal_REST_Roster_Controller::get_roster';
const GET_CONTEXT = 'IARF_Cal_REST_Roster_Controller::get_roster_context';
const GET_ITEM = 'IARF_Cal_REST_Roster_Controller::get_item';
const UPDATE_ITEM = 'IARF_Cal_REST_Roster_Controller::update_item';
const DELETE_ITEM = 'IARF_Cal_REST_Roster_Controller::delete_item';

$guest = 0;
$member = 7;
$cases = [
    // [what happens, callback, method, URL segments, JSON body, headers, signed-in user, allowed?]
    [ 'a guest lists a private roster with its link', LIST_ITEMS, 'GET', [ 'roster_id' => 76 ], [], [ 'X-IARF-Roster-Token' => 'token-private' ], $guest, true ],
    [ 'a guest lists a private roster without a link', LIST_ITEMS, 'GET', [ 'roster_id' => 76 ], [], [], $guest, false ],
    [ 'a guest lists a private roster with another roster\'s link', LIST_ITEMS, 'GET', [ 'roster_id' => 76 ], [], [ 'X-IARF-Roster-Token' => 'token-public' ], $guest, false ],
    [ 'a guest lists a hidden roster with its link', LIST_ITEMS, 'GET', [ 'roster_id' => 77 ], [], [ 'X-IARF-Roster-Token' => 'token-hidden' ], $guest, true ],
    [ 'a guest lists a public roster without a link', LIST_ITEMS, 'GET', [ 'roster_id' => 75 ], [], [], $guest, true ],
    [ 'a member who is not in a private group lists it without a link', LIST_ITEMS, 'GET', [ 'roster_id' => 76 ], [], [], $member, false ],
    [ 'a guest proposes to a private roster with its link', CREATE_ITEM, 'POST', [], [ 'roster_id' => 76, 'date' => '2027-03-01T18:00' ], [ 'X-IARF-Roster-Token' => 'token-private' ], $guest, true ],
    [ 'a guest proposes to a roster with another roster\'s link', CREATE_ITEM, 'POST', [], [ 'roster_id' => 76, 'date' => '2027-03-01T18:00' ], [ 'X-IARF-Roster-Token' => 'token-public' ], $guest, false ],
    [ 'a guest proposes to a roster whose link is off', CREATE_ITEM, 'POST', [], [ 'roster_id' => 78, 'date' => '2027-03-01T18:00' ], [ 'X-IARF-Roster-Token' => 'token-private' ], $guest, false ],
    [ 'a guest reads the roster settings with a link', GET_ROSTER, 'GET', [ 'id' => 76 ], [], [ 'X-IARF-Roster-Token' => 'token-private' ], $guest, false ],
    [ 'a guest reads the roster context with a link', GET_CONTEXT, 'GET', [ 'roster_id' => 76 ], [], [ 'X-IARF-Roster-Token' => 'token-private' ], $guest, false ],
    [ 'a guest reads one item with the roster link', GET_ITEM, 'GET', [ 'id' => 301 ], [], [ 'X-IARF-Roster-Token' => 'token-private' ], $guest, false ],
    [ 'a guest reads one item with its edit link', GET_ITEM, 'GET', [ 'id' => 301 ], [], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ], $guest, true ],
    [ 'a guest changes one item with its edit link', UPDATE_ITEM, 'PUT', [ 'id' => 301 ], [ 'name' => 'Changed' ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ], $guest, true ],
    [ 'a guest deletes one item with its edit link', DELETE_ITEM, 'DELETE', [ 'id' => 301 ], [], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ], $guest, true ],
    [ 'a guest changes an item with a wrong edit link', UPDATE_ITEM, 'PUT', [ 'id' => 301 ], [ 'name' => 'Changed' ], [ 'X-IARF-Roster-Item-Token' => 'item-token-wrong' ], $guest, false ],
    [ 'a guest changes an item with the roster link', UPDATE_ITEM, 'PUT', [ 'id' => 301 ], [ 'name' => 'Changed' ], [ 'X-IARF-Roster-Token' => 'token-private' ], $guest, false ],
    [ 'a guest reads a private item with an empty edit link', GET_ITEM, 'GET', [ 'id' => 301 ], [], [ 'X-IARF-Roster-Item-Token' => '' ], $guest, false ],
    [ 'a guest reads an item of a public roster without any link', GET_ITEM, 'GET', [ 'id' => 302 ], [], [], $guest, true ],
];

$failures = [];
foreach ( $cases as [ $what, $callback, $method, $url, $body, $headers, $user, $expected ] ) {
    $GLOBALS['roster_test_user_id'] = $user;
    $entry = $entry_for( $callback, $method );
    $request = new Roster_Test_Request( $url, $body, $headers );
    [ $actor, $resource ] = $repository->resolve( $request, $entry );
    $allowed = $kernel->decide( $actor, $resource, (string) $entry['action'] )->is_allowed();
    roster_test_assert( $allowed === $expected, "{$what}: expected " . ( $expected ? 'allowed' : 'denied' ) . ' by the route policy' );
}
$GLOBALS['roster_test_user_id'] = 7;

echo 'Roster share link policy test passed (' . count( $cases ) . " route decisions).\n";
