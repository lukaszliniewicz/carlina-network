<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Network_Media_SVG_Helper {
    const MIME_TYPE = 'image/svg+xml';
    const META_KEY = '_iarf_network_svg_metadata';
    const DEFAULT_MAX_BYTES = 10485760;
    const DEFAULT_MAX_NODES = 20000;
    const DEFAULT_MAX_DEPTH = 100;
    const MAX_EMBEDDED_RASTER_BYTES = 2097152;
    const MIN_RESVG_VERSION = '0.40.0';
    const RECOMMENDED_RESVG_VERSION = '0.44.0';
    const MAX_RASTER_PIXELS = 12000000;
    /** Wall-clock limit for one renderer run, in seconds. A run that exceeds it is stopped and refused. */
    const RENDER_TIMEOUT_SECONDS = 20;
    /** Seconds a stopped renderer is given before it is killed. */
    const RENDER_KILL_AFTER_SECONDS = 2;
    const MAX_CUSTOM_PROPERTY_EXPANSION = 1048576;
    const MAX_CUSTOM_PROPERTY_SUBSTITUTIONS = 10000;
    const MAX_CUSTOM_PROPERTY_DEPTH = 16;
    const FORBIDDEN_ELEMENTS = [
        'animate', 'animatecolor', 'animatemotion', 'animatetransform', 'set',
        'script', 'foreignobject', 'iframe', 'embed', 'object', 'handler', 'listener',
    ];

    private static $resvg_status = null;

    public static function is_svg_mime( $mime ) {
        return self::MIME_TYPE === strtolower( trim( (string) $mime ) );
    }

    public static function max_bytes() {
        $limit = self::DEFAULT_MAX_BYTES;
        if ( function_exists( 'apply_filters' ) ) {
            /**
             * Filters the largest SVG file, in bytes, that the Network accepts. Return a number of bytes; the default
             * is 10 MiB and the least is 1 KiB.
             */
            $limit = (int) apply_filters( 'iarf_network_svg_max_bytes', $limit );
        }
        return max( 1024, $limit );
    }

    /**
     * Sanitize an uploaded SVG in place before WordPress stores or registers it.
     *
     * @return array|WP_Error
     */
    public static function sanitize_upload( $path ) {
        $path = (string) $path;
        if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
            return new WP_Error( 'svg_source_missing', 'The uploaded SVG could not be read.' );
        }

        $bytes = (int) filesize( $path );
        if ( $bytes <= 0 || $bytes > self::max_bytes() ) {
            return new WP_Error( 'svg_too_large', 'SVG files may be at most ' . (int) ceil( self::max_bytes() / 1048576 ) . ' MB.' );
        }

        $dirty = file_get_contents( $path );
        if ( false === $dirty ) {
            return new WP_Error( 'svg_source_missing', 'The uploaded SVG could not be read.' );
        }

        $result = self::sanitize_string( $dirty );
        if ( is_wp_error( $result ) ) return $result;

        $written = file_put_contents( $path, $result['svg'], LOCK_EX );
        if ( false === $written || $written <= 0 ) {
            return new WP_Error( 'svg_sanitize_write_failed', 'The sanitized SVG could not be saved.' );
        }

        unset( $result['svg'] );
        $result['bytes'] = (int) $written;
        return $result;
    }

    /**
     * Convert an arbitrary SVG document into the static subset accepted by Network.
     *
     * @return array|WP_Error
     */
    public static function sanitize_string( $dirty ) {
        $dirty = (string) $dirty;
        if ( '' === trim( $dirty ) || strlen( $dirty ) > self::max_bytes() ) {
            return new WP_Error( 'svg_invalid', 'The SVG file is empty or exceeds the SVG size limit.' );
        }
        if ( ! preg_match( '//u', $dirty ) || false !== strpos( $dirty, "\0" ) ) {
            return new WP_Error( 'svg_invalid_encoding', 'SVG files must contain valid UTF-8 XML.' );
        }
        if ( preg_match( '/<!\s*(?:DOCTYPE|ENTITY)\b/i', $dirty ) ) {
            return new WP_Error( 'svg_unsafe_xml', 'SVG files containing document types or XML entities are not supported.' );
        }
        if ( preg_match( '/<\s*foreignObject\b/i', $dirty ) ) {
            return new WP_Error( 'svg_foreign_object', 'This SVG uses embedded HTML. Export it as a static SVG without foreignObject content.' );
        }
        // An event handler is an attribute of a start tag. Text such as "on = yes" is not one, and a quoted value may hold ">".
        if ( preg_match( '/<\s*script\b|<[a-z][^\s>\/]*(?:\s+[^\s=>\/]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*\s+on[a-z0-9_-]+\s*=|javascript\s*:/i', $dirty ) ) {
            return new WP_Error( 'svg_active_content', 'SVG files containing scripts or event handlers are not supported.' );
        }
        if ( ! class_exists( '\\enshrined\\svgSanitize\\Sanitizer' ) ) {
            return new WP_Error( 'svg_sanitizer_unavailable', 'The SVG sanitizer is not installed.' );
        }

        $sanitizer = new \enshrined\svgSanitize\Sanitizer();
        $sanitizer->removeRemoteReferences( true );
        $sanitizer->setUseNestingLimit( 12 );
        $sanitizer->useThreshold( 500 );
        $sanitizer->removeXMLTag( true );
        $clean = $sanitizer->sanitize( $dirty );
        if ( false === $clean || '' === trim( (string) $clean ) ) {
            return new WP_Error( 'svg_parse_failed', 'The SVG XML could not be parsed.' );
        }

        $result = self::apply_static_policy( (string) $clean );
        if ( is_wp_error( $result ) ) return $result;

        $issues = [];
        foreach ( (array) $sanitizer->getXmlIssues() as $issue ) {
            $message = trim( (string) ( $issue['message'] ?? '' ) );
            if ( '' !== $message ) $issues[] = $message;
            if ( count( $issues ) >= 20 ) break;
        }
        $result['issues'] = array_values( array_unique( $issues ) );
        $result['changed'] = hash( 'sha256', $dirty ) !== hash( 'sha256', $result['svg'] );
        return $result;
    }

    /**
     * Apply the Network static policy to an SVG document. The document is policed
     * first, so a rule or attribute that the policy drops cannot supply a value.
     * Its custom properties are then resolved, and the result is policed again
     * whenever the resolution changed it. The last step is always the policy:
     * stored files and the input to the rasterizer both pass through here.
     *
     * @return array|WP_Error Policy result with the serialized 'svg'.
     */
    public static function apply_static_policy( $svg ) {
        $policed = self::enforce_static_policy( (string) $svg );
        if ( is_wp_error( $policed ) ) return $policed;

        $resolved = self::resolve_static_custom_properties( $policed['svg'] );
        if ( is_wp_error( $resolved ) ) return $resolved;
        if ( $resolved === $policed['svg'] ) return $policed;

        return self::enforce_static_policy( $resolved );
    }

    /**
     * Resolve CSS custom properties before storage and rasterization.
     *
     * Browsers support var(--token) in SVG presentation attributes, while
     * static renderers such as resvg currently treat unresolved paint values
     * as black. Network SVGs are static, so replacing their declared tokens
     * with literal values preserves the visual result and makes derivatives
     * deterministic across renderers and email clients.
     *
     * Substitution works on the parsed tree, so a value is only ever text: it
     * cannot add an attribute, an element or a reference. Each variable is
     * expanded once, and the total expanded size and the number of
     * substitutions are bounded.
     *
     * @return string|WP_Error The resolved document, serialized.
     */
    public static function resolve_static_custom_properties( $svg ) {
        $svg = (string) $svg;
        if ( false === stripos( $svg, 'var(' ) ) return $svg;

        $previous = libxml_use_internal_errors( true );
        $document = new DOMDocument();
        $loaded = $document->loadXML( $svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( ! $loaded || ! ( $document->documentElement instanceof DOMElement ) ) {
            return new WP_Error( 'svg_parse_failed', 'The SVG XML could not be parsed.' );
        }
        $root = $document->documentElement;

        $variables = self::collect_static_custom_properties( $root );
        if ( is_wp_error( $variables ) ) return $variables;

        $budget = [ 'expanded' => 0, 'substitutions' => 0, 'values' => [] ];
        $substituted = self::substitute_document( $root, $variables, $budget );
        if ( is_wp_error( $substituted ) ) return $substituted;

        $stripped = self::remove_custom_property_declarations( $root );
        if ( is_wp_error( $stripped ) ) return $stripped;

        $resolved = $document->saveXML( $root );
        if ( false === $resolved || preg_match( '/var\s*\(/i', $resolved ) ) {
            return new WP_Error( 'svg_unresolved_custom_property', 'The SVG contains a CSS custom property that could not be resolved safely.' );
        }
        return $resolved;
    }

    /**
     * Collect the global custom property declarations: those in a style rule
     * whose selector names svg or :root, and those in the root style attribute.
     * A declaration anywhere else is refused.
     *
     * @return array|WP_Error
     */
    private static function collect_static_custom_properties( DOMElement $root ) {
        // Possessive quantifiers and the lookbehinds keep each match linear in the length of the
        // text: a declaration starts at a token boundary, and a selector starts after a brace.
        $declaration_pattern = '/(?<![A-Za-z0-9_-])(--[A-Za-z_][A-Za-z0-9_-]*+)\s*+:\s*+([^;{}]++);?/';
        $variables = [];
        $collected = 0;

        $root_style = self::attribute_case_insensitive( $root, 'style' );
        $declarations = [];
        if ( '' !== $root_style && false === preg_match_all( $declaration_pattern, $root_style, $declarations, PREG_SET_ORDER ) ) {
            return self::pattern_failed();
        }
        foreach ( $declarations as $declaration ) {
            $variables[ (string) $declaration[1] ] = trim( (string) $declaration[2] );
            $collected++;
        }

        foreach ( self::elements_named( $root, 'style' ) as $style ) {
            $rules = [];
            if ( false === preg_match_all( '/(?<![^{}])([^{}]++)\{([^{}]*+)\}/s', (string) $style->textContent, $rules, PREG_SET_ORDER ) ) {
                return self::pattern_failed();
            }
            foreach ( $rules as $rule ) {
                $declarations = [];
                $found = preg_match_all( $declaration_pattern, (string) $rule[2], $declarations, PREG_SET_ORDER );
                if ( false === $found ) return self::pattern_failed();
                if ( 0 === $found ) continue;
                if ( ! self::selector_list_is_global( (string) $rule[1] ) ) {
                    return new WP_Error( 'svg_scoped_custom_property', 'SVG CSS custom properties must be declared globally on svg or :root.' );
                }
                foreach ( $declarations as $declaration ) {
                    $variables[ (string) $declaration[1] ] = trim( (string) $declaration[2] );
                    $collected++;
                }
            }
        }

        $total = self::count_declarations( $root, $declaration_pattern );
        if ( false === $total ) return self::pattern_failed();
        if ( $total !== $collected ) {
            return new WP_Error( 'svg_scoped_custom_property', 'SVG CSS custom properties must be declared globally on svg or :root.' );
        }
        return $variables;
    }

    /** A pattern that could not run refuses the document: it is never read as having no custom properties. */
    private static function pattern_failed() {
        return new WP_Error( 'svg_custom_property_parse_failed', 'The SVG CSS custom properties could not be parsed.' );
    }

    private static function selector_list_is_global( $selectors ) {
        foreach ( explode( ',', trim( $selectors ) ) as $selector ) {
            if ( in_array( strtolower( trim( $selector ) ), [ 'svg', ':root', 'svg:root' ], true ) ) return true;
        }
        return false;
    }

    /** @return int|false Declarations found in text nodes and attribute values; false when the pattern could not run. */
    private static function count_declarations( DOMNode $node, $pattern ) {
        $count = 0;
        if ( $node instanceof DOMElement ) {
            foreach ( $node->attributes as $attribute ) {
                $found = preg_match_all( $pattern, (string) $attribute->nodeValue );
                if ( false === $found ) return false;
                $count += $found;
            }
        } elseif ( $node instanceof DOMText || $node instanceof DOMCdataSection ) {
            $found = preg_match_all( $pattern, (string) $node->data );
            if ( false === $found ) return false;
            $count += $found;
        }
        foreach ( $node->childNodes as $child ) {
            $below = self::count_declarations( $child, $pattern );
            if ( false === $below ) return false;
            $count += $below;
        }
        return $count;
    }

    /** @return DOMElement[] */
    private static function elements_named( DOMElement $root, $name ) {
        $matches = [];
        $stack = [ $root ];
        while ( $stack ) {
            $node = array_pop( $stack );
            if ( ! $node instanceof DOMElement ) continue;
            if ( strtolower( (string) $node->localName ) === $name ) $matches[] = $node;
            foreach ( $node->childNodes as $child ) $stack[] = $child;
        }
        return $matches;
    }

    /**
     * Replace var() references in every attribute value and text node.
     *
     * @return null|WP_Error
     */
    private static function substitute_document( DOMElement $root, array $variables, array &$budget ) {
        $stack = [ $root ];
        while ( $stack ) {
            $node = array_pop( $stack );
            if ( $node instanceof DOMElement ) {
                foreach ( $node->attributes as $attribute ) {
                    $value = (string) $attribute->nodeValue;
                    if ( false === stripos( $value, 'var(' ) ) continue;
                    $resolved = self::substitute_custom_properties( $value, $variables, $budget, [], 0 );
                    if ( is_wp_error( $resolved ) ) return $resolved;
                    self::put_text( $attribute, $resolved );
                }
            } elseif ( $node instanceof DOMText || $node instanceof DOMCdataSection ) {
                $value = (string) $node->data;
                if ( false !== stripos( $value, 'var(' ) ) {
                    $resolved = self::substitute_custom_properties( $value, $variables, $budget, [], 0 );
                    if ( is_wp_error( $resolved ) ) return $resolved;
                    $node->data = $resolved;
                }
            }
            foreach ( $node->childNodes as $child ) $stack[] = $child;
        }
        return null;
    }

    /**
     * Set an attribute to a literal value. Assigning nodeValue parses entity
     * references in the value again, so text is appended instead.
     */
    private static function put_text( DOMAttr $attribute, $value ) {
        while ( $attribute->firstChild ) $attribute->removeChild( $attribute->firstChild );
        $attribute->appendChild( $attribute->ownerDocument->createTextNode( (string) $value ) );
    }

    /**
     * Remove custom property declarations from style elements and the root
     * style attribute, once their values have been substituted.
     *
     * @return null|WP_Error
     */
    private static function remove_custom_property_declarations( DOMElement $root ) {
        $pattern = '/(?<![A-Za-z0-9_-])--[A-Za-z_][A-Za-z0-9_-]*+\s*+:\s*+[^;{}]++;?/';
        foreach ( self::elements_named( $root, 'style' ) as $style ) {
            $text = (string) $style->textContent;
            $stripped = preg_replace( $pattern, '', $text );
            if ( ! is_string( $stripped ) ) {
                return new WP_Error( 'svg_unresolved_custom_property', 'The SVG contains a CSS custom property that could not be resolved safely.' );
            }
            if ( $stripped === $text ) continue;
            while ( $style->firstChild ) $style->removeChild( $style->firstChild );
            $style->appendChild( $style->ownerDocument->createTextNode( $stripped ) );
        }

        $root_style = self::attribute_name_node( $root, 'style' );
        if ( $root_style ) {
            $stripped = preg_replace( $pattern, '', (string) $root_style->nodeValue );
            if ( ! is_string( $stripped ) ) {
                return new WP_Error( 'svg_unresolved_custom_property', 'The SVG contains a CSS custom property that could not be resolved safely.' );
            }
            self::put_text( $root_style, $stripped );
        }
        return null;
    }

    /**
     * Replace var() references in one value. $budget is shared across the
     * whole document, so every expansion, including one nested inside a
     * variable's value, counts once towards the limits.
     *
     * @return string|WP_Error
     */
    private static function substitute_custom_properties( $text, array $variables, array &$budget, array $stack, $depth ) {
        $text = (string) $text;
        if ( $depth > self::MAX_CUSTOM_PROPERTY_DEPTH ) {
            return new WP_Error( 'svg_custom_property_depth', 'The SVG contains excessively nested CSS custom properties.' );
        }

        $pattern = '/var\(\s*+(--[A-Za-z_][A-Za-z0-9_-]*+)\s*+(?:,\s*+([^()]*+))?\)/i';
        for ( $pass = 0; $pass < 32; $pass++ ) {
            $found = preg_match( $pattern, $text );
            if ( false === $found ) return self::pattern_failed();
            if ( 0 === $found ) break;
            $error = null;
            $text = preg_replace_callback( $pattern, static function( $match ) use ( $variables, &$budget, $stack, $depth, &$error ) {
                $budget['substitutions']++;
                if ( $budget['substitutions'] > self::MAX_CUSTOM_PROPERTY_SUBSTITUTIONS ) {
                    $error = self::custom_property_too_large();
                    return '';
                }

                $name = (string) $match[1];
                if ( array_key_exists( $name, $variables ) ) {
                    $replacement = self::resolve_custom_property( $name, $variables, $budget, $stack, $depth );
                } elseif ( isset( $match[2] ) && '' !== trim( (string) $match[2] ) ) {
                    $replacement = self::substitute_custom_properties( trim( (string) $match[2] ), $variables, $budget, $stack, $depth + 1 );
                } else {
                    $replacement = new WP_Error( 'svg_unresolved_custom_property', sprintf( 'The SVG references undefined CSS custom property %s.', $name ) );
                }

                if ( is_wp_error( $replacement ) ) {
                    $error = $replacement;
                    return '';
                }
                $budget['expanded'] += strlen( (string) $replacement );
                if ( $budget['expanded'] > self::MAX_CUSTOM_PROPERTY_EXPANSION ) {
                    $error = self::custom_property_too_large();
                    return '';
                }
                return (string) $replacement;
            }, $text );
            if ( is_wp_error( $error ) ) return $error;
            if ( ! is_string( $text ) ) {
                return new WP_Error( 'svg_custom_property_parse_failed', 'The SVG CSS custom properties could not be parsed.' );
            }
        }

        $leftover = preg_match( '/var\s*\(/i', $text );
        if ( false === $leftover ) return self::pattern_failed();
        if ( 1 === $leftover ) {
            return new WP_Error( 'svg_unresolved_custom_property', 'The SVG contains a CSS custom property expression that is not supported.' );
        }
        return $text;
    }

    /**
     * Expand one variable once and keep the result for later references.
     *
     * @return string|WP_Error
     */
    private static function resolve_custom_property( $name, array $variables, array &$budget, array $stack, $depth ) {
        if ( array_key_exists( $name, $budget['values'] ) ) return $budget['values'][ $name ];
        if ( in_array( $name, $stack, true ) ) {
            return new WP_Error( 'svg_custom_property_cycle', 'The SVG contains a circular CSS custom property.' );
        }

        $value = self::substitute_custom_properties( (string) $variables[ $name ], $variables, $budget, array_merge( $stack, [ $name ] ), $depth + 1 );
        if ( is_wp_error( $value ) ) return $value;
        $budget['values'][ $name ] = $value;
        return $value;
    }

    private static function attribute_name_node( DOMElement $element, $name ) {
        foreach ( $element->attributes as $attribute ) {
            if ( strtolower( (string) $attribute->nodeName ) === strtolower( (string) $name ) ) return $attribute;
        }
        return null;
    }

    /** @return WP_Error */
    private static function custom_property_too_large() {
        return new WP_Error( 'svg_custom_property_too_large', 'The SVG CSS custom properties expand beyond the allowed size or number of references.' );
    }

    /**
     * Apply Network's stricter static SVG policy after the dependency allow-list.
     *
     * @return array|WP_Error
     */
    private static function enforce_static_policy( $clean ) {
        $previous = libxml_use_internal_errors( true );
        $document = new DOMDocument();
        $loaded = $document->loadXML( $clean, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( ! $loaded || ! ( $document->documentElement instanceof DOMElement ) ) {
            return new WP_Error( 'svg_parse_failed', 'The sanitized SVG XML could not be parsed.' );
        }

        $root = $document->documentElement;
        if ( 'svg' !== strtolower( (string) $root->localName ) ) {
            return new WP_Error( 'svg_invalid_root', 'The uploaded document is not an SVG image.' );
        }
        if ( $root->namespaceURI && 'http://www.w3.org/2000/svg' !== (string) $root->namespaceURI ) {
            return new WP_Error( 'svg_invalid_namespace', 'The uploaded document does not use the SVG namespace.' );
        }
        if ( '' === (string) $root->getAttribute( 'xmlns' ) ) {
            $root->setAttribute( 'xmlns', 'http://www.w3.org/2000/svg' );
        }

        $stack = [ [ $root, 1 ] ];
        $node_count = 0;
        $embedded_bytes = 0;
        /**
         * Filters the most XML nodes an SVG may hold before it is refused as too complex. Return a number; the
         * default is 20,000 and the least is 100.
         */
        $max_nodes = function_exists( 'apply_filters' )
            ? max( 100, (int) apply_filters( 'iarf_network_svg_max_nodes', self::DEFAULT_MAX_NODES ) )
            : self::DEFAULT_MAX_NODES;
        /**
         * Filters how deeply the nodes of an SVG may nest before it is refused as too complex. Return a number; the
         * default is 100 and the least is 10.
         */
        $max_depth = function_exists( 'apply_filters' )
            ? max( 10, (int) apply_filters( 'iarf_network_svg_max_depth', self::DEFAULT_MAX_DEPTH ) )
            : self::DEFAULT_MAX_DEPTH;

        while ( $stack ) {
            list( $node, $depth ) = array_pop( $stack );
            $node_count++;
            if ( $node_count > $max_nodes || $depth > $max_depth ) {
                return new WP_Error( 'svg_too_complex', 'The SVG is too complex to process safely.' );
            }

            if ( $node instanceof DOMElement ) {
                $tag_name = strtolower( (string) $node->localName );
                if ( in_array( $tag_name, self::FORBIDDEN_ELEMENTS, true ) ) {
                    if ( $node->parentNode ) $node->parentNode->removeChild( $node );
                    continue;
                }
                $attributes = [];
                foreach ( $node->attributes as $attribute ) $attributes[] = $attribute;
                foreach ( $attributes as $attribute ) {
                    $name = strtolower( (string) $attribute->nodeName );
                    $value = trim( (string) $attribute->nodeValue );
                    if ( strlen( $value ) > 65536
                        || 0 === strpos( $name, 'on' )
                        || 0 === strpos( $name, 'data-' )
                        || in_array( $name, [ 'base', 'xml:base' ], true )
                    ) {
                        $node->removeAttributeNode( $attribute );
                        continue;
                    }
                    if ( preg_match( '/(?:javascript|vbscript)\s*:/i', $value ) ) {
                        $node->removeAttributeNode( $attribute );
                        continue;
                    }
                    if ( preg_match_all( '/url\s*\(\s*([^\)]+)\s*\)/i', $value, $url_matches ) ) {
                        $unsafe_reference = false;
                        foreach ( $url_matches[1] as $reference ) {
                            $reference = trim( trim( (string) $reference ), "\"'" );
                            if ( ! preg_match( '/^#[A-Za-z_][A-Za-z0-9_.:-]*$/', $reference ) ) {
                                $unsafe_reference = true;
                                break;
                            }
                        }
                        if ( $unsafe_reference ) {
                            $node->removeAttributeNode( $attribute );
                            continue;
                        }
                    }
                    if ( 'style' === $name ) {
                        $safe_style = self::sanitize_css( $value );
                        if ( '' === $safe_style ) $node->removeAttributeNode( $attribute );
                        else self::put_text( $attribute, $safe_style );
                        continue;
                    }
                    if ( false !== strpos( $name, 'href' ) || 'src' === $name ) {
                        if ( 'a' === $tag_name || ! self::is_safe_embedded_reference( $value ) ) {
                            $node->removeAttributeNode( $attribute );
                            continue;
                        }
                        if ( 0 === stripos( $value, 'data:' ) ) {
                            $decoded_bytes = self::data_uri_bytes( $value );
                            if ( $decoded_bytes < 0 ) {
                                if ( $node->parentNode ) $node->parentNode->removeChild( $node );
                                continue 2;
                            }
                            $embedded_bytes += $decoded_bytes;
                            if ( $embedded_bytes > self::MAX_EMBEDDED_RASTER_BYTES ) {
                                return new WP_Error( 'svg_embedded_images_too_large', 'Embedded raster images in the SVG exceed the 2 MB limit.' );
                            }
                        }
                    }
                }

                if ( 'style' === $tag_name ) {
                    $safe_css = self::sanitize_css( (string) $node->textContent, true );
                    if ( '' === $safe_css ) {
                        if ( $node->parentNode ) $node->parentNode->removeChild( $node );
                        continue;
                    }
                    while ( $node->firstChild ) $node->removeChild( $node->firstChild );
                    $node->appendChild( $document->createTextNode( $safe_css ) );
                }
            }

            $children = [];
            $processing = [];
            foreach ( $node->childNodes as $child ) {
                if ( $child instanceof DOMProcessingInstruction ) {
                    $processing[] = $child;
                    continue;
                }
                $children[] = $child;
            }
            foreach ( $processing as $child ) $node->removeChild( $child );
            foreach ( array_reverse( $children ) as $child ) $stack[] = [ $child, $depth + 1 ];
        }

        $dimensions = self::normalize_dimensions( $root );
        if ( is_wp_error( $dimensions ) ) return $dimensions;

        $svg = $document->saveXML( $root, LIBXML_NOEMPTYTAG );
        if ( false === $svg || '' === trim( $svg ) ) {
            return new WP_Error( 'svg_serialize_failed', 'The sanitized SVG could not be serialized.' );
        }

        return [
            'svg' => $svg,
            'width' => $dimensions['width'],
            'height' => $dimensions['height'],
            'view_box' => $dimensions['view_box'],
            'node_count' => $node_count,
        ];
    }

    private static function sanitize_css( $css, $stylesheet = false ) {
        $css = trim( (string) $css );
        if ( '' === $css || strlen( $css ) > ( $stylesheet ? 262144 : 32768 ) ) return '';
        if ( 0 !== preg_match( '/(?:\\\\|expression\s*\(|javascript\s*:|vbscript\s*:|behavior\s*:|-moz-binding|<|>)/i', $css ) ) return '';
        if ( $stylesheet ) {
            // At-rules such as @media and @keyframes go with their contents; the other rules stay.
            $css = self::strip_at_rules( $css );
            if ( null === $css ) return '';
        }
        $css = trim( $css );
        if ( '' === $css || false !== strpos( $css, '@' ) ) return '';

        $references = preg_match_all( '/url\s*\(\s*([^\)]+)\s*\)/i', $css, $matches );
        if ( false === $references ) return '';
        foreach ( $matches[1] ?? [] as $reference ) {
            $reference = trim( trim( (string) $reference ), "\"'" );
            if ( 1 !== preg_match( '/^#[A-Za-z_][A-Za-z0-9_.:-]*$/', $reference ) ) return '';
        }
        return $css;
    }

    /**
     * Remove the at-rules from a stylesheet: statements such as @import, and blocks such as
     * @media and @keyframes with everything inside them. Returns null when the braces do not
     * balance, so the caller refuses the stylesheet.
     *
     * @return string|null
     */
    private static function strip_at_rules( $css ) {
        $output = '';
        $depth = 0;
        $in_at_rule = false;
        $at_rule_depth = 0;
        $length = strlen( $css );
        for ( $i = 0; $i < $length; $i++ ) {
            $char = $css[ $i ];
            if ( $in_at_rule ) {
                if ( '{' === $char ) {
                    $at_rule_depth++;
                } elseif ( '}' === $char ) {
                    if ( 0 === $at_rule_depth ) return null;
                    $at_rule_depth--;
                    if ( 0 === $at_rule_depth ) $in_at_rule = false;
                } elseif ( ';' === $char && 0 === $at_rule_depth ) {
                    $in_at_rule = false;
                }
                continue;
            }
            if ( '@' === $char ) {
                $in_at_rule = true;
                $at_rule_depth = 0;
                continue;
            }
            if ( '{' === $char ) {
                $depth++;
            } elseif ( '}' === $char ) {
                if ( 0 === $depth ) return null;
                $depth--;
            }
            $output .= $char;
        }
        return $in_at_rule || 0 !== $depth ? null : $output;
    }

    private static function is_safe_embedded_reference( $value ) {
        $value = (string) $value;
        // Whitespace before the comma of a data address is refused rather than stripped: the renderer
        // does not strip it, so the type it reads can differ from the type checked here.
        $comma = strpos( $value, ',' );
        if ( false !== $comma && 0 !== preg_match( '/[\x00-\x20]/', substr( $value, 0, $comma ) ) ) return false;
        $value = preg_replace( '/[\x00-\x20]+/', '', $value );
        if ( preg_match( '/^#[A-Za-z_][A-Za-z0-9_.:-]*$/', $value ) ) return true;
        return (bool) preg_match( '#^data:image/(?:png|gif|jpe?g|webp);base64,[A-Za-z0-9+/=]+$#i', $value );
    }

    private static function data_uri_bytes( $value ) {
        $comma = strpos( (string) $value, ',' );
        if ( false === $comma ) return -1;
        $payload = substr( (string) $value, $comma + 1 );
        if ( '' === $payload || false === base64_decode( $payload, true ) ) return -1;
        $padding = substr_count( substr( $payload, -2 ), '=' );
        return max( 0, (int) floor( strlen( $payload ) * 3 / 4 ) - $padding );
    }

    private static function normalize_dimensions( DOMElement $root ) {
        $view_box = self::attribute_case_insensitive( $root, 'viewbox' );
        $width = self::parse_length( self::attribute_case_insensitive( $root, 'width' ) );
        $height = self::parse_length( self::attribute_case_insensitive( $root, 'height' ) );

        if ( '' === $view_box ) {
            if ( $width <= 0 || $height <= 0 ) {
                return new WP_Error( 'svg_missing_dimensions', 'SVG files must define a viewBox or fixed width and height.' );
            }
            $values = [ 0.0, 0.0, $width, $height ];
            $view_box = '0 0 ' . self::number_string( $width ) . ' ' . self::number_string( $height );
        } else {
            $parts = preg_split( '/[\s,]+/', trim( $view_box ) );
            if ( 4 !== count( $parts ) ) {
                return new WP_Error( 'svg_invalid_viewbox', 'The SVG viewBox must contain four finite numbers.' );
            }
            $values = array_map( 'floatval', $parts );
            foreach ( $parts as $index => $part ) {
                if ( ! preg_match( '/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i', $part )
                    || ! is_finite( $values[ $index ] )
                    || abs( $values[ $index ] ) > 1000000000
                ) {
                    return new WP_Error( 'svg_invalid_viewbox', 'The SVG viewBox must contain four finite numbers.' );
                }
            }
        }

        $view_width = (float) $values[2];
        $view_height = (float) $values[3];
        if ( $view_width <= 0 || $view_height <= 0 || $view_width > 10000000 || $view_height > 10000000 ) {
            return new WP_Error( 'svg_invalid_dimensions', 'The SVG dimensions are invalid or unreasonably large.' );
        }
        $ratio = max( $view_width / $view_height, $view_height / $view_width );
        if ( $ratio > 1000 ) {
            return new WP_Error( 'svg_invalid_aspect_ratio', 'The SVG aspect ratio is too extreme to display.' );
        }

        if ( $width <= 0 ) $width = min( 100000, $view_width );
        if ( $height <= 0 ) $height = min( 100000, $view_height );
        if ( $width > 100000 || $height > 100000 ) {
            return new WP_Error( 'svg_invalid_dimensions', 'The SVG dimensions are too large to display safely.' );
        }
        $root->setAttribute( 'viewBox', implode( ' ', array_map( [ __CLASS__, 'number_string' ], $values ) ) );

        return [
            'width' => max( 1, (int) round( $width ) ),
            'height' => max( 1, (int) round( $height ) ),
            'view_box' => implode( ' ', array_map( [ __CLASS__, 'number_string' ], $values ) ),
        ];
    }

    private static function attribute_case_insensitive( DOMElement $element, $name ) {
        foreach ( $element->attributes as $attribute ) {
            if ( strtolower( (string) $attribute->nodeName ) === strtolower( (string) $name ) ) {
                return trim( (string) $attribute->nodeValue );
            }
        }
        return '';
    }

    private static function parse_length( $value ) {
        $value = trim( (string) $value );
        if ( ! preg_match( '/^([+-]?(?:\d+(?:\.\d*)?|\.\d+))(px|pt|pc|in|cm|mm)?$/i', $value, $matches ) ) return 0.0;
        $number = (float) $matches[1];
        $unit = strtolower( (string) ( $matches[2] ?? 'px' ) );
        $multipliers = [ 'px' => 1, 'pt' => 96 / 72, 'pc' => 16, 'in' => 96, 'cm' => 96 / 2.54, 'mm' => 96 / 25.4 ];
        return $number > 0 && is_finite( $number ) ? $number * ( $multipliers[ $unit ?: 'px' ] ?? 1 ) : 0.0;
    }

    private static function number_string( $number ) {
        $formatted = rtrim( rtrim( sprintf( '%.6F', (float) $number ), '0' ), '.' );
        return '-0' === $formatted || '' === $formatted ? '0' : $formatted;
    }

    public static function attachment_metadata( $result, $relative_file = '' ) {
        return [
            'width' => (int) ( $result['width'] ?? 0 ),
            'height' => (int) ( $result['height'] ?? 0 ),
            'file' => (string) $relative_file,
            'sizes' => [],
            'image_meta' => [],
            'iarf_svg' => [
                'view_box' => (string) ( $result['view_box'] ?? '' ),
                'node_count' => (int) ( $result['node_count'] ?? 0 ),
                'sanitized' => true,
            ],
        ];
    }

    /**
     * Build a conventional image profile from SVG, using resvg when available.
     * The rasterizer reads a policed copy in an empty directory of its own, and
     * the vector profile is that same policed document. When resvg is
     * unavailable, web profiles remain vector SVG; the email service
     * deliberately replaces the SVG email variant with a safe notice.
     */
    public static function build_profile( $source_path, $profile, $definition, $dir, $context_label = 'SVG source' ) {
        $profile = sanitize_key( (string) $profile );
        $width = max( 1, (int) ( $definition['width'] ?? 1200 ) );
        $source_svg = @file_get_contents( $source_path );
        if ( ! is_string( $source_svg ) ) {
            return new WP_Error( 'svg_source_missing', 'The SVG source could not be read for rasterization.' );
        }
        $policed = self::apply_static_policy( $source_svg );
        if ( is_wp_error( $policed ) ) return $policed;
        $policed_svg = (string) $policed['svg'];

        $resvg_status = self::resvg_status();
        $resvg = self::detect_resvg_binary();
        if ( $resvg ) {
            $raster = self::rasterize_profile( $resvg, $resvg_status, $policed_svg, $profile, $width, $definition, $dir, $context_label );
            if ( is_array( $raster ) ) return $raster;
            $raster_error = $raster;
        } else {
            $raster_error = ! empty( $resvg_status['available'] )
                ? sprintf( 'The installed resvg version %s is older than the required %s.', (string) ( $resvg_status['version'] ?? 'unknown' ), self::MIN_RESVG_VERSION )
                : 'A compatible resvg renderer is not installed.';
        }

        $destination = trailingslashit( $dir ) . $profile . '.svg';
        @unlink( $destination );
        if ( false === @file_put_contents( $destination, $policed_svg, LOCK_EX ) ) {
            return new WP_Error( 'svg_derivative_failed', sprintf( 'Could not create the %s vector profile for %s.', $profile, $context_label ) );
        }
        return [
            'profile' => $profile,
            'path' => $destination,
            'width' => 0,
            'height' => 0,
            'mime_type' => self::MIME_TYPE,
            'bytes' => (int) filesize( $destination ),
            'vector_fallback' => true,
            'raster_error' => $raster_error,
        ];
    }

    /**
     * The timeout wrapper for one renderer run. Where the timeout command is not installed
     * the run is not wrapped, as a missing renderer is not wrapped either.
     */
    private static function render_timeout_prefix() {
        if ( ! function_exists( 'exec' ) ) return '';
        /**
         * Filters how many seconds one SVG renderer run may take before it is stopped. Return a number from 1 to 300;
         * the default is 20.
         */
        $seconds = max( 1, min( 300, (int) apply_filters( 'iarf_network_svg_render_timeout', self::RENDER_TIMEOUT_SECONDS ) ) );
        $output = [];
        $code = 1;
        @exec( 'command -v timeout 2>/dev/null', $output, $code );
        if ( 0 !== $code || empty( $output ) ) return '';
        return 'timeout -k ' . self::RENDER_KILL_AFTER_SECONDS . ' ' . $seconds . ' ';
    }

    /**
     * Render the policed document from a directory that holds nothing else,
     * then build the raster profile from the PNG.
     *
     * @return array|string The built profile, or the reason it could not be built.
     */
    private static function rasterize_profile( $resvg, array $resvg_status, $policed_svg, $profile, $width, $definition, $dir, $context_label ) {
        $render_dir = self::create_render_directory( $dir, $profile );
        if ( '' === $render_dir ) return 'The SVG renderer workspace could not be created.';

        try {
            $render_source = $render_dir . DIRECTORY_SEPARATOR . 'source.svg';
            $png_path = $render_dir . DIRECTORY_SEPARATOR . 'render.png';
            if ( false === @file_put_contents( $render_source, $policed_svg, LOCK_EX ) ) {
                return 'The SVG renderer copy could not be written.';
            }

            // The height limit keeps the render inside the pixel budget before any pixel is drawn,
            // so a tall or wide viewBox cannot allocate more than MAX_RASTER_PIXELS.
            $height_limit = intdiv( self::MAX_RASTER_PIXELS, max( 1, $width ) );
            if ( $height_limit < 1 ) return 'The SVG raster size is outside the allowed limits.';
            $command = self::render_timeout_prefix()
                . escapeshellarg( $resvg )
                . ' --width ' . $width
                . ' --height ' . $height_limit
                . self::resvg_font_arguments()
                . ( 'email' === $profile ? ' --background ' . escapeshellarg( '#ffffff' ) : '' )
                . ' ' . escapeshellarg( $render_source )
                . ' ' . escapeshellarg( $png_path ) . ' 2>&1';
            $output = [];
            $code = 1;
            @exec( $command, $output, $code );
            if ( 0 !== $code || ! is_file( $png_path ) || filesize( $png_path ) <= 0 ) {
                return 'The SVG renderer did not produce a usable PNG.';
            }

            $renderer_output = implode( "\n", array_slice( $output, 0, 200 ) );
            $quality = preg_match( '/Failed to parse (?:fill|stroke|paint) value[^\n]*Fallback/i', $renderer_output )
                ? new WP_Error( 'svg_raster_style_failed', 'The SVG renderer could not resolve one or more paint values.' )
                : ( preg_match( '/<text\b/i', $policed_svg ) && preg_match( '/No match for .*font-family/i', $renderer_output )
                    ? new WP_Error( 'svg_raster_font_failed', 'The SVG renderer could not resolve one or more font families.' )
                    : self::validate_rasterized_png( $png_path, $policed_svg ) );
            if ( is_wp_error( $quality ) ) return $quality->get_error_message();

            $built = 'email' === $profile
                ? IARF_Network_Media_Image_Helper::build_email_profile( $png_path, 'image/png', $dir, $context_label )
                : IARF_Network_Media_Image_Helper::build_webp_profile(
                    $png_path,
                    'image/png',
                    $profile,
                    array_merge( $definition, [ 'crop' => false ] ),
                    $dir,
                    $context_label
                );
            if ( is_wp_error( $built ) ) return $built->get_error_message();

            $built['renderer'] = 'resvg';
            $built['renderer_version'] = (string) ( $resvg_status['version'] ?? '' );
            return $built;
        } finally {
            self::remove_render_directory( $render_dir );
        }
    }

    /** @return string Empty when the directory cannot be created. */
    private static function create_render_directory( $dir, $profile ) {
        $path = trailingslashit( $dir ) . $profile . '-svg-render-' . bin2hex( random_bytes( 8 ) );
        return @mkdir( $path, 0700 ) ? $path : '';
    }

    private static function remove_render_directory( $path ) {
        if ( '' === (string) $path || ! is_dir( $path ) ) return;
        foreach ( scandir( $path ) ?: [] as $entry ) {
            if ( '.' !== $entry && '..' !== $entry ) @unlink( $path . DIRECTORY_SEPARATOR . $entry );
        }
        @rmdir( $path );
    }

    /**
     * Reject a suspiciously uniform PNG for a non-trivial SVG source.
     *
     * resvg exits successfully when unsupported paint values fall back to
     * black. A small entropy check prevents that output from becoming a
     * canonical or email variant. The pure-PHP PNG decoder is only used for
     * unusually small files, keeping normal derivative generation cheap.
     *
     * @return true|WP_Error
     */
    public static function validate_rasterized_png( $path, $source_svg ) {
        $path = (string) $path;
        $size = @getimagesize( $path );
        $bytes = @filesize( $path );
        if ( ! is_array( $size ) || (int) ( $size[2] ?? 0 ) !== IMAGETYPE_PNG || ! $bytes ) {
            return new WP_Error( 'svg_raster_invalid', 'The SVG renderer output is not a valid PNG.' );
        }

        $width = max( 0, (int) ( $size[0] ?? 0 ) );
        $height = max( 0, (int) ( $size[1] ?? 0 ) );
        $pixels = $width * $height;
        if ( $width <= 0 || $height <= 0 || $pixels <= 0 || $pixels > self::MAX_RASTER_PIXELS ) {
            return new WP_Error( 'svg_raster_dimensions', 'The SVG renderer output has unsafe dimensions.' );
        }

        preg_match_all( '/<(?:path|rect|circle|ellipse|line|polyline|polygon|text|image|use)\b/i', (string) $source_svg, $visual_nodes );
        if ( count( $visual_nodes[0] ?? [] ) < 4 ) return true;

        $suspicious_threshold = max( 512, min( 32768, (int) ceil( $pixels / 64 ) ) );
        if ( (int) $bytes >= $suspicious_threshold ) return true;

        $variation = self::png_has_visual_variation( $path );
        if ( is_wp_error( $variation ) ) {
            return new WP_Error( 'svg_raster_quality_unverified', 'The unusually small SVG raster could not be quality checked.' );
        }
        if ( ! $variation ) {
            return new WP_Error( 'svg_raster_near_uniform', 'The SVG renderer produced a near-uniform image for a non-trivial diagram.' );
        }
        return true;
    }

    /** @return bool|WP_Error */
    private static function png_has_visual_variation( $path ) {
        $png = @file_get_contents( $path );
        if ( ! is_string( $png ) || substr( $png, 0, 8 ) !== "\x89PNG\r\n\x1a\n" || ! function_exists( 'gzuncompress' ) ) {
            return new WP_Error( 'png_decode_failed', 'PNG decoding is unavailable.' );
        }

        $offset = 8;
        $length = strlen( $png );
        $width = 0;
        $height = 0;
        $bit_depth = 0;
        $color_type = -1;
        $interlace = -1;
        $idat = '';
        while ( $offset + 12 <= $length ) {
            $chunk_length_data = unpack( 'Nlength', substr( $png, $offset, 4 ) );
            $chunk_length = (int) ( $chunk_length_data['length'] ?? -1 );
            $type = substr( $png, $offset + 4, 4 );
            if ( $chunk_length < 0 || $offset + 12 + $chunk_length > $length ) {
                return new WP_Error( 'png_decode_failed', 'The PNG chunk structure is invalid.' );
            }
            $data = substr( $png, $offset + 8, $chunk_length );
            if ( 'IHDR' === $type && 13 === $chunk_length ) {
                $header = unpack( 'Nwidth/Nheight/Cbit_depth/Ccolor_type/Ccompression/Cfilter/Cinterlace', $data );
                $width = (int) ( $header['width'] ?? 0 );
                $height = (int) ( $header['height'] ?? 0 );
                $bit_depth = (int) ( $header['bit_depth'] ?? 0 );
                $color_type = (int) ( $header['color_type'] ?? -1 );
                $interlace = (int) ( $header['interlace'] ?? -1 );
            } elseif ( 'IDAT' === $type ) {
                $idat .= $data;
            } elseif ( 'IEND' === $type ) {
                break;
            }
            $offset += 12 + $chunk_length;
        }

        $channels = [ 0 => 1, 2 => 3, 4 => 2, 6 => 4 ][ $color_type ] ?? 0;
        if ( 8 !== $bit_depth || 0 !== $interlace || $channels <= 0 || $width <= 0 || $height <= 0 || $width * $height > self::MAX_RASTER_PIXELS ) {
            return new WP_Error( 'png_decode_unsupported', 'The PNG encoding is not supported by the quality checker.' );
        }

        $stride = $width * $channels;
        $expected = ( $stride + 1 ) * $height;
        $raw = @gzuncompress( $idat, $expected + 1 );
        if ( ! is_string( $raw ) || strlen( $raw ) !== $expected ) {
            return new WP_Error( 'png_decode_failed', 'The PNG pixel stream could not be decoded.' );
        }

        $previous = array_fill( 0, $stride, 0 );
        $raw_offset = 0;
        $minimum_luminance = 255;
        $maximum_luminance = 0;
        $colors = [];
        for ( $y = 0; $y < $height; $y++ ) {
            $filter = ord( $raw[ $raw_offset++ ] );
            $row = [];
            for ( $index = 0; $index < $stride; $index++ ) {
                $byte = ord( $raw[ $raw_offset++ ] );
                $left = $index >= $channels ? $row[ $index - $channels ] : 0;
                $up = $previous[ $index ] ?? 0;
                $upper_left = $index >= $channels ? ( $previous[ $index - $channels ] ?? 0 ) : 0;
                if ( 1 === $filter ) $byte = ( $byte + $left ) & 255;
                elseif ( 2 === $filter ) $byte = ( $byte + $up ) & 255;
                elseif ( 3 === $filter ) $byte = ( $byte + (int) floor( ( $left + $up ) / 2 ) ) & 255;
                elseif ( 4 === $filter ) $byte = ( $byte + self::paeth_predictor( $left, $up, $upper_left ) ) & 255;
                elseif ( 0 !== $filter ) return new WP_Error( 'png_decode_failed', 'The PNG uses an invalid row filter.' );
                $row[ $index ] = $byte;
            }

            for ( $x = 0; $x < $width; $x++ ) {
                $pixel = $x * $channels;
                if ( 0 === $color_type || 4 === $color_type ) {
                    $red = $green = $blue = $row[ $pixel ];
                    $alpha = 4 === $color_type ? $row[ $pixel + 1 ] : 255;
                } else {
                    $red = $row[ $pixel ];
                    $green = $row[ $pixel + 1 ];
                    $blue = $row[ $pixel + 2 ];
                    $alpha = 6 === $color_type ? $row[ $pixel + 3 ] : 255;
                }
                if ( $alpha < 255 ) {
                    $red = (int) round( ( $red * $alpha + 255 * ( 255 - $alpha ) ) / 255 );
                    $green = (int) round( ( $green * $alpha + 255 * ( 255 - $alpha ) ) / 255 );
                    $blue = (int) round( ( $blue * $alpha + 255 * ( 255 - $alpha ) ) / 255 );
                }
                $luminance = (int) round( 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue );
                $minimum_luminance = min( $minimum_luminance, $luminance );
                $maximum_luminance = max( $maximum_luminance, $luminance );
                $colors[ intdiv( $red, 16 ) . ':' . intdiv( $green, 16 ) . ':' . intdiv( $blue, 16 ) ] = true;
                if ( count( $colors ) >= 2 && $maximum_luminance - $minimum_luminance >= 8 ) return true;
            }
            $previous = $row;
        }
        return false;
    }

    private static function paeth_predictor( $left, $up, $upper_left ) {
        $estimate = $left + $up - $upper_left;
        $left_distance = abs( $estimate - $left );
        $up_distance = abs( $estimate - $up );
        $upper_left_distance = abs( $estimate - $upper_left );
        if ( $left_distance <= $up_distance && $left_distance <= $upper_left_distance ) return $left;
        return $up_distance <= $upper_left_distance ? $up : $upper_left;
    }

    public static function detect_resvg_binary() {
        $status = self::resvg_status();
        return ! empty( $status['compatible'] ) ? (string) $status['path'] : false;
    }

    public static function is_supported_resvg_version( $version ) {
        return (bool) preg_match( '/^\d+\.\d+\.\d+/', (string) $version )
            && version_compare( (string) $version, self::MIN_RESVG_VERSION, '>=' );
    }

    public static function resvg_font_families() {
        $windows = strtoupper( substr( PHP_OS, 0, 3 ) ) === 'WIN';
        return $windows
            ? [ 'default' => 'Arial', 'sans_serif' => 'Arial', 'serif' => 'Times New Roman', 'monospace' => 'Courier New' ]
            : [ 'default' => 'DejaVu Sans', 'sans_serif' => 'DejaVu Sans', 'serif' => 'DejaVu Serif', 'monospace' => 'DejaVu Sans Mono' ];
    }

    public static function resvg_font_arguments() {
        $families = self::resvg_font_families();
        return ' --font-family ' . escapeshellarg( $families['default'] )
            . ' --sans-serif-family ' . escapeshellarg( $families['sans_serif'] )
            . ' --serif-family ' . escapeshellarg( $families['serif'] )
            . ' --monospace-family ' . escapeshellarg( $families['monospace'] );
    }

    public static function resvg_status() {
        if ( null !== self::$resvg_status ) return self::$resvg_status;
        // Without exec no renderer can be run, so none is reported as available.
        $can_exec = function_exists( 'exec' );
        $candidates = [];
        if ( defined( 'IARF_RESVG_PATH' ) && IARF_RESVG_PATH ) $candidates[] = (string) IARF_RESVG_PATH;
        $environment = getenv( 'IARF_RESVG_PATH' );
        if ( $environment ) $candidates[] = (string) $environment;

        $commands = ! $can_exec ? [] : ( strtoupper( substr( PHP_OS, 0, 3 ) ) === 'WIN'
            ? [ 'where resvg 2>NUL' ]
            : [ 'command -v resvg 2>/dev/null', 'which resvg 2>/dev/null' ] );
        foreach ( $commands as $command ) {
            $output = [];
            $code = 1;
            @exec( $command, $output, $code );
            if ( 0 === $code && ! empty( $output[0] ) ) {
                foreach ( $output as $candidate ) {
                    $candidate = trim( (string) $candidate );
                    if ( '' !== $candidate ) $candidates[] = $candidate;
                }
            }
        }

        $first_available = null;
        foreach ( array_values( array_unique( $candidates ) ) as $candidate ) {
            if ( ! $can_exec || ! is_file( $candidate ) || ! is_executable( $candidate ) ) continue;
            $version_output = [];
            $version_code = 1;
            @exec( escapeshellarg( $candidate ) . ' --version 2>&1', $version_output, $version_code );
            $version_text = implode( ' ', array_slice( $version_output, 0, 5 ) );
            $version = preg_match( '/(\d+\.\d+\.\d+)/', $version_text, $match ) ? (string) $match[1] : '';
            $status = [
                'available' => 0 === $version_code,
                'compatible' => 0 === $version_code && self::is_supported_resvg_version( $version ),
                'path' => $candidate,
                'version' => $version,
                'minimum_version' => self::MIN_RESVG_VERSION,
                'recommended_version' => self::RECOMMENDED_RESVG_VERSION,
            ];
            if ( null === $first_available ) $first_available = $status;
            if ( $status['compatible'] ) return self::$resvg_status = $status;
        }

        return self::$resvg_status = ( $first_available ?: [
            'available' => false,
            'compatible' => false,
            'path' => '',
            'version' => '',
            'minimum_version' => self::MIN_RESVG_VERSION,
            'recommended_version' => self::RECOMMENDED_RESVG_VERSION,
        ] );
    }
}
