<?php
/**
 * A new course starts with an organiser only where the site names one, and only while the Library knows that author.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['organiser_filter'] = null;

function apply_filters( string $hook, $value, ...$args ) {
	return 'iarf_lms_default_organiser_author_id' === $hook && null !== $GLOBALS['organiser_filter'] ? $GLOBALS['organiser_filter'] : $value;
}

$GLOBALS['wpdb'] = new class() {
	public string $prefix = 'wp_';
	public int $queries   = 0;

	public function prepare( string $query, ...$args ): string {
		return vsprintf( $query, $args );
	}

	public function get_row( string $query, $output = null ): ?array {
		++$this->queries;
		$authors = [ 7 => 'Example Institute', 61 => 'Somebody Else' ];
		return preg_match( '/FROM wp_free_library_authors WHERE id = (\d+) LIMIT 1$/', $query, $id ) && isset( $authors[ (int) $id[1] ] )
			? [ 'id' => $id[1], 'name' => $authors[ (int) $id[1] ] ]
			: null;
	}
};
define( 'ARRAY_A', 'ARRAY_A' );

require __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';

$passed = 0;
$check  = static function ( bool $condition, string $message ) use ( &$passed ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$passed;
};
$rows = static function (): array {
	$class = new ReflectionClass( IARF_Course_Service::class );
	return $class->getMethod( 'default_organisers' )->invoke( $class->newInstanceWithoutConstructor() );
};

$GLOBALS['organiser_filter'] = 7;
$check( null === IARF_Course_Service::default_organiser_summary() && [] === $rows(), 'without the Library nobody must be offered' );
$GLOBALS['organiser_filter'] = null;
eval( 'final class Free_Library {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- From here on the Library is there.

$check( null === IARF_Course_Service::default_organiser_summary() && [] === $rows(), 'a site that names nobody must start courses without an organiser' );
$check( 0 === $GLOBALS['wpdb']->queries, 'a site that names nobody must not ask the Library' );

$GLOBALS['organiser_filter'] = 7;
$check( [ 'library_author_id' => 7, 'name' => 'Example Institute' ] === IARF_Course_Service::default_organiser_summary(), 'the author the site names must be offered with the name the Library has' );
$check( [ [ 'library_author_id' => 7, 'role' => 'organiser', 'sort_order' => 0 ] ] === $rows(), 'the author the site names must organise a new course' );

$GLOBALS['organiser_filter'] = 8;
$check( null === IARF_Course_Service::default_organiser_summary() && [] === $rows(), 'an author the Library does not know must not be offered' );

echo "Default organiser test passed ({$passed} checks).\n";
