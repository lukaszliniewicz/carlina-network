<?php
/**
 * Calendar adapter for the Network ecosystem-search contract.
 */

if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 4 ) . '/notifications/calendar-time.php';

final class IARF_Cal_Network_Search_Provider extends IARF_Search_Provider_Base {
    protected $key = 'events';
    protected $result_noun = 'event';
    protected $icon = 'calendar';
    protected $owner = 'iarf_calendar';
    protected $order = 30;
    protected $scopes = [ 'global', 'group' ];
    protected $audience = 'public';

    protected function display_label( $scope ) {
        return $scope === 'group'
            ? _x( 'Group events', 'search source', 'iarf-network' )
            : _x( 'Events', 'search source', 'iarf-network' );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $context );
        if ( ! class_exists( 'IARF_Cal_Database' ) || ! class_exists( 'IARF_Cal_Helpers' ) ) return false;
        return $scope !== 'group' || ( $group && ! empty( $group->id ) );
    }

    public function descriptor( IARF_Search_Access_Context $context, $scope, $group = null ) {
        $descriptor = parent::descriptor( $context, $scope, $group );
        if ( $descriptor && $scope === 'group' ) {
            $descriptor['order'] = 50;
        }
        return $descriptor;
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        $can_moderate = $context->is_admin()
            || ( $context->has_member_access() && IARF_Cal_Database::current_user_can_moderate_events() );
        $args = [
            'status'                => $can_moderate
                ? [ 'approved', 'pending', 'draft', 'private', 'archived' ]
                : 'approved',
            'upcoming'              => null,
            'limit'                 => $query->candidate_limit(),
            'offset'                => 0,
            'search_terms'          => $query->include_terms(),
            'search_exact'          => $query->exact_phrases(),
            'search_exclude'        => $query->excluded_terms(),
            'search_rank_term'      => $query->strongest_term(),
            'orderby'               => 'search_relevance',
            'order'                 => 'ASC',
            'prioritize_highlighted'=> false,
        ];
        // Each term reaches the database as typed and as folded: stored titles keep their letters.
        $args['search_forms'] = [];
        foreach ( array_merge( $query->include_terms(), $query->exact_phrases(), $query->excluded_terms() ) as $term ) {
            $args['search_forms'][ $term ] = $query->database_forms( $term );
        }
        if ( $query->scope() === 'group' && $group ) {
            $args['working_group'] = (int) $group->id;
        }

        // Who may see a candidate is decided before anything else is read from it. The tags of all candidates come in one
        // query, and each one is matched on the words its display shows, so only the matches are prepared for display.
        $candidates = [];
        foreach ( (array) IARF_Cal_Database::get_events_with_categories( $args ) as $event ) {
            if ( IARF_Cal_Database::current_user_can_view_event( $event ) ) $candidates[] = $event;
        }
        $tags_by_event = IARF_Cal_Database::get_event_tags_for_events( array_map( static fn( $event ) => (int) $event->id, $candidates ) );
        $title_editor = IARF_Cal_Database::current_user_has_member_access() && IARF_Cal_Database::current_user_can_moderate_events();
        $matches = [];
        foreach ( $candidates as $event ) {
            $organisers = $this->labels( IARF_Cal_Database::get_event_organisers( $event ) );
            $tags = $this->labels( $tags_by_event[ (int) $event->id ] ?? [] );
            if ( $query->matches(
                IARF_Cal_Helpers::display_title( $event, $title_editor ),
                IARF_Cal_Helpers::display_description( $event->description ?? '' ),
                $this->meta_search( $event, $organisers, $tags )
            ) ) {
                $matches[] = $event;
            }
        }
        if ( $matches ) {
            IARF_Cal_Helpers::prewarm_lms_enrollments( $matches );
            IARF_Cal_Helpers::prewarm_contributors( $matches );
            if ( IARF_Cal_Worship_Catalogue::available() ) {
                IARF_Cal_Worship_Query::preload_links( array_map( static fn( $event ) => (int) $event->id, $matches ) );
            }
        }

        $results = [];
        foreach ( $matches as $event ) {
            $event = IARF_Cal_Helpers::prepare_event_for_display( $event, null, $tags_by_event );
            $organisers = $this->labels( $event->organisers ?? [] );
            $tags = $this->labels( $event->tags ?? [] );
            $meta_search = $this->meta_search( $event, $organisers, $tags );

            $image_sizes = (array) ( $event->image_sizes ?? [] );
            $image = ! empty( $image_sizes['list'] )
                ? (array) $image_sizes['list']
                : ( ! empty( $image_sizes['card'] ) ? (array) $image_sizes['card'] : [] );
            $url = $event->event_url ?? IARF_Cal_Helpers::get_event_url( $event );
            if ( $query->scope() === 'group' && $group ) {
                $url = add_query_arg(
                    'event_id',
                    (int) $event->id,
                    home_url( '/network/groups/' . rawurlencode( $group->slug ) . '/events' )
                );
            }

            $start = (string) ( $event->start_date ?? '' );
            $meta = $start !== ''
                ? $this->start_label( $event )
                : __( 'Date to be announced', 'iarf-network' );
            if ( ! empty( $event->category_name ) ) $meta .= ' · ' . $event->category_name;
            $badges = [ __( 'Event', 'iarf-network' ) ];
            $status = sanitize_key( $event->status ?? 'approved' );
            if ( $can_moderate && $status !== 'approved' ) $badges[] = self::status_label( $status );

            $results[] = $this->result( [
                'id'            => (int) $event->id,
                'type'          => 'event',
                'title'         => $event->title,
                'excerpt'       => $query->smart_excerpt( $event->description ?? '' ),
                'url'           => $url,
                'image'         => $image['url'] ?? ( $event->image_url ?? '' ),
                'image_srcset'  => $image['srcset'] ?? '',
                'image_width'   => (int) ( $image['width'] ?? 0 ),
                'image_height'  => (int) ( $image['height'] ?? 0 ),
                'image_alt'     => $event->title,
                'image_shape'   => 'landscape',
                'meta'          => $meta,
                'badges'        => $badges,
                'score'         => $query->score(
                    $event->title,
                    $event->description ?? '',
                    $meta_search,
                    $start ?: ( $event->created_at ?? '' )
                ),
                'sort_date'     => $start ?: ( $event->created_at ?? '' ),
            ] );
        }
        return $results;
    }

    /**
     * When a dated event starts, in the event's own zone: the date alone for an all-day event, and otherwise the time
     * with the zone's name, as the event card shows it.
     *
     * @param object $event Event row, with its start stored in UTC.
     * @return string
     */
    private function start_label( $event ) {
        $zone_name = ! empty( $event->event_timezone ) ? (string) $event->event_timezone : 'UTC';
        try {
            $zone = new DateTimeZone( $zone_name );
        } catch ( Exception $e ) {
            $zone = new DateTimeZone( 'UTC' );
        }
        $start = new DateTimeImmutable( (string) $event->start_date, new DateTimeZone( 'UTC' ) );
        if ( ! empty( $event->all_day ) ) {
            return iarf_calendar_day_wording( $start->setTimezone( $zone )->format( 'Y-m-d' ) );
        }
        return iarf_calendar_span_wording( $start, null, $zone );
    }

    /**
     * An unapproved event's status, shown to moderators.
     *
     * @param string $status Stored event status.
     * @return string Translated label; an unknown status keeps its stored word.
     */
    private static function status_label( $status ) {
        switch ( $status ) {
            case 'pending':
                /* translators: Search result badge on an event awaiting approval. */
                return _x( 'Pending', 'publication status', 'iarf-network' );
            case 'draft':
                /* translators: Search result badge on a course or event that is not published yet. */
                return _x( 'Draft', 'publication status', 'iarf-network' );
            case 'private':
                /* translators: Search result badge on an event only its organisers can see. */
                return _x( 'Private', 'publication status', 'iarf-network' );
            case 'archived':
                /* translators: Search result badge on an archived event. */
                return _x( 'Archived', 'publication status', 'iarf-network' );
            default:
                return ucfirst( str_replace( [ '-', '_' ], ' ', $status ) );
        }
    }

    /** The words of an event that a search matches beside its title and description. */
    private function meta_search( $event, $organisers, $tags ) {
        return implode( ' ', array_filter( [
            $event->category_name ?? '',
            implode( ' ', $organisers ),
            implode( ' ', $tags ),
            $event->country ?? '',
            $event->location_detail ?? '',
        ] ) );
    }

    private function labels( $values ) {
        $labels = [];
        foreach ( (array) $values as $value ) {
            if ( is_object( $value ) ) $value = (array) $value;
            if ( is_array( $value ) ) {
                $value = $value['name'] ?? $value['tag_name'] ?? $value['display_name'] ?? '';
            }
            $value = trim( wp_strip_all_tags( (string) $value ) );
            if ( $value !== '' ) $labels[] = $value;
        }
        return array_values( array_unique( $labels ) );
    }
}
