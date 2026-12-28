<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$root = dirname( __DIR__ );

require $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-action.php';
require $root . '/wp-content/plugins/iarf-network/inc/security/class-access-context.php';
require $root . '/wp-content/plugins/iarf-network/inc/security/class-resource-reference.php';
require $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-decision.php';
require $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-kernel.php';

function phase2_policy_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['phase2_policy_passes'] = $passes;
}

function phase2_actor(
    int $user_id,
    string $state,
    array $capabilities = [],
    array $relationships = []
): IARF_Access_Context {
    return new IARF_Access_Context( $user_id, $state, $capabilities, $relationships );
}

function phase2_resource( string $type, int $id, array $attributes = [] ): IARF_Resource_Reference {
    return new IARF_Resource_Reference( $type, $id, $attributes );
}

$kernel = new IARF_Policy_Kernel();
$anonymous = phase2_actor( 0, 'anonymous' );
$pending = phase2_actor( 12, 'pending' );
$suspended = phase2_actor( 13, 'suspended' );
$member = phase2_actor( 14, 'approved' );
$administrator = phase2_actor( 15, 'approved', [ 'manage_options', 'bp_moderate' ] );

$public_member = phase2_resource( 'member', 22, [
    'auth_class'   => 'public',
    'visibility'   => 'public',
    'data_class'   => 'public',
    'projection'   => 'member.public',
    'cache_policy' => 'shared',
] );

$decision = $kernel->decide( $anonymous, $public_member, IARF_Policy_Action::VIEW );
phase2_policy_assert( $decision->is_allowed(), 'anonymous actors can view explicitly public resources' );
phase2_policy_assert( $decision->projection() === 'member.public', 'public reads use the declared public projection' );
phase2_policy_assert( $decision->cache_policy() === 'shared', 'public projections can be shared-cacheable' );
phase2_policy_assert( $decision->data_class() === 'public', 'public projection retains its public data class' );

phase2_policy_assert(
    $kernel->decide( $pending, $public_member, IARF_Policy_Action::VIEW )->is_allowed(),
    'pending actors receive only the same explicitly public projection available anonymously'
);
phase2_policy_assert(
    $kernel->decide( $suspended, $public_member, IARF_Policy_Action::VIEW )->is_allowed(),
    'suspended actors cannot gain more than an anonymous public projection'
);

$member_directory = phase2_resource( 'member_collection', 0, [
    'auth_class'   => 'approved_member',
    'visibility'   => 'member',
    'data_class'   => 'member',
    'projection'   => 'member.summary',
    'cache_policy' => 'private',
] );

$pending_decision = $kernel->decide( $pending, $member_directory, IARF_Policy_Action::LIST );
phase2_policy_assert( ! $pending_decision->is_allowed(), 'pending actors cannot read member-only resources' );
phase2_policy_assert( $pending_decision->reason() === 'pending_approval', 'pending denial has a stable reason' );
phase2_policy_assert(
    $kernel->decide( $suspended, $member_directory, IARF_Policy_Action::LIST )->reason() === 'account_suspended',
    'suspension denial has a stable reason'
);
phase2_policy_assert(
    $kernel->decide( $member, $member_directory, IARF_Policy_Action::LIST )->is_allowed(),
    'approved actors retain legitimate member-only reads'
);

$self_resource = phase2_resource( 'member', 14, [
    'auth_class'   => 'self',
    'owner_id'     => 14,
    'data_class'   => 'private',
    'projection'   => 'member.self',
    'cache_policy' => 'no-store',
] );
$other_self_resource = phase2_resource( 'member', 99, [
    'auth_class'   => 'self',
    'owner_id'     => 99,
    'data_class'   => 'private',
    'projection'   => 'member.self',
    'cache_policy' => 'no-store',
] );

phase2_policy_assert(
    $kernel->decide( $member, $self_resource, IARF_Policy_Action::EDIT )->is_allowed(),
    'actors can edit their own self-scoped resource'
);
phase2_policy_assert(
    $kernel->decide( $member, $other_self_resource, IARF_Policy_Action::EDIT )->reason() === 'resource_not_found',
    'self-scope denial does not enumerate another member'
);
phase2_policy_assert(
    $kernel->decide( $administrator, $other_self_resource, IARF_Policy_Action::EDIT )->is_allowed(),
    'site administrators retain explicit recovery access'
);

