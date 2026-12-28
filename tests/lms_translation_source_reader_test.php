<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	/**
	 * Error code.
	 *
	 * @var string
	 */
	private string $code;

	/**
	 * Human-readable error message.
	 *
	 * @var string
	 */
	private string $message;

	/**
	 * Error data.
	 *
	 * @var mixed
	 */
	private $data;

	/**
	 * Create the fixture error value.
	 *
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param mixed  $data Error data.
	 */
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}

	/**
	 * Return the error message.
	 *
	 * @return string
	 */
	public function get_error_message() {
		return $this->message;
	}

	/**
	 * Return the error code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		return $this->code;
	}

	/**
	 * Return the error data.
	 *
	 * @return mixed
	 */
	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }

/**
 * Encode fixture data and permit an injected encoding failure.
 *
 * @param mixed $value Data to encode.
 * @param int   $flags Encoding flags.
 * @return string|false
 */
function wp_json_encode( $value, $flags = 0 ) {
	global $translation_reader_encode_failure;
	if ( ! empty( $translation_reader_encode_failure ) ) {
		return false;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The fixture implements WordPress's encoder stub.
	return json_encode( $value, (int) $flags );
}

final class IARF_LMS_Translation_Source_Reader_Test_DB {
    public string $prefix = 'wp_';
    public array $courses = [];
    public array $syllabus = [];
    public array $attachments = [];
    public array $versions = [];
	/**
	 * Fake media track rows keyed by ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $media_tracks = array();

	/**
	 * Fake media source rows keyed by ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $media_sources = array();
    public array $prepared = [];
    public array $selects = [];
	/**
	 * Simulated wpdb read error.
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * Injected table read faults keyed by table.
	 *
	 * @var array<string, string>
	 */
	public array $faults = array();

	/**
	 * Table whose prepare call should throw.
	 *
	 * @var string
	 */
	public string $throw_prepare_table = '';

    public function __construct() {
        $this->courses = [
            9 => [ 'id' => 9, 'source_language' => 'en_US', 'title' => 'Source course', 'description' => 'Course description', 'content_revision' => 8 ],
            10 => [ 'id' => 10, 'source_language' => 'fr', 'title' => 'Foreign course', 'description' => 'Foreign description', 'content_revision' => 2 ],
        ];
        // Deliberately unsorted: SQL ORDER BY is emulated by get_results below.
        $this->syllabus = [
            2 => [ 'id' => 2, 'course_id' => 9, 'parent_id' => 7, 'sort_order' => 10, 'title' => 'Source lesson', 'description' => 'Lesson description' ],
            3 => [ 'id' => 3, 'course_id' => 9, 'parent_id' => 0, 'sort_order' => 7, 'title' => 'Source closing', 'description' => 'Closing description' ],
            4 => [ 'id' => 4, 'course_id' => 9, 'parent_id' => 0, 'sort_order' => 2, 'title' => 'Source intro', 'description' => 'Introduction description' ],
            902 => [ 'id' => 902, 'course_id' => 10, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'Foreign lesson', 'description' => 'Foreign lesson description' ],
        ];
        $this->attachments = [
			103 => array(
				'id'                => 103,
				'course_id'         => 9,
				'syllabus_id'       => 3,
				'sort_order'        => 2,
				'custom_title'      => 'Missing version',
				'description'       => 'PDF document C',
				'library_item_id'   => 701,
				'library_sync_mode' => 'owned',
				'file_version_id'   => 12,
				'gdrive_file_id'    => null,
				'url'               => ' https://files.example/c.pdf ',
				'original_filename' => 'C.pdf',
			),
			102 => array(
				'id'                => 102,
				'course_id'         => 9,
				'syllabus_id'       => 2,
				'sort_order'        => 1,
				'custom_title'      => 'Handout B',
				'description'       => 'PDF document B',
				'library_item_id'   => 700,
				'library_sync_mode' => 'linked',
				'file_version_id'   => 11,
				'gdrive_file_id'    => null,
				'url'               => ' https://files.example/b.pdf ',
				'original_filename' => 'B.pdf',
			),
            199 => [ 'id' => 199, 'course_id' => 10, 'syllabus_id' => 902, 'sort_order' => 1, 'custom_title' => 'Foreign handout', 'description' => 'Foreign PDF', 'library_item_id' => 900, 'file_version_id' => 11, 'url' => 'https://foreign.example/x.pdf', 'original_filename' => 'X.pdf' ],
			104 => array(
				'id'                => 104,
				'course_id'         => 9,
				'syllabus_id'       => 3,
				'sort_order'        => 1,
				'custom_title'      => 'Zero version',
				'description'       => 'PDF document D',
				'library_item_id'   => 0,
				'library_sync_mode' => 'owned',
				'file_version_id'   => 0,
				'gdrive_file_id'    => '',
				'url'               => ' https://files.example/d.pdf ',
				'original_filename' => 'D.pdf',
			),
			101 => array(
				'id'                => 101,
				'course_id'         => 9,
				'syllabus_id'       => 2,
				'sort_order'        => 1,
				'custom_title'      => 'Handout A',
				'description'       => 'PDF document A',
				'library_item_id'   => 700,
				'library_sync_mode' => 'owned',
				'file_version_id'   => 11,
				'gdrive_file_id'    => ' drive-a ',
				'url'               => ' https://files.example/a.pdf ',
				'original_filename' => 'A.pdf',
			),
        ];
		$this->versions    = [ 11 => [
            'id' => 11, 'item_id' => 700, 'source_type' => 'gdrive', 'source_value' => 'versions/file-11',
            'source_hash' => 'version-hash-11', 'source_version_id' => 4, 'version_role' => 'main',
            'language_code' => 'pt_BR', 'timeline_group' => 'lecture-1', 'readiness_status' => 'ready',
        ] ];
		foreach ( array(
			101 => 11,
			102 => 11,
			103 => 12,
		) as $attachment_id => $version_id ) {
			translation_reader_add_main_source( $this, $version_id, $attachment_id + 200, $attachment_id + 400, array( 'entity_id' => $attachment_id ) );
		}
    }

    public function prepare( string $query, ...$args ): string {
		if ( '' !== $this->throw_prepare_table && preg_match( '/\bFROM\s+([a-z0-9_]+)/i', $query, $table_match ) && strtolower( $table_match[1] ) === $this->throw_prepare_table ) {
			throw new RuntimeException( 'Simulated source-query prepare exception.' );
		}
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
        preg_match_all( '/%[ds]/', $query, $matches );
        if ( count( $matches[0] ) !== count( $args ) ) throw new RuntimeException( 'Prepared placeholder and binding counts differ.' );
        $this->prepared[] = [ 'sql' => $this->normalize_sql( $query ), 'bindings' => array_values( $args ) ];
        $index = 0;
        return (string) preg_replace_callback( '/%[ds]/', static function ( array $match ) use ( &$index, $args ): string {
            $value = $args[$index++];
            return '%d' === $match[0] ? (string) (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $query );
    }

    public function get_row( string $query, $output = null ) {
        $table = $this->record_select( $query, 'get_row' );
        if ( 'wp_iarf_lms_courses' === $table ) {
			$fault = $this->read_fault( $table, 'get_row' );
			if ( $fault['injected'] ) {
				return $fault['result'];
			}
            $ids = $this->matches( $query, '/\bid\s*=\s*(\d+)/i' );
            foreach ( $this->courses as $row ) if ( $this->all_equal( $ids, (int) $row['id'] ) ) return $row;
            return null;
        }
        if ( 'wp_iarf_lms_syllabus' === $table || 'wp_iarf_lms_attachments' === $table ) {
            $rows = 'wp_iarf_lms_syllabus' === $table ? $this->syllabus : $this->attachments;
            foreach ( $rows as $row ) {
                if ( $this->row_matches_scope( $query, $row ) ) {
                    if ( 'wp_iarf_lms_attachments' === $table ) return $this->attachment_projection( $row );
                    return $row;
                }
            }
            return null;
        }
        if ( 'wp_free_library_item_versions' === $table ) {
            $ids = $this->matches( $query, '/\bid\s*=\s*(\d+)/i' );
            foreach ( $ids as $id ) if ( isset( $this->versions[(int) $id] ) ) return $this->versions[(int) $id];
            return null;
        }
        throw new RuntimeException( 'Unexpected fake DB row read: ' . $table );
    }

	/**
	 * Return fake result rows for the selected query.
	 *
	 * @param string $query SQL query.
	 * @param mixed  $output Requested output format.
	 * @return mixed
	 * @throws RuntimeException When the fake query is unsupported.
	 */
	public function get_results( string $query, $output = null ) {
		unset( $output );
		$table = $this->record_select( $query, 'get_results' );
		$fault = $this->read_fault( $table, 'get_results' );
		if ( $fault['injected'] ) {
			return $fault['result'];
		}
		if ( 'wp_iarf_lms_syllabus' === $table || 'wp_iarf_lms_attachments' === $table ) {
			$rows = 'wp_iarf_lms_syllabus' === $table ? $this->syllabus : $this->attachments;
			$rows = array_values( array_filter( $rows, fn( array $row ): bool => $this->row_matches_scope( $query, $row ) ) );
			if ( 'wp_iarf_lms_attachments' === $table ) {
				$rows = array_map(
					static function ( array $row ): array {
						foreach ( array( 'library_sync_mode', 'gdrive_file_id' ) as $field ) {
							if ( ! array_key_exists( $field, $row ) ) {
								$row[ $field ] = null;
							}
						}
						return $row;
					},
					$rows
				);
			}
			if ( 'wp_iarf_lms_syllabus' === $table ) {
				usort( $rows, static fn( array $a, array $b ): int => array( $a['parent_id'], $a['sort_order'], $a['id'] ) <=> array( $b['parent_id'], $b['sort_order'], $b['id'] ) );
			} else {
				usort( $rows, static fn( array $a, array $b ): int => array( $a['syllabus_id'], $a['sort_order'], $a['id'] ) <=> array( $b['syllabus_id'], $b['sort_order'], $b['id'] ) );
			}
			return $rows;
		}
		if ( 'wp_free_library_item_versions' === $table ) {
			$ids = $this->in_ids( $query );
			return array_values( array_filter( $this->versions, static fn( array $row ): bool => in_array( (int) $row['id'], $ids, true ) ) );
		}
		if ( 'wp_iarf_lms_media_tracks' === $table ) {
			$rows = array_values( array_filter( $this->media_tracks, fn( array $row ): bool => $this->media_track_matches_scope( $query, $row ) ) );
			usort( $rows, static fn( array $left, array $right ): int => array( (int) $left['entity_id'], - (int) $left['is_default'], (int) $left['sort_order'], (int) $left['id'] ) <=> array( (int) $right['entity_id'], - (int) $right['is_default'], (int) $right['sort_order'], (int) $right['id'] ) );
			return $rows;
		}
		if ( 'wp_iarf_lms_media_sources' === $table ) {
			$rows = array_values( array_filter( $this->media_sources, fn( array $row ): bool => $this->media_source_matches_scope( $query, $row ) ) );
			usort( $rows, static fn( array $left, array $right ): int => array( - (int) $left['is_default'], (int) $left['id'] ) <=> array( - (int) $right['is_default'], (int) $right['id'] ) );
			return $rows;
		}
		throw new RuntimeException( 'Unexpected fake DB result read.' );
	}
	/**
	 * Return a configured result fault for a database read.
	 *
	 * @param string $table Database table name.
	 * @param string $method Read method name.
	 * @return array{injected: bool, result: mixed}
	 * @throws RuntimeException When the fault is configured to throw.
	 */
	private function read_fault( string $table, string $method ): array {
		$fault = $this->faults[ $table ] ?? null;
		if ( null === $fault ) {
			return array(
				'injected' => false,
				'result'   => null,
			);
		}
		if ( 'throw' === $fault ) {
			throw new RuntimeException( 'Simulated source-query exception.' );
		}
		if ( 'sql_error' === $fault ) {
			$this->last_error = 'Simulated database read error.';
			return array(
				'injected' => true,
				'result'   => 'get_row' === $method ? null : array(),
			);
		}
		if ( 'false' === $fault ) {
			return array(
				'injected' => true,
				'result'   => false,
			);
		}
		if ( 'null' === $fault ) {
			return array(
				'injected' => true,
				'result'   => null,
			);
		}
		if ( 'malformed' === $fault ) {
			if ( 'get_row' === $method ) {
				return array(
					'injected' => true,
					'result'   => array( 'id' => 9 ),
				);
			}
			return array(
				'injected' => true,
				'result'   => array( array( 'id' => 1 ) ),
			);
		}
		if ( 'wrong_owner' === $fault ) {
			if ( 'get_row' === $method ) {
				return array(
					'injected' => true,
					'result'   => array_merge( $this->courses[9], array( 'id' => 10 ) ),
				);
			}
			$rows = $this->rows_for_table( $table );
			if ( ! $rows ) {
				return array(
					'injected' => true,
					'result'   => array(),
				);
			}
			if ( 'wp_iarf_lms_media_tracks' === $table ) {
				$rows[0]['course_id'] = 10;
			} elseif ( 'wp_iarf_lms_media_sources' === $table ) {
				$rows[0]['track_id'] = 999;
			} elseif ( 'wp_free_library_item_versions' !== $table ) {
				$rows[0]['course_id'] = 10;
			}
			return array(
				'injected' => true,
				'result'   => array( $rows[0] ),
			);
		}
		if ( 'nonpositive_id' === $fault ) {
			if ( 'get_row' === $method ) {
				return array(
					'injected' => true,
					'result'   => array_merge( $this->courses[9], array( 'id' => 0 ) ),
				);
			}
			$rows = $this->rows_for_table( $table );
			if ( ! $rows ) {
				return array(
					'injected' => true,
					'result'   => array(),
				);
			}
			$rows[0]['id'] = 0;
			return array(
				'injected' => true,
				'result'   => array( $rows[0] ),
			);
		}
		if ( 'overflow_id' === $fault ) {
			$rows = $this->rows_for_table( $table );
			if ( ! $rows ) {
				return array(
					'injected' => true,
					'result'   => array(),
				);
			}
			$rows[0]['id'] = '9223372036854775808';
			return array(
				'injected' => true,
				'result'   => array( $rows[0] ),
			);
		}
		if ( 'overflow_sort_order' === $fault || 'fractional_sort_order' === $fault || 'invalid_flag' === $fault ) {
			$rows = $this->rows_for_table( $table );
			if ( ! $rows ) {
				return array(
					'injected' => true,
					'result'   => array(),
				);
			}
			if ( 'overflow_sort_order' === $fault ) {
				$rows[0]['sort_order'] = '9223372036854775808';
			} elseif ( 'fractional_sort_order' === $fault ) {
				$rows[0]['sort_order'] = '1.5';
			} else {
				$rows[0]['is_default'] = 2;
			}
			return array(
				'injected' => true,
				'result'   => array( $rows[0] ),
			);
		}
		if ( 'overflow_library_version' === $fault ) {
			$rows = $this->rows_for_table( $table );
			if ( ! $rows ) {
				return array(
					'injected' => true,
					'result'   => array(),
				);
			}
			$rows[0]['library_version_id'] = '9223372036854775808';
			return array(
				'injected' => true,
				'result'   => array( $rows[0] ),
			);
		}
		if ( 'duplicate' === $fault ) {
			$rows = $this->rows_for_table( $table );
			return array(
				'injected' => true,
				'result'   => $rows ? array( $rows[0], $rows[0] ) : array(),
			);
		}
		if ( 'foreign_row' === $fault ) {
			$rows = $this->rows_for_table( $table );
			if ( ! $rows ) {
				return array(
					'injected' => true,
					'result'   => array(),
				);
			}
			if ( 'wp_iarf_lms_media_tracks' === $table ) {
				$rows[0]['entity_id'] = 999;
			} elseif ( 'wp_iarf_lms_media_sources' === $table ) {
				$rows[0]['track_id'] = 999;
			} else {
				$rows[0]['course_id'] = 10;
			}
			return array(
				'injected' => true,
				'result'   => array( $rows[0] ),
			);
		}
		return array(
			'injected' => false,
			'result'   => null,
		);
	}

	/**
	 * Get configured fake rows for one query family.
	 *
	 * @param string $table Database table name.
	 * @return array
	 */
	private function rows_for_table( string $table ): array {
		$rows = array(
			'wp_iarf_lms_syllabus'          => $this->syllabus,
			'wp_iarf_lms_attachments'       => $this->attachments,
			'wp_free_library_item_versions' => $this->versions,
			'wp_iarf_lms_media_tracks'      => $this->media_tracks,
			'wp_iarf_lms_media_sources'     => $this->media_sources,
		);
		return array_values( $rows[ $table ] ?? array() );
	}
    public function get_var( string $query ) {
        $table = $this->record_select( $query, 'get_var' );
        if ( 'wp_iarf_lms_courses' !== $table || false === strpos( $query, 'source_language' ) ) throw new RuntimeException( 'Unexpected fake DB scalar read: ' . $table );
        $ids = $this->matches( $query, '/\bid\s*=\s*(\d+)/i' );
        foreach ( $this->courses as $row ) if ( $this->all_equal( $ids, (int) $row['id'] ) ) return $row['source_language'];
        return null;
    }

    public function query( string $query ) { throw new RuntimeException( 'Readonly fixture rejected query: ' . $query ); }
    public function update( string $table, array $data, array $where ) { throw new RuntimeException( 'Readonly fixture rejected update: ' . $table ); }
    public function insert( string $table, array $data ) { throw new RuntimeException( 'Readonly fixture rejected insert: ' . $table ); }
    public function delete( string $table, array $where ) { throw new RuntimeException( 'Readonly fixture rejected delete: ' . $table ); }

    private function record_select( string $query, string $method ): string {
        if ( ! preg_match( '/\bFROM\s+([a-z0-9_]+)/i', $query, $match ) ) throw new RuntimeException( 'Unrecognized fake SELECT: ' . $query );
        $table = strtolower( $match[1] );
        $this->selects[] = [ 'method' => $method, 'table' => $table, 'sql' => $this->normalize_sql( $query ) ];
        return $table;
    }

    private function row_matches_scope( string $query, array $row ): bool {
        if ( preg_match( '/\bcourse_id\s*=\s*(\d+)/i', $query, $match ) && (int) $row['course_id'] !== (int) $match[1] ) return false;
        $equal_ids = $this->matches( $query, '/\bid\s*=\s*(\d+)/i' );
        if ( $equal_ids && ! $this->all_equal( $equal_ids, (int) $row['id'] ) ) return false;
        $ids = $this->in_ids( $query );
        return null === $ids || in_array( (int) $row['id'], $ids, true );
    }

    private function attachment_projection( array $row ): array {
        return [
            'title' => $row['custom_title'], 'description' => $row['description'],
            'library_item_id' => $row['library_item_id'] ?? null, 'library_sync_mode' => $row['library_sync_mode'] ?? null,
            'file_version_id' => $row['file_version_id'] ?? null, 'gdrive_file_id' => $row['gdrive_file_id'] ?? null,
            'url' => $row['url'] ?? null, 'original_filename' => $row['original_filename'] ?? null,
        ];
    }

	/**
	 * Read a numeric IN list for one selected column.
	 *
	 * @param string $query SQL query.
	 * @param string $column Selected column.
	 * @return array<int, int>|null
	 */
	private function in_ids( string $query, string $column = 'id' ): ?array {
		if ( ! preg_match( '/\b' . preg_quote( $column, '/' ) . '\s+IN\s*\(([^)]*)\)/i', $query, $match ) ) {
			return null;
		}
		if ( '' === trim( $match[1] ) ) {
			return array();
		}
		return array_map( 'intval', explode( ',', $match[1] ) );
    }

    private function matches( string $query, string $pattern ): array {
        preg_match_all( $pattern, $query, $matches );
        return array_map( 'intval', $matches[1] ?? [] );
    }

    private function all_equal( array $values, int $expected ): bool {
        return (bool) $values && count( array_filter( $values, static fn( int $value ): bool => $value !== $expected ) ) === 0;
    }

	/**
	 * Normalize SQL for fake-query assertions.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	private function normalize_sql( string $query ): string {
		return (string) preg_replace( '/\s+/', ' ', trim( $query ) );
	}

	/**
	 * Check the fake track query's complete selected scope.
	 *
	 * @param string               $query SQL query.
	 * @param array<string, mixed> $row Track row.
	 * @return bool
	 */
	private function media_track_matches_scope( string $query, array $row ): bool {
		$attachment_ids = $this->in_ids( $query, 'entity_id' );
		return (int) $row['course_id'] === (int) $this->matches( $query, '/\bcourse_id\s*=\s*(\d+)/i' )[0]
			&& 'attachment' === $row['entity_type']
			&& 'main' === $row['role']
			&& 'ready' === $row['readiness_status']
			&& null !== $attachment_ids
			&& in_array( (int) $row['entity_id'], $attachment_ids, true );
	}

	/**
	 * Check the fake source query's selected track and readiness scope.
	 *
	 * @param string               $query SQL query.
	 * @param array<string, mixed> $row Source row.
	 * @return bool
	 */
	private function media_source_matches_scope( string $query, array $row ): bool {
		$track_ids = $this->in_ids( $query, 'track_id' );
		return 'ready' === $row['readiness_status']
			&& null !== $track_ids
			&& in_array( (int) $row['track_id'], $track_ids, true );
	}
}

function translation_reader_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Translation source reader test failed: {$message}\n" ); exit( 1 ); }
}

/**
 * Assert the finite required-source-read error.
 *
 * @param mixed  $result Service result.
 * @param string $context Assertion context.
 * @return void
 */
function translation_reader_assert_unavailable( $result, string $context ): void {
	translation_reader_assert(
		is_wp_error( $result )
		&& 'translation_source_read_failed' === $result->get_error_code()
		&& 'Could not read the translation source.' === $result->get_error_message()
		&& 503 === ( $result->get_error_data()['status'] ?? null ),
		$context . ': required read did not return the finite 503 error'
	);
}

/**
 * Install the isolated fake database for a fixture case.
 *
 * @param IARF_LMS_Translation_Source_Reader_Test_DB $database Test database.
 * @return void
 */
function translation_reader_use_test_db( IARF_LMS_Translation_Source_Reader_Test_DB $database ): void {
	global $wpdb;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The fixture swaps in its isolated fake database.
	$wpdb = $database;
}

function translation_reader_state(): array {
    $service_path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
    $selected_case = null;
    foreach ( array_slice( $GLOBALS['argv'] ?? [], 1 ) as $argument ) {
        if ( str_starts_with( $argument, '--service=' ) ) $service_path = substr( $argument, strlen( '--service=' ) );
        elseif ( str_starts_with( $argument, '--case=' ) ) $selected_case = substr( $argument, strlen( '--case=' ) );
    }
    require_once $service_path;
    return [ $service_path, $selected_case ];
}

function translation_reader_load_facade( IARF_LMS_Localization_Service $service, int $course_id, $identities = null ) {
    $method = new ReflectionMethod( IARF_LMS_Localization_Service::class, 'load_translation_source_units' );
    $method->setAccessible( true );
    return $method->invoke( $service, $course_id, $identities );
}

function translation_reader_units( array $loaded ): array {
    return array_map( static fn( array $unit ): string => $unit['entity_type'] . ':' . $unit['entity_id'], $loaded['units'] );
}

function translation_reader_prepared_for( IARF_LMS_Translation_Source_Reader_Test_DB $db, string $table ): array {
    return array_values( array_filter( $db->prepared, static fn( array $query ): bool => false !== strpos( $query['sql'], $table ) ) );
}

function translation_reader_selected_tables( IARF_LMS_Translation_Source_Reader_Test_DB $db ): array {
    return array_column( $db->selects, 'table' );
}

function translation_reader_fixed_hashes(): array {
    return [
        'course:9' => '{"source_language":"en-US","title":"Source course","description":"Course description","material_identity":null}',
        'syllabus:2' => '{"source_language":"en-US","title":"Source lesson","description":"Lesson description","material_identity":null}',
        'syllabus:3' => '{"source_language":"en-US","title":"Source closing","description":"Closing description","material_identity":null}',
        'syllabus:4' => '{"source_language":"en-US","title":"Source intro","description":"Introduction description","material_identity":null}',
		'attachment:101' => '{"source_language":"en-US","title":"Handout A","description":"PDF document A","material_identity":{"kind":"library_version","library_item_id":700,"library_sync_mode":"owned","file_version_id":11,"version":{"id":11,"item_id":700,"source_type":"gdrive","source_value":"versions/file-11","source_hash":"version-hash-11","source_version_id":4,"version_role":"main","language_code":"pt-BR","timeline_group":"lecture-1","readiness_status":"ready"}}}',
		'attachment:102' => '{"source_language":"en-US","title":"Handout B","description":"PDF document B","material_identity":{"kind":"library_version","library_item_id":700,"library_sync_mode":"linked","file_version_id":11,"version":{"id":11,"item_id":700,"source_type":"gdrive","source_value":"versions/file-11","source_hash":"version-hash-11","source_version_id":4,"version_role":"main","language_code":"pt-BR","timeline_group":"lecture-1","readiness_status":"ready"}}}',
		'attachment:103' => '{"source_language":"en-US","title":"Missing version","description":"PDF document C","material_identity":{"kind":"library_version","library_item_id":701,"library_sync_mode":"owned","file_version_id":12,"version":null}}',
		'attachment:104' => '{"source_language":"en-US","title":"Zero version","description":"PDF document D","material_identity":{"kind":"library_version","library_item_id":0,"library_sync_mode":"owned","file_version_id":0,"version":null}}',
    ];
}

/**
 * Add one canonical ready attachment source to the isolated fake database.
 *
 * @param IARF_LMS_Translation_Source_Reader_Test_DB $database Test database.
 * @param int                                        $version_id Library version ID.
 * @param int                                        $track_id Media track ID.
 * @param int                                        $source_id Media source ID.
 * @param array                                      $track_overrides Track field overrides.
 * @param array                                      $source_overrides Source field overrides.
 * @return void
 */
function translation_reader_add_main_source( $database, $version_id, $track_id = 301, $source_id = 501, $track_overrides = array(), $source_overrides = array() ) {
	$database->media_tracks[ $track_id ]   = array_merge(
		array(
			'id'               => $track_id,
			'course_id'        => 9,
			'entity_type'      => 'attachment',
			'entity_id'        => 101,
			'role'             => 'main',
			'readiness_status' => 'ready',
			'is_default'       => 1,
			'sort_order'       => 0,
		),
		$track_overrides
	);
	$database->media_sources[ $source_id ] = array_merge(
		array(
			'id'                 => $source_id,
			'track_id'           => $track_id,
			'library_version_id' => $version_id,
			'readiness_status'   => 'ready',
			'is_default'         => 1,
		),
		$source_overrides
	);
}

/**
 * Add canonical version metadata distinct from the flat fixture version.
 *
 * @param IARF_LMS_Translation_Source_Reader_Test_DB $database Test database.
 * @param int                                        $version_id Library version ID.
 * @return void
 */
function translation_reader_add_version( $database, $version_id ) {
	$database->versions[ $version_id ] = array(
		'id'                => $version_id,
		'item_id'           => 700,
		'source_type'       => 'gdrive',
		'source_value'      => 'versions/file-' . $version_id,
		'source_hash'       => 'canonical-hash-' . $version_id,
		'source_version_id' => 0,
		'version_role'      => 'main',
		'language_code'     => 'de',
		'timeline_group'    => '',
		'readiness_status'  => 'ready',
	);
}

[$service_path, $selected_case] = translation_reader_state();

$cases = [];
$cases['unfiltered_payload_hash_parity'] = static function (): void {
    global $wpdb;
    $wpdb = new IARF_LMS_Translation_Source_Reader_Test_DB();
		$wpdb->last_error = 'stale error from an unrelated query';
    $service = new IARF_LMS_Localization_Service();
    translation_reader_assert( IARF_LMS_Localization_Service::class === get_class( $service ), 'fixture must exercise the real localization service' );
    $loaded = translation_reader_load_facade( $service, 9 );
    translation_reader_assert( ! is_wp_error( $loaded ) && 'en-US' === $loaded['source_language'] && 8 === $loaded['content_revision'], 'unfiltered read did not normalize source language or revision' );
    translation_reader_assert( [ 'course:9', 'syllabus:4', 'syllabus:3', 'syllabus:2', 'attachment:101', 'attachment:102', 'attachment:104', 'attachment:103' ] === translation_reader_units( $loaded ), 'source units did not retain the specified cross-type and DB order' );
    $by_identity = [];
    foreach ( $loaded['units'] as $unit ) $by_identity[$unit['entity_type'] . ':' . $unit['entity_id']] = $unit;
    foreach ( [
        'course:9' => [ 0, -1, 'Source course', 'Course description' ],
        'syllabus:2' => [ 7, 10, 'Source lesson', 'Lesson description' ],
        'attachment:101' => [ 2, 1, 'Handout A', 'PDF document A' ],
    ] as $identity => $expected ) {
        $unit = $by_identity[$identity];
        translation_reader_assert( $expected === [ $unit['parent_id'], $unit['sort_order'], $unit['title'], $unit['description'] ], 'workspace source context differed for ' . $identity );
    }
    foreach ( translation_reader_fixed_hashes() as $identity => $json ) translation_reader_assert( hash( 'sha256', $json ) === $by_identity[$identity]['source_hash'], 'canonical fixed payload hash differed for ' . $identity );
	translation_reader_assert( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_free_library_item_versions' ) === translation_reader_selected_tables( $wpdb ), 'unfiltered read did not use the fixed six-query budget with canonical tracks' );
    translation_reader_assert( [ 9 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_courses' )[0]['bindings'] && false !== strpos( translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_courses' )[0]['sql'], 'WHERE id = %d' ), 'course read was not scoped to course 9' );
    translation_reader_assert( [ 9 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_syllabus' )[0]['bindings'] && [ 9 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_attachments' )[0]['bindings'], 'unfiltered child reads were not scoped to course 9' );
    translation_reader_assert( false !== strpos( translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_syllabus' )[0]['sql'], 'WHERE course_id = %d' ) && false !== strpos( translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_attachments' )[0]['sql'], 'WHERE course_id = %d' ), 'unfiltered child SELECTs omitted their course predicates' );
    translation_reader_assert( [ 11, 12 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' )[0]['bindings'] && false !== strpos( translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' )[0]['sql'], 'WHERE id IN (%d,%d)' ), 'shared version IDs were not deduplicated before the version read' );
    foreach ( [ [ 'course', 9 ], [ 'syllabus', 2 ], [ 'syllabus', 3 ], [ 'syllabus', 4 ], [ 'attachment', 101 ], [ 'attachment', 102 ], [ 'attachment', 103 ], [ 'attachment', 104 ] ] as [ $type, $id ] ) {
        $scalar = $service->source_hash( 9, $type, $id );
        translation_reader_assert( ! is_wp_error( $scalar ) && $by_identity[$type . ':' . $id]['source_hash'] === $scalar, 'scalar and bulk hash differed for ' . $type . ':' . $id );
    }
    translation_reader_assert( 12 === $wpdb->attachments[103]['file_version_id'] && 0 === $wpdb->attachments[104]['file_version_id'] && ! isset( $wpdb->versions[12] ), 'missing and zero-version fixture rows were altered' );
};

