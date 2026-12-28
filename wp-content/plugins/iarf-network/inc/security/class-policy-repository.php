<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-topic-delete-request.php';

/**
 * Narrow WordPress/BuddyPress adapter for pre-resolving policy facts.
 *
 * The kernel never calls this class. Tests can inject side-effect-free
 * callables while production uses the default WordPress/BuddyPress readers.
 */
final class IARF_Policy_Repository {
    /** Routes a roster share link may use: the items of its roster, and a proposal for it. */
    private const ROSTER_LINK_CALLBACKS = [ 'IARF_Cal_REST_Roster_Controller::get_items' ];
    private const ROSTER_CREATE_LINK_CALLBACKS = [ 'IARF_Cal_REST_Roster_Controller::create_item' ];
    /** Routes an item's edit link may use: read and change that one item. */
    private const ROSTER_ITEM_LINK_CALLBACKS = [
        'IARF_Cal_REST_Roster_Controller::get_item',
        'IARF_Cal_REST_Roster_Controller::update_item',
        'IARF_Cal_REST_Roster_Controller::delete_item',
    ];

    private $adapters;

    public function __construct( array $adapters = [] ) {
        $this->adapters = $adapters;
    }

    /**
     * Return the immutable actor and canonical resource for one route.
     */
    public function resolve( $request, array $entry ) {
        $service_scope = IARF_Service_Authentication_Context::scope( $request );
        if ( ( $entry['auth_class'] ?? '' ) === 'service' ) {
            $capabilities = $service_scope !== '' ? [ 'service:' . $service_scope ] : [];
            return [
                new IARF_Access_Context( 0, $service_scope !== '' ? 'service' : 'anonymous', $capabilities ),
                $this->base_resource( $entry, 0, [
                    'visibility' => 'private',
                    'service_scope' => (string) ( $entry['service_scope'] ?? '' ),
                ] ),
            ];
        }

        $user_id = max( 0, (int) $this->call( 'current_user_id', [], $this->default_current_user_id() ) );
        $account_state = $user_id > 0
            ? (string) $this->call( 'account_state', [ $user_id ], $this->default_account_state( $user_id ) )
            : 'anonymous';
        $capabilities = (array) $this->call(
            'capabilities',
            [ $user_id, $entry ],
            $this->default_capabilities( $user_id, $entry )
        );
        if ( ( $entry['required_capability'] ?? '' ) === 'route_permission' ) {
            $capabilities[] = 'route_permission';
        }

        $resolved = $this->resolve_resource( $request, $entry, $user_id );
        $actor = new IARF_Access_Context(
            $user_id,
            $account_state,
            $capabilities,
            (array) ( $resolved['relationships'] ?? [] )
        );

        return [ $actor, $resolved['resource'] ];
    }

