<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Deterministic authorization and response-classification kernel.
 *
 * All WordPress/BuddyPress reads must happen before this class is called. The
 * kernel consumes only immutable actor/resource facts and performs no I/O.
 */
final class IARF_Policy_Kernel {
    public const VERSION = '2026-08-29.1';

    public function decide( IARF_Access_Context $actor, IARF_Resource_Reference $resource, $action ) {
        $action = IARF_Policy_Action::normalize( $action );
        if ( $action === '' ) {
            return $this->deny( 'invalid_action' );
        }

        $visibility = $this->token( $resource->attribute( 'visibility', 'member' ), 'member' );
        if ( in_array( $visibility, [ 'deleted', 'missing' ], true ) ) {
            return $this->deny( 'resource_not_found' );
        }

        // A roster share link lists that roster's items and proposes to it; an item's edit link reads and changes
        // that one item. The repository sets each fact only on those routes and only when the presented token
        // matches, so a link opens nothing else, and it holds for private and hidden groups alike.
        if ( $resource->bool_attribute( 'roster_token' )
            && in_array( $action, [ IARF_Policy_Action::LIST, IARF_Policy_Action::CREATE ], true ) ) {
            return $this->allow( $resource, 'roster_token', 'no-store' );
        }
        if ( $resource->bool_attribute( 'roster_item_token' )
            && in_array( $action, [ IARF_Policy_Action::VIEW, IARF_Policy_Action::EDIT, IARF_Policy_Action::DELETE ], true ) ) {
            return $this->allow( $resource, 'roster_item_token', 'no-store' );
        }

        $auth_class = $this->token( $resource->attribute( 'auth_class', 'approved_member' ), 'approved_member' );
        if ( $auth_class === 'public' ) {
            if ( IARF_Policy_Action::is_read( $action ) && $visibility === 'public' ) {
                return $this->allow( $resource, 'public' );
            }
            // A course file asked for through a share link. The course service
            // decides which files the link opens; this only lets it be asked.
            if ( IARF_Policy_Action::is_read( $action ) && $resource->bool_attribute( 'course_share_link' ) ) {
                return $this->allow( $resource, 'course_share_link', 'no-store' );
            }
            if ( IARF_Policy_Action::is_read( $action ) && $visibility !== 'public' ) {
                $account_denial = $this->account_denial( $actor );
                if ( $account_denial !== '' ) return $this->deny( $account_denial );
                if ( $this->administrator_passes( $actor, $resource ) ) {
                    return $this->allow( $resource, 'administrator', 'no-store' );
                }
                $resource_decision = $this->resource_decision(
                    $actor,
                    $resource,
                    $action,
                    'relationship',
                    $visibility
                );
                if ( $resource_decision instanceof IARF_Policy_Decision ) return $resource_decision;
            }
            if (
                $resource->bool_attribute( 'public_mutation' )
                && in_array( $action, [ IARF_Policy_Action::CREATE, IARF_Policy_Action::JOIN ], true )
            ) {
                return $this->allow( $resource, 'public_mutation', 'no-store' );
            }
            return $this->deny( $actor->is_authenticated() ? 'resource_not_found' : 'authentication_required' );
        }

        if ( $auth_class === 'service' ) {
            $scope = $this->token( $resource->attribute( 'service_scope', '' ), '' );
            if (
                $actor->is_service()
                && ( $actor->has_capability( 'service' ) || ( $scope !== '' && $actor->has_capability( 'service:' . $scope ) ) )
            ) {
                return $this->allow( $resource, 'service_authenticated', 'no-store' );
            }
            return $this->deny( 'authentication_required' );
        }

        $account_denial = $this->account_denial( $actor );
        if ( $account_denial !== '' ) {
            if (
                $auth_class === 'self'
                && $resource->attribute( 'relationship_scope', '' ) === 'account_lifecycle'
                && $actor->is_authenticated()
                && $resource->int_attribute( 'owner_id' ) === $actor->user_id()
            ) {
                return $this->allow( $resource, 'owner_account_lifecycle', 'no-store' );
            }
            if (
                $actor->account_state() === 'anonymous'
                && $auth_class === 'relationship'
                && $resource->bool_attribute( 'permission_callback_authorized' )
            ) {
                $resource_decision = $this->resource_decision(
                    $actor,
                    $resource,
                    $action,
                    $auth_class,
                    $visibility
                );
                if ( $resource_decision instanceof IARF_Policy_Decision ) {
                    return $resource_decision;
                }
            }
            return $this->deny( $account_denial );
        }

        if ( $this->administrator_passes( $actor, $resource ) ) {
            return $this->allow( $resource, 'administrator', 'no-store' );
        }

        if ( $auth_class === 'self' ) {
            return $resource->int_attribute( 'owner_id' ) === $actor->user_id()
                ? $this->allow( $resource, 'owner', 'no-store' )
                : $this->deny( 'resource_not_found' );
        }

        if ( $auth_class === 'role_capability' ) {
            $required = $this->token( $resource->attribute( 'required_capability', '' ), '' );
            return $required !== '' && $actor->has_capability( $required )
                ? $this->allow( $resource, 'capability', 'no-store' )
                : $this->deny( 'resource_not_found' );
        }

        $resource_decision = $this->resource_decision( $actor, $resource, $action, $auth_class, $visibility );
        if ( $resource_decision instanceof IARF_Policy_Decision ) {
            return $resource_decision;
        }

        if ( $auth_class === 'approved_member' ) {
            return $this->allow( $resource, 'approved_member' );
        }

        return $this->deny( 'resource_not_found' );
    }

