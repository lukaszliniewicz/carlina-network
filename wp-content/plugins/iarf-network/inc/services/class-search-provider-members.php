<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Members extends IARF_Search_Provider_Base {
    protected $key = 'members';
    protected $result_noun = 'member';
    protected $icon = 'user';
    protected $order = 80;
    protected $scopes = [ 'global' ];
    protected $audience = 'member';

    protected function display_label( $scope ) {
        unset( $scope );
        return _x( 'Members', 'search source', 'iarf-network' );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $context, $scope, $group );
        return class_exists( 'BP_User_Query' );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $group );
        $viewer_id = (int) $context->user_id();
        // Stored names keep their letters, so the term is searched as typed and as folded.
        $candidates = [];
        foreach ( $query->database_forms( $query->strongest_term() ) as $form ) {
            $user_query = new BP_User_Query( [
                'search_terms'    => $form,
                'per_page'        => $query->candidate_limit(),
                'type'            => 'alphabetical',
                'populate_extras' => true,
            ] );
            foreach ( (array) $user_query->results as $candidate ) {
                $candidates[ (int) ( $candidate->ID ?? 0 ) ] = $candidate;
            }
        }

        $results = [];
        foreach ( $candidates as $candidate ) {
            $user_id = (int) ( $candidate->ID ?? 0 );
            if ( $user_id <= 0 ) continue;
            if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) continue;
            $user = get_userdata( $user_id );
            if ( ! $user || ! empty( $user->spam ) || ! empty( $user->deleted ) ) continue;
            $slug = (string) ( $user->user_nicename ?: $user_id );
            $meta = '@' . $slug;
            if ( ! $query->matches( $user->display_name, '', $meta ) ) continue;

            $image = class_exists( 'IARF_User_Avatar_Media_Service' )
                ? IARF_User_Avatar_Media_Service::get_user_avatar_url( $user_id, 'thumb' )
                : '';
            if ( $image === '' && function_exists( 'bp_core_fetch_avatar' ) ) {
                $image = bp_core_fetch_avatar( [
                    'item_id' => $user_id,
                    'object'  => 'user',
                    'type'    => 'thumb',
                    'html'    => false,
                ] );
            }

            $last_active = '';
            if ( function_exists( 'bp_get_user_last_activity' ) ) {
                $last_active = (string) bp_get_user_last_activity( $user_id );
            }
            // Others see when a member was last active only while the member shows when they are online. The sort
            // key below stays internal to the search, so the order can still follow activity.
            $shows_last_active = function_exists( 'iarf_member_shows_last_activity' )
                && iarf_member_shows_last_activity( $user_id, $viewer_id );
            $results[] = $this->result( [
                'id'          => $user_id,
                'type'        => 'member',
                'title'       => $user->display_name,
                'excerpt'     => $meta,
                'url'         => home_url( '/network/members/' . rawurlencode( $slug ) . '/' ),
                'image'       => $image,
                'image_alt'   => '',
                'image_shape' => 'circle',
                'meta'        => $shows_last_active && $last_active && function_exists( 'bp_core_time_since' )
                    ? sprintf(
                        /* translators: %s: when the member was last active, such as "2 days ago". */
                        __( 'Active %s', 'iarf-network' ),
                        bp_core_time_since( $last_active )
                    )
                    : __( 'Network member', 'iarf-network' ),
                'score'       => $query->score( $user->display_name, '', $meta, $last_active ),
                'sort_date'   => $last_active,
            ] );
        }
        return $results;
    }
}
