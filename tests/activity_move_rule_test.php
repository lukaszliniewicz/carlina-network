<?php

/**
 * Who may move an activity or a reply: the answer the move route gives, and the answer the feed gives for the
 * Move action. The real IARF_Activity_Controller decides over a BuddyPress activity double.
 *
 *   php tests/activity_move_rule_test.php
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['viewer']       = 0;
$GLOBALS['site_admins']  = [];
$GLOBALS['group_admins'] = [];

// A group post, a reply to it, a post of another group and a sitewide post.
$GLOBALS['activities'] = [
    10 => [ 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 5 ],
    11 => [ 'type' => 'activity_comment', 'component' => 'groups', 'item_id' => 10 ],
    12 => [ 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 6 ],
    13 => [ 'type' => 'activity_update', 'component' => 'activity', 'item_id' => 0 ],
];

class BP_Activity_Activity {
    public $id = 0;
    public $type = '';
    public $component = '';
    public $item_id = 0;

    public function __construct( $id = 0 ) {
        $row = $GLOBALS['activities'][ (int) $id ] ?? null;
        if ( null === $row ) return;
        $this->id        = (int) $id;
        $this->type      = $row['type'];
        $this->component = $row['component'];
        $this->item_id   = $row['item_id'];
    }
}

function is_user_logged_in() {
    return $GLOBALS['viewer'] > 0;
}

function get_current_user_id() {
    return (int) $GLOBALS['viewer'];
}

function current_user_can( $capability ) {
    return 'manage_options' === $capability && in_array( $GLOBALS['viewer'], $GLOBALS['site_admins'], true );
}

function groups_is_user_admin( $user_id, $group_id ) {
    return in_array( (int) $user_id, $GLOBALS['group_admins'][ (int) $group_id ] ?? [], true );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-activity-controller.php';

$failures = 0;
$checks   = 0;

function expect_answer( string $label, $actual, bool $expected, int &$failures, int &$checks ): void {
    ++$checks;
    if ( $actual === $expected ) return;
    ++$failures;
    fwrite( STDERR, "FAIL: {$label}: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n" );
}

$controller = ( new ReflectionClass( IARF_Activity_Controller::class ) )->newInstanceWithoutConstructor();

// Viewer, who they are, and which of the activities they may move.
$viewers = [
    'a signed-out visitor'           => [ 0, [ 10 => false, 11 => false, 12 => false, 13 => false ] ],
    'a member of the group'          => [ 20, [ 10 => false, 11 => false, 12 => false, 13 => false ] ],
    'an administrator of group 5'    => [ 21, [ 10 => true, 11 => true, 12 => false, 13 => false ] ],
    'a site administrator'           => [ 22, [ 10 => true, 11 => true, 12 => true, 13 => true ] ],
];

$GLOBALS['group_admins'] = [ 5 => [ 21 ] ];
$GLOBALS['site_admins']  = [ 22 ];

foreach ( $viewers as $who => [ $viewer, $expected_by_activity ] ) {
    $GLOBALS['viewer'] = $viewer;
    foreach ( $expected_by_activity as $activity_id => $expected ) {
        $label = "{$who}, activity {$activity_id}";
        // The move route's permission check, as the REST server calls it.
        expect_answer( "route, {$label}", $controller->check_activity_context_admin( [ 'id' => $activity_id ] ), $expected, $failures, $checks );
        // The feed's answer for the Move action, given the activity it has.
        expect_answer( "feed, {$label}", IARF_Activity_Controller::may_manage_context( new BP_Activity_Activity( $activity_id ) ), $expected, $failures, $checks );
    }
}

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed.\n" );
    exit( 1 );
}

echo "activity move rule: {$checks} checks passed\n";
