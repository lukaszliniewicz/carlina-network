<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Validated, exact route-to-policy contract for the active Network ecosystem.
 */
final class IARF_Route_Policy_Inventory {
    private $schema_version;
    private $policy_version;
    private $managed_namespaces;
    private $entries;
    private $exact_index = [];
    private $dynamic_index = [];
    private $generated = false;
    private $companions = null;

    /**
     * @param array      $document The routes and policy fields.
     * @param array|null $index    The prebuilt indexes of the generated runtime file; null builds them here.
     */
    private function __construct( array $document, ?array $index = null ) {
        $this->schema_version = (int) ( $document['schema_version'] ?? 0 );
        $this->policy_version = (string) ( $document['policy_version'] ?? '' );
        $this->managed_namespaces = array_values( array_map( 'strtolower', array_map( 'strval', (array) ( $document['managed_namespaces'] ?? [] ) ) ) );
        $this->entries = array_values( (array) ( $document['routes'] ?? [] ) );
        if ( $index === null ) {
            $this->build_index();
            return;
        }
        $this->exact_index = $index['exact_index'];
        $this->dynamic_index = $index['dynamic_index'];
        $this->generated = true;
    }

    public static function from_file( $path ) {
        $path = (string) $path;
        if ( $path === '' || ! is_file( $path ) || ! is_readable( $path ) ) {
            throw new RuntimeException( 'The route policy inventory is unavailable.' );
        }

        $document = json_decode( (string) file_get_contents( $path ), true );
        if ( ! is_array( $document ) ) {
            throw new RuntimeException( 'The route policy inventory is invalid JSON.' );
        }

        return new self( $document );
    }

    /**
     * The inventory an installed plugin serves: the generated runtime file when it is present,
     * otherwise the JSON source of a development checkout. A file that exists but cannot be read
     * is refused here, because `require` of an unreadable file is a fatal error that no handler catches.
     */
    public static function from_config_dir( $config_dir ) {
        $config_dir = rtrim( (string) $config_dir, '/\\' );
        $generated = $config_dir . '/route-policy-inventory.php';
        if ( ! is_file( $generated ) ) {
            return self::from_file( $config_dir . '/route-policy-inventory.json' );
        }
        if ( ! is_readable( $generated ) ) {
            throw new RuntimeException( 'The route policy runtime file is unavailable.' );
        }

        $runtime = require $generated;
        if ( ! is_array( $runtime ) ) {
            throw new RuntimeException( 'The route policy runtime file is invalid.' );
        }
        return self::from_runtime_document( $runtime );
    }

    /**
     * Builds the inventory from the generated file, whose indexes were built when it was written.
     * The validators do not run here: the builder and the gate run them before a file is written.
     */
    public static function from_runtime_document( array $runtime ) {
        foreach ( [ 'schema_version', 'policy_version', 'managed_namespaces', 'entries', 'exact_index', 'dynamic_index' ] as $key ) {
            if ( ! array_key_exists( $key, $runtime ) ) {
                throw new RuntimeException( 'The route policy runtime file is invalid.' );
            }
        }
        if ( ! is_array( $runtime['entries'] ) || ! is_array( $runtime['exact_index'] ) || ! is_array( $runtime['dynamic_index'] ) ) {
            throw new RuntimeException( 'The route policy runtime file is invalid.' );
        }

        return new self(
            [
                'schema_version'     => $runtime['schema_version'],
                'policy_version'     => $runtime['policy_version'],
                'managed_namespaces' => $runtime['managed_namespaces'],
                'routes'             => $runtime['entries'],
            ],
            [
                'exact_index'   => $runtime['exact_index'],
                'dynamic_index' => $runtime['dynamic_index'],
            ]
        );
    }

    /** Everything the generated file stores: the policy fields, the routes and both indexes. */
    public function runtime_document() {
        return [
            'schema_version'     => $this->schema_version,
            'policy_version'     => $this->policy_version,
            'managed_namespaces' => $this->managed_namespaces,
            'entries'            => $this->entries,
            'exact_index'        => $this->exact_index,
            'dynamic_index'      => $this->dynamic_index,
        ];
    }

