<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/plain-text.php';
require_once __DIR__ . '/class-quote-heading.php';
require_once dirname( __DIR__ ) . '/notifications/class-mail-locale.php';

/**
 * A notice the conversations write themselves, such as "Ann left the conversation", and the short
 * previews that stand in for an empty or attachment-only message.
 *
 * A notice is stored as its kind and its values. The sentence is written when it is shown, in the
 * language of the person who reads it. A plain sentence stored by an earlier version is not a notice
 * and is shown as it was stored.
 */
final class IARF_Messaging_Notice {

    /** The start of every stored notice. Member text is escaped before storing, so it never begins with it. */
    private const MARK = '{"iarf-notice":';

    /**
     * The stored form of a notice. The values are stored as written, and escaped only when shown as markup.
     */
    public static function encode( string $kind, array $values = [] ): string {
        $json = json_encode(
            [ 'iarf-notice' => $kind, 'values' => $values ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        return false === $json ? '' : $json;
    }

    /** The stored notice as its kind and values, or null when the content is not a notice. */
    public static function decode( $content ): ?array {
        if ( ! is_string( $content ) || ! str_starts_with( $content, self::MARK ) ) {
            return null;
        }
        $data = json_decode( $content, true );
        if ( ! is_array( $data ) || ! is_string( $data['iarf-notice'] ?? null ) ) {
            return null;
        }
        return [
            'kind'   => $data['iarf-notice'],
            'values' => is_array( $data['values'] ?? null ) ? $data['values'] : [],
        ];
    }

    /** The notice as markup, escaped for the list and the thread, or null when the content is not a notice. */
    public static function html( $content ): ?string {
        $notice = self::decode( $content );
        if ( null === $notice ) {
            return null;
        }
        return self::sentence(
            $notice,
            static fn( $value ): string => htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' )
        );
    }

    /**
     * The markup of a stored message of the given type when it is a notice, or null when the message is
     * shown as it was stored. Only system messages can be notices, so a member's own text is never one.
     */
    public static function row_html( string $type, $content ): ?string {
        return 'system' === $type ? self::html( $content ) : null;
    }

    /** The plain text of a stored system notice in the reader's language, or null when the message is shown as stored. */
    public static function plain_row( string $type, $content ): ?string {
        $notice = 'system' === $type ? self::decode( $content ) : null;
        return null === $notice ? null : self::sentence( $notice, static fn( $value ): string => (string) $value );
    }

    /**
     * The text of a stored message for a push: a notice in the reader's language, and any other message
     * as its text, cut to the given number of words.
     */
    public static function snippet( string $type, $content, int $words = 20 ): string {
        return self::plain_row( $type, $content ) ?? iarf_plain_text_excerpt( IARF_Quote_Heading::without_quotes( (string) $content ), $words );
    }

    /**
     * The text of a row of a member's chat export: a notice as its sentence in the member's language,
     * anything else as it is stored.
     */
    public static function export_text( array $row, int $user_id ): string {
        $type   = (string) ( $row['type'] ?? '' );
        $stored = (string) ( $row['content'] ?? '' );
        return IARF_Mail_Locale::in_locale( $user_id, static fn(): string => self::plain_row( $type, $stored ) ?? $stored );
    }

    private static function sentence( array $notice, callable $escape ): string {
        $values  = $notice['values'];
        $actor   = (string) ( $values['actor'] ?? '' );
        $actor   = '' === $actor ? __( 'A member', 'iarf-network' ) : $actor;
        $actor   = (string) $escape( $actor );
        $subject = (string) $escape( (string) ( $values['subject'] ?? '' ) );

        switch ( $notice['kind'] ) {
            case 'subject_set':
                /* translators: 1: the name of the member who named the conversation, 2: the name they gave it. */
                return sprintf( __( '%1$s named the conversation "%2$s"', 'iarf-network' ), $actor, $subject );
            case 'subject_cleared':
                /* translators: %s: the name of the member who cleared the name of the conversation. */
                return sprintf( __( '%s cleared the conversation name', 'iarf-network' ), $actor );
            case 'departure':
                /* translators: %s: the name of the member who left the conversation. */
                return sprintf( __( '%s left the conversation', 'iarf-network' ), $actor );
            case 'no_messages':
                return __( 'No messages', 'iarf-network' );
            case 'attachment':
                return __( 'Sent an attachment', 'iarf-network' );
            case 'new_conversation':
                return __( 'New conversation', 'iarf-network' );
            default:
                return '';
        }
    }
}