$cases['filtered_reads_and_empty_selection'] = static function (): void {
    global $wpdb;
    $service = new IARF_LMS_Localization_Service();
	foreach ( array(
		array(
			'course',
			array(
				array(
					'entity_type' => 'course',
					'entity_id'   => 9,
				),
			),
			array( 'course:9' ),
			array( 'wp_iarf_lms_courses' ),
		),
		array(
			'syllabus',
			array(
				array(
					'entity_type' => 'syllabus',
					'entity_id'   => 2,
				),
			),
			array( 'syllabus:2' ),
			array( 'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus' ),
		),
		array(
			'attachment',
			array(
				array(
					'entity_type' => 'attachment',
					'entity_id'   => 101,
				),
			),
			array( 'attachment:101' ),
			array( 'wp_iarf_lms_courses', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_free_library_item_versions' ),
		),
	) as list( $name, $identities, $expected_units, $expected_tables ) ) {
        $wpdb = new IARF_LMS_Translation_Source_Reader_Test_DB();
        $loaded = translation_reader_load_facade( $service, 9, $identities );
        translation_reader_assert( $expected_units === translation_reader_units( $loaded ), $name . ' identity filter returned wrong units: ' . implode( ',', translation_reader_units( $loaded ) ) );
        translation_reader_assert( $expected_tables === translation_reader_selected_tables( $wpdb ), $name . ' identity filter read an unrequested child table' );
    }
    $wpdb = new IARF_LMS_Translation_Source_Reader_Test_DB();
    $requested = [
        [ 'entity_type' => 'course', 'entity_id' => 9 ], [ 'entity_type' => 'COURSE', 'entity_id' => 9 ],
        [ 'entity_type' => 'syllabus', 'entity_id' => 2 ], [ 'entity_type' => 'syllabus', 'entity_id' => 2 ], [ 'entity_type' => 'syllabus', 'entity_id' => 902 ], [ 'entity_type' => 'syllabus', 'entity_id' => 999 ],
        [ 'entity_type' => 'attachment', 'entity_id' => 101 ], [ 'entity_type' => 'attachment', 'entity_id' => 101 ], [ 'entity_type' => 'attachment', 'entity_id' => 199 ], [ 'entity_type' => 'attachment', 'entity_id' => 999 ],
        [ 'entity_type' => 'unknown', 'entity_id' => 1 ],
    ];
    $combined = translation_reader_load_facade( $service, 9, $requested );
    translation_reader_assert( [ 'course:9', 'syllabus:2', 'attachment:101' ] === translation_reader_units( $combined ), 'duplicates, missing IDs, or foreign-course rows escaped filters' );
    translation_reader_assert( [ 9, 2, 902, 999 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_syllabus' )[0]['bindings'], 'syllabus IN filter bindings did not deduplicate and preserve identity values' );
    translation_reader_assert( [ 9, 101, 199, 999 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_attachments' )[0]['bindings'], 'attachment IN filter bindings did not deduplicate and preserve identity values' );
    translation_reader_assert( false !== strpos( translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_syllabus' )[0]['sql'], 'WHERE course_id = %d AND id IN (%d,%d,%d)' ) && false !== strpos( translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_attachments' )[0]['sql'], 'WHERE course_id = %d AND id IN (%d,%d,%d)' ), 'filtered child reads omitted or changed the owning-course/identity predicates' );
    translation_reader_assert( [ 11 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' )[0]['bindings'], 'filtered shared version ID was not deduplicated' );
    $wpdb = new IARF_LMS_Translation_Source_Reader_Test_DB();
    $empty = translation_reader_load_facade( $service, 9, [] );
    translation_reader_assert( [] === $empty['units'] && [ 'wp_iarf_lms_courses' ] === translation_reader_selected_tables( $wpdb ), 'empty identity list read child tables or returned units' );
};

$cases['scalar_validation_and_course_scope']      = static function (): void {
	global $wpdb;
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$service = new IARF_LMS_Localization_Service();
	$invalid = $service->source_hash( 9, 'video', 1 );
	translation_reader_assert( is_wp_error( $invalid ) && 'invalid_localization_entity' === $invalid->get_error_code() && 400 === $invalid->get_error_data()['status'], 'invalid scalar type did not return the existing 400 error' );
	translation_reader_assert( array() === $wpdb->selects && array() === $wpdb->prepared, 'invalid scalar type performed a query' );
	foreach ( array( array( 'course', 99 ), array( 'syllabus', 902 ), array( 'attachment', 199 ) ) as [ $type, $id ] ) {
		$missing = $service->source_hash( 9, $type, $id );
		translation_reader_assert( is_wp_error( $missing ) && 'localization_entity_not_found' === $missing->get_error_code() && 404 === $missing->get_error_data()['status'], 'missing or foreign ' . $type . ' did not return the existing 404 error' );
	}
	$foreign_course_identity = $service->source_hash( 9, 'course', 10 );
	translation_reader_assert( is_wp_error( $foreign_course_identity ) && 'localization_entity_not_found' === $foreign_course_identity->get_error_code() && 404 === $foreign_course_identity->get_error_data()['status'], 'course identity other than its owning course returned a hash' );
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$missing_course = translation_reader_load_facade( $service, 999 );
	translation_reader_assert( is_wp_error( $missing_course ) && 'course_not_found' === $missing_course->get_error_code() && 404 === $missing_course->get_error_data()['status'], 'missing course load did not return 404' );
	translation_reader_assert( array( 'wp_iarf_lms_courses' ) === translation_reader_selected_tables( $wpdb ) && array( 999 ) === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_courses' )[0]['bindings'], 'missing course load made extra reads or used the wrong course ID' );
	$scalar_missing_course = $service->source_hash( 999, 'course', 999 );
	translation_reader_assert( is_wp_error( $scalar_missing_course ) && 'localization_entity_not_found' === $scalar_missing_course->get_error_code() && 404 === $scalar_missing_course->get_error_data()['status'], 'scalar missing course did not map to the existing entity 404' );
};
$cases['stored_library_sync_modes_must_be_exact'] = static function (): void {
	global $wpdb;
	$service       = new IARF_LMS_Localization_Service();
	$invalid_modes = array(
		array( 'missing', null, true ),
		array( 'null', null, false ),
		array( 'empty', '', false ),
		array( 'junk', 'shared', false ),
		array( 'noncanonical', 'Owned', false ),
		array( 'non_string', 7, false ),
	);
	foreach ( $invalid_modes as [ $name, $mode, $missing ] ) {
		$database = new IARF_LMS_Translation_Source_Reader_Test_DB();
		if ( $missing ) {
			unset( $database->attachments[101]['library_sync_mode'] );
		} else {
			$database->attachments[101]['library_sync_mode'] = $mode;
		}
		translation_reader_use_test_db( $database );
		$result = translation_reader_load_facade(
			$service,
			9,
			array(
				array(
					'entity_type' => 'attachment',
					'entity_id'   => 101,
				),
			)
		);
		translation_reader_assert_unavailable( $result, 'current attachment mode ' . $name );
		translation_reader_assert( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_attachments' ) === translation_reader_selected_tables( $wpdb ), 'invalid current mode reached media or version identity reads for ' . $name );
		if ( is_string( $mode ) && '' !== $mode ) {
			translation_reader_assert( ! str_contains( wp_json_encode( $result->get_error_data() ), $mode ), 'source-read failure exposed stored mode for ' . $name );
		}
	}
};
$cases['source_entities_uses_bulk_projection']    = static function (): void {
	global $wpdb;
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$service = new IARF_LMS_Localization_Service();
	$loaded  = translation_reader_load_facade( $service, 9 );
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$entities = $service->get_source_entities( 9 );
	translation_reader_assert( ! is_wp_error( $entities ), 'source-entity facade returned an error for a healthy course' );
	$expected = array_map(
		static fn( array $unit ): array => array(
			'entity_type' => $unit['entity_type'],
			'entity_id'   => (int) $unit['entity_id'],
			'source_hash' => $unit['source_hash'],
		),
		$loaded['units']
	);
	translation_reader_assert( $expected === $entities, 'source-entity facade did not preserve exact sorted bulk fields and hashes' );
	translation_reader_assert( 6 === count( $wpdb->selects ) && array( 'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_free_library_item_versions' ) === translation_reader_selected_tables( $wpdb ), 'source-entity facade did not keep the full six-query budget with canonical tracks' );

	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->courses = array();
	$missing       = $service->get_source_entities( 9 );
	translation_reader_assert( is_wp_error( $missing ) && 'localization_entity_not_found' === $missing->get_error_code() && 404 === $missing->get_error_data()['status'], 'source-entity facade did not retain its missing-course 404' );
};

$cases['required_read_fault_matrix'] = static function (): void {
	global $wpdb;
	$service = new IARF_LMS_Localization_Service();
	$matrix  = array(
		'wp_iarf_lms_courses'           => array( 'sql_error', 'throw', 'false', 'malformed', 'wrong_owner', 'nonpositive_id' ),
		'wp_iarf_lms_syllabus'          => array( 'sql_error', 'throw', 'null', 'false', 'malformed', 'wrong_owner', 'nonpositive_id' ),
		'wp_iarf_lms_attachments'       => array( 'sql_error', 'throw', 'null', 'false', 'malformed', 'wrong_owner', 'nonpositive_id' ),
		'wp_free_library_item_versions' => array( 'sql_error', 'throw', 'null', 'false', 'malformed', 'nonpositive_id' ),
		'wp_iarf_lms_media_tracks'      => array( 'sql_error', 'throw', 'null', 'false', 'malformed', 'wrong_owner', 'nonpositive_id', 'overflow_id', 'overflow_sort_order', 'fractional_sort_order', 'invalid_flag', 'duplicate', 'foreign_row' ),
	);
	foreach ( $matrix as $table => $faults ) {
		foreach ( $faults as $fault ) {
			translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
			if ( 'wp_iarf_lms_media_tracks' === $table ) {
				translation_reader_add_main_source( $wpdb, 13 );
			}
			$wpdb->faults[ $table ] = $fault;
			translation_reader_assert_unavailable( translation_reader_load_facade( $service, 9 ), $table . '/' . $fault );
		}
	}
	foreach ( array( 'sql_error', 'throw', 'null', 'false', 'malformed', 'nonpositive_id', 'overflow_id', 'overflow_library_version', 'invalid_flag', 'duplicate', 'foreign_row' ) as $fault ) {
		translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
		translation_reader_add_main_source( $wpdb, 13 );
		$wpdb->faults['wp_iarf_lms_media_sources'] = $fault;
		translation_reader_assert_unavailable( translation_reader_load_facade( $service, 9 ), 'wp_iarf_lms_media_sources/' . $fault );
	}

	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->throw_prepare_table = 'wp_iarf_lms_syllabus';
	translation_reader_assert_unavailable( translation_reader_load_facade( $service, 9 ), 'syllabus prepare exception' );

	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->faults['wp_free_library_item_versions'] = 'sql_error';
	translation_reader_assert_unavailable( $service->source_hash( 9, 'attachment', 101 ), 'scalar attachment source/version failure' );
	translation_reader_assert( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_free_library_item_versions' ) === translation_reader_selected_tables( $wpdb ), 'scalar source failure did not use the same filtered required reads' );

	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->faults['wp_iarf_lms_syllabus'] = 'sql_error';
	translation_reader_assert_unavailable( $service->get_source_entities( 9 ), 'source-entity facade child failure' );
};

$cases['encoding_failure_is_unavailable']  = static function (): void {
	global $wpdb;
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$service                                      = new IARF_LMS_Localization_Service();
	$GLOBALS['translation_reader_encode_failure'] = true;
	$result                                       = $service->source_hash( 9, 'course', 9 );
	$GLOBALS['translation_reader_encode_failure'] = false;
	translation_reader_assert_unavailable( $result, 'JSON encoding failure' );
};
$cases['fresh_text_and_material_identity'] = static function (): void {
    global $wpdb;
    $wpdb = new IARF_LMS_Translation_Source_Reader_Test_DB();
    $service = new IARF_LMS_Localization_Service();
    $initial = $service->source_hash( 9, 'attachment', 101 );
    foreach ( [
        [ 'source_value', 'versions/file-11-renamed' ], [ 'source_hash', 'version-hash-updated' ],
        [ 'source_version_id', 5 ], [ 'timeline_group', 'lecture-2' ],
    ] as [ $field, $value ] ) {
        $before = $wpdb->versions[11][$field];
        $wpdb->versions[11][$field] = $value;
        $changed = $service->source_hash( 9, 'attachment', 101 );
        translation_reader_assert( ! is_wp_error( $changed ) && $changed !== $initial, 'fresh read ignored material identity field ' . $field );
        $wpdb->versions[11][$field] = $before;
    }
	$wpdb->attachments[101]['file_version_id'] = 12;
	translation_reader_assert( $initial === $service->source_hash( 9, 'attachment', 101 ), 'obsolete mirror changed canonical identity' );
	$wpdb->media_sources[501]['library_version_id'] = 12;
	translation_reader_assert( $initial !== $service->source_hash( 9, 'attachment', 101 ), 'fresh read ignored canonical selection change' );
	$wpdb->media_sources[501]['library_version_id'] = 11;
	$bulk_before                                    = translation_reader_load_facade(
		$service,
		9,
		array(
			array(
				'entity_type' => 'attachment',
				'entity_id'   => 101,
			),
		)
	);
	$wpdb->versions[11]['source_version_id']        = 5;
	$bulk_after                                     = translation_reader_load_facade(
		$service,
		9,
		array(
			array(
				'entity_type' => 'attachment',
				'entity_id'   => 101,
			),
		)
	);
    translation_reader_assert( $bulk_before['units'][0]['source_hash'] !== $bulk_after['units'][0]['source_hash'] && $bulk_after['units'][0]['source_hash'] === $service->source_hash( 9, 'attachment', 101 ), 'bulk reads ignored a fresh material identity or differed from the scalar hash' );
    $wpdb->versions[11]['source_version_id'] = 4;
    $loaded_before = translation_reader_load_facade( $service, 9 );
    $old_course_hash = $service->source_hash( 9, 'course', 9 );
    $clone = clone $service;
    $wpdb->courses[9]['description'] = 'Updated course description';
    $clone_course_hash = $clone->source_hash( 9, 'course', 9 );
    $loaded_after = translation_reader_load_facade( $clone, 9 );
    translation_reader_assert( ! is_wp_error( $clone_course_hash ) && $old_course_hash !== $clone_course_hash, 'cloned service reused cached canonical text' );
    translation_reader_assert( $loaded_before['units'][0]['source_hash'] !== $loaded_after['units'][0]['source_hash'], 'bulk facade reused cached canonical text after a change' );
};

$cases['bulk_query_scaling'] = static function (): void {
    global $wpdb;
    $service = new IARF_LMS_Localization_Service();
    foreach ( [ 1, 10, 100 ] as $count ) {
        $wpdb = new IARF_LMS_Translation_Source_Reader_Test_DB();
        $wpdb->attachments = [];
        for ( $index = 1; $index <= $count; $index++ ) {
            $id                       = 5000 + $index;
			$wpdb->attachments[ $id ] = array(
				'id'                => $id,
				'course_id'         => 9,
				'syllabus_id'       => 2,
				'sort_order'        => $index,
				'custom_title'      => 'Scale ' . $index,
				'description'       => 'Scale description',
				'library_item_id'   => 700,
				'library_sync_mode' => 'owned',
				'file_version_id'   => 11,
				'url'               => 'https://files.example/scale.pdf',
				'original_filename' => 'scale.pdf',
			);
			translation_reader_add_main_source( $wpdb, 11, 1000 + $index, 2000 + $index, array( 'entity_id' => $id ) );
        }
        $loaded = translation_reader_load_facade( $service, 9 );
        translation_reader_assert( ! is_wp_error( $loaded ) && $count + 4 === count( $loaded['units'] ), 'scale fixture returned the wrong number of units for N=' . $count );
		translation_reader_assert( 6 === count( $wpdb->selects ) && array( 'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_free_library_item_versions' ) === translation_reader_selected_tables( $wpdb ), 'bulk reads scaled with units for N=' . $count );
        translation_reader_assert( 1 === count( translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' ) ) && [ 11 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' )[0]['bindings'], 'shared version triggered repeated reads or duplicate IDs for N=' . $count );
        translation_reader_assert( 1 === count( translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_attachments' ) ) && [ 9 ] === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_attachments' )[0]['bindings'] && false !== strpos( translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_attachments' )[0]['sql'], 'WHERE course_id = %d' ), 'attachment rows were not loaded in one course-scoped query for N=' . $count );
    }
    $wpdb = new IARF_LMS_Translation_Source_Reader_Test_DB();
    $wpdb->attachments = [];
    $loaded = translation_reader_load_facade( $service, 9 );
	translation_reader_assert( 3 === count( $wpdb->selects ) && ! in_array( 'wp_iarf_lms_media_tracks', translation_reader_selected_tables( $wpdb ), true ) && ! in_array( 'wp_iarf_lms_media_sources', translation_reader_selected_tables( $wpdb ), true ) && ! in_array( 'wp_free_library_item_versions', translation_reader_selected_tables( $wpdb ), true ), 'empty material identity set performed an unnecessary material read' );
};

$cases['canonical_attachment_material_identity'] = static function (): void {
	global $wpdb;
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	translation_reader_add_version( $wpdb, 13 );
	translation_reader_add_main_source( $wpdb, 13 );
	$service = new IARF_LMS_Localization_Service();
	$hash    = $service->source_hash( 9, 'attachment', 101 );
	$payload = '{"source_language":"en-US","title":"Handout A","description":"PDF document A","material_identity":{"kind":"library_version","library_item_id":700,"library_sync_mode":"owned","file_version_id":13,"version":{"id":13,"item_id":700,"source_type":"gdrive","source_value":"versions/file-13","source_hash":"canonical-hash-13","source_version_id":0,"version_role":"main","language_code":"de","timeline_group":"","readiness_status":"ready"}}}';
	translation_reader_assert( ! is_wp_error( $hash ) && hash( 'sha256', $payload ) === $hash, 'canonical attachment identity did not match the independent fixed payload hash' );
	translation_reader_assert( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_free_library_item_versions' ) === translation_reader_selected_tables( $wpdb ), 'canonical scalar attachment read did not use the five bounded source reads' );
	translation_reader_assert( array( 9, 101 ) === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_media_tracks' )[0]['bindings'] && array( 301 ) === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_media_sources' )[0]['bindings'] && array( 13 ) === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' )[0]['bindings'], 'canonical reads were not scoped to exact course, attachment, track, and selected version IDs' );

	$flat_fields = array(
		'file_version_id'   => 12,
		'gdrive_file_id'    => 'changed-drive-id',
		'url'               => 'https://changed.example/file.pdf',
		'original_filename' => 'changed.pdf',
	);
	foreach ( $flat_fields as $field => $value ) {
		$before                           = $wpdb->attachments[101][ $field ];
		$wpdb->attachments[101][ $field ] = $value;
		translation_reader_assert( $hash === $service->source_hash( 9, 'attachment', 101 ), 'canonical hash changed with stale flat mirror field ' . $field );
		$wpdb->attachments[101][ $field ] = $before;
	}
	foreach ( array_keys( $flat_fields ) as $field ) {
		$wpdb->attachments[101][ $field ] = 'file_version_id' === $field ? 0 : '';
	}
	translation_reader_assert( $hash === $service->source_hash( 9, 'attachment', 101 ), 'clearing all flat mirrors changed a canonical review hash' );
	$wpdb->versions[13]['source_hash'] = 'changed-canonical-hash';
	translation_reader_assert( $hash !== $service->source_hash( 9, 'attachment', 101 ), 'canonical hash ignored selected Library version metadata' );

	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	translation_reader_add_main_source( $wpdb, 13 );
	$missing_version_hash = $service->source_hash( 9, 'attachment', 101 );
	$missing_payload      = '{"source_language":"en-US","title":"Handout A","description":"PDF document A","material_identity":{"kind":"library_version","library_item_id":700,"library_sync_mode":"owned","file_version_id":13,"version":null}}';
	translation_reader_assert( ! is_wp_error( $missing_version_hash ) && hash( 'sha256', $missing_payload ) === $missing_version_hash, 'missing canonical version metadata restored a conflicting flat pin' );
	translation_reader_assert( array( 13 ) === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' )[0]['bindings'], 'cleanly missing canonical metadata read the ignored flat version ID' );

	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	translation_reader_add_version( $wpdb, 13 );
	$wpdb->versions[13]['readiness_status'] = 'draft';
	translation_reader_add_main_source( $wpdb, 13 );
	$unready_hash    = $service->source_hash( 9, 'attachment', 101 );
	$unready_payload = '{"source_language":"en-US","title":"Handout A","description":"PDF document A","material_identity":{"kind":"library_version","library_item_id":700,"library_sync_mode":"owned","file_version_id":13,"version":{"id":13,"item_id":700,"source_type":"gdrive","source_value":"versions/file-13","source_hash":"canonical-hash-13","source_version_id":0,"version_role":"main","language_code":"de","timeline_group":"","readiness_status":"draft"}}}';
	translation_reader_assert( ! is_wp_error( $unready_hash ) && hash( 'sha256', $unready_payload ) === $unready_hash, 'unready canonical metadata fell back to the conflicting flat pin' );
};

$cases['canonical_selector_order_and_query_budgets'] = static function (): void {
	global $wpdb;
	$service = new IARF_LMS_Localization_Service();
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->media_tracks  = array();
	$wpdb->media_sources = array();
	foreach ( array( 17, 18, 19, 20 ) as $version_id ) {
		translation_reader_add_version( $wpdb, $version_id );
	}
	translation_reader_add_main_source(
		$wpdb,
		17,
		305,
		701,
		array(
			'is_default' => 1,
			'sort_order' => 0,
		),
		array( 'is_default' => 1 )
	);
	translation_reader_add_main_source(
		$wpdb,
		19,
		305,
		700,
		array(
			'is_default' => 1,
			'sort_order' => 0,
		),
		array( 'is_default' => 1 )
	);
	translation_reader_add_main_source(
		$wpdb,
		18,
		306,
		601,
		array(
			'is_default' => 1,
			'sort_order' => 0,
		),
		array( 'is_default' => 1 )
	);
	translation_reader_add_main_source(
		$wpdb,
		20,
		320,
		801,
		array(
			'is_default' => 0,
			'sort_order' => 0,
		),
		array( 'is_default' => 1 )
	);
	$loaded = translation_reader_load_facade( $service, 9 );
	translation_reader_assert( ! is_wp_error( $loaded ), 'ordered canonical fixture returned an error' );
	$unit            = array_values( array_filter( $loaded['units'], static fn( array $row ): bool => 'attachment' === $row['entity_type'] && 101 === $row['entity_id'] ) )[0];
	$track_query     = translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_media_tracks' )[0];
	$source_query    = translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_media_sources' )[0];
	$ordered_payload = '{"source_language":"en-US","title":"Handout A","description":"PDF document A","material_identity":{"kind":"library_version","library_item_id":700,"library_sync_mode":"owned","file_version_id":19,"version":{"id":19,"item_id":700,"source_type":"gdrive","source_value":"versions/file-19","source_hash":"canonical-hash-19","source_version_id":0,"version_role":"main","language_code":"de","timeline_group":"","readiness_status":"ready"}}}';
	translation_reader_assert( hash( 'sha256', $ordered_payload ) === $unit['source_hash'], 'selector did not use the first ordered source in the first tied default track' );
	translation_reader_assert( false !== strpos( $track_query['sql'], "WHERE course_id = %d AND entity_type = 'attachment' AND role = 'main' AND readiness_status = 'ready'" ) && false !== strpos( $track_query['sql'], 'AND entity_id IN (' ) && false !== strpos( $track_query['sql'], 'ORDER BY entity_id ASC, is_default DESC, sort_order ASC, id ASC' ), 'canonical track read lost its bounded membership predicates or selector order' );
	translation_reader_assert( false !== strpos( $source_query['sql'], "readiness_status = 'ready' ORDER BY is_default DESC, id ASC" ) && 6 === count( $wpdb->selects ), 'canonical read did not preserve source order or fixed six-query budget' );

	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->media_tracks  = array();
	$wpdb->media_sources = array();
	translation_reader_add_version( $wpdb, 13 );
	translation_reader_add_main_source( $wpdb, 13 );
	$filtered = translation_reader_load_facade(
		$service,
		9,
		array(
			array(
				'entity_type' => 'attachment',
				'entity_id'   => 101,
			),
		)
	);
	translation_reader_assert( ! is_wp_error( $filtered ) && 5 === count( $wpdb->selects ) && array( 9, 101 ) === translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_media_tracks' )[0]['bindings'], 'attachment-filtered read exceeded the five-query budget or broadened track membership' );

	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->media_tracks  = array();
	$wpdb->media_sources = array();
	$flat                = translation_reader_load_facade( $service, 9 );
	translation_reader_assert( ! is_wp_error( $flat ) && 4 === count( $wpdb->selects ) && array() === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' ), 'no-track full read queried an obsolete version or exceeded four queries' );
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->media_tracks  = array();
	$wpdb->media_sources = array();
	$wpdb->attachments   = array();
	$empty               = translation_reader_load_facade( $service, 9 );
	translation_reader_assert( ! is_wp_error( $empty ) && 3 === count( $wpdb->selects ) && ! in_array( 'wp_iarf_lms_media_tracks', translation_reader_selected_tables( $wpdb ), true ) && ! in_array( 'wp_iarf_lms_media_sources', translation_reader_selected_tables( $wpdb ), true ), 'no attachments performed canonical track/source reads' );
};

$cases['ineligible_main_candidates_are_fileless'] = static function (): void {
	global $wpdb;
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->media_tracks      = array(
		1 => array(
			'id'               => 1,
			'course_id'        => 9,
			'entity_type'      => 'attachment',
			'entity_id'        => 101,
			'role'             => 'translated_document',
			'readiness_status' => 'ready',
			'is_default'       => 1,
			'sort_order'       => 0,
		),
		2 => array(
			'id'               => 2,
			'course_id'        => 9,
			'entity_type'      => 'attachment',
			'entity_id'        => 101,
			'role'             => 'main',
			'readiness_status' => 'draft',
			'is_default'       => 1,
			'sort_order'       => 0,
		),
		3 => array(
			'id'               => 3,
			'course_id'        => 9,
			'entity_type'      => 'syllabus',
			'entity_id'        => 2,
			'role'             => 'main',
			'readiness_status' => 'ready',
			'is_default'       => 1,
			'sort_order'       => 0,
		),
		4 => array(
			'id'               => 4,
			'course_id'        => 9,
			'entity_type'      => 'attachment',
			'entity_id'        => 101,
			'role'             => 'main',
			'readiness_status' => 'ready',
			'is_default'       => 1,
			'sort_order'       => 0,
		),
	);
	$wpdb->media_sources[41] = array(
		'id'                 => 41,
		'track_id'           => 4,
		'library_version_id' => 0,
		'readiness_status'   => 'ready',
		'is_default'         => 1,
	);
	$wpdb->media_sources[42] = array(
		'id'                 => 42,
		'track_id'           => 4,
		'library_version_id' => 19,
		'readiness_status'   => 'draft',
		'is_default'         => 1,
	);

	$service          = new IARF_LMS_Localization_Service();
	$hash             = $service->source_hash( 9, 'attachment', 101 );
	$fileless_payload = '{"source_language":"en-US","title":"Handout A","description":"PDF document A","material_identity":{"kind":"library_version","library_item_id":700,"library_sync_mode":"owned","file_version_id":0,"version":null}}';
	translation_reader_assert( ! is_wp_error( $hash ) && hash( 'sha256', $fileless_payload ) === $hash, 'ineligible or unpinned candidates restored obsolete flat identity' );
	translation_reader_assert( array() === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' ), 'fileless selection queried obsolete Library version' );
};

$cases['fileless_identity_ignores_obsolete_mirrors'] = static function (): void {
	global $wpdb;
	translation_reader_use_test_db( new IARF_LMS_Translation_Source_Reader_Test_DB() );
	$wpdb->media_tracks  = array();
	$wpdb->media_sources = array();
	$service             = new IARF_LMS_Localization_Service();
	$hash                = $service->source_hash( 9, 'attachment', 101 );
	$payload             = '{"source_language":"en-US","title":"Handout A","description":"PDF document A","material_identity":{"kind":"library_version","library_item_id":700,"library_sync_mode":"owned","file_version_id":0,"version":null}}';
	translation_reader_assert( hash( 'sha256', $payload ) === $hash, 'fileless attachment did not retain deterministic canonical identity' );
	translation_reader_assert( array() === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' ), 'fileless attachment queried the obsolete positive mirror' );
	$query = translation_reader_prepared_for( $wpdb, 'FROM wp_iarf_lms_attachments' )[0]['sql'];
	foreach ( array( 'file_version_id', 'gdrive_file_id', 'url', 'original_filename' ) as $field ) {
		translation_reader_assert( false === strpos( $query, $field ), 'attachment read still selected an obsolete mirror' );
		$wpdb->attachments[101][ $field ] = 'file_version_id' === $field ? 999 : 'obsolete-changed';
	}
	translation_reader_assert( $hash === $service->source_hash( 9, 'attachment', 101 ), 'obsolete mirror changes altered the fileless review identity' );
	foreach ( array( 'file_version_id', 'gdrive_file_id', 'url', 'original_filename' ) as $field ) {
		unset( $wpdb->attachments[101][ $field ] );
	}
	translation_reader_assert( $hash === $service->source_hash( 9, 'attachment', 101 ), 'attachment validation still required obsolete mirrors' );
	translation_reader_assert( array() === translation_reader_prepared_for( $wpdb, 'FROM wp_free_library_item_versions' ), 'mirror mutation or removal restored a Library version lookup' );
	$old_payload = '{"source_language":"en-US","title":"Handout A","description":"PDF document A","material_identity":{"library_item_id":700,"library_sync_mode":"owned","file_version_id":11,"gdrive_file_id":"drive-a","url":"https://files.example/a.pdf","original_filename":"A.pdf","version":null}}';
	translation_reader_assert( hash( 'sha256', $old_payload ) !== $hash, 'obsolete stored review identity silently matched canonical fileless identity' );
};

if ( in_array( '--list-cases', $GLOBALS['argv'] ?? [], true ) ) {
    echo implode( "\n", array_keys( $cases ) ) . "\n";
    exit( 0 );
}
if ( null !== $selected_case ) {
    if ( ! isset( $cases[$selected_case] ) ) { fwrite( STDERR, "Unknown case: {$selected_case}\n" ); exit( 2 ); }
    $cases[$selected_case]();
    echo 'PASS ' . $selected_case . "\n";
    exit( 0 );
}
foreach ( $cases as $name => $case ) { $case(); echo 'PASS ' . $name . "\n"; }
echo "LMS translation source reader behavioral test passed.\n";
