<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Posts extends IARF_Search_Provider_Base {
    protected $key = 'posts';
    protected $result_noun = 'content';
    protected $icon = 'newspaper';
    protected $order = 20;
    protected $scopes = [ 'global' ];
    protected $audience = 'public';

    protected function display_label( $scope ) {
        unset( $scope );
        return _x( 'Articles & pages', 'search source', 'iarf-network' );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $context, $group );
        if ( ! class_exists( 'WP_Query' ) ) return [];

        $candidate_limit = $query->candidate_limit();
        $wp_query = new WP_Query( [
            'post_type'              => [ 'post', 'page' ],
            'post_status'            => 'publish',
            'post_password'          => '',
            // WordPress can apply the complete quoted/excluded expression in
            // its indexed title/excerpt/content candidate query. Shared
            // matching below then keeps semantics identical to every provider.
            's'                      => $query->raw(),
            'posts_per_page'         => $candidate_limit,
            'ignore_sticky_posts'    => true,
            'no_found_rows'          => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => false,
        ] );

        $results = [];
        foreach ( (array) $wp_query->posts as $post ) {
            if ( post_password_required( $post ) ) continue;
            $title = wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES );
            $source = has_excerpt( $post ) ? get_the_excerpt( $post ) : $post->post_content;
            $type_object = get_post_type_object( $post->post_type );
            $type_label = $type_object && isset( $type_object->labels->singular_name )
                ? $type_object->labels->singular_name
                : ucfirst( $post->post_type );
            if ( ! $query->matches( $title, $source, $type_label ) ) continue;

            $image = null;
            $srcset = '';
            $width = 0;
            $height = 0;
            $thumbnail_id = get_post_thumbnail_id( $post );
            if ( $thumbnail_id ) {
                $image_data = wp_get_attachment_image_src( $thumbnail_id, 'thumbnail' );
                if ( $image_data ) {
                    $image = $image_data[0];
                    $width = (int) $image_data[1];
                    $height = (int) $image_data[2];
                    $srcset = (string) wp_get_attachment_image_srcset( $thumbnail_id, 'thumbnail' );
                }
            }

            $results[] = $this->result( [
                'id'            => (int) $post->ID,
                'type'          => $post->post_type,
                'title'         => $title,
                'excerpt'       => $query->smart_excerpt( $source ),
                'url'           => get_permalink( $post ),
                'image'         => $image,
                'image_srcset'  => $srcset,
                'image_width'   => $width,
                'image_height'  => $height,
                'image_alt'     => $title,
                'image_shape'   => 'square',
                'meta'          => $type_label . ' · ' . get_the_date( '', $post ),
                'score'         => $query->score( $title, $source, $type_label, $post->post_date_gmt ),
                'sort_date'     => $post->post_date_gmt,
            ] );
        }
        return $results;
    }
}