    private function resolve_resource( $request, array $entry, $user_id ) {
        $resolver = (string) ( $entry['resource']['resolver'] ?? '' );
        $type = (string) ( $entry['resource']['type'] ?? 'unknown' );
        $cache_policy = (string) ( $entry['cache_policy'] ?? 'no-store' );
        if ( $user_id > 0 && $cache_policy === 'shared' ) {
            $cache_policy = 'private';
        }
        $attributes = [
            'auth_class'                    => (string) ( $entry['auth_class'] ?? 'approved_member' ),
            'data_class'                    => (string) ( $entry['data_class'] ?? 'private' ),
            'projection'                    => (string) ( $entry['projection'] ?? 'none' ),
            'cache_policy'                  => $cache_policy,
            'public_mutation'               => ! empty( $entry['public_mutation'] ),
            'required_capability'           => (string) ( $entry['required_capability'] ?? '' ),
            'service_scope'                 => (string) ( $entry['service_scope'] ?? '' ),
            'route_callback'                => (string) ( $entry['callback'] ?? '' ),
            'relationship_scope'            => (string) ( $entry['resource']['scope'] ?? '' ),
            'permission_callback_authorized'=> ( $entry['permission_model'] ?? '' ) === 'resource',
            'visibility'                    => ( $entry['auth_class'] ?? '' ) === 'public' ? 'public' : 'member',
        ];
        // Preview is a separate read relationship, never an instructor or
        // enrollment. Only these explicit read callbacks can consume it.
        $attributes['course_preview_requested'] = 'working_draft' === $this->param( $request, 'view' )
            && in_array( (string) ( $entry['action'] ?? '' ), [ 'view', 'list' ], true )
            && in_array( (string) ( $entry['callback'] ?? '' ), [
                'IARF_LMS_API_Controller::get_course',
                'IARF_LMS_API_Controller::get_media_tracks',
                'IARF_LMS_API_Controller::download_attachment',
                'IARF_LMS_API_Controller::download_syllabus_file',
                'IARF_LMS_Page_Controller::get_page',
            ], true );
        $relationships = [];

        if ( $resolver === 'current_actor' ) {
            if ( $type === 'thread' ) $type = 'thread_collection';
            $attributes['owner_id'] = $user_id;
            return $this->resolved( $type, $user_id, $attributes, $relationships );
        }
        if ( $resolver === 'current_actor_threads' || $resolver === 'thread_participants:ids' ) {
            $attributes['owner_id'] = $user_id;
            return $this->resolved( 'thread_collection', 0, $attributes, $relationships );
        }

        if ( str_starts_with( $resolver, 'member_slug:' ) ) {
            $slug = (string) $this->route_param( $request, substr( $resolver, strlen( 'member_slug:' ) ) );
            $member = $slug === 'me' && $user_id > 0
                ? [
                    'id'    => $user_id,
                    'state' => (string) $this->call(
                        'account_state',
                        [ $user_id ],
                        $this->default_account_state( $user_id )
                    ),
                ]
                : $this->call( 'member_by_slug', [ $slug ], $this->default_member_by_slug( $slug ) );
            if ( ! is_array( $member ) || empty( $member['id'] ) ) {
                $attributes['visibility'] = 'missing';
                return $this->resolved( 'member', 0, $attributes, $relationships );
            }

            $member_id = (int) $member['id'];
            $target_state = (string) ( $member['state'] ?? $this->default_account_state( $member_id ) );
            if ( $target_state !== 'approved' && $member_id !== $user_id ) {
                $attributes['visibility'] = 'missing';
            }
            $view_as = $this->param( $request, 'view_as' );
            if ( null !== $view_as ) {
                // The owner gets what somebody else would, not their own fuller answer.
                $attributes['view_as'] = true;
            } elseif ( $member_id === $user_id && $user_id > 0 ) {
                $attributes['projection'] = 'member.self';
                $attributes['data_class'] = 'private';
                $attributes['cache_policy'] = 'no-store';
            }
            if ( $slug === 'me' && $member_id === $user_id && $user_id > 0 && IARF_Policy_Action::is_read( (string) ( $entry['action'] ?? '' ) ) ) {
                // Profiles are for approved members, but `me` is the account
                // reading itself, which the pending screen needs at any
                // approval status (the account-approval gate exempts it too).
                $attributes['auth_class'] = 'self';
                $attributes['relationship_scope'] = 'account_lifecycle';
            }
            $attributes['owner_id'] = $member_id;
            return $this->resolved( 'member', $member_id, $attributes, $relationships );
        }

        if ( str_starts_with( $resolver, 'member:' ) ) {
            $member_id = (int) $this->route_param( $request, substr( $resolver, strlen( 'member:' ) ) );
            $attributes['owner_id'] = $member_id;
            return $this->resolved( 'member', $member_id, $attributes, $relationships );
        }

        if ( str_starts_with( $resolver, 'work_entry:' ) ) {
            $entry_id = (int) $this->route_param( $request, substr( $resolver, strlen( 'work_entry:' ) ) );
            $facts = $this->call( 'work_entry', [ $entry_id, $user_id ], $this->default_work_entry( $entry_id ) );
            if ( ! is_array( $facts ) || empty( $facts['exists'] ) || $entry_id <= 0 ) {
                $attributes['visibility'] = 'missing';
            }
            $attributes['owner_id'] = is_array( $facts ) ? (int) ( $facts['owner_id'] ?? 0 ) : 0;
            return $this->resolved( 'work_entry', $entry_id, $attributes, $relationships );
        }

        if ( str_starts_with( $resolver, 'message_to_thread:' ) ) {
            $message_id = (int) $this->route_param( $request, substr( $resolver, strlen( 'message_to_thread:' ) ) );
            $message = $this->call( 'message', [ $message_id, $user_id ], $this->default_message( $message_id ) );
            $thread_id = is_array( $message ) ? (int) ( $message['thread_id'] ?? 0 ) : 0;
            if ( $thread_id <= 0 ) $attributes['visibility'] = 'missing';
            if ( is_array( $message ) ) $attributes['owner_id'] = (int) ( $message['owner_id'] ?? 0 );
            return $this->resolve_thread( $thread_id, $user_id, $attributes );
        }

        if ( str_starts_with( $resolver, 'thread:' ) ) {
            return $this->resolve_thread(
                (int) $this->route_param( $request, substr( $resolver, strlen( 'thread:' ) ) ),
                $user_id,
                $attributes
            );
        }

        if ( str_starts_with( $resolver, 'request_thread:' ) ) {
            $keys = explode( ',', substr( $resolver, strlen( 'request_thread:' ) ) );
            // Only a scalar names an existing conversation. A recipients list starts a
            // new one, and casting it to an integer would name conversation 1.
            $value = $this->first_param( $request, $keys );
            $thread_id = is_scalar( $value ) ? (int) $value : 0;
            return $thread_id > 0
                ? $this->resolve_thread( $thread_id, $user_id, $attributes )
                : $this->resolved( 'thread_collection', 0, $attributes, $relationships );
        }

        if ( str_starts_with( $resolver, 'activity:' ) || str_starts_with( $resolver, 'request_activity:' ) ) {
            if (
                ( $entry['path'] ?? '' ) === '/iarf/v1/activity'
                && ( $entry['action'] ?? '' ) === 'create'
                && (string) $this->param( $request, 'type' ) !== 'activity_comment'
            ) {
                // Root-post item_id is the legacy group destination, not an activity ID.
                $group_id = (int) $this->param( $request, 'group_id' );
                if ( $group_id <= 0 && (string) $this->param( $request, 'component' ) === 'groups' ) {
                    $group_id = (int) $this->param( $request, 'item_id' );
                }
                return $group_id > 0
                    ? $this->resolve_group( $group_id, $user_id, $attributes )
                    : $this->resolved( 'activity_collection', 0, $attributes, $relationships );
            }

            $prefix = str_starts_with( $resolver, 'activity:' ) ? 'activity:' : 'request_activity:';
            // An activity: resolver names the route segment; only a
            // request_activity: resolver reads its id from the request body.
            $activity_id = $prefix === 'activity:'
                ? (int) $this->route_param( $request, explode( ',', substr( $resolver, strlen( $prefix ) ) )[0] )
                : (int) $this->first_param( $request, explode( ',', substr( $resolver, strlen( $prefix ) ) ) );
            if ( $activity_id <= 0 ) {
                if ( $prefix !== 'activity:' ) {
                    $group_id = (int) $this->first_param( $request, [ 'item_id', 'group_id' ] );
                    if ( $group_id > 0 ) return $this->resolve_group( $group_id, $user_id, $attributes );
                }
                return $this->resolved( 'activity_collection', 0, $attributes, $relationships );
            }

            $activity = $this->call( 'activity', [ $activity_id, $user_id ], $this->default_activity( $activity_id ) );
            if ( ! is_array( $activity ) || empty( $activity['exists'] ) ) {
                $attributes['visibility'] = 'missing';
                return $this->resolved( 'activity', $activity_id, $attributes, $relationships );
            }
            $attributes['owner_id'] = (int) ( $activity['owner_id'] ?? 0 );
            $attributes['group_id'] = (int) ( $activity['group_id'] ?? 0 );
            $attributes['visibility'] = (string) ( $activity['visibility'] ?? ( $attributes['group_id'] ? 'private' : 'member' ) );
            if ( $attributes['group_id'] > 0 ) {
                $group = $this->group_facts( $attributes['group_id'], $user_id );
                $attributes['visibility'] = (string) ( $group['visibility'] ?? $attributes['visibility'] );
                if ( $attributes['visibility'] !== 'public' ) {
                    $attributes['projection'] = 'activity.relationship';
                    $attributes['data_class'] = 'relationship';
                    $attributes['cache_policy'] = 'private';
                }
                $relationships['groups'][ $attributes['group_id'] ] = $this->group_relationship( $group, $user_id );
                // The discussion's guest and meeting facts come from this activity's root post, read on every request.
                $discussion = $this->call(
                    'activity_discussion',
                    [ $activity_id, $user_id, $attributes['group_id'] ],
                    $this->default_activity_discussion( $activity_id, $user_id, $attributes['group_id'] )
                );
                if ( ! empty( $discussion['topic_guest'] ) ) {
                    $relationships['groups'][ $attributes['group_id'] ]['topic_guest'] = true;
                }
                $attributes['meeting_participant'] = ! empty( $discussion['meeting_participant'] );
            }
            return $this->resolved( 'activity', $activity_id, $attributes, $relationships );
        }

        if ( str_starts_with( $resolver, 'group_page_to_group:' ) ) {
            $page_id = (int) $this->route_param( $request, substr( $resolver, strlen( 'group_page_to_group:' ) ) );
            $page = $this->call( 'group_page', [ $page_id, $user_id ], $this->default_group_page( $page_id ) );
            $group_id = is_array( $page ) ? (int) ( $page['group_id'] ?? 0 ) : 0;
            if ( $group_id <= 0 ) $attributes['visibility'] = 'missing';
            $attributes['page_id'] = $page_id;
            return $this->resolve_group( $group_id, $user_id, $attributes );
        }

        if ( str_starts_with( $resolver, 'group_invite_to_group:' ) ) {
            $invite_id = (int) $this->route_param( $request, substr( $resolver, strlen( 'group_invite_to_group:' ) ) );
            $invite = $this->call( 'group_invite', [ $invite_id, $user_id ], $this->default_group_invite( $invite_id ) );
            $group_id = is_array( $invite ) ? (int) ( $invite['group_id'] ?? 0 ) : 0;
            if ( $group_id <= 0 ) $attributes['visibility'] = 'missing';
            $attributes['owner_id'] = is_array( $invite ) ? (int) ( $invite['user_id'] ?? 0 ) : 0;
            $resolved = $this->resolve_group( $group_id, $user_id, $attributes );
            if ( $attributes['owner_id'] === (int) $user_id && $group_id > 0 ) {
                $resolved['relationships']['groups'][ $group_id ]['invited'] = true;
            }
            return $resolved;
        }

        if ( str_starts_with( $resolver, 'group_topic:' ) ) {
            $keys = explode( ',', substr( $resolver, strlen( 'group_topic:' ) ) );
            $group_key = array_shift( $keys ) ?: 'id';
            $group_id = (int) $this->route_param( $request, $group_key );
            $resolved = $this->resolve_group( $group_id, $user_id, $attributes );
            $access_mode = (string) $this->call(
                'group_topic_access',
                [ $group_id, $user_id, $request ],
                $this->default_group_topic_access( $group_id, $user_id, $request )
            );
            if ( $access_mode === 'topic_guest' && $group_id > 0 ) {
                $resolved['relationships']['groups'][ $group_id ]['topic_guest'] = true;
            }
            return $resolved;
        }

        if ( str_starts_with( $resolver, 'meeting:' ) ) {
            return $this->resolve_meeting(
                (int) $this->route_param( $request, substr( $resolver, strlen( 'meeting:' ) ) ),
                (int) $this->route_param( $request, 'id' ),
                $user_id,
                $attributes,
                $request
            );
        }

        if ( str_starts_with( $resolver, 'group:' ) ) {
            return $this->resolve_group(
                (int) $this->route_param( $request, substr( $resolver, strlen( 'group:' ) ) ),
                $user_id,
                $attributes
            );
        }

        // A subgroup's route that a parent group's administrator may also use. Both groups'
        // facts are read, and the parent is named by its own id so the kernel can ask whether
        // this actor administers it.
        if ( str_starts_with( $resolver, 'group_parent:' ) ) {
            [ $child_parameter, $parent_parameter ] = array_pad(
                explode( ',', substr( $resolver, strlen( 'group_parent:' ) ), 2 ),
                2,
                ''
            );
            $parent_id = (int) $this->route_param( $request, $parent_parameter );
            $resolved = $this->resolve_group(
                (int) $this->route_param( $request, $child_parameter ),
                $user_id,
                $attributes
            );
            $parent = $this->group_facts( $parent_id, $user_id );
            $resolved['relationships']['groups'][ $parent_id ] = $this->group_relationship( $parent, $user_id );
            $resolved['resource'] = $resolved['resource']->with_attribute( 'parent_group_id', $parent_id );
            return $resolved;
        }

        if ( str_starts_with( $resolver, 'course_slug:' ) ) {
            $slug = (string) $this->route_param( $request, substr( $resolver, strlen( 'course_slug:' ) ) );
            $course = $this->call(
                'course_by_slug',
                [ $slug, $user_id ],
                $this->default_course_by_slug( $slug, $user_id )
            );
            $course_id = is_array( $course ) ? (int) ( $course['id'] ?? 0 ) : 0;
            return $this->resolve_course( $course_id, $user_id, $attributes, $course );
        }

        if ( str_starts_with( $resolver, 'course:' ) ) {
            return $this->resolve_course(
                (int) $this->route_param( $request, substr( $resolver, strlen( 'course:' ) ) ),
                $user_id,
                $attributes
            );
        }

        if (
            str_starts_with( $resolver, 'calendar_event:' )
            || str_starts_with( $resolver, 'poll:' )
            || str_starts_with( $resolver, 'roster_item_to_group:' )
            || str_starts_with( $resolver, 'roster_to_group:' )
        ) {
            [ $kind, $parameter ] = array_pad( explode( ':', $resolver, 2 ), 2, 'id' );
            $resource_id = (int) $this->route_param( $request, $parameter );
            $adapter_name = $kind === 'calendar_event'
                ? 'calendar_event'
                : ( $kind === 'poll' ? 'poll' : ( $kind === 'roster_item_to_group' ? 'roster_item' : 'roster' ) );
            $facts = $this->call(
                $adapter_name,
                [ $resource_id, $user_id ],
                $this->default_owned_resource( $adapter_name, $resource_id, $user_id )
            );
            if ( $adapter_name === 'roster' && in_array( (string) $attributes['route_callback'], self::ROSTER_LINK_CALLBACKS, true ) ) {
                $attributes['roster_token'] = $this->roster_share_token_presented( $resource_id, $request );
            }
            if ( $adapter_name === 'roster_item' && in_array( (string) $attributes['route_callback'], self::ROSTER_ITEM_LINK_CALLBACKS, true ) ) {
                $attributes['roster_item_token'] = $this->roster_item_token_presented( $resource_id, $request );
            }
            if ( ! is_array( $facts ) || empty( $facts['exists'] ) ) $attributes['visibility'] = 'missing';
            $attributes['owner_id'] = is_array( $facts ) ? (int) ( $facts['owner_id'] ?? 0 ) : 0;
            $group_id = is_array( $facts ) ? (int) ( $facts['group_id'] ?? 0 ) : 0;
            $attributes['group_id'] = $group_id;
            if ( is_array( $facts ) && ! empty( $facts['visibility'] ) ) {
                $attributes['visibility'] = (string) $facts['visibility'];
            }
            if ( $group_id > 0 ) {
                $group = $this->group_facts( $group_id, $user_id );
                if ( ! empty( $group['visibility'] ) ) {
                    $attributes['visibility'] = (string) $group['visibility'];
                }
                $relationships['groups'][ $group_id ] = $this->group_relationship( $group, $user_id );
            }
            if ( $adapter_name === 'poll' ) {
                // Poll participants are deliberately a fact about the exact
                // linked meeting, not a group relationship. Invalid or stale
                // links therefore expose no participant capability at all.
                $attributes['linked_meeting_id'] = is_array( $facts )
                    ? (int) ( $facts['linked_meeting_id'] ?? 0 )
                    : 0;
                $attributes['linked_meeting_valid'] = is_array( $facts )
                    && ! empty( $facts['linked_meeting_valid'] );
                $attributes['linked_meeting_bidirectional'] = is_array( $facts )
                    && ! empty( $facts['linked_meeting_bidirectional'] );
                $attributes['linked_meeting_participant'] = is_array( $facts )
                    && ! empty( $facts['linked_meeting_participant'] );
            }
            $canonical_type = $adapter_name === 'calendar_event' ? 'calendar_event' : ( str_starts_with( $adapter_name, 'roster' ) ? 'roster' : 'poll' );
            return $this->resolved( $canonical_type, $resource_id, $attributes, $relationships );
        }

        if ( str_starts_with( $resolver, 'request_topic:' ) ) {
            // Topic deletion names its group the way the handler reads it
            // (IARF_Topic_Delete_Request), not with get_param(). A group is
            // resolved when the request names one; anything else, including a
            // request the helper refuses, stays the sitewide collection, which
            // the kernel leaves to site administrators and the handler then
            // answers with its own 400.
            $group_id = IARF_Topic_Delete_Request::group( $request );
            if ( is_int( $group_id ) && $group_id > 0 ) return $this->resolve_group( $group_id, $user_id, $attributes );
            return $this->resolved( 'activity_collection', 0, $attributes, $relationships );
        }

        if (
            str_starts_with( $resolver, 'request_event:' )
            || str_starts_with( $resolver, 'request_poll:' )
            || str_starts_with( $resolver, 'request_roster_to_group:' )
        ) {
            $keys = explode( ',', substr( $resolver, strpos( $resolver, ':' ) + 1 ) );
            $value = (int) $this->first_param( $request, $keys );
            if ( str_starts_with( $resolver, 'request_roster_to_group:' ) && $value > 0 ) {
                $roster_id = $value;
                $facts = $this->call( 'roster', [ $roster_id, $user_id ], $this->default_owned_resource( 'roster', $roster_id ) );
                $value = is_array( $facts ) ? (int) ( $facts['group_id'] ?? 0 ) : 0;
                $attributes['roster_token'] = in_array( (string) $attributes['route_callback'], self::ROSTER_CREATE_LINK_CALLBACKS, true )
                    && $this->roster_share_token_presented( $roster_id, $request );
            }
            if ( $value > 0 ) return $this->resolve_group( $value, $user_id, $attributes );
            return $this->resolved( $type . '_collection', 0, $attributes, $relationships );
        }

        return $this->resolved( $type, 0, $attributes, $relationships );
    }

