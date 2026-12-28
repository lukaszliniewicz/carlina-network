<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-syllabus-contract.php';
require_once __DIR__ . '/class-library-import-eligibility.php';
require_once __DIR__ . '/class-course-lifecycle-transaction.php';

class IARF_LMS_Library_Sync_Service {

    /**
     * Replace only a course item's canonical author relationships.
     * This deliberately avoids edit-context item reads, media resolution, and
     * unrelated item writes during identity reconciliation.
     */
    public function sync_course_author_relationships( $course_id ) {
        global $wpdb;
        $course = null;
        if ( ! $this->checked_sync_database_call( static function () use ( $wpdb, $course_id ) {
            return $wpdb->get_row( $wpdb->prepare(
                "SELECT id, library_item_id, library_sync_mode FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
                $course_id
            ) );
        }, $course ) ) return $this->sync_unavailable();
        if ( null === $course ) return new WP_Error( 'lms_course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! is_object( $course ) ) return $this->sync_unavailable();
        $mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( [], $course );
        if ( is_wp_error( $mode ) ) return $mode;
        // Canonical Library authors belong to the Library when the LMS row is borrowed.
        if ( 'linked' === $mode || empty( $course->library_item_id ) ) return true;
        $item_id = ( new IARF_LMS_Library_Import_Eligibility() )->positive_id( $course->library_item_id );
        if ( $item_id < 1 ) return $this->sync_unavailable();

        $transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
        $idle = $transaction->require_idle();
        if ( is_wp_error( $idle ) ) return $idle;
        $index_result = null;
        if ( ! $this->checked_sync_database_call( static function () {
            if ( class_exists( 'Free_Library_Database' ) && method_exists( 'Free_Library_Database', 'ensure_author_role_index' ) ) {
                Free_Library_Database::instance()->ensure_author_role_index();
            }
            return true;
        }, $index_result ) ) return $this->sync_unavailable();
        $started = $transaction->start( 'sync_course_library_authors' );
        if ( is_wp_error( $started ) ) return $started;
        $items_table = $wpdb->prefix . 'free_library_items';
        $authors_table = $wpdb->prefix . 'free_library_authors';
        $relationships_table = $wpdb->prefix . 'free_library_item_author_relationships';
        $failure = new WP_Error( 'lms_library_relationship_sync_failed', 'Library author relationships could not be synchronized.', [ 'status' => 500 ] );
        try {
            $locked_id = null;
            if ( ! $this->checked_sync_database_call( static function () use ( $wpdb, $items_table, $item_id ) {
                return $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $items_table, $item_id ) );
            }, $locked_id ) ) throw new RuntimeException();
            if ( null === $locked_id ) {
                $failure = new WP_Error( 'lms_linked_library_item_missing', 'Linked Library item could not be found.', [ 'status' => 404 ] );
                throw new RuntimeException();
            }
            if ( $item_id !== ( new IARF_LMS_Library_Import_Eligibility() )->positive_id( $locked_id ) ) throw new RuntimeException();
            $relationships = null;
            if ( ! $this->checked_sync_database_call( static function () use ( $course_id ) {
                return ( new IARF_LMS_Contributor_Service() )->required_course_library_relationship_payload( $course_id );
            }, $relationships ) || ! is_array( $relationships ) ) throw new RuntimeException();
            $deleted = null;
            if ( ! $this->checked_sync_database_call( static function () use ( $wpdb, $relationships_table, $item_id ) {
                return $wpdb->delete( $relationships_table, [ 'item_id' => $item_id ], [ '%d' ] );
            }, $deleted ) || ! is_int( $deleted ) || $deleted < 0 ) throw new RuntimeException();
            foreach ( $relationships as $relationship ) {
                $author_id = (int) ( $relationship['author_id'] ?? 0 );
                $role = sanitize_key( $relationship['role'] ?? 'author' );
                $locked_author_id = null;
                if ( $author_id < 1 || ! $this->checked_sync_database_call( static function () use ( $wpdb, $authors_table, $author_id ) {
                    return $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d LOCK IN SHARE MODE', $authors_table, $author_id ) );
                }, $locked_author_id ) || $author_id !== ( new IARF_LMS_Library_Import_Eligibility() )->positive_id( $locked_author_id ) ) throw new RuntimeException();
				$display_name = trim( (string) ( $relationship['display_name'] ?? '' ) );
				$inserted     = null;
				if (
					! $this->checked_sync_database_call(
						static function () use (
							$wpdb,
							$relationships_table,
							$item_id,
							$author_id,
							$role,
							$relationship,
							$display_name
						) {
							return $wpdb->insert(
								$relationships_table,
								array(
									'item_id'      => $item_id,
									'author_id'    => $author_id,
									'author_role'  => $role,
									'display_name' => '' !== $display_name ? sanitize_text_field( $relationship['display_name'] ) : null,
									'sort_order'   => max( 0, (int) ( $relationship['sort_order'] ?? 0 ) ),
								),
								array( '%d', '%d', '%s', '%s', '%d' )
							);
						},
						$inserted
					)
					|| 1 !== $inserted
				) {
					throw new RuntimeException();
				}
			}
			$credit_rows = null;
			if (
				! $this->checked_sync_database_call(
					static function () use (
						$wpdb,
						$authors_table,
						$relationships_table,
						$item_id
					) {
						return $wpdb->get_results(
							$wpdb->prepare(
								'SELECT a.name, r.display_name FROM %i a INNER JOIN %i r ON r.author_id = a.id WHERE r.item_id = %d ORDER BY r.sort_order ASC, r.id ASC',
								$authors_table,
								$relationships_table,
								$item_id
							)
						);
					},
					$credit_rows
				)
				|| ! is_array( $credit_rows )
				|| array_values( $credit_rows ) !== $credit_rows
			) {
				throw new RuntimeException();
			}
			$names = array();
			foreach ( $credit_rows as $credit_row ) {
				if (
					! is_object( $credit_row )
					|| ! property_exists( $credit_row, 'name' )
					|| ! property_exists( $credit_row, 'display_name' )
					|| ( ! is_string( $credit_row->name ) && null !== $credit_row->name )
					|| ( ! is_string( $credit_row->display_name ) && null !== $credit_row->display_name )
				) {
					throw new RuntimeException();
				}
				$display_name   = trim( (string) ( $credit_row->display_name ?? '' ) );
				$credit_name    = '' !== $display_name ? $credit_row->display_name : $credit_row->name;
				$sanitized_name = sanitize_text_field( (string) $credit_name );
				if ( '' !== $sanitized_name ) {
					$names[] = $sanitized_name;
				}
			}
            $updated = null;
            if ( ! $this->checked_sync_database_call( static function () use ( $wpdb, $items_table, $item_id, $names ) {
                return $wpdb->update( $items_table, [ 'item_author' => implode( ', ', $names ) ], [ 'id' => $item_id ], [ '%s' ], [ '%d' ] );
            }, $updated ) || ! is_int( $updated ) || $updated < 0 ) throw new RuntimeException();
        } catch ( Throwable $error ) {
            return $transaction->rollback() ? $failure : new WP_Error( 'lms_library_relationship_sync_rollback_failed', 'Library author relationship rollback could not be verified.', [ 'status' => 503, 'retryable' => false ] );
        }
        if ( ! $transaction->commit() ) {
            $transaction->rollback();
            return new WP_Error( 'lms_library_relationship_sync_commit_failed', 'Library author relationship commit could not be verified.', [ 'status' => 503, 'retryable' => false ] );
        }
        try {
            if ( function_exists( 'free_library_bump_public_cache_version' ) ) free_library_bump_public_cache_version();
        } catch ( Throwable $error ) {
            return new WP_Error( 'lms_library_relationship_sync_cache_pending', 'Library relationship synchronization completed but cache refresh is pending.', [ 'status' => 503, 'committed' => true ] );
        }
        return true;
    }

    /** Check returned-false, thrown and diagnostic-bearing persistence without leaking driver output. */
    private function checked_sync_database_call( callable $operation, &$result ) {
        global $wpdb;
        $result = null;
        try {
            $wpdb->last_error = '';
            $result = $operation();
        } catch ( Throwable $error ) {
            return false;
        }
        return false !== $result && ! $this->has_sync_database_diagnostic();
    }

    /** @phpstan-impure */
    private function has_sync_database_diagnostic(): bool {
        global $wpdb;
        return '' !== $wpdb->last_error;
    }

    private function sync_unavailable() {
        return new WP_Error( 'lms_library_sync_unavailable', 'Library synchronization is unavailable.', [ 'status' => 503 ] );
    }

    /** Library items are read in pages of this size, and each type is read for at most this many pages. */
    private const LIBRARY_PAGE_SIZE  = 100;
    private const LIBRARY_PAGE_LIMIT = 100;

    /**
     * Lists the Library courses this user may import now, once mapped courses are removed.
     *
     * The list is searched and paged here, so every page holds only items that the
     * import would accept for this user.
     *
     * @param int    $user_id  Acting user, checked with the import's edit and index rules.
     * @param string $search   Words to search the Library for, or an empty string.
     * @param int    $page     1-based page of the filtered list.
     * @param int    $per_page Items per page, from 1 to 50.
     * @return array{items: list<array<string, mixed>>, total: int}|WP_Error
     */
    public function get_importable_courses( $user_id = 0, $search = '', $page = 1, $per_page = 20 ) {
        global $wpdb;
        $search = trim( (string) $search );
        $existing_lib_ids = $wpdb->get_col(
            "SELECT library_item_id FROM {$wpdb->prefix}iarf_lms_courses WHERE library_item_id > 0"
        );
        if ( ! is_array( $existing_lib_ids ) || '' !== (string) $wpdb->last_error ) {
            return $this->candidates_unavailable();
        }

        $eligibility = new IARF_LMS_Library_Import_Eligibility();
        $candidates  = [];
        foreach ( [ 'course', 'webinar', 'event-recording' ] as $type ) {
            $found = $this->scan_library_type( $eligibility, $type, $search, $existing_lib_ids, (int) $user_id );
            if ( is_wp_error( $found ) ) {
                return $found;
            }
            $candidates = array_merge( $candidates, $found );
        }

        return [
            'items' => array_slice( $candidates, ( $page - 1 ) * $per_page, $per_page ),
            'total' => count( $candidates ),
        ];
    }

    /**
     * Reads every Library page of one type and keeps the items this user may import.
     *
     * @param IARF_LMS_Library_Import_Eligibility $eligibility      Eligibility rules for list items.
     * @param string                              $type             Library type slug.
     * @param string                              $search           Words to search for, or an empty string.
     * @param array                               $existing_lib_ids Library items that already have a course.
     * @param int                                 $user_id          Acting user.
     * @return list<array<string, mixed>>|WP_Error
     */
    private function scan_library_type( $eligibility, string $type, string $search, array $existing_lib_ids, int $user_id ) {
        $candidates = [];
        for ( $library_page = 1; $library_page <= self::LIBRARY_PAGE_LIMIT; $library_page++ ) {
            $req = new WP_REST_Request( 'GET', '/free-library/v1/items' );
            $req->set_param( 'type', $type );
            $req->set_param( 'per_page', self::LIBRARY_PAGE_SIZE );
            $req->set_param( 'page', $library_page );
            $req->set_param( 'status', 'publish' );
            if ( '' !== $search ) {
                $req->set_param( 'search', $search );
            }
            $res = $eligibility->do_anonymous_request( $req );
            if ( $res->is_error() ) {
                return $this->candidates_unavailable();
            }
            $data = $res->get_data();
            if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
                return $this->candidates_unavailable();
            }

            foreach ( $eligibility->normalize_items( $data ) as $item ) {
                // The public list route already guarantees these query
                // filters, even when an older response omits the fields.
                if (
                    ! array_key_exists( 'type_slug', $item )
                    || null === $item['type_slug']
                    || ( is_scalar( $item['type_slug'] ) && '' === trim( (string) $item['type_slug'] ) )
                ) {
                    $item['type_slug'] = $type;
                }
                if (
                    ! array_key_exists( 'status', $item )
                    || null === $item['status']
                    || ( is_scalar( $item['status'] ) && '' === trim( (string) $item['status'] ) )
                ) {
                    $item['status'] = 'publish';
                }

                $decision = $eligibility->assess( $item, $existing_lib_ids, 'list' );
                if ( empty( $decision['eligible'] ) ) {
                    continue;
                }
                $may_import = $this->importable_by( (int) $decision['library_item_id'], $user_id );
                if ( is_wp_error( $may_import ) ) {
                    return $may_import;
                }
                if ( ! $may_import ) {
                    continue;
                }
                $normalized   = $decision['item'];
                $candidates[] = [
                    'id'        => (int) $decision['library_item_id'],
                    'title'     => $normalized['title'],
                    'date'      => $normalized['date_created'] ?? '',
                    'thumbnail' => $normalized['thumbnail_url'] ?? '',
                    'type'      => $type,
                ];
            }

            if ( count( $data ) < self::LIBRARY_PAGE_SIZE ) {
                return $candidates;
            }
        }

        return $this->candidates_unavailable();
    }

    /**
     * Applies to the stored row the same edit and index rules that the import applies.
     *
     * @param int $library_item_id Library item.
     * @param int $user_id         Acting user.
     * @return bool|WP_Error True when the import would accept the item for this user.
     */
    private function importable_by( int $library_item_id, int $user_id ) {
        global $wpdb;
        if (
            $user_id < 1
            || ! class_exists( 'Free_Library_Database' )
            || ! function_exists( 'free_library_user_can_edit_item' )
            || ! is_callable( [ 'Free_Library_Policy_Service', 'decide_item_index' ] )
        ) {
            return $this->candidates_unavailable();
        }
        try {
            $items_table      = Free_Library_Database::instance()->get_table_name( 'items' );
            $wpdb->last_error = '';
            $row              = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $items_table, $library_item_id ), ARRAY_A );
            if ( '' !== (string) $wpdb->last_error || ( null !== $row && ! is_array( $row ) ) ) {
                return $this->candidates_unavailable();
            }
            if ( null === $row ) {
                return false;
            }
            $item     = (object) $row;
            $can_edit = free_library_user_can_edit_item( $item, [], $user_id );
            $index    = call_user_func( [ 'Free_Library_Policy_Service', 'decide_item_index' ], $item );
        } catch ( Throwable $error ) {
            return $this->candidates_unavailable();
        }

        return true === $can_edit && is_array( $index ) && true === ( $index['allowed'] ?? null );
    }

    private function candidates_unavailable(): WP_Error {
        return new WP_Error( 'library_candidates_unavailable', 'Library courses are unavailable.', [ 'status' => 503 ] );
    }
}