    /**
     * A site administrator passes every resource except a thread. A conversation
     * opens to those who take part in it, and the chat place for reported
     * conversations (returning false) is the only other way in.
     */
    private function administrator_passes( IARF_Access_Context $actor, IARF_Resource_Reference $resource ) {
        return $actor->is_site_administrator() && $resource->type() !== 'thread';
    }

    private function resource_decision(
        IARF_Access_Context $actor,
        IARF_Resource_Reference $resource,
        $action,
        $auth_class,
        $visibility
    ) {
        $type = $resource->type();

        if ( str_ends_with( $type, '_collection' ) ) {
            $group_id = $resource->int_attribute( 'group_id' );
            if ( $group_id > 0 ) {
                return $this->group_decision( $actor, $group_id, $resource, $action, $visibility );
            }

            return in_array(
                $action,
                [
                    IARF_Policy_Action::VIEW,
                    IARF_Policy_Action::LIST,
                    IARF_Policy_Action::CREATE,
                    IARF_Policy_Action::JOIN,
                ],
                true
            )
                ? $this->allow( $resource, 'approved_collection', IARF_Policy_Action::is_read( $action ) ? '' : 'no-store' )
                : $this->deny( 'resource_not_found' );
        }

        if ( $type === 'group' ) {
            // A parent group's administrator approves, rejects or removes a subgroup's parent link.
            // They need not be a member of the subgroup, which may be hidden; the service decides
            // which of the two administrators may do what. Nothing else of the subgroup opens.
            $parent_id = $resource->int_attribute( 'parent_group_id' );
            if (
                $parent_id > 0
                && $this->token( $resource->attribute( 'relationship_scope', '' ), '' ) === 'parent_request'
                && in_array( $action, [ IARF_Policy_Action::MANAGE, IARF_Policy_Action::DELETE ], true )
                && ! empty( $actor->group_relationship( $parent_id )['admin'] )
            ) {
                return $this->allow( $resource, 'parent_group_admin', 'no-store' );
            }
            return $this->group_decision( $actor, $resource->id(), $resource, $action, $visibility );
        }

        if ( $type === 'activity' ) {
            $group_id = $resource->int_attribute( 'group_id' );
            if ( $group_id > 0 ) {
                // A guest of this discussion, or someone invited to its meeting, takes part in that discussion and
                // nothing else in the group. Their relationship is read from the root post on every request.
                $relationship = $actor->group_relationship( $group_id );
                $is_group_member = ! empty( $relationship['member'] ) || ! empty( $relationship['admin'] );
                if ( ! $is_group_member && $this->is_discussion_guest( $relationship, $resource ) ) {
                    return $this->discussion_guest_decision( $actor, $resource, $action );
                }

                $visibility_action = in_array(
                    $action,
                    [ IARF_Policy_Action::EDIT, IARF_Policy_Action::DELETE ],
                    true
                ) ? IARF_Policy_Action::VIEW : $action;
                $group_decision = $this->group_decision(
                    $actor,
                    $group_id,
                    $resource,
                    $visibility_action,
                    $visibility
                );
                if ( ! $group_decision->is_allowed() ) return $group_decision;
            } elseif ( ! in_array( $visibility, [ 'public', 'member' ], true ) ) {
                return $resource->int_attribute( 'owner_id' ) === $actor->user_id()
                    ? $this->allow( $resource, 'owner', 'no-store' )
                    : $this->deny( 'resource_not_found' );
            }

            if ( in_array( $action, [ IARF_Policy_Action::EDIT, IARF_Policy_Action::DELETE ], true ) ) {
                $relationship = $actor->group_relationship( $group_id );
                $is_owner = $resource->int_attribute( 'owner_id' ) === $actor->user_id();
                $is_group_admin = ! empty( $relationship['admin'] );
                return $is_owner || $is_group_admin
                    ? $this->allow( $resource, $is_owner ? 'owner' : 'group_admin', 'no-store' )
                    : $this->deny( 'resource_not_found' );
            }

            return $this->allow( $resource, 'activity_visible' );
        }

        if ( $type === 'thread' ) {
            $relationship = $actor->thread_relationship( $resource->id() );
            if ( empty( $relationship['participant'] ) ) {
                return $this->deny( 'resource_not_found' );
            }
            $owner_id = $resource->int_attribute( 'owner_id' );
            if (
                $owner_id > 0
                && in_array( $action, [ IARF_Policy_Action::EDIT, IARF_Policy_Action::DELETE ], true )
                && $owner_id !== $actor->user_id()
            ) {
                return $this->deny( 'resource_not_found' );
            }
            return $this->allow( $resource, 'thread_participant', 'no-store' );
        }

        if ( $type === 'course' ) {
            $relationship = $actor->course_relationship( $resource->id() );
            $is_instructor = ! empty( $relationship['instructor'] );
            $is_student = ! empty( $relationship['student'] );
            // Course staff read a published course and its discussion but take
            // part in nothing through these relationship scopes: reads only.
            $staff_reads = ! empty( $relationship['staff_reader'] ) && IARF_Policy_Action::is_read( $action );
            $relationship_scope = $this->token(
                $resource->attribute( 'relationship_scope', '' ),
                ''
            );

            if ( $resource->bool_attribute( 'course_preview_requested' ) ) {
                return IARF_Policy_Action::is_read( $action ) && ! empty( $relationship['draft_preview'] )
                    ? $this->allow( $resource, 'course_draft_preview', 'no-store' )
                    : $this->deny( 'resource_not_found' );
            }
            if ( $action === IARF_Policy_Action::JOIN ) {
                return $resource->bool_attribute( 'enrollable' )
                    ? $this->allow( $resource, 'course_enrollable', 'no-store' )
                    : $this->deny( 'resource_not_found' );
            }
            // Course-management routes have already passed their granular,
            // course-scoped permission callback (manager, instructor, grader,
            // analyst, and so on). Preserve that narrower authorization here
            // instead of collapsing every staff role into an instructor.
            if ( $relationship_scope === 'course_management' ) {
                return $resource->bool_attribute( 'permission_callback_authorized' )
                    ? $this->allow( $resource, 'course_management_permission', 'no-store' )
                    : $this->deny( 'resource_not_found' );
            }
            if ( in_array( $action, [ IARF_Policy_Action::EDIT, IARF_Policy_Action::DELETE, IARF_Policy_Action::MANAGE ], true ) ) {
                return $is_instructor
                    ? $this->allow( $resource, 'course_instructor', 'no-store' )
                    : $this->deny( 'resource_not_found' );
            }
            if ( $relationship_scope === 'course_participant' ) {
                if ( $is_student || $is_instructor ) return $this->allow( $resource, 'course_participant', 'private' );
                return $staff_reads
                    ? $this->allow( $resource, 'course_staff_reader', 'private' )
                    : $this->deny( 'resource_not_found' );
            }
            if ( $staff_reads && ! in_array( $visibility, [ 'public', 'member' ], true ) && ! $is_student && ! $is_instructor ) {
                return $this->allow( $resource, 'course_staff_reader' );
            }
            if ( in_array( $visibility, [ 'public', 'member' ], true ) || $is_student || $is_instructor ) {
                return $this->allow(
                    $resource,
                    $visibility === 'public' ? 'course_public' : ( $visibility === 'member' ? 'approved_member' : 'course_relationship' )
                );
            }
            return $this->deny( 'resource_not_found' );
        }

        if ( $type === 'meeting' ) {
            $group_id = $resource->int_attribute( 'group_id' );
            if ( $group_id <= 0 ) return $this->deny( 'resource_not_found' );

            $group_decision = $this->group_decision( $actor, $group_id, $resource, $action, $visibility );
            if ( $group_decision->is_allowed() ) return $group_decision;

            // A participant can read only the meeting to which they were
            // explicitly invited. This is not group membership, topic guest
            // access, or a general resource permission.
            if ( IARF_Policy_Action::is_read( $action ) && $resource->bool_attribute( 'meeting_participant' ) ) {
                return $this->allow( $resource, 'meeting_participant', 'private' );
            }
            if ( IARF_Policy_Action::is_read( $action ) && $resource->bool_attribute( 'meeting_ics_token' ) ) {
                return $this->allow( $resource, 'meeting_ics_token', 'no-store' );
            }
            return $this->deny( 'resource_not_found' );
        }

        if ( $type === 'work_entry' ) {
            return $resource->int_attribute( 'owner_id' ) === $actor->user_id()
                ? $this->allow(
                    $resource,
                    'owner',
                    IARF_Policy_Action::is_read( $action ) ? '' : 'no-store'
                )
                : $this->deny( 'resource_not_found' );
        }

        if ( in_array( $type, [ 'calendar_event', 'roster', 'poll', 'post', 'task' ], true ) ) {
            $owner_id = $resource->int_attribute( 'owner_id' );
            $group_id = $resource->int_attribute( 'group_id' );
            $is_owner = $owner_id > 0 && $owner_id === $actor->user_id();

            if (
                $type === 'poll'
                && $resource->bool_attribute( 'linked_meeting_valid' )
                && $resource->bool_attribute( 'linked_meeting_bidirectional' )
                && $resource->bool_attribute( 'linked_meeting_participant' )
                && in_array( $action, [ IARF_Policy_Action::VIEW, IARF_Policy_Action::LIST, IARF_Policy_Action::CREATE ], true )
            ) {
                return $this->allow(
                    $resource,
                    'meeting_participant',
                    IARF_Policy_Action::is_read( $action ) ? 'private' : 'no-store'
                );
            }

            if ( $group_id > 0 ) {
                $relationship = $actor->group_relationship( $group_id );
                $is_group_admin = ! empty( $relationship['admin'] );
                if (
                    in_array(
                        $action,
                        [
                            IARF_Policy_Action::EDIT,
                            IARF_Policy_Action::DELETE,
                            IARF_Policy_Action::MANAGE,
                            IARF_Policy_Action::MODERATE,
                        ],
                        true
                    )
                ) {
                    return $is_owner || $is_group_admin
                        ? $this->allow( $resource, $is_owner ? 'owner' : 'group_admin', 'no-store' )
                        : $this->deny( 'resource_not_found' );
                }
                return $this->group_decision( $actor, $group_id, $resource, $action, $visibility );
            }

            if (
                in_array(
                    $action,
                    [
                        IARF_Policy_Action::EDIT,
                        IARF_Policy_Action::DELETE,
                        IARF_Policy_Action::MANAGE,
                        IARF_Policy_Action::MODERATE,
                    ],
                    true
                )
            ) {
                return $is_owner || $resource->bool_attribute( 'permission_callback_authorized' )
                    ? $this->allow( $resource, $is_owner ? 'owner' : 'resource_permission', 'no-store' )
                    : $this->deny( 'resource_not_found' );
            }
            if ( $visibility === 'public' || $is_owner || $resource->bool_attribute( 'permission_callback_authorized' ) ) {
                return $this->allow( $resource, $visibility === 'public' ? 'public_resource' : 'resource_permission' );
            }
            return $this->deny( 'resource_not_found' );
        }

        if ( in_array( $type, [ 'member', 'member_collection' ], true ) ) {
            return $this->allow( $resource, 'approved_member' );
        }

        if ( $auth_class === 'relationship' ) {
            if ( $resource->bool_attribute( 'permission_callback_authorized' ) ) {
                return $this->allow(
                    $resource,
                    'resource_permission',
                    IARF_Policy_Action::is_read( $action ) ? '' : 'no-store'
                );
            }
            return $this->deny( 'resource_not_found' );
        }

        return null;
    }