$privacy_resource = phase2_resource( 'privacy_request', 12, [
    'auth_class'         => 'self',
    'owner_id'           => 12,
    'relationship_scope' => 'account_lifecycle',
    'data_class'         => 'private',
    'projection'         => 'privacy_request.self',
    'cache_policy'       => 'no-store',
] );
phase2_policy_assert(
    $kernel->decide( $pending, $privacy_resource, IARF_Policy_Action::MANAGE )->is_allowed(),
    'pending actors can exercise privacy rights for their own account'
);
$suspended_privacy_resource = $privacy_resource->with_attribute( 'owner_id', 13 );
phase2_policy_assert(
    $kernel->decide( $suspended, $suspended_privacy_resource, IARF_Policy_Action::MANAGE )->is_allowed(),
    'suspended actors can exercise privacy rights for their own account'
);
phase2_policy_assert(
    $kernel->decide( $pending, $suspended_privacy_resource, IARF_Policy_Action::MANAGE )->reason() === 'pending_approval',
    'the lifecycle exception cannot be used against another account'
);

$admin_resource = phase2_resource( 'settings', 0, [
    'auth_class'         => 'role_capability',
    'required_capability'=> 'manage_options',
    'data_class'         => 'administrator',
    'projection'         => 'settings.masked',
    'cache_policy'       => 'no-store',
] );
phase2_policy_assert(
    $kernel->decide( $member, $admin_resource, IARF_Policy_Action::MANAGE )->reason() === 'resource_not_found',
    'role denial is non-enumerating'
);
phase2_policy_assert(
    $kernel->decide( $administrator, $admin_resource, IARF_Policy_Action::MANAGE )->is_allowed(),
    'the declared capability grants administrator commands'
);

$private_group = phase2_resource( 'group', 30, [
    'auth_class'   => 'relationship',
    'visibility'   => 'private',
    'data_class'   => 'relationship',
    'projection'   => 'group.member',
    'cache_policy' => 'private',
] );
$group_member = phase2_actor( 20, 'approved', [], [
    'groups' => [ 30 => [ 'member' => true, 'admin' => false ] ],
] );
$group_admin = phase2_actor( 21, 'approved', [], [
    'groups' => [ 30 => [ 'member' => true, 'admin' => true ] ],
] );
$topic_guest = phase2_actor( 23, 'approved', [], [
    'groups' => [ 30 => [ 'member' => false, 'admin' => false, 'topic_guest' => true ] ],
] );

phase2_policy_assert(
    $kernel->decide( $member, $private_group, IARF_Policy_Action::VIEW )->reason() === 'resource_not_found',
    'private groups are not enumerable by strangers'
);
phase2_policy_assert(
    $kernel->decide( $group_member, $private_group, IARF_Policy_Action::VIEW )->is_allowed(),
    'private-group members retain view access'
);
phase2_policy_assert(
    $kernel->decide( $group_member, $private_group, IARF_Policy_Action::MANAGE )->reason() === 'resource_not_found',
    'ordinary group members cannot manage the group'
);
phase2_policy_assert(
    $kernel->decide( $group_admin, $private_group, IARF_Policy_Action::MANAGE )->is_allowed(),
    'group administrators retain management access'
);
phase2_policy_assert(
    $kernel->decide( $topic_guest, $private_group, IARF_Policy_Action::LIST )->is_allowed(),
    'explicit topic guests can read their private-group topic projection'
);
phase2_policy_assert(
    $kernel->decide( $topic_guest, $private_group, IARF_Policy_Action::CREATE )->reason() === 'resource_not_found',
    'topic-guest read access does not imply general private-group write access'
);

