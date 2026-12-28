<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['iarf_lms_gateway_options'] = [];
$GLOBALS['iarf_lms_gateway_update_calls'] = 0;
$GLOBALS['iarf_lms_gateway_current_user'] = 0;

function absint( $value ): int { return abs( (int) $value ); }
function get_current_user_id(): int { return (int) $GLOBALS['iarf_lms_gateway_current_user']; }
function get_option( string $name, $default = false ) { return $GLOBALS['iarf_lms_gateway_options'][ $name ] ?? $default; }
function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['iarf_lms_gateway_update_calls']++;
    $GLOBALS['iarf_lms_gateway_options'][ $name ] = $value;
    return true;
}

final class IARF_LMS_DB_Installer {
    public static function db_version() { return '1.13.5'; }
    public static function translation_access_column_ready( $table, $column ) { return false; }
}

final class IARF_LMS_Localization_Service {
    public static function normalize_language( $language ) { return strtolower( str_replace( '_', '-', trim( (string) $language ) ) ); }
}

final class LMS_Library_Gateway_Test_DB {
    public string $prefix = 'wp_';
    public array $tables = [];
    public array $translator_assignments = [];
    public int $read_calls = 0;
    public int $write_calls = 0;
    public array $course_languages = [];
    public array $grants = [];
	/**
	 * Synthetic state controlled by the CLI fixture.
	 *
	 * @var string Synthetic read diagnostic.
	 */
	public string $last_error = '';

    public function prepare( $query, ...$args ) {
        foreach ( $args as $argument ) {
            $replacement = is_int( $argument ) ? (string) $argument : "'" . addslashes( (string) $argument ) . "'";
            $query = preg_replace( '/%[ds]/', $replacement, $query, 1 );
        }
        return $query;
    }

    public function get_var( $query ) {
        $this->read_calls++;
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $match ) ) {
            return ! empty( $this->tables[ $match[1] ] ) ? $match[1] : null;
        }
        if ( false !== strpos( $query, 'translator_user_id' ) ) {
            preg_match( '/course_id = (\d+) AND translator_user_id = (\d+)/', $query, $match );
            return ! empty( $this->translator_assignments[ (int) ( $match[1] ?? 0 ) ][ (int) ( $match[2] ?? 0 ) ] ) ? 1 : 0;
        }
        return null;
    }

    public function get_col( $query ) {
        if ( preg_match( '/SELECT language_code FROM \S+iarf_lms_course_languages WHERE course_id = (\d+)/', $query, $match ) ) {
            $languages = [];
            foreach ( $this->course_languages as $row ) {
                if ( (int) $row['course_id'] === (int) $match[1] ) {
                    $languages[] = $row['language_code'];
                }
            }
            return $languages;
        }
        if ( preg_match( "/g\.course_id = (\d+) AND g\.language_code = '([^']*)' AND g\.user_id = (\d+)/", $query, $match ) ) {
            $capabilities = [];
            foreach ( $this->grants as $grant ) {
                if ( (int) $grant['course_id'] === (int) $match[1] && $grant['language_code'] === $match[2] && (int) $grant['user_id'] === (int) $match[3] && $this->has_language( (int) $match[1], $match[2] ) ) {
                    $capabilities[] = $grant['capabilities_json'];
                }
            }
            return $capabilities;
        }
        return [];
    }

    public function get_row( $query, $output = null ) {
        if ( preg_match( "/translator_user_id,reviewer_user_id FROM \S+ WHERE course_id = (\d+) AND language_code = '([^']*)'/", $query, $match ) ) {
            foreach ( $this->course_languages as $row ) {
                if ( (int) $row['course_id'] === (int) $match[1] && $row['language_code'] === $match[2] ) {
                    return [ 'translator_user_id' => $row['translator_user_id'], 'reviewer_user_id' => $row['reviewer_user_id'] ];
                }
            }
        }
        return null;
    }

    private function has_language( int $course_id, string $language ): bool {
        foreach ( $this->course_languages as $row ) {
            if ( (int) $row['course_id'] === $course_id && $row['language_code'] === $language ) {
                return true;
            }
        }
        return false;
    }
}

final class IARF_LMS_Access_Policy {
    public static array $managers = [];
    public static int $course_calls = 0;
    public static bool $throw_on_course = false;
    public static bool $overview_allowed = true;
    public static bool $content_allowed = true;
    public static ?object $last_overview_course = null;
    public static ?object $last_content_course = null;
	/**
	 * Synthetic state controlled by the CLI fixture.
	 *
	 * @var int Last explicit content principal.
	 */
	public static int $last_content_user = -1;
	/**
	 * Synthetic state controlled by the CLI fixture.
	 *
	 * @var bool Synthetic policy fault.
	 */
	public static bool $throw_on_content = false;

