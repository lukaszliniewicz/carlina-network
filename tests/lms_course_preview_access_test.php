<?php

declare(strict_types=1);

// No site filter is registered in this harness, so each filter keeps its default value.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

// Read-only draft-preview grant contract. Behavioral coverage with an
// in-memory $wpdb fake: grant/expiry/revocation/cross-course isolation,
// unauthorized mutation, draft-vs-published projection wiring, child gates,
// manager-allowed vs viewer self-grant denied, no edit-cap leak, learner-safe
// redaction, and REST/inventory/MCP registration. No real data is touched.

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'ARRAY_N' ) ) define( 'ARRAY_N', 'ARRAY_N' );

class WP_Error {
    private string $code;
    private string $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

class WP_REST_Response {
    private $data;
    private array $headers = [];
    public function __construct( $data = null, $status = 200 ) { $this->data = $data; }
    public function header( $key, $value ) { $this->headers[$key] = $value; }
    public function get_headers() { return $this->headers; }
    public function get_data() { return $this->data; }
}

function assert_preview( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS draft-preview test failed: {$message}\n" );
        exit( 1 );
    }
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Translate a finite fixture message without external catalogs.
	 *
	 * @param string $text Message.
	 * @param string $domain Translation domain.
	 * @return string Message.
	 */
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}
}