    /** Whether this inventory was read from the generated file, which the builder validated before writing it. */
    public function is_generated() {
        return $this->generated;
    }

    public function policy_version() {
        return $this->policy_version;
    }

    /** The namespaces this policy manages: those of the inventory file and those the site adds, each once. */
    public function managed_namespaces() {
        return array_values( array_unique( array_merge( $this->managed_namespaces, self::site_namespaces() ) ) );
    }

    /**
     * The namespaces the site manages besides the Network's own, written as the site gives them.
     *
     * @return string[]
     */
    public static function site_namespaces(): array {
        // The tools in ops/ read the inventory without WordPress.
        if ( ! function_exists( 'apply_filters' ) ) return [];

        /**
         * Filters the REST namespaces the route policy manages besides the Network's own. Return the list received with
         * the namespaces of your `iarf_route_policy_entries` rows added, each a string: `example/v1`, or `example` for
         * all its versions. A route in one of them is refused unless a row lists it.
         */
        return self::clean_namespaces( apply_filters( 'iarf_route_policy_namespaces', [] ) );
    }

    /**
     * The names in an answer to that filter, each once. A route export records the answer for the tools in ops/.
     *
     * @return string[]
     */
    public static function clean_namespaces( $answer ): array {
        $namespaces = [];
        foreach ( (array) $answer as $namespace ) {
            $namespace = is_string( $namespace ) ? trim( $namespace, "/ \t\r\n" ) : '';
            // The policy knows a namespace by the first two parts of its routes, even where a plugin registers three.
            if ( $namespace !== '' ) $namespaces[] = self::route_namespace( $namespace ) ?: $namespace;
        }
        return array_values( array_unique( $namespaces ) );
    }

    /**
     * Whether a list of managed namespaces covers a namespace such as `example/v1`. A name without a version, such as
     * `example`, covers all its versions.
     *
     * @param string[] $managed_namespaces
     */
    public static function covers_namespace( array $managed_namespaces, string $namespace ): bool {
        return in_array( $namespace, $managed_namespaces, true )
            || in_array( explode( '/', $namespace )[0], $managed_namespaces, true );
    }

    /**
     * Whether a route is in a namespace the site adds, in any letter case. This needs no inventory, so it can be asked
     * when the inventory could not be read.
     */
    public static function is_site_route( $route ): bool {
        return self::covers_namespace(
            array_map( 'strtolower', self::site_namespaces() ),
            strtolower( self::route_namespace( (string) $route ) )
        );
    }

    public function entries() {
        return $this->entries;
    }

    public function count() {
        return count( $this->entries );
    }

    /**
     * Whether a request path falls under a namespace this policy manages.
     *
     * WordPress matches routes without regard to letter case, so /IARF/v1/me
     * reaches the /iarf/v1/me handler. The namespace is compared in lower case
     * so that such a path is still managed; find() then has no entry for it
     * and the enforcer refuses it as unclassified, failing closed.
     */
    public function is_managed_route( $route ) {
        $namespace = strtolower( $this->route_namespace( (string) $route ) );
        return $namespace !== '' && self::covers_namespace( array_map( 'strtolower', $this->managed_namespaces() ), $namespace );
    }

    /**
     * Resolve a concrete REST method/path to its exact versioned policy entry.
     */
    public function find( $method, $route ) {
        $method = strtoupper( trim( (string) $method ) );
        $route = '/' . ltrim( (string) $route, '/' );
        if ( $method === '' || $route === '/' ) return null;

        $entry = $this->find_for_method( $method, $route );
        // WordPress answers HEAD with the GET handler, so a HEAD request has the GET entry and its checks.
        if ( $entry === null && $method === 'HEAD' ) $entry = $this->find_for_method( 'GET', $route );
        // Only a route the Network's rows do not list reaches the rows other plugins supply.
        return $entry ?? $this->companions()->find( $method, $route );
    }