    public static function can_manage( $course, $user_id ) {
        return in_array( (int) $user_id, self::$managers, true );
    }

    public static function course( $course_id ) {
        self::$course_calls++;
        if ( self::$throw_on_course ) {
            throw new RuntimeException( 'course lookup failed' );
        }
        return $GLOBALS['iarf_lms_gateway_course'];
    }

    public static function can_view_overview( $course, $user_id ) {
        self::$last_overview_course = clone $course;
        return self::$overview_allowed;
    }

	/**
	 * Exercise or supply one isolated contract-fixture operation.
	 *
	 * @param mixed $course Synthetic fixture input.
	 * @param mixed $user_id Synthetic fixture input.
	 * @return mixed
	 * @throws RuntimeException When a synthetic contract fault is selected.
	 */
	public static function can_view_content( $course, $user_id ) {
		self::$last_content_user = (int) $user_id;
		if ( self::$throw_on_content ) {
			throw new RuntimeException( 'policy failure' );
		}
		self::$last_content_course = clone $course;
		return self::$content_allowed;
	}
}

final class IARF_LMS_Publication_Service {
    public static int $published_calls = 0;
    public static int $last_published_calls = 0;
    public static bool $throw_on_snapshot = false;
	/**
	 * Synthetic state controlled by the CLI fixture.
	 *
	 * @var bool Synthetic snapshot database fault.
	 */
	public static bool $error_on_snapshot = false;

	/**
	 * Exercise or supply one isolated contract-fixture operation.
	 *
	 * @param mixed $course_id Synthetic fixture input.
	 * @return mixed
	 * @throws RuntimeException When the synthetic read fault is selected.
	 */
	public function get_published_snapshot( $course_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The synthetic host signature deliberately accepts arguments whose values this fault double does not consume.
		++self::$published_calls;
		if ( self::$throw_on_snapshot ) {
			throw new RuntimeException( 'snapshot failed' );
		}
		if ( self::$error_on_snapshot ) {
			$GLOBALS['wpdb']->last_error = 'synthetic snapshot read failure';
		}
		return $GLOBALS['iarf_lms_gateway_published_snapshot'];
	}

    public function get_last_published_snapshot( $course_id ) {
        self::$last_published_calls++;
        if ( self::$throw_on_snapshot ) {
            throw new RuntimeException( 'retained snapshot failed' );
        }
        return $GLOBALS['iarf_lms_gateway_last_published_snapshot'];
    }
}

final class IARF_LMS_Permalink_Service {
    public static int $url_calls = 0;
    public static bool $throw_on_url = false;

    public static function course_url( $course ) {
        self::$url_calls++;
        if ( self::$throw_on_url ) {
            throw new RuntimeException( 'permalink failed' );
        }
        return $GLOBALS['iarf_lms_gateway_url'];
    }
}

function assert_lms_library_gateway( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS library gateway test failed: {$message}\n" );
        exit( 1 );
    }
}

