<?php
/**
 * Authorization-aware orchestration for global and in-group ecosystem search.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Search_Service {
    const CONTRACT_VERSION = 2;
    const MAX_MERGED_RESULTS = 60;
    /**
     * Search all eligible providers, or return provider metadata for an empty term.
     *
     * @return array|WP_Error
     */
    public function search(
        IARF_Search_Query $query,
        IARF_Search_Access_Context $context,
        $group = null
    ) {
        $started = microtime( true );
        $request_id = wp_generate_uuid4();
        $scope = $query->scope();

        if ( $scope === 'group' && ( ! $group || empty( $group->id ) ) ) {
            return new WP_Error( 'search_group_not_found', 'The requested group was not found.', [ 'status' => 404 ] );
        }
        if ( $query->validation_error() !== '' ) {
            return new WP_Error(
                'search_invalid_query',
                $query->validation_error(),
                [ 'status' => 400, 'request_id' => $request_id ]
            );
        }
        if ( ! $query->is_empty() && ! $query->has_positive_terms() ) {
            return new WP_Error(
                'search_positive_term_required',
                'Add at least one term or quoted phrase to search.',
                [ 'status' => 400, 'request_id' => $request_id ]
            );
        }

        $registry = $this->registry( $context, $scope, $group, $request_id );
        $response = $this->empty_response();
        $response['meta'] = [
            'contract_version' => self::CONTRACT_VERSION,
            'request_id'       => $request_id,
            'scope'            => $scope,
            'group_id'         => $scope === 'group' ? (int) $group->id : null,
            'group_name'       => $scope === 'group' ? sanitize_text_field( $group->name ?? '' ) : '',
            'actor_class'      => $context->actor_class(),
            'minimum_length'   => $query->minimum_length(),
            'per_provider'     => $query->per_provider(),
            'page'             => $query->page(),
            'providers'        => array_values( array_map(
                static function( $entry ) {
                    return $entry['descriptor'];
                },
                $registry
            ) ),
            'provider_status'  => [],
            'total'            => 0,
            'duration_ms'      => 0,
            'input_state'      => $query->is_empty() ? 'empty' : 'ready',
        ];

        if ( $query->is_empty() ) {
            $response['meta']['duration_ms'] = $this->elapsed_ms( $started );
            return $response;
        }
        if ( ! $query->is_executable() ) {
            $response['meta']['input_state'] = 'too_short';
            $response['meta']['duration_ms'] = $this->elapsed_ms( $started );
            return $response;
        }

        $selected = $this->selected_entries( $registry, $query->requested_providers() );
        $all_results = [];

        foreach ( $registry as $key => $entry ) {
            if ( ! isset( $selected[ $key ] ) ) {
                $response['meta']['provider_status'][] = [
                    'key'         => $key,
                    'status'      => 'not_selected',
                    'count'       => 0,
                    'has_more'    => false,
                    'limited'     => false,
                    'duration_ms' => 0,
                ];
                continue;
            }

            $provider_started = microtime( true );
            $normalized = [];
            $status = 'complete';
            $raw_count = 0;
            $has_more = false;
            $limited = false;
            try {
                $raw_results = $entry['provider']->search( $query, $context, $group );
                if ( is_wp_error( $raw_results ) ) {
                    throw new RuntimeException( 'Provider returned an error.' );
                }
                $raw_candidates = (array) $raw_results;
                $raw_count = count( $raw_candidates );
                $candidate_limit = $query->candidate_limit();
                $limited = $raw_count >= $candidate_limit
                    || ( method_exists( $entry['provider'], 'search_truncated' ) && $entry['provider']->search_truncated() );
                foreach ( array_slice( $raw_candidates, 0, $candidate_limit ) as $raw_result ) {
                    $result = IARF_Search_Result::normalize( $raw_result, $entry['descriptor'] );
                    if ( $result !== null ) $normalized[] = $result;
                }
                usort( $normalized, [ __CLASS__, 'compare_results' ] );
                $normalized = $this->deduplicate_results( $normalized );
                $has_more = count( $normalized ) > $query->result_offset() + $query->per_provider();
                $normalized = array_slice( $normalized, $query->result_offset(), $query->per_provider() );
            } catch ( Throwable $error ) {
                $status = 'unavailable';
                $normalized = [];
                $has_more = false;
                error_log( sprintf(
                    '[IARF search] provider=%s request=%s failure=%s',
                    $key,
                    $request_id,
                    get_class( $error )
                ) );
            }

            $all_results = array_merge( $all_results, $normalized );
            $response['meta']['provider_status'][] = [
                'key'         => $key,
                'status'      => $status,
                'count'       => count( $normalized ),
                'has_more'    => $has_more,
                'limited'     => $limited,
                'duration_ms' => $this->elapsed_ms( $provider_started ),
            ];
        }

        usort( $all_results, [ __CLASS__, 'compare_results' ] );
        $all_results = $this->deduplicate_results( $all_results );
        $all_results = array_slice( $all_results, 0, self::MAX_MERGED_RESULTS );
        $response['results'] = array_map( [ 'IARF_Search_Result', 'public_projection' ], $all_results );
        $response['meta']['total'] = count( $response['results'] );
        $response['meta']['duration_ms'] = $this->elapsed_ms( $started );

        /**
         * Emits aggregate operational data only. The raw query and result payloads
         * are intentionally excluded because both can contain personal data.
         */
        do_action( 'iarf_search_metrics', [
            'request_id'      => $request_id,
            'scope'           => $scope,
            'actor_class'     => $context->actor_class(),
            'query_length'    => mb_strlen( $query->raw() ),
            'provider_status' => $response['meta']['provider_status'],
            'total'           => $response['meta']['total'],
            'duration_ms'     => $response['meta']['duration_ms'],
        ] );

        return $response;
    }

    /**
     * Resolve first-party and adapter providers to authorized descriptors.
     */
    private function registry( IARF_Search_Access_Context $context, $scope, $group, $request_id ) {
        $providers = [
            new IARF_Search_Provider_Posts(),
            new IARF_Search_Provider_Courses(),
            new IARF_Search_Provider_Groups(),
            new IARF_Search_Provider_Members(),
            new IARF_Search_Provider_Activity(),
            new IARF_Search_Provider_Messages(),
            new IARF_Search_Provider_Drive(),
            new IARF_Search_Provider_Group_Pages(),
            new IARF_Search_Provider_Meetings(),
            new IARF_Search_Provider_Group_Documents(),
        ];

        /**
         * The Calendar and the Library register adapters here. Providers receive the
         * immutable query and server-derived actor context, never client claims.
         */
        $providers = apply_filters(
            'iarf_network_search_providers',
            $providers,
            $context,
            $scope,
            $group
        );

        $registry = [];
        foreach ( (array) $providers as $provider ) {
            if ( ! $provider instanceof IARF_Search_Provider ) continue;
            try {
                $descriptor = $provider->descriptor( $context, $scope, $group );
            } catch ( Throwable $error ) {
                error_log( sprintf(
                    '[IARF search] provider descriptor request=%s failure=%s',
                    $request_id,
                    get_class( $error )
                ) );
                continue;
            }
            if ( ! is_array( $descriptor ) ) continue;

            $descriptor = $this->normalize_descriptor( $descriptor, $scope );
            $key = $descriptor['key'];
            if ( $key === '' || isset( $registry[ $key ] ) ) continue;
            $registry[ $key ] = [
                'provider'   => $provider,
                'descriptor' => $descriptor,
            ];
        }

        uasort( $registry, static function( $left, $right ) {
            $order = (int) $left['descriptor']['order'] <=> (int) $right['descriptor']['order'];
            return $order !== 0
                ? $order
                : strcmp( $left['descriptor']['key'], $right['descriptor']['key'] );
        } );
        return $registry;
    }

    /**
     * Provider metadata is an extension boundary and is returned to clients.
     * Project only the documented scalar contract even for third-party adapters.
     */
    private function normalize_descriptor( array $descriptor, $scope ) {
        $plain = static function( $value, $length ) {
            $value = sanitize_text_field( (string) $value );
            return mb_substr( $value, 0, (int) $length );
        };
        $key = sanitize_key( $descriptor['key'] ?? '' );
        $label = $plain( $descriptor['label'] ?? '', 80 );
        if ( $label === '' && $key !== '' ) {
            $label = ucwords( str_replace( [ '-', '_' ], ' ', $key ) );
        }
        return [
            'key'              => $key,
            'label'            => $label,
            'result_noun'      => $plain( $descriptor['result_noun'] ?? 'result', 50 ),
            'icon'             => sanitize_key( $descriptor['icon'] ?? 'search' ),
            'owner'            => sanitize_key( $descriptor['owner'] ?? 'extension' ),
            'contract_version' => max( 1, min( 100, (int) ( $descriptor['contract_version'] ?? 1 ) ) ),
            'order'            => max( 0, min( 1000, (int) ( $descriptor['order'] ?? 100 ) ) ),
            'default_enabled'  => ! empty( $descriptor['default_enabled'] ),
            'scope'            => $scope === 'group' ? 'group' : 'global',
            'cache'            => 'no-store',
            'execution'        => ( $descriptor['execution'] ?? '' ) === 'remote' ? 'remote' : 'local',
            'description'      => $plain( $descriptor['description'] ?? '', 200 ) ?: $this->source_description( $key, $scope ),
        ];
    }

    /**
     * The line the search dialog shows under a source. The plugin's wording is neutral; a site that wants its own
     * words replaces them through the iarf_search_source_description filter.
     */
    private function source_description( string $key, $scope ): string {
        $group      = 'group' === $scope;
        $short_name = function_exists( 'iarf_network_identity' ) ? (string) ( iarf_network_identity()['short_name'] ?? '' ) : '';
        $text       = match ( $key ) {
            'posts' => sprintf(
                /* translators: %s: short name of the organisation. */
                __( 'News, reports, and public %s pages.', 'iarf-network' ),
                $short_name
            ),
            'events'    => $group ? __( 'Events connected with this group.', 'iarf-network' ) : __( 'Webinars, meetings, and calendar events.', 'iarf-network' ),
            'library'   => $group ? __( 'Library resources connected with this group.', 'iarf-network' ) : __( 'Books, papers, recordings, and resources.', 'iarf-network' ),
            'courses'   => __( 'Courses, sessions, and learning materials.', 'iarf-network' ),
            'groups'    => __( 'Working groups, chapters, and communities.', 'iarf-network' ),
            'activity'  => $group ? __( 'Visible posts, updates, and replies in this group.', 'iarf-network' ) : __( 'Visible Network posts, updates, and replies.', 'iarf-network' ),
            'members'   => __( 'Approved people and available profile details.', 'iarf-network' ),
            'messages'  => __( 'Only conversations in which you participate.', 'iarf-network' ),
            'gdrive'    => __( 'Files available through the drive.', 'iarf-network' ),
            'documents' => $group ? __( 'Files stored in this group’s connected folders.', 'iarf-network' ) : __( 'Files available through connected folders.', 'iarf-network' ),
            'pages'     => $group ? __( 'Published information pages for this group.', 'iarf-network' ) : __( 'Published information pages.', 'iarf-network' ),
            'meetings'  => $group ? __( 'Meeting records, agendas, and materials for this group.', 'iarf-network' ) : __( 'Meeting records and related materials.', 'iarf-network' ),
            default     => '',
        };
        // Replaces the sentence under a search source, by the source's key and scope.
        return (string) apply_filters( 'iarf_search_source_description', $text, $key, $scope );
    }

    private function selected_entries( array $registry, array $requested ) {
        if ( ! empty( $requested ) ) {
            return array_intersect_key( $registry, array_fill_keys( $requested, true ) );
        }
        return array_filter( $registry, static function( $entry ) {
            return ! empty( $entry['descriptor']['default_enabled'] );
        } );
    }

    private function empty_response() {
        return [
            'results' => [],
        ];
    }

    public static function compare_results( $left, $right ) {
        $score = (float) ( $right['_score'] ?? 0 ) <=> (float) ( $left['_score'] ?? 0 );
        if ( $score !== 0 ) return $score;
        $provider = (int) ( $left['_provider_order'] ?? 100 ) <=> (int) ( $right['_provider_order'] ?? 100 );
        if ( $provider !== 0 ) return $provider;
        $date = (int) ( $right['_sort_date'] ?? 0 ) <=> (int) ( $left['_sort_date'] ?? 0 );
        if ( $date !== 0 ) return $date;
        return strcmp( (string) ( $left['id'] ?? '' ), (string) ( $right['id'] ?? '' ) );
    }

    /**
     * A result is identified by its provider and its own id. Messages and replies in one
     * conversation share an address and a title, so those alone do not make a duplicate.
     */
    private function deduplicate_results( array $results ) {
        $seen = [];
        $unique = [];
        foreach ( $results as $result ) {
            $url = strtolower( untrailingslashit( (string) ( $result['url'] ?? '' ) ) );
            $fingerprint = md5( implode( '|', [
                (string) ( $result['provider'] ?? '' ),
                (string) ( $result['resource_id'] ?? '' ),
                $url,
                IARF_Search_Query::normalize_text( $result['title'] ?? '' ),
            ] ) );
            if ( isset( $seen[ $fingerprint ] ) ) continue;
            $seen[ $fingerprint ] = true;
            $unique[] = $result;
        }
        return $unique;
    }

    private function elapsed_ms( $started ) {
        return round( max( 0, ( microtime( true ) - (float) $started ) * 1000 ), 1 );
    }
}