    private function is_discussion_guest( array $relationship, IARF_Resource_Reference $resource ): bool {
        return ! empty( $relationship['topic_guest'] ) || $resource->bool_attribute( 'meeting_participant' );
    }

    private function discussion_guest_decision( IARF_Access_Context $actor, IARF_Resource_Reference $resource, $action ) {
        if ( IARF_Policy_Action::is_read( $action ) ) {
            return $this->allow( $resource, 'discussion_guest', 'private' );
        }
        if ( in_array( $action, [ IARF_Policy_Action::CREATE, IARF_Policy_Action::REACT ], true ) ) {
            return $this->allow( $resource, 'discussion_guest', 'no-store' );
        }
        // A guest edits or deletes only their own reply. Moderating stays with the group.
        if (
            in_array( $action, [ IARF_Policy_Action::EDIT, IARF_Policy_Action::DELETE ], true )
            && $resource->int_attribute( 'owner_id' ) === $actor->user_id()
        ) {
            return $this->allow( $resource, 'owner', 'no-store' );
        }
        return $this->deny( 'resource_not_found' );
    }

    private function group_decision(
        IARF_Access_Context $actor,
        $group_id,
        IARF_Resource_Reference $resource,
        $action,
        $visibility
    ) {
        $relationship = $actor->group_relationship( (int) $group_id );
        $is_member = ! empty( $relationship['member'] ) || ! empty( $relationship['admin'] );
        $is_admin = ! empty( $relationship['admin'] );
        $is_invited = ! empty( $relationship['invited'] );
        $is_topic_guest = ! empty( $relationship['topic_guest'] );

        // A group feature with record-level permissions of its own (group
        // contacts) has already passed its route permission callback, which
        // decides who may read or change what. The kernel adds the outer
        // boundary: a current member of this group, whatever the group's
        // visibility. Invitations, topic-guest access and public groups open
        // nothing here, and responses are never stored.
        $relationship_scope = $this->token( $resource->attribute( 'relationship_scope', '' ), '' );
        if ( $relationship_scope === 'group_feature' ) {
            return $is_member && $resource->bool_attribute( 'permission_callback_authorized' )
                ? $this->allow( $resource, 'group_feature_permission', 'no-store' )
                : $this->deny( 'resource_not_found' );
        }

        if ( in_array( $action, [ IARF_Policy_Action::MANAGE, IARF_Policy_Action::MODERATE ], true ) ) {
            return $is_admin
                ? $this->allow( $resource, 'group_admin', 'no-store' )
                : $this->deny( 'resource_not_found' );
        }

        if ( in_array( $action, [ IARF_Policy_Action::EDIT, IARF_Policy_Action::DELETE ], true ) ) {
            return $is_admin
                ? $this->allow( $resource, 'group_admin', 'no-store' )
                : $this->deny( 'resource_not_found' );
        }

        if ( $is_topic_guest && IARF_Policy_Action::is_read( $action ) ) {
            return $this->allow( $resource, 'group_topic_guest', 'private' );
        }

        if ( $action === IARF_Policy_Action::JOIN ) {
            return $is_member || $is_invited || $visibility === 'public'
                ? $this->allow(
                    $resource,
                    $is_member ? 'group_member' : ( $is_invited ? 'group_invited' : 'group_public' ),
                    'no-store'
                )
                : $this->deny( 'resource_not_found' );
        }

        if ( in_array( $visibility, [ 'private', 'hidden', 'relationship' ], true ) && ! $is_member ) {
            return $this->deny( 'resource_not_found' );
        }

        if ( in_array( $action, [ IARF_Policy_Action::CREATE, IARF_Policy_Action::REACT ], true ) && ! $is_member ) {
            return $this->deny( 'resource_not_found' );
        }

        return $this->allow(
            $resource,
            $is_member ? 'group_member' : ( $is_invited ? 'group_invited' : 'group_public' )
        );
    }

