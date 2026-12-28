<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The contacts settings of one group: who may view, edit and manage its
 * directory, the two behaviours around restrictions and entry editing, what
 * agents may do, the text members read first, the statement they accept, the
 * warnings a group admin should see, and the table of who has access.
 *
 * These settings stay out of group meta, and only a group admin reads or
 * changes them. The warnings are computed from stored state alone, so they
 * describe the directory as it is, not as one request sees it.
 */
final class IARF_Group_Contacts_Settings_Service {
    /** The access table lists this many members at most. */
    public const ACCESS_MEMBER_LIMIT = 500;

    /**
     * Settings an agent or API client never changes, whatever the agent
     * setting: they decide what agents may do and what they are told.
     */
    private const APP_ONLY = [ 'api_access', 'api_full_for', 'guidance', 'statement', 'statement_required', 'statement_ask_again' ];
    /** The change-log name of a field whose key here differs from it. */
    private const LOG_NAMES = [
        'api_full_for'     => 'api_full_until',
        'audiences.view'   => 'view_audience',
        'audiences.edit'   => 'edit_audience',
        'audiences.manage' => 'manage_audience',
    ];

    /**
     * The settings, the audiences they rest on, the members a picker may name
     * and the warnings that hold for this group.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function get( IARF_Group_Contacts_Policy $policy ): array|WP_Error {
        if ( ! $policy->can_read_settings() ) return IARF_Group_Contacts_Store::forbidden();

        $group_id = $policy->group_id();
        $settings = IARF_Group_Contacts_Settings::get( $group_id );
        $audiences = IARF_Group_Contacts_Settings::group_audiences( $group_id );

        $shape = [];
        foreach ( [ 'view', 'edit', 'manage' ] as $capability ) {
            $audience = IARF_Group_Contacts_Store::normalise_audience( $audiences[ $capability ] );
            $shape[ $capability ] = $audience;
        }

        $people_ids = [];
        foreach ( $shape as $audience ) {
            foreach ( $audience['users'] as $user_id ) $people_ids[] = (int) $user_id;
        }

        return [
            'revision'             => (int) $settings['revision'],
            'configured'           => ! empty( $settings['configured'] ),
            'restrict_by'          => (string) $settings['restrict_by'],
            'entry_editing'        => (string) $settings['entry_editing'],
            'include_inherited'    => ! empty( $settings['include_inherited'] ),
            'api_access'           => (string) $settings['api_access'],
            'api_full_until'       => IARF_Group_Contacts_Store::iso( $settings['api_full_until'] ?? null ),
            'api_access_effective' => IARF_Group_Contacts_Settings::effective_api_access( $settings ),
            'calendar'             => (string) $settings['calendar'],
            'guidance'             => (string) $settings['guidance'],
            'statement'            => (string) $settings['statement'],
            'statement_required'   => ! empty( $settings['statement_required'] ),
            'statement_version'    => (int) $settings['statement_version'],
            'audiences'            => $shape,
            'members'              => $this->member_list( $group_id ),
            'suppression'          => [
                'enabled'   => IARF_Group_Contacts_Settings::suppression_enabled(),
                'available' => IARF_Group_Contacts_Suppression::available(),
            ],
            'warnings'             => $this->warnings( $group_id, $policy->is_external() ),
            'people'               => IARF_Group_Contacts_Store::people( $group_id, $people_ids ),
            'official'             => self::official( $group_id ),
        ];
    }

    /**
     * Where the group's official records come from, for those who read its
     * settings: the source's name and badge, the scope labels and the
     * stewards. Null when the group is not official.
     *
     * @return array{provider_name:string,badge:string,scopes:list<string>,stewards:list<array{id:int,name:string}>}|null
     */
    private static function official( int $group_id ): ?array {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return null;
        $official = IARF_Group_Contacts_Official_Store::get( $group_id );
        if ( null === $official ) return null;
        $provider = IARF_Group_Contacts_Providers::get( $official['provider'] );
        $labels = null !== $provider ? IARF_Group_Contacts_Provider_Calls::labels( $provider ) : IARF_Group_Contacts_Provider_Calls::fallback_labels();
        $stewards = [];
        foreach ( IARF_Group_Contacts_Store::names( IARF_Group_Contacts_Official_Store::stewards( $group_id ) ) as $user_id => $name ) {
            $stewards[] = [ 'id' => (int) $user_id, 'name' => $name ];
        }
        return [
            'provider_name' => $labels['name'],
            'badge'         => $labels['badge'],
            'scopes'        => array_map( static fn( $scope_id ) => $official['scope_labels'][ $scope_id ] ?? $scope_id, $official['scopes'] ),
            'stewards'      => $stewards,
        ];
    }

