<?php
/** Composed upload boundary; actual Library lifecycle is tested separately. */
declare(strict_types=1);

namespace WpMcpConnect\Contracts {
    final class VerifiedRequestContextV1 {
        public function __construct( private int $actor ) {}
        public function actorId(): int { return $this->actor; }
    }
}
namespace WpMcpConnect\WordPress {
    if ( ! in_array( '--absent', $GLOBALS['argv'], true ) ) {
        if ( in_array( '--legacy-host', $GLOBALS['argv'], true ) ) {
            final class Plugin {
                public static function instance(): self { return new self(); }
            }
        } else {
            final class Plugin {
                public static mixed $context = null;
                public static function instance(): self { return new self(); }
                public function currentContext(): mixed { return self::$context; }
                public function runtime(): never { throw new \RuntimeException( 'Must not open runtime.' ); }
            }
        }
    }
}
namespace {
    define( 'ABSPATH', __DIR__ . '/' );
    final class WP_Error {
        public function __construct( public string $code, public string $message, public array $data ) {}
    }
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
    function get_current_user_id(): int { return $GLOBALS['upload_actor']; }
    final class Free_Library_Delegated_Upload_Authority {
        public static array $calls = [];
        public static ?WP_Error $failure = null;
        public static function target( string $provider, bool $private, array $input, int $actor ): array|WP_Error {
            self::$calls[] = [ 'target', $provider, $actor, $input ];
            return self::$failure ?? [ 'private_pdf' => $private, 'lms' => $input ];
        }
        public static function identity( string $provider, array $data ): array|WP_Error {
            self::$calls[] = [ 'identity', $provider ];
            return self::$failure ?? [ 'stage_id' => $data['library_version_id'], 'provider_id' => 'synthetic-provider-id' ];
        }
    }
    final class Free_Library_Delegated_Upload_Service {
        public static array $calls = [];
        public static ?WP_Error $failure = null;
        public static bool $throws = false;
        public static bool $bad_reservation = false;
        public function begin( string $provider, int $total, string $mime, array $target ): string|WP_Error {
            self::$calls[] = [ 'begin', $provider, $total, $mime, $target ];
            if ( self::$throws ) throw new RuntimeException( 'Private diagnostic.' );
            return self::$failure ?? ( self::$bad_reservation ? 'malformed' : str_repeat( 'b', 64 ) );
        }
        public function finish( string $reservation, string $url, array $identity ): array|WP_Error {
            self::$calls[] = [ 'finish', $reservation, $identity ];
            if ( self::$throws ) throw new RuntimeException( 'Private diagnostic.' );
            return self::$failure ?? [ 'upload_url' => 'https://example.invalid/local-delegated-upload', 'upload_method' => 'PUT', 'maximum_chunk_bytes' => 4194304, 'expires_at' => 2000000000 ];
        }
    }
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-upload-delegation.php';
    $assertions = 0;
    $assert = static function ( bool $ok, string $why ) use ( &$assertions ): void {
        if ( ! $ok ) throw new RuntimeException( $why );
        ++$assertions;
    };
    $GLOBALS['upload_actor'] = 44;
    $path = '/free-library/v1/uploads/gdrive-url';
    $input = [ 'file_size' => 512000, 'file_type' => 'application/pdf', 'lms_course_id' => 77 ];
    if ( in_array( '--absent', $argv, true ) || in_array( '--legacy-host', $argv, true ) ) {
        $assert( null === IARF_LMS_Library_Upload_Delegation::prepare( $path, $input ), 'An absent or older companion preserves the native host.' );
        $assert( [] === Free_Library_Delegated_Upload_Service::$calls, 'Native compatibility opens no delegation state.' );
    } else {
        $assert( null === IARF_LMS_Library_Upload_Delegation::prepare( $path, $input ), 'Native requests open no delegation state.' );
        \WpMcpConnect\WordPress\Plugin::$context = new stdClass();
        $assert( null === IARF_LMS_Library_Upload_Delegation::prepare( $path, $input ), 'Basic-like native contexts preserve their original path.' );
        \WpMcpConnect\WordPress\Plugin::$context = new \WpMcpConnect\Contracts\VerifiedRequestContextV1( 44 );
        $assert( null === IARF_LMS_Library_Upload_Delegation::prepare( '/free-library/v1/uploads/gdrive-adopt', $input ), 'Non-initiation routes open no reservation.' );
        $assert( [] === Free_Library_Delegated_Upload_Service::$calls, 'Native and non-initiation paths have no delegation effects.' );
        $reservation = IARF_LMS_Library_Upload_Delegation::prepare( $path, $input );
        $assert( is_array( $reservation ) && $reservation['provider'] === 'drive' && strlen( $reservation['reservation'] ) === 64, 'Drive initiation reserves a fixed internal ticket.' );
        $assert( Free_Library_Delegated_Upload_Authority::$calls[0] === [ 'target', 'drive', 44, $input ], 'Original actor and exact native tuple reach Library authority.' );
        $assert( Free_Library_Delegated_Upload_Service::$calls[0][0] === 'begin' && Free_Library_Delegated_Upload_Service::$calls[0][2] === 512000, 'The declaration reaches the existing reservation service.' );
        $youtube = IARF_LMS_Library_Upload_Delegation::prepare( '/free-library/v1/uploads/youtube-url', array_replace( $input, [ 'file_type' => 'video/mp4' ] ) );
        $assert( is_array( $youtube ) && $youtube['provider'] === 'youtube', 'YouTube initiation uses its separate existing provider contract.' );
        foreach ( [ [], [ 'file_size' => 0, 'file_type' => 'application/pdf' ], [ 'file_size' => '512000', 'file_type' => 'application/pdf' ], [ 'file_size' => 512000, 'file_type' => '' ] ] as $bad ) {
            $before = count( Free_Library_Delegated_Upload_Service::$calls );
            $result = IARF_LMS_Library_Upload_Delegation::prepare( $path, $bad );
            $assert( $result instanceof WP_Error && $result->data['status'] === 400 && $before === count( Free_Library_Delegated_Upload_Service::$calls ), 'Invalid declarations fail before reservation or provider effects.' );
        }
        $GLOBALS['upload_actor'] = 45;
        $mismatch = IARF_LMS_Library_Upload_Delegation::prepare( $path, $input );
        $assert( $mismatch instanceof WP_Error && $mismatch->data['status'] === 503, 'Actor drift cannot select the native provider path.' );
        $GLOBALS['upload_actor'] = 44;
        Free_Library_Delegated_Upload_Authority::$failure = new WP_Error( 'native_denied', 'Safe denial.', [ 'status' => 403 ] );
        $before = count( Free_Library_Delegated_Upload_Service::$calls );
        $assert( IARF_LMS_Library_Upload_Delegation::prepare( $path, $input ) === Free_Library_Delegated_Upload_Authority::$failure
            && $before === count( Free_Library_Delegated_Upload_Service::$calls ), 'Native authority denial precedes reservation.' );
        Free_Library_Delegated_Upload_Authority::$failure = null;
        Free_Library_Delegated_Upload_Service::$bad_reservation = true;
        $assert( IARF_LMS_Library_Upload_Delegation::prepare( $path, $input ) instanceof WP_Error, 'A malformed peer reservation fails closed.' );
        Free_Library_Delegated_Upload_Service::$bad_reservation = false;
        Free_Library_Delegated_Upload_Service::$throws = true;
        $assert( IARF_LMS_Library_Upload_Delegation::prepare( $path, $input ) instanceof WP_Error, 'Reservation exceptions fail closed.' );
        Free_Library_Delegated_Upload_Service::$throws = false;
        $native = [ 'upload_url' => 'https://www.googleapis.com/upload/synthetic-session', 'library_version_id' => 81, 'other' => 'unchanged' ];
        $assert( IARF_LMS_Library_Upload_Delegation::complete( null, $native ) === $native, 'Native browser responses retain their exact data.' );
        $completed = IARF_LMS_Library_Upload_Delegation::complete( $reservation, $native );
        $assert( is_array( $completed ) && $completed['upload_url'] === 'https://example.invalid/local-delegated-upload'
            && $completed['library_version_id'] === 81 && $completed['other'] === 'unchanged'
            && $completed['upload_method'] === 'PUT' && $completed['maximum_chunk_bytes'] === 4194304 && $completed['expires_at'] === 2000000000
            && ! str_contains( json_encode( $completed ), 'www.googleapis.com' ), 'OAuth responses replace the provider session URL without changing stage identity.' );
        $assert( IARF_LMS_Library_Upload_Delegation::complete( $reservation, [] ) instanceof WP_Error, 'A missing native provider URL fails closed.' );
        Free_Library_Delegated_Upload_Authority::$failure = new WP_Error( 'identity_denied', 'Safe denial.', [ 'status' => 403 ] );
        $assert( IARF_LMS_Library_Upload_Delegation::complete( $reservation, $native ) instanceof WP_Error, 'Staged identity denial returns no provider URL.' );
        Free_Library_Delegated_Upload_Authority::$failure = null;
        Free_Library_Delegated_Upload_Service::$failure = new WP_Error( 'grant_denied', 'Safe denial.', [ 'status' => 403 ] );
        $assert( IARF_LMS_Library_Upload_Delegation::complete( $reservation, $native ) instanceof WP_Error, 'Grant reproof denial returns no provider URL.' );
        Free_Library_Delegated_Upload_Service::$failure = null;
        Free_Library_Delegated_Upload_Service::$throws = true;
        $assert( IARF_LMS_Library_Upload_Delegation::complete( $reservation, $native ) instanceof WP_Error, 'Finalization exceptions return no provider URL.' );
    }
    echo "PASS Library upload delegation ({$assertions} assertions)\n";
}
