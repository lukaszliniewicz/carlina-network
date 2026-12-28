<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * REST transport for the site administrator's side of group contacts:
 * Admin > Contacts in the app.
 *
 * Every route is for site administrators. Reading, the provider search,
 * the stewards' requests and shares, the history of writes to official
 * records and "run now" are open to their agents too. Making a group
 * official, its scopes, stewards, includes and excludes, linking or
 * proposing a group's record, deciding a steward's request, keeping what a
 * steward shared, changing a provider record and undoing a change are
 * refused to agents and API clients unless the site lets administrators'
 * agents change them (agents_site_routes). Only the provider record route
 * and an undo write a record's official fields: in the source, which every
 * group holding the record then follows. The site's switches change in the
 * app only, always (plan section 8, D8).
 */
final class IARF_Group_Contacts_Admin_Controller {
    private const SIDE_EFFECTS_READ = 'Reads the site\'s contacts switches and usage counts. No email, notification, activity post or search entry.';
    private const SIDE_EFFECTS_WRITE = 'Changes the site\'s contacts switches. No email, notification, activity post or search entry.';
    private const SIDE_EFFECTS_OFFICIAL_READ = 'Reads official groups and the sources of their records. No change, email, notification, activity post or search entry.';
    private const SIDE_EFFECTS_OFFICIAL_WRITE = 'Changes what an official group holds and marks it for a reconcile, which adds, updates or moves records to the trash in the background. No email, notification, activity post or search entry.';
    private const PRIVACY_OFFICIAL = 'Returns group names, member names, counts and the names of records the group includes or excludes, never a record\'s details.';
    private const SIDE_EFFECTS_OFFICIAL_LINK = 'Links one of the group\'s records to an official record, and writes the source\'s details over it. No email, notification, activity post or search entry.';
    private const PRIVACY_OFFICIAL_RECORD = 'Returns the record\'s id, revision and link only, never its details. A refused proposal may list likely duplicates with their names, organisations, countries and email addresses: show them only to the administrator you act for.';
    private const PRIVACY_SOURCE_RECORD = 'Returns the record\'s name, email addresses, phone numbers, web addresses, country, languages and organisation, and the groups that hold it. Show them only to the administrator you act for.';
    private const PRIVACY_HISTORY = 'Returns, for each change, the record\'s name, who made the change and the values written before and after, email addresses included. Show them only to the administrator you act for.';
    private const SOURCE_RECORD_ROUTE = '/admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/records/(?P<type>[a-z_]{1,40})/(?P<external_id>[A-Za-z0-9_-]{1,64})';
    private const REQUESTS_LIMIT = 100;
    private const LIST_LIMIT = 50;
    private const RECONCILE_BUDGET = 50;
    private const SEARCH_LIMIT = 10;
    private const GROUP_ROUTE = '/admin/contacts/groups/(?P<group_id>\d+)';

    private $service;
    private $official;
    private $sharing;

    private $records;
    private $history;

    public function __construct() {
        $this->service = new IARF_Group_Contacts_Site_Service();
        $this->official = new IARF_Group_Contacts_Official_Service();
        $this->sharing = new IARF_Group_Contacts_Sharing_Service( $this->official );
        $this->records = new IARF_Group_Contacts_Official_Records_Service();
        $this->history = new IARF_Group_Contacts_Official_History_Service();
    }

