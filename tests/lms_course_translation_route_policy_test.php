<?php
/**
 * Course translation routes must defer to their own permission callback.
 *
 * The callbacks on these routes admit a course manager or a non-manager
 * through the translation access service (assigned translator, declared
 * reviewer, a claimed bound invitation, or a shared grant) or, for source
 * subtitles, an exact source_subtitles grant. Each registration below was
 * audited against its callback in IARF_LMS_API_Controller: a signed-in
 * member with none of those standings is refused by the callback. The
 * languages, localizations and media-tracks reads are deliberately not
 * listed: their callbacks also admit published-overview or content
 * viewers, they are pending visitor reads dispatched as a guest with no
 * translator standing, and an unenrolled translator still meets the
 * generic course branch there (see the assertions at the end). The generic course
 * branch instead refused an unenrolled translator on an enrollment course
 * with a 404, so the reviewed tuples carry the course_management scope
 * and the kernel allows exactly when the callback authorised the request.
 * Manager-only callbacks (check_edit_permission) are not listed here.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable WordPress.WP.AlternativeFunctions -- This standalone fixture has no WordPress filesystem or JSON wrappers.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$root              = dirname( __DIR__ );
$inventory_path    = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$cache_matrix_path = $root . '/wp-content/plugins/iarf-network/config/cache-classification-matrix.json';
$security_path     = $root . '/wp-content/plugins/iarf-network/inc/security/';
foreach (
	array(
		'class-policy-action.php',
		'class-access-context.php',
		'class-resource-reference.php',
		'class-policy-decision.php',
		'class-policy-kernel.php',
		'class-service-authentication-context.php',
		'class-policy-repository.php',
		'class-route-policy-inventory.php',
		'class-cache-classification-matrix.php',
	) as $file
) {
	require_once $security_path . $file;
}

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};
$assert_same     = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};
$find            = static function ( array $routes, array $identity ): ?array {
	foreach ( $routes as $entry ) {
		if (
			( $entry['namespace'] ?? null ) === $identity['namespace']
			&& ( $entry['methods'] ?? null ) === $identity['methods']
			&& ( $entry['path'] ?? null ) === $identity['path']
			&& ( $entry['callback'] ?? null ) === $identity['callback']
			&& ( $entry['permission_callback'] ?? null ) === $identity['permission_callback']
		) {
			return $entry;
		}
	}
	return null;
};

$temp_dir = sys_get_temp_dir() . '/lms-course-translation-policy-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $temp_dir, 0700 ) ) {
	fwrite( STDERR, "FAIL: Could not create isolated synthetic route export directory.\n" );
	exit( 1 );
}

$run_builder = static function ( array $routes ) use ( $root, $temp_dir ): array {
	$runtime_path = $temp_dir . '/runtime-' . bin2hex( random_bytes( 6 ) ) . '.json';
	if ( file_put_contents( $runtime_path, json_encode( array( 'routes' => $routes ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ) === false ) {
		throw new RuntimeException( 'Could not write the synthetic route export.' );
	}
	$output = array();
	$status = 1;
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute the fixed local builder against this owned synthetic export.
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $runtime_path ) . ' 2>&1', $output, $status );
	if ( ! unlink( $runtime_path ) ) {
		throw new RuntimeException( 'Owned route export cleanup failed.' );
	}
	$stdout  = implode( PHP_EOL, $output );
	$decoded = json_decode( $stdout, true );
	if ( 0 !== $status || ! is_array( $decoded ) ) {
		throw new RuntimeException( 'Synthetic route builder failed: ' . $stdout ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Captured synthetic CLI diagnostic only.
	}
	return $decoded;
};

// A request as WordPress hands it to the enforcer: get_param() reads the merged bag.
$request = static fn( array $body ) => new class( $body ) {
	/**
	 * Merged parameters.
	 *
	 * @var array<string,mixed>
	 */
	private array $body;

	/**
	 * Keep the parameters.
	 *
	 * @param array<string,mixed> $body Parameters.
	 */
	public function __construct( array $body ) {
		$this->body = $body;
	}

	/**
	 * Read one parameter.
	 *
	 * @param string $name Parameter name.
	 * @return mixed
	 */
	public function get_param( string $name ) {
		return $this->body[ $name ] ?? null;
	}
};

