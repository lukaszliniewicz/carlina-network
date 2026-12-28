<?php
/**
 * CLI harness for the text normaliser (contract 4, used by
 * frontend/tests/lms-page-vocabulary.test.mjs).
 *
 *   php tests/lms_page_normalizer_cli.php < text.html
 *
 * Reads HTML on stdin and normalises it with the real vocabulary file.
 * Exit 0: the normalised body on stdout, byte for byte (no trailing newline).
 * Exit 2: refused; {"code":…,"place":…} on stderr (place is null for page_too_large).
 * Exit 1: the vocabulary or normaliser is unavailable; {"code":…,"message":…} on stderr.
 * Exit 3: no WordPress core was found (set WP_CORE_PATH); callers must fail.
 */

declare(strict_types=1);

require __DIR__ . '/lms_page_wp_core.php';

if ( '' === iarf_lms_page_wp_core() ) {
	fwrite( STDERR, "No WordPress core found: set WP_CORE_PATH to a WordPress root (or its wp-includes).\n" );
	exit( 3 );
}

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ): bool { return $value instanceof WP_Error; } }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-page-normalizer.php';

$input  = (string) stream_get_contents( STDIN );
$result = IARF_LMS_Page_Normalizer::normalise( $input );
if ( is_wp_error( $result ) ) {
	$data    = (array) $result->get_error_data();
	$refusal = in_array( $result->get_error_code(), array( 'page_markup_refused', 'page_too_large' ), true );
	$payload = $refusal
		? array( 'code' => $result->get_error_code(), 'place' => $data['place'] ?? null )
		: array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message() );
	fwrite( STDERR, json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	exit( $refusal ? 2 : 1 );
}
fwrite( STDOUT, $result['body'] );
exit( 0 );
