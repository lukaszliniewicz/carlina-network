<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Strict DOM-based admission. The source, rather than translator HTML, defines structure. */
final class IARF_Activity_Translation_Content {
    private const TAGS = [ 'p', 'br', 'ul', 'ol', 'li', 'blockquote', 'strong', 'em', 'b', 'i', 'u', 's', 'del', 'a', 'span', 'code', 'pre', 'img', 'audio', 'video', 'source', 'div', 'h2', 'h3', 'h4', 'figure', 'figcaption' ];
    private const ATTRS = [ 'href', 'src', 'alt', 'title', 'class', 'rel', 'target', 'width', 'height', 'controls', 'poster', 'type', 'data-bp-mention', 'data-user-id', 'data-mention-id', 'preload', 'data-type', 'data-id', 'data-label', 'data-iarf-attachment-id', 'data-iarf-media-kind', 'data-iarf-viewer-url', 'data-iarf-download-url' ];
    // Editor-owned post bodies share the structural rule with a wider, still
    // fixed, tag set. Event descriptions live here.
    private const POST_TAGS = [ 'p', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'strong', 'em', 'b', 'i', 'u', 's', 'del', 'a', 'span', 'code', 'pre', 'img', 'figure', 'figcaption', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'hr', 'dl', 'dt', 'dd', 'sub', 'sup', 'audio', 'video', 'source' ];
    private const POST_ATTRS = [ 'href', 'src', 'alt', 'title', 'class', 'rel', 'target', 'width', 'height', 'controls', 'poster', 'type', 'colspan', 'rowspan', 'id', 'start' ];
    // Only source-sized markup is retained, and only inside one scoped call.
    private const CACHED_BYTES = 32768;

    /** @var array<string, array>|null Successful analyses keyed by SHA-256, while a scope is open. */
    private static ?array $scoped = null;

    /**
     * Run $callback with successful analyses reused by exact markup. A bulk read
     * analyzes each source while building its snapshot and again while
     * validating its active target; the scope ends with the callback.
     */
    public static function with_analysis_cache( callable $callback ) {
        if ( null !== self::$scoped ) return $callback();
        self::$scoped = [];
        try {
            return $callback();
        } finally {
            self::$scoped = null;
        }
    }

    public static function analyze( string $html, string $profile = 'activity' ): array|WP_Error {
        $tags = self::tags( $profile );
        if ( null === $tags ) return self::error( 'translation_markup_invalid' );
        if ( null === self::$scoped || strlen( $html ) > self::CACHED_BYTES ) return self::analyze_markup( $html, $profile, $tags );
        $key = $profile . ':' . hash( 'sha256', $html );
        if ( isset( self::$scoped[$key] ) ) return self::$scoped[$key];
        $analysis = self::analyze_markup( $html, $profile, $tags );
        if ( is_array( $analysis ) ) self::$scoped[$key] = $analysis;
        return $analysis;
    }

    /** @return array{0:list<string>,1:list<string>}|null */
    private static function tags( string $profile ): ?array {
        if ( 'activity' === $profile ) return [ self::TAGS, self::ATTRS ];
        if ( 'post' === $profile ) return [ self::POST_TAGS, self::POST_ATTRS ];
        return null;
    }