function reset_lms_library_gateway(): void {
    if ( class_exists( 'IARF_LMS_Library_Gateway', false ) ) {
        $property = ( new ReflectionClass( IARF_LMS_Library_Gateway::class ) )->getProperty( 'readiness_cache' );
        $property->setAccessible( true );
        $property->setValue( null, null );
    }

    $GLOBALS['iarf_lms_gateway_options'] = [
        'iarf_lms_db_version' => '1.13.5',
        'iarf_lms_localization_migration_pending' => '0',
        'iarf_lms_state_migration_pending' => '0',
        'iarf_lms_learning_migration_pending' => '0',
    ];
    $GLOBALS['iarf_lms_gateway_update_calls'] = 0;
    $GLOBALS['iarf_lms_gateway_current_user'] = 0;
    $GLOBALS['wpdb'] = new LMS_Library_Gateway_Test_DB();
    foreach ( [ 'iarf_lms_courses', 'iarf_lms_course_revisions', 'iarf_lms_enrollment', 'iarf_lms_course_languages', 'iarf_lms_course_staff', 'iarf_lms_translation_invites', 'iarf_lms_translation_grants' ] as $table ) {
        $GLOBALS['wpdb']->tables[ 'wp_' . $table ] = true;
    }
    $GLOBALS['iarf_lms_gateway_course'] = (object) [
        'id' => 41,
        'status' => 'published',
        'published_revision_id' => 501,
        'access_mode' => 'members',
        'slug' => 'current-course',
    ];
    $snapshot = [
        'course' => [
            'id' => 41,
            'status' => 'published',
            'access_mode' => 'public',
            'requires_enrollment' => 0,
            'slug' => 'published-course',
        ],
    ];
    $GLOBALS['iarf_lms_gateway_published_snapshot'] = $snapshot;
    $GLOBALS['iarf_lms_gateway_last_published_snapshot'] = $snapshot;
    $GLOBALS['iarf_lms_gateway_url'] = 'https://example.test/network/courses/current-course/';

    IARF_LMS_Access_Policy::$managers = [];
    if ( class_exists( 'IARF_LMS_Translation_Access', false ) ) {
        IARF_LMS_Translation_Access::reset_cache();
    }
    IARF_LMS_Access_Policy::$course_calls = 0;
    IARF_LMS_Access_Policy::$throw_on_course = false;
    IARF_LMS_Access_Policy::$overview_allowed = true;
    IARF_LMS_Access_Policy::$content_allowed = true;
    IARF_LMS_Access_Policy::$last_overview_course = null;
    IARF_LMS_Access_Policy::$last_content_course = null;
	IARF_LMS_Access_Policy::$last_content_user          = -1;
	IARF_LMS_Access_Policy::$throw_on_content           = false;
    IARF_LMS_Publication_Service::$published_calls = 0;
    IARF_LMS_Publication_Service::$last_published_calls = 0;
    IARF_LMS_Publication_Service::$throw_on_snapshot = false;
	IARF_LMS_Publication_Service::$error_on_snapshot    = false;
    IARF_LMS_Permalink_Service::$url_calls = 0;
    IARF_LMS_Permalink_Service::$throw_on_url = false;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-gateway.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-invitation-service.php';

$reflection = new ReflectionClass( IARF_LMS_Library_Gateway::class );
assert_lms_library_gateway( $reflection->isFinal(), 'gateway must remain final' );
assert_lms_library_gateway( 1 === IARF_LMS_Library_Gateway::CONTRACT_VERSION, 'gateway contract version changed' );
foreach ( [ 'contract_version', 'readiness', 'authorize_projection', 'canonical_url' ] as $method_name ) {
    $method = $reflection->getMethod( $method_name );
    assert_lms_library_gateway( $method->isPublic() && $method->isStatic(), "{$method_name} must remain public and static" );
}
assert_lms_library_gateway( 1 === IARF_LMS_Library_Gateway::contract_version(), 'contract version method is unstable' );

reset_lms_library_gateway();
$readiness = IARF_LMS_Library_Gateway::readiness();
assert_lms_library_gateway( $readiness === [
    'ready' => true,
    'status' => 'ready',
    'reason' => 'ready',
    'installed_db_version' => '1.13.5',
    'required_db_version' => '1.13.5',
    'contract_version' => 1,
], 'ready status must be stable and complete' );
assert_lms_library_gateway( 0 === $GLOBALS['iarf_lms_gateway_update_calls'] && 0 === $GLOBALS['wpdb']->write_calls, 'readiness must not mutate options or schema' );
$read_calls = $GLOBALS['wpdb']->read_calls;
assert_lms_library_gateway( $readiness === IARF_LMS_Library_Gateway::readiness() && $read_calls === $GLOBALS['wpdb']->read_calls, 'readiness must be request-local and avoid repeated schema probes' );

reset_lms_library_gateway();
$GLOBALS['wpdb'] = new stdClass();
$degraded = IARF_LMS_Library_Gateway::readiness();
assert_lms_library_gateway( false === $degraded['ready'] && 'degraded' === $degraded['status'] && 'database_unavailable' === $degraded['reason'], 'an unavailable database client must remain distinguishable from a migration state' );

reset_lms_library_gateway();
IARF_LMS_Access_Policy::$overview_allowed = true;
IARF_LMS_Access_Policy::$content_allowed = false;
$overview = IARF_LMS_Library_Gateway::authorize_projection( 41, 'overview', 7 );
$content = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 7 );
assert_lms_library_gateway( 'allow' === $overview['decision'] && 'deny' === $content['decision'], 'overview and content authority must remain distinct' );
assert_lms_library_gateway( 'public' === IARF_LMS_Access_Policy::$last_overview_course->access_mode, 'overview must use immutable snapshot access data' );
assert_lms_library_gateway( 41 === IARF_LMS_Access_Policy::$last_overview_course->id && 'published' === IARF_LMS_Access_Policy::$last_overview_course->status, 'snapshot authority must retain current course identity and lifecycle' );

