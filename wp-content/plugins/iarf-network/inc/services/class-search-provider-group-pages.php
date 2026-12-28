<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Group_Pages extends IARF_Search_Provider_Base {
    protected $key = 'pages';
    protected $result_noun = 'page';
    protected $icon = 'file';
    protected $order = 30;
    protected $scopes = [ 'group' ];
    protected $audience = 'member';

    protected function display_label( $scope ) {
        unset( $scope );
        return _x( 'Group pages', 'search source', 'iarf-network' );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $context, $scope );
        if ( ! $group || empty( $group->id ) ) return false;
        $pages = get_posts( [
            'post_type'        => 'bp_group_page',
            'post_status'      => 'publish',
            'posts_per_page'   => 1,
            'fields'           => 'ids',
            'meta_key'         => '_bp_group_id',
            'meta_value'       => (int) $group->id,
            'suppress_filters' => true,
            'no_found_rows'    => true,
        ] );
        return ! empty( $pages );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $context );
        if ( ! $group ) return [];
        $pages = get_posts( [
            'post_type'              => 'bp_group_page',
            'post_status'            => 'publish',
            'posts_per_page'         => $query->candidate_limit(),
            's'                      => $query->raw(),
            'meta_key'               => '_bp_group_id',
            'meta_value'             => (int) $group->id,
            'suppress_filters'       => true,
            'no_found_rows'          => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => false,
        ] );
        $results = [];
        foreach ( $pages as $page ) {
            $page_type = get_post_meta( $page->ID, '_iarf_page_type', true ) ?: 'standard';
            if ( $page_type === 'heading' ) continue;
            $custom_link = iarf_group_page_normalize_custom_link( get_post_meta( $page->ID, '_iarf_custom_link', true ) );
            if ( $page_type === 'link' && $custom_link === '' ) continue;
            if ( ! $query->matches( $page->post_title, $page->post_content, $page_type ) ) continue;
            $slug = iarf_group_page_navigation_slug( $page, $pages );
            $url = $page_type === 'link' && $custom_link
                ? $custom_link
                : home_url( '/network/groups/' . rawurlencode( $group->slug ) . '/' . rawurlencode( $slug ) . '/' );
            $results[] = $this->result( [
                'id'        => (int) $page->ID,
                'type'      => 'group_page',
                'title'     => $page->post_title,
                'excerpt'   => $query->smart_excerpt( $page->post_content ),
                'url'       => $url,
                'meta'      => $page_type === 'link'
                    /* translators: Search result: a group's menu entry that links elsewhere. */
                    ? __( 'Group link', 'iarf-network' )
                    : __( 'Group page', 'iarf-network' ),
                'score'     => $query->score( $page->post_title, $page->post_content, $page_type, $page->post_modified_gmt ),
                'sort_date' => $page->post_modified_gmt,
            ] );
        }
        return $results;
    }
}