    /**
     * Save part of the settings and the audiences they rest on.
     *
     * Audiences are checked against the members the group would have under
     * the include_inherited value being saved, not the one in force now. An
     * agent or API client may send the settings back whole: a value it leaves
     * as it is passes, and changing an app-only one refuses the whole save.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>|WP_Error
     */
    public function update( IARF_Group_Contacts_Policy $policy, int $expected_revision, array $changes ): array|WP_Error {
        // An agent of a group admin learns which fields stay with the app
        // before it learns that it may change nothing at all.
        if ( ! self::may_try_update( $policy ) ) return IARF_Group_Contacts_Store::forbidden();

        $group_id = $policy->group_id();
        $current = IARF_Group_Contacts_Settings::get( $group_id );
        $configured_before = ! empty( $current['configured'] );

        $merged = $current;
        $fields = [];
        // Fields given a value other than the stored one, for the app-only rule.
        $changed = [];

        $allowed = [
            'restrict_by'   => [ IARF_Group_Contacts_Settings::RESTRICT_BY, __( 'Choose who may add restrictions: editors, or managers only.', 'iarf-network' ) ],
            'entry_editing' => [ IARF_Group_Contacts_Settings::ENTRY_EDITING, __( 'Choose who may edit history: the people who wrote an entry, or anyone who may edit its record.', 'iarf-network' ) ],
            'api_access'    => [ IARF_Group_Contacts_Settings::API_ACCESS, __( 'Choose what agents and other external services may do: nothing, read, read and write, or everything their member may do.', 'iarf-network' ) ],
            'calendar'      => [ IARF_Group_Contacts_Settings::CALENDAR, __( 'Choose whether follow-ups appear in the calendar of the person who leads them.', 'iarf-network' ) ],
        ];
        foreach ( $allowed as $key => [ $values, $message ] ) {
            if ( ! array_key_exists( $key, $changes ) ) continue;
            $value = is_string( $changes[ $key ] ) ? $changes[ $key ] : '';
            if ( ! in_array( $value, $values, true ) ) {
                return IARF_Group_Contacts_Store::invalid( $key, $message );
            }
            if ( $value !== $current[ $key ] ) $changed[] = $key;
            $merged[ $key ] = $value;
            $fields[] = $key;
        }

        // Everything a member may do is given for an hour, a day, or until
        // changed. Any other value has no period.
        if ( 'full' === ( $changes['api_access'] ?? null ) ) {
            $for = $changes['api_full_for'] ?? null;
            $still_full = 'full' === IARF_Group_Contacts_Settings::effective_api_access( $current );
            if ( null === $for && $still_full ) {
                // Sent back as it was: the period in force stands.
                $merged['api_full_until'] = $current['api_full_until'];
            } elseif ( ! is_string( $for ) || ! in_array( $for, IARF_Group_Contacts_Settings::API_FULL_FOR, true ) ) {
                return IARF_Group_Contacts_Store::invalid_param( 'api_full_for', __( 'Choose how long agents may do everything: an hour, a day, or until you change it.', 'iarf-network' ) );
            } else {
                $merged['api_full_until'] = 'always' === $for ? null : gmdate( 'Y-m-d H:i:s', time() + ( 'hour' === $for ? HOUR_IN_SECONDS : DAY_IN_SECONDS ) );
                if ( ! $still_full || $merged['api_full_until'] !== $current['api_full_until'] ) {
                    $changed[] = 'api_full_for';
                    $fields[] = 'api_full_until';
                }
            }
        } elseif ( 'full' !== $merged['api_access'] ) {
            $merged['api_full_until'] = null;
        }

        if ( array_key_exists( 'include_inherited', $changes ) ) {
            $merged['include_inherited'] = (bool) self::flag( $changes['include_inherited'] );
            if ( $merged['include_inherited'] !== ! empty( $current['include_inherited'] ) ) $changed[] = 'include_inherited';
            $fields[] = 'include_inherited';
        }

        foreach ( [ 'guidance' => IARF_Group_Contacts_Settings::GUIDANCE_MAX_LENGTH, 'statement' => IARF_Group_Contacts_Settings::STATEMENT_MAX_LENGTH ] as $key => $max ) {
            if ( ! array_key_exists( $key, $changes ) ) continue;
            $text = IARF_Group_Contacts_Store::clean_text( $changes[ $key ], $max, $key );
            if ( is_wp_error( $text ) ) return $text;
            if ( $text !== (string) $current[ $key ] ) $changed[] = $key;
            $merged[ $key ] = $text;
            $fields[] = $key;
        }

        if ( array_key_exists( 'statement_required', $changes ) ) {
            $merged['statement_required'] = (bool) self::flag( $changes['statement_required'] );
            if ( $merged['statement_required'] !== ! empty( $current['statement_required'] ) ) $changed[] = 'statement_required';
            $fields[] = 'statement_required';
        }
        $ask_again = array_key_exists( 'statement_ask_again', $changes ) && 1 === self::flag( $changes['statement_ask_again'] );
        if ( $ask_again ) $changed[] = 'statement_ask_again';

        // The version every member must have accepted: 1 the first time the
        // statement is required, one more each time the group asks again.
        $version = (int) $current['statement_version'];
        if ( ! empty( $merged['statement_required'] ) ) {
            if ( 0 === $version ) $version = 1;
            elseif ( $ask_again ) ++$version;
        }
        $merged['statement_version'] = $version;
        $version_changed = $version !== (int) $current['statement_version'];
        if ( $version_changed ) $fields[] = 'statement_version';

        $requested_audiences = $changes['audiences'] ?? null;
        if ( null !== $requested_audiences && ! is_array( $requested_audiences ) ) {
            return IARF_Group_Contacts_Store::invalid( 'audiences', __( 'An audience is a list of roles and people.', 'iarf-network' ) );
        }
        $requested_audiences = is_array( $requested_audiences ) ? $requested_audiences : [];

        $member_ids = IARF_Group_Contacts_Store::current_member_ids( $group_id, ! empty( $merged['include_inherited'] ) );
        $stored_audiences = IARF_Group_Contacts_Settings::group_audiences( $group_id );
        $audiences = [];
        foreach ( [ 'view', 'edit', 'manage' ] as $capability ) {
            if ( ! array_key_exists( $capability, $requested_audiences ) ) continue;
            $audience = $this->audience( $requested_audiences[ $capability ], $member_ids );
            if ( is_wp_error( $audience ) ) return $audience;
            if ( $audience !== IARF_Group_Contacts_Store::normalise_audience( $stored_audiences[ $capability ] ) ) $changed[] = 'audiences.' . $capability;
            $audiences[ $capability ] = $audience;
            $fields[] = $capability . '_audience';
        }

        if ( $policy->is_external() ) {
            $app_only = self::APP_ONLY;
            // Where a label is kept from external services, who reads, edits
            // and manages, and who counts as a member, stay with the app as
            // well: widening any of them can add a reader of kept records.
            if ( $policy->is_protected() ) {
                array_push( $app_only, 'audiences.view', 'audiences.edit', 'audiences.manage', 'include_inherited' );
            }
            $refused = array_values( array_intersect( $app_only, $changed ) );
            if ( $refused ) {
                return IARF_Group_Contacts_Store::error(
                    'contacts_setting_app_only',
                    __( 'Some of these settings can be changed in the app only, not by agents or connected apps.', 'iarf-network' ),
                    403,
                    [ 'fields' => $refused ]
                );
            }
        }

        if ( ! $policy->can_change_settings() ) return IARF_Group_Contacts_Store::forbidden();

        // An official group's members are its own: only a site administrator
        // may count those who belong through a parent group.
        if ( in_array( 'include_inherited', $changed, true ) && ! empty( $merged['include_inherited'] ) ) {
            $locked = IARF_Group_Contacts_Official_Locks::include_inherited( $group_id, $policy->user_id() );
            if ( null !== $locked ) return $locked;
        }

        // The fields that differ from the stored settings, under the names the change log lists them.
        $logged = [];
        foreach ( $changed as $key ) {
            if ( 'statement_ask_again' === $key ) continue;
            $logged[] = self::LOG_NAMES[ $key ] ?? $key;
        }
        if ( $version_changed ) $logged[] = 'statement_version';
        $logged = array_values( array_unique( $logged ) );

        // A save that changes nothing writes nothing, unless it is the first save of a group's settings.
        if ( ! $fields || ( ! $logged && $configured_before ) ) {
            if ( $expected_revision !== (int) $current['revision'] ) {
                return IARF_Group_Contacts_Store::conflict( (int) $current['revision'] );
            }
            return $this->get( $policy );
        }

        // Members cannot accept a statement that says nothing.
        if ( ! empty( $merged['statement_required'] ) && '' === trim( (string) $merged['statement'] ) ) {
            return IARF_Group_Contacts_Store::error( 'contacts_statement_empty', __( 'Write the statement before asking members to accept it.', 'iarf-network' ), 400, [ 'field' => 'statement' ] );
        }

        $result = IARF_Group_Contacts_Store::transaction( static function () use ( $policy, $group_id, $expected_revision, $merged, $audiences, $configured_before, $logged, $version_changed ) {
            $saved = IARF_Group_Contacts_Settings::store( $group_id, $merged, $expected_revision, $policy->user_id() );
            if ( 0 === $saved ) {
                IARF_Group_Contacts_Settings::forget( $group_id );
                $stored = IARF_Group_Contacts_Settings::get( $group_id );
                return IARF_Group_Contacts_Store::conflict( (int) $stored['revision'] );
            }

            $defaults = IARF_Group_Contacts_Settings::default_audiences();
            foreach ( [ 'view', 'edit', 'manage' ] as $capability ) {
                if ( isset( $audiences[ $capability ] ) ) {
                    $audience = $audiences[ $capability ];
                } elseif ( ! $configured_before ) {
                    $audience = $defaults[ $capability ];
                } else {
                    $audience = IARF_Group_Contacts_Store::audience( 'group', $group_id, $capability );
                }
                if ( ! IARF_Group_Contacts_Store::replace_audience( $group_id, 'group', $group_id, $capability, $audience ) ) {
                    return IARF_Group_Contacts_Store::storage_error();
                }
            }

            // Saving a new version of the statement counts as the saver's own acceptance.
            if ( $version_changed ) {
                $accepted = IARF_Group_Contacts_Store::accept_statement( $group_id, IARF_Group_Contacts_Settings::STATEMENT_FEATURE, $policy->user_id(), (int) $merged['statement_version'] );
                if ( is_wp_error( $accepted ) ) return $accepted;
            }

            if ( $logged && ! IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, 'update', $logged, $policy->user_id(), $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return true;
        } );

        IARF_Group_Contacts_Settings::forget( $group_id );
        if ( is_wp_error( $result ) ) return $result;

        $fresh = IARF_Group_Contacts_Policy::for_user( $group_id, $policy->user_id(), $policy->via() );
        return $this->get( $fresh );
    }

    /**
     * Who reaches the field rules of a settings save: a group admin in the
     * app or with full agent rights, and the agent of any group admin, which
     * is then refused with the app-only fields named or as forbidden.
     */
    public static function may_try_update( IARF_Group_Contacts_Policy $policy ): bool {
        return $policy->can_change_settings() || ( $policy->is_external() && $policy->can_read_settings() );
    }

    /**
     * Accept the statement in its current version. The caller sends the
     * version they read, so a statement changed in the meantime is never
     * accepted unseen.
     *
     * @return array{accepted_version:int,accepted_at:string}|WP_Error
     */
    public function acknowledge( IARF_Group_Contacts_Policy $policy, int $version ): array|WP_Error {
        if ( ! $policy->can_acknowledge() ) return IARF_Group_Contacts_Store::forbidden();
        if ( $policy->is_external() ) return self::acknowledgement_app_only();

        $group_id = $policy->group_id();
        $result = IARF_Group_Contacts_Store::transaction( static function () use ( $policy, $group_id, $version ) {
            IARF_Group_Contacts_Settings::forget( $group_id );
            $settings = IARF_Group_Contacts_Settings::get( $group_id );
            $current = (int) $settings['statement_version'];
            if ( $version !== $current ) {
                return IARF_Group_Contacts_Store::error(
                    'contacts_statement_changed',
                    __( 'The statement has changed since you read it. Read it again before you accept it.', 'iarf-network' ),
                    409,
                    [ 'statement' => (string) $settings['statement'], 'version' => $current ]
                );
            }
            $accepted = IARF_Group_Contacts_Store::accept_statement( $group_id, IARF_Group_Contacts_Settings::STATEMENT_FEATURE, $policy->user_id(), $version );
            if ( is_wp_error( $accepted ) ) return $accepted;
            if ( $accepted['changed'] && ! IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, 'edit', [ 'statement_accepted' ], $policy->user_id(), $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return $accepted;
        } );
        $policy->forget_acknowledgement();
        if ( is_wp_error( $result ) ) return $result;

        return [
            'accepted_version' => (int) $result['version'],
            'accepted_at'      => (string) IARF_Group_Contacts_Store::iso( $result['accepted_at'] ),
        ];
    }

    public static function acknowledgement_app_only(): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_acknowledgement_app_only',
            __( 'The statement can be accepted in the app only, not by agents or connected apps.', 'iarf-network' ),
            403
        );
    }

