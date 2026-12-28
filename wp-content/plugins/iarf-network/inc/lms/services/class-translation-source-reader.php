<?php
/**
 * Checked source reads for translation identity and freshness fences.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-iarf-lms-attachment-download-source.php';

/**
 * Fresh canonical text and material identities for translation/review fences.
 *
 * Reads only: no row cache, workflow writes, permissions or provider calls.
 */
final class IARF_LMS_Translation_Source_Reader {
	/**
	 * Load canonical source text and material identities in a fixed query set.
	 *
	 * @param int        $course_id Course ID.
	 * @param array|null $identities Optional normalized identity rows.
	 * @return array|WP_Error
	 */
	public function load_units( $course_id, $identities = null ) {
		global $wpdb;
		$course_id = (int) $course_id;
		$course    = $this->checked_read(
			'row',
			"SELECT id, source_language, title, description, content_revision
             FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
			array( $course_id )
		);
		if ( is_wp_error( $course ) ) {
			return $course;
		}
		if ( null === $course ) {
			return new WP_Error( 'course_not_found', 'Course not found.', array( 'status' => 404 ) );
		}
		if ( ! $this->valid_row( $course, array( 'id', 'source_language', 'title', 'description', 'content_revision' ) ) || ! $this->exact_positive_id( $course['id'], $course_id ) ) {
			return $this->read_failed();
		}

		$filtering = is_array( $identities );
		$requested = array(
			'course'     => array(),
			'syllabus'   => array(),
			'attachment' => array(),
		);
		if ( $filtering ) {
			foreach ( $identities as $identity ) {
				$type = sanitize_key( $identity['entity_type'] ?? '' );
				if ( isset( $requested[ $type ] ) ) {
					$requested[ $type ][] = (int) ( $identity['entity_id'] ?? 0 );
				}
			}
			foreach ( $requested as &$ids ) {
				$ids = array_values( array_unique( array_filter( $ids ) ) );
			}
			unset( $ids );
		}

		$source_language = IARF_LMS_Language_Registry::normalize_language( $course['source_language'] ?? '' );
		if ( ! $source_language ) {
			$source_language = 'und';
		}
		$units = array();
		if ( ! $filtering || in_array( $course_id, $requested['course'], true ) ) {
			$hash = $this->hash_unit( $source_language, (string) $course['title'], (string) $course['description'], null );
			if ( is_wp_error( $hash ) ) {
				return $hash;
			}
			$units[] = array(
				'entity_type' => 'course',
				'entity_id'   => $course_id,
				'parent_id'   => 0,
				'sort_order'  => -1,
				'title'       => (string) $course['title'],
				'description' => (string) $course['description'],
				'source_hash' => $hash,
			);
		}

		$syllabus_rows = array();
		if ( ! $filtering || $requested['syllabus'] ) {
			$query    = "SELECT id, course_id, parent_id, sort_order, title, description
                FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d";
			$bindings = array( $course_id );
			if ( $filtering ) {
				$query   .= ' AND id IN (' . implode( ',', array_fill( 0, count( $requested['syllabus'] ), '%d' ) ) . ')';
				$bindings = array_merge( $bindings, $requested['syllabus'] );
			}
			$query        .= ' ORDER BY parent_id ASC, sort_order ASC, id ASC';
			$syllabus_rows = $this->checked_read( 'results', $query, $bindings );
			if ( is_wp_error( $syllabus_rows ) ) {
				return $syllabus_rows;
			}
			foreach ( $syllabus_rows as $row ) {
				if ( ! $this->valid_row( $row, array( 'id', 'course_id', 'parent_id', 'sort_order', 'title', 'description' ) )
					|| ! $this->exact_positive_id( $row['id'], (int) $row['id'] )
					|| ( $filtering && ! in_array( (int) $row['id'], $requested['syllabus'], true ) )
					|| ! $this->exact_positive_id( $row['course_id'], $course_id ) ) {
					return $this->read_failed();
				}
			}
		}
		foreach ( $syllabus_rows as $row ) {
			$hash = $this->hash_unit( $source_language, (string) $row['title'], (string) $row['description'], null );
			if ( is_wp_error( $hash ) ) {
				return $hash;
			}
			$units[] = array(
				'entity_type' => 'syllabus',
				'entity_id'   => (int) $row['id'],
				'parent_id'   => (int) $row['parent_id'],
				'sort_order'  => (int) $row['sort_order'],
				'title'       => (string) $row['title'],
				'description' => (string) $row['description'],
				'source_hash' => $hash,
			);
		}

		$attachment_rows = array();
		if ( ! $filtering || $requested['attachment'] ) {
			$query    = "SELECT id, course_id, syllabus_id, sort_order, custom_title, description, library_item_id,
                    library_sync_mode
                FROM {$wpdb->prefix}iarf_lms_attachments WHERE course_id = %d";
			$bindings = array( $course_id );
			if ( $filtering ) {
				$query   .= ' AND id IN (' . implode( ',', array_fill( 0, count( $requested['attachment'] ), '%d' ) ) . ')';
				$bindings = array_merge( $bindings, $requested['attachment'] );
			}
			$query          .= ' ORDER BY syllabus_id ASC, sort_order ASC, id ASC';
			$attachment_rows = $this->checked_read( 'results', $query, $bindings );
			if ( is_wp_error( $attachment_rows ) ) {
				return $attachment_rows;
			}
			foreach ( $attachment_rows as $row ) {
				if ( ! $this->valid_row( $row, array( 'id', 'course_id', 'syllabus_id', 'sort_order', 'custom_title', 'description', 'library_item_id', 'library_sync_mode' ) )
					|| ! $this->exact_positive_id( $row['id'], (int) $row['id'] )
					|| ( $filtering && ! in_array( (int) $row['id'], $requested['attachment'], true ) )
					|| ! $this->exact_positive_id( $row['course_id'], $course_id ) ) {
					return $this->read_failed();
				}
				if ( ! is_string( $row['library_sync_mode'] ) || ! in_array( $row['library_sync_mode'], array( 'owned', 'linked' ), true ) ) {
					return $this->read_failed();
				}
			}
		}

		$canonical_versions = array();
		if ( $attachment_rows ) {
			$attachment_ids = array_map( static fn( $row ) => (int) $row['id'], $attachment_rows );
			$attachment_set = array_fill_keys( $attachment_ids, true );
			$track_rows     = $this->checked_read(
				'results',
				"SELECT id, course_id, entity_type, entity_id, role, readiness_status, is_default, sort_order
				 FROM {$wpdb->prefix}iarf_lms_media_tracks
				 WHERE course_id = %d AND entity_type = 'attachment' AND role = 'main' AND readiness_status = 'ready'
				 AND entity_id IN (" . implode( ',', array_fill( 0, count( $attachment_ids ), '%d' ) ) . ')
				 ORDER BY entity_id ASC, is_default DESC, sort_order ASC, id ASC',
				array_merge( array( $course_id ), $attachment_ids )
			);
			if ( is_wp_error( $track_rows ) ) {
				return $track_rows;
			}

			$tracks_by_id = array();
			$track_ids    = array();
			foreach ( $track_rows as $track ) {
				if ( ! $this->valid_row( $track, array( 'id', 'course_id', 'entity_type', 'entity_id', 'role', 'readiness_status', 'is_default', 'sort_order' ) )
					|| ! $this->exact_positive_id( $track['id'], (int) $track['id'] )
					|| ! $this->exact_positive_id( $track['course_id'], $course_id )
					|| ! $this->exact_positive_id( $track['entity_id'], (int) $track['entity_id'] )
					|| ! isset( $attachment_set[ (int) $track['entity_id'] ] )
					|| 'attachment' !== $track['entity_type']
					|| 'main' !== $track['role']
					|| 'ready' !== $track['readiness_status']
					|| null === $this->binary_flag( $track['is_default'] )
					|| null === $this->signed_integer( $track['sort_order'] ) ) {
					return $this->read_failed();
				}

				$track_id = (int) $track['id'];
				if ( isset( $tracks_by_id[ $track_id ] ) ) {
					return $this->read_failed();
				}
				$track['id']               = $track_id;
				$track['course_id']        = $course_id;
				$track['entity_id']        = (int) $track['entity_id'];
				$track['is_default']       = $this->binary_flag( $track['is_default'] );
				$track['sort_order']       = $this->signed_integer( $track['sort_order'] );
				$track['sources']          = array();
				$tracks_by_id[ $track_id ] = $track;
				$track_ids[]               = $track_id;
			}

			if ( $track_ids ) {
				$source_rows = $this->checked_read(
					'results',
					"SELECT id, track_id, library_version_id, readiness_status, is_default
					 FROM {$wpdb->prefix}iarf_lms_media_sources
					 WHERE track_id IN (" . implode( ',', array_fill( 0, count( $track_ids ), '%d' ) ) . ") AND readiness_status = 'ready'
					 ORDER BY is_default DESC, id ASC",
					$track_ids
				);
				if ( is_wp_error( $source_rows ) ) {
					return $source_rows;
				}

				$source_ids = array();
				foreach ( $source_rows as $source ) {
					if ( ! $this->valid_row( $source, array( 'id', 'track_id', 'library_version_id', 'readiness_status', 'is_default' ) )
						|| ! $this->exact_positive_id( $source['id'], (int) $source['id'] )
						|| ! $this->exact_positive_id( $source['track_id'], (int) $source['track_id'] )
						|| ! isset( $tracks_by_id[ (int) $source['track_id'] ] )
						|| 'ready' !== $source['readiness_status']
						|| null === $this->binary_flag( $source['is_default'] )
						|| null === $this->nonnegative_integer( $source['library_version_id'] ) ) {
						return $this->read_failed();
					}

					$source_id = (int) $source['id'];
					if ( isset( $source_ids[ $source_id ] ) ) {
						return $this->read_failed();
					}
					$source_ids[ $source_id ]                         = true;
					$source['id']                                     = $source_id;
					$source['track_id']                               = (int) $source['track_id'];
					$source['library_version_id']                     = $this->nonnegative_integer( $source['library_version_id'] );
					$source['is_default']                             = $this->binary_flag( $source['is_default'] );
					$tracks_by_id[ $source['track_id'] ]['sources'][] = $source;
				}
			}

			$tracks_by_attachment = array();
			foreach ( $tracks_by_id as $track ) {
				$tracks_by_attachment[ $track['entity_id'] ][] = $track;
			}
			foreach ( $attachment_rows as $row ) {
				$attachment_id       = (int) $row['id'];
				$selected_version_id = IARF_LMS_Attachment_Download_Source::version_id( $attachment_id, $tracks_by_attachment[ $attachment_id ] ?? array() );
				if ( $selected_version_id > 0 ) {
					$canonical_versions[ (int) $row['id'] ] = $selected_version_id;
				}
			}
		}

		$version_ids = array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $row ) use ( $canonical_versions ) {
							$attachment_id = (int) $row['id'];
							return $canonical_versions[ $attachment_id ] ?? 0;
						},
						$attachment_rows
					)
				)
			)
		);
		$versions    = array();
		if ( $version_ids ) {
			$rows = $this->checked_read(
				'results',
				"SELECT id,item_id,source_type,source_value,source_hash,source_version_id,version_role,language_code,timeline_group,readiness_status
                 FROM {$wpdb->prefix}free_library_item_versions WHERE id IN (" . implode( ',', array_fill( 0, count( $version_ids ), '%d' ) ) . ')',
				$version_ids
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			foreach ( $rows as $row ) {
				if ( ! $this->valid_row( $row, array( 'id', 'item_id', 'source_type', 'source_value', 'source_hash', 'source_version_id', 'version_role', 'language_code', 'timeline_group', 'readiness_status' ) )
					|| ! $this->exact_positive_id( $row['id'], (int) $row['id'] )
					|| ! in_array( (int) $row['id'], $version_ids, true ) ) {
					return $this->read_failed();
				}
				$versions[ (int) $row['id'] ] = $row;
			}
		}
		foreach ( $attachment_rows as $row ) {
			$attachment_id    = (int) $row['id'];
			$file_version_id  = $canonical_versions[ $attachment_id ] ?? 0;
			$version          = $versions[ $file_version_id ] ?? null;
			$version_language = null;
			if ( $version ) {
				$version_language = IARF_LMS_Language_Registry::normalize_language( $version['language_code'] ?? 'und' );
				if ( ! $version_language ) {
					$version_language = 'und';
				}
			}
			$version_identity = $version ? array(
				'id'                => (int) $version['id'],
				'item_id'           => (int) $version['item_id'],
				'source_type'       => (string) $version['source_type'],
				'source_value'      => (string) $version['source_value'],
				'source_hash'       => (string) $version['source_hash'],
				'source_version_id' => (int) $version['source_version_id'],
				'version_role'      => (string) $version['version_role'],
				'language_code'     => $version_language,
				'timeline_group'    => (string) $version['timeline_group'],
				'readiness_status'  => (string) $version['readiness_status'],
			) : null;
			$identity         = array(
				'kind'              => 'library_version',
				'library_item_id'   => (int) ( $row['library_item_id'] ?? 0 ),
				'library_sync_mode' => $row['library_sync_mode'],
				'file_version_id'   => $file_version_id,
				'version'           => $version_identity,
			);
			$hash             = $this->hash_unit( $source_language, (string) $row['custom_title'], (string) $row['description'], $identity );
			if ( is_wp_error( $hash ) ) {
				return $hash;
			}
			$units[] = array(
				'entity_type' => 'attachment',
				'entity_id'   => (int) $row['id'],
				'parent_id'   => (int) $row['syllabus_id'],
				'sort_order'  => (int) $row['sort_order'],
				'title'       => (string) $row['custom_title'],
				'description' => (string) $row['description'],
				'source_hash' => $hash,
			);
		}

		$type_order = array(
			'course'     => 0,
			'syllabus'   => 1,
			'attachment' => 2,
		);
		usort(
			$units,
			static function ( $left, $right ) use ( $type_order ) {
				foreach ( array(
					$type_order[ $left['entity_type'] ] <=> $type_order[ $right['entity_type'] ],
					(int) $left['parent_id'] <=> (int) $right['parent_id'],
					(int) $left['sort_order'] <=> (int) $right['sort_order'],
					(int) $left['entity_id'] <=> (int) $right['entity_id'],
				) as $comparison ) {
					if ( 0 !== $comparison ) {
						return $comparison;
					}
				}
				return 0;
			}
		);
		return array(
			'source_language'  => $source_language,
			'content_revision' => (int) $course['content_revision'],
			'units'            => $units,
		);
	}

	/**
	 * Return one exact current source hash using the bulk reader.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $entity_type Entity type.
	 * @param int    $entity_id Entity ID.
	 * @return string|WP_Error
	 */
	public function source_hash( $course_id, $entity_type, $entity_id ) {
		if ( ! in_array( $entity_type, array( 'course', 'syllabus', 'attachment' ), true ) ) {
			return new WP_Error( 'invalid_localization_entity', 'Invalid localization entity type.', array( 'status' => 400 ) );
		}
		$source = $this->load_units(
			$course_id,
			array(
				array(
					'entity_type' => $entity_type,
					'entity_id'   => $entity_id,
				),
			)
		);
		if ( is_wp_error( $source ) ) {
			if ( 'course_not_found' === $source->get_error_code() ) {
				return $this->entity_not_found();
			}
			return $source;
		}
		foreach ( $source['units'] as $unit ) {
			if ( $entity_type === $unit['entity_type'] && (int) $entity_id === (int) $unit['entity_id'] ) {
				return $unit['source_hash'];
			}
		}
		return $this->entity_not_found();
	}

	/**
	 * Read one required source query and reject failed or malformed results.
	 *
	 * @param string $kind Row or results query.
	 * @param string $sql Prepared SQL template.
	 * @param array  $bindings Query bindings.
	 * @return array|null|WP_Error
	 */
	private function checked_read( $kind, $sql, $bindings ) {
		global $wpdb;
		try {
			// Query templates are internal and are paired with their explicit bindings.
			$query            = $wpdb->prepare( $sql, $bindings ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic template is prepared with this helper's explicit bindings.
			$wpdb->last_error = '';
			if ( 'row' === $kind ) {
				// This reader deliberately performs fresh uncached source reads.
				$result = $wpdb->get_row( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared source read stays uncached so hashes remain fresh.
			} else {
				// This reader deliberately performs fresh uncached source reads.
				$result = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared source read stays uncached so hashes remain fresh.
			}
		} catch ( Throwable $error ) {
			return $this->read_failed();
		}
		if ( $this->has_database_read_error() ) {
			return $this->read_failed();
		}
		if ( 'row' === $kind ) {
			return null === $result || is_array( $result ) ? $result : $this->read_failed();
		}
		return is_array( $result ) && array_is_list( $result ) ? $result : $this->read_failed();
	}

	/**
	 * Check the selected shape and scalar values of a database row.
	 *
	 * @param mixed $row Database row.
	 * @param array $keys Required selected keys.
	 * @return bool
	 */
	private function valid_row( $row, $keys ) {
		if ( ! is_array( $row ) ) {
			return false;
		}
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $row ) || ( null !== $row[ $key ] && ! is_scalar( $row[ $key ] ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Check a positive integer or decimal-string ID against its expected value.
	 *
	 * @param mixed $value Read ID.
	 * @param int   $expected Expected ID.
	 * @return bool
	 */
	private function exact_positive_id( $value, $expected ) {
		if ( is_int( $value ) ) {
			return $value > 0 && $value === (int) $expected;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) {
			return false;
		}
		$normalized      = ltrim( $value, '0' );
		$expected_string = (string) (int) $expected;
		return '' !== $normalized && $expected_string === $normalized;
	}

	/**
	 * Parse an exact database flag value.
	 *
	 * @param mixed $value Read flag.
	 * @return int|null
	 */
	private function binary_flag( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 1 : 0;
		}
		if ( is_int( $value ) && ( 0 === $value || 1 === $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && ( '0' === $value || '1' === $value ) ) {
			return (int) $value;
		}
		return null;
	}

	/**
	 * Parse a signed integer without accepting fractions or overflow.
	 *
	 * @param mixed $value Read integer.
	 * @return int|null
	 */
	private function signed_integer( $value ) {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^-?[0-9]+$/D', $value ) ) {
			return null;
		}
		$negative   = str_starts_with( $value, '-' );
		$normalized = ltrim( $negative ? substr( $value, 1 ) : $value, '0' );
		if ( '' === $normalized ) {
			$normalized = '0';
		}
		if ( $negative && '0' !== $normalized ) {
			$normalized = '-' . $normalized;
		}
		$integer = (int) $value;
		return (string) $integer === $normalized ? $integer : null;
	}

	/**
	 * Parse an optional non-negative integer without accepting overflow.
	 *
	 * @param mixed $value Read integer.
	 * @return int|null
	 */
	private function nonnegative_integer( $value ) {
		if ( null === $value ) {
			return 0;
		}
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) {
			return null;
		}
		$normalized = ltrim( $value, '0' );
		if ( '' === $normalized ) {
			$normalized = '0';
		}
		$integer = (int) $value;
		return (string) $integer === $normalized ? $integer : null;
	}

	/**
	 * Hash the canonical source payload and reject failed JSON encoding.
	 *
	 * @param string     $source_language Source language.
	 * @param string     $title Source title.
	 * @param string     $description Source description.
	 * @param array|null $material_identity Material identity.
	 * @return string|WP_Error
	 */
	private function hash_unit( $source_language, $title, $description, $material_identity ) {
		$json = wp_json_encode(
			array(
				'source_language'   => $source_language,
				'title'             => (string) $title,
				'description'       => (string) $description,
				'material_identity' => $material_identity,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		if ( ! $this->has_encoded_json( $json ) ) {
			return $this->read_failed();
		}
		return hash( 'sha256', $json );
	}

	/**
	 * Check the database adapter's immediately-read error state.
	 *
	 * @return bool
	 */
	private function has_database_read_error() {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * Check that a JSON encoder returned a non-empty string.
	 *
	 * @param mixed $value Encoded payload.
	 * @return bool
	 */
	private function has_encoded_json( $value ) {
		return is_string( $value ) && '' !== $value;
	}

	/**
	 * Build the established missing-entity error.
	 *
	 * @return WP_Error
	 */
	private function entity_not_found() {
		return new WP_Error( 'localization_entity_not_found', 'Localization entity not found.', array( 'status' => 404 ) );
	}

	/**
	 * Build the finite unavailable error for a required source read.
	 *
	 * @return WP_Error
	 */
	private function read_failed() {
		return new WP_Error( 'translation_source_read_failed', 'Could not read the translation source.', array( 'status' => 503 ) );
	}
}
