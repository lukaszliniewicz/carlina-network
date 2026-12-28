<?php

declare(strict_types=1);

$root = dirname( __DIR__ );

function pandatask_work_provider_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['pandatask_work_provider_passes'] = $passes;
}

$read = static function( string $path ) use ( $root ): string {
    $source = file_get_contents( $root . '/' . $path );
    if ( ! is_string( $source ) ) {
        fwrite( STDERR, "FAIL: could not read {$path}\n" );
        exit( 1 );
    }
    return $source;
};

$provider = $read( 'wp-content/plugins/iarf-network/inc/integrations/class-pandatask-work-provider.php' );
$loader = $read( 'wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' );

pandatask_work_provider_assert(
    str_contains( $loader, "'class-pandatask-work-provider.php'" )
        && str_contains( $loader, 'IARF_Pandatask_Work_Provider::register_hooks();' ),
    'the optional PandaTask meeting provider is loaded and registers through plugin hooks'
);
pandatask_work_provider_assert(
    str_contains( $provider, "add_action( 'plugins_loaded'" )
        && str_contains( $provider, "function_exists( 'pandatask_register_work_suggestion_provider' )" ),
    'Network waits for normal plugin loading and becomes a no-op when PandaTask is absent'
);
pandatask_work_provider_assert(
    str_contains( $provider, "'list_callback'" )
        && str_contains( $provider, "'resolve_callback'" )
        && str_contains( $provider, "const PROVIDER_KEY = 'iarf_network_meetings'" ),
    'Network registers a stable generic work suggestion provider with list and resolve callbacks'
);
pandatask_work_provider_assert(
    str_contains( $provider, "TIMESTAMPADD(MINUTE, GREATEST(COALESCE(m.duration_minutes, 60), 1), m.start_at) <= %s" )
        && str_contains( $provider, "m.status NOT IN ('cancelled', 'draft', 'trash')" ),
    'only meetings whose scheduled duration has ended and which remain live can become candidates'
);
pandatask_work_provider_assert(
    str_contains( $provider, '$site_timezone = wp_timezone();' )
        && str_contains( $provider, '->setTimezone( $utc_timezone )' ),
    'work-log date windows are converted from the site timezone to UTC meeting-storage boundaries'
);
pandatask_work_provider_assert(
    str_contains( $provider, 'participant_count' )
        && str_contains( $provider, 'participant_status' )
        && str_contains( $provider, '$has_explicit_participants || ! $is_group_member' ),
    'explicit participant lists narrow suggestions while list-less meetings fall back to current group membership'
);
pandatask_work_provider_assert(
    str_contains( $provider, "'board_name' => 'group_' . \$group_id" )
        && str_contains( $provider, '$can_allocate_to_group' ),
    'eligible group members receive a board allocation without inventing a PandaTask task'
);
pandatask_work_provider_assert(
    str_contains( $provider, "'activity_type'    => 'meeting'" )
        && str_contains( $provider, "'duration_seconds' => \$duration_seconds" )
        && str_contains( $provider, "'visibility'       => 'private'" ),
    'meeting candidates are private suggestions with explicit scheduled duration and meeting activity type'
);

echo 'PandaTask work provider contracts passed (' . (int) $GLOBALS['pandatask_work_provider_passes'] . " assertions).\n";
