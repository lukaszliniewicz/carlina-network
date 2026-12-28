<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-messaging-notice.php';

class IARF_Search_Provider_Messages extends IARF_Search_Provider_Base {
    protected $key = 'messages';
    protected $result_noun = 'message';
    protected $icon = 'mail';
    protected $order = 90;
    protected $scopes = [ 'global' ];
    protected $audience = 'member';
    protected $default_enabled = false;

    protected function display_label( $scope ) {
        unset( $scope );
        return _x( 'My messages', 'search source', 'iarf-network' );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $group );
        global $wpdb;
        $user_id = $context->user_id();
        if ( $user_id <= 0 ) return [];

        $conditions = [];
        $args = [ $user_id ];
        foreach ( array_merge( $query->exact_phrases(), $query->include_terms() ) as $term ) {
            // Stored text keeps its letters, so a term matches as typed or as folded.
            $alternatives = [];
            foreach ( $query->database_forms( $term ) as $form ) {
                $alternatives[] = "(
                m.content LIKE %s
                OR COALESCE(t.subject, '') LIKE %s
                OR COALESCE(u.display_name, '') LIKE %s
                OR EXISTS (
                    SELECT 1
                    FROM {$wpdb->prefix}iarf_chat_participants p_lookup
                    INNER JOIN {$wpdb->users} u_lookup ON u_lookup.ID = p_lookup.user_id
                    WHERE p_lookup.thread_id = m.thread_id
                      AND p_lookup.user_id != %d
                      AND u_lookup.display_name LIKE %s
                )
            )";
                $like = '%' . $wpdb->esc_like( $form ) . '%';
                array_push( $args, $like, $like, $like, $user_id, $like );
            }
            $conditions[] = '(' . implode( ' OR ', $alternatives ) . ')';
        }
        foreach ( $query->excluded_terms() as $term ) {
            $conditions[] = "(
                m.content NOT LIKE %s
                AND COALESCE(t.subject, '') NOT LIKE %s
                AND COALESCE(u.display_name, '') NOT LIKE %s
                AND NOT EXISTS (
                    SELECT 1
                    FROM {$wpdb->prefix}iarf_chat_participants p_lookup
                    INNER JOIN {$wpdb->users} u_lookup ON u_lookup.ID = p_lookup.user_id
                    WHERE p_lookup.thread_id = m.thread_id
                      AND p_lookup.user_id != %d
                      AND u_lookup.display_name LIKE %s
                )
            )";
            $like = '%' . $wpdb->esc_like( $term ) . '%';
            array_push( $args, $like, $like, $like, $user_id, $like );
        }
        if ( empty( $conditions ) ) return [];

        $limit = $query->candidate_limit();
        $args[] = $limit;
        $messages = $wpdb->prefix . 'iarf_chat_messages';
        $participants = $wpdb->prefix . 'iarf_chat_participants';
        $threads = $wpdb->prefix . 'iarf_chat_threads';
        $users = $wpdb->users;
        $sql = "
            SELECT
                m.id,
                m.thread_id,
                m.content,
                m.type,
                m.created_at,
                m.sender_id,
                t.subject,
                u.display_name AS sender_name
            FROM {$messages} m
            INNER JOIN {$participants} p
                ON p.thread_id = m.thread_id
                AND p.user_id = %d
                AND p.is_deleted = 0
            INNER JOIN {$threads} t ON t.id = m.thread_id
            LEFT JOIN {$users} u ON u.ID = m.sender_id
            WHERE " . implode( ' AND ', $conditions ) . "
            ORDER BY m.created_at DESC, m.id DESC
            LIMIT %d";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );

        $thread_ids = array_values( array_unique( array_map( static function( $row ) {
            return (int) $row->thread_id;
        }, (array) $rows ) ) );
        $participant_names = [];
        if ( ! empty( $thread_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $thread_ids ), '%d' ) );
            $participant_args = array_merge( $thread_ids, [ $user_id ] );
            $name_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT p.thread_id, u.display_name
                 FROM {$participants} p
                 INNER JOIN {$users} u ON u.ID = p.user_id
                 WHERE p.thread_id IN ({$placeholders}) AND p.user_id != %d
                 ORDER BY p.thread_id ASC, u.display_name ASC",
                $participant_args
            ) );
            foreach ( (array) $name_rows as $name_row ) {
                $thread_id = (int) $name_row->thread_id;
                if ( ! isset( $participant_names[ $thread_id ] ) ) {
                    $participant_names[ $thread_id ] = [];
                }
                $name = sanitize_text_field( (string) $name_row->display_name );
                if ( $name !== '' && ! in_array( $name, $participant_names[ $thread_id ], true ) ) {
                    $participant_names[ $thread_id ][] = $name;
                }
            }
        }

        $results = [];
        foreach ( (array) $rows as $row ) {
            // A conversation notice is searched and shown as its sentence; any other message as it is stored.
            $text = IARF_Messaging_Notice::plain_row( (string) $row->type, $row->content ) ?? (string) $row->content;
            $sender = (int) $row->sender_id === $user_id
                ? __( 'You', 'iarf-network' )
                : ( $row->sender_name ?: __( 'A member', 'iarf-network' ) );
            $conversation_names = $participant_names[ (int) $row->thread_id ] ?? [];
            $conversation_label = trim( (string) $row->subject );
            if ( $conversation_label === '' && ! empty( $conversation_names ) ) {
                $conversation_label = implode( ', ', array_slice( $conversation_names, 0, 3 ) );
            }
            $title = $conversation_label !== ''
                ? $sender . ' · ' . $conversation_label
                : sprintf(
                    /* translators: %s: the message's sender ("You", or a member's name), in a conversation with no subject. */
                    __( '%s in a conversation', 'iarf-network' ),
                    $sender
                );
            $meta_search = trim( implode( ' ', array_merge(
                [ (string) $row->subject, $sender ],
                $conversation_names
            ) ) );
            if ( ! $query->matches( $title, $text, $meta_search ) ) continue;
            $avatar = class_exists( 'IARF_User_Avatar_Media_Service' )
                ? IARF_User_Avatar_Media_Service::get_user_avatar_url( (int) $row->sender_id, 'thumb' )
                : '';
            if ( $avatar === '' ) {
                $avatar = get_avatar_url( (int) $row->sender_id, [ 'size' => 80 ] );
            }
            $results[] = $this->result( [
                'id'          => (int) $row->id,
                'type'        => 'message',
                'title'       => $title,
                'excerpt'     => $query->smart_excerpt( IARF_Quote_Heading::without_quotes( $text ) ),
                'url'         => home_url( '/network/messages/?thread_id=' . (int) $row->thread_id ),
                'image'       => $avatar,
                'image_alt'   => '',
                'image_shape' => 'circle',
                'meta'        => wp_date( get_option( 'date_format' ), strtotime( $row->created_at ) ),
                'score'       => $query->score( $title, $text, $meta_search, $row->created_at ),
                'sort_date'   => $row->created_at,
            ] );
        }
        return $results;
    }
}
