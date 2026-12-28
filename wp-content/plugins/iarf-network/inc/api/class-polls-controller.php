<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Polls_Controller {
    private $service;

    public function __construct( IARF_Polls_Service $service ) {
        $this->service = $service;
    }

    public function register_routes() {
        $ns = 'iarf/v1';

        // Group Polls (Moved from Group Controller)
        register_rest_route($ns, '/groups/(?P<id>\d+)/polls', [
            'methods' => 'GET',
            'callback' => [$this, 'get_group_polls'],
            'permission_callback' => [$this, 'check_group_access']
        ]);

        // Vote Activity Poll
        register_rest_route($ns, '/activity-polls/vote', [
            'methods' => 'POST',
            'callback' => [$this, 'cast_vote'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'poll_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'required' => true,
                    'description' => 'Activity/opinion poll ID.',
                ],
                'option_ids' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'required' => true,
                    'items' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'description' => 'Selected option IDs. Every option must belong to poll_id.',
                ],
            ],
        ]);

        // Get Activity Poll Data
        register_rest_route($ns, '/activity-polls/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_data'],
            'permission_callback' => '__return_true'
        ]);

        register_rest_route('iarf-polls/v1', '/polls', [
            'methods' => 'POST',
            'callback' => [$this, 'create_scheduler_poll'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'title' => [ 'type' => 'string', 'required' => true ],
                'description' => [ 'type' => 'string' ],
                'bp_group_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                'poll_options' => [ 'type' => 'array', 'required' => true ],
                'settings' => [ 'type' => 'object' ],
                'publish_activity' => [ 'type' => 'boolean' ],
            ],
        ]);

        register_rest_route('iarf-polls/v1', '/polls/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_scheduler_poll'],
                'permission_callback' => '__return_true'
            ],
            [
                'methods' => ['PUT', 'PATCH'],
                'callback' => [$this, 'update_scheduler_poll'],
                'permission_callback' => function() { return is_user_logged_in(); }
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'delete_scheduler_poll'],
                'permission_callback' => function() { return is_user_logged_in(); }
            ],
        ]);

        register_rest_route('iarf-polls/v1', '/polls/(?P<id>\d+)/responses', [
            'methods' => 'POST',
            'callback' => [$this, 'submit_scheduler_response'],
            'permission_callback' => '__return_true',
            'args' => $this->scheduler_response_args(),
        ]);

        register_rest_route('iarf-polls/v1', '/polls/(?P<id>\d+)/responses/(?P<response_id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'delete_scheduler_response'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route('iarf-polls/v1', '/polls/(?P<id>\d+)/call-date', [
            'methods' => 'POST',
            'callback' => [$this, 'call_scheduler_poll_date'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'option_value' => [
                    'type' => 'string',
                    'required' => true,
                    'description' => 'Exact option value from the scheduling poll to call.',
                ],
                'generate_zoom' => [
                    'type' => 'boolean',
                    'required' => false,
                    'description' => 'When true, queue Zoom creation for the newly scheduled linked meeting.',
                ],
                'send_schedule_notification' => [
                    'type' => 'boolean',
                    'required' => false,
                    'description' => 'When true, queue one meeting-scheduled notification occurrence after the date is committed. This is explicit; omission means no schedule notification.',
                ],
                'announcement' => [
                    'type' => 'string',
                    'required' => false,
                    'maxLength' => defined( 'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH' ) ? IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH : 5000,
                    'description' => 'Optional announcement/post text to save on the linked meeting before its scheduled activity and notification payloads are produced.',
                ],
                'notification_subject' => [
                    'type' => 'string',
                    'required' => false,
                    'maxLength' => defined( 'IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH' ) ? IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH : 160,
                    'description' => 'Optional plain-text email subject override for the scheduled-meeting notification. Blank uses the normal generated subject; it never changes the meeting title.',
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'Call a scheduling-poll option. For a meeting-owned poll this atomically schedules the linked meeting and captures the announcement before durable follow-up effects run.',
                'semantics' => 'state_transition',
                'patch_supported' => false,
                'side_effects' => 'Always queues the scheduled meeting activity update. generate_zoom=true queues Zoom creation. send_schedule_notification=true queues exactly one meeting-scheduled notification occurrence. announcement is saved before those follow-ups are snapshotted.',
                'workflow' => 'Read the poll first; POST option_value plus announcement/generate_zoom/send_schedule_notification in this single call; then inspect completion.effects in the returned poll until requested effects succeed or become retryable. Do not republish the meeting merely to obtain the scheduling email: republish + email is a separate reminder occurrence.',
                'time_contract' => 'option_value must exactly match a poll option. Meeting-owned poll options represent the configured poll timezone and are persisted as the linked meeting UTC start instant.',
            ],
        ]);

        register_rest_route('iarf-polls/v1', '/polls/(?P<id>\d+)/reschedule', [
            'methods' => 'POST',
            'callback' => [$this, 'reschedule_scheduler_poll'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'poll_options' => [
                    'type' => 'array',
                    'required' => true,
                    'minItems' => 1,
                    'description' => 'Replacement local date/time options for the reopened scheduling poll.',
                ],
                'announcement' => [
                    'type' => 'string',
                    'required' => false,
                    'maxLength' => defined( 'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH' ) ? IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH : 5000,
                    'description' => 'Optional replacement announcement/post text for the linked meeting card.',
                ],
                'notification_subject' => [
                    'type' => 'string',
                    'required' => false,
                    'maxLength' => defined( 'IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH' ) ? IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH : 160,
                    'description' => 'Optional plain-text email subject override for the reopened-poll notification. Blank uses the normal generated subject; it never changes the meeting title.',
                ],
                'send_notifications' => [
                    'type' => 'boolean',
                    'required' => false,
                    'default' => false,
                    'description' => 'When true, send a fresh member notification occurrence after the card is refreshed.',
                ],
                'notification_occurrence_key' => [
                    'type' => 'string',
                    'required' => false,
                    'minLength' => 16,
                    'maxLength' => 128,
                    'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]*$',
                    'description' => 'Stable per-click key for retry-safe member notifications; retries should reuse it.',
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'Reopen a called scheduling poll with replacement options. Existing availability responses are cleared. A linked meeting returns to polling state while retaining its meeting record, files and video-call linkage.',
                'semantics' => 'state_transition',
                'patch_supported' => false,
                'side_effects' => 'Replaces poll options, clears old responses and the called winner, clears the linked meeting start time, refreshes and bumps its existing group-feed card, removes any published calendar occurrence while preserving calendar settings, and optionally sends a fresh member notification.',
                'workflow' => 'Read the called poll first. POST the complete replacement poll_options. For a linked meeting, optionally include announcement and send_notifications; use notification_occurrence_key for retry-safe notification delivery.',
                'time_contract' => 'poll_options are interpreted in the poll timezone. Calling a later winner will update an existing auto-created Zoom meeting rather than orphaning it.',
            ],
        ]);

        register_rest_route('iarf-polls/v1', '/polls/(?P<id>\d+)/completion/retry', [
            'methods' => 'POST',
            'callback' => [$this, 'retry_scheduler_poll_completion'],
            // This is deliberately object-authorized rather than another
            // account-only route: retrying can affect a linked group meeting.
            'permission_callback' => [$this, 'can_retry_scheduler_poll_completion'],
            'args' => [
                'effects' => [
                    'type' => 'array',
                    'required' => false,
                    'items' => [
                        'type' => 'string',
                        'enum' => IARF_Poll_Completion_Outbox::EFFECTS,
                    ],
                ],
            ],
        ]);

        register_rest_route('iarf-polls/v1', '/public/(?P<slug>[a-zA-Z0-9_-]+)/(?P<token>[a-zA-Z0-9]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_public_scheduler_poll'],
            'permission_callback' => '__return_true'
        ]);

        register_rest_route('iarf-polls/v1', '/public/(?P<slug>[a-zA-Z0-9_-]+)/(?P<token>[a-zA-Z0-9]+)/responses', [
            'methods' => 'POST',
            'callback' => [$this, 'submit_public_scheduler_response'],
            'permission_callback' => '__return_true',
            'args' => $this->scheduler_response_args(),
        ]);
    }

    private function scheduler_response_args() {
        return [
            'participant_name' => [ 'type' => 'string' ],
            'participant_key' => [ 'type' => 'string' ],
            'selected_options' => [
                'type' => 'array',
                'items' => [ 'type' => 'string' ],
                'description' => 'Exact date option values the participant can attend. Empty only with none_available=true.',
            ],
            'none_available' => [
                'type' => 'boolean',
                'default' => false,
                'description' => 'Explicitly confirm that none of the offered dates work. Cannot include selected date options; requires expected_options_revision.',
            ],
            'expected_options_revision' => [
                'type' => 'string',
                'minLength' => 64,
                'maxLength' => 64,
                'pattern' => '^[a-f0-9]{64}$',
                'description' => 'Echo options_revision from the poll read to guard against changed dates. Required for none_available=true.',
            ],
        ];
    }

    public function get_group_polls($request) {
        return rest_ensure_response($this->service->get_group_polls((int)$request['id']));
    }

    public function check_group_access($request) {
        $group_id = (int) $request['id'];
        $group = groups_get_group([ 'group_id' => $group_id ]);
        if ( ! $group || empty( $group->id ) ) {
            return new WP_Error( 'group_not_found', __( 'Group not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        if ( iarf_viewer_can_access_group( $group ) ) return true;

        // Group moderators may also read the group's polls.
        $user_id = get_current_user_id();
        if ( $user_id && function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id ) ) {
            return true;
        }

        // The answer for a private group is the one for a missing group, so the group's existence is not revealed.
        return new WP_Error( 'group_not_found', __( 'Group not found.', 'iarf-network' ), [ 'status' => 404 ] );
    }

    public function create_scheduler_poll($request) {
        return rest_ensure_response($this->service->create_scheduler_poll($request->get_json_params() ?: [], get_current_user_id()));
    }

    public function get_scheduler_poll($request) {
        return rest_ensure_response($this->service->get_scheduler_poll((int)$request['id'], get_current_user_id(), sanitize_text_field($request->get_param('participant_key') ?: '')));
    }

    public function update_scheduler_poll($request) {
        $result = $this->service->update_scheduler_poll((int)$request['id'], $request->get_json_params() ?: [], get_current_user_id());
        if (is_wp_error($result)) {
            return $result;
        }
        return rest_ensure_response($result);
    }

    public function delete_scheduler_poll($request) {
        return rest_ensure_response($this->service->delete_scheduler_poll((int)$request['id']));
    }

    public function submit_scheduler_response($request) {
        return rest_ensure_response($this->service->submit_scheduler_response((int)$request['id'], $request->get_json_params() ?: [], get_current_user_id()));
    }

    public function delete_scheduler_response($request) {
        return rest_ensure_response($this->service->delete_scheduler_response((int)$request['id'], (int)$request['response_id']));
    }

    public function call_scheduler_poll_date($request) {
        $params = $request->get_json_params() ?: [];
        return rest_ensure_response($this->service->call_scheduler_poll_date((int)$request['id'], $params['option_value'] ?? '', $params));
    }

    public function reschedule_scheduler_poll($request) {
        $params = $request->get_json_params() ?: [];
        return rest_ensure_response($this->service->reschedule_scheduler_poll((int)$request['id'], $params, get_current_user_id()));
    }

    public function can_retry_scheduler_poll_completion($request) {
        return $this->service->can_retry_scheduler_poll_completion((int)$request['id'], get_current_user_id())
            ? true
            : new WP_Error( 'rest_forbidden', __( 'Only managers of the linked meeting can retry its follow-up actions.', 'iarf-network' ), [ 'status' => 403 ] );
    }

    public function retry_scheduler_poll_completion($request) {
        $params = $request->get_json_params() ?: [];
        return rest_ensure_response($this->service->retry_scheduler_poll_completion(
            (int)$request['id'],
            (array)($params['effects'] ?? []),
            get_current_user_id()
        ));
    }

    public function get_public_scheduler_poll($request) {
        return rest_ensure_response($this->service->get_public_scheduler_poll($request['slug'], $request['token'], sanitize_text_field($request->get_param('participant_key') ?: '')));
    }

    public function submit_public_scheduler_response($request) {
        $params = $request->get_json_params() ?: [];
        $poll = $this->service->get_public_scheduler_poll($request['slug'], $request['token'], sanitize_text_field($params['participant_key'] ?? ''));
        if (is_wp_error($poll)) return $poll;
        return rest_ensure_response($this->service->submit_scheduler_response((int)$poll->poll_id, $params, get_current_user_id(), $request['token']));
    }

    public function cast_vote($request) {
        $params = $request->get_json_params();
        return $this->service->cast_vote((int)$params['poll_id'], $params['option_ids'] ?? [], get_current_user_id());
    }

    public function get_data($request) {
        $data = $this->service->get_poll_response((int)$request['id'], get_current_user_id());
        if (is_wp_error($data) || !$data) return $data;
        return rest_ensure_response($data);
    }
}