    private function resolve_thread( $thread_id, $user_id, array $attributes ) {
        $relationships = [];
        $thread = $this->call( 'thread', [ $thread_id, $user_id ], $this->default_thread( $thread_id, $user_id ) );
        if ( ! is_array( $thread ) || empty( $thread['exists'] ) ) {
            $attributes['visibility'] = 'missing';
        }
        $participants = is_array( $thread ) ? array_map( 'intval', (array) ( $thread['participants'] ?? [] ) ) : [];
        $relationships['threads'][ (int) $thread_id ] = [
            'participant' => in_array( (int) $user_id, $participants, true ),
        ];
        return $this->resolved( 'thread', (int) $thread_id, $attributes, $relationships );
    }

    private function resolve_group( $group_id, $user_id, array $attributes ) {
        $group = $this->group_facts( $group_id, $user_id );
        if ( empty( $group['exists'] ) ) $attributes['visibility'] = 'missing';
        else $attributes['visibility'] = (string) ( $group['visibility'] ?? 'private' );
        if ( $attributes['visibility'] !== 'public' ) {
            $attributes['projection'] = 'group.relationship';
            $attributes['data_class'] = 'relationship';
            // Resource resolution may narrow a public projection, but it must
            // never weaken an explicitly non-storable route contract.
            if ( $attributes['cache_policy'] !== 'no-store' ) {
                $attributes['cache_policy'] = 'private';
            }
        }
        $relationships = [
            'groups' => [
                (int) $group_id => $this->group_relationship( $group, $user_id ),
            ],
        ];
        $attributes['group_id'] = (int) $group_id;
        return $this->resolved( 'group', (int) $group_id, $attributes, $relationships );
    }

