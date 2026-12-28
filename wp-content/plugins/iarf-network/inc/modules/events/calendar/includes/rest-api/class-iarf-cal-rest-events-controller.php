<?php
/**
 * Calendar REST API Events Controller
 *
 * @package IARF_Calendar
 */

require_once __DIR__ . '/../class-iarf-cal-multisession-store.php';
require_once __DIR__ . '/../class-iarf-cal-multisession-command.php';
require_once __DIR__ . '/../class-iarf-cal-meeting-links.php';
require_once __DIR__ . '/../class-iarf-cal-event-summary.php';
require_once __DIR__ . '/../class-iarf-cal-event-templates.php';
require_once dirname( __DIR__, 5 ) . '/lms/services/class-publication-notification-policy.php';
if ( ! class_exists( 'IARF_Request_Idempotency_Store' ) ) {
    require_once dirname( __DIR__, 5 ) . '/services/class-request-idempotency-store.php';
}

require_once __DIR__ . '/../class-iarf-cal-worship-series-reconciliation.php';
require_once __DIR__ . '/trait-iarf-cal-worship-series-revision.php';

class IARF_Cal_REST_Events_Controller extends WP_REST_Controller {

    use IARF_Cal_Worship_Series_Revision;

    /**
     * Dedicated idempotency operation for a new linked worship series.
     *
     * It is scoped to this route contract, so a key used for a generic event
     * write cannot replay or collide with a series creation.
     */
    private const LINKED_SERIES_OPERATION = 'POST:/iarf-cal/v1/events/worship-series';

    /**
     * Values accepted for a create or update `status` argument.
     *
     * The response schema also documents the retained `trash` lifecycle value
     * of one cancelled managed occurrence, but that value is never writable.
     */
    public const EVENT_MUTABLE_STATUSES = array('approved', 'pending', 'private', 'archived');

    /** The intervals a generic recurring event may use; the forms offer exactly these. */
    private const GENERIC_RECURRENCE_TYPES = array('weekly', 'biweekly', 'triweekly', 'monthly');

    /**
     * Local calendar text as the forms and the agents' guide send it: a date, or a date with a time
     * (T or a space, seconds optional) and an optional offset. Empty is allowed, because the handler
     * decides which dates are required. WordPress's own date-time format insists on seconds.
     */
    private const LOCAL_DATE_TIME_PATTERN = '^(?:\\d{4}-\\d{2}-\\d{2}(?:[Tt ]\\d{2}:\\d{2}(?::\\d{2}(?:\\.\\d+)?)?(?:Z|[+-]\\d{2}(?::?\\d{2})?)?)?)?$';

    /**
     * Bounded wait for the site-scoped worship publication advisory lock.
     *
     * Longer than the per-series lock would only hold the site-wide path open;
     * a timeout reports a retryable conflict and consumes no claim or row.
     */
    private const WORSHIP_PUBLICATION_LOCK_TIMEOUT = 5;

    /**
     * True only while update_item rebuilds an existing recurring series.
     *
     * An internal recurring edit must keep its previous unkeyed behaviour; it
     * must never be mistaken for a caller's keyed series creation.
     *
     * @var bool
     */
    private $internal_recurring_replace = false;

    /**
     * True only while the keyed linked-series create owns its transaction.
     *
     * It changes failure handling inside perform_create_item(): a partial
     * write is rolled back by the transaction owner instead of being deleted
     * by compensating statements.
     *
     * @var bool
     */
    private $linked_series_atomic = false;

    /**
     * Event IDs inserted by the current atomic linked-series attempt.
     *
     * They are retained only to verify that a rollback removed both event and
     * relation rows before the retry claim is released.
     *
     * @var array<int,int>
     */
    private $linked_series_created_ids = array();

    /**
     * True only while this request owns the relation deferred-effect scope.
     *
     * A nested scope is refused by the relation helper; an outer owner keeps
     * its queue intact, so only our own scope is ever discarded or flushed.
     *
     * @var bool
     */
    private $linked_series_relation_scope = false;

    /**
     * Namespace for the REST API.
     *
     * @var string
     */
    protected $namespace = 'iarf-cal/v1';

    /**
     * Rest base for the routes.
     *
     * @var string
     */
    protected $rest_base = 'events';

    /** A request-only control, never part of the persisted event payload. */
    private function notification_policy_for_request( $request, $event = null ) {
        $bound = $request instanceof WP_REST_Request
            ? IARF_LMS_Publication_Notification_Policy::bound_request_policy( $request )
            : null;
        if ( null !== $bound ) return $bound;
        $params = $request->get_params();
        $requested = array_key_exists( 'notification_policy', (array) $params )
            ? IARF_LMS_Publication_Notification_Policy::normalize_request( $params['notification_policy'] )
            : IARF_LMS_Publication_Notification_Policy::defaults();
        if ( is_wp_error( $requested ) ) return $requested;
        $published = $event
            ? IARF_LMS_Publication_Notification_Policy::for_event( $event )
            : IARF_LMS_Publication_Notification_Policy::defaults();
        if ( 'iarf_lms' === (string) ( $params['source_type'] ?? '' ) && (int) ( $params['source_id'] ?? 0 ) > 0 ) {
            $source_policy = IARF_LMS_Publication_Notification_Policy::for_course( (int) $params['source_id'] );
            if ( 'suppress' === $source_policy['announcements'] ) $published['announcements'] = 'suppress';
            if ( 'suppress' === $source_policy['reminders'] ) $published['reminders'] = 'suppress';
        }
        if ( 'suppress' === $published['announcements'] ) $requested['announcements'] = 'suppress';
        if ( 'suppress' === $published['reminders'] ) $requested['reminders'] = 'suppress';
        return $requested;
    }

    private function notification_receipt( $policy, $announcements_queued = false, $reminders_queued = 0 ) {
        $receipt = IARF_LMS_Publication_Notification_Policy::admission_receipt( $policy );
        if ( $announcements_queued ) $receipt['announcements'] = [ 'status' => 'queued' ];
        if ( $reminders_queued > 0 ) $receipt['reminders'] = [ 'status' => 'queued', 'count' => (int) $reminders_queued ];
        return $receipt;
    }

    private function add_notification_receipt( $response, $receipt ) {
        if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) return $response;
        $data = $response->get_data();
        if ( is_array( $data ) ) {
            $data['notification_receipt'] = $receipt;
            $response->set_data( $data );
        }
        return $response;
    }

    /**
     * Tells the person who saved an event that its picture was not copied into protected storage. The event is saved
     * either way; the message is only the last copy's result, and it is cleared by the next copy that succeeds.
     */
    private function add_picture_error( $response, $event ) {
        $message = IARF_Cal_Protected_Media::picture_error_for_event( $event );
        if ( '' === $message || ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) return $response;
        $data = $response->get_data();
        if ( is_array( $data ) ) {
            $data['picture_error'] = $message;
            $response->set_data( $data );
        }
        return $response;
    }

    /**
     * Constructor.
     */
    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
        add_filter('rest_prepare_iarf_cal_event', array($this, 'add_timezone_if_date_requested'), 9, 3);
        add_filter('rest_prepare_iarf_cal_event', array($this, 'ensure_sessions_in_response'), 10, 3);
    }

    /**
     * BuddyPress group managers may publish and manage events assigned to their group.
     *
     * @param int $working_group_id BuddyPress group ID assigned to the event.
     * @return bool
     */
    private function current_user_can_manage_working_group($working_group_id) {
        $working_group_id = absint($working_group_id);
        if (!$working_group_id || !is_user_logged_in()) {
            return false;
        }

        $user_id = get_current_user_id();
        if (function_exists('groups_is_user_admin') && groups_is_user_admin($user_id, $working_group_id)) {
            return true;
        }

        if (function_exists('groups_is_user_mod') && groups_is_user_mod($user_id, $working_group_id)) {
            return true;
        }

        return function_exists('is_super_admin') && is_super_admin($user_id);
    }

    /**
     * Validate an internal LMS source write without exposing the course manager
     * through the Calendar event contract.
     */
    private function current_user_can_manage_lms_source($course_id) {
        $course_id = absint($course_id);
        $user_id = get_current_user_id();
        if (!$course_id || !$user_id) return false;
        return class_exists('IARF_LMS_Access_Policy')
            && IARF_LMS_Access_Policy::can_manage_course_id($course_id, $user_id);
    }

    /**
     * Validate a meeting projection against the canonical Network meeting and
     * its BuddyPress group owner.
     */
    private function current_user_can_manage_meeting_source($meeting_id, $working_group_id = 0) {
        $meeting_id = absint($meeting_id);
        if (!$meeting_id || !is_user_logged_in()) return false;
        return class_exists('IARF_Meetings_Service')
            && IARF_Meetings_Service::can_manage_calendar_source(
                $meeting_id,
                absint($working_group_id),
                get_current_user_id()
            );
    }

    private function current_user_can_manage_source($source_type, $source_id, $source_sub_id = 0, $working_group_id = 0) {
        if ('iarf_lms' === $source_type) {
            return $this->current_user_can_manage_lms_source($source_id);
        }
        if ('iarf_meeting' === $source_type) {
            return $this->current_user_can_manage_meeting_source($source_id, $working_group_id ?: $source_sub_id);
        }
        return false;
    }

    /**
     * Determines if the current request may publish a group event without review.
     *
     * @param int $working_group_id BuddyPress group ID assigned to the event.
     * @return bool
     */
    private function current_user_can_publish_event($working_group_id) {
        return IARF_Cal_Database::current_user_can_moderate_events() || $this->current_user_can_manage_working_group($working_group_id);
    }

    /**
     * The status an update may write, decided by what the caller may do with this group and what the
     * stored event is now. A group manager approves a pending event; a title change sends an
     * unapproved edit back for review.
     *
     * @param array<string,mixed> $data            Prepared event data.
     * @param array<string,mixed> $params          Request parameters.
     * @param object              $original_event  The stored event.
     * @param int                 $target_group_id Group the event will belong to.
     * @return array<string,mixed>
     */
    private function update_status_decision(array $data, array $params, $original_event, $target_group_id) {
        $data = $this->without_status_unless_publisher($data, $target_group_id);
        if (IARF_Cal_Database::current_user_can_moderate_events()) {
            if (isset($params['status'])) {
                $data['status'] = sanitize_text_field($params['status']);
            }
        } elseif ($this->current_user_can_manage_working_group($target_group_id)) {
            if ($original_event->status === 'pending') {
                $data['status'] = 'approved';
            }
        } elseif (isset($data['title']) && $original_event->title !== $data['title']) {
            $data['status'] = 'pending';
        }
        return $data;
    }

    /**
     * Drop a status the caller may not set. Creation already works this way:
     * a caller who cannot publish gets a pending event whatever the request says.
     */
    private function without_status_unless_publisher(array $data, $working_group_id) {
        if (!$this->current_user_can_publish_event($working_group_id)) {
            unset($data['status']);
        }
        return $data;
    }

    /**
     * Writable relation contract. Shape is checked here; catalogue and target
     * validation happens before the event is mutated.
     *
     * @return array<string,mixed>
     */
    private function get_worship_links_arg() {
        return array(
            'description'       => __('Optional links to published online-worship offerings. On create, omit for none; on update, omit to preserve existing links and send [] to clear them. Supported on individually dated single events, on one persisted dated series occurrence for link-only edits, and on a new public approved finite recurring series in this request (legacy weekly/biweekly/triweekly or a canonical worship_recurrence_rule), where the same validated set is materialised on every dated occurrence with announcements and reminders suppressed. Group, member-restricted and non-approved linked series are refused.', 'iarf-network'),
            'type'              => 'array',
            'required'          => false,
            'items'             => array(
                'type'       => 'object',
                'properties' => array(
                    'entity_id'   => array('type' => 'integer'),
                    'offering_id' => array('type' => 'string'),
                    'languages'   => array('type' => 'array', 'items' => array('type' => 'string')),
                ),
            ),
            'sanitize_callback' => static function( $value ) {
                return $value;
            },
            'validate_callback' => static function( $value ) {
                if ( ! class_exists( 'IARF_Cal_Worship_Query' ) ) {
                    return new WP_Error( 'iarf_cal_worship_unavailable', __( 'The worship calendar is not available.', 'iarf-network' ), array( 'status' => 503 ) );
                }
                $normalized = IARF_Cal_Worship_Query::normalize_write_links( $value );
                return is_wp_error( $normalized ) ? $normalized : true;
            },
        );
    }

    /**
     * Create-only canonical recurrence rule for a new linked worship series.
     *
     * The rule is authoritative. It is a closed nested object: unknown keys are
     * rejected rather than ignored, and the planner owns the semantics. Legacy
     * weekly/biweekly/triweekly inputs remain supported only when this object
     * is absent; if both are sent, only an explicitly supplied and materially
     * contradictory legacy value is refused.
     *
     * @return array<string,mixed>
     */
    private function get_worship_recurrence_rule_arg() {
        return array(
            'description'       => __('Canonical recurrence rule for a new public linked worship series. Optional; when supplied it is authoritative and legacy recurrence_* fields are ignored unless an explicitly supplied value contradicts it. Allowed only on a new explicit recurring single event with a non-empty worship_links set, created by staff under an idempotency key. A gap or fold in the event zone, an unsupported registration deadline, more than 100 occurrences or a horizon beyond ten civil years is refused before any event is written.', 'iarf-network'),
            'type'              => 'object',
            'required'          => false,
            'additionalProperties' => false,
            'properties'        => array(
                'freq'          => array(
                    'type'        => 'string',
                    'enum'        => array('DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'),
                    'description' => __('DAILY, WEEKLY, MONTHLY or YEARLY.', 'iarf-network'),
                ),
                'interval'      => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 366,
                    'description' => __('Whole interval in the chosen frequency, at least 1.', 'iarf-network'),
                ),
                'byweekday'     => array(
                    'type'        => 'array',
                    'minItems'    => 1,
                    'maxItems'    => 7,
                    'items'       => array('type' => 'integer', 'minimum' => 1, 'maximum' => 7),
                    'description' => __('WEEKLY only: ISO weekdays, 1 (Monday) to 7 (Sunday).', 'iarf-network'),
                ),
                'bymonthday'    => array(
                    'type'        => 'array',
                    'minItems'    => 1,
                    'maxItems'    => 31,
                    'items'       => array('type' => 'integer', 'minimum' => 1, 'maximum' => 31),
                    'description' => __('MONTHLY only: month days, 1 to 31. Missing days are skipped.', 'iarf-network'),
                ),
                'byordinal'     => array(
                    'type'        => 'array',
                    'minItems'    => 1,
                    'maxItems'    => 35,
                    'description' => __('MONTHLY only: weekday ordinals, mutually exclusive with bymonthday.', 'iarf-network'),
                    'items'       => array(
                        'type'                 => 'object',
                        'additionalProperties' => false,
                        'required'             => array('weekday', 'ordinal'),
                        'properties'           => array(
                            'weekday' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 7),
                            'ordinal' => array('type' => 'integer', 'enum' => array(1, 2, 3, 4, 5, -1)),
                        ),
                    ),
                ),
                'season_months' => array(
                    'type'        => 'array',
                    'minItems'    => 1,
                    'maxItems'    => 12,
                    'items'       => array('type' => 'integer', 'minimum' => 1, 'maximum' => 12),
                    'description' => __('Month numbers 1 to 12 for any frequency; defaults to all twelve.', 'iarf-network'),
                ),
                'exclude_dates' => array(
                    'type'        => 'array',
                    'maxItems'    => 100,
                    'items'       => array('type' => 'string'),
                    'description' => __('Local YYYY-MM-DD dates removed before wall-time mapping.', 'iarf-network'),
                ),
                'count'         => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 100,
                    'description' => __('Number of actual occurrences after exclusions.', 'iarf-network'),
                ),
                'until'         => array(
                    'type'        => 'string',
                    'description' => __('Inclusive local YYYY-MM-DD end date. Mutually exclusive with count.', 'iarf-network'),
                ),
            ),
        );
    }

    /**
     * Register the routes for the objects of the controller.
     */
    public function register_routes() {
        $minimal_response_arg = array(
            'description'       => __('If true, the response will be a minimal object with a success message, ID, and URL.', 'iarf-network'),
            'type'              => 'boolean',
            'default'           => false,
            'sanitize_callback' => 'rest_sanitize_boolean',
            'validate_callback' => 'rest_validate_request_arg',
        );

        $bypass_requirements_arg = array(
            'description'       => __('If true, validation for fields like online_link and course_link will be skipped.', 'iarf-network'),
            'type'              => 'boolean',
            'default'           => false,
            'sanitize_callback' => 'rest_sanitize_boolean',
            'validate_callback' => 'rest_validate_request_arg',
        );

        $source_sync_arg = array(
            'description'       => __('Internal source-owner synchronization request.', 'iarf-network'),
            'type'              => 'boolean',
            'default'           => false,
            'sanitize_callback' => 'rest_sanitize_boolean',
            'validate_callback' => 'rest_validate_request_arg',
        );

        $creatable_args = $this->get_endpoint_args_for_item_schema(WP_REST_Server::CREATABLE);
        // The response schema documents the retained `trash` lifecycle status
        // too, but neither create nor update may write it. Keep the mutation
        // enum exactly as before.
        $creatable_args['status']['enum'] = self::EVENT_MUTABLE_STATUSES;
        $creatable_args['status']['validate_callback'] = 'rest_validate_request_arg';
        $creatable_args['_minimal'] = $minimal_response_arg;
        $creatable_args['bypass_requirements'] = $bypass_requirements_arg;
        $creatable_args['source_sync'] = $source_sync_arg;
        $creatable_args['notification_policy'] = array('type' => 'object', 'required' => false);
        $creatable_args['worship_links'] = $this->get_worship_links_arg();
        $creatable_args['worship_recurrence_rule'] = $this->get_worship_recurrence_rule_arg();
        $creatable_args['idempotency_key'] = array(
            'description' => __('Caller-stable retry key. Required only when this request creates a new recurring series with a non-empty worship_links set; optional for every other create. It may also be supplied as the Idempotency-Key header, but a supplied body value and header must match. Identical retries by the same actor replay the original series response; a changed payload with the same key returns 409. The stable series ID is derived from the key, so two actors using one key cannot create two series.', 'iarf-network'),
            'type'        => 'string',
            'required'    => false,
            'minLength'   => 16,
            'maxLength'   => 128,
            'pattern'     => '^[A-Za-z0-9_.:-]{16,128}$',
        );

        $editable_args = $this->get_endpoint_args_for_item_schema(WP_REST_Server::EDITABLE);
        // Same rule as create: a retained trashed row is readable in staff edit
        // context but `status=trash` is never an accepted mutation value.
        $editable_args['status']['enum'] = self::EVENT_MUTABLE_STATUSES;
        $editable_args['status']['validate_callback'] = 'rest_validate_request_arg';
        $editable_args['_minimal'] = $minimal_response_arg;
        $editable_args['bypass_requirements'] = $bypass_requirements_arg;
        $editable_args['source_sync'] = $source_sync_arg;
        $editable_args['notification_policy'] = array('type' => 'object', 'required' => false);
        $editable_args['worship_links'] = $this->get_worship_links_arg();
        $editable_args['worship_revision'] = array(
            'description' => __('Exact worship_revision from the staff edit GET. Required when worship_links is present.', 'iarf-network'),
            'type'        => 'string',
            'required'    => false,
        );
        $editable_args['recurrence_scope'] = array(
            'description' => __('Staff-only explicit lifecycle operation on one dated occurrence in a managed linked series. Send occurrence to patch only title, description, start_date, end_date and event_timezone on that native row; the series, sibling dates, relations and registration fields are preserved and notifications stay suppressed. Send restore_occurrence with the current worship_series_revision to restore exactly one retained cancelled occurrence; no other mutable field is accepted.', 'iarf-network'),
            'type'        => 'string',
            'required'    => false,
            'enum'        => array('occurrence', 'restore_occurrence'),
        );
        $editable_args['worship_series_revision'] = array(
            'description' => __('Current managed worship-series revision from the staff edit GET. Required when recurrence_scope is restore_occurrence; a stale value returns 409 and a current revision on an already-active slot is a read-only no-op. Supplying it without that scope is refused with 400.', 'iarf-network'),
            'type'        => 'integer',
            'minimum'     => 1,
            'required'    => false,
        );

        register_rest_route($this->namespace, '/' . $this->rest_base, array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_items'),
                'permission_callback' => '__return_true',
                'args'                => $this->get_collection_params(),
                'iarf_mcp'            => array(
                    'summary' => 'List viewable Network calendar events with date, taxonomy, group, search, and pagination filters.',
                    'semantics' => 'per_page may be up to 500 only for a worship grid request (preset=worship with only grid fields in _fields); every other request is limited to 100.',
                    'side_effects' => 'none',
                    'time_contract' => 'Event timestamps are stored in UTC and paired with event_timezone for local display.',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'create_item'),
                'permission_callback' => 'is_user_logged_in',
                'args'                => $creatable_args,
                'iarf_mcp'            => array(
                    'summary' => 'Create a Network calendar event. Administrators publish immediately; other actors may enter review according to event permissions.',
                    'semantics' => 'create',
                    'side_effects' => 'May publish a public event immediately, schedule notifications, and create recurring/session records. A new finite weekly/biweekly/triweekly series with worship_links materialises every dated single occurrence with the same validated links and suppresses its announcements and reminders.',
                    'idempotency' => 'body.idempotency_key or Idempotency-Key is required when creating a new recurring series with a non-empty worship_links set, and is optional otherwise. Reuse the same key only for an identical payload. A successful retry replays the same series and worship_series_receipt; a changed payload returns 409.',
                    'time_contract' => 'Provide start_date/end_date as local calendar text with an explicit IANA event_timezone.',
                ),
            ),
            'schema' => array($this, 'get_public_item_schema'),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/templates', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_event_templates'),
                'permission_callback' => 'is_user_logged_in',
                'args'                => array(
                    'search' => array(
                        'description' => __('Words the title of the event must contain.', 'iarf-network'),
                        'type'        => 'string',
                        'default'     => '',
                        'maxLength'   => 100,
                    ),
                ),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_item'),
                'permission_callback' => array($this, 'get_item_permissions_check'),
                'args'                => array(
                    'context' => $this->get_context_param(array('default' => 'view')),
                ),
                'iarf_mcp'            => array(
                    'summary' => 'Read one viewable Network calendar event, including sessions, roster configuration, and source identity.',
                    'side_effects' => 'none',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => array($this, 'update_item'),
                'permission_callback' => 'is_user_logged_in',
                'args'                => $editable_args,
                'iarf_mcp'            => array(
                    'summary' => 'Update fields on an existing Network calendar event.',
                    'semantics' => 'merge',
                    'patch_supported' => false,
                    'side_effects' => 'Changes an approved event immediately and can reschedule its queued notifications.',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array($this, 'delete_item'),
                'permission_callback' => 'is_user_logged_in',
                'args'                => array(
                    'force' => array(
                        'type'        => 'boolean',
                        'default'     => false,
                        'description' => __('Required to be true for a hard delete; force=false trashes an unmanaged event. A managed worship occurrence is always soft-cancelled regardless of force.', 'iarf-network'),
                    ),
                    'delete_series' => array(
                        'type'          => 'boolean',
                        'default'       => false,
                        'description'   => __('If true and the event is part of a recurring series, the entire series will be deleted. Refused with 409 when any date retains worship links or belongs to a managed worship series; cancel managed dates individually with worship_series_revision instead.', 'iarf-network'),
                    ),
                    'reason' => array(
                        'type'          => 'string',
                        'description'   => __('If provided on an unmanaged delete, a rejection email will be sent to the event creator before deletion. A non-empty reason is refused for a managed worship cancellation, which never sends a notification.', 'iarf-network'),
                    ),
                    'worship_series_revision' => array(
                        'type'        => 'integer',
                        'minimum'     => 1,
                        'required'    => false,
                        'description' => __('Current managed worship-series revision from the staff edit GET. Required to cancel exactly one managed occurrence; a stale value returns 409. The occurrence row moves to trash and its series slot is marked cancelled; nothing is hard-deleted and no notification is sent.', 'iarf-network'),
                    ),
                ),
                'iarf_mcp'            => array(
                    'summary' => 'Trash an event, permanently delete an event or recurring series with force=true, or cancel exactly one managed worship occurrence, after reading it and resolving the exact numeric ID and current managed revision.',
                    'side_effects' => 'Without force=true, moves an unmanaged event to trash, where a restore brings it back. With force=true, permanently deletes unmanaged event records and related event notification state. A managed worship occurrence is soft-cancelled: its native row moves to trash and its durable series slot is marked cancelled in one verified transaction, with no notification.',
                ),
            ),
            'schema' => array($this, 'get_public_item_schema'),
        ));

        $revision_base = '/worship-series/(?P<recurrence_id>rec-[a-z0-9]{1,32})';
        register_rest_route($this->namespace, $revision_base . '/revision-preview', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'preview_managed_series_revision'),
                'permission_callback' => array($this, 'managed_series_revision_permissions_check'),
                'args'                => $this->worship_series_revision_preview_args(),
                'iarf_mcp'            => array(
                    'summary' => 'Preview a non-destructive revision of a managed worship series. Staff only.',
                    'side_effects' => 'none',
                ),
            ),
        ));
        register_rest_route($this->namespace, $revision_base . '/revise', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'apply_managed_series_revision'),
                'permission_callback' => array($this, 'managed_series_revision_permissions_check'),
                'args'                => $this->worship_series_revision_apply_args(),
                'iarf_mcp'            => array(
                    'summary' => 'Apply one reviewed non-destructive revision of a managed worship series. Staff only.',
                    'semantics' => 'apply',
                    'side_effects' => 'Moves or cancels future occurrences and may create explicitly reviewed ones. Preserves native IDs, history and cancellation markers. No automatic notifications.',
                    'idempotency' => 'Fenced by expected_revision and preview_fingerprint. A stale or repeated request returns 409; read the current series before retrying.',
                ),
            ),
        ));
    }

    /** Fields the embedded worship month grid draws (see calendar.js). */
    private const WORSHIP_GRID_FIELDS = array(
        'id',
        'title',
        'event_type',
        'event_url',
        'use_override_link',
        'override_link',
        'start_date',
        'end_date',
        'all_day',
        'event_timezone',
        'sessions',
    );

    /**
     * Parse a _fields value into a flat list of lower-case field names.
     *
     * @param mixed $raw Raw _fields parameter (string or array).
     * @return array<int,string>
     */
    private function parse_fields_list($raw) {
        if (null === $raw || '' === $raw || array() === $raw) {
            return array();
        }
        if (!is_array($raw) && !is_scalar($raw)) {
            return array();
        }
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $fields = array();
        foreach ($parts as $part) {
            if (!is_scalar($part)) {
                continue;
            }
            foreach (explode(',', (string) $part) as $field) {
                $field = strtolower(trim($field));
                if ('' !== $field) {
                    $fields[] = $field;
                }
            }
        }
        return $fields;
    }

    /**
     * The requested fields when this is a worship grid request: _fields is
     * present and every requested field is a grid field (a bare grid field,
     * or sessions.<grid field>). Null for every other request.
     *
     * @param WP_REST_Request $request Request object.
     * @return array<int,string>|null
     */
    private function worship_grid_request_fields($request) {
        $fields = $this->parse_fields_list($request->get_param('_fields'));
        if (empty($fields)) {
            return null;
        }
        foreach ($fields as $field) {
            if (in_array($field, self::WORSHIP_GRID_FIELDS, true)) {
                continue;
            }
            if (0 === strpos($field, 'sessions.')) {
                $sub = substr($field, strlen('sessions.'));
                if ('sessions' !== $sub && in_array($sub, self::WORSHIP_GRID_FIELDS, true)) {
                    continue;
                }
            }
            return null;
        }
        return $fields;
    }

    /**
     * Whether this request is a worship grid request: the worship preset
     * with _fields naming only grid fields. Only such a request may use
     * the larger grid page size; every other request keeps the usual cap.
     *
     * @param mixed $request Request object, or anything else.
     * @return bool
     */
    private function is_worship_grid_request($request) {
        if (!is_object($request) || !method_exists($request, 'get_param')) {
            return false;
        }
        if (!class_exists('IARF_Cal_Worship_Query')) {
            return false;
        }
        return IARF_Cal_Worship_Query::PRESET_WORSHIP === IARF_Cal_Worship_Query::preset($request)
            && null !== $this->worship_grid_request_fields($request);
    }

    /**
     * Requested grid fields plus the timezone fields
     * add_timezone_if_date_requested() would add for a date request.
     *
     * @param array<int,string> $fields Parsed requested fields.
     * @return array<int,string>
     */
    private function worship_grid_effective_fields($fields) {
        $effective = $fields;
        $date_fields = array(
            'start_date', 'end_date', 'start_date_local', 'end_date_local',
            'registration_deadline', 'registration_deadline_local',
            'recurrence_end_date',
        );
        if (array_intersect($date_fields, $fields) && !in_array('event_timezone', $fields, true)) {
            $effective[] = 'event_timezone';
        }
        $session_date_requested = false;
        $has_session_timezone = false;
        foreach ($fields as $field) {
            if (0 === strpos($field, 'sessions.')) {
                $session_field = substr($field, strlen('sessions.'));
                if (in_array($session_field, $date_fields, true)) {
                    $session_date_requested = true;
                }
                if ('event_timezone' === $session_field) {
                    $has_session_timezone = true;
                }
            }
        }
        if ($session_date_requested && !$has_session_timezone) {
            $effective[] = 'sessions.event_timezone';
        }
        return $effective;
    }

    /**
     * Whether the fast grid builder cannot reproduce the full path for this
     * row. Parents and sessions are prepared recursively by the full path
     * (session inheritance, visibility filtering, the sessions field
     * filter), and archived/private titles gain a prefix for editors there.
     *
     * @param object $event Stored event row.
     * @return bool
     */
    private function worship_grid_item_needs_full_path($event) {
        if (!is_object($event)) {
            return true;
        }
        $event_type = (string) ($event->event_type ?? '');
        if ('parent' === $event_type || 'session' === $event_type) {
            return true;
        }
        if (!empty($event->sessions)) {
            return true;
        }
        $status = (string) ($event->status ?? '');
        return 'archived' === $status || 'private' === $status;
    }

    /**
     * Build one grid item from the stored row, field for field as the full
     * path returns it: stored values verbatim (title encoding included),
     * event_url through the same helper the full path uses, and the two
     * schema boolean fields cast exactly as prepare_item_for_response()
     * casts them (only when isset, so a stored null stays null).
     *
     * @param object            $event  Stored event row.
     * @param array<int,string> $fields Effective requested fields.
     * @return array<string,mixed>
     */
    private function worship_grid_item($event, $fields) {
        $session_fields = array();
        foreach ($fields as $field) {
            if (0 === strpos($field, 'sessions.')) {
                $session_fields[] = substr($field, strlen('sessions.'));
            }
        }
        $boolean_fields = array('all_day', 'use_override_link');
        if (in_array('sessions', $fields, true)) {
            $session_fields = array();
        }
        $item = array();
        $sessions_added = false;
        foreach ($fields as $field) {
            if (0 === strpos($field, 'sessions.')) {
                if (!$sessions_added) {
                    $sessions_added = true;
                    if (property_exists($event, 'sessions')) {
                        $item['sessions'] = $this->worship_grid_sessions($event, $session_fields);
                    }
                }
                continue;
            }
            if ('sessions' === $field) {
                $sessions_added = true;
                if (property_exists($event, 'sessions')) {
                    $item['sessions'] = $this->worship_grid_sessions($event, array());
                }
                continue;
            }
            if ('event_url' === $field) {
                $item['event_url'] = IARF_Cal_Helpers::get_event_url($event);
                continue;
            }
            if (!property_exists($event, $field)) {
                continue;
            }
            $value = $event->{$field};
            if (in_array($field, $boolean_fields, true) && isset($value)) {
                $value = (bool) $value;
            }
            $item[$field] = $value;
        }
        return $item;
    }

    /**
     * The sessions value for a fast-path row: the stored query always
     * attaches an (empty, for these rows) sessions list. Non-empty sessions
     * take the full path, so only the empty form is built here.
     *
     * @param object            $event          Stored event row.
     * @param array<int,string> $session_fields Requested session sub-fields.
     * @return array<int,array<string,mixed>>
     */
    private function worship_grid_sessions($event, $session_fields) {
        $sessions = is_array($event->sessions) ? $event->sessions : array();
        if (empty($session_fields)) {
            return array_values($sessions);
        }
        $reduced = array();
        foreach ($sessions as $session) {
            $session = (array) $session;
            $entry = array();
            foreach ($session_fields as $field) {
                if (array_key_exists($field, $session)) {
                    $entry[$field] = $session[$field];
                }
            }
            $reduced[] = $entry;
        }
        return $reduced;
    }

    /**
     * Get a collection of items.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function get_items($request) {
        $preset = IARF_Cal_Worship_Query::preset($request);
        $worship_args = null;
        if (IARF_Cal_Worship_Query::PRESET_WORSHIP === $preset) {
            $worship_args = IARF_Cal_Worship_Query::collection_args($request);
            if (is_wp_error($worship_args)) {
                return $worship_args;
            }
        }

        $cache_key = '';
        if (iarf_cal_public_events_cache_params_are_safe($request)) {
            $rm_version = IARF_Cal_Worship_Catalogue::cache_version();
            $cache_parts = array_merge(
                $request->get_params(),
                array('_rm_cache_version' => '' === $rm_version ? 'unavailable' : $rm_version)
            );
            $cache_type = IARF_Cal_Worship_Query::PRESET_WORSHIP === $preset ? 'rest_events_worship' : 'rest_events';
            $cache_key = iarf_cal_public_cache_key($cache_type, $cache_parts);
            $cached = iarf_cal_public_cache_get($cache_key);
            if (is_array($cached) && array_key_exists('data', $cached)) {
                return new WP_REST_Response($cached['data'], 200);
            }
        }

        // Direct controller calls and malformed clients must not turn missing
        // REST defaults into a negative LIMIT or an invalid page offset.
        $raw_per_page = $request['per_page'] ?? null;
        $raw_page     = $request['page'] ?? null;
        $per_page     = $this->sanitize_per_page( is_scalar( $raw_per_page ) ? $raw_per_page : 50, $request );
        $page         = max( 1, absint( is_scalar( $raw_page ) ? $raw_page : 1 ) );
        $orderby      = isset( $request['orderby'] ) && is_scalar( $request['orderby'] ) ? sanitize_key( (string) $request['orderby'] ) : 'start_date';
        $order        = isset( $request['order'] ) && is_scalar( $request['order'] ) ? strtoupper( sanitize_key( (string) $request['order'] ) ) : 'ASC';
        $orderby      = '' !== $orderby ? $orderby : 'start_date';
        $order        = in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'ASC';
        $comma_list = static function( $value, $sanitize ) {
            if ( ! is_string( $value ) || '' === trim( $value ) ) {
                return array();
            }
            return array_map( $sanitize, explode( ',', $value ) );
        };

        $args = array(
            'status'            => 'approved',
            'upcoming'          => isset($request['upcoming']) && is_scalar($request['upcoming']) ? rest_sanitize_boolean($request['upcoming']) : null,
            'limit'             => $per_page,
            'offset'            => ( $page - 1 ) * $per_page,
            'orderby'           => $orderby,
            'order'             => $order,
            'categories'        => $comma_list( $request['categories'] ?? '', 'intval' ),
            'organisers'        => $comma_list( $request['organisers'] ?? '', 'sanitize_text_field' ),
            'working_group'     => ! empty( $request['working_group'] ) && is_scalar( $request['working_group'] ) ? absint( $request['working_group'] ) : '',
            'search'            => isset( $request['search'] ) && is_scalar( $request['search'] ) ? sanitize_text_field( (string) $request['search'] ) : '',
            'tags'              => $comma_list( $request['tags'] ?? '', 'sanitize_text_field' ),
            'country'           => ! empty( $request['country'] ) && is_scalar( $request['country'] ) ? sanitize_text_field( (string) $request['country'] ) : '',
            'start_date_after'  => ! empty( $request['start_date_after'] ) && is_scalar( $request['start_date_after'] ) ? sanitize_text_field( (string) $request['start_date_after'] ) : '',
            'start_date_before' => ! empty( $request['start_date_before'] ) && is_scalar( $request['start_date_before'] ) ? sanitize_text_field( (string) $request['start_date_before'] ) : '',
            'end_date_after'    => ! empty( $request['end_date_after'] ) && is_scalar( $request['end_date_after'] ) ? sanitize_text_field( (string) $request['end_date_after'] ) : '',
            'highlighted'       => isset($request['highlighted']) && is_scalar($request['highlighted']) ? rest_sanitize_boolean($request['highlighted']) : null,
            'recurrence_id'     => isset($request['recurrence_id']) && is_scalar($request['recurrence_id']) ? sanitize_text_field((string) $request['recurrence_id']) : '',
            'prioritize_highlighted' => false,
        );

        if ($args['start_date_after'] || $args['start_date_before'] || $args['end_date_after']) {
            $args['upcoming'] = null; // Date range filters override upcoming filter.
        }

        // If fetching past events, default to descending order by start date.
        if (isset($args['upcoming']) && false === $args['upcoming']) {
            if (empty($request['orderby'])) {
                $args['orderby'] = 'start_date';
            }
            if (empty($request['order'])) {
                $args['order'] = 'DESC';
            }
        }

        if (is_array($worship_args)) {
            // The explicit worship preset owns category selection, the public
            // audience boundary, dated-occurrence requirement and link scope.
            $args['categories'] = $worship_args['categories'];
            $args['categories_exclude'] = $worship_args['categories_exclude'];
            $args['worship_link_sql'] = $worship_args['worship_link_sql'];
            $args['public_only'] = !empty($worship_args['public_only']);
            $args['requires_start_date'] = !empty($worship_args['requires_start_date']);
            $args['single_events_only'] = !empty($worship_args['single_events_only']);
        } elseif (IARF_Cal_Worship_Query::PRESET_GENERAL === $preset) {
            $args['categories_exclude'] = IARF_Cal_Worship_Query::general_exclusion();
        }

        $events = IARF_Cal_Database::get_events_with_categories($args);
        if (is_array($worship_args) && ( ! is_array($events) || ( is_object($GLOBALS['wpdb'] ?? null) && '' !== (string) $GLOBALS['wpdb']->last_error ) )) {
            return new WP_Error(
                'iarf_cal_worship_query_failed',
                __('The worship calendar is temporarily unavailable.', 'iarf-network'),
                array('status' => 503)
            );
        }
        if (!is_array($events)) $events = array();

        // Worship month grid: when every requested field is one the grid
        // draws, answer from the stored row without the full per-event
        // preparation (images, tags, LMS enrolment, contact and worship-link
        // projection). The query above is unchanged, so visibility,
        // ordering and pagination are identical; the public cache key is
        // built from all request params, so a _fields request already gets
        // its own entry. If any row in the page is one the fast path
        // cannot reproduce exactly (a parent/session, a row with sessions,
        // or a status whose title the full path prefixes for editors),
        // the whole request is served through the full path below, with
        // core's _fields filtering, exactly as a non-grid _fields request
        // is. There is no per-item fallback.
        $grid_fields = IARF_Cal_Worship_Query::PRESET_WORSHIP === $preset
            ? $this->worship_grid_request_fields($request)
            : null;
        $use_grid_fast_path = null !== $grid_fields;
        if ($use_grid_fast_path) {
            foreach ($events as $event) {
                if ($this->worship_grid_item_needs_full_path($event)) {
                    $use_grid_fast_path = false;
                    break;
                }
            }
        }
        if ($use_grid_fast_path) {
            $effective_fields = $this->worship_grid_effective_fields($grid_fields);
            if ($effective_fields !== $grid_fields && method_exists($request, 'set_param')) {
                // Mirror add_timezone_if_date_requested(), which the full
                // path runs inside prepare_item_for_response().
                $request->set_param('_fields', implode(',', $effective_fields));
            }
            $data = array();
            foreach ($events as $event) {
                // The grid copies override_link from the stored row, so the viewer's
                // projection has to run before the copy.
                $data[] = $this->worship_grid_item(
                    IARF_Cal_Meeting_Links::project($event, IARF_Cal_Database::current_user_has_member_access()),
                    $effective_fields
                );
            }
        } else {
            IARF_Cal_Helpers::prewarm_lms_enrollments($events);
            IARF_Cal_Helpers::prewarm_contributors($events);
            if (class_exists('IARF_LMS_Published_Calendar_Image_Service')) IARF_LMS_Published_Calendar_Image_Service::remember_listing_snapshots($events);
            $event_ids = array_map(static function ($event) {
                return (int) ($event->id ?? 0);
            }, $events);
            IARF_Cal_Worship_Query::preload_links($event_ids);
            $tag_event_ids = $event_ids;
            foreach ($events as $event) {
                foreach ((array) ($event->sessions ?? array()) as $session) {
                    $tag_event_ids[] = (int) ($session->id ?? 0);
                }
            }
            $tags_by_event = IARF_Cal_Database::get_event_tags_for_events($tag_event_ids);
            $data   = array();
            foreach ($events as $event) {
                $prepared_event = IARF_Cal_Helpers::prepare_event_for_display($event, null, $tags_by_event);
                $item   = $this->prepare_item_for_response($prepared_event, $request);
                $data[] = $this->prepare_response_for_collection($item);
            }
        }

        if (class_exists('IARF_LMS_Published_Calendar_Image_Service')) IARF_LMS_Published_Calendar_Image_Service::forget_listing_snapshots();
        // The summary is a projection of the same answer, so it is cached under its own key (the request
        // params, fields included, make up the key) and an answer without it is not touched.
        $data = IARF_Cal_Event_Summary::project_collection($data, $request);
        if ($cache_key) {
            iarf_cal_public_cache_set($cache_key, array('data' => $data));
        }

        return new WP_REST_Response($data, 200);
    }

    /**
     * The events the current person may load as the template of a new event, for the Add Event window. The answer is
     * private to the person and is not cached.
     *
     * @param WP_REST_Request $request Request with an optional search.
     * @return WP_REST_Response
     */
    public function get_event_templates($request) {
        $response = rest_ensure_response(array(
            'items' => IARF_Cal_Event_Templates::list_for_user(get_current_user_id(), (string) $request->get_param('search')),
        ));
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    /**
     * Get one item from the collection.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function get_item_permissions_check($request) {
        $context = $request->get_param('context') ?: 'view';
        $event = $this->read_event_for_response((int) $request['id'], $context);
        if (!$event) {
            return new WP_Error('rest_not_found', __('Event not found.', 'iarf-network'), array('status' => 404));
        }

        return true;
    }

    public function get_item($request) {
        $context = $request->get_param('context') ?: 'view';
        $event = $this->read_event_for_response((int) $request['id'], $context);
        if (!$event) {
            return new WP_Error('rest_not_found', __('Event not found.', 'iarf-network'), array('status' => 404));
        }
        $event = IARF_Cal_Helpers::prepare_event_for_display($event);
        $response = $this->prepare_item_for_response($event, $request);
        return $response;
    }

    /**
     * Read one event for a GET using the normal visibility rules plus the one
     * narrow staff case below.
     *
     * @param int    $event_id Native event ID.
     * @param string $context  Requested context.
     * @return object|null
     */
    private function read_event_for_response($event_id, $context) {
        $event = IARF_Cal_Database::get_viewable_event((int) $event_id, $context);
        if ($this->is_managed_cancelled_occurrence($event)) {
            // A retained cancelled managed occurrence is a staff edit-context
            // record only. The ordinary visibility rules would let its creator
            // read a trashed row, so this narrower gate replaces them for this
            // exact lifecycle state.
            return ('edit' === (string) $context && IARF_Cal_Database::current_user_can_moderate_events()) ? $event : null;
        }
        if ($event) {
            return $event;
        }
        return $this->staff_managed_cancelled_event($event_id, $context);
    }

    /**
     * Staff read of one retained, cancelled managed occurrence.
     *
     * A trashed native row is not viewable under the ordinary Calendar rules,
     * so staff need an explicit read to open the retained cancelled date and
     * restore it. This grants exactly that: edit context, edit_posts, native
     * status=trash, a readable managed header and a cancelled slot for this ID.
     * Every other trashed or non-staff read stays a 404, so no public, member
     * or list route is widened.
     *
     * @param int    $event_id Native event ID.
     * @param string $context  Requested context.
     * @return object|null
     */
    private function staff_managed_cancelled_event($event_id, $context) {
        // Staff are approved editors. An editor whose account is not approved is a visitor here.
        if ('edit' !== (string) $context || !IARF_Cal_Database::current_user_has_member_access() || !IARF_Cal_Database::current_user_can_moderate_events()) {
            return null;
        }
        try {
            $event = IARF_Cal_Database::get_event_checked((int) $event_id);
        } catch (Throwable $error) {
            return null;
        }
        if (is_wp_error($event) || !is_object($event)) {
            return null;
        }
        return $this->is_managed_cancelled_occurrence($event) ? $event : null;
    }

    /**
     * Whether one row is a trashed native row with a matching cancelled slot.
     *
     * @param object|null $event Native row, or null.
     * @return bool
     */
    private function is_managed_cancelled_occurrence($event) {
        if (!is_object($event) || 'trash' !== (string) ($event->status ?? '')) {
            return false;
        }
        $recurrence_id = trim((string) ($event->recurrence_id ?? ''));
        if ('' === $recurrence_id) {
            return false;
        }
        try {
            $header = $this->managed_series_header($recurrence_id);
        } catch (Throwable $error) {
            return false;
        }
        if (!is_array($header)) {
            return false;
        }
        $slot_index = $this->managed_slot_index($header, (int) $event->id);
        return null !== $slot_index && true === ($header['slots'][ $slot_index ]['cancelled'] ?? false);
    }

    /**
     * Create one item from the collection.
     *
     * A new recurring worship series is the only create that is idempotent by
     * contract. Every other create, including a generic recurring series that
     * sends an explicit empty worship_links list, keeps its previous behaviour.
     *
     * @param WP_REST_Request $request           Full details about the request.
     * @param string|null     $recurrence_id     Existing series identity for an internal rebuild.
     * @param string|null     $content_language  Internal content language override.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function create_item($request, $recurrence_id = null, $content_language = null) {
        $params = $request->get_params();
        $is_recurring = isset($params['is_recurring']) && rest_sanitize_boolean($params['is_recurring']);
        $has_sessions = isset($params['has_sessions']) && rest_sanitize_boolean($params['has_sessions']);
        $links = $params['worship_links'] ?? null;
        $has_link_set = is_array($links) && !empty($links);
        $internal = $this->internal_recurring_replace || null !== $recurrence_id;
        $rule_supplied = array_key_exists('worship_recurrence_rule', $params);

        // The canonical rule object is meaningful only for a new, explicitly
        // recurring single event with a non-empty link set. Every other create
        // shape must refuse it instead of ignoring it.
        if ($rule_supplied && ($internal || !$is_recurring || $has_sessions || !$has_link_set)) {
            return $this->worship_recurrence_rule_context_error();
        }

        // Every new linked recurring series, whether it uses the legacy weekly
        // fields or the structured recurrence rule, takes its access route
        // only from the published worship offerings. Refuse native access fields
        // and obvious room addresses before a claim is taken. Internal series
        // rebuilds and single linked events keep their existing contract.
        $new_linked_series = !$internal && $is_recurring && !$has_sessions && $has_link_set;
        if ($new_linked_series) {
            $public_field_error = $this->linked_series_public_field_error($params);
            if (is_wp_error($public_field_error)) {
                return $public_field_error;
            }
        }

        if ($rule_supplied) {
            // WordPress object-schema sanitization keeps only known property
            // names, so an unknown rule key is silently dropped before the
            // planner can reject it. Check the raw JSON object as well.
            $raw_rule_error = $this->raw_worship_recurrence_rule_shape_error($request);
            if (is_wp_error($raw_rule_error)) {
                return $raw_rule_error;
            }
        }

        if ($internal || !$is_recurring || $has_sessions || !$has_link_set) {
            return $this->perform_create_item($request, $recurrence_id, $content_language);
        }

        return $this->create_linked_series_idempotent($request, $params, $content_language);
    }

    /**
     * Refuse unsafe public access fields on a new linked recurring series.
     *
     * A linked series exposes only the typed, eligible worship offerings as its
     * access route. Native online_link and override_link are therefore refused
     * even when they look like ordinary public join URLs, and other publicly
     * projected text or URL fields are refused when they carry an obvious room
     * address or room credential. Ordinary informational links stay allowed.
     * Errors name the field only; supplied values are never echoed.
     *
     * @param array<string,mixed> $params Normalized request parameters.
     * @return true|WP_Error
     */
    private function linked_series_public_field_error($params) {
        foreach (array('online_link', 'override_link') as $field) {
            if (array_key_exists($field, $params) && is_scalar($params[$field]) && '' !== trim((string) $params[$field])) {
                return $this->linked_series_public_field_unsafe_error($field);
            }
        }
        if (!empty($params['use_override_link']) && rest_sanitize_boolean($params['use_override_link'])) {
            return $this->linked_series_public_field_unsafe_error('use_override_link');
        }
        return $this->public_field_room_or_secret_error($params);
    }

    /**
     * Refuse stored native access fields on a recurring row.
     *
     * A row may predate the linked-series policy. Once typed worship links are
     * attached, a stored online_link or override action would publish a second
     * access route, so the mutation fails closed until those fields are
     * cleared through a normal event edit.
     *
     * @param object $event Stored event row.
     * @return true|WP_Error
     */
    private function stored_linked_series_access_error($event) {
        foreach (array('online_link', 'override_link') as $field) {
            if (is_scalar($event->{$field} ?? null) && '' !== trim((string) $event->{$field})) {
                return $this->linked_series_public_field_unsafe_error($field);
            }
        }
        if (!empty($event->use_override_link)) {
            return $this->linked_series_public_field_unsafe_error('use_override_link');
        }
        return true;
    }

    /**
     * Refuse room addresses or credentials in effective public event fields.
     *
     * Only high-confidence room URLs and explicit credential patterns are
     * rejected. This is not complete secret detection and deliberately leaves
     * ordinary public informational links and prose alone. Supplied parameter
     * values take precedence over the stored row.
     *
     * @param array<string,mixed> $params Supplied request parameters.
     * @param object|null         $event  Stored event row for omitted fields.
     * @return true|WP_Error
     */
    private function public_field_room_or_secret_error($params, $event = null) {
        $effective = static function ($field) use ($params, $event) {
            if (array_key_exists($field, $params)) {
                return $params[$field];
            }
            return is_object($event) ? ($event->{$field} ?? null) : null;
        };

        foreach (array('title', 'description', 'location_detail', 'organiser_detail', 'contact_person') as $field) {
            $value = $effective($field);
            if (is_scalar($value) && $this->public_text_contains_room_or_secret((string) $value)) {
                return $this->linked_series_public_field_unsafe_error($field);
            }
        }

        $organisers = $effective('organisers');
        if (is_string($organisers) && '' !== trim($organisers)) {
            $decoded = json_decode($organisers, true);
            $organisers = is_array($decoded) ? $decoded : array($organisers);
        }
        if (is_array($organisers)) {
            foreach ($organisers as $organiser) {
                if (is_scalar($organiser) && $this->public_text_contains_room_or_secret((string) $organiser)) {
                    return $this->linked_series_public_field_unsafe_error('organisers');
                }
            }
        }

        foreach (array('read_more_link', 'course_link', 'registration_link', 'image_url', 'video_url') as $field) {
            $value = $effective($field);
            if (is_scalar($value) && '' !== trim((string) $value) && $this->public_room_or_secret_url((string) $value)) {
                return $this->linked_series_public_field_unsafe_error($field);
            }
        }

        return true;
    }

    /**
     * Uniform, value-free error for an unsafe public field.
     *
     * @param string $field Offending field name.
     * @return WP_Error
     */
    private function linked_series_public_field_unsafe_error($field) {
        return new WP_Error(
            'iarf_cal_worship_series_direct_link_unsupported',
            __('A linked worship series takes its access route only from the published directory offerings. Remove online_link, override_link and any direct room address or room credential from public event fields: it would be published outside the directory audience.', 'iarf-network'),
            array('status' => 400, 'path' => '/' . (string) $field, 'field' => (string) $field)
        );
    }

    /**
     * Detect an obvious direct room URL or a URL carrying a room secret.
     *
     * Prefers the shared pure worship policy when it is loaded. The narrow local
     * fallback keeps the guard closed without a cross-plugin file dependency.
     * It recognises the main join surfaces and named credential parameters,
     * never contacts a remote service and is not a complete URL classifier.
     *
     * @param string $url Untrusted URL.
     * @return bool
     */
    private function public_room_or_secret_url($url) {
        $url = trim((string) $url);
        if ('' === $url) {
            return false;
        }
        // Userinfo carries a credential even when the rest of the URL is an
        // ordinary public page.
        if (preg_match('#^(?:[a-z][a-z0-9+.-]*:)?//[^/@\s]*@#i', $url)) {
            return true;
        }
        $source = IARF_Cal_Worship_Catalogue::source();
        $decided = null === $source ? null : $source->is_room_or_secret_url($url);
        if (null !== $decided) {
            return $decided;
        }
        if (strlen($url) > 4096) {
            return false;
        }

        $url = str_ireplace('&amp;', '&', $url);
        $url = str_replace(array("\t", "\n", "\r", '\\'), array('', '', '', '/'), $url);
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 0 === strpos($url, '//') ? 'https:' . $url : ('/' === substr($url, 0, 1) ? $url : 'https://' . $url);
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ('http' !== $scheme && 'https' !== $scheme) {
            return false;
        }

        $decode = static function ($value) {
            for ($pass = 0; $pass < 3; ++$pass) {
                $decoded = rawurldecode((string) $value);
                if ($decoded === $value) {
                    break;
                }
                $value = $decoded;
            }
            return (string) $value;
        };

        $host = strtolower(rtrim($decode($parts['host'] ?? ''), '.'));
        $path = strtolower('/' . ltrim($decode($parts['path'] ?? ''), '/'));
        $segments = array_values(array_filter(explode('/', trim($path, '/')), static function ($segment) {
            return '' !== $segment;
        }));
        $first = $segments[0] ?? '';
        $second = $segments[1] ?? '';
        $third = $segments[2] ?? '';
        $is_host = static function ($host, $domain) {
            return $host === $domain || str_ends_with($host, '.' . $domain);
        };

        foreach (array('zoom.us', 'zoom.com', 'zoomgov.com') as $domain) {
            if (!$is_host($host, $domain)) {
                continue;
            }
            if (in_array($first, array('j', 'my', 'w'), true) && '' !== $second) {
                return true;
            }
            if ('join' === $first && '' !== $second) {
                return true;
            }
            if ('wc' === $first && (('join' === $second && '' !== $third) || ('' !== $second && 'join' === $third))) {
                return true;
            }
        }
        if ('meet.google.com' === $host) {
            if (1 === count($segments) && preg_match('/^[a-z]{3}-[a-z]{4}-[a-z]{3}$/', $first)) {
                return true;
            }
            if ('lookup' === $first && '' !== $second) {
                return true;
            }
        }
        if ($is_host($host, 'teams.microsoft.com') && 'l' === $first && 'meetup-join' === $second) {
            return true;
        }
        if ('teams.live.com' === $host && 'meet' === $first && '' !== $second) {
            return true;
        }
        if ('meet.jit.si' === $host && '' !== $first) {
            return true;
        }

        $has_secret = static function ($value, $is_fragment) use ($decode) {
            if ($is_fragment) {
                $value = $decode($value);
                $query_at = strpos($value, '?');
                if (false !== $query_at) {
                    $value = substr($value, $query_at + 1);
                }
            }
            $pairs = preg_split('/[&;]/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
            if (false === $pairs) {
                return false;
            }
            foreach ($pairs as $pair) {
                $pair = $decode($pair);
                $equals = strpos($pair, '=');
                if (false === $equals) {
                    continue;
                }
                $key = strtolower(trim(substr($pair, 0, $equals)));
                $key = preg_replace('/\[.*$/', '', $key) ?? $key;
                if ('' === $key || '' === trim(substr($pair, $equals + 1))) {
                    continue;
                }
                if (in_array($key, array('pwd', 'password', 'passcode', 'meeting_password', 'meeting_passcode', 'access_token', 'auth_token', 'id_token', 'token', 'jwt'), true)) {
                    return true;
                }
            }
            return false;
        };

        return $has_secret($parts['query'] ?? '', false) || $has_secret($parts['fragment'] ?? '', true);
    }

    /**
     * Detect an embedded room URL or an explicit numeric room passcode in text.
     *
     * Prefers the shared pure worship policy when it is loaded; otherwise uses the
     * same two high-confidence signals locally. Ordinary prose and informational
     * links are not treated as secrets.
     *
     * @param string $text Untrusted public text.
     * @return bool
     */
    private function public_text_contains_room_or_secret($text) {
        $text = (string) $text;
        if ('' === trim($text)) {
            return false;
        }
        $source = IARF_Cal_Worship_Catalogue::source();
        $decided = null === $source ? null : $source->text_contains_room_or_secret($text);
        if (null !== $decided) {
            return $decided;
        }

        $urls = array();
        if (preg_match_all('~https?://[^\s<>"\'`\x00-\x1f\x7f]+~i', $text, $urls) > 0) {
            foreach ($urls[0] as $candidate) {
                $candidate = rtrim((string) $candidate, '.,;:!?)]}\'"”’»');
                if ('' !== $candidate && $this->public_room_or_secret_url($candidate)) {
                    return true;
                }
            }
        }

        $labels = array();
        if (
            preg_match_all('/\b(?:meeting[ \t]+)?(?:pass[ \t]*codes?|passwords?|pwd)\b[ \t]*(?:is|:|=|\x{2013}|\x{2014}|-)?[ \t]*([0-9][0-9 \t-]{2,})/iu', $text, $labels) > 0
        ) {
            foreach ($labels[1] as $digits) {
                $count = preg_match_all('/[0-9]/', (string) $digits);
                if (false === $count || $count < 4) {
                    continue;
                }
                $compact = preg_replace('/[ \t]/', '', (string) $digits) ?? '';
                if (preg_match('/^[0-9]{4}-[0-9]{1,2}-[0-9]{1,2}$/', $compact)) {
                    continue;
                }
                return true;
            }
        }

        return false;
    }

    /**
     * Validate the raw JSON recurrence-rule object before schema sanitization.
     *
     * WordPress object-schema sanitization returns only the property names it
     * knows, so an unknown key is silently dropped and a typo can become a
     * valid, different rule. The planner rejects unknown keys when it sees
     * them, so this reads the raw JSON body again and refuses the same names
     * before the sanitized payload can hide them. A non-object rule is left to
     * the normal validation path, and requests without a JSON rule object are
     * untouched.
     *
     * @param WP_REST_Request $request Full request.
     * @return true|WP_Error
     */
    private function raw_worship_recurrence_rule_shape_error($request) {
        if (!is_object($request) || !method_exists($request, 'get_json_params')) {
            return true;
        }
        try {
            $json = $request->get_json_params();
        } catch (Throwable $error) {
            return true;
        }
        if (!is_array($json) || !array_key_exists('worship_recurrence_rule', $json)) {
            return true;
        }
        $rule = $json['worship_recurrence_rule'];
        if (!is_array($rule)) {
            return true;
        }
        if (!class_exists('IARF_Cal_Worship_Recurrence')) {
            return true;
        }
        $allowed = IARF_Cal_Worship_Recurrence::RULE_KEYS;
        foreach (array_keys($rule) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return $this->raw_worship_recurrence_rule_unknown_key_error((string) $key);
            }
        }
        if (isset($rule['byordinal']) && is_array($rule['byordinal'])) {
            foreach ($rule['byordinal'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                foreach (array_keys($item) as $key) {
                    if (!is_string($key) || !in_array($key, array('weekday', 'ordinal'), true)) {
                        return $this->raw_worship_recurrence_rule_unknown_key_error('byordinal.' . (string) $key);
                    }
                }
            }
        }
        return true;
    }

    /**
     * Unknown raw rule field.
     *
     * @param string $field Raw field name.
     * @return WP_Error
     */
    private function raw_worship_recurrence_rule_unknown_key_error($field) {
        return new WP_Error(
            'iarf_cal_worship_recurrence_rule_unknown_key',
            sprintf(
                /* translators: %s: unsupported rule field name. */
                __('The recurrence rule contains the unsupported field "%s".', 'iarf-network'),
                $field
            ),
            array('status' => 400, 'path' => '/worship_recurrence_rule', 'field' => $field)
        );
    }

    /**
     * Create a new linked worship series under one stable caller retry key.
     *
     * A site-scoped worship publication advisory lock is acquired before the
     * per-series lock and held across the claim, the series existence check,
     * the overlap recheck, the existing creation implementation and the replay
     * receipt. The fixed order is publication lock then series lock; no other
     * path acquires them in reverse, so this cannot invert. It serialises the
     * new linked-series create paths against each other, which makes the
     * checked overlap read a fence for those creates. It does not serialise
     * ordinary single-event writes, per-occurrence link edits or separate
     * offering identities, and it is not universal duplicate prevention.
     *
     * A fresh claim never overwrites an existing native series identity. A
     * pre-write failure (checked read error or a proven row/header collision)
     * releases the key without effects so the caller can retry or inspect the
     * reported rows deterministically. Any ambiguous or partial outcome after
     * writing starts keeps the claim and reports recovery state instead of
     * silently retrying or repairing.
     *
     * The ledger has a seven-day TTL. The persisted event rows are the longer
     * lived fence, but after every row for a series is removed and the ledger
     * row has expired there is no permanent guarantee against that same key
     * creating a new series. Different keys can still create overlapping
     * series where this route is not the writer; this path does not claim
     * universal deduplication.
     *
     * @param WP_REST_Request     $request          Full details about the request.
     * @param array<string,mixed> $params           Normalized request parameters.
     * @param string|null         $content_language Internal content language override.
     * @return WP_REST_Response|WP_Error
     */
    private function create_linked_series_idempotent($request, $params, $content_language = null) {
        // The normal link path requires this capability before validation. Do
        // it before the claim too, so a caller who cannot manage links can
        // never consume or reveal an existing replay receipt.
        if (!current_user_can('edit_posts')) {
            return new WP_Error('rest_forbidden', __('You do not have permission to set worship links.', 'iarf-network'), array('status' => 403));
        }

        if (!class_exists('IARF_Request_Idempotency_Store') || !class_exists('IARF_Request_Idempotency_Claim')) {
            return new WP_Error(
                'idempotency_unavailable',
                __('The recurring series cannot be created safely right now.', 'iarf-network'),
                array('status' => 503, 'retryable' => false)
            );
        }

        $raw_key = $params['idempotency_key'] ?? '';
        if (!is_scalar($raw_key) && null !== $raw_key) {
            return new WP_Error(
                'invalid_idempotency_key',
                __('idempotency_key must be a string.', 'iarf-network'),
                array('status' => 400, 'path' => '/idempotency_key')
            );
        }
        $key = IARF_Request_Idempotency_Store::key_from_request($request, array('idempotency_key' => (string) $raw_key));
        if (is_wp_error($key)) {
            return $key;
        }
        if ('' === $key) {
            return new WP_Error(
                'idempotency_required',
                __('Provide a stable idempotency_key or Idempotency-Key for a new recurring series with worship links.', 'iarf-network'),
                array('status' => 400, 'path' => '/idempotency_key')
            );
        }

        $recurrence_id = IARF_Cal_Worship_Query::series_recurrence_id_for_key($key);
        if (is_wp_error($recurrence_id)) {
            return $recurrence_id;
        }

        // A managed series must never be written without its verified header
        // store. This is checked before the ledger claim is consumed.
        if (!$this->linked_series_storage_is_available()) {
            return $this->linked_series_storage_unavailable_error();
        }

        // Resolve the published worship catalogue before the transaction opens.
        // The lookup can involve a loopback request; the request-local memo
        // makes the later per-occurrence validation reuse this result.
        $catalogue = IARF_Cal_Worship_Catalogue::fetch();
        if (is_wp_error($catalogue)) {
            return $catalogue;
        }

        $store = new IARF_Request_Idempotency_Store();
        $claim = null;
        $transaction = null;
        $transaction_open = false;

        // One site-scoped publication lock serialises every new linked-series
        // create before the narrower series lock. The order is always
        // publication then series; ordinary event, occurrence and cancellation
        // paths take only the series or event lock, so the order cannot invert.
        $publication_lock = $this->acquire_worship_publication_lock();
        if (is_wp_error($publication_lock)) {
            return $publication_lock;
        }

        $lock = null;
        try {
            $lock = IARF_Cal_Worship_Query::acquire_series_lock($recurrence_id);
            if (is_wp_error($lock)) {
                return $lock;
            }

            // The store hashes the normalized payload after removing every
            // idempotency_key field, so a body key and an equivalent header key
            // bind to the same operation without changing the request identity.
            $claim = $store->claim(get_current_user_id(), self::LINKED_SERIES_OPERATION, $key, $params);
            if (is_wp_error($claim)) {
                // A prior in-progress or ambiguous claim is already a stable
                // series identity. Name it so recovery never needs the raw key.
                if (in_array($claim->get_error_code(), array('idempotency_conflict', 'idempotency_in_progress', 'idempotency_recovery_required'), true)) {
                    $claim_data = (array) $claim->get_error_data();
                    $claim_data['worship_series'] = array(
                        'recurrence_id' => (string) $recurrence_id,
                        'event_ids'     => array(),
                    );
                    return new WP_Error($claim->get_error_code(), $claim->get_error_message(), $claim_data);
                }
                return $claim;
            }
            if (!$claim->is_fresh()) {
                return new WP_REST_Response($store->replay($claim), $claim->status());
            }

            $existing = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
            if (is_wp_error($existing)) {
                // Nothing has been written yet: release the key and report the
                // checked read error rather than freezing it as ambiguous.
                return $this->linked_series_prewrite_failure($store, $claim, $recurrence_id, $existing);
            }
            if (!empty($existing)) {
                // Another actor used this key, the ledger expired, or an earlier
                // attempt persisted rows. Never create or repair a second series.
                return $this->linked_series_prewrite_collision($store, $claim, $recurrence_id, $existing);
            }

            // A retained managed header is the durable identity fence even when
            // every native row was cancelled or hard-deleted after the ledger
            // TTL. No header is ever invented for a pre-existing native series.
            $managed_header = IARF_Cal_Worship_Series_Storage::get($recurrence_id);
            if (is_wp_error($managed_header)) {
                return $this->linked_series_prewrite_failure($store, $claim, $recurrence_id, $managed_header);
            }
            if (is_array($managed_header)) {
                $header_ids = array();
                foreach ($managed_header['slots'] as $slot) {
                    $header_ids[] = (int) $slot['event_id'];
                }
                return $this->linked_series_prewrite_collision($store, $claim, $recurrence_id, $header_ids);
            }

            // Open our own relation deferred-effect scope after every collision
            // check and before the native transaction. A nested scope is
            // refused by the relation helper and left untouched.
            $relation_scope = IARF_Cal_Worship_Relation::begin_deferred_relation_effects();
            if (is_wp_error($relation_scope)) {
                if (!$store->release_without_effects($claim)) {
                    return $this->linked_series_store_failed_error($recurrence_id);
                }
                return $relation_scope;
            }
            $this->linked_series_relation_scope = true;

            $this->linked_series_created_ids = array();
            $transaction = $this->begin_linked_series_transaction();
            if (is_wp_error($transaction)) {
                // Nothing was written, so our own (empty) scope is discarded
                // and the relation queue of any outer owner stays intact.
                $this->discard_linked_series_deferred_effects();
                // If the start outcome is unknown, do not release the claim:
                // an open transaction may still be holding these writes.
                $begin_data = (array) $transaction->get_error_data();
                if (!empty($begin_data['recovery_required'])) {
                    return $this->linked_series_recovery_error($store, $claim, $recurrence_id, array(), $transaction);
                }
                // Nothing was written: the transaction could not be started
                // without nesting or without transactional tables. Only that
                // known-empty state may release the retry key.
                if (!$store->release_without_effects($claim)) {
                    return $this->linked_series_store_failed_error($recurrence_id);
                }
                return $transaction;
            }
            $transaction_open = true;

            $this->linked_series_atomic = true;
            IARF_Cal_Database::begin_deferred_event_effects();
            try {
                $response = $this->perform_create_item($request, $recurrence_id, $content_language);
            } catch (Throwable $error) {
                $response = new WP_Error(
                    'iarf_cal_worship_series_create_exception',
                    __('The recurring series could not be created. Nothing was kept.', 'iarf-network'),
                    array('status' => 500)
                );
            } finally {
                $this->linked_series_atomic = false;
            }

            if (is_wp_error($response)) {
                $rollback = $this->rollback_linked_series_transaction($transaction);
                $transaction_open = false;
                $this->discard_linked_series_deferred_effects();
                if ('rolled_back' !== $rollback) {
                    // The transaction outcome is unknown: never delete rows as
                    // "compensation" and never release the claim.
                    $remaining = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
                    return $this->linked_series_recovery_error(
                        $store,
                        $claim,
                        $recurrence_id,
                        is_wp_error($remaining) ? array() : $remaining,
                        $response
                    );
                }
                $remaining = $this->linked_series_rollback_effect_ids($recurrence_id);
                if (is_wp_error($remaining) || !empty($remaining)) {
                    return $this->linked_series_recovery_error(
                        $store,
                        $claim,
                        $recurrence_id,
                        is_wp_error($remaining) ? array() : $remaining,
                        $response
                    );
                }
                if (!$store->release_without_effects($claim)) {
                    return $this->linked_series_store_failed_error($recurrence_id);
                }
                $error_data = (array) $response->get_error_data();
                $error_data['committed'] = false;
                $error_data['rolled_back'] = true;
                return new WP_Error($response->get_error_code(), $response->get_error_message(), $error_data);
            }

            if (!is_array($response->get_data())) {
                // A committed series without a usable receipt is worse than a
                // known rollback, so discard this attempt before commit.
                $rollback = $this->rollback_linked_series_transaction($transaction);
                $transaction_open = false;
                $this->discard_linked_series_deferred_effects();
                if ('rolled_back' !== $rollback) {
                    $remaining = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
                    return $this->linked_series_recovery_error(
                        $store,
                        $claim,
                        $recurrence_id,
                        is_wp_error($remaining) ? array() : $remaining,
                        null
                    );
                }
                $remaining = $this->linked_series_rollback_effect_ids($recurrence_id);
                if (is_wp_error($remaining) || !empty($remaining)) {
                    return $this->linked_series_recovery_error(
                        $store,
                        $claim,
                        $recurrence_id,
                        is_wp_error($remaining) ? array() : $remaining,
                        null
                    );
                }
                if (!$store->release_without_effects($claim)) {
                    return $this->linked_series_store_failed_error($recurrence_id);
                }
                return new WP_Error(
                    'iarf_cal_worship_series_response_invalid',
                    __('The recurring series could not be confirmed. Nothing was kept.', 'iarf-network'),
                    array('status' => 500, 'committed' => false, 'rolled_back' => true)
                );
            }

            $data = $response->get_data();
            $data['idempotency_replay'] = false;
            $response->set_data($data);

            $commit = $this->commit_linked_series_transaction($transaction);
            $transaction_open = false;
            if ('committed' !== $commit) {
                if ('rolled_back' === $commit) {
                    $this->discard_linked_series_deferred_effects();
                    $remaining = $this->linked_series_rollback_effect_ids($recurrence_id);
                    if (!is_wp_error($remaining) && empty($remaining)) {
                        if (!$store->release_without_effects($claim)) {
                            return $this->linked_series_store_failed_error($recurrence_id);
                        }
                        return new WP_Error(
                            'iarf_cal_worship_series_commit_failed',
                            __('The recurring series could not be committed. Nothing was kept.', 'iarf-network'),
                            array('status' => 503, 'committed' => false, 'rolled_back' => true, 'retryable' => true)
                        );
                    }
                } elseif ($this->linked_series_transaction_is_idle()) {
                    // An ambiguous COMMIT is never treated as success from a
                    // row glimpse alone: only an idle connection plus the exact
                    // expected header, event and link rows may flush effects.
                    $verified = $this->verify_committed_linked_series($recurrence_id, $data);
                    if (true === $verified) {
                        $commit = 'committed';
                    } else {
                        $proof = $this->linked_series_rollback_effect_ids($recurrence_id);
                        if (!is_wp_error($proof) && empty($proof)) {
                            $this->discard_linked_series_deferred_effects();
                            if (!$store->release_without_effects($claim)) {
                                return $this->linked_series_store_failed_error($recurrence_id);
                            }
                            return new WP_Error(
                                'iarf_cal_worship_series_commit_failed',
                                __('The recurring series could not be committed. Nothing was kept.', 'iarf-network'),
                                array('status' => 503, 'committed' => false, 'rolled_back' => true, 'retryable' => true)
                            );
                        }
                    }
                }

                if ('committed' !== $commit) {
                    // Unverified outcome: keep the claim and the deferred work,
                    // and report exactly which events still need reconciliation.
                    $this->discard_linked_series_deferred_effects();
                    $remaining = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
                    return $this->linked_series_commit_unverified_error(
                        $store,
                        $claim,
                        $recurrence_id,
                        is_wp_error($remaining) ? $this->linked_series_receipt_ids($data) : $remaining
                    );
                }
            }

            // A confirmed COMMIT must still show exactly the expected header,
            // native rows and link rows before external effects are dispatched.
            // Anything else keeps the claim for reconciliation.
            $verified = $this->verify_committed_linked_series($recurrence_id, $data);
            if (true !== $verified) {
                $this->discard_linked_series_deferred_effects();
                $remaining = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
                return $this->linked_series_commit_unverified_error(
                    $store,
                    $claim,
                    $recurrence_id,
                    is_wp_error($remaining) ? $this->linked_series_receipt_ids($data) : $remaining
                );
            }

            // The database rows are committed. Relation and event projection
            // effects were deferred and run only now, in their original order:
            // link hooks first, then shadow posts, cache and event hooks. They
            // remain external effects, not part of the database atomicity claim.
            $relation_effect_failures = IARF_Cal_Worship_Relation::flush_deferred_relation_effects();
            $this->linked_series_relation_scope = false;
            $effect_failures = IARF_Cal_Database::flush_deferred_event_effects();
            $receipt_changed = false;
            if (!empty($relation_effect_failures)) {
                $data['worship_series_receipt']['relation_effect_failures'] = $relation_effect_failures;
                $receipt_changed = true;
            }
            if (!empty($effect_failures)) {
                $data['worship_series_receipt']['deferred_effect_failures'] = $effect_failures;
                $receipt_changed = true;
            }
            if ($receipt_changed) {
                $response->set_data($data);
            }

            if (!$store->complete($claim, $data, $response->get_status())) {
                $remaining = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
                return $this->linked_series_recovery_error(
                    $store,
                    $claim,
                    $recurrence_id,
                    is_wp_error($remaining) ? $this->linked_series_receipt_ids($data) : $remaining,
                    null
                );
            }
            return $response;
        } catch (Throwable $error) {
            if ($transaction_open) {
                $this->rollback_linked_series_transaction($transaction);
            }
            $this->discard_linked_series_deferred_effects();
            if ($claim instanceof IARF_Request_Idempotency_Claim && $claim->is_fresh()) {
                $store->mark_ambiguous($claim);
            }
            $remaining = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
            $event_ids = is_wp_error($remaining) ? array() : $remaining;
            return new WP_Error(
                'iarf_cal_worship_series_recovery_required',
                __('The recurring series stopped before a durable receipt was recorded. Inspect the reported series and dates before retrying; nothing will be retried automatically.', 'iarf-network'),
                array(
                    'status' => 503,
                    'retryable' => false,
                    'recovery_required' => true,
                    'worship_series' => array(
                        'recurrence_id' => (string) $recurrence_id,
                        'event_ids' => array_map('intval', $event_ids),
                        'event_count' => count($event_ids),
                    ),
                )
            );
        } finally {
            $this->discard_linked_series_deferred_effects();
            $this->linked_series_created_ids = array();
            if (true === $lock) {
                IARF_Cal_Worship_Query::release_series_lock($recurrence_id);
            }
            // Release in the reverse order of acquisition.
            $this->release_worship_publication_lock();
        }
    }

    /**
     * Release a fresh claim after a checked failure that proved no write.
     *
     * @param IARF_Request_Idempotency_Store $store         Idempotency store.
     * @param IARF_Request_Idempotency_Claim $claim         Fresh claim.
     * @param string                         $recurrence_id Native series identity.
     * @param WP_Error                       $cause         Checked read failure.
     * @return WP_Error
     */
    private function linked_series_prewrite_failure($store, $claim, $recurrence_id, $cause) {
        if (!$store->release_without_effects($claim)) {
            return $this->linked_series_store_failed_error($recurrence_id);
        }
        return $cause;
    }

    /**
     * Release a fresh claim after a deterministic pre-write collision.
     *
     * The collision is not an ambiguous outcome: every expected row is known,
     * so the same key may be inspected or retried and will report the same
     * identities again instead of freezing into recovery state.
     *
     * @param IARF_Request_Idempotency_Store $store         Idempotency store.
     * @param IARF_Request_Idempotency_Claim $claim         Fresh claim.
     * @param string                         $recurrence_id Native series identity.
     * @param array<int,int>                 $event_ids     Existing rows.
     * @return WP_Error
     */
    private function linked_series_prewrite_collision($store, $claim, $recurrence_id, $event_ids) {
        if (!$store->release_without_effects($claim)) {
            return $this->linked_series_store_failed_error($recurrence_id);
        }
        return $this->linked_series_collision_error($recurrence_id, $event_ids);
    }

    /**
     * Acquire the site-scoped worship publication advisory lock.
     *
     * It serialises new linked recurring series publication across caller
     * keys, and is held before the per-series lock until the receipt is
     * written. It deliberately has no effect on ordinary single-event writes,
     * per-occurrence link edits or series cancellation, which take the series
     * or event lock alone; that is why it is not described as universal
     * duplicate prevention.
     *
     * @return true|WP_Error
     */
    private function acquire_worship_publication_lock() {
        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            return $this->worship_publication_lock_unavailable();
        }
        try {
            $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->worship_publication_lock_name(), self::WORSHIP_PUBLICATION_LOCK_TIMEOUT));
        } catch (Throwable $error) {
            return $this->worship_publication_lock_unavailable();
        }
        if (1 === (int) $result) {
            return true;
        }
        if (0 === (int) $result) {
            return new WP_Error(
                'iarf_cal_worship_publication_lock_timeout',
                __('Another worship series is being published. Reload and try again.', 'iarf-network'),
                array('status' => 409, 'retryable' => true)
            );
        }
        return $this->worship_publication_lock_unavailable();
    }

    /**
     * Release the site-scoped worship publication advisory lock.
     *
     * @return void
     */
    private function release_worship_publication_lock() {
        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            return;
        }
        try {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->worship_publication_lock_name()));
        } catch (Throwable $error) {
            // The connection-scoped lock is released when the connection ends;
            // nothing else can be done safely here.
            return;
        }
    }

    /**
     * Stable site-scoped lock name shared by every linked-series create.
     *
     * @return string
     */
    private function worship_publication_lock_name() {
        $blog_id = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
        return substr('iarf_worship_publication_' . $blog_id, 0, 64);
    }

    /**
     * The publication advisory lock could not be used safely.
     *
     * @return WP_Error
     */
    private function worship_publication_lock_unavailable() {
        return new WP_Error(
            'iarf_cal_worship_publication_lock_unavailable',
            __('The worship series cannot be published safely right now.', 'iarf-network'),
            array('status' => 503, 'retryable' => true)
        );
    }

    /**
     * Drop our own deferred effects only; an outer owner's queue stays intact.
     *
     * @return void
     */
    private function discard_linked_series_deferred_effects() {
        IARF_Cal_Database::discard_deferred_event_effects();
        if ($this->linked_series_relation_scope) {
            IARF_Cal_Worship_Relation::discard_deferred_relation_effects();
            $this->linked_series_relation_scope = false;
        }
    }

    /**
     * Observe whether the shared connection is idle without changing anything.
     *
     * @return bool
     */
    private function linked_series_transaction_is_idle() {
        global $wpdb;
        if (!class_exists('IARF_Database_Transaction_Control') || !is_object($wpdb)) {
            return false;
        }
        try {
            $control = new IARF_Database_Transaction_Control($wpdb);
            return false === $control->transaction_state();
        } catch (Throwable $error) {
            return false;
        }
    }

    /**
     * Verify the exact rows a committed managed series must have persisted.
     *
     * Only checked reads count: a missing or failed header, an unexpected
     * native row set or a short link write is an unverified outcome.
     *
     * @param string              $recurrence_id Native series identity.
     * @param array<string,mixed> $data          Prepared response data.
     * @return true|WP_Error
     */
    private function verify_committed_linked_series($recurrence_id, $data) {
        $expected = $this->linked_series_receipt_ids($data);
        if (empty($expected)) {
            return new WP_Error('iarf_cal_worship_series_effects_unverified', __('The committed series receipt is empty.', 'iarf-network'), array('status' => 503));
        }

        $rows = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
        if (is_wp_error($rows) || array_map('intval', $rows) !== $expected) {
            return new WP_Error('iarf_cal_worship_series_effects_unverified', __('The committed native rows could not be verified.', 'iarf-network'), array('status' => 503));
        }

        if (!$this->linked_series_storage_is_available()) {
            return new WP_Error('iarf_cal_worship_series_effects_unverified', __('The managed series header could not be verified.', 'iarf-network'), array('status' => 503));
        }
        $header = IARF_Cal_Worship_Series_Storage::get($recurrence_id);
        if (is_wp_error($header) || !is_array($header) || 1 !== (int) $header['revision']) {
            return new WP_Error('iarf_cal_worship_series_effects_unverified', __('The managed series header could not be verified.', 'iarf-network'), array('status' => 503));
        }
        $slot_ids = array_map('intval', array_column($header['slots'], 'event_id'));
        if ($slot_ids !== $expected) {
            return new WP_Error('iarf_cal_worship_series_effects_unverified', __('The managed series slots do not match its committed rows.', 'iarf-network'), array('status' => 503));
        }

        $link_count = (int) ($data['worship_series_receipt']['link_count'] ?? 0);
        if ($link_count > 0) {
            foreach ($expected as $event_id) {
                if (count(IARF_Cal_Worship_Relation::for_event((int) $event_id)) !== $link_count) {
                    return new WP_Error('iarf_cal_worship_series_effects_unverified', __('The committed worship links could not be verified.', 'iarf-network'), array('status' => 503));
                }
            }
        }

        return true;
    }

    /**
     * Retain a fresh claim after an unverified commit outcome.
     *
     * The deferred effects were discarded, so the queue must be rebuilt from
     * the reported event IDs when the series is reconciled. Nothing is retried
     * or repaired automatically.
     *
     * @param object         $store         Idempotency store.
     * @param IARF_Request_Idempotency_Claim $claim Fresh claim.
     * @param string         $recurrence_id Native series identity.
     * @param array<int,int> $event_ids     Known rows.
     * @return WP_Error
     */
    private function linked_series_commit_unverified_error($store, $claim, $recurrence_id, $event_ids) {
        $store->mark_ambiguous($claim);
        $event_ids = array_values(array_map('intval', (array) $event_ids));
        return new WP_Error(
            'iarf_cal_worship_series_recovery_required',
            __('The recurring series commit could not be verified as complete. Inspect the reported series and dates before retrying; nothing will be retried automatically.', 'iarf-network'),
            array(
                'status'            => 503,
                'retryable'         => false,
                'recovery_required' => true,
                'committed'         => false,
                'pending_effect_event_ids' => $event_ids,
                'worship_series'    => array(
                    'recurrence_id' => (string) $recurrence_id,
                    'event_ids'     => $event_ids,
                    'event_count'   => count($event_ids),
                ),
            )
        );
    }

    /**
     * Event IDs already recorded in one successful series response.
     *
     * @param array<string,mixed> $data Response data.
     * @return array<int,int>
     */
    private function linked_series_receipt_ids($data) {
        $ids = $data['worship_series_receipt']['event_ids'] ?? array();
        return is_array($ids) ? array_map('intval', $ids) : array();
    }

    /**
     * A fresh key whose native series already has persisted rows.
     *
     * @param string     $recurrence_id Native series identity.
     * @param array<int,int> $event_ids  Existing rows.
     * @return WP_Error
     */
    private function linked_series_collision_error($recurrence_id, $event_ids) {
        return new WP_Error(
            'iarf_cal_worship_series_collision',
            __('A recurring series already exists for this request key. It was not changed. Use a new key for a deliberately separate series.', 'iarf-network'),
            array(
                'status' => 409,
                'retryable' => false,
                'worship_series' => array(
                    'recurrence_id' => (string) $recurrence_id,
                    'event_ids' => array_map('intval', (array) $event_ids),
                    'event_count' => count((array) $event_ids),
                ),
            )
        );
    }

    /**
     * Retain one fresh claim after an ambiguous or partial outcome.
     *
     * @param IARF_Request_Idempotency_Store  $store         Idempotency store.
     * @param IARF_Request_Idempotency_Claim  $claim         Fresh claim.
     * @param string                          $recurrence_id Native series identity.
     * @param array<int,int>                  $event_ids     Rows observed for the series.
     * @param WP_Error|null                   $cause         Original failure, if any.
     * @return WP_Error
     */
    private function linked_series_recovery_error($store, $claim, $recurrence_id, $event_ids, $cause = null) {
        if ($claim instanceof IARF_Request_Idempotency_Claim && $claim->is_fresh()) {
            $store->mark_ambiguous($claim);
        }
        $data = array(
            'status' => 503,
            'retryable' => false,
            'recovery_required' => true,
            'worship_series' => array(
                'recurrence_id' => (string) $recurrence_id,
                'event_ids' => array_map('intval', (array) $event_ids),
                'event_count' => count((array) $event_ids),
            ),
        );
        if ($cause instanceof WP_Error) {
            $data['cause'] = $cause->get_error_code();
        }
        return new WP_Error(
            'iarf_cal_worship_series_recovery_required',
            __('The recurring series could not be confirmed as complete. Inspect the reported series and dates before retrying; nothing will be retried automatically.', 'iarf-network'),
            $data
        );
    }

    /**
     * The ledger could not be cleared after a known empty attempt.
     *
     * @param string $recurrence_id Native series identity.
     * @return WP_Error
     */
    private function linked_series_store_failed_error($recurrence_id) {
        return new WP_Error(
            'idempotency_store_failed',
            __('The series was not created, but its retry record could not be cleared. Inspect the series before retrying.', 'iarf-network'),
            array(
                'status' => 503,
                'retryable' => false,
                'recovery_required' => true,
                'worship_series' => array('recurrence_id' => (string) $recurrence_id, 'event_ids' => array()),
            )
        );
    }

    /**
     * Tables whose InnoDB rows must roll back together for a linked series.
     *
     * @return array<int,string>|WP_Error
     */
    private function linked_series_transaction_tables() {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix) || '' === (string) $wpdb->prefix) {
            return $this->linked_series_transaction_unavailable();
        }
        if (!class_exists('IARF_Cal_Worship_Relation') || !IARF_Cal_Worship_Relation::is_available()) {
            return new WP_Error(
                'iarf_cal_worship_not_installed',
                __('The worship calendar is not available yet.', 'iarf-network'),
                array('status' => 503, 'retryable' => false)
            );
        }
        if (!$this->linked_series_storage_is_available()) {
            return $this->linked_series_storage_unavailable_error();
        }
        return array(
            $wpdb->prefix . 'iarf_cal_events',
            $wpdb->prefix . 'iarf_cal_tags',
            $wpdb->prefix . 'iarf_cal_event_tags',
            IARF_Cal_Worship_Relation::table(),
            IARF_Cal_Worship_Series_Storage::table(),
        );
    }

    /**
     * Confirm every table used by the atomic write is InnoDB.
     *
     * @return true|WP_Error
     */
    private function linked_series_tables_are_transactional() {
        global $wpdb;
        $tables = $this->linked_series_transaction_tables();
        if (is_wp_error($tables)) {
            return $tables;
        }
        if (!is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_results')) {
            return $this->linked_series_transaction_unavailable();
        }

        $wpdb->last_error = '';
        $sql = $wpdb->prepare(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s, %s)',
            $tables[0],
            $tables[1],
            $tables[2],
            $tables[3],
            $tables[4]
        );
        $diagnostic = $this->database_last_error($wpdb);
        if (!is_string($sql) || !is_string($diagnostic) || '' !== $diagnostic) {
            return $this->linked_series_transaction_unavailable();
        }
        $wpdb->last_error = '';
        try {
            $rows = $wpdb->get_results($sql, ARRAY_A);
        } catch (Throwable $error) {
            $rows = false;
        }
        $diagnostic = $this->database_last_error($wpdb);
        if (!is_array($rows) || !is_string($diagnostic) || '' !== $diagnostic) {
            return $this->linked_series_transaction_unavailable();
        }

        $engines = array();
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['TABLE_NAME']) || !is_string($row['TABLE_NAME'])) {
                return $this->linked_series_transaction_unavailable();
            }
            $engines[$row['TABLE_NAME']] = (string) ($row['ENGINE'] ?? '');
        }
        foreach ($tables as $table) {
            if (!isset($engines[$table]) || 0 !== strcasecmp($engines[$table], 'InnoDB')) {
                return $this->linked_series_transaction_unavailable();
            }
        }
        return true;
    }

    /**
     * Start the one transaction that owns a new linked series.
     *
     * A caller transaction is refused, never nested and never implicitly
     * committed: this path must be able to roll back exactly its own rows.
     *
     * @return array{control:object,owns:bool}|WP_Error
     */
    private function begin_linked_series_transaction() {
        return $this->begin_owned_series_transaction(
            __('The recurring series cannot be created inside another database transaction.', 'iarf-network'),
            __('The recurring series cannot be created atomically right now.', 'iarf-network'),
            __('The recurring series could not be confirmed as not started. Inspect it before retrying.', 'iarf-network')
        );
    }

    /**
     * Establish one exclusive InnoDB transaction over the managed series tables.
     *
     * @param string $busy_message      Message when a caller transaction is active.
     * @param string $unavailable_message Message when transaction control is unavailable.
     * @param string $unknown_message   Message when the start outcome is unknown.
     * @return array{control:object,owns:bool}|WP_Error
     */
    private function begin_owned_series_transaction($busy_message, $unavailable_message, $unknown_message) {
        global $wpdb;
        if (!class_exists('IARF_Database_Transaction_Control')) {
            return new WP_Error(
                'iarf_cal_worship_series_transaction_unavailable',
                $unavailable_message,
                array('status' => 503, 'retryable' => true)
            );
        }
        $tables_ok = $this->linked_series_tables_are_transactional();
        if (is_wp_error($tables_ok)) {
            return $tables_ok;
        }

        try {
            $control = new IARF_Database_Transaction_Control($wpdb);
            $state = $control->transaction_state();
        } catch (Throwable $error) {
            return new WP_Error(
                'iarf_cal_worship_series_transaction_unavailable',
                $unavailable_message,
                array('status' => 503, 'retryable' => true)
            );
        }
        if (null === $state) {
            return new WP_Error(
                'iarf_cal_worship_series_transaction_unavailable',
                $unavailable_message,
                array('status' => 503, 'retryable' => true)
            );
        }
        if (true === $state) {
            return new WP_Error(
                'iarf_cal_worship_series_transaction_busy',
                $busy_message,
                array('status' => 503, 'retryable' => true)
            );
        }

        try {
            list($started, $started_state) = $control->run_control_and_observe('START TRANSACTION');
        } catch (Throwable $error) {
            $started = false;
            $started_state = null;
        }
        if (true !== $started || true !== $started_state) {
            if (false !== $started || true === $started_state) {
                try {
                    list($rolled_back, $idle_state) = $control->run_control_and_observe('ROLLBACK AND NO CHAIN NO RELEASE');
                } catch (Throwable $error) {
                    $rolled_back = false;
                    $idle_state = null;
                }
                if (true !== $rolled_back || false !== $idle_state) {
                    return new WP_Error(
                        'iarf_cal_worship_series_transaction_unknown',
                        $unknown_message,
                        array('status' => 503, 'retryable' => false, 'recovery_required' => true)
                    );
                }
            } elseif (null === $started_state) {
                return new WP_Error(
                    'iarf_cal_worship_series_transaction_unknown',
                    $unknown_message,
                    array('status' => 503, 'retryable' => false, 'recovery_required' => true)
                );
            }
            return new WP_Error(
                'iarf_cal_worship_series_transaction_unavailable',
                $unavailable_message,
                array('status' => 503, 'retryable' => true)
            );
        }
        return array('control' => $control, 'owns' => true);
    }

    /**
     * Commit the owned transaction and report the observed outcome.
     *
     * @param mixed $transaction Transaction handle.
     * @return string committed|rolled_back|uncertain
     */
    private function commit_linked_series_transaction($transaction) {
        if (!is_array($transaction) || !isset($transaction['control']) || !is_object($transaction['control']) || empty($transaction['owns'])) {
            return 'uncertain';
        }
        try {
            list($committed, $state) = $transaction['control']->run_control_and_observe('COMMIT AND NO CHAIN NO RELEASE');
        } catch (Throwable $error) {
            $committed = false;
            $state = null;
        }
        if (true === $committed && false === $state) {
            return 'committed';
        }
        if (true === $state) {
            return $this->rollback_linked_series_transaction($transaction);
        }
        return 'uncertain';
    }

    /**
     * Roll back the owned transaction and verify it is idle again.
     *
     * @param mixed $transaction Transaction handle.
     * @return string rolled_back|uncertain
     */
    private function rollback_linked_series_transaction($transaction) {
        if (!is_array($transaction) || !isset($transaction['control']) || !is_object($transaction['control']) || empty($transaction['owns'])) {
            return 'uncertain';
        }
        try {
            list($rolled_back, $state) = $transaction['control']->run_control_and_observe('ROLLBACK AND NO CHAIN NO RELEASE');
        } catch (Throwable $error) {
            $rolled_back = false;
            $state = null;
        }
        return (true === $rolled_back && false === $state) ? 'rolled_back' : 'uncertain';
    }

    /** The linked-series transaction could not be established safely. */
    private function linked_series_transaction_unavailable() {
        return new WP_Error(
            'iarf_cal_worship_series_transaction_unavailable',
            __('The recurring series cannot be created atomically right now.', 'iarf-network'),
            array('status' => 503, 'retryable' => true)
        );
    }

    /**
     * Read the connection's current diagnostic without assuming a type.
     *
     * @param mixed $database Database connection.
     * @return mixed Last diagnostic value.
     */
    private function database_last_error($database) {
        if (!is_object($database)) {
            return null;
        }
        $properties = get_object_vars($database);
        return $properties['last_error'] ?? null;
    }

    /**
     * Rows or relation IDs that survived a purported rollback.
     *
     * @param string $recurrence_id Native series identity.
     * @return array<int,int>|WP_Error Empty when no effect survived.
     */
    private function linked_series_rollback_effect_ids($recurrence_id) {
        $remaining = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
        if (is_wp_error($remaining)) {
            return $remaining;
        }
        if (!empty($this->linked_series_created_ids) && class_exists('IARF_Cal_Worship_Relation') && IARF_Cal_Worship_Relation::is_available()) {
            $links = IARF_Cal_Worship_Relation::links_for_events($this->linked_series_created_ids);
            if (!empty($links)) {
                return array_map('intval', array_keys($links));
            }
        }
        // A surviving managed header is itself a durable effect: an apparent
        // rollback is unverified unless both native rows and the header are gone.
        if ($this->linked_series_storage_is_available()) {
            $header = IARF_Cal_Worship_Series_Storage::get($recurrence_id);
            if (is_wp_error($header)) {
                return $header;
            }
            if (is_array($header)) {
                $slot_ids = array_map('intval', array_column($header['slots'], 'event_id'));
                return array_values(array_unique(array_merge($remaining, $slot_ids)));
            }
        }
        return $remaining;
    }

    /**
     * The canonical rule was supplied outside the one supported create shape.
     *
     * @return WP_Error
     */
    private function worship_recurrence_rule_context_error() {
        return new WP_Error(
            'iarf_cal_worship_recurrence_rule_context_invalid',
            __('worship_recurrence_rule may only be used when creating a new public linked worship series: an explicit recurring single event with a non-empty worship_links set, created by staff under an idempotency key. Omit it for every other create or update.', 'iarf-network'),
            array('status' => 400, 'path' => '/worship_recurrence_rule')
        );
    }

    /**
     * One explicit legacy recurrence value contradicts the canonical rule.
     *
     * @param string $field Contradicting field name.
     * @return WP_Error
     */
    private function worship_recurrence_conflict_error($field) {
        return new WP_Error(
            'iarf_cal_worship_recurrence_rule_conflict',
            __('worship_recurrence_rule is authoritative and the explicitly supplied legacy recurrence field contradicts it. Omit the legacy field or make it agree.', 'iarf-network'),
            array('status' => 400, 'field' => (string) $field)
        );
    }

    /**
     * Compare only explicitly supplied legacy recurrence fields with the rule.
     *
     * The request's implicit defaults are never used for this comparison: a
     * client that sends no legacy field has asserted nothing to contradict.
     *
     * @param array<string,mixed> $params Raw request parameters.
     * @param array<string,mixed> $rule   Raw canonical rule.
     * @return WP_Error|null
     */
    private function legacy_schedule_conflict_field($params, array $rule) {
        $freq = isset($rule['freq']) && is_string($rule['freq']) ? strtoupper(trim($rule['freq'])) : '';
        $interval = isset($rule['interval']) && is_int($rule['interval']) ? $rule['interval'] : 1;

        if (array_key_exists('recurrence_type', $params)) {
            $legacy = sanitize_key((string) $params['recurrence_type']);
            $weekly = array('weekly' => 1, 'biweekly' => 2, 'triweekly' => 3);
            $consistent = false;
            if (isset($weekly[$legacy])) {
                $consistent = 'WEEKLY' === $freq && $weekly[$legacy] === $interval;
            } elseif ('monthly' === $legacy) {
                $consistent = 'MONTHLY' === $freq && 1 === $interval && !isset($rule['byordinal']);
            }
            if (!$consistent) {
                return $this->worship_recurrence_conflict_error('recurrence_type');
            }
        }

        if (array_key_exists('recurrence_end_type', $params)) {
            $expected = array_key_exists('count', $rule)
                ? 'after_occurrences'
                : (array_key_exists('until', $rule) ? 'on_date' : null);
            if (null !== $expected && sanitize_key((string) $params['recurrence_end_type']) !== $expected) {
                return $this->worship_recurrence_conflict_error('recurrence_end_type');
            }
        }

        if (array_key_exists('recurrence_occurrences', $params)) {
            $raw = $params['recurrence_occurrences'];
            $value = is_int($raw) ? $raw : (is_string($raw) && ctype_digit(trim($raw)) ? (int) trim($raw) : null);
            $expected = array_key_exists('count', $rule) && is_int($rule['count']) ? $rule['count'] : null;
            if (null === $value || $value !== $expected) {
                return $this->worship_recurrence_conflict_error('recurrence_occurrences');
            }
        }

        if (array_key_exists('recurrence_end_date', $params)) {
            $value = trim((string) $params['recurrence_end_date']);
            $expected = array_key_exists('until', $rule) && is_string($rule['until']) ? trim($rule['until']) : null;
            if (null === $expected || $value !== $expected) {
                return $this->worship_recurrence_conflict_error('recurrence_end_date');
            }
        }

        return null;
    }

    /**
     * Build the canonical bounded plan for one new linked worship series.
     *
     * A supplied canonical rule is authoritative. Without it, the existing
     * weekly/biweekly/triweekly finite contract is validated exactly as before
     * and then adapted to the same planner, so one code path materialises both
     * legacy and advanced series.
     *
     * @param array<string,mixed> $params           Raw create parameters.
     * @param string              $first_start_local First local start.
     * @param string              $first_end_local   First local end.
     * @param DateTimeZone        $event_tz          Event time zone.
     * @return array<string,mixed>|WP_Error
     */
    private function plan_linked_series($params, $first_start_local, $first_end_local, DateTimeZone $event_tz) {
        $first_start_local = (string) $first_start_local;
        $first_end_local = (string) $first_end_local;
        if ('' === trim($first_end_local)) {
            return new WP_Error(
                'iarf_cal_worship_series_end_required',
                __('A linked worship series needs an explicit local end date and time; the duration is never guessed.', 'iarf-network'),
                array('status' => 400, 'path' => '/end_date')
            );
        }

        $rule_supplied = array_key_exists('worship_recurrence_rule', $params);
        if ($rule_supplied) {
            if (!is_array($params['worship_recurrence_rule'])) {
                return new WP_Error(
                    'iarf_cal_worship_recurrence_rule_invalid',
                    __('worship_recurrence_rule must be an object.', 'iarf-network'),
                    array('status' => 400, 'path' => '/worship_recurrence_rule')
                );
            }
            $conflict = $this->legacy_schedule_conflict_field($params, $params['worship_recurrence_rule']);
            if (is_wp_error($conflict)) {
                return $conflict;
            }
            $plan = IARF_Cal_Worship_Recurrence::plan(
                $params['worship_recurrence_rule'],
                $first_start_local,
                $first_end_local,
                $event_tz
            );
            if (is_wp_error($plan)) {
                return $plan;
            }
            $advanced = true;
        } else {
            $contract = IARF_Cal_Worship_Query::series_schedule_contract($params, $first_start_local, $event_tz);
            if (is_wp_error($contract)) {
                return $contract;
            }
            $intervals = array('weekly' => 1, 'biweekly' => 2, 'triweekly' => 3);
            $rule = array(
                'freq'     => 'WEEKLY',
                'interval' => $intervals[$contract['frequency']],
            );
            if ('after_occurrences' === $contract['end_type']) {
                $rule['count'] = (int) $contract['occurrences'];
            } else {
                $rule['until'] = (string) $contract['end_date'];
            }
            $plan = IARF_Cal_Worship_Recurrence::plan($rule, $first_start_local, $first_end_local, $event_tz);
            if (is_wp_error($plan)) {
                return $plan;
            }
            if ((int) $contract['count'] !== (int) $plan['count']) {
                return new WP_Error(
                    'iarf_cal_worship_series_schedule_mismatch',
                    __('The recurring series schedule could not be materialised completely. Nothing was created.', 'iarf-network'),
                    array('status' => 400)
                );
            }
            $advanced = false;
        }

        $canonical = $plan['rule'];

        return array(
            'advanced'         => $advanced,
            'count'            => (int) $plan['count'],
            'occurrences'      => $plan['occurrences'],
            'schedule'         => array(
                'rule'              => $canonical,
                'first_start_local' => (string) $plan['occurrences'][0]['start_local'],
                'first_end_local'   => (string) $plan['occurrences'][0]['end_local'],
                'zone'              => $event_tz->getName(),
            ),
            'recurrence_type'  => $advanced ? 'structured' : (string) $contract['frequency'],
            'end_type'         => isset($canonical['count']) ? 'after_occurrences' : 'on_date',
            'end_date'         => isset($canonical['until']) ? (string) $canonical['until'] : null,
            'occurrences_meta' => isset($canonical['count']) ? (int) $canonical['count'] : null,
            'managed_revision' => null,
        );
    }

    /**
     * Check the exact planned series against existing linked worship dates.
     *
     * The caller supplies the planner's own UTC occurrences and the exact
     * validated links that will be written, not a second guessed schedule.
     * This runs while the site-scoped publication lock is held, so it fences
     * concurrent creates through this route. It cannot see ordinary
     * single-event writes, per-occurrence link edits or a separate offering
     * identity, and it is deliberately not described as universal duplicate
     * prevention.
     *
     * @param array<string,mixed>            $series_plan Planner result.
     * @param array<int,array<string,mixed>> $links       Validated link set.
     * @param int                            $category_id Worship category.
     * @return true|WP_Error
     */
    private function linked_series_overlap_error(array $series_plan, $links, $category_id) {
        $occurrences = isset($series_plan['occurrences']) && is_array($series_plan['occurrences'])
            ? $series_plan['occurrences']
            : array();
        if (empty($occurrences) || !is_array($links) || empty($links) || (int) $category_id < 1) {
            return $this->linked_series_overlap_unavailable_error();
        }
        if (!class_exists('IARF_Cal_Worship_Series_Preview') || !method_exists('IARF_Cal_Worship_Series_Preview', 'check_overlaps')) {
            // A missing helper is an unavailable check, never a silent skip.
            return $this->linked_series_overlap_unavailable_error();
        }

        $result = IARF_Cal_Worship_Series_Preview::check_overlaps($occurrences, $links, (int) $category_id);
        if (is_wp_error($result)) {
            return $result;
        }
        if (!is_array($result) || !isset($result['check']) || !is_array($result['check'])) {
            return $this->linked_series_overlap_unavailable_error();
        }
        $check = $result['check'];
        if ('complete' !== (string) ($check['status'] ?? '')) {
            return $this->linked_series_overlap_unavailable_error();
        }

        $items = isset($result['items']) && is_array($result['items']) ? array_values($result['items']) : array();
        if (empty($items)) {
            if (true === ($result['can_create'] ?? false)) {
                return true;
            }
            // A complete check that refuses without naming a conflict is not a
            // decision this path can explain or accept.
            return $this->linked_series_overlap_unavailable_error();
        }

        return new WP_Error(
            'iarf_cal_worship_series_overlap_conflict',
            __('Existing worship dates overlap this series for the selected offerings. Nothing was created; review the reported dates before choosing a different schedule.', 'iarf-network'),
            array(
                'status'         => 409,
                'retryable'      => false,
                'worship_series' => true,
                'conflicts'      => $items,
                'check'          => array(
                    'status'                 => (string) ($check['status'] ?? ''),
                    'truncated'              => (bool) ($check['truncated'] ?? false),
                    'reconciliation_unknown' => (bool) ($check['reconciliation_unknown'] ?? false),
                    'scanned_events'         => (int) ($check['scanned_events'] ?? 0),
                ),
            )
        );
    }

    /**
     * The exact overlap check could not be completed safely.
     *
     * @return WP_Error
     */
    private function linked_series_overlap_unavailable_error() {
        return new WP_Error(
            'iarf_cal_worship_series_overlap_check_unavailable',
            __('Existing worship dates could not be checked safely, so the recurring series was not created. Retry when the calendar read is available.', 'iarf-network'),
            array('status' => 503, 'retryable' => true)
        );
    }

    /**
     * Persist the managed header for one fully written series.
     *
     * The caller must hold the series lock and an active transaction. Slot
     * dates are the planner's original local dates in order, paired with the
     * native event IDs inserted for those occurrences.
     *
     * @param string              $recurrence_id Series identity.
     * @param array<string,mixed> $series_plan   Planner result.
     * @param array<int,int>      $created_ids   Inserted native event IDs.
     * @return true|WP_Error
     */
    private function store_linked_series_header($recurrence_id, array $series_plan, array $created_ids) {
        if (!$this->linked_series_storage_is_available()) {
            return $this->linked_series_storage_unavailable_error();
        }

        $occurrences = isset($series_plan['occurrences']) && is_array($series_plan['occurrences'])
            ? $series_plan['occurrences']
            : array();
        if (empty($occurrences) || count($occurrences) !== count($created_ids)) {
            return new WP_Error(
                'iarf_cal_worship_series_header_mismatch',
                __('The recurring series metadata does not match its dated occurrences. Nothing was kept.', 'iarf-network'),
                array('status' => 500)
            );
        }

        $slots = array();
        foreach (array_values($occurrences) as $index => $occurrence) {
            $slots[] = array(
                'local_date' => substr((string) $occurrence['start_local'], 0, 10),
                'event_id'   => (int) $created_ids[$index],
                'cancelled'  => false,
            );
        }

        return IARF_Cal_Worship_Series_Storage::insert($recurrence_id, $series_plan['schedule'], $slots);
    }

    /**
     * Whether the verified managed-series schema is installed.
     *
     * @return bool
     */
    private function linked_series_storage_is_available() {
        return class_exists('IARF_Cal_Worship_Series_Storage')
            && IARF_Cal_Worship_Series_Storage::is_available();
    }

    /**
     * Read the managed header for a series, or null when none is retained.
     *
     * A non-empty series identity whose managed store is unverified or
     * unreadable returns a checked 503 instead of null. Null means "this row
     * is not managed", so returning it during an outage would let a persisted
     * recurring row fall through to a hard delete or whole-series rebuild.
     * The safe exceptions are a table proven absent, or a readable but not yet
     * verified table with no row for this identity, because then no managed
     * header exists, and an identity format the store never writes. Generic
     * series therefore stay editable while the store installs or awaits its
     * retry (IARF_Cal_Worship_Series_Storage::find_for_series()). A legacy linked series whose links were all removed and whose
     * metadata table is absent is indistinguishable from a generic legacy
     * series; that residual ambiguity is accepted rather than migrated.
     * A persisted structured recurrence is handled by its caller as a
     * separate fail-closed identity even when this returns null.
     *
     * @param string $recurrence_id Native series identity.
     * @return array<string,mixed>|null|WP_Error
     */
    private function managed_series_header($recurrence_id) {
        $recurrence_id = trim((string) $recurrence_id);
        if ('' === $recurrence_id) {
            return null;
        }
        if (!class_exists('IARF_Cal_Worship_Series_Storage')) {
            // Without the store class no managed header can have been written,
            // but the table may still exist from an earlier version.
            if (false === $this->managed_series_table_state()) {
                return null;
            }
            return $this->managed_series_state_unavailable_error();
        }
        $header = IARF_Cal_Worship_Series_Storage::find_for_series($recurrence_id);
        if (is_wp_error($header) && 'iarf_cal_worship_series_schema_unavailable' === $header->get_error_code()) {
            return $this->managed_series_state_unavailable_error();
        }
        return $header;
    }

    /**
     * Whether the managed series table is present, without reading a row.
     *
     * @return bool|null True when present, false when proven absent, null when unknown.
     */
    private function managed_series_table_state() {
        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            return null;
        }
        if (class_exists('IARF_Cal_Worship_Series_Storage')) {
            $table = (string) IARF_Cal_Worship_Series_Storage::table();
        } else {
            $table = isset($wpdb->prefix) && '' !== (string) $wpdb->prefix
                ? (string) $wpdb->prefix . 'iarf_cal_worship_series'
                : '';
        }
        if ('' === $table) {
            return null;
        }
        $wpdb->last_error = '';
        try {
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        } catch (Throwable $error) {
            return null;
        }
        if ('' !== (string) ($wpdb->last_error ?? '')) {
            return null;
        }
        return null === $found ? false : true;
    }

    /**
     * Managed series metadata cannot be read, so recurrence identity is unknown.
     *
     * @return WP_Error
     */
    private function managed_series_state_unavailable_error() {
        return new WP_Error(
            'iarf_cal_worship_series_state_unavailable',
            __('The managed worship series metadata could not be read, so this recurring event was not changed. Retry when the calendar series store is available.', 'iarf-network'),
            array('status' => 503, 'retryable' => true)
        );
    }

    /**
     * Managed series writes require the verified metadata store.
     *
     * @return WP_Error
     */
    private function linked_series_storage_unavailable_error() {
        return new WP_Error(
            'iarf_cal_worship_series_schema_unavailable',
            __('The managed series store is not available, so a new linked series cannot be created safely.', 'iarf-network'),
            array('status' => 503, 'retryable' => false)
        );
    }

    /**
     * The selected row changed while its lock was being acquired.
     */
    private function event_lock_state_changed_error() {
        return new WP_Error(
            'iarf_cal_event_lock_state_changed',
            __('The event changed while it was being locked. Reload it before trying again.', 'iarf-network'),
            array('status' => 409, 'retryable' => true)
        );
    }

    /**
     * Generic monthly recurrence starts by month index.
     *
     * Occurrence n is the same day of the month in month (start month + n),
     * keeping the first start's local wall-clock time in its time zone, so a
     * daylight-saving change shifts the UTC instant but never the local time.
     * Months without that day (a 31st in February, say) are skipped rather
     * than overflowing into the following month, matching the managed worship
     * planner and duty rosters. At most $limit starts are returned, none after the inclusive
     * $end_recur_date when one is given.
     *
     * @param DateTime      $first_start_dt First occurrence start, in the event time zone.
     * @param int           $limit          Maximum number of starts to return.
     * @param DateTime|null $end_recur_date Inclusive local end bound, or null.
     * @return array<int,DateTime>
     */
    public static function generic_monthly_recurrence_starts($first_start_dt, $limit, $end_recur_date = null) {
        $limit = max(0, (int) $limit);
        if ($limit < 1) {
            return array();
        }
        $event_tz = $first_start_dt->getTimezone();
        $anchor_year = (int) $first_start_dt->format('Y');
        $anchor_month = (int) $first_start_dt->format('n');
        $anchor_day = (int) $first_start_dt->format('j');
        $starts = array();
        // Scanning is bounded well past the worst skip pattern (a 31st is
        // valid in seven months of each year), so the bound never truncates
        // a reachable occurrence.
        $max_scans = $limit * 12 + 24;
        for ($scan = 0; $scan < $max_scans && count($starts) < $limit; $scan++) {
            $month_index = ($anchor_month - 1) + $scan;
            $year = $anchor_year + intdiv($month_index, 12);
            $month = ($month_index % 12) + 1;
            $first_of_month = new DateTime(sprintf('%04d-%02d-01', $year, $month), $event_tz);
            if ($end_recur_date && $first_of_month > $end_recur_date) {
                break;
            }
            if ($anchor_day > (int) $first_of_month->format('t')) {
                continue;
            }
            $candidate = clone $first_start_dt;
            $candidate->setDate($year, $month, $anchor_day);
            if ($end_recur_date && $candidate > $end_recur_date) {
                break;
            }
            $starts[] = $candidate;
        }
        return $starts;
    }

    /**
     * Unlocked create body. Callers must already hold the relevant lock and,
     * for an idempotent series, the active claim.
     *
     * @param WP_REST_Request $request           Full details about the request.
     * @param string|null     $recurrence_id     Existing series identity for an internal rebuild.
     * @param string|null     $content_language  Internal content language override.
     * @return WP_REST_Response|WP_Error
     */
    private function perform_create_item($request, $recurrence_id = null, $content_language = null) {
        $params = $request->get_params();
        $notification_policy = $this->notification_policy_for_request( $request );
        if ( is_wp_error( $notification_policy ) ) return $notification_policy;
        $announcements_queued = false;
        $reminders_queued = 0;

        $is_recurring = isset($params['is_recurring']) && rest_sanitize_boolean($params['is_recurring']);
        $has_sessions = isset($params['has_sessions']) && rest_sanitize_boolean($params['has_sessions']);

        // Common data sanitation
        $base_data = $this->prepare_item_for_database($request, null, $content_language);
        if (is_wp_error($base_data)) {
            return $base_data;
        }
        $source_type = (string) ($base_data['source_type'] ?? '');
        if (
            in_array($source_type, array('iarf_lms', 'iarf_meeting'), true)
            && (
                !$request->get_param('source_sync')
                || !$this->current_user_can_manage_source(
                    $source_type,
                    (int) ($base_data['source_id'] ?? 0),
                    (int) ($base_data['source_sub_id'] ?? 0),
                    (int) ($base_data['working_group_id'] ?? 0)
                )
            )
        ) {
            return new WP_Error('rest_invalid_source_owner', __('The source-owned event could not be authorized.', 'iarf-network'), array('status' => 403));
        }
        $base_data['created_by'] = get_current_user_id();

        // Editors and group managers can publish group-owned events directly.
        if ($this->current_user_can_publish_event($base_data['working_group_id'] ?? 0)) {
            $base_data['status'] = isset($params['status']) ? sanitize_text_field($params['status']) : 'approved';
        } else {
            $base_data['status'] = 'pending';
        }

        if ($is_recurring) {
            $base_data['recurrence_type'] = isset($params['recurrence_type']) ? sanitize_text_field($params['recurrence_type']) : 'weekly';
            $base_data['recurrence_end_type'] = isset($params['recurrence_end_type']) ? sanitize_text_field($params['recurrence_end_type']) : 'on_date';
            $base_data['recurrence_end_date'] = isset($params['recurrence_end_date']) && !empty($params['recurrence_end_date']) ? sanitize_text_field($params['recurrence_end_date']) : null;
            $base_data['recurrence_occurrences'] = isset($params['recurrence_occurrences']) ? intval($params['recurrence_occurrences']) : null;
        }

        // Validate required fields
        $validation = $this->validate_item_params($params);
        if (is_wp_error($validation)) {
            return $validation;
        }

        $canonical_timezone = iarf_canonical_iana_timezone((string) ($base_data['event_timezone'] ?? ''));
        if ('' === $canonical_timezone) {
            return new WP_Error('rest_invalid_param', __('Invalid event timezone selected.', 'iarf-network'), array('status' => 400));
        }
        $base_data['event_timezone'] = $canonical_timezone;

        $worship_links_supplied = array_key_exists('worship_links', $params);
        $validated_worship_links = null;
        if ($worship_links_supplied) {
            // This is the single native switch for both announcement and
            // reminder delivery, including the separate group-reminder path.
            // An explicit empty list keeps that quiet behaviour too.
            $notification_policy['announcements'] = 'suppress';
            $notification_policy['reminders'] = 'suppress';
            if (!current_user_can('edit_posts')) {
                return new WP_Error('rest_forbidden', __('You do not have permission to set worship links.', 'iarf-network'), array('status' => 403));
            }
            $validated_worship_links = IARF_Cal_Worship_Query::validate_write_links(
                $params['worship_links'],
                (int) ($base_data['category_id'] ?? 0),
                array(
                    'event_type'   => 'single',
                    'is_recurring' => $is_recurring,
                    'has_sessions' => $has_sessions,
                    'start_date'   => (string) ($base_data['start_date'] ?? ($params['start_date'] ?? '')),
                    'mode'         => 'create',
                )
            );
            if (is_wp_error($validated_worship_links)) {
                return $validated_worship_links;
            }
        }

        $has_worship_link_set = is_array($validated_worship_links) && !empty($validated_worship_links);
        if ($has_worship_link_set && $is_recurring && !$has_sessions) {
            // A worship-linked series is a public Calendar series. Group,
            // member-restricted and non-approved scope would be invisible to
            // the public worship collection, so the first increment refuses it
            // instead of creating links nobody can browse. An explicit empty
            // list is a generic series and keeps its previous scope rules.
            $series_group_id = (int) ($base_data['working_group_id'] ?? 0);
            $series_allowed_users = trim((string) ($base_data['allowed_users'] ?? ''));
            if ($series_group_id > 0 || '' !== $series_allowed_users || 'approved' !== (string) ($base_data['status'] ?? '')) {
                return new WP_Error(
                    'iarf_cal_worship_series_scope_unsupported',
                    __('A worship-linked series must be a public, approved series without group or member-only scope.', 'iarf-network'),
                    array('status' => 400, 'worship_series' => true)
                );
            }
        }

        $events_to_create = array();
        $created_ids = array();
        $first_event_slug = '';
        $series_plan = null;
        $series_creation = $is_recurring && !$has_sessions && $has_worship_link_set;
        $expected_event_count = 0;

        if (array_key_exists('worship_recurrence_rule', $params) && !$series_creation) {
            return $this->worship_recurrence_rule_context_error();
        }

        if ($series_creation && (!isset($params['end_date']) || !is_scalar($params['end_date']) || '' === trim((string) $params['end_date']))) {
            return new WP_Error(
                'iarf_cal_worship_series_end_required',
                __('A linked worship series needs an explicit local end date and time; the duration is never guessed.', 'iarf-network'),
                array('status' => 400, 'path' => '/end_date')
            );
        }

        // A managed series must be created by the atomic owner. A non-atomic
        // path never writes a header and must not create its event rows.
        if ($series_creation && !$this->linked_series_atomic) {
            return new WP_Error(
                'iarf_cal_worship_series_transaction_required',
                __('A linked worship series can only be created by its atomic managed path.', 'iarf-network'),
                array('status' => 503, 'retryable' => false)
            );
        }

        // A managed occurrence has no slot-mapped registration deadline in this
        // increment. Refuse any supplied deadline instead of inventing or
        // silently dropping it; registration without a deadline is supported.
        if ($series_creation && !empty($params['registration_deadline'])) {
            return new WP_Error(
                'iarf_cal_worship_series_registration_unsupported',
                __('A linked worship series cannot have a registration deadline yet. Remove the deadline or create the dates individually.', 'iarf-network'),
                array('status' => 400, 'path' => '/registration_deadline')
            );
        }

        try {
            $event_tz = new DateTimeZone($base_data['event_timezone']);
            $utc_tz = new DateTimeZone('UTC');

            $first_start_dt = null;
            if (!$has_sessions) {
                $first_start_local_str = sanitize_text_field($params['start_date']);
                $first_end_local_str = isset($params['end_date']) && !empty($params['end_date']) ? sanitize_text_field($params['end_date']) : $first_start_local_str;
                $first_deadline_local_str = isset($params['registration_deadline']) && !empty($params['registration_deadline']) ? sanitize_text_field($params['registration_deadline']) : null;

                $first_start_dt = new DateTime($first_start_local_str, $event_tz);
                $first_end_dt = new DateTime($first_end_local_str, $event_tz);
                $duration = $first_start_dt->diff($first_end_dt);
                $first_deadline_dt = $first_deadline_local_str ? new DateTime($first_deadline_local_str, $event_tz) : null;
            }

            if ($has_sessions) {
                $sessions = isset($params['sessions']) && is_array($params['sessions']) ? $params['sessions'] : array();
                if (empty($sessions)) {
                    return new WP_Error('rest_missing_params', __('Please add at least one session.', 'iarf-network'), array('status' => 400));
                }

                $all_session_dates = array();
                foreach ($sessions as $session) {
                    $source_sub_id = $this->lms_session_source_sub_id( $request, $base_data, $session );
                    if ( is_wp_error( $source_sub_id ) ) return $source_sub_id;
                    $all_session_dates[] = new DateTime($session['start_date'], $event_tz);
                    $end_date = !empty($session['end_date']) ? $session['end_date'] : $session['start_date'];
                    $all_session_dates[] = new DateTime($end_date, $event_tz);
                }
                $parent_start_dt = min($all_session_dates);
                $parent_end_dt = max($all_session_dates);

                $parent_data = $base_data;
                $parent_data['event_type'] = 'parent';
                $parent_data['start_date'] = (clone $parent_start_dt)->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                $parent_data['end_date'] = (clone $parent_end_dt)->setTimezone($utc_tz)->format('Y-m-d H:i:s');

                $parent_id = IARF_Cal_Database::insert_event($parent_data);
                if (!$parent_id) return new WP_Error('rest_db_error', __('Failed to create parent event.', 'iarf-network'), array('status' => 500));
                $created_ids[] = $parent_id;

                foreach ($sessions as $session) {
                    $session_data = array_intersect_key($base_data, array_flip(['image_id', 'image_url', 'image_position', 'video_id', 'video_url', 'video_type', 'working_group_id', 'organiser_type', 'organiser_detail', 'organisers', 'contributors', 'source_type', 'source_id', 'source_sub_id', 'source_revision', 'content_language', 'location_type', 'location_detail', 'online_link', 'online_link_pending', 'country', 'read_more_link', 'course_link', 'contact_person', 'contact_user_id', 'category_id', 'created_by', 'status', 'event_timezone', 'all_day', 'login_not_required', 'requires_registration', 'ask_attendance', 'registration_link', 'registration_deadline', 'use_override_link', 'override_link', 'group_reminder_choice', 'group_reminder_by_admin', 'allowed_users']));
                    $session_data['source_sub_id'] = $this->lms_session_source_sub_id( $request, $base_data, $session );
                    $session_data['parent_id'] = $parent_id;
                    $session_data['event_type'] = 'session';
                    $session_data['title'] = sanitize_text_field($session['title']);
                    $start_utc = (new DateTime($session['start_date'], $event_tz))->setTimezone($utc_tz);
                    $end_local_str = !empty($session['end_date']) ? $session['end_date'] : $session['start_date'];
                    $end_utc = (new DateTime($end_local_str, $event_tz))->setTimezone($utc_tz);
                    $session_data['start_date'] = $start_utc->format('Y-m-d H:i:s');
                    $session_data['end_date'] = $end_utc->format('Y-m-d H:i:s');

                    $session_id = IARF_Cal_Database::insert_event($session_data);
                    if (!$session_id) {
                        $cleanup = $this->discard_created_events($created_ids);
                        return $this->compensated_create_error(
                            new WP_Error('rest_db_error', __('Failed to create a session of the event.', 'iarf-network'), array('status' => 500)),
                            $created_ids,
                            $cleanup
                        );
                    }
                    $created_ids[] = $session_id;
                }

                $slug = IARF_Cal_Database::generate_slug($parent_data['title'], $parent_id);
                IARF_Cal_Database::update_event($parent_id, array('slug' => $slug));
                if (empty($first_event_slug)) $first_event_slug = $slug;

                if (isset($params['tags']) && is_array($params['tags'])) {
                    IARF_Cal_Database::handle_tags($parent_id, $params['tags']);
                }
            } elseif (!$is_recurring) {
                $event_data = $base_data;
                $event_data['start_date'] = (clone $first_start_dt)->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                $event_data['end_date'] = (clone $first_end_dt)->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                if (!empty($event_data['requires_registration']) && $first_deadline_dt) {
                    $event_data['registration_deadline'] = (clone $first_deadline_dt)->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                } else {
                    $event_data['registration_deadline'] = null;
                }
                $events_to_create[] = $event_data;
            } else { // Recurring event
                // An edit that stays recurring reuses the original series identity
                // so existing translation rows keep their `series:` key.
                $base_data['recurrence_id'] = (is_string($recurrence_id) && preg_match('/^rec-[a-z0-9]{1,32}$/D', $recurrence_id))
                    ? $recurrence_id
                    : uniqid('rec-');

                // Every new linked series, legacy or advanced, is materialised
                // from the planner's UTC instants. Direct DateTime stepping is
                // reserved for generic recurrence, which is unchanged.
                if ($series_creation) {
                    $series_plan = $this->plan_linked_series(
                        $params,
                        $first_start_local_str,
                        $first_end_local_str,
                        $event_tz
                    );
                    if (is_wp_error($series_plan)) {
                        return $series_plan;
                    }

                    // Recheck the exact planned UTC instants and the exact
                    // validated link set that will be written, under the
                    // publication lock and before any native row. A conflict
                    // or an incomplete read aborts the attempt, so the caller
                    // gets a checked 409/503 and the owner releases the claim
                    // after a verified rollback. No occurrence is inserted and
                    // no notification is queued on this path.
                    $overlap_error = $this->linked_series_overlap_error(
                        $series_plan,
                        $validated_worship_links,
                        (int) ($base_data['category_id'] ?? 0)
                    );
                    if (is_wp_error($overlap_error)) {
                        return $overlap_error;
                    }

                    $base_data['recurrence_type'] = $series_plan['recurrence_type'];
                    $base_data['recurrence_end_type'] = $series_plan['end_type'];
                    $base_data['recurrence_end_date'] = $series_plan['end_date'];
                    $base_data['recurrence_occurrences'] = $series_plan['occurrences_meta'];

                    foreach ($series_plan['occurrences'] as $occurrence) {
                        $instance_data = $base_data;
                        $instance_data['start_date'] = (string) $occurrence['start_utc'];
                        $instance_data['end_date'] = (string) $occurrence['end_utc'];
                        $instance_data['registration_deadline'] = null;
                        $events_to_create[] = $instance_data;
                    }
                } else {
                    $recurrence_error = $this->generic_recurrence_error($base_data);
                    if (is_wp_error($recurrence_error)) {
                        return $recurrence_error;
                    }
                    $end_recur_date = ($base_data['recurrence_end_type'] === 'on_date' && !empty($base_data['recurrence_end_date'])) ? (new DateTime($base_data['recurrence_end_date'], $event_tz))->setTime(23, 59, 59) : null;
                    $max_occurrences = 100;
                    $occurrences_limit = ($base_data['recurrence_end_type'] === 'after_occurrences') ? min((int) $base_data['recurrence_occurrences'], $max_occurrences) : $max_occurrences;
                    // A copy: stepping the occurrence must not move the first start the deadline offset is measured from.
                    $current_start_dt = clone $first_start_dt;
                    // Monthly occurrences are precomputed by month index (see
                    // generic_monthly_recurrence_starts), so a 31st never drifts
                    // into the next month the way modify('+1 month') does.
                    $monthly_starts = ('monthly' === $base_data['recurrence_type'])
                        ? self::generic_monthly_recurrence_starts($first_start_dt, $occurrences_limit, $end_recur_date)
                        : null;

                    for ($i = 0; $i < $occurrences_limit; $i++) {
                        if (null !== $monthly_starts) {
                            if (!isset($monthly_starts[$i])) break;
                            $current_start_dt = clone $monthly_starts[$i];
                        }
                        if ($end_recur_date && $current_start_dt > $end_recur_date) break;
                        $instance_data = $base_data;
                        $instance_data['start_date'] = (clone $current_start_dt)->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                        $current_end_dt = (clone $current_start_dt)->add($duration);
                        $instance_data['end_date'] = (clone $current_end_dt)->setTimezone($utc_tz)->format('Y-m-d H:i:s');

                        if (!empty($instance_data['requires_registration']) && $first_deadline_dt) {
                            $start_to_deadline_interval = $first_start_dt->diff($first_deadline_dt);
                            $new_deadline_dt = clone $current_start_dt;
                            // diff() carries a minus sign when the deadline comes first; add() applies it.
                            $new_deadline_dt->add($start_to_deadline_interval);
                            $instance_data['registration_deadline'] = (clone $new_deadline_dt)->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                        } else {
                            $instance_data['registration_deadline'] = null;
                        }
                        $events_to_create[] = $instance_data;

                        switch ($base_data['recurrence_type']) {
                            case 'weekly': $current_start_dt->modify('+1 week'); break;
                            case 'biweekly': $current_start_dt->modify('+2 weeks'); break;
                            case 'triweekly': $current_start_dt->modify('+3 weeks'); break;
                            // Monthly starts are precomputed above; nothing to step.
                        }
                    }
                }

                if ($series_creation && count($events_to_create) !== (int) $series_plan['count']) {
                    return new WP_Error(
                        'iarf_cal_worship_series_schedule_mismatch',
                        __('The recurring series schedule could not be materialised completely. Nothing was created.', 'iarf-network'),
                        array('status' => 400, 'committed' => false, 'rolled_back' => false)
                    );
                }
            }
        } catch (Exception $e) {
            return new WP_Error('rest_date_error', __('Error processing event dates: ', 'iarf-network') . $e->getMessage(), array('status' => 400));
        }

        if (empty($events_to_create) && !$has_sessions) {
            return new WP_Error('rest_no_events_generated', __('No events could be generated. For recurring events, check your end date.', 'iarf-network'), array('status' => 400));
        }

        $insert_failed = false;
        if (!$has_sessions) {
            $expected_event_count = count($events_to_create);
            foreach ($events_to_create as $event_to_create) {
                $event_id = IARF_Cal_Database::insert_event($event_to_create);
                if (!$event_id) {
                    if ($series_creation) {
                        $insert_failed = true;
                        break;
                    }
                    // Generic recurrence keeps its previous best-effort insert
                    // behaviour; only the linked series path is all-or-nothing.
                    continue;
                }
                $created_ids[] = $event_id;
                if ($this->linked_series_atomic) {
                    $this->linked_series_created_ids[] = (int) $event_id;
                }
                $slug = IARF_Cal_Database::generate_slug($event_to_create['title'], $event_id);
                $slug_updated = IARF_Cal_Database::update_event($event_id, array('slug' => $slug));
                if ($this->linked_series_atomic && false === $slug_updated) {
                    $insert_failed = true;
                    break;
                }
                if (empty($first_event_slug)) $first_event_slug = $slug;
                if (isset($params['tags']) && is_array($params['tags'])) {
                    IARF_Cal_Database::handle_tags($event_id, $params['tags']);
                }
            }

            // A linked series is all-or-nothing. Verify the exact number of
            // inserted rows before any link, notification or activity work.
            if ($series_creation && ($insert_failed || count($created_ids) !== $expected_event_count)) {
                if ($this->linked_series_atomic) {
                    // The transaction owner rolls this back. Deleting here would
                    // be a second, weaker compensation path.
                    return new WP_Error(
                        'iarf_cal_worship_series_create_incomplete',
                        __('The recurring series could not be created completely. Nothing was kept.', 'iarf-network'),
                        array('status' => 500)
                    );
                }
                $cleanup = $this->discard_created_events($created_ids);
                return $this->compensated_create_error(
                    new WP_Error(
                        'iarf_cal_worship_series_create_incomplete',
                        __('The recurring series could not be created completely. Nothing was kept.', 'iarf-network'),
                        array('status' => 500)
                    ),
                    $created_ids,
                    $cleanup
                );
            }
        }

        if (!empty($created_ids)) {
            if ($has_worship_link_set) {
                $link_failure = null;
                foreach ($created_ids as $created_id) {
                    $applied = IARF_Cal_Worship_Query::apply_write_links($created_id, $validated_worship_links);
                    if (is_wp_error($applied)) {
                        $link_failure = $applied;
                        break;
                    }
                    // The same validated set must be present on every dated
                    // occurrence; a short write is a failed series, not success.
                    if ($series_creation && count(IARF_Cal_Worship_Relation::for_event($created_id)) !== count($validated_worship_links)) {
                        $link_failure = new WP_Error(
                            'iarf_cal_worship_series_link_count_mismatch',
                            __('The recurring series could not be linked completely. Nothing was kept.', 'iarf-network'),
                            array('status' => 503)
                        );
                        break;
                    }
                }
                if (is_wp_error($link_failure)) {
                    if ($this->linked_series_atomic) {
                        // Never compensate inside the transaction: the owner
                        // rolls back event and relation rows together.
                        return $link_failure;
                    }
                    // Create is compensated, not wrapped in the update path's
                    // atomic transaction. Only claim rollback after verifying
                    // both the created rows and their relations are gone.
                    $cleanup = $this->discard_created_events($created_ids);
                    return $this->compensated_create_error($link_failure, $created_ids, $cleanup);
                }
            }

            // The header is written only after every event and relation row has
            // succeeded and been checked, and before the owner commits. A failed
            // insert or readback aborts the whole transaction.
            if ($series_creation) {
                $stored_header = $this->store_linked_series_header(
                    (string) $base_data['recurrence_id'],
                    $series_plan,
                    $created_ids
                );
                if (is_wp_error($stored_header)) {
                    return $stored_header;
                }
                $series_plan['managed_revision'] = 1;
            }

            $is_update = !empty($request['id']); // An 'id' is present when this is called from update_item

            // Check if event is approved
            if ($base_data['status'] === 'approved') {
                $first_event = IARF_Cal_Database::get_event($created_ids[0]);
                if ($first_event) {
                    // Schedule Emails (Keep delay for emails)
                    if (!$is_update) {
                        if ( 'suppress' !== $notification_policy['announcements'] ) {
                            $announcements_queued = $this->schedule_new_event_notifications($first_event);
                        }
                        if ( 'suppress' !== $notification_policy['reminders'] ) {
                            $reminders_queued = (int) IARF_Cal_Helpers::create_reminders_for_event($first_event, $notification_policy);
                        }
                    }

                    // ADDED: Post to BuddyPress Activity Immediately
                    if ( 'suppress' !== $notification_policy['announcements'] && function_exists('iarf_cal_post_event_activity')) {
                        iarf_cal_post_event_activity($first_event);
                    }
                }
            }

            // Later dates of a new series, and a group's rule, get their reminders from the window job.
            if ('approved' === (string) ($base_data['status'] ?? '') && 'suppress' !== $notification_policy['reminders']) {
                IARF_Cal_Database::queue_reminder_window_refresh();
            }

            $first_created_event = IARF_Cal_Database::get_event($created_ids[0]);
            $prepared_event = IARF_Cal_Helpers::prepare_event_for_display($first_created_event);

            $series_receipt = null;
            if ($series_creation) {
                $series_receipt = array(
                    'recurrence_id'   => (string) ($base_data['recurrence_id'] ?? ''),
                    'event_ids'       => array_map('intval', $created_ids),
                    'event_count'     => count($created_ids),
                    'managed'         => true,
                    'managed_revision' => (int) $series_plan['managed_revision'],
                    'recurrence_type' => (string) $series_plan['recurrence_type'],
                    'advanced'        => !empty($series_plan['advanced']),
                    'link_count'      => count($validated_worship_links),
                    'schedule'        => $series_plan['schedule'],
                );
            }

            if (rest_sanitize_boolean($request->get_param('_minimal'))) {
                $response_data = array(
                    'message' => __('Event created successfully.', 'iarf-network'),
                    'id'      => $prepared_event->id,
                    'url'     => $prepared_event->event_url,
                );
                $response_data['notification_receipt'] = $this->notification_receipt( $notification_policy, $announcements_queued, $reminders_queued );
                if (is_array($series_receipt)) {
                    $response_data['worship_series_receipt'] = $series_receipt;
                }
                return new WP_REST_Response($response_data, 201);
            }

            $response = $this->prepare_item_for_response($prepared_event, $request);
            $response->set_status(201);
            $response = $this->add_picture_error( $this->add_notification_receipt( $response, $this->notification_receipt( $notification_policy, $announcements_queued, $reminders_queued ) ), IARF_Cal_Database::get_event((int) $prepared_event->id) );
            if (is_array($series_receipt) && $response instanceof WP_REST_Response && is_array($response->get_data())) {
                $response_data = $response->get_data();
                $response_data['worship_series_receipt'] = $series_receipt;
                $response->set_data($response_data);
            }
            return $response;

        } else {
            return new WP_Error('rest_cannot_create', __('Failed to add event(s). Please try again.', 'iarf-network'), array('status' => 500));
        }
    }

    /**
     * The rule of a generic recurring event, checked before any date is planned. A value outside the
     * offered intervals would step no date, and an end without a date or count would run to the limit.
     *
     * @param array<string, mixed> $base_data Prepared event data with the recurrence fields.
     * @return WP_Error|null
     */
    private function generic_recurrence_error(array $base_data) {
        if (!in_array($base_data['recurrence_type'], self::GENERIC_RECURRENCE_TYPES, true)) {
            return new WP_Error('rest_invalid_param', __('The recurrence type must be weekly, biweekly, triweekly or monthly.', 'iarf-network'), array('status' => 400));
        }
        if ('on_date' === $base_data['recurrence_end_type']) {
            return empty($base_data['recurrence_end_date'])
                ? new WP_Error('rest_invalid_param', __('A recurring event that ends on a date needs that end date.', 'iarf-network'), array('status' => 400))
                : null;
        }
        if ('after_occurrences' === $base_data['recurrence_end_type']) {
            return (int) $base_data['recurrence_occurrences'] >= 1
                ? null
                : new WP_Error('rest_invalid_param', __('A recurring event that ends after a number of occurrences needs that number.', 'iarf-network'), array('status' => 400));
        }
        return new WP_Error('rest_invalid_param', __('A recurring event must end on a date or after a number of occurrences.', 'iarf-network'), array('status' => 400));
    }

    /**
     * A permanent delete of one event. Its picture's protected copy goes once no event uses the picture.
     */
    private function delete_event_releasing_picture($event_id) {
        $pictures = IARF_Cal_Database::picture_ids_for_events(array($event_id));
        $result = IARF_Cal_Database::delete_event($event_id);
        if (false !== $result) {
            IARF_Cal_Protected_Media::release_unused_pictures($pictures);
        }
        return $result;
    }

    /**
     * Remove partially created events and report exactly what survived.
     *
     * The caller only claims a rollback after both the event row and its
     * relation rows are observed absent. A failed delete or a surviving row is
     * reported as uncertain recovery state instead of success.
     *
     * @param array<int,int> $event_ids Created event IDs.
     * @return array{recovery_ids:array<int,int>,delete_failed_ids:array<int,int>}
     */
    private function discard_created_events($event_ids) {
        $recovery_ids = array();
        $delete_failed_ids = array();
        foreach ((array) $event_ids as $rollback_id) {
            $rollback_id = (int) $rollback_id;
            if ($rollback_id < 1) {
                continue;
            }
            $deleted = IARF_Cal_Database::delete_event($rollback_id);
            if (false === $deleted) {
                $delete_failed_ids[] = $rollback_id;
            }
            $remaining_event = IARF_Cal_Database::get_event($rollback_id);
            $remaining_links = IARF_Cal_Worship_Relation::for_event($rollback_id);
            if (null !== $remaining_event || !empty($remaining_links)) {
                $recovery_ids[] = $rollback_id;
            }
        }
        return array(
            'recovery_ids'      => $recovery_ids,
            'delete_failed_ids' => $delete_failed_ids,
        );
    }

    /**
     * Build a fail-closed create error after compensating deletions.
     *
     * @param WP_Error                    $cause       Original failure.
     * @param array<int,int>              $created_ids Events that were created.
     * @param array<string,array<int,int>> $cleanup    Output of discard_created_events().
     * @return WP_Error
     */
    private function compensated_create_error($cause, $created_ids, $cleanup) {
        $data = (array) $cause->get_error_data();
        $data['event_ids'] = array_map('intval', (array) $created_ids);
        $data['delete_failed_ids'] = array_values($cleanup['delete_failed_ids'] ?? array());
        if (!empty($cleanup['recovery_ids'])) {
            $data['status'] = 503;
            $data['committed'] = true;
            $data['uncertain'] = true;
            $data['rolled_back'] = false;
            $data['retryable'] = false;
            $data['recovery_event_ids'] = array_values($cleanup['recovery_ids']);
            return new WP_Error(
                'iarf_cal_worship_create_recovery_required',
                __('The event or series could not be saved completely and automatic cleanup was not confirmed. Review the reported event IDs before retrying.', 'iarf-network'),
                $data
            );
        }
        $data['committed'] = false;
        $data['rolled_back'] = true;
        return new WP_Error($cause->get_error_code(), $cause->get_error_message(), $data);
    }

    /** Normalize a persisted or request-normalized timestamp to UTC text. */
    private function normalized_schedule_utc( $value ) {
        if ( null === $value || '' === (string) $value ) return '';
        try {
            return ( new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) ) )
                ->setTimezone( new DateTimeZone( 'UTC' ) )
                ->format( 'Y-m-d H:i:s' );
        } catch ( Exception $e ) {
            return (string) $value;
        }
    }

    /** Return only the schedule fields that affect an approved simple event. */
    private function simple_event_schedule_signature( $event ) {
        $event = (array) $event;
        return [
            'start_date' => $this->normalized_schedule_utc( $event['start_date'] ?? null ),
            'end_date' => $this->normalized_schedule_utc( $event['end_date'] ?? null ),
            'event_timezone' => (string) ( $event['event_timezone'] ?? '' ),
        ];
    }

    /** Pure schedule comparator for simple events; title/content are ignored. */
    private function simple_event_schedule_equal( $left, $right ) {
        return $this->simple_event_schedule_signature( $left ) === $this->simple_event_schedule_signature( $right );
    }

    /** Return a deterministic sorted multiset of occurrence schedules. */
    private function multisession_schedule_signature( $sessions ) {
        $signature = [];
        foreach ( (array) $sessions as $session ) {
            $session = (array) $session;
            $signature[] = [
                'start_date' => $this->normalized_schedule_utc( $session['start_date'] ?? null ),
                'end_date' => $this->normalized_schedule_utc( $session['end_date'] ?? null ),
                'event_timezone' => (string) ( $session['event_timezone'] ?? '' ),
            ];
        }
        usort( $signature, static function ( $left, $right ) {
            return strcmp( (string) json_encode( $left ), (string) json_encode( $right ) );
        } );
        return $signature;
    }

    /** Pure comparator for multi-session schedules; IDs and titles are ignored. */
    private function multisession_schedule_equal( $left, $right ) {
        return $this->multisession_schedule_signature( $left ) === $this->multisession_schedule_signature( $right );
    }

    /**
     * Update one item from the collection.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function update_item($request) {
        $params = $request->get_params();
        $event_id = (int) ($request['id'] ?? 0);
        if ($event_id < 1) {
            return $this->perform_update_item($request);
        }

        // Restoring one retained cancelled occurrence publishes it again, so it
        // takes the site publication lock before the series lock, exactly as the
        // managed create path does. The generic wrapper below would hold the
        // series lock first and invert that order, so this operation owns its
        // whole lock scope here.
        if ('restore_occurrence' === $this->requested_recurrence_scope($params)) {
            return $this->restore_managed_occurrence($request);
        }

        $series_lookup = IARF_Cal_Database::get_event_recurrence_id_checked($event_id);
        if (is_wp_error($series_lookup)) {
            return $series_lookup;
        }
        $series_id = trim((string) $series_lookup);

        $needs_event_lock = array_key_exists('worship_links', $params)
            || (isset($params['is_recurring']) && rest_sanitize_boolean($params['is_recurring']))
            || (isset($params['has_sessions']) && rest_sanitize_boolean($params['has_sessions']));

        // Every write to a recurring series, including legacy clients that omit
        // worship_links, shares one lock derived from the series identity. The
        // selected occurrence ID is deliberately not part of that lock.
        if ('' !== $series_id) {
            $lock = IARF_Cal_Worship_Query::acquire_series_lock($series_id);
            if (is_wp_error($lock)) {
                return $lock;
            }
            try {
                // Re-read the state under the chosen lock. Never take a second
                // lock while holding this one; a different series is a retry,
                // not a reason to invert the lock order.
                $rechecked = IARF_Cal_Database::get_event_recurrence_id_checked($event_id);
                if (is_wp_error($rechecked)) {
                    return $rechecked;
                }
                if (trim((string) $rechecked) !== $series_id) {
                    return $this->event_lock_state_changed_error();
                }
                return $this->perform_update_item($request);
            } finally {
                IARF_Cal_Worship_Query::release_series_lock($series_id);
            }
        }

        if (!$needs_event_lock) {
            return $this->perform_update_item($request);
        }

        $lock = IARF_Cal_Worship_Query::acquire_event_lock($event_id);
        if (is_wp_error($lock)) {
            return $lock;
        }
        try {
            $rechecked = IARF_Cal_Database::get_event_recurrence_id_checked($event_id);
            if (is_wp_error($rechecked)) {
                return $rechecked;
            }
            if ('' !== trim((string) $rechecked)) {
                // The event became part of a series after the first read. Do
                // not acquire the series lock underneath this event lock.
                return $this->event_lock_state_changed_error();
            }
            return $this->perform_update_item($request);
        } finally {
            IARF_Cal_Worship_Query::release_event_lock($event_id);
        }
    }

    /**
     * Begin the bounded write transaction used by link-bearing single-event
     * changes. Existing transaction control is authoritative; an unavailable
     * transaction fails closed instead of claiming atomicity.
     *
     * @return object|false
     */
    private function begin_worship_write_transaction() {
        global $wpdb;
        if (!class_exists('IARF_Database_Transaction_Control')) {
            return false;
        }
        try {
            $control = new IARF_Database_Transaction_Control($wpdb);
            $started = $control->run_query('START TRANSACTION');
            return is_int($started) ? $control : false;
        } catch (Throwable $error) {
            return false;
        }
    }

    /**
     * Finish the bounded write transaction.
     *
     * @param object|false $control Transaction control.
     * @param bool         $commit  True to commit, false to roll back.
     * @return bool
     */
    private function finish_worship_write_transaction($control, $commit) {
        if (!is_object($control)) {
            return false;
        }
        try {
            $result = $control->run_query($commit ? 'COMMIT AND NO CHAIN NO RELEASE' : 'ROLLBACK AND NO CHAIN NO RELEASE');
            return is_int($result);
        } catch (Throwable $error) {
            return false;
        }
    }

    /** The recurring edit could not be made safely. */
    private function event_replace_transaction_unavailable() {
        return new WP_Error(
            'iarf_cal_event_transaction_unavailable',
            __('The event could not be changed safely.', 'iarf-network'),
            array('status' => 503)
        );
    }

    /**
     * Begin the delete-and-recreate transaction used by recurring edits.
     *
     * A caller-owned transaction is joined so the replacement never nests,
     * an idle connection is taken over, and an unknown state fails closed
     * before anything is deleted.
     *
     * @return array{control:object,owns:bool}|WP_Error
     */
    private function begin_event_replace_transaction() {
        global $wpdb;
        if (!class_exists('IARF_Database_Transaction_Control')) {
            return $this->event_replace_transaction_unavailable();
        }
        try {
            $control = new IARF_Database_Transaction_Control($wpdb);
            $state = $control->transaction_state();
        } catch (Throwable $error) {
            return $this->event_replace_transaction_unavailable();
        }
        if (null === $state) {
            return $this->event_replace_transaction_unavailable();
        }
        if (true === $state) {
            return array('control' => $control, 'owns' => false);
        }

        try {
            $started = $control->run_query('START TRANSACTION');
        } catch (Throwable $error) {
            return $this->event_replace_transaction_unavailable();
        }
        if (!is_int($started)) {
            return $this->event_replace_transaction_unavailable();
        }
        try {
            $started_state = $control->transaction_state();
        } catch (Throwable $error) {
            $started_state = null;
        }
        if (true !== $started_state) {
            try { $control->run_query('ROLLBACK AND NO CHAIN NO RELEASE'); } catch (Throwable $error) {}
            return $this->event_replace_transaction_unavailable();
        }
        return array('control' => $control, 'owns' => true);
    }

    /**
     * Finish the recurring-edit transaction. Only a transaction this block owns
     * is ended; a borrowed one belongs to the caller.
     *
     * @param array<string,mixed>|null $transaction Transaction handle.
     * @param bool                     $commit      True to commit, false to roll back.
     * @return bool
     */
    private function finish_event_replace_transaction($transaction, $commit) {
        if (!is_array($transaction) || !isset($transaction['control']) || !is_object($transaction['control'])) {
            return false;
        }
        if (empty($transaction['owns'])) {
            return true;
        }
        $control = $transaction['control'];
        try {
            $finished = $control->run_query($commit ? 'COMMIT AND NO CHAIN NO RELEASE' : 'ROLLBACK AND NO CHAIN NO RELEASE');
        } catch (Throwable $error) {
            $finished = null;
        }
        if (is_int($finished)) {
            return true;
        }
        if ($commit) {
            // A failed commit is fenced by an explicit rollback.
            try { $control->run_query('ROLLBACK AND NO CHAIN NO RELEASE'); } catch (Throwable $error) {}
        }
        return false;
    }

    /**
     * Explicit staff correction of one dated occurrence in a linked series.
     *
     * This is deliberately narrower than a generic event update: it patches
     * only the native row and never rebuilds the series, so numeric IDs,
     * recurrence metadata, sibling dates and relations survive. Any field that
     * could change scope, status, source, recurrence, links or registration is
     * refused before a write. Announcements and reminders stay suppressed.
     *
     * @param WP_REST_Request     $request         Full request.
     * @param object              $original_event  Row read under the series lock.
     * @param array<string,mixed> $params          Request parameters.
     * @param array<int,string>   $payload_fields  Supplied non-control fields.
     * @param string              $scope           Normalized recurrence_scope.
     * @return WP_REST_Response|WP_Error
     */
    private function update_linked_occurrence($request, $original_event, $params, $payload_fields, $scope) {
        if ('occurrence' !== $scope) {
            return new WP_Error(
                'iarf_cal_event_recurrence_scope_invalid',
                __('recurrence_scope must be occurrence for a single dated correction.', 'iarf-network'),
                array('status' => 400, 'path' => '/recurrence_scope')
            );
        }
        if (!IARF_Cal_Database::current_user_can_moderate_events()) {
            return new WP_Error(
                'rest_forbidden',
                __('Only staff may correct one occurrence of a linked series.', 'iarf-network'),
                array('status' => 403)
            );
        }
        if (
            'single' !== (string) ($original_event->event_type ?? '')
            || (int) ($original_event->parent_id ?? 0) > 0
            || '' === trim((string) ($original_event->recurrence_id ?? ''))
            || '' === (string) ($original_event->start_date ?? '')
        ) {
            return new WP_Error(
                'iarf_cal_event_occurrence_target_unsupported',
                __('recurrence_scope=occurrence applies only to one dated single occurrence of a recurring series.', 'iarf-network'),
                array('status' => 409, 'retryable' => false)
            );
        }
        // A trashed row is retained lifecycle state, not a mutable date. This
        // mirrors worship_occurrence_editable=false for the same row: only the
        // explicit restore operation may change it.
        if ('trash' === (string) ($original_event->status ?? '')) {
            return new WP_Error(
                'iarf_cal_event_occurrence_cancelled',
                __('This occurrence is cancelled, so it cannot be corrected. Restore it with recurrence_scope=restore_occurrence first.', 'iarf-network'),
                array('status' => 409, 'retryable' => false, 'field' => 'status')
            );
        }
        if (!class_exists('IARF_Cal_Worship_Relation') || !IARF_Cal_Worship_Relation::is_available()) {
            return new WP_Error(
                'iarf_cal_worship_not_installed',
                __('The worship calendar is not available yet.', 'iarf-network'),
                array('status' => 503, 'retryable' => false)
            );
        }
        if (empty(IARF_Cal_Worship_Relation::for_event((int) $original_event->id))) {
            return new WP_Error(
                'iarf_cal_event_occurrence_not_linked',
                __('This recurring date has no worship links. Use the guarded whole-series lifecycle instead.', 'iarf-network'),
                array('status' => 409, 'retryable' => false)
            );
        }

        $allowed = array('title', 'description', 'start_date', 'end_date', 'event_timezone');
        $disallowed = array_values(array_diff($payload_fields, array_merge($allowed, array('recurrence_scope'))));
        foreach (array('worship_revision', 'notification_policy') as $control_field) {
            if (array_key_exists($control_field, $params)) {
                $disallowed[] = $control_field;
            }
        }
        foreach (array('bypass_requirements', 'source_sync') as $boolean_control) {
            if (!empty($params[$boolean_control])) {
                $disallowed[] = $boolean_control;
            }
        }
        $disallowed = array_values(array_unique($disallowed));
        if (!empty($disallowed)) {
            return new WP_Error(
                'iarf_cal_event_occurrence_field_unsupported',
                __('A single-occurrence correction may change only title, description, start_date, end_date and event_timezone. Status, category, scope, source, recurrence, link and registration fields must be changed through their own guarded operations.', 'iarf-network'),
                array('status' => 400, 'retryable' => false, 'fields' => $disallowed)
            );
        }
        $changed_fields = array_values(array_intersect($allowed, array_keys($params)));
        if (empty($changed_fields)) {
            return new WP_Error(
                'iarf_cal_event_occurrence_empty',
                __('Send at least one occurrence field to change.', 'iarf-network'),
                array('status' => 400, 'retryable' => false)
            );
        }
        foreach ($allowed as $field) {
            if (array_key_exists($field, $params) && !is_scalar($params[$field])) {
                return new WP_Error(
                    'iarf_cal_event_occurrence_field_invalid',
                    __('An occurrence field has an invalid type.', 'iarf-network'),
                    array('status' => 400, 'retryable' => false, 'field' => $field)
                );
            }
        }

        // A correction may publish new title or description text on a linked
        // series occurrence. It must not become a second access route.
        $public_field_error = $this->public_field_room_or_secret_error($params);
        if (is_wp_error($public_field_error)) {
            return $public_field_error;
        }

        $data = array();
        if (array_key_exists('title', $params)) {
            $title = sanitize_text_field((string) $params['title']);
            if ('' === $title) {
                return new WP_Error('iarf_cal_event_occurrence_title_invalid', __('The title cannot be empty.', 'iarf-network'), array('status' => 400));
            }
            $data['title'] = $title;
        }
        if (array_key_exists('description', $params)) {
            $description = wp_kses_post((string) $params['description']);
            if ('' === trim(wp_strip_all_tags($description))) {
                return new WP_Error('iarf_cal_event_occurrence_description_invalid', __('The description cannot be empty.', 'iarf-network'), array('status' => 400));
            }
            $data['description'] = $description;
        }

        $timezone = (string) ($original_event->event_timezone ?? '');
        if (array_key_exists('event_timezone', $params)) {
            $candidate = iarf_canonical_iana_timezone(sanitize_text_field((string) $params['event_timezone']));
            if ('' === $candidate) {
                return new WP_Error('iarf_cal_event_occurrence_timezone_invalid', __('Choose a valid IANA event_timezone.', 'iarf-network'), array('status' => 400));
            }
            $timezone = $candidate;
            $data['event_timezone'] = $candidate;
        }
        if ('' === iarf_canonical_iana_timezone($timezone)) {
            return new WP_Error('iarf_cal_event_occurrence_timezone_invalid', __('The stored event_timezone is not valid, so this date cannot be corrected safely.', 'iarf-network'), array('status' => 409));
        }
        $event_tz = new DateTimeZone($timezone);

        // A registered occurrence with a stored deadline cannot move in time:
        // this increment does not preserve the per-date deadline semantics, so
        // only its text may be corrected.
        if (!empty($original_event->requires_registration) && !empty($original_event->registration_deadline)) {
            foreach (array('start_date', 'end_date', 'event_timezone') as $time_field) {
                if (array_key_exists($time_field, $params)) {
                    return new WP_Error(
                        'iarf_cal_event_occurrence_registration_locked',
                        __('This occurrence has a registration deadline, so its date, time or time zone cannot be changed here. Correct the title or description, or manage the registration separately.', 'iarf-network'),
                        array('status' => 409, 'retryable' => false, 'field' => $time_field)
                    );
                }
            }
        }

        // A managed slot keeps its original local date as its durable identity.
        // Time-of-day corrections are allowed; a date or zone move is not.
        $managed_header = null;
        if ($this->linked_series_storage_is_available()) {
            $managed_header = IARF_Cal_Worship_Series_Storage::find_for_series((string) $original_event->recurrence_id);
            if (is_wp_error($managed_header)) {
                return $managed_header;
            }
        }
        if (
            is_array($managed_header)
            && array_key_exists('event_timezone', $params)
            && sanitize_text_field((string) $params['event_timezone']) !== (string) ($original_event->event_timezone ?? '')
        ) {
            return new WP_Error(
                'iarf_cal_event_occurrence_slot_identity',
                __('A managed series occurrence cannot change its time zone, because that could move its original slot date. Correct the time of day instead.', 'iarf-network'),
                array('status' => 409, 'retryable' => false, 'field' => 'event_timezone')
            );
        }

        try {
            $utc_tz = new DateTimeZone('UTC');
            $stored_start = new DateTimeImmutable((string) $original_event->start_date, $utc_tz);
            $stored_end = new DateTimeImmutable((string) ($original_event->end_date ?: $original_event->start_date), $utc_tz);
        } catch (Exception $error) {
            return new WP_Error('iarf_cal_event_occurrence_schedule_invalid', __('The stored occurrence schedule is invalid, so it cannot be corrected safely.', 'iarf-network'), array('status' => 409));
        }
        $duration = $stored_start->diff($stored_end);
        if (!empty($duration->invert)) {
            return new WP_Error('iarf_cal_event_occurrence_schedule_invalid', __('The stored occurrence ends before it starts, so it cannot be corrected safely.', 'iarf-network'), array('status' => 409));
        }

        $new_start = $stored_start;
        if (array_key_exists('start_date', $params)) {
            $parsed = $this->strict_local_occurrence_datetime((string) $params['start_date'], $event_tz);
            if (is_wp_error($parsed)) {
                return $parsed;
            }
            if (is_array($managed_header)) {
                $slot_date = null;
                foreach ($managed_header['slots'] as $slot) {
                    if ((int) $slot['event_id'] === (int) $original_event->id) {
                        $slot_date = (string) $slot['local_date'];
                        break;
                    }
                }
                if (null === $slot_date) {
                    return new WP_Error(
                        'iarf_cal_event_occurrence_slot_not_found',
                        __('This occurrence is not present in its managed series metadata, so it cannot be corrected safely.', 'iarf-network'),
                        array('status' => 409, 'retryable' => false)
                    );
                }
                if (substr((string) $parsed['local'], 0, 10) !== $slot_date) {
                    return new WP_Error(
                        'iarf_cal_event_occurrence_slot_identity',
                        __('A managed series occurrence keeps its original local date. Correct only its time of day, or create a new series for a different date.', 'iarf-network'),
                        array('status' => 409, 'retryable' => false, 'field' => 'start_date')
                    );
                }
            }
            $new_start = new DateTimeImmutable($parsed['utc'], $utc_tz);
            $data['start_date'] = $parsed['utc'];
            if (!array_key_exists('end_date', $params)) {
                // Preserve the occurrence's duration instead of leaving an end
                // before a moved start.
                $data['end_date'] = $new_start->add($duration)->format('Y-m-d H:i:s');
            }
        }

        if (array_key_exists('end_date', $params)) {
            $parsed = $this->strict_local_occurrence_datetime((string) $params['end_date'], $event_tz);
            if (is_wp_error($parsed)) {
                return $parsed;
            }
            $new_end = new DateTimeImmutable($parsed['utc'], $utc_tz);
            if ($new_end <= $new_start) {
                return new WP_Error('iarf_cal_event_occurrence_end_before_start', __('The occurrence end must be after its start.', 'iarf-network'), array('status' => 400));
            }
            $data['end_date'] = $parsed['utc'];
        }

        $result = IARF_Cal_Database::update_event((int) $original_event->id, $data);
        if (false === $result) {
            return new WP_Error(
                'rest_cannot_update',
                __('Could not correct the occurrence.', 'iarf-network'),
                array('status' => 500, 'committed' => false, 'retryable' => true)
            );
        }

        $updated = IARF_Cal_Database::get_event((int) $original_event->id);
        if (
            !$updated
            || 'single' !== (string) ($updated->event_type ?? '')
            || (int) ($updated->parent_id ?? 0) > 0
            || (string) ($updated->recurrence_id ?? '') !== (string) ($original_event->recurrence_id ?? '')
        ) {
            return new WP_Error(
                'iarf_cal_event_occurrence_unverified',
                __('The occurrence was written but its series identity could not be confirmed. Reload it before making further changes.', 'iarf-network'),
                array('status' => 503, 'committed' => true, 'retryable' => false)
            );
        }
        foreach (array('title', 'description', 'start_date', 'end_date', 'event_timezone') as $field) {
            if (array_key_exists($field, $data) && (string) ($updated->{$field} ?? '') !== (string) $data[$field]) {
                return new WP_Error(
                    'iarf_cal_event_occurrence_unverified',
                    __('The occurrence was written but one or more values could not be confirmed. Reload it before making further changes.', 'iarf-network'),
                    array('status' => 503, 'committed' => true, 'retryable' => false, 'field' => $field)
                );
            }
        }

        $receipt = $this->notification_receipt(array('announcements' => 'suppress', 'reminders' => 'suppress'));
        $prepared_event = IARF_Cal_Helpers::prepare_event_for_display($updated);
        if (rest_sanitize_boolean($request->get_param('_minimal'))) {
            return new WP_REST_Response(array(
                'message' => __('Occurrence corrected successfully.', 'iarf-network'),
                'id'      => (int) $prepared_event->id,
                'url'     => $prepared_event->event_url,
                'notification_receipt' => $receipt,
            ), 200);
        }
        $response = $this->prepare_item_for_response($prepared_event, $request);
        if (is_array($response->get_data())) {
            $response_data = $response->get_data();
            $response_data['recurrence_scope'] = 'occurrence';
            $response->set_data($response_data);
        }
        return $this->add_notification_receipt($response, $receipt);
    }

    /**
     * Parse a local wall-clock value strictly, rejecting DST gaps and repeats.
     *
     * Generic event date handling lets PHP normalize a nonexistent local time.
     * A single-occurrence correction must refuse it instead, because the stored
     * UTC instant would silently differ from what the editor typed.
     *
     * @param string       $value Local date/time text.
     * @param DateTimeZone $tz    Event timezone.
     * @return array{local:string,utc:string}|WP_Error
     */
    private function strict_local_occurrence_datetime($value, DateTimeZone $tz) {
        $value = trim((string) $value);
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(?::(\d{2}))?$/D', $value, $matches)) {
            return new WP_Error('iarf_cal_event_occurrence_date_invalid', __('Use a local date and time in YYYY-MM-DD HH:MM:SS form.', 'iarf-network'), array('status' => 400));
        }
        $local = $matches[1] . ' ' . $matches[2] . ':' . (isset($matches[3]) && 2 === strlen((string) $matches[3]) ? $matches[3] : '00');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, $tz);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            false === $parsed
            || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i:s') !== $local
        ) {
            return new WP_Error('iarf_cal_event_occurrence_date_invalid', __('Enter a real local calendar date and time.', 'iarf-network'), array('status' => 400));
        }

        $classification = $this->local_time_classification($local, $tz);
        if ('unique' !== $classification) {
            return new WP_Error(
                'iarf_cal_event_occurrence_date_' . $classification,
                'gap' === $classification
                    ? __('That local time does not exist because of a daylight-saving change. Choose another time.', 'iarf-network')
                    : __('That local time occurs twice because of a daylight-saving change. Choose an unambiguous time.', 'iarf-network'),
                array('status' => 400)
            );
        }

        return array(
            'local' => $local,
            'utc'   => $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        );
    }

    /**
     * Classify one local wall-clock value as unique, gap or ambiguous.
     *
     * @param string       $local Local Y-m-d H:i:s text.
     * @param DateTimeZone $tz    Event timezone.
     * @return string unique|gap|ambiguous|unknown
     */
    private function local_time_classification($local, DateTimeZone $tz) {
        try {
            $naive = new DateTimeImmutable($local, new DateTimeZone('UTC'));
            $timestamp = $naive->getTimestamp();
            $transitions = $tz->getTransitions($timestamp - 172800, $timestamp + 172800);
        } catch (Throwable $error) {
            return 'unknown';
        }
        if (empty($transitions)) {
            return 'unknown';
        }
        $offsets = array();
        foreach ($transitions as $transition) {
            $offsets[(int) $transition['offset']] = true;
        }
        $matches = 0;
        foreach (array_keys($offsets) as $offset) {
            $candidate = (new DateTimeImmutable('@' . ($timestamp - (int) $offset)))->setTimezone($tz);
            if ($candidate->format('Y-m-d H:i:s') === $local) {
                ++$matches;
            }
        }
        if (0 === $matches) {
            return 'gap';
        }
        return 1 === $matches ? 'unique' : 'ambiguous';
    }

    /**
     * Unlocked update body. The public wrapper holds the series lock for every
     * recurring row and the event lock whenever a single event carries
     * worship_links or is converted to a series/multi-session event.
     */
    private function perform_update_item($request) {
        $event_id = $request['id'];
        $original_event = IARF_Cal_Database::get_event($event_id);
        if (!$original_event) {
            return new WP_Error('rest_not_found', __('Event not found.', 'iarf-network'), array('status' => 404));
        }

        $protected_source_fields = array(
            'organiser_type', 'organiser_detail', 'organisers', 'contributors',
            'source_type', 'source_id', 'source_sub_id', 'source_revision'
        );
        $requested_source_fields = array_intersect($protected_source_fields, array_keys($request->get_params()));
        $original_source_type = (string) ($original_event->source_type ?? '');
        $can_manage_original_source = $this->current_user_can_manage_source(
            $original_source_type,
            (int) ($original_event->source_id ?? 0),
            (int) ($original_event->source_sub_id ?? 0),
            (int) ($original_event->working_group_id ?? 0)
        );
        if (
            in_array($original_source_type, array('iarf_lms', 'iarf_meeting'), true)
            && !empty($requested_source_fields)
            && (!$request->get_param('source_sync') || !$can_manage_original_source)
        ) {
            return new WP_Error(
                'rest_source_owned',
                __('This event is managed by its source record. Edit the source instead.', 'iarf-network'),
                array('status' => 409, 'source_type' => $original_source_type, 'source_id' => (int) $original_event->source_id)
            );
        }

        // A request may also make an ordinary event a course or meeting event. Sync and the source lookups then treat it
        // as that source, so the source the request names must be authorised as on create.
        $request_params = $request->get_params();
        $requested_source_type = array_key_exists('source_type', $request_params)
            ? sanitize_key((string) $request_params['source_type'])
            : $original_source_type;
        if (!empty($requested_source_fields) && in_array($requested_source_type, array('iarf_lms', 'iarf_meeting'), true)) {
            $requested_source_id = array_key_exists('source_id', $request_params) ? absint($request_params['source_id']) : (int) ($original_event->source_id ?? 0);
            $requested_source_sub_id = array_key_exists('source_sub_id', $request_params) ? absint($request_params['source_sub_id']) : (int) ($original_event->source_sub_id ?? 0);
            $requested_group_id = array_key_exists('working_group_id', $request_params) ? absint($request_params['working_group_id']) : (int) ($original_event->working_group_id ?? 0);
            if (!$request->get_param('source_sync') || !$this->current_user_can_manage_source($requested_source_type, $requested_source_id, $requested_source_sub_id, $requested_group_id)) {
                return new WP_Error('rest_invalid_source_owner', __('The source-owned event could not be authorized.', 'iarf-network'), array('status' => 403));
            }
        }

        $can_manage_original_group = $this->current_user_can_manage_working_group($original_event->working_group_id ?? 0);
        $can_manage_source = in_array($original_source_type, array('iarf_lms', 'iarf_meeting'), true)
            && $can_manage_original_source;

        // Check permissions
        if (!IARF_Cal_Database::current_user_can_moderate_events() && !$can_manage_original_group && !$can_manage_source && $original_event->created_by != get_current_user_id()) {
             return new WP_Error('rest_forbidden', __('You do not have permission to edit this event.', 'iarf-network'), array('status' => 403));
        }

        $params = $request->get_params();
        if (array_key_exists('worship_recurrence_rule', $params)) {
            return $this->worship_recurrence_rule_context_error();
        }
        // The managed revision is only meaningful to the explicit restore
        // operation, which update_item dispatches before this unlocked body.
        // Refuse it here rather than treating it as an editable payload field.
        if (array_key_exists('worship_series_revision', $params)) {
            return new WP_Error(
                'iarf_cal_worship_series_revision_scope',
                __('worship_series_revision applies only to recurrence_scope=restore_occurrence. Omit it for an ordinary update; cancel one managed occurrence with DELETE instead.', 'iarf-network'),
                array('status' => 400, 'path' => '/worship_series_revision')
            );
        }
        // Validate a supplied language before anything is deleted, and carry the
        // stored value over when the edit stays silent about it. A value equal to
        // the stored language stays acceptable after that language is disabled.
        $series_language = null;
        $stored_language = iarf_cal_normalize_content_language((string) ($original_event->content_language ?? ''));
        if (array_key_exists('content_language', $params)) {
            $accepted_language = iarf_cal_validate_content_language($params['content_language'], $stored_language);
            if (is_wp_error($accepted_language)) {
                return $accepted_language;
            }
            $series_language = $accepted_language;
        } elseif ('' !== $stored_language) {
            $series_language = $stored_language;
        }
        $notification_policy = $this->notification_policy_for_request( $request, $original_event );
        if ( is_wp_error( $notification_policy ) ) return $notification_policy;
        $announcements_queued = false;
        $reminders_queued = 0;
        $payload_fields = array_diff(
            array_keys($params),
            array('id', '_minimal', '_locale', '_fields', 'context', 'bypass_requirements', 'source_sync', 'notification_policy', 'worship_revision', 'worship_series_revision', 'recurrence_scope')
        );

        $recurrence_scope = $this->requested_recurrence_scope($params);
        if ('' !== $recurrence_scope) {
            return $this->update_linked_occurrence($request, $original_event, $params, $payload_fields, $recurrence_scope);
        }

        $worship_links_supplied = array_key_exists('worship_links', $params);
        $validated_worship_links = null;
        if ($worship_links_supplied) {
            $notification_policy['announcements'] = 'suppress';
            $notification_policy['reminders'] = 'suppress';
            if (!IARF_Cal_Database::current_user_can_moderate_events()) {
                return new WP_Error('rest_forbidden', __('You do not have permission to change worship links.', 'iarf-network'), array('status' => 403));
            }
            // A cancelled managed occurrence is retained evidence: its links
            // are exactly what the explicit restore revalidates. Rewriting them
            // here would reopen a mutated row without any lifecycle operation.
            if ('trash' === (string) ($original_event->status ?? '')) {
                $managed_header = $this->managed_series_header((string) ($original_event->recurrence_id ?? ''));
                if (is_wp_error($managed_header)) {
                    return $managed_header;
                }
                if (is_array($managed_header)) {
                    return new WP_Error(
                        'iarf_cal_worship_series_occurrence_cancelled',
                        __('This managed occurrence is cancelled, so its worship links cannot be changed. Restore it with the explicit restore operation first.', 'iarf-network'),
                        array('status' => 409, 'retryable' => false, 'worship_series' => true, 'managed' => true)
                    );
                }
            }

            $provided_revision = isset($params['worship_revision']) && is_string($params['worship_revision'])
                ? strtolower(trim($params['worship_revision']))
                : '';
            if (!preg_match('/^[a-f0-9]{64}$/', $provided_revision)) {
                return new WP_Error(
                    'iarf_cal_worship_revision_required',
                    __('Reload the event in staff edit context and send its worship_revision with worship_links.', 'iarf-network'),
                    array('status' => 400)
                );
            }

            $current_revision = IARF_Cal_Worship_Query::revision_for_event($event_id);
            if (!hash_equals($current_revision, $provided_revision)) {
                return new WP_Error(
                    'iarf_cal_worship_revision_stale',
                    __('The worship links changed since this event was loaded. Reload before saving.', 'iarf-network'),
                    array('status' => 409, 'retryable' => true)
                );
            }

            $validated_worship_links = IARF_Cal_Worship_Query::validate_write_links(
                $params['worship_links'],
                (int) ($params['category_id'] ?? ($original_event->category_id ?? 0)),
                array(
                    'event_type'    => (string) ($original_event->event_type ?? ''),
                    'recurrence_id' => (string) ($original_event->recurrence_id ?? ''),
                    'parent_id'     => (int) ($original_event->parent_id ?? 0),
                    'is_recurring'  => rest_sanitize_boolean($request->get_param('is_recurring')),
                    'has_sessions'  => rest_sanitize_boolean($request->get_param('has_sessions')),
                    'start_date'    => (string) ($params['start_date'] ?? ($original_event->start_date ?? '')),
                    'mode'          => 'update',
                )
            );
            if (is_wp_error($validated_worship_links)) {
                return $validated_worship_links;
            }

            // Attaching links to a recurring occurrence makes its existing
            // public fields part of the linked-series surface again. Refuse
            // obvious stored room addresses or credentials rather than
            // publishing them beside the safe directory route. A single
            // non-recurring linked event keeps its previous contract.
            if (!empty($original_event->recurrence_id) && !empty($validated_worship_links)) {
                $public_field_error = $this->stored_linked_series_access_error($original_event);
                if (!is_wp_error($public_field_error)) {
                    $public_field_error = $this->public_field_room_or_secret_error($params, $original_event);
                }
                if (is_wp_error($public_field_error)) {
                    return $public_field_error;
                }
            }

            // A link-only update never touches event fields, schema status,
            // schedule activity, reminders or announcements.
            if (count($payload_fields) === 1) {
                $transaction = $this->begin_worship_write_transaction();
                if (false === $transaction) {
                    return new WP_Error(
                        'iarf_cal_worship_transaction_unavailable',
                        __('The worship links could not be changed safely.', 'iarf-network'),
                        array('status' => 503, 'retryable' => true)
                    );
                }
                $applied = IARF_Cal_Worship_Query::apply_write_links($event_id, $validated_worship_links);
                if (is_wp_error($applied)) {
                    $this->finish_worship_write_transaction($transaction, false);
                    return $applied;
                }
                if (!$this->finish_worship_write_transaction($transaction, true)) {
                    return new WP_Error(
                        'iarf_cal_worship_transaction_failed',
                        __('The worship links could not be confirmed. Reload the event before trying again.', 'iarf-network'),
                        array('status' => 503, 'retryable' => true)
                    );
                }
                $updated_event = IARF_Cal_Database::get_event($event_id);
                $prepared_event = IARF_Cal_Helpers::prepare_event_for_display($updated_event);
                $receipt = $this->notification_receipt(array('announcements' => 'suppress', 'reminders' => 'suppress'));
                if (rest_sanitize_boolean($request->get_param('_minimal'))) {
                    return new WP_REST_Response(array(
                        'message' => __('Event updated successfully.', 'iarf-network'),
                        'id'      => $prepared_event->id,
                        'url'     => $prepared_event->event_url,
                        'notification_receipt' => $receipt,
                    ), 200);
                }
                return $this->add_notification_receipt($this->prepare_item_for_response($prepared_event, $request), $receipt);
            }
        }

        $converts_to_series = rest_sanitize_boolean($request->get_param('is_recurring'))
            || rest_sanitize_boolean($request->get_param('has_sessions'));
        // A linked single is never rebuilt implicitly into a series or
        // multi-session event. Raw rows count, including orphan/unpublished
        // links and the case where the worship audience is unavailable.
        if ($converts_to_series && IARF_Cal_Worship_Relation::is_available() && IARF_Cal_Worship_Relation::for_event($event_id)) {
            return new WP_Error(
                'iarf_cal_worship_links_target_unsupported',
                __('Remove the worship links before converting this event to a recurring series or multi-session event. Create a new linked series instead.', 'iarf-network'),
                array('status' => 409, 'retryable' => false)
            );
        }

        $source_course_id = (int) ($params['source_id'] ?? ($original_event->source_id ?? 0));
        $source_metadata_fields = array_merge($protected_source_fields, array('contact_user_id'));
        $is_source_metadata_patch = rest_sanitize_boolean($request->get_param('source_sync'))
            && $this->current_user_can_manage_source(
                (string) ($params['source_type'] ?? $original_source_type),
                $source_course_id,
                (int) ($params['source_sub_id'] ?? ($original_event->source_sub_id ?? 0)),
                (int) ($params['working_group_id'] ?? ($original_event->working_group_id ?? 0))
            )
            && empty(array_diff($payload_fields, $source_metadata_fields));

        if ($is_source_metadata_patch) {
            $data = $this->prepare_item_for_database($request, $original_event);
            if (is_wp_error($data)) return $data;
            if (false === IARF_Cal_Database::update_event($event_id, $data)) {
                return new WP_Error('rest_cannot_update', __('Could not update LMS event metadata.', 'iarf-network'), array('status' => 500));
            }
            iarf_cal_bump_public_cache_version();
            $updated_event = IARF_Cal_Database::get_event($event_id);
            return $this->prepare_item_for_response(IARF_Cal_Helpers::prepare_event_for_display($updated_event), $request);
        }

        if (count($payload_fields) === 1 && in_array('image_position', $payload_fields, true)) {
            $data = $this->prepare_item_for_database($request, $original_event);
            if (is_wp_error($data)) {
                return $data;
            }

            $result = IARF_Cal_Database::update_event($event_id, $data);
            if (false === $result) {
                return new WP_Error('rest_cannot_update', __('Could not update event.', 'iarf-network'), array('status' => 500));
            }

            $updated_event = IARF_Cal_Database::get_event($event_id);
            $prepared_event = IARF_Cal_Helpers::prepare_event_for_display($updated_event);
            if (rest_sanitize_boolean($request->get_param('_minimal'))) {
                return new WP_REST_Response(array(
                    'message' => __('Event updated successfully.', 'iarf-network'),
                    'id'      => $prepared_event->id,
                    'url'     => $prepared_event->event_url,
                ), 200);
            }

            return $this->prepare_item_for_response($prepared_event, $request);
        }

        $is_now_recurring = isset($params['is_recurring']) && rest_sanitize_boolean($params['is_recurring']);
        $has_sessions = isset($params['has_sessions']) && rest_sanitize_boolean($params['has_sessions']);
        $requested_group_id = isset($params['working_group_id']) ? (int) $params['working_group_id'] : (int) $original_event->working_group_id;
        if (!IARF_Cal_Database::current_user_can_moderate_events() && $requested_group_id && !$this->current_user_can_manage_working_group($requested_group_id)) {
            return new WP_Error('rest_forbidden', __('You do not have permission to assign this event to that group.', 'iarf-network'), array('status' => 403));
        }

        // A status or highlight change to one date of an ordinary recurring series changes that row only,
        // so it never reaches the whole-series rebuild below. Managed worship series and cancelled dates
        // keep their own checks.
        if (
            !empty($original_event->recurrence_id)
            && !empty($payload_fields)
            && array() === array_diff($payload_fields, array('status', 'highlighted'))
            && 'trash' !== (string) $original_event->status
        ) {
            $managed = $this->series_is_managed($original_event);
            if (is_wp_error($managed)) {
                return $managed;
            }
            if (!$managed) {
                return $this->update_series_date_status($request, $original_event);
            }
        }

        // A full-series replacement deletes every occurrence ID. Refuse it for
        // any series that retains a relation row on any date, even when the
        // selected occurrence shows none, and never rebuild an existing series
        // just to attach links. Per-date link-only edits cover existing dates.
        if (!empty($original_event->recurrence_id)) {
            $series_has_links = IARF_Cal_Worship_Query::series_has_raw_links((string) $original_event->recurrence_id);
            if (is_wp_error($series_has_links)) {
                return $series_has_links;
            }
            // A non-empty recurrence identity must be checked against the
            // managed store. During an outage this returns a 503 rather than
            // null, because a null would let a managed series whose links were
            // all cleared fall through to a destructive delete and rebuild.
            $managed_header = $this->managed_series_header((string) $original_event->recurrence_id);
            if (is_wp_error($managed_header)) {
                return $managed_header;
            }
            // A persisted structured recurrence keeps durable series identity
            // even when its managed metadata table is proven absent. It must
            // never fall through to a destructive delete-and-recreate, which
            // would lose that identity. Generic unlinked legacy series keep
            // their existing rebuild path.
            $structured_series = 'structured' === sanitize_key((string) ($original_event->recurrence_type ?? ''));
            if ($series_has_links || is_array($managed_header) || $structured_series) {
                $managed = is_array($managed_header);
                return new WP_Error(
                    'iarf_cal_worship_series_locked',
                    $managed
                        ? __('This recurring series is managed with durable worship metadata, so it cannot be rebuilt as a whole. Correct one dated occurrence individually or create a new series for future dates; the existing dates and their identity must be preserved.', 'iarf-network')
                        : ($structured_series
                            ? __('This structured worship series keeps a durable series identity that cannot be verified without its managed metadata. It cannot be rebuilt as a whole. Correct one dated occurrence individually, or create a new series for future dates.', 'iarf-network')
                            : __('This recurring series has worship links on one or more dates, so it cannot be rebuilt as a whole. Edit each dated occurrence\'s links individually; create a new series for future dates and keep these dated IDs.', 'iarf-network')),
                    array('status' => 409, 'retryable' => false, 'worship_series' => true, 'managed' => $managed)
                );
            }
            if ($worship_links_supplied) {
                return new WP_Error(
                    'iarf_cal_worship_series_links_not_supported',
                    __('Worship links are set when a recurring series is created. Edit a dated occurrence\'s links individually, or create a new series for future dates.', 'iarf-network'),
                    array('status' => 409, 'retryable' => false, 'worship_series' => true)
                );
            }
            // A dated occurrence is edited on its own row. Rebuilding the series
            // would delete its other dates, and a multi-session form would replace
            // this date with several, so both are refused before anything changes.
            if ($is_now_recurring || $has_sessions) {
                return new WP_Error(
                    'iarf_cal_recurring_series_whole_edit',
                    __('This date belongs to a recurring series, so it can only be edited on its own. Changing the whole series, or making this date a multi-session event, is not available here.', 'iarf-network'),
                    array('status' => 409, 'retryable' => false)
                );
            }
        }

        // A single event that becomes a recurring series is replaced by the series
        // it creates. A stored series row never reaches this block.
        if ($is_now_recurring) {
            // The delete and the re-create are one unit: create_item() can still
            // refuse the new payload, and the deleted row is the only copy of
            // the event.
            $replace_transaction = $this->begin_event_replace_transaction();
            if (is_wp_error($replace_transaction)) {
                return $replace_transaction;
            }

            $this->internal_recurring_replace = true;
            try {
                IARF_Cal_Database::delete_event($original_event->id);
                $replace_result = $this->create_item(
                    $request,
                    null,
                    $series_language
                );
            } catch (Throwable $error) {
                $this->finish_event_replace_transaction($replace_transaction, false);
                throw $error;
            } finally {
                $this->internal_recurring_replace = false;
            }

            if (is_wp_error($replace_result) || ($replace_result instanceof WP_REST_Response && $replace_result->get_status() >= 400)) {
                $this->finish_event_replace_transaction($replace_transaction, false);
                return $replace_result;
            }
            if (!$this->finish_event_replace_transaction($replace_transaction, true)) {
                return $this->event_replace_transaction_unavailable();
            }
            return $replace_result;
        }

        if ($has_sessions || $original_event->event_type === 'parent') {
            // Non-destructive update for multi-session events. Non-empty links
            // were rejected by the target contract; an explicit [] can still
            // clear a legacy relation from the parent.
            return $this->update_multisession_item($request, $original_event, $worship_links_supplied ? $validated_worship_links : null);
        }

        // Simple update of a single event, or of one dated occurrence of a series.
        $data = $this->prepare_item_for_database($request, $original_event);
        if (is_wp_error($data)) {
            return $data;
        }
        if (!empty($original_event->recurrence_id)) {
            // The recurrence rule belongs to the whole series, not to one date.
            unset($data['recurrence_type'], $data['recurrence_end_type'], $data['recurrence_end_date'], $data['recurrence_occurrences']);
        }
        $is_cover_position_only_update = array_keys($data) === array('image_position');
        // prepare_item_for_database() has already normalized supplied dates;
        // omitted schedule fields inherit their persisted values for this
        // comparison. Activity refresh is intentionally schedule-only.
        $effective_event = array_merge((array) $original_event, $data);
        $schedule_changed = !$this->simple_event_schedule_equal($original_event, $effective_event);

        $target_group_id = isset($data['working_group_id']) ? (int) $data['working_group_id'] : (int) $original_event->working_group_id;
        if (!IARF_Cal_Database::current_user_can_moderate_events() && $target_group_id && !$this->current_user_can_manage_working_group($target_group_id)) {
            return new WP_Error('rest_forbidden', __('You do not have permission to assign this event to that group.', 'iarf-network'), array('status' => 403));
        }

        // Prevent required fields from being emptied on update.
        $is_deadline_event = $this->params_indicate_deadline_category($params, $original_event);
        if ((isset($data['title']) && empty($data['title'])) || (!$is_deadline_event && isset($data['description']) && empty($data['description']))) {
            return new WP_Error('rest_invalid_param', __('Title and Description cannot be empty.', 'iarf-network'), array('status' => 400));
        }

        $data = $this->update_status_decision($data, $params, $original_event, $target_group_id);

        $was_pending = $original_event->status === 'pending';

        $worship_transaction = null;
        if ($worship_links_supplied) {
            $worship_transaction = $this->begin_worship_write_transaction();
            if (false === $worship_transaction) {
                return new WP_Error(
                    'iarf_cal_worship_transaction_unavailable',
                    __('The worship links could not be changed safely.', 'iarf-network'),
                    array('status' => 503, 'retryable' => true)
                );
            }
            $applied = IARF_Cal_Worship_Query::apply_write_links($event_id, $validated_worship_links);
            if (is_wp_error($applied)) {
                $this->finish_worship_write_transaction($worship_transaction, false);
                return $applied;
            }
        }

        // A request whose only field was a status the caller may not set has
        // nothing left to write; the other fields below still apply.
        $result = empty($data) ? 0 : IARF_Cal_Database::update_event($event_id, $data);

        if (false === $result) {
            if ($worship_transaction) {
                $this->finish_worship_write_transaction($worship_transaction, false);
            }
            return new WP_Error('rest_cannot_update', __('Could not update event.', 'iarf-network'), array('status' => 500));
        }

        if ($worship_transaction && !$this->finish_worship_write_transaction($worship_transaction, true)) {
            return new WP_Error(
                'iarf_cal_worship_transaction_failed',
                __('The event and its worship links could not be confirmed together. Reload before trying again.', 'iarf-network'),
                array('status' => 503, 'committed' => true, 'retryable' => true)
            );
        }

        // Check if event was just approved to send notifications
        if ($was_pending && isset($data['status']) && 'approved' === $data['status']) {
            $updated_event = IARF_Cal_Database::get_event($event_id);
            if ($updated_event) {
                IARF_Cal_Helpers::send_approval_notification($updated_event);
                if ( 'suppress' !== $notification_policy['announcements'] ) $announcements_queued = $this->schedule_new_event_notifications($updated_event);
                if ( 'suppress' !== $notification_policy['reminders'] ) $reminders_queued = (int) IARF_Cal_Helpers::create_reminders_for_event($updated_event, $notification_policy);

                // ADDED: Post/Update BuddyPress Activity Immediately
                if ( 'suppress' !== $notification_policy['announcements'] && function_exists('iarf_cal_post_event_activity')) {
                    iarf_cal_post_event_activity($updated_event);
                }
            }
        } elseif (!$is_cover_position_only_update && $schedule_changed && $original_event->status === 'approved' && (!isset($data['status']) || $data['status'] === 'approved')) {
            // An approved event gets a refreshed card only when its schedule
            // changes. Title/content/source edits remain activity-silent.
            $updated_event = IARF_Cal_Database::get_event($event_id);
            if ($updated_event && 'suppress' !== $notification_policy['announcements'] && function_exists('iarf_cal_post_event_activity')) {
                iarf_cal_post_event_activity($updated_event);
            }
        }

        // An address that is already given stays when the title changes, so links already shared keep working.
        if (isset($data['title']) && $original_event->title !== $data['title'] && '' === (string) ($original_event->slug ?? '')) {
            $new_slug = IARF_Cal_Database::generate_slug($data['title'], $event_id);
            IARF_Cal_Database::update_event($event_id, array('slug' => $new_slug));
        }

        if (isset($params['tags'])) {
            IARF_Cal_Database::handle_tags($event_id, $params['tags']);
        }

        if (isset($params['group_reminder_choice']) || isset($data['working_group_id']) || ($was_pending && 'approved' === ($data['status'] ?? ''))) {
            IARF_Cal_Database::queue_reminder_window_refresh();
        }

        // Handle notifications for newly assigned group events
        if (!empty($data['working_group_id']) && $original_event->working_group_id != $data['working_group_id']) {
            $updated_event = IARF_Cal_Database::get_event($event_id);
            if ($updated_event && 'suppress' !== $notification_policy['announcements']) {
                IARF_Cal_Helpers::start_event_announcements($updated_event, array('group'));
            }
        }

        $updated_event = IARF_Cal_Database::get_event($event_id);
        $prepared_event = IARF_Cal_Helpers::prepare_event_for_display($updated_event);

        if (rest_sanitize_boolean($request->get_param('_minimal'))) {
            $response_data = array(
                'message' => __('Event updated successfully.', 'iarf-network'),
                'id'      => $prepared_event->id,
                'url'     => $prepared_event->event_url,
            );
            $response_data['notification_receipt'] = $this->notification_receipt( $notification_policy, $announcements_queued, $reminders_queued );
            $picture_error = IARF_Cal_Protected_Media::picture_error_for_event($updated_event);
            if ('' !== $picture_error) {
                $response_data['picture_error'] = $picture_error;
            }
            return new WP_REST_Response($response_data, 200);
        }

        $response      = $this->prepare_item_for_response($prepared_event, $request);

        return $this->add_picture_error( $this->add_notification_receipt( $response, $this->notification_receipt( $notification_policy, $announcements_queued, $reminders_queued ) ), $updated_event );
    }

    /** Nested source identity is accepted only on the exact bound LMS request. */
    private function lms_session_source_sub_id( $request, array $parent_data, array $session, $existing_sessions = [] ) {
        $inherited = (int) ( $parent_data['source_sub_id'] ?? 0 );
        if ( 'iarf_lms' !== (string) ( $parent_data['source_type'] ?? '' )
            || ! class_exists( 'IARF_LMS_Publication_Notification_Policy' )
            || null === IARF_LMS_Publication_Notification_Policy::bound_request_policy( $request ) ) {
            foreach ( (array) $existing_sessions as $existing ) {
                if ( (int) ( $session['id'] ?? 0 ) > 0 && (int) $existing->id === (int) $session['id'] ) return (int) ( $existing->source_sub_id ?? $inherited );
            }
            return $inherited;
        }
        $value = $session['source_sub_id'] ?? null;
        $id = is_scalar( $value ) ? filter_var( $value, FILTER_VALIDATE_INT ) : false;
        if ( false === $id || $id < 1 || $id === $inherited ) {
            return new WP_Error( 'iarf_cal_multisession_invalid_source_identity', 'The occurrence source identity is invalid.', array( 'status' => 400, 'committed' => false ) );
        }
        return (int) $id;
    }

    /**
     * Whether a recurring series is managed worship metadata, has worship links on any date, or is a
     * structured series. Such a series is never changed one row at a time by this route.
     *
     * @param object $original_event A date of the series.
     * @return bool|WP_Error
     */
    private function series_is_managed($original_event) {
        $recurrence_id = (string) $original_event->recurrence_id;
        $series_has_links = IARF_Cal_Worship_Query::series_has_raw_links($recurrence_id);
        if (is_wp_error($series_has_links)) {
            return $series_has_links;
        }
        $managed_header = $this->managed_series_header($recurrence_id);
        if (is_wp_error($managed_header)) {
            return $managed_header;
        }
        $structured_series = 'structured' === sanitize_key((string) ($original_event->recurrence_type ?? ''));
        return (bool) $series_has_links || is_array($managed_header) || $structured_series;
    }

    /**
     * A status or highlight change to one date of a recurring series. The date asked for changes; an
     * approval also approves each other date of the series that is still pending. The approval mail
     * and the announcements go out once, for the date asked for; the other dates get their reminders
     * and activity card as an approved event does.
     *
     * @param WP_REST_Request $request        Full details about the request.
     * @param object          $original_event The stored date.
     * @return WP_REST_Response|WP_Error
     */
    private function update_series_date_status($request, $original_event) {
        global $wpdb;
        $event_id = (int) $original_event->id;
        $notification_policy = $this->notification_policy_for_request($request, $original_event);
        if (is_wp_error($notification_policy)) {
            return $notification_policy;
        }

        $data = $this->prepare_item_for_database($request, $original_event);
        if (is_wp_error($data)) {
            return $data;
        }
        $target_group_id = isset($data['working_group_id']) ? (int) $data['working_group_id'] : (int) $original_event->working_group_id;
        $data = $this->update_status_decision($data, $request->get_params(), $original_event, $target_group_id);
        $change = array_intersect_key($data, array('status' => true, 'highlighted' => true));

        $approving = 'approved' === ($change['status'] ?? '') && 'pending' === $original_event->status;
        $pending_dates = array();
        if ($approving) {
            $table = $wpdb->prefix . 'iarf_cal_events';
            $pending_dates = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM $table WHERE recurrence_id = %s AND id != %d AND status = 'pending' AND (event_type IS NULL OR event_type != 'session')",
                (string) $original_event->recurrence_id,
                $event_id
            ));
        }

        if (!empty($change)) {
            $transaction = $this->begin_event_replace_transaction();
            if (is_wp_error($transaction)) {
                return $transaction;
            }
            $failed = false === IARF_Cal_Database::update_event($event_id, $change);
            foreach ($pending_dates as $date) {
                if (false === IARF_Cal_Database::update_event((int) $date->id, array('status' => 'approved'))) {
                    $failed = true;
                }
            }
            if ($failed) {
                $this->finish_event_replace_transaction($transaction, false);
                return new WP_Error('rest_cannot_update', __('Could not update event.', 'iarf-network'), array('status' => 500));
            }
            if (!$this->finish_event_replace_transaction($transaction, true)) {
                return $this->event_replace_transaction_unavailable();
            }
        }

        iarf_cal_bump_public_cache_version();
        if ($approving) {
            $approved = IARF_Cal_Database::get_event($event_id);
            if ($approved) {
                IARF_Cal_Helpers::send_approval_notification($approved);
                if ('suppress' !== $notification_policy['announcements']) {
                    $this->schedule_new_event_notifications($approved);
                }
                if ('suppress' !== $notification_policy['reminders']) {
                    IARF_Cal_Helpers::create_reminders_for_event($approved, $notification_policy);
                }
            }
            foreach ($pending_dates as $date) {
                $other = IARF_Cal_Database::get_event((int) $date->id);
                if (!$other) {
                    continue;
                }
                if ('suppress' !== $notification_policy['reminders']) {
                    IARF_Cal_Helpers::create_reminders_for_event($other, $notification_policy);
                }
            }
            // One card and one notification for the date asked for; a card for each date would notify members once per date.
            if ('suppress' !== $notification_policy['announcements'] && $approved && function_exists('iarf_cal_post_event_activity')) {
                iarf_cal_post_event_activity($approved);
            }
            IARF_Cal_Database::queue_reminder_window_refresh();
        }

        $prepared_event = IARF_Cal_Helpers::prepare_event_for_display(IARF_Cal_Database::get_event($event_id));
        if (rest_sanitize_boolean($request->get_param('_minimal'))) {
            return new WP_REST_Response(array(
                'message' => __('Event updated successfully.', 'iarf-network'),
                'id'      => $prepared_event->id,
                'url'     => $prepared_event->event_url,
            ), 200);
        }
        return $this->prepare_item_for_response($prepared_event, $request);
    }

    /**
     * The stored sessions of a multi-session event in the form a request uses. Their UTC instants are
     * written as local times in the event's time zone, so saving them again stores the same instants.
     *
     * @param object $original_event The stored parent event, with its sessions attached.
     * @param string $event_timezone IANA time zone the parent is saved in.
     * @return array<int,array<string,mixed>>
     */
    private function stored_sessions_as_input($original_event, $event_timezone) {
        $zone = new DateTimeZone($event_timezone);
        $utc = new DateTimeZone('UTC');
        $sessions = array();
        foreach ((array) ($original_event->sessions ?? array()) as $stored) {
            $session = array(
                'id'         => (int) $stored->id,
                'title'      => (string) $stored->title,
                'start_date' => (new DateTime($stored->start_date, $utc))->setTimezone($zone)->format('Y-m-d H:i:s'),
                'end_date'   => empty($stored->end_date) ? null : (new DateTime($stored->end_date, $utc))->setTimezone($zone)->format('Y-m-d H:i:s'),
            );
            if (!empty($stored->source_sub_id)) {
                $session['source_sub_id'] = (int) $stored->source_sub_id;
            }
            $sessions[] = $session;
        }
        return $sessions;
    }

    /**
     * Update a multi-session item non-destructively.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @param object          $original_event The original event object from the database.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    protected function update_multisession_item($request, $original_event, $worship_links = null) {
        global $wpdb;
        $params = $request->get_params();
        $notification_policy = $this->notification_policy_for_request( $request, $original_event );
        if ( is_wp_error( $notification_policy ) ) return $notification_policy;
        if (array_key_exists('worship_links', $params)) {
            $notification_policy['announcements'] = 'suppress';
            $notification_policy['reminders'] = 'suppress';
        }
        $invalid_request_error = static function ($code) {
            return new WP_Error(
                $code,
                'The event could not be saved. Reload it before trying again.',
                array('status' => 400, 'committed' => false, 'retryable' => true)
            );
        };

        // 1. Update the parent event data
        $parent_data = $this->prepare_item_for_database($request, $original_event);
        if (is_wp_error($parent_data)) {
            return $parent_data;
        }
        // A request that names no time zone keeps the stored one; the session times are read in it.
        if (!isset($parent_data['event_timezone'])) {
            $parent_data['event_timezone'] = (string) $original_event->event_timezone;
        }
        $parent_data['event_type'] = 'parent';
        $parent_id = (int) $original_event->id;

        $target_group_id = isset($parent_data['working_group_id']) ? (int) $parent_data['working_group_id'] : (int) $original_event->working_group_id;
        if (!IARF_Cal_Database::current_user_can_moderate_events() && $target_group_id && !$this->current_user_can_manage_working_group($target_group_id)) {
            return new WP_Error('rest_forbidden', __('You do not have permission to assign this event to that group.', 'iarf-network'), array('status' => 403));
        }

        $parent_data = $this->without_status_unless_publisher($parent_data, $target_group_id);
        if (IARF_Cal_Database::current_user_can_moderate_events() && isset($params['status'])) {
            $parent_data['status'] = sanitize_text_field($params['status']);
        } elseif ($this->current_user_can_manage_working_group($target_group_id) && $original_event->status === 'pending') {
            $parent_data['status'] = 'approved';
        }

        // A request without a sessions list changes the parent alone, so the stored sessions are kept.
        // An explicit list replaces them, and an empty list is refused.
        try {
            $sessions = array_key_exists('sessions', $params) && null !== $params['sessions']
                ? (is_array($params['sessions']) ? $params['sessions'] : array())
                : $this->stored_sessions_as_input($original_event, (string) $parent_data['event_timezone']);
        } catch (Throwable $e) {
            return new WP_Error('rest_date_error', __('Error processing session dates: ', 'iarf-network') . $e->getMessage(), array('status' => 400));
        }
        if (empty($sessions)) {
            return new WP_Error('rest_missing_params', __('A multi-session event must have at least one session.', 'iarf-network'), array('status' => 400));
        }

        $normalized_sessions = array();
        $seen_session_ids = array();
        try {
            $event_tz = new DateTimeZone($parent_data['event_timezone']);
            $all_session_dates = array();
            foreach ($sessions as $session) {
                if (
                    ! is_array($session)
                    || ! array_key_exists('title', $session)
                    || ! is_scalar($session['title'])
                    || ! array_key_exists('start_date', $session)
                    || ! is_scalar($session['start_date'])
                    || '' === trim((string) $session['start_date'])
                    || (array_key_exists('end_date', $session) && null !== $session['end_date'] && ! is_scalar($session['end_date']))
                ) {
                    return $invalid_request_error('iarf_cal_multisession_invalid_session');
                }

                $session_id = 0;
                if (array_key_exists('id', $session)) {
                    if (!is_scalar($session['id'])) {
                        return $invalid_request_error('iarf_cal_multisession_invalid_session_id');
                    }
                    $parsed_session_id = '' === $session['id'] ? 0 : filter_var($session['id'], FILTER_VALIDATE_INT);
                    if (false === $parsed_session_id) {
                        return $invalid_request_error('iarf_cal_multisession_invalid_session_id');
                    }
                    $session_id = (int) $parsed_session_id;
                }
                if ($session_id < 0) {
                    return $invalid_request_error('iarf_cal_multisession_negative_session_id');
                }
                if ($session_id > 0) {
                    if (isset($seen_session_ids[$session_id])) {
                        return $invalid_request_error('iarf_cal_multisession_duplicate_session_id');
                    }
                    $seen_session_ids[$session_id] = true;
                }

                $start_date = (string) $session['start_date'];
                $all_session_dates[] = new DateTime($start_date, $event_tz);
                $end_local_str = !empty($session['end_date']) ? (string) $session['end_date'] : $start_date;
                $all_session_dates[] = new DateTime($end_local_str, $event_tz);

                $session_data = array_intersect_key($parent_data, array_flip(['image_id', 'image_url', 'image_position', 'video_id', 'video_url', 'video_type', 'working_group_id', 'organiser_type', 'organiser_detail', 'organisers', 'contributors', 'source_type', 'source_id', 'source_sub_id', 'source_revision', 'content_language', 'location_type', 'location_detail', 'online_link', 'online_link_pending', 'country', 'read_more_link', 'course_link', 'contact_person', 'contact_user_id', 'category_id', 'created_by', 'status', 'event_timezone', 'all_day', 'login_not_required', 'requires_registration', 'ask_attendance', 'registration_link', 'registration_deadline', 'use_override_link', 'override_link', 'group_reminder_choice', 'group_reminder_by_admin', 'allowed_users']));

                $source_sub_id = $this->lms_session_source_sub_id( $request, array_merge( (array) $original_event, $parent_data ), $session, $original_event->sessions ?? [] );
                if ( is_wp_error( $source_sub_id ) ) return $source_sub_id;
                $session_data['source_sub_id'] = $source_sub_id;
                foreach ( [ 'source_type', 'source_id' ] as $source_field ) {
                    $session_data[$source_field] = $parent_data[$source_field] ?? ( $original_event->{$source_field} ?? null );
                }
                $session_data['status'] = isset($parent_data['status']) ? $parent_data['status'] : $original_event->status;
                foreach ( [ 'group_reminder_choice', 'group_reminder_by_admin' ] as $rule_field ) {
                    $session_data[$rule_field] = array_key_exists( $rule_field, $parent_data ) ? $parent_data[$rule_field] : ( $original_event->{$rule_field} ?? null );
                }
                $session_data['group_reminder_by_admin'] = (int) $session_data['group_reminder_by_admin'];
                $session_data['event_type'] = 'session';
                $session_data['parent_id'] = $parent_id;
                $session_data['title'] = sanitize_text_field((string) $session['title']);
                $start_utc = (new DateTime($start_date, $event_tz))->setTimezone(new DateTimeZone('UTC'));
                $end_utc = (new DateTime($end_local_str, $event_tz))->setTimezone(new DateTimeZone('UTC'));
                $session_data['start_date'] = $start_utc->format('Y-m-d H:i:s');
                $session_data['end_date'] = $end_utc->format('Y-m-d H:i:s');

                $normalized_sessions[] = array(
                    'id'   => $session_id,
                    'data' => $session_data,
                );
            }
            $parent_data['start_date'] = (clone min($all_session_dates))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $parent_data['end_date'] = (clone max($all_session_dates))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        } catch (Throwable $e) {
            return new WP_Error('rest_date_error', __('Error processing session dates: ', 'iarf-network') . $e->getMessage(), array('status' => 400));
        }

        $tags = array_key_exists('tags', $params) ? $params['tags'] : null;
        $receipt = IARF_Cal_Multisession_Command::execute($wpdb, $original_event, $parent_data, $normalized_sessions, $tags);
        if (is_wp_error($receipt)) {
            return $receipt;
        }

        $committed_error = static function ($code) {
            return new WP_Error(
                $code,
                'The event was saved, but related updates could not be completed. Reload it before making further changes.',
                array('status' => 503, 'committed' => true, 'retryable' => false)
            );
        };
        try {
            $stored_sessions = $receipt['stored_sessions'];
            $schedule_changed = !$this->multisession_schedule_equal($receipt['previous_sessions'], $stored_sessions);
            $updated_event = $receipt['updated_event'];
            $deleted_session_ids = array();
            foreach ((array) ($receipt['deleted_events'] ?? array()) as $deleted_event) {
                if (is_object($deleted_event) && !empty($deleted_event->id)) {
                    $deleted_session_ids[] = (int) $deleted_event->id;
                }
            }
            if ($deleted_session_ids) {
                IARF_Cal_Worship_Query::delete_event_links($deleted_session_ids);
            }
            if (
                'approved' === (string) $updated_event->status
                && ('pending' === (string) $original_event->status || $schedule_changed)
                && 'suppress' !== $notification_policy['announcements']
                && function_exists('iarf_cal_post_event_activity')
            ) {
                $activity_result = iarf_cal_post_event_activity($updated_event);
                if (false === $activity_result || is_wp_error($activity_result)) {
                    return $committed_error('iarf_cal_multisession_activity_failed');
                }
            }

            if ('approved' === (string) $updated_event->status && 'suppress' !== $notification_policy['reminders']) {
                IARF_Cal_Database::queue_reminder_window_refresh();
            }

            if (null !== $worship_links) {
                $applied = IARF_Cal_Worship_Query::apply_write_links($parent_id, $worship_links);
                if (is_wp_error($applied)) {
                    return $committed_error('iarf_cal_worship_links_write_failed');
                }
            }

            $prepared_event = IARF_Cal_Helpers::prepare_event_for_display($updated_event);
            if (is_wp_error($prepared_event) || !is_object($prepared_event)) {
                return $committed_error('iarf_cal_multisession_response_failed');
            }
            $response = $this->prepare_item_for_response($prepared_event, $request);
            if (is_wp_error($response) || false === $response || null === $response) {
                return $committed_error('iarf_cal_multisession_response_failed');
            }
            return $this->add_notification_receipt( $response, $this->notification_receipt( $notification_policy ) );
        } catch (Throwable $error) {
            return $committed_error('iarf_cal_multisession_response_failed');
        }
    }

    /**
     * Schedules a delayed notification for a new event.
     * This prevents multiple notifications if an event is edited quickly after creation.
     *
     * @param object $event The event object.
     */
    private function schedule_new_event_notifications($event) {
        // Don't schedule if notifications are globally disabled.
        if (get_option('iarf_cal_notifications_disabled', 0)) {
            return false;
        }

        // Check if a notification is already scheduled for this event.
        if (!wp_next_scheduled('iarf_cal_send_delayed_new_event_notification', array('event_id' => $event->id))) {
            // Schedule a single event to run in 15 minutes.
            return true === wp_schedule_single_event(time() + (15 * 60), 'iarf_cal_send_delayed_new_event_notification', array('event_id' => $event->id));
        }
        return true;
    }

    /**
     * Delete one item from the collection.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function delete_item($request) {
        $event_id = (int) ($request['id'] ?? 0);

        $event = IARF_Cal_Database::get_event_checked($event_id);
        if (is_wp_error($event)) {
            return $event;
        }
        if (null === $event) {
            return new WP_REST_Response(array('deleted' => true, 'previous' => null), 200);
        }

        // Check permissions
        $can_manage_source = $this->current_user_can_manage_source(
            (string) ($event->source_type ?? ''),
            (int) ($event->source_id ?? 0),
            (int) ($event->source_sub_id ?? 0),
            (int) ($event->working_group_id ?? 0)
        );
        if (!IARF_Cal_Database::current_user_can_moderate_events() && !$this->current_user_can_manage_working_group($event->working_group_id ?? 0) && !$can_manage_source && $event->created_by != get_current_user_id()) {
              return new WP_Error('rest_forbidden', __('You do not have permission to delete this event.', 'iarf-network'), array('status' => 403));
        }

        // A failed recurrence read must not silently select the event lock.
        $series_lookup = IARF_Cal_Database::get_event_recurrence_id_checked($event_id);
        if (is_wp_error($series_lookup)) {
            return $series_lookup;
        }
        $series_id = trim((string) $series_lookup);

        // One occurrence of a series and a whole-series delete share the same
        // series lock as edits, so a concurrent link write cannot race it.
        if ('' !== $series_id) {
            $lock = IARF_Cal_Worship_Query::acquire_series_lock($series_id);
            if (is_wp_error($lock)) {
                return $lock;
            }
            try {
                $rechecked = IARF_Cal_Database::get_event_recurrence_id_checked($event_id);
                if (is_wp_error($rechecked)) {
                    return $rechecked;
                }
                if (trim((string) $rechecked) !== $series_id) {
                    return $this->event_lock_state_changed_error();
                }
                $fresh = IARF_Cal_Database::get_event_checked($event_id);
                if (is_wp_error($fresh)) {
                    return $fresh;
                }
                if (null === $fresh) {
                    return $this->event_lock_state_changed_error();
                }
                return $this->perform_delete_item($request, $fresh);
            } finally {
                IARF_Cal_Worship_Query::release_series_lock($series_id);
            }
        }

        if (IARF_Cal_Worship_Relation::is_available() && !empty(IARF_Cal_Worship_Relation::for_event((int) $event->id))) {
            $lock = IARF_Cal_Worship_Query::acquire_event_lock((int) $event->id);
            if (is_wp_error($lock)) {
                return $lock;
            }
            try {
                $rechecked = IARF_Cal_Database::get_event_recurrence_id_checked($event_id);
                if (is_wp_error($rechecked)) {
                    return $rechecked;
                }
                if ('' !== trim((string) $rechecked)) {
                    // Do not acquire the series lock while holding the event lock.
                    return $this->event_lock_state_changed_error();
                }
                $fresh = IARF_Cal_Database::get_event_checked($event_id);
                if (is_wp_error($fresh)) {
                    return $fresh;
                }
                if (null === $fresh) {
                    return $this->event_lock_state_changed_error();
                }
                return $this->perform_delete_item($request, $fresh);
            } finally {
                IARF_Cal_Worship_Query::release_event_lock((int) $event->id);
            }
        }

        return $this->perform_delete_item($request, $event);
    }

    /**
     * Delete or trash one event body under the caller's lock.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @param object          $event   Originally read event row.
     * @return WP_REST_Response|WP_Error
     */
    private function perform_delete_item($request, $event) {
        $force = isset($request['force']) ? (bool) $request['force'] : false;
        $whole_series_delete = $force && !empty($request['delete_series']) && !empty($event->recurrence_id);

        // A managed occurrence is cancelled, never deleted: the durable slot
        // identity and the native row must be retired together in one verified
        // transaction, and no sibling ID or relation may change.
        $managed_header = $this->managed_series_header((string) ($event->recurrence_id ?? ''));
        if (is_wp_error($managed_header)) {
            return $managed_header;
        }
        if (is_array($managed_header)) {
            return $this->cancel_managed_occurrence($request, $event, $managed_header);
        }

        // Without a readable managed header, a hard delete of a structured
        // recurrence or a row with raw worship links would destroy durable
        // identity or leave links behind. Fail closed. When the verified store
        // has just shown that no header exists, links on a generic series are
        // ordinary links: the native delete removes them with the rows, as it
        // did before managed series existed. A generic unlinked legacy series
        // keeps its previous deletion behaviour either way.
        $hard_delete_series_id = trim((string) ($event->recurrence_id ?? ''));
        $generic_series_verified = class_exists('IARF_Cal_Worship_Series_Storage')
            && IARF_Cal_Worship_Series_Storage::is_available();
        if ($force && '' !== $hard_delete_series_id) {
            $structured_series = 'structured' === sanitize_key((string) ($event->recurrence_type ?? ''));
            $series_has_links = $whole_series_delete ? false : IARF_Cal_Worship_Query::series_has_raw_links($hard_delete_series_id);
            if (is_wp_error($series_has_links)) {
                return $series_has_links;
            }
            if ($structured_series || ($series_has_links && !$generic_series_verified)) {
                return new WP_Error(
                    'iarf_cal_worship_series_locked',
                    __('This recurring series retains worship links or a structured series identity that cannot be verified without its managed metadata, so it cannot be hard-deleted. Cancel or correct individual dates through their guarded operations.', 'iarf-network'),
                    array('status' => 409, 'retryable' => false, 'worship_series' => true, 'managed' => false)
                );
            }
        }

        // The managed revision is meaningless on an unmanaged event, and
        // silently ignoring it would hide a caller mistake.
        if (array_key_exists('worship_series_revision', (array) $request->get_params())) {
            return new WP_Error(
                'iarf_cal_worship_series_not_managed',
                __('worship_series_revision applies only to a managed worship occurrence.', 'iarf-network'),
                array('status' => 400, 'path' => '/worship_series_revision')
            );
        }

        if ($whole_series_delete) {
            // Without a verified store, a whole-series delete cannot prove the
            // series is generic, so linked dates fail closed. Deleting dates
            // individually keeps every surviving numeric ID and its links. A
            // verified generic series deletes its links with its rows below.
            $series_has_links = IARF_Cal_Worship_Query::series_has_raw_links((string) $event->recurrence_id);
            if (is_wp_error($series_has_links)) {
                return $series_has_links;
            }
            if ($series_has_links && !$generic_series_verified) {
                return new WP_Error(
                    'iarf_cal_worship_series_delete_blocked',
                    __('This recurring series has worship links on one or more dates, so the whole series cannot be deleted safely. Delete the dates individually instead.', 'iarf-network'),
                    array('status' => 409, 'retryable' => false, 'worship_series' => true)
                );
            }
        }

        // If a reason is provided, this is a "rejection". Send notification.
        $rejection_reason = $request->get_param('reason');
        if (!empty($rejection_reason)) {
            IARF_Cal_Helpers::send_rejection_notification($event, $rejection_reason);
        }

        if ($force) {
            if ($whole_series_delete) {
                global $wpdb;
                $events_table = $wpdb->prefix . 'iarf_cal_events';
                $event_ids_to_delete = $wpdb->get_col($wpdb->prepare("SELECT id FROM $events_table WHERE recurrence_id = %s", $event->recurrence_id));
                if (!empty($event_ids_to_delete)) {
                    $series_pictures = IARF_Cal_Database::picture_ids_for_events($event_ids_to_delete);
                    // Each row goes through delete_event(), so its public post, its activity card, its reminders
                    // and the change hooks go with it.
                    $series_transaction = $this->begin_event_replace_transaction();
                    if (is_wp_error($series_transaction)) {
                        return $series_transaction;
                    }
                    $deleted = 0;
                    $failed = false;
                    foreach ($event_ids_to_delete as $series_event_id) {
                        // A session goes with its parent, so a row that has already gone is skipped.
                        if (!IARF_Cal_Database::get_event($series_event_id)) {
                            continue;
                        }
                        if (false === IARF_Cal_Database::delete_event($series_event_id)) {
                            $failed = true;
                            break;
                        }
                        $deleted++;
                    }
                    $finished = $this->finish_event_replace_transaction($series_transaction, !$failed);
                    if ($failed || !$finished) {
                        return new WP_Error('rest_cannot_delete', __('Could not delete event.', 'iarf-network'), array('status' => 500));
                    }
                    IARF_Cal_Protected_Media::release_unused_pictures($series_pictures);
                    $result = $deleted;
                    IARF_Cal_Worship_Query::delete_event_links($event_ids_to_delete);
                    iarf_cal_bump_public_cache_version();
                    if (class_exists('IARF_Event_Translation_Service')) {
                        (new IARF_Event_Translation_Service())->delete_for_series((string) $event->recurrence_id);
                    }
                } else {
                    $result = $this->delete_event_releasing_picture($request['id']);
                }
            } else {
                $result = $this->delete_event_releasing_picture($request['id']);
            }
            $data = array('deleted' => true, 'previous' => (array) $event);
        } else {
            if ($event->status === 'trash') {
                return new WP_Error('rest_already_trashed', __('Event is already in trash.', 'iarf-network'), array('status' => 400));
            }
            $result = IARF_Cal_Database::trash_event($request['id']);
            $data = array('trashed' => true, 'previous' => (array) $event);
        }

        if (!$result) {
            return new WP_Error('rest_cannot_delete', __('Could not delete event.', 'iarf-network'), array('status' => 500));
        }

        $response = new WP_REST_Response();
        $response->set_data($data);
        return $response;
    }

    /**
     * Cancel exactly one managed native worship occurrence.
     *
     * The durable slot stays in the header and the native row stays in the
     * events table: the slot is marked cancelled and the native status moves to
     * trash in one verified InnoDB transaction. Sibling IDs, relation rows and
     * the series header are retained. A matching revision on an already
     * cancelled slot is a read-only success; a stale revision is a conflict.
     *
     * @param WP_REST_Request     $request Full details about the request.
     * @param object              $event   Fresh native row read under the series lock.
     * @param array<string,mixed> $header  Managed series header read under the same lock.
     * @return WP_REST_Response|WP_Error
     */
    private function cancel_managed_occurrence($request, $event, array $header) {
        $event_id = (int) ($event->id ?? 0);
        if ($event_id < 1) {
            return new WP_Error('rest_not_found', __('Event not found.', 'iarf-network'), array('status' => 404));
        }

        // A managed cancellation changes series identity, so it is staff-only
        // even when the caller created the native row.
        if (!IARF_Cal_Database::current_user_can_moderate_events()) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to cancel this managed worship occurrence.', 'iarf-network'),
                array('status' => 403)
            );
        }

        // A generic whole-series delete is never a managed cancellation.
        if (!empty($request['delete_series'])) {
            return new WP_Error(
                'iarf_cal_worship_series_delete_blocked',
                __('This recurring series has durable worship metadata. Deleting the whole series is not available; cancel one occurrence at a time with its current managed revision.', 'iarf-network'),
                array('status' => 409, 'retryable' => false, 'worship_series' => true, 'managed' => true)
            );
        }

        $source_type = (string) ($event->source_type ?? '');
        if (
            in_array($source_type, array('iarf_lms', 'iarf_meeting'), true)
            && !$this->current_user_can_manage_source(
                $source_type,
                (int) ($event->source_id ?? 0),
                (int) ($event->source_sub_id ?? 0),
                (int) ($event->working_group_id ?? 0)
            )
        ) {
            return new WP_Error(
                'rest_forbidden',
                __('The source-owned event could not be authorized for cancellation.', 'iarf-network'),
                array('status' => 403)
            );
        }

        // The generic path emails the creator when reason is present. This path
        // is deliberately quiet, so an explicit reason is refused rather than
        // silently dropped.
        $reason = $request->get_param('reason');
        if (null !== $reason && (!is_scalar($reason) || '' !== trim((string) $reason))) {
            return new WP_Error(
                'iarf_cal_worship_series_reason_unsupported',
                __('A managed cancellation does not send a rejection notification; omit reason.', 'iarf-network'),
                array('status' => 400, 'path' => '/reason')
            );
        }

        $params = (array) $request->get_params();
        if (!array_key_exists('worship_series_revision', $params) || null === $params['worship_series_revision'] || '' === $params['worship_series_revision']) {
            return new WP_Error(
                'iarf_cal_worship_series_revision_required',
                __('The current managed series revision is required to cancel one occurrence.', 'iarf-network'),
                array('status' => 400, 'path' => '/worship_series_revision')
            );
        }
        $expected_revision = $this->managed_series_revision_value($params['worship_series_revision']);
        if (is_wp_error($expected_revision)) {
            return $expected_revision;
        }

        $recurrence_id = trim((string) ($event->recurrence_id ?? ''));
        if ('' === $recurrence_id || (string) ($header['recurrence_id'] ?? '') !== $recurrence_id) {
            return $this->managed_cancellation_state_changed_error($header, $event);
        }

        // The caller's revision is its proof that it read this exact header.
        if ((int) ($header['revision'] ?? 0) !== $expected_revision) {
            return $this->managed_occurrence_revision_conflict((int) ($header['revision'] ?? 0), true);
        }

        $slot_index = $this->managed_slot_index($header, $event_id);
        if (null === $slot_index) {
            return new WP_Error(
                'iarf_cal_worship_series_slot_not_found',
                __('That occurrence does not belong to this managed series.', 'iarf-network'),
                array(
                    'status'         => 404,
                    'worship_series' => true,
                    'event_id'       => $event_id,
                    'recurrence_id'  => $recurrence_id,
                )
            );
        }
        $slot = $header['slots'][ $slot_index ];

        $correspondence = $this->managed_slot_correspondence_error($event, $header, $slot);
        if (is_wp_error($correspondence)) {
            return $correspondence;
        }

        $links_before = IARF_Cal_Worship_Relation::for_event($event_id);
        $series_ids_before = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
        if (is_wp_error($series_ids_before)) {
            return $series_ids_before;
        }

        $slot_set = $this->managed_native_slot_set_error($header, $series_ids_before);
        if (is_wp_error($slot_set)) {
            return $slot_set;
        }

        $slot_cancelled = true === ($slot['cancelled'] ?? false);
        $native_cancelled = 'trash' === (string) ($event->status ?? '');

        if ($slot_cancelled) {
            if (!$native_cancelled) {
                return $this->managed_occurrence_state_conflict_error($recurrence_id, $event_id, $header, $slot, $event, true);
            }
            // The durable marker and the native row already agree. Repeating
            // the same current-revision request must not resurrect or rewrite
            // anything.
            return $this->managed_cancellation_response($header, $slot, true);
        }

        return $this->write_managed_occurrence_state(
            $recurrence_id,
            $event_id,
            $header,
            $expected_revision,
            $event,
            $links_before,
            $series_ids_before,
            $slot_index,
            true
        );
    }

    /**
     * Restore exactly one retained cancelled managed worship occurrence.
     *
     * This is a closed staff operation: the request carries the native ID, the
     * explicit restore scope and the current series revision, and nothing else.
     * The native row and its durable slot marker are flipped back together in
     * the same verified transaction the cancellation path uses, so the original
     * event ID, its local slot, its links and every sibling row are retained.
     *
     * The site publication lock is taken before the series lock, matching the
     * managed create order, because a restored row becomes publicly visible
     * again and must not race a new series that would claim the same links and
     * interval.
     *
     * @param WP_REST_Request $request Full request.
     * @return WP_REST_Response|WP_Error
     */
    private function restore_managed_occurrence($request) {
        $event_id = (int) ($request['id'] ?? 0);
        $params = (array) $request->get_params();

        // Restoring changes series identity, so it is staff-only even for the
        // actor who created the native row.
        if (!IARF_Cal_Database::current_user_can_moderate_events()) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to restore this managed worship occurrence.', 'iarf-network'),
                array('status' => 403)
            );
        }

        // A restore is never a general event update. Only the target, the
        // operation, its revision and response-shaping controls are accepted;
        // every other field is refused instead of ignored. The two false-by-
        // default internal controls are named here only so a real REST request
        // carrying their registered defaults is not mistaken for a payload.
        $allowed = array(
            'id',
            'recurrence_scope',
            'worship_series_revision',
            '_minimal',
            '_locale',
            '_fields',
            'context',
            'bypass_requirements',
            'source_sync',
        );
        $unexpected = array_values(array_diff(array_keys($params), $allowed));
        foreach (array('bypass_requirements', 'source_sync') as $boolean_control) {
            if (!empty($params[$boolean_control])) {
                $unexpected[] = $boolean_control;
            }
        }
        $unexpected = array_values(array_unique($unexpected));
        if (!empty($unexpected)) {
            return $this->managed_restore_field_error(
                'iarf_cal_worship_series_restore_field_unsupported',
                __('A managed occurrence restore accepts only recurrence_scope=restore_occurrence and the current worship_series_revision. Change every other field through its own guarded operation.', 'iarf-network'),
                400,
                array('fields' => $unexpected)
            );
        }

        if (!array_key_exists('worship_series_revision', $params) || null === $params['worship_series_revision'] || '' === $params['worship_series_revision']) {
            return new WP_Error(
                'iarf_cal_worship_series_revision_required',
                __('The current managed series revision is required to restore one occurrence.', 'iarf-network'),
                array('status' => 400, 'path' => '/worship_series_revision')
            );
        }
        $expected_revision = $this->managed_series_revision_value($params['worship_series_revision']);
        if (is_wp_error($expected_revision)) {
            return $expected_revision;
        }

        $event = IARF_Cal_Database::get_event_checked($event_id);
        if (is_wp_error($event)) {
            return $event;
        }
        if (!is_object($event)) {
            return new WP_Error('rest_not_found', __('Event not found.', 'iarf-network'), array('status' => 404));
        }
        $recurrence_id = trim((string) ($event->recurrence_id ?? ''));
        if ('' === $recurrence_id) {
            return $this->managed_restore_not_managed_error();
        }

        // Resolve the published worship catalogue before either advisory lock,
        // exactly as the managed create path does. The lookup can involve a
        // loopback request; the request-local memo lets the link validation
        // under the locks reuse this result instead of fetching while held.
        $catalogue = IARF_Cal_Worship_Catalogue::fetch();
        if (is_wp_error($catalogue)) {
            return $catalogue;
        }

        $publication_lock = $this->acquire_worship_publication_lock();
        if (is_wp_error($publication_lock)) {
            return $publication_lock;
        }
        $series_locked = false;
        try {
            $lock = IARF_Cal_Worship_Query::acquire_series_lock($recurrence_id);
            if (is_wp_error($lock)) {
                return $lock;
            }
            $series_locked = true;

            // Re-read both identities under the locks. A different series is a
            // retry, never a reason to acquire a second series lock.
            $rechecked = IARF_Cal_Database::get_event_recurrence_id_checked($event_id);
            if (is_wp_error($rechecked)) {
                return $rechecked;
            }
            if (trim((string) $rechecked) !== $recurrence_id) {
                return $this->event_lock_state_changed_error();
            }
            $fresh = IARF_Cal_Database::get_event_checked($event_id);
            if (is_wp_error($fresh)) {
                return $fresh;
            }
            if (!is_object($fresh)) {
                return $this->event_lock_state_changed_error();
            }

            $header = $this->managed_series_header($recurrence_id);
            if (is_wp_error($header)) {
                return $header;
            }
            if (!is_array($header)) {
                return $this->managed_restore_not_managed_error();
            }

            return $this->perform_managed_restore($fresh, $header, $expected_revision);
        } finally {
            if ($series_locked) {
                IARF_Cal_Worship_Query::release_series_lock($recurrence_id);
            }
            // Release in the reverse order of acquisition.
            $this->release_worship_publication_lock();
        }
    }

    /**
     * Validate and commit one restore under the publication and series locks.
     *
     * @param object              $event             Fresh native row read under both locks.
     * @param array<string,mixed> $header            Managed header read under the same locks.
     * @param int                 $expected_revision Revision the caller read.
     * @return WP_REST_Response|WP_Error
     */
    private function perform_managed_restore($event, array $header, $expected_revision) {
        $event_id = (int) ($event->id ?? 0);
        if ($event_id < 1) {
            return new WP_Error('rest_not_found', __('Event not found.', 'iarf-network'), array('status' => 404));
        }
        $recurrence_id = trim((string) ($event->recurrence_id ?? ''));
        if ('' === $recurrence_id || (string) ($header['recurrence_id'] ?? '') !== $recurrence_id) {
            return $this->managed_cancellation_state_changed_error($header, $event);
        }

        // The caller's revision is its proof that it read this exact header.
        if ((int) ($header['revision'] ?? 0) !== $expected_revision) {
            return $this->managed_occurrence_revision_conflict((int) ($header['revision'] ?? 0), false);
        }

        $slot_index = $this->managed_slot_index($header, $event_id);
        if (null === $slot_index) {
            return new WP_Error(
                'iarf_cal_worship_series_slot_not_found',
                __('That occurrence does not belong to this managed series.', 'iarf-network'),
                array(
                    'status'         => 404,
                    'worship_series' => true,
                    'event_id'       => $event_id,
                    'recurrence_id'  => $recurrence_id,
                )
            );
        }
        $slot = $header['slots'][ $slot_index ];

        $correspondence = $this->managed_slot_correspondence_error($event, $header, $slot);
        if (is_wp_error($correspondence)) {
            return $correspondence;
        }

        $links_before = IARF_Cal_Worship_Relation::for_event($event_id);
        $series_ids_before = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
        if (is_wp_error($series_ids_before)) {
            return $series_ids_before;
        }

        $slot_set = $this->managed_native_slot_set_error($header, $series_ids_before);
        if (is_wp_error($slot_set)) {
            return $slot_set;
        }

        $slot_cancelled = true === ($slot['cancelled'] ?? false);
        $native_cancelled = 'trash' === (string) ($event->status ?? '');

        // A cancelled slot whose native row is live, or an active slot whose
        // native row is trashed, is contradictory state. Restoring must not be
        // used to repair it silently.
        if ($slot_cancelled !== $native_cancelled) {
            return $this->managed_occurrence_state_conflict_error($recurrence_id, $event_id, $header, $slot, $event, false);
        }

        if (!$slot_cancelled) {
            if ('approved' !== (string) ($event->status ?? '')) {
                return $this->managed_occurrence_state_conflict_error($recurrence_id, $event_id, $header, $slot, $event, false);
            }
            // Already active at the caller's current revision. The checked
            // state agrees, so this is a read-only success: nothing is
            // rewritten and the revision does not move.
            return $this->managed_restoration_response($header, $slot, true);
        }

        // A restoration republishes the retained row, so every condition that
        // made the original cancellation safe must still hold now.
        $scope = $this->managed_restore_scope_error($event);
        if (is_wp_error($scope)) {
            return $scope;
        }
        $start_check = $this->managed_restore_start_error($event);
        if (is_wp_error($start_check)) {
            return $start_check;
        }

        $raw_links = array();
        foreach ($links_before as $link) {
            if (!is_array($link)) {
                continue;
            }
            $entry = array(
                'entity_id'   => (int) ($link['entity_id'] ?? 0),
                'offering_id' => (string) ($link['offering_id'] ?? ''),
            );
            if (!empty($link['languages']) && is_array($link['languages'])) {
                $entry['languages'] = array_values($link['languages']);
            }
            $raw_links[] = $entry;
        }
        if (empty($raw_links)) {
            return $this->managed_restore_links_required_error($event_id);
        }

        $category_id = (int) IARF_Cal_Worship_Query::category_id();
        $validated_links = IARF_Cal_Worship_Query::validate_write_links(
            $raw_links,
            (int) ($event->category_id ?? 0),
            array(
                'event_type'    => (string) ($event->event_type ?? ''),
                'recurrence_id' => $recurrence_id,
                'parent_id'     => (int) ($event->parent_id ?? 0),
                'is_recurring'  => false,
                'has_sessions'  => false,
                'start_date'    => (string) ($event->start_date ?? ''),
                'mode'          => 'update',
            )
        );
        if (is_wp_error($validated_links)) {
            return $validated_links;
        }
        if (empty($validated_links)) {
            return $this->managed_restore_links_required_error($event_id);
        }

        // The retained public fields are about to be visible again. Reapply the
        // access-route policy instead of trusting the state at cancellation.
        $public_field_error = $this->stored_linked_series_access_error($event);
        if (!is_wp_error($public_field_error)) {
            $public_field_error = $this->public_field_room_or_secret_error(array(), $event);
        }
        if (is_wp_error($public_field_error)) {
            return $public_field_error;
        }

        // Check the restored interval against published linked dates for the
        // same offerings. The target row itself is the only exclusion.
        $occurrence = $this->managed_restore_occurrence_shape($event);
        if (is_wp_error($occurrence)) {
            return $occurrence;
        }
        if (!class_exists('IARF_Cal_Worship_Series_Preview') || !method_exists('IARF_Cal_Worship_Series_Preview', 'check_overlaps')) {
            return $this->managed_restore_overlap_unavailable_error();
        }
        $overlap = IARF_Cal_Worship_Series_Preview::check_overlaps(array($occurrence), $validated_links, $category_id, $event_id);
        if (is_wp_error($overlap)) {
            return $overlap;
        }
        $check = is_array($overlap) && isset($overlap['check']) && is_array($overlap['check']) ? $overlap['check'] : null;
        if (!is_array($check) || 'complete' !== (string) ($check['status'] ?? '')) {
            return $this->managed_restore_overlap_unavailable_error();
        }
        $conflicts = isset($overlap['items']) && is_array($overlap['items']) ? array_values($overlap['items']) : array();
        if (!empty($conflicts)) {
            return new WP_Error(
                'iarf_cal_worship_series_restore_overlap_conflict',
                __('Another published worship date already uses one of this occurrence’s offerings at an overlapping time. Nothing was restored; review the reported dates.', 'iarf-network'),
                array(
                    'status'         => 409,
                    'retryable'      => false,
                    'worship_series' => true,
                    'conflicts'      => $conflicts,
                    'check'          => array(
                        'status'                 => (string) ($check['status'] ?? ''),
                        'truncated'              => (bool) ($check['truncated'] ?? false),
                        'reconciliation_unknown' => (bool) ($check['reconciliation_unknown'] ?? false),
                        'scanned_events'         => (int) ($check['scanned_events'] ?? 0),
                    ),
                )
            );
        }
        if (true !== ($overlap['can_create'] ?? false)) {
            return $this->managed_restore_overlap_unavailable_error();
        }

        return $this->write_managed_occurrence_state(
            $recurrence_id,
            $event_id,
            $header,
            $expected_revision,
            $event,
            $links_before,
            $series_ids_before,
            $slot_index,
            false
        );
    }

    /**
     * Commit one managed occurrence state transition under its transaction.
     *
     * Cancellation and restoration share this path. It changes only the native
     * status and the durable slot marker, then proves the header revision,
     * every sibling slot, the native identity, the exact native row set and the
     * unchanged relation rows before any deferred projection runs. The caller
     * must already hold the publication lock (restore) or the series lock.
     *
     * @param string              $recurrence_id     Series identity.
     * @param int                 $event_id          Target native ID.
     * @param array<string,mixed> $header            Header read before the write.
     * @param int                 $expected_revision Revision the caller read.
     * @param object              $original_event    Native row read before the write.
     * @param array<int,array<string,mixed>> $links_before Retained relation rows.
     * @param array<int,int>      $series_ids_before Native row IDs before the write.
     * @param int                 $slot_index        Target slot index.
     * @param bool                $desired_cancelled True to cancel, false to restore.
     * @return WP_REST_Response|WP_Error
     */
    private function write_managed_occurrence_state($recurrence_id, $event_id, array $header, $expected_revision, $original_event, array $links_before, array $series_ids_before, $slot_index, $desired_cancelled) {
        $event_id = (int) $event_id;
        $desired_cancelled = (bool) $desired_cancelled;
        $native_status = $desired_cancelled ? 'trash' : 'approved';

        $transaction = $this->begin_managed_occurrence_transaction($desired_cancelled);
        if (is_wp_error($transaction)) {
            return $transaction;
        }
        $transaction_open = true;
        $failure = null;
        $record = null;

        IARF_Cal_Database::begin_deferred_event_effects();
        try {
            // Native status only. The managed row is never deleted, and its
            // relation rows stay exactly as they were.
            if ($native_status !== (string) ($original_event->status ?? '')) {
                // Report the change as trashed/restored, so members' personal
                // reminders are suspended on cancellation and rescheduled on
                // restore, as for any other trashed and restored event.
                $updated = IARF_Cal_Database::update_event(
                    $event_id,
                    array('status' => $native_status),
                    $desired_cancelled ? 'trashed' : 'restored'
                );
                if (false === $updated) {
                    $failure = $this->managed_occurrence_step_error($desired_cancelled, 'native_status');
                }
            }

            if (null === $failure) {
                $fresh_event = IARF_Cal_Database::get_event_checked($event_id);
                if (is_wp_error($fresh_event)) {
                    $failure = $fresh_event;
                } elseif (
                    !is_object($fresh_event)
                    || $native_status !== (string) ($fresh_event->status ?? '')
                    || trim((string) ($fresh_event->recurrence_id ?? '')) !== $recurrence_id
                ) {
                    $failure = $this->managed_occurrence_step_error($desired_cancelled, 'native_status_verify');
                }
            }

            if (null === $failure) {
                $record = $desired_cancelled
                    ? IARF_Cal_Worship_Series_Storage::mark_cancelled($recurrence_id, $event_id, $expected_revision)
                    : IARF_Cal_Worship_Series_Storage::mark_restored($recurrence_id, $event_id, $expected_revision);
                if (is_wp_error($record)) {
                    $failure = $record;
                }
            }

            if (null !== $failure) {
                $rollback = $this->rollback_linked_series_transaction($transaction);
                $transaction_open = false;
                IARF_Cal_Database::discard_deferred_event_effects();
                if ('rolled_back' === $rollback) {
                    $proof = $this->verify_managed_occurrence_rolled_back(
                        $recurrence_id,
                        $event_id,
                        $header,
                        $links_before,
                        $series_ids_before,
                        $original_event
                    );
                    if (true === $proof) {
                        $data = $failure->get_error_data();
                        $data = is_array($data) ? $data : array();
                        $data['committed'] = false;
                        $data['rolled_back'] = true;
                        return new WP_Error($failure->get_error_code(), $failure->get_error_message(), $data);
                    }
                }
                return $this->managed_occurrence_recovery_error($recurrence_id, $event_id, $desired_cancelled, $failure);
            }

            $commit = $this->commit_linked_series_transaction($transaction);
            $transaction_open = false;

            if ('rolled_back' === $commit) {
                IARF_Cal_Database::discard_deferred_event_effects();
                $proof = $this->verify_managed_occurrence_rolled_back(
                    $recurrence_id,
                    $event_id,
                    $header,
                    $links_before,
                    $series_ids_before,
                    $original_event
                );
                if (true === $proof) {
                    return $this->managed_occurrence_commit_failed_error($desired_cancelled);
                }
                return $this->managed_occurrence_recovery_error($recurrence_id, $event_id, $desired_cancelled, null);
            }

            if ('committed' !== $commit) {
                // An ambiguous COMMIT is never assumed. Only an idle connection
                // plus the exact expected rows may advance to external effects.
                if ($this->linked_series_transaction_is_idle()) {
                    $verified = $this->verify_managed_occurrence_committed(
                        $recurrence_id,
                        $event_id,
                        $header,
                        $links_before,
                        $series_ids_before,
                        $expected_revision,
                        $original_event,
                        $desired_cancelled
                    );
                    if (is_array($verified)) {
                        $commit = 'committed';
                    }
                }
                if ('committed' !== $commit) {
                    IARF_Cal_Database::discard_deferred_event_effects();
                    return $this->managed_occurrence_recovery_error($recurrence_id, $event_id, $desired_cancelled, null);
                }
            }
        } catch (Throwable $error) {
            $rollback = $transaction_open
                ? $this->rollback_linked_series_transaction($transaction)
                : 'uncertain';
            IARF_Cal_Database::discard_deferred_event_effects();
            if ('rolled_back' === $rollback) {
                try {
                    $proof = $this->verify_managed_occurrence_rolled_back(
                        $recurrence_id,
                        $event_id,
                        $header,
                        $links_before,
                        $series_ids_before,
                        $original_event
                    );
                } catch (Throwable $proof_error) {
                    $proof = false;
                }
                if (true === $proof) {
                    return $this->managed_occurrence_threw_error($desired_cancelled);
                }
            }
            return $this->managed_occurrence_recovery_error($recurrence_id, $event_id, $desired_cancelled, null);
        }

        // The transaction is committed. Verify the exact durable state before
        // any deferred projection or reminder effect is flushed.
        try {
            $verified_header = $this->verify_managed_occurrence_committed(
                $recurrence_id,
                $event_id,
                $header,
                $links_before,
                $series_ids_before,
                $expected_revision,
                $original_event,
                $desired_cancelled
            );
        } catch (Throwable $error) {
            IARF_Cal_Database::discard_deferred_event_effects();
            return $this->managed_occurrence_unverified_error($recurrence_id, $event_id, $desired_cancelled, null);
        }
        if (!is_array($verified_header)) {
            IARF_Cal_Database::discard_deferred_event_effects();
            return $this->managed_occurrence_unverified_error($recurrence_id, $event_id, $desired_cancelled, $verified_header);
        }

        $verified_slot = $verified_header['slots'][ $slot_index ] ?? array();
        $effect_failures = IARF_Cal_Database::flush_deferred_event_effects();
        if ($desired_cancelled) {
            return $this->managed_cancellation_response($verified_header, $verified_slot, false, $effect_failures);
        }
        return $this->managed_restoration_response($verified_header, $verified_slot, false, $effect_failures);
    }

    /**
     * Error/wording set for one managed occurrence state transition.
     *
     * Cancellation keeps its existing codes, messages and receipt. Restoration
     * uses its own stable vocabulary so no caller has to parse a cancellation
     * error to learn that a restore failed.
     *
     * @param bool $desired_cancelled True for cancellation.
     * @return array<string,string>
     */
    private function managed_occurrence_messages($desired_cancelled) {
        if ($desired_cancelled) {
            return array(
                'step_code'          => 'iarf_cal_worship_series_cancel_failed',
                'step_message'       => __('The occurrence could not be cancelled. Nothing was kept.', 'iarf-network'),
                'busy_message'       => __('The occurrence cannot be cancelled inside another database transaction.', 'iarf-network'),
                'run_message'        => __('The occurrence cannot be cancelled atomically right now.', 'iarf-network'),
                'unknown_message'    => __('The occurrence cancellation could not be confirmed as not started. Inspect it before retrying.', 'iarf-network'),
                'commit_code'        => 'iarf_cal_worship_series_cancel_commit_failed',
                'commit_message'     => __('The occurrence cancellation could not be committed. Nothing was kept.', 'iarf-network'),
                'failed_code'        => 'iarf_cal_worship_series_cancel_failed',
                'failed_message'     => __('The occurrence cancellation failed and was rolled back. Nothing was kept.', 'iarf-network'),
                'recovery_code'      => 'iarf_cal_worship_series_cancel_recovery_required',
                'recovery_message'   => __('The occurrence cancellation could not be confirmed. Inspect the reported series, occurrence and revision before retrying; nothing will be retried automatically.', 'iarf-network'),
                'unverified_code'    => 'iarf_cal_worship_series_cancel_unverified',
                'unverified_message' => __('The occurrence cancellation was committed but its final state could not be verified. Inspect the reported series and occurrence; no deferred effect was applied.', 'iarf-network'),
            );
        }
        return array(
            'step_code'          => 'iarf_cal_worship_series_restore_failed',
            'step_message'       => __('The occurrence could not be restored. Nothing was kept.', 'iarf-network'),
            'busy_message'       => __('The occurrence cannot be restored inside another database transaction.', 'iarf-network'),
            'run_message'        => __('The occurrence cannot be restored atomically right now.', 'iarf-network'),
            'unknown_message'    => __('The occurrence restoration could not be confirmed as not started. Inspect it before retrying.', 'iarf-network'),
            'commit_code'        => 'iarf_cal_worship_series_restore_commit_failed',
            'commit_message'     => __('The occurrence restoration could not be committed. Nothing was kept.', 'iarf-network'),
            'failed_code'        => 'iarf_cal_worship_series_restore_failed',
            'failed_message'     => __('The occurrence restoration failed and was rolled back. Nothing was kept.', 'iarf-network'),
            'recovery_code'      => 'iarf_cal_worship_series_restore_recovery_required',
            'recovery_message'   => __('The occurrence restoration could not be confirmed. Inspect the reported series, occurrence and revision before retrying; nothing will be retried automatically.', 'iarf-network'),
            'unverified_code'    => 'iarf_cal_worship_series_restore_unverified',
            'unverified_message' => __('The occurrence restoration was committed but its final state could not be verified. Inspect the reported series and occurrence; no deferred effect was applied.', 'iarf-network'),
        );
    }

    /**
     * Start the one transaction that owns a managed occurrence transition.
     *
     * @param bool $desired_cancelled True for cancellation.
     * @return array{control:object,owns:bool}|WP_Error
     */
    private function begin_managed_occurrence_transaction($desired_cancelled) {
        $messages = $this->managed_occurrence_messages($desired_cancelled);
        return $this->begin_owned_series_transaction(
            $messages['busy_message'],
            $messages['run_message'],
            $messages['unknown_message']
        );
    }

    /**
     * Step-level failure inside a managed occurrence transaction.
     *
     * @param bool   $desired_cancelled True for cancellation.
     * @param string $step              Internal step name.
     * @return WP_Error
     */
    private function managed_occurrence_step_error($desired_cancelled, $step) {
        $messages = $this->managed_occurrence_messages($desired_cancelled);
        return new WP_Error(
            $messages['step_code'],
            $messages['step_message'],
            array('status' => 503, 'committed' => false, 'step' => (string) $step)
        );
    }

    /**
     * A verified rollback of a failed COMMIT.
     *
     * @param bool $desired_cancelled True for cancellation.
     * @return WP_Error
     */
    private function managed_occurrence_commit_failed_error($desired_cancelled) {
        $messages = $this->managed_occurrence_messages($desired_cancelled);
        return new WP_Error(
            $messages['commit_code'],
            $messages['commit_message'],
            array('status' => 503, 'committed' => false, 'rolled_back' => true, 'retryable' => true)
        );
    }

    /**
     * A thrown failure that was verifiably rolled back.
     *
     * @param bool $desired_cancelled True for cancellation.
     * @return WP_Error
     */
    private function managed_occurrence_threw_error($desired_cancelled) {
        $messages = $this->managed_occurrence_messages($desired_cancelled);
        return new WP_Error(
            $messages['failed_code'],
            $messages['failed_message'],
            array('status' => 503, 'committed' => false, 'rolled_back' => true, 'retryable' => true)
        );
    }

    /**
     * The exact native row set no longer matches the durable slot set.
     *
     * @param array<string,mixed> $header     Managed header.
     * @param array<int,int>      $series_ids Native row IDs.
     * @return true|WP_Error
     */
    private function managed_native_slot_set_error(array $header, $series_ids) {
        $slot_ids = array_map('intval', array_column((array) ($header['slots'] ?? array()), 'event_id'));
        $native_ids = array_map('intval', (array) $series_ids);
        sort($slot_ids);
        sort($native_ids);
        if ($slot_ids !== $native_ids) {
            return new WP_Error(
                'iarf_cal_worship_series_slot_set_mismatch',
                __('The native occurrences no longer match the durable series slot set. Nothing was changed.', 'iarf-network'),
                array(
                    'status'           => 409,
                    'retryable'        => false,
                    'worship_series'   => true,
                    'slot_event_ids'   => $slot_ids,
                    'native_event_ids' => $native_ids,
                )
            );
        }
        return true;
    }

    /**
     * Whether one stored native row may be restored to public visibility.
     *
     * Deliberately conservative: a source-owned, registration/deadline-bearing,
     * all-day or non-public-scope row is refused, because this increment has no
     * verified way to restore those semantics.
     *
     * @param object $event Native row.
     * @return true|WP_Error
     */
    private function managed_restore_scope_error($event) {
        $reason = '';
        if ('' !== trim((string) ($event->source_type ?? ''))) {
            $reason = 'source_owned';
        } elseif (
            !empty($event->requires_registration)
            || '' !== trim((string) ($event->registration_deadline ?? ''))
            || '' !== trim((string) ($event->registration_link ?? ''))
        ) {
            $reason = 'registration';
        } elseif (!empty($event->all_day)) {
            $reason = 'all_day';
        } elseif (
            (int) ($event->working_group_id ?? 0) > 0
            || '' !== trim((string) ($event->allowed_users ?? ''))
        ) {
            $reason = 'non_public_scope';
        }

        if ('' === $reason) {
            return true;
        }
        return $this->managed_restore_field_error(
            'iarf_cal_worship_series_restore_unsupported',
            __('This occurrence cannot be restored safely: only a public-scope, timed, non-source-owned worship occurrence without a registration deadline can be published again here. Nothing was changed.', 'iarf-network'),
            409,
            array('reason' => $reason, 'retryable' => false, 'worship_series' => true)
        );
    }

    /**
     * Refuse a restore whose occurrence has already started.
     *
     * @param object $event Native row.
     * @return true|WP_Error
     */
    private function managed_restore_start_error($event) {
        $start = trim((string) ($event->start_date ?? ''));
        $invalid = array('reason' => 'schedule', 'retryable' => false, 'worship_series' => true);
        $started_at = false;
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $start)) {
            $started_at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start, new DateTimeZone('UTC'));
            if (false !== $started_at && $started_at->format('Y-m-d H:i:s') !== $start) {
                $started_at = false;
            }
        }
        if (false === $started_at) {
            return $this->managed_restore_field_error(
                'iarf_cal_worship_series_restore_unsupported',
                __('This occurrence cannot be restored safely because its stored start is not a canonical UTC date and time. Nothing was changed.', 'iarf-network'),
                409,
                $invalid
            );
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($started_at <= $now) {
            return $this->managed_restore_field_error(
                'iarf_cal_worship_series_restore_started',
                __('That occurrence has already started or is in the past, so it cannot be restored here. Nothing was changed.', 'iarf-network'),
                409,
                array('retryable' => false, 'worship_series' => true)
            );
        }
        return true;
    }

    /**
     * The single planned occurrence shape for the overlap check.
     *
     * @param object $event Native row.
     * @return array<string,string>|WP_Error
     */
    private function managed_restore_occurrence_shape($event) {
        $start = trim((string) ($event->start_date ?? ''));
        $end = trim((string) ($event->end_date ?? ''));
        if ('' === $end) {
            $end = $start;
        }
        $pattern = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D';
        if (!preg_match($pattern, $start) || !preg_match($pattern, $end) || strcmp($end, $start) < 0) {
            return $this->managed_restore_field_error(
                'iarf_cal_worship_series_restore_unsupported',
                __('This occurrence cannot be restored safely because its stored interval is not canonical or ends before it starts. Nothing was changed.', 'iarf-network'),
                409,
                array('reason' => 'schedule', 'retryable' => false, 'worship_series' => true)
            );
        }
        return array(
            'start_local' => $start,
            'end_local'   => $end,
            'start_utc'   => $start,
            'end_utc'     => $end,
        );
    }

    /**
     * A retained cancelled occurrence must still carry at least one link.
     *
     * @param int $event_id Native ID.
     * @return WP_Error
     */
    private function managed_restore_links_required_error($event_id) {
        return new WP_Error(
            'iarf_cal_worship_series_restore_links_required',
            __('This occurrence no longer retains a valid worship link, so it cannot be restored here. Nothing was changed; reattach links through their own guarded operation first.', 'iarf-network'),
            array(
                'status'         => 409,
                'retryable'      => false,
                'worship_series' => true,
                'event_id'       => (int) $event_id,
            )
        );
    }

    /**
     * The restored interval could not be checked safely.
     *
     * @return WP_Error
     */
    private function managed_restore_overlap_unavailable_error() {
        return new WP_Error(
            'iarf_cal_worship_series_restore_overlap_unavailable',
            __('Existing worship dates could not be checked safely, so the occurrence was not restored. Retry when the calendar read is available.', 'iarf-network'),
            array('status' => 503, 'retryable' => true)
        );
    }

    /**
     * The target row is not a retained managed occurrence at all.
     *
     * @return WP_Error
     */
    private function managed_restore_not_managed_error() {
        return new WP_Error(
            'iarf_cal_worship_series_not_managed',
            __('recurrence_scope=restore_occurrence applies only to one retained occurrence of a managed worship series.', 'iarf-network'),
            array('status' => 409, 'retryable' => false, 'worship_series' => true, 'managed' => false)
        );
    }

    /**
     * One stable restore refusal with bounded extra data.
     *
     * @param string              $code    Stable error code.
     * @param string              $message Human-readable message.
     * @param int                 $status  HTTP status.
     * @param array<string,mixed> $data    Extra error data.
     * @return WP_Error
     */
    private function managed_restore_field_error($code, $message, $status, array $data) {
        return new WP_Error($code, $message, array_merge(array('status' => (int) $status), $data));
    }

    /**
     * Bounded success response for one restoration or a read-only replay.
     *
     * @param array<string,mixed> $header        Header after the write.
     * @param array<string,mixed> $slot          Restored slot.
     * @param bool                $already       True for a safe no-op replay.
     * @param array<int,array<string,mixed>> $effect_failures Deferred effect failures.
     * @return WP_REST_Response
     */
    private function managed_restoration_response(array $header, array $slot, $already, $effect_failures = array()) {
        $cancelled = 0;
        foreach ((array) ($header['slots'] ?? array()) as $candidate) {
            if (!empty($candidate['cancelled'])) {
                ++$cancelled;
            }
        }

        $data = array(
            'restored'           => true,
            'already_restored'   => (bool) $already,
            'id'                 => (int) ($slot['event_id'] ?? 0),
            'notifications_sent' => false,
            'worship_series'     => array(
                'recurrence_id'    => (string) ($header['recurrence_id'] ?? ''),
                'revision'         => (int) ($header['revision'] ?? 0),
                'occurrence_count' => count((array) ($header['slots'] ?? array())),
                'cancelled_count'  => $cancelled,
                'event_id'         => (int) ($slot['event_id'] ?? 0),
                'local_date'       => (string) ($slot['local_date'] ?? ''),
            ),
        );
        if (!empty($effect_failures)) {
            $data['projection_effect_failures'] = $effect_failures;
        }
        return new WP_REST_Response($data, 200);
    }

    /**
     * Normalized recurrence_scope control value, or an empty string.
     *
     * @param array<string,mixed> $params Request parameters.
     * @return string
     */
    private function requested_recurrence_scope($params) {
        return isset($params['recurrence_scope']) && is_scalar($params['recurrence_scope'])
            ? sanitize_key((string) $params['recurrence_scope'])
            : '';
    }

    /**
     * Validate the explicit managed revision supplied to a DELETE.
     *
     * @param mixed $raw Raw request value.
     * @return int|WP_Error
     */
    private function managed_series_revision_value($raw) {
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && ctype_digit(trim($raw))) {
            $value = (int) trim($raw);
        } else {
            return new WP_Error(
                'iarf_cal_worship_series_invalid_revision',
                __('worship_series_revision must be a positive whole number.', 'iarf-network'),
                array('status' => 400, 'path' => '/worship_series_revision')
            );
        }
        if ($value < 1) {
            return new WP_Error(
                'iarf_cal_worship_series_invalid_revision',
                __('worship_series_revision must be a positive whole number.', 'iarf-network'),
                array('status' => 400, 'path' => '/worship_series_revision')
            );
        }
        return $value;
    }

    /**
     * Find the slot index for one native event ID.
     *
     * @param array<string,mixed> $header   Managed header.
     * @param int                 $event_id Native event ID.
     * @return int|null
     */
    private function managed_slot_index(array $header, $event_id) {
        foreach ((array) ($header['slots'] ?? array()) as $index => $slot) {
            if ((int) ($slot['event_id'] ?? 0) === (int) $event_id) {
                return (int) $index;
            }
        }
        return null;
    }

    /**
     * Prove the native row and the durable slot describe the same occurrence.
     *
     * @param object              $event  Fresh native row.
     * @param array<string,mixed> $header Managed header.
     * @param array<string,mixed> $slot   Selected slot.
     * @return true|WP_Error
     */
    private function managed_slot_correspondence_error($event, array $header, array $slot) {
        $event_id = (int) ($event->id ?? 0);
        $recurrence_id = trim((string) ($event->recurrence_id ?? ''));
        $expected_date = (string) ($slot['local_date'] ?? '');
        $zone = (string) ($header['schedule']['zone'] ?? '');
        $actual_date = $this->managed_event_local_date($event, $zone);

        $valid = 'single' === (string) ($event->event_type ?? '')
            && 0 === (int) ($event->parent_id ?? 0)
            && (int) ($slot['event_id'] ?? 0) === $event_id
            && (string) ($header['recurrence_id'] ?? '') === $recurrence_id
            && '' !== $expected_date
            && $expected_date === $actual_date;

        if ($valid) {
            return true;
        }

        return new WP_Error(
            'iarf_cal_worship_series_slot_mismatch',
            __('The native occurrence no longer matches its durable series slot. Nothing was changed.', 'iarf-network'),
            array(
                'status'            => 409,
                'retryable'         => false,
                'worship_series'    => true,
                'event_id'          => $event_id,
                'recurrence_id'     => $recurrence_id,
                'expected_date'     => $expected_date,
                'actual_date'       => $actual_date,
                'event_type'        => (string) ($event->event_type ?? ''),
                'parent_id'         => (int) ($event->parent_id ?? 0),
            )
        );
    }

    /**
     * Convert a native UTC start into the header zone's civil date.
     *
     * @param object $event Native row.
     * @param string $zone  IANA zone from the managed header.
     * @return string|null
     */
    private function managed_event_local_date($event, $zone) {
        $start = trim((string) ($event->start_date ?? ''));
        if ('' === $start || '' === $zone) {
            return null;
        }
        try {
            return (new DateTimeImmutable($start, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($zone))
                ->format('Y-m-d');
        } catch (Throwable $error) {
            return null;
        }
    }

    /**
     * Confirm the committed header, native row, sibling IDs and links.
     *
     * @param string              $recurrence_id    Series identity.
     * @param int                 $event_id         Target native ID.
     * @param array<string,mixed> $before           Header read before the write.
     * @param array<int,array<string,mixed>> $links_before Retained relation rows.
     * @param array<int,int>      $series_ids_before Native row IDs before the write.
     * @param int                 $expected_revision Revision read by the caller.
     * @param object              $original_event   Native row read before the write.
     * @param bool                $desired_cancelled True when the target should now be cancelled.
     * @return array<string,mixed>|WP_Error Verified header.
     */
    private function verify_managed_occurrence_committed($recurrence_id, $event_id, array $before, array $links_before, array $series_ids_before, $expected_revision, $original_event, $desired_cancelled = true) {
        $header = $this->managed_series_header($recurrence_id);
        if (is_wp_error($header)) {
            return $header;
        }
        if (!is_array($header) || (int) ($header['revision'] ?? 0) !== $expected_revision + 1) {
            return $this->managed_occurrence_unverified_state_error('revision', $desired_cancelled);
        }
        if (!$this->managed_header_is_except_target($before, $header, $event_id, $desired_cancelled)) {
            return $this->managed_occurrence_unverified_state_error('header', $desired_cancelled);
        }

        $event = IARF_Cal_Database::get_event_checked($event_id);
        if (is_wp_error($event)) {
            return $event;
        }
        $expected_status = $desired_cancelled ? 'trash' : 'approved';
        if (
            !is_object($event)
            || $expected_status !== (string) ($event->status ?? '')
            || trim((string) ($event->recurrence_id ?? '')) !== $recurrence_id
            || (string) ($event->start_date ?? '') !== (string) ($original_event->start_date ?? '')
        ) {
            return $this->managed_occurrence_unverified_state_error('native', $desired_cancelled);
        }

        $series_ids = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
        if (is_wp_error($series_ids) || array_map('intval', $series_ids) !== array_map('intval', $series_ids_before)) {
            return $this->managed_occurrence_unverified_state_error('series_rows', $desired_cancelled);
        }

        if ($this->managed_relation_projection(IARF_Cal_Worship_Relation::for_event($event_id)) !== $this->managed_relation_projection($links_before)) {
            return $this->managed_occurrence_unverified_state_error('links', $desired_cancelled);
        }

        return $header;
    }

    /**
     * Confirm a purported rollback restored the exact pre-write state.
     *
     * @param string              $recurrence_id     Series identity.
     * @param int                 $event_id          Native ID.
     * @param array<string,mixed> $header            Header read before the write.
     * @param array<int,array<string,mixed>> $links_before Retained relation rows.
     * @param array<int,int>      $series_ids_before Native row IDs before the write.
     * @param object              $event             Native row read before the write.
     * @return bool
     */
    private function verify_managed_occurrence_rolled_back($recurrence_id, $event_id, array $header, array $links_before, array $series_ids_before, $event) {
        $fresh_header = $this->managed_series_header($recurrence_id);
        if (!is_array($fresh_header) || (int) ($fresh_header['revision'] ?? 0) !== (int) ($header['revision'] ?? -1)) {
            return false;
        }
        // A rollback restores the exact pre-write row, so every stored field
        // (including latest_revision, every slot marker and any planned pair)
        // must be byte-identical again.
        if ($this->managed_header_projection($fresh_header) !== $this->managed_header_projection($header)) {
            return false;
        }

        $fresh_event = IARF_Cal_Database::get_event_checked($event_id);
        if (
            is_wp_error($fresh_event)
            || !is_object($fresh_event)
            || (string) ($fresh_event->status ?? '') !== (string) ($event->status ?? '')
            || trim((string) ($fresh_event->recurrence_id ?? '')) !== trim((string) ($event->recurrence_id ?? ''))
            || (string) ($fresh_event->start_date ?? '') !== (string) ($event->start_date ?? '')
        ) {
            return false;
        }

        $series_ids = IARF_Cal_Worship_Query::series_rows_for_recurrence_id($recurrence_id);
        if (is_wp_error($series_ids) || array_map('intval', $series_ids) !== array_map('intval', $series_ids_before)) {
            return false;
        }

        return $this->managed_relation_projection(IARF_Cal_Worship_Relation::for_event($event_id)) === $this->managed_relation_projection($links_before);
    }

    /**
     * Compare all header identity fields except the target slot's marker.
     *
     * Every stored header field is compared, not only the original schedule,
     * revision and slot identities: the optional `latest_revision` wrapper and
     * each slot's optional planned-time pair are part of the durable baseline
     * and must survive a cancel or restore unchanged.
     *
     * @param array<string,mixed> $before   Header before the write.
     * @param array<string,mixed> $after    Header after the write.
     * @param int                 $event_id Target native ID.
     * @param bool                $desired_cancelled Expected target marker.
     * @return bool
     */
    private function managed_header_is_except_target(array $before, array $after, $event_id, $desired_cancelled = true) {
        $desired_marker = (bool) $desired_cancelled;
        $before = $this->managed_header_projection($before);
        $after  = $this->managed_header_projection($after);
        if (count((array) ($before['slots'] ?? array())) !== count((array) ($after['slots'] ?? array()))) {
            return false;
        }
        foreach ((array) ($before['slots'] ?? array()) as $index => $slot) {
            $other = $after['slots'][ $index ] ?? null;
            if (!is_array($other)) {
                return false;
            }
            if ((int) ($slot['event_id'] ?? 0) === (int) $event_id) {
                // The target marker is the one field the transition owns.
                if ($desired_marker !== ($other['cancelled'] ?? false)) {
                    return false;
                }
                $before['slots'][ $index ]['cancelled'] = $desired_marker;
                $after['slots'][ $index ]['cancelled']  = $desired_marker;
            } elseif ($other !== $slot) {
                // Siblings must match exactly, including any planned pair.
                return false;
            }
        }
        return $before === $after;
    }

    /**
     * Header projection with the revision fence and its write timestamp removed.
     *
     * The transition increments the revision and its timestamp; every other
     * stored field is durable identity that must be preserved exactly.
     *
     * @param array<string,mixed> $header Managed header.
     * @return array<string,mixed>
     */
    private function managed_header_projection(array $header) {
        unset($header['revision'], $header['updated_at']);
        return $header;
    }

    /**
     * Canonical relation projection for before/after comparison.
     *
     * @param array<int,array<string,mixed>> $links Relation rows.
     * @return array<int,array<int,mixed>>
     */
    private function managed_relation_projection($links) {
        $projection = array();
        foreach ((array) $links as $link) {
            $languages = isset($link['languages']) && is_array($link['languages'])
                ? array_values(array_unique($link['languages']))
                : array();
            sort($languages, SORT_STRING);
            $projection[] = array((int) ($link['entity_id'] ?? 0), (string) ($link['offering_id'] ?? ''), $languages);
        }
        usort($projection, static function ($left, $right) {
            return array($left[0], $left[1]) <=> array($right[0], $right[1]);
        });
        return $projection;
    }

    /**
     * Build the bounded success response for one cancellation or replay.
     *
     * @param array<string,mixed> $header        Header after the write.
     * @param array<string,mixed> $slot          Cancelled slot.
     * @param bool                $already       True for a safe no-op replay.
     * @param array<int,array<string,mixed>> $effect_failures Deferred effect failures.
     * @return WP_REST_Response
     */
    private function managed_cancellation_response(array $header, array $slot, $already, $effect_failures = array()) {
        $cancelled = 0;
        foreach ((array) ($header['slots'] ?? array()) as $candidate) {
            if (!empty($candidate['cancelled'])) {
                ++$cancelled;
            }
        }

        $data = array(
            'cancelled'            => true,
            'already_cancelled'    => (bool) $already,
            'id'                   => (int) ($slot['event_id'] ?? 0),
            'notifications_sent'   => false,
            'worship_series'       => array(
                'recurrence_id'    => (string) ($header['recurrence_id'] ?? ''),
                'revision'         => (int) ($header['revision'] ?? 0),
                'occurrence_count' => count((array) ($header['slots'] ?? array())),
                'cancelled_count'  => $cancelled,
                'event_id'         => (int) ($slot['event_id'] ?? 0),
                'local_date'       => (string) ($slot['local_date'] ?? ''),
            ),
        );
        if (!empty($effect_failures)) {
            $data['projection_effect_failures'] = $effect_failures;
        }
        return new WP_REST_Response($data, 200);
    }

    /**
     * Stale managed revision.
     *
     * @param int  $current_revision Revision read from the header.
     * @param bool $desired_cancelled True for a cancellation, false for a restore.
     * @return WP_Error
     */
    private function managed_occurrence_revision_conflict($current_revision, $desired_cancelled = true) {
        return new WP_Error(
            'iarf_cal_worship_series_revision_conflict',
            $desired_cancelled
                ? __('The managed series changed; reload the occurrence before cancelling it.', 'iarf-network')
                : __('The managed series changed; reload the occurrence before restoring it.', 'iarf-network'),
            array(
                'status'           => 409,
                'retryable'        => true,
                'current_revision' => (int) $current_revision,
                'worship_series'   => array('revision' => (int) $current_revision),
            )
        );
    }

    /**
     * The native row and its managed header no longer share a series identity.
     *
     * @param array<string,mixed> $header Managed header.
     * @param object              $event  Native row.
     * @return WP_Error
     */
    private function managed_cancellation_state_changed_error(array $header, $event) {
        return new WP_Error(
            'iarf_cal_worship_series_state_changed',
            __('The occurrence and its managed series no longer agree. Nothing was changed.', 'iarf-network'),
            array(
                'status'         => 409,
                'retryable'      => false,
                'worship_series' => true,
                'event_id'       => (int) ($event->id ?? 0),
                'recurrence_id'  => (string) ($event->recurrence_id ?? ''),
                'header_series'  => (string) ($header['recurrence_id'] ?? ''),
            )
        );
    }

    /**
     * The durable slot marker and the native status contradict each other.
     *
     * @param string              $recurrence_id     Series identity.
     * @param int                 $event_id          Native ID.
     * @param array<string,mixed> $header            Managed header.
     * @param array<string,mixed> $slot              Selected slot.
     * @param object              $event             Native row.
     * @param bool                $desired_cancelled Operation that found the contradiction.
     * @return WP_Error
     */
    private function managed_occurrence_state_conflict_error($recurrence_id, $event_id, array $header, array $slot, $event, $desired_cancelled) {
        return new WP_Error(
            'iarf_cal_worship_series_state_conflict',
            $desired_cancelled
                ? __('The series slot is already marked cancelled but its native occurrence is not trashed. Nothing was changed; inspect the reported state.', 'iarf-network')
                : __('The series slot and its native occurrence disagree about this date, so it cannot be restored here. Nothing was changed; inspect the reported state.', 'iarf-network'),
            array(
                'status'            => 409,
                'retryable'         => false,
                'recovery_required' => true,
                'worship_series'    => array(
                    'recurrence_id'  => (string) $recurrence_id,
                    'event_id'       => (int) $event_id,
                    'revision'       => (int) ($header['revision'] ?? 0),
                    'slot_cancelled' => true === ($slot['cancelled'] ?? false),
                    'event_status'   => (string) ($event->status ?? ''),
                    'local_date'     => (string) ($slot['local_date'] ?? ''),
                ),
            )
        );
    }

    /**
     * Exact bounded state after an uncertain occurrence transition.
     *
     * @param string $recurrence_id Series identity.
     * @param int    $event_id      Native ID.
     * @return array<string,mixed>
     */
    private function managed_occurrence_state($recurrence_id, $event_id) {
        $state = array(
            'recurrence_id'  => (string) $recurrence_id,
            'event_id'       => (int) $event_id,
            'revision'       => null,
            'slot_cancelled' => null,
            'event_status'   => null,
            'occurrence_count' => null,
            'cancelled_count'  => null,
            'link_count'     => null,
        );

        $header = $this->managed_series_header($recurrence_id);
        if (is_array($header)) {
            $cancelled = 0;
            $slot_cancelled = null;
            foreach ($header['slots'] as $slot) {
                if (!empty($slot['cancelled'])) {
                    ++$cancelled;
                }
                if ((int) $slot['event_id'] === (int) $event_id) {
                    $slot_cancelled = true === $slot['cancelled'];
                }
            }
            $state['revision'] = (int) $header['revision'];
            $state['slot_cancelled'] = $slot_cancelled;
            $state['occurrence_count'] = count($header['slots']);
            $state['cancelled_count'] = $cancelled;
        } elseif (is_wp_error($header)) {
            $state['state_read_error'] = $header->get_error_code();
        }

        try {
            $event = IARF_Cal_Database::get_event_checked($event_id);
            if (is_wp_error($event)) {
                $state['state_read_error'] = $event->get_error_code();
            } elseif (is_object($event)) {
                $state['event_status'] = (string) ($event->status ?? '');
            }
        } catch (Throwable $error) {
            $state['state_read_error'] = 'event_read_exception';
        }

        try {
            $links = IARF_Cal_Worship_Relation::for_event($event_id);
            $state['link_count'] = count($links);
        } catch (Throwable $error) {
            $state['state_read_error'] = 'link_read_exception';
        }

        return $state;
    }

    /**
     * Retain recovery state after an unconfirmed occurrence transition.
     *
     * @param string        $recurrence_id     Series identity.
     * @param int           $event_id          Native ID.
     * @param bool          $desired_cancelled True for cancellation.
     * @param WP_Error|null $cause             Original failure.
     * @return WP_Error
     */
    private function managed_occurrence_recovery_error($recurrence_id, $event_id, $desired_cancelled, $cause = null) {
        $messages = $this->managed_occurrence_messages($desired_cancelled);
        $data = array(
            'status'            => 503,
            'retryable'         => false,
            'recovery_required' => true,
            'worship_series'    => $this->managed_occurrence_state($recurrence_id, $event_id),
        );
        if ($cause instanceof WP_Error) {
            $data['cause'] = $cause->get_error_code();
        }
        return new WP_Error($messages['recovery_code'], $messages['recovery_message'], $data);
    }

    /**
     * The commit was confirmed but its exact final state was not.
     *
     * @param string        $recurrence_id     Series identity.
     * @param int           $event_id          Native ID.
     * @param bool          $desired_cancelled True for cancellation.
     * @param WP_Error|null $cause             Verification failure.
     * @return WP_Error
     */
    private function managed_occurrence_unverified_error($recurrence_id, $event_id, $desired_cancelled, $cause = null) {
        $messages = $this->managed_occurrence_messages($desired_cancelled);
        $data = array(
            'status'            => 503,
            'committed'         => true,
            'verified'          => false,
            'retryable'         => false,
            'recovery_required' => true,
            'worship_series'    => $this->managed_occurrence_state($recurrence_id, $event_id),
        );
        if ($cause instanceof WP_Error) {
            $data['cause'] = $cause->get_error_code();
        }
        return new WP_Error($messages['unverified_code'], $messages['unverified_message'], $data);
    }

    /**
     * One bounded verification failure reason.
     *
     * @param string $reason            Internal reason code.
     * @param bool   $desired_cancelled True for cancellation.
     * @return WP_Error
     */
    private function managed_occurrence_unverified_state_error($reason, $desired_cancelled = true) {
        $messages = $this->managed_occurrence_messages($desired_cancelled);
        return new WP_Error(
            $messages['unverified_code'],
            $desired_cancelled
                ? __('The committed cancellation state did not match the expected rows.', 'iarf-network')
                : __('The committed restoration state did not match the expected rows.', 'iarf-network'),
            array('status' => 503, 'reason' => (string) $reason)
        );
    }

    /**
     * Sanitizes the per_page parameter and caps public collection size.
     *
     * A worship grid request (see is_worship_grid_request()) may use up
     * to 500; every other request keeps the usual cap of 100. Validation
     * rejects an over-cap value before this runs in a real request, so
     * the cap here is the backstop for direct calls and for get_items(),
     * which re-sanitises the already validated value.
     *
     * @param mixed $per_page The per_page parameter.
     * @param mixed $request  Request object when called by core or get_items().
     * @param mixed $param    Parameter name when called by core.
     * @return int
     */
    public function sanitize_per_page($per_page, $request = null, $param = null) {
        $per_page = (int) $per_page;
        if ($per_page <= 0) {
            return 50;
        }
        $maximum = $this->is_worship_grid_request($request) ? 500 : 100;
        return min(absint($per_page), $maximum);
    }

    /**
     * Validates the per_page parameter against the cap for this request.
     *
     * The registered schema maximum is 500, which is honest only for a
     * worship grid request. For every other request the effective
     * maximum stays 100, and the error returned here is the one core's
     * schema validation produced for that cap: a rest_out_of_bounds
     * error naming the 1-to-100 range, which core then wraps in its
     * usual 400 rest_invalid_param response. A grid request is instead
     * validated against 500, so its bounds message names that range.
     *
     * @param mixed  $value   Raw per_page value.
     * @param mixed  $request Request object when called by core.
     * @param string $param   Parameter name.
     * @return bool|WP_Error
     */
    public function validate_per_page($value, $request = null, $param = 'per_page') {
        $maximum = $this->is_worship_grid_request($request) ? 500 : 100;
        $args = array(
            'type'    => 'integer',
            'minimum' => 1,
            'maximum' => $maximum,
        );
        return rest_validate_value_from_schema($value, $args, $param);
    }

    public function sanitize_image_position($position) {
        $position = strtolower(trim(sanitize_text_field((string) $position)));
        $legacy_positions = array(
            'left top' => '0% 0%',
            'center top' => '50% 0%',
            'right top' => '100% 0%',
            'left center' => '0% 50%',
            'center center' => '50% 50%',
            'right center' => '100% 50%',
            'left bottom' => '0% 100%',
            'center bottom' => '50% 100%',
            'right bottom' => '100% 100%',
        );

        if (isset($legacy_positions[$position])) {
            return $legacy_positions[$position];
        }

        if (preg_match('/^(\d{1,3}(?:\.\d+)?)%\s+(\d{1,3}(?:\.\d+)?)%$/', $position, $matches)) {
            $x = max(0, min(100, (float) $matches[1]));
            $y = max(0, min(100, (float) $matches[2]));
            return round($x) . '% ' . round($y) . '%';
        }

        return '50% 50%';
    }

    public function sanitize_contributors($contributors) {
        if (!is_array($contributors)) return array();

        $clean = array();
        foreach (array_slice($contributors, 0, 25) as $contributor) {
            if (!is_array($contributor)) continue;
            $name = sanitize_text_field($contributor['name'] ?? '');
            if ($name === '') continue;

            $clean[] = array(
                'library_author_id' => absint($contributor['library_author_id'] ?? 0),
                'role'              => substr(sanitize_key($contributor['role'] ?? 'instructor'), 0, 20),
                'name'              => substr($name, 0, 255),
                'photo_url'         => esc_url_raw($contributor['photo_url'] ?? ''),
                'bio'               => wp_kses_post($contributor['bio'] ?? ''),
                'profile_url'       => esc_url_raw($contributor['profile_url'] ?? ''),
            );
        }
        return $clean;
    }

    private function get_default_event_timezone() {
        if (function_exists('wp_timezone_string')) {
            $timezone = wp_timezone_string();
            if (!empty($timezone)) {
                return $timezone;
            }
        }

        $timezone = get_option('timezone_string');
        return !empty($timezone) ? $timezone : 'UTC';
    }

    private function is_deadline_category_id($category_id) {
        if (empty($category_id)) {
            return false;
        }

        $categories = IARF_Cal_Database::get_categories();
        foreach ($categories as $category) {
            if ((int) $category->id === (int) $category_id) {
                return 'deadline' === (string) ($category->kind ?? '');
            }
        }

        return false;
    }

    private function params_indicate_deadline_category($params, $existing_item = null) {
        $category_id = null;
        if (isset($params['category_id'])) {
            $category_id = $params['category_id'];
        } elseif ($existing_item && isset($existing_item->category_id)) {
            $category_id = $existing_item->category_id;
        }

        return $this->is_deadline_category_id($category_id);
    }

    /**
     * Validates event parameters against frontend form requirements.
     *
     * @param array $params The parameters to validate.
     * @return true|WP_Error True if valid, WP_Error on failure.
     */
    protected function validate_item_params($params) {
        $errors = [];
        $bypass = isset($params['bypass_requirements']) && rest_sanitize_boolean($params['bypass_requirements']);
        $is_deadline = $this->params_indicate_deadline_category($params);

        $required_fields = $is_deadline
            ? ['title']
            : ['title', 'description', 'event_timezone', 'category_id', 'organiser_type', 'location_type'];

        $has_sessions = isset($params['has_sessions']) && rest_sanitize_boolean($params['has_sessions']);
        if (!$has_sessions && !$is_deadline) {
            $required_fields[] = 'start_date';
        }

        $labels = [
            'title'          => __('Title', 'iarf-network'),
            'description'    => __('Description', 'iarf-network'),
            'event_timezone' => __('Event timezone', 'iarf-network'),
            'category_id'    => __('Category id', 'iarf-network'),
            'organiser_type' => __('Organiser type', 'iarf-network'),
            'location_type'  => __('Location type', 'iarf-network'),
            'start_date'     => __('Start date', 'iarf-network'),
        ];
        foreach ($required_fields as $field) {
            if (empty($params[$field])) {
                /* translators: %s: the name of the field that is missing. */
                $errors[$field] = sprintf(__('%s is required.', 'iarf-network'), $labels[$field]);
            }
        }

        // Conditional validation
        $location_type = isset($params['location_type']) ? $params['location_type'] : null;
        if (!$is_deadline && in_array($location_type, ['physical', 'hybrid'])) {
            if (empty($params['location_detail'])) {
                $errors['location_detail'] = __('Location detail is required for physical or hybrid events.', 'iarf-network');
            }
            if (empty($params['country'])) {
                $errors['country'] = __('Country is required for physical or hybrid events.', 'iarf-network');
            }
        }

        $requires_registration = isset($params['requires_registration']) ? rest_sanitize_boolean($params['requires_registration']) : false;
        $has_registration_page = $requires_registration && !empty($params['registration_link']);
        $online_link_pending = isset($params['online_link_pending']) ? rest_sanitize_boolean($params['online_link_pending']) : false;

        if (!$bypass && !$is_deadline && in_array($location_type, ['online', 'hybrid']) && empty($params['online_link']) && !$online_link_pending && !$has_registration_page) {
            $errors['online_link'] = __('Online link is required for online or hybrid events.', 'iarf-network');
        }

        $use_override_link = isset($params['use_override_link']) ? rest_sanitize_boolean($params['use_override_link']) : false;
        if (!$bypass && !$is_deadline && $use_override_link && empty($params['override_link'])) {
            $errors['override_link'] = __('Override link is required when "use_override_link" is true.', 'iarf-network');
        }

        if (!$bypass && !$is_deadline && $requires_registration && empty($params['registration_link'])) {
            $errors['registration_link'] = __('Registration link is required when "requires_registration" is true.', 'iarf-network');
        }

        $is_course = false;
        if (!empty($params['category_id'])) {
            $categories = IARF_Cal_Database::get_categories();
            foreach ($categories as $category) {
                if ($category->id == $params['category_id']) {
                    if (($category->kind ?? '') === 'course') {
                        $is_course = true;
                    }
                    break;
                }
            }
        }

        if (!$bypass && !$is_deadline && $is_course && empty($params['course_link'])) {
            $errors['course_link'] = __('Course link is required for events in a "Course" category.', 'iarf-network');
        }

        if (!empty($errors)) {
            return new WP_Error(
                'rest_invalid_params',
                __('One or more required fields are missing.', 'iarf-network'),
                array('status' => 400, 'details' => $errors)
            );
        }

        return true;
    }

    /**
     * If a date field is requested via _fields, ensure event_timezone is also included.
     * This applies to both the main event and any nested sessions.
     *
     * @param WP_REST_Response $response The response object.
     * @param object           $item     The original item from the database.
     * @param WP_REST_Request  $request  The request object.
     * @return WP_REST_Response The original response object.
     */
    public function add_timezone_if_date_requested($response, $item, $request) {
        $fields = $request->get_param('_fields');
        if (empty($fields)) {
            return $response;
        }

        $field_list = wp_parse_slug_list($fields);
        $new_fields_list = $field_list;

        $date_fields = [
            'start_date', 'end_date', 'start_date_local', 'end_date_local',
            'registration_deadline', 'registration_deadline_local',
            'recurrence_end_date',
        ];

        // Check for top-level date fields
        $date_field_requested = (bool) array_intersect($date_fields, $field_list);

        if ($date_field_requested && !in_array('event_timezone', $field_list)) {
            $new_fields_list[] = 'event_timezone';
        }

        // Check for session date fields
        $session_date_requested = false;
        $has_session_timezone = false;
        foreach ($field_list as $field) {
            if (strpos($field, 'sessions.') === 0) {
                $session_field = substr($field, 9);
                if (in_array($session_field, $date_fields)) {
                    $session_date_requested = true;
                }
                if ($session_field === 'event_timezone') {
                    $has_session_timezone = true;
                }
            }
        }

        if ($session_date_requested && !$has_session_timezone) {
            $new_fields_list[] = 'sessions.event_timezone';
        }

        if (count($new_fields_list) > count($field_list)) {
            $request->set_param('_fields', implode(',', $new_fields_list));
        }

        return $response;
    }

    /**
     * Build the staff-only series lock and occurrence-edit state.
     *
     * Locked means a whole-series rebuild is refused: the series retains any
     * raw relation row or a managed header. Editable means this selected row
     * supports the explicit recurrence_scope=occurrence patch. Both fall back
     * to locked=true and editable=false when a checked lookup fails.
     *
     * @param array<string,mixed> $data Prepared event data.
     * @return array{locked:bool,editable:bool,restorable:bool,managed:array<string,mixed>|null}
     */
    private function worship_edit_flags($data) {
        $locked = false;
        $lookups_ok = true;
        $managed = null;
        $recurrence_id = trim((string) ($data['recurrence_id'] ?? ''));

        if ('' !== $recurrence_id && class_exists('IARF_Cal_Worship_Query')) {
            $has_series_links = IARF_Cal_Worship_Query::series_has_raw_links($recurrence_id);
            if (is_wp_error($has_series_links)) {
                $locked = true;
                $lookups_ok = false;
            } elseif ($has_series_links) {
                $locked = true;
            }

            $header = $this->managed_series_header($recurrence_id);
            if (is_wp_error($header)) {
                $locked = true;
                $lookups_ok = false;
            } elseif (is_array($header)) {
                $locked = true;
                $managed = $header;
            }
        }

        $editable = $lookups_ok && $this->worship_occurrence_editable($data);
        $restorable = $lookups_ok && is_array($managed) && $this->worship_occurrence_restorable($data, $managed);

        return array(
            'locked'     => $locked,
            'editable'   => $editable,
            'restorable' => $restorable,
            'managed'    => $managed,
        );
    }

    /**
     * Whether this selected row is a retained cancelled managed occurrence.
     *
     * This is a preflight only: it checks the durable marker, the native
     * status, the slot correspondence, the supported public scope and that the
     * occurrence has not started. The restore operation re-reads everything
     * under its locks and revalidates the retained links against the published
     * offering catalogue, public-field privacy and the overlap fence.
     *
     * @param array<string,mixed> $data   Prepared event data.
     * @param array<string,mixed> $header Managed header.
     * @return bool
     */
    private function worship_occurrence_restorable($data, array $header) {
        if ('trash' !== (string) ($data['status'] ?? '')) {
            return false;
        }
        $event = (object) $data;
        $slot_index = $this->managed_slot_index($header, (int) ($data['id'] ?? 0));
        if (null === $slot_index) {
            return false;
        }
        $slot = $header['slots'][ $slot_index ];
        if (true !== ($slot['cancelled'] ?? false)) {
            return false;
        }
        if (true !== $this->managed_slot_correspondence_error($event, $header, $slot)) {
            return false;
        }
        if (true !== $this->managed_restore_scope_error($event)) {
            return false;
        }
        if (true !== $this->managed_restore_start_error($event)) {
            return false;
        }
        try {
            return !empty(IARF_Cal_Worship_Relation::for_event((int) ($data['id'] ?? 0)));
        } catch (Throwable $error) {
            return false;
        }
    }

    /**
     * Whether the explicit occurrence patch supports this selected row.
     *
     * A trashed row is lifecycle state, not an editable field set: it is
     * corrected by an explicit restore, never by a generic occurrence patch.
     *
     * @param array<string,mixed> $data Prepared event data.
     * @return bool
     */
    private function worship_occurrence_editable($data) {
        if (
            'trash' === (string) ($data['status'] ?? '')
            || 'single' !== (string) ($data['event_type'] ?? '')
            || (int) ($data['parent_id'] ?? 0) > 0
            || '' === trim((string) ($data['recurrence_id'] ?? ''))
            || '' === trim((string) ($data['start_date'] ?? ''))
        ) {
            return false;
        }
        $timezone = iarf_canonical_iana_timezone((string) ($data['event_timezone'] ?? ''));
        if ('' === $timezone) {
            return false;
        }
        if (!class_exists('IARF_Cal_Worship_Relation') || !IARF_Cal_Worship_Relation::is_available()) {
            return false;
        }
        try {
            return !empty(IARF_Cal_Worship_Relation::for_event((int) ($data['id'] ?? 0)));
        } catch (Throwable $error) {
            return false;
        }
    }

    /**
     * Prepare the item for the REST response.
     *
     * @param mixed           $item    WordPress representation of the item.
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response Response object.
     */
    public function prepare_item_for_response($item, $request) {
        // Note: The event object ($item) should be pre-processed by IARF_Cal_Helpers::prepare_event_for_display()
        // before being passed to this function.
        $data = (array) $item;

        // Readers always see the effective language, including the site default
        // and the LMS course language for source-owned rows.
        $data['content_language'] = iarf_cal_event_content_language($item);

        // Manually prepare sessions by casting them to arrays for the response.
        // This is crucial for the REST API's _fields filter to correctly process nested session data.
        if (!empty($data['sessions']) && is_array($data['sessions'])) {
            $context = $request->get_param('context');
            if (!is_string($context) || '' === $context) {
                $context = 'view';
            }

            $data['sessions'] = $this->prepare_sessions_for_response($data['sessions'], $context);
        }

        // Ensure all boolean fields from the schema are correctly cast to boolean for the response.
        $schema = $this->get_public_item_schema();
        foreach ($schema['properties'] as $field => $properties) {
            if (isset($properties['type']) && $properties['type'] === 'boolean' && isset($data[$field])) {
                $data[$field] = (bool) $data[$field];
            }
        }

        $context = $request->get_param('context');
        $staff_edit_context = 'edit' === $context && IARF_Cal_Database::current_user_can_moderate_events();
        $worship_event_id = (int) ($data['id'] ?? 0);
        $data['worship_links'] = IARF_Cal_Worship_Query::links_for_event($worship_event_id, $staff_edit_context);
        if ($staff_edit_context) {
            $data['worship_revision'] = IARF_Cal_Worship_Query::revision_for_event($worship_event_id);

            // Staff edit context only. Guests and public views never receive
            // these flags or the bounded managed schedule summary.
            $edit_flags = $this->worship_edit_flags($data);
            $data['worship_series_locked'] = (bool) $edit_flags['locked'];
            $data['worship_occurrence_editable'] = (bool) $edit_flags['editable'];
            $data['worship_occurrence_restorable'] = (bool) $edit_flags['restorable'];
            $data['worship_series_managed'] = is_array($edit_flags['managed']);
            if (is_array($edit_flags['managed'])) {
                $header = $edit_flags['managed'];
                $cancelled = 0;
                $slots = array();
                foreach ($header['slots'] as $slot) {
                    if (!empty($slot['cancelled'])) {
                        ++$cancelled;
                    }
                    // The bounded slot list is the only navigation source the
                    // staff UI needs to reach a cancelled date. No event data
                    // is added and the order stays the stored slot order.
                    $slots[] = array(
                        'local_date' => (string) $slot['local_date'],
                        'event_id'   => (int) $slot['event_id'],
                        'cancelled'  => (bool) $slot['cancelled'],
                    );
                }
                $data['worship_series'] = array(
                    'recurrence_id'    => (string) $header['recurrence_id'],
                    'revision'         => (int) $header['revision'],
                    'rule'             => $header['schedule']['rule'],
                    'first_start_local' => (string) $header['schedule']['first_start_local'],
                    'first_end_local'  => (string) $header['schedule']['first_end_local'],
                    'zone'             => (string) $header['schedule']['zone'],
                    'occurrence_count' => count($header['slots']),
                    'cancelled_count'  => $cancelled,
                    'slots'            => $slots,
                );
                if (isset($header['latest_revision'])) {
                    $data['worship_series']['latest_revision'] = $header['latest_revision'];
                }
            }
        }

        $response = new WP_REST_Response($data);
        $response->add_links($this->prepare_links($item));

        return apply_filters('rest_prepare_iarf_cal_event', $response, $item, $request);
    }

    /**
     * Collection items keep their links, without per-item target hints.
     *
     * Since WordPress 6.7 core adds targetHints to every item's self link by
     * matching the link to its route and running each method's permission
     * check. With this site's route table that is about 10 ms an event, 1.4 s
     * for a page of 100 worship services. Nothing reads hints on calendar
     * events, and a single event's own response still carries them. The links
     * here are plain `self` and `collection` relations, so there are no curies
     * to compact.
     *
     * @param WP_REST_Response|mixed $response Item response.
     * @return array<string,mixed>|mixed
     */
    public function prepare_response_for_collection($response) {
        if (!($response instanceof WP_REST_Response)) {
            return $response;
        }
        $data  = (array) $response->get_data();
        $links = array();
        foreach ($response->get_links() as $rel => $items) {
            foreach ((array) $items as $item) {
                $links[$rel][] = array_merge((array) ($item['attributes'] ?? array()), array('href' => $item['href']));
            }
        }
        if ($links) {
            $data['_links'] = $links;
        }
        return $data;
    }

    /**
     * Prepare links for the request.
     *
     * @param object $item
     * @return array Links for the given item.
     */
    protected function prepare_links($item) {
        return array(
            'self' => array(
                'href' => rest_url(sprintf('%s/%s/%s', $this->namespace, $this->rest_base, $item->id)),
            ),
            'collection' => array(
                'href' => rest_url(sprintf('%s/%s', $this->namespace, $this->rest_base)),
            ),
        );
    }

    /**
     * Ensures that session data is included for multi-session events when _fields is used.
     *
     * @param WP_REST_Response $response The response object.
     * @param object           $item     The original item from the database.
     * @param WP_REST_Request  $request  The request object.
     * @return WP_REST_Response The modified response object.
     */
    public function ensure_sessions_in_response($response, $item, $request) {
        $fields = $request->get_param('_fields');

        // Exit early if not relevant.
        if (empty($fields) || ! isset($item->event_type) || 'parent' !== $item->event_type || empty($item->sessions)) {
            return $response;
        }

        $field_list = wp_parse_slug_list($fields);
        $has_specific_session_fields = false;
        foreach ($field_list as $field) {
            if (0 === strpos($field, 'sessions.')) {
                $has_specific_session_fields = true;
                break;
            }
        }

        // If the user has NOT requested specific session sub-fields, we will intelligently
        // filter the session data directly in the response.
        if ( ! $has_specific_session_fields) {
            // First, ensure that 'sessions' is part of the _fields parameter so that WordPress
            // doesn't strip out the entire sessions array later on.
            if ( ! in_array('sessions', $field_list, true)) {
                $new_fields_list = $field_list;
                $new_fields_list[] = 'sessions';
                $request->set_param('_fields', implode(',', $new_fields_list));
            }

            $data = $response->get_data();

            if ( ! isset($data['sessions']) || ! is_array($data['sessions'])) {
                return $response;
            }

            // Determine which fields to apply to the sessions from the top-level request.
            $fields_to_apply_to_sessions = array_filter($field_list, function($field) {
                return 'sessions' !== $field;
            });

            // If only 'sessions' was requested (or no other applicable top-level fields), use a default set.
            if (empty($fields_to_apply_to_sessions)) {
                // FIXED: Added event_timezone to this list so JS can calculate local time correctly
                $fields_to_apply_to_sessions = array('id', 'title', 'start_date', 'end_date', 'event_url', 'event_timezone', 'all_day');
            } else {
                // Ensure event_timezone is included if start_date is included
                if(in_array('start_date', $fields_to_apply_to_sessions) && !in_array('event_timezone', $fields_to_apply_to_sessions)) {
                    $fields_to_apply_to_sessions[] = 'event_timezone';
                }
            }

            $filtered_sessions = array();
            foreach ($data['sessions'] as $session) {
                $filtered_session = array();
                foreach ($fields_to_apply_to_sessions as $field_key) {
                    // Check if the key exists in the session data array.
                    if (array_key_exists($field_key, $session)) {
                        $filtered_session[$field_key] = $session[$field_key];
                    }
                }
                $filtered_sessions[] = $filtered_session;
            }

            $data['sessions'] = $filtered_sessions;
            $response->set_data($data);
        }

        return $response;
    }

    /**
     * Filters session objects through Calendar visibility policy and prepares them for a REST response.
     *
     * @param array  $sessions The session objects.
     * @param string $context  REST request context.
     * @return array The prepared session data.
     */
    protected function prepare_sessions_for_response($sessions, $context = 'view') {
        $data = array();
        $user_id = get_current_user_id();
        foreach ($sessions as $session) {
            $session_data = (array) $session;
            if (!IARF_Cal_Database::user_can_view_event((object) $session_data, $user_id, $context)) {
                continue;
            }

            $data[] = $session_data;
        }
        return $data;
    }

    /**
     * Prepare a single event for create or update.
     *
     * @param WP_REST_Request $request Request object.
     * @return array|WP_Error The prepared item, or a WP_Error on failure.
     */
    protected function prepare_item_for_database($request, $existing_item = null, $accepted_language = null) {
        $prepared_item = array();
        $schema        = $this->get_public_item_schema();

        foreach ($schema['properties'] as $field_id => $params) {
            // Read-only fields are derived by internal code after preparation;
            // a client must never set them through the item body.
            if (!empty($params['readonly'])) {
                continue;
            }
            if (isset($request[$field_id])) {
                $prepared_item[$field_id] = $request[$field_id];
            }
        }

        $is_deadline = $this->params_indicate_deadline_category($request->get_params(), $existing_item);
        if ($is_deadline) {
            if (!isset($prepared_item['description'])) {
                $prepared_item['description'] = '';
            }
            if (empty($prepared_item['location_type'])) {
                $prepared_item['location_type'] = '';
            }
        }

        // Prioritize media IDs over URLs
        if (!empty($prepared_item['image_id'])) {
            $prepared_item['image_url'] = '';
        }
        if (!empty($prepared_item['video_id'])) {
            $prepared_item['video_url'] = '';
        }

        if (isset($prepared_item['image_position'])) {
            $prepared_item['image_position'] = $this->sanitize_image_position($prepared_item['image_position']);
        }

        if (isset($prepared_item['organisers'])) {
            $organiser_names = IARF_Cal_Database::normalize_organiser_names($prepared_item['organisers']);
            $prepared_item['organisers'] = IARF_Cal_Database::organisers_to_storage($organiser_names);
            $prepared_item['organiser_detail'] = IARF_Cal_Database::organisers_to_display($organiser_names);
        } elseif (isset($prepared_item['organiser_detail'])) {
            $organiser_names = IARF_Cal_Database::normalize_organiser_names($prepared_item['organiser_detail']);
            $prepared_item['organisers'] = IARF_Cal_Database::organisers_to_storage($organiser_names);
            $prepared_item['organiser_detail'] = IARF_Cal_Database::organisers_to_display($organiser_names);
        }

        if (isset($prepared_item['contributors'])) {
            $prepared_item['contributors'] = wp_json_encode($this->sanitize_contributors($prepared_item['contributors']));
        }
        if (isset($prepared_item['source_type'])) {
            $prepared_item['source_type'] = sanitize_key($prepared_item['source_type']);
            if (!in_array($prepared_item['source_type'], array('', 'iarf_lms', 'iarf_meeting'), true)) {
                $prepared_item['source_type'] = '';
            }
        }
        foreach (array('source_id', 'source_sub_id') as $source_id_field) {
            if (isset($prepared_item[$source_id_field])) $prepared_item[$source_id_field] = absint($prepared_item[$source_id_field]);
        }
        if (isset($prepared_item['source_revision'])) {
            $prepared_item['source_revision'] = substr(sanitize_text_field($prepared_item['source_revision']), 0, 64);
        }
        // Presence matters: an explicit null or empty value clears the language.
        $supplied_params = (array) $request->get_params();
        if (null !== $accepted_language) {
            // An internal re-create passes the value update_item() already
            // validated; it must not meet the registry a second time.
            $prepared_item['content_language'] = $accepted_language;
        } elseif (array_key_exists('content_language', $supplied_params)) {
            $content_language = iarf_cal_validate_content_language(
                $supplied_params['content_language'],
                is_object($existing_item) ? (string) ($existing_item->content_language ?? '') : ''
            );
            if (is_wp_error($content_language)) {
                return $content_language;
            }
            $prepared_item['content_language'] = $content_language;
        }

        if (isset($prepared_item['highlighted'])) {
            // Only a caller who may publish the event sets its highlight. The database layer writes the highlight
            // once the event is saved and approved, which is when the other events lose theirs.
            $highlight_group_id = isset($prepared_item['working_group_id'])
                ? (int) $prepared_item['working_group_id']
                : (is_object($existing_item) ? (int) ($existing_item->working_group_id ?? 0) : 0);
            if ($this->current_user_can_publish_event($highlight_group_id)) {
                $prepared_item['highlighted'] = (int) rest_sanitize_boolean($prepared_item['highlighted']);
            } else {
                unset($prepared_item['highlighted']);
            }
        }
        if (isset($prepared_item['login_not_required'])) {
            $prepared_item['login_not_required'] = rest_sanitize_boolean($prepared_item['login_not_required']) ? 1 : 0;
        }
        if (isset($prepared_item['online_link_pending'])) {
            $prepared_item['online_link_pending'] = rest_sanitize_boolean($prepared_item['online_link_pending']) ? 1 : 0;
        }
        if (isset($prepared_item['requires_registration'])) {
            $prepared_item['requires_registration'] = rest_sanitize_boolean($prepared_item['requires_registration']) ? 1 : 0;
        }
        // Absent from the request, the stored switch stays as it is: an older client does not know the field.
        if (isset($prepared_item['ask_attendance'])) {
            $prepared_item['ask_attendance'] = rest_sanitize_boolean($prepared_item['ask_attendance']) ? 1 : 0;
        }

        if (isset($prepared_item['all_day'])) {
            $prepared_item['all_day'] = rest_sanitize_boolean($prepared_item['all_day']) ? 1 : 0;
        }

        if (isset($prepared_item['use_override_link'])) {
            $prepared_item['use_override_link'] = rest_sanitize_boolean($prepared_item['use_override_link']) ? 1 : 0;
        }

        foreach (array('start_date', 'end_date', 'registration_deadline') as $date_field) {
            if (array_key_exists($date_field, $prepared_item) && empty($prepared_item[$date_field])) {
                $prepared_item[$date_field] = null;
            }
        }

        // Date processing with timezone.
        if (array_key_exists('start_date', $prepared_item) || array_key_exists('end_date', $prepared_item) || array_key_exists('registration_deadline', $prepared_item) || isset($prepared_item['event_timezone'])) {
            if (!empty($prepared_item['event_timezone'])) {
                $supplied_zone = iarf_canonical_iana_timezone((string) $prepared_item['event_timezone']);
                if ('' === $supplied_zone) {
                    return new WP_Error('rest_invalid_timezone', __('A valid event_timezone is required to process date fields.', 'iarf-network'), array('status' => 400));
                }
                $prepared_item['event_timezone'] = $supplied_zone;
            }
            $timezone_str = !empty($prepared_item['event_timezone'])
                ? $prepared_item['event_timezone']
                : ($existing_item->event_timezone ?? null);
            $has_date_to_process = !empty($prepared_item['start_date']) || !empty($prepared_item['end_date']) || !empty($prepared_item['registration_deadline']);

            if ($has_date_to_process) {
                if (empty($timezone_str)) {
                    $timezone_str = iarf_canonical_iana_timezone((string) $this->get_default_event_timezone());
                    $prepared_item['event_timezone'] = $timezone_str;
                }

                $timezone_str = iarf_canonical_iana_timezone((string) $timezone_str);
                if ('' === $timezone_str) {
                    return new WP_Error('rest_invalid_timezone', __('A valid event_timezone is required to process date fields.', 'iarf-network'), array('status' => 400));
                }
            }

            try {
                if ($has_date_to_process) {
                    $event_tz = new DateTimeZone($timezone_str);
                    $utc_tz   = new DateTimeZone('UTC');

                    if (!empty($prepared_item['start_date'])) {
                        $start_dt = new DateTime($prepared_item['start_date'], $event_tz);
                        $prepared_item['start_date'] = $start_dt->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                    }

                    if (array_key_exists('end_date', $prepared_item)) {
                        if (empty($prepared_item['end_date'])) {
                            if (!empty($prepared_item['start_date'])) {
                                $prepared_item['end_date'] = $prepared_item['start_date'];
                            } elseif ($existing_item && !empty($existing_item->start_date)) {
                                $prepared_item['end_date'] = $existing_item->start_date;
                            } else {
                                $prepared_item['end_date'] = null;
                            }
                        } else {
                            $end_dt = new DateTime($prepared_item['end_date'], $event_tz);
                            $prepared_item['end_date'] = $end_dt->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                        }
                    } elseif (!empty($prepared_item['start_date']) && !$existing_item) {
                        // For new events, if end_date is omitted, it defaults to start_date.
                        $prepared_item['end_date'] = $prepared_item['start_date'];
                    }

                    if (array_key_exists('registration_deadline', $prepared_item) && !empty($prepared_item['registration_deadline'])) {
                        $deadline_dt = new DateTime($prepared_item['registration_deadline'], $event_tz);
                        $prepared_item['registration_deadline'] = $deadline_dt->setTimezone($utc_tz)->format('Y-m-d H:i:s');
                    }
                }
            } catch (Exception $e) {
                return new WP_Error('rest_date_conversion_error', __('Error processing event dates: ', 'iarf-network') . $e->getMessage(), array('status' => 400));
            }
        }

        // A group admin's reminder rule travels with the row, so every occurrence the save writes carries it.
        $prepared_item = IARF_Cal_Database::group_reminder_columns_for_save(
            $prepared_item,
            $existing_item,
            isset($supplied_params['group_reminder_choice']),
            $supplied_params['group_reminder_choice'] ?? null
        );

        // Remove write-only parameters and fields handled separately.
        unset($prepared_item['tags'], $prepared_item['sessions'], $prepared_item['is_recurring'], $prepared_item['has_sessions'], $prepared_item['worship_links'], $prepared_item['worship_revision']);

        return $prepared_item;
    }

    /**
     * Get the Event's schema, conforming to JSON Schema.
     *
     * WordPress builds the arguments of create and update from this schema, so every rule here also
     * refuses a write. Responses use the same schema.
     *
     * @return array
     */
    public function get_item_schema() {
        return $this->get_public_item_schema();
    }

    /**
     * Branches for an integer that a form may leave empty: the calendar's own form sends '' for an unset id.
     *
     * @param array<string, mixed> $integer Extra rules for the integer branch, such as a minimum.
     * @return array<int, array<string, mixed>>
     */
    private static function empty_or_integer_branches(array $integer = array()) {
        return array(
            array_merge(array('type' => 'integer'), $integer),
            array('type' => 'string', 'enum' => array('')),
        );
    }

    public function get_public_item_schema() {
        if ($this->schema) {
            return $this->schema;
        }
        $this->schema = array(
            '$schema'    => 'http://json-schema.org/draft-04/schema#',
            'title'      => 'event',
            'type'       => 'object',
            'properties' => array(
                'id' => array(
                    'description' => __('Unique identifier for the event.', 'iarf-network'),
                    'type'        => 'integer',
                    'context'     => array('view', 'edit', 'embed'),
                    'readonly'    => true,
                ),
                'title' => array(
                    'description' => __('The title of the event.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit', 'embed'),
                    'arg_options' => array('sanitize_callback' => 'sanitize_text_field'),
                ),
                'description' => array(
                    'description' => __('The description of the event.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'wp_kses_post'),
                ),
                'start_date' => array(
                    'description' => __('Start date and time in the timezone specified by `event_timezone`. ISO 8601 format is recommended (e.g., "2025-12-31T14:30:00"). The API will convert and store this in UTC. Not required if `has_sessions` is true.', 'iarf-network'),
                    'type'        => 'string',
                    'pattern'     => self::LOCAL_DATE_TIME_PATTERN,
                    'context'     => array('view', 'edit'),
                ),
                'end_date' => array(
                    'description' => __('End date and time in the timezone specified by `event_timezone`. ISO 8601 format is recommended (e.g., "2025-12-31T14:30:00"). The API will convert and store this in UTC.', 'iarf-network'),
                    'type'        => 'string',
                    'pattern'     => self::LOCAL_DATE_TIME_PATTERN,
                    'context'     => array('view', 'edit'),
                ),
                'event_timezone' => array(
                    'description' => __('IANA timezone string for the event (e.g., "Europe/Amsterdam"). A list of valid timezones can be retrieved from the main calendar script configuration.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                ),
                'all_day' => array(
                    'description' => __('Whether this event has no specific time and should be displayed as date-only.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'rest_sanitize_boolean'),
                ),
                'highlighted' => array(
                    'description' => __('Whether the event is highlighted. Only one event can be highlighted at a time.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'rest_sanitize_boolean'),
                ),
                'image_id' => array('description' => __('Media library ID for the event image.', 'iarf-network'), 'anyOf' => self::empty_or_integer_branches(), 'context' => array('view', 'edit')),
                'image_url' => array('description' => __('URL for the event image (used if image_id is not set).', 'iarf-network'), 'type' => 'string', 'format' => 'uri', 'context' => array('view', 'edit')),
                'image_position' => array(
                    'description' => __('Cover image focus position for event detail pages, stored as a CSS object-position value such as "50% 35%".', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => array($this, 'sanitize_image_position')),
                ),
                'video_id' => array('description' => __('Media library ID for the event video.', 'iarf-network'), 'anyOf' => self::empty_or_integer_branches(), 'context' => array('view', 'edit')),
                'video_url' => array('description' => __('URL for the event video (used if video_id is not set).', 'iarf-network'), 'type' => 'string', 'format' => 'uri', 'context' => array('view', 'edit')),
                'video_type' => array('type' => 'string', 'context' => array('view', 'edit')),
                'working_group_id' => array('anyOf' => self::empty_or_integer_branches(), 'context' => array('view', 'edit')),
                'organiser_type' => array(
                    'description' => __('The organiser type slug configured in the calendar taxonomies.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                ),
                'organiser_detail' => array(
                    'description' => __('Comma-separated organiser names for display and legacy integrations.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                ),
                'organisers' => array(
                    'description' => __('The organiser names attached to this event.', 'iarf-network'),
                    'type'        => 'array',
                    'items'       => array('type' => 'string'),
                    'context'     => array('view', 'edit'),
                ),
                'location_type' => array(
                    'description' => __('The location type of the event.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                    'enum'        => array('physical', 'online', 'hybrid'),
                ),
                'location_detail' => array('type' => 'string', 'context' => array('view', 'edit')),
                'online_link' => array('type' => 'string', 'format' => 'uri', 'context' => array('view', 'edit')),
                'online_link_pending' => array(
                    'description' => __('Whether the online link is intentionally pending and will be added later.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'rest_sanitize_boolean'),
                ),
                'country' => array(
                    'description' => __('Full country name (e.g., "United States"). Required for physical and hybrid events.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                ),
                'read_more_link' => array('type' => 'string', 'format' => 'uri', 'context' => array('view', 'edit')),
                'course_link' => array('type' => 'string', 'format' => 'uri', 'context' => array('view', 'edit')),
                'contact_person' => array('type' => 'string', 'context' => array('view', 'edit')),
                'contact_user_id' => array('anyOf' => self::empty_or_integer_branches(), 'context' => array('view', 'edit')),
                'source_type' => array(
                    'description' => __('Owning integration for source-managed events.', 'iarf-network'),
                    'type' => 'string',
                    'enum' => array('', 'iarf_lms', 'iarf_meeting'),
                    'context' => array('view', 'edit'),
                ),
                'source_id' => array('description' => __('Owning source record ID.', 'iarf-network'), 'type' => 'integer', 'context' => array('view', 'edit')),
                'source_sub_id' => array('description' => __('Owning source child record ID.', 'iarf-network'), 'type' => 'integer', 'context' => array('view', 'edit')),
                'source_revision' => array('description' => __('Source payload revision or hash.', 'iarf-network'), 'type' => 'string', 'context' => array('view', 'edit')),
                'content_language' => array(
                    'description' => __('The language the event was written in, as a BCP 47 tag. The site default applies when omitted.', 'iarf-network'),
                    'type'        => array('string', 'null'),
                    'context'     => array('view', 'edit'),
                ),
                'contributors' => array(
                    'description' => __('Ordered public people attached to the event.', 'iarf-network'),
                    'type' => 'array',
                    'items' => array(
                        'type' => 'object',
                        'properties' => array(
                            'library_author_id' => array('type' => 'integer'),
                            'role' => array('type' => 'string'),
                            'name' => array('type' => 'string'),
                            'photo_url' => array('type' => 'string', 'format' => 'uri'),
                            'bio' => array('type' => 'string'),
                            'profile_url' => array('type' => 'string', 'format' => 'uri'),
                        ),
                    ),
                    'context' => array('view', 'edit'),
                ),
                'category_id' => array('type' => 'integer', 'context' => array('view', 'edit')),
                'tags' => array('type' => 'array', 'items' => array('type' => 'string'), 'context' => array('view', 'edit')),
                'worship_links' => array(
                    'description' => __('Published worship offerings linked to this dated event. A new finite weekly series may materialise the same set on every occurrence; an existing series accepts explicit per-date link-only updates only. Public contexts expose only eligible published links; staff edit context also exposes stale/orphan relation identities for recovery.', 'iarf-network'),
                    'type'        => 'array',
                    'context'     => array('view', 'edit', 'embed'),
                    'readonly'    => false,
                    'items'       => array(
                        'type'       => 'object',
                        'properties' => array(
                            'entity_id'          => array('type' => 'integer'),
                            'offering_id'        => array('type' => 'string'),
                            'languages'          => array('type' => 'array', 'items' => array('type' => 'string')),
                            'offering_languages' => array('type' => 'array', 'items' => array('type' => 'string')),
                            'organisation_id'    => array('type' => 'integer'),
                            'organisation_name'  => array('type' => 'string'),
                            'community_name'     => array('type' => 'string'),
                            'title'              => array('type' => 'string'),
                            'type'               => array('type' => 'string'),
                            'country'            => array('type' => 'string'),
                            'region'             => array('type' => 'string'),
                            'url'                => array('type' => 'string', 'format' => 'uri'),
                            'catalogue_url'      => array('type' => 'string', 'format' => 'uri'),
                            'community_url'      => array('type' => 'string', 'format' => 'uri'),
                            'organisation_url'   => array('type' => 'string', 'format' => 'uri'),
                            'eligible'           => array('type' => 'boolean'),
                        ),
                    ),
                ),
                'worship_revision' => array(
                    'description' => __('Staff edit-context revision of this dated occurrence\'s complete worship link state. Required when updating an event with worship_links; a stale value returns 409 before event or link writes. On a recurring series each occurrence has its own revision.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('edit'),
                    'readonly'    => true,
                ),
                'worship_series_locked' => array(
                    'description' => __('Staff edit-context only. True when a whole-series rebuild must be refused because the series retains any raw worship relation or a managed series header. Fails closed to true when the checked lookup fails.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('edit'),
                    'readonly'    => true,
                ),
                'worship_occurrence_editable' => array(
                    'description' => __('Staff edit-context only. True when the explicit recurrence_scope=occurrence patch is supported for this selected dated single row. Fails closed to false when the checked lookup fails, and is false for any trashed row.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('edit'),
                    'readonly'    => true,
                ),
                'worship_occurrence_restorable' => array(
                    'description' => __('Staff edit-context only. True when the explicit recurrence_scope=restore_occurrence operation is expected to succeed for this selected retained cancelled occurrence. It is a preflight: the restore re-reads and revalidates everything under its locks and can still refuse.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('edit'),
                    'readonly'    => true,
                ),
                'worship_series_managed' => array(
                    'description' => __('Staff edit-context only. True when a durable managed series header exists for this recurring row. A UI may use it as a compatibility fallback to worship_series_locked.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('edit'),
                    'readonly'    => true,
                ),
                'worship_series' => array(
                    'description' => __('Staff edit-context only. Bounded managed-series summary: canonical rule, normalized anchor, revision, slot counts and the ordered slot list. No event content, links or secrets are included, and it is omitted for unmanaged series.', 'iarf-network'),
                    'type'        => 'object',
                    'context'     => array('edit'),
                    'readonly'    => true,
                    'properties'  => array(
                        'recurrence_id'     => array('type' => 'string'),
                        'revision'          => array('type' => 'integer'),
                        'rule'              => array('type' => 'object'),
                        'first_start_local' => array('type' => 'string'),
                        'first_end_local'   => array('type' => 'string'),
                        'zone'              => array('type' => 'string'),
                        'occurrence_count'  => array('type' => 'integer'),
                        'cancelled_count'   => array('type' => 'integer'),
                        'latest_revision'   => array(
                            'description' => __('Latest reviewed replacement schedule, if revised. The original anchor and rule above remain immutable.', 'iarf-network'),
                            'type'        => 'object',
                            'properties'  => array(
                                'effective_from'    => array('type' => 'string'),
                                'rule'              => array('type' => 'object'),
                                'first_start_local' => array('type' => 'string'),
                                'first_end_local'   => array('type' => 'string'),
                                'zone'              => array('type' => 'string'),
                            ),
                        ),
                        'slots'             => array(
                            'description' => __('Ordered durable slots: local date, native event ID and cancellation marker only.', 'iarf-network'),
                            'type'        => 'array',
                            'items'       => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'local_date' => array('type' => 'string'),
                                    'event_id'   => array('type' => 'integer'),
                                    'cancelled'  => array('type' => 'boolean'),
                                ),
                            ),
                        ),
                    ),
                ),
                'slug' => array('type' => 'string', 'context' => array('view', 'edit', 'embed'), 'readonly' => true),
                'status' => array(
                    'description' => __('The status of the event. `trash` is only ever a response value for one retained cancelled managed occurrence in staff edit context; it is never accepted as a create or update value.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                    'enum'        => array('approved', 'pending', 'private', 'archived', 'trash'),
                ),
                'login_not_required' => array(
                    'description' => __('Whether a login is required to access online links.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'rest_sanitize_boolean'),
                ),
                'requires_registration' => array(
                    'description' => __('Whether the event requires registration.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'rest_sanitize_boolean'),
                ),
                'ask_attendance' => array(
                    'description' => __('Whether people are asked whether they are coming.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'rest_sanitize_boolean'),
                ),
                'registration_link' => array(
                    'description' => __('The URL for event registration.', 'iarf-network'),
                    'type'        => 'string',
                    'format'      => 'uri',
                    'context'     => array('view', 'edit'),
                ),
                'registration_deadline' => array(
                    'description' => __('Registration deadline in the timezone specified by `event_timezone`. ISO 8601 format is recommended (e.g., "2025-12-31T14:30:00"). The API will convert and store this in UTC.', 'iarf-network'),
                    'type'        => 'string',
                    'pattern'     => self::LOCAL_DATE_TIME_PATTERN,
                    'context'     => array('view', 'edit'),
                ),
                'use_override_link' => array(
                    'description' => __('Whether to use the override link instead of the default event details link.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'rest_sanitize_boolean'),
                ),
                'override_link' => array(
                    'description' => __('The custom URL to link to.', 'iarf-network'),
                    'type'        => 'string',
                    'format'      => 'uri',
                    'context'     => array('view', 'edit'),
                ),
                'group_reminder_choice' => array(
                    'description' => __('Schedule reminder emails for all group members. Requires working_group_id to be set. Only available to group admins.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('edit'),
                    'enum'        => array('', '60', '1440', '10080', 'all'),
                ),
                'allowed_users' => array(
                    'description' => __('Comma-separated list of user IDs allowed to view this event.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                    'arg_options' => array('sanitize_callback' => 'sanitize_text_field'),
                ),
                // --- Fields for recurring and multi-session events ---
                'parent_id' => array(
                    'description' => __('The ID of the parent event if this is a session.', 'iarf-network'),
                    'type'        => 'integer',
                    'context'     => array('view', 'edit'),
                    'readonly'    => true,
                ),
                'event_type' => array(
                    'description' => __('The type of the event.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                    'enum'        => array('single', 'parent', 'session'),
                    'readonly'    => true,
                ),
                'recurrence_id' => array(
                    'description' => __('A unique ID for a series of recurring events.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('view', 'edit'),
                    'readonly'    => true,
                ),
                'recurrence_type' => array(
                    'description' => __('How the event recurs.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('edit'),
                    'enum'        => array('weekly', 'biweekly', 'triweekly', 'monthly'),
                ),
                'recurrence_end_type' => array(
                    'description' => __('The condition for ending recurrence.', 'iarf-network'),
                    'type'        => 'string',
                    'context'     => array('edit'),
                    'enum'        => array('on_date', 'after_occurrences'),
                ),
                'recurrence_end_date' => array(
                    'description' => __('The date recurrence ends, if `recurrence_end_type` is "on_date". Format: YYYY-MM-DD.', 'iarf-network'),
                    'type'        => 'string',
                    'format'      => 'date',
                    'context'     => array('edit'),
                ),
                'recurrence_occurrences' => array(
                    'description' => __('The number of occurrences before recurrence ends, if `recurrence_end_type` is "after_occurrences".', 'iarf-network'),
                    'anyOf'       => self::empty_or_integer_branches(),
                    'context'     => array('edit'),
                ),
                'is_recurring' => array(
                    'description' => __('(Write-only) Set to true to create a recurring event. Use recurrence_* fields to define the series.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('edit'),
                ),
                'has_sessions' => array(
                    'description' => __('(Write-only) Set to true to create a multi-session event. Provide session details in the `sessions` field.', 'iarf-network'),
                    'type'        => 'boolean',
                    'context'     => array('edit'),
                ),
                'sessions' => array(
                    'description' => __('An array of session objects for a multi-session event.', 'iarf-network'),
                    'type'        => 'array',
                    'context'     => array('view', 'edit', 'embed'),
                    'items'       => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'           => array(
                                'anyOf'    => self::empty_or_integer_branches(array('minimum' => 0)),
                                'context'  => array('view', 'edit', 'embed'),
                            ),
                            'title'        => array(
                                'type'    => 'string',
                                'context' => array('view', 'edit', 'embed'),
                            ),
                            'start_date'   => array(
                                'type'    => 'string',
                                'pattern' => self::LOCAL_DATE_TIME_PATTERN,
                                'context' => array('view', 'edit', 'embed'),
                            ),
                            'end_date'     => array(
                                'type'    => 'string',
                                'pattern' => self::LOCAL_DATE_TIME_PATTERN,
                                'context' => array('view', 'edit', 'embed'),
                            ),
                            'all_day'      => array(
                                'type'    => 'boolean',
                                'context' => array('view', 'edit', 'embed'),
                            ),
                            'description'  => array(
                                'type'    => 'string',
                                'context' => array('view', 'edit'),
                            ),
                            'event_url'    => array(
                                'type'     => 'string',
                                'format'   => 'uri',
                                'context'  => array('view', 'edit', 'embed'),
                                'readonly' => true,
                            ),
                            'start_date_local' => array(
                                'type'     => 'string',
                                'pattern' => self::LOCAL_DATE_TIME_PATTERN,
                                'context'  => array('view', 'edit', 'embed'),
                                'readonly' => true,
                            ),
                            'end_date_local' => array(
                                'type'     => 'string',
                                'pattern' => self::LOCAL_DATE_TIME_PATTERN,
                                'context'  => array('view', 'edit', 'embed'),
                                'readonly' => true,
                            ),
                        ),
                    ),
                ),
            ),
        );
        return $this->schema;
    }

    /**
     * Get the query params for collections.
     *
     * @return array
     */
    public function get_collection_params() {
        $params = parent::get_collection_params();
        $params['per_page']['description'] = __('Maximum number of items to be returned in result set. Up to 500 for a worship grid request (preset=worship with only grid fields in _fields); otherwise up to 100.', 'iarf-network');
        $params['per_page']['minimum'] = 1;
        // The schema maximum is the grid maximum. validate_per_page()
        // applies 100 instead for every non-grid request, with the same
        // error core gave for that cap before this change.
        $params['per_page']['maximum'] = 500;
        $params['per_page']['default'] = 50;
        $params['per_page']['validate_callback'] = array( $this, 'validate_per_page' );
        $params['per_page']['sanitize_callback'] = array( $this, 'sanitize_per_page' );
        // No enum: any other value keeps the full answer, as it did before this parameter existed.
        $params[ IARF_Cal_Event_Summary::REQUEST_PARAM ] = array(
            'description' => __( 'Use "summary" to get only the keys a card or a carousel slide draws for each event. Any other value, or none, gives the full event.', 'iarf-network' ),
            'type'        => 'string',
        );

        // Defensively ensure 'orderby' and 'orderby.enum' exist and are arrays.
        if ( ! isset( $params['orderby'] ) || ! is_array( $params['orderby'] ) ) {
            $params['orderby'] = array();
        }
        if ( ! isset( $params['orderby']['enum'] ) || ! is_array( $params['orderby']['enum'] ) ) {
            $params['orderby']['enum'] = array();
        }

        $params['orderby']['enum'] = array_merge($params['orderby']['enum'], array('created_at', 'start_date'));

        $params['upcoming'] = array(
            'description'       => __('Limit result set to upcoming or past events. If not set, returns all. Cannot be used with start_date_after or start_date_before.', 'iarf-network'),
            'type'              => 'boolean',
            'sanitize_callback' => 'rest_sanitize_boolean',
        );
        $params['categories'] = array(
            'description'       => __('Limit result set to events with specific category IDs, comma-separated.', 'iarf-network'),
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['organisers'] = array(
            'description'       => __('Limit result set to events with specific organiser names, comma-separated.', 'iarf-network'),
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['working_group'] = array(
            'description'       => __('Limit result set to events for a specific BuddyPress working group ID.', 'iarf-network'),
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
        );
        $params['tags'] = array(
            'description'       => __('Limit result set to events with specific tag names, comma-separated.', 'iarf-network'),
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['country'] = array(
            'description'       => __('Limit result set to events in a specific country.', 'iarf-network'),
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['start_date_after'] = array(
            'description'       => __('Limit result set to events starting on or after a given date (YYYY-MM-DD).', 'iarf-network'),
            'type'              => 'string',
            'format'            => 'date',
        );
        $params['start_date_before'] = array(
            'description'       => __('Limit result set to events starting on or before a given date (YYYY-MM-DD).', 'iarf-network'),
            'type'              => 'string',
            'format'            => 'date',
        );
        $params['end_date_after'] = array(
            'description'       => __('Limit result set to events ending on or after a given date (YYYY-MM-DD), so an event that started earlier and runs into that day is included.', 'iarf-network'),
            'type'              => 'string',
            'format'            => 'date',
        );
        $params['highlighted'] = array(
            'description'       => __('Limit result set to only highlighted events.', 'iarf-network'),
            'type'              => 'boolean',
            'sanitize_callback' => 'rest_sanitize_boolean',
        );
        $params['recurrence_id'] = array(
            'description'       => __('Limit result set to events with a specific recurrence ID.', 'iarf-network'),
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['preset'] = array(
            'description' => __('Explicit presentation preset. An empty value preserves the generic Calendar API. worship requires the configured category and eligible links and lists dated single occurrences, including materialised series occurrences; general excludes the configured worship category.', 'iarf-network'),
            'type'        => 'string',
            'enum'        => array('', 'general', 'worship'),
            'default'     => '',
            'sanitize_callback' => 'sanitize_key',
        );
        $params['worship_organisation'] = array(
            'description' => __('Ultimate member ID whose eligible offering is linked to the event.', 'iarf-network'),
            'type'        => 'integer',
            'sanitize_callback' => 'absint',
            'validate_callback' => array('IARF_Cal_Worship_Query', 'validate_positive_int_arg'),
        );
        $params['worship_community'] = array(
            'description' => __('Community entity ID whose eligible offering is linked to the event.', 'iarf-network'),
            'type'        => 'integer',
            'sanitize_callback' => 'absint',
            'validate_callback' => array('IARF_Cal_Worship_Query', 'validate_positive_int_arg'),
        );
        $params['worship_offering'] = array(
            'description' => __('Stable offering ID. Requires worship_community.', 'iarf-network'),
            'type'        => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['worship_language'] = array(
            'description' => __('Two- or three-letter language code, or und for an explicitly unknown language.', 'iarf-network'),
            'type'        => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['worship_country'] = array(
            'description' => __('Two-letter ISO country code of the linked community.', 'iarf-network'),
            'type'        => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['worship_region'] = array(
            'description' => __('Region slug of the linked community.', 'iarf-network'),
            'type'        => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        $params['worship_type'] = array(
            'description' => __('Published offering type.', 'iarf-network'),
            'type'        => 'string',
            'enum'        => array('', 'live_meeting', 'live_broadcast', 'recording'),
            'default'     => '',
            'sanitize_callback' => 'sanitize_key',
        );
        $params['worship_search'] = array(
            'description' => __('Search public member, community and offering text.', 'iarf-network'),
            'type'        => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        );
        return $params;
    }
}
