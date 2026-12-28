<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Versioned cache contract for every managed REST projection.
 */
final class IARF_Cache_Classification_Matrix {
    private $document;

    private function __construct( array $document ) {
        $this->document = $document;
    }

    public static function from_file( $path ) {
        if ( ! is_file( $path ) || ! is_readable( $path ) ) {
            throw new RuntimeException( 'The cache classification matrix is unavailable.' );
        }
        $document = json_decode( (string) file_get_contents( $path ), true );
        if ( ! is_array( $document ) ) {
            throw new RuntimeException( 'The cache classification matrix is invalid JSON.' );
        }
        $matrix = new self( $document );
        $errors = $matrix->validate_document();
        if ( $errors !== [] ) {
            throw new RuntimeException( 'The cache classification matrix failed validation: ' . implode( '; ', $errors ) );
        }
        return $matrix;
    }

    public function contract_version() {
        return (string) $this->document['contract_version'];
    }

    public function resolve( array $entry ) {
        $policy = (string) ( $entry['cache_policy'] ?? 'no-store' );
        $contract = $this->document['policies'][ $policy ] ?? $this->document['policies']['no-store'];
        $resource_type = (string) ( $entry['resource']['type'] ?? '' );
        if ( isset( $this->document['resource_overrides'][ $resource_type ] ) ) {
            $contract = array_replace_recursive(
                $contract,
                $this->document['resource_overrides'][ $resource_type ]
            );
        }
        foreach ( $this->document['route_overrides'] ?? [] as $override ) {
            if ( (string) ( $override['path'] ?? '' ) !== (string) ( $entry['path'] ?? '' ) ) continue;
            unset( $override['path'] );
            $contract = array_replace_recursive( $contract, $override );
        }

        $contract['cache_policy'] = $policy;
        $contract['contract_version'] = $this->contract_version();
        $contract['route_id'] = (string) ( $entry['id'] ?? '' );
        $contract['resource_type'] = $resource_type;
        $contract['data_class'] = (string) ( $entry['data_class'] ?? '' );
        if ( $policy === 'no-store' && ( $entry['data_class'] ?? '' ) === 'secret' ) {
            $contract['classification'] = 'secret';
        } elseif ( $policy === 'no-store' ) {
            $contract['classification'] = 'private';
        }
        return $contract;
    }

    public function validate_inventory( IARF_Route_Policy_Inventory $inventory ) {
        $errors = [];
        foreach ( $inventory->entries() as $index => $entry ) {
            $contract = $this->resolve( $entry );
            $label = 'route[' . $index . ']';
            foreach ( [
                'classification', 'key_dimensions', 'browser_ttl', 'shared_ttl',
                'stale_while_revalidate', 'stale_if_error', 'invalidation',
                'stampede', 'validators',
            ] as $field ) {
                if ( ! array_key_exists( $field, $contract ) ) {
                    $errors[] = "{$label} cache contract lacks {$field}";
                }
            }
            $policy = (string) ( $entry['cache_policy'] ?? '' );
            $methods = (array) ( $entry['methods'] ?? [] );
            if ( $policy === 'shared' ) {
                if ( ( $entry['auth_class'] ?? '' ) !== 'public' || ( $entry['data_class'] ?? '' ) !== 'public' ) {
                    $errors[] = "{$label} shared contract is not public";
                }
                if ( array_diff( $methods, [ 'GET', 'HEAD' ] ) ) {
                    $errors[] = "{$label} shared contract is not read-only";
                }
                if ( (int) $contract['shared_ttl'] <= 0 ) {
                    $errors[] = "{$label} shared contract lacks a positive edge TTL";
                }
            } else {
                if ( (int) $contract['shared_ttl'] !== 0 ) {
                    $errors[] = "{$label} non-shared contract has an edge TTL";
                }
            }
            if ( $policy === 'private' && ! in_array( 'viewer_user_id', $contract['key_dimensions'], true ) ) {
                $errors[] = "{$label} private contract lacks viewer identity";
            }
            if ( $policy === 'no-store' && $contract['validators'] !== [] ) {
                $errors[] = "{$label} no-store contract declares validators";
            }
        }
        return array_values( array_unique( $errors ) );
    }

    private function validate_document() {
        $errors = [];
        if ( (int) ( $this->document['schema_version'] ?? 0 ) !== 1 ) {
            $errors[] = 'schema_version must be 1';
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}\.\d+$/', (string) ( $this->document['contract_version'] ?? '' ) ) ) {
            $errors[] = 'contract_version is invalid';
        }
        foreach ( [ 'shared', 'private', 'no-store' ] as $policy ) {
            if ( ! is_array( $this->document['policies'][ $policy ] ?? null ) ) {
                $errors[] = "policy {$policy} is missing";
            }
        }
        if ( ! is_array( $this->document['resource_overrides'] ?? null ) ) {
            $errors[] = 'resource_overrides must be an object';
        }
        if ( ! is_array( $this->document['route_overrides'] ?? null ) ) {
            $errors[] = 'route_overrides must be an array';
        }
        return $errors;
    }
}