reset_lms_library_gateway();
$GLOBALS['iarf_lms_gateway_options']['iarf_lms_state_migration_pending'] = '1';
$migration_blocked = IARF_LMS_Library_Gateway::authorize_projection( 41, 'overview', 7 );
assert_lms_library_gateway( 'unavailable' === $migration_blocked['decision'] && 'migration_pending' === $migration_blocked['reason'], 'migration readiness must fail closed' );
assert_lms_library_gateway( 0 === IARF_LMS_Access_Policy::$course_calls && 0 === IARF_LMS_Publication_Service::$published_calls, 'migration gating must precede authorization calls' );

reset_lms_library_gateway();
unset( $GLOBALS['wpdb']->tables['wp_iarf_lms_course_revisions'] );
$schema_blocked = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 7 );
assert_lms_library_gateway( 'unavailable' === $schema_blocked['decision'] && 'schema_unready' === $schema_blocked['reason'], 'missing schema must fail closed' );
assert_lms_library_gateway( 0 === IARF_LMS_Access_Policy::$course_calls && 0 === IARF_LMS_Publication_Service::$published_calls, 'schema gating must precede authorization calls' );

reset_lms_library_gateway();
$GLOBALS['iarf_lms_gateway_published_snapshot'] = null;
$missing_snapshot = IARF_LMS_Library_Gateway::authorize_projection( 41, 'overview', 7 );
assert_lms_library_gateway( 'not_published' === $missing_snapshot['decision'] && 'published_snapshot_unavailable' === $missing_snapshot['reason'], 'missing snapshots must not fall back to mutable course data' );

reset_lms_library_gateway();
$GLOBALS['iarf_lms_gateway_published_snapshot'] = [ 'course' => [ 'id' => 41 ] ];
$malformed_snapshot = IARF_LMS_Library_Gateway::authorize_projection( 41, 'overview', 7 );
assert_lms_library_gateway( 'not_published' === $malformed_snapshot['decision'], 'malformed snapshots must not authorize a projection' );

reset_lms_library_gateway();
$GLOBALS['iarf_lms_gateway_course']->status = 'archived';
IARF_LMS_Access_Policy::$content_allowed = true;
$archived = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 7 );
assert_lms_library_gateway( 'allow' === $archived['decision'] && 1 === IARF_LMS_Publication_Service::$last_published_calls && 0 === IARF_LMS_Publication_Service::$published_calls, 'archived courses must use their retained last published snapshot' );
assert_lms_library_gateway( 'archived' === IARF_LMS_Access_Policy::$last_content_course->status, 'archived lifecycle must be retained while applying snapshot access data' );

reset_lms_library_gateway();
IARF_LMS_Access_Policy::$content_allowed = false;
$GLOBALS['wpdb']->course_languages[] = [ 'course_id' => 41, 'language_code' => 'pl', 'translator_user_id' => 73, 'reviewer_user_id' => 0 ];
$translator = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 73 );
assert_lms_library_gateway( 'allow' === $translator['decision'] && 'translator_assigned' === $translator['reason'], 'assigned translators must retain the LMS content bypass' );

reset_lms_library_gateway();
IARF_LMS_Access_Policy::$content_allowed = false;
$GLOBALS['wpdb']->course_languages[] = [ 'course_id' => 41, 'language_code' => 'pl', 'translator_user_id' => 73, 'reviewer_user_id' => 74 ];
$reviewer = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 74 );
assert_lms_library_gateway( 'allow' === $reviewer['decision'] && 'translator_assigned' === $reviewer['reason'], 'declared reviewers must keep the LMS content bypass on a published course' );

reset_lms_library_gateway();
IARF_LMS_Access_Policy::$content_allowed = false;
$GLOBALS['wpdb']->course_languages[] = [ 'course_id' => 41, 'language_code' => 'pl', 'translator_user_id' => 0, 'reviewer_user_id' => 0 ];
$GLOBALS['wpdb']->grants[] = [ 'course_id' => 41, 'language_code' => 'pl', 'user_id' => 75, 'capabilities_json' => '["target_translation"]' ];
$invitee = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 75 );
assert_lms_library_gateway( 'allow' === $invitee['decision'] && 'translator_assigned' === $invitee['reason'], 'an invited translator must keep the LMS content bypass on a published course' );

