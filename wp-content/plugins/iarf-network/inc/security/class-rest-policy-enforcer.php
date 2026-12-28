<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/client-address.php';

/**
 * Final REST authorization, projection and cache boundary.
 *
 * `rest_dispatch_request` runs after the registered permission callback and
 * before the endpoint callback. Both gates must allow a managed request.
 */
final class IARF_REST_Policy_Enforcer {
    /**
     * Requests to one route by one person (or one address, for visitors) in so many seconds.
     *
     * They stop a runaway script and leave ordinary work alone, so each is about three times or
     * more what the busiest minute of a real site showed. A visitor's address can be a whole
     * conference, an assistant works through many items at once, and a large file is sent in
     * hundreds of pieces.
     */
    private const RATE_LIMITS = [
        'public-read'           => [ 600, 60 ],
        'public-write'          => [ 30, 60 ],
        // Counts what is opened, never who: the audit log does not name them either.
        'public-count'          => [ 120, 60 ],
        'member-read'           => [ 600, 60 ],
        'member-write'          => [ 300, 60 ],
        'self-read'             => [ 600, 60 ],
        'self-write'            => [ 300, 60 ],
        'relationship-read'     => [ 600, 60 ],
        'relationship-write'    => [ 300, 60 ],
        'administrator-read'    => [ 1200, 60 ],
        'administrator-write'   => [ 600, 60 ],
        'service-authenticated' => [ 1200, 60 ],
        'bounded-download'      => [ 300, 60 ],
		'bounded-upload'        => array( 900, 60 ),
    ];

    private $inventory;
    private $repository;
    private $kernel;
    private $projections;
    private $cache_matrix;
    private WeakMap $decisions;

    public function __construct(
        IARF_Route_Policy_Inventory $inventory,
        IARF_Policy_Repository $repository,
        IARF_Policy_Kernel $kernel,
        IARF_Projection_Registry $projections,
        ?IARF_Cache_Classification_Matrix $cache_matrix = null
    ) {
        $this->inventory = $inventory;
        $this->repository = $repository;
        $this->kernel = $kernel;
        $this->projections = $projections;
        $this->cache_matrix = $cache_matrix;
        $this->decisions = new WeakMap();
    }

    public static function from_plugin_path( $plugin_path ) {
        $config_dir = rtrim( (string) $plugin_path, '/\\' ) . '/config';
        $inventory = IARF_Route_Policy_Inventory::from_config_dir( $config_dir );
        $cache_matrix = IARF_Cache_Classification_Matrix::from_file( $config_dir . '/cache-classification-matrix.json' );
        // A checkout without the generated file validates what it reads, as before. The generated
        // file was validated by its builder, and the gate compares it with the JSON on every change.
        if ( ! $inventory->is_generated() ) {
            if ( $inventory->validate() !== [] ) {
                throw new RuntimeException( 'The route policy inventory failed validation.' );
            }
            if ( $cache_matrix->validate_inventory( $inventory ) !== [] ) {
                throw new RuntimeException( 'The cache classification matrix does not cover the route inventory.' );
            }
        }
        return new self(
            $inventory,
            new IARF_Policy_Repository(),
            new IARF_Policy_Kernel(),
            new IARF_Projection_Registry(),
            $cache_matrix
        );
    }

    public function register_hooks() {
        add_filter( 'rest_dispatch_request', [ $this, 'authorize' ], 10, 4 );
        add_filter( 'rest_request_before_callbacks', [ $this, 'before_callbacks' ], 10, 3 );
        add_filter( 'rest_request_after_callbacks', [ $this, 'after_callbacks' ], 10, 3 );
        add_filter( 'rest_post_dispatch', [ $this, 'array_data_for_fields' ], 9, 3 );
        add_filter( 'rest_post_dispatch', [ $this, 'post_dispatch' ], 20, 3 );
        // Core adds its `_fields` filter on rest_api_init at priority 10.
        add_action( 'rest_api_init', [ $this, 'take_over_fields_filter' ], 11 );
    }

    /**
     * Put filter_response_fields() in the place of core's `_fields` filter.
     * A site that removed core's filter keeps it removed.
     */
    public function take_over_fields_filter() {
        if ( remove_filter( 'rest_post_dispatch', 'rest_filter_response_fields', 10 ) ) {
            add_filter( 'rest_post_dispatch', [ $this, 'filter_response_fields' ], 10, 3 );
        }
    }

