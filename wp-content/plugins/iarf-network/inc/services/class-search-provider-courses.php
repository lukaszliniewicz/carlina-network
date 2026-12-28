<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Courses extends IARF_Search_Provider_Base {
    protected $key = 'courses';
    protected $result_noun = 'course';
    protected $icon = 'graduation';
    protected $order = 50;
    protected $scopes = [ 'global' ];
    protected $audience = 'public';

    protected function display_label( $scope ) {
        unset( $scope );
        return _x( 'Courses', 'search source', 'iarf-network' );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $context, $scope, $group );
        return class_exists( 'IARF_Course_Service' ) && class_exists( 'IARF_LMS_Access_Policy' );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $group );
        // Search reads the course cards, so a published course's snapshot is read once per revision.
        $courses = ( new IARF_Course_Service() )->get_courses(
            'catalog',
            $context->effective_user_id(),
            [ 'candidate_limit' => $query->candidate_limit(), 'fields' => 'card' ]
        );
        $results = [];
        foreach ( (array) $courses as $course ) {
            if ( empty( $course->capabilities['can_view_overview'] ) ) continue;
            $contributors = [];
            foreach ( (array) ( $course->contributors ?? [] ) as $contributor ) {
                $contributor = (array) $contributor;
                $name = $contributor['display_name'] ?? $contributor['name'] ?? '';
                if ( $name !== '' ) $contributors[] = $name;
            }
            $meta_search = implode( ' ', [
                $course->type ?? '',
                $course->status ?? '',
                implode( ' ', $contributors ),
            ] );
            if ( ! $query->matches( $course->title ?? '', $course->description ?? '', $meta_search ) ) continue;

            $image = '';
            $srcset = '';
            $width = 0;
            $height = 0;
            // Catalogue cards prefer the independent catalogue delivery,
            // which already falls back to the cover image when unset.
            if ( ! empty( $course->catalogue_image_url ) ) {
                $image = (string) $course->catalogue_image_url;
                $srcset = (string) ( $course->catalogue_image_srcset ?? '' );
                $width = (int) ( $course->catalogue_image_width ?? 0 );
                $height = (int) ( $course->catalogue_image_height ?? 0 );
            } elseif ( ! empty( $course->image_attachment_id ) ) {
                $image_data = wp_get_attachment_image_src( (int) $course->image_attachment_id, 'medium' );
                if ( $image_data ) {
                    [ $image, $width, $height ] = $image_data;
                    $srcset = (string) wp_get_attachment_image_srcset( (int) $course->image_attachment_id, 'medium' );
                }
            } elseif ( ! empty( $course->image_thumbnail_path ) && function_exists( 'free_library_get_thumbnail_image_data' ) ) {
                $image_data = free_library_get_thumbnail_image_data( (object) [
                    'id'                  => (int) ( $course->library_item_id ?? 0 ),
                    'visibility'          => 'public',
                    'thumbnail_path'      => $course->image_thumbnail_path,
                    'thumbnail_id'        => 0,
                    'thumbnail_gdrive_id' => '',
                ], 'medium', '96px' );
                $image = $image_data['src'] ?? '';
                $srcset = $image_data['srcset'] ?? '';
                $width = (int) ( $image_data['width'] ?? 0 );
                $height = (int) ( $image_data['height'] ?? 0 );
            } else {
                $image = (string) ( $course->image_url ?? '' );
            }

            $type = self::type_label( (string) ( $course->type ?? '' ) );
            $badges = [ $type ];
            if ( $context->is_admin() && ! in_array( $course->status ?? '', [ 'published', 'archived' ], true ) ) {
                $badges[] = self::status_label( (string) ( $course->status ?? '' ) );
            }
            $date = $course->next_session_date ?? $course->updated_at ?? $course->created_at ?? '';
            $results[] = $this->result( [
                'id'            => (int) $course->id,
                'type'          => 'course',
                'title'         => $course->title,
                'excerpt'       => $query->smart_excerpt( $course->description ?? '' ),
                'url'           => $course->permalink ?? IARF_LMS_Permalink_Service::course_url( $course ),
                'image'         => $image,
                'image_srcset'  => $srcset,
                'image_width'   => $width,
                'image_height'  => $height,
                'image_alt'     => $course->title,
                'image_shape'   => 'landscape',
                'meta'          => $contributors ? implode( ', ', array_slice( $contributors, 0, 3 ) ) : $type,
                'badges'        => $badges,
                'score'         => $query->score( $course->title, $course->description ?? '', $meta_search, $date ),
                'sort_date'     => $date,
            ] );
        }
        return $results;
    }

    /**
     * A course type in the catalogue cards' words (courseTypeLabel() in the frontend).
     *
     * @param string $type Stored course type.
     * @return string Translated label; an unknown type keeps its stored word.
     */
    private static function type_label( $type ) {
        switch ( $type ) {
            case 'webinar':
                return __( 'Webinar', 'iarf-network' );
            case 'series':
                return __( 'Discussion Series', 'iarf-network' );
            case 'event':
                return __( 'Event', 'iarf-network' );
            case 'live':
                return __( 'Live Course', 'iarf-network' );
            case 'cohort':
                return __( 'Cohort Course', 'iarf-network' );
            case 'self-paced':
                return __( 'Self-paced Course', 'iarf-network' );
            case '':
                return __( 'Course', 'iarf-network' );
            default:
                return ucfirst( str_replace( '-', ' ', $type ) );
        }
    }

    /**
     * An unpublished course's status, shown to administrators.
     *
     * @param string $status Stored course status.
     * @return string Translated label; an unknown status keeps its stored word.
     */
    private static function status_label( $status ) {
        if ( $status === 'draft' ) {
            /* translators: Search result badge on a course or event that is not published yet. */
            return _x( 'Draft', 'publication status', 'iarf-network' );
        }
        return ucfirst( str_replace( [ '-', '_' ], ' ', $status ) );
    }
}
