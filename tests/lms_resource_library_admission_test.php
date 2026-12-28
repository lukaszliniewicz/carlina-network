<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;
	public function __construct( string $code, string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

$mode = $argv[1] ?? '';
if ( '--legacy-authority' === $mode ) {
	final class Free_Library_Document_Resource_Service {
		public static function describe_public_resource( $item_id, array $version_ids = [] ) { return []; }
	}
} elseif ( '--missing-authority' !== $mode ) {
	final class Free_Library_Document_Resource_Service {
		public static $result;
		public static bool $throws = false;
		public static array $calls = [];
		public static function describe_linkable_resource( $item_id, array $version_ids = [] ) {
			self::$calls[] = [ $item_id, $version_ids ];
			if ( self::$throws ) throw new RuntimeException( 'provider-secret /private/path' );
			return self::$result;
		}
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-library-resource-admission.php';

function library_admission_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function library_admission_error( $result, string $code, int $status ): bool {
	$data = is_wp_error( $result ) ? $result->get_error_data() : null;
	return is_wp_error( $result ) && $code === $result->get_error_code() && is_array( $data ) && $status === ( $data['status'] ?? null );
}

if ( '--missing-authority' === $mode || '--legacy-authority' === $mode ) {
	$unavailable = IARF_LMS_Library_Resource_Admission::describe( 17 );
	library_admission_assert( library_admission_error( $unavailable, 'library_resource_admission_unavailable', 503 ), 'missing or legacy-only Library service fails closed without fallback' );
	echo "Library resource admission optional-authority contract passed.\n";
	exit( 0 );
}

$versions = [ [ 'id' => 17, 'file_type' => 'pdf' ] ];
Free_Library_Document_Resource_Service::$result = [ 'item_id' => 17, 'content_access' => 'public', 'versions' => $versions ];
$public = IARF_LMS_Library_Resource_Admission::describe( 17 );
library_admission_assert( [ 'item_id' => 17, 'content_access' => 'public', 'versions' => $versions ] === $public, 'valid public descriptor passes through unchanged' );

Free_Library_Document_Resource_Service::$result = [ 'item_id' => 18, 'content_access' => 'members_only', 'versions' => [ [ 'id' => 19 ] ] ];
$member = IARF_LMS_Library_Resource_Admission::describe( 18 );
library_admission_assert( 'members_only' === $member['content_access'] && 19 === $member['versions'][0]['id'], 'valid member-only descriptor is admitted' );

$exact_pins = [ '7', 8, 8 ];
Free_Library_Document_Resource_Service::$result = [ 'item_id' => 17, 'content_access' => 'public', 'versions' => $versions ];
IARF_LMS_Library_Resource_Admission::describe( 17, $exact_pins );
library_admission_assert( [ 17, $exact_pins ] === Free_Library_Document_Resource_Service::$calls[2], 'version pins reach Library without coercion or deduplication' );

$propagated = new WP_Error( 'library_access_revoked', 'Current Library access is required.', [ 'status' => 403 ] );
Free_Library_Document_Resource_Service::$result = $propagated;
library_admission_assert( $propagated === IARF_LMS_Library_Resource_Admission::describe( 17 ), 'Library WP_Error is propagated unchanged' );

$calls_before_invalid_id = count( Free_Library_Document_Resource_Service::$calls );
library_admission_assert( library_admission_error( IARF_LMS_Library_Resource_Admission::describe( '17' ), 'library_resource_admission_invalid_item_id', 400 ), 'item identifiers must already be positive integers' );
library_admission_assert( $calls_before_invalid_id === count( Free_Library_Document_Resource_Service::$calls ), 'invalid item ID never reaches Library' );

$malformed = [
	null,
	'not-a-descriptor',
	[ 'item_id' => '17', 'content_access' => 'public', 'versions' => $versions ],
	[ 'item_id' => 17, 'content_access' => 'private', 'versions' => $versions ],
	[ 'content_access' => 'public', 'versions' => $versions ],
	[ 'item_id' => 17, 'versions' => $versions ],
	[ 'item_id' => 17, 'content_access' => 'public' ],
	[ 'item_id' => 17, 'content_access' => 'public', 'versions' => [] ],
	[ 'item_id' => 17, 'content_access' => 'public', 'versions' => '18' ],
	[ 'item_id' => 17, 'content_access' => 'public', 'versions' => [ 1 => [ 'id' => 18 ] ] ],
	[ 'item_id' => 17, 'content_access' => 'public', 'versions' => [ 'bad' ] ],
	[ 'item_id' => 17, 'content_access' => 'public', 'versions' => [ [ 'other' => 18 ] ] ],
	[ 'item_id' => 17, 'content_access' => 'public', 'versions' => [ [ 'id' => '18' ] ] ],
	[ 'item_id' => 17, 'content_access' => 'public', 'versions' => [ [ 'id' => true ] ] ],
	[ 'item_id' => 17, 'content_access' => 'public', 'versions' => [ [ 'id' => 0 ] ] ],
];
foreach ( $malformed as $descriptor ) {
	Free_Library_Document_Resource_Service::$result = $descriptor;
	$invalid = IARF_LMS_Library_Resource_Admission::describe( 17 );
	library_admission_assert( library_admission_error( $invalid, 'library_resource_admission_invalid', 502 ), 'malformed Library descriptor fails with a safe 502' );
}

Free_Library_Document_Resource_Service::$throws = true;
$thrown = IARF_LMS_Library_Resource_Admission::describe( 17 );
library_admission_assert( library_admission_error( $thrown, 'library_resource_admission_unavailable', 503 ), 'throwing Library authority fails closed with 503' );
library_admission_assert( false === strpos( $thrown->get_error_message(), 'provider-secret' ) && false === strpos( $thrown->get_error_message(), '/private/path' ), 'locators and exception details do not enter generated helper errors' );

echo "LMS Library resource admission tests passed.\n";