if ( ! function_exists( 'absint' ) ) {
    function absint( $value ): int { return abs( (int) $value ); }
}
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
    function rest_ensure_response( $data ) {
        return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data );
    }
}
if ( ! function_exists( 'add_query_arg' ) ) {
    function add_query_arg( $key, $value = null, $url = '' ) {
        if ( is_array( $key ) ) {
            $pairs = $key;
            $url = (string) $value;
        } else {
            $pairs = [ (string) $key => $value ];
            $url = (string) $url;
        }
        $sep = strpos( $url, '?' ) === false ? '?' : '&';
        $parts = [];
        foreach ( $pairs as $pair_key => $pair_value ) {
            $parts[] = rawurlencode( (string) $pair_key ) . '=' . rawurlencode( (string) $pair_value );
        }
        return $url . $sep . implode( '&', $parts );
    }
}
if ( ! function_exists( 'get_user_meta' ) ) {
    function get_user_meta( $user_id, $key, $single = false ) {
        if ( 'iarf_approval_status' === $key && 504 === (int) $user_id ) return 'pending';
        return '';
    }
}
if ( ! function_exists( 'get_userdata' ) ) {
    function get_userdata( $user_id ) {
        $names = [ 501 => 'Mara Manager', 502 => 'Gus Grantee', 503 => 'Olive Outsider', 504 => 'Pam Pending' ];
        $user_id = (int) $user_id;
        if ( ! isset( $names[$user_id] ) ) return false;
        $user = new stdClass();
        $user->ID = $user_id;
        $user->display_name = $names[$user_id];
        return $user;
    }
}
if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability ): bool { return false; }
}
if ( ! function_exists( 'user_can' ) ) {
	/**
	 * Keep every named fixture account outside site administration.
	 *
	 * @param mixed  $user_id Explicit fixture principal.
	 * @param string $capability Requested capability.
	 * @return bool
	 */
	function user_can( $user_id, $capability ): bool {
		unset( $user_id, $capability );
		return false;
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
    function is_user_logged_in(): bool { return (int) ( $GLOBALS['test_current_user'] ?? 0 ) > 0; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id(): int { return (int) ( $GLOBALS['test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'do_action' ) ) {
    function do_action( $hook, ...$arguments ): void {}
}

if ( ! class_exists( 'IARF_LMS_Course_Staff_Repository' ) ) {
    class IARF_LMS_Course_Staff_Repository {
        /** Programmable staff rows keyed by "course:user"; empty by default. */
        public static array $rows = [];
        public static bool $available = false;
        public static function begin_read_scope() {}
        public static function end_read_scope() {}
        public function is_available(): bool { return self::$available; }
        public function get( $course_id, $user_id, $fresh = false, $lock = false ) {
            unset( $fresh, $lock );
            if ( ! self::$available ) return null;
            return self::$rows[ (int) $course_id . ':' . (int) $user_id ] ?? null;
        }
    }
}
if ( ! class_exists( 'IARF_LMS_Learning_Audit_Service' ) ) {
    class IARF_LMS_Learning_Audit_Service {
        public static array $events = [];
        public static function record( $event_type, $course_id, $target_type, $target_id, array $context = [], $reason = '', $before = null, $after = null, $actor_user_id = null ) {
            self::$events[] = [ 'event_type' => $event_type, 'course_id' => (int) $course_id, 'target_id' => (int) $target_id, 'actor' => (int) $actor_user_id ];
            return true;
        }
    }
}

if ( ! class_exists( 'Preview_Test_WPDB' ) ) {
    class Preview_Test_WPDB {
        public string $prefix = 'wp_';

		/**
		 * Last database operation error.
		 *
		 * @var string
		 */
		public string $last_error = '';

        public int $rows_affected = 0;
        public array $grants = [];
        public bool $tables_available = true;
        public array $courses = [];
        public array $syllabus_rows = [];
        public array $attachment_rows = [];
        public array $track_rows = [];
        public array $source_rows = [];
        public array $version_rows = [];

		/**
		 * Metadata batch reads.
		 *
		 * @var int
		 */
		public int $version_metadata_reads = 0;
		/**
		 * Inject a metadata SQL failure.
		 *
		 * @var bool
		 */
		public bool $fail_version_metadata = false;
		/**
		 * Inject malformed selected metadata.
		 *
		 * @var bool
		 */
		public bool $malform_version_metadata = false;

		/**
		 * Count working child and track reads.
		 *
		 * @var array<string, int>
		 */
		public array $download_reads = array(
			'syllabus'      => 0,
			'attachments'   => 0,
			'media_tracks'  => 0,
			'media_sources' => 0,
		);

		/**
		 * Course/user pairs assigned as translators.
		 *
		 * @var array<string, bool>
		 */
		public array $translator_assignments = array();
		public array $reviewer_assignments = array();

		/**
		 * Enrolments keyed by "course:user" with status and progress.
		 *
		 * @var array<string, array{status:string,progress:string}>
		 */
		public array $enrollments = array();

		/**
		 * Whether the next working track read fails.
		 *
		 * @var bool
		 */
		public bool $fail_media_track_read = false;

		/**
		 * Whether the next working track result is malformed.
		 *
		 * @var bool
		 */
		public bool $malform_media_track_result = false;

        public function prepare( $query, ...$args ) {
            if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
            $query = (string) $query;
            // Placeholders in order, %i (an identifier, as WordPress 6.2+) included.
            foreach ( $args as $value ) {
                if ( ! preg_match( '/%[dsi]/', $query, $placeholder, PREG_OFFSET_CAPTURE ) ) break;
                [ $token, $pos ] = $placeholder[0];
                $replacement     = '%d' === $token ? (string) (int) $value : ( '%i' === $token ? '`' . str_replace( '`', '``', (string) $value ) . '`' : "'" . addslashes( (string) $value ) . "'" );
                $query           = substr_replace( $query, $replacement, $pos, 2 );
            }
            return $query;
        }

        public function get_var( $query ) {
			$this->last_error = '';
            $query = (string) $query;
            if ( false !== stripos( $query, 'SHOW TABLES LIKE' ) ) {
                preg_match( "/'([^']+)'/", $query, $matches );
                $table = $matches[1] ?? '';
                if ( '' === $table ) return null;
                if ( ! $this->tables_available && str_ends_with( $table, 'iarf_lms_course_preview_grants' ) ) return null;
                return $table;
            }
			if ( false !== stripos( $query, 'iarf_lms_course_languages' ) && false !== stripos( $query, 'translator_user_id' ) ) {
				preg_match( '/course_id = (\d+)/', $query, $course_match );
				preg_match( '/translator_user_id = (\d+)/', $query, $user_match );
				$key = (int) ( $course_match[1] ?? 0 ) . ':' . (int) ( $user_match[1] ?? 0 );
				return ! empty( $this->translator_assignments[ $key ] ) ? 1 : 0;
			}
            if ( false !== stripos( $query, 'iarf_lms_enrollment' ) ) {
                if ( false !== stripos( $query, 'COUNT(*)' ) ) return '0';
                preg_match( '/course_id = (\d+)/', $query, $course_match );
                preg_match( '/user_id = (\d+)/', $query, $user_match );
                $key = (int) ( $course_match[1] ?? 0 ) . ':' . (int) ( $user_match[1] ?? 0 );
                if ( false !== stripos( $query, 'SELECT progress' ) ) return $this->enrollments[ $key ]['progress'] ?? '';
                return $this->enrollments[ $key ]['status'] ?? '';
            }
            if ( false !== stripos( $query, 'SELECT source_language FROM' ) ) return 'en';
            return null;
        }

        public function get_row( $query, $output = OBJECT ) {
			$this->last_error = '';
            $query = (string) $query;
			if ( false !== stripos( $query, 'iarf_lms_attachments' ) ) {
				++$this->download_reads['attachments'];
			}
			if ( false !== stripos( $query, 'iarf_lms_syllabus' ) ) {
				++$this->download_reads['syllabus'];
			}
            if ( preg_match( '/FROM\s+(\S*iarf_lms_courses)\s+WHERE id = (\d+)/i', $query, $matches ) ) {
                $id = (int) $matches[2];
                if ( ! isset( $this->courses[$id] ) ) return null;
                $row = $this->courses[$id];
                return 'ARRAY_A' === $output ? $row : (object) $row;
            }
            if ( false !== stripos( $query, 'iarf_lms_course_preview_grants' ) && false !== stripos( $query, 'revoked_at IS NULL' ) ) {
                preg_match_all( '/course_id = (\d+)/', $query, $course_matches );
                preg_match_all( '/user_id = (\d+)/', $query, $user_matches );
                $course_id = (int) end( $course_matches[1] );
                $user_id = (int) end( $user_matches[1] );
                $grant = $this->active_grant( $course_id, $user_id );
                if ( null === $grant ) return null;
                return 'ARRAY_A' === $output ? $grant : (object) $grant;
            }
            if ( false !== stripos( $query, 'iarf_lms_enrollment' ) ) {
                preg_match( '/course_id = (\d+)/', $query, $course_match );
                preg_match( '/user_id = (\d+)/', $query, $user_match );
                $key = (int) ( $course_match[1] ?? 0 ) . ':' . (int) ( $user_match[1] ?? 0 );
                $enrollment = $this->enrollments[ $key ] ?? null;
                if ( null === $enrollment ) return null;
                $row = array(
                    'course_id' => (int) ( $course_match[1] ?? 0 ),
                    'user_id'   => (int) ( $user_match[1] ?? 0 ),
                    'status'    => (string) ( $enrollment['status'] ?? '' ),
                    'progress'  => (string) ( $enrollment['progress'] ?? '[]' ),
                );
                return 'ARRAY_A' === $output ? $row : (object) $row;
            }
            if ( false !== stripos( $query, 'iarf_lms_course_languages' ) ) {
                // The translation-access service reads the direct assignment
                // row for one course language.
                preg_match( '/course_id = (\d+)/', $query, $course_match );
                preg_match( "/language_code = '([^']+)'/", $query, $language_match );
                $translator = 0;
                foreach ( array_keys( $this->translator_assignments ) as $assignment_key ) {
                    [ $assigned_course, $assigned_user ] = array_pad( explode( ':', (string) $assignment_key ), 2, '0' );
                    if ( (int) $assigned_course === (int) ( $course_match[1] ?? 0 ) && 'de' === ( $language_match[1] ?? '' ) ) $translator = (int) $assigned_user;
                }
                $reviewer = 0;
                foreach ( array_keys( $this->reviewer_assignments ) as $assignment_key ) {
                    [ $assigned_course, $assigned_user ] = array_pad( explode( ':', (string) $assignment_key ), 2, '0' );
                    if ( (int) $assigned_course === (int) ( $course_match[1] ?? 0 ) && 'de' === ( $language_match[1] ?? '' ) ) $reviewer = (int) $assigned_user;
                }
                $row = array( 'translator_user_id' => $translator, 'reviewer_user_id' => $reviewer );
                return 'ARRAY_A' === $output ? $row : (object) $row;
            }
            if ( false !== stripos( $query, 'iarf_lms_attachments' ) ) {
                foreach ( $this->attachment_rows as $row ) {
                    if ( (int) $row['id'] === $this->last_ids( $query, 'id' ) && (int) $row['course_id'] === $this->last_ids( $query, 'course_id' ) ) {
                        return 'ARRAY_A' === $output ? $row : (object) $row;
                    }
                }
                return null;
            }
			if ( false !== stripos( $query, 'iarf_lms_syllabus' ) ) {
                foreach ( $this->syllabus_rows as $row ) {
                    if ( (int) $row['id'] === $this->last_ids( $query, 'id' ) && (int) $row['course_id'] === $this->last_ids( $query, 'course_id' ) ) {
                        return 'ARRAY_A' === $output ? $row : (object) $row;
                    }
                }
                return null;
            }
            return null;
        }

        private function last_ids( $query, $column ) {
            preg_match_all( '/\s' . preg_quote( $column, '/' ) . ' = (\d+)/', (string) $query, $matches );
            $values = $matches[1] ?? [];
            return (int) end( $values );
        }

        public function get_results( $query, $output = OBJECT ) {
			$this->last_error = '';
            $query = (string) $query;
            if ( false !== stripos( $query, 'iarf_lms_course_preview_grants' ) && false !== stripos( $query, 'ORDER BY revoked_at' ) ) {
                preg_match( '/course_id = (\d+)/', $query, $matches );
                $course_id = (int) ( $matches[1] ?? 0 );
                $rows = [];
                foreach ( $this->grants as $grant ) {
                    if ( (int) $grant['course_id'] === $course_id ) $rows[] = $grant;
                }
                if ( 'ARRAY_A' === $output ) return $rows;
                return array_map( static function ( $row ) { return (object) $row; }, $rows );
            }
			if ( false !== stripos( $query, 'iarf_lms_media_tracks' ) ) {
				++$this->download_reads['media_tracks'];
				if ( $this->fail_media_track_read ) {
					$this->last_error = 'Simulated media-track query failure.';
					return null;
				}
				if ( $this->malform_media_track_result ) {
					return new stdClass();
				}
			}
			if ( false !== stripos( $query, 'iarf_lms_media_sources' ) ) {
				++$this->download_reads['media_sources'];
			}
            $convert = static function ( array $rows ) use ( $output ) {
                if ( 'ARRAY_A' === $output ) return array_values( $rows );
                return array_map( static function ( $row ) { return (object) $row; }, array_values( $rows ) );
            };
			if ( false !== stripos( $query, 'free_library_item_versions' ) ) {
				++$this->version_metadata_reads;
				if ( $this->fail_version_metadata ) {
					$this->last_error = 'Synthetic metadata query failure.';
					return null;
				}
				if ( $this->malform_version_metadata ) {
					return array( (object) array( 'id' => 'malformed' ) );
				}
				preg_match( '/WHERE id IN \(([^)]+)\)/', $query, $matches );
				$ids = array_map( 'intval', explode( ',', $matches[1] ?? '' ) );
				return $convert(
					array_values(
						array_filter(
							$this->version_rows,
							static function ( $version ) use ( $ids ) {
								return in_array( (int) $version['id'], $ids, true );
							}
						)
					)
				);
			}
            if ( false !== stripos( $query, 'iarf_lms_course_languages' ) ) {
                return $convert( [] );
            }
            if ( false !== stripos( $query, 'iarf_lms_localizations' ) ) {
                return $convert( [] );
            }
            if ( false !== stripos( $query, 'FROM wp_iarf_lms_courses c WHERE 1=1' ) ) {
                return $convert( array_values( $this->courses ) );
            }
            if ( false !== stripos( $query, 'SELECT course_id,status FROM wp_iarf_lms_enrollment' ) ) {
                preg_match( '/WHERE user_id = (\d+)/', $query, $user_match );
                $user_id = (int) ( $user_match[1] ?? 0 );
                $rows = array();
                foreach ( $this->enrollments as $key => $enrollment ) {
                    [ $enrolled_course, $enrolled_user ] = array_pad( explode( ':', (string) $key ), 2, '0' );
                    if ( (int) $enrolled_user === $user_id ) {
                        $rows[] = array( 'course_id' => (int) $enrolled_course, 'user_id' => $user_id, 'status' => (string) ( $enrollment['status'] ?? '' ) );
                    }
                }
                return $convert( $rows );
            }
            if ( false !== stripos( $query, 'INNER JOIN' ) && false !== stripos( $query, 'iarf_lms_media_sources' ) ) {
                $rows = [];
                foreach ( $this->source_rows as $source ) {
                    if ( 'ready' !== (string) ( $source['readiness_status'] ?? '' ) ) continue;
                    $track = $this->track_row( (int) ( $source['track_id'] ?? 0 ) );
                    if ( null === $track || 'ready' !== (string) ( $track['readiness_status'] ?? '' ) ) continue;
                    $rows[] = [
                        'id' => (int) $track['id'],
                        'entity_type' => (string) $track['entity_type'],
                        'entity_id' => (int) $track['entity_id'],
                        'role' => (string) $track['role'],
                        'dub_mode' => (string) ( $track['dub_mode'] ?? '' ),
                        'language_code' => (string) $track['language_code'],
                        'timeline_group' => (string) $track['timeline_group'],
                        'readiness_status' => 'ready',
                        'provider' => (string) $source['provider'],
                        'provider_ref' => (string) ( $source['provider_ref'] ?? '' ),
                        'is_default' => ! empty( $source['is_default'] ),
                    ];
                }
                return $convert( $rows );
            }
            if ( false !== stripos( $query, 'iarf_lms_media_tracks' ) ) {
                $ready_only = false !== stripos( $query, "readiness_status = 'ready'" );
                $rows = [];
                foreach ( $this->track_rows as $track ) {
                    if ( $ready_only && 'ready' !== (string) ( $track['readiness_status'] ?? '' ) ) continue;
                    $rows[] = $track;
                }
                return $convert( $rows );
            }
            if ( false !== stripos( $query, 'iarf_lms_media_sources' ) ) {
                $ready_only = false !== stripos( $query, "readiness_status = 'ready'" );
                $rows = [];
                foreach ( $this->source_rows as $source ) {
                    if ( $ready_only && 'ready' !== (string) ( $source['readiness_status'] ?? '' ) ) continue;
                    $rows[] = $source;
                }
                return $convert( $rows );
            }
            if ( false !== stripos( $query, 'iarf_lms_syllabus' ) ) {
                return $convert( $this->syllabus_rows );
            }
            if ( false !== stripos( $query, 'iarf_lms_attachments' ) ) {
                if ( false !== stripos( $query, 'syllabus_id = 0' ) ) {
                    return $convert( array_values( array_filter( $this->attachment_rows, static function ( $row ) { return 0 === (int) ( $row['syllabus_id'] ?? 0 ); } ) ) );
                }
                return $convert( array_values( array_filter( $this->attachment_rows, static function ( $row ) { return 0 !== (int) ( $row['syllabus_id'] ?? 0 ); } ) ) );
            }
            return [];
        }

        private function track_row( $track_id ) {
            foreach ( $this->track_rows as $track ) {
                if ( (int) ( $track['id'] ?? 0 ) === (int) $track_id ) return $track;
            }
            return null;
        }

		/**
		 * Return explicitly seeded translator language assignments.
		 *
		 * @param string $query Assignment read.
		 * @return array Assigned language codes.
		 */
		public function get_col( $query ) {
			if ( false !== stripos( $query, 'iarf_lms_course_languages' ) ) {
				preg_match( '/course_id = (\d+)/', $query, $course_match );
				preg_match( '/translator_user_id = (\d+)/', $query, $user_match );
				if ( ! isset( $course_match[1] ) && isset( $user_match[1] ) ) {
					// Catalogue map: the user's assigned course IDs.
					$course_ids = array();
					foreach ( array_keys( $this->translator_assignments ) as $assignment_key ) {
						[ $assigned_course, $assigned_user ] = array_pad( explode( ':', (string) $assignment_key ), 2, '0' );
						if ( (int) $assigned_user === (int) $user_match[1] ) $course_ids[] = (int) $assigned_course;
					}
					return array_values( array_unique( $course_ids ) );
				}
				if ( ! isset( $user_match[1] ) ) {
					// Target-language list for one course: the seeded
					// assignments are all in German.
					foreach ( array_merge( array_keys( $this->translator_assignments ), array_keys( $this->reviewer_assignments ) ) as $assignment_key ) {
						if ( (int) explode( ':', (string) $assignment_key )[0] === (int) ( $course_match[1] ?? 0 ) ) return array( 'de' );
					}
					return array();
				}
				$key = (int) ( $course_match[1] ?? 0 ) . ':' . (int) ( $user_match[1] ?? 0 );
				return ! empty( $this->translator_assignments[ $key ] ) || ! empty( $this->reviewer_assignments[ $key ] ) ? array( 'de' ) : array();
			}
			return array();
		}

        public function query( $sql ) {
            $sql = (string) $sql;
            if ( false !== stripos( $sql, 'INSERT INTO' ) && false !== stripos( $sql, 'iarf_lms_course_preview_grants' ) ) {
                if ( ! $this->tables_available ) return false;
                if ( ! preg_match( '/VALUES\s*\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*,\s*UTC_TIMESTAMP\(\)\s*,\s*\'([^\']+)\'/i', $sql, $matches ) ) return false;
                $key = $matches[1] . ':' . $matches[2];
                $this->grants[$key] = [
                    'id' => $this->grants[$key]['id'] ?? ( count( $this->grants ) + 1 ),
                    'course_id' => (int) $matches[1],
                    'user_id' => (int) $matches[2],
                    'granted_by' => (int) $matches[3],
                    'created_at' => $this->grants[$key]['created_at'] ?? gmdate( 'Y-m-d H:i:s' ),
                    'expires_at' => $matches[4],
                    'revoked_at' => null,
                ];
                $this->rows_affected = 1;
                return 1;
            }
            if ( false !== stripos( $sql, 'UPDATE' ) && false !== stripos( $sql, 'iarf_lms_course_preview_grants' ) ) {
                preg_match( '/course_id = (\d+) AND user_id = (\d+)/', $sql, $matches );
                $key = ( $matches[1] ?? 0 ) . ':' . ( $matches[2] ?? 0 );
                if ( isset( $this->grants[$key] ) && null === $this->grants[$key]['revoked_at'] ) {
                    $this->grants[$key]['revoked_at'] = gmdate( 'Y-m-d H:i:s' );
                    $this->rows_affected = 1;
                    return 1;
                }
                $this->rows_affected = 0;
                return 1;
            }
            return true;
        }

        private function active_grant( $course_id, $user_id ) {
            $key = (int) $course_id . ':' . (int) $user_id;
            if ( ! isset( $this->grants[$key] ) ) return null;
            $grant = $this->grants[$key];
            if ( null !== $grant['revoked_at'] ) return null;
            if ( strtotime( (string) $grant['expires_at'] . ' UTC' ) <= time() ) return null;
            return $grant;
        }
    }
}

$root = dirname( __DIR__ );
$repository_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-preview-grant-repository.php';
$service_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-preview-service.php';
$policy_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
$translation_access_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php';
$projection_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';
$course_service_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';
$controller_path = $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
$routes_path = $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php';
$loader_path = $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php';
$mcp_path = $root . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';
$installer_path = $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
foreach ( [ $repository_path, $service_path, $policy_path ] as $required ) {
    if ( ! is_readable( $required ) ) {
        fwrite( STDERR, "Cannot read {$required}.\n" );
        exit( 1 );
    }
}
require_once $repository_path;
require_once $service_path;
require_once $policy_path;
require_once $translation_access_path;

$GLOBALS['wpdb'] = new Preview_Test_WPDB();
$wpdb = $GLOBALS['wpdb'];
$wpdb->courses = [
    11 => [ 'id' => 11, 'slug' => 'draft-course', 'title' => 'Draft Course Title', 'description' => 'Working draft description', 'type' => 'self-paced', 'status' => 'draft', 'instructor_id' => 501, 'manager_user_id' => 501, 'access_mode' => 'members', 'requires_enrollment' => 0, 'image_url' => '', 'image_attachment_id' => 0, 'image_thumbnail_path' => '', 'image_position_x' => 50, 'image_position_y' => 50, 'catalogue_image_url' => '', 'catalogue_image_attachment_id' => 0, 'catalogue_image_thumbnail_path' => '', 'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50, 'timezone' => 'UTC', 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'library_sync_error' => '', 'source_language' => 'en', 'content_revision' => 3, 'published_revision_id' => 0, 'publication_state' => 'draft', 'sync_state' => 'idle', 'max_enrollment' => 0, 'is_full' => false ],
    12 => [ 'id' => 12, 'slug' => 'published-course', 'title' => 'Working Draft Title 12', 'description' => 'Working draft description 12', 'type' => 'self-paced', 'status' => 'published', 'instructor_id' => 501, 'manager_user_id' => 501, 'access_mode' => 'members', 'requires_enrollment' => 0, 'image_url' => '', 'image_attachment_id' => 0, 'image_thumbnail_path' => '', 'image_position_x' => 50, 'image_position_y' => 50, 'catalogue_image_url' => '', 'catalogue_image_attachment_id' => 0, 'catalogue_image_thumbnail_path' => '', 'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50, 'timezone' => 'UTC', 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'library_sync_error' => '', 'source_language' => 'en', 'content_revision' => 5, 'published_revision_id' => 77, 'publication_state' => 'published', 'sync_state' => 'idle', 'max_enrollment' => 0, 'is_full' => false ],
];

$repository = new IARF_LMS_Course_Preview_Grant_Repository();
$service = new IARF_LMS_Course_Preview_Service();

// 1. Repository fails closed without the table, then grants with expiry and revocation.
$wpdb->tables_available = false;
assert_preview( false === $repository->has_active_grant( 11, 502 ), 'preview grant leaked without its table' );
assert_preview( [] === $repository->list_for_course( 11 ), 'grant list leaked without its table' );
$wpdb->tables_available = true;
assert_preview( true === $repository->is_available(), 'grant table was not detected' );
assert_preview( true === $repository->grant( 11, 502, 501, gmdate( 'Y-m-d H:i:s', time() + 7 * 86400 ) ), 'grant write failed' );
assert_preview( true === $repository->has_active_grant( 11, 502 ), 'fresh grant is not active' );
assert_preview( false === $repository->has_active_grant( 12, 502 ), 'grant leaked across courses' );
assert_preview( false === $repository->has_active_grant( 11, 503 ), 'grant leaked across users' );
// Expired grants fail closed on the next read.
$wpdb->grants['11:502']['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
assert_preview( false === $repository->has_active_grant( 11, 502 ), 'expired grant stayed active' );
// Renewal reactivates; revocation applies immediately.
assert_preview( true === $repository->grant( 11, 502, 501, gmdate( 'Y-m-d H:i:s', time() + 86400 ) ), 'grant renewal failed' );
assert_preview( true === $repository->has_active_grant( 11, 502 ), 'renewed grant is not active' );
assert_preview( true === $repository->revoke( 11, 502 ), 'revocation failed' );
assert_preview( false === $repository->has_active_grant( 11, 502 ), 'revoked grant stayed active' );
assert_preview( false === $repository->revoke( 11, 502 ), 'double revocation reported success' );
assert_preview( true === $repository->grant( 11, 502, 501, gmdate( 'Y-m-d H:i:s', time() + 7 * 86400 ) ), 're-grant after revoke failed' );

// 2. View selector validation declines unknown values instead of falling back.
assert_preview( '' === $service->normalize_view( null ), 'empty view was not normalized' );
assert_preview( 'working_draft' === $service->normalize_view( 'working_draft' ), 'working_draft view was rejected' );
$bad_view = $service->normalize_view( 'preview' );
assert_preview( is_wp_error( $bad_view ) && 400 === $bad_view->get_error_data()['status'], 'unknown view was not declined with HTTP 400' );

// 3. Grant lifecycle permissions: manager allowed, viewer self-grant denied.
$GLOBALS['test_current_user'] = 501;
$grant_result = $service->grant_access( 11, 502, 501, 7 );
assert_preview( ! is_wp_error( $grant_result ) && 502 === (int) $grant_result['grant']['user_id'], 'manager grant failed' );
assert_preview( 'active' === $grant_result['grant']['status'], 'fresh grant is not active' );
assert_preview( array_keys( $grant_result['grant'] ) === [ 'course_id', 'user_id', 'display_name', 'granted_by', 'created_at', 'expires_at', 'revoked_at', 'status' ], 'grant payload carries unnecessary private data' );
$GLOBALS['test_current_user'] = 502;
$self_grant = $service->grant_access( 11, 503, 502, 7 );
assert_preview( is_wp_error( $self_grant ) && 403 === $self_grant->get_error_data()['status'], 'viewer self-grant path was not denied' );
$GLOBALS['test_current_user'] = 503;
$outsider_grant = $service->grant_access( 11, 503, 503, 7 );
assert_preview( is_wp_error( $outsider_grant ) && 403 === $outsider_grant->get_error_data()['status'], 'unauthorized grant was not denied' );
$GLOBALS['test_current_user'] = 501;
$unapproved = $service->grant_access( 11, 504, 501, 7 );
assert_preview( is_wp_error( $unapproved ) && 403 === $unapproved->get_error_data()['status'], 'pending account received a grant' );
$unknown_user = $service->grant_access( 11, 999, 501, 7 );
assert_preview( is_wp_error( $unknown_user ) && 404 === $unknown_user->get_error_data()['status'], 'unknown user was not rejected' );
$bad_duration = $service->grant_access( 11, 502, 501, 5 );
assert_preview( is_wp_error( $bad_duration ) && 400 === $bad_duration->get_error_data()['status'], 'out-of-range duration was not rejected' );
$upper_bound = $service->grant_access( 11, 502, 501, 31 );
assert_preview( is_wp_error( $upper_bound ), 'duration above the 30-day bound was accepted' );
$listed = $service->list_grants( 11, 501 );
assert_preview( ! is_wp_error( $listed ) && 1 === count( $listed['grants'] ), 'manager grant list failed' );
$GLOBALS['test_current_user'] = 503;
$listed_denied = $service->list_grants( 11, 503 );
assert_preview( is_wp_error( $listed_denied ) && 403 === $listed_denied->get_error_data()['status'], 'unauthorized grant list was not denied' );
$GLOBALS['test_current_user'] = 501;
$revoked = $service->revoke_access( 11, 502, 501 );
assert_preview( ! is_wp_error( $revoked ) && true === $revoked['success'], 'manager revoke failed' );
assert_preview( false === $repository->has_active_grant( 11, 502 ), 'revocation did not apply on the next read' );
$revoke_missing = $service->revoke_access( 11, 502, 501 );
assert_preview( is_wp_error( $revoke_missing ) && 404 === $revoke_missing->get_error_data()['status'], 'missing grant revoke was not a 404' );
$audit_types = array_column( IARF_LMS_Learning_Audit_Service::$events, 'event_type' );
assert_preview( in_array( 'course_preview_grant_issued', $audit_types, true ), 'grant issue was not audited' );
assert_preview( in_array( 'course_preview_grant_revoked', $audit_types, true ), 'grant revoke was not audited' );

// Re-grant for read-resolution checks below.
$service->grant_access( 11, 502, 501, 7 );
$draft_course = (object) $wpdb->courses[11];

// 4. Explicit preview intent never silently falls back to published.
$GLOBALS['test_current_user'] = 501;
$manager_preview = $service->resolve_for_read( $draft_course, 501, 'working_draft' );
assert_preview( true === $manager_preview['is_preview'] && true === $manager_preview['use_draft'] && null === $manager_preview['error'], 'manager preview was not authorized' );
$GLOBALS['test_current_user'] = 502;
$grantee_preview = $service->resolve_for_read( $draft_course, 502, 'working_draft' );
assert_preview( true === $grantee_preview['is_preview'] && true === $grantee_preview['use_draft'] && null === $grantee_preview['error'], 'named grantee preview was not authorized' );
$GLOBALS['test_current_user'] = 503;
$outsider_preview = $service->resolve_for_read( $draft_course, 503, 'working_draft' );
assert_preview( true === $outsider_preview['is_preview'] && false === $outsider_preview['use_draft'] && is_wp_error( $outsider_preview['error'] ), 'unprivileged explicit preview fell back instead of failing' );
assert_preview( 403 === $outsider_preview['error']->get_error_data()['status'], 'draft non-grantee preview was not 403' );
$GLOBALS['test_current_user'] = 0;
$anonymous_preview = $service->resolve_for_read( $draft_course, 0, 'working_draft' );
assert_preview( is_wp_error( $anonymous_preview['error'] ) && 401 === $anonymous_preview['error']->get_error_data()['status'], 'anonymous preview was not 401' );
$GLOBALS['test_current_user'] = 502;
$default_read = $service->resolve_for_read( (object) $wpdb->courses[12], 502, '' );
assert_preview( false === $default_read['is_preview'] && false === $default_read['use_draft'], 'default published read was treated as preview' );

// 5. Grants never widen the global content gate or confer edit ability.
$GLOBALS['test_current_user'] = 502;
assert_preview( true === IARF_LMS_Access_Policy::can_preview_draft( $draft_course, 502 ), 'grantee preview potential was not recognized' );
assert_preview( false === IARF_LMS_Access_Policy::can_manage( $draft_course, 502 ), 'grant leaked into can_manage' );
assert_preview( false === IARF_LMS_Access_Policy::is_course_staff( $draft_course, 502 ), 'grant leaked into course staff' );
assert_preview( false === IARF_LMS_Access_Policy::can_view_content( $draft_course, 502 ), 'grant leaked into the global content gate' );
$caps = IARF_LMS_Access_Policy::capabilities( $draft_course, 502, false );
assert_preview( true === $caps['can_preview_draft'], 'grantee capability omits can_preview_draft' );
assert_preview( false === $caps['can_manage_preview_access'], 'grantee incorrectly holds preview management' );
assert_preview( false === $caps['can_manage_course'], 'grant conferred an edit capability' );
assert_preview( empty( $caps['can_manage_assessments'] ) && empty( $caps['can_view_learning_analytics'] ) && empty( $caps['can_grade_assessments'] ), 'grant leaked operational capabilities' );
$GLOBALS['test_current_user'] = 501;
$manager_caps = IARF_LMS_Access_Policy::capabilities( $draft_course, 501, false );
assert_preview( true === $manager_caps['can_manage_preview_access'], 'manager preview management was not displayed' );

// 6. Grantee redaction keeps learner-safe delivery URLs and Library
// canonical media, strips provider IDs/credentials, and handles both
// object and associative-array rows (the reader preserves either shape).
$preview_course = (object) [
    'id' => 11,
    'manager_user_id' => 501,
    'library_item_id' => 9,
    'library_sync_mode' => 'owned',
    'youtube_id' => 'ABCDEFGHIJK',
    'gdrive_file_id' => 'drive-1',
    'course_materials' => [
        (object) [ 'id' => 3, 'title' => 'Reading', 'url' => 'https://example.test/material', 'download_url' => 'https://example.test/dl', 'gdrive_file_id' => 'drive-2', 'file_version_id' => 8, 'library_item_id' => 4, 'is_encrypted' => 1 ],
        [ 'id' => 4, 'title' => 'Array reading', 'download_url' => 'https://example.test/dl4', 'gdrive_file_id' => 'drive-9', 'file_version_id' => 10, 'library_item_id' => 11, 'youtube_id' => 'ARRAYVIDEOID' ],
    ],
    'syllabus' => [
        (object) [
            'id' => 21, 'title' => 'Session', 'description' => 'Draft text',
            'media_url' => 'https://example.test/media', 'subtitle_url' => 'https://example.test/sub',
            'youtube_id' => 'ABCDEFGHIJK', 'gdrive_file_id' => 'drive-3', 'file_version_id' => 9,
            'subtitle_version_id' => 12, 'original_filename' => 'session.mp4',
            'zoom_join_url' => 'https://example.test/zoom', 'zoom_meeting_id' => '123',
            'calendar_event_id' => 7, 'recording_url' => 'https://example.test/rec',
            'attachments' => [ (object) [ 'id' => 5, 'url' => 'https://example.test/att', 'gdrive_file_id' => 'drive-4', 'library_item_id' => 6 ] ],
            'occurrences' => [
                [ 'id' => 22, 'title' => 'Array occurrence', 'media_url' => 'https://example.test/occ', 'gdrive_file_id' => 'drive-5', 'zoom_passcode' => 'secret' ],
            ],
        ],
    ],
];
// Already-admitted canonical input is preserved by these unchanged helpers.
$preview_course->media_tracks = array(
	array(
		'course_id'        => 11,
		'entity_type'      => 'syllabus',
		'entity_id'        => 21,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'sources'          => array(
			array(
				'library_version_id' => 9,
				'readiness_status'   => 'ready',
			),
		),
	),
);
$preview_tracks_before        = $preview_course->media_tracks;
$redacted = $service->redact_grantee_preview( $preview_course );
assert_preview( ! isset( $redacted->manager_user_id ) && ! isset( $redacted->youtube_id ) && ! isset( $redacted->gdrive_file_id ), 'course-level provider identities survived redaction' );
assert_preview( 9 === $redacted->library_item_id, 'learner-safe Library identity was stripped' );
assert_preview( 'Draft text' === $redacted->syllabus[0]->description, 'learner-safe draft text was stripped' );
assert_preview( $preview_tracks_before === $redacted->media_tracks, 'grantee redaction changed admitted canonical media' );
assert_preview( 'session.mp4' === $redacted->syllabus[0]->original_filename, 'grantee redaction stripped the canonical display filename' );
assert_preview( ! isset( $redacted->syllabus[0]->zoom_join_url ) && ! isset( $redacted->syllabus[0]->zoom_meeting_id ) && ! isset( $redacted->syllabus[0]->calendar_event_id ) && ! isset( $redacted->syllabus[0]->recording_url ), 'session provider fields survived redaction' );
assert_preview( 'https://example.test/att' === $redacted->syllabus[0]->attachments[0]->url && ! isset( $redacted->syllabus[0]->attachments[0]->gdrive_file_id ), 'material redaction broke the learner-safe URL boundary' );
assert_preview( 6 === $redacted->syllabus[0]->attachments[0]->library_item_id, 'material Library identity was stripped' );
assert_preview( 'Array reading' === $redacted->course_materials[1]['title'] && ! isset( $redacted->course_materials[1]['gdrive_file_id'] ) && ! isset( $redacted->course_materials[1]['youtube_id'] ), 'array material rows were skipped by redaction' );
assert_preview( 'Array occurrence' === $redacted->syllabus[0]->occurrences[0]['title'] && ! isset( $redacted->syllabus[0]->occurrences[0]['gdrive_file_id'] ) && ! isset( $redacted->syllabus[0]->occurrences[0]['zoom_passcode'] ), 'array occurrence rows were skipped by redaction' );
$decorated_course = $service->decorate_preview_urls( $preview_course );
assert_preview( $preview_tracks_before === $decorated_course->media_tracks, 'preview URL decoration changed admitted canonical media' );
assert_preview( false !== strpos( $decorated_course->course_materials[1]['download_url'], 'view=working_draft' ), 'array material URLs were not decorated' );
assert_preview( false !== strpos( $service->preview_url( 'https://example.test/wp-json/iarf-lms/v1/courses/11/syllabus/22/download/media' ), 'view=working_draft' ), 'syllabus draft download endpoint lost the preview selector' );
$decorated = $service->preview_url( 'https://example.test/wp-json/iarf-lms/v1/courses/11/attachments/5/download' );
assert_preview( false !== strpos( $decorated, 'view=working_draft' ), 'gated draft URLs do not carry the preview selector' );
// Docs honesty: the share-link copy promises only that gated links stop
// working on expiry/revoke, never that already-downloaded bytes are pulled
// back. Public media stays public.
$panel_source = (string) file_get_contents( $root . '/frontend/src/features/lms/components/CoursePreviewAccessPanel.tsx' );
assert_preview( false !== strpos( $panel_source, 'stops working when the grant expires or is revoked' ), 'panel share-link copy overpromises revocation' );

// 7. Child-read gate helper: managers and grantees pass, others fail, unknown declined.
require_once $course_service_path;
$child_service = new IARF_Course_Service();
$child_gate = new ReflectionMethod( IARF_Course_Service::class, 'resolve_preview_for_child_read' );
$child_gate->setAccessible( true );
$GLOBALS['test_current_user'] = 501;
assert_preview( [ 'is_preview' => true, 'use_draft' => true ] === $child_gate->invoke( $child_service, $draft_course, 501, 'working_draft' ), 'manager child preview gate failed' );
$GLOBALS['test_current_user'] = 502;
assert_preview( [ 'is_preview' => true, 'use_draft' => true ] === $child_gate->invoke( $child_service, $draft_course, 502, 'working_draft' ), 'grantee child preview gate failed' );
$GLOBALS['test_current_user'] = 503;
assert_preview( is_wp_error( $child_gate->invoke( $child_service, $draft_course, 503, 'working_draft' ) ), 'outsider child preview gate passed' );
assert_preview( [ 'is_preview' => false, 'use_draft' => false ] === $child_gate->invoke( $child_service, $draft_course, 502, '' ), 'default child read was treated as preview' );
assert_preview( is_wp_error( $child_gate->invoke( $child_service, $draft_course, 502, 'bogus' ) ), 'unknown child view was not declined' );

// 8. Projection, controller, download, resolver, and reader wiring stays explicit.
// Catalogue call compatibility and populated projection behavior are exercised by the catalogue tests.
$projection_source = (string) file_get_contents( $projection_path );
$course_source = (string) file_get_contents( $course_service_path );
$controller_source = (string) file_get_contents( $controller_path );
$media_controller_source = (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-media-track-controller.php' );
assert_preview( false !== strpos( $projection_source, "function get_course( \$course_identifier, \$user_id, \$view = '', \$language = '', \$with_share_links = false )" ), 'projection does not accept the explicit view selector' );
assert_preview( false !== strpos( $projection_source, "! \$preview_state['use_draft'] && ! IARF_LMS_Access_Policy::can_manage" ), 'default reads can leak the working draft' );
assert_preview( false !== strpos( $projection_source, "\$capabilities['can_view_content'] = true;" ) && false !== strpos( $projection_source, 'without touching the global policy gate' ), 'preview content visibility is not fenced to the response' );
assert_preview( false !== strpos( $projection_source, 'is_draft_preview' ) && false !== strpos( $projection_source, 'read_only_preview' ), 'preview flags are missing' );
assert_preview( false !== strpos( $projection_source, 'redact_grantee_preview' ), 'grantee redaction is not applied' );
assert_preview( false !== strpos( $course_source, 'resolve_preview_for_child_read' ), 'child download gates do not resolve preview intent' );
assert_preview( 2 === substr_count( $course_source, "\$this->resolve_preview_for_child_read( \$course, \$user_id" ), 'both download targets must resolve preview intent' );
assert_preview( false !== strpos( $controller_source, "normalize_view( \$request->get_param( 'view' ) )" ), 'API reads do not validate the view selector' );
assert_preview( false !== strpos( $controller_source, 'working_content_included( $can_edit, $can_translate, ! empty( $course->is_draft_preview ) )' ), 'grantee preview does not include working localization content' );
assert_preview( false !== strpos( $controller_source, "'Cache-Control', 'no-store, private'" ), 'preview responses are storable' );
assert_preview( false !== strpos( $controller_source, 'format_public_media_track' ), 'preview media lost its learner-safe formatter' );
assert_preview( false !== strpos( $media_controller_source, '$this->localization_service->get_media_tracks( $course_id, true )' ), 'preview media reads do not resolve working tracks' );
assert_preview( 1 === substr_count( $controller_source, "'Cache-Control', 'no-store, private'" ) && 1 === substr_count( $media_controller_source, "'Cache-Control', 'no-store, private'" ), 'course and media preview reads are not both no-store' );

// 9. REST routes, global inventory, MCP exposure, loader, policy, and installer contract.
$routes_source = (string) file_get_contents( $routes_path );
$loader_source = (string) file_get_contents( $loader_path );
$mcp_source = (string) file_get_contents( $mcp_path );
$installer_source = (string) file_get_contents( $installer_path );
$inventory = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
assert_preview( 1 === substr_count( $routes_source, "'/courses/(?P<id>\\d+)/preview-access'" ), 'grant collection route is missing' );
assert_preview( 1 === substr_count( $routes_source, "'/courses/(?P<id>\\d+)/preview-access/(?P<user_id>\\d+)'" ), 'grant revoke route is missing' );
assert_preview( false !== strpos( $routes_source, "'enum' => [ 1, 7, 30 ]" ), 'grant duration bound is missing' );
assert_preview( 2 === substr_count( $routes_source, "'enum' => [ 'working_draft' ]" ), 'download view selectors are missing' );
assert_preview( false !== strpos( $routes_source, 'public_preview' ), 'public_preview field handling changed unexpectedly' );
assert_preview( false !== strpos( $loader_source, 'class-course-preview-grant-repository.php' ) && false !== strpos( $loader_source, 'class-course-preview-service.php' ) && false !== strpos( $loader_source, 'class-course-preview-controller.php' ), 'preview classes are not loaded' );
assert_preview( false !== strpos( $mcp_source, "'preview_access_list'" ) && false !== strpos( $mcp_source, "'preview_access_grant'" ) && false !== strpos( $mcp_source, "'preview_access_revoke'" ), 'MCP preview actions are missing' );
assert_preview( false !== strpos( $mcp_source, "/preview-access/" ), 'MCP preview route mapping is missing' );
$preview_entries = array_values( array_filter( (array) ( $inventory['routes'] ?? [] ), static function ( $entry ) {
    return str_contains( (string) ( $entry['path'] ?? '' ), '/preview-access' );
} ) );
assert_preview( 3 === count( $preview_entries ), 'global inventory does not cover all three grant routes' );
assert_preview( (int) $inventory['route_count'] === count( $inventory['routes'] ), 'inventory count mismatches its entries' );
foreach ( $preview_entries as $entry ) {
    assert_preview( 'relationship' === ( $entry['auth_class'] ?? '' ) && 'course:id' === ( $entry['resource']['resolver'] ?? '' ) && 'course_management' === ( $entry['resource']['scope'] ?? '' ) && 'no-store' === ( $entry['cache_policy'] ?? '' ), 'grant inventory entry is not course-scoped and non-storable' );
}
$policy_source = (string) file_get_contents( $policy_path );
assert_preview( false !== strpos( $policy_source, 'function can_preview_draft' ) && false !== strpos( $policy_source, 'function can_manage_preview_access' ) && false !== strpos( $policy_source, 'function has_active_preview_grant' ), 'policy preview methods are missing' );
assert_preview( false !== strpos( $policy_source, "'can_preview_draft'" ) && false !== strpos( $policy_source, "'can_manage_preview_access'" ), 'preview capabilities are missing' );
assert_preview( false !== strpos( $installer_source, 'iarf_lms_course_preview_grants' ) && false !== strpos( $installer_source, 'UNIQUE KEY course_user (course_id, user_id)' ) && false !== strpos( $installer_source, 'KEY user_expiry (user_id, expires_at)' ) && false !== strpos( $installer_source, 'KEY course_expiry (course_id, expires_at)' ) && false !== strpos( $installer_source, 'iarf_lms_preview_access_schema_version' ), 'installer table contract diverged' );

// 10. Behavioral harness: request, option, and domain stubs for live reads.
if ( ! function_exists( 'get_option' ) ) {
    function get_option( $key, $default = false ) {
        $options = $GLOBALS['test_options'] ?? [];
        if ( 'iarf_lms_localized_public_reads_enabled' === $key ) return ! empty( $GLOBALS['test_public_reads'] ) ? '1' : '0';
        return array_key_exists( $key, $options ) ? $options[$key] : $default;
    }
}
if ( ! function_exists( 'rest_url' ) ) {
    function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
    function wp_create_nonce( $action ) { return 'testnonce'; }
}
if ( ! function_exists( 'wp_list_pluck' ) ) {
    function wp_list_pluck( $list, $field ) {
        $values = [];
        foreach ( (array) $list as $row ) {
            $row = (array) $row;
            $values[] = $row[$field] ?? null;
        }
        return $values;
    }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
    function esc_url_raw( $url, $protocols = null ) { return trim( (string) $url ); }
}
if ( ! function_exists( 'get_post_mime_type' ) ) {
    function get_post_mime_type( $id ) { return ''; }
}
if ( ! function_exists( 'get_post_type' ) ) {
    function get_post_type( $id ) { return ''; }
}
if ( ! function_exists( 'attachment_url_to_postid' ) ) {
    function attachment_url_to_postid( $url ) { return 0; }
}
if ( ! function_exists( 'get_the_title' ) ) {
    function get_the_title( $id ) { return ''; }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
    function wp_upload_dir() { return [ 'baseurl' => 'https://example.test/uploads', 'error' => '' ]; }
}
if ( ! function_exists( 'wp_normalize_path' ) ) {
    function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
}
if ( ! function_exists( 'trailingslashit' ) ) {
    function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
    function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $value ) { return json_encode( $value ); }
}
if ( ! class_exists( 'IARF_LMS_Permalink_Service' ) ) {
    class IARF_LMS_Permalink_Service {
        public static function resolve_course( $identifier ) {
            global $wpdb;
            foreach ( (array) $wpdb->courses as $course ) {
                if ( (int) $identifier === (int) $course['id'] || (string) $identifier === (string) ( $course['slug'] ?? '' ) ) {
                    return (object) $course;
                }
            }
            return null;
        }
        public static function course_url( $course, $context = '', $item = null ) {
            return 'https://example.test/courses/' . (int) ( is_object( $course ) ? $course->id : 0 );
        }
        public static function unique_course_slug( $title ) { return 'draft-course'; }
    }
}
if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) {
	/**
	 * Test publication snapshot reads for the course download fixture.
	 */
	class IARF_LMS_Publication_Service {
		/**
		 * Published snapshots returned by the test service.
		 *
		 * @var array<int, mixed>
		 */
		public static array $snapshots = array();
		/**
		 * Whether the next snapshot read throws.
		 *
		 * @var bool
		 */
		public static bool $throw_snapshot_read = false;
		/**
		 * Whether the next snapshot read leaves a database error.
		 *
		 * @var bool
		 */
		public static bool $fail_snapshot_read = false;
		/**
		 * Number of snapshot reads performed.
		 *
		 * @var int
		 */
		public static int $snapshot_reads = 0;

		/**
		 * Return the configured snapshot or simulate a read failure.
		 *
		 * @param int $course_id Course identifier.
		 * @return mixed Configured snapshot value, including malformed fixtures.
		 * @throws RuntimeException When the fixture is configured to throw.
		 */
		public function get_published_snapshot( $course_id ) {
			global $wpdb;
			++self::$snapshot_reads;
			if ( self::$throw_snapshot_read ) {
				throw new RuntimeException( 'Simulated snapshot exception.' );
			}
			if ( self::$fail_snapshot_read ) {
				$wpdb->last_error = 'Simulated snapshot query failure.';
			}
			$course_id = (int) $course_id;
			return array_key_exists( $course_id, self::$snapshots ) ? self::$snapshots[ $course_id ] : array();
		}
		/**
		 * Return configured snapshots for a batch of course identifiers.
		 *
		 * @param array<int> $course_ids Course identifiers.
		 * @return array<int, mixed> Snapshots keyed by course identifier.
		 */
		public function get_published_snapshots( $course_ids ) {
			$snapshots = array();
			foreach ( (array) $course_ids as $course_id ) {
				$course_id = (int) $course_id;
				if ( array_key_exists( $course_id, self::$snapshots ) ) $snapshots[ $course_id ] = self::$snapshots[ $course_id ];
			}
			return $snapshots;
		}
		/**
		 * Return no active candidate for the isolated fixture.
		 *
		 * @param int $course_id Course identifier.
		 * @return int Candidate revision ID.
		 */
		public function get_active_candidate_revision_id( $course_id ) {
			return 0;
		}
	}
}
if ( ! class_exists( 'IARF_LMS_Contributor_Service' ) ) {
    class IARF_LMS_Contributor_Service {
        public function get_for_course( $course_id ) { return [ 'contributors' => [], 'organisers' => [] ]; }
        public function get_for_syllabus_ids( $course_id, $ids ) { return []; }
        public function attach_to_course( $course, $user_id, $relationships = null ) {
            $course->contributors = [];
            $course->organisers = [];
            return $course;
        }
        public function attach_to_courses( $courses, $user_id = 0 ) { return (array) $courses; }
    }
}
if ( ! class_exists( 'IARF_LMS_Syllabus_Contract' ) ) {
    class IARF_LMS_Syllabus_Contract {
        public static function database_datetime_to_iso( $value ) { return $value ? (string) $value . '+00:00' : null; }
        public static function database_datetime_to_local_iso( $value, $tz ) { return $value ? (string) $value . '+00:00' : null; }
        public static function response_time_contract( $tz ) { return [ 'timezone' => (string) $tz ]; }
        public static function normalize_image_fit( $value ) { return is_string( $value ) && in_array( $value, [ 'contain', 'cover' ], true ) ? $value : null; }
        public static function normalize_header_layout( $value ) { return is_string( $value ) && in_array( $value, [ 'immersive', 'split' ], true ) ? $value : null; }
    }
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
    class WP_REST_Request implements ArrayAccess {
        private array $params;
        private string $method;
        public function __construct( $method = 'GET', array $params = [] ) { $this->method = (string) $method; $this->params = $params; }
        public function get_param( $key ) { return $this->params[$key] ?? null; }
        public function get_params() { return $this->params; }
        // This test builds requests from route segments, so they are the URL params too.
        public function get_url_params() { return $this->params; }
        public function get_method() { return $this->method; }
        public function offsetExists( $offset ): bool { return isset( $this->params[$offset] ); }
        public function offsetGet( $offset ): mixed { return $this->params[$offset] ?? null; }
        public function offsetSet( $offset, $value ): void { $this->params[$offset] = $value; }
        public function offsetUnset( $offset ): void { unset( $this->params[$offset] ); }
    }
}
$localization_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
require_once $localization_path;
require_once dirname( $localization_path ) . '/class-share-access.php';
require_once $controller_path;

// Public formatting cannot manufacture readiness or borrow an unpinned URL.
$media_formatter   = ( new ReflectionClass( IARF_LMS_Course_Media_Track_Controller::class ) )->newInstanceWithoutConstructor();
$missing_readiness = $media_formatter->format_public_media_track(
	array(
		'course_id' => 11,
		'sources'   => array(),
	)
);
assert_preview( '' === $missing_readiness['readiness_status'], 'public formatter fabricated ready track state' );
$unscoped_file = $media_formatter->format_public_media_track(
	array(
		'readiness_status' => 'ready',
		'sources'          => array(
			array(
				'provider'           => 'library',
				'library_version_id' => 91,
				'readiness_status'   => 'ready',
			),
		),
	)
);
assert_preview( ! isset( $unscoped_file['sources'][0]['source_url'] ), 'public formatter emitted Library delivery without a positive course scope' );
foreach ( array( 0, -91 ) as $invalid_version_id ) {
	$unpinned = $media_formatter->format_public_media_track(
		array(
			'course_id'        => 11,
			'readiness_status' => 'ready',
			'sources'          => array(
				array(
					'provider'           => 'library',
					'library_version_id' => $invalid_version_id,
					'readiness_status'   => 'ready',
					'source_url'         => rest_url( 'free-library/v1/downloads/version/999' ),
				),
			),
		)
	);
	assert_preview( ! isset( $unpinned['sources'][0]['source_url'] ), 'public formatter manufactured file delivery from an invalid canonical pin' );
	$translator_unpinned = $media_formatter->format_translator_media_track(
		array(
			'course_id'        => 11,
			'readiness_status' => 'ready',
			'sources'          => array(
				array(
					'provider'           => 'library',
					'library_version_id' => $invalid_version_id,
					'readiness_status'   => 'ready',
					'source_url'         => rest_url( 'free-library/v1/downloads/version/999' ),
				),
			),
		)
	);
	assert_preview( array() === $translator_unpinned['sources'], 'translator formatter retained unpinned file delivery' );
}

$GLOBALS['test_options'] = [
    'iarf_lms_localization_migration_pending' => '0',
    'iarf_lms_db_version' => '1.14.0',
    'iarf_lms_localized_public_canary_course_ids' => [],
    'iarf_lms_catalogue_group_overrides' => [],
];
$GLOBALS['test_public_reads'] = true;

// Working read-model fixtures: draft-only rows invisible to published reads.
$wpdb->syllabus_rows = [
    [ 'id' => 31, 'course_id' => 11, 'parent_id' => 0, 'slug' => 'draft-session', 'title' => 'Draft Session Title', 'description' => 'Working draft session text', 'sort_order' => 0, 'calendar_event_id' => 0, 'file_version_id' => 41, 'subtitle_version_id' => 42, 'gdrive_file_id' => '', 'subtitle_gdrive_id' => '', 'subtitle_language' => 'en', 'is_encrypted' => 0, 'original_filename' => 'session.mp4', 'youtube_id' => '', 'zoom_mode' => 'none', 'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '', 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'reminder_sent' => 0, 'start_date' => null ],
];
$wpdb->attachment_rows = [
    [ 'id' => 51, 'course_id' => 11, 'syllabus_id' => 0, 'library_item_id' => 0, 'file_version_id' => 61, 'sort_order' => 0, 'gdrive_file_id' => '', 'is_encrypted' => 0, 'original_filename' => 'draft-reading.pdf', 'url' => '', 'context' => 'reading', 'custom_title' => 'Draft Reading', 'description' => 'Working material text', 'document_options' => null, 'subtitle_version_id' => 0 ],
    [ 'id' => 52, 'course_id' => 11, 'syllabus_id' => 31, 'library_item_id' => 0, 'file_version_id' => 62, 'sort_order' => 0, 'gdrive_file_id' => '', 'is_encrypted' => 0, 'original_filename' => 'handout.pdf', 'url' => '', 'context' => 'reading', 'custom_title' => 'Session Handout', 'description' => 'Working handout text', 'document_options' => null, 'subtitle_version_id' => 0 ],
];
$wpdb->track_rows = [
    [ 'id' => 71, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 31, 'role' => 'main', 'dub_mode' => '', 'language_code' => 'en', 'timeline_group' => 'original', 'label' => '', 'readiness_status' => 'ready', 'is_default' => 1, 'sort_order' => 0, 'announce_on_publish' => 1, 'source_hash' => '' ],
    [ 'id' => 72, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 31, 'role' => 'dub', 'dub_mode' => 'alternate_audio', 'language_code' => 'de', 'timeline_group' => 'original', 'label' => '', 'readiness_status' => 'draft', 'is_default' => 0, 'sort_order' => 1, 'announce_on_publish' => 1, 'source_hash' => '' ],
    [ 'id' => 73, 'course_id' => 11, 'entity_type' => 'attachment', 'entity_id' => 51, 'role' => 'main', 'dub_mode' => '', 'language_code' => 'en', 'timeline_group' => 'original', 'label' => '', 'readiness_status' => 'ready', 'is_default' => 1, 'sort_order' => 0, 'announce_on_publish' => 1, 'source_hash' => '' ],
];
$wpdb->source_rows = [
    [ 'id' => 81, 'track_id' => 71, 'provider' => 'library', 'provider_ref' => '', 'library_version_id' => 91, 'source_url' => '', 'readiness_status' => 'ready', 'source_hash' => '', 'provider_managed' => 0, 'is_default' => 1 ],
    [ 'id' => 82, 'track_id' => 72, 'provider' => 'library', 'provider_ref' => '', 'library_version_id' => 92, 'source_url' => '', 'readiness_status' => 'ready', 'source_hash' => '', 'provider_managed' => 0, 'is_default' => 1 ],
    [ 'id' => 83, 'track_id' => 71, 'provider' => 'library', 'provider_ref' => '', 'library_version_id' => 93, 'source_url' => '', 'readiness_status' => 'draft', 'source_hash' => '', 'provider_managed' => 0, 'is_default' => 0 ],
    [ 'id' => 84, 'track_id' => 73, 'provider' => 'youtube', 'provider_ref' => 'YOUTUBEID11', 'library_version_id' => 0, 'source_url' => '', 'readiness_status' => 'ready', 'source_hash' => '', 'provider_managed' => 0, 'is_default' => 1 ],
];
$wpdb->version_rows = [
	array(
		'id'                => 91,
		'original_filename' => 'canonical-session.bin',
		'source_type'       => 'local_file',
		'source_value'      => '',
		'file_type'         => 'arbitrary',
		'version_role'      => 'document',
		'readiness_status'  => 'ready',
	),
    [ 'id' => 41, 'original_filename' => 'session.mp4', 'source_type' => 'local_file', 'source_value' => '', 'file_type' => 'video/mp4', 'version_role' => 'main', 'readiness_status' => 'ready' ],
    [ 'id' => 42, 'original_filename' => 'session.vtt', 'source_type' => 'local_file', 'source_value' => '', 'file_type' => 'text/vtt', 'version_role' => 'subtitle', 'readiness_status' => 'ready' ],
];
IARF_LMS_Publication_Service::$snapshots = array(
	12 => array(
		'course'                 => array(
			'id'                   => 12,
			'slug'                 => 'published-course',
			'title'                => 'Published Title',
			'description'          => 'Published description',
			'type'                 => 'self-paced',
			'access_mode'          => 'members',
			'requires_enrollment'  => 0,
			'public_preview'       => 0,
			'image_url'            => '',
			'image_attachment_id'  => 0,
			'image_thumbnail_path' => '',
			'image_position_x'     => 50,
			'image_position_y'     => 50,
			'timezone'             => 'UTC',
			'source_language'      => 'en',
			'content_revision'     => 4,
			'max_enrollment'       => 0,
		),
		'syllabus'               => array(),
		'attachments'            => array(),
		'languages'              => array(),
		'localizations'          => array(),
		'media_tracks'           => array(),
		'course_relationships'   => array(
			'contributors' => array(),
			'organisers'   => array(),
		),
		'syllabus_relationships' => array(),
	),
);

// Active grant for the read-model sections below.
$GLOBALS['test_current_user'] = 501;
$service->grant_access( 11, 502, 501, 7 );

/**
 * Assert the entity response contains no stored or derived media aliases.
 *
 * @param object|array $entity Entity response.
 * @param string       $message Failure description.
 */
function assert_preview_media_aliases_absent( $entity, $message ) {
	$aliases = array( 'file_version_id', 'subtitle_version_id', 'youtube_id', 'gdrive_file_id', 'subtitle_gdrive_id', 'is_encrypted', 'subtitle_language', 'media_url', 'subtitle_url' );
	assert_preview( array() === array_intersect_key( (array) $entity, array_fill_keys( $aliases, true ) ), $message );
}

// 11. Projection reads the working draft only for managers and live grantees.
$projection = new IARF_LMS_Course_Projection_Service();
$GLOBALS['test_current_user'] = 502;
$recording_course_before = $wpdb->courses[11];
$recording_syllabus_before = $wpdb->syllabus_rows;
$wpdb->courses[11]['recording_plan'] = 'not_planned';
$wpdb->syllabus_rows[0]['recording_plan'] = 'planned';
$wpdb->syllabus_rows[] = [
	'id' => 32, 'course_id' => 11, 'parent_id' => 31, 'slug' => 'draft-occurrence', 'title' => 'Draft Occurrence',
	'description' => '', 'sort_order' => 0, 'calendar_event_id' => 0, 'file_version_id' => 0, 'subtitle_version_id' => 0,
	'gdrive_file_id' => '', 'subtitle_gdrive_id' => '', 'subtitle_language' => 'en', 'is_encrypted' => 0,
	'original_filename' => '', 'youtube_id' => '', 'zoom_mode' => 'none', 'zoom_meeting_id' => '',
	'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '', 'duration_minutes' => 60,
	'publish_to_calendar' => 0, 'reminder_sent' => 0, 'start_date' => null, 'recording_plan' => 'inherit',
];
$grantee_draft = $projection->get_course( 11, 502, 'working_draft' );
assert_preview( is_object( $grantee_draft ), 'grantee draft preview did not project' );
assert_preview( 'Draft Course Title' === $grantee_draft->title, 'grantee preview did not read the working title' );
assert_preview( true === $grantee_draft->is_draft_preview && true === $grantee_draft->read_only_preview, 'grantee preview flags are wrong' );
assert_preview( true === $grantee_draft->capabilities['can_view_content'], 'preview response did not carry content visibility' );
assert_preview( false === $grantee_draft->capabilities['can_manage_course'] && empty( $grantee_draft->capabilities['can_edit_source_subtitles'] ), 'preview response conferred edit ability' );
assert_preview( 'Draft Session Title' === $grantee_draft->syllabus[0]->title && 'Working draft session text' === $grantee_draft->syllabus[0]->description, 'grantee preview did not read working syllabus text' );
assert_preview(
	'planned' === $grantee_draft->syllabus[0]->occurrences[0]->effective_recording_plan
	&& 'session' === $grantee_draft->syllabus[0]->occurrences[0]->recording_plan_source,
	'direct course projection did not resolve an inherited occurrence from its explicit session policy'
);
assert_preview_media_aliases_absent( $grantee_draft->syllabus[0], 'grantee draft projection emitted obsolete media aliases' );
assert_preview( ! isset( $grantee_draft->syllabus[0]->youtube_id ) && ! isset( $grantee_draft->syllabus[0]->gdrive_file_id ) && ! isset( $grantee_draft->syllabus[0]->zoom_join_url ) && ! isset( $grantee_draft->manager_user_id ), 'grantee projection leaked provider or manager metadata' );
assert_preview( 'canonical-session.bin' === $grantee_draft->syllabus[0]->original_filename && 91 === $grantee_draft->_iarf_working_media_tracks[0]['sources'][0]['library_version_id'], 'grantee projection lost canonical filename or source data to flat version 41' );
assert_preview( ! isset( $grantee_draft->course_materials[0]->file_version_id ) && ! isset( $grantee_draft->course_materials[0]->download_url ), 'fileless canonical attachment revived flat version 61 delivery' );
$wpdb->courses[11] = $recording_course_before;
$wpdb->syllabus_rows = $recording_syllabus_before;
$GLOBALS['test_current_user'] = 501;
$manager_draft = $projection->get_course( 11, 501, 'working_draft' );
assert_preview( true === $manager_draft->is_draft_preview && false === $manager_draft->read_only_preview, 'manager preview flags are wrong' );
assert_preview( 'Draft Course Title' === $manager_draft->title, 'manager preview did not read the working draft' );
$GLOBALS['test_current_user'] = 503;
assert_preview( is_wp_error( $projection->get_course( 11, 503, 'working_draft' ) ), 'outsider projected the working draft' );
assert_preview( is_wp_error( $projection->get_course( 11, 502, 'sneaky' ) ), 'unknown view projected instead of failing' );
$GLOBALS['test_current_user'] = 502;
assert_preview( null === $projection->get_course( 11, 502, '' ), 'grantee default read leaked the draft' );
$published_default = $projection->get_course( 12, 502, '' );
assert_preview( is_object( $published_default ) && 'Published Title' === $published_default->title && false === $published_default->is_draft_preview, 'default published read regressed' );

// A required unavailable snapshot must never become a working course read.
$projection_last_good         = IARF_LMS_Publication_Service::$snapshots[12];
$projection_invalid_snapshots = array(
	null,
	array(),
	'not-a-snapshot',
	array_replace( $projection_last_good, array( 'course' => array( 'id' => 13 ) ) ),
	array_replace( $projection_last_good, array( 'course' => array( 'id' => '12bad' ) ) ),
	array_replace( $projection_last_good, array( 'course' => array( 'id' => true ) ) ),
	array_diff_key( $projection_last_good, array( 'attachments' => true ) ),
	array_replace(
		$projection_last_good,
		array(
			'syllabus' => array(
				'named' => array(
					'id'        => 21,
					'course_id' => 12,
				),
			),
		)
	),
	array_replace(
		$projection_last_good,
		array(
			'attachments' => array(
				array(
					'id'        => 31,
					'course_id' => 13,
				),
			),
		)
	),
	array_replace( $projection_last_good, array( 'syllabus' => array( array( 'course_id' => 12 ) ) ) ),
	array_replace( $projection_last_good, array( 'media_tracks' => new stdClass() ) ),
);
foreach ( $projection_invalid_snapshots as $projection_invalid_snapshot ) {
	IARF_LMS_Publication_Service::$snapshots[12] = $projection_invalid_snapshot;
	$wpdb->download_reads                        = array_fill_keys( array_keys( $wpdb->download_reads ), 0 );
	$projection_refused                          = $projection->get_course( 12, 502, '' );
	assert_preview( is_wp_error( $projection_refused ) && 503 === $projection_refused->get_error_data()['status'], 'invalid published projection reached working content' );
	assert_preview( 0 === array_sum( $wpdb->download_reads ), 'invalid published projection read mutable children or tracks' );
}
IARF_LMS_Publication_Service::$snapshots[12]       = $projection_last_good;
IARF_LMS_Publication_Service::$throw_snapshot_read = true;
assert_preview( is_wp_error( $projection->get_course( 12, 502, '' ) ), 'throwing published projection read escaped its unavailable boundary' );
// Managers and authorized draft previews retain their established working path.
assert_preview( ! is_wp_error( $projection->get_course( 12, 501, '' ) ), 'manager was forced through an unavailable published snapshot' );
assert_preview( ! is_wp_error( $projection->get_course( 11, 502, 'working_draft' ) ), 'authorized draft preview was forced through a published snapshot' );
IARF_LMS_Publication_Service::$throw_snapshot_read = false;
IARF_LMS_Publication_Service::$fail_snapshot_read  = true;
assert_preview( is_wp_error( $projection->get_course( 12, 502, '' ) ), 'failed published projection SQL reached working content' );
IARF_LMS_Publication_Service::$fail_snapshot_read = false;
$wpdb->last_error                                 = '';
$projection_historical                            = $projection_last_good;
unset( $projection_historical['media_tracks'] );
$projection_historical['course']['id']       = '00012';
IARF_LMS_Publication_Service::$snapshots[12] = $projection_historical;
$projection_historical_read                  = $projection->get_course( 12, 502, '' );
assert_preview( ! is_wp_error( $projection_historical_read ) && 'Published Title' === $projection_historical_read->title, 'historical immutable snapshot or decimal string identity was rejected' );
assert_preview( array() === $projection_historical_read->_iarf_published_media_tracks, 'historical projection fetched working media tracks' );
IARF_LMS_Publication_Service::$snapshots[12] = $projection_last_good;

// Canonical projection batching uses snapshot pins, never working tracks or mirrors.
$metadata_versions_before = $wpdb->version_rows;
foreach ( array( 10, 25, 50 ) as $entity_count ) {
	$snapshot                 = $projection_last_good;
	$snapshot['syllabus']     = array();
	$snapshot['attachments']  = array();
	$snapshot['media_tracks'] = array();
	$wpdb->version_rows       = array();
	$expected_ids             = array();
	foreach ( range( 0, $entity_count - 1 ) as $index ) {
		$entity_id                 = 100 + $index;
		$media_id                  = 700 + $index % 3;
		$attachment_id             = 200 + $index;
		$attachment_version        = 900 + $index % 2;
		$snapshot['syllabus'][]    = array_replace(
			$wpdb->syllabus_rows[0],
			array(
				'id'                  => $entity_id,
				'course_id'           => 12,
				'parent_id'           => 1 === $index ? 100 : 0,
				'file_version_id'     => 9999,
				'subtitle_version_id' => 9998,
				'original_filename'   => 'obsolete.mp4',
				'subtitle_filename'   => 'obsolete.vtt',
				'media_url'           => 'https://example.test/obsolete-media',
				'subtitle_url'        => 'https://example.test/obsolete-subtitle',
				'youtube_id'          => 'obsolete-youtube',
				'gdrive_file_id'      => 'obsolete-drive',
				'subtitle_language'   => 'obsolete',
			)
		);
		$snapshot['attachments'][] = array_replace(
			$wpdb->attachment_rows[0],
			array(
				'id'                  => $attachment_id,
				'course_id'           => 12,
				'syllabus_id'         => 1 === $index ? 101 : 0,
				'file_version_id'     => 9999,
				'original_filename'   => 'obsolete.pdf',
				'download_url'        => 'https://example.test/obsolete',
				'media_url'           => 'https://example.test/obsolete-media',
				'subtitle_url'        => 'https://example.test/obsolete-subtitle',
				'subtitle_version_id' => 9998,
				'youtube_id'          => 'obsolete-youtube',
				'gdrive_file_id'      => 'obsolete-drive',
			)
		);
		foreach ( array( array( 'syllabus', $entity_id, 0 === $index % 2 ? 'main' : 'dub', $media_id ), array( 'syllabus', $entity_id, 'subtitle', 800 ), array( 'attachment', $attachment_id, 'main', $attachment_version ) ) as $selected ) {
			[ $projection_entity_type, $projection_entity_id, $projection_media_role, $projection_version ] = $selected;
			$snapshot['media_tracks'][]          = array(
				'course_id'        => 12,
				'entity_type'      => $projection_entity_type,
				'entity_id'        => $projection_entity_id,
				'role'             => $projection_media_role,
				'readiness_status' => 'ready',
				'is_default'       => true,
				'sources'          => array(
					array(
						'library_version_id' => $projection_version,
						'readiness_status'   => 'ready',
						'is_default'         => true,
					),
				),
			);
			$expected_ids[ $projection_version ] = $projection_version;
		}
	}
	foreach ( $expected_ids as $projection_entity_id ) {
		$wpdb->version_rows[] = array(
			'id'                => $projection_entity_id,
			'original_filename' => 'canonical-' . $projection_entity_id . '.bin',
		);
	}
	// A conflicting same-entity track from another course cannot enter the index.
	array_unshift(
		$snapshot['media_tracks'],
		array_replace(
			$snapshot['media_tracks'][0],
			array(
				'course_id' => 11,
				'sources'   => array(
					array(
						'library_version_id' => 9999,
						'readiness_status'   => 'ready',
					),
				),
			)
		)
	);
	IARF_LMS_Publication_Service::$snapshots[12] = $snapshot;
	$track_reads_before                          = $wpdb->download_reads['media_tracks'];
	$metadata_reads_before                       = $wpdb->version_metadata_reads;
	$projected                                   = $projection->get_course( 12, 502 );
	assert_preview( ! is_wp_error( $projected ) && 1 === $wpdb->version_metadata_reads - $metadata_reads_before, 'canonical snapshot projection exceeded one metadata query for ' . $entity_count . ' entities' );
	assert_preview( $track_reads_before === $wpdb->download_reads['media_tracks'], 'public snapshot projection consulted mutable tracks' );
	assert_preview( 'canonical-700.bin' === $projected->syllabus[0]->original_filename && 'canonical-800.bin' === $projected->syllabus[0]->subtitle_filename, 'canonical main/subtitle pins or names lost to mirrors' );
	assert_preview( 'canonical-701.bin' === $projected->syllabus[0]->occurrences[0]->original_filename, 'canonical dub occurrence lost its media projection' );
	assert_preview( 'canonical-900.bin' === $projected->course_materials[0]->original_filename && ! isset( $projected->course_materials[0]->gdrive_file_id ), 'canonical attachment pins or names lost to mirrors' );
	assert_preview( $snapshot['media_tracks'] === $projected->_iarf_published_media_tracks, 'projection changed the immutable canonical tracks' );
	assert_preview_media_aliases_absent( $projected->syllabus[0], 'syllabus media aliases leaked' );
	assert_preview_media_aliases_absent( $projected->syllabus[0]->occurrences[0], 'occurrence media aliases leaked' );
	assert_preview_media_aliases_absent( $projected->course_materials[0], 'attachment media aliases leaked' );
	foreach ( array( array(), array( array_replace( $snapshot['media_tracks'][1], array( 'readiness_status' => 'failed' ) ) ), array( 'malformed-row' ) ) as $unavailable_tracks ) {
		IARF_LMS_Publication_Service::$snapshots[12]['media_tracks'] = $unavailable_tracks;
		$metadata_reads_before                                       = $wpdb->version_metadata_reads;
		$without_media = $projection->get_course( 12, 502 );
		assert_preview( ! is_wp_error( $without_media ) && '' === $without_media->syllabus[0]->original_filename, 'missing/unready/malformed canonical snapshot revived syllabus mirrors' );
		assert_preview_media_aliases_absent( $without_media->syllabus[0], 'fileless syllabus retained historical aliases' );
		assert_preview_media_aliases_absent( $without_media->course_materials[0], 'fileless attachment retained historical aliases' );
		assert_preview( $metadata_reads_before === $wpdb->version_metadata_reads && ! isset( $without_media->course_materials[0]->file_version_id ) && ! isset( $without_media->course_materials[0]->download_url ), 'fileless projection read metadata or revived attachment delivery' );
	}
	IARF_LMS_Publication_Service::$snapshots[12] = $snapshot;
	$snapshot['course']['access_mode']           = 'enrollment';
	$snapshot['course']['requires_enrollment']   = 1;
	IARF_LMS_Publication_Service::$snapshots[12] = $snapshot;
	$metadata_reads_before                       = $wpdb->version_metadata_reads;
	$overview                                    = $projection->get_course( 12, 0 );
	assert_preview( ! is_wp_error( $overview ) && empty( $overview->capabilities['can_view_content'] ) && array() === $overview->course_materials && ! isset( $overview->syllabus[0]->file_version_id, $overview->syllabus[0]->media_url, $overview->syllabus[0]->subtitle_filename ), 'overview leaked canonical media aliases' );
	assert_preview( $metadata_reads_before === $wpdb->version_metadata_reads && $track_reads_before === $wpdb->download_reads['media_tracks'], 'overview queried canonical tracks or Library metadata' );
}
IARF_LMS_Publication_Service::$snapshots[12] = $projection_last_good;
$wpdb->version_rows                          = $metadata_versions_before;
$GLOBALS['test_current_user']                = 502;
foreach ( array( 'fail_media_track_read', 'malform_media_track_result', 'fail_version_metadata', 'malform_version_metadata' ) as $fault ) {
	$wpdb->{$fault} = true;
	$refused        = $projection->get_course( 11, 502, 'working_draft' );
	assert_preview( is_wp_error( $refused ) && 'course_media_unavailable' === $refused->get_error_code() && 503 === $refused->get_error_data()['status'], 'required canonical projection fault did not fail closed: ' . $fault );
	$wpdb->{$fault}   = false;
	$wpdb->last_error = '';
}

// 12. Controller course reads: working content with public reads ON and OFF,
// public-safe shape, no editor internals, no-store on preview only.
$controller_reflection = new ReflectionClass( 'IARF_LMS_API_Controller' );
$controller = $controller_reflection->newInstanceWithoutConstructor();
$set_controller_service = static function ( $controller, $property, $value ) {
    $ref = new ReflectionProperty( 'IARF_LMS_API_Controller', $property );
    $ref->setAccessible( true );
    $ref->setValue( $controller, $value );
};
$set_controller_service( $controller, 'course_service', new IARF_Course_Service() );
$set_controller_service( $controller, 'localization_service', new IARF_LMS_Localization_Service() );
$set_controller_service( $controller, 'publication_service', new IARF_LMS_Publication_Service() );
// Migration-pending reads must not serialize service-only snapshot/working inputs.
$pending_read_preimage = wp_json_encode( array( $wpdb->courses, $wpdb->syllabus_rows, $wpdb->attachment_rows, $wpdb->track_rows, $wpdb->source_rows, IARF_LMS_Publication_Service::$snapshots ) );
$pending_options       = $GLOBALS['test_options'];
$pending_user          = $GLOBALS['test_current_user'];
$GLOBALS['test_options']['iarf_lms_localization_migration_pending'] = '1';
$wpdb->translator_assignments['11:503']                             = true;
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
foreach ( array( array( 501, 11, 'working_draft' ), array( 503, 11, '' ), array( 502, 11, 'working_draft' ), array( 502, 12, '' ) ) as $pending_read ) {
	$GLOBALS['test_current_user'] = $pending_read[0];
	$pending_response             = $controller->get_course(
		new WP_REST_Request(
			'GET',
			array(
				'id'   => $pending_read[1],
				'view' => $pending_read[2],
			)
		)
	);
	assert_preview( $pending_response instanceof WP_REST_Response, 'pending migration changed an admitted course read' );
	$pending_body = $pending_response->get_data();
	foreach ( array_keys( get_object_vars( $pending_body ) ) as $pending_field ) {
		assert_preview( ! str_starts_with( $pending_field, '_iarf_' ), 'pending migration exposed a private detail input' );
	}
}
unset( $wpdb->translator_assignments['11:503'] );
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
$set_controller_service(
	$controller,
	'course_service',
	new class() extends IARF_Course_Service {
		/**
		 * Supply synthetic projection outputs to the real catalogue controller.
		 *
		 * @param string     $scope Unused inherited scope.
		 * @param int        $user_id Unused inherited principal.
		 * @param array      $options Unused inherited projection options.
		 * @param array|null $course_records Unused inherited record output.
		 * @return array Synthetic catalogue outputs.
		 */
		public function get_courses( $scope, $user_id, array $options = array(), ?array &$course_records = null ) {
			unset( $scope, $user_id, $options, $course_records );
			return array(
				(object) array(
					'id'                            => 12,
					'title'                         => 'Published Title',
					'_iarf_published_languages'     => array(),
					'_iarf_published_localizations' => array(),
					'_iarf_published_media_tracks'  => array( array( 'sources' => array( array( 'provider_ref' => 'private-snapshot-provider' ) ) ) ),
					'_iarf_published_syllabus'      => array(),
				),
				(object) array(
					'id'                         => 11,
					'title'                      => 'Draft Course Title',
					'_iarf_working_media_tracks' => array( array( 'sources' => array( array( 'provider_ref' => 'private-working-provider' ) ) ) ),
				),
			);
		}
	}
);
$pending_catalogue = $controller->get_courses( new WP_REST_Request( 'GET', array() ) )->get_data();
assert_preview( array( 12, 11 ) === array_column( $pending_catalogue, 'id' ), 'pending catalogue changed projected course identities' );
foreach ( $pending_catalogue as $pending_course ) {
	foreach ( array_keys( get_object_vars( $pending_course ) ) as $pending_field ) {
		assert_preview( ! str_starts_with( $pending_field, '_iarf_' ), 'pending migration exposed a private catalogue input' );
	}
}
assert_preview( 0 === strcmp( $pending_read_preimage, wp_json_encode( array( $wpdb->courses, $wpdb->syllabus_rows, $wpdb->attachment_rows, $wpdb->track_rows, $wpdb->source_rows, IARF_LMS_Publication_Service::$snapshots ) ) ), 'pending-migration response reads altered stored source data' );
$set_controller_service( $controller, 'course_service', new IARF_Course_Service() );
$GLOBALS['test_options']      = $pending_options;
$GLOBALS['test_current_user'] = $pending_user;
// Translator allow-list preserves the private handoff only until localization consumes it.
$wpdb->translator_assignments['11:503'] = true;
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
$GLOBALS['test_current_user']           = 503;
$rest_recording_course_before = $wpdb->courses[11];
$rest_recording_syllabus_before = $wpdb->syllabus_rows;
$wpdb->courses[11]['recording_plan'] = 'not_planned';
$wpdb->syllabus_rows[0]['recording_plan'] = 'planned';
$wpdb->syllabus_rows[] = [
	'id' => 32, 'course_id' => 11, 'parent_id' => 31, 'slug' => 'draft-occurrence', 'title' => 'Draft Occurrence',
	'description' => '', 'sort_order' => 0, 'calendar_event_id' => 0, 'file_version_id' => 0, 'subtitle_version_id' => 0,
	'gdrive_file_id' => '', 'subtitle_gdrive_id' => '', 'subtitle_language' => 'en', 'is_encrypted' => 0,
	'original_filename' => '', 'youtube_id' => '', 'zoom_mode' => 'none', 'zoom_meeting_id' => '',
	'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '', 'duration_minutes' => 60,
	'publish_to_calendar' => 0, 'reminder_sent' => 0, 'start_date' => null, 'recording_plan' => 'inherit',
];
$track_reads_before                     = $wpdb->download_reads['media_tracks'];
$translator_projection                  = $projection->get_course( 11, 503 );
assert_preview( ! is_wp_error( $translator_projection ) && 1 === $wpdb->download_reads['media_tracks'] - $track_reads_before && isset( $translator_projection->_iarf_working_media_tracks ), 'translator working projection lost its checked one-read cache handoff' );
assert_preview( 'planned' === $translator_projection->syllabus[0]->occurrences[0]->effective_recording_plan && 'session' === $translator_projection->syllabus[0]->occurrences[0]->recording_plan_source, 'translator direct projection lost nearest-parent recording-plan inheritance' );
assert_preview( ! isset( $translator_projection->course_materials[0]->download_url ) || '' === $translator_projection->course_materials[0]->download_url, 'translator invented download eligibility for fileless material' );
$translator_enriched = ( new IARF_LMS_Localization_Service() )->enrich_course_response( $translator_projection, 'en', true );
assert_preview( 1 === $wpdb->download_reads['media_tracks'] - $track_reads_before && ! property_exists( $translator_enriched, '_iarf_working_media_tracks' ) && ! empty( $translator_enriched->media_tracks ), 'translator enrichment reread tracks or leaked private handoff' );
$coverage_service    = new IARF_LMS_Localization_Service();
$coverage_read_count = $wpdb->download_reads['media_tracks'];
$ready_coverage      = $coverage_service->get_course_languages( 11, true, $translator_enriched->media_tracks );
assert_preview( ! empty( $ready_coverage[0]['audio'] ) && 1 === $ready_coverage[0]['source_recording_count'], 'prefetched ready canonical main did not supply source coverage' );
foreach ( array(
	array(),
	array_map(
		static function ( $track ) {
			$track['readiness_status'] = 'draft';
			return $track;
		},
		$translator_enriched->media_tracks
),
	array_map(
		static function ( $track ) {
			$track['sources'] = array_map(
				static function ( $source ) {
					$source['readiness_status'] = 'failed';
					return $source;
				},
				$track['sources']
			);
			return $track; },
		$translator_enriched->media_tracks
	),
) as $unready_coverage_tracks ) {
	$coverage = $coverage_service->get_course_languages( 11, true, $unready_coverage_tracks );
	assert_preview( empty( $coverage[0]['audio'] ) && 0 === $coverage[0]['source_recording_count'], 'empty/draft/unready prefetched media restored recording coverage' );
}
assert_preview( $coverage_read_count === $wpdb->download_reads['media_tracks'], 'prefetched language coverage reread compact mutable tracks' );
$track_reads_before  = $wpdb->download_reads['media_tracks'];
$translator_response = $controller->get_course( new WP_REST_Request( 'GET', array( 'id' => 11 ) ) );
$translator_body     = $translator_response->get_data();
assert_preview( 1 === $wpdb->download_reads['media_tracks'] - $track_reads_before && ! property_exists( $translator_body, '_iarf_working_media_tracks' ), 'translator API repeated working read or exposed private cache' );
assert_preview( 'planned' === $translator_body->syllabus[0]->occurrences[0]->effective_recording_plan && 'session' === $translator_body->syllabus[0]->occurrences[0]->recording_plan_source, 'REST course projection lost nearest-parent recording-plan inheritance' );
foreach ( $translator_body->media_tracks as $track ) {
	assert_preview( in_array( $track['language_code'], array( 'en', 'de' ), true ) && in_array( $track['role'], array( 'main', 'dub', 'subtitle', 'transcript' ), true ), 'translator formatting escaped language/role authority' );
	foreach ( $track['sources'] as $source ) {
		assert_preview( ! isset( $source['provider_ref'], $source['library_version_id'], $source['source_hash'] ), 'translator formatting exposed raw provider/source identity' );
	}
}
$wpdb->courses[11] = $rest_recording_course_before;
$wpdb->syllabus_rows = $rest_recording_syllabus_before;
unset( $wpdb->translator_assignments['11:503'] );
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
foreach ( [ true, false ] as $public_reads ) {
    $GLOBALS['test_public_reads'] = $public_reads;
    $GLOBALS['test_current_user'] = 502;
	$track_reads_before           = $wpdb->download_reads['media_tracks'];
    $response = $controller->get_course( new WP_REST_Request( 'GET', [ 'id' => 11, 'view' => 'working_draft' ] ) );
	assert_preview( 1 === $wpdb->download_reads['media_tracks'] - $track_reads_before, 'draft course and localization did not share one working track read' );
    assert_preview( $response instanceof WP_REST_Response, 'preview course read did not respond' );
    $preview_body = $response->get_data();
	assert_preview_media_aliases_absent( $preview_body->syllabus[0], 'preview API emitted retired syllabus media aliases' );
	assert_preview_media_aliases_absent( $preview_body->course_materials[0], 'preview API emitted retired attachment media aliases' );
    assert_preview( 'Draft Course Title' === $preview_body->title, 'preview lost working text with public reads ' . ( $public_reads ? 'on' : 'off' ) );
    assert_preview( ! empty( $preview_body->media_tracks ), 'preview lost working media with public reads ' . ( $public_reads ? 'on' : 'off' ) );
    $track_roles = array_column( array_map( static function ( $track ) { return (array) $track; }, (array) $preview_body->media_tracks ), 'role' );
    assert_preview( in_array( 'main', $track_roles, true ), 'working main track missing from preview' );
    $main_track = null;
    foreach ( (array) $preview_body->media_tracks as $track ) {
        $track = (array) $track;
        if ( 'main' === ( $track['role'] ?? '' ) && 31 === (int) ( $track['entity_id'] ?? 0 ) ) { $main_track = $track; break; }
    }
    assert_preview( null !== $main_track, 'working syllabus track missing from preview' );
    assert_preview( false !== strpos( (string) ( $main_track['sources'][0]['source_url'] ?? '' ), 'free-library/v1/downloads/version/91' ), 'local/Drive working delivery URL missing from preview' );
	assert_preview( false !== strpos( (string) $main_track['sources'][0]['source_url'], 'view=working_draft' ) && false !== strpos( (string) $main_track['sources'][0]['source_url'], 'lms_course_id=11' ), 'preview detail lost explicit delivery authority context' );
    $youtube_track = null;
    foreach ( (array) $preview_body->media_tracks as $track ) {
        $track = (array) $track;
        if ( 51 === (int) ( $track['entity_id'] ?? 0 ) ) { $youtube_track = $track; break; }
    }
    assert_preview( null !== $youtube_track && 'YOUTUBEID11' === (string) ( $youtube_track['sources'][0]['provider_ref'] ?? '' ), 'YouTube working track missing from preview' );
    assert_preview( ! isset( $preview_body->localizations ) && ! isset( $preview_body->candidate_revision_id ) && ! isset( $preview_body->active_publication_revision_id ), 'preview exposed editor internals' );
    $preview_json = wp_json_encode( $preview_body );
    assert_preview( false === strpos( (string) $preview_json, 'drive-2' ) && false === strpos( (string) $preview_json, 'drive-3' ) && false === strpos( (string) $preview_json, 'drive-4' ) && false === strpos( (string) $preview_json, 'drive-5' ), 'preview response leaked Drive file identities' );
    assert_preview( false === strpos( (string) $preview_json, '"zoom_join_url"' ) && false === strpos( (string) $preview_json, '"zoom_meeting_id"' ) && false === strpos( (string) $preview_json, '"youtube_id"' ) && false === strpos( (string) $preview_json, '"gdrive_file_id"' ) && false === strpos( (string) $preview_json, '"manager_user_id"' ), 'preview response leaked provider or manager metadata keys' );
    assert_preview( 'no-store, private' === ( $response->get_headers()['Cache-Control'] ?? '' ), 'preview course read is storable' );
}
$GLOBALS['test_public_reads'] = true;
$GLOBALS['test_current_user'] = 502;
$plain_response = $controller->get_course( new WP_REST_Request( 'GET', [ 'id' => 12 ] ) );
assert_preview( $plain_response instanceof WP_REST_Response && 'Published Title' === $plain_response->get_data()->title, 'plain published read regressed' );
assert_preview( ! isset( $plain_response->get_headers()['Cache-Control'] ), 'plain published read carries preview cache headers' );
assert_preview( false === (bool) ( $plain_response->get_data()->is_draft_preview ?? false ), 'plain read flagged as preview' );
IARF_LMS_Publication_Service::$snapshots[12] = null;
$wpdb->download_reads                        = array_fill_keys( array_keys( $wpdb->download_reads ), 0 );
$unavailable_response                        = $controller->get_course( new WP_REST_Request( 'GET', array( 'id' => 12 ) ) );
assert_preview( is_wp_error( $unavailable_response ) && 'published_snapshot_unavailable' === $unavailable_response->get_error_code() && 503 === $unavailable_response->get_error_data()['status'], 'REST replaced unavailable published content with a working projection' );
assert_preview( 0 === array_sum( $wpdb->download_reads ), 'REST unavailable projection read mutable children or tracks' );
IARF_LMS_Publication_Service::$snapshots[12] = $projection_last_good;
$GLOBALS['test_current_user'] = 0;
$anonymous_response = $controller->get_course( new WP_REST_Request( 'GET', [ 'id' => 12 ] ) );
assert_preview( $anonymous_response instanceof WP_REST_Response && 'Published Title' === $anonymous_response->get_data()->title, 'anonymous published read regressed' );
$GLOBALS['test_current_user'] = 503;
$denied_response = $controller->get_course( new WP_REST_Request( 'GET', [ 'id' => 11, 'view' => 'working_draft' ] ) );
assert_preview( is_wp_error( $denied_response ) && 403 === $denied_response->get_error_data()['status'], 'outsider preview read was not denied' );

// 13. Controller media reads resolve working tracks, public-safe, no-store.
$GLOBALS['test_current_user'] = 502;
$media_response = $controller->get_media_tracks( new WP_REST_Request( 'GET', [ 'id' => 11, 'view' => 'working_draft' ] ) );
assert_preview( $media_response instanceof WP_REST_Response, 'preview media read did not respond' );
$media_body = $media_response->get_data();
assert_preview( true === ( $media_body['is_draft_preview'] ?? false ), 'media preview flag missing' );
assert_preview( 3 === count( (array) $media_body['media_tracks'] ), 'working tracks missing from preview media read' );
$media_json = str_replace( '\\/', '/', (string) wp_json_encode( $media_body ) );
assert_preview( false !== strpos( (string) $media_json, 'version/91' ) && false !== strpos( (string) $media_json, 'YOUTUBEID11' ), 'working delivery sources missing from preview media read' );
foreach ( $media_body['media_tracks'] as $preview_track ) {
	foreach ( $preview_track['sources'] as $preview_source ) {
		if ( ! empty( $preview_source['source_url'] ) ) {
			assert_preview( false !== strpos( $preview_source['source_url'], 'view=working_draft' ) && false !== strpos( $preview_source['source_url'], 'lms_course_id=11' ), 'media endpoint lost explicit preview delivery context' );
		}
	}
}
assert_preview( false === strpos( (string) $media_json, 'version/93' ), 'non-ready draft source leaked into preview media read' );
assert_preview( 'no-store, private' === ( $media_response->get_headers()['Cache-Control'] ?? '' ), 'preview media read is storable' );
$GLOBALS['test_current_user'] = 503;
assert_preview( is_wp_error( $controller->get_media_tracks( new WP_REST_Request( 'GET', [ 'id' => 11, 'view' => 'working_draft' ] ) ) ), 'outsider preview media read passed' );
$GLOBALS['test_current_user'] = 502;
$plain_media = $controller->get_media_tracks( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) );
assert_preview( $plain_media instanceof WP_REST_Response && [] === (array) $plain_media->get_data()['media_tracks'], 'default media read leaked working tracks' );

// 14. Child download gates serve working rows only with a live grant.
$GLOBALS['test_current_user'] = 502;
$track_reads_before           = $wpdb->download_reads['media_tracks'];
$syllabus_target              = $child_service->get_syllabus_download_target( 11, 31, 'media', 502, 'working_draft' );
assert_preview( ! is_wp_error( $syllabus_target ) && '/free-library/v1/downloads/version/91' === ( $syllabus_target['route'] ?? '' ), 'grantee syllabus download did not prefer its ready typed Library version' );
assert_preview( array( 'inline' => 1 ) === ( $syllabus_target['query'] ?? null ), 'typed syllabus delivery lost inline routing' );
assert_preview( 1 === $wpdb->download_reads['media_tracks'] - $track_reads_before, 'working syllabus delivery must read its ordered tracks once' );
$GLOBALS['test_current_user'] = 503;
assert_preview( is_wp_error( $child_service->get_syllabus_download_target( 11, 31, 'media', 503, 'working_draft' ) ), 'outsider syllabus download passed' );
$GLOBALS['test_current_user'] = 502;
assert_preview( is_wp_error( $child_service->get_syllabus_download_target( 11, 31, 'media', 502, '' ) ), 'default syllabus download leaked the working version' );
$GLOBALS['test_current_user']               = 502;
$wpdb->source_rows[3]['library_version_id'] = 61;
$attachment_target                          = $child_service->get_attachment_download_target( 11, 51, 502, array( 'view' => 'working_draft' ) );
assert_preview( ! is_wp_error( $attachment_target ) && '/free-library/v1/downloads/version/61' === ( $attachment_target['route'] ?? '' ), 'grantee attachment download did not resolve the working version' );
$GLOBALS['test_current_user'] = 503;
assert_preview( is_wp_error( $child_service->get_attachment_download_target( 11, 51, 503, array( 'view' => 'working_draft' ) ) ), 'outsider attachment download passed' );

// Default syllabus downloads use ready typed sources in working editor contexts.
$GLOBALS['test_current_user'] = 501;
$manager_target               = $child_service->get_syllabus_download_target( 11, 31, 'media', 501 );
assert_preview( ! is_wp_error( $manager_target ) && '/free-library/v1/downloads/version/91' === ( $manager_target['route'] ?? '' ), 'course manager lost the working typed syllabus source' );
$wpdb->translator_assignments['11:503'] = true;
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
$GLOBALS['test_current_user']           = 503;
$translator_target                      = $child_service->get_syllabus_download_target( 11, 31, 'media', 503 );
assert_preview( ! is_wp_error( $translator_target ) && '/free-library/v1/downloads/version/91' === ( $translator_target['route'] ?? '' ), 'assigned translator lost the working typed syllabus source' );
unset( $wpdb->translator_assignments['11:503'] );
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();

// Declared reviewers read the working materials of the course in their language.
$wpdb->reviewer_assignments['11:504'] = true;
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
$GLOBALS['test_current_user'] = 504;
$reviewer_target              = $child_service->get_syllabus_download_target( 11, 31, 'media', 504 );
assert_preview( ! is_wp_error( $reviewer_target ) && '/free-library/v1/downloads/version/91' === ( $reviewer_target['route'] ?? '' ), 'declared reviewer was refused the working syllabus download' );
assert_preview( ! is_wp_error( $child_service->get_attachment_download_target( 11, 51, 504 ) ), 'declared reviewer was refused the working attachment download' );
// A reader of German gets the source subtitle, never the French working track.
$scoped_tracks    = $wpdb->track_rows;
$scoped_sources   = $wpdb->source_rows;
$wpdb->track_rows = array(
	array( 'id' => 75, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 31, 'role' => 'subtitle', 'dub_mode' => '', 'language_code' => 'fr', 'timeline_group' => 'original', 'label' => '', 'readiness_status' => 'ready', 'is_default' => 0, 'sort_order' => 1, 'announce_on_publish' => 1, 'source_hash' => '' ),
	array( 'id' => 76, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 31, 'role' => 'subtitle', 'dub_mode' => '', 'language_code' => 'en', 'timeline_group' => 'original', 'label' => '', 'readiness_status' => 'ready', 'is_default' => 0, 'sort_order' => 2, 'announce_on_publish' => 1, 'source_hash' => '' ),
);
$wpdb->source_rows = array(
	array( 'id' => 86, 'track_id' => 75, 'provider' => 'library', 'provider_ref' => '', 'library_version_id' => 95, 'source_url' => '', 'readiness_status' => 'ready', 'source_hash' => '', 'provider_managed' => 0, 'is_default' => 1 ),
	array( 'id' => 87, 'track_id' => 76, 'provider' => 'library', 'provider_ref' => '', 'library_version_id' => 96, 'source_url' => '', 'readiness_status' => 'ready', 'source_hash' => '', 'provider_managed' => 0, 'is_default' => 1 ),
);
$scoped_subtitle = $child_service->get_syllabus_download_target( 11, 31, 'subtitle', 504 );
assert_preview( ! is_wp_error( $scoped_subtitle ) && '/free-library/v1/downloads/version/96' === ( $scoped_subtitle['route'] ?? '' ), 'a German reader was offered a French working subtitle ahead of the source subtitle' );
$wpdb->track_rows  = $scoped_tracks;
$wpdb->source_rows = $scoped_sources;
unset( $wpdb->reviewer_assignments['11:504'] );
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();

$original_working_tracks      = $wpdb->track_rows;
$original_working_sources     = $wpdb->source_rows;
$wpdb->track_rows[]           = array(
	'id'                  => 74,
	'course_id'           => 11,
	'entity_type'         => 'syllabus',
	'entity_id'           => 31,
	'role'                => 'subtitle',
	'dub_mode'            => '',
	'language_code'       => 'en',
	'timeline_group'      => 'original',
	'label'               => '',
	'readiness_status'    => 'ready',
	'is_default'          => 1,
	'sort_order'          => 1,
	'announce_on_publish' => 1,
	'source_hash'         => '',
);
$wpdb->source_rows[]          = array(
	'id'                 => 85,
	'track_id'           => 74,
	'provider'           => 'library',
	'provider_ref'       => '',
	'library_version_id' => 94,
	'source_url'         => '',
	'readiness_status'   => 'ready',
	'source_hash'        => '',
	'provider_managed'   => 0,
	'is_default'         => 1,
);
$GLOBALS['test_current_user'] = 502;
$subtitle_target              = $child_service->get_syllabus_download_target( 11, 31, 'subtitle', 502, 'working_draft' );
assert_preview( ! is_wp_error( $subtitle_target ) && '/free-library/v1/downloads/version/94' === ( $subtitle_target['route'] ?? '' ), 'ready canonical subtitle did not take precedence over flat subtitle version 42' );
assert_preview( array( 'inline' => 1 ) === ( $subtitle_target['query'] ?? null ), 'subtitle delivery lost inline routing' );

// A failed or malformed working track read must not fall back to flat fields.
$wpdb->fail_media_track_read = true;
$wpdb->last_error            = '';
$track_reads_before          = $wpdb->download_reads['media_tracks'];
$failed_working_syllabus     = $child_service->get_syllabus_download_target( 11, 31, 'media', 502, 'working_draft' );
assert_preview( is_wp_error( $failed_working_syllabus ) && 'download_unavailable' === $failed_working_syllabus->get_error_code() && 503 === $failed_working_syllabus->get_error_data()['status'], 'working syllabus track SQL failure fell back to flat version 41' );
assert_preview( 1 === $wpdb->download_reads['media_tracks'] - $track_reads_before, 'failed working syllabus track read was repeated' );
$track_reads_before        = $wpdb->download_reads['media_tracks'];
$failed_working_attachment = $child_service->get_attachment_download_target( 11, 51, 502, array( 'view' => 'working_draft' ) );
assert_preview( is_wp_error( $failed_working_attachment ) && 'download_unavailable' === $failed_working_attachment->get_error_code() && 503 === $failed_working_attachment->get_error_data()['status'], 'working attachment track SQL failure fell back to flat version 61' );
assert_preview( 1 === $wpdb->download_reads['media_tracks'] - $track_reads_before, 'failed working attachment track read was repeated' );
$wpdb->fail_media_track_read      = false;
$wpdb->malform_media_track_result = true;
$malformed_working_tracks         = $child_service->get_syllabus_download_target( 11, 31, 'media', 502, 'working_draft' );
assert_preview( is_wp_error( $malformed_working_tracks ) && 'download_unavailable' === $malformed_working_tracks->get_error_code() && 503 === $malformed_working_tracks->get_error_data()['status'], 'malformed working track result was accepted' );
$wpdb->malform_media_track_result = false;

// A successful read with no ready typed source cannot revive either flat pointer.
$wpdb->track_rows     = array();
$wpdb->source_rows    = array();
$healthy_empty_tracks = $child_service->get_syllabus_download_target( 11, 31, 'media', 502, 'working_draft' );
assert_preview( is_wp_error( $healthy_empty_tracks ) && 'download_unavailable' === $healthy_empty_tracks->get_error_code() && 404 === $healthy_empty_tracks->get_error_data()['status'], 'healthy empty canonical tracks restored the flat syllabus version' );
$healthy_empty_subtitle = $child_service->get_syllabus_download_target( 11, 31, 'subtitle', 502, 'working_draft' );
assert_preview( is_wp_error( $healthy_empty_subtitle ) && 'download_unavailable' === $healthy_empty_subtitle->get_error_code() && 404 === $healthy_empty_subtitle->get_error_data()['status'], 'healthy empty canonical tracks restored the flat subtitle version' );
$healthy_empty_attachment = $child_service->get_attachment_download_target( 11, 51, 502, array( 'view' => 'working_draft' ) );
assert_preview( is_wp_error( $healthy_empty_attachment ) && 'download_unavailable' === $healthy_empty_attachment->get_error_code() && 404 === $healthy_empty_attachment->get_error_data()['status'], 'healthy empty canonical tracks restored the flat attachment version' );
$wpdb->track_rows  = $original_working_tracks;
$wpdb->source_rows = $original_working_sources;

// Published snapshots own child membership and source identity, including old snapshots without tracks.
$original_published_snapshot                 = IARF_LMS_Publication_Service::$snapshots[12];
$original_published_syllabus_rows            = $wpdb->syllabus_rows;
$original_published_attachment_rows          = $wpdb->attachment_rows;
$original_published_tracks                   = $wpdb->track_rows;
$original_published_sources                  = $wpdb->source_rows;
$published_course_row                        = $wpdb->courses[12];
$published_download_snapshot                 = array(
	'course'      => $published_course_row,
	'syllabus'    => array(
		array(
			'id'                  => '32',
			'course_id'           => '12',
			'file_version_id'     => 141,
			'subtitle_version_id' => 142,
		),
	),
	'attachments' => array(
		array(
			'id'              => 53,
			'course_id'       => 12,
			'file_version_id' => 161,
			'library_item_id' => 0,
			'gdrive_file_id'  => '',
			'url'             => '',
		),
	),
);
$wpdb->syllabus_rows[]                       = array(
	'id'                  => 32,
	'course_id'           => 12,
	'file_version_id'     => 241,
	'subtitle_version_id' => 242,
);
$wpdb->attachment_rows[]                     = array(
	'id'                  => 53,
	'course_id'           => 12,
	'syllabus_id'         => 0,
	'library_item_id'     => 0,
	'file_version_id'     => 261,
	'sort_order'          => 0,
	'gdrive_file_id'      => '',
	'is_encrypted'        => 0,
	'original_filename'   => 'working-decoy.pdf',
	'url'                 => '',
	'context'             => 'reading',
	'custom_title'        => 'Working Decoy',
	'description'         => '',
	'document_options'    => null,
	'subtitle_version_id' => 0,
);
IARF_LMS_Publication_Service::$snapshots[12] = $published_download_snapshot;
$GLOBALS['test_current_user']                = 502;
$track_reads_before                          = $wpdb->download_reads['media_tracks'];
$syllabus_reads_before                       = $wpdb->download_reads['syllabus'];
$attachment_reads_before                     = $wpdb->download_reads['attachments'];
$published_legacy_syllabus                   = $child_service->get_syllabus_download_target( 12, 32, 'media', 502 );
assert_preview( is_wp_error( $published_legacy_syllabus ) && 'download_unavailable' === $published_legacy_syllabus->get_error_code() && 404 === $published_legacy_syllabus->get_error_data()['status'], 'published flat syllabus version revived missing canonical media' );
$published_legacy_subtitle = $child_service->get_syllabus_download_target( 12, 32, 'subtitle', 502 );
assert_preview( is_wp_error( $published_legacy_subtitle ) && 'download_unavailable' === $published_legacy_subtitle->get_error_code() && 404 === $published_legacy_subtitle->get_error_data()['status'], 'published flat subtitle version revived missing canonical media' );
foreach ( array( 'absent', 'empty', 'unready' ) as $snapshot_track_state ) {
	foreach ( array( 'version', 'item_drive', 'external_url' ) as $obsolete_source ) {
		$retained_snapshot                                      = $published_download_snapshot;
		$retained_snapshot['attachments'][0]['file_version_id'] = 'version' === $obsolete_source ? 161 : 0;
		$retained_snapshot['attachments'][0]['library_item_id'] = 651;
		$retained_snapshot['attachments'][0]['gdrive_file_id']  = 'item_drive' === $obsolete_source ? 'old-drive-file' : '';
		$retained_snapshot['attachments'][0]['url']             = 'external_url' === $obsolete_source ? 'https://example.test/old.pdf' : '';
		if ( 'absent' !== $snapshot_track_state ) {
			$retained_snapshot['media_tracks'] = 'empty' === $snapshot_track_state ? array() : array(
				array(
					'course_id'        => 12,
					'entity_type'      => 'attachment',
					'entity_id'        => 53,
					'role'             => 'main',
					'readiness_status' => 'failed',
					'sources'          => array(
						array(
							'library_version_id' => 191,
							'readiness_status'   => 'ready',
						),
					),
				),
			);
		}
		IARF_LMS_Publication_Service::$snapshots[12] = $retained_snapshot;
		$unavailable_attachment                      = $child_service->get_attachment_download_target( 12, 53, 502 );
		assert_preview( is_wp_error( $unavailable_attachment ) && 'download_unavailable' === $unavailable_attachment->get_error_code() && 404 === $unavailable_attachment->get_error_data()['status'], 'Missing or unready canonical snapshot source restored obsolete attachment delivery.' );
		assert_preview( $track_reads_before === $wpdb->download_reads['media_tracks'], 'Missing canonical snapshot source triggered mutable track reads.' );
		assert_preview( $syllabus_reads_before === $wpdb->download_reads['syllabus'] && $attachment_reads_before === $wpdb->download_reads['attachments'], 'Published child lookup fell through to working rows.' );
	}
}
IARF_LMS_Publication_Service::$snapshots[12] = $published_download_snapshot;

$snapshot_typed_track                        = array(
	'course_id'        => 12,
	'entity_type'      => 'syllabus',
	'entity_id'        => 32,
	'role'             => 'main',
	'readiness_status' => 'ready',
	'sources'          => array(
		array(
			'library_version_id' => 191,
			'readiness_status'   => 'ready',
		),
	),
);
$working_published_track                     = array(
	'id'                  => 171,
	'course_id'           => 12,
	'entity_type'         => 'syllabus',
	'entity_id'           => 32,
	'role'                => 'main',
	'dub_mode'            => '',
	'language_code'       => 'en',
	'timeline_group'      => 'original',
	'label'               => '',
	'readiness_status'    => 'ready',
	'is_default'          => 1,
	'sort_order'          => 0,
	'announce_on_publish' => 1,
	'source_hash'         => '',
);
$working_published_source                    = array(
	'id'                 => 271,
	'track_id'           => 171,
	'provider'           => 'library',
	'provider_ref'       => '',
	'library_version_id' => 292,
	'source_url'         => '',
	'readiness_status'   => 'ready',
	'source_hash'        => '',
	'provider_managed'   => 0,
	'is_default'         => 1,
);
$typed_published_snapshot                    = $published_download_snapshot;
$typed_published_snapshot['media_tracks']    = array( $snapshot_typed_track );
IARF_LMS_Publication_Service::$snapshots[12] = $typed_published_snapshot;
$wpdb->track_rows                            = array( $working_published_track );
$wpdb->source_rows                           = array( $working_published_source );
$track_reads_before                          = $wpdb->download_reads['media_tracks'];
$published_typed_syllabus                    = $child_service->get_syllabus_download_target( 12, 32, 'media', 502 );
assert_preview( ! is_wp_error( $published_typed_syllabus ) && '/free-library/v1/downloads/version/191' === ( $published_typed_syllabus['route'] ?? '' ), 'published syllabus did not use its immutable typed source' );
assert_preview( $track_reads_before === $wpdb->download_reads['media_tracks'], 'published typed delivery queried working tracks' );
$working_typed_syllabus = $child_service->get_syllabus_download_target( 12, 32, 'media', 501 );
assert_preview( ! is_wp_error( $working_typed_syllabus ) && '/free-library/v1/downloads/version/292' === ( $working_typed_syllabus['route'] ?? '' ), 'manager working delivery did not use the current typed source' );
assert_preview( 1 === $wpdb->download_reads['media_tracks'] - $track_reads_before, 'manager working delivery did not fetch tracks once' );

// A valid snapshot with no child must remain a 404 even when a working row exists.
$empty_published_attachments                 = $published_download_snapshot;
$empty_published_attachments['attachments']  = array();
IARF_LMS_Publication_Service::$snapshots[12] = $empty_published_attachments;
$attachment_reads_before                     = $wpdb->download_reads['attachments'];
$missing_published_attachment                = $child_service->get_attachment_download_target( 12, 53, 502 );
assert_preview( is_wp_error( $missing_published_attachment ) && 404 === $missing_published_attachment->get_error_data()['status'], 'working attachment row filled a missing published child' );
assert_preview( $attachment_reads_before === $wpdb->download_reads['attachments'], 'missing published attachment queried its working row' );

// Snapshot faults fail closed for both child routes without consulting mutable children or tracks.
$malformed_snapshot                                    = $published_download_snapshot;
$malformed_snapshot['course']['id']                    = 13;
$bad_sections_snapshot                                 = $published_download_snapshot;
$bad_sections_snapshot['syllabus']                     = array(
	'not-a-list' => array(
		'id'        => 32,
		'course_id' => 12,
	),
);
$bad_sections_snapshot['attachments']                  = 'not-a-list';
$malformed_child_snapshot                              = $published_download_snapshot;
$malformed_child_snapshot['syllabus']                  = array( 'not-a-row' );
$malformed_child_snapshot['attachments']               = array( array() );
$foreign_child_snapshot                                = $published_download_snapshot;
$foreign_child_snapshot['syllabus'][0]['course_id']    = 13;
$foreign_child_snapshot['attachments'][0]['course_id'] = 13;
$bad_tracks_snapshot                                   = $published_download_snapshot;
$bad_tracks_snapshot['media_tracks']                   = 'not-a-list';
$invalid_snapshot_cases                                = array(
	'absent'                    => array( 'unset' => true ),
	'empty'                     => array( 'snapshot' => array() ),
	'null'                      => array( 'snapshot' => null ),
	'malformed'                 => array( 'snapshot' => 'not-a-snapshot' ),
	'wrong-course'              => array( 'snapshot' => $malformed_snapshot ),
	'malformed-child-sections'  => array( 'snapshot' => $bad_sections_snapshot ),
	'malformed-child-rows'      => array( 'snapshot' => $malformed_child_snapshot ),
	'foreign-course-child-rows' => array( 'snapshot' => $foreign_child_snapshot ),
	'malformed-media-tracks'    => array( 'snapshot' => $bad_tracks_snapshot ),
	'throwing-read'             => array(
		'snapshot' => $published_download_snapshot,
		'throw'    => true,
	),
	'sql-error'                 => array(
		'snapshot'  => $published_download_snapshot,
		'sql_error' => true,
	),
);
foreach ( $invalid_snapshot_cases as $case_name => $case ) {
	if ( ! empty( $case['unset'] ) ) {
		unset( IARF_LMS_Publication_Service::$snapshots[12] );
	} else {
		IARF_LMS_Publication_Service::$snapshots[12] = $case['snapshot'];
	}
	IARF_LMS_Publication_Service::$throw_snapshot_read = ! empty( $case['throw'] );
	IARF_LMS_Publication_Service::$fail_snapshot_read  = ! empty( $case['sql_error'] );
	$wpdb->last_error                                  = '';
	$read_counts_before                                = $wpdb->download_reads;
	$unavailable_syllabus                              = $child_service->get_syllabus_download_target( 12, 32, 'media', 502 );
	assert_preview( is_wp_error( $unavailable_syllabus ) && 'download_unavailable' === $unavailable_syllabus->get_error_code() && 503 === $unavailable_syllabus->get_error_data()['status'], "{$case_name} published syllabus snapshot did not return 503" );
	$unavailable_attachment = $child_service->get_attachment_download_target( 12, 53, 502 );
	assert_preview( is_wp_error( $unavailable_attachment ) && 'download_unavailable' === $unavailable_attachment->get_error_code() && 503 === $unavailable_attachment->get_error_data()['status'], "{$case_name} published attachment snapshot did not return 503" );
	assert_preview( $read_counts_before === $wpdb->download_reads, "{$case_name} published snapshot failure read working children or tracks" );
	IARF_LMS_Publication_Service::$throw_snapshot_read = false;
	IARF_LMS_Publication_Service::$fail_snapshot_read  = false;
	IARF_LMS_Publication_Service::$snapshots[12]       = $published_download_snapshot;
}

// Bad snapshot course data never grants access; current-course 401/403 errors survive.
$denied_course_row                              = $wpdb->courses[12];
$wpdb->courses[12]['access_mode']               = 'enrollment';
$wrong_public_snapshot                          = $published_download_snapshot;
$wrong_public_snapshot['course']['id']          = 13;
$wrong_public_snapshot['course']['access_mode'] = 'public';
IARF_LMS_Publication_Service::$snapshots[12]    = $wrong_public_snapshot;
$read_counts_before                             = $wpdb->download_reads;
$GLOBALS['test_current_user']                   = 503;
$denied_bad_snapshot                            = $child_service->get_syllabus_download_target( 12, 32, 'media', 503 );
assert_preview( is_wp_error( $denied_bad_snapshot ) && 403 === $denied_bad_snapshot->get_error_data()['status'], 'bad snapshot course data bypassed current-course 403 authorization' );
$GLOBALS['test_current_user'] = 0;
$anonymous_bad_snapshot       = $child_service->get_attachment_download_target( 12, 53, 0 );
assert_preview( is_wp_error( $anonymous_bad_snapshot ) && 401 === $anonymous_bad_snapshot->get_error_data()['status'], 'bad snapshot course data bypassed current-course 401 authorization' );
assert_preview( $read_counts_before === $wpdb->download_reads, 'denied bad-snapshot reads consulted working children or tracks' );
$wpdb->courses[12]                                 = $denied_course_row;
IARF_LMS_Publication_Service::$snapshots[12]       = $original_published_snapshot;
IARF_LMS_Publication_Service::$throw_snapshot_read = false;
IARF_LMS_Publication_Service::$fail_snapshot_read  = false;
$wpdb->syllabus_rows                               = $original_published_syllabus_rows;
$wpdb->attachment_rows                             = $original_published_attachment_rows;
$wpdb->track_rows                                  = $original_published_tracks;
$wpdb->source_rows                                 = $original_published_sources;
// Exercise the real document resolver: unpinned alternatives are editor-only.
if ( ! class_exists( 'Free_Library_Document_Resource_Service' ) ) {
	/** Controlled document descriptors for the child resolver boundary. */
	class Free_Library_Document_Resource_Service {
		/**
		 * Return one synthetic readable document descriptor.
		 *
		 * @param int    $item_id     Requested item identifier.
		 * @param int    $user_id     Explicit principal.
		 * @param array  $version_ids Requested version pins.
		 * @param string $context     Descriptor policy context.
		 * @return array Synthetic descriptor.
		 */
		public static function describe( $item_id, $user_id, $version_ids, $context ) {
			assert_preview( 905 === $item_id && in_array( $user_id, array( 501, 502 ), true ) && array() === $version_ids && 'view' === $context, 'child resolver lost descriptor identity or view policy' );
			return array(
				'item_id'        => 905,
				'language_codes' => array( 'en' ),
				'versions'       => array(
					array(
						'id'             => 906,
						'language_codes' => array( 'en' ),
						'download_url'   => 'https://example.test/wp-json/free-library/v1/downloads/version/906',
					),
				),
			);
		}

		/**
		 * Describe the exact requested items through the same policy context.
		 *
		 * @param array  $requests Item and pin requests.
		 * @param int    $user_id  Explicit principal.
		 * @param string $context Descriptor policy context.
		 * @return array Descriptors keyed by item identifier.
		 */
		public static function describe_many( $requests, $user_id, $context ) {
			$result = array();
			foreach ( $requests as $request ) {
				$result[ $request['item_id'] ] = self::describe( $request['item_id'], $user_id, $request['version_ids'], $context );
			}
			return $result;
		}
	}
}
$saved_document_rows                          = $wpdb->attachment_rows;
$wpdb->attachment_rows[0]['document_options'] = array(
	array(
		'library_item_id' => 905,
		'version_ids'     => array(),
	),
);
$GLOBALS['test_current_user']                 = 502;
$grantee_document_choice                      = $child_service->get_attachment_download_target(
	11,
	51,
	502,
	array(
		'view'             => 'working_draft',
		'resource_item_id' => 905,
	)
);
assert_preview( is_wp_error( $grantee_document_choice ) && 'document_unavailable' === $grantee_document_choice->get_error_code() && 404 === $grantee_document_choice->get_error_data()['status'], 'grantee document resolver exposed an unpinned editor choice' );
$GLOBALS['test_current_user'] = 501;
$manager_document_choice      = $child_service->get_attachment_download_target( 11, 51, 501, array( 'resource_item_id' => 905 ) );
assert_preview( is_array( $manager_document_choice ) && '/free-library/v1/downloads/version/906' === ( $manager_document_choice['route'] ?? '' ), 'manager document resolver lost its editor choice' );
$wpdb->attachment_rows = $saved_document_rows;

// 15. Working-content inclusion matrix for localization reads.
assert_preview( false === $service->working_content_included( false, false, false ), 'default read incorrectly includes working content' );
assert_preview( true === $service->working_content_included( false, false, true ), 'authorized preview omits working content' );
assert_preview( true === $service->working_content_included( true, false, false ), 'manager read regressed' );
assert_preview( true === $service->working_content_included( false, true, false ), 'translator read regressed' );

// 16. Candidate search serves preview managers with the staff flag off;
// staff list/write gating is unchanged.
if ( ! class_exists( 'IARF_LMS_Learning_Feature_Gate' ) ) {
    class IARF_LMS_Learning_Feature_Gate {
        public static function features() { return []; }
        public static function enabled( $feature, $course_id = 0 ) {
            if ( 'course_staff' === $feature ) return ! empty( $GLOBALS['test_course_staff_flag'] );
            return true;
        }
    }
}
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-controller.php';
$staff_controller = ( new ReflectionClass( 'IARF_LMS_Course_Staff_Controller' ) )->newInstanceWithoutConstructor();
$GLOBALS['test_course_staff_flag'] = false;
$GLOBALS['test_current_user'] = 501;
assert_preview( true === $staff_controller->can_search_candidates( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) ), 'preview manager candidate search requires the staff flag' );
$GLOBALS['test_current_user'] = 503;
$flag_off_outsider = $staff_controller->can_search_candidates( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) );
assert_preview( is_wp_error( $flag_off_outsider ) && 503 === $flag_off_outsider->get_error_data()['status'], 'outsider candidate search did not stay flag-gated' );
assert_preview( is_wp_error( $staff_controller->can_view( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) ) ), 'staff list gating changed with the flag off' );
$GLOBALS['test_course_staff_flag'] = true;
$GLOBALS['test_current_user'] = 501;
assert_preview( true === $staff_controller->can_search_candidates( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) ), 'manager candidate search regressed with the flag on' );
$GLOBALS['test_current_user'] = 503;
$flag_on_outsider = $staff_controller->can_search_candidates( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) );
assert_preview( is_wp_error( $flag_on_outsider ) && 403 === $flag_on_outsider->get_error_data()['status'], 'outsider candidate search passed with the flag on' );
$routes_source_check = (string) file_get_contents( $routes_path );
assert_preview( false !== strpos( $routes_source_check, "'can_search_candidates'" ), 'staff-candidates route does not use the preview-aware permission' );
$inventory_check = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
$candidate_entries = array_values( array_filter( (array) ( $inventory_check['routes'] ?? [] ), static function ( $entry ) {
    return '/iarf-lms/v1/courses/(?P<id>\\d+)/management/staff-candidates' === (string) ( $entry['path'] ?? '' );
} ) );
assert_preview( 1 === count( $candidate_entries ) && 'IARF_LMS_Course_Staff_Controller::can_search_candidates' === ( $candidate_entries[0]['permission_callback'] ?? '' ), 'inventory does not track the candidate permission callback' );

// Combined projection must retain the returned value for top-level arrays too.
$array_projection = $service->apply_grantee_read_projection( [
    'manager_user_id' => 901,
    'course_materials' => [ [ 'gdrive_file_id' => 'private-provider-id', 'title' => 'Review material' ] ],
] );
assert_preview( ! isset( $array_projection['manager_user_id'] ) && ! isset( $array_projection['course_materials'][0]['gdrive_file_id'] ), 'combined array projection dropped its redacted return value' );
assert_preview( 'Review material' === $array_projection['course_materials'][0]['title'], 'combined array projection lost learner-visible fields' );

// 17. Join details follow content access (owner decision, 14 December 2026:
// if a course is public, its Zoom join details are public too). One manual
// and one generated session, each with an occurrence carrying its own join
// fields, read through the real projection for every access mode and viewer
// kind below. Non-manager course staff (teaching assistant, grader,
// analyst) likewise read join details in every mode on a published course,
// and a removed staff row loses that. Assigned translators and draft-preview
// grantees never receive join details, and neither does the catalogue listing.
$join_fields      = array( 'zoom_join_url', 'zoom_passcode', 'manual_zoom_url', 'manual_zoom_passcode' );
$join_future      = gmdate( 'Y-m-d H:i:s', time() + 2 * 86400 );
$join_row         = static function ( $id, $course_id, $parent_id, $title, $zoom_mode, $meeting_id, $join_url, $passcode ) use ( $join_future ) {
	return array(
		'id'                  => $id,
		'course_id'           => $course_id,
		'parent_id'           => $parent_id,
		'slug'                => 'session-' . $id,
		'title'               => $title,
		'description'         => $title . ' body',
		'sort_order'          => $id,
		'calendar_event_id'   => 0,
		'file_version_id'     => 0,
		'subtitle_version_id' => 0,
		'gdrive_file_id'      => '',
		'subtitle_gdrive_id'  => '',
		'subtitle_language'   => 'en',
		'is_encrypted'        => 0,
		'original_filename'   => '',
		'youtube_id'          => '',
		'zoom_mode'           => $zoom_mode,
		'zoom_meeting_id'     => $meeting_id,
		'zoom_join_url'       => $join_url,
		'zoom_passcode'       => $passcode,
		'recording_url'       => '',
		'duration_minutes'    => 60,
		'publish_to_calendar' => 0,
		'reminder_sent'       => 0,
		'start_date'          => $join_future,
	);
};
$join_rows        = static function ( $course_id ) use ( $join_row ) {
	return array(
		$join_row( 201, $course_id, 0, 'Manual session', 'manual', '', 'https://zoom.example.test/j/manual-join', 'MANUAL-PASS-201' ),
		$join_row( 203, $course_id, 201, 'Manual slot', 'manual', '', 'https://zoom.example.test/j/manual-occ-join', 'MANUAL-OCC-PASS-203' ),
		$join_row( 202, $course_id, 0, 'Generated session', 'generated', '987654321', 'https://zoom.example.test/j/generated-join', 'GENERATED-PASS-202' ),
		$join_row( 204, $course_id, 202, 'Generated slot', 'generated', '987654321', 'https://zoom.example.test/j/generated-occ-join', 'GENERATED-OCC-PASS-204' ),
	);
};
$assert_join_state = static function ( $read, bool $visible, string $label ) use ( $join_fields ) {
	assert_preview( is_object( $read ) && ! is_wp_error( $read ), $label . ': course read did not project' );
	$by_id = array();
	foreach ( (array) $read->syllabus as $item ) $by_id[ (int) $item->id ] = $item;
	assert_preview( isset( $by_id[201], $by_id[202] ), $label . ': manual/generated sessions missing from the read' );
	$items = array(
		'manual session'    => $by_id[201],
		'manual occurrence' => $by_id[201]->occurrences[0] ?? null,
		'generated session' => $by_id[202],
		'generated occurrence' => $by_id[202]->occurrences[0] ?? null,
	);
	foreach ( $items as $item_label => $item ) {
		assert_preview( is_object( $item ), $label . ': ' . $item_label . ' missing from the read' );
	}
	if ( $visible ) {
		assert_preview(
			'https://zoom.example.test/j/manual-join' === ( $items['manual session']->zoom_join_url ?? null )
			&& 'MANUAL-PASS-201' === ( $items['manual session']->zoom_passcode ?? null )
			&& 'https://zoom.example.test/j/manual-join' === ( $items['manual session']->manual_zoom_url ?? null )
			&& 'MANUAL-PASS-201' === ( $items['manual session']->manual_zoom_passcode ?? null ),
			$label . ': manual session join details missing or wrong'
		);
		assert_preview(
			'https://zoom.example.test/j/manual-occ-join' === ( $items['manual occurrence']->zoom_join_url ?? null )
			&& 'MANUAL-OCC-PASS-203' === ( $items['manual occurrence']->zoom_passcode ?? null )
			&& 'https://zoom.example.test/j/manual-occ-join' === ( $items['manual occurrence']->manual_zoom_url ?? null )
			&& 'MANUAL-OCC-PASS-203' === ( $items['manual occurrence']->manual_zoom_passcode ?? null ),
			$label . ': manual occurrence join details missing or wrong'
		);
		assert_preview(
			'https://zoom.example.test/j/generated-join' === ( $items['generated session']->zoom_join_url ?? null )
			&& 'GENERATED-PASS-202' === ( $items['generated session']->zoom_passcode ?? null )
			&& '' === ( $items['generated session']->manual_zoom_url ?? null )
			&& '' === ( $items['generated session']->manual_zoom_passcode ?? null ),
			$label . ': generated session join details missing or wrong'
		);
		assert_preview(
			'https://zoom.example.test/j/generated-occ-join' === ( $items['generated occurrence']->zoom_join_url ?? null )
			&& 'GENERATED-OCC-PASS-204' === ( $items['generated occurrence']->zoom_passcode ?? null )
			&& '' === ( $items['generated occurrence']->manual_zoom_url ?? null )
			&& '' === ( $items['generated occurrence']->manual_zoom_passcode ?? null ),
			$label . ': generated occurrence join details missing or wrong'
		);
	} else {
		foreach ( $items as $item_label => $item ) {
			foreach ( $join_fields as $field ) {
				assert_preview( ! property_exists( $item, $field ), $label . ': ' . $item_label . ' leaked ' . $field );
			}
		}
	}
};
$join_snapshot_for = static function ( string $mode ) use ( $join_rows ) {
	return array(
		'course'                 => array(
			'id'                   => 12,
			'slug'                 => 'published-course',
			'title'                => 'Published Title',
			'description'          => 'Published description',
			'type'                 => 'series',
			'units_open'           => 'all',
			'access_mode'          => $mode,
			'requires_enrollment'  => 'enrollment' === $mode ? 1 : 0,
			'public_preview'       => 0,
			'manager_user_id'      => 501,
			'instructor_id'        => 501,
			'image_url'            => '',
			'image_attachment_id'  => 0,
			'image_thumbnail_path' => '',
			'image_position_x'     => 50,
			'image_position_y'     => 50,
			'timezone'             => 'UTC',
			'source_language'      => 'en',
			'content_revision'     => 4,
			'max_enrollment'       => 0,
		),
		'syllabus'               => $join_rows( 12 ),
		'attachments'            => array(),
		'languages'              => array(),
		'localizations'          => array(),
		'media_tracks'           => array(),
		'course_relationships'   => array( 'contributors' => array(), 'organisers' => array() ),
		'syllabus_relationships' => array(),
	);
};
$wpdb->courses[12] = array(
	'id' => 12, 'slug' => 'published-course', 'title' => 'Working Draft Title 12', 'description' => 'Working draft description 12',
	'type' => 'series', 'status' => 'published', 'instructor_id' => 501, 'manager_user_id' => 501,
	'access_mode' => 'members', 'requires_enrollment' => 0, 'units_open' => 'all',
	'image_url' => '', 'image_attachment_id' => 0, 'image_thumbnail_path' => '', 'image_position_x' => 50, 'image_position_y' => 50,
	'catalogue_image_url' => '', 'catalogue_image_attachment_id' => 0, 'catalogue_image_thumbnail_path' => '',
	'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50,
	'timezone' => 'UTC', 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'library_sync_error' => '',
	'source_language' => 'en', 'content_revision' => 5, 'published_revision_id' => 77,
	'publication_state' => 'published', 'sync_state' => 'idle', 'max_enrollment' => 0, 'is_full' => false,
);
$wpdb->enrollments = array( '12:507' => array( 'status' => 'active', 'progress' => '[]' ) );
IARF_LMS_Course_Staff_Repository::$available = true;
IARF_LMS_Course_Staff_Repository::$rows     = array(
	'12:506' => array( 'id' => 2, 'course_id' => 12, 'user_id' => 506, 'role' => 'instructor', 'status' => 'active', 'can_edit_course_content' => 1, 'can_manage_course_staff' => 0, 'can_view_learning_analytics' => 1 ),
	'12:508' => array( 'id' => 3, 'course_id' => 12, 'user_id' => 508, 'role' => 'teaching_assistant', 'status' => 'active', 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0, 'can_manage_assessments' => 0, 'can_view_learning_analytics' => 1, 'can_view_participant_identity' => 1, 'can_grade_assessments' => 1, 'can_manage_completion_rules' => 0, 'can_manage_certificates' => 0, 'can_export_learning_data' => 0 ),
	'12:509' => array( 'id' => 4, 'course_id' => 12, 'user_id' => 509, 'role' => 'grader', 'status' => 'active', 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0, 'can_manage_assessments' => 0, 'can_view_learning_analytics' => 0, 'can_view_participant_identity' => 1, 'can_grade_assessments' => 1, 'can_manage_completion_rules' => 0, 'can_manage_certificates' => 0, 'can_export_learning_data' => 0 ),
	'12:510' => array( 'id' => 5, 'course_id' => 12, 'user_id' => 510, 'role' => 'analyst', 'status' => 'active', 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0, 'can_manage_assessments' => 0, 'can_view_learning_analytics' => 1, 'can_view_participant_identity' => 0, 'can_grade_assessments' => 0, 'can_manage_completion_rules' => 0, 'can_manage_certificates' => 0, 'can_export_learning_data' => 1 ),
);
// The staff viewers are staff who may manage course content: 501 through the
// manager/instructor fields, 506 through an editing staff row. 508/509/510 are
// non-manager staff rows (teaching assistant, grader, analyst); 511 has no row.
$join_viewers = array(
	// label => [viewer, [public, members, enrollment] visibility]
	'signed-out visitor'              => array( 0,   array( 'public' => true, 'members' => false, 'enrollment' => false ) ),
	'approved member not enrolled'    => array( 502, array( 'public' => true, 'members' => true, 'enrollment' => false ) ),
	'enrolled learner'                => array( 507, array( 'public' => true, 'members' => true, 'enrollment' => true ) ),
	'course manager/instructor staff' => array( 501, array( 'public' => true, 'members' => true, 'enrollment' => true ) ),
	'editor course staff'             => array( 506, array( 'public' => true, 'members' => true, 'enrollment' => true ) ),
	'teaching assistant staff'        => array( 508, array( 'public' => true, 'members' => true, 'enrollment' => true ) ),
	'grader staff'                    => array( 509, array( 'public' => true, 'members' => true, 'enrollment' => true ) ),
	'analyst staff'                   => array( 510, array( 'public' => true, 'members' => true, 'enrollment' => true ) ),
	'former staff (row removed)'      => array( 511, array( 'public' => true, 'members' => true, 'enrollment' => false ) ),
);
foreach ( array( 'public', 'members', 'enrollment' ) as $join_mode ) {
	$wpdb->courses[12]['access_mode']          = $join_mode;
	$wpdb->courses[12]['requires_enrollment']  = 'enrollment' === $join_mode ? 1 : 0;
	IARF_LMS_Publication_Service::$snapshots[12] = $join_snapshot_for( $join_mode );
	$wpdb->syllabus_rows  = $join_rows( 12 );
	$wpdb->attachment_rows = array();
	$wpdb->track_rows      = array();
	$wpdb->source_rows     = array();
	foreach ( $join_viewers as $join_label => $join_viewer ) {
		[ $join_user, $join_expect ] = $join_viewer;
		$GLOBALS['test_current_user'] = $join_user;
		if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
		$assert_join_state( $projection->get_course( 12, $join_user ), $join_expect[ $join_mode ], $join_label . ' reading a ' . $join_mode . ' course' );
	}
}

// Removing the staff row removes the access it gave: 511 reads the enrolment
// course as teaching assistant, then sees no join details once the row is gone.
$wpdb->courses[12]['access_mode']          = 'enrollment';
$wpdb->courses[12]['requires_enrollment']  = 1;
IARF_LMS_Publication_Service::$snapshots[12] = $join_snapshot_for( 'enrollment' );
$wpdb->syllabus_rows  = $join_rows( 12 );
$GLOBALS['test_current_user'] = 511;
IARF_LMS_Course_Staff_Repository::$rows['12:511'] = array( 'id' => 6, 'course_id' => 12, 'user_id' => 511, 'role' => 'teaching_assistant', 'status' => 'active', 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0, 'can_manage_assessments' => 0, 'can_view_learning_analytics' => 1, 'can_view_participant_identity' => 1, 'can_grade_assessments' => 1, 'can_manage_completion_rules' => 0, 'can_manage_certificates' => 0, 'can_export_learning_data' => 0 );
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
$assert_join_state( $projection->get_course( 12, 511 ), true, 'teaching assistant before row removal reading an enrollment course' );
unset( IARF_LMS_Course_Staff_Repository::$rows['12:511'] );
if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
$assert_join_state( $projection->get_course( 12, 511 ), false, 'former teaching assistant (row removed) reading an enrollment course' );

// The public catalogue listing never carries join details, even for a public
// course whose detail read above gives them to a signed-out visitor.
$wpdb->courses[12]['access_mode']         = 'public';
$wpdb->courses[12]['requires_enrollment'] = 0;
IARF_LMS_Publication_Service::$snapshots[12] = $join_snapshot_for( 'public' );
$wpdb->syllabus_rows = $join_rows( 12 );
foreach ( array( 0, 502, 507, 501 ) as $join_user ) {
	$GLOBALS['test_current_user'] = $join_user;
	if ( class_exists( 'IARF_LMS_Translation_Access' ) ) IARF_LMS_Translation_Access::reset_cache();
	$join_listed = null;
	foreach ( $projection->get_courses( 'all', $join_user ) as $join_course ) {
		if ( 12 === (int) $join_course->id ) $join_listed = $join_course;
	}
	assert_preview( is_object( $join_listed ), 'catalogue listing lost the public course for viewer ' . $join_user );
	assert_preview( ! property_exists( $join_listed, 'syllabus' ), 'catalogue listing carried a syllabus tree for viewer ' . $join_user );
	assert_preview( ! empty( $join_listed->upcoming_occurrences ), 'catalogue listing lost upcoming occurrences for the public course' );
	$join_catalogue_json = (string) json_encode( array( $join_listed->upcoming_sessions ?? array(), $join_listed->upcoming_occurrences ?? array() ) );
	foreach ( array( 'zoom', 'manual-join', 'generated-join', 'MANUAL-PASS', 'GENERATED-PASS', '987654321' ) as $join_secret ) {
		assert_preview( false === stripos( $join_catalogue_json, $join_secret ), 'catalogue listing leaked ' . $join_secret . ' for viewer ' . $join_user );
	}
	$join_served = ( new IARF_LMS_Localization_Service() )->enrich_course_response( clone $join_listed, 'en', false );
	assert_preview( ! property_exists( $join_served, '_iarf_published_syllabus' ), 'served catalogue listing kept the private syllabus handoff for viewer ' . $join_user );
	$join_served_json = (string) json_encode( $join_served );
	foreach ( array( 'manual-join', 'generated-join', 'MANUAL-PASS', 'GENERATED-PASS', '987654321' ) as $join_secret ) {
		assert_preview( false === stripos( $join_served_json, $join_secret ), 'served catalogue listing leaked ' . $join_secret . ' for viewer ' . $join_user );
	}
}

// Assigned translators read the working text but never join details, in any mode.
$wpdb->syllabus_rows                     = $join_rows( 11 );
$wpdb->attachment_rows                   = array();
$wpdb->track_rows                        = array();
$wpdb->source_rows                       = array();
$wpdb->translator_assignments['11:503']  = true;
foreach ( array( 'public', 'members', 'enrollment' ) as $join_mode ) {
	$wpdb->courses[11]['access_mode']         = $join_mode;
	$wpdb->courses[11]['requires_enrollment'] = 'enrollment' === $join_mode ? 1 : 0;
	$GLOBALS['test_current_user']             = 503;
	IARF_LMS_Translation_Access::reset_cache();
	$assert_join_state( $projection->get_course( 11, 503 ), false, 'assigned translator reading a ' . $join_mode . ' course' );
}
unset( $wpdb->translator_assignments['11:503'] );
IARF_LMS_Translation_Access::reset_cache();

// Draft-preview grantees read the working draft but never join details.
$GLOBALS['test_current_user'] = 501;
$service->grant_access( 11, 502, 501, 7 );
foreach ( array( 'public', 'enrollment' ) as $join_mode ) {
	$wpdb->courses[11]['access_mode']         = $join_mode;
	$wpdb->courses[11]['requires_enrollment'] = 'enrollment' === $join_mode ? 1 : 0;
	$GLOBALS['test_current_user']             = 502;
	$join_preview_read                        = $projection->get_course( 11, 502, 'working_draft' );
	assert_preview( is_object( $join_preview_read ) && true === $join_preview_read->is_draft_preview, 'draft-preview grantee lost the working draft on a ' . $join_mode . ' course' );
	$assert_join_state( $join_preview_read, false, 'draft-preview grantee reading a ' . $join_mode . ' course' );
}

echo "LMS draft-preview access contract passed.\n";
