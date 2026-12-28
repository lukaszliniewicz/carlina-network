<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Route policy rows that other plugins and the site supply through the `iarf_route_policy_entries` filter.
 *
 * The inventory file holds the Network's own routes, and they always answer first. This layer is asked only
 * for a route the file does not list, so a request for a Network route does no extra work.
 *
 * A supplied row is used only when it passes the checks every inventory row passes, and only for the route
 * its own path names. A row that describes a route the file already lists is refused, and so is a row that
 * another supplied row also lists, or a request that two supplied rows both match. Each refusal is logged.
 * The outcome does not depend on the order in which plugins were loaded: the file's rows win by position,
 * and a contested route is refused for every row that claims it.
 *
 * The rows are gathered once per request. Only the row a request matches is validated, so a request never
 * validates the whole set.
 */
final class IARF_Route_Policy_Companions {
    /**
     * Filter for route rows other plugins supply. It receives the rows gathered so far, a list, and returns
     * that list with the plugin's own rows added. A row has the shape of a row in the inventory file.
     */
    public const FILTER = 'iarf_route_policy_entries';

    private IARF_Route_Policy_Inventory $core;
    private array $managed_namespaces;
    private ?array $rows = null;
    private array $exact = [];
    private array $dynamic = [];
    private array $refused_exact = [];
    private array $refused_dynamic = [];

    public function __construct( IARF_Route_Policy_Inventory $core, array $managed_namespaces ) {
        $this->core = $core;
        $this->managed_namespaces = $managed_namespaces;
    }

    /**
     * The supplied row for a normalised method and route, or null when no supplied row admits it.
     */
    public function find( string $method, string $route ) {
        $entry = $this->find_for_method( $method, $route );
        // As the inventory does: a HEAD request has the GET row and its checks.
        if ( $entry === null && $method === 'HEAD' ) $entry = $this->find_for_method( 'GET', $route );
        return $entry;
    }

    private function find_for_method( string $method, string $route ) {
        $this->gather();
        $key = $method . ' ' . $route;
        if ( isset( $this->refused_exact[ $key ] ) ) return null;
        if ( isset( $this->exact[ $key ] ) ) return $this->accept( $this->exact[ $key ] );

        foreach ( $this->refused_dynamic as $refused ) {
            if ( $refused['method'] === $method && preg_match( $refused['pattern'], $route ) === 1 ) return null;
        }

        $namespace = IARF_Route_Policy_Inventory::route_namespace( $route );
        $family = IARF_Route_Policy_Inventory::route_family( $route );
        $matches = [];
        foreach ( [ $namespace . '|' . $method . '|' . $family, $namespace . '|' . $method . '|*' ] as $bucket ) {
            foreach ( $this->dynamic[ $bucket ] ?? [] as $candidate ) {
                if ( preg_match( $candidate['pattern'], $route ) === 1 ) $matches[ $candidate['position'] ] = true;
            }
        }
        if ( count( $matches ) === 0 ) return null;
        if ( count( $matches ) > 1 ) {
            $this->refuse( 'ambiguous_route', (string) $route, $this->rows[ array_key_first( $matches ) ] );
            return null;
        }
        return $this->accept( array_key_first( $matches ) );
    }

    /**
     * Ask the filter for the rows once per request and index them without validating them.
     */
    private function gather(): void {
        if ( $this->rows !== null ) return;
        $this->rows = [];
        if ( ! function_exists( 'apply_filters' ) ) return;

        /**
         * Filters the route policy rows that plugins and the site add for routes the Network does not list. Return
         * the list received with your rows added, each shaped like a row of the inventory file. A row is used only in a
         * namespace the policy manages, and `iarf_route_policy_namespaces` adds one.
         */
        $supplied = apply_filters( self::FILTER, [] );
        if ( ! is_array( $supplied ) ) {
            $this->refuse( 'filter_did_not_return_a_list', '' );
            return;
        }
        $this->rows = array_values( $supplied );
        $this->index();
    }

