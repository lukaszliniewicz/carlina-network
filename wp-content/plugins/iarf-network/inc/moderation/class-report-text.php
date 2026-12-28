<?php
/**
 * Text of a report, which is plain text everywhere: the copy of the words, the reporter's note and the excerpt in a mail.
 * Nothing here unslashes or sanitises the characters a person typed: a backslash, a percent sign and a four-byte character
 * are stored as sent. Lengths are counted in characters, not bytes.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Text {
    public const WORDS_MAX        = 20000;
    public const NOTE_MAX         = 1000;
    public const NOTE_MIN_OTHER   = 3;
    public const CONTEXT_MAX      = 255;
    public const EXCERPT_MAX      = 200;

    /** The copy of rich HTML kept with a report: its plain text, with the lines it had, at most WORDS_MAX characters. */
    public static function copy_of_html( $html ): string {
        return self::cut( self::clean( iarf_plain_text_lines( (string) $html ) ), self::WORDS_MAX );
    }

    /**
     * A note as it was typed, without control characters. It is text, not markup: "I <3 this" stays whole, and every place that
     * shows it escapes it. Refused by the caller when too long.
     */
    public static function note( $value ): string {
        return self::clean( is_string( $value ) ? $value : '' );
    }

    public static function note_length( string $note ): int {
        return mb_strlen( $note, 'UTF-8' );
    }

    /** The first characters of a copy, with an ellipsis when something was cut. */
    public static function excerpt( string $words ): string {
        if ( mb_strlen( $words, 'UTF-8' ) <= self::EXCERPT_MAX ) return $words;
        return self::cut( $words, self::EXCERPT_MAX ) . "\u{2026}";
    }

    public static function context( string $value ): string {
        return self::cut( self::clean( $value ), self::CONTEXT_MAX );
    }

    /** Line endings become \n, invalid UTF-8 and control characters go, and surrounding space is trimmed. */
    private static function clean( string $text ): string {
        $text = wp_check_invalid_utf8( str_replace( [ "\r\n", "\r" ], "\n", $text ) );
        $text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
        return trim( $text );
    }

    private static function cut( string $text, int $characters ): string {
        return mb_strlen( $text, 'UTF-8' ) > $characters ? mb_substr( $text, 0, $characters, 'UTF-8' ) : $text;
    }
}
