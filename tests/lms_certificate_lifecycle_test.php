<?php
/**
 * Certificates: a revoked or expired award does not block a new one, expiry is
 * decided in one place, and the public address of a certificate shows its facts.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-service.php';

if ( ! function_exists( 'mysql_to_rfc3339' ) ) {
	function mysql_to_rfc3339( $value ) {
		return gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $value . ' UTC' ) );
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return (string) $url;
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return (string) $url;
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return esc_html( __( $text, $domain ) );
	}
}
if ( ! function_exists( '_x' ) ) {
	function _x( $text, $context, $domain = 'default' ) {
		return __( $text, $domain );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $GLOBALS['lms_test_words'][ $text ] ?? $text;
	}
}
if ( ! function_exists( 'determine_locale' ) ) {
	function determine_locale() {
		return $GLOBALS['certificate_locale'] ?? 'en_GB';
	}
}
if ( ! function_exists( 'is_404' ) ) {
	function is_404() {
		return $GLOBALS['certificate_is_404'] ?? true;
	}
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null, $timezone = null ) {
		return ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( $format );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://iarf.example' . $path;
	}
}
if ( ! function_exists( 'status_header' ) ) {
	function status_header( $code ) {
		unset( $code );
	}
}
if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers() {
	}
}
if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4() {
		return bin2hex( random_bytes( 16 ) );
	}
}

/** Certificate awards in memory, answered the way the repository answers. */
final class Certificate_Fake_Repository {
	public $awards = [];
	private $next = 1;

	public function award( $course_id, $award_id ) {
		$row = $this->awards[ (int) $award_id ] ?? null;
		return $row && (int) $row['course_id'] === (int) $course_id ? $row : null;
	}

	public function award_by_public_code( $public_code ) {
		foreach ( $this->awards as $row ) {
			if ( $row['public_code'] === (string) $public_code ) return $row;
		}
		return null;
	}

	public function award_by_idempotency( $key ) {
		foreach ( $this->awards as $row ) {
			if ( $row['idempotency_key'] === (string) $key ) return $row;
		}
		return null;
	}

	public function latest_award( $course_id, $enrollment_id, $revision_id, $mode ) {
		$found = null;
		foreach ( $this->awards as $row ) {
			if ( (int) $row['course_id'] === (int) $course_id && (int) $row['enrollment_id'] === (int) $enrollment_id
				&& (int) $row['course_revision_id'] === (int) $revision_id && $row['credential_mode'] === (string) $mode ) {
				$found = $row;
			}
		}
		return $found;
	}

	public function insert_award( array $record ) {
		foreach ( $this->awards as $row ) {
			if ( $row['idempotency_key'] === $record['idempotency_key'] ) return 0;
		}
		$id              = $this->next++;
		$record['id']    = $id;
		$record['evidence_snapshot'] = json_decode( (string) $record['evidence_snapshot'], true );
		$this->awards[ $id ] = $record;
		return $id;
	}

	public function list_awards( $course_id, array $filters = [] ) {
		unset( $filters );
		return array_values( array_filter( $this->awards, static fn( $row ) => (int) $row['course_id'] === (int) $course_id ) );
	}

	public function learner_awards( $course_id, $user_id ) {
		return array_values( array_filter( $this->awards, static fn( $row ) => (int) $row['course_id'] === (int) $course_id && (int) $row['user_id'] === (int) $user_id ) );
	}
}

/** The few statements the certificate service runs, answered in memory. */
final class Certificate_Fake_Wpdb {
	public $prefix = 'wp_';
	public $last_error = '';
	public $course_row = [];
	public $rollup_row = [];
	public $repository;

	public function prepare( $query, ...$args ) {
		unset( $args );
		return $query;
	}

	public function query( $sql ) {
		unset( $sql );
		return 1;
	}

	public function get_row( $sql, $output = null ) {
		unset( $output );
		if ( false !== strpos( $sql, 'participant_rollups' ) ) return $this->rollup_row;
		if ( false !== strpos( $sql, 'iarf_lms_courses' ) ) return $this->course_row;
		return null;
	}

	public function get_var( $sql ) {
		unset( $sql );
		return count( array_filter( $this->repository->awards, static fn( $row ) => 'issued' === $row['status'] ) );
	}

