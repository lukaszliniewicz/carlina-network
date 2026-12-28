<?php
/**
 * A folder name typed by a member reaches Drive as the name it was typed as, including a name that ends in a
 * backslash. The queries are read back the way Drive reads a quoted value: a backslash escapes the next character.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

final class Gdrive_Escaping_Files_Resource {
    public array $list_queries = [];
    public array $created = [];

    public function listFiles( array $params ): object {
        $this->list_queries[] = $params['q'];
        return new class() {
            public function getFiles(): array {
                return [];
            }
        };
    }

    public function create( object $metadata, array $params = [] ): object {
        $this->created[] = $metadata->name;
        return (object) [ 'id' => 'new-folder', 'name' => $metadata->name ];
    }
}

final class Google_Service_Drive_DriveFile {
    public string $name = '';

    public function __construct( array $values = [] ) {
        $this->name = (string) ( $values['name'] ?? '' );
    }
}

function gdrive_escaping_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Gdrive query escaping test failed: {$message}\n" );
        exit( 1 );
    }
}

/** The text a Drive query holds between the quotes that follow $marker, read as Drive reads it, or null when the quote never closes. */
function gdrive_escaping_quoted_after( string $query, string $marker ): ?string {
    $start = strpos( $query, $marker );
    if ( false === $start ) {
        return null;
    }
    $position = $start + strlen( $marker );
    $value = '';
    $length = strlen( $query );
    while ( $position < $length ) {
        $character = $query[ $position ];
        if ( '\\' === $character && $position + 1 < $length ) {
            $value .= $query[ $position + 1 ];
            $position += 2;
            continue;
        }
        if ( "'" === $character ) {
            return $value;
        }
        $value .= $character;
        $position++;
    }
    return null;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/gdrive-service.php';

$files = new Gdrive_Escaping_Files_Resource();
$drive = new IARF_GDrive_Service();
$service = new stdClass();
$service->files = $files;
( new ReflectionProperty( IARF_GDrive_Service::class, 'service' ) )->setValue( $drive, $service );

$names = [
    'Reports\\',
    'Minutes \\ 2026',
    "Women's network",
    'Trustees\\\'s',
];

foreach ( $names as $name ) {
    $drive->search_folders( $name );
    $query = end( $files->list_queries );
    $decoded = gdrive_escaping_quoted_after( $query, "name contains '" );
    gdrive_escaping_assert( $decoded === $name, "search_folders sends the name as typed: " . var_export( $name, true ) );

    $drive->create_folder( $name, 'parent-folder' );
    $query = end( $files->list_queries );
    $decoded = gdrive_escaping_quoted_after( $query, "name='" );
    gdrive_escaping_assert( $decoded === $name, "create_folder looks for the name as typed: " . var_export( $name, true ) );
}

$drive->search_everything( 'Reports\\', 5 );
$decoded = gdrive_escaping_quoted_after( end( $files->list_queries ), "name contains '" );
gdrive_escaping_assert( $decoded === 'Reports\\', 'search_everything keeps reading the name as typed' );

echo "Gdrive query escaping test passed.\n";
