<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Polls_Service {

    private function scheduler_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_polls';
    }

    private function responses_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_poll_responses';
    }

    /** Run a poll mutation while holding the poll row as the shared scheduler lock. */
    private function with_locked_scheduler_poll( $poll_id, callable $operation ) {
        global $wpdb;
        $rollback = static function() use ( $wpdb ) {
            try {
                $wpdb->query( 'ROLLBACK' );
            } catch ( Throwable $error ) {
                // Keep rollback best-effort so the caller receives a static error.
            }
        };

        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                $rollback();
                return new WP_Error( 'transaction_failed', __( 'Could not safely save this scheduling poll.', 'iarf-network' ), [ 'status' => 500 ] );
            }

            $poll = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$this->scheduler_table()} WHERE poll_id = %d FOR UPDATE",
                (int) $poll_id
            ) );
            if ( ! $poll ) {
                $rollback();
                return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );
            }

            $result = $operation( $poll );
            if ( is_wp_error( $result ) ) {
                $rollback();
                return $result;
            }

            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $rollback();
                return new WP_Error( 'transaction_failed', __( 'Could not safely save this scheduling poll.', 'iarf-network' ), [ 'status' => 500 ] );
            }

            return $result;
        } catch ( Throwable $error ) {
            $rollback();
            return new WP_Error( 'transaction_failed', __( 'Could not safely save this scheduling poll.', 'iarf-network' ), [ 'status' => 500 ] );
        }
    }

    public function get_group_polls($group_id, $user_id = null) {
        global $wpdb;
        $table = $this->scheduler_table();
        $user_id = $user_id !== null ? (int) $user_id : get_current_user_id();
        
        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") != $table) return [];
    
        $polls = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE bp_group_id = %d ORDER BY created_at DESC", $group_id));

        $visible_polls = [];
        foreach ($polls as $poll) {
            if ( is_wp_error( $this->can_view_scheduler_poll( $poll, $user_id ) ) ) continue;
            $this->hydrate_scheduler_poll_row( $poll, false );
            $this->redact_scheduler_poll_guest_access( $poll, $user_id );
            $visible_polls[] = $poll;
        }
        return $this->with_own_answers( $visible_polls, $user_id );
    }

    /** Says for each poll whether this reader has answered it, so that a list can show what waits for them. */
    private function with_own_answers( array $polls, int $user_id ): array {
        global $wpdb;
        if ( ! $polls || $user_id < 1 ) return $polls;

        $ids = array_map( static fn( $poll ) => (int) $poll->poll_id, $polls );
        $answered = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            sprintf( 'SELECT DISTINCT poll_id FROM %%i WHERE user_id = %%d AND poll_id IN (%s)', implode( ',', array_fill( 0, count( $ids ), '%d' ) ) ),
            $this->responses_table(),
            $user_id,
            ...$ids
        ) ) );
        foreach ( $polls as $poll ) {
            $poll->has_answered = in_array( (int) $poll->poll_id, $answered, true );
        }
        return $polls;
    }

    /** Pure meeting-owned preparation; no access lookup, SQL, hooks or tokens. */
    public function prepare_scheduler_poll_data( array $params ) {
        $settings = is_array( $params['settings'] ?? null ) ? $params['settings'] : [];
        $timezone = $settings['timezone'] ?? iarf_default_iana_timezone();
        if ( ! iarf_is_valid_iana_timezone( $timezone ) ) return new WP_Error( 'invalid_timezone', __( 'Choose a valid IANA timezone.', 'iarf-network' ), [ 'status' => 400 ] );
        $options = $this->normalize_scheduler_options( $params['poll_options'] ?? [], $timezone );
        if ( ! $options ) return new WP_Error( 'missing_options', __( 'At least one date option is required.', 'iarf-network' ), [ 'status' => 400 ] );
        $title = sanitize_text_field( $params['title'] ?? '' );
        if ( '' === $title ) return new WP_Error( 'missing_title', __( 'Poll title is required.', 'iarf-network' ), [ 'status' => 400 ] );
        return [ 'title' => $title, 'description' => wp_kses_post( $params['description'] ?? '' ), 'poll_options' => $options, 'settings' => [ 'require_login' => array_key_exists( 'require_login', $settings ) ? (bool) $settings['require_login'] : true, 'allow_vote_editing' => array_key_exists( 'allow_vote_editing', $settings ) ? (bool) $settings['allow_vote_editing'] : true, 'timezone' => $timezone, 'duration_minutes' => max( 1, (int) ( $settings['duration_minutes'] ?? 60 ) ) ], 'timezone' => $timezone, 'slug' => self::guest_slug_for_title( $title )];
    }

    /** SQL-only insertion under the creation owner's materialization transaction. */
    public function insert_prepared_scheduler_poll( $group_id, $meeting_id, array $data, $actor_id ) {
        global $wpdb;
        $group_id = (int) $group_id;
        $meeting_id = (int) $meeting_id;
        if ( $group_id < 1 || $meeting_id < 1 || (int) $actor_id < 1 || empty( $data['title'] ) || empty( $data['poll_options'] ) ) return new WP_Error( 'meeting_poll_link_failed', __( 'Could not verify the scheduling poll link.', 'iarf-network' ), [ 'status' => 503 ] );
        $insert = [ 'title' => $data['title'], 'description' => $data['description'], 'poll_options' => wp_json_encode( $data['poll_options'] ), 'settings' => wp_json_encode( $data['settings'] ), 'timezone' => $data['timezone'], 'slug' => $data['slug'], 'token' => wp_generate_password( 32, false, false ), 'status' => 'open', 'bp_group_id' => $group_id, 'meeting_id' => $meeting_id, 'created_by' => (int) $actor_id, 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ];
        $wpdb->last_error = '';
        $wpdb->insert_id = 0;
        $written = $wpdb->insert( $this->scheduler_table(), $insert );
        /** @var int $id wpdb::insert() updates insert_id on success. */
        $id = (int) $wpdb->insert_id;
        if ( 1 !== $written || $id < 1 || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_poll_link_failed', __( 'Could not verify the scheduling poll link.', 'iarf-network' ), [ 'status' => 503 ] );
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE poll_id = %d AND meeting_id = %d AND bp_group_id = %d', $this->scheduler_table(), $id, $meeting_id, $group_id ) );
        if ( ! is_object( $row ) || (int) ( $row->poll_id ?? 0 ) !== $id || ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_poll_link_failed', __( 'Could not verify the scheduling poll link.', 'iarf-network' ), [ 'status' => 503 ] );
        foreach ( $insert as $field => $value ) {
            if ( ! property_exists( $row, $field ) || (string) $row->{$field} !== (string) $value ) return new WP_Error( 'meeting_poll_link_failed', __( 'Could not verify the scheduling poll link.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        return $row;
    }

    public function create_scheduler_poll( $params, $user_id = null, $allow_meeting_link = false ) {
        global $wpdb;
        $user_id = $user_id !== null ? (int) $user_id : get_current_user_id();
        $title = sanitize_text_field( $params['title'] ?? '' );
        if ( $title === '' ) return new WP_Error( 'missing_title', __( 'Poll title is required.', 'iarf-network' ), [ 'status' => 400 ] );

        $group_id = isset( $params['bp_group_id'] ) ? (int) $params['bp_group_id'] : 0;
        if ( $group_id && ! $this->can_create_scheduler_poll( $group_id, $user_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to create polls for this group.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $meeting_id = isset( $params['meeting_id'] ) ? (int) $params['meeting_id'] : 0;
        if ( $meeting_id && ! $allow_meeting_link ) {
            return new WP_Error( 'meeting_poll_owned', __( 'Create meeting-linked polls through the meeting endpoint.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        if ( $meeting_id ) {
            if ( ! $group_id || ! class_exists( 'IARF_Meetings_Service' ) ) {
                return new WP_Error( 'invalid_meeting_link', __( 'A meeting-linked poll requires an available group meeting.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $meetings = new IARF_Meetings_Service();
            if ( ! $meetings->can_manage_group_meetings( $group_id, $user_id ) ) {
                return new WP_Error( 'rest_forbidden', __( 'Only group managers can create meeting-linked polls.', 'iarf-network' ), [ 'status' => 403 ] );
            }
            $meeting = $meetings->get_meeting( $group_id, $meeting_id );
            if ( is_wp_error( $meeting ) ) return $meeting;
        }

        $settings = is_array( $params['settings'] ?? null ) ? $params['settings'] : [];
        $timezone = sanitize_text_field( $settings['timezone'] ?? iarf_default_iana_timezone() );
        if ( ! iarf_is_valid_iana_timezone( $timezone ) ) {
            return new WP_Error( 'invalid_timezone', __( 'Choose a valid IANA timezone.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $settings = [
            'require_login' => array_key_exists( 'require_login', $settings ) ? (bool) $settings['require_login'] : true,
            'allow_vote_editing' => array_key_exists( 'allow_vote_editing', $settings ) ? (bool) $settings['allow_vote_editing'] : true,
            'timezone' => $timezone,
            'duration_minutes' => isset( $settings['duration_minutes'] ) ? max( 1, (int) $settings['duration_minutes'] ) : 60,
        ];

        $options = $this->normalize_scheduler_options( $params['poll_options'] ?? [], $timezone );
        if ( empty( $options ) ) return new WP_Error( 'missing_options', __( 'At least one date option is required.', 'iarf-network' ), [ 'status' => 400 ] );

        $slug = self::guest_slug_for_title( $title );
        $token = wp_generate_password( 32, false, false );

        $inserted = $wpdb->insert( $this->scheduler_table(), [
            'title' => $title,
            'description' => wp_kses_post( $params['description'] ?? '' ),
            'poll_options' => wp_json_encode( $options ),
            'settings' => wp_json_encode( $settings ),
            'bp_group_id' => $group_id,
            'meeting_id' => $meeting_id,
            'timezone' => $timezone,
            'slug' => $slug,
            'token' => $token,
            'status' => 'open',
            'created_by' => $user_id,
            'created_at' => current_time( 'mysql', true ),
            'updated_at' => current_time( 'mysql', true ),
        ] );

        if ( ! $inserted ) return new WP_Error( 'create_failed', __( 'Could not create poll.', 'iarf-network' ), [ 'status' => 500 ] );

        $poll_id = (int) $wpdb->insert_id;
        $activity_result = 0;
        if ( ! $meeting_id && ( ! array_key_exists( 'publish_activity', $params ) || ! empty( $params['publish_activity'] ) ) ) {
            $activity_result = $this->ensure_scheduler_poll_activity( $poll_id, $title, $params['description'] ?? '', $group_id, $user_id );
        }

        $poll = $this->get_scheduler_poll( $poll_id, $user_id );
        if ( ! is_wp_error( $poll ) ) {
            $poll->activity_id = is_wp_error( $activity_result ) ? 0 : (int) $activity_result;
            if ( is_wp_error( $activity_result ) ) {
                $poll->warnings = [ [
                    'code' => $activity_result->get_error_code(),
                    'message' => $activity_result->get_error_message(),
                ] ];
            }
        }
        return $poll;
    }

    public function get_scheduler_poll( $poll_id, $user_id = null, $participant_key = '', $public_token = '' ) {
        global $wpdb;
        $user_id = $user_id !== null ? (int) $user_id : get_current_user_id();
        $poll = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->scheduler_table()} WHERE poll_id = %d", (int) $poll_id ) );
        if ( ! $poll ) return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );

        $permission = $this->can_view_scheduler_poll( $poll, $user_id, $public_token );
        if ( is_wp_error( $permission ) ) return $permission;

        $public_token_accepted = $this->accepts_public_scheduler_poll_token( $poll, $public_token );

        $this->hydrate_scheduler_poll_row(
            $poll,
            true,
            $user_id,
            $participant_key,
            ! $public_token_accepted && $this->is_invite_only_exact_linked_meeting_participant( $poll, $user_id )
        );
        $this->redact_scheduler_poll_guest_access( $poll, $user_id );
        return $poll;
    }

    /**
     * The words before a guest's token in a poll link: lower-case ASCII letters and digits joined by
     * hyphens, at most 60 characters, and 'poll' when none are left (a title in another script).
     */
    public static function guest_slug_for_title( $title ) {
        $words = preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( (string) $title ) ) );
        $slug = trim( substr( (string) $words, 0, 60 ), '-' );
        return '' === $slug ? 'poll' : $slug;
    }

    /**
     * A guest reaches a poll by its token alone. The slug in the link is decoration, so a link keeps
     * working when the poll's title, and with it the slug, changes.
     */
    public function get_public_scheduler_poll( $slug, $token, $participant_key = '' ) {
        global $wpdb;
        $token = sanitize_text_field( (string) $token );
        if ( '' === $token ) return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );
        $poll = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->scheduler_table()} WHERE token = %s LIMIT 1",
            $token
        ) );
        if ( ! $poll ) return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );
        return $this->get_scheduler_poll( (int) $poll->poll_id, get_current_user_id(), $participant_key, $token );
    }

    public function submit_scheduler_response( $poll_id, $params, $user_id = null, $public_token = '' ) {
        global $wpdb;
        $user_id = $user_id !== null ? (int) $user_id : get_current_user_id();
        $params = (array) $params;
        $saved = $this->with_locked_scheduler_poll(
            (int) $poll_id,
            function( $poll ) use ( $params, $user_id, $public_token ) {
                return $this->save_scheduler_response_locked( $poll, $params, $user_id, $public_token );
            }
        );
        if ( is_wp_error( $saved ) ) return $saved;

        if ( ! empty( $saved['changed'] ) && class_exists( 'IARF_Scheduling_Poll_Notification_Service' ) ) {
            $event = IARF_Scheduling_Poll_Notification_Service::record_response_event(
                $saved['poll'],
                (int) $saved['response_id'],
                $saved['event_type'],
                $user_id,
                $user_id,
                $saved['participant_name'],
                (int) $saved['response_count']
            );
            if ( is_wp_error( $event ) ) {
                error_log( 'iarf-network: scheduling poll notification event failed: ' . $event->get_error_message() );
            }
        }

        return $this->get_scheduler_poll(
            (int) $saved['poll']->poll_id,
            $user_id,
            str_replace( 'guest:', '', $saved['participant_key'] ),
            $public_token
        );
    }

    /** Validate and write a response while the owning poll row is locked. */
    private function save_scheduler_response_locked( $poll, $params, $user_id, $public_token ) {
        global $wpdb;
        $permission = $this->can_view_scheduler_poll( $poll, $user_id, $public_token );
        if ( is_wp_error( $permission ) ) return $permission;
        if ( 'open' !== (string) $poll->status ) return new WP_Error( 'poll_closed', __( 'This poll is closed.', 'iarf-network' ), [ 'status' => 400 ] );

        $settings = $this->decode_json_object( $poll->settings );
        $participant_key = sanitize_text_field( $params['participant_key'] ?? '' );
        $participant_name = sanitize_text_field( $params['participant_name'] ?? '' );
        if ( $user_id ) {
            $participant_key = 'user:' . (int) $user_id;
            // Authenticated responses use the canonical Network identity so a
            // client cannot impersonate another participant in poll results or
            // organiser notifications.
            $participant_name = bp_core_get_user_displayname( (int) $user_id );
        } else {
            if ( ! empty( $settings['require_login'] ) ) return new WP_Error( 'login_required', __( 'Please log in to vote in this poll.', 'iarf-network' ), [ 'status' => 401 ] );
            if ( ! $participant_key ) return new WP_Error( 'missing_participant', __( 'Participant key is required.', 'iarf-network' ), [ 'status' => 400 ] );
            $participant_key = 'guest:' . $participant_key;
            if ( ! $participant_name ) return new WP_Error( 'missing_name', __( 'Your name is required.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $none_available = false;
        if ( array_key_exists( 'none_available', $params ) ) {
            if ( ! is_bool( $params['none_available'] ) ) {
                return new WP_Error( 'invalid_availability', __( 'Choose dates or explicitly select that none of the dates work.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $none_available = $params['none_available'];
        }

        $selected = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) ( $params['selected_options'] ?? [] ) ) ) ) );
        if ( $none_available && ! empty( $selected ) ) {
            return new WP_Error( 'conflicting_availability', __( 'A none-of-the-dates response cannot include selected dates.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $valid = array_map( function( $option ) { return $option['value']; }, $this->decode_json_array( $poll->poll_options ) );
        foreach ( $selected as $value ) {
            if ( ! in_array( $value, $valid, true ) ) return new WP_Error( 'invalid_option', __( 'Invalid poll option selected.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        if ( empty( $selected ) && ! $none_available ) {
            return new WP_Error( 'no_selection', __( 'Choose at least one date or explicitly select that none of the dates work.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $revision_is_present = array_key_exists( 'expected_options_revision', $params );
        if ( $none_available && ! $revision_is_present ) {
            return new WP_Error( 'poll_options_changed', __( 'The offered dates have changed. Review the latest dates before responding.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        if ( $revision_is_present ) {
            $expected_revision = $params['expected_options_revision'];
            $current_revision = $this->scheduler_options_revision( $poll );
            if ( ! is_string( $expected_revision ) || ! hash_equals( $current_revision, $expected_revision ) ) {
                return new WP_Error( 'poll_options_changed', __( 'The offered dates have changed. Review the latest dates before responding.', 'iarf-network' ), [ 'status' => 409 ] );
            }
        }

        $existing = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->responses_table()} WHERE poll_id = %d AND participant_key = %s LIMIT 1",
            (int) $poll->poll_id,
            $participant_key
        ) );

        if ( $existing ) {
            // Keep the edit policy check ahead of the idempotent comparison.
            if ( empty( $settings['allow_vote_editing'] ) ) return new WP_Error( 'already_voted', __( 'You have already voted in this poll.', 'iarf-network' ), [ 'status' => 400 ] );
            $existing_selected = array_values( array_unique( array_map( 'sanitize_text_field', $this->decode_json_array( $existing->selected_options ) ) ) );
            sort( $existing_selected, SORT_STRING );
            $selected_for_compare = $selected;
            sort( $selected_for_compare, SORT_STRING );
            if (
                $existing_selected === $selected_for_compare
                && sanitize_text_field( (string) $existing->participant_name ) === $participant_name
            ) {
                return [
                    'poll' => $poll,
                    'participant_key' => $participant_key,
                    'participant_name' => $participant_name,
                    'changed' => false,
                ];
            }
        }

        $data = [
            'poll_id' => (int) $poll->poll_id,
            'user_id' => (int) $user_id,
            'participant_key' => $participant_key,
            'participant_name' => $participant_name,
            'selected_options' => wp_json_encode( $selected ),
            'updated_at' => current_time( 'mysql', true ),
        ];

        $event_type = $existing ? 'updated' : 'created';
        if ( $existing ) {
            $response_id = (int) $existing->response_id;
            $written = $wpdb->update( $this->responses_table(), $data, [ 'response_id' => $response_id ] );
            if ( false === $written ) return new WP_Error( 'response_write_failed', __( 'Could not update your scheduling response.', 'iarf-network' ), [ 'status' => 500 ] );
        } else {
            $data['created_at'] = current_time( 'mysql', true );
            $written = $wpdb->insert( $this->responses_table(), $data );
            $response_id = false === $written ? 0 : (int) $wpdb->insert_id;
            if ( false === $written || $response_id <= 0 ) return new WP_Error( 'response_write_failed', __( 'Could not save your scheduling response.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $response_count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->responses_table()} WHERE poll_id = %d",
            (int) $poll->poll_id
        ) );

        return [
            'poll' => $poll,
            'response_id' => $response_id,
            'response_count' => $response_count,
            'participant_key' => $participant_key,
            'participant_name' => $participant_name,
            'event_type' => $event_type,
            'changed' => true,
        ];
    }

    public function delete_scheduler_response( $poll_id, $response_id ) {
        global $wpdb;
        $poll_id = (int) $poll_id;
        $response_id = (int) $response_id;
        $actor_user_id = get_current_user_id();
        $poll = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->scheduler_table()} WHERE poll_id = %d", $poll_id ) );
        if ( ! $poll ) return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );
        if ( ! $this->can_manage_scheduler_poll( $poll, $actor_user_id ) ) return new WP_Error( 'rest_forbidden', __( 'You do not have permission to manage this poll.', 'iarf-network' ), [ 'status' => 403 ] );

        $response = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->responses_table()} WHERE poll_id = %d AND response_id = %d LIMIT 1",
            $poll_id,
            $response_id
        ) );
        if ( ! $response ) return new WP_Error( 'response_not_found', __( 'Scheduling response not found.', 'iarf-network' ), [ 'status' => 404 ] );

        $deleted = $wpdb->delete(
            $this->responses_table(),
            [ 'poll_id' => $poll_id, 'response_id' => $response_id ],
            [ '%d', '%d' ]
        );
        if ( false === $deleted || 0 === (int) $deleted ) {
            return new WP_Error( 'response_delete_failed', __( 'Could not remove the scheduling response.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $response_count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->responses_table()} WHERE poll_id = %d",
            $poll_id
        ) );
        if ( class_exists( 'IARF_Scheduling_Poll_Notification_Service' ) ) {
            $event = IARF_Scheduling_Poll_Notification_Service::record_response_event(
                $poll,
                $response_id,
                'deleted',
                $actor_user_id,
                (int) $response->user_id,
                sanitize_text_field( (string) $response->participant_name ),
                $response_count
            );
            if ( is_wp_error( $event ) ) {
                error_log( 'iarf-network: scheduling poll notification event failed: ' . $event->get_error_message() );
            }
        }

        return [ 'success' => true, 'response_count' => $response_count ];
    }

    public function delete_scheduler_poll( $poll_id, $allow_meeting_link_delete = false ) {
        global $wpdb;
        $poll = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->scheduler_table()} WHERE poll_id = %d", (int) $poll_id ) );
        if ( ! $poll ) return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );
        if ( ! $this->can_manage_scheduler_poll( $poll, get_current_user_id() ) ) return new WP_Error( 'rest_forbidden', __( 'You do not have permission to delete this poll.', 'iarf-network' ), [ 'status' => 403 ] );
        if ( ! empty( $poll->meeting_id ) && ! $allow_meeting_link_delete ) {
            return new WP_Error( 'meeting_poll_owned', __( 'Delete a meeting-linked poll by deleting its meeting.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        if ( function_exists( 'iarf_delete_resource_activities' ) ) {
            iarf_delete_resource_activities( 'new_scheduling_poll', (int) $poll_id );
        }
        $wpdb->delete( $this->responses_table(), [ 'poll_id' => (int) $poll_id ] );
        $wpdb->delete( $this->scheduler_table(), [ 'poll_id' => (int) $poll_id ] );
        return [ 'success' => true ];
    }

    private function ensure_scheduler_poll_activity( $poll_id, $title, $description, $group_id, $user_id ) {
        if ( ! function_exists( 'iarf_ensure_resource_activity' ) ) return 0;

        $hide_sitewide = false;
        if ( $group_id ) {
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            $hide_sitewide = $group && in_array( $group->status, [ 'private', 'hidden' ], true );
        }

        return iarf_ensure_resource_activity( [
            'type' => 'new_scheduling_poll',
            'secondary_item_id' => $poll_id,
            'user_id' => $user_id,
            'content' => $description,
            'component' => $group_id ? 'groups' : 'activity',
            'item_id' => $group_id,
            'hide_sitewide' => $hide_sitewide,
            'iarf_topic_title' => $title,
        ] );
    }

    private function sync_scheduler_poll_activity( $poll ) {
        if ( ! function_exists( 'iarf_sync_resource_activity' ) ) return 0;

        $hide_sitewide = false;
        if ( ! empty( $poll->bp_group_id ) ) {
            $group = groups_get_group( [ 'group_id' => (int) $poll->bp_group_id ] );
            $hide_sitewide = $group && in_array( $group->status, [ 'private', 'hidden' ], true );
        }

        return iarf_sync_resource_activity( 'new_scheduling_poll', (int) $poll->poll_id, [
            'content' => $poll->description,
            'component' => ! empty( $poll->bp_group_id ) ? 'groups' : 'activity',
            'item_id' => (int) $poll->bp_group_id,
            'hide_sitewide' => $hide_sitewide,
            'iarf_topic_title' => $poll->title,
        ] );
    }

    public function call_scheduler_poll_date( $poll_id, $option_value, $options = [] ) {
        global $wpdb;
        $poll_id = (int) $poll_id;
        $user_id = get_current_user_id();
        $options = (array) $options;

        // Optional per-send email subject override, forwarded into the
        // linked-meeting transaction and its notification occurrence. Blank
        // means the normal generated subject; it never changes the meeting.
        if ( array_key_exists( 'notification_subject', $options ) ) {
            if ( ! function_exists( 'iarf_normalize_meeting_notification_subject' ) ) {
                return new WP_Error( 'notification_unavailable', __( 'The meeting notification subject could not be prepared.', 'iarf-network' ), [ 'status' => 503 ] );
            }
            $notification_subject = iarf_normalize_meeting_notification_subject( $options['notification_subject'] );
            if ( is_wp_error( $notification_subject ) ) return $notification_subject;
            $options['notification_subject'] = $notification_subject;
        }

        // This is forwarded into the linked-meeting transaction. Omitting it
        // deliberately preserves an announcement from stale cached clients.
        if ( array_key_exists( 'announcement', $options ) ) {            $announcement = $options['announcement'];
            $max_length = defined( 'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH' )
                ? IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH
                : 5000;
            $length = is_string( $announcement ) && function_exists( 'mb_strlen' )
                ? mb_strlen( $announcement, 'UTF-8' )
                : ( is_string( $announcement ) ? strlen( $announcement ) : $max_length + 1 );
            if ( ! is_string( $announcement ) || $length > $max_length ) {
                return new WP_Error( 'invalid_announcement', sprintf( __( 'Post text must be %d characters or fewer.', 'iarf-network' ), $max_length ), [ 'status' => 400 ] );
            }
            $options['announcement'] = function_exists( 'iarf_meetings_sanitize_announcement' )
                ? iarf_meetings_sanitize_announcement( $announcement )
                : trim( wp_kses_post( $announcement ) );
        }

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'transaction_failed', __( 'Could not safely call this poll date.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        try {
            $poll = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$this->scheduler_table()} WHERE poll_id = %d FOR UPDATE",
                $poll_id
            ) );
            if ( ! $poll ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );
            }
            if ( ! $this->can_manage_scheduler_poll( $poll, $user_id ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'rest_forbidden', __( 'You do not have permission to call this poll.', 'iarf-network' ), [ 'status' => 403 ] );
            }

            $option = $this->find_scheduler_option( $poll, $option_value );
            if ( ! $option || empty( $option['start_at'] ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'invalid_option', __( 'Choose a poll option with a time.', 'iarf-network' ), [ 'status' => 400 ] );
            }

            if ( 'called' === $poll->status && (string) $poll->selected_option === (string) $option['value'] ) {
                $wpdb->query( 'ROLLBACK' );
                // A duplicate manager click never changes immutable intent,
                // but it is a useful recovery nudge if the original
                // post-commit queue write was lost before WordPress Cron woke.
                if ( class_exists( 'IARF_Poll_Completion_Outbox' ) && method_exists( 'IARF_Poll_Completion_Outbox', 'wake_poll' ) ) {
                    IARF_Poll_Completion_Outbox::wake_poll( $poll_id );
                }
                return $this->get_scheduler_poll( $poll_id, $user_id );
            }
            if ( 'open' !== $poll->status ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'poll_already_closed', __( 'This poll has already been called or closed.', 'iarf-network' ), [ 'status' => 409 ] );
            }

            $meetings = null;
            if ( ! empty( $poll->meeting_id ) ) {
                if ( ! class_exists( 'IARF_Meetings_Service' ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'meetings_unavailable', __( 'Could not schedule the linked meeting.', 'iarf-network' ), [ 'status' => 500 ] );
                }
                $meetings = new IARF_Meetings_Service();
                $meeting_options = array_merge( (array) $options, [
                    'defer_side_effects' => true,
                    'scheduling_poll_id' => $poll_id,
                ] );
                $meeting_result = $meetings->mark_scheduled_from_poll(
                    (int) $poll->meeting_id,
                    $option['start_at'],
                    $option['value'],
                    $meeting_options
                );
                if ( is_wp_error( $meeting_result ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return $meeting_result;
                }
            }

            $poll_updated = $wpdb->update( $this->scheduler_table(), [
                'status' => 'called',
                'selected_option' => $option['value'],
                'selected_start_at' => gmdate( 'Y-m-d H:i:s', strtotime( $option['start_at'] ) ),
                'updated_at' => current_time( 'mysql', true ),
            ], [
                'poll_id' => $poll_id,
                'status' => 'open',
            ] );
            if ( 1 !== $poll_updated ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'poll_call_failed', __( 'Could not safely call this poll date.', 'iarf-network' ), [ 'status' => 500 ] );
            }
            if ( $meetings ) {
                if ( ! class_exists( 'IARF_Poll_Completion_Outbox' ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'completion_outbox_unavailable', __( 'Could not queue the meeting follow-up.', 'iarf-network' ), [ 'status' => 500 ] );
                }
                $called_poll = clone $poll;
                $called_poll->selected_option = $option['value'];
                $called_poll->selected_start_at = gmdate( 'Y-m-d H:i:s', strtotime( $option['start_at'] ) );
                $intents = IARF_Poll_Completion_Outbox::enqueue_call_intents( $called_poll, $options );
                if ( is_wp_error( $intents ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return $intents;
                }
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'transaction_failed', __( 'Could not safely call this poll date.', 'iarf-network' ), [ 'status' => 500 ] );
            }
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( 'iarf-network: scheduling poll finalization failed: ' . $error->getMessage() );
            return new WP_Error( 'poll_call_failed', __( 'Could not safely call this poll date.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        if ( $meetings && class_exists( 'IARF_Poll_Completion_Outbox' ) ) {
            // Scheduling occurs strictly after COMMIT. The sweeper will recover
            // this nudge if the process dies between commit and queueing.
            IARF_Poll_Completion_Outbox::wake_poll( $poll_id );
        }
        return $this->get_scheduler_poll( $poll_id, $user_id );
    }

    public function reschedule_scheduler_poll( $poll_id, $params, $user_id = null ) {
        global $wpdb;
        $poll_id = (int) $poll_id;
        $user_id = $user_id !== null ? (int) $user_id : get_current_user_id();
        $params = (array) $params;

        if ( empty( $params['poll_options'] ) || ! is_array( $params['poll_options'] ) ) {
            return new WP_Error( 'missing_options', __( 'Replacement poll options are required.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'transaction_failed', __( 'Could not safely reopen this scheduling poll.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        try {
            $poll = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$this->scheduler_table()} WHERE poll_id = %d FOR UPDATE",
                $poll_id
            ) );
            if ( ! $poll ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );
            }
            if ( ! $this->can_manage_scheduler_poll( $poll, $user_id ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'rest_forbidden', __( 'You do not have permission to reschedule this poll.', 'iarf-network' ), [ 'status' => 403 ] );
            }
            if ( 'called' !== (string) $poll->status ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'poll_not_called', __( 'Only a called scheduling poll can be reopened this way.', 'iarf-network' ), [ 'status' => 409 ] );
            }

            $settings = $this->decode_json_object( $poll->settings );
            $timezone = sanitize_text_field( (string) ( $settings['timezone'] ?? $poll->timezone ?: 'UTC' ) );
            if ( ! iarf_is_valid_iana_timezone( $timezone ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'invalid_timezone', __( 'Choose a valid IANA timezone.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $options = $this->normalize_scheduler_options( $params['poll_options'], $timezone );
            if ( empty( $options ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'missing_options', __( 'At least one replacement date option is required.', 'iarf-network' ), [ 'status' => 400 ] );
            }

            $meeting = null;
            $calendar_was_enabled = false;
            if ( ! empty( $poll->meeting_id ) ) {
                if ( ! class_exists( 'IARF_Meetings_Service' ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'meetings_unavailable', __( 'Could not reopen the linked meeting.', 'iarf-network' ), [ 'status' => 500 ] );
                }
                $meetings_table = $wpdb->prefix . 'iarf_group_meetings';
                $meeting = $wpdb->get_row( $wpdb->prepare(
                    "SELECT * FROM {$meetings_table} WHERE id = %d FOR UPDATE",
                    (int) $poll->meeting_id
                ) );
                if ( ! $meeting || (int) $meeting->scheduling_poll_id !== $poll_id ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'meeting_poll_mismatch', __( 'The linked meeting does not match this scheduling poll.', 'iarf-network' ), [ 'status' => 409 ] );
                }
                $calendar_was_enabled = ! empty( $meeting->export_to_calendar );

                $meeting_update = [
                    'status' => 'polling',
                    'start_at' => null,
                    'scheduled_poll_option' => '',
                    'updated_by' => $user_id,
                    'updated_at' => current_time( 'mysql', true ),
                ];
                if ( array_key_exists( 'announcement', $params ) ) {
                    $announcement = is_string( $params['announcement'] ) ? $params['announcement'] : '';
                    $max_length = defined( 'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH' ) ? IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH : 5000;
                    $length = function_exists( 'mb_strlen' ) ? mb_strlen( $announcement, 'UTF-8' ) : strlen( $announcement );
                    if ( $length > $max_length ) {
                        $wpdb->query( 'ROLLBACK' );
                        return new WP_Error( 'invalid_announcement', sprintf( __( 'Post text must be %d characters or fewer.', 'iarf-network' ), $max_length ), [ 'status' => 400 ] );
                    }
                    $meeting_update['announcement'] = function_exists( 'iarf_meetings_sanitize_announcement' )
                        ? iarf_meetings_sanitize_announcement( $announcement )
                        : trim( wp_kses_post( $announcement ) );
                }
                // Optional per-send email subject override for the refreshed
                // card notification. Blank means the normal generated subject.
                $reschedule_notification_subject = '';
                if ( array_key_exists( 'notification_subject', $params ) ) {
                    if ( ! function_exists( 'iarf_normalize_meeting_notification_subject' ) ) {
                        $wpdb->query( 'ROLLBACK' );
                        return new WP_Error( 'notification_unavailable', __( 'The meeting notification subject could not be prepared.', 'iarf-network' ), [ 'status' => 503 ] );
                    }
                    $reschedule_notification_subject = iarf_normalize_meeting_notification_subject( $params['notification_subject'] );
                    if ( is_wp_error( $reschedule_notification_subject ) ) {
                        $wpdb->query( 'ROLLBACK' );
                        return $reschedule_notification_subject;
                    }
                }
                if ( false === $wpdb->update( $meetings_table, $meeting_update, [ 'id' => (int) $meeting->id ] ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'meeting_reopen_failed', __( 'Could not return the linked meeting to polling state.', 'iarf-network' ), [ 'status' => 500 ] );
                }
            }

            $poll_updated = $wpdb->update( $this->scheduler_table(), [
                'poll_options' => wp_json_encode( $options ),
                'status' => 'open',
                'selected_option' => '',
                'selected_start_at' => null,
                'updated_at' => current_time( 'mysql', true ),
            ], [ 'poll_id' => $poll_id ] );
            if ( false === $poll_updated ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'poll_reopen_failed', __( 'Could not reopen the scheduling poll.', 'iarf-network' ), [ 'status' => 500 ] );
            }

            if ( false === $wpdb->delete( $this->responses_table(), [ 'poll_id' => $poll_id ] ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'response_reset_failed', __( 'Could not clear the old scheduling responses.', 'iarf-network' ), [ 'status' => 500 ] );
            }

            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'transaction_failed', __( 'Could not safely reopen this scheduling poll.', 'iarf-network' ), [ 'status' => 500 ] );
            }
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( 'iarf-network: scheduling poll reschedule failed: ' . $error->getMessage() );
            return new WP_Error( 'poll_reopen_failed', __( 'Could not safely reopen this scheduling poll.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        if ( $meeting ) {
            $meetings = new IARF_Meetings_Service();
            $meeting_after = $meetings->get_meeting( (int) $meeting->group_id, (int) $meeting->id );
            if ( is_array( $meeting_after ) ) {
                $meeting_row = (object) $meeting_after;
                if ( ! empty( $meeting->calendar_event_id ) ) {
                    $calendar_result = $meetings->unpublish_calendar( (int) $meeting->group_id, (int) $meeting->id );
                    if ( is_wp_error( $calendar_result ) ) {
                        error_log( 'iarf-network: scheduling poll reschedule calendar cleanup failed: ' . $calendar_result->get_error_message() );
                    } elseif ( $calendar_was_enabled ) {
                        global $wpdb;
                        $wpdb->update( $wpdb->prefix . 'iarf_group_meetings', [ 'export_to_calendar' => 1, 'updated_at' => current_time( 'mysql', true ) ], [ 'id' => (int) $meeting->id ] );
                    }
                }
                $republish_params = [
                    'send_email_notifications' => ! empty( $params['send_notifications'] ),
                ];
                if ( '' !== $reschedule_notification_subject ) {
                    $republish_params['notification_subject'] = $reschedule_notification_subject;
                }
                if ( ! empty( $params['notification_occurrence_key'] ) ) {
                    $republish_params['notification_occurrence_key'] = sanitize_text_field( $params['notification_occurrence_key'] );
                }
                $republish = $meetings->republish_meeting_activity( (int) $meeting->group_id, (int) $meeting->id, $republish_params );
                if ( is_wp_error( $republish ) ) {
                    error_log( 'iarf-network: scheduling poll reschedule activity refresh failed: ' . $republish->get_error_message() );
                }
            }
        }

        return $this->get_scheduler_poll( $poll_id, $user_id );
    }

    public function can_retry_scheduler_poll_completion( $poll_id, $user_id = null ): bool {
        global $wpdb;
        $user_id = $user_id !== null ? (int) $user_id : get_current_user_id();
        $poll = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->scheduler_table()} WHERE poll_id = %d", (int) $poll_id ) );
        if ( ! $poll || 'called' !== (string) $poll->status || empty( $poll->meeting_id ) ) return false;
        if ( ! $this->can_manage_scheduler_poll( $poll, $user_id ) ) return false;
        if ( ! class_exists( 'IARF_Meetings_Service' ) ) return false;
        // Resolve the actual linked meeting before checking the group. This
        // rejects a stale/corrupt poll->meeting link rather than trusting the
        // scheduler poll's denormalized group id for a consequential retry.
        if ( method_exists( 'IARF_Meetings_Service', 'can_manage_calendar_source' ) ) {
            return IARF_Meetings_Service::can_manage_calendar_source(
                (int) $poll->meeting_id,
                (int) $poll->bp_group_id,
                $user_id
            );
        }
        if ( ! method_exists( 'IARF_Meetings_Service', 'can_manage_group_meetings' ) ) return false;
        $meetings = new IARF_Meetings_Service();
        return $meetings->can_manage_group_meetings( (int) $poll->bp_group_id, $user_id );
    }

    public function retry_scheduler_poll_completion( $poll_id, $effects = [], $user_id = null ) {
        global $wpdb;
        $user_id = $user_id !== null ? (int) $user_id : get_current_user_id();
        $poll = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->scheduler_table()} WHERE poll_id = %d", (int) $poll_id ) );
        if ( ! $poll ) return new WP_Error( 'poll_not_found', __( 'Poll not found.', 'iarf-network' ), [ 'status' => 404 ] );
        if ( ! $this->can_retry_scheduler_poll_completion( (int) $poll->poll_id, $user_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only managers of the linked meeting can retry its follow-up actions.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        if ( ! class_exists( 'IARF_Poll_Completion_Outbox' ) ) {
            return new WP_Error( 'completion_outbox_unavailable', __( 'The meeting follow-up service is unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        $completion = IARF_Poll_Completion_Outbox::retry_poll_effects(
            (int) $poll->poll_id,
            (int) $poll->meeting_id,
            (array) $effects
        );
        if ( is_wp_error( $completion ) ) return $completion;
        $response = $this->get_scheduler_poll( (int) $poll->poll_id, $user_id );
        if ( ! is_wp_error( $response ) ) $response->completion = $completion;
        return $response;
    }

    public function cast_vote($poll_id, $option_ids, $user_id) {
        global $wpdb, $bp;

        $poll_id = (int) $poll_id;
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) {
            return new WP_Error( 'rest_forbidden', __( 'You must be logged in to vote.', 'iarf-network' ), [ 'status' => 401 ] );
        }

        $option_ids = array_values( array_unique( array_filter(
            array_map( 'intval', (array) $option_ids ),
            static fn( $option_id ) => $option_id > 0
        ) ) );
        if ( empty( $option_ids ) ) return new WP_Error('no_selection', __( 'Select an option', 'iarf-network' ), ['status'=>400]);

        $poll = $wpdb->get_row( $wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_activity_polls WHERE id = %d", $poll_id) );
        if (!$poll) return new WP_Error('not_found', __( 'Poll not found', 'iarf-network' ), ['status'=>404]);

        // Reuse the canonical read-side visibility check before performing any
        // mutation. Authentication alone is not sufficient for a poll inside
        // a private or hidden group.
        $visibility_check = $this->get_poll_response( $poll_id, $user_id );
        if ( is_wp_error( $visibility_check ) ) return $visibility_check;

        // A poll linked to an activity (meta `iarf_poll_id`, as resolved in
        // get_poll_response()) follows the course participation rule: staff
        // analysts read course discussions but do not take part in them, so
        // they may not vote in course-discussion polls. Scheduling polls are
        // a separate system (submit_scheduler_response()) and stay untouched.
        if ( function_exists( 'iarf_user_can_participate_in_activity' ) ) {
            $activity_id = $wpdb->get_var( $wpdb->prepare("SELECT activity_id FROM {$bp->activity->table_name_meta} WHERE meta_key = 'iarf_poll_id' AND meta_value = %d LIMIT 1", $poll_id) );
            if ( $activity_id && ! iarf_user_can_participate_in_activity( (int) $activity_id, $user_id ) ) {
                return new WP_Error( 'discussion_read_only', __( 'You can read this discussion but not take part in it.', 'iarf-network' ), [ 'status' => 403 ] );
            }
        }

        if ( !$poll->is_multiple && count($option_ids) > 1 ) return new WP_Error('single_only', __( 'Only one option allowed', 'iarf-network' ), ['status'=>400]);

        $max_choices = (int)$poll->max_choices;
        if ( $poll->is_multiple && $max_choices > 0 && count($option_ids) > $max_choices ) {
            return new WP_Error('too_many_choices', sprintf( _n( 'You may select at most %d option.', 'You may select at most %d options.', $max_choices, 'iarf-network' ), $max_choices ), ['status'=>400]);
        }

        $placeholders = implode( ', ', array_fill( 0, count( $option_ids ), '%d' ) );
        $valid_option_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_activity_poll_options WHERE poll_id = %d AND id IN ({$placeholders}) ORDER BY id ASC",
            array_merge( [ $poll_id ], $option_ids )
        ) ) );
        $submitted_option_ids = $option_ids;
        sort( $submitted_option_ids, SORT_NUMERIC );
        sort( $valid_option_ids, SORT_NUMERIC );
        if ( $submitted_option_ids !== $valid_option_ids ) {
            return new WP_Error( 'invalid_selection', __( 'One or more selected options do not belong to this poll.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $is_anonymous = ! empty( $poll->is_anonymous );
        $has_voted = $is_anonymous
            ? (bool) $wpdb->get_var( $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->prefix}iarf_activity_poll_tracking WHERE poll_id = %d AND user_id = %d",
                $poll_id,
                $user_id
            ) )
            : (bool) $wpdb->get_var( $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->prefix}iarf_activity_poll_votes WHERE poll_id = %d AND user_id = %d",
                $poll_id,
                $user_id
            ) );

        if ( $has_voted ) {
            if ( $is_anonymous ) {
                return new WP_Error( 'already_voted', __( 'Anonymous ballots are final and cannot be changed.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            if ( !$poll->allow_vote_change ) {
                return new WP_Error('already_voted', __( 'You have already voted', 'iarf-network' ), ['status'=>400]);
            }
        }

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'vote_write_failed', __( 'Could not start the ballot transaction.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        $rollback = static function( $error ) use ( $wpdb ) {
            $wpdb->query( 'ROLLBACK' );
            return $error;
        };

        if ( ! $is_anonymous ) {
            // The poll row is locked before the member's ballot is read, so two
            // requests from one member cannot both count as a first vote, and a
            // change of ballot reads the previous one under the same lock.
            $locked_poll = $wpdb->get_row( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}iarf_activity_polls WHERE id = %d FOR UPDATE",
                $poll_id
            ) );
            if ( ! $locked_poll ) {
                return $rollback( new WP_Error( 'not_found', __( 'Poll not found', 'iarf-network' ), [ 'status' => 404 ] ) );
            }
            $has_voted = (bool) $wpdb->get_var( $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->prefix}iarf_activity_poll_votes WHERE poll_id = %d AND user_id = %d",
                $poll_id,
                $user_id
            ) );
            if ( $has_voted && ! $poll->allow_vote_change ) {
                return $rollback( new WP_Error( 'already_voted', __( 'You have already voted', 'iarf-network' ), [ 'status' => 400 ] ) );
            }
        }

        if ( $is_anonymous ) {
            // The participation row is deliberately separate from ballot
            // choices. Its composite primary key is also the concurrency fence
            // that prevents two anonymous ballots from the same account.
            $tracking_inserted = $wpdb->insert(
                $wpdb->prefix . 'iarf_activity_poll_tracking',
                [ 'poll_id' => $poll_id, 'user_id' => $user_id ],
                [ '%d', '%d' ]
            );
            if ( false === $tracking_inserted ) {
                $already_voted = (bool) $wpdb->get_var( $wpdb->prepare(
                    "SELECT 1 FROM {$wpdb->prefix}iarf_activity_poll_tracking WHERE poll_id = %d AND user_id = %d",
                    $poll_id,
                    $user_id
                ) );
                return $rollback( $already_voted
                    ? new WP_Error( 'already_voted', __( 'Anonymous ballots are final and cannot be changed.', 'iarf-network' ), [ 'status' => 400 ] )
                    : new WP_Error( 'vote_write_failed', __( 'Could not record your ballot.', 'iarf-network' ), [ 'status' => 500 ] )
                );
            }
        } elseif ( $has_voted ) {
            $old_option_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
                "SELECT option_id FROM {$wpdb->prefix}iarf_activity_poll_votes WHERE poll_id = %d AND user_id = %d",
                $poll_id,
                $user_id
            ) ) );
            foreach ( $old_option_ids as $old_opt_id ) {
                $updated = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}iarf_activity_poll_options SET vote_count = GREATEST(0, vote_count - 1) WHERE id = %d AND poll_id = %d",
                    $old_opt_id,
                    $poll_id
                ) );
                if ( false === $updated ) {
                    return $rollback( new WP_Error( 'vote_write_failed', __( 'Could not update your previous ballot.', 'iarf-network' ), [ 'status' => 500 ] ) );
                }
            }
            if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_activity_poll_votes', [ 'poll_id' => $poll_id, 'user_id' => $user_id ], [ '%d', '%d' ] ) ) {
                return $rollback( new WP_Error( 'vote_write_failed', __( 'Could not replace your previous ballot.', 'iarf-network' ), [ 'status' => 500 ] ) );
            }
        }

        foreach ( $option_ids as $opt_id ) {
            $updated = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->prefix}iarf_activity_poll_options SET vote_count = vote_count + 1 WHERE id = %d AND poll_id = %d",
                $opt_id,
                $poll_id
            ) );
            if ( 1 !== $updated ) {
                return $rollback( new WP_Error( 'vote_write_failed', __( 'Could not update the poll result.', 'iarf-network' ), [ 'status' => 500 ] ) );
            }

            $vote_inserted = $wpdb->insert(
                $wpdb->prefix . 'iarf_activity_poll_votes',
                [
                    'poll_id' => $poll_id,
                    'option_id' => $opt_id,
                    'user_id' => $is_anonymous ? 0 : $user_id,
                    'voted_at' => gmdate( 'Y-m-d H:i:s' ),
                ],
                [ '%d', '%d', '%d', '%s' ]
            );
            if ( false === $vote_inserted ) {
                return $rollback( new WP_Error( 'vote_write_failed', __( 'Could not record your ballot.', 'iarf-network' ), [ 'status' => 500 ] ) );
            }
        }

        if ( false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'vote_write_failed', __( 'Could not finalize your ballot.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        return $this->get_poll_response( $poll_id, $user_id );
    }

    public function get_poll_response( $poll_id, $user_id ) {
        global $wpdb, $bp;
        $poll = $wpdb->get_row( $wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_activity_polls WHERE id = %d", $poll_id) );
        if (!$poll) return null;

        $activity_id = $wpdb->get_var( $wpdb->prepare("SELECT activity_id FROM {$bp->activity->table_name_meta} WHERE meta_key = 'iarf_poll_id' AND meta_value = %d LIMIT 1", $poll_id) );

        if ( $activity_id ) {
            $activity = new BP_Activity_Activity( $activity_id );
            if ( empty( $activity->id ) ) {
                // A poll whose linked activity cannot be resolved must not
                // leak through the poll endpoint. Orphan cleanup on activity
                // deletion normally prevents this; deny conservatively.
                return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view this poll.', 'iarf-network' ), [ 'status' => 403 ] );
            }
            if ( function_exists( 'iarf_user_can_view_activity' ) ) {
                // Canonical visibility: public polls stay open, while private
                // and hidden groups honor members, mods, admins, site admins,
                // meeting participants, course enrollment, and invited topic
                // guests for the owning topic only. Outsiders, revoked grants,
                // and cross-topic readers are denied here, which also gates
                // cast_vote through its visibility check.
                if ( ! iarf_user_can_view_activity( $activity, $user_id ) ) {
                    return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view this poll.', 'iarf-network' ), [ 'status' => 403 ] );
                }
            } elseif ( $activity->component === 'groups' && $activity->item_id ) {
                $group_id = (int) $activity->item_id;
                $group = groups_get_group( [ 'group_id' => $group_id ] );
                if ( $group && (string) $group->status !== 'public' ) {
                    $is_mod = function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id );
                    if ( ! $user_id || ( ! groups_is_user_member( $user_id, $group_id ) && ! groups_is_user_admin( $user_id, $group_id ) && ! $is_mod && ! is_super_admin( $user_id ) ) ) {
                        return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view this poll.', 'iarf-network' ), [ 'status' => 403 ] );
                    }
                }
            }
        }

        $options = $wpdb->get_results( $wpdb->prepare("SELECT id, text, vote_count FROM {$wpdb->prefix}iarf_activity_poll_options WHERE poll_id = %d ORDER BY sort_order ASC", $poll_id) );

        $has_voted = false;
        $user_votes = [];

        if ( $user_id ) {
            if ( $poll->is_anonymous ) {
                $has_voted = (bool) $wpdb->get_var( $wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}iarf_activity_poll_tracking WHERE poll_id = %d AND user_id = %d", $poll_id, $user_id) );
            } else {
                $votes = $wpdb->get_col( $wpdb->prepare("SELECT option_id FROM {$wpdb->prefix}iarf_activity_poll_votes WHERE poll_id = %d AND user_id = %d", $poll_id, $user_id) );
                if ( !empty($votes) ) {
                    $has_voted = true;
                    $user_votes = array_map('intval', $votes);
                }
            }
        }

        $may_see_voters = $this->may_see_voters( $user_id );
        $selection_count = 0;
        foreach ($options as $opt) {
            $selection_count += (int)$opt->vote_count;
            $opt->voters = [];
            if ( $may_see_voters && !$poll->is_anonymous ) {
                $voter_ids = $wpdb->get_col( $wpdb->prepare("SELECT user_id FROM {$wpdb->prefix}iarf_activity_poll_votes WHERE option_id = %d ORDER BY voted_at DESC LIMIT 5", $opt->id) );
                foreach($voter_ids as $vid) {
                    if($vid == 0) continue;
                    $opt->voters[] = ['id' => $vid, 'avatar' => get_avatar_url($vid, ['size' => 24]), 'name' => bp_core_get_user_displayname($vid)];
                }
            }
        }

        $respondent_count = $poll->is_anonymous
            ? (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_activity_poll_tracking WHERE poll_id = %d",
                $poll_id
            ) )
            : (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}iarf_activity_poll_votes WHERE poll_id = %d AND user_id > 0",
                $poll_id
            ) );

        return [
            'id' => (int)$poll->id, 'question' => $poll->question, 'is_anonymous' => (bool)$poll->is_anonymous,
            'is_multiple' => (bool)$poll->is_multiple, 'max_choices' => (int)$poll->max_choices,
            'allow_vote_change' => !$poll->is_anonymous && (bool)$poll->allow_vote_change,
            // total_votes is retained as a compatibility alias for selection_count.
            'total_votes' => $selection_count,
            'selection_count' => $selection_count,
            'respondent_count' => $respondent_count,
            'has_voted' => $has_voted,
            // Anonymous ballots intentionally never reconstruct a voter's choices.
            'user_selection' => $poll->is_anonymous ? [] : $user_votes,
            'options' => $options
        ];
    }

    private function hydrate_scheduler_poll_row( $poll, $include_responses = false, $user_id = 0, $participant_key = '', $invite_only = false ) {
        global $wpdb;
        $poll->poll_id = (int) $poll->poll_id;
        $poll->id = $poll->poll_id;
        $poll->bp_group_id = (int) $poll->bp_group_id;
        $poll->meeting_id = (int) $poll->meeting_id;
        $poll->activity_id = function_exists( 'iarf_find_resource_activity_id' )
            ? iarf_find_resource_activity_id( 'new_scheduling_poll', $poll->poll_id )
            : 0;
        $poll->poll_options = $this->decode_json_array( $poll->poll_options );
        $poll->settings = $this->decode_json_object( $poll->settings );
        $poll->options_revision = $this->scheduler_options_revision( $poll );
        $poll->response_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->responses_table()} WHERE poll_id = %d", $poll->poll_id ) );
        $poll->guest_link = ( ! empty( $poll->token ) && empty( $poll->settings['require_login'] ) )
            ? home_url( '/network/poll/' . self::guest_slug_for_title( $poll->title ) . '/' . $poll->token )
            : '';
        if (
            'called' === (string) ( $poll->status ?? '' )
            && ! empty( $poll->meeting_id )
            && class_exists( 'IARF_Poll_Completion_Outbox' )
            && method_exists( 'IARF_Poll_Completion_Outbox', 'completion_projection' )
        ) {
            $poll->completion = IARF_Poll_Completion_Outbox::completion_projection(
                (int) $poll->poll_id,
                // Viewing scheduler-poll controls alone is insufficient: a
                // retry can also affect the linked group meeting. Keep the
                // projection's retry affordance aligned with the route's
                // linked-meeting manager authorization.
                $this->can_retry_scheduler_poll_completion( (int) $poll->poll_id, (int) $user_id )
            );
        }

        if ( $include_responses ) {
            if ( $invite_only ) {
                // An exact meeting invitation is deliberately narrower than
                // group access. Retain the poll definition and the actor's
                // own editable response, but do not disclose other invitees,
                // their selections, or even a participant aggregate.
                $current_response = $this->find_current_scheduler_response( $poll->poll_id, $user_id, $participant_key );
                $poll->responses = $current_response ? [ $current_response ] : [];
                $poll->current_user_response = $current_response;
                unset( $poll->response_count );
                return $poll;
            }
            $responses = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$this->responses_table()} WHERE poll_id = %d ORDER BY created_at ASC",
                $poll->poll_id
            ) );
            $may_see_voters = $this->may_see_voters( $user_id );
            $poll->responses = array_map( function( $response ) use ( $may_see_voters ) {
                $row = [ 'response_id' => (int) $response->response_id ];
                if ( $may_see_voters ) {
                    $row['user_id'] = (int) $response->user_id;
                    $row['participant_name'] = $response->participant_name;
                }
                $row['selected_options'] = $this->decode_json_array( $response->selected_options );
                $row['none_available'] = empty( $row['selected_options'] );
                $row['created_at'] = $response->created_at;
                return $row;
            }, (array) $responses );
            $poll->current_user_response = $this->find_current_scheduler_response( $poll->poll_id, $user_id, $participant_key );
        }

        return $poll;
    }

    /** Names, ids and pictures of voters go only to an approved account; fails closed without the check. */
    private function may_see_voters( $user_id ) {
        return function_exists( 'iarf_user_is_approved' ) && iarf_user_is_approved( (int) $user_id );
    }

    private function redact_scheduler_poll_guest_access( $poll, $user_id ) {
        if ( ! $this->can_manage_scheduler_poll( $poll, (int) $user_id ) ) {
            unset( $poll->token, $poll->guest_link );
        }
        return $poll;
    }

    private function normalize_scheduler_options( $options, $timezone ) {
        $normalized = [];
        foreach ( (array) $options as $option ) {
            $raw = is_array( $option ) ? ( $option['value'] ?? $option['label'] ?? $option['start_at'] ?? '' ) : $option;
            $raw = trim( sanitize_text_field( (string) $raw ) );
            if ( $raw === '' ) continue;

            $start_at = '';
            $date_only = false;
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
                $date_only = true;
            } elseif ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $raw, $matches ) ) {
                try {
                    $dt = new DateTime( $matches[1] . ' ' . $matches[2], new DateTimeZone( $timezone ?: 'UTC' ) );
                    $dt->setTimezone( new DateTimeZone( 'UTC' ) );
                    $start_at = $dt->format( 'c' );
                    $raw = $matches[1] . ' ' . $matches[2];
                } catch ( Exception $e ) {
                    continue;
                }
            } else {
                continue;
            }

            $normalized[] = [
                'value' => $raw,
                'label' => $raw,
                'start_at' => $start_at,
                'timezone' => $timezone,
                'date_only' => $date_only,
            ];
        }
        return $normalized;
    }

    private function find_scheduler_option( $poll, $option_value ) {
        $option_value = sanitize_text_field( (string) $option_value );
        foreach ( $this->decode_json_array( $poll->poll_options ) as $option ) {
            if ( ( $option['value'] ?? '' ) === $option_value || ( $option['start_at'] ?? '' ) === $option_value ) return $option;
        }
        return null;
    }

    private function find_current_scheduler_response( $poll_id, $user_id, $participant_key ) {
        global $wpdb;
        $key = $user_id ? 'user:' . (int) $user_id : ( $participant_key ? 'guest:' . sanitize_text_field( $participant_key ) : '' );
        if ( ! $key ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->responses_table()} WHERE poll_id = %d AND participant_key = %s LIMIT 1",
            (int) $poll_id,
            $key
        ) );
        if ( ! $row ) return null;
        return [
            'response_id' => (int) $row->response_id,
            'participant_name' => $row->participant_name,
            'selected_options' => $this->decode_json_array( $row->selected_options ),
            'none_available' => empty( $this->decode_json_array( $row->selected_options ) ),
        ];
    }

    private function can_create_scheduler_poll( $group_id, $user_id ) {
        if ( ! $group_id || ! $user_id ) return false;
        return groups_is_user_member( $user_id, $group_id ) || groups_is_user_admin( $user_id, $group_id ) || ( function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id ) ) || $this->is_site_admin( $user_id );
    }

    private function can_manage_scheduler_poll( $poll, $user_id ) {
        if ( ! $user_id ) return false;
        if ( $this->is_site_admin( $user_id ) || (int) $poll->created_by === (int) $user_id ) return true;
        if ( ! empty( $poll->bp_group_id ) ) {
            return groups_is_user_admin( $user_id, (int) $poll->bp_group_id ) || ( function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, (int) $poll->bp_group_id ) );
        }
        return false;
    }

    private function can_view_scheduler_poll( $poll, $user_id, $public_token = '' ) {
        $settings = $this->decode_json_object( $poll->settings );
        if ( $this->accepts_public_scheduler_poll_token( $poll, $public_token ) ) return true;

        if ( ! empty( $settings['require_login'] ) && ! $user_id ) {
            return new WP_Error( 'login_required', __( 'Please log in to view this poll.', 'iarf-network' ), [ 'status' => 401 ] );
        }

        if ( $this->can_manage_scheduler_poll( $poll, $user_id ) ) return true;

        if (
            ! empty( $poll->meeting_id )
            && $user_id
            && $this->is_exact_linked_meeting_participant( $poll, $user_id )
        ) {
            return true;
        }

        if ( ! $this->has_group_scheduler_poll_access( $poll, $user_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view this poll.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        return true;
    }

    /** An opaque public token is a capability only after both its equality and
     * the poll's no-login contract have been validated. */
    private function accepts_public_scheduler_poll_token( $poll, $public_token ) {
        if ( ! is_string( $public_token ) || $public_token === '' ) return false;
        $settings = $this->decode_json_object( $poll->settings );
        return empty( $settings['require_login'] )
            && hash_equals( (string) $poll->token, $public_token );
    }

    /** Normal group authorization, deliberately distinct from a meeting invite. */
    private function has_group_scheduler_poll_access( $poll, $user_id ) {
        if ( empty( $poll->bp_group_id ) ) return true;
        $group_id = (int) $poll->bp_group_id;
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( ! $group || $group->status === 'public' ) return true;
        $is_mod = function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id );
        return $user_id
            && (
                groups_is_user_member( $user_id, $group_id )
                || groups_is_user_admin( $user_id, $group_id )
                || $is_mod
                || $this->is_site_admin( $user_id )
            );
    }

    private function is_invite_only_exact_linked_meeting_participant( $poll, $user_id ) {
        if ( ! $user_id || $this->can_manage_scheduler_poll( $poll, $user_id ) ) return false;
        return $this->is_exact_linked_meeting_participant( $poll, $user_id )
            && ! $this->has_group_scheduler_poll_access( $poll, $user_id );
    }

    private function is_exact_linked_meeting_participant( $poll, $user_id ) {
        $meeting_id = (int) ( $poll->meeting_id ?? 0 );
        $group_id = (int) ( $poll->bp_group_id ?? 0 );
        $poll_id = (int) ( $poll->poll_id ?? 0 );
        if ( $meeting_id <= 0 || $group_id <= 0 || $poll_id <= 0 || $user_id <= 0 || ! class_exists( 'IARF_Meetings_Service' ) ) {
            return false;
        }
        $meetings = new IARF_Meetings_Service();
        $meeting = $meetings->get_meeting( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) || (int) ( $meeting['scheduling_poll_id'] ?? 0 ) !== $poll_id ) {
            return false;
        }
        return $meetings->can_view_meeting( $group_id, $meeting_id, (int) $user_id )
            && function_exists( 'iarf_meetings_user_is_participant' )
            && iarf_meetings_user_is_participant( (int) $user_id, $meeting_id, $group_id );
    }

    private function is_site_admin( $user_id ) {
        if ( function_exists( 'iarf_topic_access_is_site_admin' ) ) {
            return iarf_topic_access_is_site_admin( (int) $user_id );
        }
        return function_exists( 'is_super_admin' ) && is_super_admin( (int) $user_id );
    }

    private function scheduler_option_signature( $option ) {
        $start_at = (string) ( $option['start_at'] ?? '' );
        if ( '' !== $start_at ) {
            try {
                $date = new DateTime( $start_at, new DateTimeZone( 'UTC' ) );
                $date->setTimezone( new DateTimeZone( 'UTC' ) );
                $fraction = $date->format( 'u' );
                $start_at = $date->format( 'Y-m-d\TH:i:s' )
                    . ( '000000' === $fraction ? '' : '.' . rtrim( $fraction, '0' ) )
                    . 'Z';
            } catch ( Throwable $error ) {
                // Retain unsupported historical spellings as distinct values.
            }
        }

        return wp_json_encode( [
            'value' => (string) ( $option['value'] ?? '' ),
            'start_at' => $start_at,
            'timezone' => (string) ( $option['timezone'] ?? '' ),
            'date_only' => (bool) ( $option['date_only'] ?? false ),
        ] );
    }

    private function scheduler_option_signatures( $options ) {
        return array_map( function( $option ) {
            return $this->scheduler_option_signature( (array) $option );
        }, (array) $options );
    }

    private function scheduler_options_revision( $poll ) {
        $options = $poll->poll_options ?? [];
        if ( ! is_array( $options ) ) {
            $options = is_string( $options ) ? $this->decode_json_array( $options ) : [];
        }
        return hash( 'sha256', (string) wp_json_encode( [
            (string) ( $poll->timezone ?? '' ),
            $this->scheduler_option_signatures( $options ),
        ] ) );
    }

    private function update_scheduler_poll_locked( $poll, $params, $user_id ) {
        global $wpdb;
        if ( ! $this->can_manage_scheduler_poll( $poll, $user_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to edit this poll.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $params = (array) $params;
        $update_data = [];
        if ( isset( $params['title'] ) ) {
            $title = sanitize_text_field( $params['title'] );
            if ( '' === $title ) return new WP_Error( 'missing_title', __( 'Poll title cannot be empty.', 'iarf-network' ), [ 'status' => 400 ] );
            $update_data['title'] = $title;
            $update_data['slug'] = self::guest_slug_for_title( $title );
        }
        if ( isset( $params['description'] ) ) {
            $update_data['description'] = wp_kses_post( $params['description'] );
        }

        $existing_settings = $this->decode_json_object( $poll->settings );
        $timezone = (string) ( $poll->timezone ?: 'UTC' );
        $timezone_changed = false;
        $duration_changed = false;
        if ( isset( $params['settings'] ) && is_array( $params['settings'] ) ) {
            $new_settings = $params['settings'];
            if ( isset( $new_settings['timezone'] ) ) {
                $timezone = sanitize_text_field( $new_settings['timezone'] );
                if ( ! iarf_is_valid_iana_timezone( $timezone ) ) {
                    return new WP_Error( 'invalid_timezone', __( 'Choose a valid IANA timezone.', 'iarf-network' ), [ 'status' => 400 ] );
                }
                $timezone_changed = $timezone !== (string) ( $poll->timezone ?? '' );
                $update_data['timezone'] = $timezone;
            }

            $old_duration = (int) ( $existing_settings['duration_minutes'] ?? 60 );
            $duration_minutes = isset( $new_settings['duration_minutes'] )
                ? max( 1, (int) $new_settings['duration_minutes'] )
                : $old_duration;
            $duration_changed = $duration_minutes !== $old_duration;
            $settings = [
                'require_login' => array_key_exists( 'require_login', $new_settings ) ? (bool) $new_settings['require_login'] : ( $existing_settings['require_login'] ?? true ),
                'allow_vote_editing' => array_key_exists( 'allow_vote_editing', $new_settings ) ? (bool) $new_settings['allow_vote_editing'] : ( $existing_settings['allow_vote_editing'] ?? true ),
                'timezone' => $timezone,
                'duration_minutes' => $duration_minutes,
            ];
            $update_data['settings'] = wp_json_encode( $settings );
        }

        $old_options = $this->decode_json_array( $poll->poll_options );
        $options = $old_options;
        $explicit_options = isset( $params['poll_options'] );
        if ( $explicit_options ) {
            $options = $this->normalize_scheduler_options( $params['poll_options'], $timezone );
            if ( empty( $options ) ) return new WP_Error( 'missing_options', __( 'At least one date option is required.', 'iarf-network' ), [ 'status' => 400 ] );
        } elseif ( $timezone_changed ) {
            $options = $this->normalize_scheduler_options( $old_options, $timezone );
            if ( empty( $options ) ) return new WP_Error( 'missing_options', __( 'At least one date option is required.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $old_signatures = $this->scheduler_option_signatures( $old_options );
        $new_signatures = $this->scheduler_option_signatures( $options );
        $slot_definitions_changed = $old_signatures !== $new_signatures;
        $finalized = 'open' !== (string) $poll->status;
        if ( $finalized && ( $timezone_changed || $duration_changed || $slot_definitions_changed ) ) {
            return new WP_Error( 'poll_finalized', __( 'This poll is finalized. Use the rescheduling flow to change its date options, timezone, or duration.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        // All validation is complete before response cleanup or writes begin.
        if ( $slot_definitions_changed ) {
            $update_data['poll_options'] = wp_json_encode( $options );
            $responses = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$this->responses_table()} WHERE poll_id = %d",
                (int) $poll->poll_id
            ) );
            if ( property_exists( $wpdb, 'last_error' ) && '' !== (string) $wpdb->last_error ) {
                return new WP_Error( 'response_cleanup_failed', __( 'Could not safely update the poll responses.', 'iarf-network' ), [ 'status' => 500 ] );
            }
            // wpdb returns null for an empty result set; that is a valid poll with no responses.
            $responses = is_array( $responses ) ? $responses : [];

            $old_by_value = [];
            foreach ( $old_options as $option ) {
                $option = (array) $option;
                $value = (string) ( $option['value'] ?? '' );
                $old_by_value[ $value ][ $this->scheduler_option_signature( $option ) ] = true;
            }
            $new_by_value = [];
            $old_signature_set = array_fill_keys( $old_signatures, true );
            foreach ( $options as $option ) {
                $option = (array) $option;
                $value = (string) ( $option['value'] ?? '' );
                $signature = $this->scheduler_option_signature( $option );
                $new_by_value[ $value ][ $signature ] = true;
            }

            foreach ( $responses as $response ) {
                $selected = $this->decode_json_array( $response->selected_options ?? null );
                if ( empty( $selected ) ) {
                    $none_still_valid = true;
                    foreach ( $new_signatures as $signature ) {
                        if ( ! isset( $old_signature_set[ $signature ] ) ) {
                            $none_still_valid = false;
                            break;
                        }
                    }
                    if ( ! $none_still_valid ) {
                        $deleted = $wpdb->delete( $this->responses_table(), [ 'response_id' => (int) $response->response_id ] );
                        if ( false === $deleted || 0 === $deleted ) {
                            return new WP_Error( 'response_cleanup_failed', __( 'Could not safely update the poll responses.', 'iarf-network' ), [ 'status' => 500 ] );
                        }
                    }
                    continue;
                }

                $filtered_selected = [];
                foreach ( $selected as $value ) {
                    $value = (string) $value;
                    if ( empty( $old_by_value[ $value ] ) || empty( $new_by_value[ $value ] ) ) continue;
                    if ( array_intersect_key( $old_by_value[ $value ], $new_by_value[ $value ] ) ) {
                        $filtered_selected[] = $value;
                    }
                }

                if ( empty( $filtered_selected ) ) {
                    $deleted = $wpdb->delete( $this->responses_table(), [ 'response_id' => (int) $response->response_id ] );
                    if ( false === $deleted || 0 === $deleted ) {
                        return new WP_Error( 'response_cleanup_failed', __( 'Could not safely update the poll responses.', 'iarf-network' ), [ 'status' => 500 ] );
                    }
                } elseif ( $filtered_selected !== $selected ) {
                    $written = $wpdb->update( $this->responses_table(), [
                        'selected_options' => wp_json_encode( $filtered_selected ),
                        'updated_at' => current_time( 'mysql', true ),
                    ], [ 'response_id' => (int) $response->response_id ] );
                    if ( false === $written || 0 === $written ) {
                        return new WP_Error( 'response_cleanup_failed', __( 'Could not safely update the poll responses.', 'iarf-network' ), [ 'status' => 500 ] );
                    }
                }
            }
        }

        if ( ! empty( $update_data ) ) {
            $update_data['updated_at'] = current_time( 'mysql', true );
            $updated = $wpdb->update( $this->scheduler_table(), $update_data, [ 'poll_id' => (int) $poll->poll_id ] );
            if ( false === $updated ) return new WP_Error( 'update_failed', __( 'Could not update poll.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        return true;
    }

    public function update_scheduler_poll( $poll_id, $params, $user_id = null ) {
        $user_id = $user_id !== null ? (int) $user_id : get_current_user_id();
        $updated = $this->with_locked_scheduler_poll(
            (int) $poll_id,
            function( $poll ) use ( $params, $user_id ) {
                return $this->update_scheduler_poll_locked( $poll, $params, $user_id );
            }
        );
        if ( is_wp_error( $updated ) ) return $updated;

        $updated_poll = $this->get_scheduler_poll( (int) $poll_id, $user_id );
        if ( ! is_wp_error( $updated_poll ) && empty( $updated_poll->meeting_id ) ) {
            $activity_result = $this->sync_scheduler_poll_activity( $updated_poll );
            if ( is_wp_error( $activity_result ) ) {
                return new WP_Error(
                    'poll_activity_sync_failed',
                    __( 'Poll changes were saved, but its activity card could not be synchronized. Reload before retrying.', 'iarf-network' ),
                    [
                        'status' => 503,
                        'retryable' => false,
                        'primary_saved' => true,
                        'poll_id' => (int) $poll_id,
                        'reconciliation_required' => true,
                        'reconciliation_stage' => 'activity',
                    ]
                );
            }
        }
        return $updated_poll;
    }

    private function decode_json_array( $value ) {
        $decoded = json_decode( $value ?: '[]', true );
        return is_array( $decoded ) ? $decoded : [];
    }

    private function decode_json_object( $value ) {
        $decoded = json_decode( $value ?: '{}', true );
        return is_array( $decoded ) ? $decoded : [];
    }
}
