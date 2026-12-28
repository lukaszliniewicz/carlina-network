<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A quotation is stored with the name of the member it quotes and without a heading, so the
 * heading is written in the reader's language. Mails and digests add it where the text leaves
 * the server; previews and pushes leave the quoted text out, so they begin with the sender's own
 * words. A quotation that already carries a heading, as earlier versions stored it, is left as it is.
 */
final class IARF_Quote_Heading {
    private const NAME_MARK = "\u{E000}";

    private const QUOTE_XPATH = "//blockquote[@data-author or @data-activity-id]"
        . " | //div[contains(concat(' ', normalize-space(@class), ' '), ' iarf-chat-quote ')]"
        . " | //div[starts-with(@style, 'border-left')]";

    /** The markup of a mail or a digest, with the heading added to each quotation that has an author and no heading yet. */
    public static function for_mail( string $html ): string {
        if ( ! str_contains( $html, 'data-author=' ) ) {
            return $html;
        }
        $doc = self::document( $html );
        if ( null === $doc ) {
            return $html;
        }
        $quotes = ( new DOMXPath( $doc ) )->query(
            "//blockquote[@data-author] | //div[contains(concat(' ', normalize-space(@class), ' '), ' iarf-chat-quote ')][@data-author]"
        );
        foreach ( iterator_to_array( $quotes ) as $quote ) {
            if ( self::has_heading( $quote ) ) {
                continue;
            }
            $quote->insertBefore( self::heading( $doc, (string) $quote->getAttribute( 'data-author' ) ), $quote->firstChild );
        }
        return self::markup( $doc );
    }

    /**
     * The text a preview or a push shows: the reply without its quotations. When nothing else is
     * there, the quotation stays, so the preview is never empty.
     */
    public static function without_quotes( string $html ): string {
        if ( ! preg_match( '/border-left|data-author|data-activity-id|iarf-chat-quote/', $html ) ) {
            return $html;
        }
        $doc = self::document( $html );
        if ( null === $doc ) {
            return $html;
        }
        $quotes = iterator_to_array( ( new DOMXPath( $doc ) )->query( self::QUOTE_XPATH ) );
        if ( array() === $quotes ) {
            return $html;
        }
        foreach ( $quotes as $quote ) {
            if ( $quote->parentNode ) {
                $quote->parentNode->removeChild( $quote );
            }
        }
        $rest = self::markup( $doc );
        $has_text = '' !== trim( strip_tags( $rest ) );
        $has_media = 1 === preg_match( '/<(img|video|audio|iframe|object|embed)\b/i', $rest );
        return $has_text || $has_media ? $rest : $html;
    }

    private static function document( string $html ): ?DOMDocument {
        $doc = new DOMDocument( '1.0', 'UTF-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded = $doc->loadHTML( '<?xml encoding="UTF-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        return $loaded && null !== $doc->documentElement ? $doc : null;
    }

    private static function markup( DOMDocument $doc ): string {
        $out = '';
        foreach ( $doc->documentElement->childNodes as $child ) {
            $out .= $doc->saveHTML( $child );
        }
        return $out;
    }

    /** A quotation has a heading when its first words are one: the heading class, or a name followed by "wrote:". */
    private static function has_heading( DOMElement $quote ): bool {
        foreach ( $quote->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                if ( '' === trim( $child->textContent ) ) {
                    continue;
                }
                return false;
            }
            $classes = ' ' . preg_replace( '/\s+/', ' ', $child->getAttribute( 'class' ) ) . ' ';
            if ( str_contains( $classes, ' iarf-quote-header ' ) ) {
                return true;
            }
            return 'strong' === strtolower( $child->nodeName ) && 1 === preg_match( '/wrote:\s*$/u', trim( $child->textContent ) );
        }
        return false;
    }

    private static function heading( DOMDocument $doc, string $author ): DOMElement {
        $name = '' !== trim( $author ) ? trim( $author ) : __( 'Member', 'iarf-network' );
        $sentence = sprintf(
            /* translators: %s: the name of the member whose message is quoted. */
            __( '%s wrote:', 'iarf-network' ),
            self::NAME_MARK
        );
        [ $before, $after ] = array_pad( explode( self::NAME_MARK, $sentence, 2 ), 2, '' );

        $header = $doc->createElement( 'div' );
        $header->setAttribute( 'class', 'iarf-quote-header' );
        $header->appendChild( $doc->createTextNode( $before ) );
        $strong = $doc->createElement( 'strong' );
        $strong->appendChild( $doc->createTextNode( $name ) );
        $header->appendChild( $strong );
        $header->appendChild( $doc->createTextNode( $after ) );
        return $header;
    }
}
