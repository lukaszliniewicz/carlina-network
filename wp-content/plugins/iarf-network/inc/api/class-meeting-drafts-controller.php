<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/services/class-meeting-reminder-service.php';
require_once dirname( __DIR__ ) . '/services/class-meeting-draft-contract.php';

/** REST transport for private, group-scoped meeting drafts and publication. */
final class IARF_Meeting_Drafts_Controller {
    private const FORBIDDEN_CODE = 'meeting_draft_forbidden';
    private static function forbidden_message(): string {
        return __( 'Only group admins and moderators can manage meeting drafts.', 'iarf-network' );
    }
    private const INVALID_CODE = 'meeting_draft_invalid';

    private $draft_service;
    private $publication_service;

    public function __construct( IARF_Meeting_Draft_Service $draft_service, IARF_Meeting_Draft_Publication_Service $publication_service ) {
        $this->draft_service = $draft_service;
        $this->publication_service = $publication_service;
    }

    public function register_routes() {
        add_filter( 'rest_post_dispatch', [ $this, 'set_no_store_headers' ], 10, 3 );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/meeting-drafts', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'page_drafts' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => self::route_args( [
                    'page' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ],
                ] ),
            ],
            [
                'methods' => 'POST',
                'callback' => [ $this, 'create_draft' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => self::route_args( self::write_properties() ),
            ],
        ] );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [ $this, 'get_draft' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods' => 'PATCH',
                'callback' => [ $this, 'update_draft' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => self::route_args( self::write_properties() + [
                    'expected_revision' => [ 'type' => 'integer', 'required' => true, 'minimum' => 1 ],
                ] ),
            ],
            [
                'methods' => 'DELETE',
                'callback' => [ $this, 'delete_draft' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args' => self::route_args( [
                    'expected_revision' => [ 'type' => 'integer', 'required' => true, 'minimum' => 1 ],
                ] ),
            ],
        ] );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/documents', [
            'methods' => 'POST',
            'callback' => [ $this, 'create_document' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'iarf_mcp' => [
                'summary' => 'Create and attach a Google Doc to a saved private meeting draft.',
                'semantics' => 'explicit-provider-create',
                'side_effects' => 'Creates one Google Doc in the chosen configured group folder and attaches the original to the draft. Folder permissions are inherited; the meeting is not published and no public permission is added.',
                'idempotency' => 'Required stable key. After a lost reply, retry the exact same key and request. Never change keys to bypass an unknown provider outcome.',
                'concurrency' => 'Requires expected_revision from the saved draft. Read back the returned draft revision.',
                'privacy' => 'Group managers only. People with access to the Drive folder can see the document before publication.',
                'response_contract' => 'Returns document {id,name,webViewLink,kind} and the current draft.',
            ],
            'args' => self::route_args( [
                'expected_revision' => [ 'type' => 'integer', 'required' => true, 'minimum' => 1 ],
                'title' => [ 'type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 200 ],
                'kind' => [ 'type' => 'string', 'required' => true, 'enum' => [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ] ],
                'idempotency_key' => [ 'type' => 'string', 'required' => true, 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'minLength' => 16, 'maxLength' => 128 ],
            ] ),
        ] );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publication-preview', [
            'methods' => 'POST',
            'callback' => [ $this, 'preview_publication' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args' => self::route_args( [
                'expected_revision' => [ 'type' => 'integer', 'required' => true, 'minimum' => 1 ],
            ] ),
        ] );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publish', [
            'methods' => 'POST',
            'callback' => [ $this, 'publish_draft' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args' => self::route_args( [
                'expected_revision' => [ 'type' => 'integer', 'required' => true, 'minimum' => 1 ],
                'preview_hash' => [ 'type' => 'string', 'required' => true, 'pattern' => '^[A-Fa-f0-9]{64}$' ],
                'idempotency_key' => [ 'type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 128 ],
            ] ),
        ] );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publication', [
            'methods' => 'GET',
            'callback' => [ $this, 'get_publication' ],
            'permission_callback' => [ $this, 'can_manage' ],
        ] );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publication/retry', [
            'methods' => 'POST',
            'callback' => [ $this, 'retry_publication' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args' => self::route_args( [
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
                'idempotency_key' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 128 ],
            ] ),
        ] );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publication/resolve', [
            'methods' => 'POST',
            'callback' => [ $this, 'resolve_publication' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args' => self::route_args( [
                'action' => [ 'type' => 'string', 'required' => true, 'enum' => [ 'resume', 'abandon' ] ],
            ] ),
        ] );
    }

    /**
     * Native REST and MCP schema for the complete partial-draft payload.
     * Values remain unmodified here; the draft contract is authoritative.
     */
    public static function write_properties() {
        return [
            'title' => [ 'type' => 'string' ],
            'description' => [ 'type' => 'string' ],
            'announcement' => [ 'type' => 'string', 'maxLength' => 5000 ],
            'type_id' => [ 'type' => 'integer', 'minimum' => 0 ],
            'start_at' => [ 'type' => [ 'string', 'null' ] ],
            'timezone' => [ 'type' => 'string' ],
            'duration_minutes' => [ 'type' => 'integer', 'minimum' => 1 ],
            'storage_provider' => [ 'type' => 'string', 'enum' => [ 'gdrive', 'local' ] ],
            'gdrive_parent_id' => [ 'type' => 'string' ],
            'create_agenda' => [ 'type' => 'boolean' ],
            'generate_zoom' => [ 'type' => 'boolean' ],
            'zoom_join_url' => [ 'type' => 'string' ],
            'zoom_passcode' => [ 'type' => 'string' ],
            'export_to_calendar' => [ 'type' => 'boolean' ],
            'calendar_category_id' => [ 'type' => 'integer', 'minimum' => 0 ],
            'calendar_audience' => [ 'type' => 'string', 'enum' => [ 'network_members', 'public' ] ],
            'share_zoom_with_calendar' => [ 'type' => 'boolean' ],
            'notify_all' => [ 'type' => 'boolean' ],
            'publish_activity' => [ 'type' => 'boolean' ],
            'send_notifications' => [ 'type' => 'boolean' ],
            'send_email_notifications' => [ 'type' => 'boolean' ],
            'notification_subject' => [ 'type' => 'string', 'maxLength' => 160 ],
            'schedule_mode' => [ 'type' => 'string', 'enum' => [ 'undecided', 'date', 'poll' ] ],
            'participant_user_ids' => [
                'type' => 'array',
                'items' => [ 'type' => 'integer', 'minimum' => 1 ],
            ],
            'notification_audience' => [ 'type' => 'string', 'enum' => [ 'group', 'selected' ] ],
            'reminders' => IARF_Meeting_Reminder_Service::schema(),
            'poll' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => [ 'type' => 'string' ],
                    'description' => [ 'type' => 'string' ],
                    'poll_options' => [
                        'type' => 'array',
                        'items' => [
                            'oneOf' => [
                                [ 'type' => 'string' ],
                                [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'properties' => [
                                        'value' => [ 'type' => 'string' ],
                                        'label' => [ 'type' => 'string' ],
                                        'start_at' => [ 'type' => 'string' ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'settings' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'require_login' => [ 'type' => 'boolean' ],
                            'allow_vote_editing' => [ 'type' => 'boolean' ],
                            'timezone' => [ 'type' => 'string' ],
                            'duration_minutes' => [ 'type' => 'integer', 'minimum' => 1 ],
                        ],
                    ],
                ],
            ],
            'artifacts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'kind' => [ 'type' => 'string', 'enum' => [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ] ],
                        'title' => [ 'type' => 'string' ],
                        'provider' => [ 'type' => 'string', 'enum' => [ 'gdrive', 'external' ] ],
                        'origin' => [ 'type' => 'string' ],
                        'shared_with_calendar' => [ 'type' => 'boolean' ],
                        'create_google_file' => [ 'type' => 'boolean' ],
                        'google_type' => [ 'type' => 'string', 'enum' => [ 'doc', 'document', 'sheet', 'spreadsheet' ] ],
                        'gdrive_file_id' => [ 'type' => 'string' ],
                        'link_existing' => [ 'type' => 'boolean' ],
                        'create_shortcut' => [ 'type' => 'boolean' ],
                        'url' => [ 'type' => 'string' ],
                    ],
                ],
            ],
            'repeat' => [
                'type' => [ 'object', 'null' ],
                'description' => 'Further dates for the same meeting. Each becomes a meeting of its own once the first is published; only the first is announced. Null for a meeting that takes place once.',
                'additionalProperties' => false,
                'properties' => [
                    'rhythm' => [ 'type' => 'string', 'enum' => IARF_Meeting_Draft_Contract::RHYTHMS ],
                    'also_at' => [ 'type' => 'array', 'maxItems' => IARF_Meeting_Draft_Contract::MOST_FURTHER_DATES, 'items' => [ 'type' => 'string' ] ],
                ],
            ],
        ];
    }

    /** Accept raw route values so manual validation preserves this controller's error envelope. */
    public static function accept_route_arg( $value, $request, $param ) {
        return true;
    }

    private static function route_args( array $properties ) {
        foreach ( $properties as &$property ) {
            $property['required'] = $property['required'] ?? false;
            $property['validate_callback'] = [ __CLASS__, 'accept_route_arg' ];
        }
        unset( $property );
        return $properties;
    }

    public function can_manage( $request ) {
        $group_id = (int) $request['id'];
        $user_id = get_current_user_id();
        if (
            ! is_user_logged_in()
            || $user_id <= 0
            || $group_id <= 0
            || ! function_exists( 'iarf_meetings_user_can_manage_group' )
            || ! iarf_meetings_user_can_manage_group( $user_id, $group_id )
        ) {
            return new WP_Error( self::FORBIDDEN_CODE, self::forbidden_message(), [ 'status' => 403 ] );
        }
        return true;
    }

    public function page_drafts( $request ) {
        $query = $request->get_query_params();
        if ( ! is_array( $query ) ) return $this->invalid_response( '/' );

        $page = $this->query_integer( $query['page'] ?? 1, 1, null );
        if ( null === $page ) return $this->invalid_response( '/page' );
        $per_page = $this->query_integer( $query['per_page'] ?? 25, 1, 100 );
        if ( null === $per_page ) return $this->invalid_response( '/per_page' );

        return $this->response(
            $this->draft_service->page( (int) $request['id'], [ 'page' => $page, 'per_page' => $per_page ] ),
            200
        );
    }

    public function create_draft( $request ) {
        $params = $this->json_body( $request );
        if ( is_wp_error( $params ) ) return $this->error_response( $params );
        return $this->response( $this->draft_service->create( (int) $request['id'], $params ), 201 );
    }

    public function get_draft( $request ) {
        return $this->response(
            $this->draft_service->get( (int) $request['id'], (int) $request['draft_id'] ),
            200
        );
    }

    public function update_draft( $request ) {
        $params = $this->json_body( $request );
        if ( is_wp_error( $params ) ) return $this->error_response( $params );
        if ( ! $this->is_positive_integer( $params['expected_revision'] ?? null ) ) {
            return $this->invalid_response( '/expected_revision' );
        }
        return $this->response(
            $this->draft_service->update( (int) $request['id'], (int) $request['draft_id'], $params ),
            200
        );
    }

    public function delete_draft( $request ) {
        $params = $this->json_body( $request );
        if ( is_wp_error( $params ) ) return $this->error_response( $params );
        if ( ! $this->is_positive_integer( $params['expected_revision'] ?? null ) ) {
            return $this->invalid_response( '/expected_revision' );
        }
        return $this->response(
            $this->draft_service->delete( (int) $request['id'], (int) $request['draft_id'], $params['expected_revision'] ),
            200
        );
    }

    public function create_document( $request ) {
        $params = $this->json_body( $request );
        if ( is_wp_error( $params ) ) return $this->error_response( $params );
        if ( ! $this->is_positive_integer( $params['expected_revision'] ?? null ) ) return $this->invalid_response( '/expected_revision' );
        require_once dirname( __DIR__ ) . '/services/class-meeting-draft-document-service.php';
        $key = IARF_Request_Idempotency_Store::key_from_request( $request, $params );
        if ( is_wp_error( $key ) ) return $this->error_response( $key );
        if ( '' === $key ) return $this->invalid_response( '/idempotency_key' );
        $params['idempotency_key'] = $key;
        return $this->response( ( new IARF_Meeting_Draft_Document_Service() )->create( (int) $request['id'], (int) $request['draft_id'], $params ), 201 );
    }

    public function preview_publication( $request ) {
        $params = $this->json_body( $request );
        if ( is_wp_error( $params ) ) return $this->error_response( $params );
        if ( ! $this->is_positive_integer( $params['expected_revision'] ?? null ) ) {
            return $this->invalid_response( '/expected_revision' );
        }
        return $this->response(
            $this->publication_service->preview( (int) $request['id'], (int) $request['draft_id'], $params['expected_revision'] ),
            200
        );
    }

    public function publish_draft( $request ) {
        $params = $this->json_body( $request );
        if ( is_wp_error( $params ) ) return $this->error_response( $params );
        if ( ! $this->is_positive_integer( $params['expected_revision'] ?? null ) ) {
            return $this->invalid_response( '/expected_revision' );
        }
        if ( ! is_string( $params['preview_hash'] ?? null ) || ! preg_match( '/^[A-Fa-f0-9]{64}$/D', $params['preview_hash'] ) ) {
            return $this->invalid_response( '/preview_hash' );
        }
        if ( ! $this->is_idempotency_key( $params['idempotency_key'] ?? null, false ) ) {
            return $this->invalid_response( '/idempotency_key' );
        }

        $result = $this->publication_service->publish( (int) $request['id'], (int) $request['draft_id'], $params );
        return $this->publication_response( $result, (int) $request['id'], (int) $request['draft_id'] );
    }

    public function get_publication( $request ) {
        return $this->response(
            $this->publication_service->get_status( (int) $request['id'], (int) $request['draft_id'] ),
            200
        );
    }

    public function retry_publication( $request ) {
        $params = $this->json_body( $request );
        if ( is_wp_error( $params ) ) return $this->error_response( $params );
        if ( array_key_exists( 'expected_revision', $params ) && ! $this->is_positive_integer( $params['expected_revision'] ) ) {
            return $this->invalid_response( '/expected_revision' );
        }
        if ( array_key_exists( 'idempotency_key', $params ) && ! $this->is_idempotency_key( $params['idempotency_key'], true ) ) {
            return $this->invalid_response( '/idempotency_key' );
        }

        $result = $this->publication_service->retry( (int) $request['id'], (int) $request['draft_id'], $params );
        return $this->publication_response( $result, (int) $request['id'], (int) $request['draft_id'] );
    }

    public function resolve_publication( $request ) {
        $params = $this->json_body( $request );
        if ( is_wp_error( $params ) ) return $this->error_response( $params );
        if ( ! in_array( $params['action'] ?? null, [ 'resume', 'abandon' ], true ) ) return $this->invalid_response( '/action' );

        $result = $this->publication_service->resolve( (int) $request['id'], (int) $request['draft_id'], $params['action'] );
        return $this->publication_response( $result, (int) $request['id'], (int) $request['draft_id'] );
    }

    /** Apply private no-store headers to every response on the draft routes, including permission errors. */
    public function set_no_store_headers( $response, $server, $request ) {
        if ( ! $this->is_draft_request( $request ) ) return $response;
        if ( is_wp_error( $response ) ) return $this->error_response( $response );
        if ( $response instanceof WP_REST_Response ) return $this->no_store( $response );
        return $response;
    }

    private function json_body( $request ) {
        $params = $request->get_json_params();
        if ( is_wp_error( $params ) ) return $this->invalid_error( '/' );
        if ( null === $params ) {
            $raw_body = method_exists( $request, 'get_body' ) ? $request->get_body() : '';
            if ( '' !== $raw_body ) return $this->invalid_error( '/' );
            $params = [];
        }
        if ( ! is_array( $params ) ) return $this->invalid_error( '/' );

        unset( $params['group_id'], $params['draft_id'], $params['id'], $params['context'] );
        return $params;
    }

    private function query_integer( $value, $minimum, $maximum ) {
        if ( is_int( $value ) ) {
            $parsed = $value;
        } elseif ( is_string( $value ) && preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
            $parsed = filter_var( $value, FILTER_VALIDATE_INT );
            if ( false === $parsed ) return null;
        } else {
            return null;
        }
        if ( $parsed < $minimum || ( null !== $maximum && $parsed > $maximum ) ) return null;
        return $parsed;
    }

    private function is_positive_integer( $value ) {
        return is_int( $value ) && $value > 0;
    }

    private function is_idempotency_key( $value, $optional ) {
        if ( $optional && null === $value ) return true;
        return is_string( $value ) && '' !== $value && strlen( $value ) <= 128;
    }

    private function publication_response( $result, $group_id, $draft_id ) {
        if ( is_wp_error( $result ) ) return $this->error_response( $result );

        if ( $result instanceof WP_REST_Response ) {
            $data = $result->get_data();
        } else {
            $data = $result;
        }
        if ( is_object( $data ) ) $data = (array) $data;
        if ( is_array( $data ) ) $data['status_url'] = $this->status_url( $group_id, $draft_id );

        $settled = is_array( $data ) && in_array( $data['state'] ?? null, [ 'completed', 'abandoned' ], true );
        $response = $this->response( $data, $settled ? 200 : 202 );
        if ( ! $settled ) $response->header( 'Retry-After', '2' );
        return $response;
    }

    private function status_url( $group_id, $draft_id ) {
        $route = 'iarf/v1/groups/' . (int) $group_id . '/meeting-drafts/' . (int) $draft_id . '/publication';
        return function_exists( 'rest_url' ) ? rest_url( $route ) : '/' . $route;
    }

    private function is_draft_request( $request ) {
        if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) return false;
        return 1 === preg_match( '#^/iarf/v1/groups/[0-9]+/meeting-drafts(?:/|$)#', $request->get_route() );
    }

    private function invalid_response( $path ) {
        return $this->error_response( $this->invalid_error( $path ) );
    }

    private function invalid_error( $path ) {
        return new WP_Error( self::INVALID_CODE, __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400, 'path' => $path ] );
    }

    private function error_response( $error ) {
        $code = $error->get_error_code();
        $data = $error->get_error_data();
        $data = is_array( $data ) ? $data : [];
        $status = isset( $data['status'] ) && is_numeric( $data['status'] ) ? (int) $data['status'] : 500;
        $body = [
            'code' => $code,
            'message' => $error->get_error_message(),
            'data' => $data,
        ];
        return $this->response( $body, $status );
    }

    private function response( $data, $status ) {
        if ( is_wp_error( $data ) ) return $this->error_response( $data );
        return $this->no_store( new WP_REST_Response( $data, $status ) );
    }

    private function no_store( $response ) {
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        $response->header( 'Pragma', 'no-cache' );
        return $response;
    }
}
