<?php
/** Plain text from rich HTML, keeping the gaps between blocks. */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists( 'iarf_plain_text' ) ) {
	/**
	 * Turn rich HTML (a post, a reply, a notification) into one line of plain text.
	 *
	 * Stripping tags alone runs adjacent blocks together ("reformers.</p><p>What" becomes
	 * "reformers.What"), so block tags and line breaks become spaces first.
	 *
	 * @param mixed $html   Rich HTML.
	 * @param bool  $decode Decode entities (for text shown as text). Leave them encoded for
	 *                      text that still passes through WordPress's tag stripping, which
	 *                      would take a decoded "<b>" for a tag.
	 * @return string
	 */
	function iarf_plain_text( $html, bool $decode = true ): string {
		$html   = (string) $html;
		$spaced = preg_replace(
			'#</?(?:p|div|li|dd|dt|h[1-6]|blockquote|pre|tr|td|th|table|ul|ol|dl|section|article|aside|main|nav|header|footer|figure|figcaption|address|details|summary|option|br|hr)\b[^>]*>#i',
			' $0 ',
			$html
		);
		$text = wp_strip_all_tags( null === $spaced ? $html : $spaced );
		if ( $decode ) {
			$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		// Hard spaces, including a double-encoded "&amp;nbsp;", become plain spaces.
		$text = str_ireplace( array( "\u{00A0}", '&nbsp;' ), ' ', $text );
		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}
}

if ( ! function_exists( 'iarf_plain_text_lines' ) ) {
	/**
	 * Rich HTML as plain text that keeps its lines, for a calendar file: each paragraph, list
	 * item and line break ends a line. Line breaks already in the text stay.
	 *
	 * @param mixed $html Rich HTML, or plain text.
	 */
	function iarf_plain_text_lines( $html ): string {
		$html   = (string) $html;
		$broken = preg_replace( '#<br\b[^>]*>(?!\s*\n)|</(?:p|div|li|h[1-6]|blockquote|pre|tr)>(?!\s*\n)#i', "$0\n", $html );
		$text   = html_entity_decode( wp_strip_all_tags( null === $broken ? $html : $broken ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( str_replace( array( "\u{00A0}", '&nbsp;' ), ' ', $text ) );
	}
}

if ( ! function_exists( 'iarf_plain_text_excerpt' ) ) {
	/**
	 * The first words of rich HTML as plain text, for lists that print it as text.
	 *
	 * Words are cut by `wp_trim_words()`, which counts characters instead for languages such
	 * as Japanese; entities are decoded only after the cut, so the result is text to escape
	 * on output, never markup.
	 *
	 * @param mixed  $html  Rich HTML.
	 * @param int    $words Words to keep.
	 * @param string $more  Appended when the text was cut.
	 * @return string
	 */
	function iarf_plain_text_excerpt( $html, int $words, string $more = '...' ): string {
		$trimmed = wp_trim_words( iarf_plain_text( $html, false ), $words, $more );
		$text    = html_entity_decode( $trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// An encoded hard space ("&#160;") only becomes one here.
		$text = str_replace( "\u{00A0}", ' ', $text );
		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}
}