// A group feature with its own record-level permissions (group contacts):
// the route callback decides who may do what, the kernel keeps the group's
// current membership as the outer boundary for every action.
$group_feature = phase2_resource( 'group', 30, [
    'auth_class'                     => 'relationship',
    'visibility'                     => 'private',
    'relationship_scope'             => 'group_feature',
    'permission_callback_authorized' => true,
    'data_class'                     => 'relationship',
    'projection'                     => 'group.relationship',
    'cache_policy'                   => 'private',
] );
$invited_member = phase2_actor( 24, 'approved', [], [
    'groups' => [ 30 => [ 'member' => false, 'admin' => false, 'invited' => true ] ],
] );
foreach ( IARF_Policy_Action::all() as $feature_action ) {
    $feature_decision = $kernel->decide( $group_member, $group_feature, $feature_action );
    phase2_policy_assert(
        $feature_decision->reason() === 'group_feature_permission' && $feature_decision->cache_policy() === 'no-store',
        "a member whose feature callback passed may {$feature_action} a group feature, never stored"
    );
    foreach ( [ 'stranger' => $member, 'topic guest' => $topic_guest, 'invited' => $invited_member, 'anonymous' => $anonymous ] as $label => $outsider ) {
        phase2_policy_assert(
            ! $kernel->decide( $outsider, $group_feature, $feature_action )->is_allowed(),
            "a {$label} cannot {$feature_action} a group feature even when the callback passed"
        );
    }
}
phase2_policy_assert(
    $kernel->decide( $group_admin, $group_feature, IARF_Policy_Action::DELETE )->reason() === 'group_feature_permission',
    'group administrators reach a group feature through the same branch'
);
$public_group_feature = $group_feature->with_attribute( 'visibility', 'public' );
foreach ( [ IARF_Policy_Action::VIEW, IARF_Policy_Action::LIST, IARF_Policy_Action::JOIN, IARF_Policy_Action::CREATE ] as $feature_action ) {
    phase2_policy_assert(
        ! $kernel->decide( $member, $public_group_feature, $feature_action )->is_allowed()
            && ! $kernel->decide( $anonymous, $public_group_feature, $feature_action )->is_allowed(),
        "a public group does not open its feature records to non-members ({$feature_action})"
    );
}
phase2_policy_assert(
    $kernel->decide( $group_member, $public_group_feature, IARF_Policy_Action::EDIT )->reason() === 'group_feature_permission',
    'members of a public group keep feature access'
);
$unchecked_group_feature = $group_feature->with_attribute( 'permission_callback_authorized', false );
phase2_policy_assert(
    $kernel->decide( $group_member, $unchecked_group_feature, IARF_Policy_Action::VIEW )->reason() === 'resource_not_found'
        && $kernel->decide( $group_admin, $unchecked_group_feature, IARF_Policy_Action::EDIT )->reason() === 'resource_not_found',
    'a group feature fails closed without a route permission callback of its own'
);
phase2_policy_assert(
    $kernel->decide( $group_member, $private_group, IARF_Policy_Action::EDIT )->reason() === 'resource_not_found',
    'ordinary group routes still keep edits to group administrators'
);
phase2_policy_assert(
    $kernel->decide( $pending, $group_feature, IARF_Policy_Action::VIEW )->reason() === 'pending_approval',
    'pending accounts are refused before the group feature branch'
);
// Site administrators are admitted before any resource branch, here as on
// every route. For them the feature's own permission callback is the only
// gate: contacts refuses an administrator who is neither a member of the
// group nor a holder of its oversight capability.
phase2_policy_assert(
    $kernel->decide( $administrator, $group_feature, IARF_Policy_Action::VIEW )->reason() === 'administrator'
        && $kernel->decide( $administrator, $unchecked_group_feature, IARF_Policy_Action::EDIT )->reason() === 'administrator',
    'a site administrator passes the kernel on a group feature, so its callback must be the gate'
);

$group_activity = phase2_resource( 'activity', 41, [
    'auth_class'   => 'relationship',
    'visibility'   => 'private',
    'group_id'     => 30,
    'owner_id'     => 20,
    'data_class'   => 'relationship',
    'projection'   => 'activity.member',
    'cache_policy' => 'private',
] );
phase2_policy_assert(
    $kernel->decide( $member, $group_activity, IARF_Policy_Action::VIEW )->reason() === 'resource_not_found',
    'activity visibility inherits its private group'
);
phase2_policy_assert(
    $kernel->decide( $group_member, $group_activity, IARF_Policy_Action::VIEW )->is_allowed(),
    'group members can view activity in their group'
);
phase2_policy_assert(
    $kernel->decide( $group_member, $group_activity, IARF_Policy_Action::EDIT )->is_allowed(),
    'activity owners retain edit access'
);

