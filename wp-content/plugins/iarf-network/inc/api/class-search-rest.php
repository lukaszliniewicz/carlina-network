<?php
/**
 * REST transport for global and in-group ecosystem search.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Search_REST {
    private $service;

    public function __construct( IARF_Search_Service $service ) {
        $this->service = $service;
    }

    public function register_routes() {
        register_rest_route( 'iarf/v1', '/search', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'perform_search' ],
            'permission_callback' => '__return_true',
            'args'                => $this->search_args(),
        ] );

        register_rest_route( 'iarf/v1', '/groups/(?P<id>\d+)/search', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'perform_group_search' ],
            'permission_callback' => [ $this, 'can_search_group' ],
            'args'                => array_merge( [
                'id' => [
                    'description'       => 'BuddyPress group ID.',
                    'type'              => 'integer',
                    'required'          => true,
                    'minimum'           => 1,
                    'sanitize_callback' => 'absint',
                ],
            ], $this->search_args() ),
        ] );
    }

    public function can_search_group( WP_REST_Request $request ) {
        $context = IARF_Search_Access_Context::current();
        if ( $context->can_search_group( (int) $request['id'] ) ) return true;
        return new WP_Error(
            'rest_forbidden',
            'You do not have permission to search this group.',
            [ 'status' => 403 ]
        );
    }

    public function perform_search( WP_REST_Request $request ) {
        $context = IARF_Search_Access_Context::current();
        $query = IARF_Search_Query::from_request( $request, $context, 'global' );
        return $this->respond( $this->service->search( $query, $context ) );
    }

    public function perform_group_search( WP_REST_Request $request ) {
        $group_id = (int) $request['id'];
        $group = function_exists( 'groups_get_group' )
            ? groups_get_group( [ 'group_id' => $group_id ] )
            : null;
        if ( ! $group || empty( $group->id ) ) {
            return new WP_Error( 'search_group_not_found', 'The requested group was not found.', [ 'status' => 404 ] );
        }

        $context = IARF_Search_Access_Context::current();
        // Repeat the relationship check at dispatch time so direct/internal
        // callback use cannot bypass the route permission callback.
        if ( ! $context->can_search_group( $group_id ) ) {
            return new WP_Error(
                'rest_forbidden',
                'You do not have permission to search this group.',
                [ 'status' => 403 ]
            );
        }
        $query = IARF_Search_Query::from_request( $request, $context, 'group', $group_id );
        return $this->respond( $this->service->search( $query, $context, $group ) );
    }

    private function respond( $result ) {
        if ( is_wp_error( $result ) ) return $result;
        $response = rest_ensure_response( $result );
        $response->header( 'Cache-Control', 'no-store, private' );
        $response->header( 'Pragma', 'no-cache' );
        $response->header( 'Vary', 'Cookie' );
        if ( ! empty( $result['meta']['request_id'] ) ) {
            $response->header( 'X-IARF-Search-Request-ID', $result['meta']['request_id'] );
        }
        return $response;
    }

    private function search_args() {
        return [
            'term' => [
                'description'       => 'Words, quoted phrases, and optional -excluded terms.',
                'type'              => 'string',
                'default'           => '',
                'maxLength'         => IARF_Search_Query::MAX_RAW_LENGTH,
                'sanitize_callback' => static function( $value ) {
                    return is_scalar( $value ) ? (string) $value : '';
                },
            ],
            'filters' => [
                'description' => 'Provider keys to search; omitted selects eligible defaults.',
                'type'        => 'array',
                'maxItems'    => IARF_Search_Query::MAX_PROVIDERS,
                'default'     => [],
                'items'       => [
                    'type'      => 'string',
                    'maxLength' => 40,
                    'pattern'   => '^[a-z0-9_-]+$',
                ],
            ],
            'prioritize_titles' => [
                'description'       => 'Give title matches additional relevance weight.',
                'type'              => 'boolean',
                'default'           => true,
                'sanitize_callback' => 'rest_sanitize_boolean',
            ],
            'per_page' => [
                'description'       => 'Maximum results returned by each provider.',
                'type'              => 'integer',
                'minimum'           => 1,
                'maximum'           => IARF_Search_Query::MAX_RESULTS_PER_PROVIDER,
                'sanitize_callback' => 'absint',
            ],
            'page' => [
                'description' => 'One-based result page, up to ten pages.',
                'type'        => 'integer',
                'default'     => 1,
                'minimum'     => 1,
                'maximum'     => IARF_Search_Query::MAX_PAGE,
            ],
        ];
    }
}
