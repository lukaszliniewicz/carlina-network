<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Opens the pictures in a text to whoever may read that text.
 *
 * An uploaded picture is its owner's alone until a reference says where it is used. Posts keep their own references
 * (activity-uploads.php) and so do course pages. Articles, group pages, a group's own texts and events are recorded
 * here, and only as "used in this text": who may open the picture is asked of the text itself each time, so a page
 * that is withdrawn or an event that is restricted closes its pictures with it.
 */
final class IARF_Text_Picture_Service {
    const IN_POST  = 'text_in_post';
    const IN_EVENT = 'text_in_event';
    const IN_GROUP = 'text_in_group';

    private const POST_TYPES = [ 'post', 'page', 'bp_group_page' ];

    public static function register_hooks(): void {
        add_action( 'wp_after_insert_post', [ __CLASS__, 'on_post_saved' ], 20, 2 );
        add_action( 'deleted_post', [ __CLASS__, 'on_post_deleted' ], 20, 2 );
        add_action( 'iarf_calendar_event_changed', [ __CLASS__, 'on_event_changed' ], 20, 1 );
        add_action( 'groups_group_after_save', [ __CLASS__, 'on_group_saved' ], 20, 1 );
        add_action( 'groups_delete_group', [ __CLASS__, 'on_group_deleted' ], 20, 1 );
    }

    public static function on_post_saved( $post_id, $post ): void {
        if ( is_object( $post ) && in_array( $post->post_type, self::POST_TYPES, true ) ) {
            $pictures = [ ...iarf_activity_inline_attachment_ids( $post->post_content ), (int) get_post_thumbnail_id( $post_id ) ];
            self::record( self::IN_POST, (int) $post_id, $pictures, (int) $post->post_author );
        }
    }

    public static function on_post_deleted( $post_id, $post ): void {
        if ( is_object( $post ) && in_array( $post->post_type, self::POST_TYPES, true ) ) {
            IARF_Media_Registry::delete_references_by_context( self::IN_POST, (int) $post_id );
        }
    }

    public static function on_event_changed( $event_id ): void {
        $event = IARF_Cal_Database::get_event( (int) $event_id );
        $pictures = iarf_activity_inline_attachment_ids( $event->description ?? '' );
        self::record( self::IN_EVENT, (int) $event_id, $pictures, (int) ( $event->created_by ?? 0 ) );
    }

    public static function on_group_saved( $group ): void {
        $pictures = iarf_activity_inline_attachment_ids( $group->description );
        self::record( self::IN_GROUP, (int) $group->id, $pictures, (int) $group->creator_id, 'description' );
    }

    public static function on_group_deleted( $group_id ): void {
        IARF_Media_Registry::delete_references_by_context( self::IN_GROUP, (int) $group_id );
    }

    /**
     * Records which pictures a text holds now.
     *
     * They are read from what somebody wrote, which may name any picture. Only one that belongs to the text's
     * author or to the person who brings it in is opened, an administrator's wider reach included. Any other is
     * recorded as closed and stays so while the text holds it: otherwise a member could name somebody else's private
     * picture and have it opened by its owner, who only approves the text. What an earlier editor brought in stays.
     *
     * @param int[] $attachment_ids
     */
    public static function record( string $type, int $id, array $attachment_ids, int $author_id = 0, string $role = 'text', int $sub_id = 0 ): void {
        if ( $id < 1 ) return;
        $recorded = self::recorded( $type, $id, $role, $sub_id );
        if ( null === $recorded ) return;

        $owners = array_filter( [ $author_id, get_current_user_id() ] );
        foreach ( array_unique( $attachment_ids ) as $attachment_id ) {
            $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
            if ( ! is_array( $object ) ) continue;
            $object_id = (int) $object['id'];
            if ( isset( $recorded[ $object_id ] ) ) {
                unset( $recorded[ $object_id ] );
                continue;
            }
            $owner_id = (int) $object['owner_user_id'];
            $written = IARF_Media_Registry::upsert_reference( $object_id, [
                'reference_type'   => $type,
                'reference_id'     => $id,
                'reference_sub_id' => $sub_id,
                'role'             => $role,
                'visibility'       => in_array( $owner_id, $owners, true ) ? IARF_Media_Access_Policy::AS_TEXT : 'user_private',
                'owner_user_id'    => $owner_id,
            ] );
            if ( is_wp_error( $written ) ) {
                error_log( sprintf( 'iarf-network: a picture in %s %d stays closed to its readers: %s', $type, $id, $written->get_error_message() ) );
            }
        }
        foreach ( $recorded as $reference_id ) {
            IARF_Media_Registry::delete_reference( $reference_id );
        }
    }

    /** Whether somebody (0 for a visitor) may read the text a reference names, or is working on it. */
    public static function opens_for( array $reference, int $user_id ): bool {
        $id = (int) ( $reference['reference_id'] ?? 0 );
        switch ( $reference['reference_type'] ?? '' ) {
            case self::IN_GROUP:
                return IARF_Media_Access_Policy::group_readable_by( $id, $user_id );
            case self::IN_EVENT:
                $event = IARF_Cal_Database::get_event( $id );
                return IARF_Cal_Database::user_can_view_event( $event, $user_id )
                    || IARF_Cal_Database::user_can_view_event( $event, $user_id, 'edit' );
            case self::IN_POST:
                return self::post_opens_for( get_post( $id ), $user_id );
        }
        return false;
    }

    private static function post_opens_for( $post, int $user_id ): bool {
        if ( ! is_object( $post ) ) return false;
        $public = 'publish' === $post->post_status && '' === (string) $post->post_password;
        if ( 'bp_group_page' === $post->post_type ) {
            $group_id = (int) get_post_meta( $post->ID, '_bp_group_id', true );
            return ( $public && IARF_Media_Access_Policy::group_readable_by( $group_id, $user_id ) )
                || ( $user_id > 0 && $group_id > 0 && groups_is_user_admin( $user_id, $group_id ) );
        }
        return $public || ( $user_id > 0 && user_can( $user_id, 'edit_post', $post->ID ) );
    }

    /** @return array<int, int>|null The reference ids by picture, or null when they could not be read. */
    private static function recorded( string $type, int $id, string $role, int $sub_id ): ?array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, object_id FROM %i WHERE reference_type = %s AND reference_id = %d AND role = %s AND reference_sub_id = %d',
            $wpdb->prefix . 'iarf_media_references',
            $type,
            $id,
            $role,
            $sub_id
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) return null;
        return array_map( 'intval', array_column( $rows, 'id', 'object_id' ) );
    }
}