reset_lms_library_gateway();
IARF_LMS_Access_Policy::$content_allowed = false;
$GLOBALS['wpdb']->course_languages[] = [ 'course_id' => 41, 'language_code' => 'pl', 'translator_user_id' => 0, 'reviewer_user_id' => 0 ];
$GLOBALS['wpdb']->grants[] = [ 'course_id' => 41, 'language_code' => 'de', 'user_id' => 76, 'capabilities_json' => '["target_translation"]' ];
$wrong_language = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 76 );
assert_lms_library_gateway( 'deny' === $wrong_language['decision'] && 'policy_denied' === $wrong_language['reason'], 'an invitation to a language the course does not teach opens nothing' );

reset_lms_library_gateway();
IARF_LMS_Access_Policy::$content_allowed = false;
IARF_LMS_Access_Policy::$managers = [ 77 ];
$GLOBALS['wpdb']->course_languages[] = [ 'course_id' => 41, 'language_code' => 'pl', 'translator_user_id' => 73, 'reviewer_user_id' => 74 ];
$manager = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 77 );
assert_lms_library_gateway( 'deny' === $manager['decision'] && 'policy_denied' === $manager['reason'], 'a course manager gets no bypass from the working-reader rule' );

reset_lms_library_gateway();
IARF_LMS_Access_Policy::$content_allowed = false;
$GLOBALS['wpdb']->course_languages[] = [ 'course_id' => 41, 'language_code' => 'pl', 'translator_user_id' => 73, 'reviewer_user_id' => 74 ];
$outsider = IARF_LMS_Library_Gateway::authorize_projection( 41, 'content', 99 );
assert_lms_library_gateway( 'deny' === $outsider['decision'] && 'policy_denied' === $outsider['reason'], 'an outsider gets no bypass from the working-reader rule' );

reset_lms_library_gateway();
$canonical = IARF_LMS_Library_Gateway::canonical_url( 41, 7 );
assert_lms_library_gateway( 'allow' === $canonical['decision'] && 'https://example.test/network/courses/current-course/' === $canonical['url'], 'canonical URL requires overview authority and the permalink service' );
IARF_LMS_Access_Policy::$overview_allowed = false;
$denied_url = IARF_LMS_Library_Gateway::canonical_url( 41, 7 );
assert_lms_library_gateway( 'deny' === $denied_url['decision'] && '' === $denied_url['url'] && 1 === IARF_LMS_Permalink_Service::$url_calls, 'denied overview authority must not fabricate a canonical URL' );

reset_lms_library_gateway();
IARF_LMS_Access_Policy::$throw_on_course = true;
$unavailable = IARF_LMS_Library_Gateway::authorize_projection( 41, 'overview', 7 );
assert_lms_library_gateway( $unavailable === [
    'decision' => 'unavailable',
    'reason' => 'authorization_failed',
    'course_id' => 41,
    'published_revision_id' => 0,
], 'throwables must become stable unavailable decisions' );


/** Reset a canonical snapshot without introducing entity media aliases. */
function reset_published_media(): void {
	reset_lms_library_gateway();
	$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'] = array(
		array(
			'course_id'        => 41,
			'readiness_status' => 'ready',
			'sources'          => array(
				array(
					'library_version_id' => 88,
					'readiness_status'   => 'ready',
				),
			),
		),
	);
}
/**
 * Exercise or supply one isolated contract-fixture operation.
 *
 * @param string $decision Synthetic fixture input.
 * @param string $reason Synthetic fixture input.
 * @param int    $user Synthetic fixture input.
 * @return mixed
 * @throws RuntimeException When a synthetic contract fault is selected.
 */