    private function index(): void {
        $keys_of = [];
        $claims = [];
        foreach ( $this->rows as $position => $row ) {
            if ( ! $this->has_route_shape( $row ) ) {
                $this->refuse( 'not_a_route_row', (string) $position );
                continue;
            }
            $path = $row['path'];
            $keys = [];
            foreach ( array_unique( array_map( 'strtoupper', array_map( 'strval', $row['methods'] ) ) ) as $method ) {
                if ( $this->core->has_row_for_path( $method, $path ) ) {
                    $this->refuse( 'describes_a_network_route', (string) $position, $row );
                    continue 2;
                }
                $keys[] = $method . ' ' . $path;
            }
            $keys_of[ $position ] = $keys;
            foreach ( $keys as $key ) {
                $claims[ $key ][] = $position;
            }
        }

        foreach ( $keys_of as $position => $keys ) {
            $row = $this->rows[ $position ];
            $contested = false;
            foreach ( $keys as $key ) {
                if ( count( $claims[ $key ] ) > 1 ) $contested = true;
            }
            if ( $contested ) {
                $this->refuse( 'listed_by_more_than_one_row', (string) $position, $row );
                foreach ( $keys as $key ) {
                    $this->refused_exact[ $key ] = true;
                }
                $this->remember_refused_dynamic( $row );
                continue;
            }
            foreach ( $keys as $key ) {
                [ $method, $path ] = explode( ' ', $key, 2 );
                if ( ! str_contains( $path, '(?P<' ) ) {
                    $this->exact[ $key ] = $position;
                    continue;
                }
                $family = IARF_Route_Policy_Inventory::route_family( $path );
                if ( str_contains( $family, '(' ) ) $family = '*';
                $bucket = IARF_Route_Policy_Inventory::route_namespace( $path ) . '|' . $method . '|' . $family;
                $this->dynamic[ $bucket ][] = [
                    'position' => $position,
                    'pattern'  => IARF_Route_Policy_Inventory::route_pattern( $path ),
                ];
            }
        }
    }

    private function remember_refused_dynamic( array $row ): void {
        if ( ! str_contains( (string) $row['path'], '(?P<' ) ) return;
        foreach ( $row['methods'] as $method ) {
            $this->refused_dynamic[] = [
                'method'  => strtoupper( (string) $method ),
                'pattern' => IARF_Route_Policy_Inventory::route_pattern( (string) $row['path'] ),
            ];
        }
    }

    /**
     * Only the shape needed to index a row; every other check runs on the row a request matches.
     */
    private function has_route_shape( $row ): bool {
        if ( ! is_array( $row ) || ! is_string( $row['path'] ?? null ) || ! is_string( $row['namespace'] ?? null ) ) return false;
        if ( ! is_array( $row['methods'] ?? null ) || $row['methods'] === [] ) return false;
        foreach ( $row['methods'] as $method ) {
            if ( ! is_string( $method ) ) return false;
        }
        return true;
    }

    /**
     * The matched row, when it passes every inventory check; otherwise a refusal, logged.
     *
     * @return array|null
     */
    private function accept( int $position ) {
        $row = $this->rows[ $position ];
        $ids = [];
        $identities = [];
        $errors = IARF_Route_Policy_Inventory::entry_errors( $row, $this->managed_namespaces, 'route[' . $position . ']', $ids, $identities );
        if ( $errors !== [] ) {
            $this->refuse( 'fails_route_checks', (string) $position, $row );
            return null;
        }
        return $row;
    }

    /**
     * Log a refusal with the reason and the route as the inventory names it; a row's parameters are shown as {name}.
     *
     * @param array|null $detail The row concerned, when there is one.
     */
    private function refuse( string $reason, string $where, ?array $detail = null ): void {
        $route = '';
        $method = '';
        if ( is_array( $detail ) && is_string( $detail['path'] ?? null ) ) {
            $route = (string) preg_replace( '/\(\?P<(\w+)>(?:[^()]|\([^()]*\))*\)/', '{$1}', $detail['path'] );
            $method = is_array( $detail['methods'] ?? null ) ? implode( ',', array_filter( $detail['methods'], 'is_string' ) ) : '';
        }
        if ( ! function_exists( 'iarf_security_audit_event' ) ) {
            error_log( '[IARF security] route policy row refused: ' . $reason . ' (' . $where . ')' );
            return;
        }
        iarf_security_audit_event( 'route_policy_row_refused', [
            'reason'         => $reason,
            'route'          => $route,
            'method'         => $method,
            'policy_version' => $this->core->policy_version(),
        ] );
    }
}