    /**
     * Whether the Network's rows list this method and path, with the path written as in the file.
     * A supplied row with such a path would describe a route the Network already answers, so it is refused.
     */
    public function has_row_for_path( $method, $path ) {
        $method = strtoupper( (string) $method );
        $path = (string) $path;
        if ( ! str_contains( $path, '(?P<' ) ) return isset( $this->exact_index[ $method . ' ' . $path ] );

        $family = $this->route_family( $path );
        if ( str_contains( $family, '(' ) ) $family = '*';
        foreach ( $this->dynamic_index[ $this->route_namespace( $path ) . '|' . $method . '|' . $family ] ?? [] as $candidate ) {
            if ( $this->entries[ $candidate['index'] ]['path'] === $path ) return true;
        }
        return false;
    }

    private function companions() {
        if ( $this->companions === null ) {
            $this->companions = new IARF_Route_Policy_Companions( $this, $this->managed_namespaces() );
        }
        return $this->companions;
    }

    private function find_for_method( string $method, string $route ) {
        $exact_key = $method . ' ' . $route;
        if ( isset( $this->exact_index[ $exact_key ] ) ) {
            return $this->entries[ $this->exact_index[ $exact_key ] ];
        }

        $namespace = $this->route_namespace( $route );
        $family = $this->route_family( $route );
        $candidate_keys = [
            $namespace . '|' . $method . '|' . $family,
            $namespace . '|' . $method . '|*',
        ];
        foreach ( $candidate_keys as $key ) {
            foreach ( $this->dynamic_index[ $key ] ?? [] as $candidate ) {
                if ( preg_match( $candidate['pattern'], $route ) === 1 ) {
                    return $this->entries[ $candidate['index'] ];
                }
            }
        }

        return null;
    }