	public function update( $table, array $data, array $where ) {
		if ( false === strpos( $table, 'certificate_awards' ) ) return 1;
		foreach ( $this->repository->awards as $id => $row ) {
			$match = true;
			foreach ( $where as $column => $value ) {
				if ( (string) $row[ $column ] !== (string) $value ) $match = false;
			}
			if ( $match ) $this->repository->awards[ $id ] = array_merge( $row, $data );
		}
		return 1;
	}
}

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

$repository = new Certificate_Fake_Repository();
$wpdb       = new Certificate_Fake_Wpdb();
$wpdb->repository  = $repository;
$wpdb->course_row  = [ 'id' => 74, 'title' => 'Course', 'status' => 'published', 'published_revision_id' => 12 ];
$wpdb->rollup_row  = [ 'enrollment_id' => 3, 'completion_status' => 'completed' ];
$GLOBALS['wpdb']   = $wpdb;
$GLOBALS['quiz_fake_users'][9] = (object) [ 'display_name' => 'Ada Lovelace' ];
IARF_LMS_Publication_Service::$snapshot = [
	'course'              => [ 'title' => 'Course' ],
	'learning_operations' => [
		'profile'              => [ 'credential_mode' => 'certificate' ],
		'certificate_template' => [ 'id' => 7, 'issuer_snapshot' => [ 'name' => 'IARF', 'website' => 'https://iarf.example', 'recipient_display' => 'full_name', 'validity_days' => 365 ] ],
		'completion_rule_set'  => [ 'id' => 4, 'rules' => [] ],
	],
];
$service = new IARF_LMS_Certificate_Service( $repository, new Quiz_Fake_Learning() );

// A first certificate; an automatic issue returns the one held.
$first = $service->issue( 74, 9, [ 'evaluation' => [] ], 99 );
$assert( ! is_wp_error( $first ) && 'issued' === $first['status'], 'A completed participant receives a certificate.' );
$automatic = $service->issue( 74, 9, [ 'evaluation' => [] ], 0 );
$assert( ! is_wp_error( $automatic ) && $first['id'] === $automatic['id'], 'An automatic issue returns the certificate already held.' );

// Revoked: an automatic issue does not replace it; a staff issue does, and names it.
$service->revoke( 74, $first['id'], [ 'reason' => 'Issued in error' ], 99 );
$still = $service->issue( 74, 9, [ 'evaluation' => [] ], 0 );
$assert( ! is_wp_error( $still ) && 'revoked' === $still['status'] && 1 === count( $repository->awards ), 'An automatic issue does not replace a revoked certificate.' );
$second = $service->issue( 74, 9, [ 'evaluation' => [] ], 99 );
$assert( ! is_wp_error( $second ) && 'issued' === $second['status'] && $second['id'] !== $first['id'], 'A staff issue replaces a revoked certificate with a new one.' );
$assert( $first['award_uuid'] === ( $second['evidence_snapshot']['replaces_award_uuid'] ?? null ), 'The new certificate names the one it replaces.' );
$again = $service->issue( 74, 9, [ 'evaluation' => [] ], 99 );
$assert( $second['id'] === $again['id'] && true === $again['existing'] && false === $second['existing'], 'A live certificate is returned and marked as already held; a new one is not.' );