    private static function analyze_markup( string $html, string $profile, array $tags ): array|WP_Error {
        [ $allowed_tags, $allowed_attrs ] = $tags;
        if ( strlen( $html ) > 262144 || 1 !== preg_match( '//u', $html ) || str_contains( $html, "\0" ) ) return self::error( 'translation_content_limit' );
        if ( ! class_exists( 'DOMDocument' ) || ! function_exists( 'wp_kses' ) ) return self::error( 'translation_content_unavailable' );
        if ( preg_match( '/<!|<\?|&(?:#(?:x0*0|0+);)/i', $html ) ) return self::error( 'translation_markup_unsafe' );
        $allowed = [];
        foreach ( $allowed_tags as $tag ) $allowed[$tag] = array_fill_keys( $allowed_attrs, true );
        $sanitized = wp_kses( $html, $allowed, [ 'http', 'https', 'mailto' ] );
        $prior = libxml_use_internal_errors( true );
        libxml_clear_errors();
        try {
            $dom = new DOMDocument( '1.0', 'UTF-8' );
            $ok = $dom->loadHTML( '<?xml encoding="UTF-8"><html><body><div id="iarf-translation-root">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_COMPACT );
            $errors = libxml_get_errors();
            if ( ! $ok ) return self::error( 'translation_markup_invalid' );
            foreach ( $errors as $error ) if ( $error->level >= LIBXML_ERR_ERROR && 801 !== $error->code ) return self::error( 'translation_markup_invalid' );
            $root = $dom->getElementById( 'iarf-translation-root' );
            if ( ! $root || 1 !== $dom->getElementsByTagName( 'body' )->item( 0 )->childNodes->length ) return self::error( 'translation_markup_invalid' );
            if ( $sanitized !== $html ) {
                // Native BuddyPress mention links use single-quoted attributes.
                // KSES may normalize quotes/entities without changing meaning;
                // refuse any semantic change instead of rejecting safe storage.
                $safe_dom = new DOMDocument( '1.0', 'UTF-8' );
                libxml_clear_errors();
                if ( ! $safe_dom->loadHTML( '<?xml encoding="UTF-8"><html><body><div id="iarf-translation-root">' . $sanitized . '</div></body></html>', LIBXML_NONET | LIBXML_COMPACT ) ) return self::error( 'translation_markup_unsafe' );
                $safe_root = $safe_dom->getElementById( 'iarf-translation-root' );
                $canonical = $root->C14N();
                if ( ! $safe_root || ! is_string( $canonical ) || $canonical !== $safe_root->C14N() ) return self::error( 'translation_markup_unsafe' );
            }
            $shape = []; $protected = []; $identities = []; $nodes = 0;
            $walk = function ( DOMNode $node, int $depth, bool $frozen ) use ( &$walk, &$shape, &$protected, &$identities, &$nodes, $allowed_tags, $allowed_attrs, $profile ): bool {
                if ( ++$nodes > 4096 || $depth > 32 ) return false;
                if ( $node instanceof DOMText ) {
                    // Text slot placement and protected identity/text are structural.
                    $shape[] = '#text';
                    if ( $frozen ) $protected[] = $node->nodeValue;
                    elseif ( preg_match_all( '/(?<![\pL\pN_])@[\pL\pN_.-]+|https?:\/\/[^\s<>]+/u', $node->nodeValue, $matches ) ) foreach ( $matches[0] as $identity ) $protected[] = $identity;
                    // Event descriptions additionally keep e-mail addresses and
                    // bare www host names, which are data rather than prose.
                    if ( ! $frozen && 'post' === $profile ) foreach ( self::identities( $node->nodeValue ) as $identity ) $identities[] = $identity;
                    return true;
                }
                if ( ! $node instanceof DOMElement || ! in_array( $node->tagName, $allowed_tags, true ) ) return false;
                $attributes = [];
                foreach ( $node->attributes as $attribute ) {
                    if ( ! in_array( $attribute->name, $allowed_attrs, true ) ) return false;
                    if ( in_array( $attribute->name, [ 'href', 'src', 'poster', 'data-iarf-viewer-url', 'data-iarf-download-url' ], true ) && preg_match( '/^\s*(?:javascript|data|vbscript|file):/i', $attribute->value ) ) return false;
                    $attributes[$attribute->name] = $attribute->value;
                }
                ksort( $attributes );
                $shape[] = [ $node->tagName, $attributes ];
                $frozen = $frozen || in_array( $node->tagName, [ 'code', 'pre' ], true ) || isset( $attributes['data-bp-mention'] ) || isset( $attributes['data-user-id'] ) || isset( $attributes['data-mention-id'] ) || 'mention' === ( $attributes['data-type'] ?? '' ) || preg_match( '/(?:^|\s)(?:mention|bp-suggestions-mention|atwho-inserted)(?:\s|$)/', $attributes['class'] ?? '' );
                foreach ( $node->childNodes as $child ) if ( ! $walk( $child, $depth + 1, (bool) $frozen ) ) return false;
                $shape[] = '/' . $node->tagName;
                return true;
            };
            foreach ( $root->childNodes as $node ) if ( ! $walk( $node, 0, false ) ) return self::error( 'translation_markup_unsafe' );
            return [ 'html' => $html, 'skeleton' => $shape, 'protected' => $protected, 'identities' => $identities, 'bytes' => strlen( $html ), 'profile' => $profile ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors( $prior );
        }
    }

    public static function validate( string $source, string $target, string $profile = 'activity' ): string|WP_Error {
        $original = self::analyze( $source, $profile );
        if ( is_wp_error( $original ) ) return $original;
        $translated = self::analyze( $target, $profile );
        if ( is_wp_error( $translated ) ) return $translated;
        if ( $original['skeleton'] !== $translated['skeleton'] || $original['protected'] !== $translated['protected'] ) return self::error( 'translation_structure_changed' );
        // Event descriptions keep the exact multiset of e-mail addresses and
        // www host names; activities keep their existing contract.
        if ( 'post' === $profile && self::multiset( $original['identities'] ?? [] ) !== self::multiset( $translated['identities'] ?? [] ) ) return self::error( 'translation_structure_changed' );
        if ( '' !== trim( strip_tags( $source ) ) && '' === trim( strip_tags( $target ) ) ) return self::error( 'translation_content_empty' );
        return $target;
    }

    /** @return list<string> Normalised data identities in one text node. */
    private static function identities( string $text ): array {
        $identities = [];
        if ( preg_match_all( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/u', $text, $matches ) ) {
            foreach ( $matches[0] as $email ) $identities[] = 'email:' . strtolower( $email );
        }
        if ( preg_match_all( '/(?<![\pL\pN_.-])www\.[A-Za-z0-9.-]+\.[A-Za-z]{2,}/u', $text, $matches ) ) {
            foreach ( $matches[0] as $host ) $identities[] = 'www:' . strtolower( $host );
        }
        return $identities;
    }

    /** @param list<string> $values @return array<string,int> */
    private static function multiset( array $values ): array {
        $counts = array_count_values( $values );
        ksort( $counts, SORT_STRING );
        return $counts;
    }

    private static function error( string $code ): WP_Error {
        return new WP_Error( $code, 'Translation content could not be admitted.', [ 'status' => 400 ] );
    }
}