    /**
     * Who has access, computed from the policy and nothing stored: the levels,
     * and for each current member their role, whether they manage, the
     * highest level they see and edit, and their acceptance of the statement.
     * External services are not told about levels kept from them, nor how far
     * anyone reaches into those levels.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function access( IARF_Group_Contacts_Policy $policy ): array|WP_Error {
        if ( ! $policy->can_read_settings() ) return IARF_Group_Contacts_Store::forbidden();

        $group_id = $policy->group_id();
        $settings = IARF_Group_Contacts_Settings::get( $group_id );
        $labels = $policy->labels();
        $kept = array_fill_keys( IARF_Group_Contacts_Policy::kept_label_ids( $labels ), true );

        $levels = [];
        $cap = null;
        foreach ( $policy->ranked_labels() as $label_id => $rank ) {
            if ( $policy->is_external() && isset( $kept[ $label_id ] ) ) {
                $cap = null === $cap ? $rank - 1 : min( $cap, $rank - 1 );
                continue;
            }
            $levels[] = [ 'id' => (int) $label_id, 'rank' => (int) $rank, 'name' => (string) $labels[ $label_id ]['label'] ];
        }

        // Every member's name in one read, as the table is sorted by name and
        // then cut to its limit; each member's policy is built for those kept.
        $member_ids = IARF_Group_Contacts_Store::current_member_ids( $group_id, ! empty( $settings['include_inherited'] ) );
        $named = [];
        foreach ( IARF_Group_Contacts_Store::names( $member_ids ) as $user_id => $name ) {
            $named[] = [ 'id' => (int) $user_id, 'name' => $name ];
        }
        usort( $named, static function ( $a, $b ) {
            $order = strcasecmp( $a['name'], $b['name'] );
            return 0 !== $order ? $order : $a['id'] <=> $b['id'];
        } );
        $truncated = count( $named ) > self::ACCESS_MEMBER_LIMIT;
        $named = array_slice( $named, 0, self::ACCESS_MEMBER_LIMIT );

        $ids = array_column( $named, 'id' );
        $policies = IARF_Group_Contacts_Policy::for_members( $group_id, $ids );
        $accepted = IARF_Group_Contacts_Store::acknowledgements( $group_id, IARF_Group_Contacts_Settings::STATEMENT_FEATURE, $ids );
        $version = (int) $settings['statement_version'];

        $members = [];
        foreach ( $named as $person ) {
            $member = $policies[ $person['id'] ] ?? null;
            if ( null === $member ) continue;
            $view_rank = $member->would_view() ? $member->level_reach( 'view' ) : null;
            $edit_rank = $member->would_edit() ? $member->level_reach( 'edit' ) : null;
            if ( null !== $cap ) {
                if ( null !== $view_rank ) $view_rank = min( $view_rank, $cap );
                if ( null !== $edit_rank ) $edit_rank = min( $edit_rank, $cap );
            }
            $held = $accepted[ $person['id'] ] ?? null;
            $members[] = [
                'user_id'               => $person['id'],
                'name'                  => $person['name'],
                'role'                  => $member->group_role(),
                'manager'               => $member->is_manager(),
                'view_rank'             => $view_rank,
                'edit_rank'             => $edit_rank,
                'statement_accepted_at' => null === $held ? null : IARF_Group_Contacts_Store::iso( $held['accepted_at'] ),
                'statement_current'     => null !== $held && $version > 0 && $held['version'] >= $version,
            ];
        }

        return [
            'levels'             => $levels,
            'statement_required' => ! empty( $settings['statement_required'] ),
            'statement_version'  => $version,
            'members'            => $members,
            'truncated'          => $truncated,
        ];
    }

    /**
     * Combinations that cannot work as written, or that deserve a second look.
     * Each one is computed from stored state in one query or less. An
     * external caller is not told of labels kept from it, nor of the people
     * a warning would name only because of them.
     *
     * @return array<int,array<string,mixed>>
     */
    public function warnings( int $group_id, bool $external = false ): array {
        if ( $group_id <= 0 ) return [];

        $settings = IARF_Group_Contacts_Settings::get( $group_id );
        $audiences = IARF_Group_Contacts_Settings::group_audiences( $group_id );
        $roles = $this->member_roles( $group_id );
        $include_inherited = ! empty( $settings['include_inherited'] );
        $counting = array_fill_keys( IARF_Group_Contacts_Store::current_member_ids( $group_id, $include_inherited ), true );

        $warnings = [];

        if ( self::editors_outside_view( $audiences, $roles, $counting ) ) {
            $warnings[] = self::warning( 'editors_outside_view', __( 'Some people may edit records they cannot see: the edit audience includes people outside the view audience.', 'iarf-network' ) );
        }

        if ( $this->former_member_named( $group_id, $counting ) ) {
            $warnings[] = self::warning( 'former_members_named', __( 'Some audiences still name people who are no longer members of this group. They stay named until you remove them.', 'iarf-network' ) );
        }

        if ( self::label_without_editors( $group_id, $audiences, $roles, $counting ) ) {
            $warnings[] = self::warning( 'label_without_editors', __( 'A label restricts editing to people who cannot edit this directory, so records that carry it cannot be edited.', 'iarf-network' ) );
        }

        if ( array_intersect( array_map( 'strval', (array) ( $audiences['manage']['roles'] ?? [] ) ), IARF_Group_Contacts_Settings::ROLES ) ) {
            $warnings[] = self::warning( 'wide_manage_audience', __( 'The manage audience includes all members or all moderators, so many people can see every restricted record.', 'iarf-network' ) );
        }

        $status = '';
        if ( function_exists( 'groups_get_group' ) ) {
            $group = groups_get_group( $group_id );
            if ( ! empty( $group->status ) ) $status = (string) $group->status;
        }
        if ( 'public' === $status ) {
            $warnings[] = self::warning( 'public_group', __( 'This is a public group, so anyone may join and would then see what members see.', 'iarf-network' ) );
        }

        $invites = function_exists( 'groups_get_groupmeta' ) ? (string) groups_get_groupmeta( $group_id, 'invite_status', true ) : '';
        if ( '' === $invites || 'members' === $invites ) {
            $warnings[] = self::warning( 'member_invites', __( 'Members may invite others, so the group can grow without an administrator deciding who joins.', 'iarf-network' ) );
        }

        if ( $include_inherited ) {
            $warnings[] = self::warning( 'inherited_included', __( 'People inherited from a parent group are included, so their members can see this directory.', 'iarf-network' ) );
        }

        if ( IARF_Group_Contacts_Settings::suppression_enabled() && ! IARF_Group_Contacts_Suppression::available() ) {
            $warnings[] = self::warning( 'suppression_unavailable', __( 'Suppression is switched on but no key is configured, so addresses people asked to keep out cannot be kept out.', 'iarf-network' ) );
        }

        $labels = IARF_Group_Contacts_Store::labels( $group_id );
        $kept_label = IARF_Group_Contacts_Policy::protects( $labels );
        $effective = IARF_Group_Contacts_Settings::effective_api_access( $settings );
        if ( 'read_write' === $effective && $kept_label ) {
            $warnings[] = self::warning( 'agents_read_write', __( 'Agents and other external services may write here. Only labels kept from them protect records; everything else is open to them.', 'iarf-network' ) );
        }
        if ( 'full' === $effective ) {
            $warnings[] = self::warning( 'agents_full', __( 'Agents and other external services may do everything their member may do here, except what is kept from them and what can be done in the app only.', 'iarf-network' ) );
        }

        // Kept levels sit above every other level, so leaving them out leaves
        // exactly the pairs of levels an external caller may know of.
        $nested_labels = $external ? array_diff_key( $labels, array_flip( IARF_Group_Contacts_Policy::kept_label_ids( $labels ) ) ) : $labels;
        $not_nested = self::levels_not_nested( $nested_labels, $roles, $counting, $audiences );
        if ( $not_nested ) {
            $warning = self::warning( 'levels_not_nested', __( 'Some people are named for a level but cannot see a lower one, so they cannot see that level either. Name them for the lower levels too.', 'iarf-network' ) );
            $people = IARF_Group_Contacts_Store::people( $group_id, $not_nested['people'] );
            $warning['data'] = [
                'people' => array_values( array_map( static fn( $id ) => [ 'id' => (int) $id, 'name' => (string) ( $people[ $id ]['name'] ?? '' ) ], $not_nested['people'] ) ),
                'labels' => $not_nested['labels'],
            ];
            $warnings[] = $warning;
        }

        return $warnings;
    }