    /** True when the request presents the share token of exactly this roster, compared in constant time. */
    private function roster_share_token_presented( $roster_id, $request ) {
        $presented = $this->header( $request, 'X-IARF-Roster-Token' );
        if ( '' === $presented || ! class_exists( 'IARF_Cal_Database' ) ) return false;
        $stored = (string) IARF_Cal_Database::get_roster_share_token( (int) $roster_id );
        return '' !== $stored && hash_equals( $stored, $presented );
    }

    /** True when the request presents the edit token of exactly this item, compared in constant time. */
    private function roster_item_token_presented( $item_id, $request ) {
        $presented = $this->header( $request, 'X-IARF-Roster-Item-Token' );
        if ( '' === $presented || ! class_exists( 'IARF_Cal_Database' ) ) return false;
        $stored = (string) IARF_Cal_Database::get_roster_item_edit_token( (int) $item_id );
        return '' !== $stored && hash_equals( $stored, $presented );
    }

    private function header( $request, $name ) {
        return is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( $name ) : '';
    }

    /**
     * Resolve an exact meeting route. A meeting invite is intentionally not a
     * BuddyPress group relationship: it is only a read/delivery relationship
     * for this meeting after the URL group ID has been matched to the row.
     */
    private function resolve_meeting( $meeting_id, $route_group_id, $user_id, array $attributes, $request ) {
        $meeting_id = (int) $meeting_id;
        $route_group_id = (int) $route_group_id;
        $facts = $this->call(
            'meeting',
            [ $meeting_id, $user_id ],
            $this->default_meeting( $meeting_id, $user_id )
        );
        if ( ! is_array( $facts ) || empty( $facts['exists'] ) || $meeting_id <= 0 ) {
            $attributes['visibility'] = 'missing';
            return $this->resolved( 'meeting', $meeting_id, $attributes, [] );
        }

        $meeting_group_id = (int) ( $facts['group_id'] ?? 0 );
        if ( $route_group_id <= 0 || $meeting_group_id <= 0 || $meeting_group_id !== $route_group_id ) {
            $attributes['visibility'] = 'missing';
            return $this->resolved( 'meeting', $meeting_id, $attributes, [] );
        }

        $group = $this->group_facts( $meeting_group_id, $user_id );
        if ( empty( $group['exists'] ) ) {
            $attributes['visibility'] = 'missing';
            return $this->resolved( 'meeting', $meeting_id, $attributes, [] );
        }

        $participant_status = (string) ( $facts['participant_status'] ?? '' );
        $attributes['group_id'] = $meeting_group_id;
        $attributes['visibility'] = (string) ( $group['visibility'] ?? 'private' );
        $attributes['meeting_participant'] = in_array( $participant_status, [ 'invited', 'accepted', 'active' ], true );
        $attributes['meeting_participant_status'] = $participant_status;
        $attributes['meeting_ics_token'] = (string) ( $attributes['route_callback'] ?? '' ) === 'IARF_Meetings_Controller::download_ics'
            && function_exists( 'iarf_verify_meeting_ics_token' )
            && iarf_verify_meeting_ics_token(
                (string) $this->param( $request, 'token' ),
                $meeting_group_id,
                $meeting_id
            );
        $attributes['projection'] = 'meeting.relationship';
        $attributes['data_class'] = 'relationship';
        if ( $attributes['cache_policy'] !== 'no-store' ) {
            $attributes['cache_policy'] = 'private';
        }

        return $this->resolved( 'meeting', $meeting_id, $attributes, [
            'groups' => [
                $meeting_group_id => $this->group_relationship( $group, $user_id ),
            ],
        ] );
    }

