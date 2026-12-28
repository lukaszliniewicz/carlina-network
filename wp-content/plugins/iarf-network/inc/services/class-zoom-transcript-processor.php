<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Deterministic formatting only: never correct, infer, translate or summarise speech. */
final class IARF_Zoom_Transcript_Processor {
    private const TIMING = '/^(?:\d{2,}:)?\d{2}:\d{2}[.,]\d{3}\s+-->\s+(?:\d{2,}:)?\d{2}:\d{2}[.,]\d{3}(?:\s+.*)?$/';

    public static function process( string $raw ) {
        if ( ! preg_match( '//u', $raw ) ) {
            return new WP_Error( 'zoom_transcript_encoding', 'The transcript is not valid UTF-8. Fetch raw mode to inspect the original file.', [ 'status' => 422 ] );
        }
        $text = str_replace( [ "\r\n", "\r" ], "\n", preg_replace( '/^\xEF\xBB\xBF/', '', $raw ) );
        $turns = [];
        $cue_count = 0;
        $vtt = (bool) preg_match( '/^WEBVTT(?:\s|$)/', $text );
        $timed = $vtt || (bool) preg_match( '/^\s*(?:\d{2,}:)?\d{2}:\d{2}[.,]\d{3}\s+-->/m', $text );
        if ( $timed ) {
            foreach ( preg_split( '/\n[\t ]*\n+/', trim( $text ) ) as $block ) {
                $lines = explode( "\n", trim( $block ) );
                if ( preg_match( '/^(?:WEBVTT|NOTE|STYLE|REGION)(?:\s|$)/', $lines[0] ) ) {
                    if ( preg_match( '/^WEBVTT(?:\s|$)/', $lines[0] ) && preg_match( '/-->/u', $block ) ) {
                        return new WP_Error( 'zoom_transcript_format', 'The WebVTT header is not separated from its cues. Use raw mode to preserve the original.', [ 'status' => 422 ] );
                    }
                    continue;
                }
                $timing_index = null;
                foreach ( $lines as $index => $line ) {
                    if ( preg_match( self::TIMING, trim( $line ) ) ) { $timing_index = $index; break; }
                }
                if ( null === $timing_index ) {
                    return new WP_Error( 'zoom_transcript_format', 'A subtitle block could not be parsed safely. Use raw mode rather than silently losing text.', [ 'status' => 422 ] );
                }
                $cue_count++;
                self::append_payload( $turns, implode( "\n", array_slice( $lines, $timing_index + 1 ) ) );
            }
        } else {
            // Zoom text exports may prefix a speaker line with a bracketed or bare time.
            foreach ( explode( "\n", $text ) as $line ) {
                $line = trim( preg_replace( '/^\s*\[?(?:\d{2,}:)?\d{2}:\d{2}(?:[.,]\d{1,3})?\]?\s*/', '', $line ) );
                if ( '' === $line ) continue;
                $cue_count++;
                self::append_payload( $turns, $line );
            }
        }
        if ( ! $turns ) return new WP_Error( 'zoom_transcript_empty', 'The transcript contains no readable speech.', [ 'status' => 422 ] );
        $paragraphs = [];
        $speakers = [];
        foreach ( $turns as $turn ) {
            $paragraphs[] = ( null !== $turn['speaker'] ? $turn['speaker'] . ': ' : '' ) . $turn['text'];
            if ( null !== $turn['speaker'] && ! in_array( $turn['speaker'], $speakers, true ) ) $speakers[] = $turn['speaker'];
        }
        return [ 'text' => implode( "\n\n", $paragraphs ), 'cue_count' => $cue_count, 'turn_count' => count( $turns ), 'speakers' => $speakers ];
    }

    private static function append_payload( array &$turns, string $payload ): void {
        // Support WebVTT voice spans, including a change of speaker inside a cue.
        if ( preg_match( '/<v(?:\.[^\s>]+)*\s+[^>]+>/i', $payload ) ) {
            $parts = preg_split( '/(<v(?:\.[^\s>]+)*\s+[^>]+>|<\/v>)/i', $payload, -1, PREG_SPLIT_DELIM_CAPTURE );
            $speaker = null;
            foreach ( $parts as $part ) {
                if ( preg_match( '/^<v(?:\.[^\s>]+)*\s+([^>]+)>$/i', $part, $match ) ) {
                    $speaker = self::clean( $match[1] );
                } elseif ( '</v>' === strtolower( $part ) ) {
                    $speaker = null;
                } else {
                    self::append_turn( $turns, $speaker, self::clean( $part ) );
                }
            }
            return;
        }
        // Preserve explicit speaker changes within a multi-line cue, but keep line wraps together.
        $parts = preg_split( '/\n(?=[^:\n]{1,100}:\s+)/u', $payload );
        if ( count( $parts ) > 1 ) {
            foreach ( $parts as $part ) self::append_payload( $turns, $part );
            return;
        }
        $text = self::clean( $payload );
        $speaker = null;
        if ( preg_match( '/^([^:\n]{1,100}):\s+(.+)$/u', $text, $match ) ) {
            $speaker = trim( $match[1] );
            $text = $match[2];
        }
        self::append_turn( $turns, $speaker, $text );
    }

    private static function clean( string $text ): string {
        // Remove only subtitle markup, not literal comparisons or unknown angle-bracket text.
        $text = preg_replace( '/<\/?(?:b|i|u|ruby|rt|c(?:\.[^\s>]+)*|lang(?:\s+[^>]+)?)[\t ]*>|<(?:\d{2,}:)?\d{2}:\d{2}\.\d{3}>/i', '', $text );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return trim( preg_replace( '/\s+/u', ' ', $text ) );
    }

    private static function append_turn( array &$turns, ?string $speaker, string $text ): void {
        if ( '' === $text ) return;
        $speaker = '' === $speaker ? null : $speaker;
        $last = count( $turns ) - 1;
        // An unlabelled cue is a boundary, never an inferred continuation.
        if ( null !== $speaker && $last >= 0 && $turns[$last]['speaker'] === $speaker ) {
            $turns[$last]['text'] .= ' ' . $text;
        } else {
            $turns[] = [ 'speaker' => $speaker, 'text' => $text ];
        }
    }
}
