<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Activity extends IARF_Search_Provider_Base {
    protected $key = 'activity';
    protected $result_noun = 'discussion';
    protected $icon = 'messages';
    protected $order = 70;
    protected $scopes = [ 'global', 'group' ];
    protected $audience = 'member';

    protected function display_label( $scope ) {
        return $scope === 'group'
            ? _x( 'Discussions & activity', 'search source', 'iarf-network' )
            : _x( 'Discussions', 'search source', 'iarf-network' );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $context, $scope, $group );
        return function_exists( 'bp_activity_get' ) && function_exists( 'iarf_user_can_view_activity' );
    }

    public function descriptor( IARF_Search_Access_Context $context, $scope, $group = null ) {
        $descriptor = parent::descriptor( $context, $scope, $group );
        if ( $descriptor && $scope === 'group' ) {
            $descriptor['order'] = 20;
        }
        return $descriptor;
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        $results = [];
        foreach ( $this->candidate_activities( $query, $group ) as $activity ) {
            if ( $query->scope() === 'group' ) {
                $root = function_exists( 'iarf_activity_root_object' ) ? iarf_activity_root_object( $activity ) : $activity;
                if ( ! $root || (int) ( $root->item_id ?? 0 ) !== (int) $query->group_id() ) continue;
            }
            if ( ! iarf_user_can_view_activity( $activity, $context->user_id() ) ) continue;

            $root = function_exists( 'iarf_activity_root_object' ) ? iarf_activity_root_object( $activity ) : $activity;
            $topic = $root && function_exists( 'bp_activity_get_meta' )
                ? (string) bp_activity_get_meta( (int) $root->id, 'iarf_topic_title', true )
                : '';
            $action = wp_strip_all_tags( $activity->action ?? '' );
            $content = (string) ( $activity->content ?? '' );
            $title = $topic !== '' ? $topic : ( $action !== '' ? $action : __( 'Network activity', 'iarf-network' ) );
            if ( ! $query->matches( $title, $content, $action ) ) continue;

            $url = function_exists( 'bp_activity_get_permalink' )
                ? bp_activity_get_permalink( (int) $activity->id )
                : home_url( '/network/activity/' . (int) $activity->id . '/' );
            if ( $query->scope() === 'group' && $group && $topic !== '' ) {
                $root_id = $root ? (int) $root->id : (int) $activity->id;
                $url = add_query_arg(
                    [ 'topic' => $topic, 'root' => $root_id ],
                    home_url( '/network/groups/' . rawurlencode( $group->slug ) . '/' )
                );
            }
            $author_id = (int) ( $activity->user_id ?? 0 );
            $author = $author_id && function_exists( 'bp_core_get_user_displayname' )
                ? bp_core_get_user_displayname( $author_id )
                : '';
            $date = (string) ( $activity->date_recorded ?? '' );

            $results[] = $this->result( [
                'id'        => (int) $activity->id,
                'type'      => $topic !== '' ? 'topic' : 'activity',
                'title'     => $title,
                'excerpt'   => $query->smart_excerpt( $content ),
                'url'       => $url,
                'meta'      => implode( ' · ', array_filter( [
                    $author,
                    $date && function_exists( 'bp_core_time_since' ) ? bp_core_time_since( $date ) : '',
                ] ) ),
                'badges'    => [
                    $topic !== ''
                        /* translators: Search result badge: a titled feed discussion. */
                        ? __( 'Discussion', 'iarf-network' )
                        : __( 'Activity', 'iarf-network' ),
                ],
                'score'     => $query->score( $title, $content, $action . ' ' . $author, $date ),
                'sort_date' => $date,
            ] );
        }
        return $results;
    }

    /**
     * Activities that may match the query: titles first, then newest first, at most candidate_limit().
     *
     * BuddyPress matches words against an activity's content only, and its group filter leaves out
     * replies. Discussions whose title matches, and replies in a group's discussions, come from
     * further bounded lookups. Every candidate still passes the access check in search().
     *
     * @param IARF_Search_Query $query Parsed query.
     * @param object|null       $group Group being searched, when the scope is a group.
     * @return object[]
     */
    private function candidate_activities( IARF_Search_Query $query, $group ) {
        $limit = $query->candidate_limit();
        $term = $query->strongest_term();
        // Stored text keeps its letters, so the term is searched as typed and as folded.
        $forms = $term === '' ? [ '' ] : $query->database_forms( $term );
        $group_id = 0;
        $filter = null;
        if ( $query->scope() === 'group' && $group ) {
            $group_id = (int) $group->id;
            $filter = [
                'object'     => 'groups',
                'primary_id' => $group_id,
            ];
        }

        $activities = [];
        foreach ( $forms as $form ) {
            $args = [
                'search_terms'     => $form,
                'per_page'         => $limit,
                'display_comments' => 'stream',
                'show_hidden'      => true,
            ];
            if ( $filter !== null ) {
                $args['filter'] = $filter;
            }
            $response = bp_activity_get( $args );
            foreach ( (array) ( $response['activities'] ?? [] ) as $activity ) {
                $activities[ (int) $activity->id ] = $activity;
            }
        }
        $titled = [];

        if ( $term !== '' ) {
            $known = [];
            foreach ( $activities as $activity ) {
                $known[ (int) $activity->id ] = true;
            }
            $extra = $this->title_match_ids( $forms, $group_id, $limit );
            $titled = array_fill_keys( $extra, true );
            if ( $group_id > 0 ) {
                $extra = array_merge( $extra, $this->group_reply_ids( $forms, $group_id, $limit ) );
            }
            $missing = array_diff( array_unique( $extra ), array_keys( $known ) );
            $activities = array_merge( $activities, $this->activities_by_id( $missing ) );
        }

        $unique = [];
        foreach ( $activities as $activity ) {
            $unique[ (int) $activity->id ] = $activity;
        }
        // Under a common word the limit drops the oldest matches, but never a discussion for newer mentions of its title.
        usort( $unique, static function ( $left, $right ) use ( $titled ) {
            $by_title = isset( $titled[ (int) $right->id ] ) <=> isset( $titled[ (int) $left->id ] );
            if ( $by_title !== 0 ) return $by_title;
            $by_date = strcmp( (string) ( $right->date_recorded ?? '' ), (string) ( $left->date_recorded ?? '' ) );
            return $by_date !== 0 ? $by_date : (int) $right->id <=> (int) $left->id;
        } );

        return array_slice( $unique, 0, $limit );
    }

    /**
     * Ids of the discussions whose title contains the term, newest first.
     *
     * The title lives in the iarf_topic_title meta of the discussion's opening post. A group
     * search keeps only that group's opening posts, in the same statement.
     *
     * @param string[] $forms    Forms of the strongest search term.
     * @param int      $group_id Group being searched, or 0 for the whole network.
     * @param int      $limit    Candidate limit, the same as the content lookup.
     * @return int[]
     */
    private function title_match_ids( array $forms, $group_id, $limit ) {
        global $wpdb;
        $bp = buddypress();
        $likes = array_map( static function ( $form ) use ( $wpdb ) {
            return '%' . $wpdb->esc_like( $form ) . '%';
        }, $forms );
        $match = implode( ' OR ', array_fill( 0, count( $likes ), 'm.meta_value LIKE %s' ) );

        if ( $group_id > 0 ) {
            $sql = $wpdb->prepare(
                "SELECT m.activity_id
                 FROM {$bp->activity->table_name_meta} m
                 WHERE m.meta_key = %s AND ({$match})
                 AND m.activity_id IN (
                     SELECT r.id FROM {$bp->activity->table_name} r
                     WHERE r.component = %s AND r.item_id = %d
                 )
                 ORDER BY m.activity_id DESC
                 LIMIT %d",
                array_merge( [ 'iarf_topic_title' ], $likes, [ 'groups', $group_id, $limit ] )
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT m.activity_id
                 FROM {$bp->activity->table_name_meta} m
                 WHERE m.meta_key = %s AND ({$match})
                 ORDER BY m.activity_id DESC
                 LIMIT %d",
                array_merge( [ 'iarf_topic_title' ], $likes, [ $limit ] )
            );
        }

        return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
    }

    /**
     * Ids of replies in a group's discussions whose content contains the term, newest first.
     *
     * BuddyPress files a reply under component 'activity' with its opening post as item_id, so the
     * group filter of the content lookup never reaches it. Spam is excluded here, as BuddyPress
     * excludes it from its own results; the access check only looks at the opening post.
     *
     * @param string[] $forms    Forms of the strongest search term.
     * @param int      $group_id Group being searched.
     * @param int      $limit    Candidate limit, the same as the content lookup.
     * @return int[]
     */
    private function group_reply_ids( array $forms, $group_id, $limit ) {
        global $wpdb;
        $bp = buddypress();
        $likes = array_map( static function ( $form ) use ( $wpdb ) {
            return '%' . $wpdb->esc_like( $form ) . '%';
        }, $forms );
        $match = implode( ' OR ', array_fill( 0, count( $likes ), 'c.content LIKE %s' ) );

        $sql = $wpdb->prepare(
            "SELECT c.id
             FROM {$bp->activity->table_name} c
             WHERE c.component = %s AND c.type = %s AND c.is_spam = 0 AND ({$match})
             AND c.item_id IN (
                 SELECT r.id FROM {$bp->activity->table_name} r
                 WHERE r.component = %s AND r.item_id = %d
             )
             ORDER BY c.date_recorded DESC, c.id DESC
             LIMIT %d",
            array_merge( [ 'activity', 'activity_comment' ], $likes, [ 'groups', $group_id, $limit ] )
        );

        return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
    }

    /**
     * Activities for the given ids, loaded the way the rest of the search loads them.
     *
     * @param int[] $ids Activity ids.
     * @return object[]
     */
    private function activities_by_id( array $ids ) {
        if ( $ids === [] ) {
            return [];
        }

        $response = bp_activity_get( [
            'in'               => array_values( $ids ),
            'per_page'         => count( $ids ),
            'display_comments' => 'stream',
            'show_hidden'      => true,
        ] );
        return (array) ( $response['activities'] ?? [] );
    }
}