$thread = phase2_resource( 'thread', 55, [
    'auth_class'   => 'relationship',
    'data_class'   => 'private',
    'projection'   => 'thread.participant',
    'cache_policy' => 'no-store',
] );
$participant = phase2_actor( 31, 'approved', [], [
    'threads' => [ 55 => [ 'participant' => true ] ],
] );
phase2_policy_assert(
    $kernel->decide( $participant, $thread, IARF_Policy_Action::VIEW )->is_allowed(),
    'thread participants can join and read their thread'
);
phase2_policy_assert(
    $kernel->decide( $participant, $thread, IARF_Policy_Action::CREATE )->is_allowed(),
    'thread participants can create message-like events'
);
$owned_message = phase2_resource( 'thread', 55, [
    'auth_class'   => 'relationship',
    'owner_id'     => 31,
    'data_class'   => 'private',
    'projection'   => 'thread.participant',
    'cache_policy' => 'no-store',
] );
$other_participant = phase2_actor( 33, 'approved', [], [
    'threads' => [ 55 => [ 'participant' => true ] ],
] );
phase2_policy_assert(
    $kernel->decide( $participant, $owned_message, IARF_Policy_Action::EDIT )->is_allowed(),
    'message owners can edit their own canonicalized message'
);
phase2_policy_assert(
    $kernel->decide( $other_participant, $owned_message, IARF_Policy_Action::REACT )->is_allowed(),
    'other thread participants can react to a canonicalized message'
);
phase2_policy_assert(
    $kernel->decide( $other_participant, $owned_message, IARF_Policy_Action::EDIT )->reason() === 'resource_not_found',
    'thread participation alone cannot edit another participant message'
);
phase2_policy_assert(
    $kernel->decide( $other_participant, $owned_message, IARF_Policy_Action::DELETE )->reason() === 'resource_not_found',
    'thread participation alone cannot delete another participant message'
);
phase2_policy_assert(
    $kernel->decide( $member, $thread, IARF_Policy_Action::VIEW )->reason() === 'resource_not_found',
    'numeric thread IDs do not grant access'
);

$thread_collection = phase2_resource( 'thread_collection', 0, [
    'auth_class'   => 'relationship',
    'data_class'   => 'private',
    'projection'   => 'thread.self',
    'cache_policy' => 'no-store',
] );
phase2_policy_assert(
    $kernel->decide( $member, $thread_collection, IARF_Policy_Action::LIST )->is_allowed(),
    'approved actors can list only their repository-scoped thread collection'
);
phase2_policy_assert(
    ! $kernel->decide( $pending, $thread_collection, IARF_Policy_Action::LIST )->is_allowed(),
    'pending actors cannot gain access through collection policy'
);

$owned_event = phase2_resource( 'calendar_event', 75, [
    'auth_class'   => 'relationship',
    'owner_id'     => 14,
    'data_class'   => 'relationship',
    'projection'   => 'calendar_event.relationship',
    'cache_policy' => 'private',
] );
phase2_policy_assert(
    $kernel->decide( $member, $owned_event, IARF_Policy_Action::EDIT )->is_allowed(),
    'resource owners retain event editing'
);
phase2_policy_assert(
    $kernel->decide( $group_member, $owned_event, IARF_Policy_Action::EDIT )->reason() === 'resource_not_found',
    'unrelated approved actors cannot edit an owned event'
);

$legacy_resource = phase2_resource( 'library_resource', 91, [
    'auth_class'                    => 'relationship',
    'permission_callback_authorized'=> true,
    'data_class'                    => 'relationship',
    'projection'                    => 'library_resource.relationship',
    'cache_policy'                  => 'private',
] );
phase2_policy_assert(
    $kernel->decide( $member, $legacy_resource, IARF_Policy_Action::VIEW )->is_allowed(),
    'a reviewed resource-aware route callback remains valid as a second policy adapter'
);
$legacy_resource = $legacy_resource->with_attribute( 'permission_callback_authorized', false );
phase2_policy_assert(
    $kernel->decide( $member, $legacy_resource, IARF_Policy_Action::VIEW )->reason() === 'resource_not_found',
    'login alone is never accepted as legacy relationship evidence'
);

$opaque_public_resource = phase2_resource( 'document', 92, [
    'auth_class'                    => 'relationship',
    'permission_callback_authorized'=> true,
    'data_class'                    => 'relationship',
    'projection'                    => 'document.relationship',
    'cache_policy'                  => 'no-store',
] );
phase2_policy_assert(
    $kernel->decide( $anonymous, $opaque_public_resource, IARF_Policy_Action::VIEW )->is_allowed(),
    'an anonymous request already authorized by a resource-aware route capability remains available'
);
phase2_policy_assert(
    $kernel->decide( $pending, $opaque_public_resource, IARF_Policy_Action::VIEW )->reason() === 'pending_approval',
    'resource callbacks cannot let an authenticated pending account bypass account policy'
);
$opaque_public_resource = $opaque_public_resource->with_attribute( 'permission_callback_authorized', false );
phase2_policy_assert(
    $kernel->decide( $anonymous, $opaque_public_resource, IARF_Policy_Action::VIEW )->reason() === 'authentication_required',
    'anonymous relationship access still fails closed without a successful resource callback'
);