    private function resolve_course( $course_id, $user_id, array $attributes, $course = null ) {
        $course_id = (int) $course_id;
        if ( $course === null ) {
            $course = $this->call(
                'course',
                [ $course_id, $user_id ],
                $this->default_course( $course_id, $user_id )
            );
        }
        if ( ! is_array( $course ) || empty( $course['exists'] ) || $course_id <= 0 ) {
            $attributes['visibility'] = 'missing';
            return $this->resolved( 'course', $course_id, $attributes, [] );
        }
        $relationship_scope = (string) ( $attributes['relationship_scope'] ?? '' );
        $attributes['visibility'] = $relationship_scope === 'course_overview'
            ? (string) ( $course['overview_visibility'] ?? $course['visibility'] ?? 'member' )
            : (string) ( $course['content_visibility'] ?? $course['visibility'] ?? 'member' );
        $attributes['enrollable'] = ! empty( $course['enrollable'] );
        if ( ! empty( $attributes['course_preview_requested'] ) ) {
            // Even a public course's explicit draft request must pass the
            // live relationship check instead of the public fast path.
            $attributes['visibility'] = 'relationship';
        }
        if ( $attributes['visibility'] !== 'public' ) {
            $attributes['projection'] = 'course.relationship';
            $attributes['data_class'] = 'relationship';
            $attributes['cache_policy'] = 'private';
            $attributes['course_share_link'] = empty( $attributes['course_preview_requested'] )
                && in_array( (string) ( $attributes['route_callback'] ?? '' ), [
                    'IARF_LMS_API_Controller::download_attachment',
                    'IARF_LMS_API_Controller::download_syllabus_file',
                ], true )
                && class_exists( 'IARF_LMS_Share_Access' )
                && IARF_LMS_Share_Access::holds_link( $course_id );
        }
        return $this->resolved( 'course', $course_id, $attributes, [
            'courses' => [
                $course_id => [
                    'instructor' => ! empty( $course['instructor'] ),
                    'student'    => ! empty( $course['student'] ),
                    'staff_reader' => ! empty( $course['staff_reader'] ),
                    'draft_preview' => ! empty( $course['draft_preview'] ),
                ],
            ],
        ] );
    }