// The exact registrations as the runtime exporter reports them. The args
// are taken from the committed rows at runtime, so a schema change in a
// committed row is carried into the fixture instead of being restated here.
$identities = array(
	'workspace_get'        => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'GET' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)',
		'callback'            => 'IARF_LMS_API_Controller::get_translation_workspace',
		'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission',
	),
	'workspace_drafts'     => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'PATCH' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)/drafts',
		'callback'            => 'IARF_LMS_API_Controller::save_translation_drafts',
		'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission',
	),
	'workspace_transition' => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'POST' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)/transition',
		'callback'            => 'IARF_LMS_API_Controller::transition_translation_batch',
		'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission',
	),
	'subtitle_get'         => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'GET' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)',
		'callback'            => 'IARF_LMS_API_Controller::get_subtitle_workspace',
		'permission_callback' => 'IARF_LMS_API_Controller::check_subtitle_workspace_permission',
	),
	'subtitle_save'        => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'PUT' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)',
		'callback'            => 'IARF_LMS_API_Controller::save_subtitle_workspace',
		'permission_callback' => 'IARF_LMS_API_Controller::check_subtitle_workspace_write_permission',
	),
	'subtitle_apply'       => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'POST' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)/apply',
		'callback'            => 'IARF_LMS_API_Controller::apply_subtitle_workspace',
		'permission_callback' => 'IARF_LMS_API_Controller::check_subtitle_workspace_write_permission',
	),
	'localization_save'    => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'PATCH', 'POST', 'PUT' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/localizations/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)',
		'callback'            => 'IARF_LMS_API_Controller::save_localization',
		'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission',
	),
	'localization_move'    => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'POST' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/localizations/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)/transition',
		'callback'            => 'IARF_LMS_API_Controller::transition_localization',
		'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission',
	),
	'source_subtitles'     => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'POST' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/source-subtitle-revision',
		'callback'            => 'IARF_LMS_API_Controller::replace_source_subtitle_revision',
		'permission_callback' => 'IARF_LMS_API_Controller::check_source_subtitle_revision_permission',
	),
	'page_list'            => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'GET' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations',
		'callback'            => 'IARF_LMS_Page_Translation_Controller::list_translations',
		'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission',
	),
	'page_get'             => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'GET' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)',
		'callback'            => 'IARF_LMS_Page_Translation_Controller::get_translation',
		'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission',
	),
	'page_save'            => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'PUT' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)',
		'callback'            => 'IARF_LMS_Page_Translation_Controller::save_translation',
		'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission',
	),
	'page_status'          => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'POST' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)/status',
		'callback'            => 'IARF_LMS_Page_Translation_Controller::set_status',
		'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission',
	),
	'page_delete'          => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'DELETE' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)',
		'callback'            => 'IARF_LMS_Page_Translation_Controller::delete_translation',
		'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission',
	),
	'structure_list'       => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'GET' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/structure/translations',
		'callback'            => 'IARF_LMS_Structure_Controller::list_translations',
		'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission',
	),
	'structure_save'       => array(
		'namespace'           => 'iarf-lms/v1',
		'methods'             => array( 'PUT' ),
		'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/structure/translations/(?P<language>[A-Za-z0-9-]+)',
		'callback'            => 'IARF_LMS_Structure_Controller::save_translations',
		'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission',
	),
);

