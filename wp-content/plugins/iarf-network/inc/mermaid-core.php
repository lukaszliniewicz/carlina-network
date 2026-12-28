<?php
if ( ! defined( 'ABSPATH' ) ) exit;

function iarf_network_mermaid_limit_text( $value, $limit ) {
    $value = (string) $value;
    $limit = max( 0, (int) $limit );
    return function_exists( 'mb_substr' )
        ? mb_substr( $value, 0, $limit, 'UTF-8' )
        : substr( $value, 0, $limit );
}

/**
 * Normalize multiline shortcode content after WordPress paragraph formatting.
 *
 * Mermaid HTML labels are deliberately unsupported by the Network runtime, so
 * shortcode markup can be reduced to plain diagram source without losing an
 * allowed feature.
 */
function iarf_network_mermaid_normalize_source( $value ) {
    $value = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $value = preg_replace( '#<br\s*/?>#i', "\n", $value );
    $value = preg_replace( '#</p>\s*<p[^>]*>#i', "\n\n", $value );
    $value = preg_replace( '#</?p[^>]*>#i', '', $value );
    $value = wp_strip_all_tags( $value, false );
    $value = preg_replace( "/\r\n?/", "\n", $value );
    return trim( iarf_network_mermaid_limit_text( $value, 50000 ) );
}

function iarf_network_mermaid_text( $value, $limit ) {
    $value = sanitize_textarea_field( (string) $value );
    return trim( iarf_network_mermaid_limit_text( $value, $limit ) );
}

/**
 * Render the shared, safe Mermaid source contract used by TipTap and MCP.
 */
function iarf_network_render_mermaid_figure( $source, $metadata = [] ) {
    $source = iarf_network_mermaid_normalize_source( $source );
    $title = iarf_network_mermaid_text( $metadata['title'] ?? '', 180 );
    $caption = iarf_network_mermaid_text( $metadata['caption'] ?? '', 500 );
    $description = iarf_network_mermaid_text( $metadata['description'] ?? '', 1200 );

    if ( $source === '' ) {
        return '<div class="iarf-mermaid-error" role="alert"><strong>Diagram could not be rendered</strong><span>No Mermaid source was supplied.</span></div>';
    }

    $markup = '<figure class="iarf-mermaid">';
    $markup .= '<div class="iarf-mermaid-header"><span class="iarf-mermaid-badge">Diagram</span>';
    if ( $title !== '' ) {
        $markup .= '<strong class="iarf-mermaid-title">' . esc_html( $title ) . '</strong>';
    }
    $markup .= '</div>';
    $markup .= '<div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">'
        . esc_html( $source )
        . '</code></pre></div>';
    if ( $caption !== '' ) {
        $markup .= '<figcaption class="iarf-mermaid-caption">' . esc_html( $caption ) . '</figcaption>';
    }
    if ( $description !== '' ) {
        $markup .= '<span class="iarf-mermaid-description">' . esc_html( $description ) . '</span>';
    }
    $markup .= '</figure>';

    return $markup;
}

function iarf_network_mermaid_shortcode( $atts, $content = '' ) {
    $atts = shortcode_atts( [
        'title'       => '',
        'caption'     => '',
        'description' => '',
    ], $atts, 'iarf_mermaid' );

    return iarf_network_render_mermaid_figure( $content, $atts );
}

add_shortcode( 'iarf_mermaid', 'iarf_network_mermaid_shortcode' );
