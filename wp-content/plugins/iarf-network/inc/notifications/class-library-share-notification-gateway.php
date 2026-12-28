<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/** Network transport adapter for the Library-owned durable share outbox. */
final class IARF_Library_Share_Notification_Gateway {
    public static function contract_version(): int {
        return 1;
    }

    public static function deliver( int $grant_id, string $channel ): string {
        try {
            if (
                $grant_id <= 0
                || ! in_array( $channel, [ 'email', 'in_app', 'push' ], true )
                || ! class_exists( 'Free_Library_Share_Notification_Access' )
                || ! class_exists( 'Free_Library_Share_Notification_Presentation' )
                || ! function_exists( 'iarf_notification_deliver_once' )
                || ! function_exists( 'iarf_notification_delivery_is_terminal' )
                || ! function_exists( 'iarf_notification_library_sharing_channel_is_enabled' )
            ) {
                return 'retry';
            }

            $context = self::resolve( $grant_id );
            if ( null === $context ) return 'cancelled';
            if ( false === $context ) return 'retry';
            $recipient_id = $context['recipient_id'];
            if ( ! iarf_notification_library_sharing_channel_is_enabled( $recipient_id, $channel ) ) return 'skipped';

            $outcome = '';
            $result = iarf_notification_deliver_once(
                'library_share',
                $grant_id,
                $recipient_id,
                $channel,
                static function() use ( $grant_id, $recipient_id, $channel, &$outcome ) {
                    // A ledger claim must never turn an earlier eligibility read into authority.
                    $current = self::resolve( $grant_id );
                    if ( null === $current ) {
                        $outcome = 'cancelled';
                        return false;
                    }
                    if ( false === $current || $current['recipient_id'] !== $recipient_id ) return false;
                    if ( ! iarf_notification_library_sharing_channel_is_enabled( $recipient_id, $channel ) ) {
                        $outcome = 'skipped';
                        return false;
                    }
                    $message = Free_Library_Share_Notification_Presentation::message( $current );
                    if ( ! self::valid_message( $message, $current['url'] ) ) return false;
                    $transport_result = self::send( $channel, $current, $message );
                    // The shared ledger treats every value except false as success.
                    // Normalize transport errors before they reach that boundary.
                    return true === $transport_result;
                }
            );
            if ( '' !== $outcome ) return $outcome;
            // The shared helper also returns true for a busy, unclaimed ledger
            // row. Only a persisted terminal result acknowledges the outbox.
            return ! is_wp_error( $result ) && true === $result
                && iarf_notification_delivery_is_terminal( 'library_share', $grant_id, $recipient_id, $channel )
                ? 'sent' : 'retry';
        } catch ( Throwable $error ) {
            return 'retry';
        }
    }

    /** Return only the Library-authorized safe delivery context. */
    private static function resolve( int $grant_id ) {
        return self::validate_context( Free_Library_Share_Notification_Access::resolve( $grant_id ), $grant_id );
    }

    /** Validate even when another plugin version supplies a malformed contract. */
    private static function validate_context( $context, int $grant_id ) {
        if ( null === $context ) return null;
        if ( is_wp_error( $context ) || ! is_array( $context ) ) return false;
        foreach ( [ 'grant_id', 'entity_id', 'recipient_id', 'sender_id' ] as $field ) {
            if ( ! is_int( $context[ $field ] ?? null ) || $context[ $field ] <= 0 ) return false;
        }
        if (
            $context['grant_id'] !== $grant_id
            || ! in_array( $context['entity_type'] ?? null, [ 'item', 'collection' ], true )
            || ! is_string( $context['title'] ?? null )
            || ! is_string( $context['url'] ?? null )
            || ! filter_var( $context['url'], FILTER_VALIDATE_URL )
            || ! in_array( strtolower( (string) parse_url( $context['url'], PHP_URL_SCHEME ) ), [ 'https', 'http' ], true )
        ) {
            return false;
        }
        return array_intersect_key( $context, array_fill_keys( [ 'grant_id', 'entity_type', 'entity_id', 'recipient_id', 'sender_id', 'title', 'url' ], true ) );
    }

    private static function valid_message( $message, string $url ): bool {
        if ( ! is_array( $message ) ) return false;
        foreach ( [ 'subject', 'text', 'html', 'link', 'heading' ] as $field ) {
            if ( ! is_string( $message[ $field ] ?? null ) || '' === trim( $message[ $field ] ) ) return false;
        }
        return $message['link'] === $url;
    }

    private static function send( string $channel, array $context, array $message ) {
        if ( 'in_app' === $channel ) {
            return class_exists( 'Free_Library_Share_Notification_Delivery' )
                ? Free_Library_Share_Notification_Delivery::add_in_app( $context )
                : false;
        }
        if ( 'email' === $channel ) {
            if ( ! function_exists( 'get_userdata' ) || ! function_exists( 'iarf_send_notification_email' ) ) return false;
            $recipient = get_userdata( $context['recipient_id'] );
            if ( ! is_object( $recipient ) || empty( $recipient->user_email ) ) return false;
            return iarf_send_notification_email( [
                'stream' => 'library_share',
                'to' => $recipient->user_email,
                'target_user' => $recipient,
                'subject' => $message['subject'],
                'content' => $message['html'],
                'link' => $message['link'],
                'button_text' => __( 'Open shared resource', 'iarf-network' ),
                'display_title' => $message['heading'],
                'show_author_header' => false,
                'show_reply_tip' => false,
            ] );
        }
        if ( ! function_exists( 'iarf_send_web_push' ) ) return false;
        return iarf_send_web_push( $context['recipient_id'], [
            'title' => $message['subject'],
            'body' => $message['text'],
            'url' => $context['url'],
            'tag' => 'library-share-' . $context['grant_id'],
        ] );
    }
}