    private function group_facts( $group_id, $user_id ) {
        $facts = $this->call( 'group', [ (int) $group_id, (int) $user_id ], $this->default_group( $group_id, $user_id ) );
        return is_array( $facts ) ? $facts : [];
    }

    private function group_relationship( array $group, $user_id ) {
        $members = array_map( 'intval', (array) ( $group['members'] ?? [] ) );
        $admins = array_map( 'intval', (array) ( $group['admins'] ?? [] ) );
        $invited = array_map( 'intval', (array) ( $group['invited'] ?? [] ) );
        return [
            'member' => ! empty( $group['member'] ) || in_array( (int) $user_id, $members, true ),
            'admin'  => ! empty( $group['admin'] ) || in_array( (int) $user_id, $admins, true ),
            'invited'=> ! empty( $group['is_invited'] ) || in_array( (int) $user_id, $invited, true ),
        ];
    }

    private function base_resource( array $entry, $id, array $overrides = [] ) {
        $attributes = array_merge( [
            'auth_class'          => (string) ( $entry['auth_class'] ?? 'approved_member' ),
            'data_class'          => (string) ( $entry['data_class'] ?? 'private' ),
            'projection'          => (string) ( $entry['projection'] ?? 'none' ),
            'cache_policy'        => (string) ( $entry['cache_policy'] ?? 'no-store' ),
            'public_mutation'     => ! empty( $entry['public_mutation'] ),
            'required_capability' => (string) ( $entry['required_capability'] ?? '' ),
            'service_scope'       => (string) ( $entry['service_scope'] ?? '' ),
            'route_callback'      => (string) ( $entry['callback'] ?? '' ),
        ], $overrides );
        return new IARF_Resource_Reference( (string) ( $entry['resource']['type'] ?? 'unknown' ), $id, $attributes );
    }

    private function resolved( $type, $id, array $attributes, array $relationships ) {
        return [
            'resource'      => new IARF_Resource_Reference( $type, $id, $attributes ),
            'relationships' => $relationships,
        ];
    }