$course_id    = 73;
$translator   = 201;
$manager      = 100;
$outsider     = 202;
// An enrollment course: content is visible only inside a relationship,
// and none of these users is enrolled. The manager is its instructor.
$repository = static fn( int $user_id, bool $is_manager = false ) => new IARF_Policy_Repository(
	array(
		'current_user_id' => static fn() => $user_id,
		'account_state'   => static fn() => 'approved',
		'capabilities'    => static fn() => array(),
		'course'          => static fn( int $id, int $user ) => array(
			'exists'             => true,
			'content_visibility' => 'relationship',
			'overview_visibility' => 'relationship',
			'student'            => false,
			'instructor'         => $is_manager && $user === $manager,
			'enrollable'         => false,
			'draft_preview'      => false,
		),
	)
);

$failure = null;
try {
	$inventory_document = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
	$inventory          = IARF_Route_Policy_Inventory::from_file( $inventory_path );
	$assert_same( array(), $inventory->validate(), 'The full committed inventory must pass validation.' );
	$assert_same( array(), IARF_Cache_Classification_Matrix::from_file( $cache_matrix_path )->validate_inventory( $inventory ), 'The cache matrix must cover the full committed inventory.' );

	$routes = array();
	foreach ( $identities as $name => $identity ) {
		$committed = $find( $inventory_document['routes'] ?? array(), $identity );
		$assert( is_array( $committed ), "The committed inventory must carry the exact {$name} registration." );
		$assert_same( 'course_management', $committed['resource']['scope'] ?? null, "The {$name} row must carry the deferring course_management scope." );
		$assert_same( 'course', $committed['resource']['type'] ?? null, "The {$name} row must keep its course resource." );
		$routes[ $name ] = array_replace( $identity, array( 'args' => $committed['schema']['request'] ?? array() ) );
	}

	$generated = $run_builder( array_values( $routes ) );
	foreach ( $routes as $name => $route ) {
		$generated_entry = $find( $generated['routes'] ?? array(), $route );
		$assert( is_array( $generated_entry ), "The builder must emit the exact {$name} registration." );
		$assert_same(
			$find( $inventory_document['routes'] ?? array(), $route ),
			$generated_entry,
			"The committed {$name} row must equal the builder output, so regeneration cannot drop its deferring scope."
		);
	}

	// A registration that differs in handler, permission callback or path
	// is not the reviewed route and must not inherit the deferral. In
	// particular a manager-only callback must never inherit it.
	$near_misses = array(
		'callback'   => array_replace( $routes['workspace_get'], array( 'callback' => $routes['workspace_get']['callback'] . '_changed' ) ),
		'permission' => array_replace( $routes['workspace_get'], array( 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission' ) ),
		'path'       => array_replace( $routes['workspace_get'], array( 'path' => $routes['workspace_get']['path'] . '/near-miss' ) ),
		'method'     => array_replace( $routes['workspace_drafts'], array( 'methods' => array( 'POST' ) ) ),
	);
	foreach ( $near_misses as $part => $near_miss ) {
		$near_entry = $find( $run_builder( array( $near_miss ) )['routes'] ?? array(), $near_miss );
		$assert( is_array( $near_entry ), "The {$part} near-miss must still reach the builder." );
		$assert( ( $near_entry['resource']['scope'] ?? null ) !== 'course_management', "A {$part} near-miss inherited the deferring scope." );
	}

	$kernel = new IARF_Policy_Kernel();
	$body   = array(
		'id'           => $course_id,
		'language'     => 'pl',
		'entity_type'  => 'course',
		'entity_id'    => $course_id,
		'page_id'      => 11,
		'target_language' => 'pl',
	);
	$decide = static function ( array $entry, IARF_Policy_Repository $policy_repository, ?bool $callback_authorized = null ) use ( $kernel, $request, $body ): IARF_Policy_Decision {
		[ $actor, $resource ] = $policy_repository->resolve( $request( $body ), $entry );
		if ( null !== $callback_authorized ) {
			$resource = $resource->with_attribute( 'permission_callback_authorized', $callback_authorized );
		}
		return $kernel->decide( $actor, $resource, (string) $entry['action'] );
	};

	foreach ( $identities as $name => $identity ) {
		$entry = $find( $inventory_document['routes'] ?? array(), $identity );
		$decision = $decide( $entry, $repository( $translator ) );
		$assert( $decision->is_allowed(), "An unenrolled translator whose callback authorised the request must be allowed on {$name}." );
		$assert_same( 'course_management_permission', $decision->reason(), "The {$name} allowance must come from its own permission callback." );

		$refused = $decide( $entry, $repository( $translator ), false );
		$assert( ! $refused->is_allowed(), "The same request with the callback not authorised must be refused on {$name}." );

		$outsider_refused = $decide( $entry, $repository( $outsider ), false );
		$assert( ! $outsider_refused->is_allowed(), "A member with no translation standing must be refused on {$name} when the callback refuses them." );
	}

	foreach ( array( 'workspace_get', 'workspace_drafts' ) as $name ) {
		$entry = $find( $inventory_document['routes'] ?? array(), $identities[ $name ] );

		$manager_decision = $decide( $entry, $repository( $manager, true ) );
		$assert( $manager_decision->is_allowed(), "A course manager must still be allowed on {$name}." );

		// The generic classifications really were refusals for the same
		// unenrolled translator: without the deferring scope the course
		// branch checks visibility or instructor standing instead.
		$generic = $entry;
		$generic['resource']['scope'] = '';
		$generic_decision = $decide( $generic, $repository( $translator ) );
		$assert( ! $generic_decision->is_allowed(), "Without the deferring scope the generic course branch must refuse the unenrolled translator on {$name}." );
	}

	// The published course reads stay on the generic course branch: they
	// are pending visitor reads, dispatched as a guest with no translator
	// standing, and their callbacks admit published-overview or content
	// viewers. Deferring them would break that visitor-read boundary.
	$published_reads = array(
		array(
			'namespace'           => 'iarf-lms/v1',
			'methods'             => array( 'GET' ),
			'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/languages',
			'callback'            => 'IARF_LMS_API_Controller::get_course_languages',
			'permission_callback' => 'IARF_LMS_API_Controller::check_localization_read_permission',
		),
		array(
			'namespace'           => 'iarf-lms/v1',
			'methods'             => array( 'GET' ),
			'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/localizations',
			'callback'            => 'IARF_LMS_API_Controller::get_localizations',
			'permission_callback' => 'IARF_LMS_API_Controller::check_localization_read_permission',
		),
		array(
			'namespace'           => 'iarf-lms/v1',
			'methods'             => array( 'GET' ),
			'path'                => '/iarf-lms/v1/courses/(?P<id>\\d+)/media-tracks',
			'callback'            => 'IARF_LMS_API_Controller::get_media_tracks',
			'permission_callback' => 'IARF_LMS_API_Controller::check_media_read_permission',
		),
	);
	foreach ( $published_reads as $published_identity ) {
		$committed = $find( $inventory_document['routes'] ?? array(), $published_identity );
		$assert( is_array( $committed ), 'The committed inventory must carry each published course read.' );
		$assert_same( '', $committed['resource']['scope'] ?? null, "{$published_identity['path']} must stay on the generic course branch." );
		$fixture = array_replace( $published_identity, array( 'args' => $committed['schema']['request'] ?? array() ) );
		$generated_entry = $find( $run_builder( array( $fixture ) )['routes'] ?? array(), $published_identity );
		$assert( is_array( $generated_entry ), 'The builder must emit each published course read.' );
		$assert_same( '', $generated_entry['resource']['scope'] ?? null, "{$published_identity['path']} must not gain the deferring scope on regeneration." );
	}
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( glob( $temp_dir . '/*' ) ?: array() as $temporary_file ) {
		unlink( $temporary_file );
	}
	rmdir( $temp_dir );
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL LMS course translation route policy: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}

echo "PASS LMS course translation route policy ({$assertion_count} assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI-only assertion receipt.
