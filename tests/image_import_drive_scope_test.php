<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code = '', string $message = '', array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_data(): array {
        return $this->data;
    }
}

final class WP_REST_Request {
    private array $params;

    public function __construct( array $params ) {
        $this->params = $params;
    }

    public function get_json_params(): array {
        return $this->params;
    }
}

/* The handlers name these destinations before the guards run; the import service itself is never reached. */
final class IARF_Image_Import_Service {
    public const DESTINATION_PROTECTED = 'protected';
    public const DESTINATION_EDITORIAL = 'editorial';
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function sanitize_key( string $key ): string {
    return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
}

function current_user_can( string $capability ): bool {
    return 'upload_files' === $capability && ! empty( $GLOBALS['image_drive_test_can_upload'] );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-image-import-controller.php';

function image_drive_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['image_drive_test_can_upload'] = false;
$refusal = IARF_Image_Import_Controller::drive_guard( [ 'gdrive_file_id' => 'drive-file-1' ] );
image_drive_assert(
    is_wp_error( $refusal )
        && 'image_import_drive_forbidden' === $refusal->get_error_code()
        && 403 === ( $refusal->get_error_data()['status'] ?? 0 ),
    'a member who cannot add images to the Media Library may not name a Google Drive file'
);

$GLOBALS['image_drive_test_can_upload'] = true;
image_drive_assert(
    null === IARF_Image_Import_Controller::drive_guard( [ 'gdrive_file_id' => 'drive-file-1' ] ),
    'a member who can add images to the Media Library may name a Google Drive file'
);

$GLOBALS['image_drive_test_can_upload'] = false;
image_drive_assert(
    null === IARF_Image_Import_Controller::drive_guard( [ 'gdrive_file_id' => '  ' ] )
        && null === IARF_Image_Import_Controller::drive_guard( [ 'source_url' => 'https://example.test/a.jpg' ] ),
    'an import without a Google Drive file is not affected by the Drive rule'
);

$protected = IARF_Image_Import_Controller::import_protected( new WP_REST_Request( [ 'gdrive_file_id' => 'drive-file-1' ] ) );
image_drive_assert(
    is_wp_error( $protected ) && 'image_import_drive_forbidden' === $protected->get_error_code(),
    'the protected import route refuses a Drive file before any import starts'
);

$preview = IARF_Image_Import_Controller::preview_protected( new WP_REST_Request( [ 'gdrive_file_id' => 'drive-file-1' ] ) );
image_drive_assert(
    is_wp_error( $preview ) && 'image_import_drive_forbidden' === $preview->get_error_code(),
    'the protected preview route refuses a Drive file before any preview starts'
);

echo "Image import Drive scope test passed.\n";
