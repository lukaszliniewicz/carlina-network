<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

// Presence without the method the gateway invokes is not a compatible LMS.
final class IARF_LMS_DB_Installer {}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-gateway.php';

$readiness = IARF_LMS_Library_Gateway::readiness();
if ( true === $readiness['ready'] || 'incompatible' !== $readiness['status'] || 'service_unavailable' !== $readiness['reason'] ) {
    fwrite( STDERR, "LMS library gateway incompatible-service test failed.\n" );
    exit( 1 );
}

echo "LMS library gateway incompatible-service test passed.\n";
