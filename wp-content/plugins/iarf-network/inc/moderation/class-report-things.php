<?php
/**
 * The things that can be reported: a post or a reply, a private message and a member. A reporter is shown a thing only when the
 * app would show it to them, and every refusal is the same null. Removal calls the functions the app's own delete calls, so
 * the hooks that hang on a deletion run as they do for anyone else. The list of cases reads the facts of its things in its own
 * statement (see IARF_Report_Cases), so this class reads one thing at a time.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Things {
    /** A reply chain longer than this is treated as broken, so a loop in the data cannot run for ever. */
    private const MAX_DEPTH = 50;

    /** Things being removed in this request. Their deletion hooks leave the open reports to the removal, which closes them as removed. */
    private static array $removing = [];

    /**
     * The thing as the reporter may report it, or null. A thing that is not there, one the reporter cannot see, their own, a
     * notice in a conversation, a reply under a hidden or spam message, and a member who is not approved all answer null.
     *
     * @return array<string, mixed>|null
     */
    public static function reportable( string $kind, int $object_id, int $viewer_id ): ?array {
        $thing = self::read( $kind, $object_id );
        if ( null === $thing || (int) $thing['author_id'] === $viewer_id ) return null;
        return self::visible( $thing, $viewer_id ) ? $thing : null;
    }

    /** The thing as it is now, for the handlers who decide about it, or null when it is gone. No visibility rule applies here. */
    public static function current( string $kind, int $object_id ): ?array {
        return self::read( $kind, $object_id );
    }

    /** Whether this thing's removal is under way in this request. */
    public static function removing( string $kind, int $object_id ): bool {
        return isset( self::$removing[ $kind . ':' . $object_id ] );
    }

    /**
     * Removes the thing with the function the app's own delete uses: a reply with bp_activity_delete_comment(), a post with
     * bp_activity_delete(), and a message as its sender with IARF_Messaging_Service::delete_single_message(). A member is never removed.
     *
     * @param array<string, mixed> $thing As returned by current().
     */
    public static function remove( array $thing ): bool {
        $key = $thing['kind'] . ':' . $thing['object_id'];
        self::$removing[ $key ] = true;
        try {
            if ( 'activity' === $thing['kind'] ) {
                if ( 'reply' === $thing['type'] ) {
                    // BuddyPress takes a reply and the replies under it. Without BuddyPress nothing is removed, and the case stays open.
                    if ( ! function_exists( 'bp_activity_delete_comment' ) ) return false;
                    return (bool) bp_activity_delete_comment( (int) $thing['root_id'], (int) $thing['object_id'] );
                }
                return (bool) bp_activity_delete( [ 'id' => (int) $thing['object_id'] ] );
            }
            if ( 'message' === $thing['kind'] ) {
                $answer = ( new IARF_Messaging_Service() )->delete_single_message( (int) $thing['object_id'], (int) $thing['author_id'] );
                return is_array( $answer ) && ! empty( $answer['success'] );
            }
            return false;
        } finally {
            unset( self::$removing[ $key ] );
        }
    }

    public static function activity_table(): string {
        global $wpdb;
        return function_exists( 'buddypress' ) ? (string) buddypress()->activity->table_name : $wpdb->prefix . 'bp_activity';
    }

    /** @return array<string, mixed>|null */
    private static function read( string $kind, int $object_id ): ?array {
        if ( $object_id <= 0 ) return null;
        if ( 'activity' === $kind ) return self::activity( $object_id );
        if ( 'message' === $kind ) return self::message( $object_id );
        if ( 'member' === $kind ) return self::member( $object_id );
        return null;
    }

    /** @return array<string, mixed>|null */
    private static function activity( int $id ): ?array {
        $row = self::activity_row( $id );
        if ( null === $row ) return null;
        $root = $row;
        if ( 'activity_comment' === (string) $row->type ) {
            $root = self::activity_row( (int) $row->item_id );
            if ( null === $root || 'activity_comment' === (string) $root->type ) return null;
        }
        $topic = function_exists( 'bp_activity_get_meta' ) ? (string) bp_activity_get_meta( (int) $root->id, 'iarf_topic_title', true ) : '';
        return [
            'kind'       => 'activity',
            'object_id'  => $id,
            'type'       => 'activity_comment' === (string) $row->type ? 'reply' : 'post',
            'author_id'  => (int) $row->user_id,
            'group_id'   => 'groups' === (string) $root->component ? (int) $root->item_id : 0,
            'context'    => IARF_Report_Text::context( $topic ),
            'words'      => IARF_Report_Text::copy_of_html( (string) $row->content ),
            'link'       => '/network/activity/' . (int) $root->id . '/',
            'created_at' => (string) $row->date_recorded,
            'root_id'    => (int) $root->id,
            'row'        => $row,
            'root'       => $root,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function message( int $id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT id, thread_id, sender_id, content, type, meta, created_at FROM %i WHERE id = %d',
            $wpdb->prefix . 'iarf_chat_messages',
            $id
        ) );
        // A notice such as "Anna left the conversation" is what happened, not something anyone wrote.
        if ( ! is_object( $row ) || 'system' === (string) $row->type ) return null;
        $file = self::file_of_message( $row->meta );
        return [
            'kind'       => 'message',
            'object_id'  => $id,
            'type'       => 'message',
            'author_id'  => (int) $row->sender_id,
            'group_id'   => 0,
            // The name of its file, so that a message without words is not an empty case. Never what the conversation is called.
            'context'    => null === $file ? '' : IARF_Report_Text::context( $file['name'] ),
            'words'      => IARF_Report_Text::copy_of_html( (string) $row->content ),
            'link'       => '',
            'created_at' => (string) $row->created_at,
            'thread_id'  => (int) $row->thread_id,
        ];
    }

    /** The file sent with a message, from what the message keeps about it, or null. @return array{name: string, object_id: int}|null */
    public static function file_of_message( mixed $meta ): ?array {
        $meta = is_string( $meta ) ? json_decode( $meta, true ) : null;
        $file = is_array( $meta ) ? ( $meta['attachment'] ?? null ) : null;
        if ( ! is_array( $file ) || ! is_string( $file['name'] ?? null ) || '' === $file['name'] ) return null;
        return [ 'name' => $file['name'], 'object_id' => max( 0, (int) ( $file['object_id'] ?? 0 ) ) ];
    }

    /** @return array<string, mixed>|null */
    private static function member( int $id ): ?array {
        $user = get_userdata( $id );
        if ( ! $user instanceof WP_User ) return null;
        return [
            'kind'       => 'member',
            'object_id'  => $id,
            'type'       => 'member',
            'author_id'  => $id,
            'group_id'   => 0,
            'context'    => '',
            'words'      => '',
            'link'       => '/network/members/' . rawurlencode( (string) $user->user_nicename ),
            'created_at' => '',
        ];
    }

    /** @param array<string, mixed> $thing */
    private static function visible( array $thing, int $viewer_id ): bool {
        if ( 'activity' === $thing['kind'] ) {
            if ( 'reply' === $thing['type'] ) return self::reply_chain_visible( $thing['row'], $thing['root'], $viewer_id );
            return (bool) iarf_user_can_view_activity( $thing['row'], $viewer_id );
        }
        if ( 'message' === $thing['kind'] ) return self::message_visible( (int) $thing['thread_id'], $viewer_id );
        return iarf_user_is_approved( (int) $thing['object_id'] );
    }

    /** The reply itself, the post it belongs to, and every reply above it, each checked for spam and for its author's standing. */
    private static function reply_chain_visible( object $reply, object $root, int $viewer_id ): bool {
        if ( ! iarf_user_can_view_activity( $reply, $viewer_id ) || ! self::owner_shows( $reply, $viewer_id ) ) return false;
        $current = $reply;
        for ( $depth = 0; $depth < self::MAX_DEPTH; $depth++ ) {
            $parent_id = (int) $current->secondary_item_id;
            if ( $parent_id <= 0 || $parent_id === (int) $root->id ) return true;
            $parent = self::activity_row( $parent_id );
            if ( null === $parent || 'activity_comment' !== (string) $parent->type || (int) $parent->item_id !== (int) $root->id ) return false;
            if ( ! self::owner_shows( $parent, $viewer_id ) ) return false;
            $current = $parent;
        }
        return false;
    }

    private static function owner_shows( object $row, int $viewer_id ): bool {
        return empty( $row->is_spam ) && iarf_activity_owner_is_visible( (int) $row->user_id, $viewer_id );
    }

    /** A conversation the reporter takes part in and has not deleted from their list, which is the list the message shows in. */
    private static function message_visible( int $thread_id, int $viewer_id ): bool {
        if ( ! iarf_chat_user_can_access_thread( $viewer_id, $thread_id ) ) return false;
        global $wpdb;
        $deleted = $wpdb->get_var( $wpdb->prepare(
            'SELECT is_deleted FROM %i WHERE thread_id = %d AND user_id = %d',
            $wpdb->prefix . 'iarf_chat_participants',
            $thread_id,
            $viewer_id
        ) );
        return null !== $deleted && 0 === (int) $deleted;
    }

    /** One activity row by ID, or null when there is none. */
    private static function activity_row( int $id ): ?object {
        global $wpdb;
        if ( $id <= 0 ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT id, user_id, component, type, item_id, secondary_item_id, hide_sitewide, is_spam, content, date_recorded FROM %i WHERE id = %d',
            self::activity_table(),
            $id
        ) );
        return is_object( $row ) ? $row : null;
    }
}
