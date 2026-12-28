<?php
/**
 * The request fields that the figure, page, page translation and structure controllers read.
 *
 * The four controllers share one helper now. Their params() answers stay exactly as they were:
 * query, body and JSON fields are merged with the later source winning, route segments are
 * dropped after the merge, and the flags become booleans. The arrays below keep their key order.
 */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/' );

final class Params_Test_Request {
	public function __construct( private array $query = array(), private array $body = array(), private array $json = array() ) {}
	public function get_query_params(): array { return $this->query; }
	public function get_body_params(): array { return $this->body; }
	public function get_json_params(): array { return $this->json; }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $plugin . '/api/class-lms-request-params.php';
require_once $plugin . '/api/class-figure-upload-controller.php';
require_once $plugin . '/api/class-page-controller.php';
require_once $plugin . '/api/class-page-translation-controller.php';
require_once $plugin . '/api/class-structure-controller.php';

$checks = 0;
$check  = static function ( bool $ok, string $why ) use ( &$checks ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "LMS request params test failed: {$why}\n" );
		exit( 1 );
	}
	++$checks;
};

$request = new Params_Test_Request(
	array( 'id' => 5, 'page_id' => 6, 'dry_run' => '1', 'title' => 'Query' ),
	array( 'supersede_candidate' => 'false', 'language' => 'pl', 'title' => 'Body' ),
	array( 'id' => 9 )
);

$merged = array( 'id' => 9, 'page_id' => 6, 'dry_run' => '1', 'title' => 'Body', 'supersede_candidate' => 'false', 'language' => 'pl' );
$check( $merged === IARF_LMS_Request_Params::from_request( $request ), 'the merge does not let the later source win, or changes the key order' );
$check( array( 'page_id' => 6, 'dry_run' => true, 'title' => 'Body', 'supersede_candidate' => 'false', 'language' => 'pl' ) === IARF_LMS_Request_Params::from_request( $request, array( 'id' ), array( 'dry_run' ) ), 'a route key or a boolean flag is read wrongly' );
$check( array( 'dry_run' => false ) === IARF_LMS_Request_Params::from_request( new Params_Test_Request(), array(), array( 'dry_run' ) ), 'an absent flag is not false' );

$controller = static function ( string $class ) {
	return ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
};
$params = static function ( string $class, $request_object ) use ( $controller ) {
	return ( new ReflectionMethod( $class, 'params' ) )->invoke( $controller( $class ), $request_object );
};

$check( $merged === $params( IARF_LMS_Figure_Upload_Controller::class, $request ), 'the figure controller reads other fields than before' );
$check(
	array( 'dry_run' => true, 'title' => 'Body', 'supersede_candidate' => false, 'language' => 'pl' ) === $params( IARF_LMS_Page_Controller::class, $request ),
	'the page controller reads other fields than before'
);
$check(
	array( 'dry_run' => true, 'title' => 'Body', 'supersede_candidate' => false ) === $params( IARF_LMS_Page_Translation_Controller::class, $request ),
	'the page translation controller reads other fields than before'
);
$check(
	array( 'page_id' => 6, 'dry_run' => true, 'title' => 'Body', 'supersede_candidate' => false ) === $params( IARF_LMS_Structure_Controller::class, $request ),
	'the structure controller reads other fields than before'
);

echo 'LMS request params test passed (' . $checks . " checks).\n";
