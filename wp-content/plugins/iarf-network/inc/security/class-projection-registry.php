<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-profile-page-projection.php';

/**
 * Named, allow-list-oriented response projections for sensitive route families.
 */
final class IARF_Projection_Registry {
    public function project( $projection, $data, $actor = null, $resource = null ) {
        $projection = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $projection );

        if ( $projection === 'library_profile.self' ) {
            return $this->library_profile( $data, $actor, $resource );
        }
		if ( 'library_bookmark.self' === $projection ) {
			return $this->library_bookmark( $data, $actor, $resource );
		}
        if ( $projection === 'account_credentials.self' ) {
            return $this->account_credentials( $data, $actor, $resource );
        }
        if ( $projection === 'profile_save.self' ) {
            return $this->profile_save( $data, $actor, $resource );
        }
        if ( $projection === 'notification_preferences.self' ) {
            return $this->notification_preferences( $data, $actor, $resource );
        }
        if ( $projection === 'member.public' ) {
            return $this->public_member( $data, $this->is_signed_in( $actor ) );
        }
        if ( $projection === 'pandatask.self' ) {
            // Registered current-actor Pandatask callbacks and the kernel authorize these private payloads; profile projections remain allow-listed below.
            return $data;
        }
        if ( $projection === 'member.viewer' || $projection === 'member.self' ) {
            return $this->viewer_member( $data, $actor, $resource, $projection === 'member.self' );
        }
        if ( $projection === 'search.viewer' ) {
            // Search providers already emit an allow-listed result contract.
            // Retain that extensible shape while adding a central last-line
            // guard against an adapter accidentally returning credential keys.
            return $this->mask_secret_fields( $data );
        }
        if ( $projection === 'library_settings.administrator' ) {
            return $this->library_settings( $data );
        }
        if ( str_ends_with( $projection, '.administrator' ) || str_ends_with( $projection, '.service' ) ) {
            return $this->mask_secret_fields( $data );
        }