function assert_published_media( string $decision, string $reason, int $user = 0 ): void {
	$result = IARF_LMS_Library_Gateway::authorize_published_media_read( 41, 88, $user );
	assert_lms_library_gateway(
		$result === array( // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- This exact-envelope fixture compares two read-only expressions.
			'decision'           => $decision,
			'reason'             => $reason,
			'course_id'          => 41,
			'library_version_id' => 88,
			'contract_version'   => 1,
		),
		"published media {$reason} exact envelope"
	);
	assert_lms_library_gateway( 0 === $GLOBALS['wpdb']->write_calls && 0 === $GLOBALS['iarf_lms_gateway_update_calls'], 'published version authority writes nothing' );
	assert_lms_library_gateway( 0 === IARF_LMS_Publication_Service::$last_published_calls, 'media never uses retained archived publication' );
}
reset_published_media();
assert_published_media( 'allow', 'published_content_allowed' );
assert_lms_library_gateway( 0 === IARF_LMS_Access_Policy::$last_content_user && 1 === IARF_LMS_Publication_Service::$published_calls, 'public anonymous principal and one snapshot read' );
foreach ( array( 7, 73 ) as $principal ) {
	reset_published_media();
	assert_published_media( 'allow', 'published_content_allowed', $principal );
	assert_lms_library_gateway( $principal === IARF_LMS_Access_Policy::$last_content_user, 'content policy receives exact explicit principal' ); // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Exact fixture assertion keeps actual and expected expressions together; neither operand mutates state.
}
reset_published_media();
$GLOBALS['iarf_lms_gateway_published_snapshot']['course']['access_mode'] = 'enrollment';
IARF_LMS_Access_Policy::$content_allowed                                 = false;
$GLOBALS['wpdb']->translator_assignments[41][73]                         = true;
assert_published_media( 'deny', 'policy_denied', 73 );
assert_lms_library_gateway( 5 === $GLOBALS['wpdb']->read_calls, 'media never probes translator assignments or working tables' );
foreach ( array( 'archived', 'draft' ) as $status ) { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only the standalone fixture process uses this synthetic state; no live WordPress runtime is loaded.
	reset_published_media();
	$GLOBALS['iarf_lms_gateway_course']->status = $status;
	assert_published_media( 'deny', 'lifecycle_not_published' );
	assert_lms_library_gateway( 0 === IARF_LMS_Publication_Service::$published_calls, 'nonpublished media never reads a snapshot' );
}
$media_mutations = array(
	'course_not_found'           => static function () {
		$GLOBALS['iarf_lms_gateway_course']->id = 42; },
	'published_revision_missing' => static function () {
		$GLOBALS['iarf_lms_gateway_course']->published_revision_id = 0; },
	'published_source_not_found' => static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][0]['course_id'] = 42; },
	'published_source_unready'   => static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][0]['sources'][0]['readiness_status'] = 'processing'; },
);
foreach ( $media_mutations as $reason => $mutate ) {
	reset_published_media();
	$mutate();
	assert_published_media( 'deny', $reason );
}
reset_published_media();
$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][0]['readiness_status'] = 'draft';
assert_published_media( 'deny', 'published_source_unready' );
reset_published_media();
$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][0]['sources'][0]['library_version_id'] = 89;
assert_published_media( 'deny', 'published_source_not_found' );
foreach ( array(
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['course']['id'] = 42; },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['course']['access_mode'] = 'unknown'; },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'] = 'malformed'; },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][0]['sources'] = 'malformed'; },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][] = 'malformed-after-ready'; },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][] = array(); },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][0]['sources'][] = array(); },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][0]['readiness_status'] = array(); },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['course']['id'] = 41.5; },
	static function () {
		$GLOBALS['iarf_lms_gateway_published_snapshot']['media_tracks'][0]['sources'][] = 'malformed-after-ready'; },
) as $mutate ) {
	reset_published_media();
	$mutate();
	assert_published_media( 'deny', 'published_snapshot_unavailable' );
}
foreach ( array( 'throw_on_snapshot', 'error_on_snapshot' ) as $fault ) {
	reset_published_media();
	IARF_LMS_Publication_Service::${$fault} = true;
	assert_published_media( 'unavailable', 'publication_read_failed' );
}
reset_published_media();
IARF_LMS_Access_Policy::$throw_on_content = true;
assert_published_media( 'unavailable', 'authorization_failed' );
reset_published_media();
$GLOBALS['iarf_lms_gateway_options']['iarf_lms_state_migration_pending'] = '1';
assert_published_media( 'unavailable', 'migration_pending' );
assert_lms_library_gateway( 0 === IARF_LMS_Access_Policy::$course_calls, 'unready media does not consult publication or policy' );
foreach ( array( array( 0, 88, 0 ), array( -41, 88, 0 ), array( 41, 88, -1 ), array( 41, 0, 0 ), array( 41, 88, array() ) ) as $args ) {
	reset_published_media();
	$result = IARF_LMS_Library_Gateway::authorize_published_media_read( ...$args );
	assert_lms_library_gateway( 'deny' === $result['decision'] && 'invalid_request' === $result['reason'], 'invalid published request is finite and cannot allow' );
}

echo "LMS library gateway test passed.\n";