    private function account_denial( IARF_Access_Context $actor ) {
        if ( $actor->account_state() === 'pending' ) return 'pending_approval';
        if ( in_array( $actor->account_state(), [ 'suspended', 'deleted', 'invalid' ], true ) ) return 'account_suspended';
        if ( ! $actor->is_approved() ) return 'authentication_required';
        return '';
    }

    private function allow( IARF_Resource_Reference $resource, $reason, $cache_override = '' ) {
        $data_class = $this->token( $resource->attribute( 'data_class', 'private' ), 'private' );
        $projection = $this->projection( $resource->attribute( 'projection', $resource->type() . '.default' ) );
        $cache_policy = $cache_override !== ''
            ? $cache_override
            : $this->token( $resource->attribute( 'cache_policy', 'no-store' ), 'no-store' );

        return IARF_Policy_Decision::allow(
            $this->token( $reason, 'allowed' ),
            $data_class,
            $projection,
            $cache_policy,
            self::VERSION
        );
    }

    private function deny( $reason ) {
        return IARF_Policy_Decision::deny( $this->token( $reason, 'resource_not_found' ), self::VERSION );
    }

    private function token( $value, $fallback ) {
        $value = strtolower( preg_replace( '/[^a-z0-9_.:-]/', '', (string) $value ) );
        return $value !== '' ? $value : (string) $fallback;
    }

    private function projection( $value ) {
        $value = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $value );
        return $value !== '' ? $value : 'none';
    }
}
