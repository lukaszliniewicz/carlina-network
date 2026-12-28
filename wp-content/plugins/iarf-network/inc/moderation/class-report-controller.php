<?php
/**
 * The report routes. Any approved member may report; the list, the count and the decisions are for the people
 * IARF_Report_Handlers names. Every answer is private and never cached, refusals included. A route adds nothing about a thing
 * beyond what the service answers, so the answers do not depend on who asks about a thing that is not there.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Controller {
    private const NO_STORE     = 'private, no-store, max-age=0';
    private const ROUTE_PREFIX = '/iarf/v1/reports';

    public function register_routes(): void {
        register_rest_route( 'iarf/v1', '/reports', [
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'file' ],
                'permission_callback' => [ $this, 'can_report' ],
                'args'                => [
                    'kind'   => [ 'type' => 'string', 'required' => true, 'enum' => IARF_Report_Store::KINDS, 'description' => 'What is reported: a post or reply (activity), a private message or a member.' ],
                    'id'     => [ 'type' => 'integer', 'required' => true, 'minimum' => 1, 'description' => 'The ID of the post, reply, message or member.' ],
                    'reason' => [ 'type' => 'string', 'required' => true, 'enum' => IARF_Report_Store::REASONS, 'description' => 'danger, abuse, privacy, spam or other.' ],
                    'note'   => [ 'type' => 'string', 'default' => '', 'description' => 'A note of at least three characters for "other", at most 1000 for any reason.' ],
                ],
            ],
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'list_cases' ],
                'permission_callback' => [ $this, 'can_handle' ],
                'args'                => [
                    'state' => [ 'type' => 'string', 'default' => 'open', 'enum' => [ 'open', 'closed' ], 'description' => 'open for the cases waiting for a decision, closed for those decided.' ],
                    'page'  => [ 'type' => 'integer', 'default' => 1, 'minimum' => 1, 'description' => 'The page of twenty cases.' ],
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/reports/count', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'count_open' ],
                'permission_callback' => [ $this, 'can_handle' ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/reports/(?P<id>\d+)/decision', [
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'decide' ],
                'permission_callback' => [ $this, 'can_handle' ],
                'args'                => [
                    'latest'   => [ 'type' => 'integer', 'required' => true, 'minimum' => 1, 'description' => 'The ID of the newest report in the case as it was read. A newer one refuses the decision.' ],
                    'decision' => [ 'type' => 'string', 'required' => true, 'enum' => [ 'dismiss', 'remove' ], 'description' => 'dismiss leaves the content as it is; remove deletes it.' ],
                    'notify'   => [ 'type' => 'boolean', 'default' => true, 'description' => 'Whether the author is told of a removal.' ],
                    'message'  => [ 'type' => 'string', 'default' => '', 'description' => 'The message to the author, of 3 to 1000 characters, when a removal is announced.' ],
                ],
            ],
        ] );

        add_filter( 'rest_post_dispatch', [ $this, 'set_no_store' ], 10, 3 );
    }

    /** One funnel for filing: an approved member, whatever they report. */
    public function can_report(): bool|WP_Error {
        return iarf_rest_require_approved_user();
    }

    /** One funnel for the report page: read now, so a ban or a removed group role takes effect on the next request. */
    public function can_handle(): bool|WP_Error {
        $user_id = get_current_user_id();
        if ( $user_id <= 0 ) {
            return new WP_Error( 'rest_not_logged_in', __( 'Authentication is required.', 'iarf-network' ), [ 'status' => 401 ] );
        }
        if ( IARF_Report_Handlers::may_handle_any( $user_id ) ) return true;
        return new WP_Error( 'rest_forbidden', __( 'Only administrators and group staff can handle reports.', 'iarf-network' ), [ 'status' => 403 ] );
    }

    public function file( WP_REST_Request $request ) {
        $filed = IARF_Report_Service::file(
            get_current_user_id(),
            $request->get_param( 'kind' ),
            (int) $request->get_param( 'id' ),
            $request->get_param( 'reason' ),
            $request->get_param( 'note' )
        );
        if ( is_wp_error( $filed ) ) return $filed;
        return new WP_REST_Response( [ 'success' => true ], 201 );
    }

    public function list_cases( WP_REST_Request $request ) {
        return rest_ensure_response( IARF_Report_Cases::page(
            get_current_user_id(),
            'closed' !== $request->get_param( 'state' ),
            max( 1, (int) $request->get_param( 'page' ) )
        ) );
    }

    public function count_open() {
        $open = IARF_Report_Cases::open_count( get_current_user_id() );
        return is_wp_error( $open ) ? $open : rest_ensure_response( [ 'open' => $open ] );
    }

    public function decide( WP_REST_Request $request ) {
        $decided = IARF_Report_Service::decide(
            (int) $request->get_param( 'id' ),
            (int) $request->get_param( 'latest' ),
            get_current_user_id(),
            (string) $request->get_param( 'decision' ),
            (bool) $request->get_param( 'notify' ),
            (string) $request->get_param( 'message' )
        );
        if ( is_wp_error( $decided ) ) return $decided;
        return rest_ensure_response( $decided );
    }

    /** Every answer on the report routes carries the private, no-store header, errors and refusals included. */
    public function set_no_store( $response, $server = null, $request = null ) {
        if ( ! $request instanceof WP_REST_Request || ! str_starts_with( (string) $request->get_route(), self::ROUTE_PREFIX ) ) {
            return $response;
        }
        if ( is_wp_error( $response ) ) {
            $response = rest_convert_error_to_response( $response );
        }
        if ( $response instanceof WP_REST_Response ) {
            $response->header( 'Cache-Control', self::NO_STORE );
        }
        return $response;
    }
}
