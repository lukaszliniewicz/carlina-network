<?php
/**
 * Promote and demote a group member over REST, where BuddyPress never sets its
 * page-routing admin flag and only trusts an acting admin passed to it.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['promotion_actor'] = 8;
$GLOBALS['promotion_admins'] = [ 34 => [ 8 ] ];
$GLOBALS['promotion_calls'] = [];
$GLOBALS['promotion_grants'] = [];

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}

final class IARF_Group_Hierarchy_Service {
    public static function instance(): self {
        return new self();
    }

    public function change_role( callable $change ) {
        return $change();
    }

    public function grant_promotion( int $group_id, int $user_id ): void {
        $GLOBALS['promotion_grants'][] = [ $group_id, $user_id ];
    }

    public function release_promotion( int $group_id, int $user_id ): void {
        $GLOBALS['promotion_releases'][] = [ $group_id, $user_id ];
    }
}

function get_current_user_id(): int {
    return $GLOBALS['promotion_actor'];
}

function groups_is_user_creator( int $user_id, int $group_id ): bool {
    return false;
}

function groups_is_user_member( int $user_id, int $group_id ): bool {
    return 34 === $group_id && in_array( $user_id, [ 502, 501 ], true );
}

function groups_is_user_admin( int $user_id, int $group_id ): bool {
    return in_array( $user_id, $GLOBALS['promotion_admins'][ $group_id ] ?? [], true );
}

/** BuddyPress 14.5 checks: without an acting admin only bp_is_item_admin(), false in REST. */
function promotion_bp_user_can( int $group_id, int $group_admin_id ): bool {
    return $group_admin_id ? groups_is_user_admin( $group_admin_id, $group_id ) : false;
}

function groups_promote_member( int $user_id, int $group_id, string $status, int $group_admin_id = 0 ): bool {
    $GLOBALS['promotion_calls'][] = [ 'promote', $user_id, $group_id, $status, $group_admin_id ];
    return promotion_bp_user_can( $group_id, $group_admin_id );
}

function groups_demote_member( int $user_id, int $group_id, int $group_admin_id = 0 ): bool {
    $GLOBALS['promotion_calls'][] = [ 'demote', $user_id, $group_id, $group_admin_id ];
    return promotion_bp_user_can( $group_id, $group_admin_id );
}

function group_member_promotion_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Group member promotion test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$service = new IARF_Group_Service();

$result = $service->promote_member( 34, 501, 'mod' );
group_member_promotion_assert( $result === [ 'success' => true, 'role' => 'mod' ], 'a group admin promotes a member to moderator' );
group_member_promotion_assert( $GLOBALS['promotion_calls'][0] === [ 'promote', 501, 34, 'mod', 8 ], 'promotion passes the acting admin to BuddyPress' );
group_member_promotion_assert( $GLOBALS['promotion_grants'] === [ [ 34, 501 ] ], 'promotion records the direct grant' );

$result = $service->promote_member( 34, 501, 'member' );
group_member_promotion_assert( $result === [ 'success' => true, 'role' => 'member' ], 'a group admin demotes a moderator to member' );
group_member_promotion_assert( $GLOBALS['promotion_calls'][1] === [ 'demote', 501, 34, 8 ], 'demotion passes the acting admin to BuddyPress' );

$GLOBALS['promotion_actor'] = 501;
$result = $service->promote_member( 34, 502, 'admin' );
group_member_promotion_assert( $result instanceof WP_Error && $result->code === 'promote_failed', 'BuddyPress still refuses an actor who is not a group admin' );

$result = $service->promote_member( 34, 502, 'owner' );
group_member_promotion_assert( $result instanceof WP_Error && $result->code === 'invalid_role', 'an unknown role is refused' );

echo "Group member promotion test passed.\n";