    private function param( $request, $name ) {
        if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
            return $request->get_param( (string) $name );
        }
        if ( is_array( $request ) ) return $request[ (string) $name ] ?? null;
        return null;
    }

    /**
     * Read a route resource segment from the URL parameters only.
     *
     * WordPress merges URL, query, form and JSON parameters into one bag and
     * a body or query value wins over the URL segment of the same name, so
     * get_param() must not decide which resource a route resolver checks
     * (the same rule as IARF_LMS_Route_Params in the LMS controllers).
     * Genuine request fields keep param(). Requests without
     * get_url_params() are test doubles: fall back to param() there.
     */
    private function route_param( $request, $name ) {
        if ( is_object( $request ) && method_exists( $request, 'get_url_params' ) ) {
            $params = (array) $request->get_url_params();
            return $params[ (string) $name ] ?? null;
        }
        return $this->param( $request, $name );
    }

    private function first_param( $request, array $names ) {
        foreach ( $names as $name ) {
            $value = $this->param( $request, trim( (string) $name ) );
            if ( $value !== null && $value !== '' && $value !== [] ) return $value;
        }
        return null;
    }

    private function call( $name, array $arguments, $fallback ) {
        if ( isset( $this->adapters[ $name ] ) && is_callable( $this->adapters[ $name ] ) ) {
            return call_user_func_array( $this->adapters[ $name ], $arguments );
        }
        return $fallback;
    }

    private function default_current_user_id() {
        return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
    }

    private function default_account_state( $user_id ) {
        if ( function_exists( 'iarf_user_approval_status' ) ) return iarf_user_approval_status( $user_id );
        if ( ! function_exists( 'get_user_meta' ) ) return $user_id > 0 ? 'approved' : 'anonymous';
        $state = sanitize_key( (string) get_user_meta( (int) $user_id, 'iarf_approval_status', true ) );
        return $state === '' ? 'approved' : $state;
    }

    private function default_capabilities( $user_id, array $entry ) {
        if ( $user_id <= 0 ) return [];
        $candidates = [
            'manage_options',
            'bp_moderate',
            'edit_posts',
            (string) ( $entry['required_capability'] ?? '' ),
        ];
        $allowed = [];
        foreach ( array_unique( array_filter( $candidates ) ) as $capability ) {
            if ( function_exists( 'user_can' ) && user_can( $user_id, $capability ) ) $allowed[] = $capability;
        }
        if ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ) $allowed[] = 'super_admin';
        return $allowed;
    }

    private function default_member_by_slug( $slug ) {
        if ( ! function_exists( 'get_user_by' ) ) return null;
        $user = get_user_by( 'slug', (string) $slug );
        return $user ? [ 'id' => (int) $user->ID, 'state' => $this->default_account_state( $user->ID ) ] : null;
    }

    private function default_group( $group_id, $user_id ) {
        if ( ! function_exists( 'groups_get_group' ) ) return null;
        $group = groups_get_group( [ 'group_id' => (int) $group_id ] );
        if ( ! $group || empty( $group->id ) ) return null;
        return [
            'exists'     => true,
            'visibility' => in_array( (string) $group->status, [ 'private', 'hidden' ], true ) ? (string) $group->status : 'public',
            'member'     => function_exists( 'groups_is_user_member' ) && groups_is_user_member( $user_id, $group_id ),
            'admin'      => (
                function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $user_id, $group_id )
            ) || (
                function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id )
            ),
            'is_invited' => function_exists( 'groups_check_user_has_invite' )
                && groups_check_user_has_invite( $user_id, $group_id ),
        ];
    }

    private function default_group_topic_access( $group_id, $user_id, $request ) {
        $topic_title = (string) $this->first_param( $request, [ 'topic', 'topic_title' ] );
        $root_id = (int) $this->param( $request, 'root_id' );
        if ( $topic_title === '' && $root_id > 0 && function_exists( 'bp_activity_get_meta' ) ) {
            $topic_title = (string) bp_activity_get_meta( $root_id, 'iarf_topic_title', true );
        }
        if ( function_exists( 'iarf_topic_access_normalize_title' ) ) {
            $topic_title = (string) iarf_topic_access_normalize_title( $topic_title );
        }
        if (
            $group_id <= 0
            || $user_id <= 0
            || $topic_title === ''
            || ! function_exists( 'iarf_get_group_topic_access_mode' )
        ) {
            return 'none';
        }
        return (string) iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title );
    }

    private function default_activity( $activity_id ) {
        if ( ! class_exists( 'BP_Activity_Activity' ) ) return null;
        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity->id ) || ! empty( $activity->is_spam ) ) return null;
        $root = $activity;
        if ( (string) $activity->type === 'activity_comment' && ! empty( $activity->item_id ) ) {
            $candidate = new BP_Activity_Activity( (int) $activity->item_id );
            if ( empty( $candidate->id ) || ! empty( $candidate->is_spam ) ) return null;
            $root = $candidate;
        }
        $group_id = (string) $root->component === 'groups' ? (int) $root->item_id : 0;
        return [
            'exists'     => true,
            'owner_id'   => (int) $activity->user_id,
            'group_id'   => $group_id,
            'visibility' => $group_id > 0 ? 'private' : 'member',
        ];
    }

    /** Whether the actor holds a topic guest grant on this activity's discussion or is invited to its meeting. */
    private function default_activity_discussion( $activity_id, $user_id, $group_id ) {
        $none = [ 'topic_guest' => false, 'meeting_participant' => false ];
        if ( $user_id <= 0 || $group_id <= 0 || ! class_exists( 'BP_Activity_Activity' ) || ! function_exists( 'bp_activity_get_meta' ) ) {
            return $none;
        }
        $activity = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity->id ) ) return $none;
        $root_id = (string) $activity->type === 'activity_comment' ? (int) $activity->item_id : (int) $activity->id;

        $topic_title = (string) bp_activity_get_meta( $root_id, 'iarf_topic_title', true );
        $meeting_id = (int) bp_activity_get_meta( $root_id, 'iarf_meeting_id', true );

        return [
            'topic_guest' => $topic_title !== ''
                && function_exists( 'iarf_get_group_topic_access_mode' )
                && 'topic_guest' === iarf_get_group_topic_access_mode( $user_id, $group_id, iarf_topic_access_normalize_title( $topic_title ) ),
            'meeting_participant' => $meeting_id > 0
                && function_exists( 'iarf_topic_access_meeting_invitee' )
                && iarf_topic_access_meeting_invitee( $user_id, $meeting_id, $group_id ),
        ];
    }

    private function default_thread( $thread_id, $user_id ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || $thread_id <= 0 ) return null;
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d LIMIT 1",
            (int) $thread_id
        ) );
        if ( ! $exists ) return null;
        $participants = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d",
            (int) $thread_id
        ) );
        return [ 'exists' => true, 'participants' => array_map( 'intval', (array) $participants ) ];
    }

    private function default_message( $message_id ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || $message_id <= 0 ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT thread_id, sender_id FROM {$wpdb->prefix}iarf_chat_messages WHERE id = %d LIMIT 1",
            (int) $message_id
        ) );
        return $row ? [ 'thread_id' => (int) $row->thread_id, 'owner_id' => (int) $row->sender_id ] : null;
    }

    private function default_group_page( $page_id ) {
        if ( ! function_exists( 'get_post' ) || ! function_exists( 'get_post_meta' ) ) return null;
        $post = get_post( (int) $page_id );
        if ( ! $post || (string) $post->post_type !== 'bp_group_page' ) return null;
        return [ 'group_id' => (int) get_post_meta( (int) $page_id, '_bp_group_id', true ) ];
    }

    private function default_group_invite( $invite_id ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! function_exists( 'buddypress' ) || $invite_id <= 0 ) return null;
        $bp = buddypress();
        $table = $bp->groups->table_name_group_members ?? '';
        if ( $table === '' ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT group_id, user_id FROM {$table} WHERE id = %d AND is_confirmed = 0 LIMIT 1",
            (int) $invite_id
        ) );
        return $row ? [ 'group_id' => (int) $row->group_id, 'user_id' => (int) $row->user_id ] : null;
    }

    private function default_course( $course_id, $user_id ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || $course_id <= 0 ) return null;
        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d LIMIT 1",
            (int) $course_id
        ) );
        if ( ! $course ) return null;
        $manager = class_exists( 'IARF_LMS_Access_Policy' )
            ? IARF_LMS_Access_Policy::can_manage( $course, $user_id )
            : (int) $user_id > 0 && (int) ( $course->instructor_id ?? 0 ) === (int) $user_id;
        $student = class_exists( 'IARF_LMS_Access_Policy' )
            ? IARF_LMS_Access_Policy::is_enrolled( $course_id, $user_id )
            : false;
        $mode = class_exists( 'IARF_LMS_Access_Policy' )
            ? IARF_LMS_Access_Policy::normalize_access_mode( $course )
            : 'members';
        $published = class_exists( 'IARF_LMS_Access_Policy' )
            ? IARF_LMS_Access_Policy::is_published_lifecycle( $course )
            : ( (int) ( $course->published_revision_id ?? 0 ) > 0 && in_array( (string) ( $course->status ?? '' ), [ 'published', 'archived' ], true ) );
        // Course staff of any role read a published course (the course owner's
        // decision of 14 December 2026); drafts stay with managers.
        $staff_reader = $published
            && class_exists( 'IARF_LMS_Access_Policy' )
            && IARF_LMS_Access_Policy::is_course_staff( $course, $user_id );
        $content_visibility = ! $published
            ? 'relationship'
            : ( $mode === 'public' ? 'public' : ( $mode === 'members' ? 'member' : 'relationship' ) );
        return [
            'id'                  => (int) $course_id,
            'exists'              => true,
            'instructor'          => $manager,
            'student'             => $student,
            'staff_reader'        => $staff_reader,
            'draft_preview'       => method_exists( 'IARF_LMS_Access_Policy', 'can_preview_draft' )
                && IARF_LMS_Access_Policy::can_preview_draft( $course, $user_id ),
            'enrollable'          => $published && 'published' === (string) ( $course->status ?? '' ),
            'overview_visibility' => $published ? 'public' : 'relationship',
            'content_visibility'  => $content_visibility,
            // Retain the legacy fact for adapters and non-overview routes.
            'visibility'          => $content_visibility,
        ];
    }

    private function default_course_by_slug( $slug, $user_id ) {
        global $wpdb;
        $slug = (string) $slug;
        if ( ! is_object( $wpdb ) || $slug === '' ) return null;
        $course_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_courses WHERE slug = %s LIMIT 1",
            $slug
        ) );
        return $course_id > 0 ? $this->default_course( $course_id, $user_id ) : null;
    }

    private function default_meeting( $meeting_id, $user_id ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || $meeting_id <= 0 ) return null;
        // A banned member has no participation even while an invitation row is left. Without the check, no participation is read.
        $not_banned = function_exists( 'iarf_meetings_not_banned_sql' ) ? iarf_meetings_not_banned_sql( 'p' ) : '0 = 1';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT m.id, m.group_id, p.status AS participant_status
             FROM {$wpdb->prefix}iarf_group_meetings m
             LEFT JOIN {$wpdb->prefix}iarf_group_meeting_participants p
                ON p.meeting_id = m.id
               AND p.group_id = m.group_id
               AND p.user_id = %d
               AND {$not_banned}
             WHERE m.id = %d
             LIMIT 1",
            (int) $user_id,
            (int) $meeting_id
        ) );
        return $row ? [
            'exists'             => true,
            'group_id'           => (int) $row->group_id,
            'participant_status' => (string) ( $row->participant_status ?? '' ),
        ] : null;
    }

    private function default_work_entry( $entry_id ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || $entry_id <= 0 ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, user_id
             FROM {$wpdb->prefix}pandat69_work_entries
             WHERE id = %d AND deleted_at IS NULL
             LIMIT 1",
            (int) $entry_id
        ) );
        return $row ? [
            'exists'   => true,
            'owner_id' => (int) $row->user_id,
        ] : null;
    }

    private function default_owned_resource( $kind, $resource_id, $user_id = 0 ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || $resource_id <= 0 ) return null;

        if ( $kind === 'calendar_event' ) {
            $row = class_exists( 'IARF_Events_Repository' )
                ? IARF_Events_Repository::event_resource( $resource_id )
                : null;
            return $row ? [
                'exists' => true,
                'owner_id' => (int) $row->created_by,
                'group_id' => (int) $row->working_group_id,
                'visibility' => in_array( (string) $row->status, [ 'approved', 'published' ], true ) ? 'public' : 'relationship',
            ] : null;
        }
        if ( $kind === 'poll' ) {
            // The linked meeting's participation follows the same ban rule as a meeting read.
            $not_banned_mp = function_exists( 'iarf_meetings_not_banned_sql' ) ? iarf_meetings_not_banned_sql( 'mp' ) : '0 = 1';
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT p.poll_id, p.created_by, p.bp_group_id, p.meeting_id,
                        m.id AS linked_meeting_id, m.group_id AS linked_meeting_group_id,
                        m.scheduling_poll_id AS linked_meeting_poll_id,
                        mp.status AS participant_status
                 FROM {$wpdb->prefix}iarf_polls p
                 LEFT JOIN {$wpdb->prefix}iarf_group_meetings m
                    ON m.id = p.meeting_id AND m.group_id = p.bp_group_id
                 LEFT JOIN {$wpdb->prefix}iarf_group_meeting_participants mp
                    ON mp.meeting_id = m.id
                   AND mp.group_id = m.group_id
                   AND mp.user_id = %d
                   AND {$not_banned_mp}
                 WHERE p.poll_id = %d
                 LIMIT 1",
                (int) $user_id,
                (int) $resource_id
            ) );
            $linked_meeting_id = $row ? (int) ( $row->linked_meeting_id ?? 0 ) : 0;
            $participant_status = $row ? (string) ( $row->participant_status ?? '' ) : '';
            $bidirectional = $row
                && $linked_meeting_id > 0
                && (int) ( $row->meeting_id ?? 0 ) === $linked_meeting_id
                && (int) ( $row->linked_meeting_poll_id ?? 0 ) === (int) $row->poll_id;
            return $row ? [
                'exists' => true,
                'owner_id' => (int) $row->created_by,
                'group_id' => (int) $row->bp_group_id,
                'visibility' => 'relationship',
                'linked_meeting_id' => $linked_meeting_id,
                'linked_meeting_valid' => (int) ( $row->meeting_id ?? 0 ) > 0 && $linked_meeting_id > 0,
                'linked_meeting_bidirectional' => $bidirectional,
                'linked_meeting_participant' => $bidirectional
                    && in_array( $participant_status, [ 'invited', 'accepted', 'active' ], true ),
            ] : null;
        }
        if ( $kind === 'roster' ) {
            $row = class_exists( 'IARF_Events_Repository' )
                ? IARF_Events_Repository::roster_resource( $resource_id )
                : null;
            return $row ? [ 'exists' => true, 'group_id' => (int) $row->group_id, 'visibility' => 'relationship' ] : null;
        }
        if ( $kind === 'roster_item' ) {
            $row = class_exists( 'IARF_Events_Repository' )
                ? IARF_Events_Repository::roster_item_resource( $resource_id )
                : null;
            return $row ? [
                'exists' => true,
                'owner_id' => (int) $row->manager_id,
                'group_id' => (int) $row->group_id,
                'visibility' => 'relationship',
            ] : null;
        }
        return null;
    }
}
