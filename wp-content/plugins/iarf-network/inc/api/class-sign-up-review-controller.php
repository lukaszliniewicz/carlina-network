<?php
/**
 * The sign-ups a reviewer may act on, and the administrator's list of reviewers. Every route for a reviewer goes through
 * awaiting(), reading included, so an account that is not waiting answers as if it did not exist. Every answer is private and
 * never cached, refusals included.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Sign_Up_Review_Controller {
    private const PER_PAGE    = 20;
    private const NO_STORE    = 'private, no-store, max-age=0';
    private const LIST_ROUTE  = '/iarf/v1/sign-ups';
    private const ADMIN_ROUTE = '/iarf/v1/admin/sign-up-reviewers';

    public function register_routes(): void {
        register_rest_route( 'iarf/v1', '/sign-ups', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'list_people' ],
                'permission_callback' => [ $this, 'can_review' ],
                'args'                => [
                    'page' => [ 'type' => 'integer', 'default' => 1, 'minimum' => 1, 'description' => 'The page of twenty people, the longest wait first.' ],
                ],
                'iarf_mcp'            => [
                    'summary'      => 'List the sign-ups waiting for approval that the signed-in reviewer may act on, the longest wait first, twenty a page. Reviewers and administrators only.',
                    'side_effects' => 'none',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/sign-ups/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_person' ],
                'permission_callback' => [ $this, 'can_review' ],
                'iarf_mcp'            => [
                    'summary'      => 'Read one sign-up waiting for approval: the name, the e-mail address, when it was made, whether the address is confirmed, and the profile answers the reviewer may see. Answers kept private are named, not shown.',
                    'side_effects' => 'none',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/sign-ups/(?P<id>\d+)/approve', [
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'approve' ],
                'permission_callback' => [ $this, 'can_review' ],
                'iarf_mcp'            => [
                    'summary'      => 'Approve a sign-up waiting for approval and send the welcome mail. Reviewers and administrators only.',
                    'semantics'    => 'state_transition',
                    'side_effects' => 'Opens the account and sends the member a welcome mail.',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/sign-ups/(?P<id>\d+)/reject', [
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'reject' ],
                'permission_callback' => [ $this, 'can_review' ],
                'iarf_mcp'            => [
                    'summary'      => 'Reject a sign-up waiting for approval, which deletes the account. Reviewers and administrators only.',
                    'semantics'    => 'delete',
                    'side_effects' => 'Deletes the account. This cannot be undone.',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/admin/sign-up-reviewers', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_reviewers' ],
                'permission_callback' => [ $this, 'can_administer' ],
                'iarf_mcp'            => [
                    'summary'      => 'Read the members who review sign-ups. Administrators only.',
                    'side_effects' => 'none',
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $this, 'put_reviewers' ],
                'permission_callback' => [ $this, 'can_administer' ],
                'args'                => [
                    'user_ids' => [ 'type' => 'array', 'required' => true, 'items' => [ 'type' => 'integer' ], 'maxItems' => IARF_Sign_Up_Reviewers::MAX, 'description' => 'The members who review sign-ups, at most 20. Every number must be an approved member who is not an administrator.' ],
                ],
                'iarf_mcp'            => [
                    'summary'      => 'Replace the members who review sign-ups. Administrators only. A member who is not listed loses the right; nothing is saved when a number is refused.',
                    'semantics'    => 'replace',
                    'side_effects' => 'Changes who receives the mail for new sign-ups and who may approve or reject them.',
                ],
            ],
        ] );

        add_filter( 'rest_post_dispatch', [ $this, 'set_no_store' ], 10, 3 );
    }

    public function can_review(): bool {
        return IARF_Sign_Up_Reviewers::may_review( get_current_user_id() );
    }

    public function can_administer(): bool {
        return current_user_can( 'manage_options' );
    }

    public function list_people( $request ) {
        $page = max( 1, (int) $request->get_param( 'page' ) );
        $waiting = IARF_Sign_Up_Review_Service::waiting_ids();
        $total = count( $waiting );

        $people = [];
        foreach ( array_slice( $waiting, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $id ) {
            $user = get_userdata( $id );
            if ( $user instanceof WP_User ) $people[] = self::person( $user );
        }

        return rest_ensure_response( [
            'people'      => $people,
            'total'       => $total,
            'page'        => $page,
            'total_pages' => (int) ceil( $total / self::PER_PAGE ),
        ] );
    }

    public function get_person( $request ) {
        $user = IARF_Sign_Up_Review_Service::awaiting( (int) $request['id'] );
        if ( is_wp_error( $user ) ) return $user;

        $profile = IARF_Sign_Up_Review_Service::profile( (int) $user->ID );
        return is_wp_error( $profile ) ? $profile : rest_ensure_response( self::person( $user ) + $profile );
    }

    public function approve( $request ) {
        $user = IARF_Sign_Up_Review_Service::awaiting( (int) $request['id'] );
        if ( is_wp_error( $user ) ) return $user;

        $result = IARF_Sign_Up_Review_Service::approve( (int) $user->ID, get_current_user_id() );
        if ( is_wp_error( $result ) ) return self::decided( $result );

        return rest_ensure_response( [
            'success'      => true,
            'email_sent'   => (bool) $result['email_sent'],
            'email_status' => (string) $result['email_status'],
        ] );
    }

    public function reject( $request ) {
        $user = IARF_Sign_Up_Review_Service::awaiting( (int) $request['id'] );
        if ( is_wp_error( $user ) ) return $user;

        $result = IARF_Sign_Up_Review_Service::reject( (int) $user->ID, get_current_user_id() );
        if ( is_wp_error( $result ) ) return self::decided( $result );

        return rest_ensure_response( [ 'success' => true ] );
    }

    public function get_reviewers( $request ) {
        return rest_ensure_response( [ 'reviewers' => IARF_Sign_Up_Reviewers::listed() ] );
    }

    /** The list goes through the administrative command bus, as the other administrative settings do. */
    public function put_reviewers( $request ) {
        return rest_ensure_response( iarf_dispatch_admin_rest_command( 'system.sign-up-reviewers.update', $request ) );
    }

    /** @return array{id:int, name:string, email:string, registered:string, address_state:string} */
    private static function person( WP_User $user ): array {
        return [
            'id'            => (int) $user->ID,
            'name'          => (string) $user->display_name,
            'email'         => (string) $user->user_email,
            'registered'    => (string) $user->user_registered,
            'address_state' => IARF_Address_Confirmation::state( (int) $user->ID ),
        ];
    }

    /**
     * Two reviewers deciding at once: the one whose change lost the race is told it has been decided. A sign-up that was not
     * waiting when asked already answered not-found in awaiting(), so an approved member's number gives nothing away.
     */
    private static function decided( WP_Error $error ): WP_Error {
        if ( 'approval_state_conflict' !== $error->get_error_code() ) return $error;
        return new WP_Error(
            'sign_up_decided',
            __( 'Somebody has already decided about this sign-up.', 'iarf-network' ),
            [ 'status' => 409 ]
        );
    }

    /** Every answer on the routes carries the private, no-store header, errors and refusals included. */
    public function set_no_store( $response, $server = null, $request = null ) {
        if ( ! $request instanceof WP_REST_Request || ! self::is_own_route( (string) $request->get_route() ) ) {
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

    private static function is_own_route( string $route ): bool {
        return $route === self::LIST_ROUTE
            || str_starts_with( $route, self::LIST_ROUTE . '/' )
            || $route === self::ADMIN_ROUTE;
    }
}