    /**
     * Give core's `_fields` filter arrays to work on.
     *
     * rest_filter_response_fields() (rest_post_dispatch, priority 10) keeps
     * the requested keys with array_intersect_key(), which throws on the
     * stdClass rows many Network handlers return, so `?_fields=` on such a
     * route answered 500 with a critical-error page (the course list, found
     * 14 December 2026). A managed route's successful answer to a `_fields`
     * request is read back as arrays first. Its JSON is unchanged apart from
     * an empty object reading `[]`, and only `_fields` requests pay for it.
     */
    public function array_data_for_fields( $response, $server, $request ) {
        if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) return $response;
        if ( method_exists( $response, 'get_status' ) && (int) $response->get_status() >= 400 ) return $response;
        if ( ! is_object( $request ) || ! method_exists( $request, 'get_param' ) || null === $request->get_param( '_fields' ) ) return $response;
        $route = method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
        if ( ! $this->inventory->is_managed_route( $route ) ) return $response;
        $data = $response->get_data();
        if ( ! $this->holds_object( $data ) ) return $response;
        $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $data ) : json_encode( $data );
        $arrays = is_string( $json ) ? json_decode( $json, true ) : null;
        if ( is_array( $arrays ) ) $response->set_data( $arrays );
        return $response;
    }

    /**
     * Whether core's `_fields` filter would meet an object: the data itself
     * or one of its top-level items (it recurses only into arrays).
     */
    private function holds_object( $data ) {
        if ( is_object( $data ) ) return true;
        if ( ! is_array( $data ) ) return false;
        foreach ( $data as $value ) {
            if ( is_object( $value ) ) return true;
        }
        return false;
    }

    /**
     * Run core's `_fields` filter only on data it can filter.
     *
     * rest_filter_response_fields() hands the data, or each item of a list,
     * to array_intersect_key(), which throws on anything but an array: the
     * list of strings /iarf/v1/tags answers, a redirect's null body, or an
     * object from a route outside the inventory. `?_fields=` on such a route
     * answered 500 with a critical-error page (16 December 2026). That data
     * is served whole, as if `_fields` had not been sent; everything else
     * goes to core unchanged. A managed route's objects are arrays by now
     * (array_data_for_fields, priority 9).
     */
    public function filter_response_fields( $response, $server, $request ) {
        $has_fields = is_object( $request ) && method_exists( $request, 'get_param' ) && null !== $request->get_param( '_fields' );
        if ( $has_fields && is_object( $response ) && method_exists( $response, 'get_data' ) && ! $this->fields_filterable( $response->get_data() ) ) {
            return $response;
        }
        return rest_filter_response_fields( $response, $server, $request );
    }

    /**
     * Whether core's `_fields` filter can work on this data: an array keyed
     * by name (core recurses only into its array values), or a list whose
     * every item is an array.
     */
    private function fields_filterable( $data ) {
        if ( ! is_array( $data ) ) return false;
        foreach ( array_keys( $data ) as $key ) {
            if ( is_string( $key ) ) return true;
        }
        foreach ( $data as $item ) {
            if ( ! is_array( $item ) ) return false;
        }
        return true;
    }

    public function inventory() {
        return $this->inventory;
    }

    /**
     * Refuse a body, query or JSON value that contradicts a URL segment.
     *
     * The policy repository resolves route resources from get_url_params()
     * only, while permission callbacks and handlers commonly read the merged
     * parameter bag, where WordPress tries JSON, then POST, then GET before
     * the URL segment of the same name. One request could therefore be
     * authorised for the resource in its path and handled for a different
     * resource named in its query string or body. Policy, permission callback
     * and handler must all see one value, so a differing duplicate is refused
     * here, before either callback runs; an equal duplicate is harmless and
     * passes.
     *
     * A key counts as set under isset() semantics, matching
     * WP_REST_Request::get_param(): core skips a null value, so a null in any
     * source never shadows the URL segment and cannot cause a divergence. A
     * non-scalar value cannot be compared with the segment as a string.
     */
    public function before_callbacks( $response, $handler, $request ) {
        if ( is_wp_error( $response ) ) return $response;
        if ( ! is_object( $request ) || ! method_exists( $request, 'get_url_params' ) ) return $response;

        $request_route = method_exists( $request, 'get_route' )
            ? (string) $request->get_route()
            : '';
        if ( ! $this->inventory->is_managed_route( $request_route ) ) return $response;

        $method = method_exists( $request, 'get_method' )
            ? strtoupper( (string) $request->get_method() )
            : '';
        if ( $method === 'OPTIONS' ) return $response;

        $url_params = $request->get_url_params();
        if ( ! is_array( $url_params ) || $url_params === [] ) return $response;

        // WordPress parses the JSON and form bodies lazily through the same
        // parameter order get_param() uses; warming that parse keeps the
        // source bags below complete for methods whose body PHP did not fill.
        if ( method_exists( $request, 'get_params' ) ) $request->get_params();

        $sources = [];
        foreach ( [ 'get_json_params', 'get_body_params', 'get_query_params' ] as $getter ) {
            if ( ! method_exists( $request, $getter ) ) continue;
            $values = $request->$getter();
            if ( is_array( $values ) ) $sources[] = $values;
        }

        foreach ( $url_params as $field => $url_value ) {
            // URL captures are strings; a non-scalar here is not a real route
            // segment (for example a bare test double) and cannot be compared.
            if ( ! is_scalar( $url_value ) ) continue;
            $url_string = (string) $url_value;
            foreach ( $sources as $source ) {
                if ( ! isset( $source[ $field ] ) ) continue;
                $value = $source[ $field ];
                if ( ! is_scalar( $value ) || (string) $value !== $url_string ) {
                    $this->audit( 'policy_route_param_conflict', $request, null, 'route_param_conflict', $this->names_actor( $this->inventory->find( $method, $request_route ) ) );
                    return new WP_Error(
                        'rest_route_param_conflict',
                        sprintf(
                            'The %s parameter conflicts with the same-named route parameter: send the resource in the route only.',
                            (string) $field
                        ),
                        [ 'status' => 400, 'field' => (string) $field ]
                    );
                }
            }
        }

        return $response;
    }

    public function authorize( $dispatch_result, $request, $route, $handler ) {
        if ( is_wp_error( $dispatch_result ) ) return $dispatch_result;
        $request_route = is_object( $request ) && method_exists( $request, 'get_route' )
            ? (string) $request->get_route()
            : (string) $route;
        if ( ! $this->inventory->is_managed_route( $request_route ) ) return $dispatch_result;

        $method = is_object( $request ) && method_exists( $request, 'get_method' )
            ? strtoupper( (string) $request->get_method() )
            : '';
        if ( $method === 'OPTIONS' ) return $dispatch_result;

        // WordPress passes the registered regex pattern as `$route`; policy
        // lookup must use the concrete request path populated with URL params.
        $entry = $this->inventory->find( $method, $request_route );
        if ( ! is_array( $entry ) ) {
            $this->audit( 'policy_route_unclassified', $request, null, 'unclassified_route' );
            return new WP_Error( 'rest_forbidden', 'Access to this resource is not available.', [ 'status' => 403 ] );
        }

		if ( $this->is_library_delegated_upload_candidate( $entry, $request_route ) ) {
			$this->forget_decision( $request );
			return $this->authorize_library_delegated_upload(
				$dispatch_result,
				$request,
				$method,
				$request_route,
				$handler,
				$entry
			);
		}

        if ( ( $this->is_library_mcp_transport_entry( $entry, $method, $request_route )
                || $this->is_network_mcp_transport_entry( $entry, $method, $request_route ) )
            && $this->request_has_bearer_authorization( $request )
        ) {
            return $this->authorize_library_mcp_bearer( $dispatch_result, $request, $request_route, $entry );
        }

        return $this->evaluate_policy( $dispatch_result, $request, $entry );
    }

	/**
	 * Identify routes that must fail closed through delegated-upload authorization.
	 *
	 * @param array  $entry         Managed route entry.
	 * @param string $request_route Concrete REST request route.
	 * @return bool Whether the request is a delegated-upload candidate.
	 */
	private function is_library_delegated_upload_candidate( array $entry, string $request_route ): bool {
		return 'library-delegated-upload-handler' === ( $entry['classification_rule'] ?? null )
			|| 1 === preg_match( '~\A/free-library/v1/uploads/delegated/[a-f0-9]{64}\z~D', $request_route )
			|| (
				'free-library/v1' === ( $entry['namespace'] ?? null )
				&& '/free-library/v1/uploads/delegated/(?P<upload_id>[a-f0-9]{64})' === ( $entry['path'] ?? null )
			);
	}

	/**
	 * Recheck Native authorization and rate-limit an allowed delegated upload.
	 *
	 * @param mixed  $dispatch_result Result returned by REST dispatch.
	 * @param mixed  $request         WordPress REST request.
	 * @param string $method          HTTP request method.
	 * @param string $request_route   Concrete REST request route.
	 * @param mixed  $handler         Registered REST handler.
	 * @param array  $entry           Managed route-policy entry.
	 * @return mixed Dispatch result or a policy error.
	 */
	private function authorize_library_delegated_upload(
		$dispatch_result,
		$request,
		string $method,
		string $request_route,
		$handler,
		array $entry
	) {
		if (
			! $this->is_library_delegated_upload_entry( $entry )
			|| 'PUT' !== $method
			|| 1 !== preg_match( '~\A/free-library/v1/uploads/delegated/[a-f0-9]{64}\z~D', $request_route )
		) {
			return $this->delegated_upload_denied();
		}

		if ( ! is_array( $handler ) ) {
			return $this->delegated_upload_denied();
		}
		$callback            = $handler['callback'] ?? null;
		$permission_callback = $handler['permission_callback'] ?? null;
		if (
			! $this->is_bound_delegated_upload_callback( $callback, 'transfer' )
			|| ! $this->is_bound_delegated_upload_callback( $permission_callback, 'check_permissions' )
			|| $callback[0] !== $permission_callback[0]
		) {
			return $this->delegated_upload_denied();
		}

		try {
			$permission = call_user_func( $permission_callback, $request );
		} catch ( \Throwable $failure ) {
			unset( $failure );
			return new WP_Error(
				'rest_authorization_unavailable',
				'Upload authorization is temporarily unavailable.',
				array( 'status' => 503 )
			);
		}

		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		if ( true !== $permission ) {
			return $this->delegated_upload_denied();
		}

		list( $actor ) = $this->repository->resolve( $request, $entry );
		$rate_error    = $this->enforce_rate_policy( $actor, $entry );
		if ( is_wp_error( $rate_error ) ) {
			$this->audit( 'policy_rate_limited', $request, null, 'rate_limited' );
			return $rate_error;
		}

		return $dispatch_result;
	}

	/**
	 * Verify the complete manifest identity before applying Native authorization.
	 *
	 * @param array $entry Managed route-policy entry.
	 * @return bool Whether the entry matches the delegated-upload contract.
	 */
	private function is_library_delegated_upload_entry( array $entry ): bool {
		$resource = $entry['resource'] ?? null;
		return 'free-library/v1' === ( $entry['namespace'] ?? null )
			&& '/free-library/v1/uploads/delegated/(?P<upload_id>[a-f0-9]{64})' === ( $entry['path'] ?? null )
			&& array( 'PUT' ) === ( $entry['methods'] ?? null )
			&& 'Free_Library_REST_Delegated_Uploads_Controller::transfer' === ( $entry['callback'] ?? null )
			&& 'Free_Library_REST_Delegated_Uploads_Controller::check_permissions' === ( $entry['permission_callback'] ?? null )
			&& 'library-delegated-upload-handler' === ( $entry['classification_rule'] ?? null )
			&& 'relationship' === ( $entry['auth_class'] ?? null )
			&& 'resource' === ( $entry['permission_model'] ?? null )
			&& is_array( $resource )
			&& 3 === count( $resource )
			&& 'generic' === ( $resource['type'] ?? null )
			&& 'route_params:upload_id' === ( $resource['resolver'] ?? null )
			&& 'library_delegated_upload' === ( $resource['scope'] ?? null )
			&& 'edit' === ( $entry['action'] ?? null )
			&& 'secret' === ( $entry['data_class'] ?? null )
			&& 'library_delegated_upload_transport' === ( $entry['projection'] ?? null )
			&& 'no-store' === ( $entry['cache_policy'] ?? null )
			&& 'bounded-upload' === ( $entry['rate_policy'] ?? null )
			&& false === ( $entry['public_mutation'] ?? null )
			&& array_key_exists( 'required_capability', $entry )
			&& null === $entry['required_capability']
			&& array_key_exists( 'service_scope', $entry )
			&& null === $entry['service_scope'];
	}

	/**
	 * Confirm that a WordPress handler callback is bound to the Native controller.
	 *
	 * @param mixed  $callback Registered callback value.
	 * @param string $method   Expected controller method.
	 * @return bool Whether the callback is a bound Native controller method.
	 */
	private function is_bound_delegated_upload_callback( $callback, string $method ): bool {
		return is_array( $callback )
			&& array( 0, 1 ) === array_keys( $callback )
			&& is_object( $callback[0] )
			&& 'Free_Library_REST_Delegated_Uploads_Controller' === get_class( $callback[0] )
			&& $callback[1] === $method
			&& is_callable( $callback );
	}

	/**
	 * Return the fixed denial used when route or handler identity drifts.
	 *
	 * @return WP_Error Fixed forbidden response.
	 */
	private function delegated_upload_denied() {
		return new WP_Error( 'rest_forbidden', 'Access to this resource is not available.', array( 'status' => 403 ) );
	}

    private function evaluate_policy( $dispatch_result, $request, array $entry ) {
        [ $actor, $resource ] = $this->repository->resolve( $request, $entry );
        $decision = $this->kernel->decide( $actor, $resource, (string) $entry['action'] );
        $this->remember_decision( $request, [
            'decision' => $decision,
            'entry'    => $entry,
            'actor'    => $actor,
            'resource' => $resource,
            'cache_contract' => $this->cache_matrix
                ? $this->cache_matrix->resolve( $entry )
                : $this->fallback_cache_contract( $entry ),
        ] );

        $named = $this->names_actor( $entry );
        if ( ! $decision->is_allowed() ) {
            $this->audit( 'policy_denied', $request, $decision, $decision->reason(), $named );
            return $this->denial( $decision );
        }

        $rate_error = $this->enforce_rate_policy( $actor, $entry );
        if ( is_wp_error( $rate_error ) ) {
            $this->audit( 'policy_rate_limited', $request, $decision, 'rate_limited', $named );
            return $rate_error;
        }

        if ( $named ) $this->audit( 'policy_allowed', $request, $decision, $decision->reason() );
        return $dispatch_result;
    }

    private function is_library_mcp_transport_entry( array $entry, string $method, string $request_route ): bool {
        $callbacks = [
            'GET'    => 'Free_Library_MCP_Server::handle_unsupported_transport',
            'POST'   => 'Free_Library_MCP_Server::handle_post',
            'DELETE' => 'Free_Library_MCP_Server::handle_unsupported_transport',
        ];

        return $request_route === '/free-library/v1/mcp'
            && ( $entry['namespace'] ?? null ) === 'free-library/v1'
            && ( $entry['path'] ?? null ) === '/free-library/v1/mcp'
            && ( $entry['methods'] ?? null ) === [ $method ]
            && isset( $callbacks[ $method ] )
            && ( $entry['callback'] ?? null ) === $callbacks[ $method ]
            && ( $entry['permission_callback'] ?? null ) === 'Free_Library_MCP_Server::check_permissions'
            && ( $entry['classification_rule'] ?? null ) === 'library-mcp-handler-account';
    }

    private function is_network_mcp_transport_entry( array $entry, string $method, string $request_route ): bool {
        $callbacks = [
            'GET' => 'IARF_MCP_Server::handle_unsupported_transport_method',
            'POST' => 'IARF_MCP_Server::handle_post',
            'DELETE' => 'IARF_MCP_Server::handle_unsupported_transport_method',
        ];
        return $request_route === '/iarf-mcp/v1/mcp'
            && ( $entry['namespace'] ?? null ) === 'iarf-mcp/v1'
            && ( $entry['path'] ?? null ) === '/iarf-mcp/v1/mcp'
            && ( $entry['methods'] ?? null ) === [ $method ]
            && isset( $callbacks[ $method ] )
            && ( $entry['callback'] ?? null ) === $callbacks[ $method ]
            && ( $entry['permission_callback'] ?? null ) === 'IARF_MCP_Server::check_permission'
            && ( $entry['classification_rule'] ?? null ) === 'network-mcp-handler-account';
    }

    private function request_has_bearer_authorization( $request ): bool {
        if ( ! is_object( $request ) || ! method_exists( $request, 'get_header' ) ) {
            return false;
        }

        return preg_match( '/^Bearer(?:\s|$)/i', (string) $request->get_header( 'authorization' ) ) === 1;
    }

    private function authorize_library_mcp_bearer( $dispatch_result, $request, string $request_route, array $entry ) {
        $plugin_class = 'WpMcpConnect\\WordPress\\Plugin';
        try {
            $companion_available = class_exists( $plugin_class );
        } catch ( \Throwable ) {
            return $this->library_mcp_authentication_error( 503 );
        }
        if ( ! $companion_available ) {
            // The registered Library permission callback remains authoritative
            // when the optional companion is not installed.
            return $this->evaluate_policy( $dispatch_result, $request, $entry );
        }

        try {
            if ( ! in_array( 'instance', get_class_methods( $plugin_class ), true ) ) {
                return $this->library_mcp_authentication_error( 503 );
            }
            $plugin = call_user_func( [ $plugin_class, 'instance' ] );
            if ( $plugin === null || ! $this->is_companion_instance( $plugin, $plugin_class ) ) {
                return $this->library_mcp_authentication_error( 503 );
            }

            $runtime = call_user_func( [ $plugin, 'runtime' ] );
            $runtime_class = 'WpMcpConnect\\WordPress\\Runtime';
            $registry_class = 'WpMcpConnect\\Resource\\Registry';
            $bridge_class = 'WpMcpConnect\\WordPress\\IdentityBridge';
            if (
                ! $this->is_companion_instance( $runtime, $runtime_class )
                || ! isset( $runtime->registry, $runtime->bridge )
            ) {
                return $this->library_mcp_authentication_error( 503 );
            }
            // Inspect the installed host's public ABI before relying on fields.
            $public_state = get_object_vars( $runtime );
            $registry = $public_state['registry'] ?? null;
            $bridge = $public_state['bridge'] ?? null;
            if (
                ! $this->is_companion_instance( $registry, $registry_class )
                || ! $this->is_companion_instance( $bridge, $bridge_class )
            ) {
                return $this->library_mcp_authentication_error( 503 );
            }

            // Check the companion's exact registration before entering the
            // bridge. IdentityBridge::run rechecks it and reverifies the token.
            if ( ! is_object( $registry->byRoute( $request_route ) ) ) {
                return $this->library_mcp_authentication_error( 503 );
            }

            return $bridge->run(
                $request,
                function () use ( $dispatch_result, $request, $entry ) {
                    return $this->evaluate_policy( $dispatch_result, $request, $entry );
                }
            );
        } catch ( \Throwable $failure ) {
            try {
                $failure_class = 'WpMcpConnect\\Contracts\\AuthorizationFailure';
                if ( class_exists( $failure_class ) && $failure instanceof $failure_class ) {
                    $status = (int) ( $failure->status ?? 0 );
                    if ( in_array( $status, [ 401, 403, 503 ], true ) ) {
                        return $this->library_mcp_authentication_error( $status );
                    }
                }
            } catch ( \Throwable $ignored ) {
                unset( $ignored );
            }

            return $this->library_mcp_authentication_error( 503 );
        }
    }

    private function library_mcp_authentication_error( int $status ) {
        if ( ! in_array( $status, [ 401, 403, 503 ], true ) ) {
            $status = 503;
        }

        return new WP_Error(
            'mcp_policy_authentication_failed',
            'MCP authentication could not be verified.',
            [ 'status' => $status ]
        );
    }

    /** Validate concrete types at the optional installed-host boundary. */
    private function is_companion_instance( mixed $candidate, string $expected_class ): bool {
        return is_object( $candidate ) && class_exists( $expected_class ) && $candidate instanceof $expected_class;
    }

    public function after_callbacks( $response, $handler, $request ) {
        $record = $this->decision_for( $request );
        if ( ! is_array( $record ) || ! $record['decision']->is_allowed() || is_wp_error( $response ) ) {
            return $response;
        }

        $response = rest_ensure_response( $response );
        if ( is_object( $response ) && method_exists( $response, 'get_data' ) && method_exists( $response, 'set_data' ) ) {
            $response->set_data(
                $this->projections->project(
                    $record['decision']->projection(),
                    $response->get_data(),
                    $record['actor'] ?? null,
                    $record['resource'] ?? null
                )
            );
        }
        return $response;
    }

    public function post_dispatch( $response, $server, $request ) {
        $record = $this->decision_for( $request );
        if ( ! is_array( $record ) ) {
            $request_route = is_object( $request ) && method_exists( $request, 'get_route' )
                ? (string) $request->get_route()
                : '';
            $method = is_object( $request ) && method_exists( $request, 'get_method' )
                ? strtoupper( (string) $request->get_method() )
                : '';
            $entry = $method !== 'OPTIONS' && $this->inventory->is_managed_route( $request_route )
                ? $this->inventory->find( $method, $request_route )
                : null;
            if ( ! is_array( $entry ) ) return $response;

            // Registered permission callbacks and argument validation run
            // before rest_dispatch_request. Their error responses therefore
            // have no policy decision record, but must still be explicitly
            // non-cacheable at browsers and shared intermediaries.
            $response = rest_ensure_response( $response );
            if ( is_object( $response ) && method_exists( $response, 'header' ) ) {
                $contract = $this->cache_matrix
                    ? $this->cache_matrix->resolve( $entry )
                    : $this->fallback_cache_contract( $entry );
                $response->header( 'Cache-Control', 'no-store, private' );
                $response->header( 'Pragma', 'no-cache' );
                $response->header( 'Vary', 'Authorization, Cookie' );
                $response->header( 'X-IARF-Policy-Version', $this->inventory->policy_version() );
                $response->header( 'X-IARF-Cache-Contract', (string) ( $contract['contract_version'] ?? 'fallback' ) );
            }
            IARF_Service_Authentication_Context::clear( $request );
            return $response;
        }

        $response = rest_ensure_response( $response );
        if ( is_object( $response ) && method_exists( $response, 'header' ) ) {
            $cache_policy = $record['decision']->cache_policy();
            $contract = $record['cache_contract'] ?? $this->fallback_cache_contract( $record['entry'] ?? [] );
            $status = method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 200;
            if ( $status >= 400 ) {
                $response->header( 'Cache-Control', 'no-store, private' );
                $response->header( 'Pragma', 'no-cache' );
                $response->header( 'Vary', 'Authorization, Cookie' );
                if ( $status === 429 ) {
                    $data = method_exists( $response, 'get_data' ) ? $response->get_data() : [];
                    $retry_after = is_array( $data )
                        ? (int) ( $data['data']['retry_after'] ?? $data['retry_after'] ?? 60 )
                        : 60;
                    $response->header( 'Retry-After', (string) max( 1, min( 3600, $retry_after ) ) );
                }
            } elseif ( $cache_policy === 'shared' ) {
                $response->header( 'Cache-Control', sprintf(
                    'public, max-age=%d, s-maxage=%d, stale-while-revalidate=%d, stale-if-error=%d',
                    max( 0, (int) ( $contract['browser_ttl'] ?? 0 ) ),
                    max( 0, (int) ( $contract['shared_ttl'] ?? 0 ) ),
                    max( 0, (int) ( $contract['stale_while_revalidate'] ?? 0 ) ),
                    max( 0, (int) ( $contract['stale_if_error'] ?? 0 ) )
                ) );
                $response->header( 'Vary', 'Accept-Encoding, Accept-Language, Origin' );
            } elseif ( $cache_policy === 'private' ) {
                $response->header( 'Cache-Control', 'private, no-cache, must-revalidate' );
                $response->header( 'Vary', 'Authorization, Cookie' );
            } else {
                $response->header( 'Cache-Control', 'no-store, private' );
                $response->header( 'Pragma', 'no-cache' );
                $response->header( 'Vary', 'Authorization, Cookie' );
            }
            if (
                $status >= 200
                && $status < 300
                && in_array( 'etag', (array) ( $contract['validators'] ?? [] ), true )
                && is_object( $request)
                && method_exists( $request, 'get_method' )
                && in_array( strtoupper( (string) $request->get_method() ), [ 'GET', 'HEAD' ], true )
            ) {
                $etag = $this->response_etag( $response, $record, $cache_policy );
                $response->header( 'ETag', $etag );
                $request_etag = method_exists( $request, 'get_header' )
                    ? trim( (string) $request->get_header( 'if-none-match' ) )
                    : '';
                if ( $request_etag !== '' && $this->request_etag_matches( $request_etag, $etag ) ) {
                    if ( method_exists( $response, 'set_status' ) ) $response->set_status( 304 );
                    if ( method_exists( $response, 'set_data' ) ) $response->set_data( null );
                }
            }
            $response->header( 'X-IARF-Policy-Version', $record['decision']->policy_version() );
            $response->header( 'X-IARF-Cache-Contract', (string) ( $contract['contract_version'] ?? 'fallback' ) );
        }

        $this->forget_decision( $request );
        IARF_Service_Authentication_Context::clear( $request );
        return $response;
    }

    private function denial( IARF_Policy_Decision $decision ) {
        if ( $decision->reason() === 'pending_approval' ) {
            return new WP_Error(
                'pending_approval',
                'Your account is pending approval.',
                [ 'status' => 403, 'approval_status' => 'pending' ]
            );
        }
        if ( $decision->reason() === 'account_suspended' ) {
            return new WP_Error( 'account_suspended', 'This account cannot access the Network.', [ 'status' => 403 ] );
        }
        if ( $decision->reason() === 'authentication_required' ) {
            return new WP_Error( 'rest_not_logged_in', 'Authentication is required.', [ 'status' => 401 ] );
        }
        if ( $decision->reason() === 'resource_not_found' ) {
            return new WP_Error( 'rest_not_found', 'The requested resource was not found.', [ 'status' => 404 ] );
        }
        return new WP_Error( 'rest_forbidden', 'Access to this resource is not available.', [ 'status' => 403 ] );
    }

    private function enforce_rate_policy( IARF_Access_Context $actor, array $entry ) {
        $policy = (string) ( $entry['rate_policy'] ?? '' );
        if ( ! isset( self::RATE_LIMITS[ $policy ] ) ) {
            return new WP_Error(
                'rate_policy_invalid',
                'Access to this resource is not available.',
                [ 'status' => 503 ]
            );
        }
        if ( ! function_exists( 'iarf_rate_limit_identity' ) ) {
            return new WP_Error(
                'rate_policy_unavailable',
                'Access to this resource is temporarily unavailable.',
                [ 'status' => 503 ]
            );
        }

        // A scheduled job or a command has no visitor behind it: all of them would share one count.
        if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
            return false;
        }

        [ $limit, $window ] = self::RATE_LIMITS[ $policy ];
        if ( $actor->is_service() ) {
            $identity = 'service:' . (string) ( $entry['service_scope'] ?? 'unknown' );
        } elseif ( $actor->user_id() > 0 ) {
            $identity = 'user:' . $actor->user_id();
        } else {
            $identity = iarf_rate_limit_address( iarf_client_address() );
        }

        return iarf_rate_limit_identity(
            'rest_' . $policy . '_' . (string) ( $entry['id'] ?? 'unknown' ),
            $identity,
            $limit,
            $window
        );
    }

    /**
     * Whether the audit log may say who sent this: not for what only counts visits.
     */
    private function names_actor( $entry ) {
        return 'public-count' !== ( $entry['rate_policy'] ?? '' );
    }

    private function audit( $event, $request, $decision, $reason, $named = true ) {
        if ( ! function_exists( 'iarf_security_audit_event' ) ) return;
        $method = is_object( $request ) && method_exists( $request, 'get_method' ) ? $request->get_method() : '';
        $context = [
            'actor_id'      => $named && function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
            'route'         => $this->logged_route( $request, (string) $method ),
            'method'        => $method,
            'reason'        => $reason,
            'policy_version'=> $decision instanceof IARF_Policy_Decision ? $decision->policy_version() : $this->inventory->policy_version(),
            'result'        => $decision instanceof IARF_Policy_Decision && $decision->is_allowed() ? 'allow' : 'deny',
        ];
        $route_ids = $this->logged_route_ids( $request );
        if ( $route_ids !== '' ) $context['route_ids'] = $route_ids;
        iarf_security_audit_event( $event, $context );
    }

    /**
     * The route as the policy inventory names it, with each parameter as {name}, so a token
     * in the address never reaches the log. Outside the inventory only the namespace is known.
     */
    private function logged_route( $request, string $method ): string {
        $route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
        $entry = $route !== '' ? $this->inventory->find( $method, $route ) : null;
        if ( is_array( $entry ) && is_string( $entry['path'] ?? null ) ) {
            return (string) preg_replace( '/\(\?P<(\w+)>(?:[^()]|\([^()]*\))*\)/', '{$1}', $entry['path'] );
        }
        $segments = explode( '/', trim( $route, '/' ) );
        return count( $segments ) >= 2 ? '/' . $segments[0] . '/' . $segments[1] . '/*' : '';
    }

    /** The numeric ids of the route, such as id=42. A token parameter is never numeric. */
    private function logged_route_ids( $request ): string {
        $params = is_object( $request ) && method_exists( $request, 'get_url_params' ) ? (array) $request->get_url_params() : [];
        $ids = [];
        foreach ( $params as $name => $value ) {
            if ( preg_match( '/(^|_)id$/', (string) $name ) && preg_match( '/^\d{1,19}$/', (string) $value ) ) {
                $ids[] = $name . '=' . $value;
            }
        }
        return implode( ',', $ids );
    }

    /** A decision lives only as long as its request object, so a later request cannot inherit it. */
    private function remember_decision( $request, array $record ): void {
        if ( is_object( $request ) ) $this->decisions[ $request ] = $record;
    }

    private function decision_for( $request ): ?array {
        return is_object( $request ) ? ( $this->decisions[ $request ] ?? null ) : null;
    }

    private function forget_decision( $request ): void {
        if ( is_object( $request ) ) unset( $this->decisions[ $request ] );
    }

    private function response_etag( $response, array $record, $cache_policy ) {
        $data = is_object( $response ) && method_exists( $response, 'get_data' )
            ? $response->get_data()
            : null;
        $identity = $cache_policy === 'private' && function_exists( 'get_current_user_id' )
            ? (int) get_current_user_id()
            : 0;
        $etag_data = [
            'route_id'       => (string) ( $record['entry']['id'] ?? '' ),
            'policy_version' => $record['decision']->policy_version(),
            'viewer_id'      => $identity,
            'data'           => $data,
        ];
        $payload = function_exists( 'wp_json_encode' )
            ? wp_json_encode( $etag_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
            : json_encode( $etag_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return '"iarf-' . substr( hash( 'sha256', (string) $payload ), 0, 32 ) . '"';
    }

    /**
     * If-None-Match uses the weak comparison function for GET and HEAD.
     *
     * Intermediaries may turn a strong origin tag into a weak tag when they
     * transform the representation (for example, Cloudflare compression).
     * Accept lists and weak tags so those validators still produce a 304.
     */
    private function request_etag_matches( $request_header, $response_etag ) {
        $current = $this->strip_weak_etag_prefix( trim( (string) $response_etag ) );
        foreach ( preg_split( '/\s*,\s*/', trim( (string) $request_header ) ) ?: [] as $candidate ) {
            $candidate = trim( (string) $candidate );
            if ( $candidate === '*' ) return true;
            $candidate = $this->strip_weak_etag_prefix( $candidate );
            if ( $candidate !== '' && hash_equals( $current, $candidate ) ) return true;
        }
        return false;
    }

    private function strip_weak_etag_prefix( $etag ) {
        $etag = trim( (string) $etag );
        return strncasecmp( $etag, 'W/', 2 ) === 0
            ? ltrim( substr( $etag, 2 ) )
            : $etag;
    }

    private function fallback_cache_contract( array $entry ) {
        $policy = (string) ( $entry['cache_policy'] ?? 'no-store' );
        return [
            'contract_version'         => 'fallback',
            'browser_ttl'              => $policy === 'shared' ? 60 : 0,
            'shared_ttl'               => $policy === 'shared' ? 300 : 0,
            'stale_while_revalidate'   => $policy === 'shared' ? 30 : 0,
            'stale_if_error'           => $policy === 'shared' ? 60 : 0,
            'validators'               => $policy === 'no-store' ? [] : [ 'etag' ],
        ];
    }
}
