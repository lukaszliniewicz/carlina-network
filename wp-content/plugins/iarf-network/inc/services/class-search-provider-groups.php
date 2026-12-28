<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Groups extends IARF_Search_Provider_Base {
    protected $key = 'groups';
    protected $result_noun = 'group';
    protected $icon = 'users';
    protected $order = 60;
    protected $scopes = [ 'global' ];
    protected $audience = 'member';

    protected function display_label( $scope ) {
        unset( $scope );
        return _x( 'Groups', 'search source', 'iarf-network' );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $context, $scope, $group );
        return function_exists( 'groups_get_groups' );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $group );
        // Stored names keep their letters, so the term is searched as typed and as folded.
        $candidates = [];
        foreach ( $query->database_forms( $query->strongest_term() ) as $form ) {
            $response = groups_get_groups( [
                'search_terms'   => $form,
                'per_page'       => $query->candidate_limit(),
                'show_hidden'    => true,
                'populate_extras'=> true,
                'orderby'        => 'last_activity',
                'order'          => 'DESC',
            ] );
            foreach ( (array) ( $response['groups'] ?? [] ) as $candidate ) {
                $candidates[ (int) $candidate->id ] = $candidate;
            }
        }
        $results = [];
        foreach ( $candidates as $candidate ) {
            if ( ! $context->can_discover_group( $candidate ) ) continue;
            $description = wp_strip_all_tags( $candidate->description ?? '' );
            $status = sanitize_key( (string) ( $candidate->status ?? '' ) );
            $status_label = self::visibility_label( $status );
            // Match the stored visibility and the reader's word for it.
            $status_search = trim( $status . ' ' . $status_label );
            if ( ! $query->matches( $candidate->name, $description, $status_search ) ) continue;

            $image = class_exists( 'IARF_Group_Avatar_Derivative_Service' )
                ? IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( (int) $candidate->id, 'thumb' )
                : bp_core_fetch_avatar( [
                    'item_id' => (int) $candidate->id,
                    'object'  => 'group',
                    'type'    => 'thumb',
                    'html'    => false,
                ] );
            $member_count = isset( $candidate->total_member_count ) ? (int) $candidate->total_member_count : 0;
            $members = sprintf(
                /* translators: %d: number of group members. */
                _n( '%d member', '%d members', $member_count, 'iarf-network' ),
                $member_count
            );
            $results[] = $this->result( [
                'id'          => (int) $candidate->id,
                'type'        => 'group',
                'title'       => $candidate->name,
                'excerpt'     => $query->smart_excerpt( $description ),
                'url'         => home_url( '/network/groups/' . rawurlencode( $candidate->slug ) . '/' ),
                'image'       => $image,
                'image_alt'   => '',
                'image_shape' => 'circle',
                'meta'        => implode( ' · ', array_filter( [ $status_label, $members ] ) ),
                'score'       => $query->score( $candidate->name, $description, $status_search, $candidate->last_activity ?? '' ),
                'sort_date'   => $candidate->last_activity ?? '',
            ] );
        }
        return $results;
    }

    /**
     * A group's visibility as the search result shows it.
     *
     * @param string $status BuddyPress group status key.
     * @return string Translated label; an unknown status keeps its stored word.
     */
    private static function visibility_label( $status ) {
        switch ( $status ) {
            case 'public':
                return _x( 'Public', 'group visibility', 'iarf-network' );
            case 'private':
                return _x( 'Private', 'group visibility', 'iarf-network' );
            case 'hidden':
                return _x( 'Hidden', 'group visibility', 'iarf-network' );
            default:
                return ucfirst( str_replace( [ '-', '_' ], ' ', $status ) );
        }
    }
}
