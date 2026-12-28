<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/services/class-meeting-reminder-service.php';

class IARF_Meetings_Controller {
    private const IDEMPOTENCY_KEY_MIN_LENGTH = 16;
    private const IDEMPOTENCY_KEY_MAX_LENGTH = 128;
    private const IDEMPOTENCY_KEY_PATTERN = '^[A-Za-z0-9_.:-]{16,128}$';
    private $service;

    public function __construct( IARF_Meetings_Service $service ) {
        $this->service = $service;
    }

    public function register_routes() {
        $ns = 'iarf/v1';
        $meeting_create_args = self::meeting_args( true );
        $meeting_update_args = self::meeting_args( false );
        $artifact_args = self::artifact_args();
        $type_args = self::meeting_type_args();

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'list_meetings' ],
                'permission_callback' => [ $this, 'can_view' ],
                'args' => [
                    'scope' => [ 'type' => 'string', 'enum' => [ 'all', 'upcoming', 'past' ], 'default' => 'all', 'description' => 'Time window to list.' ],
                    'type_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional group-local meeting type filter.' ],
                    'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25, 'description' => 'Page size; defaults to 25 and is capped at 100. Set page to retrieve another bounded page.' ],
                    'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1, 'description' => 'One-based page number. Increase page to retrieve later results; equal meeting start times are ordered by meeting ID descending.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'List meetings for a group by time scope and type. Read this before creating or changing meetings. Results are paged in batches of 25 by default (up to 100); pass page=2, page=3, and so on to continue. X-IARF-Has-More indicates whether another page is available.',
                    'side_effects' => 'none',
                    'time_contract' => 'start_at is an RFC3339 UTC instant; timezone is the display timezone. Polling meetings have start_at=null until a poll option is called.',
                ],
            ],
            [
                'methods' => 'POST',
                'callback' => [ $this, 'create_meeting' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => $meeting_create_args,
                'iarf_mcp' => [
                    'summary' => 'Create one scheduled meeting or one meeting-owned scheduling poll. For a poll use schedule_mode=poll and provide poll.poll_options in local meeting time; do not create a standalone poll.',
                    'semantics' => 'create',
                    'patch_supported' => false,
                    'side_effects' => 'Creates the meeting; may create a linked poll, Drive folder/files, Zoom meeting, calendar event, group-feed activity, and member notifications according to the request. publish_activity=false omits the feed card and activity-based notifications.',
                    'idempotency' => 'Optional body.idempotency_key or Idempotency-Key header. Reuse one key only for an identical create request; successful retries replay the original meeting response. A crash before response completion remains retryable-in-progress rather than running effects twice; the stable Zoom effect identity helps provider recovery, while the existing meeting/resource reconciliation remains responsible for local/Drive/poll recovery.',
                    'time_contract' => 'For schedule_mode=date, send start_at as RFC3339 UTC and timezone as the display timezone. For schedule_mode=poll, poll_options use YYYY-MM-DD HH:mm in timezone and start_at must be omitted.',
                ],
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'get_meeting' ],
                'permission_callback' => [ $this, 'can_view' ],
                'iarf_mcp' => [
                    'summary' => 'Read the complete meeting, including poll linkage, notification flags, storage, Zoom/calendar state, and artifacts.',
                    'side_effects' => 'none',
                    'time_contract' => 'start_at is RFC3339 UTC; timezone controls display only.',
                ],
            ],
            [
                'methods' => [ 'PUT', 'PATCH', 'POST' ],
                'callback' => [ $this, 'update_meeting' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => $meeting_update_args,
                'iarf_mcp' => [
                    'summary' => 'Partially update meeting details and integration settings. Read the meeting first and send only intended changes.',
                    'semantics' => 'merge',
                    'patch_supported' => true,
                    'side_effects' => 'May update Zoom/calendar/activity data. send_schedule_notification=true can notify members after a schedule change.',
                    'time_contract' => 'start_at is RFC3339 UTC; round-trip the stored value unchanged when preserving the scheduled instant.',
                ],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [ $this, 'delete_meeting' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'iarf_mcp' => [
                    'summary' => 'Delete a meeting after reading and confirming its numeric ID.',
                    'side_effects' => 'Deletes the linked poll, activity and calendar event, removes local artifacts, and moves the tracked meeting Drive folder to Trash.',
                ],
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meeting-types', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'list_types' ],
                'permission_callback' => [ $this, 'can_view' ],
                'iarf_mcp' => [ 'summary' => 'List group-local meeting types and their calendar/artifact defaults.', 'side_effects' => 'none' ],
            ],
            [
                'methods' => 'POST',
                'callback' => [ $this, 'create_type' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => $type_args,
                'iarf_mcp' => [ 'summary' => 'Create a group-local meeting type with optional calendar and shared-artifact defaults.', 'semantics' => 'create', 'patch_supported' => false ],
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meeting-types/(?P<type_id>\d+)', [
            [
                'methods' => [ 'PUT', 'PATCH', 'POST' ],
                'callback' => [ $this, 'update_type' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => $type_args,
                'iarf_mcp' => [ 'summary' => 'Partially update a group-local meeting type.', 'semantics' => 'merge', 'patch_supported' => true ],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [ $this, 'delete_type' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/participants', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'list_participants' ],
                'permission_callback' => [ $this, 'can_view_participants' ],
                'iarf_mcp' => [
                    'summary' => 'List people explicitly invited to this meeting without granting them group membership.',
                    'side_effects' => 'none',
                ],
            ],
            [
                'methods' => [ 'PUT', 'POST' ],
                'callback' => [ $this, 'replace_participants' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => [
                    'user_ids' => [
                        'type' => 'array',
                        'required' => true,
                        'items' => [ 'type' => 'integer', 'minimum' => 1 ],
                    ],
                    'notification_audience' => [ 'type' => 'string', 'enum' => [ 'group', 'selected' ] ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Replace the meeting-specific participant set. Read current participants first, then send the complete intended user_ids list.',
                    'semantics' => 'replace',
                    'patch_supported' => false,
                    'replacement_fields' => [ 'user_ids' ],
                    'side_effects' => 'Adds or removes meeting-only access, activity subscription and invitation notifications. It does not change group membership.',
                ],
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/artifacts', [
            'methods' => 'POST',
            'callback' => [ $this, 'create_artifact' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args' => $artifact_args,
            'iarf_mcp' => [
                'summary' => 'Add meeting material. To link an existing Drive file in place, send gdrive_file_id with link_existing=true; this creates neither a copy nor a shortcut and needs no meeting Drive folder.',
                'semantics' => 'create',
                'patch_supported' => false,
                'side_effects' => 'May create a Google file, Drive copy, or Drive shortcut. link_existing=true only stores a reference. Calendar content is resynced when already published.',
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/artifacts/upload', [
            'methods' => 'POST',
            'callback' => [ $this, 'upload_artifact' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args' => [
                'title' => [ 'type' => 'string', 'description' => 'Display title; defaults to the uploaded file name when blank.' ],
                'shared_with_calendar' => [ 'type' => 'boolean', 'sanitize_callback' => 'rest_sanitize_boolean', 'description' => 'Include the artifact link in calendar output. Without it, the meeting type decides by the kind of document.' ],
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/artifacts/(?P<artifact_id>\d+)', [
            [
                'methods' => [ 'PUT', 'PATCH', 'POST' ],
                'callback' => [ $this, 'update_artifact' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => [
                    'title' => [ 'type' => 'string', 'description' => 'Display title.' ],
                    'kind' => [ 'type' => 'string', 'enum' => [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ] ],
                    'shared_with_calendar' => [ 'type' => 'boolean', 'sanitize_callback' => 'rest_sanitize_boolean' ],
                    'sort_order' => [ 'type' => 'integer' ],
                ],
                'iarf_mcp' => [ 'summary' => 'Partially update artifact metadata; this does not replace the underlying file.', 'semantics' => 'merge', 'patch_supported' => true ],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [ $this, 'delete_artifact' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'iarf_mcp' => [ 'summary' => 'Remove an artifact record after reading the meeting. Linked external/Drive originals are not deleted.', 'side_effects' => 'Deletes private local artifact bytes; does not delete existing Drive files linked with link_existing=true.' ],
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/artifacts/(?P<artifact_id>\d+)/download', [
            'methods' => 'GET',
            'callback' => [ $this, 'download_artifact' ],
            'permission_callback' => [ $this, 'can_view' ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/artifacts/(?P<artifact_id>\d+)/preview/(?P<profile>[a-z0-9_-]+)', [
            'methods' => 'GET',
            'callback' => [ $this, 'preview_artifact' ],
            'permission_callback' => [ $this, 'can_view' ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/calendar', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'publish_calendar' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => self::calendar_args(),
                'iarf_mcp' => [ 'summary' => 'Publish the scheduled meeting to the Network calendar.', 'semantics' => 'create', 'side_effects' => 'Creates a calendar event and can expose the Zoom link and selected artifacts to the configured audience.' ],
            ],
            [
                'methods' => 'PUT',
                'callback' => [ $this, 'sync_calendar' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'iarf_mcp' => [ 'summary' => 'Synchronize an already published calendar event from current meeting state.', 'semantics' => 'sync', 'side_effects' => 'Updates the existing calendar event.' ],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [ $this, 'unpublish_calendar' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/activity', [
            'methods' => 'POST',
            'callback' => [ $this, 'republish_activity' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args' => [
                'send_email_notifications' => [ 'type' => 'boolean', 'default' => false, 'description' => 'Allow the meeting email workflow while republishing; default false.' ],
                'disable_email_notifications' => [ 'type' => 'boolean', 'description' => 'Legacy inverse alias.' ],
                'notification_occurrence_key' => [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]*$', 'description' => 'Stable per-click key for a republish email occurrence; retries must reuse it.' ],
                'notification_subject' => [ 'type' => 'string', 'maxLength' => 160, 'description' => 'Optional plain-text email subject override for this republish send. Blank uses the normal generated subject; it never changes the meeting title.' ],
            ],
            'iarf_mcp' => [
                'summary' => 'Refresh or republish the meeting activity card. Email is suppressed unless send_email_notifications=true; clients retrying email delivery should reuse notification_occurrence_key.',
                'semantics' => 'upsert',
                'side_effects' => 'Bumps or creates the group-feed activity card and may notify members when explicitly enabled.',
            ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings-gdrive-search', [
            'methods' => 'GET',
            'callback' => [ $this, 'gdrive_search' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args' => [ 'q' => [ 'type' => 'string', 'required' => true, 'minLength' => 1, 'description' => 'Drive file name search text.' ] ],
            'iarf_mcp' => [ 'summary' => 'Search selectable Google Drive files for meeting artifacts; folder results are excluded.', 'side_effects' => 'none' ],
        ] );

        register_rest_route( $ns, '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/ics', [
            'methods' => 'GET',
            'callback' => [ $this, 'download_ics' ],
            'permission_callback' => [ $this, 'can_view_ics' ],
        ] );
    }

    private static function meeting_args( $creating ) {
        $args = [
            'title' => [ 'type' => 'string', 'minLength' => 1, 'description' => 'Meeting title.' ],
            'description' => [ 'type' => 'string', 'description' => 'Meeting description; safe HTML is accepted.' ],
            'announcement' => [ 'type' => 'string', 'maxLength' => 5000, 'description' => 'Optional mutable post text shown above the meeting card and in meeting notifications; safe HTML is accepted.' ],
            'type_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional group-local meeting type ID.' ],
            'start_at' => [ 'type' => 'string', 'description' => 'Scheduled RFC3339 UTC instant. Omit when creating a scheduling poll.' ],
            'timezone' => [ 'type' => 'string', 'description' => 'IANA display timezone, also used to interpret scheduling-poll option text.' ],
            'duration_minutes' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 60 ],
            'storage_provider' => [ 'type' => 'string', 'enum' => [ 'gdrive', 'local' ], 'description' => 'Meeting-owned artifact storage. Existing Drive links do not depend on this setting.' ],
            'gdrive_parent_id' => [ 'type' => 'string', 'description' => 'Optional configured Drive parent folder for a new meeting folder.' ],
            'generate_zoom' => [ 'type' => 'boolean', 'description' => 'Create Zoom for a future scheduled time. Keep false for an uncalled scheduling poll.' ],
            'zoom_join_url' => [ 'type' => 'string', 'description' => 'Manual Zoom or video-conference join URL.' ],
            'zoom_passcode' => [ 'type' => 'string' ],
            'export_to_calendar' => [ 'type' => 'boolean', 'description' => 'Publish/sync the meeting to the Network calendar when it has a scheduled time.' ],
            'calendar_audience' => [ 'type' => 'string', 'enum' => [ 'network_members', 'public' ] ],
            'share_zoom_with_calendar' => [ 'type' => 'boolean' ],
            'calendar_category_id' => [ 'type' => 'integer', 'minimum' => 0 ],
            'notify_all' => [ 'type' => 'boolean', 'description' => 'Mark the meeting activity as a force-notify-all post. Use only when explicitly requested.' ],
            'reminders' => IARF_Meeting_Reminder_Service::schema(),
            'notification_subject' => [ 'type' => 'string', 'maxLength' => 160, 'description' => 'Optional plain-text email subject override for a meeting notification send. Blank uses the normal generated subject; it never changes the meeting title. On update it applies only together with send_schedule_notification.' ],
        ];

        if ( $creating ) {
            $args['title']['required'] = true;
            $args['idempotency_key'] = [
                'type' => 'string',
                'minLength' => self::IDEMPOTENCY_KEY_MIN_LENGTH,
                'maxLength' => self::IDEMPOTENCY_KEY_MAX_LENGTH,
                'pattern' => self::IDEMPOTENCY_KEY_PATTERN,
                'description' => 'Optional caller-stable retry key. The same key with the same request replays the original created meeting; changed input conflicts. May alternatively be supplied as the Idempotency-Key HTTP header.',
            ];
            $args['notification_audience'] = [ 'type' => 'string', 'enum' => [ 'group', 'selected' ] ];
            $args['schedule_mode'] = [
                'type' => 'string',
                'enum' => [ 'date', 'poll' ],
                'default' => 'date',
                'description' => 'Use poll to create the meeting and its linked scheduling poll atomically.',
            ];
            $args['create_agenda'] = [ 'type' => 'boolean', 'description' => 'Create a new Google Doc agenda in the meeting folder.' ];
            $args['publish_activity'] = [ 'type' => 'boolean', 'default' => true, 'description' => 'Publish the meeting to the group feed. Set false for silent/imported historical records.' ];
            $args['send_notifications'] = [ 'type' => 'boolean', 'default' => true, 'description' => 'Dispatch normal activity notifications across enabled channels for this meeting publication. Requires publish_activity=true; false suppresses email, push, and in-app activity delivery.' ];
            $args['send_email_notifications'] = [ 'type' => 'boolean', 'default' => true, 'description' => 'Allow email within the normal meeting notification workflow; legacy channel-specific control.' ];
            $args['disable_email_notifications'] = [ 'type' => 'boolean', 'description' => 'Legacy inverse of send_email_notifications.' ];
            $args['poll'] = [
                'type' => 'object',
                'description' => 'Required when schedule_mode=poll. The meeting service owns this poll and its activity card.',
                'properties' => [
                    'title' => [ 'type' => 'string' ],
                    'description' => [ 'type' => 'string' ],
                    'poll_options' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'description' => 'Candidate local date/times formatted YYYY-MM-DD HH:mm in settings.timezone or the meeting timezone.',
                        'items' => [ 'type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$' ],
                    ],
                    'settings' => [
                        'type' => 'object',
                        'properties' => [
                            'timezone' => [ 'type' => 'string', 'description' => 'IANA timezone used for poll_options.' ],
                            'require_login' => [ 'type' => 'boolean' ],
                            'allow_vote_editing' => [ 'type' => 'boolean' ],
                            'duration_minutes' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Normalized from the meeting duration by the service.' ],
                        ],
                    ],
                ],
            ];
            $args['participant_user_ids'] = [
                'type' => 'array',
                'description' => 'Network members invited specifically to this meeting without joining the group.',
                'items' => [ 'type' => 'integer', 'minimum' => 1 ],
            ];
            $args['artifacts'] = [
                'type' => 'array',
                'description' => 'Optional materials created or linked after the meeting record and storage are established.',
                'items' => [ 'type' => 'object', 'properties' => self::artifact_args() ],
            ];
        } else {
            $args['send_schedule_notification'] = [ 'type' => 'boolean', 'default' => false, 'description' => 'Send the meeting schedule update after applying this change.' ];
            $args['notification_occurrence_key'] = [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]*$', 'description' => 'A key made for each deliberate schedule send, such as a UUID. Retries of the same send reuse it; a later send with the same date and text needs a new key. Without it the server makes one.' ];
        }

        return $args;
    }

    private static function artifact_args() {
        return [
            'kind' => [ 'type' => 'string', 'enum' => [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ], 'default' => 'other' ],
            'title' => [ 'type' => 'string', 'description' => 'Display title; defaults to the linked Drive file name when omitted.' ],
            'shared_with_calendar' => [ 'type' => 'boolean', 'sanitize_callback' => 'rest_sanitize_boolean', 'description' => 'Include the artifact link in calendar output. Without it, the meeting type decides by the kind of document.' ],
            'gdrive_file_id' => [ 'type' => 'string', 'description' => 'Existing Drive file ID selected through meetings-gdrive-search.' ],
            'link_existing' => [ 'type' => 'boolean', 'description' => 'With gdrive_file_id, store a reference to the original file without copying it or creating a shortcut.' ],
            'create_shortcut' => [ 'type' => 'boolean', 'description' => 'With gdrive_file_id, create a shortcut inside the meeting folder.' ],
            'create_google_file' => [ 'type' => 'boolean', 'description' => 'Create a new Google Doc or Sheet inside the meeting folder.' ],
            'google_type' => [ 'type' => 'string', 'enum' => [ 'doc', 'sheet' ], 'default' => 'doc' ],
            'provider' => [ 'type' => 'string', 'enum' => [ 'gdrive', 'external' ], 'description' => 'Use external together with url. Drive mode is inferred from Drive fields.' ],
            'url' => [ 'type' => 'string', 'description' => 'External artifact URL.' ],
        ];
    }

    private static function meeting_type_args() {
        return [
            'name' => [ 'type' => 'string', 'minLength' => 1, 'description' => 'Meeting type name.' ],
            'slug' => [ 'type' => 'string', 'description' => 'Optional stable type slug.' ],
            'color' => [ 'type' => 'string', 'description' => 'CSS color value.' ],
            'description' => [ 'type' => 'string' ],
            'default_export_to_calendar' => [ 'type' => 'boolean' ],
            'default_calendar_audience' => [ 'type' => 'string', 'enum' => [ 'network_members', 'public' ] ],
            'default_calendar_category_id' => [ 'type' => [ 'integer', 'string' ], 'description' => 'Calendar category ID; an empty string clears the default.' ],
            'default_share_zoom' => [ 'type' => 'boolean' ],
            'default_shared_artifacts' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ] ] ],
            'sort_order' => [ 'type' => 'integer' ],
        ];
    }

    private static function calendar_args() {
        return [
            'calendar_audience' => [ 'type' => 'string', 'enum' => [ 'network_members', 'public' ] ],
            'share_zoom_with_calendar' => [ 'type' => 'boolean' ],
            'calendar_category_id' => [ 'type' => 'integer', 'minimum' => 0 ],
        ];
    }

    public function can_view( $request ) {
        $group_id = (int) $request['id'];
        $meeting_id = (int) ( $request['meeting_id'] ?? 0 );
        return $meeting_id > 0
            ? $this->service->can_view_meeting( $group_id, $meeting_id )
            : $this->service->can_view_group_meetings( $group_id );
    }

    /** Participant rosters remain a group-scoped view; an exact invitation
     * grants delivery of the meeting, not disclosure of every invitee. */
    public function can_view_participants( $request ) {
        return $this->service->can_view_group_meetings( (int) $request['id'] );
    }

    public function can_view_ics( $request ) {
        $token = $request->get_param( 'token' );
        if (
            ! empty( $token )
            && function_exists( 'iarf_verify_meeting_ics_token' )
            && iarf_verify_meeting_ics_token( $token, (int) $request['id'], (int) $request['meeting_id'] )
        ) {
            return true;
        }
        return $this->can_view( $request );
    }

    public function can_manage( $request ) {
        return $this->service->can_manage_group_meetings( (int) $request['id'] );
    }

    public function list_meetings( $request ) {
        $result = $this->service->list_meetings_page( (int) $request['id'], $request->get_params() );
        if ( is_wp_error( $result ) ) return rest_ensure_response( $result );

        $response = rest_ensure_response( $result['items'] );
        $response->header( 'X-IARF-Has-More', $result['has_more'] ? 'true' : 'false' );
        $response->header( 'X-IARF-Page', (string) $result['page'] );
        $response->header( 'X-IARF-Per-Page', (string) $result['per_page'] );
        return $response;
    }

    public function get_meeting( $request ) {
        return rest_ensure_response( $this->service->get_meeting( (int) $request['id'], (int) $request['meeting_id'] ) );
    }

    public function create_meeting( $request ) {
        $params = $request->get_json_params() ?: [];
        $key = IARF_Request_Idempotency_Store::key_from_request( $request, $params );
        if ( is_wp_error( $key ) ) return rest_ensure_response( $key );
        if ( $key !== '' ) $params['idempotency_key'] = $key;
        return rest_ensure_response( $this->service->create_meeting( (int) $request['id'], $params ) );
    }

    public function update_meeting( $request ) {
        return rest_ensure_response( $this->service->update_meeting( (int) $request['id'], (int) $request['meeting_id'], $request->get_json_params() ?: [] ) );
    }

    public function delete_meeting( $request ) {
        return rest_ensure_response( $this->service->delete_meeting( (int) $request['id'], (int) $request['meeting_id'] ) );
    }

    public function list_participants( $request ) {
        return rest_ensure_response( $this->service->list_participants( (int) $request['id'], (int) $request['meeting_id'] ) );
    }

    public function replace_participants( $request ) {
        $params = $request->get_json_params() ?: [];
        return rest_ensure_response( $this->service->replace_participants(
            (int) $request['id'],
            (int) $request['meeting_id'],
            $params['user_ids'] ?? [],
            true,
            $params['notification_audience'] ?? null
        ) );
    }

    public function list_types( $request ) {
        return rest_ensure_response( $this->service->list_types( (int) $request['id'] ) );
    }

    public function create_type( $request ) {
        return rest_ensure_response( $this->service->save_type( (int) $request['id'], $request->get_json_params() ?: [] ) );
    }

    public function update_type( $request ) {
        return rest_ensure_response( $this->service->save_type( (int) $request['id'], $request->get_json_params() ?: [], (int) $request['type_id'] ) );
    }

    public function delete_type( $request ) {
        return rest_ensure_response( $this->service->delete_type( (int) $request['id'], (int) $request['type_id'] ) );
    }

    public function create_artifact( $request ) {
        return rest_ensure_response( $this->service->create_artifact( (int) $request['id'], (int) $request['meeting_id'], $request->get_json_params() ?: [] ) );
    }

    public function upload_artifact( $request ) {
        return rest_ensure_response( $this->service->upload_artifact(
            (int) $request['id'],
            (int) $request['meeting_id'],
            $request->get_file_params(),
            $request->get_params()
        ) );
    }

    public function update_artifact( $request ) {
        return rest_ensure_response( $this->service->update_artifact(
            (int) $request['id'],
            (int) $request['meeting_id'],
            (int) $request['artifact_id'],
            $request->get_json_params() ?: []
        ) );
    }

    public function delete_artifact( $request ) {
        return rest_ensure_response( $this->service->delete_artifact( (int) $request['id'], (int) $request['meeting_id'], (int) $request['artifact_id'] ) );
    }

    public function download_artifact( $request ) {
        return $this->service->download_local_artifact( (int) $request['id'], (int) $request['meeting_id'], (int) $request['artifact_id'] );
    }

    public function preview_artifact( $request ) {
        return $this->service->preview_local_artifact(
            (int) $request['id'],
            (int) $request['meeting_id'],
            (int) $request['artifact_id'],
            (string) $request['profile']
        );
    }

    public function publish_calendar( $request ) {
        return rest_ensure_response( $this->service->publish_calendar( (int) $request['id'], (int) $request['meeting_id'], $request->get_json_params() ?: [] ) );
    }

    public function sync_calendar( $request ) {
        return rest_ensure_response( $this->service->sync_calendar( (int) $request['id'], (int) $request['meeting_id'] ) );
    }

    public function unpublish_calendar( $request ) {
        return rest_ensure_response( $this->service->unpublish_calendar( (int) $request['id'], (int) $request['meeting_id'] ) );
    }

    public function republish_activity( $request ) {
        return rest_ensure_response( $this->service->republish_meeting_activity( (int) $request['id'], (int) $request['meeting_id'], $request->get_json_params() ?: [] ) );
    }

    public function gdrive_search( $request ) {
        $query = $request->get_param( 'q' );
        if ( empty( $query ) ) return rest_ensure_response( [] );
        $gdrive = new IARF_GDrive_Service();
        $results = $gdrive->search_for_group( $query, (int) $request['id'] );
        if ( is_wp_error( $results ) ) {
            return new WP_Error( 'gdrive_search_unavailable', __( 'Google Drive search is unavailable right now.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        $files = array_values( array_filter( (array) $results, function( $result ) {
            return ( $result['mime'] ?? '' ) !== 'application/vnd.google-apps.folder';
        } ) );
        return rest_ensure_response( $files );
    }

    public function download_ics( $request ) {
        $group_id = (int) $request['id'];
        $meeting_id = (int) $request['meeting_id'];

        $token = (string) $request->get_param( 'token' );
        $validated_token = $token !== ''
            && function_exists( 'iarf_verify_meeting_ics_token' )
            && iarf_verify_meeting_ics_token( $token, $group_id, $meeting_id );

        $meeting = $this->service->get_meeting_for_ics( $group_id, $meeting_id, $validated_token );
        if ( is_wp_error( $meeting ) ) {
            return $meeting;
        }

        $ics = $this->service->generate_ics_file( $meeting );
        if ( is_wp_error( $ics ) ) {
            return $ics;
        }

        header( 'Content-Type: text/calendar; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="meeting-' . $meeting_id . '.ics"' );
        echo $ics;
        exit;
    }
}
