<?php
/**
 * The first steps a new member sees after approval, and the administrator's list of the groups that new members join. The
 * member routes answer only approved accounts, and every answer on these routes is private and never cached, refusals included.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_First_Steps_Controller {
    private const MEMBER_ROUTE = '/iarf/v1/members/me/first-steps';
    private const ADMIN_ROUTE  = '/iarf/v1/admin/new-member-groups';
    private const NO_STORE     = 'private, no-store, max-age=0';

    public function register_routes(): void {
        register_rest_route( 'iarf/v1', '/members/me/first-steps', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_steps' ],
                'permission_callback' => [ $this, 'can_use' ],
                'iarf_mcp'            => [
                    'summary'      => 'Read the signed-in member\'s first steps: whether they show, whether a photo is set, the groups joined at approval and whether the member is in any other group, and the frequency of group mail. Nothing is changed.',
                    'side_effects' => 'none',
                ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'post_step' ],
                'permission_callback' => [ $this, 'can_use' ],
                'args'                => [
                    'done' => [ 'type' => 'string', 'required' => true, 'enum' => [ 'email', 'all' ], 'description' => 'email: the member has opened the mail settings. all: hide the first steps.' ],
                ],
                'iarf_mcp'            => [
                    'summary'      => 'Mark one first step done for the signed-in member: email once the member has opened the mail settings, or all to hide the first steps for good. Returns the first steps as they now stand.',
                    'semantics'    => 'replace',
                    'idempotency'  => 'Marking a step that is already done changes nothing.',
                    'side_effects' => 'Stores the member\'s own step. Sends no message.',
                ],
            ],
        ] );

        register_rest_route( 'iarf/v1', '/admin/new-member-groups', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_admin' ],
                'permission_callback' => [ $this, 'can_administer' ],
                'iarf_mcp'            => [
                    'summary'      => 'Read the groups that new members join at approval, and every group of the site by name, hidden ones too. Administrators only.',
                    'side_effects' => 'none',
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $this, 'put_admin' ],
                'permission_callback' => [ $this, 'can_administer' ],
                'args'                => [
                    'group_ids' => [ 'type' => 'array', 'required' => true, 'items' => [ 'type' => 'integer' ], 'maxItems' => IARF_New_Member_Groups::MAX, 'description' => 'The groups in the order they are joined, at most 20. A repeated number counts once. Every number must be a group of the site.' ],
                ],
                'iarf_mcp'            => [
                    'summary'      => 'Replace the list of groups that new members join at approval. Every number must be an existing group; one that is not refuses the whole list and nothing is saved.',
                    'semantics'    => 'replace',
                    'idempotency'  => 'Send an Idempotency-Key header of 16 to 128 letters, digits, dots, colons, underscores or hyphens. The same key with the same list gives the same answer.',
                    'side_effects' => 'Changes which groups members approved from now on join. Members already approved are not joined to anything.',
                ],
            ],
        ] );

        add_filter( 'rest_post_dispatch', [ $this, 'set_no_store' ], 10, 3 );
    }

    /** Approved accounts only, as the attendance routes; the first steps are the member's own. */
    public function can_use(): bool {
        $user_id = get_current_user_id();
        return $user_id > 0 && iarf_user_is_approved( $user_id );
    }

    public function can_administer(): bool {
        return current_user_can( 'manage_options' );
    }

    public function get_steps( $request ) {
        return rest_ensure_response( IARF_New_Member_Groups::steps( get_current_user_id() ) );
    }

    public function post_step( $request ) {
        $user_id = get_current_user_id();
        if ( ! IARF_New_Member_Groups::mark( $user_id, (string) $request->get_param( 'done' ) ) ) {
            return new WP_Error(
                'first_steps_unavailable',
                __( 'Your choice could not be saved. Please try again.', 'iarf-network' ),
                [ 'status' => 503, 'retryable' => true ]
            );
        }
        return rest_ensure_response( IARF_New_Member_Groups::steps( $user_id ) );
    }

    public function get_admin( $request ) {
        return rest_ensure_response( IARF_New_Member_Groups::admin_state() );
    }

    /** The list goes through the administrative command bus, as the other administrative settings do. */
    public function put_admin( $request ) {
        return rest_ensure_response( iarf_dispatch_admin_rest_command( 'system.new-member-groups.update', $request ) );
    }

    /** Every answer on the two routes carries the private, no-store header, errors and refusals included. */
    public function set_no_store( $response, $server = null, $request = null ) {
        if ( ! $request instanceof WP_REST_Request || ! in_array( $request->get_route(), [ self::MEMBER_ROUTE, self::ADMIN_ROUTE ], true ) ) {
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
