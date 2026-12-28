<?php
/** A refused upload says why in the member's language: the message goes through the translation function. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MB_IN_BYTES', 1048576 );
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function __( $text, $domain = '' ) { $GLOBALS['translated_domains'][] = $domain; return 'tr:' . $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_file_name( $name ) { return (string) $name; }
function wp_check_filetype_and_ext( $path, $name, $mimes = null ) { return array( 'ext' => false, 'type' => false ); }
function wp_handle_upload() {}
function wp_max_upload_size() { return 10 * MB_IN_BYTES; }
function wp_generate_attachment_metadata() {}

final class WP_Error {
    private $code;
    private $message;
    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}

final class Stub_Upload_Request {
    public function get_file_params() {
        return array( 'file' => array( 'name' => 'program.exe', 'tmp_name' => '/tmp/upload-1', 'size' => 10, 'error' => 0, 'type' => 'application/octet-stream' ) );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-uploads.php';

function upload_strings_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$error = iarf_create_app_media_attachment( new Stub_Upload_Request() );
upload_strings_check( is_object( $error ) && 'invalid_type' === $error->get_error_code(), 'a file type that is not allowed is refused' );
upload_strings_check( 'tr:File type not allowed.' === $error->get_error_message(), 'the refusal text goes through the translation function' );
upload_strings_check( array( 'iarf-network' ) === array_values( array_unique( $GLOBALS['translated_domains'] ) ), 'the refusal is translated in the iarf-network text domain' );

echo "Activity upload strings tests passed.\n";