    /**
     * Return all structural and classification failures without throwing.
     */
    public function validate() {
        $errors = [];
        if ( $this->schema_version !== 1 ) $errors[] = 'schema_version must be 1';
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}\.\d+$/', $this->policy_version ) ) {
            $errors[] = 'policy_version is invalid';
        }
        if ( $this->managed_namespaces === [] ) $errors[] = 'managed_namespaces is empty';
        if ( count( array_unique( $this->managed_namespaces ) ) !== count( $this->managed_namespaces ) ) {
            $errors[] = 'managed_namespaces contains duplicates';
        }

        $managed_namespaces = $this->managed_namespaces();
        $ids = [];
        $identities = [];
        foreach ( $this->entries as $index => $entry ) {
            $label = 'route[' . $index . ']';
            if ( ! is_array( $entry ) ) {
                $errors[] = "{$label} is not an object";
                continue;
            }
            $errors = array_merge( $errors, self::entry_errors( $entry, $managed_namespaces, $label, $ids, $identities ) );
        }

        return array_values( array_unique( $errors ) );
    }

    /**
     * Every check one route row must pass, in the order the reviewed file has always reported them.
     *
     * The Network's own rows and the rows other plugins supply go through this one function, so both
     * meet the same strictness. $ids and $identities hold the rows checked before this one: a repeated
     * id or route identity is reported at the later row.
     *
     * @param array  $entry               One route row.
     * @param array  $managed_namespaces  The namespaces the policy manages.
     * @param string $label               How the row is named in an error.
     * @param array  $ids                 Ids of the rows checked before, by reference.
     * @param array  $identities          Route identities of the rows checked before, by reference.
     * @return string[] Every failure found in this row.
     */
    public static function entry_errors( array $entry, array $managed_namespaces, string $label, array &$ids, array &$identities ): array {
        $errors = [];
    $required = [
        'id',
        'owner',
        'namespace',
        'methods',
        'path',
        'callback',
        'permission_callback',
        'permission_model',
        'auth_class',
        'resource',
        'action',
        'data_class',
        'projection',
        'cache_policy',
        'rate_policy',
        'idempotency',
        'schema',
        'classification_rule',
        'public_mutation',
        'required_capability',
        'service_scope',
    ];
    $auth_classes = [ 'public', 'approved_member', 'self', 'relationship', 'role_capability', 'service' ];
    $permission_models = [ 'public', 'service', 'capability', 'self', 'account_only', 'resource', 'approved_account' ];
    $data_classes = [ 'public', 'member', 'relationship', 'private', 'administrator', 'secret' ];
    $cache_policies = [ 'shared', 'private', 'no-store' ];
    $rate_policies = [
        'public-read',
        'public-write',
        'public-count',
        'member-read',
        'member-write',
        'self-read',
        'self-write',
        'relationship-read',
        'relationship-write',
        'administrator-read',
        'administrator-write',
        'service-authenticated',
        'bounded-download',
			'bounded-upload',
    ];
    $http_methods = [ 'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS' ];
        foreach ( $required as $field ) {
            if ( ! array_key_exists( $field, $entry ) ) $errors[] = "{$label} lacks {$field}";
        }

        $id = (string) ( $entry['id'] ?? '' );
        if ( ! preg_match( '/^[a-f0-9]{20}$/', $id ) ) $errors[] = "{$label} has an invalid id";
        if ( isset( $ids[ $id ] ) ) $errors[] = "{$label} duplicates id {$id}";
        $ids[ $id ] = true;

        $namespace = (string) ( $entry['namespace'] ?? '' );
        $path = (string) ( $entry['path'] ?? '' );
        $methods = array_values( (array) ( $entry['methods'] ?? [] ) );
        if ( ! self::covers_namespace( $managed_namespaces, $namespace ) ) {
            $errors[] = "{$label} uses unmanaged namespace {$namespace}";
        }
        if ( ! str_starts_with( $path, '/' . $namespace ) ) {
            $errors[] = "{$label} path does not start with its namespace";
        }
        if ( $methods === [] || array_diff( $methods, $http_methods ) ) {
            $errors[] = "{$label} has invalid methods";
        }
        if ( $methods !== array_values( array_unique( $methods ) ) ) {
            $errors[] = "{$label} has duplicate methods";
        }

        $identity = implode( '|', [
            $namespace,
            implode( ',', $methods ),
            $path,
            (string) ( $entry['callback'] ?? '' ),
        ] );
        if ( isset( $identities[ $identity ] ) ) $errors[] = "{$label} duplicates {$identity}";
        $identities[ $identity ] = true;

        if ( ! in_array( $entry['auth_class'] ?? '', $auth_classes, true ) ) {
            $errors[] = "{$label} has invalid auth_class";
        }
        if ( ! in_array( $entry['permission_model'] ?? '', $permission_models, true ) ) {
            $errors[] = "{$label} has invalid permission_model";
        }
        if ( ! in_array( $entry['action'] ?? '', IARF_Policy_Action::all(), true ) ) {
            $errors[] = "{$label} has invalid action";
        }
        if ( ! in_array( $entry['data_class'] ?? '', $data_classes, true ) ) {
            $errors[] = "{$label} has invalid data_class";
        }
        if ( ! in_array( $entry['cache_policy'] ?? '', $cache_policies, true ) ) {
            $errors[] = "{$label} has invalid cache_policy";
        }
        if ( ! in_array( $entry['rate_policy'] ?? '', $rate_policies, true ) ) {
            $errors[] = "{$label} has invalid rate_policy";
        }
        if ( ! is_array( $entry['resource'] ?? null ) || empty( $entry['resource']['type'] ) || empty( $entry['resource']['resolver'] ) ) {
            $errors[] = "{$label} has an invalid resource resolver";
        }
        if (
            ! is_array( $entry['schema'] ?? null )
            || ! isset( $entry['schema']['source'], $entry['schema']['request'], $entry['schema']['response'] )
            || ! is_array( $entry['schema']['request'] )
            || ! is_string( $entry['schema']['response'] )
            || ! str_starts_with( $entry['schema']['response'], 'projection:' )
        ) {
            $errors[] = "{$label} has an invalid schema declaration";
        }
        if ( ( $entry['classification_rule'] ?? '' ) === '' || $entry['classification_rule'] === 'fallback' ) {
            $errors[] = "{$label} lacks an explicit classification rule";
        }

        $mutation = (bool) array_intersect( $methods, [ 'POST', 'PUT', 'PATCH', 'DELETE' ] );
        if ( ( $entry['auth_class'] ?? '' ) === 'public' && $mutation && empty( $entry['public_mutation'] ) ) {
            $errors[] = "{$label} has an unacknowledged public mutation";
        }
        if ( ( $entry['auth_class'] ?? '' ) !== 'public' && ( $entry['cache_policy'] ?? '' ) === 'shared' ) {
            $errors[] = "{$label} would shared-cache non-public access";
        }
        if ( ( $entry['cache_policy'] ?? '' ) === 'shared' && ( $entry['data_class'] ?? '' ) !== 'public' ) {
            $errors[] = "{$label} would shared-cache non-public data";
        }
        if ( ( $entry['auth_class'] ?? '' ) === 'service' && empty( $entry['service_scope'] ) ) {
            $errors[] = "{$label} lacks a service scope";
        }
        if ( ( $entry['auth_class'] ?? '' ) === 'role_capability' && empty( $entry['required_capability'] ) ) {
            $errors[] = "{$label} lacks a required capability";
        }
        if (
            ( $entry['auth_class'] ?? '' ) === 'relationship'
            && ( $entry['permission_model'] ?? '' ) === 'account_only'
            && in_array( $entry['resource']['resolver'] ?? '', [ '', 'none', 'collection' ], true )
        ) {
            $errors[] = "{$label} leaves an account-only relationship unresolved";
        }
        // The kernel lets members who are not administrators only view, list,
        // create on or join a collection that names no group, and these
        // resolvers never name one. Anything else on such a row is refused to
        // every member: Library reading progress answered 404 to all of them
        // for four months because only administrators, who bypass the kernel,
        // tried it.
        $action = is_string( $entry['action'] ?? null ) ? $entry['action'] : '';
        if (
            in_array( $entry['auth_class'] ?? '', [ 'approved_member', 'relationship' ], true )
            && is_array( $entry['resource'] ?? null )
            && str_ends_with( (string) ( $entry['resource']['type'] ?? '' ), '_collection' )
            && in_array(
                $entry['resource']['resolver'] ?? '',
                [ '', 'none', 'collection', 'course_collection', 'post_collection' ],
                true
            )
            && ! in_array(
                $action,
                [
                    IARF_Policy_Action::VIEW,
                    IARF_Policy_Action::LIST,
                    IARF_Policy_Action::CREATE,
                    IARF_Policy_Action::JOIN,
                ],
                true
            )
        ) {
            $errors[] = "{$label} asks members for a collection {$action} the policy kernel refuses without a group";
        }

        $pattern = self::route_pattern( $path );
        if ( @preg_match( $pattern, $path ) === false ) {
            $errors[] = "{$label} has an invalid route pattern";
        }
        return $errors;
    }

    private function build_index() {
        foreach ( $this->entries as $index => $entry ) {
            if ( ! is_array( $entry ) ) continue;
            $path = (string) ( $entry['path'] ?? '' );
            $namespace = (string) ( $entry['namespace'] ?? '' );
            $methods = (array) ( $entry['methods'] ?? [] );
            $dynamic = str_contains( $path, '(?P<' );
            foreach ( $methods as $method ) {
                $method = strtoupper( (string) $method );
                if ( ! $dynamic ) {
                    $this->exact_index[ $method . ' ' . $path ] = $index;
                    continue;
                }
                $family = $this->route_family( $path );
                if ( str_contains( $family, '(' ) ) $family = '*';
                $key = $namespace . '|' . $method . '|' . $family;
                $this->dynamic_index[ $key ][] = [
                    'index'   => $index,
                    'pattern' => $this->route_pattern( $path ),
                ];
            }
        }
    }

    public static function route_pattern( $path ) {
        return '~^' . str_replace( '~', '\\~', (string) $path ) . '$~D';
    }

    public static function route_namespace( $route ) {
        $segments = explode( '/', trim( (string) $route, '/' ) );
        if ( count( $segments ) < 2 ) return '';
        return $segments[0] . '/' . $segments[1];
    }

    public static function route_family( $route ) {
        $segments = explode( '/', trim( (string) $route, '/' ) );
        return $segments[2] ?? '';
    }
}

require_once __DIR__ . '/class-route-policy-companions.php';
