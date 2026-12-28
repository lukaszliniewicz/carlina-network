<?php
/** Verify both write and BuddyPress display allowlists retain inert diagrams and tables. */
$source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php' );
if ( ! preg_match( '/function iarf_allowed_activity_tags\(.*?\n\}/s', $source, $match ) ) {
    throw new RuntimeException( 'Activity allowlist function missing.' );
}
eval( $match[0] );
foreach ( [ [], [ 'strong' => [], 'pre' => [], 'code' => [], 'span' => [], 'a' => [ 'href' => true ], 'table' => [], 'th' => [], 'td' => [] ] ] as $base ) {
    $tags = iarf_allowed_activity_tags( $base );
    foreach ( [ 'figure', 'figcaption', 'strong', 'pre', 'code', 'span', 'div' ] as $tag ) {
        if ( empty( $tags[$tag]['class'] ) ) throw new RuntimeException( "Lost {$tag} class in activity sanitizer." );
        if ( ! empty( $tags[$tag]['onclick'] ) ) throw new RuntimeException( "Unsafe {$tag} callback allowed." );
    }
    foreach ( [ 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'colgroup', 'col' ] as $tag ) {
        if ( ! isset( $tags[$tag] ) ) throw new RuntimeException( "Lost {$tag} in activity sanitizer." );
        if ( isset( $tags[$tag]['onclick'] ) || isset( $tags[$tag]['onmouseover'] ) ) throw new RuntimeException( "Table event handler allowed." );
    }
    foreach ( [ 'th', 'td' ] as $tag ) {
        foreach ( [ 'colspan', 'rowspan', 'style', 'align' ] as $attribute ) {
            if ( empty( $tags[$tag][$attribute] ) ) throw new RuntimeException( "Lost table {$attribute}." );
        }
    }
    foreach ( [ 'script', 'svg', 'object', 'embed' ] as $tag ) {
        if ( isset( $tags[$tag] ) ) throw new RuntimeException( "Active {$tag} markup allowed." );
    }
    if ( empty( $tags['a']['rel'] ) || empty( $tags['a']['href'] ) ) throw new RuntimeException( 'Link attributes lost.' );
}
echo "Activity Mermaid sanitizer contracts passed.\n";