    // --- Internals ------------------------------------------------------

    /**
     * Every confirmed, never banned member with the roles the policy fills for
     * them, admins included. Inherited members are listed too: the audience
     * picker has to be able to show who a parent group brings.
     *
     * @return array<int,array{admin:bool,mod:bool,roles:string[]}>
     */
    private function member_roles( int $group_id ): array {
        global $wpdb;
        if ( $group_id <= 0 ) return [];

        $members_table = IARF_Group_Contacts_Store::members_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT user_id, is_admin, is_mod, is_confirmed, is_banned FROM %i WHERE group_id = %d",
            $members_table,
            $group_id
        ), ARRAY_A );

        $banned = [];
        $facts = [];
        foreach ( (array) $rows as $row ) {
            $user_id = (int) $row['user_id'];
            if ( ! empty( $row['is_banned'] ) ) {
                $banned[ $user_id ] = true;
                continue;
            }
            if ( empty( $row['is_confirmed'] ) ) continue;
            $is_admin = ! empty( $row['is_admin'] );
            $is_mod = ! empty( $row['is_mod'] );
            $roles = [ 'members' ];
            if ( $is_admin || $is_mod ) $roles[] = 'moderators';
            $facts[ $user_id ] = [
                'admin' => $is_admin,
                'mod'   => $is_mod,
                'roles' => array_values( array_unique( array_merge( $facts[ $user_id ]['roles'] ?? [], $roles ) ) ),
            ];
        }
        foreach ( array_keys( $banned ) as $user_id ) unset( $facts[ $user_id ] );
        return $facts;
    }

    /**
     * The members a picker may name, with their role and whether their place
     * comes only through a parent group.
     *
     * @return array<int,array{id:int,name:string,role:string,inherited:bool}>
     */
    private function member_list( int $group_id ): array {
        $roles = $this->member_roles( $group_id );
        if ( ! $roles ) return [];

        $inherited = array_fill_keys( IARF_Group_Contacts_Store::inherited_only_ids( $group_id, array_keys( $roles ) ), true );
        $people = IARF_Group_Contacts_Store::people( $group_id, array_keys( $roles ) );

        $items = [];
        foreach ( $roles as $user_id => $facts ) {
            if ( ! isset( $people[ $user_id ] ) ) continue;
            $items[] = [
                'id'        => (int) $user_id,
                'name'      => (string) $people[ $user_id ]['name'],
                'role'      => $facts['admin'] ? 'admin' : ( $facts['mod'] ? 'mod' : 'member' ),
                'inherited' => isset( $inherited[ $user_id ] ),
            ];
        }
        usort( $items, static function ( $a, $b ) {
            $order = strcasecmp( $a['name'], $b['name'] );
            return 0 !== $order ? $order : $a['id'] <=> $b['id'];
        } );
        return $items;
    }

    /**
     * Current members in a level's view audience, by role or by name, who
     * fail a lower level's: the cumulative rule hides the higher level from
     * them too. Managers pass every level and are never counted.
     *
     * @param array<int,array<string,mixed>> $labels
     * @param array<int,array<string,mixed>> $roles
     * @param array<int,bool>                $counting
     * @param array<string,array>            $audiences
     * @return array{people:int[],labels:array<int,array{id:int,name:string,rank:int}>}|null
     */
    private static function levels_not_nested( array $labels, array $roles, array $counting, array $audiences ): ?array {
        $levels = [];
        foreach ( $labels as $id => $label ) {
            if ( (int) ( $label['rank'] ?? 0 ) > 0 ) $levels[ (int) $id ] = $label;
        }
        if ( count( $levels ) < 2 ) return null;
        uasort( $levels, static fn( $a, $b ) => (int) $a['rank'] <=> (int) $b['rank'] );

        $manage_roles = array_map( 'strval', (array) ( $audiences['manage']['roles'] ?? [] ) );
        $manage_users = array_map( 'intval', (array) ( $audiences['manage']['users'] ?? [] ) );
        $passes = static function ( int $user_id, array $label ) use ( $roles ): bool {
            if ( empty( $label['view_restricted'] ) ) return true;
            $filled = $roles[ $user_id ]['roles'] ?? [];
            return (bool) array_intersect( $filled, array_map( 'strval', (array) ( $label['view']['roles'] ?? [] ) ) )
                || in_array( $user_id, array_map( 'intval', (array) ( $label['view']['users'] ?? [] ) ), true );
        };

        $people = $involved = [];
        foreach ( $levels as $id => $level ) {
            if ( empty( $level['view_restricted'] ) ) continue;
            foreach ( array_map( 'intval', array_keys( $counting ) ) as $user_id ) {
                if ( ! $passes( $user_id, $level ) ) continue;
                $filled = $roles[ $user_id ]['roles'] ?? [];
                $manager = ! empty( $roles[ $user_id ]['admin'] ) || in_array( $user_id, $manage_users, true ) || array_intersect( $filled, $manage_roles );
                if ( $manager ) continue;
                foreach ( $levels as $lower_id => $lower ) {
                    if ( (int) $lower['rank'] >= (int) $level['rank'] ) break;
                    if ( $passes( $user_id, $lower ) ) continue;
                    $people[ $user_id ] = true;
                    $involved[ $id ] = true;
                    $involved[ $lower_id ] = true;
                }
            }
        }
        if ( ! $people ) return null;

        $named = [];
        foreach ( $levels as $id => $level ) {
            if ( isset( $involved[ $id ] ) ) $named[] = [ 'id' => (int) $id, 'name' => (string) $level['label'], 'rank' => (int) $level['rank'] ];
        }
        $ids = array_map( 'intval', array_keys( $people ) );
        sort( $ids );
        return [ 'people' => $ids, 'labels' => $named ];
    }

    /** Someone in the edit audience must pass the view audience, or they can never edit. */
    private static function editors_outside_view( array $audiences, array $roles, array $counting ): bool {
        $view_roles = array_map( 'strval', (array) ( $audiences['view']['roles'] ?? [] ) );
        $view_users = array_map( 'intval', (array) ( $audiences['view']['users'] ?? [] ) );

        foreach ( array_map( 'strval', (array) ( $audiences['edit']['roles'] ?? [] ) ) as $role ) {
            if ( self::role_filled( $role, $view_roles ) ) continue;
            return true;
        }
        foreach ( array_map( 'intval', (array) ( $audiences['edit']['users'] ?? [] ) ) as $user_id ) {
            if ( in_array( $user_id, $view_users, true ) ) continue;
            if ( ! isset( $counting[ $user_id ] ) ) return true;
            $filled = $roles[ $user_id ]['roles'] ?? [];
            if ( ! array_intersect( $filled, $view_roles ) ) return true;
        }
        return false;
    }

    /** A moderators role is also filled by anyone the view audience admits as members. */
    private static function role_filled( string $role, array $audience_roles ): bool {
        if ( in_array( $role, $audience_roles, true ) ) return true;
        return 'moderators' === $role && in_array( 'members', $audience_roles, true );
    }

    private function former_member_named( int $group_id, array $counting ): bool {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'audiences' );
        $principals = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT principal FROM %i WHERE group_id = %d AND principal_type = 'user'",
            $table,
            $group_id
        ) );
        foreach ( (array) $principals as $principal ) {
            if ( ! isset( $counting[ (int) $principal ] ) ) return true;
        }
        return false;
    }

    /** A label with an edit rule nobody in the group's edit audience passes cannot be edited by them. */
    private static function label_without_editors( int $group_id, array $audiences, array $roles, array $counting ): bool {
        $edit_roles = array_map( 'strval', (array) ( $audiences['edit']['roles'] ?? [] ) );
        $edit_users = array_map( 'intval', (array) ( $audiences['edit']['users'] ?? [] ) );

        $editors = [];
        foreach ( array_keys( $counting ) as $user_id ) {
            $filled = $roles[ $user_id ]['roles'] ?? [];
            if ( array_intersect( $filled, $edit_roles ) || in_array( $user_id, $edit_users, true ) ) {
                $editors[ (int) $user_id ] = true;
            }
        }

        foreach ( IARF_Group_Contacts_Store::labels( $group_id ) as $label ) {
            if ( empty( $label['edit_restricted'] ) ) continue;
            $label_roles = array_map( 'strval', (array) ( $label['edit']['roles'] ?? [] ) );
            $label_users = array_map( 'intval', (array) ( $label['edit']['users'] ?? [] ) );
            $passed = false;
            foreach ( array_keys( $editors ) as $user_id ) {
                $filled = $roles[ $user_id ]['roles'] ?? [];
                if ( array_intersect( $filled, $label_roles ) || in_array( $user_id, $label_users, true ) ) {
                    $passed = true;
                    break;
                }
            }
            if ( ! $passed ) return true;
        }
        return false;
    }

    /**
     * An audience may name known roles and current members only, checked
     * against the membership the group would have under the settings being
     * saved. The wording stays the policy's own.
     *
     * @param mixed $audience
     * @param int[] $member_ids
     * @return array{roles:string[],users:int[]}|WP_Error
     */
    private function audience( $audience, array $member_ids ): array|WP_Error {
        if ( ! is_array( $audience ) ) return self::audience_roles_error();

        $raw_roles = array_map( 'strval', (array) ( $audience['roles'] ?? [] ) );
        $raw_users = array_map( 'intval', (array) ( $audience['users'] ?? [] ) );
        $normalised = IARF_Group_Contacts_Store::normalise_audience( $audience );

        if ( count( $normalised['roles'] ) !== count( array_unique( $raw_roles ) ) ) {
            return self::audience_roles_error();
        }
        if ( count( $normalised['users'] ) !== count( array_unique( $raw_users ) ) ) {
            return self::audience_users_error();
        }

        $members = array_fill_keys( array_map( 'intval', $member_ids ), true );
        foreach ( $normalised['users'] as $user_id ) {
            if ( ! isset( $members[ $user_id ] ) ) return self::audience_users_error();
        }
        return $normalised;
    }

    private static function audience_roles_error(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_audience_invalid', __( 'An audience can name members, moderators and people only.', 'iarf-network' ), 400 );
    }

    private static function audience_users_error(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_audience_invalid', __( 'An audience can name current members of this group only.', 'iarf-network' ), 400 );
    }

    /** @return array<string,mixed> code and message, and data where a warning names people or labels. */
    private static function warning( string $code, string $message ): array {
        return [ 'code' => $code, 'message' => $message ];
    }

    private static function flag( $value ): int {
        return in_array( $value, [ true, 1, '1', 'true' ], true ) ? 1 : 0;
    }
}