$course_roster = phase2_resource( 'course', 120, [
    'auth_class'         => 'relationship',
    'visibility'         => 'public',
    'relationship_scope'=> 'course_participant',
    'data_class'         => 'relationship',
    'projection'         => 'course.relationship',
    'cache_policy'       => 'private',
] );
$course_outsider = phase2_actor( 40, 'approved', [], [
    'courses' => [ 120 => [ 'student' => false, 'instructor' => false ] ],
] );
$course_student = phase2_actor( 41, 'approved', [], [
    'courses' => [ 120 => [ 'student' => true, 'instructor' => false ] ],
] );
phase2_policy_assert(
    $kernel->decide( $course_outsider, $course_roster, IARF_Policy_Action::LIST )->reason() === 'resource_not_found',
    'public course visibility does not expose participant-only resources'
);
phase2_policy_assert(
    $kernel->decide( $course_student, $course_roster, IARF_Policy_Action::LIST )->is_allowed(),
    'enrolled students retain participant-only course reads'
);
$course_management = phase2_resource( 'course', 120, [
    'auth_class'                    => 'relationship',
    'visibility'                    => 'relationship',
    'relationship_scope'           => 'course_management',
    'permission_callback_authorized'=> true,
    'data_class'                    => 'relationship',
    'projection'                    => 'course.relationship',
    'cache_policy'                  => 'no-store',
] );
phase2_policy_assert(
    $kernel->decide( $course_outsider, $course_management, IARF_Policy_Action::LIST )->reason() === 'course_management_permission',
    'granular course staff callbacks authorize private management reads without pretending every role is an instructor'
);
phase2_policy_assert(
    $kernel->decide( $course_outsider, $course_management, IARF_Policy_Action::EDIT )->reason() === 'course_management_permission',
    'granular course staff callbacks authorize only the management mutation that already passed its route permission'
);
$course_management = $course_management->with_attribute( 'permission_callback_authorized', false );
phase2_policy_assert(
    $kernel->decide( $course_outsider, $course_management, IARF_Policy_Action::LIST )->reason() === 'resource_not_found',
    'course management still fails closed without a successful route-specific capability check'
);
$open_enrollment_course = phase2_resource( 'course', 121, [
    'auth_class'   => 'relationship',
    'visibility'   => 'relationship',
    'enrollable'   => true,
    'data_class'   => 'relationship',
    'projection'   => 'course.relationship',
    'cache_policy' => 'no-store',
] );
$closed_enrollment_course = $open_enrollment_course->with_attribute( 'enrollable', false );
phase2_policy_assert(
    $kernel->decide( $course_outsider, $open_enrollment_course, IARF_Policy_Action::JOIN )->is_allowed(),
    'approved members can self-enroll in a published enrollable course'
);
phase2_policy_assert(
    $kernel->decide( $course_outsider, $closed_enrollment_course, IARF_Policy_Action::JOIN )->reason() === 'resource_not_found',
    'unpublished or otherwise closed courses cannot be joined'
);

$public_write = phase2_resource( 'registration', 0, [
    'auth_class'   => 'public',
    'visibility'   => 'public',
    'data_class'   => 'private',
    'projection'   => 'registration.result',
    'cache_policy' => 'no-store',
] );
phase2_policy_assert(
    $kernel->decide( $anonymous, $public_write, IARF_Policy_Action::CREATE )->reason() === 'authentication_required',
    'public classification alone never implies anonymous mutation'
);
$public_write = $public_write->with_attribute( 'public_mutation', true );
phase2_policy_assert(
    $kernel->decide( $anonymous, $public_write, IARF_Policy_Action::CREATE )->is_allowed(),
    'explicitly classified registration-like public mutations remain possible'
);

$deleted = phase2_resource( 'activity', 71, [
    'auth_class' => 'public',
    'visibility' => 'deleted',
] );
phase2_policy_assert(
    $kernel->decide( $administrator, $deleted, IARF_Policy_Action::VIEW )->reason() === 'resource_not_found',
    'deleted resources remain non-enumerable even to ordinary reads'
);
phase2_policy_assert(
    $kernel->decide( $member, $public_member, 'invented_action' )->reason() === 'invalid_action',
    'unknown policy actions fail closed'
);

$serialized = $kernel->decide( $participant, $thread, IARF_Policy_Action::VIEW )->to_array();
phase2_policy_assert(
    array_keys( $serialized ) === [ 'allowed', 'reason', 'data_class', 'projection', 'cache_policy', 'policy_version' ],
    'policy decisions expose only stable non-content diagnostics'
);

echo 'Phase 2 policy kernel tests passed (' . (int) $GLOBALS['phase2_policy_passes'] . " assertions).\n";
