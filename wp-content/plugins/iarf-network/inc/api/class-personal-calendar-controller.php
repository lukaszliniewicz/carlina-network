<?php
/**
 * REST transport for the current Network user's unified calendar.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Personal_Calendar_Controller {
    private $service;
    private $personal_events;
    private $preferences;
    private $reminders;

    /**
     * Keep the existing constructor contract while allowing the private-event
     * service to be replaced by tests or an application integration.
     */
    public function __construct( IARF_Personal_Calendar_Service $service, $personal_events = null ) {
        $this->service = $service;
        if ( null === $personal_events && class_exists( 'IARF_Personal_Calendar_Event_Service' ) ) {
            $personal_events = new IARF_Personal_Calendar_Event_Service();
        }
        $this->personal_events = $personal_events;
        $this->preferences = new IARF_Personal_Calendar_Preferences_Service();
        $this->reminders = new IARF_Personal_Calendar_Reminder_Service();
        add_filter( 'rest_pre_serve_request', array( $this, 'serve_ics_response' ), 20, 4 );
    }

    public function register_routes() {
        register_rest_route( 'iarf/v1', '/members/me/calendar', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'get_calendar' ),
            'permission_callback' => array( $this, 'can_use_calendar' ),
            'args'                => array(
                'from' => array(
                    'type' => 'string',
                    'description' => 'Inclusive RFC3339 UTC range start. Defaults to 90 days ago.',
                ),
                'to' => array(
                    'type' => 'string',
                    'description' => 'Exclusive RFC3339 UTC range end. Defaults to one year ahead.',
                ),
            ),
            'iarf_mcp' => array(
                'summary' => 'Read the current actor’s unified personal calendar: member-group events and meetings, enrolled or managed LMS sessions, and saved events.',
                'side_effects' => 'none',
                'time_contract' => 'start and end are RFC3339 UTC instants, except all-day values which are YYYY-MM-DD with an exclusive end date.',
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/saved/(?P<event_id>\d+)', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'save_event' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => $this->event_id_args(),
                'iarf_mcp' => array(
                    'summary' => 'Save a viewable Network calendar event to the current actor’s personal calendar. The operation is idempotent.',
                    'semantics' => 'upsert',
                    'patch_supported' => false,
                    'side_effects' => 'Updates only the current actor’s saved-event preference.',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array( $this, 'unsave_event' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => $this->event_id_args(),
                'iarf_mcp' => array(
                    'summary' => 'Remove a saved event from the current actor’s personal calendar. The operation is idempotent.',
                    'side_effects' => 'Updates only the current actor’s saved-event preference.',
                ),
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/personal-events', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'list_personal_events' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => $this->personal_event_range_args(),
                'iarf_mcp'            => array(
                    'summary'        => 'List private personal events owned by the current actor in an optional calendar range.',
                    'semantics'      => 'actor-owned list',
                    'side_effects'   => 'none',
                    'privacy'        => 'Actor-private records. They are not Network events and are excluded from public fetches, search, activity, SEO, group/course projections, subscriber notifications, and shared/public calendar feeds.',
                    'targeting'      => 'The owner is always derived from the authenticated actor; user_id, owner_id, and arbitrary member targeting are unavailable.',
                    'response_contract' => 'Returns only the current actor’s personal events and their current revision values.',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'create_personal_event' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => $this->personal_event_args( true ),
                'iarf_mcp'            => array(
                    'summary'        => 'Create one private personal event owned only by the current actor.',
                    'semantics'      => 'create',
                    'strict_fields'  => true,
                    'idempotency'    => 'idempotency_key is required. Identical retries by the same actor replay the original event and return replayed=true; a changed payload with the same key returns 409.',
                    'concurrency'    => 'Creation does not accept a caller-supplied owner or target identity.',
                    'time_contract'  => 'When all_day=false, start and end are RFC3339 instants. When all_day=true, start and end are YYYY-MM-DD with an exclusive end date.',
                    'privacy'        => 'Actor-private and never published to Network Calendar, public REST, search, activity, SEO, group/course projections, notifications, or shared/public feeds.',
                    'targeting'      => 'The owner is derived exclusively from the authenticated actor. user_id, owner_id, owner_user_id, and arbitrary person targeting are rejected.',
                    'side_effects'   => 'Creates only the actor-owned personal-event record; no Network event, activity, subscriber notification, or public/indexable artifact is created.',
                    'response_contract' => 'Returns the created event, its revision, and replayed=false; an identical retry returns the same event with replayed=true and HTTP 200.',
                ),
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/personal-events/preview', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'preview_personal_event' ),
            'permission_callback' => array( $this, 'can_use_calendar' ),
            'args'                => $this->personal_event_args( true, true ),
            'iarf_mcp'            => array(
                'summary'        => 'Validate and preview one private personal event without persisting it.',
                'semantics'      => 'preview',
                'dry_run'        => true,
                'preview'        => 'Use iarf_preview with this exact POST path before iarf_write when validation or a rendered proposal is useful.',
                'privacy'        => 'Preview output is actor-private and is not persisted, published, indexed, emitted to activity, or sent as a notification.',
                'targeting'      => 'The preview is evaluated for the authenticated actor only; no user_id, owner_id, or arbitrary target is accepted.',
                'side_effects'   => 'none',
                'time_contract'  => 'When all_day=false, start and end are RFC3339 instants. When all_day=true, start and end are YYYY-MM-DD with an exclusive end date.',
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/personal-events/(?P<id>\d+)', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'get_personal_event' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => $this->personal_event_id_args(),
                'iarf_mcp'            => array(
                    'summary'        => 'Read one private personal event owned by the current actor.',
                    'semantics'      => 'read',
                    'side_effects'   => 'none',
                    'privacy'        => 'Actor-private; an event ID is valid only for its authenticated owner.',
                    'targeting'      => 'The actor is derived from authentication; item IDs never select another person’s event.',
                ),
            ),
            array(
                'methods'             => 'PATCH',
                'callback'            => array( $this, 'update_personal_event' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => array_merge(
                    $this->personal_event_id_args(),
                    $this->personal_event_args( false, false, true )
                ),
                'iarf_mcp'            => array(
                    'summary'        => 'Update one private personal event owned by the current actor.',
                    'semantics'      => 'patch',
                    'patch_supported' => true,
                    'strict_fields'  => true,
                    'concurrency'    => 'expected_revision is required and must match the latest actor-owned event read; stale writes return 409.',
                    'idempotency'    => 'The expected revision is the compare-and-swap guard. Read the item again after a conflict before retrying.',
                    'time_contract'  => 'When supplied, all_day=false requires RFC3339 start/end values; all_day=true requires YYYY-MM-DD start/end values with an exclusive end date.',
                    'privacy'        => 'Actor-private; updates cannot transfer ownership or create a Network/public event.',
                    'targeting'      => 'The actor is derived from authentication and cannot be replaced by user_id, owner_id, owner_user_id, or another target.',
                    'side_effects'   => 'Changes only the actor-owned personal-event record and emits no activity, subscriber notification, search, SEO, or public-feed artifact.',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array( $this, 'delete_personal_event' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => array_merge( $this->personal_event_id_args(), array(
                    'expected_revision' => array(
                        'type'        => 'integer',
                        'required'    => true,
                        'minimum'     => 1,
                        'description' => 'Revision returned by the latest read of this actor-owned personal event.',
                    ),
                ) ),
                'iarf_mcp'            => array(
                    'summary'        => 'Delete one private personal event owned by the current actor.',
                    'semantics'      => 'delete',
                    'concurrency'    => 'expected_revision is required and must match the latest actor-owned event read; stale deletes return 409.',
                    'idempotency'    => 'Deletion is compare-and-swap guarded. Read the item again after a conflict; no arbitrary event or owner can be targeted.',
                    'privacy'        => 'Actor-private; deletion removes only the authenticated actor’s event and leaves no public or Network event behind.',
                    'targeting'      => 'The actor is derived from authentication and item IDs cannot address another person’s event.',
                    'side_effects'   => 'Deletes only the actor-owned personal-event record and emits no activity, subscriber notification, search, SEO, or public-feed artifact.',
                ),
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/preferences', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'get_preferences' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'iarf_mcp' => array(
                    'summary' => 'Read the current actor’s versioned personal-calendar preferences, saved views, time zone, conflict setting, and reminder defaults.',
                    'side_effects' => 'none',
                    'privacy' => 'Actor-scoped private preference document.',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'update_preferences' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => $this->preference_args(),
                'iarf_mcp' => array(
                    'summary' => 'Atomically update the current actor’s calendar preferences and saved views.',
                    'semantics' => 'merge with full replacement of supplied views',
                    'side_effects' => 'Updates the actor preference revision. An explicit time-zone change also aligns the actor’s Network and Events subscription time zones.',
                    'concurrency' => 'expected_revision is required; stale writes return 409 with the current document.',
                ),
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/reminders', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'get_reminders' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'iarf_mcp' => array(
                    'summary' => 'List active and retryable timed reminders owned by the current actor.',
                    'side_effects' => 'none',
                    'privacy' => 'Actor-scoped; notification destinations are not returned.',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'upsert_reminder' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'args'                => array(
                    'item_id' => array(
                        'type' => 'string',
                        'required' => true,
                        'pattern' => IARF_Personal_Calendar_Reminder_Service::ITEM_ID_PATTERN,
                        'description' => 'Stable item ID from the current actor’s personal-calendar projection.',
                    ),
                    'lead_minutes' => array(
                        'type' => 'integer',
                        'required' => true,
                        'enum' => IARF_Personal_Calendar_Reminder_Service::allowed_lead_minutes(),
                    ),
                    'channels' => array(
                        'type' => 'array',
                        'required' => true,
                        'minItems' => 1,
                        'uniqueItems' => true,
                        'items' => array( 'type' => 'string', 'enum' => array( 'email', 'push', 'in_app' ) ),
                    ),
                    'timezone' => array(
                        'type' => 'string',
                        'description' => 'IANA time zone used for reminder presentation. Defaults to the actor’s calendar preference.',
                    ),
                ),
                'iarf_mcp' => array(
                    'summary' => 'Idempotently create or replace a pre-start reminder for one personal-calendar item and lead time.',
                    'semantics' => 'upsert by actor, item, and lead time',
                    'side_effects' => 'Schedules the actor-selected channels as explicit reminder consent. Group publication announcements and automatic LMS reminders retain their own preference ceilings.',
                    'deduplication' => 'Equivalent Events, LMS, and personal reminders converge on canonical source + start + lead + channel.',
                ),
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/reminders/(?P<reminder_id>\d+)', array(
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => array( $this, 'delete_reminder' ),
            'permission_callback' => array( $this, 'can_use_calendar' ),
            'args'                => array(
                'reminder_id' => array(
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'sanitize_callback' => 'absint',
                ),
            ),
            'iarf_mcp' => array(
                'summary' => 'Remove one timed personal-calendar reminder owned by the current actor.',
                'side_effects' => 'Cancels the pending scheduled action and deletes the actor-owned reminder row.',
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/export', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'export_calendar' ),
            'permission_callback' => array( $this, 'can_use_calendar' ),
            'args'                => array(
                'item_ids' => array(
                    'type'        => 'array',
                    'required'    => true,
                    'minItems'    => 1,
                    'maxItems'    => IARF_Personal_Calendar_Service::MAX_EXPORT_ITEMS,
                    'items'       => array(
                        'type'    => 'string',
                        'pattern' => IARF_Personal_Calendar_Service::EXPORT_ITEM_ID_PATTERN,
                    ),
                    'description' => 'Stable personal-calendar item IDs from the current actor projection.',
                ),
                'from' => array(
                    'type' => 'string',
                    'description' => 'Inclusive RFC3339 UTC range start used to resolve the selected IDs.',
                ),
                'to' => array(
                    'type' => 'string',
                    'description' => 'Exclusive RFC3339 UTC range end used to resolve the selected IDs.',
                ),
            ),
            'iarf_mcp' => array(
                'summary' => 'Create a private RFC 5545 iCalendar document for selected items in the current actor’s unified calendar.',
                'side_effects' => 'none',
                'time_contract' => 'The selected items retain their canonical UTC instants or exclusive all-day end dates.',
            ),
        ) );

        register_rest_route( 'iarf/v1', '/members/me/calendar/feed', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'get_feed_status' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'iarf_mcp' => array(
                    'summary' => 'Read the current actor’s private calendar-subscription status and active URL.',
                    'side_effects' => 'none',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'activate_feed' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'iarf_mcp' => array(
                    'summary' => 'Idempotently activate and return the current actor’s revocable private iCalendar subscription URL.',
                    'semantics' => 'upsert',
                    'side_effects' => 'Creates a private feed credential only when none is active.',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array( $this, 'revoke_feed' ),
                'permission_callback' => array( $this, 'can_use_calendar' ),
                'iarf_mcp' => array(
                    'summary' => 'Revoke the current actor’s private calendar-subscription URL.',
                    'side_effects' => 'The previous URL immediately stops resolving.',
                ),
            ),
        ) );

        register_rest_route( 'iarf/v1', '/calendar/feed/(?P<user_id>\d+)/(?P<token>[a-f0-9]{24}\.[a-f0-9]{64})\.ics', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'get_feed' ),
            'permission_callback' => '__return_true',
            'args'                => array(
                'user_id' => array(
                    'type'              => 'integer',
                    'required'          => true,
                    'minimum'           => 1,
                    'sanitize_callback' => 'absint',
                ),
                'token' => array(
                    'type'     => 'string',
                    'required' => true,
                    'pattern'  => '^[a-f0-9]{24}\.[a-f0-9]{64}$',
                ),
            ),
            'iarf_mcp' => array(
                'summary' => 'Read a revocable token-authenticated personal iCalendar subscription.',
                'side_effects' => 'none',
                'privacy' => 'Treat the full URL as a password. Invalid or revoked credentials return a generic 404.',
            ),
        ) );
    }

    public function can_use_calendar() {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'rest_not_logged_in', 'Sign in to use your personal calendar.', array( 'status' => 401 ) );
        }
        if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( get_current_user_id() ) ) {
            return new WP_Error( 'rest_account_pending', 'Your Network account must be approved.', array( 'status' => 403 ) );
        }
        return true;
    }

    public function get_calendar( WP_REST_Request $request ) {
        return $this->private_response( $this->service->get_calendar(
            get_current_user_id(),
            $request->get_param( 'from' ),
            $request->get_param( 'to' )
        ) );
    }

    public function list_personal_events( WP_REST_Request $request ) {
        $service = $this->personal_event_service();
        if ( is_wp_error( $service ) ) return $service;

        $range = $this->personal_event_range( $request );
        if ( is_wp_error( $range ) ) return $range;
        $result = $service->list_for_range(
            get_current_user_id(),
            $range['from'],
            $range['to']
        );
        return $this->personal_event_response( $result );
    }

    public function preview_personal_event( WP_REST_Request $request ) {
        $service = $this->personal_event_service();
        if ( is_wp_error( $service ) ) return $service;

        $payload = $this->personal_event_payload( $request );
        $validation = $this->validate_personal_event_payload( $payload, true, true );
        if ( is_wp_error( $validation ) ) return $validation;

        $domain_payload = $this->personal_event_domain_payload( $payload );
        if ( empty( $domain_payload['idempotency_key'] ) ) {
            $domain_payload['idempotency_key'] = 'preview-' . substr( hash( 'sha256', wp_json_encode( $domain_payload ) ), 0, 56 );
        }
        return $this->personal_event_response( $service->preview( get_current_user_id(), $domain_payload, null ) );
    }

    public function create_personal_event( WP_REST_Request $request ) {
        $service = $this->personal_event_service();
        if ( is_wp_error( $service ) ) return $service;

        $payload = $this->personal_event_payload( $request );
        $validation = $this->validate_personal_event_payload( $payload, true, false );
        if ( is_wp_error( $validation ) ) return $validation;
        if ( ! preg_match( '/^[A-Za-z0-9._:-]{16,128}$/', trim( (string) ( $payload['idempotency_key'] ?? '' ) ) ) ) {
            return new WP_Error(
                'personal_event_idempotency_required',
                'idempotency_key is required and must contain 16-128 safe characters.',
                array( 'status' => 400, 'path' => '/idempotency_key' )
            );
        }

        return $this->personal_event_response(
            $service->create( get_current_user_id(), $this->personal_event_domain_payload( $payload ) ),
            201,
            true
        );
    }

    public function get_personal_event( WP_REST_Request $request ) {
        $service = $this->personal_event_service();
        if ( is_wp_error( $service ) ) return $service;

        return $this->personal_event_response(
            $service->get( get_current_user_id(), (int) $request['id'] )
        );
    }

    public function update_personal_event( WP_REST_Request $request ) {
        $service = $this->personal_event_service();
        if ( is_wp_error( $service ) ) return $service;

        $payload = $this->personal_event_payload( $request );
        $validation = $this->validate_personal_event_payload( $payload, false, false );
        if ( is_wp_error( $validation ) ) return $validation;
        if ( ! array_key_exists( 'expected_revision', $payload ) ) {
            $payload['expected_revision'] = $request->get_param( 'expected_revision' );
        }
        if ( ! is_numeric( $payload['expected_revision'] ?? null ) || (int) $payload['expected_revision'] < 1 ) {
            return new WP_Error(
                'personal_event_revision_required',
                'expected_revision is required and must be a positive integer.',
                array( 'status' => 400, 'path' => '/expected_revision' )
            );
        }

        $payload = $this->personal_event_domain_payload( $payload );
        return $this->personal_event_response(
            $service->update( get_current_user_id(), (int) $request['id'], $payload )
        );
    }

    public function delete_personal_event( WP_REST_Request $request ) {
        $service = $this->personal_event_service();
        if ( is_wp_error( $service ) ) return $service;

        $expected_revision = $request->get_param( 'expected_revision' );
        if ( ! is_numeric( $expected_revision ) || (int) $expected_revision < 1 ) {
            return new WP_Error(
                'personal_event_revision_required',
                'expected_revision is required and must be a positive integer.',
                array( 'status' => 400, 'path' => '/expected_revision' )
            );
        }

        return $this->personal_event_response(
            $service->delete( get_current_user_id(), (int) $request['id'], (int) $expected_revision )
        );
    }

    public function save_event( WP_REST_Request $request ) {
        return $this->private_response(
            $this->service->save_event( get_current_user_id(), (int) $request['event_id'] )
        );
    }

    public function unsave_event( WP_REST_Request $request ) {
        return $this->private_response(
            $this->service->unsave_event( get_current_user_id(), (int) $request['event_id'] )
        );
    }

    public function get_preferences() {
        return $this->private_response( $this->preferences->get_preferences( get_current_user_id() ) );
    }

    public function update_preferences( WP_REST_Request $request ) {
        return $this->private_response(
            $this->preferences->update_preferences( get_current_user_id(), (array) $request->get_json_params() )
        );
    }

    public function get_reminders() {
        return $this->private_response( array(
            'items' => $this->reminders->list_reminders( get_current_user_id() ),
            'allowed_lead_minutes' => IARF_Personal_Calendar_Reminder_Service::allowed_lead_minutes(),
        ) );
    }

    public function upsert_reminder( WP_REST_Request $request ) {
        return $this->private_response(
            $this->reminders->upsert_reminder( get_current_user_id(), (array) $request->get_json_params() )
        );
    }

    public function delete_reminder( WP_REST_Request $request ) {
        return $this->private_response(
            $this->reminders->delete_reminder( get_current_user_id(), (int) $request['reminder_id'] )
        );
    }

    public function export_calendar( WP_REST_Request $request ) {
        return $this->private_response( $this->service->export_calendar(
            get_current_user_id(),
            (array) $request->get_param( 'item_ids' ),
            $request->get_param( 'from' ),
            $request->get_param( 'to' )
        ) );
    }

    public function get_feed_status() {
        return $this->private_response( $this->service->feed_status( get_current_user_id() ) );
    }

    public function activate_feed() {
        return $this->private_response( $this->service->activate_feed( get_current_user_id() ) );
    }

    public function revoke_feed() {
        return $this->private_response( $this->service->revoke_feed( get_current_user_id() ) );
    }

    public function get_feed( WP_REST_Request $request ) {
        $calendar = $this->service->feed_calendar(
            (int) $request['user_id'],
            (string) $request['token']
        );
        if ( is_wp_error( $calendar ) ) return $calendar;

        $response = rest_ensure_response( array(
            '_iarf_calendar_ics' => true,
            'filename' => sanitize_file_name( (string) ( $calendar['filename'] ?? 'iarf-network-calendar.ics' ) ),
            'content' => (string) ( $calendar['content'] ?? '' ),
        ) );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        $response->header( 'Pragma', 'no-cache' );
        $response->header( 'X-Robots-Tag', 'noindex, nofollow, noarchive' );
        $response->header( 'Referrer-Policy', 'no-referrer' );
        return $response;
    }

    /**
     * Serve only the token-authenticated feed marker as raw RFC 5545 content.
     */
    public function serve_ics_response( $served, $result, $request, $server ) {
        unset( $server );
        if ( $served || ! $request instanceof WP_REST_Request ) return $served;
        if ( ! preg_match( '#^/iarf/v1/calendar/feed/\d+/[a-f0-9]{24}\.[a-f0-9]{64}\.ics$#', $request->get_route() ) ) {
            return $served;
        }
        if ( ! $result instanceof WP_HTTP_Response || $result->get_status() >= 400 ) return $served;

        $data = $result->get_data();
        if ( ! is_array( $data ) || empty( $data['_iarf_calendar_ics'] ) ) return $served;

        $filename = sanitize_file_name( (string) ( $data['filename'] ?? 'iarf-network-calendar.ics' ) );
        if ( ! headers_sent() ) {
            status_header( $result->get_status() );
            header( 'Content-Type: text/calendar; charset=utf-8', true );
            header( 'Content-Disposition: inline; filename="' . $filename . '"', true );
            header( 'Cache-Control: private, no-store, max-age=0', true );
            header( 'Pragma: no-cache', true );
            header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
            header( 'Referrer-Policy: no-referrer', true );
            header( 'X-Content-Type-Options: nosniff', true );
            header( 'Content-Length: ' . strlen( (string) ( $data['content'] ?? '' ) ), true );
        }
        echo (string) ( $data['content'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        return true;
    }

    private function private_response( $data ) {
        if ( is_wp_error( $data ) ) return $data;
        $response = rest_ensure_response( $data );
        $response->header( 'Cache-Control', 'no-store, private' );
        $response->header( 'Pragma', 'no-cache' );
        $response->header( 'Vary', 'Cookie' );
        return $response;
    }

    /**
     * Return a service-unavailable response rather than fatally loading an
     * older deployment that has not yet installed the personal-event domain.
     */
    private function personal_event_service() {
        if (
            is_object( $this->personal_events )
            && method_exists( $this->personal_events, 'list_for_range' )
            && method_exists( $this->personal_events, 'preview' )
            && method_exists( $this->personal_events, 'create' )
            && method_exists( $this->personal_events, 'get' )
            && method_exists( $this->personal_events, 'update' )
            && method_exists( $this->personal_events, 'delete' )
        ) {
            return $this->personal_events;
        }
        return new WP_Error(
            'personal_events_unavailable',
            'Private personal events are not available on this deployment.',
            array( 'status' => 503 )
        );
    }

    private function personal_event_response( $data, $status = 200, $created = false ) {
        if ( is_wp_error( $data ) ) return $data;

        $replayed = is_array( $data ) && ( ! empty( $data['replayed'] ) || ! empty( $data['idempotency_replay'] ) );
        if ( $created && is_array( $data ) && ! array_key_exists( 'replayed', $data ) ) {
            $data['replayed'] = $replayed;
        }
        $response = rest_ensure_response( $data );
        if ( method_exists( $response, 'set_status' ) ) {
            $response->set_status( $created && $replayed ? 200 : (int) $status );
        }
        $response->header( 'Cache-Control', 'no-store, private' );
        $response->header( 'Pragma', 'no-cache' );
        $response->header( 'Vary', 'Cookie, Authorization' );

        if ( $created && is_array( $data ) && ! empty( $data['id'] ) ) {
            $response->header(
                'Location',
                rest_url( 'iarf/v1/members/me/calendar/personal-events/' . absint( $data['id'] ) )
            );
        }
        return $response;
    }

    private function personal_event_payload( WP_REST_Request $request ) {
        $payload = $request->get_json_params();
        if ( ! is_array( $payload ) ) $payload = $request->get_body_params();
        return is_array( $payload ) ? $payload : array();
    }

    /**
     * Translate the transport's compact start/end shape to the domain's
     * explicit timed/all-day fields. This keeps the public schema stable while
     * preventing mixed time representations from reaching persistence.
     */
    private function personal_event_domain_payload( array $payload ) {
        $all_day = array_key_exists( 'all_day', $payload )
            && in_array( $payload['all_day'], array( true, 1, '1', 'true' ), true );
        if ( $all_day ) {
            if ( array_key_exists( 'start', $payload ) ) $payload['start_date'] = $payload['start'];
            if ( array_key_exists( 'end', $payload ) ) $payload['end_date'] = $payload['end'];
            unset( $payload['start'], $payload['end'] );
        } else {
            if ( array_key_exists( 'start', $payload ) ) $payload['starts_at'] = $payload['start'];
            if ( array_key_exists( 'end', $payload ) ) $payload['ends_at'] = $payload['end'];
            unset( $payload['start'], $payload['end'] );
        }
        return $payload;
    }

    private function personal_event_range( WP_REST_Request $request ) {
        $from = $this->personal_event_range_instant( $request->get_param( 'from' ) );
        $to = $this->personal_event_range_instant( $request->get_param( 'to' ) );
        if ( is_wp_error( $from ) || is_wp_error( $to ) ) {
            return new WP_Error(
                'personal_event_range_invalid',
                'Use RFC3339 `from` and `to` range values.',
                array( 'status' => 400 )
            );
        }
        $day_seconds = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
        if ( '' === $from ) $from = gmdate( 'Y-m-d H:i:s', time() - ( 90 * $day_seconds ) );
        if ( '' === $to ) $to = gmdate( 'Y-m-d H:i:s', time() + ( 365 * $day_seconds ) );
        if ( strcmp( $to, $from ) <= 0 ) {
            return new WP_Error( 'personal_event_range_invalid', 'The range end must be after its start.', array( 'status' => 400 ) );
        }
        return array( 'from' => $from, 'to' => $to );
    }

    private function personal_event_range_instant( $value ) {
        $value = trim( (string) $value );
        if ( '' === $value ) return '';
        if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) return $value;
        try {
            $date = new DateTimeImmutable( $value );
            $errors = DateTimeImmutable::getLastErrors();
            if ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) throw new Exception( 'invalid range' );
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        } catch ( Exception $error ) {
            return new WP_Error( 'personal_event_range_invalid', 'Invalid range value.' );
        }
    }

    /**
     * Validate transport-only invariants before invoking the domain service.
     * The service remains authoritative for persistence and business rules.
     */
    private function validate_personal_event_payload( array $payload, $creating, $preview ) {
        foreach ( array( 'user_id', 'owner_id', 'owner_user_id', 'target_user_id', 'member_id', 'actor_id' ) as $forbidden ) {
            if ( array_key_exists( $forbidden, $payload ) ) {
                return new WP_Error(
                    'personal_event_target_forbidden',
                    'Personal events always belong to the authenticated actor; ' . $forbidden . ' is not accepted.',
                    array( 'status' => 400, 'path' => '/' . $forbidden )
                );
            }
        }

        if ( $creating && ( ! isset( $payload['title'] ) || trim( (string) $payload['title'] ) === '' ) ) {
            return new WP_Error( 'personal_event_title_required', 'title is required.', array( 'status' => 400, 'path' => '/title' ) );
        }
        if ( $creating && ( ! array_key_exists( 'start', $payload ) || ! array_key_exists( 'end', $payload ) ) ) {
            return new WP_Error( 'personal_event_time_required', 'start and end are required.', array( 'status' => 400, 'path' => '/start' ) );
        }

        $has_start = array_key_exists( 'start', $payload );
        $has_end = array_key_exists( 'end', $payload );
        if ( $has_start xor $has_end ) {
            return new WP_Error( 'personal_event_time_pair_required', 'start and end must be supplied together.', array( 'status' => 400, 'path' => '/start' ) );
        }
        if ( ! $has_start ) return true;

        $all_day = array_key_exists( 'all_day', $payload )
            && in_array( $payload['all_day'], array( true, 1, '1', 'true' ), true );
        $start = trim( (string) $payload['start'] );
        $end = trim( (string) $payload['end'] );
        $date_pattern = '/^\d{4}-\d{2}-\d{2}$/';
        $rfc3339_pattern = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/';
        if ( $all_day ) {
            if ( ! preg_match( $date_pattern, $start ) || ! preg_match( $date_pattern, $end ) ) {
                return new WP_Error( 'personal_event_all_day_time_invalid', 'all_day events require YYYY-MM-DD start and end values.', array( 'status' => 400, 'path' => '/start' ) );
            }
            if ( $end <= $start ) {
                return new WP_Error( 'personal_event_all_day_range_invalid', 'The all-day end date must be later than the start date and is exclusive.', array( 'status' => 400, 'path' => '/end' ) );
            }
        } elseif ( ! preg_match( $rfc3339_pattern, $start ) || ! preg_match( $rfc3339_pattern, $end ) ) {
            return new WP_Error( 'personal_event_timed_value_invalid', 'Timed events require RFC3339 start and end instants.', array( 'status' => 400, 'path' => '/start' ) );
        }
        if ( $preview && ! array_key_exists( 'idempotency_key', $payload ) ) {
            // Preview intentionally does not require a retry key; this branch
            // documents that the input is otherwise the same create shape.
            return true;
        }
        return true;
    }

    private function personal_event_id_args() {
        return array(
            'id' => array(
                'type'              => 'integer',
                'required'          => true,
                'minimum'           => 1,
                'sanitize_callback' => 'absint',
                'description'       => 'Private personal-event ID owned by the authenticated actor.',
            ),
        );
    }

    private function personal_event_range_args() {
        return array(
            'from' => array(
                'type'        => 'string',
                'required'    => false,
                'description' => 'Inclusive RFC3339 range start; defaults are chosen by the personal-event service.',
            ),
            'to' => array(
                'type'        => 'string',
                'required'    => false,
                'description' => 'Exclusive RFC3339 range end; defaults are chosen by the personal-event service.',
            ),
        );
    }

    private function personal_event_args( $creating = false, $preview = false, $updating = false ) {
        $args = array(
            'title' => array(
                'type'        => 'string',
                'required'    => $creating,
                'maxLength'   => 255,
                'description' => 'Private event title.',
            ),
            'description' => array(
                'type'        => 'string',
                'required'    => false,
                'maxLength'   => 10000,
                'description' => 'Private event description; never rendered into public activity or search.',
            ),
            'location' => array(
                'type'        => 'string',
                'required'    => false,
                'maxLength'   => 500,
                'description' => 'Private event location or note.',
            ),
            'timezone' => array(
                'type'        => 'string',
                'required'    => $creating,
                'maxLength'   => 100,
                'description' => 'IANA time zone used for the actor’s display and validation.',
            ),
            'all_day' => array(
                'type'        => 'boolean',
                'required'    => false,
                'default'     => false,
                'description' => 'When true, start/end are YYYY-MM-DD and end is exclusive; otherwise they are RFC3339 instants.',
            ),
            'start' => array(
                'type'        => 'string',
                'required'    => $creating,
                'maxLength'   => 64,
                'pattern'     => '^(?:\\d{4}-\\d{2}-\\d{2}|\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d+)?(?:Z|[+-]\\d{2}:\\d{2}))$',
                'description' => 'Timed RFC3339 instant or, only when all_day=true, YYYY-MM-DD.',
            ),
            'end' => array(
                'type'        => 'string',
                'required'    => $creating,
                'maxLength'   => 64,
                'pattern'     => '^(?:\\d{4}-\\d{2}-\\d{2}|\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d+)?(?:Z|[+-]\\d{2}:\\d{2}))$',
                'description' => 'Timed RFC3339 instant or, only when all_day=true, YYYY-MM-DD; all-day end is exclusive.',
            ),
            'idempotency_key' => array(
                'type'        => 'string',
                'required'    => $creating && ! $preview,
                'minLength'   => 16,
                'maxLength'   => 128,
                'pattern'     => '^[A-Za-z0-9._:-]+$',
                'description' => 'Caller-stable retry key required for create; previews do not persist or require one.',
            ),
        );
        if ( $updating ) {
            $args['expected_revision'] = array(
                'type'        => 'integer',
                'required'    => true,
                'minimum'     => 1,
                'description' => 'Revision returned by the latest read of this actor-owned event.',
            );
        }
        return $args;
    }

    private function event_id_args() {
        return array(
            'event_id' => array(
                'type'              => 'integer',
                'required'          => true,
                'minimum'           => 1,
                'sanitize_callback' => 'absint',
                'description'       => 'Canonical Network Calendar event ID.',
            ),
        );
    }

    private function preference_args() {
        return array(
            'expected_revision' => array(
                'type' => 'integer',
                'required' => true,
                'minimum' => 0,
                'description' => 'Revision returned by the most recent preference read.',
            ),
            'timezone' => array(
                'type' => 'string',
                'description' => 'An IANA time-zone identifier. An empty string restores device/site fallback.',
            ),
            'conflict_warnings' => array( 'type' => 'boolean' ),
            'reminder_defaults' => array(
                'type' => 'object',
                'properties' => array(
                    'lead_minutes' => array(
                        'type' => 'integer',
                        'enum' => IARF_Personal_Calendar_Reminder_Service::allowed_lead_minutes(),
                    ),
                    'channels' => array(
                        'type' => 'array',
                        'uniqueItems' => true,
                        'items' => array( 'type' => 'string', 'enum' => array( 'email', 'push', 'in_app' ) ),
                    ),
                ),
            ),
            'default_view_id' => array( 'type' => 'string', 'maxLength' => 12 ),
            'views' => array(
                'type' => 'array',
                'maxItems' => IARF_Personal_Calendar_Preferences_Service::MAX_VIEWS,
                'items' => array(
                    'type' => 'object',
                    'required' => array( 'name', 'sources' ),
                    'properties' => array(
                        'id' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{12}$' ),
                        'name' => array( 'type' => 'string', 'maxLength' => 60 ),
                        'mode' => array( 'type' => 'string', 'enum' => array( 'calendar', 'list' ) ),
                        'calendar_view' => array( 'type' => 'string', 'enum' => array( 'dayGridMonth', 'timeGridWeek', 'listMonth' ) ),
                        'sources' => array(
                            'type' => 'array',
                            'minItems' => 1,
                            'uniqueItems' => true,
                            'items' => array( 'type' => 'string', 'enum' => array( 'group_event', 'meeting', 'course', 'personal', 'task', 'saved' ) ),
                        ),
                        'conflicts_only' => array( 'type' => 'boolean' ),
                    ),
                ),
            ),
        );
    }
}
