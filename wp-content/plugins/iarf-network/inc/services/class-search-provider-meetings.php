<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Meetings extends IARF_Search_Provider_Base {
    protected $key = 'meetings';
    protected $result_noun = 'meeting';
    protected $icon = 'calendar';
    protected $order = 40;
    protected $scopes = [ 'group' ];
    protected $audience = 'member';

    protected function display_label( $scope ) {
        unset( $scope );
        return _x( 'Meetings', 'search source', 'iarf-network' );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $context, $scope );
        if ( ! $group || ! class_exists( 'IARF_Meetings_Service' ) ) return false;
        return ( new IARF_Meetings_Service() )->can_view_group_meetings( (int) $group->id );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $context );
        if ( ! $group ) return [];
        $service = new IARF_Meetings_Service();
        $candidate_limit = $query->candidate_limit();
        // Stored titles keep their letters, so the term is searched as typed and as folded.
        $forms = method_exists( $service, 'search_meetings' )
            ? $query->database_forms( $query->strongest_term() )
            : [ '' ];
        $meetings = [];
        foreach ( $forms as $form ) {
            $found = method_exists( $service, 'search_meetings' )
                ? $service->search_meetings( (int) $group->id, $form, $candidate_limit )
                : $service->list_meetings( (int) $group->id, [
                    'scope'    => 'all',
                    'per_page' => min( 100, $candidate_limit ),
                    'page'     => 1,
                ] );
            if ( is_wp_error( $found ) ) return [];
            foreach ( (array) $found as $meeting ) {
                $meetings[ (int) ( ( (array) $meeting )['id'] ?? 0 ) ] = $meeting;
            }
        }

        $results = [];
        foreach ( $meetings as $meeting ) {
            $meeting = (array) $meeting;
            $meta_search = implode( ' ', [
                $meeting['type_name'] ?? '',
                $meeting['status'] ?? '',
                $meeting['timezone'] ?? '',
            ] );
            if ( ! $query->matches( $meeting['title'] ?? '', $meeting['description'] ?? '', $meta_search ) ) continue;
            $start = $meeting['start_at'] ?? '';
            $meta = $start
                ? $this->meeting_time( $start, (string) ( $meeting['timezone'] ?? '' ) )
                : __( 'Scheduling poll', 'iarf-network' );
            if ( ! empty( $meeting['type_name'] ) ) $meta .= ' · ' . $meeting['type_name'];
            $results[] = $this->result( [
                'id'        => (int) $meeting['id'],
                'type'      => 'meeting',
                'title'     => $meeting['title'],
                'excerpt'   => $query->smart_excerpt( $meeting['description'] ?? '' ),
                'url'       => home_url( '/network/groups/' . rawurlencode( $group->slug ) . '/meetings/' . (int) $meeting['id'] ),
                'meta'      => $meta,
                'badges'    => [
                    ! empty( $meeting['start_at'] )
                        ? __( 'Meeting', 'iarf-network' )
                        /* translators: Search result badge: a meeting whose date is still being chosen by poll. */
                        : __( 'Date poll', 'iarf-network' ),
                ],
                'score'     => $query->score( $meeting['title'], $meeting['description'] ?? '', $meta_search, $start ?: ( $meeting['updated_at'] ?? '' ) ),
                'sort_date' => $start ?: ( $meeting['updated_at'] ?? '' ),
            ] );
        }
        return $results;
    }

    /** A start is stored in UTC. It is shown in the meeting's own zone, with that zone's name. */
    private function meeting_time( $start, $zone ) {
        try {
            $timezone = $zone !== '' ? new DateTimeZone( $zone ) : wp_timezone();
        } catch ( Exception $error ) {
            $timezone = wp_timezone();
        }
        return wp_date(
            get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T',
            strtotime( $start ),
            $timezone
        );
    }
}
