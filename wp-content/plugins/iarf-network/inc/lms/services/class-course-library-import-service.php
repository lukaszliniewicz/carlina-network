<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-library-import-eligibility.php';
require_once __DIR__ . '/class-iarf-lms-library-import-media-selection.php';
require_once __DIR__ . '/class-iarf-lms-library-import-type-admission.php';
require_once __DIR__ . '/class-iarf-lms-library-import-credit-admission.php';
require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-media-source-url-policy.php';

final class IARF_LMS_Course_Library_Import_Service {
    /** @var callable(): bool */
    private $document_options_schema_probe;

    /**
     * @param callable(): bool $document_options_schema_probe Draft attachment schema capability probe.
     */
    public function __construct( callable $document_options_schema_probe ) {
        $this->document_options_schema_probe = $document_options_schema_probe;
    }

    private function attachment_supports_document_options(): bool {
        return (bool) call_user_func( $this->document_options_schema_probe );
    }

    /**
     * Check the current database diagnostic without exposing it to callers.
     *
     * @phpstan-impure
     */
    private function has_database_diagnostic(): bool {
        global $wpdb;

        return '' !== $wpdb->last_error;
    }

    /**
     * Prove the exact local tables used by the import participate in rollback.
     *
     * @return true|WP_Error
     */
    private function admit_local_import_tables() {
        global $wpdb;

		$unavailable      = static function () {
			return new WP_Error( 'course_import_transaction_unavailable', 'Course import transaction is unavailable.', array( 'status' => 503 ) );
		};
		$suffixes         = array(
			'iarf_lms_courses',
			'iarf_lms_course_contributors',
			'iarf_lms_enrollment',
			'iarf_lms_syllabus',
			'iarf_lms_syllabus_contributors',
			'iarf_lms_attachments',
			'iarf_lms_media_tracks',
			'iarf_lms_media_sources',
			'iarf_lms_course_languages',
			'iarf_content_languages',
		);
		$table_names      = array_map(
			static function ( $suffix ) use ( $wpdb ) {
				return $wpdb->prefix . $suffix;
			},
			$suffixes
		);
		$wpdb->last_error = '';
		try {
			$prepared = $wpdb->prepare(
				'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = database() AND TABLE_NAME IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)',
				$table_names[0],
				$table_names[1],
				$table_names[2],
				$table_names[3],
				$table_names[4],
				$table_names[5],
				$table_names[6],
				$table_names[7],
				$table_names[8],
				$table_names[9]
			);
			if ( ! is_string( $prepared ) || '' === $prepared || $this->has_database_diagnostic() ) {
				$wpdb->last_error = '';
				return $unavailable();
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $prepared is returned by wpdb::prepare above with only the ten fixed import table names.
			$rows = $wpdb->get_results( $prepared, ARRAY_A );
        } catch ( Throwable $error ) {
            $wpdb->last_error = '';
            return $unavailable();
        }
		$has_diagnostic = $this->has_database_diagnostic();
		$wpdb->last_error = '';
		if ( $has_diagnostic || ! is_array( $rows ) || count( $rows ) !== count( $table_names ) ) {
            return $unavailable();
        }

        $expected = array_fill_keys( $table_names, true );
        $seen = array();
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) || ! isset( $row['TABLE_NAME'], $row['ENGINE'] )
                || ! is_string( $row['TABLE_NAME'] ) || ! is_string( $row['ENGINE'] )
                || ! isset( $expected[ $row['TABLE_NAME'] ] ) || isset( $seen[ $row['TABLE_NAME'] ] )
                || 'INNODB' !== strtoupper( $row['ENGINE'] ) ) {
                return $unavailable();
            }
            $seen[ $row['TABLE_NAME'] ] = true;
        }
        if ( count( $seen ) !== count( $expected ) ) {
            return $unavailable();
        }

        return true;
    }

    /**
     * Recheck the Library root mapping after admission locks, closing the preparatory-read race.
     *
     * @param int $library_item_id Library root item ID.
     * @return true|WP_Error
     */
    private function require_unmapped_library_item( $library_item_id ) {
        global $wpdb;

        $unavailable = static function () {
            return new WP_Error( 'course_import_mapping_unavailable', 'Course import mapping is unavailable.', array( 'status' => 503 ) );
        };
        $eligibility = new IARF_LMS_Library_Import_Eligibility();
        $wpdb->last_error = '';
        try {
			$query = $wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}iarf_lms_courses WHERE library_item_id = %d LIMIT 1 FOR UPDATE",
				(int) $library_item_id
			);
			if ( ! is_string( $query ) || '' === $query || $this->has_database_diagnostic() ) {
                $wpdb->last_error = '';
                return $unavailable();
            }
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is returned by wpdb::prepare above; its only value placeholder is the Library item ID.
			$mapped_course_id = $wpdb->get_var( $query );
        } catch ( Throwable $error ) {
            $wpdb->last_error = '';
            return $unavailable();
        }
		$has_diagnostic = $this->has_database_diagnostic();
		$wpdb->last_error = '';
		if ( $has_diagnostic ) {
            return $unavailable();
        }
        if ( null === $mapped_course_id ) {
            return true;
        }
        $mapped_course_id = $eligibility->positive_id( $mapped_course_id );
        if ( $mapped_course_id < 1 ) {
            return $unavailable();
        }

        return $eligibility->to_error( $eligibility->rejected( 'already_imported', $library_item_id, 409 ) );
    }

	public function import_from_library( $lib_id, $user_id ) {
		global $wpdb;
		$eligibility      = new IARF_LMS_Library_Import_Eligibility();
		$requested_lib_id = $eligibility->positive_id( $lib_id );
		if ( $requested_lib_id < 1 ) {
			return $eligibility->to_error( $eligibility->rejected( 'invalid_library_item_id' ) );
		}

		// 1. Fetch the full manager-only import payload.  The edit response is
		// deliberately not treated as proof of publication: the current
		// Library contract omits status and type_slug from this shape.
		$req = new WP_REST_Request( 'GET', '/free-library/v1/items/' . $requested_lib_id );
		$req->set_param( 'context', 'edit' );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return $res;
		}
		$mapped_ids = $wpdb->get_col(
			"SELECT library_item_id FROM {$wpdb->prefix}iarf_lms_courses WHERE library_item_id > 0"
		);

		// Use the exact published public-list record as preparatory import
		// eligibility evidence. `include` gives a bounded lookup; status=publish
		// is the publication authority. The response also supplies the
		// canonical taxonomy type used to normalize the edit payload below.
		$public_req = new WP_REST_Request( 'GET', '/free-library/v1/items' );
		$public_req->set_param( 'include', array( $requested_lib_id ) );
		$public_req->set_param( 'status', 'publish' );
		$public_req->set_param( 'page', 1 );
		$public_req->set_param( 'per_page', 1 );
		$public_res = $eligibility->do_anonymous_request( $public_req );
		if ( $public_res->is_error() ) {
			return $public_res;
		}
		$public_item = null;
		foreach ( $eligibility->normalize_items( $public_res->get_data() ) as $candidate ) {
			if ( $eligibility->positive_id( $candidate['id'] ?? 0 ) === $requested_lib_id ) {
				$public_item = $candidate;
				break;
			}
		}
		if ( null === $public_item ) {
			return $eligibility->to_error( $eligibility->rejected( 'not_published', $requested_lib_id ) );
		}
		$public_decision = $eligibility->assess( $public_item, $mapped_ids, 'public_list' );
		if ( empty( $public_decision['eligible'] ) ) {
			return $eligibility->to_error( $public_decision );
		}

		$edit_item = $eligibility->normalize_item( $res->get_data() );
		if ( null === $edit_item ) {
			return $eligibility->to_error( $eligibility->rejected( 'malformed_item', $requested_lib_id ) );
		}
		// These two facts come from the exact published public-list record,
		// never from assumptions about the edit response.
		$edit_item['status']    = $public_decision['item']['status'];
		$edit_item['type_slug'] = $public_decision['item']['type_slug'];
		$decision               = $eligibility->assess( $edit_item, $mapped_ids, 'direct' );
		if ( empty( $decision['eligible'] ) ) {
			return $eligibility->to_error( $decision );
		}
		if ( (int) $decision['library_item_id'] !== $requested_lib_id ) {
			return $eligibility->to_error( $eligibility->rejected( 'library_item_id_mismatch', $decision['library_item_id'] ) );
		}
		$course_item = $decision['item'];
		$lib_id      = (int) $decision['library_item_id'];

		// 2. Import every canonical public identity. The importing user is the
		// private manager and is never inferred to be a public contributor.
		$contributors = array();
		$organisers   = array();
		foreach ( (array) ( $course_item['authors'] ?? array() ) as $index => $author ) {
			$author    = (array) $author;
			$author_id = (int) ( $author['id'] ?? $author['author_id'] ?? 0 );
			if ( ! $author_id ) {
				continue;
			}
			$role = sanitize_key( $author['role'] ?? 'instructor' );
			$row  = array(
				'library_author_id' => $author_id,
				'role'              => $role,
				'display_name'      => sanitize_text_field( $author['display_name'] ?? '' ),
				'sort_order'        => $index,
			);
			if ( $role === IARF_LMS_Contributor_Service::ROLE_ORGANISER ) {
				$organisers[] = $row;
			} else {
				$contributors[] = $row;
			}
		}

		$contributors = self::lms_credit_rows( $contributors );

		$public_rows_from_library_authors = static function ( $authors ) {
			$rows = array();
			foreach ( (array) $authors as $index => $author ) {
				$author    = (array) $author;
				$author_id = (int) ( $author['id'] ?? $author['author_id'] ?? 0 );
				$role      = sanitize_key( $author['role'] ?? 'instructor' );
				if ( ! $author_id || $role === IARF_LMS_Contributor_Service::ROLE_ORGANISER ) {
					continue;
				}
				$rows[] = array(
					'library_author_id' => $author_id,
					'role'              => $role,
					'display_name'      => sanitize_text_field( $author['display_name'] ?? '' ),
					'sort_order'        => $index,
				);
			}
			return self::lms_credit_rows( $rows );
		};

		// Child Library items may introduce people that were not present on a
		// legacy parent item. Promote them into the complete course roster so
		// access policy and the public course team remain coherent.
		$collect_child_authors = function ( $nodes ) use ( &$collect_child_authors, &$contributors, $public_rows_from_library_authors ) {
			foreach ( (array) $nodes as $node ) {
				$node = (array) $node;
				foreach ( $public_rows_from_library_authors( $node['authors'] ?? array() ) as $row ) {
					$exists = false;
					foreach ( $contributors as $existing ) {
						if ( (int) $existing['library_author_id'] === (int) $row['library_author_id'] && $existing['role'] === $row['role'] ) {
							$exists = true;
							break;
						}
					}
					if ( ! $exists ) {
						$row['sort_order'] = count( $contributors );
						$contributors[]    = $row;
					}
				}
				$collect_child_authors( $node['structure'] ?? array() );
			}
		};
		$collect_child_authors( $course_item['structure'] ?? array() );

		// Prefer explicit LMS round-trip metadata. Title inference remains only
		// as a compatibility fallback for older Library items.
		$course_extra = $course_item['extra_data'] ?? array();
		if ( is_string( $course_extra ) ) {
			$course_extra = json_decode( $course_extra, true );
		}
		if ( ! is_array( $course_extra ) ) {
			$course_extra = array();
		}
		$type = sanitize_key( $course_extra['lms_course_type'] ?? '' );
		if ( ! in_array( $type, array( 'live', 'self-paced', 'webinar', 'series', 'event' ), true ) ) {
			if ( ( $course_item['type_slug'] ?? '' ) === 'event-recording' ) {
				$type = 'event';
			} else {
				$type = ( ( $course_item['type_slug'] ?? '' ) === 'webinar' || stripos( $course_item['title'], 'webinar' ) !== false )
					? 'webinar'
					: 'self-paced';
			}
		}

		// The Library's cover is the full picture; its thumbnail is only for the small slots, which use the thumbnail path.
		$cover_source         = ! empty( $course_item['cover_url'] ) ? $course_item['cover_url'] : ( $course_item['thumbnail_url'] ?? '' );
		$image_url            = ! empty( $cover_source ) ? esc_url_raw( $cover_source ) : '';
		$image_thumbnail_path = ! empty( $course_item['thumbnail_path'] ) ? sanitize_text_field( $course_item['thumbnail_path'] ) : '';

		if ( ! class_exists( 'Free_Library_Transaction_State' ) ) {
			return new WP_Error( 'course_import_transaction_unavailable', 'Course import transaction is unavailable.', array( 'status' => 503 ) );
		}
		try {
			$transaction_state = Free_Library_Transaction_State::is_active( $wpdb );
		} catch ( Throwable $error ) {
			$transaction_state = null;
		}
		if ( false !== $transaction_state ) {
			return new WP_Error( 'course_import_transaction_unavailable', 'Course import transaction is unavailable.', array( 'status' => 503 ) );
		}

		$write_import = function () use ( $wpdb, $course_item, $contributors, $organisers, $public_rows_from_library_authors, $type, $user_id, $image_url, $image_thumbnail_path, $lib_id ) {
			$local_tables = $this->admit_local_import_tables();
			if ( is_wp_error( $local_tables ) ) {
				return $local_tables;
			}

			$classification_profiles = null;
			$media_context           = null;
			$reference_admission     = $this->admit_import_library_references( $course_item, $user_id, $classification_profiles, $media_context );
			if ( is_wp_error( $reference_admission ) ) {
				return $reference_admission;
			}

			$unmapped = $this->require_unmapped_library_item( $lib_id );
			if ( is_wp_error( $unmapped ) ) {
				return $unmapped;
			}

			$skipped = $media_context['skipped'];

			// 3. Create Course
			$imported_course_title = sanitize_text_field( $this->decode_unicode( $course_item['title'] ) );
			$wpdb->last_error      = '';
			$inserted              = $wpdb->insert(
				$wpdb->prefix . 'iarf_lms_courses',
				array(
					'slug'                 => IARF_LMS_Permalink_Service::unique_course_slug( $imported_course_title ),
					'title'                => $imported_course_title,
					'description'          => wp_kses_post( $this->decode_unicode( $course_item['description'] ?? '' ) ),
					'type'                 => $type,
					'status'               => 'draft',
					'instructor_id'        => 0,
					'manager_user_id'      => (int) $user_id,
					'image_url'            => $image_url,
					'image_thumbnail_path' => $image_thumbnail_path,
					'library_item_id'      => $lib_id,
					'library_sync_mode'    => 'linked',
					'show_in_library'      => 1,
					'source_language'      => $media_context['source_language'],
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
					'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			$course_insert_id = (int) $wpdb->insert_id;
			if ( 1 !== $inserted || $this->has_database_diagnostic() || $course_insert_id < 1 ) {
				return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
			}
			$course_id     = $course_insert_id;
			$targets_saved = $this->insert_imported_language_targets( $course_id, $media_context['targets'] );
			if ( is_wp_error( $targets_saved ) ) {
				return $targets_saved;
			}

			$wpdb->last_error    = '';
			$relationships_saved = ( new IARF_LMS_Contributor_Service() )->save_for_course( $course_id, $contributors, $organisers, false, $classification_profiles );
			$has_contributor_error = $this->has_database_diagnostic();
			if ( is_wp_error( $relationships_saved ) ) {
				return $relationships_saved;
			}
			if ( $has_contributor_error ) {
				return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
			}

			// 4. Process Structure (Sessions)
			$structure    = isset( $course_item['structure'] ) ? $course_item['structure'] : array();
			if ( self::root_is_session( $course_item ) ) {
				$structure = array( array_merge( $course_item, array( 'authors' => array(), 'auxiliary' => array(), 'structure' => array(), 'description' => '' ) ) );
			} elseif ( ! empty( $structure ) && null !== IARF_LMS_Library_Import_Media_Selection::select( $course_item['versions'] ?? array() )['file'] ) {
				$skipped[] = array(
					'kind'   => 'course_video',
					'title'  => sanitize_text_field( $this->decode_unicode( (string) ( $course_item['title'] ?? '' ) ) ),
					'reason' => 'sessions_present',
				);
			}
			$sort_counter = 0;

			foreach ( $structure as $session ) {
				$imported_session_title = sanitize_text_field( $this->decode_unicode( $session['title'] ) );

				$wpdb->last_error = '';
				$inserted         = $wpdb->insert(
					$wpdb->prefix . 'iarf_lms_syllabus',
					array(
						'course_id'         => $course_id,
						'slug'              => IARF_LMS_Permalink_Service::unique_syllabus_slug( $course_id, $imported_session_title ),
						'library_item_id'   => $session['id'],
						'library_sync_mode' => 'linked',
						'title'             => $imported_session_title,
						'description'       => $this->import_description( $session['description'] ?? '', $session['date_display'] ?? '' ),
						'sort_order'        => $sort_counter++,
						'duration_minutes'  => 60,
						'start_date'        => $this->import_start_date( $session['date_display'] ?? '' ),
					)
				);
				$syllabus_insert_id = (int) $wpdb->insert_id;
				if ( 1 !== $inserted || $this->has_database_diagnostic() || $syllabus_insert_id < 1 ) {
					return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
				}
				$syllabus_id = $syllabus_insert_id;
				foreach ( $media_context['media'][ $session['id'] ] as $version ) {
					if ( null === $version ) {
						continue;
					}
					$media_saved = $this->insert_imported_syllabus_media( $course_id, $syllabus_id, $version );
					if ( is_wp_error( $media_saved ) ) {
						return $media_saved;
					}
				}

				if ( isset( $media_context['materials'][ $session['id'] ] ) ) {
					$material_saved = $this->import_attachment_v2( $course_id, $syllabus_id, $media_context['materials'][ $session['id'] ], count( (array) ( $session['auxiliary'] ?? array() ) ) );
					if ( is_wp_error( $material_saved ) ) {
						return $material_saved;
					}
				}

				$session_contributors = $public_rows_from_library_authors( $session['authors'] ?? array() );
				if ( ! empty( $session_contributors ) ) {
					$wpdb->last_error  = '';
					$saved             = ( new IARF_LMS_Contributor_Service() )->save_for_syllabus( $course_id, $syllabus_id, $session_contributors, false );
					$has_contributor_error = $this->has_database_diagnostic();
					if ( is_wp_error( $saved ) ) {
						return $saved;
					}
					if ( true !== $saved || $has_contributor_error ) {
						return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
					}
				}

				foreach ( self::session_times( $session ) as $occurrence_index => $time ) {
					$occ = $time['node'];
					if ( $time['flattened'] ) {
						$skipped[] = array(
							'kind'   => 'time',
							'title'  => sanitize_text_field( $this->decode_unicode( (string) ( $occ['title'] ?? '' ) ) ),
							'reason' => 'flattened',
						);
					}
					$imported_occurrence_title = sanitize_text_field( $this->decode_unicode( $occ['title'] ) );

					$wpdb->last_error = '';
					$inserted         = $wpdb->insert(
						$wpdb->prefix . 'iarf_lms_syllabus',
						array(
							'course_id'         => $course_id,
							'parent_id'         => $syllabus_id,
							'slug'              => IARF_LMS_Permalink_Service::unique_syllabus_slug( $course_id, $imported_occurrence_title ),
							'library_item_id'   => $occ['id'],
							'library_sync_mode' => 'linked',
							'title'             => $imported_occurrence_title,
							'description'       => $this->import_description( $occ['description'] ?? '', $occ['date_display'] ?? '' ),
							'sort_order'        => (int) $occurrence_index,
							'duration_minutes'  => 60,
							'start_date'        => $this->import_start_date( $occ['date_display'] ?? '' ),
						)
					);
					$occurrence_insert_id = (int) $wpdb->insert_id;
					if ( 1 !== $inserted || $this->has_database_diagnostic() || $occurrence_insert_id < 1 ) {
						return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
					}
					$occurrence_id = $occurrence_insert_id;
					foreach ( $media_context['media'][ $occ['id'] ] as $version ) {
						if ( null === $version ) {
							continue;
						}
						$media_saved = $this->insert_imported_syllabus_media( $course_id, $occurrence_id, $version );
						if ( is_wp_error( $media_saved ) ) {
							return $media_saved;
						}
					}

					if ( isset( $media_context['materials'][ $occ['id'] ] ) ) {
						$material_saved = $this->import_attachment_v2( $course_id, $occurrence_id, $media_context['materials'][ $occ['id'] ], count( (array) ( $occ['auxiliary'] ?? array() ) ) );
						if ( is_wp_error( $material_saved ) ) {
							return $material_saved;
						}
					}

					$occurrence_contributors = $public_rows_from_library_authors( $occ['authors'] ?? array() );
					if ( ! empty( $occurrence_contributors ) ) {
						$wpdb->last_error  = '';
						$saved             = ( new IARF_LMS_Contributor_Service() )->save_for_syllabus( $course_id, $occurrence_id, $occurrence_contributors, false );
						$has_contributor_error = $this->has_database_diagnostic();
						if ( is_wp_error( $saved ) ) {
							return $saved;
						}
						if ( true !== $saved || $has_contributor_error ) {
							return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
						}
					}

					foreach ( (array) ( $occ['auxiliary'] ?? array() ) as $attachment_index => $aux ) {
						$attachment_id = $this->import_attachment_v2( $course_id, $occurrence_id, $aux, $attachment_index );
						if ( is_wp_error( $attachment_id ) ) {
							return $attachment_id;
						}
					}
				}

				if ( ! empty( $session['auxiliary'] ) ) {
					foreach ( $session['auxiliary'] as $attachment_index => $aux ) {
						$attachment_id = $this->import_attachment_v2( $course_id, $syllabus_id, $aux, $attachment_index );
						if ( is_wp_error( $attachment_id ) ) {
							return $attachment_id;
						}
					}
				}
			}

			if ( ! empty( $course_item['auxiliary'] ) ) {
				foreach ( $course_item['auxiliary'] as $attachment_index => $aux ) {
					$attachment_id = $this->import_attachment_v2( $course_id, 0, $aux, $attachment_index );
					if ( is_wp_error( $attachment_id ) ) {
						return $attachment_id;
					}
				}
			}

			return array(
				'id'      => $course_id,
				'skipped' => $skipped,
			);
		};

		$previous_error_suppression = $wpdb->suppress_errors( true );
		$result                     = null;
		try {
			try {
				$started = $this->run_import_transaction_control( 'start' );
			} catch ( Throwable $error ) {
				$started = false;
			}
			if ( ! $started ) {
				$result = new WP_Error( 'course_import_transaction_unavailable', 'Course import transaction is unavailable.', array( 'status' => 503 ) );
			} else {
				try {
					$transaction_state = Free_Library_Transaction_State::is_active( $wpdb );
				} catch ( Throwable $error ) {
					$transaction_state = null;
				}
				if ( true !== $transaction_state ) {
					$result = new WP_Error( 'course_import_transaction_unavailable', 'Course import transaction is unavailable.', array( 'status' => 503 ) );
				} else {
					try {
						$result = $write_import();
					} catch ( Throwable $error ) {
						$result = new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
					}
				}
			}

			if ( is_wp_error( $result ) ) {
				try {
					$rollback_ok = $this->run_import_transaction_control( 'rollback' )
						&& false === Free_Library_Transaction_State::is_active( $wpdb );
				} catch ( Throwable $error ) {
					$rollback_ok = false;
				}
				if ( ! $rollback_ok ) {
					return new WP_Error( 'course_import_rollback_failed', 'Course import rollback could not be completed.', array( 'status' => 503 ) );
				}
				return $result;
			}

			$commit_ok = false;
			try {
				$commit_ok = $this->run_import_transaction_control( 'commit' )
					&& false === Free_Library_Transaction_State::is_active( $wpdb );
			} catch ( Throwable $error ) {
				$commit_ok = false;
			}
			if ( ! $commit_ok ) {
				try {
					$rollback_ok = $this->run_import_transaction_control( 'rollback' )
						&& false === Free_Library_Transaction_State::is_active( $wpdb );
				} catch ( Throwable $error ) {
					$rollback_ok = false;
				}
				if ( ! $rollback_ok ) {
					return new WP_Error( 'course_import_rollback_failed', 'Course import rollback could not be completed.', array( 'status' => 503 ) );
				}
				return new WP_Error( 'course_import_commit_failed', 'Course import could not be committed.', array( 'status' => 503 ) );
			}

			return $result;
		} finally {
			$wpdb->suppress_errors( $previous_error_suppression );
			$wpdb->last_error = '';
		}
	}

	/**
	 * Reprove current Library ownership, selected media and import language context.
	 *
	 * @param array      $course_item Prepared root and structure DTO.
	 * @param int        $user_id Explicit importing principal.
	 * @param array|null $classification_profiles Admitted contributor profiles.
	 * @param array|null $media_context Admitted source, targets and primary selections.
	 * @return true|WP_Error Current admission result.
	 */
	private function admit_import_library_references( $course_item, $user_id, &$classification_profiles = null, &$media_context = null ) {
		global $wpdb;
		$classification_profiles = null;
		$media_context           = null;

		$unavailable = static function () {
			return new WP_Error(
				'course_import_reference_unavailable',
				'Course import Library references are unavailable.',
				array( 'status' => 503 )
			);
		};
		$changed     = static function () {
			return new WP_Error(
				'course_import_reference_changed',
				'Course import Library references changed.',
				array( 'status' => 409 )
			);
		};
		$not_allowed = static function () {
			return new WP_Error(
				'course_import_not_allowed',
				'Course import is not allowed for this user.',
				array( 'status' => 403 )
			);
		};
		if ( ! class_exists( 'Free_Library_Database' ) ) {
			return $unavailable();
		}
		try {
			$database                   = Free_Library_Database::instance();
			$items_table                = $database->get_table_name( 'items' );
			$versions_table             = $database->get_table_name( 'item_versions' );
			$terms_table                = $database->get_table_name( 'terms' );
			$relationships_table        = $database->get_table_name( 'term_relationships' );
			$authors_table              = $database->get_table_name( 'authors' );
			$credit_relationships_table = $database->get_table_name( 'item_author_relationships' );
		} catch ( Throwable $error ) {
			return $unavailable();
		}
		if ( ! is_string( $items_table ) || '' === trim( $items_table )
			|| ! is_string( $versions_table ) || '' === trim( $versions_table )
			|| ! is_string( $terms_table ) || '' === trim( $terms_table )
			|| ! is_string( $relationships_table ) || '' === trim( $relationships_table )
			|| ! is_string( $authors_table ) || '' === trim( $authors_table )
			|| ! is_string( $credit_relationships_table ) || '' === trim( $credit_relationships_table ) ) {
			return $unavailable();
		}

		foreach ( array( $items_table, $versions_table, $terms_table, $relationships_table, $authors_table, $credit_relationships_table ) as $table ) {
			try {
				$wpdb->last_error = '';
				// Current engine readiness cannot be served from an object cache.
				$engine      = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
						$table
					)
				);
				$has_query_error = $this->has_database_diagnostic();
			} catch ( Throwable $error ) {
				return $unavailable();
			}
			if ( $has_query_error || 'InnoDB' !== $engine ) {
				return $unavailable();
			}
		}

		$eligibility      = new IARF_LMS_Library_Import_Eligibility();
		$item_ids         = array();
		$descriptors      = array();
		$append_node      = static function ( $node, $pin_kind ) use ( &$item_ids, &$descriptors, $eligibility ) {
			if ( ! is_array( $node ) || ! array_key_exists( 'id', $node ) || ! is_scalar( $node['id'] ) ) {
				return false;
			}
			$item_id = $eligibility->positive_id( $node['id'] );
			if ( $item_id < 1 ) {
				return false;
			}
			$item_ids[ $item_id ] = $item_id;
			$descriptors[]        = array(
				'node'     => $node,
				'item_id'  => $item_id,
				'pin_kind' => $pin_kind,
			);
			return true;
		};
		$append_materials = static function ( $materials ) use ( $append_node ) {
			if ( ! is_array( $materials ) ) {
				return false;
			}
			foreach ( $materials as $material ) {
				if ( ! $append_node( $material, 'file' ) ) {
					return false;
				}
			}
			return true;
		};

		if ( ! $append_node( $course_item, self::root_is_session( $course_item ) ? 'both' : 'none' ) ) {
			return $changed();
		}
		$structure = $course_item['structure'] ?? array();
		if ( ! is_array( $structure ) ) {
			return $changed();
		}
		// Every level below a session is admitted: a node deeper than an occurrence is imported as a time of its session.
		$append_below = static function ( $node ) use ( &$append_below, $append_node, $append_materials ) {
			$children = $node['structure'] ?? array();
			if ( ! is_array( $children ) ) {
				return false;
			}
			foreach ( $children as $child ) {
				if ( ! $append_node( $child, 'both' )
					|| ! $append_materials( $child['auxiliary'] ?? array() )
					|| ! $append_below( $child ) ) {
					return false;
				}
			}
			return true;
		};
		foreach ( $structure as $session ) {
			if ( ! $append_node( $session, 'both' ) || ! $append_below( $session ) ) {
				return $changed();
			}
			if ( ! $append_materials( $session['auxiliary'] ?? array() ) ) {
				return $changed();
			}
		}
		if ( ! $append_materials( $course_item['auxiliary'] ?? array() ) ) {
			return $changed();
		}

		$pin_fields = array(
			'both' => array( 'file' => false, 'subtitle' => true ),
			'file' => array( 'file' => false ),
		);
		$claims     = array();
		foreach ( $descriptors as $descriptor ) {
			if ( 'none' === $descriptor['pin_kind'] ) {
				continue;
			}
			$selection = IARF_LMS_Library_Import_Media_Selection::select( $descriptor['node']['versions'] ?? array() );
			foreach ( $pin_fields[ $descriptor['pin_kind'] ] as $field => $is_subtitle ) {
				if ( null === $selection[ $field ] ) {
					continue;
				}
				$facts = IARF_LMS_Library_Import_Media_Selection::facts( $selection[ $field ], false );
				if ( null === $facts ) {
					return $unavailable();
				}
				if ( 'both' === $descriptor['pin_kind'] && null === $this->normalize_import_syllabus_supplemental( $selection[ $field ], false ) ) {
					return $unavailable();
				}
				$claims[ $facts['id'] ][] = array(
					'item_id'      => $descriptor['item_id'],
					'is_subtitle'  => $is_subtitle,
					'facts'        => $facts,
					'supplemental' => 'both' === $descriptor['pin_kind']
						? $this->normalize_import_syllabus_supplemental( $selection[ $field ], false ) : null,
				);
			}
		}

		$credit_context = IARF_LMS_Library_Import_Credit_Admission::lock_prepared( $course_item, $authors_table, $unavailable, $changed );
		if ( is_wp_error( $credit_context ) ) {
			return $credit_context;
		}

		$type_context = IARF_LMS_Library_Import_Type_Admission::lock_prepared( $course_item, $terms_table, $unavailable, $changed );
		if ( is_wp_error( $type_context ) ) {
			return $type_context;
		}

		ksort( $item_ids, SORT_NUMERIC );
		$locked_rows        = array();
		$security_fields    = array( 'status', 'visibility', 'access_level', 'is_unlisted', 'is_recommendation' );
		$normalize_security = static function ( $row ) use ( $security_fields ) {
			foreach ( $security_fields as $field ) {
				if ( ! array_key_exists( $field, $row ) ) {
					return null;
				}
			}
			if ( ! is_string( $row['status'] ) || '' === $row['status']
				|| ! in_array( $row['visibility'], array( 'public', 'private' ), true )
				|| ! in_array( $row['access_level'], array( '', 'default', 'public', 'public_view_private_access', 'members_only' ), true )
				|| ! in_array( $row['is_unlisted'], array( false, true, 0, 1, '0', '1' ), true )
				|| ! in_array( $row['is_recommendation'], array( false, true, 0, 1, '0', '1' ), true ) ) {
				return null;
			}
			return array(
				'status'            => $row['status'],
				'visibility'        => $row['visibility'],
				'access_level'      => $row['access_level'],
				'is_unlisted'       => in_array( $row['is_unlisted'], array( true, 1, '1' ), true ),
				'is_recommendation' => in_array( $row['is_recommendation'], array( true, 1, '1' ), true ),
			);
		};
		foreach ( array_keys( $item_ids ) as $item_id ) {
			$item_id = (int) $item_id;
			try {
				$wpdb->last_error = '';
				// This locking read must observe the current row on this connection.
				$row         = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, status, visibility, access_level, is_unlisted, is_recommendation, author_id, lms_mode, extra_data, title, description, date_display, thumbnail_path, language_code FROM %i WHERE id=%d FOR UPDATE',
						$items_table,
						$item_id
					),
					ARRAY_A
				);
				$has_query_error = $this->has_database_diagnostic();
			} catch ( Throwable $error ) {
				return $unavailable();
			}
			if ( $has_query_error ) {
				return $unavailable();
			}
			if ( null === $row ) {
				return $changed();
			}
			if ( ! is_array( $row ) || ! array_key_exists( 'id', $row ) || ! is_scalar( $row['id'] )
				|| $eligibility->positive_id( $row['id'] ) !== $item_id
				|| null === $normalize_security( $row )
				|| ! array_key_exists( 'author_id', $row )
				|| ! ( ( is_int( $row['author_id'] ) && $row['author_id'] >= 0 )
					|| ( is_string( $row['author_id'] ) && preg_match( '/^\d+$/D', $row['author_id'] ) ) )
				|| ! array_key_exists( 'lms_mode', $row )
				|| ! in_array( $row['lms_mode'], array( false, true, 0, 1, '0', '1' ), true )
				|| ! array_key_exists( 'extra_data', $row )
				|| ! ( is_string( $row['extra_data'] ) || null === $row['extra_data'] ) ) {
				return $unavailable();
			}
			$locked_rows[ $item_id ] = $row;
		}

		// Compare every occurrence, including duplicate descriptors. Only these
		// security facts are compared here; unchanged private or draft children remain valid.
		foreach ( $descriptors as $descriptor ) {
			$snapshot_security = $normalize_security( $descriptor['node'] );
			if ( null === $snapshot_security ) {
				return $unavailable();
			}
			if ( $snapshot_security !== $normalize_security( $locked_rows[ $descriptor['item_id'] ] ) ) {
				return $changed();
			}
		}

		// Check every descriptor before authority calls, including repeated item IDs.
		foreach ( $descriptors as $descriptor ) {
			$snapshot_metadata = $this->normalize_import_item_metadata( $descriptor['node'], $descriptor['pin_kind'], false );
			$current_metadata  = $this->normalize_import_item_metadata( $locked_rows[ $descriptor['item_id'] ], $descriptor['pin_kind'], true );
			if ( null === $snapshot_metadata || null === $current_metadata ) {
				return $unavailable();
			}
			if ( $snapshot_metadata !== $current_metadata ) {
				return $changed();
			}
		}

		$type_membership = IARF_LMS_Library_Import_Type_Admission::admit_membership( $type_context, $terms_table, $relationships_table, $unavailable, $changed );
		if ( is_wp_error( $type_membership ) ) {
			return $type_membership;
		}

		$credit_membership = IARF_LMS_Library_Import_Credit_Admission::admit_membership( $credit_context, $credit_relationships_table, $unavailable, $changed );
		if ( is_wp_error( $credit_membership ) ) {
			return $credit_membership;
		}

		$positive_user_id = $eligibility->positive_id( $user_id );
		if ( $positive_user_id < 1
			|| ! function_exists( 'free_library_user_can_edit_item' )
			|| ! is_callable( array( 'Free_Library_Policy_Service', 'decide_item_index' ) ) ) {
			return $unavailable();
		}
		foreach ( $locked_rows as $row ) {
			try {
				$wpdb->last_error = '';
				// Pass the raw locked row, never an ID that could cause a reread.
				$can_edit    = free_library_user_can_edit_item( (object) $row, array(), $positive_user_id );
				$has_query_error = $this->has_database_diagnostic();
			} catch ( Throwable $error ) {
				return $unavailable();
			}
			if ( $has_query_error || ! is_bool( $can_edit ) ) {
				return $unavailable();
			}
			if ( false === $can_edit ) {
				return $not_allowed();
			}
		}
		try {
			$wpdb->last_error = '';
			$index_decision   = call_user_func( array( 'Free_Library_Policy_Service', 'decide_item_index' ), (object) $locked_rows[ $descriptors[0]['item_id'] ] );
			$has_query_error  = $this->has_database_diagnostic();
		} catch ( Throwable $error ) {
			return $unavailable();
		}
		if ( $has_query_error
			|| ! is_array( $index_decision )
			|| ! array_key_exists( 'allowed', $index_decision )
			|| ! is_bool( $index_decision['allowed'] ) ) {
			return $unavailable();
		}
		if ( false === $index_decision['allowed'] ) {
			if ( ! isset( $index_decision['reason'] ) || ! is_array( $index_decision['reason'] )
				|| ! isset( $index_decision['reason']['code'] ) || ! is_string( $index_decision['reason']['code'] )
				|| '' === $index_decision['reason']['code'] ) {
				return $unavailable();
			}
			return 'item_index_query_failed' === $index_decision['reason']['code'] ? $unavailable() : $changed();
		}

		ksort( $claims, SORT_NUMERIC );
		foreach ( $claims as $version_id => $version_claims ) {
			$version_id = (int) $version_id;
			try {
				$wpdb->last_error = '';
				// A cached version cannot establish a current pin or retain its lock.
				$row         = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, item_id, version_role, readiness_status, source_type, source_value, original_filename, is_encrypted, language_code, is_primary, timeline_group, source_metadata, provider_managed, source_hash, playback_compatible FROM %i WHERE id=%d FOR UPDATE',
						$versions_table,
						$version_id
					),
					ARRAY_A
				);
				$has_query_error = $this->has_database_diagnostic();
			} catch ( Throwable $error ) {
				return $unavailable();
			}
			if ( $has_query_error ) {
				return $unavailable();
			}
			if ( null === $row ) {
				return $changed();
			}
			if ( ! is_array( $row )
				|| ! array_key_exists( 'id', $row )
				|| ! is_scalar( $row['id'] )
				|| ! array_key_exists( 'item_id', $row )
				|| ! is_scalar( $row['item_id'] )
				|| ! array_key_exists( 'version_role', $row )
				|| ! is_string( $row['version_role'] )
				|| ! array_key_exists( 'readiness_status', $row )
				|| ! is_string( $row['readiness_status'] ) ) {
				return $unavailable();
			}
			foreach ( array( 'provider_managed', 'source_hash', 'playback_compatible' ) as $column ) {
				if ( ! array_key_exists( $column, $row ) || ( null !== $row[ $column ] && ! is_scalar( $row[ $column ] ) ) ) {
					return $unavailable();
				}
			}
			$row_id      = $eligibility->positive_id( $row['id'] );
			$row_item_id = $eligibility->positive_id( $row['item_id'] );
			if ( $row_id !== $version_id || $row_item_id < 1 ) {
				return $unavailable();
			}
			foreach ( $version_claims as $claim ) {
				if ( $row_item_id !== $claim['item_id']
					|| 'ready' !== $row['readiness_status']
					|| ( $claim['is_subtitle'] && 'subtitle' !== $row['version_role'] )
					|| ( ! $claim['is_subtitle'] && ! in_array( $row['version_role'], array( 'main', 'dub' ), true ) ) ) {
					return $changed();
				}
			}
			$current_facts = IARF_LMS_Library_Import_Media_Selection::facts( $row, true );
			if ( null === $current_facts ) {
				return $unavailable();
			}
			foreach ( $version_claims as $claim ) {
				if ( $claim['facts'] !== $current_facts ) {
					return $changed();
				}
				if ( null !== $claim['supplemental'] ) {
					$current_supplemental = $this->normalize_import_syllabus_supplemental( $row, true );
					if ( null === $current_supplemental ) {
						return $unavailable();
					}
					if ( $claim['supplemental'] !== $current_supplemental ) {
						return $changed();
					}
				}
			}
		}
		$media_admission = $this->admit_import_library_media_choices( $descriptors, $versions_table, $unavailable, $changed );
		if ( is_wp_error( $media_admission ) ) {
			return $media_admission;
		}
		$language_context = $this->admit_import_media_languages( $course_item, $descriptors, $unavailable, $changed );
		if ( is_wp_error( $language_context ) ) {
			return $language_context;
		}
		$media_context           = $language_context;
		$classification_profiles = $credit_context['profiles'];
		return true;
	}

	private function admit_import_library_media_choices( array $descriptors, string $versions_table, callable $unavailable, callable $changed ) {
		global $wpdb;

		$item_ids = array();
		foreach ( $descriptors as $descriptor ) {
			if ( 'none' !== $descriptor['pin_kind'] ) {
				$item_ids[ $descriptor['item_id'] ] = $descriptor['item_id'];
			}
		}
		ksort( $item_ids, SORT_NUMERIC );
		$eligibility     = new IARF_LMS_Library_Import_Eligibility();
		$columns         = array(
			'id',
			'item_id',
			'version_role',
			'readiness_status',
			'source_type',
			'source_value',
			'original_filename',
			'is_encrypted',
			'language_code',
			'is_primary',
			'timeline_group',
			'source_metadata',
			'provider_managed',
			'source_hash',
			'playback_compatible',
		);
		$current_choices = array();
		$seen_ids        = array();
		foreach ( $item_ids as $item_id ) {
			try {
				$wpdb->last_error = '';
				// All roles and readiness states participate in the same pure selector.
				$rows        = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT id, item_id, version_role, readiness_status, source_type, source_value, original_filename, is_encrypted, language_code, is_primary, timeline_group, source_metadata, provider_managed, source_hash, playback_compatible FROM %i WHERE item_id=%d ORDER BY id ASC FOR UPDATE',
						$versions_table,
						$item_id
					),
					ARRAY_A
				);
				$has_query_error = $this->has_database_diagnostic();
			} catch ( Throwable $error ) {
				return $unavailable();
			}
			if ( $has_query_error || ! is_array( $rows ) ) {
				return $unavailable();
			}
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					return $unavailable();
				}
				foreach ( $columns as $column ) {
					if ( ! array_key_exists( $column, $row ) || ( null !== $row[ $column ] && ! is_scalar( $row[ $column ] ) ) ) {
						return $unavailable();
					}
				}
				$row_id = $eligibility->positive_id( $row['id'] );
				if ( $row_id < 1 || isset( $seen_ids[ $row_id ] ) || $eligibility->positive_id( $row['item_id'] ) !== $item_id ) {
					return $unavailable();
				}
				$seen_ids[ $row_id ] = true;
			}
			$current_choices[ $item_id ] = IARF_LMS_Library_Import_Media_Selection::select( $rows );
		}

		foreach ( $descriptors as $descriptor ) {
			if ( 'none' === $descriptor['pin_kind'] ) {
				continue;
			}
			$snapshot = IARF_LMS_Library_Import_Media_Selection::select( $descriptor['node']['versions'] ?? array() );
			$current  = $current_choices[ $descriptor['item_id'] ];
			$fields   = 'both' === $descriptor['pin_kind'] ? array( 'file', 'subtitle' ) : array( 'file' );
			foreach ( $fields as $field ) {
				$snapshot_facts = null === $snapshot[ $field ] ? null : IARF_LMS_Library_Import_Media_Selection::facts( $snapshot[ $field ], false );
				$current_facts  = null === $current[ $field ] ? null : IARF_LMS_Library_Import_Media_Selection::facts( $current[ $field ], true );
				if ( ( null !== $snapshot[ $field ] && null === $snapshot_facts ) || ( null !== $current[ $field ] && null === $current_facts ) ) {
					return $unavailable();
				}
				if ( $snapshot_facts !== $current_facts ) {
					return $changed();
				}
				if ( 'both' === $descriptor['pin_kind'] && null !== $snapshot[ $field ] ) {
					$snapshot_supplemental = $this->normalize_import_syllabus_supplemental( $snapshot[ $field ], false );
					$current_supplemental  = $this->normalize_import_syllabus_supplemental( $current[ $field ], true );
					if ( null === $snapshot_supplemental || null === $current_supplemental ) {
						return $unavailable();
					}
					if ( $snapshot_supplemental !== $current_supplemental ) {
						return $changed();
					}
				}
			}
		}
		return true;
	}

	/**
	 * Normalize only the extra canonical facts consumed by syllabus media.
	 *
	 * @param array<string,mixed> $row          Library version facts.
	 * @param bool                $from_storage Whether real columns are required.
	 * @return array<string,mixed>|null Normalized facts, or malformed input.
	 */
	private function normalize_import_syllabus_supplemental( array $row, bool $from_storage ): ?array {
		$facts = array();
		foreach ( array( 'provider_managed', 'playback_compatible' ) as $field ) {
			if ( $from_storage && ! array_key_exists( $field, $row ) ) {
				return null;
			}
			$value = array_key_exists( $field, $row ) ? $row[ $field ] : false;
			if ( ! in_array( $value, array( false, true, 0, 1, '0', '1' ), true ) ) {
				return null;
			}
			$facts[ $field ] = in_array( $value, array( true, 1, '1' ), true );
		}
		if ( $from_storage && ! array_key_exists( 'source_hash', $row ) ) {
			return null;
		}
		$hash = $row['source_hash'] ?? '';
		if ( ! is_string( $hash ) ) {
			return null;
		}
		$facts['source_hash'] = preg_match( '/^[a-f0-9]{64}$/', $hash ) ? strtolower( $hash ) : '';
		return $facts;
	}

	/** The site's source language: the language of an import whose Library item names none. */
	private static function source_language(): string {
		return function_exists( 'iarf_network_source_language' ) ? iarf_network_source_language() : 'en';
	}

	/**
	 * Normalize root metadata without deriving a language from child versions.
	 *
	 * @param mixed $value Root item language.
	 * @return string|null Chosen course source language, or malformed input.
	 */
	private function normalize_import_source_language( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$language = IARF_LMS_Language_Registry::normalize_language( $value );
		if ( '' === $language || strlen( $language ) > 35 ) {
			return null;
		}
		return 'und' === $language ? self::source_language() : $language;
	}

	/**
	 * Prepare primary or subtitle media using the exact admitted Library selection.
	 *
	 * @param array<string,mixed> $file       Selected primary or subtitle Library version.
	 * @param bool                $unplayable Set when the version is well formed but the course page cannot play it.
	 * @return array<string,mixed>|null Canonical fields, or unusable input.
	 */
	private function prepare_import_syllabus_media( array $file, bool &$unplayable = false ): ?array {
		$unplayable   = false;
		$facts        = IARF_LMS_Library_Import_Media_Selection::facts( $file, false );
		$supplemental = $this->normalize_import_syllabus_supplemental( $file, false );
		if ( null === $facts || null === $supplemental || 'ready' !== $facts['readiness_status'] || ! in_array( $facts['version_role'], array( 'main', 'dub', 'subtitle' ), true ) ) {
			return null;
		}
		$language = IARF_LMS_Language_Registry::normalize_language( $facts['language_code'] );
		$timeline = $facts['timeline_group'];
		$value    = trim( $facts['source_value'] );
		$provider = in_array( $facts['source_type'], array( 'local_file', 'media_library_id' ), true ) ? 'library' : $facts['source_type'];
		if ( '' === $language || strlen( $language ) > 35 || '' === $timeline || strlen( $timeline ) > 64 || sanitize_key( $timeline ) !== $timeline
			|| '' === $value || in_array( strtolower( $value ), array( '0', 'null', 'undefined' ), true )
			|| ! in_array( $provider, array( 'library', 'youtube', 'google_drive', 'url' ), true )
			|| IARF_LMS_Media_Source_URL_Policy::is_delivery_url( $value )
			|| ( 'subtitle' === $facts['version_role'] && ( 'und' === $language || 'youtube' === $provider ) )
			|| ( 'youtube' === $provider && ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $value ) ) ) {
			return null;
		}
		if ( 'youtube' !== $provider && ! $supplemental['playback_compatible'] ) {
			$unplayable = true;
			return null;
		}
		return array(
			'role'               => $facts['version_role'],
			'dub_mode'           => 'dub' === $facts['version_role'] ? 'separate_video' : '',
			'language_code'      => $language,
			'timeline_group'     => $timeline,
			'provider'           => $provider,
			'provider_ref'       => $value,
			'library_version_id' => $facts['id'],
			'source_url'         => 'url' === $provider ? esc_url_raw( $value ) : '',
			'provider_managed'   => $supplemental['provider_managed'] ? 1 : 0,
			'source_hash'        => $supplemental['source_hash'],
		);
	}

	/**
	 * Retain enabled language locks and prepare the finite import language context.
	 *
	 * @param array    $course_item Root Library DTO.
	 * @param array    $descriptors Admitted item placements.
	 * @param callable $unavailable Existing unavailable error factory.
	 * @param callable $changed Existing changed-reference error factory.
	 * @return array|WP_Error Prepared source, draft targets and exact selected media rows.
	 */
	private function admit_import_media_languages( array $course_item, array $descriptors, callable $unavailable, callable $changed ) {
		global $wpdb;

		$source = $this->normalize_import_source_language( $course_item['language_code'] ?? '' );
		if ( null === $source ) {
			return $unavailable();
		}
		$languages = array( $source => $source );
		$media     = array();
		$materials = array();
		$skipped   = array();
		foreach ( $descriptors as $descriptor ) {
			if ( 'both' !== $descriptor['pin_kind'] ) {
				continue;
			}
			$selection = IARF_LMS_Library_Import_Media_Selection::select( $descriptor['node']['versions'] ?? array() );
			if ( null !== $selection['file'] ) {
				$unplayable = false;
				if ( null === $this->prepare_import_syllabus_media( $selection['file'], $unplayable ) ) {
					if ( ! $unplayable ) {
						return $unavailable();
					}
					// The course page cannot play this file, so it stays with its node as a material and the node has no video.
					$materials[ $descriptor['item_id'] ] = $descriptor['node'];
					$selection                           = array( 'file' => null, 'subtitle' => null );
					$skipped[]                           = array(
						'kind'   => 'session_video',
						'title'  => sanitize_text_field( $this->decode_unicode( (string) ( $descriptor['node']['title'] ?? '' ) ) ),
						'reason' => 'not_playable',
					);
				}
			}
			$media[ $descriptor['item_id'] ] = $selection;
			foreach ( $selection as $version ) {
				if ( null === $version ) {
					continue;
				}
				$prepared_media = $this->prepare_import_syllabus_media( $version );
				if ( null === $prepared_media ) {
					return $unavailable();
				}
				if ( 'und' !== $prepared_media['language_code'] ) {
					$languages[ $prepared_media['language_code'] ] = $prepared_media['language_code'];
				}
			}
		}
		ksort( $languages, SORT_STRING );
		$placeholders = implode( ', ', array_fill( 0, count( $languages ), '%s' ) );
		try {
			$wpdb->last_error = '';
			$prepared         = $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %s placeholders are generated; the fixed table and every language value are prepared arguments.
				"SELECT language_code, enabled FROM %i WHERE language_code IN ({$placeholders}) ORDER BY language_code ASC FOR UPDATE",
				array_merge( array( $wpdb->prefix . 'iarf_content_languages' ), array_values( $languages ) )
			);
			if ( ! is_string( $prepared ) || '' === $prepared || $this->has_database_diagnostic() ) {
				return $unavailable();
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The checked wpdb::prepare result retains current registry locks on the owning transaction; a cached read cannot establish admission.
			$rows = $wpdb->get_results( $prepared, ARRAY_A );
		} catch ( Throwable $error ) {
			return $unavailable();
		}
		if ( $this->has_database_diagnostic() || ! is_array( $rows ) ) {
			return $unavailable();
		}
		$language_not_enabled = static function ( array $codes ) {
			return new WP_Error(
				'course_import_language_not_enabled',
				'Course import language is not enabled.',
				array(
					'status' => 422,
					'params' => array( 'languages' => $codes ),
				)
			);
		};
		$seen     = array();
		$disabled = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['language_code'] ) || ! is_string( $row['language_code'] )
				|| ! array_key_exists( 'enabled', $row ) || ! in_array( $row['enabled'], array( false, true, 0, 1, '0', '1' ), true )
				|| ! isset( $languages[ $row['language_code'] ] ) || isset( $seen[ $row['language_code'] ] ) ) {
				return $unavailable();
			}
			$seen[ $row['language_code'] ] = true;
			if ( ! in_array( $row['enabled'], array( true, 1, '1' ), true ) ) {
				$disabled[] = $row['language_code'];
			}
		}
		// A language with no row in the registry is not enabled either.
		$disabled = array_merge( $disabled, array_diff( array_keys( $languages ), array_keys( $seen ) ) );
		if ( array() !== $disabled ) {
			$disabled = array_values( array_unique( $disabled ) );
			sort( $disabled, SORT_STRING );
			return $language_not_enabled( $disabled );
		}
		$targets = array_values( array_diff( array_values( $languages ), array( $source ) ) );
		return array(
			'source_language' => $source,
			'targets'         => $targets,
			'media'           => $media,
			'materials'       => $materials,
			'skipped'         => $skipped,
		);
	}

	/**
	 * Write explicit draft secondary languages within the owning import transaction.
	 *
	 * @param int   $course_id Newly inserted course ID.
	 * @param array $targets Sorted admitted target languages.
	 * @return true|WP_Error Checked write result.
	 */
	private function insert_imported_language_targets( int $course_id, array $targets ) {
		global $wpdb;

		foreach ( $targets as $language ) {
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- This custom-table insert belongs to the owning import transaction and its result and new identity are checked below.
			$inserted  = $wpdb->insert(
				$wpdb->prefix . 'iarf_lms_course_languages',
				array(
					'course_id'          => $course_id,
					'language_code'      => $language,
					'delivery_level'     => 'text',
					'workflow_status'    => 'draft',
					'completion_percent' => 0,
					'translator_user_id' => 0,
					'reviewer_user_id'   => 0,
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
					'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			$target_id = (int) $wpdb->insert_id;
			if ( 1 !== $inserted || $this->has_database_diagnostic() || $target_id < 1 ) {
				return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
			}
		}
		return true;
	}

	/**
	 * Persist one admitted main, dub or subtitle within the owning import transaction.
	 *
	 * @param int   $course_id Imported course ID.
	 * @param int   $syllabus_id Newly inserted syllabus ID.
	 * @param array $file Admitted selected Library version.
	 * @return true|WP_Error Checked write result.
	 */
	private function insert_imported_syllabus_media( int $course_id, int $syllabus_id, array $file ) {
		global $wpdb;

		$primary = $this->prepare_import_syllabus_media( $file );
		if ( null === $primary ) {
			return new WP_Error( 'course_import_reference_unavailable', 'Course import Library references are unavailable.', array( 'status' => 503 ) );
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The canonical track is inserted within the owning import transaction and its result and new identity are checked below.
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'iarf_lms_media_tracks',
			array(
				'course_id'        => $course_id,
				'entity_type'      => 'syllabus',
				'entity_id'        => $syllabus_id,
				'role'             => $primary['role'],
				'dub_mode'         => $primary['dub_mode'],
				'language_code'    => $primary['language_code'],
				'timeline_group'   => $primary['timeline_group'],
				'label'            => '',
				'readiness_status' => 'ready',
				'is_default'       => 1,
				'sort_order'       => 0,
				'source_hash'      => '',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$track_id = (int) $wpdb->insert_id;
		if ( 1 !== $inserted || $this->has_database_diagnostic() || $track_id < 1 ) {
			return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The admitted canonical source is inserted within the same owning transaction and its result and new identity are checked below.
		$inserted  = $wpdb->insert(
			$wpdb->prefix . 'iarf_lms_media_sources',
			array(
				'track_id'           => $track_id,
				'provider'           => $primary['provider'],
				'provider_ref'       => $primary['provider_ref'],
				'library_version_id' => $primary['library_version_id'],
				'source_url'         => $primary['source_url'],
				'readiness_status'   => 'ready',
				'is_default'         => 1,
				'provider_managed'   => $primary['provider_managed'],
				'source_hash'        => $primary['source_hash'],
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$source_id = (int) $wpdb->insert_id;
		if ( 1 !== $inserted || $this->has_database_diagnostic() || $source_id < 1 ) {
			return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
		}
		return true;
	}
	private function normalize_import_item_metadata( array $node, string $pin_kind, bool $from_storage ): ?array {
		if ( ! in_array( $pin_kind, array( 'none', 'both', 'file' ), true ) ) {
			return null;
		}

		$metadata = array();
		foreach ( array( 'title', 'description' ) as $field ) {
			if ( ( $from_storage || 'title' === $field ) && ! array_key_exists( $field, $node ) ) {
				return null;
			}
			$value = $node[ $field ] ?? '';
			if ( ! is_string( $value )
				|| ( ! $from_storage && 'title' === $field && ! is_string( $node[ $field ] ) ) ) {
				return null;
			}
			$metadata[ $field ] = $from_storage ? stripslashes( $value ) : $value;
			if ( 'description' === $field ) {
				// The Library's edit response passes the description through
				// the allow-list since 1.7.183; the stored value may still hold
				// markup that pass drops. Both sides take the same pass, so an
				// unchanged description compares equal before and after.
				$metadata[ $field ] = wp_kses_post( $metadata[ $field ] );
			}
		}

		$raw_field = 'none' === $pin_kind ? 'thumbnail_path' : ( 'both' === $pin_kind ? 'date_display' : null );
		if ( null !== $raw_field ) {
			if ( $from_storage && ! array_key_exists( $raw_field, $node ) ) {
				return null;
			}
			$value = $node[ $raw_field ] ?? '';
			if ( ! is_string( $value ) ) {
				return null;
			}
			$metadata[ $raw_field ] = $value;
		}

		if ( 'none' === $pin_kind ) {
			if ( $from_storage && ! array_key_exists( 'language_code', $node ) ) {
				return null;
			}
			$source_language = $this->normalize_import_source_language( $node['language_code'] ?? '' );
			if ( null === $source_language ) {
				return null;
			}
			$metadata['source_language'] = $source_language;
			$extra_data                  = $node['extra_data'] ?? array();
			if ( ! is_array( $extra_data ) && ! is_string( $extra_data ) ) {
				return null;
			}
			if ( is_string( $extra_data ) ) {
				$extra_data = json_decode( $extra_data, true );
				$extra_data = is_array( $extra_data ) ? $extra_data : array();
			}
			$course_type = $extra_data['lms_course_type'] ?? '';
			if ( ! is_string( $course_type ) ) {
				return null;
			}
			$course_type                 = sanitize_key( $course_type );
			$metadata['lms_course_type'] = in_array( $course_type, array( 'live', 'self-paced', 'webinar', 'series', 'event' ), true ) ? $course_type : '';
		}

		return $metadata;
	}

	private function run_import_transaction_control( $command ) {
		global $wpdb;

		if ( 'start' === $command ) {
			$wpdb->last_error = '';
			$result           = $wpdb->query( 'START TRANSACTION' );
		} elseif ( 'commit' === $command ) {
			$wpdb->last_error = '';
			$result           = $wpdb->query( 'COMMIT AND NO CHAIN NO RELEASE' );
		} elseif ( 'rollback' === $command ) {
			$wpdb->last_error = '';
			$result           = $wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
		} else {
			return false;
		}

		return false !== $result && ! $this->has_database_diagnostic();
	}

	private function import_attachment_v2( $course_id, $syllabus_id, $aux_item, $sort_order = 0 ) {
		global $wpdb;
		$selection = IARF_LMS_Library_Import_Media_Selection::select( $aux_item['versions'] ?? array() );
		$facts     = null === $selection['file'] ? null : IARF_LMS_Library_Import_Media_Selection::facts( $selection['file'], false );
		$url       = null !== $facts && 'url' === $facts['source_type'] && ! IARF_LMS_Media_Source_URL_Policy::is_delivery_url( $facts['source_value'] ) ? esc_url_raw( $facts['source_value'] ) : '';

		$row = array(
			'course_id'         => $course_id,
			'syllabus_id'       => $syllabus_id,
			'library_item_id'   => $aux_item['id'],
			'library_sync_mode' => 'linked',
			'sort_order'        => (int) $sort_order,
			'custom_title'      => sanitize_text_field( $this->decode_unicode( $aux_item['title'] ) ),
			'description'       => sanitize_textarea_field( $this->decode_unicode( $aux_item['description'] ?? '' ) ),
			'url'               => $url,
			'context'           => '' !== $url ? 'link' : 'resource',
		);
		// Imported materials start with the primary only. Curated
		// alternatives are added explicitly afterwards, never auto-derived
		// from bibliographic siblings.
		if ( $this->attachment_supports_document_options() ) {
			$row['document_options'] = null;
		}
		$wpdb->last_error = '';
		$inserted         = $wpdb->insert( $wpdb->prefix . 'iarf_lms_attachments', $row );
		$attachment_id    = (int) $wpdb->insert_id;
		if ( 1 !== $inserted || $this->has_database_diagnostic() || $attachment_id < 1 ) {
			return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
		}
		if ( null !== $selection['file'] ) {
			$media_result = $this->insert_imported_attachment_media( (int) $course_id, $attachment_id, $selection['file'] );
			if ( is_wp_error( $media_result ) ) {
				return $media_result;
			}
		}

		return $attachment_id;
	}

	/**
	 * Persist an already-admitted primary inside the owning import transaction.
	 *
	 * @param int                 $course_id     Imported course ID.
	 * @param int                 $attachment_id Imported attachment ID.
	 * @param array<string,mixed> $file          Exact selected Library version row.
	 * @return true|WP_Error Whether both canonical rows were inserted.
	 */
	private function insert_imported_attachment_media( int $course_id, int $attachment_id, array $file ) {
		global $wpdb;

		$facts = IARF_LMS_Library_Import_Media_Selection::facts( $file, false );
		if ( null === $facts ) {
			return new WP_Error( 'course_import_reference_unavailable', 'Course import Library references are unavailable.', array( 'status' => 503 ) );
		}
		$language = IARF_LMS_Language_Registry::normalize_language( '' === $facts['language_code'] ? self::source_language() : $facts['language_code'] );
		$timeline = $facts['timeline_group'];
		if ( '' === $language || strlen( $language ) > 35 || '' === $timeline || strlen( $timeline ) > 64 || sanitize_key( $timeline ) !== $timeline ) {
			return new WP_Error( 'course_import_reference_unavailable', 'Course import Library references are unavailable.', array( 'status' => 503 ) );
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom media rows share the admitted eight-table import transaction and its Library reference locks.
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'iarf_lms_media_tracks',
			array(
				'course_id'        => $course_id,
				'entity_type'      => 'attachment',
				'entity_id'        => $attachment_id,
				'role'             => 'main',
				'dub_mode'         => '',
				'language_code'    => $language,
				'timeline_group'   => $timeline,
				'label'            => '',
				'readiness_status' => 'ready',
				'is_default'       => 1,
				'sort_order'       => 0,
				'source_hash'      => '',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$track_id = (int) $wpdb->insert_id;
		if ( 1 !== $inserted || $this->has_database_diagnostic() || $track_id < 1 ) {
			return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Pin the already-admitted Library version in the same owned import transaction; no provider I/O occurs here.
		$inserted  = $wpdb->insert(
			$wpdb->prefix . 'iarf_lms_media_sources',
			array(
				'track_id'           => $track_id,
				'provider'           => 'library',
				'provider_ref'       => '',
				'library_version_id' => $facts['id'],
				'source_url'         => null,
				'readiness_status'   => 'ready',
				'is_default'         => 1,
				'provider_managed'   => 0,
				'source_hash'        => '',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$source_id = (int) $wpdb->insert_id;
		if ( 1 !== $inserted || $this->has_database_diagnostic() || $source_id < 1 ) {
			return new WP_Error( 'course_import_write_failed', 'Course import could not be completed.', array( 'status' => 500 ) );
		}
		return true;
	}

    /**
     * Decode the \uXXXX escapes that older Library rows hold as literal text.
     * A surrogate pair is one character, so its two halves are decoded together.
     */
    private function decode_unicode($str) {
        if ( ! is_string($str) ) return $str;
        return preg_replace_callback('/\\\\u([dD][89abAB][0-9a-fA-F]{2})\\\\u([dD][c-fC-F][0-9a-fA-F]{2})|\\\\u([0-9a-fA-F]{4})/', static function ($match) {
            if ( '' !== $match[1] ) {
                return mb_convert_encoding(pack('H*', $match[1] . $match[2]), 'UTF-8', 'UTF-16BE');
            }
            return mb_convert_encoding(pack('H*', $match[3]), 'UTF-8', 'UCS-2BE');
        }, $str);
    }

    /**
     * The start of a session or time slot, taken only from a full ISO date or datetime.
     * Any other Library date text stays in words, see import_description().
     *
     * @param mixed $date_display Library date text.
     * @return string|null SQL datetime, or null when the text is not a full date.
     */
    private function import_start_date( $date_display ): ?string {
        $text = is_string( $date_display ) ? trim( $date_display ) : '';
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[T ]([01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?)?$/', $text, $parts )
            || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
            return null;
        }
        $timestamp = strtotime( $text );
        if ( false === $timestamp ) {
            return null;
        }
        // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- The validated ISO value keeps the established timezone conversion.
        return date( 'Y-m-d H:i:s', $timestamp );
    }

    /**
     * A session's or time slot's description. Library date text that is not a full date
     * becomes its first line, so the author can see it and correct it.
     *
     * @param mixed $description Library description HTML.
     * @param mixed $date_display Library date text.
     * @return string Kses-filtered description.
     */
    private function import_description( $description, $date_display ): string {
        $html = wp_kses_post( $this->decode_unicode( $description ?? '' ) );
        $text = is_string( $date_display ) ? trim( $date_display ) : '';
        if ( '' === $text || null !== $this->import_start_date( $text ) ) {
            return $html;
        }
        return '<p>' . esc_html( (string) $this->decode_unicode( $text ) ) . '</p>' . $html;
    }

    /**
     * The LMS role for a Library credit role. The LMS offers every credit role the
     * Library offers; any other role is credited as a guest, so it never stops an import.
     *
     * @param string $library_role Sanitized Library credit role.
     * @return string Public contributor role.
     */
	/**
	 * A course item with no sessions but a recording of its own is one session that has the recording.
	 *
	 * @param array $course_item Admitted root node.
	 * @return bool
	 */
	private static function root_is_session( array $course_item ): bool {
		return empty( $course_item['structure'] ?? array() )
			&& null !== IARF_LMS_Library_Import_Media_Selection::select( $course_item['versions'] ?? array() )['file'];
	}

	/**
	 * The times of a session: its occurrences in reading order, each followed by the nodes below it.
	 * Nodes below an occurrence are flattened into times of the session, so they are marked.
	 *
	 * @param array $session Admitted session node.
	 * @return list<array{node: array, flattened: bool}>
	 */
	private static function session_times( array $session ): array {
		$times = array();
		$walk  = static function ( array $nodes, int $depth ) use ( &$walk, &$times ): void {
			foreach ( $nodes as $node ) {
				if ( ! is_array( $node ) ) {
					continue;
				}
				$times[] = array(
					'node'      => $node,
					'flattened' => $depth > 2,
				);
				$walk( is_array( $node['structure'] ?? null ) ? $node['structure'] : array(), $depth + 1 );
			}
		};
		$walk( is_array( $session['structure'] ?? null ) ? $session['structure'] : array(), 2 );
		return $times;
	}

    private static function lms_credit_role( string $library_role ): string {
        return in_array( $library_role, IARF_LMS_Contributor_Service::public_roles(), true ) ? $library_role : 'guest';
    }

    /**
     * Map the credits of one Library item to LMS roles. A person whose roles
     * coincide after mapping is credited once, in the position of the first.
     *
     * @param array<int, array<string, mixed>> $rows Credit rows with Library roles.
     * @return array<int, array<string, mixed>> Credit rows with LMS roles.
     */
    private static function lms_credit_rows( array $rows ): array {
        $mapped = array();
        foreach ( $rows as $row ) {
            $row['role'] = self::lms_credit_role( (string) $row['role'] );
            $seen        = false;
            foreach ( $mapped as $existing ) {
                if ( $existing['library_author_id'] === $row['library_author_id'] && $existing['role'] === $row['role'] ) {
                    $seen = true;
                    break;
                }
            }
            if ( ! $seen ) {
                $mapped[] = $row;
            }
        }
        return $mapped;
    }

}