        return $data;
    }

    private function library_profile( $data, $actor, $resource ): array {
        if (
            ! ( $actor instanceof IARF_Access_Context )
            || ! $actor->is_authenticated()
            || $actor->user_id() <= 0
            || ! ( $resource instanceof IARF_Resource_Reference )
            || 'member' !== $resource->type()
            || $resource->id() !== $actor->user_id()
            || ! is_array( $data )
            || ! in_array( $data['profile_visibility'] ?? null, [ 'public', 'private' ], true )
            || ! is_string( $data['profile_sharing_token'] ?? null )
            || ( array_key_exists( 'library_page_url', $data ) && ! is_string( $data['library_page_url'] ) )
        ) {
            return [];
        }

        return array_intersect_key( $data, array_fill_keys( [ 'profile_visibility', 'profile_sharing_token', 'library_page_url' ], true ) );
    }

	/**
	 * Project the authenticated account's explicit bookmark result.
	 *
	 * @param mixed $data Raw callback result.
	 * @param mixed $actor Resolved authentication principal.
	 * @param mixed $resource_ref Resolved current-account resource.
	 * @return array<string,mixed>
	 */
	private function library_bookmark( $data, $actor, $resource_ref ): array {
		if (
			! $this->is_library_current_actor( $actor, $resource_ref )
			|| ! is_array( $data )
			|| ! is_int( $data['item_id'] ?? null )
			|| $data['item_id'] < 1
			|| ! is_bool( $data['is_bookmarked'] ?? null )
		) {
			return array();
		}

		return array_intersect_key( $data, array_fill_keys( array( 'item_id', 'is_bookmarked' ), true ) );
	}

	/**
	 * Prove the current-account context shared by these projections.
	 *
	 * @param mixed $actor Resolved authentication principal.
	 * @param mixed $resource_ref Resolved current-account resource.
	 * @return bool
	 */
	private function is_library_current_actor( $actor, $resource_ref ): bool {
		return $actor instanceof IARF_Access_Context
			&& $actor->is_authenticated()
			&& $actor->user_id() > 0
			&& $resource_ref instanceof IARF_Resource_Reference
			&& 'member' === $resource_ref->type()
			&& $resource_ref->id() === $actor->user_id();
	}

    /** The sign-in address state and change result: these keys only, never the password or token hash. */
    private function account_credentials( $data, $actor, $resource ): array {
        if ( ! is_array( $data ) || ! $this->is_actors_own_member( $actor, $resource ) ) return [];
        $allowed = [ 'success', 'email', 'pending_email', 'pending_expires_at', 'password_changed' ];
        return array_intersect_key( $data, array_fill_keys( $allowed, true ) );
    }

    /**
     * What a profile save reports: which fields were saved and what was wrong
     * with the others. Never a value. The controller answers refusals as
     * ordinary responses, so their messages pass through here too.
     */
    private function profile_save( $data, $actor, $resource ): array {
        if ( ! is_array( $data ) || ! $this->is_actors_own_member( $actor, $resource ) ) return [];

        if ( is_string( $data['code'] ?? null ) ) {
            $status = $data['data']['status'] ?? null;
            $messages = $data['data']['errors'] ?? null;
            $details = is_int( $status ) ? [ 'status' => $status ] : [];
            if ( is_array( $messages ) ) $details['errors'] = array_filter( $messages, 'is_string' );
            $message = is_string( $data['message'] ?? null ) ? $data['message'] : '';
            return [ 'code' => $data['code'], 'message' => $message, 'data' => $details ];
        }

        $projected = [];
        foreach ( [ 'success', 'recoverable' ] as $flag ) {
            if ( is_bool( $data[ $flag ] ?? null ) ) $projected[ $flag ] = $data[ $flag ];
        }
        if ( in_array( $data['status'] ?? null, [ 'saved', 'partial_failure' ], true ) ) $projected['status'] = $data['status'];
        foreach ( [ 'updated', 'errors', 'persisted', 'failed', 'pending', 'skipped' ] as $list ) {
            if ( is_array( $data[ $list ] ?? null ) ) $projected[ $list ] = $this->field_references( $data[ $list ] );
        }
        if ( is_array( $data['visibility'] ?? null ) ) {
            foreach ( [ 'persisted', 'failed', 'pending' ] as $list ) {
                $projected['visibility'][ $list ] = $this->field_references( (array) ( $data['visibility'][ $list ] ?? [] ) );
            }
        }
        return $projected;
    }

    /** @return list<int|string> Field IDs and catalogue keys. */
    private function field_references( array $references ): array {
        return array_values( array_filter( $references, static fn( $reference ): bool => is_int( $reference ) || is_string( $reference ) ) );
    }

    private function is_actors_own_member( $actor, $resource ): bool {
        return $actor instanceof IARF_Access_Context
            && $actor->is_authenticated()
            && $actor->user_id() > 0
            && $resource instanceof IARF_Resource_Reference
            && 'member' === $resource->type()
            && $resource->id() === $actor->user_id();
    }

    private function notification_preferences( $data, $actor, $resource ): array {
        if ( ! is_array( $data ) || ! $this->is_actors_own_member( $actor, $resource ) ) return [];

        if ( ! array_key_exists( 'preferences', $data ) ) {
            return $this->notification_preferences_payload( $data );
        }
        if ( true !== ( $data['success'] ?? null ) ) return [];

        $preferences = $this->notification_preferences_payload( $data['preferences'] );
        if ( $preferences === [] ) return [];
        $response = [ 'success' => true, 'preferences' => $preferences ];
        if ( array_key_exists( 'email_subscriptions', $data ) && isset( $preferences['email_subscriptions'] ) ) {
            $response['email_subscriptions'] = $preferences['email_subscriptions'];
        }
        return $response;
    }

    /** Preserve service-authored preference DTOs without reinterpreting stored choices. */
    private function notification_preferences_payload( $data ): array {
        if ( ! is_array( $data ) || ! is_int( $data['schema_version'] ?? null ) || $data['schema_version'] < 1 ) return [];

        $allowed = [
            'schema_version', 'email_frequency', 'push_enabled', 'in_app_enabled',
            'network_digest_frequency', 'comment_view_mode', 'messages',
            'scheduling_poll_organizer', 'library_sharing', 'coursework', 'groups', 'courses',
            'global_default', 'messages_email_frequency', 'email_subscriptions', 'privacy',
        ];
        $projected = array_intersect_key( $data, array_fill_keys( $allowed, true ) );
        if ( array_key_exists( 'email_subscriptions', $projected ) ) {
            if ( ! is_array( $projected['email_subscriptions'] ) ) {
                unset( $projected['email_subscriptions'] );
            } else {
                $projected['email_subscriptions'] = array_intersect_key(
                    $projected['email_subscriptions'],
                    array_fill_keys( [ 'schema_version', 'suppression_available', 'global_optional', 'streams' ], true )
                );
            }
        }
        return $this->mask_secret_fields( $projected );
    }

    private function library_settings( $data ) {
        $projected = $this->mask_secret_fields( $data );
        if ( ! is_array( $data ) || ! is_array( $data['secrets'] ?? null ) ) return $projected;

        // Library snapshots contain credential-presence flags, never their
        // values. Preserve only the exact boolean contract after ordinary
        // secret masking; malformed or expanded maps remain fully redacted.
        $allowed = [
            'google_api_key',
            'google_oauth_client_secret',
            'google_drive_client_secret',
            'youtube_client_secret',
            'encryption_key',
        ];
        $flags = $data['secrets'];
        if ( count( $flags ) !== count( $allowed ) || array_diff( array_keys( $flags ), $allowed ) !== [] ) return $projected;
        foreach ( $flags as $flag ) {
            if ( ! is_bool( $flag ) ) return $projected;
        }
        $projected['secrets'] = $flags;
        return $projected;
    }

    private function public_member( $data, bool $signed_in = false ) {
        if ( ! is_array( $data ) ) return $data;

        $allowed = [
            'id',
            'name',
            'slug',
            'avatar',
            'xprofile',
            'xprofile_groups',
            'entity_links',
        ];
        $projected = array_intersect_key( $data, array_fill_keys( $allowed, true ) );
        if ( $signed_in ) {
            if ( array_key_exists( 'member_badges', $data ) ) {
                $badges = $this->valid_member_badges( $data['member_badges'] );
                if ( null !== $badges ) $projected['member_badges'] = $badges;
            }
            if ( array_key_exists( 'member_types_display', $data ) ) {
                $labels = $this->valid_string_list( $data['member_types_display'] );
                if ( null !== $labels ) $projected['member_types_display'] = $labels;
            }
        }
        // These service flags are part of the public profile contract, but
        // only their native boolean form is safe to preserve.
        foreach ( [ 'profile_catalogue_available', 'profile_semantics_managed' ] as $flag ) {
            if ( array_key_exists( $flag, $data ) && is_bool( $data[ $flag ] ) ) {
                $projected[ $flag ] = $data[ $flag ];
            }
        }
        if ( isset( $projected['xprofile_groups'] ) && is_array( $projected['xprofile_groups'] ) ) {
            $projected['xprofile_groups'] = $this->strip_profile_groups( $projected['xprofile_groups'], $data['xprofile_groups'], $signed_in );
        }
        return $projected;
    }

    private function viewer_member( $data, $actor, $resource, bool $self = false ) {
        $signed_in = $this->is_signed_in( $actor );
        $projected = $this->public_member( $data, $signed_in );
        if ( ! is_array( $projected ) || ! is_array( $data ) ) return $projected;

        // The XProfile contact email is already visibility-filtered by the
        // member service for the current viewer. Preserve it when emitted.
        if ( array_key_exists( 'profile_email', $data ) ) {
            $projected['profile_email'] = $data['profile_email'];
        }
        // The viewer's own friendship with this member: the profile's friend button needs it.
        $friendship = $data['friendship_status'] ?? null;
        if ( in_array( $friendship, [ 'not_friends', 'pending', 'awaiting_response', 'is_friend' ], true ) ) {
            $projected['friendship_status'] = $friendship;
        }

        $private = $this->can_view_private_member_data( $data, $actor, $resource );
        if ( $signed_in ) $projected = IARF_Profile_Page_Projection::add( $projected, $data, $private );
        if ( $private ) {
            if ( isset( $projected['xprofile_groups'] ) && is_array( $projected['xprofile_groups'] ) ) {
                $projected['xprofile_groups'] = $this->restore_profile_editor_values(
                    $projected['xprofile_groups'],
                    $data['xprofile_groups'] ?? null
                );
            }
            $profile_catalogue = $data['profile_catalogue'] ?? null;
            if (
                is_array( $profile_catalogue )
                && array_key_exists( 'catalogue_revision', $profile_catalogue )
                && is_string( $profile_catalogue['catalogue_revision'] )
                && '' !== $profile_catalogue['catalogue_revision']
                && array_key_exists( 'native_signature', $profile_catalogue )
                && is_string( $profile_catalogue['native_signature'] )
                && '' !== $profile_catalogue['native_signature']
            ) {
                $projected['profile_catalogue'] = [
                    'catalogue_revision' => $profile_catalogue['catalogue_revision'],
                    'native_signature' => $profile_catalogue['native_signature'],
                ];
            }
            if ( array_key_exists( 'account_email', $data ) ) {
                $projected['account_email'] = $data['account_email'];
            }
            if ( array_key_exists( 'email', $data ) ) {
                $projected['email'] = $data['email'];
            }
            if ( is_bool( $data['profile_completion_required'] ?? null ) ) {
                $projected['profile_completion_required'] = $data['profile_completion_required'];
            }
        }
        if ( $self && $signed_in ) {
            $projected = $this->actor_lists( $projected, $data, $actor, $resource );
        }

        return $projected;
    }

    private function actor_lists( array $projected, array $data, $actor, $resource ): array {
        if ( ! $this->is_actors_own_member( $actor, $resource ) || ! $this->can_view_private_member_data( $data, $actor, $resource ) ) {
            return $projected;
        }
        if ( array_key_exists( 'capabilities', $data ) ) {
            $capabilities = $this->valid_string_list( $data['capabilities'] );
            if ( null !== $capabilities ) $projected['capabilities'] = $capabilities;
        }
        if ( array_key_exists( 'allowed_actions', $data ) ) {
            $actions = $this->valid_string_list( $data['allowed_actions'] );
            if ( null !== $actions ) $projected['allowed_actions'] = $actions;
        }
        $source_scope = $data['mcp_scope'] ?? null;
        if ( is_array( $source_scope ) ) {
            $scope = [];
            if ( array_key_exists( 'gateway_access', $source_scope ) && is_bool( $source_scope['gateway_access'] ) ) {
                $scope['gateway_access'] = $source_scope['gateway_access'];
            }
            if ( array_key_exists( 'route_authorization', $source_scope ) && is_string( $source_scope['route_authorization'] ) ) {
                $scope['route_authorization'] = $source_scope['route_authorization'];
            }
            if ( array_key_exists( 'allowed_actions', $source_scope ) ) {
                $actions = $this->valid_string_list( $source_scope['allowed_actions'] );
                if ( null !== $actions ) $scope['allowed_actions'] = $actions;
            }
            if ( [] !== $scope ) $projected['mcp_scope'] = $scope;
        }
        return $projected;
    }

    private function is_signed_in( $actor ): bool {
        return $actor instanceof IARF_Access_Context
            && $actor->is_authenticated()
            && $actor->user_id() > 0;
    }

    private function valid_string_list( $value ): ?array {
        if ( ! is_array( $value ) || ! array_is_list( $value ) ) return null;
        foreach ( $value as $item ) {
            if ( ! is_string( $item ) ) return null;
        }
        return $value;
    }

    private function valid_member_badges( $value ): ?array {
        if ( ! is_array( $value ) || ! array_is_list( $value ) ) return null;
        $badges = [];
        foreach ( $value as $badge ) {
            if (
                ! is_array( $badge )
                || count( $badge ) !== 3
                || ! array_key_exists( 'id', $badge )
                || ! array_key_exists( 'label', $badge )
                || ! array_key_exists( 'icon', $badge )
                || ! is_string( $badge['id'] )
                || ! is_string( $badge['label'] )
                || ! is_string( $badge['icon'] )
            ) {
                return null;
            }
            $badges[] = [ 'id' => $badge['id'], 'label' => $badge['label'], 'icon' => $badge['icon'] ];
        }
        return $badges;
    }

    private function can_view_private_member_data( $data, $actor, $resource ): bool {
        if (
            ! is_array( $data )
            || ! ( $actor instanceof IARF_Access_Context )
            || ! $actor->is_authenticated()
            || ! ( $resource instanceof IARF_Resource_Reference )
            || 'member' !== $resource->type()
            || $resource->bool_attribute( 'view_as' )
        ) {
            return false;
        }

        $resource_id = $resource->id();
        if ( $resource_id < 1 || ! array_key_exists( 'id', $data ) ) {
            return false;
        }

        $response_id = $data['id'];
        if ( is_int( $response_id ) ) {
            if ( $response_id !== $resource_id ) {
                return false;
            }
        } elseif ( is_string( $response_id ) ) {
            if ( 1 !== preg_match( '/^[1-9][0-9]*$/D', $response_id ) || $response_id !== (string) $resource_id ) {
                return false;
            }
        } else {
            return false;
        }

        return $actor->user_id() === $resource_id || $actor->is_site_administrator();
    }

    private function restore_profile_editor_values( array $projected_groups, $source_groups ): array {
        if ( ! is_array( $source_groups ) ) {
            return $projected_groups;
        }

        foreach ( $projected_groups as $group_index => $projected_group ) {
            if (
                ! is_array( $projected_group )
                || ! array_key_exists( $group_index, $source_groups )
                || ! is_array( $source_groups[ $group_index ] )
            ) {
                continue;
            }

            $source_group = $source_groups[ $group_index ];
            if (
                ! array_key_exists( 'id', $projected_group )
                || ! array_key_exists( 'id', $source_group )
                || $projected_group['id'] !== $source_group['id']
                || ! array_key_exists( 'fields', $projected_group )
                || ! is_array( $projected_group['fields'] )
                || ! array_key_exists( 'fields', $source_group )
                || ! is_array( $source_group['fields'] )
            ) {
                continue;
            }

            foreach ( $projected_group['fields'] as $field_index => $projected_field ) {
                if (
                    ! is_array( $projected_field )
                    || ! array_key_exists( $field_index, $source_group['fields'] )
                    || ! is_array( $source_group['fields'][ $field_index ] )
                ) {
                    continue;
                }

                $source_field = $source_group['fields'][ $field_index ];
                if (
                    ! array_key_exists( 'id', $projected_field )
                    || ! array_key_exists( 'id', $source_field )
                    || $projected_field['id'] !== $source_field['id']
                ) {
                    continue;
                }

                foreach ( [ 'raw_value', 'options', 'presentation' ] as $key ) {
                    if ( array_key_exists( $key, $source_field ) ) {
                        $projected_field[ $key ] = $source_field[ $key ];
                    }
                }
                unset( $projected_field['visibility'] );
                if ( array_key_exists( 'visibility', $source_field ) && $this->valid_profile_visibility( $source_field['visibility'] ) ) {
                    $projected_field['visibility'] = $source_field['visibility'];
                }

                $projected_group['fields'][ $field_index ] = $projected_field;
            }

            $projected_groups[ $group_index ] = $projected_group;
        }

        return $projected_groups;
    }

    /** Accept only the exact visibility metadata shape the rule can produce. */
    private function valid_profile_visibility( $visibility ): bool {
        if ( ! is_array( $visibility ) || count( $visibility ) !== 3 ) return false;
        foreach ( [ 'level', 'can_change', 'choices' ] as $key ) {
            if ( ! array_key_exists( $key, $visibility ) ) return false;
        }
        $allowed = [ 'public', 'loggedin', 'friends', 'adminsonly' ];
        if ( ! is_string( $visibility['level'] ) || ! in_array( $visibility['level'], $allowed, true ) ) return false;
        if ( ! is_bool( $visibility['can_change'] ) ) return false;
        $choices = $visibility['choices'];
        if ( ! is_array( $choices ) || ! array_is_list( $choices ) ) return false;
        if ( false === $visibility['can_change'] ) {
            return [] === $choices;
        }
        $valid_sets = [
            [ 'loggedin', 'adminsonly' ],
            [ 'loggedin', 'friends', 'adminsonly' ],
            [ 'public', 'loggedin', 'adminsonly' ],
            [ 'public', 'loggedin', 'friends', 'adminsonly' ],
        ];
        return in_array( $choices, $valid_sets, true ) && in_array( $visibility['level'], $choices, true );
    }

    private function strip_profile_groups( array $groups, $source_groups, bool $signed_in ): array {
        $projected = $this->strip_profile_controls( $groups );
        if ( ! $signed_in || ! is_array( $source_groups ) ) return $projected;
        foreach ( $source_groups as $group_index => $source_group ) {
            if ( ! is_array( $source_group ) || ! is_array( $source_group['fields'] ?? null ) ) continue;
            foreach ( $source_group['fields'] as $field_index => $source_field ) {
                if (
                    ! is_array( $source_field )
                    || ( $source_field['value_is_status'] ?? null ) !== true
                    || ! isset( $projected[ $group_index ]['fields'][ $field_index ] )
                    || ! is_array( $projected[ $group_index ]['fields'][ $field_index ] )
                    || ( $projected[ $group_index ]['fields'][ $field_index ]['id'] ?? null ) !== ( $source_field['id'] ?? null )
                ) {
                    continue;
                }
                $projected[ $group_index ]['fields'][ $field_index ]['value_is_status'] = true;
            }
        }
        return $projected;
    }

    private function strip_profile_controls( array $value ) {
        foreach ( $value as $key => $item ) {
            if ( is_array( $item ) ) {
                unset(
                    $item['raw_value'],
                    $item['options'],
                    $item['visibility'],
                    $item['visibility_level'],
                    $item['can_edit'],
                    $item['value_is_status']
                );
                $value[ $key ] = $this->strip_profile_controls( $item );
            }
        }
        return $value;
    }

    private function mask_secret_fields( $value ) {
        if ( ! is_array( $value ) ) return $value;

        foreach ( $value as $key => $item ) {
            $normalized = strtolower( preg_replace( '/[^a-z0-9]/', '', (string) $key ) );
            if (
                preg_match( '/(?:secret|password|privatekey|accesstoken|refreshtoken|clientsecret)/', $normalized )
                && ! str_ends_with( $normalized, 'configured' )
                && ! str_ends_with( $normalized, 'managed' )
            ) {
                $value[ $key ] = '';
                continue;
            }
            if ( is_array( $item ) ) $value[ $key ] = $this->mask_secret_fields( $item );
        }
        return $value;
    }
}
