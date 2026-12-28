<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$files = [
    'editor' => $root . '/frontend/src/shared/components/RichTextEditor.tsx',
    'node' => $root . '/frontend/src/shared/time/LocalTimeNode.ts',
    'utility' => $root . '/frontend/src/shared/time/localTime.ts',
    'runtime' => $root . '/frontend/src/shared/time/LocalTimeRuntime.tsx',
    'chat_content' => $root . '/frontend/src/features/messaging/chatMessageContent.ts',
    'helpers' => $root . '/wp-content/plugins/iarf-network/inc/helpers.php',
];

foreach ( $files as $name => $path ) {
    if ( ! is_file( $path ) ) {
        fwrite( STDERR, "Missing local-time {$name} contract file.\n" );
        exit( 1 );
    }
    $files[ $name ] = file_get_contents( $path );
}

$checks = [
    'editor recognizes the /time action' => str_contains( $files['editor'], '/time$' )
        && str_contains( $files['editor'], 'LocalTimeEditorDialog' ),
    'canonical node is semantic and inert' => str_contains( $files['node'], "tag: 'time.iarf-local-time'" )
        && str_contains( $files['node'], "atom: true" )
        && str_contains( $files['node'], "'data-iarf-source-timezone'" ),
    'parser stores an ISO instant' => str_contains( $files['utility'], 'fromZonedTime' )
        && str_contains( $files['utility'], 'toISOString()' )
        && str_contains( $files['utility'], 'roundTrip !== sourceLocal' ),
    'viewer conversion is disclosed' => str_contains( $files['runtime'], 'Converted automatically' )
        && str_contains( $files['runtime'], 'Original:' )
        && str_contains( $files['runtime'], "'aria-label'" ),
    'the day and date are visible inline' => str_contains( $files['runtime'], "weekday: 'short'" )
        && ! str_contains( $files['runtime'], 'sameDate' ),
    'message composer converts and restores commands' => str_contains( $files['chat_content'], 'convertLocalTimeCommandsToHtml' )
        && str_contains( $files['chat_content'], 'localTimeToCommand' ),
    'activity sanitizer preserves time semantics' => str_contains( $files['helpers'], "'time' => [" )
        && str_contains( $files['helpers'], "'datetime' => true" ),
    'post sanitizer preserves group-page and message widgets' => str_contains( $files['helpers'], "'wp_kses_allowed_html'" )
        && str_contains( $files['helpers'], "'data-iarf-source-local' => true" )
        && ! str_contains( $files['helpers'], "\$tags['time'] = array_merge" ),
];

foreach ( $checks as $label => $passed ) {
    if ( ! $passed ) {
        fwrite( STDERR, "Local-time contract failed: {$label}.\n" );
        exit( 1 );
    }
}

echo 'Local-time widget contract passed (' . count( $checks ) . " checks).\n";
