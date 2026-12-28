<?php
/**
 * Figure uploads (P6, review round 2): ticket, token-audited byte PUT, raster
 * sanitation through the shared importer, SVG sanitising, placement after a
 * heading, at the end and in a translation, the revision conflict and its
 * retry, receipt replay, the language rules, cleanup of reconciliation tickets
 * and the controller's translator path.
 *
 * The text and translation services, the importer, the ingestor and the SVG
 * sanitiser are doubles here; the real upload service stages bytes in a
 * private directory. The ingestor enforces its checksum exactly as
 * IARF_Protected_Media_Ingest_Service does.
 *
 *   php ../tests/lms_figure_upload_test.php
 */

declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code, $message = '', $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
final class WP_REST_Response {
	public $data;
	public $status = 200;
	public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function set_status( $status ) { $this->status = (int) $status; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function rest_url( $path ) { return 'https://example.test/wp-json/' . $path; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wp_schedule_single_event( $at, $hook, $args ) { $GLOBALS['scheduled'][] = array( $at, $hook, $args ); return true; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function add_option( $key, $value, $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $key, $GLOBALS['options'] ) ) return false;
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function update_option( $key, $value, $autoload = null ) {
	if ( ! array_key_exists( $key, $GLOBALS['options'] ) ) return false;
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
function get_current_user_id() { return (int) ( $GLOBALS['actor'] ?? 7 ); }
function current_user_can( $capability ) { return false; }
function wp_get_attachment_metadata( $attachment_id ) { return array( 'width' => 800, 'height' => 600 ); }

/** Media doubles for the receipt's preview addresses. */
final class IARF_Media_Registry {
	public static $objects = array();
	public static function get_object_by_attachment_id( $attachment_id ) { return self::$objects[ (int) $attachment_id ] ?? null; }
}
final class IARF_Media_Delivery_Service {
	public static function url_for( $object, $profile = 'original', $user_id = null ) {
		if ( isset( $object['profiles'] ) && ! in_array( $profile, (array) $object['profiles'], true ) ) return '';
		return 'https://media.test/' . (int) $object['id'] . '/' . sanitize_key( (string) $profile );
	}
}

/** The SVG sanitiser double: refuses active content and changes the bytes. */
final class IARF_Network_Media_SVG_Helper {
	public static function is_svg_mime( $mime ) { return 'image/svg+xml' === strtolower( (string) $mime ); }
	public static function sanitize_string( $dirty ) {
		$dirty = (string) $dirty;
		if ( preg_match( '/<script\b|foreignObject|javascript:/i', $dirty ) ) {
			return new WP_Error( 'svg_active_content', 'SVG files containing scripts are not supported.' );
		}
		$clean = trim( (string) preg_replace( '/<\?xml[^>]*\?>/i', '', $dirty ) );
		return array( 'svg' => $clean, 'width' => 640, 'height' => 480 );
	}
}

/** The controller's own checks: an editor, or a translator of the named language. */
final class IARF_LMS_Access_Policy {
	public static $workers = array();
	public static function course( $course_id ) { return (object) array( 'id' => (int) $course_id ); }
	public static function can_manage( $course, $user_id ) { return 7 === (int) $user_id; }
	public static function can_work_with_course_id( $course_id, $user_id ) { return in_array( (int) $user_id, self::$workers, true ); }
}
final class IARF_LMS_Localization_Service {
	public static function normalize_language( $code ) { return strtolower( trim( (string) $code ) ); }
}
final class IARF_LMS_Page_Translation_Service {
	public static $languages = array( 8 => array( 'de' ) );
	public function allowed_translation_languages( $course_id, $user_id ) { return self::$languages[ (int) $user_id ] ?? array(); }
}

final class FigureFakePages {
	public $pages = array();
	public $saves = array();
	public $conflicts = 0;
	public function get_page( $course_id, $page_id, $actor, $language = '', $view = '' ) {
		if ( ! isset( $this->pages[ (int) $page_id ] ) ) return new WP_Error( 'page_not_found', '', array( 'status' => 404 ) );
		$body = (string) $this->pages[ (int) $page_id ];
		return array( 'body' => $body, 'body_hash' => hash( 'sha256', $body ) );
	}
	public function save_page( $course_id, $page_id, $params, $actor ) {
		$this->saves[] = $params;
		if ( $this->conflicts > 0 ) {
			--$this->conflicts;
			return new WP_Error( 'course_revision_conflict', '', array( 'status' => 409, 'content_revision' => 9 ) );
		}
		$this->pages[ (int) $page_id ] = (string) $params['body'];
		return array( 'content_revision' => 10, 'body_hash' => hash( 'sha256', (string) $params['body'] ) );
	}
}

final class FigureFakeTranslations {
	public $rows = array();
	public $saves = array();
	public function get_translation( $course_id, $page_id, $language ) {
		$key = (int) $page_id . ':' . $language;
		if ( ! isset( $this->rows[ $key ] ) ) return new WP_Error( 'page_translation_not_found', '', array( 'status' => 404 ) );
		$row = $this->rows[ $key ];
		return array(
			'body'             => (string) $row['body'],
			'body_hash'        => hash( 'sha256', (string) $row['body'] ),
			'source_body_hash' => (string) $row['source_body_hash'],
			// The read's current source is deliberately different from the row's
			// stored basis, so a placement must not use this one.
			'source'           => array( 'body_hash' => hash( 'sha256', 'current source' ) ),
		);
	}
	public function save_translation( $course_id, $page_id, $language, $params, $actor ) {
		$this->saves[] = array( $language, $params );
		$this->rows[ (int) $page_id . ':' . $language ]['body'] = (string) $params['body'];
		return array( 'content_revision' => 11, 'body_hash' => hash( 'sha256', (string) $params['body'] ) );
	}
}

/** The shared importer double: records the request and returns a processed image. */
final class FigureFakeImporter {
	public $calls = array();
	public $refusal = null;
	public function __invoke( $path, $params, $actor ) {
		$this->calls[] = array( $path, $params, $actor );
		if ( $this->refusal instanceof WP_Error ) return $this->refusal;
		if ( ! is_file( $path ) ) return new WP_Error( 'protected_media_source_missing', '', array( 'status' => 400 ) );
		if ( ! hash_equals( (string) $params['checksum_sha256'], (string) hash_file( 'sha256', $path ) ) ) {
			return new WP_Error( 'protected_media_checksum_mismatch', '', array( 'status' => 409 ) );
		}
		return array(
			'attachment_id'             => 201,
			'object'                    => array( 'id' => 80 ),
			'source_checksum_sha256'    => $params['checksum_sha256'],
			'processed_checksum_sha256' => str_repeat( 'b', 64 ),
		);
	}
}

final class FigureUploadRequest implements ArrayAccess {
	private $route; private $body; private $bytes; private $mime;
	public function __construct( $body = array(), $route = array(), $bytes = '', $mime = 'image/png' ) {
		$this->body = $body; $this->route = $route + array( 'id' => 5, 'page_id' => 100 ); $this->bytes = $bytes; $this->mime = $mime;
	}
	public function get_json_params() { return $this->body; }
	public function get_query_params() { return array(); }
	public function get_body_params() { return array(); }
	public function get_body() { return $this->bytes; }
	public function get_header( $name ) { return 'content-type' === strtolower( $name ) ? $this->mime : null; }
	public function get_header_token( $name ) { return null; }
	public function offsetExists( $key ): bool { return isset( $this->route[ $key ] ); }
	public function offsetGet( $key ): mixed { return $this->route[ $key ] ?? null; }
	public function offsetSet( $key, $value ): void { $this->route[ $key ] = $value; }
	public function offsetUnset( $key ): void { unset( $this->route[ $key ] ); }
}

function figure_upload_check( $condition, $message ) {
	global $checks;
	if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
	++$checks;
}
function figure_upload_error( $value, $code, $status = null ) {
	return is_wp_error( $value ) && $code === $value->get_error_code()
		&& ( null === $status || $status === ( $value->get_error_data()['status'] ?? null ) );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-page-figures.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-figure-upload-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-figure-upload-controller.php';

$checks = 0;
$GLOBALS['options']   = array();
$GLOBALS['scheduled'] = array();

$stage = sys_get_temp_dir() . '/lms-figure-upload-' . bin2hex( random_bytes( 6 ) );
$pages = new FigureFakePages();
$pages->pages[100] = '<h2 id="h-intro">Intro</h2><p>Text.</p>';
$translations = new FigureFakeTranslations();
$translations->rows['100:de'] = array( 'body' => '<p>Deutsch.</p>', 'source_body_hash' => str_repeat( 'c', 64 ) );
$ingested = array();
$ingestor = static function ( $path, $args ) use ( &$ingested ) {
	$ingested[] = array( $path, $args, hash_file( 'sha256', $path ) );
	if ( ! hash_equals( (string) $args['checksum_sha256'], (string) hash_file( 'sha256', $path ) ) ) {
		return new WP_Error( 'protected_media_checksum_mismatch', 'The protected media source checksum does not match the validated source.', array( 'status' => 409 ) );
	}
	return array( 'attachment_id' => 201, 'object' => array( 'id' => 80 ), 'checksum_sha256' => hash_file( 'sha256', $path ) );
};
$importer = new FigureFakeImporter();
$checked_languages = array();
$permission = static function ( $course_id, $page_id, $language, $actor ) use ( &$checked_languages ) {
	$checked_languages[] = array( $course_id, $page_id, $language, $actor );
	return true;
};
$service = new IARF_LMS_Figure_Upload_Service( $pages, $translations, $permission, $ingestor, $stage, $importer );
IARF_Media_Registry::$objects[201] = array( 'id' => 80, 'state' => 'ready', 'mime_type' => 'image/png' );

$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' );
$start = $service->start( 5, 100, array(
	'file_name'       => 'river.png',
	'file_type'       => 'image/png',
	'file_size'       => strlen( $png ),
	'idempotency_key' => 'river-1',
	'place'           => array( 'after_heading' => 'h-intro', 'alt' => 'A river', 'caption' => 'At dusk', 'width' => 'wide', 'expected_revision' => 7 ),
), 7 );
figure_upload_check( is_array( $start ) && array( 'upload_id', 'upload_url', 'method', 'headers', 'expires_at' ) === array_keys( $start ), 'the start ticket shape differs: ' . json_encode( $start ) );
figure_upload_check( 'PUT' === $start['method'] && strlen( $start['upload_id'] ) === 64 && 'image/png' === $start['headers']['Content-Type'] && 64 === strlen( $start['headers']['X-IARF-Upload-Token'] ), 'the start ticket values differ' );
figure_upload_check( 'https://example.test/wp-json/iarf-lms/v1/courses/5/pages/100/figures/uploads/' . $start['upload_id'] . '/bytes' === $start['upload_url'], 'the upload URL differs' );
figure_upload_check( array( array( 5, 100, null, 7 ) ) === $checked_languages, 'the source upload was not authorised as the source text' );

$replay_start = $service->start( 5, 100, array(
	'file_name'       => 'river.png',
	'file_type'       => 'image/png',
	'file_size'       => strlen( $png ),
	'idempotency_key' => 'river-1',
	'place'           => array( 'after_heading' => 'h-intro', 'alt' => 'A river', 'caption' => 'At dusk', 'width' => 'wide', 'expected_revision' => 7 ),
), 7 );
figure_upload_check( is_array( $replay_start ) && $replay_start['upload_id'] === $start['upload_id'], 'a repeated start did not return the same ticket' );
figure_upload_check( figure_upload_error( $service->start( 5, 100, array( 'file_name' => 'other.png', 'file_type' => 'image/png', 'file_size' => 3, 'idempotency_key' => 'river-1' ), 7 ), 'idempotency_conflict', 409 ), 'a reused idempotency key with other inputs was not 409' );
figure_upload_check( figure_upload_error( $service->start( 5, 100, array( 'file_name' => 'a.png', 'file_type' => 'image/png', 'file_size' => strlen( $png ), 'idempotency_key' => 'ghost', 'place' => array( 'after_heading' => 'h-ghost', 'alt' => 'x', 'expected_revision' => 7 ) ), 7 ), 'figure_place_heading_unknown', 422 ), 'an unknown heading was not refused at start' );

$upload_id = $replay_start['upload_id'];
$token     = $replay_start['headers']['X-IARF-Upload-Token'];
figure_upload_check( figure_upload_error( $service->receive( 5, 100, $upload_id, str_repeat( 'a', 64 ), $png, 'image/png' ), 'invalid_upload_token', 403 ), 'a wrong token was accepted' );
figure_upload_check( figure_upload_error( $service->receive( 5, 100, $upload_id, $token, $png, 'image/jpeg' ), 'upload_mime_mismatch', 415 ), 'a wrong content type was accepted' );
figure_upload_check( figure_upload_error( $service->receive( 5, 100, $upload_id, $token, substr( $png, 0, 10 ), 'image/png' ), 'invalid_upload_size', 413 ), 'a short body was accepted' );
$received = $service->receive( 5, 100, $upload_id, $token, $png, 'image/png' );
figure_upload_check( is_array( $received ) && true === $received['received'], 'valid bytes were not accepted' );
figure_upload_check( is_array( $service->receive( 5, 100, $upload_id, $token, $png, 'image/png' ) ), 'a repeated byte PUT was not idempotent' );

$complete = $service->complete( 5, 100, array( 'upload_id' => $upload_id ), 7 );
figure_upload_check( is_array( $complete ) && 201 === $complete['attachment_id'] && 'image' === $complete['media_kind'] && 800 === $complete['width'] && 600 === $complete['height'], 'the completion receipt differs: ' . json_encode( $complete ) );
figure_upload_check( 'https://media.test/80/large' === $complete['preview']['src'] && 'https://media.test/80/original' === $complete['preview']['full_src'], 'the preview addresses differ' );
figure_upload_check( hash( 'sha256', $png ) === $complete['source_checksum_sha256'] && str_repeat( 'b', 64 ) === $complete['processed_checksum_sha256'], 'the receipt does not report the source and processed checksums' );
figure_upload_check( null === $complete['placed']['language'] && 100 === $complete['placed']['page_id'] && 10 === $complete['placed']['content_revision'], 'the placed receipt differs' );
// A raster never reaches the raw ingest: it goes through the shared importer.
figure_upload_check( array() === $ingested, 'a raster was ingested without sanitising it' );
figure_upload_check( 1 === count( $importer->calls ) && 'lms_page_figure' === $importer->calls[0][1]['usage'] && 5 === $importer->calls[0][1]['course_id'] && 'user_private' === $importer->calls[0][1]['visibility'] && hash( 'sha256', $png ) === $importer->calls[0][1]['checksum_sha256'], 'the raster was not sent to the importer with the figure policy' );
figure_upload_check( $png === base64_decode( $importer->calls[0][1]['content_base64'] ), 'the importer did not receive the staged bytes' );
$expected_body = '<h2 id="h-intro">Intro</h2><figure class="iarf-figure" data-iarf-width="wide"><img data-iarf-attachment-id="201" alt="A river"><figcaption>At dusk</figcaption></figure><p>Text.</p>';
figure_upload_check( $expected_body === $pages->pages[100], 'the figure was not inserted immediately after the heading: ' . $pages->pages[100] );
figure_upload_check( 1 === count( $pages->saves ) && 7 === $pages->saves[0]['expected_revision'] && hash( 'sha256', '<h2 id="h-intro">Intro</h2><p>Text.</p>' ) === $pages->saves[0]['expected_body_hash'], 'the placement did not use the frozen revision and the current body hash' );
$replay = $service->complete( 5, 100, array( 'upload_id' => $upload_id ), 7 );
figure_upload_check( $replay === $complete && 1 === count( $importer->calls ) && 1 === count( $pages->saves ), 'replaying complete duplicated the import or the save' );

$end_start = $service->start( 5, 100, array( 'file_name' => 'end.png', 'file_type' => 'image/png', 'file_size' => strlen( $png ), 'idempotency_key' => 'end-1', 'place' => array( 'at_end' => true, 'alt' => '', 'expected_revision' => 10 ) ), 7 );
$service->receive( 5, 100, $end_start['upload_id'], $end_start['headers']['X-IARF-Upload-Token'], $png, 'image/png' );
$end = $service->complete( 5, 100, array( 'upload_id' => $end_start['upload_id'] ), 7 );
figure_upload_check( is_array( $end ) && str_ends_with( $pages->pages[100], '<figure class="iarf-figure"><img data-iarf-attachment-id="201" alt=""></figure>' ), 'an end figure was not appended in the canonical form: ' . $pages->pages[100] );

$pages->pages[100] = '<h2 id="h-intro">Intro</h2>';
$conflict_start = $service->start( 5, 100, array( 'file_name' => 'stale.png', 'file_type' => 'image/png', 'file_size' => strlen( $png ), 'idempotency_key' => 'stale-1', 'place' => array( 'after_heading' => 'h-intro', 'alt' => 'Stale', 'expected_revision' => 7 ) ), 7 );
$service->receive( 5, 100, $conflict_start['upload_id'], $conflict_start['headers']['X-IARF-Upload-Token'], $png, 'image/png' );
$pages->conflicts = 1;
$imports_before  = count( $importer->calls );
$conflict = $service->complete( 5, 100, array( 'upload_id' => $conflict_start['upload_id'] ), 7 );
figure_upload_check( figure_upload_error( $conflict, 'course_revision_conflict', 409 ) && $conflict_start['upload_id'] === $conflict->get_error_data()['upload_id'] && true === $conflict->get_error_data()['retryable'], 'a stale revision did not answer 409 with the upload id' );
figure_upload_check( count( $importer->calls ) === $imports_before + 1, 'the attachment was not imported before the placement failed' );
$retried = $service->complete( 5, 100, array( 'upload_id' => $conflict_start['upload_id'], 'expected_revision' => 9 ), 7 );
figure_upload_check( is_array( $retried ) && 9 === $pages->saves[ count( $pages->saves ) - 1 ]['expected_revision'] && '<h2 id="h-intro">Intro</h2><figure class="iarf-figure"><img data-iarf-attachment-id="201" alt="Stale"></figure>' === $pages->pages[100], 'a retried completion did not place with the current revision' );
figure_upload_check( count( $importer->calls ) === $imports_before + 1, 'a retried completion imported a second attachment' );

// A translation placement: the top-level language alone must freeze the target,
// and the row's own stored source hash must be used, so a stale row stays stale.
$language_saves = count( $translations->saves );
$de_start = $service->start( 5, 100, array( 'file_name' => 'de.png', 'file_type' => 'image/png', 'file_size' => strlen( $png ), 'idempotency_key' => 'de-1', 'language' => 'de', 'place' => array( 'at_end' => true, 'alt' => 'Fluss', 'expected_revision' => 11 ) ), 8 );
figure_upload_check( is_array( $de_start ) && array( 5, 100, 'de', 8 ) === $checked_languages[ count( $checked_languages ) - 1 ], 'a translation upload was not authorised for its language' );
$ticket_state = $GLOBALS['options'][ 'iarf_lms_figure_upload_' . $de_start['upload_id'] ];
figure_upload_check( 'de' === $ticket_state['params']['place']['language'], 'the ticket did not freeze the resolved language into place.language' );
$service->receive( 5, 100, $de_start['upload_id'], $de_start['headers']['X-IARF-Upload-Token'], $png, 'image/png' );
// A tampered ticket whose place target and language disagree is refused.
$state_key = 'iarf_lms_figure_upload_' . $de_start['upload_id'];
$GLOBALS['options'][ $state_key ]['params']['place']['language'] = 'fr';
figure_upload_check( figure_upload_error( $service->complete( 5, 100, array( 'upload_id' => $de_start['upload_id'] ), 8 ), 'figure_language_mismatch', 422 ), 'a ticket target and language disagreeing was not refused' );
$GLOBALS['options'][ $state_key ]['params']['place']['language'] = 'de';
$de = $service->complete( 5, 100, array( 'upload_id' => $de_start['upload_id'] ), 8 );
figure_upload_check( is_array( $de ) && 'de' === $de['placed']['language'] && 11 === $de['placed']['content_revision'] && count( $translations->saves ) === $language_saves + 1, 'a translation placement did not save the translation' );
figure_upload_check( 'de' === $translations->saves[ $language_saves ][0] && str_repeat( 'c', 64 ) === $translations->saves[ $language_saves ][1]['source_body_hash'], 'the placement did not use the translation row\'s own stored source hash' );
figure_upload_check( str_repeat( 'c', 64 ) === $translations->rows['100:de']['source_body_hash'], 'a stale translation became current after a figure placement' );
figure_upload_check( figure_upload_error( $service->start( 5, 100, array( 'file_name' => 'x.png', 'file_type' => 'image/png', 'file_size' => strlen( $png ), 'idempotency_key' => 'mismatch-1', 'language' => 'de', 'place' => array( 'language' => 'fr', 'at_end' => true, 'alt' => 'x', 'expected_revision' => 11 ) ), 8 ), 'figure_language_mismatch', 422 ), 'disagreeing languages were not 422' );

IARF_Media_Registry::$objects[201]['profiles'] = array( 'original' );
$plain = $service->start( 5, 100, array( 'file_name' => 'plain.png', 'file_type' => 'image/png', 'file_size' => strlen( $png ), 'idempotency_key' => 'plain-1', 'language' => 'de' ), 8 );
$service->receive( 5, 100, $plain['upload_id'], $plain['headers']['X-IARF-Upload-Token'], $png, 'image/png' );
$plain_done = $service->complete( 5, 100, array( 'upload_id' => $plain['upload_id'] ), 8 );
figure_upload_check( is_array( $plain_done ) && null === $plain_done['placed'], 'an upload without a place was not completed without placing' );
figure_upload_check( 'https://media.test/80/original' === $plain_done['preview']['src'], 'a receipt without a ready large profile did not fall back to the original' );
unset( IARF_Media_Registry::$objects[201]['profiles'] );

// SVG: the sanitised bytes differ from the submitted ones; the ingest must
// receive the staged checksum, not the submitted one.
$svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480"><rect width="640" height="480"/></svg>';
$svg_start = $service->start( 5, 100, array( 'file_name' => 'd.svg', 'file_type' => 'image/svg+xml', 'file_size' => strlen( $svg ), 'idempotency_key' => 'svg-1' ), 7 );
$svg_received = $service->receive( 5, 100, $svg_start['upload_id'], $svg_start['headers']['X-IARF-Upload-Token'], $svg, 'image/svg+xml' );
figure_upload_check( is_array( $svg_received ), 'a valid SVG was not accepted' );
$svg_state = $GLOBALS['options'][ 'iarf_lms_figure_upload_' . $svg_start['upload_id'] ];
figure_upload_check( false === strpos( file_get_contents( $stage . '/' . $svg_start['upload_id'] . '.bin' ), '<?xml' ) && $svg_state['staged_checksum_sha256'] !== $svg_state['source_checksum_sha256'], 'the staged SVG was not sanitised into different bytes' );
IARF_Media_Registry::$objects[201]['mime_type'] = 'image/svg+xml';
$svg_done = $service->complete( 5, 100, array( 'upload_id' => $svg_start['upload_id'] ), 7 );
figure_upload_check( is_array( $svg_done ) && 'diagram' === $svg_done['media_kind'], 'an SVG figure was not reported as a diagram: ' . ( is_wp_error( $svg_done ) ? $svg_done->get_error_code() : json_encode( $svg_done ) ) );
figure_upload_check( 1 === count( $ingested ) && $svg_state['staged_checksum_sha256'] === $ingested[0][1]['checksum_sha256'], 'the SVG ingest did not receive the staged sanitised checksum' );
figure_upload_check( $svg_state['staged_checksum_sha256'] === $svg_done['processed_checksum_sha256'], 'the SVG receipt does not report the processed checksum' );
IARF_Media_Registry::$objects[201]['mime_type'] = 'image/png';
$bad_svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
$bad_start = $service->start( 5, 100, array( 'file_name' => 'bad.svg', 'file_type' => 'image/svg+xml', 'file_size' => strlen( $bad_svg ), 'idempotency_key' => 'bad-svg-1' ), 7 );
$bad = $service->receive( 5, 100, $bad_start['upload_id'], $bad_start['headers']['X-IARF-Upload-Token'], $bad_svg, 'image/svg+xml' );
figure_upload_check( figure_upload_error( $bad, 'figure_svg_rejected', 422 ) && 'svg_active_content' === $bad->get_error_data()['reason'], 'an SVG with a script was not refused' );

// A reconciliation ticket is swept once its expiry has passed.
$dead_id = bin2hex( random_bytes( 32 ) );
$GLOBALS['options'][ 'iarf_lms_figure_upload_' . $dead_id ] = array(
	'course_id' => 5, 'page_id' => 100, 'actor' => 7,
	'params'    => array( 'idempotency_key' => 'dead-1' ),
	'phase'     => 'reconciliation', 'expires_at' => time() - 10,
);
figure_upload_check( true === $service->cleanup( $dead_id ) && ! isset( $GLOBALS['options'][ 'iarf_lms_figure_upload_' . $dead_id ] ), 'an expired reconciliation ticket was never cleaned up' );
$live_id = bin2hex( random_bytes( 32 ) );
$GLOBALS['options'][ 'iarf_lms_figure_upload_' . $live_id ] = array(
	'course_id' => 5, 'page_id' => 100, 'actor' => 7,
	'params'    => array( 'idempotency_key' => 'live-1' ),
	'phase'     => 'reconciliation', 'expires_at' => time() + 300,
);
figure_upload_check( false === $service->cleanup( $live_id ) && isset( $GLOBALS['options'][ 'iarf_lms_figure_upload_' . $live_id ] ), 'a live reconciliation ticket was swept' );

// An importer refusal before any attachment exists is the caller's own 4xx,
// replayed on retry, never a 503 reconciliation, and its ticket is swept.
$refusing = new FigureFakeImporter();
$refusing->refusal = new WP_Error( 'image_import_dimensions_exceeded', 'The image dimensions exceed the limit.', array( 'status' => 422, 'max_dimension' => 12000 ) );
$refuse_service = new IARF_LMS_Figure_Upload_Service( $pages, $translations, $permission, $ingestor, $stage . '-refuse', $refusing );
$ingests_before = count( $ingested );
$refuse_start = $refuse_service->start( 5, 100, array( 'file_name' => 'huge.png', 'file_type' => 'image/png', 'file_size' => strlen( $png ), 'idempotency_key' => 'huge-1' ), 7 );
$refuse_service->receive( 5, 100, $refuse_start['upload_id'], $refuse_start['headers']['X-IARF-Upload-Token'], $png, 'image/png' );
$refused_import = $refuse_service->complete( 5, 100, array( 'upload_id' => $refuse_start['upload_id'] ), 7 );
figure_upload_check( figure_upload_error( $refused_import, 'image_import_dimensions_exceeded', 422 ) && 12000 === $refused_import->get_error_data()['max_dimension'], 'an importer refusal was wrapped as a 503' );
$refuse_state = $GLOBALS['options'][ 'iarf_lms_figure_upload_' . $refuse_start['upload_id'] ];
figure_upload_check( 'failed' === $refuse_state['phase'] && 'image_import_dimensions_exceeded' === $refuse_state['failure']['code'] && ! isset( $refuse_state['attachment_id'] ), 'a refused import did not leave a failed ticket' );
figure_upload_check( count( $ingested ) === $ingests_before, 'a refused raster reached the raw ingest' );
$refused_again = $refuse_service->complete( 5, 100, array( 'upload_id' => $refuse_start['upload_id'] ), 7 );
figure_upload_check( figure_upload_error( $refused_again, 'image_import_dimensions_exceeded', 422 ), 'a failed ticket did not replay its own error' );
$GLOBALS['options'][ 'iarf_lms_figure_upload_' . $refuse_start['upload_id'] ]['expires_at'] = time() - 10;
figure_upload_check( true === $refuse_service->cleanup( $refuse_start['upload_id'] ), 'a failed ticket was never swept' );

// The controller: a translator starts, PUTs and completes their own ticket.
$controller = new IARF_LMS_Figure_Upload_Controller( $service );
$GLOBALS['actor'] = 7;
figure_upload_check( true === $controller->check_permission( new FigureUploadRequest( array( 'language' => 'de' ) ) ), 'an editor was refused a figure upload' );
$GLOBALS['actor'] = 8;
figure_upload_check( true === $controller->check_permission( new FigureUploadRequest( array( 'language' => 'de' ) ) ), 'a translator was refused their own language' );
figure_upload_check( figure_upload_error( $controller->check_permission( new FigureUploadRequest( array( 'language' => 'fr' ) ) ), 'forbidden', 403 ), 'a translator was allowed another language' );
figure_upload_check( figure_upload_error( $controller->check_permission( new FigureUploadRequest( array() ) ), 'forbidden', 403 ), 'a translator was allowed a source upload' );
figure_upload_check( true === $controller->check_complete_permission( new FigureUploadRequest( array(), array( 'id' => 5, 'page_id' => 100 ) ) ), 'a translator was refused completion of their own ticket' );
IARF_LMS_Access_Policy::$workers = array( 8 );
figure_upload_check( true === $controller->check_complete_permission( new FigureUploadRequest( array(), array( 'id' => 5, 'page_id' => 100 ) ) ), 'a course worker was refused completion' );
IARF_LMS_Access_Policy::$workers = array();
$GLOBALS['actor'] = 9;
figure_upload_check( figure_upload_error( $controller->check_complete_permission( new FigureUploadRequest( array(), array( 'id' => 5, 'page_id' => 100 ) ) ), 'forbidden', 403 ), 'an unrelated user could complete a ticket' );
$GLOBALS['actor'] = 8;
$start_response = $controller->start( new FigureUploadRequest( array( 'file_name' => 'flow.png', 'file_type' => 'image/png', 'file_size' => strlen( $png ), 'idempotency_key' => 'flow-1', 'language' => 'de', 'place' => array( 'at_end' => true, 'alt' => 'Ablauf', 'expected_revision' => 11 ) ) ) );
figure_upload_check( $start_response instanceof WP_REST_Response && 201 === $start_response->status && 64 === strlen( $start_response->data['upload_id'] ), 'a translator could not start through the controller' );
$flow_id    = $start_response->data['upload_id'];
$flow_token = $start_response->data['headers']['X-IARF-Upload-Token'];
figure_upload_check( is_array( $service->receive( 5, 100, $flow_id, $flow_token, $png, 'image/png' ) ), 'a translator could not PUT the bytes' );
$flow_done = $controller->complete( new FigureUploadRequest( array( 'upload_id' => $flow_id ) ) );
figure_upload_check( $flow_done instanceof WP_REST_Response && 'de' === $flow_done->data['placed']['language'], 'a translator could not complete their own ticket' );

echo "LMS figure upload: {$checks} checks passed.\n";
