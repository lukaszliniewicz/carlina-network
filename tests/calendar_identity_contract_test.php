<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'IARF_CALENDAR_ICS_UID_DOMAIN', 'calendar.example' );
define( 'IARF_MEETING_ICS_UID_PREFIX', 'legacy-meeting' );

function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function home_url( string $path = '' ): string { return 'https://site.example' . $path; }
function get_bloginfo( string $field = '' ): string { return 'Example Community'; }

final class IARF_Email_Brand {
    public static function organisation_name(): string { return 'Configured Community'; }
}

final class WP_Error {
    public function __construct( ...$args ) { unset( $args ); }
}

function calendar_identity_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Calendar identity contract test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';

$ics = ( new IARF_Meetings_Service() )->generate_ics_file( [
    'id' => 42,
    'title' => 'Planning meeting',
    'description' => 'Agenda',
    'start_at' => '2026-08-25 10:00:00',
    'duration_minutes' => 30,
] );

calendar_identity_assert(
    str_contains( $ics, 'UID:legacy-meeting-42@calendar.example' ),
    'meeting UID must use the protected compatibility namespace'
);
calendar_identity_assert(
    str_contains( $ics, 'PRODID:-//Configured Community//Meetings//EN' ),
    'meeting calendar product identity must use the configured brand'
);

$meeting_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$personal_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php' );

calendar_identity_assert(
    ! preg_match( "/@[a-z0-9-]+\\.[a-z]{2,}'/", $meeting_source ) && ! preg_match( "/\\?: '[a-z0-9-]+\\.[a-z]{2,}'/", $personal_source ),
    'generic runtime must not hardcode a UID domain'
);
calendar_identity_assert(
    ! str_contains( $personal_source, 'IARF Network Calendar' )
        && ! str_contains( $personal_source, 'International Association for Religious Freedom' ),
    'personal calendar identity must not hardcode the IARF brand'
);
echo "Calendar identity contract test passed.\n";