    public function register_routes(): void {
        register_rest_route( 'iarf/v1', '/admin/contacts/settings', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'get_settings' ],
                'permission_callback' => [ $this, 'can_administer' ],
                'args' => [],
                'iarf_mcp' => [
                    'summary' => 'Read whether the site offers contacts to its groups, the suppression switch and key, which groups use contacts and which are official, and the sources of official records.',
                    'side_effects' => self::SIDE_EFFECTS_READ,
                    'privacy' => 'Returns counts and group names only, never a record.',
                ],
            ],
            [
                'methods' => 'PATCH',
                'callback' => [ $this, 'update_settings' ],
                'permission_callback' => [ $this, 'can_administer' ],
                'args' => [
                    'expected_revision' => [
                        'type' => 'integer',
                        'minimum' => 0,
                        'required' => true,
                        'description' => 'The revision you last saw; 0 before the switches were first saved here.',
                    ],
                    'available' => [
                        'type' => 'boolean',
                        'required' => false,
                        'description' => 'Offer contacts to groups. Off hides every directory and keeps its data.',
                    ],
                    'suppression' => [
                        'type' => 'boolean',
                        'required' => false,
                        'description' => 'Keep erased and objecting people from being recorded again. Stays on while any group is official.',
                    ],
                    'agents_site_routes' => [
                        'type' => 'boolean',
                        'required' => false,
                        'description' => 'Let administrators\' agents and API clients also change what official groups hold.',
                    ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Change the site\'s contacts switches. Refused to agents and API clients.',
                    'concurrency' => 'Requires expected_revision from the settings you read. A stale revision answers a conflict and changes nothing.',
                    'side_effects' => self::SIDE_EFFECTS_WRITE,
                    'privacy' => 'Returns counts and group names only, never a record.',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/admin/contacts/providers', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'list_providers' ],
                'permission_callback' => [ $this, 'can_read_official' ],
                'args' => [],
                'iarf_mcp' => [
                    'summary' => 'List the sources of official records and the scopes each offers.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_READ,
                    'privacy' => 'Returns source names and scope labels only, never a record.',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/search', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'search_provider' ],
                'permission_callback' => [ $this, 'can_read_official' ],
                'args' => [
                    'provider' => [ 'type' => 'string', 'pattern' => '^[a-z0-9_]{1,40}$', 'description' => 'The source of official records to search.' ],
                    'text' => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 100, 'required' => true, 'description' => 'A name, or an email address, to look for.' ],
                    'kind' => [ 'type' => 'string', 'enum' => [ '', 'person', 'organisation' ], 'description' => 'Only people, only organisations, or both (empty).' ],
                    'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'How many records to return; 10 when not sent.' ],
                    'group_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Say for each record whether this group holds, includes or excludes it.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Search a source of official records for a record to include in or exclude from an official group.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_READ,
                    'privacy' => 'Returns each record\'s name, organisation, country and email addresses. Show them only to the administrator you act for.',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::GROUP_ROUTE . '/official', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'get_official' ],
                'permission_callback' => [ $this, 'can_read_official' ],
                'args' => self::group_args(),
                'iarf_mcp' => [
                    'summary' => 'Read whether a group is official, its source, scopes, stewards, includes and excludes, the state of its reconcile, and the conditions it must meet.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_READ,
                    'privacy' => self::PRIVACY_OFFICIAL,
                ],
            ],
            [
                'methods' => 'PUT',
                'callback' => [ $this, 'designate' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::group_args() + [
                    'expected_revision' => [
                        'type' => 'integer',
                        'minimum' => 0,
                        'required' => true,
                        'description' => 'The designation\'s revision you last saw; 0 to make the group official.',
                    ],
                    'provider' => [ 'type' => 'string', 'pattern' => '^[a-z0-9_]{1,40}$', 'required' => true, 'description' => 'The source of official records. An official group keeps its source.' ],
                    'scopes' => [
                        'type' => 'array',
                        'items' => [ 'type' => 'string' ],
                        'maxItems' => IARF_Group_Contacts_Official_Service::MAX_SCOPES,
                        'required' => true,
                        'description' => 'The ids of the source\'s scopes whose records the group holds.',
                    ],
                    'stewards' => [
                        'type' => 'array',
                        'items' => [ 'type' => 'integer' ],
                        'maxItems' => IARF_Group_Contacts_Official_Service::MAX_STEWARDS,
                        'required' => true,
                        'description' => 'User ids of the group\'s members who look after its official records.',
                    ],
                    'stewards_share_admin_only' => [
                        'type' => 'boolean',
                        'required' => false,
                        'description' => 'Let the group\'s stewards include and keep out members\' and individuals\' records themselves, without asking. Kept as it is when not sent; off for a new official group.',
                    ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Make a group official, or change its scopes and stewards, and whether its stewards may share members\' and individuals\' records. Refused to agents and API clients unless the site allows it.',
                    'concurrency' => 'Requires expected_revision from the designation you read, 0 for a group that is not official. A stale revision answers a conflict and changes nothing.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_WRITE,
                    'privacy' => self::PRIVACY_OFFICIAL,
                ],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [ $this, 'end_official' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::group_args() + [
                    'expected_revision' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'required' => true,
                        'description' => 'The designation\'s revision you last saw.',
                    ],
                ],
                'iarf_mcp' => [
                    'summary' => 'End a group\'s official status: its official records move to the trash, where managers may keep them as the group\'s own within 30 days. Refused to agents and API clients unless the site allows it.',
                    'concurrency' => 'Requires expected_revision from the designation you read. A stale revision answers a conflict and changes nothing.',
                    'side_effects' => 'Moves every official record of the group to the trash at once and removes its includes, excludes and stewards. No email, notification, activity post or search entry.',
                    'privacy' => self::PRIVACY_OFFICIAL,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::GROUP_ROUTE . '/sharing', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'add_sharing' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::group_args() + [
                    'type' => [ 'type' => 'string', 'pattern' => '^[a-z0-9_]{1,40}$', 'required' => true, 'description' => 'The record\'s type, as the source gives it.' ],
                    'external_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{1,64}$', 'required' => true, 'description' => 'The record\'s id in the source, as a string.' ],
                    'mode' => [ 'type' => 'string', 'enum' => IARF_Group_Contacts_Sharing_Service::MODES, 'required' => true, 'description' => 'include brings the record in whatever its scopes; exclude keeps it out.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Include a record in an official group, or exclude one its scopes would bring. Refused to agents and API clients unless the site allows it.',
                    'idempotency' => 'Sending the same record and mode again changes nothing; the other mode replaces the first.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_WRITE,
                    'privacy' => self::PRIVACY_OFFICIAL,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::GROUP_ROUTE . '/sharing/(?P<sharing_id>\d+)', [
            [
                'methods' => 'DELETE',
                'callback' => [ $this, 'remove_sharing' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::group_args() + [
                    'sharing_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The include or exclude to remove.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Remove an include or exclude from an official group. Refused to agents and API clients unless the site allows it.',
                    'idempotency' => 'A second removal answers contacts_sharing_not_found and changes nothing.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_WRITE,
                    'privacy' => self::PRIVACY_OFFICIAL,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::GROUP_ROUTE . '/sharing/(?P<sharing_id>\d+)/keep', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'keep_shared' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::group_args() + [
                    'sharing_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The steward\'s include to keep.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Keep a member\'s or an individual\'s record a steward included in an official group: it leaves the list waiting for review. To undo the include instead, remove it. Refused to agents and API clients unless the site allows it.',
                    'idempotency' => 'A record kept already, or not waiting for review, answers contacts_sharing_not_review and changes nothing.',
                    'side_effects' => 'Records that a site administrator reviewed the include, and removes the site administrators\' notices about it. No email, activity post or search entry.',
                    'privacy' => self::PRIVACY_OFFICIAL,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::GROUP_ROUTE . '/sharing/(?P<sharing_id>\d+)/decision', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'decide_request' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::group_args() + [
                    'sharing_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The steward\'s request to decide.' ],
                    'decision' => [ 'type' => 'string', 'enum' => array_keys( IARF_Group_Contacts_Sharing_Service::DECISIONS ), 'required' => true, 'description' => 'approve includes the record in the group; decline refuses it.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Approve or decline a steward\'s request to include a record in an official group. Refused to agents and API clients unless the site allows it.',
                    'idempotency' => 'A request already decided or withdrawn answers contacts_request_not_pending and changes nothing.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_WRITE,
                    'privacy' => self::PRIVACY_OFFICIAL,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::GROUP_ROUTE . '/records/(?P<contact_id>\d+)/link', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'link_record' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::group_args() + [
                    'contact_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The group\'s record to link.' ],
                    'type' => [ 'type' => 'string', 'pattern' => '^[a-z0-9_]{1,40}$', 'required' => true, 'description' => 'The official record\'s type, as the source gives it.' ],
                    'external_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{1,64}$', 'required' => true, 'description' => 'The official record\'s id in the source, as a string.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Link one of an official group\'s records to an official record: the source\'s details replace the record\'s, and the group includes it. Refused to agents and API clients unless the site allows it.',
                    'idempotency' => 'Linking a record already linked answers contacts_official_linked and changes nothing.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_LINK,
                    'privacy' => self::PRIVACY_OFFICIAL_RECORD,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::GROUP_ROUTE . '/records/(?P<contact_id>\d+)/propose', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'propose_record' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::group_args() + [
                    'contact_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The group\'s record to propose.' ],
                    'scope_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{1,64}$', 'required' => true, 'description' => 'One of the group\'s scopes, to file the new official record under.' ],
                    'confirm_new' => [ 'type' => 'boolean', 'description' => 'Add it even though the source may already have it. False when not sent.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Propose one of an official group\'s records to the source as a new official record, and link the record to it. Refused to agents and API clients unless the site allows it.',
                    'idempotency' => 'A record already linked answers contacts_official_linked and changes nothing. Without confirm_new, a likely duplicate answers contacts_official_duplicate with the matches and creates nothing.',
                    'side_effects' => 'Creates a record in the source of official records and links the group\'s record to it. No email, notification, activity post or search entry.',
                    'privacy' => self::PRIVACY_OFFICIAL_RECORD,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/admin/contacts/requests', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'list_requests' ],
                'permission_callback' => [ $this, 'can_read_official' ],
                'args' => [],
                'iarf_mcp' => [
                    'summary' => 'List stewards\' requests to include a record in an official group that wait for a decision, oldest first, at most 100.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_READ,
                    'privacy' => 'Returns group names, the names of the records asked for and who asked, never a record\'s details.',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/admin/contacts/shared', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'list_shared' ],
                'permission_callback' => [ $this, 'can_read_official' ],
                'args' => [
                    'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => IARF_Group_Contacts_Official_History_Service::MAX_LIMIT, 'description' => 'How many to return; 50 when not sent.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'List members\' and individuals\' records stewards included in official groups that let them, which no site administrator has reviewed yet, oldest first.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_READ,
                    'privacy' => 'Returns group names, the names of the records included and who included them, never a record\'s details.',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::SOURCE_RECORD_ROUTE, [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'get_source_record' ],
                'permission_callback' => [ $this, 'can_read_official' ],
                'args' => self::source_record_args(),
                'iarf_mcp' => [
                    'summary' => 'Read a record of a source of official records by its reference, outside any group: the fields the Network may change, its organisation and the groups that hold it.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_READ,
                    'privacy' => self::PRIVACY_SOURCE_RECORD,
                ],
            ],
            [
                'methods' => 'PATCH',
                'callback' => [ $this, 'update_source_record' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => self::source_record_args() + [
                    'expected_revision' => [ 'type' => 'integer', 'minimum' => 0, 'required' => true, 'description' => 'The record\'s revision you last read.' ],
                    'fields' => [ 'type' => 'object', 'required' => true, 'description' => 'The fields to change, 1 to 8 of display_name, emails, phones, website, web_profiles, country, languages and verified_month, each in the shape the read gives it.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Change a record of a source of official records outside any group, as a site administrator: the source is written first and every group that holds the record follows. Refused to agents and API clients unless the site allows it.',
                    'concurrency' => 'Requires expected_revision from the record you read. A stale revision answers contacts_official_conflict with current_revision and changes nothing.',
                    'side_effects' => 'Writes the record in its source, adds the change to the history of writes to official records, and marks every group that holds the record for a reconcile. No email, notification, activity post or search entry.',
                    'privacy' => self::PRIVACY_SOURCE_RECORD,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/admin/contacts/history', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'list_history' ],
                'permission_callback' => [ $this, 'can_read_official' ],
                'args' => [
                    'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => IARF_Group_Contacts_Official_History_Service::MAX_LIMIT, 'description' => 'How many changes to return; 50 when not sent.' ],
                    'before_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Only changes older than this one: next_before_id of the page before.' ],
                    'group_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Only changes made through this group.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'List the Network\'s writes to official records in the last 90 days, newest first, with the values before and after, and whether each can still be undone.',
                    'side_effects' => self::SIDE_EFFECTS_OFFICIAL_READ,
                    'privacy' => self::PRIVACY_HISTORY,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/admin/contacts/history/(?P<history_id>\d+)/undo', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'undo_history' ],
                'permission_callback' => [ $this, 'can_change_official' ],
                'args' => [
                    'history_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The change to undo.' ],
                ],
                'iarf_mcp' => [
                    'summary' => 'Undo a change to an official record: the values it replaced are written back to the source, if the record has not changed since. Refused to agents and API clients unless the site allows it.',
                    'idempotency' => 'A change undone already answers contacts_history_undone; one followed by another change answers contacts_history_changed_since. Neither changes anything.',
                    'side_effects' => 'Writes the record in its source, adds the undo to the history, and brings the group\'s record and every group that holds the record up to date. No email, notification, activity post or search entry.',
                    'privacy' => self::PRIVACY_HISTORY,
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', self::GROUP_ROUTE . '/reconcile', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'run_reconcile' ],
                'permission_callback' => [ $this, 'can_read_official' ],
                'args' => self::group_args(),
                'iarf_mcp' => [
                    'summary' => 'Bring an official group\'s records up to date now, a bounded part at once; the rest follows in the background.',
                    'idempotency' => 'Running it again does only what is still owed.',
                    'side_effects' => 'Adds, updates or moves to the trash the group\'s official records as their source says. No email, notification, activity post or search entry.',
                    'privacy' => self::PRIVACY_OFFICIAL,
                ],
            ],
        ] );
    }

    // --- Permissions -----------------------------------------------------

    /** The site's switches: site administrators; changes in the app only. */
    public function can_administer( $request ) {
        $denied = self::administrator_refusal();
        if ( null !== $denied ) return $denied;
        if ( 'GET' !== $request->get_method() && IARF_Group_Contacts_Request_Origin::is_external() ) {
            return IARF_Group_Contacts_Store::error(
                'contacts_settings_app_only',
                __( 'The contacts settings of the site can be changed in the app only, not by agents or connected apps.', 'iarf-network' ),
                403
            );
        }
        return true;
    }

    /** Reading official groups, searching a source and "run now": site administrators, their agents included. */
    public function can_read_official( $request ) {
        return self::administrator_refusal() ?? true;
    }

    /** Changing what official groups hold: site administrators; their agents only when the site allows it. */
    public function can_change_official( $request ) {
        $denied = self::administrator_refusal();
        if ( null !== $denied ) return $denied;
        if ( IARF_Group_Contacts_Request_Origin::is_external() && ! IARF_Group_Contacts_Settings::agents_site_routes() ) {
            return IARF_Group_Contacts_Store::error(
                'contacts_site_routes_app_only',
                __( 'Official groups can be changed in the app only, unless a site administrator lets agents and connected apps change them in Admin > Contacts.', 'iarf-network' ),
                403
            );
        }
        return true;
    }

    // --- The site's switches ---------------------------------------------

    public function get_settings( $request ) {
        return rest_ensure_response( $this->service->get() );
    }

    public function update_settings( $request ) {
        $body = self::body( $request );
        $revision = $body['expected_revision'] ?? $request->get_param( 'expected_revision' );
        if ( ! is_int( $revision ) || $revision < 0 ) return self::revision_refusal();
        unset( $body['expected_revision'] );
        return self::respond( $this->service->update( $revision, $body, get_current_user_id() ) );
    }

    // --- Official groups -------------------------------------------------

    public function list_providers( $request ) {
        return rest_ensure_response( $this->official->providers() );
    }

    public function search_provider( $request ) {
        $body = self::body( $request );
        $text = $body['text'] ?? $request->get_param( 'text' );
        $kind = $body['kind'] ?? $request->get_param( 'kind' ) ?? '';
        $limit = $body['limit'] ?? $request->get_param( 'limit' ) ?? self::SEARCH_LIMIT;
        $group_id = $body['group_id'] ?? $request->get_param( 'group_id' ) ?? 0;
        if ( ! is_string( $text ) ) return IARF_Group_Contacts_Store::invalid_param( 'text', __( 'Search with 2 to 100 characters.', 'iarf-network' ) );
        if ( ! is_string( $kind ) ) return IARF_Group_Contacts_Store::invalid_param( 'kind', __( 'Choose people, organisations, or both.', 'iarf-network' ) );
        if ( ! is_int( $limit ) ) return IARF_Group_Contacts_Store::invalid_param( 'limit', __( 'Ask for 1 to 20 results.', 'iarf-network' ) );
        if ( ! is_int( $group_id ) || $group_id < 0 ) return IARF_Group_Contacts_Store::invalid_param( 'group_id', __( 'Name the group by its id.', 'iarf-network' ) );
        return self::respond( $this->sharing->search( (string) self::route_segment( $request, 'provider' ), $text, $kind, $limit, $group_id, self::actor() ) );
    }

    public function get_official( $request ) {
        return self::respond( $this->official->view( (int) self::route_segment( $request, 'group_id' ) ) );
    }

    public function designate( $request ) {
        $body = self::body( $request );
        $revision = $body['expected_revision'] ?? $request->get_param( 'expected_revision' );
        if ( ! is_int( $revision ) || $revision < 0 ) return self::revision_refusal();
        $provider = $body['provider'] ?? $request->get_param( 'provider' );
        $scopes = $body['scopes'] ?? $request->get_param( 'scopes' ) ?? [];
        $stewards = $body['stewards'] ?? $request->get_param( 'stewards' ) ?? [];
        if ( ! is_array( $scopes ) ) return IARF_Group_Contacts_Store::invalid( 'scopes', __( 'Send the scopes as a list of ids.', 'iarf-network' ) );
        if ( ! is_array( $stewards ) ) return IARF_Group_Contacts_Store::invalid( 'stewards', __( 'Send the stewards as a list of user ids.', 'iarf-network' ) );
        // A boolean, or not sent to keep it as it is. Over REST the route's
        // boolean arg runs first: WordPress turns "true", "1", 1, "false",
        // "0" and 0 into booleans and refuses anything else, null included,
        // with rest_invalid_param. Only a direct call, as in the tests,
        // reaches this check with another value, null included.
        $sent = array_key_exists( 'stewards_share_admin_only', $body );
        $share = $sent ? $body['stewards_share_admin_only'] : $request->get_param( 'stewards_share_admin_only' );
        if ( ( $sent || null !== $share ) && ! is_bool( $share ) ) {
            return IARF_Group_Contacts_Store::invalid( 'stewards_share_admin_only', __( 'Say whether stewards may share members\' and individuals\' records, as true or false.', 'iarf-network' ) );
        }
        return self::respond( $this->official->designate(
            (int) self::route_segment( $request, 'group_id' ),
            $revision,
            is_string( $provider ) ? $provider : '',
            $scopes,
            $stewards,
            get_current_user_id(),
            $share
        ) );
    }

    public function end_official( $request ) {
        $body = self::body( $request );
        $revision = $body['expected_revision'] ?? $request->get_param( 'expected_revision' );
        if ( ! is_int( $revision ) || $revision < 1 ) return self::revision_refusal();
        return self::respond( $this->official->end( (int) self::route_segment( $request, 'group_id' ), $revision, get_current_user_id() ) );
    }

    public function add_sharing( $request ) {
        $body = self::body( $request );
        $type = $body['type'] ?? $request->get_param( 'type' );
        $external_id = $body['external_id'] ?? $request->get_param( 'external_id' );
        $mode = $body['mode'] ?? $request->get_param( 'mode' );
        return self::respond( $this->sharing->add(
            (int) self::route_segment( $request, 'group_id' ),
            is_string( $type ) ? $type : '',
            is_string( $external_id ) ? $external_id : '',
            is_string( $mode ) ? $mode : '',
            get_current_user_id()
        ) );
    }

    public function remove_sharing( $request ) {
        return self::respond( $this->sharing->remove( (int) self::route_segment( $request, 'group_id' ), (int) self::route_segment( $request, 'sharing_id' ), get_current_user_id() ) );
    }

    public function decide_request( $request ) {
        $body = self::body( $request );
        $decision = $body['decision'] ?? $request->get_param( 'decision' );
        return self::respond( $this->sharing->decide( (int) self::route_segment( $request, 'group_id' ), (int) self::route_segment( $request, 'sharing_id' ), is_string( $decision ) ? $decision : '', get_current_user_id() ) );
    }

    public function list_requests( $request ) {
        return rest_ensure_response( $this->official->requests( self::REQUESTS_LIMIT ) );
    }

    public function list_shared( $request ) {
        $limit = self::limit( $request );
        if ( is_wp_error( $limit ) ) return $limit;
        return rest_ensure_response( [ 'items' => $this->official->shared( $limit ) ] );
    }

    public function keep_shared( $request ) {
        return self::respond( $this->sharing->keep( (int) self::route_segment( $request, 'group_id' ), (int) self::route_segment( $request, 'sharing_id' ), get_current_user_id() ) );
    }

    public function get_source_record( $request ) {
        return self::respond( $this->records->source_record( (string) self::route_segment( $request, 'provider' ), (string) self::route_segment( $request, 'type' ), (string) self::route_segment( $request, 'external_id' ), get_current_user_id() ) );
    }

    public function update_source_record( $request ) {
        $body = self::body( $request );
        $revision = $body['expected_revision'] ?? $request->get_param( 'expected_revision' );
        if ( ! is_int( $revision ) || $revision < 0 ) return self::revision_refusal();
        $fields = array_key_exists( 'fields', $body ) ? $body['fields'] : $request->get_param( 'fields' );
        $refusal = IARF_Group_Contacts_Official_Records_Service::fields_refusal( $fields );
        if ( null !== $refusal ) return $refusal;
        return self::respond( $this->records->update_source_record(
            (string) self::route_segment( $request, 'provider' ),
            (string) self::route_segment( $request, 'type' ),
            (string) self::route_segment( $request, 'external_id' ),
            $revision,
            $fields,
            get_current_user_id()
        ) );
    }

    public function list_history( $request ) {
        $limit = self::limit( $request );
        if ( is_wp_error( $limit ) ) return $limit;
        $before_id = $request->get_param( 'before_id' );
        $group_id = $request->get_param( 'group_id' );
        foreach ( [ 'before_id' => $before_id, 'group_id' => $group_id ] as $name => $value ) {
            if ( null !== $value && ( ! self::is_whole( $value ) || (int) $value < 1 ) ) {
                return 'group_id' === $name
                    ? IARF_Group_Contacts_Store::invalid_param( 'group_id', __( 'Name the group by its id.', 'iarf-network' ) )
                    : IARF_Group_Contacts_Store::invalid_param( 'before_id', __( 'Give the id of a change, as a whole number.', 'iarf-network' ) );
            }
        }
        return self::respond( $this->history->page( $limit, null === $before_id ? null : (int) $before_id, null === $group_id ? null : (int) $group_id ) );
    }

    public function undo_history( $request ) {
        return self::respond( $this->history->undo( (int) self::route_segment( $request, 'history_id' ), get_current_user_id() ) );
    }

    public function link_record( $request ) {
        $body = self::body( $request );
        $type = $body['type'] ?? $request->get_param( 'type' );
        $external_id = $body['external_id'] ?? $request->get_param( 'external_id' );
        $group_id = (int) self::route_segment( $request, 'group_id' );
        $contact_id = (int) self::route_segment( $request, 'contact_id' );
        $linked = $this->records->link( $group_id, $contact_id, [ 'type' => is_string( $type ) ? $type : '', 'id' => is_string( $external_id ) ? $external_id : '' ], self::actor() );
        if ( is_wp_error( $linked ) ) return $linked;
        return rest_ensure_response( IARF_Group_Contacts_Official_Records_Service::summary( $group_id, $contact_id ) );
    }

    public function propose_record( $request ) {
        $body = self::body( $request );
        $scope_id = $body['scope_id'] ?? $request->get_param( 'scope_id' );
        $confirm_new = $body['confirm_new'] ?? $request->get_param( 'confirm_new' ) ?? false;
        $group_id = (int) self::route_segment( $request, 'group_id' );
        $contact_id = (int) self::route_segment( $request, 'contact_id' );
        $proposed = $this->records->propose( $group_id, $contact_id, is_string( $scope_id ) ? $scope_id : '', true === filter_var( $confirm_new, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ), self::actor() );
        if ( is_wp_error( $proposed ) ) return $proposed;
        return rest_ensure_response( IARF_Group_Contacts_Official_Records_Service::summary( $group_id, $contact_id ) );
    }

    public function run_reconcile( $request ) {
        $group_id = (int) self::route_segment( $request, 'group_id' );
        $view = $this->official->view( $group_id );
        if ( is_wp_error( $view ) ) return $view;
        if ( null === $view['official'] ) return IARF_Group_Contacts_Official_Service::not_official();
        $result = IARF_Group_Contacts_Reconcile::run_group( $group_id, self::RECONCILE_BUDGET );
        // What this pass leaves stays owed; cron takes it up.
        if ( $result['remaining'] ) IARF_Group_Contacts_Reconcile::schedule( 30 );
        return self::respond( [ 'result' => $result, 'view' => $this->official->view( $group_id ) ] );
    }

    // --- Internals -------------------------------------------------------

    private static function administrator_refusal(): ?WP_Error {
        if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) return null;
        return IARF_Group_Contacts_Store::error(
            'contacts_admin_forbidden',
            __( 'Only site administrators can see or change the contacts settings of the site.', 'iarf-network' ),
            is_user_logged_in() ? 403 : 401
        );
    }

    /** @return array{role:string,user_id:int} The site administrator making the request, as a provider's actor. */
    private static function actor(): array {
        return [ 'role' => 'site_admin', 'user_id' => get_current_user_id() ];
    }

    private static function revision_refusal(): WP_Error {
        return IARF_Group_Contacts_Store::invalid(
            'expected_revision',
            __( 'Send the revision you last saw, so that nothing is overwritten by accident.', 'iarf-network' )
        );
    }

    /** @return array<string,mixed> */
    private static function body( $request ): array {
        $body = $request->get_json_params();
        return is_array( $body ) ? $body : [];
    }

    /**
     * A segment of the path, which names the group or record a route acts on.
     * WordPress reads a body or query value of the same name first, so only
     * the path is used here.
     *
     * @return mixed The segment, or null when the path has none of that name.
     */
    private static function route_segment( $request, string $name ) {
        return $request->get_url_params()[ $name ] ?? null;
    }

    private static function respond( $result ) {
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /** @return int|WP_Error The page size asked for, 50 when not sent. */
    private static function limit( $request ): int|WP_Error {
        $limit = $request->get_param( 'limit' ) ?? self::LIST_LIMIT;
        if ( ! self::is_whole( $limit ) || (int) $limit < 1 || (int) $limit > IARF_Group_Contacts_Official_History_Service::MAX_LIMIT ) {
            return IARF_Group_Contacts_Store::invalid_param( 'limit', __( 'Ask for 1 to 100 items.', 'iarf-network' ) );
        }
        return (int) $limit;
    }

    /** A whole number, as JSON or a query string sends one. */
    private static function is_whole( $value ): bool {
        return is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) );
    }

    /** @return array<string,array<string,mixed>> */
    private static function source_record_args(): array {
        return [
            'provider' => [ 'type' => 'string', 'pattern' => '^[a-z0-9_]{1,40}$', 'description' => 'The source of official records.' ],
            'type' => [ 'type' => 'string', 'pattern' => '^[a-z_]{1,40}$', 'description' => 'The record\'s type, as the source gives it.' ],
            'external_id' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,64}$', 'description' => 'The record\'s id in the source, as a string.' ],
        ];
    }

    /** @return array<string,array<string,mixed>> */
    private static function group_args(): array {
        return [
            'group_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The group.' ],
        ];
    }
}