// Expired: the validity has run out. It does not block a new certificate either.
$repository->awards[ $second['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
$automatic_expired = $service->issue( 74, 9, [ 'evaluation' => [] ], 0 );
$assert( ! is_wp_error( $automatic_expired ) && $second['id'] === $automatic_expired['id'], 'An automatic issue returns an expired certificate without issuing another.' );
$third = $service->issue( 74, 9, [ 'evaluation' => [] ], 99 );
$assert( ! is_wp_error( $third ) && 'issued' === $third['status'] && $third['id'] !== $second['id'], 'A staff issue replaces an expired certificate.' );
$assert( $second['award_uuid'] === ( $third['evidence_snapshot']['replaces_award_uuid'] ?? null ), 'The replacement names the expired certificate.' );

// One place decides expiry: the verifier, the participant's list and the manager's list all read it the same way.
$expired_view = $service->verify( $second['public_code'] );
$assert( ! is_wp_error( $expired_view ) && 'expired' === $expired_view['status'] && false === $expired_view['valid'] && true === $expired_view['expired'], 'A certificate past its validity reads as expired, not valid.' );
$revoked_view = $service->verify( $first['public_code'] );
$assert( ! is_wp_error( $revoked_view ) && 'revoked' === $revoked_view['status'] && false === $revoked_view['valid'], 'A revoked certificate reads as revoked.' );
$live_view = $service->verify( $third['public_code'] );
$assert( ! is_wp_error( $live_view ) && 'issued' === $live_view['status'] && true === $live_view['valid'], 'A live certificate reads as valid.' );
$mine = array_column( $service->my_awards( 74, 9 )['awards'], 'status', 'public_code' );
$assert( 'expired' === ( $mine[ $second['public_code'] ] ?? '' ) && 'issued' === ( $mine[ $third['public_code'] ] ?? '' ), 'The participant\'s list shows expiry, not issue.' );
$managed = array_column( $service->list_management( 74, [], 99 )['awards'], 'status', 'public_code' );
$assert( 'expired' === ( $managed[ $second['public_code'] ] ?? '' ), 'The manager\'s list shows expiry, not issue.' );

// The public address: /certificate/{code}/ under the site's path, the same facts, and one answer for every unknown code.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-verify-page.php';
$code = $third['public_code'];
$assert( IARF_LMS_Certificate_Verify_Page::code_from_path( '/certificate/' . $code . '/', '/' ) === $code, 'The public address carries the code.' );
$assert( IARF_LMS_Certificate_Verify_Page::code_from_path( '/sub/certificate/' . $code, '/sub' ) === $code, 'The public address works under the site\'s path.' );
$assert( '' === IARF_LMS_Certificate_Verify_Page::code_from_path( '/courses/' . $code . '/', '/' ), 'Other addresses are not taken for certificates.' );
$valid_page = IARF_LMS_Certificate_Verify_Page::response_for( $code, $service );
$assert( 200 === $valid_page['status'] && str_contains( $valid_page['body'], 'noindex' ) && str_contains( $valid_page['body'], 'Ada Lovelace' ) && str_contains( $valid_page['body'], 'Course' ) && str_contains( $valid_page['body'], 'Valid' ), 'A valid certificate is shown with its name, course and status, marked noindex.' );
$revoked_page = IARF_LMS_Certificate_Verify_Page::response_for( $first['public_code'], $service );
$assert( 200 === $revoked_page['status'] && str_contains( $revoked_page['body'], 'Revoked' ), 'The public page says that a revoked certificate is revoked.' );
$unknown   = IARF_LMS_Certificate_Verify_Page::response_for( str_repeat( '0', 32 ), $service );
$malformed = IARF_LMS_Certificate_Verify_Page::response_for( 'not-a-code', $service );
$assert( 404 === $unknown['status'] && 404 === $malformed['status'] && $unknown['body'] === $malformed['body'] && str_contains( $unknown['body'], 'This certificate code is not recognised.' ), 'Every unknown code gets the same answer.' );
$GLOBALS['certificate_locale'] = 'pl_PL';
$GLOBALS['lms_test_words']  = [ 'Recipient' => 'Odbiorca', 'Valid' => 'Ważny' ];
$polish_page = IARF_LMS_Certificate_Verify_Page::response_for( $code, $service )['body'];
$assert( str_contains( $polish_page, 'lang="pl-PL"' ) && str_contains( $polish_page, 'Odbiorca' ) && str_contains( $polish_page, 'Ważny' ), 'The page speaks the reader\'s language and says which one it is.' );
$GLOBALS['certificate_locale'] = null;
$GLOBALS['lms_test_words']  = [];

// A real page of the site at such an address is left alone; maybe_render() would end this script otherwise.
$_SERVER['REQUEST_URI']        = '/certificate/about/';
$GLOBALS['certificate_is_404'] = false;
ob_start();
IARF_LMS_Certificate_Verify_Page::maybe_render();
$assert( '' === ob_get_clean(), 'A page of the site at such an address is left alone.' );
IARF_LMS_Certificate_Verify_Page::register_hooks();
$routed = array_filter( $GLOBALS['quiz_fake_actions'] ?? [], static fn( $action ) => 'template_redirect' === $action[0] );
$assert( 1 === count( $routed ), 'The public address is answered on template_redirect.' );

fwrite( STDOUT, "lms_certificate_lifecycle_test: {$assertion_count} assertions passed\n" );
