<?php

declare( strict_types=1 );

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$GLOBALS['library_import_current_user_id']     = 7;
$GLOBALS['library_import_requests']            = array();
$GLOBALS['library_import_security_enrichment'] = true;
$GLOBALS['library_import_edit_controls']       = array();
$GLOBALS['library_import_edit_calls']          = array();

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function get_current_user_id(): int {
	return (int) $GLOBALS['library_import_current_user_id']; }
function wp_set_current_user( int $user_id ) {
	$GLOBALS['library_import_current_user_id'] = $user_id;
	return null; }
function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string {
	return trim( strip_tags( (string) $value ) ); }
/**
 * Provide the textarea-sanitization stub used by this isolated fixture.
 *
 * @param mixed $value Fixture input.
 * @return string Sanitized fixture value.
 */
function sanitize_textarea_field( $value ): string {
	return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ): string {
	// Drops script elements, the one allow-list effect these cases rely on.
	return (string) preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value ); }
function esc_url_raw( $value ): string {
	return (string) $value; }

/**
 * Encode fixture values through the WordPress JSON helper name.
 *
 * @param mixed $data    Value to encode.
 * @param int   $options JSON encoding options.
 * @param int   $depth   Maximum encoding depth.
 * @return string|false Encoded value or failure.
 */
function wp_json_encode( $data, int $options = 0, int $depth = 512 ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone fixture shim for wp_json_encode().
	return json_encode( $data, $options, $depth ); }

/**
 * Escape fixture output in the same way the test's WordPress stub does.
 *
 * @param mixed $value Fixture value to escape.
 * @return string Escaped fixture output.
 */
function esc_html( $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }

class IARF_Library_Import_Test_Request {
	private array $params = array();

	public function __construct( public string $method, public string $route ) {}

	public function set_param( string $name, $value ): void {
		$this->params[ $name ] = $value;
	}

	public function get_param( string $name ) {
		return $this->params[ $name ] ?? null;
	}
}

final class IARF_Library_Import_Test_Response {
	public function __construct( private $data, private bool $error = false ) {}

	public function is_error(): bool {
		return $this->error;
	}

	public function get_data() {
		return $this->data;
	}
}

/**
 * Provide the Free Library table-name contract used by the import admission fixture.
 */
final class Free_Library_Database {
	/**
	 * The singleton fixture adapter instance.
	 *
	 * @var Free_Library_Database|null
	 */
	private static $fixture_instance = null;

	/**
	 * Return the fixture adapter used by the admission test.
	 *
	 * @return Free_Library_Database
	 */
	public static function instance() {
		if ( null === self::$fixture_instance ) {
			self::$fixture_instance = new self();
		}
		return self::$fixture_instance;
	}

	/**
	 * Resolve a logical Free Library table name through the fixture wpdb prefix.
	 *
	 * @param string $table Logical Free Library table suffix.
	 * @return string
	 */
	public function get_table_name( string $table ): string {
		global $wpdb;

		return $wpdb->prefix . 'free_library_' . $table;
	}
}

/** Minimal connection type for this isolated pure fixture; no real driver is loaded. */
class wpdb {}

final class IARF_Library_Import_Test_DB extends wpdb {
	public string $prefix       = 'wp_';
	public array $mapped_ids    = array( 15 );
	/** Preparatory IDs observed by the importer before its locked mapping recheck. */
	public array $mapped_ids_reads = array();
	/** Optional course ID made visible only after the preparatory mapped-ID read. */
	public $mapping_after_mapped_ids = null;
	public int $insert_calls    = 0;
	public int $insert_id       = 0;
	public array $inserted_rows = array();
	/**
	 * Current rows in the fixture database, including uncommitted changes.
	 *
	 * @var array<int, array{table: string, data: array<string, mixed>, id: int}>
	 */
	public array $rows = array();
	/**
	 * Rows that have crossed the fixture transaction commit boundary.
	 *
	 * @var array<int, array{table: string, data: array<string, mixed>, id: int}>
	 */
	public array $committed_rows = array();
	/**
	 * Per-statement query outcomes used by the transaction-control cases.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $query_controls = array();
	/**
	 * All prepared SQL reads made for Library admission, keyed by their fixture outcomes.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $admission_controls = array();
	/**
	 * Current enabled registry rows, independent of imported item metadata.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public array $content_language_rows = array(
		'en'    => array(
			'language_code' => 'en',
			'enabled'       => 1,
		),
		'fr'    => array(
			'language_code' => 'fr',
			'enabled'       => 1,
		),
		'de'    => array(
			'language_code' => 'de',
			'enabled'       => 1,
		),
		'pt-BR' => array(
			'language_code' => 'pt-BR',
			'enabled'       => 1,
		),
	);
	/**
	 * Current Free Library item rows keyed by positive item ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $library_item_rows = array();
	/**
	 * Current Free Library version rows keyed by positive version ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $library_version_rows = array();
	/** Current scalar terms and composite-key relationships, independent of REST. */
	public array $library_term_rows = array( 77 => array( 'term_id' => 77, 'taxonomy' => 'type', 'slug' => 'course' ) );
	public array $library_type_relationships = array( array( 'item_id' => 32, 'term_id' => 77 ) );
	/** Independent current author profiles and ordered relationship rows. */
	public array $library_author_rows = array();
	public array $library_credit_rows = array();
	/** Local LMS storage engines returned only for its exact admission query.
	 *
	 * @var array<string, mixed>
	 */
	public array $lms_table_engines = array(
		'wp_iarf_lms_courses' => 'InnoDB',
		'wp_iarf_lms_course_contributors' => 'InnoDB',
		'wp_iarf_lms_enrollment' => 'InnoDB',
		'wp_iarf_lms_syllabus' => 'InnoDB',
		'wp_iarf_lms_syllabus_contributors' => 'InnoDB',
		'wp_iarf_lms_attachments'           => 'InnoDB',
		'wp_iarf_lms_media_tracks'          => 'InnoDB',
		'wp_iarf_lms_media_sources'         => 'InnoDB',
		'wp_iarf_lms_course_languages'      => 'InnoDB',
		'wp_iarf_content_languages'         => 'InnoDB',
	);
	/**
	 * InnoDB metadata outcomes keyed by Free Library table suffix.
	 *
	 * @var array<string, mixed>
	 */
	public array $library_table_engines = array(
		'items'         => 'InnoDB',
		'item_versions' => 'InnoDB',
		'terms'              => 'InnoDB',
		'term_relationships' => 'InnoDB',
		'authors' => 'InnoDB',
		'item_author_relationships' => 'InnoDB',
	);
	/**
	 * Per-insert outcomes keyed by insert call number.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $insert_controls = array();
	/**
	 * Exact SQL statements observed by this fixture database.
	 *
	 * @var array<int, string>
	 */
	public array $queries = array();
	/**
	 * Transaction control statements observed by this fixture database.
	 *
	 * @var array<int, string>
	 */
	public array $transaction_queries = array();
	/**
	 * Admission reads with their transaction and write-order observations.
	 *
	 * @var array<int, array{query: string, kind: string, target: string|int|null, active: bool, insert_calls: int, output?: mixed}>
	 */
	public array $admission_reads = array();
	/**
	 * Whether the fixture has an open transaction.
	 *
	 * @var bool
	 */
	public bool $in_transaction = false;
	/**
	 * Rows present before the active transaction began.
	 *
	 * @var array<int, array{table: string, data: array<string, mixed>, id: int}>
	 */
	public array $transaction_snapshot = array();
	/**
	 * Whether the fixture database currently suppresses errors.
	 *
	 * @var bool
	 */
	public bool $errors_suppressed = false;
	/**
	 * The database diagnostic most recently produced by a fixture operation.
	 *
	 * @var mixed Allows malformed diagnostics to exercise fail-closed reads.
	 */
	public $last_error = '';
	/**
	 * Next synthetic auto-increment ID used by inserts without an override.
	 *
	 * @var int
	 */
	private int $next_insert_id = 500;

	/** Reset all mutable fake-database state before an import case.
	 *
	 * @return void
	 */
	public function reset_fixture_state(): void {
		$this->mapped_ids           = array();
		$this->mapped_ids_reads     = array();
		$this->mapping_after_mapped_ids = null;
		$this->insert_calls         = 0;
		$this->insert_id            = 0;
		$this->inserted_rows        = array();
		$this->rows                 = array();
		$this->committed_rows       = array();
		$this->query_controls       = array();
		$this->insert_controls      = array();
		$this->queries              = array();
		$this->in_transaction       = false;
		$this->transaction_snapshot = array();
		$this->errors_suppressed    = false;
		$this->last_error           = '';
		$this->next_insert_id       = 500;
		$this->reset_admission_state();
	}

	/** Reset Library admission-only fixture state.
	 *
	 * @return void
	 */
	private function reset_admission_state(): void {
		$this->admission_controls    = array();
		$this->content_language_rows      = array(
			'en'    => array(
				'language_code' => 'en',
				'enabled'       => 1,
			),
			'fr'    => array(
				'language_code' => 'fr',
				'enabled'       => 1,
			),
			'de'    => array(
				'language_code' => 'de',
				'enabled'       => 1,
			),
			'pt-BR' => array(
				'language_code' => 'pt-BR',
				'enabled'       => 1,
			),
		);
		$this->library_item_rows     = array();
		$this->library_version_rows  = array();
		$this->library_term_rows = array();
		$this->library_type_relationships = array();
		$this->library_author_rows = array();
		$this->library_credit_rows = array();
		$this->lms_table_engines = array(
			'wp_iarf_lms_courses' => 'InnoDB',
			'wp_iarf_lms_course_contributors' => 'InnoDB',
			'wp_iarf_lms_enrollment' => 'InnoDB',
			'wp_iarf_lms_syllabus' => 'InnoDB',
			'wp_iarf_lms_syllabus_contributors' => 'InnoDB',
			'wp_iarf_lms_attachments'           => 'InnoDB',
			'wp_iarf_lms_media_tracks'          => 'InnoDB',
			'wp_iarf_lms_media_sources'         => 'InnoDB',
			'wp_iarf_lms_course_languages'      => 'InnoDB',
			'wp_iarf_content_languages'         => 'InnoDB',
		);
		$this->library_table_engines = array(
			'items'         => 'InnoDB',
			'item_versions'      => 'InnoDB',
			'terms'              => 'InnoDB',
			'term_relationships' => 'InnoDB',
		'authors' => 'InnoDB',
		'item_author_relationships' => 'InnoDB',
		);
		$this->transaction_queries   = array();
		$this->admission_reads       = array();
	}

	public function get_col( string $query ): array {
		if ( 'SELECT library_item_id FROM wp_iarf_lms_courses WHERE library_item_id > 0' === $query ) {
			$this->mapped_ids_reads[] = $this->mapped_ids;
			if ( null !== $this->mapping_after_mapped_ids ) {
				$this->admission_controls['lms_mapping'] = array( 'result' => $this->mapping_after_mapped_ids );
			}
			return $this->mapped_ids;
		}
		if ( 'SHOW COLUMNS FROM `wp_iarf_lms_attachments`' === $query ) {
			return array();
		}
		throw new RuntimeException( 'Fixture received an unexpected get_col query.' );
	}

	/** Prepare the integer, string, and identifier placeholders used by this fixture.
	 *
	 * @param string $query SQL template.
	 * @param mixed  ...$args Values corresponding to SQL placeholders.
	 * @return string Prepared SQL.
	 */
	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}
		$argument_index = 0;
		return preg_replace_callback(
			'/%([ids])/',
			static function ( $matches ) use ( &$args, &$argument_index ): string {
				if ( ! array_key_exists( $argument_index, $args ) ) {
					throw new RuntimeException( 'Fixture prepare received too few arguments.' );
				}
				$value = $args[ $argument_index++ ];
				if ( 'i' === $matches[1] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				if ( 'd' === $matches[1] ) {
					return (string) (int) $value;
				}
				return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value ) . "'";
			},
			$query
		);
	}

	/** Return a controlled InnoDB metadata result for a prepared table lookup.
	 *
	 * @param string $query Prepared metadata SQL.
	 * @param int    $x     Unused native wpdb result-column argument.
	 * @param int    $y     Unused native wpdb result-row argument.
	 * @return mixed Fixture table engine, diagnostic override, or malformed result.
	 * @throws RuntimeException When the fixture injects a metadata lookup exception.
	 */
	public function get_var( string $query, int $x = 0, int $y = 0 ) {
		unset( $x, $y );
		if ( preg_match( '/^SELECT id FROM `?wp_iarf_lms_courses`? WHERE library_item_id = (\d+) LIMIT 1 FOR UPDATE$/i', $query, $matches ) ) {
			$library_item_id = (int) $matches[1];
			$this->record_admission_read( $query, 'mapping', $library_item_id );
			$this->last_error = '';
			$control = $this->admission_controls['lms_mapping'] ?? array();
			$value = $control['result'] ?? null;
			if ( ! empty( $control['throw'] ) ) {
				$this->last_error = (string) ( $control['diagnostic'] ?? 'Fixture mapping lookup exception.' );
				throw new RuntimeException( 'Fixture mapping lookup failure.' );
			}
			$this->last_error = $control['diagnostic'] ?? '';
			$this->admission_reads[ array_key_last( $this->admission_reads ) ]['result'] = $value;
			return $value;
		}
		$this->record_admission_read( $query, 'engine', $this->extract_table_name( $query ) );
		$this->last_error = '';
		$table_name       = $this->extract_table_name( $query );
		$table_suffix     = $this->logical_table_suffix( $table_name );
		$control_key      = 'engine:' . $table_suffix;
		$control          = $this->admission_controls[ $control_key ] ?? array();
		$value            = $this->library_table_engines[ $table_suffix ] ?? null;
		if ( array_key_exists( 'result', $control ) ) {
			$value = $control['result'];
		}
		if ( ! empty( $control['throw'] ) ) {
			$this->last_error = (string) ( $control['diagnostic'] ?? 'Fixture metadata lookup exception.' );
			throw new RuntimeException( 'Fixture metadata lookup failure.' );
		}
		$this->last_error = $control['diagnostic'] ?? '';
		return $value;
	}

	/** Return an ARRAY_A row from a prepared and locked Library admission lookup.
	 *
	 * @param string $query  Prepared item or version lock SQL.
	 * @param string $output Requested wpdb row format.
	 * @param int    $y      Unused native wpdb result-row argument.
	 * @return mixed Fixture row or controlled malformed lookup result.
	 * @throws RuntimeException When the fixture injects a row lookup exception.
	 */
	public function get_row( string $query, $output = ARRAY_A, int $y = 0 ) {
		unset( $y );
		$table_name = $this->extract_table_name( $query );
		$table_type = $this->logical_table_suffix( $table_name );
		$item_id    = $this->extract_target_id( $query );
		$kind       = 'items' === $table_type ? 'item' : ( 'item_versions' === $table_type ? 'version' : ( 'terms' === $table_type ? 'term' : ( 'authors' === $table_type ? 'author' : 'unknown' ) ) );
		$this->record_admission_read( $query, $kind, $item_id, $output );
		$this->last_error = '';
		$control_key      = $kind . ':' . (string) $item_id;
		$control          = $this->admission_controls[ $control_key ] ?? array();
		$rows             = 'item' === $kind ? $this->library_item_rows : ( 'term' === $kind ? $this->library_term_rows : ( 'author' === $kind ? $this->library_author_rows : $this->library_version_rows ) );
		$value            = is_int( $item_id ) ? ( $rows[ $item_id ] ?? null ) : null;
		if ( array_key_exists( 'row', $control ) ) {
			$value = $control['row'];
		} elseif ( array_key_exists( 'result', $control ) ) {
			$value = $control['result'];
		}
		if ( ! empty( $control['throw'] ) ) {
			$this->last_error = (string) ( $control['diagnostic'] ?? 'Fixture row lookup exception.' );
			throw new RuntimeException( 'Fixture row lookup failure.' );
		}
		$this->last_error = $control['diagnostic'] ?? '';
		return $value;
	}

	/** Return current version candidates from a prepared locking read.
	 *
	 * @param string $query  Prepared item-version candidate SQL.
	 * @param string $output Requested wpdb result format.
	 * @return mixed Fixture rows or a controlled malformed/query-failure result.
	 * @throws RuntimeException When the fixture injects a candidate lookup exception.
	 */
	public function get_results( string $query, $output = null ) {
		if ( str_contains( $query, 'FROM `wp_iarf_content_languages`' ) || str_contains( $query, 'FROM wp_iarf_content_languages' ) ) {
			assert_lms_library_import( preg_match( '/^SELECT language_code, enabled FROM `?wp_iarf_content_languages`? WHERE language_code IN \((.+)\) ORDER BY language_code ASC FOR UPDATE$/', $query, $matches ) === 1, 'registry read lost its finite ordered locking query' );
			preg_match_all( "/'([^']+)'/", $matches[1], $codes );
			$sorted = $codes[1];
			sort( $sorted, SORT_STRING );
			assert_lms_library_import( $sorted === $codes[1] && count( $sorted ) === count( array_unique( $sorted ) ), 'registry read contains unsorted or duplicate codes' );
			$this->record_admission_read( $query, 'languages', implode( ',', $codes[1] ), $output );
			$control          = $this->admission_controls['languages'] ?? array();
			$this->last_error = $control['diagnostic'] ?? '';
			if ( ! empty( $control['throw'] ) ) {
				throw new RuntimeException( 'Fixture registry lookup failure.' );
			}
			if ( array_key_exists( 'result', $control ) ) {
				return $control['result'];
			}
			return array_values( array_intersect_key( $this->content_language_rows, array_flip( $codes[1] ) ) );
		}
		if ( $query === $this->expected_lms_table_metadata_query() ) {
			$this->record_admission_read( $query, 'lms_tables', 'information_schema.TABLES', $output );
			$this->last_error = '';
			$control = $this->admission_controls['lms_tables'] ?? array();
			$value = array();
			foreach ( $this->lms_table_engines as $table_name => $engine ) {
				$value[] = array( 'TABLE_NAME' => $table_name, 'ENGINE' => $engine );
			}
			if ( array_key_exists( 'result', $control ) ) {
				$value = $control['result'];
			}
			if ( ! empty( $control['throw'] ) ) {
				$this->last_error = (string) ( $control['diagnostic'] ?? 'Fixture LMS table metadata exception.' );
				throw new RuntimeException( 'Fixture LMS table metadata failure.' );
			}
			$this->last_error = $control['diagnostic'] ?? '';
			$this->admission_reads[ array_key_last( $this->admission_reads ) ]['result'] = $value;
			return $value;
		}
		$table_name = $this->extract_table_name( $query );
		$table_type = $this->logical_table_suffix( $table_name );
		$item_id    = $this->extract_target_item_id( $query );
		$kind       = 'item_versions' === $table_type && null !== $item_id ? 'candidates' : ( 'term_relationships' === $table_type && null !== $item_id ? 'membership' : ( 'item_author_relationships' === $table_type && null !== $item_id ? 'credits' : 'unknown' ) );
		$this->record_admission_read( $query, $kind, $item_id, $output );
		$this->last_error = '';
		$control_key      = $kind . ':' . (string) $item_id;
		$control          = $this->admission_controls[ $control_key ] ?? array();
		$value            = array();
		if ( 'candidates' === $kind ) {
			$value = array_values(
				array_filter(
					$this->library_version_rows,
					static fn( $row ): bool => is_array( $row ) && (int) ( $row['item_id'] ?? 0 ) === $item_id
				)
			);
			usort(
				$value,
				static fn( $left, $right ): int => (int) ( $left['id'] ?? 0 ) <=> (int) ( $right['id'] ?? 0 )
			);
		}
		if ( 'membership' === $kind ) {
			foreach ( $this->library_type_relationships as $relationship ) {
				$term = $this->library_term_rows[ (int) ( $relationship['term_id'] ?? 0 ) ] ?? null;
				if ( (int) ( $relationship['item_id'] ?? 0 ) === $item_id && is_array( $term ) && 'type' === ( $term['taxonomy'] ?? null ) ) {
					$value[] = array_merge( $term, $relationship );
				}
			}
			usort( $value, static fn( $left, $right ): int => (int) $left['term_id'] <=> (int) $right['term_id'] );
		}
		if ( 'credits' === $kind ) {
			$value = array_values( array_filter( $this->library_credit_rows, static fn( $row ): bool => (int) ( $row['item_id'] ?? 0 ) === $item_id ) );
			usort( $value, static fn( $left, $right ): int => array( (int) $left['sort_order'], (int) $left['id'] ) <=> array( (int) $right['sort_order'], (int) $right['id'] ) );
		}
		if ( array_key_exists( 'rows', $control ) ) {
			$value = $control['rows'];
		} elseif ( array_key_exists( 'result', $control ) ) {
			$value = $control['result'];
		}
		if ( ! empty( $control['throw'] ) ) {
			$this->last_error = (string) ( $control['diagnostic'] ?? 'Fixture candidate lookup exception.' );
			throw new RuntimeException( 'Fixture candidate lookup failure.' );
		}
		$this->last_error = $control['diagnostic'] ?? '';
		return $value;
	}

	/** Return the single exact prepared local LMS engine query admitted by this fixture. */
	private function expected_lms_table_metadata_query(): string {
		return "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = database() AND TABLE_NAME IN ('wp_iarf_lms_courses', 'wp_iarf_lms_course_contributors', 'wp_iarf_lms_enrollment', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_syllabus_contributors', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_iarf_lms_course_languages', 'wp_iarf_content_languages')";
	}

	/** Seed one explicit Free Library item row for an admission case.
	 *
	 * @param int                  $item_id Library item ID.
	 * @param array<string, mixed> $row     Fixture row data.
	 * @return void
	 */
	public function seed_library_item( int $item_id, array $row = array() ): void {
		$this->library_item_rows[ $item_id ] = array_merge(
			array(
				'id'                => $item_id,
				'status'            => 'publish',
				'visibility'        => 'public',
				'access_level'      => 'public',
				'is_unlisted'       => 0,
				'is_recommendation' => 0,
				'author_id'         => 7,
				'lms_mode'          => 0,
				'title'             => '',
				'description'       => '',
				'date_display'      => '',
				'thumbnail_path'    => '',
				'youtube_id'        => null,
				'extra_data'        => '{}',
			),
			$row
		);
	}

	/** Seed one explicit Free Library version row for an admission case.
	 *
	 * @param int                  $version_id Library version ID.
	 * @param array<string, mixed> $row        Fixture row data.
	 * @return void
	 */
	public function seed_library_version( int $version_id, array $row ): void {
		$this->library_version_rows[ $version_id ] = array_merge(
			array(
				'id'                  => $version_id,
				'item_id'             => 0,
				'version_role'        => 'main',
				'readiness_status'    => 'ready',
				'source_type'         => null,
				'source_value'        => null,
				'is_encrypted'        => 0,
				'original_filename'   => null,
				'language_code'       => null,
				'is_primary'          => 0,
				'timeline_group'      => 'original',
				'source_metadata'     => null,
				'provider_managed'    => 0,
				'source_hash'         => null,
				'playback_compatible' => 0,
			),
			$row
		);
	}

	/** Extract a table identifier from the fixture's prepared SQL.
	 *
	 * @param string $query Prepared SQL.
	 * @return string
	 */
	private function extract_table_name( string $query ): string {
		if ( preg_match( '/\bTABLE_NAME\s*=\s*[\'"`]?(\w+)/i', $query, $matches ) ) {
			return $matches[1];
		}
		if ( preg_match( '/\bFROM\s+`?([A-Za-z0-9_]+)`?/i', $query, $matches ) ) {
			return $matches[1];
		}
		return '';
	}

	/** Resolve a fixture table identifier to its logical Free Library suffix.
	 *
	 * @param string $table_name Prepared table identifier.
	 * @return string
	 */
	private function logical_table_suffix( string $table_name ): string {
		$prefix = $this->prefix . 'free_library_';
		return 0 === strpos( $table_name, $prefix ) ? substr( $table_name, strlen( $prefix ) ) : '';
	}

	/** Extract the positive ID locked by a fixture item/version query.
	 *
	 * @param string $query Prepared SQL.
	 * @return int|null
	 */
	private function extract_target_id( string $query ) {
		if ( preg_match( '/\bWHERE\s+(?:id|term_id)\s*=\s*(\d+)/i', $query, $matches ) ) {
			return (int) $matches[1];
		}
		return null;
	}

	/** Extract the item ID used by a full candidate-set fixture query.
	 *
	 * @param string $query Prepared SQL.
	 * @return int|null
	 */
	private function extract_target_item_id( string $query ) {
		if ( preg_match( '/\bWHERE\s+(?:r\.)?item_id\s*=\s*(\d+)/i', $query, $matches ) ) {
			return (int) $matches[1];
		}
		return null;
	}

	/** Record the SQL and importer state for one admission read.
	 *
	 * @param string          $query  Prepared SQL.
	 * @param string          $kind   Read kind.
	 * @param string|int|null $target Table name or selected row ID.
	 * @param mixed           $output Requested wpdb output format, when applicable.
	 * @return void
	 */
	private function record_admission_read( string $query, string $kind, $target, $output = null ): void {
		$this->queries[] = $query;
		$read            = array(
			'query'        => $query,
			'kind'         => $kind,
			'target'       => $target,
			'active'       => $this->in_transaction,
			'insert_calls' => $this->insert_calls,
		);
		if ( null !== $output ) {
			$read['output'] = $output;
		}
		$this->admission_reads[] = $read;
	}

	public function insert( string $table, array $data ) {
		++$this->insert_calls;
		$control          = $this->insert_controls[ $this->insert_calls ] ?? array();
		$this->last_error = '';
		$result           = $control['result'] ?? 1;
		$this->last_error = (string) ( $control['diagnostic'] ?? '' );
		$insert_id        = array_key_exists( 'insert_id', $control ) ? (int) $control['insert_id'] : null;
		if ( ! empty( $control['throw'] ) ) {
			if ( ! empty( $control['apply_before_throw'] ) ) {
				$this->apply_insert( $table, $data, $insert_id );
			}
			throw new RuntimeException( 'Fixture insert failure.' );
		}

		if ( ( false === $result || 0 === $result ) && empty( $control['apply_before_failure'] ) ) {
			return $result;
		}

		$this->apply_insert( $table, $data, $insert_id );
		return $result;
	}

	/** Apply an insert to fixture rows, optionally controlling its result ID.
	 *
	 * @param string   $table     Target table name.
	 * @param array    $data      Inserted row data.
	 * @param int|null $insert_id Optional fixture insert ID override.
	 * @return void
	 */
	private function apply_insert( string $table, array $data, ?int $insert_id = null ): void {
		$this->insert_id = null === $insert_id ? ++$this->next_insert_id : $insert_id;
		$row             = array(
			'table' => $table,
			'data'  => $data,
			'id'    => $this->insert_id,
			'active' => $this->in_transaction,
		);
		$this->rows[]    = $row;
		if ( ! $this->in_transaction ) {
			$this->committed_rows = $this->rows;
		}
		$this->inserted_rows[] = $row;
	}

	public function delete( string $table, array $where ) {
		$before     = count( $this->rows );
		$this->rows = array_values(
			array_filter(
				$this->rows,
				static function ( $row ) use ( $table, $where ) {
					if ( $row['table'] !== $table ) {
						return true;
					}
					foreach ( $where as $key => $value ) {
						if ( 'id' === $key ) {
							if ( (int) $row['id'] !== (int) $value ) {
								return true;
							}
						} elseif ( ( $row['data'][ $key ] ?? null ) !== $value ) {
							return true;
						}
					}
					return false;
				}
			)
		);
		if ( ! $this->in_transaction ) {
			$this->committed_rows = $this->rows;
		}
		return $before - count( $this->rows );
	}

	/** Apply a controlled transaction statement and return its wpdb-style result.
	 *
	 * @param string $statement SQL transaction statement.
	 * @return int|false Query result supplied by the fixture control.
	 * @throws RuntimeException When the fixture injects a control failure.
	 */
	public function query( string $statement ) {
		$statement                   = trim( $statement );
		$this->queries[]             = $statement;
		$this->transaction_queries[] = $statement;
		// wpdb clears its last diagnostic before each query; controls below
		// can then model a fresh diagnostic from this exact operation.
		$this->last_error = '';
		$control          = $this->query_controls[ $statement ] ?? array();
		$result           = $control['result'] ?? 0;
		$diagnostic       = (string) ( $control['diagnostic'] ?? '' );

		if ( ! empty( $control['apply_before_throw'] ) ) {
			$this->apply_transaction_statement( $statement );
		}
		if ( ! empty( $control['throw'] ) ) {
			$this->last_error = '' !== $diagnostic ? $diagnostic : 'Fixture query exception.';
			throw new RuntimeException( 'Fixture query failure.' );
		}

		if ( ! empty( $control['apply_before_failure'] ) ) {
			$this->apply_transaction_statement( $statement );
		}
		$this->last_error = $diagnostic;
		if ( false === $result || '' !== $diagnostic ) {
			return $result;
		}

		$this->apply_transaction_statement( $statement );
		return $result;
	}

	/** Mutate the fixture transaction state for a successful SQL control.
	 *
	 * @param string $statement SQL transaction statement.
	 * @return void
	 */
	private function apply_transaction_statement( string $statement ): void {
		if ( 'START TRANSACTION' === $statement ) {
			$this->transaction_snapshot = $this->rows;
			$this->in_transaction       = true;
		} elseif ( 'COMMIT AND NO CHAIN NO RELEASE' === $statement && $this->in_transaction ) {
			$this->committed_rows       = $this->rows;
			$this->in_transaction       = false;
			$this->transaction_snapshot = array();
		} elseif ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $statement && $this->in_transaction ) {
			$this->rows                 = $this->transaction_snapshot;
			$this->in_transaction       = false;
			$this->transaction_snapshot = array();
		}
	}

	/** Match wpdb error-suppression toggling and return the prior setting.
	 *
	 * @param bool|null $suppress Optional suppression setting.
	 * @return bool Previous suppression state.
	 */
	public function suppress_errors( $suppress = null ): bool {
		$previous = $this->errors_suppressed;
		if ( null !== $suppress ) {
			$this->errors_suppressed = (bool) $suppress;
		}
		return $previous;
	}
}

/**
 * Pure fixture shim for the existing Free Library catalogue-index policy.
 *
 * The default is deliberately an allow-shaped response so these isolated
 * tests can exercise reference admission. It is not evidence about the real
 * Free Library policy implementation.
 */
final class Free_Library_Policy_Service {
	/**
	 * Calls made by the importer's root-only catalogue policy check.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public static array $calls = array();
	/**
	 * Controlled response or failure for the next policy check.
	 *
	 * @var array<string, mixed>
	 */
	private static array $control = array();

	/** Reset recorded calls and restore the allow-shaped fixture response.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$calls   = array();
		self::$control = array();
	}

	/** Set a controlled response for one policy check.
	 *
	 * @param array<string, mixed> $control Fixture result, diagnostic, or exception.
	 * @return void
	 */
	public static function configure( array $control ): void {
		self::$control = $control;
	}

	/** Return the configured index decision while recording its transaction boundary.
	 *
	 * @param mixed $raw_item Locked Library item row.
	 * @return mixed Canonical-shaped fixture decision or injected malformed value.
	 * @throws RuntimeException When the fixture injects a policy exception.
	 */
	public static function decide_item_index( $raw_item ) {
		global $wpdb;

		$version_reads = array_filter( $wpdb->admission_reads, static fn( $read ) => 'version' === $read['kind'] );
		self::$calls[] = array(
			'item'           => $raw_item,
			'argument_count' => func_num_args(),
			'active'         => $wpdb->in_transaction,
			'insert_calls'   => $wpdb->insert_calls,
			'query_count'    => count( $wpdb->queries ),
			'version_reads'  => count( $version_reads ),
		);

		if ( array_key_exists( 'diagnostic', self::$control ) ) {
			$wpdb->last_error = (string) self::$control['diagnostic'];
		}
		if ( ! empty( self::$control['throw'] ) ) {
			throw new RuntimeException( 'Fixture Library index policy failure.' );
		}
		if ( array_key_exists( 'result', self::$control ) ) {
			return self::$control['result'];
		}

		$item_id = is_object( $raw_item ) ? (int) ( $raw_item->id ?? 0 ) : (int) ( $raw_item['id'] ?? 0 );
		return array(
			'schema_version' => 1,
			'allowed'        => true,
			'operation'      => 'index',
			'subject'        => array(
				'kind' => 'item',
				'id'   => $item_id,
			),
			'principal'      => array( 'kind' => 'anonymous' ),
			'reason'         => array( 'code' => 'item_index_allowed' ),
		);
	}
}

/**
 * Pure edit-policy fixture that records the exact locked row and explicit actor.
 *
 * @param mixed $item    Raw locked Library item row.
 * @param mixed $fields  Field list supplied by the importer.
 * @param mixed $user_id Explicit importing user supplied by the importer.
 * @return mixed Controlled fixture decision.
 * @throws RuntimeException When the fixture injects an edit-policy exception.
 */
function free_library_user_can_edit_item( $item, $fields = array(), $user_id = null ) {
	global $wpdb;

	$item_id                                = is_object( $item ) ? (int) ( $item->id ?? 0 ) : ( is_array( $item ) ? (int) ( $item['id'] ?? 0 ) : 0 );
	$control                                = $GLOBALS['library_import_edit_controls'][ $item_id ] ?? array();
	$version_reads                          = array_filter( $wpdb->admission_reads, static fn( $read ) => 'version' === $read['kind'] );
	$GLOBALS['library_import_edit_calls'][] = array(
		'item'           => $item,
		'fields'         => $fields,
		'user_id'        => $user_id,
		'argument_count' => func_num_args(),
		'active'         => $wpdb->in_transaction,
		'insert_calls'   => $wpdb->insert_calls,
		'query_count'    => count( $wpdb->queries ),
		'version_reads'  => count( $version_reads ),
	);

	if ( array_key_exists( 'diagnostic', $control ) ) {
		$wpdb->last_error = (string) $control['diagnostic'];
	}
	if ( ! empty( $control['throw'] ) ) {
		throw new RuntimeException( 'Fixture Library edit-policy failure.' );
	}
	return array_key_exists( 'result', $control ) ? $control['result'] : true;
}

/**
 * Pure fixture shim for controlling the importer's transaction-state probe.
 *
 * It never probes SQL and does not prove native database behavior.
 */
final class Free_Library_Transaction_State {
	/**
	 * Pure fixture probe outcomes consumed in call order.
	 *
	 * @var array<int, bool|null>
	 */
	public static array $states = array();
	/**
	 * Number of probe calls made by the importer.
	 *
	 * @var int
	 */
	public static int $calls = 0;

	/** Reset the pure transaction-state probe outcomes for one import case.
	 *
	 * @param array<int, bool|null> $states Probe results in call order.
	 * @return void
	 */
	public static function reset( array $states ): void {
		self::$states = $states;
		self::$calls  = 0;
	}

	/** Return the next fixture probe result without inspecting the database.
	 *
	 * @param object $database Database handle accepted by the production API.
	 * @return bool|null Next fixture probe result, or null when the state is unknown.
	 */
	public static function is_active( $database ) {
		unset( $database );
		++self::$calls;
		return array_shift( self::$states );
	}
}

final class IARF_LMS_Contributor_Service {
	public const ROLE_ORGANISER = 'organiser';

	/** The same list as the real class's public_roles(), which the importer maps credits to. */
	public static function public_roles(): array {
		return array( 'instructor', 'speaker', 'host', 'assistant', 'leader', 'facilitator', 'moderator', 'guest', 'author', 'editor', 'translator', 'translation_editor', 'compiler', 'contributor', 'corporate_author', 'illustrator' );
	}
	/**
	 * Course contributor calls recorded for the current fixture case.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public static array $course_calls = array();
	/**
	 * Syllabus contributor calls recorded for the current fixture case.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public static array $syllabus_calls = array();
	/**
	 * Configured result for the course contributor helper.
	 *
	 * @var bool|WP_Error
	 */
	public static $course_result = true;
	/**
	 * Configured syllabus helper results keyed by recorded call number.
	 *
	 * @var array<int, bool|WP_Error>
	 */
	public static array $syllabus_results = array();

	/** Clear helper call history and restore successful defaults.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$course_calls     = array();
		self::$syllabus_calls   = array();
		self::$course_result    = true;
		self::$syllabus_results = array();
	}

	public function save_for_course( int $course_id, array $contributors, array $organisers, ?bool $borrowed = null, $classification_profiles = null ) {
		self::$course_calls[] = array(
			'course_id'                  => $course_id,
			'contributors'               => $contributors,
			'organisers'                 => $organisers,
			'borrowed'                   => $borrowed,
			'borrowed_argument_supplied' => func_num_args() >= 4,
			'classification_profiles'   => $classification_profiles,
		);
		return self::$course_result;
	}

	public function save_for_syllabus( int $course_id, int $syllabus_id, array $contributors, ?bool $borrowed = null ) {
		self::$syllabus_calls[] = array(
			'course_id'                  => $course_id,
			'syllabus_id'                => $syllabus_id,
			'contributors'               => $contributors,
			'borrowed'                   => $borrowed,
			'borrowed_argument_supplied' => 4 === func_num_args(),
		);
		$index                  = count( self::$syllabus_calls );
		return self::$syllabus_results[ $index ] ?? true;
	}
}

final class IARF_LMS_Permalink_Service {
	public static function unique_course_slug( string $title ): string {
		unset( $title );
		return 'imported-course';
	}
	public static function unique_syllabus_slug( int $course_id, string $title ): string {
		unset( $course_id, $title );
		return 'imported-session';
	}
}

function assert_lms_library_import( bool $condition, string $message ): void {
	$GLOBALS['library_import_assertions'] = ( $GLOBALS['library_import_assertions'] ?? 0 ) + 1;
	if ( ! $condition ) {
		fwrite( STDERR, "LMS library import eligibility test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Assert that every recorded Library admission read precedes LMS DML in the owned transaction.
 *
 * @param IARF_Library_Import_Test_DB $database  Fixture database after import.
 * @param string                      $case_name Import case name.
 * @return void
 */
function lms_library_import_assert_admission_precedes_write( IARF_Library_Import_Test_DB $database, string $case_name ): void {
	assert_lms_library_import( ! empty( $database->admission_reads ), "{$case_name} skipped current Library admission reads" );
	foreach ( $database->admission_reads as $read ) {
		assert_lms_library_import( true === $read['active'], "{$case_name} read Library state outside the active import transaction" );
		assert_lms_library_import( 0 === $read['insert_calls'], "{$case_name} read Library state after an LMS insert" );
	}
	$term_positions = array_keys( array_filter( $database->admission_reads, static fn( $read ) => 'term' === $read['kind'] ) );
	$item_positions = array_keys( array_filter( $database->admission_reads, static fn( $read ) => 'item' === $read['kind'] ) );
	$membership_positions = array_keys( array_filter( $database->admission_reads, static fn( $read ) => 'membership' === $read['kind'] ) );
	if ( ! empty( $item_positions ) ) {
		assert_lms_library_import( count( $term_positions ) === 1 && $term_positions[0] < min( $item_positions ), "{$case_name} did not lock the known term before item locks" );
	}
	foreach ( $term_positions as $position ) {
		$read = $database->admission_reads[ $position ];
		assert_lms_library_import( preg_match( '/^SELECT term_id, taxonomy, slug FROM `wp_free_library_terms` WHERE term_id=\d+ LOCK IN SHARE MODE$/', $read['query'] ) === 1 && ARRAY_A === $read['output'], "{$case_name} did not use the exact shared current term read" );
	}
	foreach ( $membership_positions as $position ) {
		$read = $database->admission_reads[ $position ];
		assert_lms_library_import( preg_match( "/^SELECT r\.item_id, r\.term_id, t\.taxonomy, t\.slug FROM `wp_free_library_term_relationships` r INNER JOIN `wp_free_library_terms` t ON t\.term_id=r\.term_id WHERE r\.item_id=\d+ AND t\.taxonomy='type' ORDER BY r\.term_id ASC LOCK IN SHARE MODE$/", $read['query'] ) === 1 && ARRAY_A === $read['output'], "{$case_name} did not use the exact composite membership shared current read" );
		assert_lms_library_import( count( $membership_positions ) === 1 && ! empty( $item_positions ) && max( $item_positions ) < $position, "{$case_name} did not read membership once after all item locks" );
		$query_position = array_search( $read['query'], $database->queries, true );
		foreach ( array_merge( $GLOBALS['library_import_edit_calls'] ?? array(), Free_Library_Policy_Service::$calls ) as $call ) {
			assert_lms_library_import( $query_position < $call['query_count'], "{$case_name} made ordinary policy calls before membership admission" );
		}
	}
	if ( $database->insert_calls > 0 ) {
		assert_lms_library_import( count( $membership_positions ) === 1, "{$case_name} reached LMS DML without membership admission" );
	}
	$author_reads = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'author' === $read['kind'] ) );
	$author_positions = array_keys( array_filter( $database->admission_reads, static fn( $read ) => 'author' === $read['kind'] ) );
	$credit_reads = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'credits' === $read['kind'] ) );
	$credit_positions = array_keys( array_filter( $database->admission_reads, static fn( $read ) => 'credits' === $read['kind'] ) );
	$author_ids = array_column( $author_reads, 'target' );
	$sorted_author_ids = $author_ids;
	sort( $sorted_author_ids, SORT_NUMERIC );
	assert_lms_library_import( $author_ids === $sorted_author_ids && count( $author_ids ) === count( array_unique( $author_ids ) ), "{$case_name} did not lock unique known profiles in ascending order" );
	if ( ! empty( $author_positions ) && ! empty( $term_positions ) ) {
		assert_lms_library_import( max( $author_positions ) < min( $term_positions ), "{$case_name} locked author profiles after the known type term" );
	}
	foreach ( $author_reads as $read ) {
		assert_lms_library_import( preg_match( '/^SELECT id, name, author_type, entity_type, network_user_id, slug, bio, override_bio, photo_path, override_photo FROM `wp_free_library_authors` WHERE id=\d+ LOCK IN SHARE MODE$/', $read['query'] ) === 1 && ARRAY_A === $read['output'], "{$case_name} changed the bounded shared profile query" );
	}
	$credit_item_ids = array_column( $credit_reads, 'target' );
	$sorted_credit_item_ids = $credit_item_ids;
	sort( $sorted_credit_item_ids, SORT_NUMERIC );
	assert_lms_library_import( $credit_item_ids === $sorted_credit_item_ids && count( $credit_item_ids ) === count( array_unique( $credit_item_ids ) ), "{$case_name} did not read each complete credit set once in ascending item order" );
	foreach ( $credit_positions as $position ) {
		$read = $database->admission_reads[ $position ];
		assert_lms_library_import( preg_match( '/^SELECT id, item_id, author_id, author_role, display_name, sort_order FROM `wp_free_library_item_author_relationships` WHERE item_id=\d+ ORDER BY sort_order ASC, id ASC LOCK IN SHARE MODE$/', $read['query'] ) === 1 && ARRAY_A === $read['output'], "{$case_name} changed the complete shared credit query" );
		assert_lms_library_import( count( $membership_positions ) === 1 && $membership_positions[0] < $position, "{$case_name} read credits before item metadata and type membership" );
		$query_position = array_search( $read['query'], $database->queries, true );
		foreach ( array_merge( $GLOBALS['library_import_edit_calls'] ?? array(), Free_Library_Policy_Service::$calls ) as $call ) {
			assert_lms_library_import( $query_position < $call['query_count'], "{$case_name} made ordinary policy calls before credit admission" );
		}
	}
	if ( $database->insert_calls > 0 ) {
		assert_lms_library_import( ! empty( $credit_positions ), "{$case_name} reached LMS DML without complete credit admission" );
	}

}

/** Assert the exact local-engine and post-admission mapping read protocol. */
function lms_library_import_assert_transaction_admission_reads( IARF_Library_Import_Test_DB $database, string $case_name, bool $mapping_expected = true, $expected_mapping_result = null, bool $check_mapping_result = true ): void {
	$local_reads = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'lms_tables' === $read['kind'] ) );
	$local_query = "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = database() AND TABLE_NAME IN ('wp_iarf_lms_courses', 'wp_iarf_lms_course_contributors', 'wp_iarf_lms_enrollment', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_syllabus_contributors', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_iarf_lms_course_languages', 'wp_iarf_content_languages')";
	assert_lms_library_import( 1 === count( $local_reads ), "{$case_name} did not make exactly one local LMS engine read" );
	assert_lms_library_import( $local_query === $local_reads[0]['query'] && ARRAY_A === $local_reads[0]['output'], "{$case_name} did not use the exact prepared ten-table local engine read" );
	assert_lms_library_import( true === $local_reads[0]['active'] && 0 === $local_reads[0]['insert_calls'], "{$case_name} read local engines outside the active pre-write transaction" );
	$local_position = array_search( $local_reads[0]['query'], array_column( $database->admission_reads, 'query' ), true );
	$reference_positions = array_keys( array_filter( $database->admission_reads, static fn( $read ) => ! in_array( $read['kind'], array( 'lms_tables', 'mapping' ), true ) ) );
	if ( empty( $reference_positions ) ) {
		assert_lms_library_import( ! $mapping_expected && 1 === count( $database->admission_reads ), "{$case_name} continued into Library admission after local engine rejection" );
		assert_lms_library_import( array( array() ) === $database->mapped_ids_reads, "{$case_name} did not retain the empty preparatory mapped-ID set" );
		return;
	}
	$local_rows                  = $local_reads[0]['result'] ?? null;
	$local_names                 = is_array( $local_rows ) ? array_column( $local_rows, 'TABLE_NAME' ) : array();
	$expected_local_names        = array( 'wp_iarf_lms_courses', 'wp_iarf_lms_course_contributors', 'wp_iarf_lms_enrollment', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_syllabus_contributors', 'wp_iarf_lms_attachments', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_media_sources', 'wp_iarf_lms_course_languages', 'wp_iarf_content_languages' );
	$sorted_local_names          = $local_names;
	$sorted_expected_local_names = $expected_local_names;
	sort( $sorted_local_names );
	sort( $sorted_expected_local_names );
	assert_lms_library_import( $sorted_expected_local_names === $sorted_local_names && 10 === count( array_unique( $local_names ) ), "{$case_name} did not admit exactly the ten expected distinct local tables" );
	assert_lms_library_import( array_reduce( $local_rows, static fn( $all_innodb, $row ) => $all_innodb && is_array( $row ) && 'InnoDB' === ( $row['ENGINE'] ?? null ), true ), "{$case_name} admitted a local table without InnoDB" );
	assert_lms_library_import( ! empty( $reference_positions ) && $local_position < min( $reference_positions ), "{$case_name} did not check local engines before Library references" );
	$mapping_reads = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'mapping' === $read['kind'] ) );
	if ( ! $mapping_expected ) {
		assert_lms_library_import( array() === $mapping_reads, "{$case_name} performed the mapping recheck after an earlier admission failure" );
		return;
	}
	assert_lms_library_import( 1 === count( $mapping_reads ), "{$case_name} did not make exactly one current mapping read" );
	$mapping = $mapping_reads[0];
	assert_lms_library_import( 'SELECT id FROM wp_iarf_lms_courses WHERE library_item_id = 32 LIMIT 1 FOR UPDATE' === $mapping['query'] && 32 === $mapping['target'], "{$case_name} did not use the exact prepared current locking mapping query" );
	assert_lms_library_import( true === $mapping['active'] && 0 === $mapping['insert_calls'], "{$case_name} read mapping outside the active pre-write transaction" );
	if ( $check_mapping_result ) {
		assert_lms_library_import( array_key_exists( 'result', $mapping ) && $expected_mapping_result === $mapping['result'], "{$case_name} returned an unexpected current mapping result" );
	}
	$mapping_position = array_search( $mapping['query'], array_column( $database->admission_reads, 'query' ), true );
	assert_lms_library_import( $mapping_position > max( $reference_positions ), "{$case_name} checked mapping before Library/root reference admission completed" );
	assert_lms_library_import( array( array() ) === $database->mapped_ids_reads, "{$case_name} did not retain the empty preparatory mapped-ID set before the current mapping read" );
}

/** Assert a generic admission failure suppresses database details in its response. */
function lms_library_import_assert_generic_admission_error( $result, string $code, string $message, string $case_name ): void {
	assert_lms_library_import( is_wp_error( $result ), "{$case_name} did not return WP_Error" );
	assert_lms_library_import( $code === $result->get_error_code(), "{$case_name} returned the wrong generic error code" );
	assert_lms_library_import( $message === $result->get_error_message(), "{$case_name} exposed or changed its generic error message" );
	assert_lms_library_import( array( 'status' => 503 ) === $result->get_error_data(), "{$case_name} exposed database diagnostics in error data" );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-import-eligibility.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-sync-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';

/** Build one complete version descriptor for the pure media-selection fixture.
 *
 * @param int                  $version_id Version ID.
 * @param array<string, mixed> $overrides  Snapshot values to override.
 * @return array<string, mixed> Version descriptor.
 */
function lms_library_import_media_version( int $version_id, array $overrides = array() ): array {
	return array_merge(
		array(
			'id'                  => $version_id,
			'version_role'        => 'main',
			'readiness_status'    => 'ready',
			'source_type'         => 'google_drive',
			'source_value'        => "drive-{$version_id}",
			'original_filename'   => "version-{$version_id}.mp4",
			'is_encrypted'        => 0,
			'language_code'       => '',
			'is_primary'          => 0,
			'timeline_group'      => 'original',
			'source_metadata'     => null,
			'provider_managed'    => 0,
			'source_hash'         => null,
			'playback_compatible' => 0,
		),
		$overrides
	);
}

$media_selector           = 'IARF_LMS_Library_Import_Media_Selection';
$shuffled_media_versions  = array(
	lms_library_import_media_version(
		203,
		array(
			'source_type'       => 'google_drive',
			'source_value'      => 'unselected-drive',
			'original_filename' => 'unselected-drive.mp4',
		)
	),
	lms_library_import_media_version(
		202,
		array(
			'version_role'      => 'dub',
			'source_type'       => 'youtube',
			'source_value'      => 'unselected-youtube',
			'original_filename' => 'unselected-youtube.mp4',
			'is_primary'        => 1,
		)
	),
	lms_library_import_media_version(
		200,
		array(
			'source_type'       => 'url',
			'source_value'      => 'https://media.example.invalid/primary',
			'original_filename' => 'primary-url.mp4',
			'is_encrypted'      => 1,
			'is_primary'        => 1,
		)
	),
	lms_library_import_media_version(
		201,
		array(
			'source_type'       => 'google_drive',
			'source_value'      => 'same-rank-later-drive',
			'original_filename' => 'same-rank-later-drive.mp4',
			'is_primary'        => 1,
		)
	),
);
$shuffled_media_selection = $media_selector::select( $shuffled_media_versions );
assert_lms_library_import( 200 === $shuffled_media_selection['file']['id'], 'shuffled media rows did not select primary first and then the lowest ID' );
assert_lms_library_import( 'https://media.example.invalid/primary' === $shuffled_media_selection['file']['source_value'], 'selected URL primary did not supply its own locator' );
assert_lms_library_import( 'url' === $shuffled_media_selection['file']['source_type'] && ! array_key_exists( 'fields', $shuffled_media_selection ), 'unselected Drive or YouTube rows lent locators to the selected primary' );
assert_lms_library_import( 'primary-url.mp4' === $shuffled_media_selection['file']['original_filename'] && 1 === $shuffled_media_selection['file']['is_encrypted'], 'selected primary borrowed filename or encryption facts from another row' );
assert_lms_library_import( $shuffled_media_versions[2] === $shuffled_media_selection['file'], 'selector did not return the exact winning primary descriptor' );

foreach ( array( 'google_drive', 'url', 'youtube', 'local_file', 'media_library_id' ) as $supported_source_type ) {
	$supported_selection = $media_selector::select(
		array( lms_library_import_media_version( 220, array( 'source_type' => $supported_source_type ) ) )
	);
	assert_lms_library_import( 220 === $supported_selection['file']['id'], "supported source type {$supported_source_type} was not selectable" );
}
$unknown_source_selection = $media_selector::select(
	array(
		lms_library_import_media_version(
			221,
			array(
				'source_type' => 'unknown',
				'is_primary'  => 1,
			)
		),
		lms_library_import_media_version( 222, array( 'source_type' => 'local_file' ) ),
	)
);
assert_lms_library_import( 222 === $unknown_source_selection['file']['id'], 'an unknown source type displaced a supported primary' );
$invalid_identity_selection = $media_selector::select(
	array(
		lms_library_import_media_version( 0 ),
		lms_library_import_media_version( -1 ),
		lms_library_import_media_version( 223, array( 'id' => '223.0' ) ),
	)
);
assert_lms_library_import( null === $invalid_identity_selection['file'], 'selector accepted a non-positive or non-integer version ID' );

$timeline_media_selection = $media_selector::select(
	array(
		lms_library_import_media_version(
			310,
			array(
				'source_type'    => 'local_file',
				'timeline_group' => 'alternate',
			)
		),
		lms_library_import_media_version(
			301,
			array(
				'version_role'   => 'subtitle',
				'timeline_group' => 'original',
				'language_code'  => 'en',
				'is_primary'     => 1,
			)
		),
		lms_library_import_media_version(
			303,
			array(
				'version_role'   => 'subtitle',
				'source_value'   => 'same-timeline-later',
				'timeline_group' => 'alternate',
				'language_code'  => 'fr',
				'is_primary'     => 1,
			)
		),
		lms_library_import_media_version(
			302,
			array(
				'version_role'   => 'subtitle',
				'source_type'    => 'google_drive',
				'source_value'   => 'same-timeline-winner',
				'timeline_group' => 'alternate',
				'language_code'  => 'de',
				'is_primary'     => 1,
			)
		),
	)
);
assert_lms_library_import( 302 === $timeline_media_selection['subtitle']['id'], 'subtitle selection ignored the primary timeline or deterministic order' );
assert_lms_library_import( 'same-timeline-winner' === $timeline_media_selection['subtitle']['source_value'] && 'de' === $timeline_media_selection['subtitle']['language_code'], 'selected same-timeline subtitle did not supply its own Drive locator and language' );
$default_timeline_primary   = lms_library_import_media_version(
	320,
	array(
		'source_type'    => 'local_file',
		'timeline_group' => null,
	)
);
$default_timeline_subtitle  = lms_library_import_media_version(
	321,
	array(
		'version_role'   => 'subtitle',
		'timeline_group' => '',
		'language_code'  => null,
	)
);
$default_timeline_selection = $media_selector::select( array( $default_timeline_subtitle, $default_timeline_primary ) );
assert_lms_library_import( 321 === $default_timeline_selection['subtitle']['id'], 'null/empty timeline values did not default to the original timeline' );
assert_lms_library_import( null === $default_timeline_selection['subtitle']['language_code'], 'selector invented an implicit subtitle language' );

$skipped_media_selection = $media_selector::select(
	array(
		lms_library_import_media_version(
			401,
			array(
				'version_role' => 'transcript',
				'is_primary'   => 1,
			)
		),
		lms_library_import_media_version(
			402,
			array(
				'version_role' => 'translated_document',
				'is_primary'   => 1,
			)
		),
		lms_library_import_media_version(
			403,
			array(
				'readiness_status' => 'quarantined',
				'is_primary'       => 1,
			)
		),
		lms_library_import_media_version(
			405,
			array(
				'source_metadata' => '{"pdf_replacement":{"replaced_by":"5.0"}}',
				'is_primary'      => 1,
			)
		),
		lms_library_import_media_version(
			406,
			array(
				'version_role' => 'dub',
				'source_type'  => 'media_library_id',
			)
		),
	)
);
assert_lms_library_import( 406 === $skipped_media_selection['file']['id'], 'transcript, translated, quarantined, or superseded rows displaced the ready dub primary' );
$malformed_metadata_version = lms_library_import_media_version( 404, array( 'source_metadata' => '{malformed-json' ) );
$malformed_metadata_facts   = $media_selector::facts( $malformed_metadata_version, false );
assert_lms_library_import( is_array( $malformed_metadata_facts ) && 0 === $malformed_metadata_facts['superseded'], 'malformed JSON did not behave as a missing supersession marker' );
$negative_replacement       = lms_library_import_media_version(
	407,
	array(
		'source_metadata' => '{"pdf_replacement":{"replaced_by":-7}}',
		'is_primary'      => 1,
	)
);
$negative_replacement_facts = $media_selector::facts( $negative_replacement, false );
assert_lms_library_import( is_array( $negative_replacement_facts ) && 0 === $negative_replacement_facts['superseded'], 'a negative replacement ID was treated as superseding the version' );
$negative_replacement_selection = $media_selector::select( array( $negative_replacement ) );
assert_lms_library_import( 407 === $negative_replacement_selection['file']['id'], 'a negative replacement marker excluded its source version' );
$positive_replacement_selection = $media_selector::select(
	array( lms_library_import_media_version( 408, array( 'source_metadata' => '{"pdf_replacement":{"replaced_by":"5.0"}}' ) ) )
);
assert_lms_library_import( null === $positive_replacement_selection['file'], 'a castable positive replacement marker did not exclude its source version' );
$nullable_storage_facts = $media_selector::facts(
	array_merge(
		lms_library_import_media_version( 409 ),
		array(
			'source_type'  => null,
			'source_value' => null,
		)
	),
	true
);
assert_lms_library_import( is_array( $nullable_storage_facts ) && '' === $nullable_storage_facts['source_type'] && '' === $nullable_storage_facts['source_value'], 'nullable storage source fields were not normalized to empty witness values' );

final class IARF_Library_Import_Test_Request_Collection {
	public static $direct_item        = array();
	public static $direct_public_item = array();

	public static function list_for_type( string $type ): array {
		if ( 'course' !== $type ) {
			return array();
		}
		return array(
			array(
				'id'                => 10,
				'title'             => 'Ordinary course',
				'status'            => 'publish',
				'is_recommendation' => false,
				'terms'             => array(
					'type' => array(
						array(
							'term_id' => 77,
							'slug' => 'course',
							'name' => 'Course',
						),
					),
				),
			),
			(object) array(
				'id'                => 13,
				'title'             => 'Object-shaped course',
				'status'            => 'publish',
				'is_recommendation' => 0,
				'terms'             => array(
					'type' => array(
						array(
							'term_id' => 77,
							'slug' => 'course',
							'name' => 'Course',
						),
					),
				),
			),
			array(
				'id'                => 11,
				'title'             => 'Recommended course',
				'status'            => 'publish',
				'is_recommendation' => true,
				'terms'             => array(
					'type' => array(
						array(
							'term_id' => 77,
							'slug' => 'course',
							'name' => 'Course',
						),
					),
				),
			),
			array(
				'id'         => 12,
				'title'      => 'Private course',
				'type_slug'  => 'course',
				'status'     => 'publish',
				'visibility' => 'private',
			),
			array(
				'id'        => 14,
				'title'     => '   ',
				'type_slug' => 'course',
				'status'    => 'publish',
			),
			array(
				'id'        => 15,
				'title'     => 'Already mapped course',
				'type_slug' => 'course',
				'status'    => 'publish',
			),
		);
	}
}

final class WP_REST_Request extends IARF_Library_Import_Test_Request {}

/** Add fields introduced after older REST fixture responses were recorded.
 *
 * Existing fixture values, including intentional privacy settings and malformed
 * values, remain authoritative. Root publication is supplied by the producer's
 * exact public-list overlay; child nodes need their own explicit status snapshot.
 *
 * @param mixed $item    Item-shaped fixture payload.
 * @param bool  $is_root Whether this is the fetched root item.
 * @return mixed Security-enriched item payload.
 */
function lms_library_import_test_security_payload( $item, bool $is_root = true ) {
	if ( is_object( $item ) ) {
		$item = (array) $item;
	}
	if ( ! is_array( $item ) ) {
		return $item;
	}

	$defaults = array(
		'visibility'        => 'public',
		'access_level'      => 'public',
		'is_unlisted'       => 0,
		'is_recommendation' => 0,
	);
	if ( ! $is_root ) {
		$defaults['status'] = 'publish';
	}
	foreach ( $defaults as $field => $value ) {
		if ( ! array_key_exists( $field, $item ) ) {
			$item[ $field ] = $value;
		}
	}

	foreach ( array( 'structure', 'auxiliary' ) as $collection ) {
		if ( ! isset( $item[ $collection ] ) || ! is_array( $item[ $collection ] ) ) {
			continue;
		}
		$item[ $collection ] = array_map(
			static fn( $child ) => lms_library_import_test_security_payload( $child, false ),
			$item[ $collection ]
		);
	}
	return $item;
}

function rest_do_request( IARF_Library_Import_Test_Request $request ) {
	$GLOBALS['library_import_requests'][] = array(
		'route'   => $request->route,
		'include' => $request->get_param( 'include' ),
		'status'  => $request->get_param( 'status' ),
		'user_id' => get_current_user_id(),
		'type'    => $request->get_param( 'type' ),
		'search'  => $request->get_param( 'search' ),
		'page'    => $request->get_param( 'page' ),
		'per_page' => $request->get_param( 'per_page' ),
	);
	if ( false !== strpos( $request->route, '/items/' ) ) {
		$item = IARF_Library_Import_Test_Request_Collection::$direct_item;
		if ( ! empty( $GLOBALS['library_import_security_enrichment'] ) ) {
			$item = (object) lms_library_import_test_security_payload( $item );
		}
		return new IARF_Library_Import_Test_Response( $item );
	}

	if ( null !== $request->get_param( 'include' ) ) {
		$item = IARF_Library_Import_Test_Request_Collection::$direct_public_item;
		if ( ! empty( $GLOBALS['library_import_security_enrichment'] ) ) {
			$item = lms_library_import_test_security_payload( $item );
		}
		return new IARF_Library_Import_Test_Response( empty( $item ) ? array() : array( $item ) );
	}

	if ( ! empty( $GLOBALS['library_import_list_error'] ) ) {
		return new IARF_Library_Import_Test_Response( array(), true );
	}
	$type = (string) $request->get_param( 'type' );
	if ( isset( $GLOBALS['library_import_list_pages'][ $type ] ) ) {
		$page = (int) ( $request->get_param( 'page' ) ?? 1 );
		return new IARF_Library_Import_Test_Response( $GLOBALS['library_import_list_pages'][ $type ][ $page - 1 ] ?? array() );
	}
	$items = IARF_Library_Import_Test_Request_Collection::list_for_type( $type );
	$term  = $request->get_param( 'search' );
	if ( is_string( $term ) && '' !== $term ) {
		$items = array_values( array_filter( $items, static fn( $item ) => false !== stripos( (string) ( is_object( $item ) ? ( $item->title ?? '' ) : ( $item['title'] ?? '' ) ), $term ) ) );
	}
	if ( ! empty( $GLOBALS['library_import_security_enrichment'] ) ) {
		$items = array_map( static fn( $item ) => lms_library_import_test_security_payload( $item ), $items );
	}
	return new IARF_Library_Import_Test_Response(
		$items
	);
}

$policy   = new IARF_LMS_Library_Import_Eligibility();
$ordinary = $policy->assess(
	(object) array(
		'id'                => '21',
		'title'             => 'Object course',
		'type_slug'         => 'course',
		'status'            => 'publish',
		'is_recommendation' => '0',
	),
	array()
);
assert_lms_library_import( ! empty( $ordinary['eligible'] ), 'object-shaped ordinary item was rejected' );
assert_lms_library_import( is_array( $ordinary['item'] ), 'object item was not normalized for the importer' );

foreach ( array(
	array(
		'id'                => 22,
		'title'             => 'Recommendation',
		'type_slug'         => 'course',
		'status'            => 'publish',
		'is_recommendation' => true,
		'reason'            => 'recommendation',
	),
	array(
		'id'        => 23,
		'title'     => 'Draft',
		'type_slug' => 'course',
		'status'    => 'draft',
		'reason'    => 'not_published',
	),
	array(
		'id'         => 24,
		'title'      => 'Private',
		'type_slug'  => 'course',
		'status'     => 'publish',
		'visibility' => 'private',
		'reason'     => 'not_public',
	),
	array(
		'id'        => 25,
		'title'     => '',
		'type_slug' => 'course',
		'status'    => 'publish',
		'reason'    => 'missing_title',
	),
	array(
		'id'        => 26,
		'title'     => 'Unsupported',
		'type_slug' => 'book',
		'status'    => 'publish',
		'reason'    => 'unsupported_type',
	),
) as $invalid ) {
	$decision = $policy->assess( $invalid, array() );
	assert_lms_library_import( empty( $decision['eligible'] ), "{$invalid['reason']} item was accepted" );
	assert_lms_library_import( $decision['reason'] === $invalid['reason'], "{$invalid['reason']} item returned the wrong reason" );
	assert_lms_library_import( 400 === $decision['status'], "{$invalid['reason']} item returned the wrong status" );
}

$mapped = $policy->assess(
	array(
		'id'        => 15,
		'title'     => 'Mapped',
		'type_slug' => 'course',
		'status'    => 'publish',
	),
	array( 15 )
);
assert_lms_library_import( empty( $mapped['eligible'] ) && 'already_imported' === $mapped['reason'], 'mapped item was accepted' );
assert_lms_library_import( 409 === $mapped['status'], 'mapped item did not return conflict status' );
$invalid_mapping_rows = $policy->assess(
	array(
		'id'        => 1,
		'title'     => 'Eligible one',
		'type_slug' => 'course',
		'status'    => 'publish',
	),
	array( 0, null )
);
assert_lms_library_import( ! empty( $invalid_mapping_rows['eligible'] ), 'numeric mapping-list indexes were mistaken for mapped Library IDs' );
$mapped_error = $policy->to_error( $mapped );
assert_lms_library_import( is_wp_error( $mapped_error ), 'mapped item did not produce a WP_Error' );
assert_lms_library_import( 'library_item_not_importable' === $mapped_error->get_error_code(), 'mapped error code is unstable' );
assert_lms_library_import( 409 === ( $mapped_error->get_error_data()['status'] ?? 0 ), 'mapped error status is not machine-readable' );

$wpdb          = new IARF_Library_Import_Test_DB();
$wpdb->seed_library_item( 10 );
$wpdb->seed_library_item( 13 );
$sync          = new IARF_LMS_Library_Sync_Service();
$candidates    = $sync->get_importable_courses( 7 )['items'];
$candidate_ids = array_column( $candidates, 'id' );
sort( $candidate_ids );
assert_lms_library_import( array( 10, 13 ) === $candidate_ids, 'candidate discovery exposed an ineligible or mapped item' );
assert_lms_library_import( count( array_filter( $GLOBALS['library_import_requests'], static fn( $row ) => null === $row['include'] && 0 !== $row['user_id'] ) ) === 0, 'candidate discovery inherited the manager instead of evaluating the public catalogue' );
assert_lms_library_import( get_current_user_id() === 7, 'candidate discovery did not restore the manager principal' );

// Only items this user may import are listed, and the list is searched and paged by the Library's own parameters.
$GLOBALS['library_import_edit_controls'][13] = array( 'result' => false );
$editable_only = array_column( $sync->get_importable_courses( 7 )['items'], 'id' );
unset( $GLOBALS['library_import_edit_controls'][13] );
assert_lms_library_import( array( 10 ) === $editable_only, 'candidate discovery offered an item this user may not import' );

$first_page  = $sync->get_importable_courses( 7, '', 1, 1 );
$second_page = $sync->get_importable_courses( 7, '', 2, 1 );
assert_lms_library_import(
	2 === $first_page['total'] && $candidates[0]['id'] === $first_page['items'][0]['id'] && $candidates[1]['id'] === $second_page['items'][0]['id'],
	'candidate pages did not follow the ordered list'
);

$before_search = count( $GLOBALS['library_import_requests'] );
$searched      = $sync->get_importable_courses( 7, '  ' . $candidates[1]['title'] . '  ', 1, 20 );
$search_calls  = array_slice( $GLOBALS['library_import_requests'], $before_search );
assert_lms_library_import(
	array( $candidates[1]['id'] ) === array_column( $searched['items'], 'id' ) && 1 === $searched['total'],
	'candidate search did not narrow the list to the matching Library item'
);
assert_lms_library_import(
	array() !== $search_calls && array_unique( array_column( $search_calls, 'search' ) ) === array( $candidates[1]['title'] ) && array_unique( array_column( $search_calls, 'per_page' ) ) === array( 100 ),
	'candidate search did not pass the trimmed term and the Library page size'
);

// A course that is not on the first Library page is found on the next page.
$page_items = array();
for ( $number = 1100; $number <= 1200; $number++ ) {
	$page_items[]                                  = array(
		'id'            => $number,
		'title'         => 'Paged course ' . $number,
		'type_slug'     => 'course',
		'status'        => 'publish',
		'visibility'    => 'public',
		'access_level'  => 'default',
		'date_created'  => '2026-01-01',
	);
	$wpdb->seed_library_item( $number );
}
$GLOBALS['library_import_list_pages']['course'] = array( array_slice( $page_items, 0, 100 ), array_slice( $page_items, 100 ) );
$third_page = $sync->get_importable_courses( 7, '', 3, 50 );
unset( $GLOBALS['library_import_list_pages']['course'] );
assert_lms_library_import(
	1200 === ( $third_page['items'][0]['id'] ?? 0 ) && 101 <= $third_page['total'],
	'candidate discovery did not read the second Library page of a type'
);

// A failed Library read is reported, not shown as an empty list.
$GLOBALS['library_import_list_error'] = true;
$unavailable = $sync->get_importable_courses( 7 );
unset( $GLOBALS['library_import_list_error'] );
assert_lms_library_import(
	is_wp_error( $unavailable ) && 'library_candidates_unavailable' === $unavailable->get_error_code() && 503 === ( $unavailable->get_error_data()['status'] ?? 0 ),
	'a failed Library read was reported as an empty candidate list'
);
// Candidate lookups happen before any import transaction, so their reads do not belong to the import's audit.
$wpdb->admission_reads = array();
$GLOBALS['library_import_edit_calls'] = array();
$wpdb->queries = array();

IARF_Library_Import_Test_Request_Collection::$direct_item        = (object) array(
	'id'                => 31,
	'title'             => 'Recommended direct import',
	'is_recommendation' => true,
	'visibility'        => 'public',
	'structure'         => array(),
	'auxiliary'         => array(),
	'terms'             => array(
		'type' => array(
			array(
				'term_id' => 77,
				'slug' => 'course',
				'name' => 'Course',
			),
		),
	),
);
IARF_Library_Import_Test_Request_Collection::$direct_public_item = array(
	'id'                => 31,
	'title'             => 'Recommended direct import',
	'status'            => 'publish',
	'is_recommendation' => true,
	'visibility'        => 'public',
	'terms'             => array(
		'type' => array(
			array(
				'term_id' => 77,
				'slug' => 'course',
				'name' => 'Course',
			),
		),
	),
);
$course_service = new IARF_Course_Service();
$direct_result  = $course_service->import_from_library( 31, 7 );
assert_lms_library_import( is_wp_error( $direct_result ), 'direct recommendation import was accepted' );
assert_lms_library_import( 'library_item_not_importable' === $direct_result->get_error_code(), 'direct rejection code is unstable' );
assert_lms_library_import( 'recommendation' === ( $direct_result->get_error_data()['reason'] ?? '' ), 'direct rejection reason is not machine-readable' );
assert_lms_library_import( 0 === $wpdb->insert_calls, 'direct validation failure performed an LMS write' );
assert_lms_library_import( get_current_user_id() === 7, 'direct public proof did not restore the importing manager' );
$recommendation_public_reads = array_values( array_filter( $GLOBALS['library_import_requests'], static fn( $row ) => array( 31 ) === $row['include'] ) );
assert_lms_library_import( count( $recommendation_public_reads ) === 1 && 0 === $recommendation_public_reads[0]['user_id'], 'direct eligibility was not proved through an anonymous public-list read' );

// Current Free Library edit responses expose neither type_slug nor status.
// Publication comes from the exact include+status public-list lookup; type is
// normalized from terms.type.  An ordinary item must reach the LMS write path.
$GLOBALS['library_import_requests'] = array();
$wpdb->insert_calls                 = 0;
$wpdb->insert_id                    = 0;
$wpdb->inserted_rows                = array();
$wpdb->seed_library_item(
	32,
	lms_library_import_fixture_storage_metadata(
		array(
			'title'       => 'Current-shape ordinary course',
			'description' => 'A course that should import.',
		)
	)
);
Free_Library_Transaction_State::reset( array( false, true, false ) );
IARF_LMS_Contributor_Service::reset();
Free_Library_Policy_Service::reset();
$GLOBALS['library_import_edit_controls']                         = array();
$GLOBALS['library_import_edit_calls']                            = array();
IARF_Library_Import_Test_Request_Collection::$direct_item        = (object) array(
	'id'                => 32,
	'parent_id'         => 0,
	'title'             => 'Current-shape ordinary course',
	'description'       => 'A course that should import.',
	'is_recommendation' => 0,
	'is_unlisted'       => 0,
	'visibility'        => 'public',
	'access_level'      => 'public',
	'terms'             => array(
		'type' => array(
			array(
				'term_id' => 77,
				'slug' => 'course',
				'name' => 'Course',
			),
		),
	),
	'authors'           => array(),
	'structure'         => array(),
	'auxiliary'         => array(),
	'versions'          => array(),
	'extra_data'        => array(),
);
IARF_Library_Import_Test_Request_Collection::$direct_public_item = array(
	'id'                => 32,
	'title'             => 'Current-shape ordinary course',
	'status'            => 'publish',
	'is_recommendation' => false,
	'is_unlisted'       => false,
	'visibility'        => 'public',
	'access_level'      => 'public',
	'terms'             => array(
		'type' => array(
			array(
				'term_id' => 77,
				'slug' => 'course',
				'name' => 'Course',
			),
		),
	),
);
$imported_id = $course_service->import_from_library( 32, 7 );
assert_lms_library_import( lms_library_import_imported( $imported_id ), 'ordinary current-shape direct import did not reach a successful LMS insert' );
lms_library_import_assert_admission_precedes_write( $wpdb, 'ordinary current-shape direct import' );
assert_lms_library_import( 1 === $wpdb->insert_calls, 'ordinary current-shape import did not create exactly one empty-structure course' );
assert_lms_library_import( 'self-paced' === ( $wpdb->inserted_rows[0]['data']['type'] ?? '' ), 'normalized current Library type was not usable by the importer' );
assert_lms_library_import( 32 === ( $wpdb->inserted_rows[0]['data']['library_item_id'] ?? 0 ), 'imported course lost its canonical Library ID' );
lms_library_import_assert_edit_calls( $wpdb, array( 32 ), 7, 'ordinary current-shape direct import' );
lms_library_import_assert_policy_call( $wpdb, 32, 'ordinary current-shape direct import' );
$public_proof_reads = array_values( array_filter( $GLOBALS['library_import_requests'], static fn( $row ) => array( 32 ) === $row['include'] ) );
assert_lms_library_import( count( $public_proof_reads ) === 1 && 'publish' === $public_proof_reads[0]['status'] && 0 === $public_proof_reads[0]['user_id'], 'ordinary direct import lacked an anonymous exact published-list proof' );
assert_lms_library_import( get_current_user_id() === 7, 'successful direct import did not restore the importing manager' );

/** Build the nested Library course fixture used by the atomic import cases.
 *
 * @return array<string, mixed> Library-shaped course, hierarchy, and attachment data.
 */
function lms_library_import_atomic_item(): array {
	return array(
		'id'                => 32,
		'parent_id'         => 0,
		'title'             => 'Atomic import course',
		'description'       => 'A course with nested material.',
		'is_recommendation' => 0,
		'is_unlisted'       => 0,
		'visibility'        => 'public',
		'access_level'      => 'public',
		'terms'             => array(
			'type' => array(
				array(
					'term_id' => 77,
					'slug' => 'course',
					'name' => 'Course',
				),
			),
		),
		'authors'           => array(
			array(
				'id'           => 201,
				'role'         => 'instructor',
				'display_name' => 'Course author',
			),
		),
		'structure'         => array(
			array(
				'id'        => 33,
				'title'     => 'Session one',
				'authors'   => array(
					array(
						'id'           => 202,
						'role'         => 'instructor',
						'display_name' => 'Session author',
					),
				),
				'structure' => array(
					array(
						'id'        => 34,
						'title'     => 'Occurrence one',
						'authors'   => array(
							array(
								'id'           => 203,
								'role'         => 'instructor',
								'display_name' => 'Occurrence author',
							),
						),
						'auxiliary' => array(
							array(
								'id'          => 44,
								'title'       => 'Occurrence material',
								'description' => '',
								'versions'    => array(),
							),
						),
					),
				),
				'auxiliary' => array(
					array(
						'id'          => 43,
						'title'       => 'Session material',
						'description' => '',
						'versions'    => array(),
					),
				),
			),
		),
		'auxiliary'         => array(
			array(
				'id'          => 42,
				'title'       => 'Course material',
				'description' => '',
				'versions'    => array(),
			),
		),
		'versions'          => array(),
		'extra_data'        => array(),
	);
}

/** Convert one importer snapshot into independent fake raw storage columns.
 *
 * The import response has unslashed title and description values, while the
 * locked item row retains the database's slash transform. Optional raw values
 * are materialized as empty strings when the snapshot omits them, matching the
 * importer's read projection.
 *
 * @param array<string, mixed> $node Importer item snapshot.
 * @return array<string, mixed> Raw item metadata columns for the fake row.
 */
function lms_library_import_fixture_storage_metadata( array $node ): array {
	$metadata = array();
	foreach ( array( 'title', 'description', 'date_display', 'thumbnail_path' ) as $field ) {
		$value = array_key_exists( $field, $node ) ? $node[ $field ] : '';
		if ( is_string( $value ) && in_array( $field, array( 'title', 'description' ), true ) ) {
			$value = addslashes( $value );
		}
		$metadata[ $field ] = $value;
	}
	$metadata['language_code'] = $node['language_code'] ?? '';
	$metadata['youtube_id']    = array_key_exists( 'youtube_id', $node ) ? $node['youtube_id'] : null;

	$extra_data = array_key_exists( 'extra_data', $node ) ? $node['extra_data'] : array();
	if ( is_array( $extra_data ) ) {
		$encoded                = wp_json_encode( $extra_data, JSON_UNESCAPED_SLASHES );
		$metadata['extra_data'] = is_string( $encoded ) ? $encoded : '{}';
	} elseif ( is_string( $extra_data ) || null === $extra_data ) {
		$metadata['extra_data'] = $extra_data;
	} else {
		$metadata['extra_data'] = '{}';
	}

	return $metadata;
}

/** Convert one import version snapshot into the current storage witness columns.
 *
 * @param int                  $item_id Library item ID.
 * @param array<string, mixed> $version Import version snapshot.
 * @return array<string, mixed> Native version storage columns for the fake row.
 */
function lms_library_import_fixture_storage_version( int $item_id, array $version ): array {
	$row    = array(
		'id'                  => (int) ( $version['id'] ?? 0 ),
		'item_id'             => $item_id,
		'version_role'        => 'main',
		'readiness_status'    => 'ready',
		'source_type'         => null,
		'source_value'        => null,
		'original_filename'   => null,
		'is_encrypted'        => 0,
		'language_code'       => null,
		'is_primary'          => 0,
		'timeline_group'      => 'original',
		'source_metadata'     => null,
		'provider_managed'    => 0,
		'source_hash'         => null,
		'playback_compatible' => 0,
	);
	$fields = array(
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
	foreach ( $fields as $field ) {
		if ( array_key_exists( $field, $version ) ) {
			$value = $version[ $field ];
			if ( 'source_metadata' === $field && is_array( $value ) ) {
				$encoded = wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
				$value   = is_string( $encoded ) ? $encoded : null;
			}
			$row[ $field ] = $value;
		}
	}
	return $row;
}

/** Seed the exact Library item/version graph represented by one import payload.
 *
 * Admission and atomicity cases share this deterministic fake row seed. Cases
 * that need storage drift mutate the independent row after this snapshot is
 * seeded and before the importer runs.
 *
 * @param IARF_Library_Import_Test_DB $database Fixture database.
 * @param array<string, mixed>        $root     Import payload root.
 * @return void
 */
function lms_library_import_seed_item_graph( IARF_Library_Import_Test_DB $database, array $root ): void {
	foreach ( (array) ( $root['terms']['type'] ?? array() ) as $term ) {
		$term = (array) $term;
		$term_id = (int) ( $term['term_id'] ?? 0 );
		if ( $term_id > 0 ) {
			$database->library_term_rows[ $term_id ] = array( 'term_id' => $term_id, 'taxonomy' => 'type', 'slug' => $term['slug'] ?? null );
			$database->library_type_relationships[] = array( 'item_id' => (int) $root['id'], 'term_id' => $term_id );
		}
	}
	$seed_credits = static function ( array $node ) use ( &$seed_credits, $database ): void {
		$item_id = (int) ( $node['id'] ?? 0 );
		$already_seeded = count( array_filter( $database->library_credit_rows, static fn( $row ): bool => (int) $row['item_id'] === $item_id ) ) > 0;
		foreach ( (array) ( $node['authors'] ?? array() ) as $index => $author ) {
			$author = (array) $author;
			$author_id = (int) ( $author['id'] ?? $author['author_id'] ?? 0 );
			if ( $author_id < 1 || $already_seeded ) {
				continue;
			}
			$database->library_author_rows[ $author_id ] = array(
				'id'              => $author_id,
				'name'            => 'Fixture author ' . $author_id,
				'author_type'     => 'custom',
				'entity_type'     => 'person',
				'network_user_id' => null,
				'slug'            => 'fixture-credit',
				'bio'             => '',
				'override_bio'    => null,
				'photo_path'      => null,
				'override_photo'  => null,
			);
			$database->library_credit_rows[] = array( 'id' => count( $database->library_credit_rows ) + 1, 'item_id' => $item_id, 'author_id' => $author_id, 'author_role' => $author['role'] ?? 'instructor', 'display_name' => $author['display_name'] ?? '', 'sort_order' => is_int( $index ) ? $index : 0 );
		}
		foreach ( (array) ( $node['structure'] ?? array() ) as $child ) {
			if ( is_array( $child ) ) {
				$seed_credits( $child );
			}
		}
	};
	$seed_credits( $root );
	$security_fields = array_flip(
		array(
			'status',
			'visibility',
			'access_level',
			'is_unlisted',
			'is_recommendation',
		)
	);
	$visit           = static function ( $nodes ) use ( &$visit, $database, $security_fields ): void {
		foreach ( (array) $nodes as $node ) {
			$node    = (array) $node;
			$item_id = (int) ( $node['id'] ?? 0 );
			if ( $item_id > 0 ) {
				if ( ! array_key_exists( $item_id, $database->library_item_rows ) ) {
					$database->seed_library_item(
						$item_id,
						array_merge(
							array_intersect_key( $node, $security_fields ),
							lms_library_import_fixture_storage_metadata( $node )
						)
					);
				}
				foreach ( (array) ( $node['versions'] ?? array() ) as $version ) {
					$version    = (array) $version;
					$version_id = (int) ( $version['id'] ?? 0 );
					if ( $version_id > 0 ) {
						$database->seed_library_version(
							$version_id,
							lms_library_import_fixture_storage_version( $item_id, $version )
						);
					}
				}
			}
			$visit( $node['structure'] ?? array() );
			$visit( $node['auxiliary'] ?? array() );
		}
	};
	$database->seed_library_item(
		(int) ( $root['id'] ?? 0 ),
		array_merge(
			array_intersect_key( $root, $security_fields ),
			lms_library_import_fixture_storage_metadata( $root )
		)
	);
	foreach ( (array) ( $root['versions'] ?? array() ) as $version ) {
		$version    = (array) $version;
		$version_id = (int) ( $version['id'] ?? 0 );
		if ( $version_id > 0 ) {
			$database->seed_library_version(
				$version_id,
				lms_library_import_fixture_storage_version( (int) $root['id'], $version )
			);
		}
	}
	$visit( $root['structure'] ?? array() );
	$visit( $root['auxiliary'] ?? array() );
}

/** Build one importable auxiliary Library item with independent version pins.
 *
 * @param int $item_id           Library item ID.
 * @param int $file_version_id   Selected file version ID.
 * @param int $subtitle_version_id Unselected subtitle version ID.
 * @return array<string, mixed>
 */
function lms_library_import_admission_auxiliary( int $item_id, int $file_version_id, int $subtitle_version_id ): array {
	return array(
		'id'          => $item_id,
		'title'       => "Auxiliary {$item_id}",
		'description' => '',
		'versions'    => array(
			array(
				'id'                => $file_version_id,
				'version_role'      => 'main',
				'source_type'       => 'google_drive',
				'source_value'      => "file-{$file_version_id}",
				'original_filename' => "file-{$file_version_id}.mp4",
			),
			array(
				'id'                => $subtitle_version_id,
				'version_role'      => 'subtitle',
				'source_type'       => 'google_drive',
				'source_value'      => "subtitle-{$subtitle_version_id}",
				'language_code'     => 'en',
				'original_filename' => "subtitle-{$subtitle_version_id}.vtt",
			),
		),
	);
}

/** Build a mixed course/session/occurrence/auxiliary import graph for admission tests.
 *
 * @return array<string, mixed> Importable Library course fixture.
 */
function lms_library_import_admission_item(): array {
	$root_auxiliary = lms_library_import_admission_auxiliary( 10, 1001, 1002 );
	return array(
		'id'                => 80,
		'parent_id'         => 0,
		'title'             => 'Admission course',
		'description'       => 'A nested course used to verify Library admission.',
		'is_recommendation' => 0,
		'is_unlisted'       => 0,
		'visibility'        => 'public',
		'access_level'      => 'public',
		'terms'             => array(
			'type' => array(
				array(
					'term_id' => 77,
					'slug' => 'course',
					'name' => 'Course',
				),
			),
		),
		'authors'           => array(),
		'structure'         => array(
			array(
				'id'          => 60,
				'title'       => 'Admission session',
				'description' => '',
				'authors'     => array(),
				'versions'    => array(
					array(
						'id'                  => 6001,
						'version_role'        => 'main',
						'source_type'         => 'google_drive',
						'source_value'        => 'session-file',
						'original_filename'   => 'session.mp4',
						'playback_compatible' => true,
					),
					array(
						'id'                  => 6002,
						'version_role'        => 'subtitle',
						'source_type'         => 'google_drive',
						'source_value'        => 'session-subtitle',
						'playback_compatible' => true,
						'language_code'       => 'en',
						'original_filename'   => 'session.vtt',
					),
				),
				'structure'   => array(
					array(
						'id'          => 40,
						'title'       => 'Admission occurrence',
						'description' => '',
						'authors'     => array(),
						'versions'    => array(
							array(
								'id'                  => 4001,
								'version_role'        => 'main',
								'source_type'         => 'google_drive',
								'source_value'        => 'occurrence-file',
								'original_filename'   => 'occurrence.mp4',
								'playback_compatible' => true,
							),
							array(
								'id'                  => 4002,
								'version_role'        => 'subtitle',
								'source_type'         => 'google_drive',
								'source_value'        => 'occurrence-subtitle',
								'playback_compatible' => true,
								'language_code'       => 'en',
								'original_filename'   => 'occurrence.vtt',
							),
						),
						'auxiliary'   => array(
							lms_library_import_admission_auxiliary( 14, 1401, 1402 ),
						),
					),
				),
				'auxiliary'   => array(
					lms_library_import_admission_auxiliary( 20, 2001, 2002 ),
				),
			),
		),
		'auxiliary'         => array( $root_auxiliary, $root_auxiliary ),
		'versions'          => array(
			array(
				'id'           => 8080,
				'version_role' => 'main',
				'source_type'  => 'google_drive',
				'source_value' => 'unused-root-file',
			),
			array(
				'id'           => 8081,
				'version_role' => 'subtitle',
				'source_type'  => 'google_drive',
				'source_value' => 'unused-root-subtitle',
			),
		),
		'extra_data'        => array(),
	);
}

/** Run one import with explicitly seeded independent Library admission rows.
 *
 * @param array<string, mixed>                $item               Current manager-only Library payload.
 * @param array<string, array<string, mixed>> $admission_controls Controlled Library read outcomes.
 * @param array<string, mixed>                $engine_overrides   Table engine outcomes keyed by table suffix.
 * @param bool                                $initial_suppression Initial wpdb error-suppression setting.
 * @param callable|null                       $before_import      Optional fixture adjustment after seeding.
 * @param int                                 $importing_user_id  Explicit principal passed to the importer.
 * @param int|null                            $ambient_user_id    Ambient fixture principal before import.
 * @return array{0: mixed, 1: IARF_Library_Import_Test_DB} Import result and fake database instance.
 */
function lms_library_import_run_admission_case(
	array $item,
	array $admission_controls = array(),
	array $engine_overrides = array(),
	bool $initial_suppression = false,
	?callable $before_import = null,
	int $importing_user_id = 7,
	?int $ambient_user_id = null
): array {
	global $course_service;
	$database = $GLOBALS['wpdb'];
	$database->reset_fixture_state();
	$GLOBALS['library_import_requests']            = array();
	$GLOBALS['library_import_current_user_id']     = $ambient_user_id ?? 7;
	$GLOBALS['library_import_security_enrichment'] = true;
	$GLOBALS['library_import_edit_controls']       = array();
	$GLOBALS['library_import_edit_calls']          = array();
	$database->mapped_ids                          = array();
	$database->admission_controls                  = $admission_controls;
	$database->library_table_engines               = array_merge( $database->library_table_engines, $engine_overrides );
	$database->errors_suppressed                   = $initial_suppression;
	Free_Library_Policy_Service::reset();
	IARF_Library_Import_Test_Request_Collection::$direct_item        = (object) $item;
	IARF_Library_Import_Test_Request_Collection::$direct_public_item = array(
		'id'                => (int) ( $item['id'] ?? 0 ),
		'title'             => (string) ( $item['title'] ?? '' ),
		'status'            => 'publish',
		'type_slug'         => $item['type_slug'] ?? 'course',
		'is_recommendation' => false,
		'is_unlisted'       => false,
		'visibility'        => 'public',
		'access_level'      => 'public',
		'terms'             => $item['terms'] ?? array(),
	);
	Free_Library_Transaction_State::reset( array( false, true, false ) );
	IARF_LMS_Contributor_Service::reset();
	lms_library_import_seed_item_graph( $database, $item );
	if ( null !== $before_import ) {
		$before_import( $database );
	}
	$result = $course_service->import_from_library( (int) ( $item['id'] ?? 0 ), $importing_user_id );
	return array( $result, $database );
}

/**
 * Run one isolated import with scripted transaction, insert, and helper outcomes.
 *
 * @param array<int, bool|null>               $probe_states       Probe results in call order.
 * @param array<int, array<string, mixed>>    $insert_controls    Insert results keyed by insert call number.
 * @param array<string, array<string, mixed>> $query_controls    Transaction results keyed by exact SQL statement.
 * @param bool                                $initial_suppression Initial fake database suppression state.
 * @param bool|WP_Error                       $course_result      Course contributor helper result.
 * @param array<int, bool|WP_Error>           $syllabus_results   Syllabus helper results keyed by call number.
 * @param callable|null                       $before_import     Optional callback to seed the fake database.
 * @return array{0: mixed, 1: IARF_Library_Import_Test_DB} Import result and fake database instance.
 */
function lms_library_import_run_atomic_case(
	array $probe_states = array( false, true, false ),
	array $insert_controls = array(),
	array $query_controls = array(),
	bool $initial_suppression = false,
	$course_result = true,
	array $syllabus_results = array(),
	?callable $before_import = null
): array {
	global $course_service;
	$database = $GLOBALS['wpdb'];
	$database->reset_fixture_state();
	$GLOBALS['library_import_atomic_cases']                   = ( $GLOBALS['library_import_atomic_cases'] ?? 0 ) + 1;
	$GLOBALS['library_import_requests']                       = array();
	$GLOBALS['library_import_current_user_id']                = 7;
	$GLOBALS['library_import_security_enrichment']            = true;
	$GLOBALS['library_import_edit_controls']                  = array();
	$GLOBALS['library_import_edit_calls']                     = array();
	$database->mapped_ids                                     = array();
	$database->insert_controls                                = $insert_controls;
	$database->query_controls                                 = $query_controls;
	$database->errors_suppressed                              = $initial_suppression;
	IARF_Library_Import_Test_Request_Collection::$direct_item = (object) lms_library_import_atomic_item();
	IARF_Library_Import_Test_Request_Collection::$direct_public_item = array(
		'id'                => 32,
		'title'             => 'Atomic import course',
		'status'            => 'publish',
		'is_recommendation' => false,
		'is_unlisted'       => false,
		'visibility'        => 'public',
		'access_level'      => 'public',
		'terms'             => array(
			'type' => array(
				array(
					'term_id' => 77,
					'slug' => 'course',
					'name' => 'Course',
				),
			),
		),
	);
	lms_library_import_seed_item_graph( $database, (array) IARF_Library_Import_Test_Request_Collection::$direct_item );
	Free_Library_Transaction_State::reset( array_merge( $probe_states, array( false ) ) );
	IARF_LMS_Contributor_Service::reset();
	Free_Library_Policy_Service::reset();
	IARF_LMS_Contributor_Service::$course_result    = $course_result;
	IARF_LMS_Contributor_Service::$syllabus_results = $syllabus_results;
	if ( null !== $before_import ) {
		$before_import( $database );
	}
	$result = $course_service->import_from_library( 32, 7 );
	return array( $result, $database );
}

/**
 * Assert that a fixture case returns its exact finite WP_Error code.
 *
 * @param mixed  $result        Result to inspect.
 * @param string $expected_code Expected error code.
 * @param string $case_name     Case name for failure output.
 */
function lms_library_import_assert_error( $result, string $expected_code, string $case_name ): void {
	assert_lms_library_import( is_wp_error( $result ), "{$case_name} did not return a finite WP_Error" );
	assert_lms_library_import( $expected_code === $result->get_error_code(), "{$case_name} returned {$result->get_error_code()} instead of {$expected_code}" );
}

/**
 * Check the finite error, owned controls, and row restoration for a failed import.
 *
 * @param mixed                       $result               Import result to inspect.
 * @param IARF_Library_Import_Test_DB $database             Fake database state after the case.
 * @param string                      $case_name            Case name for failure output.
 * @param string                      $expected_error_code  Expected finite error code.
 * @param bool                        $commit_attempted     Whether the case reached COMMIT.
 * @return void
 */
function lms_library_import_assert_owned_rollback( $result, IARF_Library_Import_Test_DB $database, string $case_name, string $expected_error_code, bool $commit_attempted = false ): void {
	$expected_queries = $commit_attempted
		? array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE' )
		: array( 'START TRANSACTION', 'ROLLBACK AND NO CHAIN NO RELEASE' );
	lms_library_import_assert_error( $result, $expected_error_code, $case_name );
	assert_lms_library_import( $expected_queries === $database->transaction_queries, "{$case_name} did not use the expected no-chain transaction controls" );
	assert_lms_library_import( ! $database->in_transaction, "{$case_name} left its successful rollback transaction open" );
	assert_lms_library_import( array() === $database->rows && array() === $database->committed_rows, "{$case_name} did not restore pre-import rows" );
}

/**
 * A successful import answers with its course ID and the list of skipped items.
 *
 * @param mixed $result Value returned by the import.
 * @return bool
 */
function lms_library_import_imported( $result ): bool {
	return is_array( $result ) && is_int( $result['id'] ?? null ) && $result['id'] > 0;
}

/**
 * Check the committed nested import and its restored fixture settings.
 *
 * @param mixed                       $result      Import result to inspect.
 * @param IARF_Library_Import_Test_DB $database    Fake database state after the case.
 * @param bool                        $suppression Initial fake database suppression state.
 * @param string                      $case_name   Case name for failure output.
 * @param int                         $media_count Expected canonical track/source pairs.
 * @param int                         $target_count Expected explicit draft target rows.
 * @return void
 */
function lms_library_import_assert_success( $result, IARF_Library_Import_Test_DB $database, bool $suppression, string $case_name, int $media_count = 0, int $target_count = 0 ): void {
	assert_lms_library_import( lms_library_import_imported( $result ), "{$case_name} did not return the imported course ID" );
	lms_library_import_assert_admission_precedes_write( $database, $case_name );
	lms_library_import_assert_transaction_admission_reads( $database, $case_name );
	assert_lms_library_import( array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE' ) === $database->transaction_queries, "{$case_name} did not use exactly one checked no-chain transaction" );
	assert_lms_library_import( count( $database->rows ) === 6 + 2 * $media_count + $target_count && $database->rows === $database->committed_rows, "{$case_name} did not persist the root, hierarchy, and three attachment levels together" );
	assert_lms_library_import( ! $database->in_transaction, "{$case_name} left its transaction open" );
	assert_lms_library_import( $suppression === $database->errors_suppressed, "{$case_name} did not restore the initial error-suppression state" );
	assert_lms_library_import( '' === $database->last_error, "{$case_name} left a database diagnostic behind" );

	$course     = lms_library_import_rows_for_table( $database, 'courses' )[0];
	$syllabus   = lms_library_import_rows_for_table( $database, 'syllabus' );
	$session    = array_values( array_filter( $syllabus, static fn( $row ) => 0 === ( $row['data']['parent_id'] ?? 0 ) ) )[0];
	$occurrence = array_values( array_filter( $syllabus, static fn( $row ) => ( $row['data']['parent_id'] ?? 0 ) === $session['id'] ) )[0];
	assert_lms_library_import( 'wp_iarf_lms_courses' === $course['table'] && $database->rows[0] === $course, "{$case_name} did not insert the course root first" );
	assert_lms_library_import( 'wp_iarf_lms_syllabus' === $session['table'] && $course['id'] === $session['data']['course_id'], "{$case_name} did not attach the session to its course" );
	assert_lms_library_import( 'wp_iarf_lms_syllabus' === $occurrence['table'] && $session['id'] === $occurrence['data']['parent_id'], "{$case_name} did not attach the occurrence to its session" );
	$attachment_rows = lms_library_import_rows_for_table( $database, 'attachments' );
	assert_lms_library_import( array( $occurrence['id'], $session['id'], 0 ) === array_column( array_column( $attachment_rows, 'data' ), 'syllabus_id' ), "{$case_name} did not write occurrence, session, and course attachments at their own levels" );
	assert_lms_library_import( count( lms_library_import_rows_for_table( $database, 'media_tracks' ) ) === $media_count && count( lms_library_import_rows_for_table( $database, 'media_sources' ) ) === $media_count, "{$case_name} invented or omitted canonical media" );
	assert_lms_library_import( count( lms_library_import_rows_for_table( $database, 'course_languages' ) ) === $target_count, "{$case_name} invented or omitted explicit draft language targets" );
	assert_lms_library_import( 1 === count( IARF_LMS_Contributor_Service::$course_calls ) && false === IARF_LMS_Contributor_Service::$course_calls[0]['borrowed'] && IARF_LMS_Contributor_Service::$course_calls[0]['borrowed_argument_supplied'], "{$case_name} did not pass the explicit false course borrowed flag" );
	assert_lms_library_import( 2 === count( IARF_LMS_Contributor_Service::$syllabus_calls ) && array_reduce( IARF_LMS_Contributor_Service::$syllabus_calls, static fn( $valid, $call ) => $valid && false === $call['borrowed'] && $call['borrowed_argument_supplied'], true ), "{$case_name} did not pass explicit false syllabus borrowed flags" );
}

/**
 * Verify an actual INSERT omits every retired media mirror column.
 *
 * @param array $row Actual INSERT fields.
 * @return bool
 */
function lms_library_import_mirrors_absent( array $row ): bool {
	return array() === array_intersect( array( 'youtube_id', 'file_version_id', 'subtitle_version_id', 'subtitle_language', 'gdrive_file_id', 'subtitle_gdrive_id', 'original_filename', 'is_encrypted' ), array_keys( $row ) );
}

/**
 * Select persisted rows by their semantic table identity.
 *
 * @param IARF_Library_Import_Test_DB $database Fixture database.
 * @param string                      $suffix LMS table suffix.
 * @return array Persisted rows in write order.
 */
/** Both bookkeeping stamps of a row must be the UTC time of the write. */
function lms_library_import_stamps_are_utc( array $row ): bool {
	foreach ( array( 'created_at', 'updated_at' ) as $column ) {
		if ( ! isset( $row[ $column ] ) || abs( strtotime( (string) $row[ $column ] . ' UTC' ) - time() ) >= 120 ) return false;
	}
	return true;
}

function lms_library_import_rows_for_table( IARF_Library_Import_Test_DB $database, string $suffix ): array {
	return array_values( array_filter( $database->rows, static fn( $row ) => 'wp_iarf_lms_' . $suffix === $row['table'] ) );
}

/**
 * Build independent primary choices at all three attachment levels.
 *
 * @return array Importable course graph with ready primary versions.
 */
function lms_library_import_atomic_media_item(): array {
	$item = lms_library_import_atomic_item();
	$item['structure'][0]['structure'][0]['auxiliary'][0]['versions'] = array(
		lms_library_import_media_version(
			4401,
			array(
				'source_type'       => 'local_file',
				'source_value'      => 'local/occurrence.pdf',
				'original_filename' => 'occurrence.pdf',
				'language_code'     => 'und',
				'timeline_group'    => 'occurrence-final',
				'is_encrypted'      => 1,
			)
		),
	);
	$item['structure'][0]['auxiliary'][0]['versions']                 = array(
		lms_library_import_media_version(
			4301,
			array(
				'source_value'      => 'session-drive',
				'original_filename' => 'session.pdf',
				'language_code'     => 'pt_br',
				'timeline_group'    => 'session-v2',
			)
		),
	);
	$item['auxiliary'][0]['versions']                                 = array(
		lms_library_import_media_version(
			4201,
			array(
				'source_type'       => 'url',
				'source_value'      => 'https://example.test/course.pdf',
				'original_filename' => 'course.pdf',
				'language_code'     => '',
				'timeline_group'    => '',
			)
		),
	);
	return $item;
}

/**
 * Seed the same graph into the independent current Library fixture.
 *
 * @param IARF_Library_Import_Test_DB $database Fixture database.
 * @param array                       $item     Prepared Library course.
 * @return void
 */
function lms_library_import_seed_atomic_media( IARF_Library_Import_Test_DB $database, array $item ): void {
	IARF_Library_Import_Test_Request_Collection::$direct_item = (object) $item;
	$database->library_type_relationships                     = array();
	lms_library_import_seed_item_graph( $database, $item );
}

/** Assert the exact finite Library admission lockset and prepared row shapes.
 *
 * @param IARF_Library_Import_Test_DB $database          Fixture database after import.
 * @param array<int, int>             $expected_item_ids Sorted unique item IDs expected to be locked.
 * @param array<int, int>             $expected_version_ids Sorted selected version IDs expected to be locked.
 * @param string                      $case_name         Import case name.
 * @param array<int, int>|null        $expected_candidate_item_ids Sorted consumed item IDs for full-set locks, when reached.
 * @return void
 */
function lms_library_import_assert_admission_readset( IARF_Library_Import_Test_DB $database, array $expected_item_ids, array $expected_version_ids, string $case_name, ?array $expected_candidate_item_ids = null ): void {
	lms_library_import_assert_admission_precedes_write( $database, $case_name );
	$engine_reads    = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'engine' === $read['kind'] ) );
	$item_reads      = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'item' === $read['kind'] ) );
	$version_reads   = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'version' === $read['kind'] ) );
	$candidate_reads = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'candidates' === $read['kind'] ) );
	$engine_tables   = array_map(
		static function ( $read ) use ( $database ): string {
			$prefix = $database->prefix . 'free_library_';
			return 0 === strpos( (string) $read['target'], $prefix ) ? substr( (string) $read['target'], strlen( $prefix ) ) : (string) $read['target'];
		},
		$engine_reads
	);
	sort( $engine_tables );
	$item_ids                  = array_column( $item_reads, 'target' );
	$version_ids               = array_column( $version_reads, 'target' );
	$candidate_item_ids        = array_column( $candidate_reads, 'target' );
	$sorted_candidate_item_ids = $candidate_item_ids;
	sort( $sorted_candidate_item_ids, SORT_NUMERIC );
	assert_lms_library_import( array( 'authors', 'item_author_relationships', 'item_versions', 'items', 'term_relationships', 'terms' ) === $engine_tables, "{$case_name} did not prove all six Library tables use InnoDB" );
	assert_lms_library_import( $expected_item_ids === $item_ids, "{$case_name} read an unexpected item lockset or item order" );
	assert_lms_library_import( $expected_version_ids === $version_ids, "{$case_name} read an unexpected selected-version lockset or version order" );
	assert_lms_library_import( $candidate_item_ids === $sorted_candidate_item_ids && count( $candidate_item_ids ) === count( array_unique( $candidate_item_ids ) ), "{$case_name} did not read each consumed item candidate set once in ascending order" );
	if ( null !== $expected_candidate_item_ids ) {
		assert_lms_library_import( $expected_candidate_item_ids === $candidate_item_ids, "{$case_name} read an unexpected full candidate-set lockset or item order" );
	}
	foreach ( $engine_reads as $read ) {
		assert_lms_library_import( preg_match( '/^SELECT\s+ENGINE\s+FROM\s+information_schema\.TABLES\s+WHERE\s+TABLE_SCHEMA\s*=\s*DATABASE\(\)\s+AND\s+TABLE_NAME\s*=\s*\'wp_free_library_(?:items|item_versions|terms|term_relationships|authors|item_author_relationships)\'$/i', $read['query'] ) === 1, "{$case_name} did not use the prepared information_schema ENGINE lookup" );
	}
	foreach ( $item_reads as $read ) {
		assert_lms_library_import(
			preg_match( '/^SELECT\s+id\s*,\s*status\s*,\s*visibility\s*,\s*access_level\s*,\s*is_unlisted\s*,\s*is_recommendation\s*,\s*author_id\s*,\s*lms_mode\s*,\s*extra_data\s*,\s*title\s*,\s*description\s*,\s*date_display\s*,\s*thumbnail_path\s*,\s*language_code\s+FROM\s+`?wp_free_library_items`?\s+WHERE\s+id\s*=\s*\d+\s+FOR\s+UPDATE$/i', $read['query'] ) === 1,
			"{$case_name} did not lock the exact 14 Library item metadata columns"
		);
		assert_lms_library_import( false === stripos( $read['query'], 'content_revision' ), "{$case_name} added a content-revision read to item admission" );
		assert_lms_library_import( ARRAY_A === $read['output'], "{$case_name} did not request an item row in ARRAY_A form" );
	}
	foreach ( $version_reads as $read ) {
		assert_lms_library_import( preg_match( '/^SELECT\s+id\s*,\s*item_id\s*,\s*version_role\s*,\s*readiness_status\s*,\s*source_type\s*,\s*source_value\s*,\s*original_filename\s*,\s*is_encrypted\s*,\s*language_code\s*,\s*is_primary\s*,\s*timeline_group\s*,\s*source_metadata\s*,\s*provider_managed\s*,\s*source_hash\s*,\s*playback_compatible\s+FROM\s+`?wp_free_library_item_versions`?\s+WHERE\s+id\s*=\s*\d+\s+FOR\s+UPDATE$/i', $read['query'] ) === 1, "{$case_name} did not lock the exact 15 Library version witness columns" );
		assert_lms_library_import( ARRAY_A === $read['output'], "{$case_name} did not request a version row in ARRAY_A form" );
	}
	foreach ( $candidate_reads as $read ) {
		assert_lms_library_import(
			preg_match(
				'/^SELECT\s+id\s*,\s*item_id\s*,\s*version_role\s*,\s*readiness_status\s*,\s*source_type\s*,\s*source_value\s*,\s*original_filename\s*,\s*is_encrypted\s*,\s*language_code\s*,\s*is_primary\s*,\s*timeline_group\s*,\s*source_metadata\s*,\s*provider_managed\s*,\s*source_hash\s*,\s*playback_compatible\s+FROM\s+`?wp_free_library_item_versions`?\s+WHERE\s+item_id\s*=\s*\d+\s+ORDER\s+BY\s+id\s+ASC\s+FOR\s+UPDATE$/i',
				$read['query']
			) === 1,
			"{$case_name} did not read the exact full 15-column current candidate set with an ordered locking query"
		);
		assert_lms_library_import( ARRAY_A === $read['output'], "{$case_name} did not request candidate rows in ARRAY_A form" );
	}
	$version_positions   = array_keys( array_filter( $database->admission_reads, static fn( $read ) => 'version' === $read['kind'] ) );
	$candidate_positions = array_keys( array_filter( $database->admission_reads, static fn( $read ) => 'candidates' === $read['kind'] ) );
	if ( ! empty( $version_positions ) && ! empty( $candidate_positions ) ) {
		assert_lms_library_import( max( $version_positions ) < min( $candidate_positions ), "{$case_name} read the candidate set before all selected version locks" );
	}
	$read_queries = array_column( $database->admission_reads, 'query' );
	assert_lms_library_import( array_slice( $database->queries, 1, count( $read_queries ) ) === $read_queries, "{$case_name} did not preserve admission SQL order after START and before later controls" );
}

/** Assert a metadata drift or malformed-value rejection before authority calls.
 *
 * @param array<string, mixed> $item               Import snapshot.
 * @param string               $case_name          Case description.
 * @param string               $expected_error     Expected finite import error.
 * @param int                  $expected_status    Expected HTTP status.
 * @param callable|null        $before_import      Optional locked-row mutation.
 * @return void
 */
function lms_library_import_assert_metadata_rejection( array $item, string $case_name, string $expected_error, int $expected_status, ?callable $before_import = null ): void {
	global $admission_case_index, $expected_admission_item_ids;
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case( $item, array(), array(), $suppression, $before_import );
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $case_name, $expected_error, $expected_status, $suppression );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), $case_name );
	lms_library_import_assert_no_authority_calls( $case_name );
}

/** Assert one unchanged metadata snapshot imports after the complete readset.
 *
 * @param array<string, mixed> $item          Import snapshot.
 * @param string               $case_name     Case description.
 * @param callable|null        $before_import Optional locked-row mutation.
 * @return void
 */
function lms_library_import_assert_metadata_success( array $item, string $case_name, ?callable $before_import = null ): void {
	global $admission_case_index, $expected_admission_item_ids, $expected_admission_version_ids, $expected_admission_candidate_item_ids;
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case( $item, array(), array(), $suppression, $before_import );
	++$GLOBALS['library_import_admission_cases'];
	$result_detail = is_wp_error( $result )
		? $result->get_error_code() . ':' . (string) ( $result->get_error_data()['reason'] ?? '' )
		: gettype( $result );
	assert_lms_library_import( lms_library_import_imported( $result ), "{$case_name} rejected unchanged import metadata ({$result_detail})" );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, $expected_admission_version_ids, $case_name, $expected_admission_candidate_item_ids );
	assert_lms_library_import( array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE' ) === $database->transaction_queries, "{$case_name} did not commit its owned import transaction" );
	lms_library_import_assert_edit_calls( $database, $expected_admission_item_ids, 7, $case_name );
	lms_library_import_assert_policy_call( $database, 80, $case_name );
}

/** Assert a successful media admission case with its exact selected version locks.
 *
 * @param array<string, mixed> $item                  Import snapshot.
 * @param string               $case_name             Case description.
 * @param array<int, int>      $expected_version_ids Expected sorted selected version IDs.
 * @param callable|null        $before_import        Optional current-storage mutation.
 * @param array<int, int>|null $expected_candidate_item_ids Expected sorted candidate item IDs.
 * @return IARF_Library_Import_Test_DB Fake database after the successful import.
 */
function lms_library_import_assert_media_admission_success( array $item, string $case_name, array $expected_version_ids, ?callable $before_import = null, ?array $expected_candidate_item_ids = null ): IARF_Library_Import_Test_DB {
	global $admission_case_index, $expected_admission_item_ids, $expected_admission_candidate_item_ids;
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case( $item, array(), array(), $suppression, $before_import );
	++$GLOBALS['library_import_admission_cases'];
	assert_lms_library_import( lms_library_import_imported( $result ), "{$case_name} did not import successfully" );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, $expected_version_ids, $case_name, $expected_candidate_item_ids ?? $expected_admission_candidate_item_ids );
	assert_lms_library_import( array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE' ) === $database->transaction_queries, "{$case_name} did not commit its owned transaction" );
	lms_library_import_assert_edit_calls( $database, $expected_admission_item_ids, 7, $case_name );
	lms_library_import_assert_policy_call( $database, 80, $case_name );
	return $database;
}

/** Assert a candidate-set admission failure before any LMS writes.
 *
 * @param array<string, mixed>                $item                    Import snapshot.
 * @param string                              $case_name               Case description.
 * @param string                              $expected_error          Expected finite import error.
 * @param int                                 $expected_status         Expected HTTP status.
 * @param array<int, int>                     $expected_version_ids    Selected scalar-lock IDs reached before candidate reads.
 * @param array<int, int>                     $expected_candidate_ids  Candidate item IDs reached before rejection.
 * @param array<string, array<string, mixed>> $admission_controls      Candidate query controls.
 * @param callable|null                       $before_import           Optional current-storage mutation.
 * @return IARF_Library_Import_Test_DB Fake database after the rejected import.
 */
function lms_library_import_assert_candidate_rejection(
	array $item,
	string $case_name,
	string $expected_error,
	int $expected_status,
	array $expected_version_ids,
	array $expected_candidate_ids,
	array $admission_controls = array(),
	?callable $before_import = null
): IARF_Library_Import_Test_DB {
	global $admission_case_index, $expected_admission_item_ids;
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case( $item, $admission_controls, array(), $suppression, $before_import );
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $case_name, $expected_error, $expected_status, $suppression );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, $expected_version_ids, $case_name, $expected_candidate_ids );
	return $database;
}

/** Return fixture row fields without changing their stored scalar representations.
 *
 * @param mixed $row Raw row passed to a Library policy helper.
 * @return array<string, mixed>
 */
function lms_library_import_row_fields( $row ): array {
	return is_object( $row ) ? get_object_vars( $row ) : ( is_array( $row ) ? $row : array() );
}

/** Assert exact explicit-principal edit checks against the locked item rows.
 *
 * @param IARF_Library_Import_Test_DB $database            Fixture database after import.
 * @param array<int, int>|null        $expected_item_ids   Optional complete helper-call set.
 * @param int                         $importing_user_id   Explicit importer principal.
 * @param string                      $case_name           Case name for failure output.
 * @return void
 */
function lms_library_import_assert_edit_calls( IARF_Library_Import_Test_DB $database, ?array $expected_item_ids, int $importing_user_id, string $case_name ): void {
	$calls      = $GLOBALS['library_import_edit_calls'];
	$item_reads    = array_filter( $database->admission_reads, static fn( $read ) => ! in_array( $read['kind'], array( 'version', 'candidates', 'languages' ), true ) );
	$mapping_reads = array_filter( $database->admission_reads, static fn( $read ) => 'mapping' === $read['kind'] );
	$ids        = array_map(
		static function ( $call ): int {
			$row = lms_library_import_row_fields( $call['item'] );
			return (int) ( $row['id'] ?? 0 );
		},
		$calls
	);
	$sorted_ids = $ids;
	sort( $sorted_ids );
	assert_lms_library_import( count( $ids ) === count( array_unique( $ids ) ), "{$case_name} called the edit helper more than once for a locked item" );
	if ( null !== $expected_item_ids ) {
		$sorted_expected_item_ids = $expected_item_ids;
		sort( $sorted_expected_item_ids );
		assert_lms_library_import( $sorted_expected_item_ids === $sorted_ids, "{$case_name} did not call the edit helper for every expected unique locked item" );
	}
	foreach ( $calls as $call ) {
		$row     = lms_library_import_row_fields( $call['item'] );
		$item_id = (int) ( $row['id'] ?? 0 );
		assert_lms_library_import( is_object( $call['item'] ), "{$case_name} did not pass a raw item object to the edit helper" );
		assert_lms_library_import( $database->library_item_rows[ $item_id ] === $row, "{$case_name} did not pass the exact locked item row to the edit helper" );
		assert_lms_library_import( array() === $call['fields'], "{$case_name} did not pass an empty edit field list" );
		assert_lms_library_import( $importing_user_id === $call['user_id'], "{$case_name} did not pass the explicit importing principal to the edit helper" );
		assert_lms_library_import( 3 === $call['argument_count'], "{$case_name} did not pass all three edit helper arguments" );
		assert_lms_library_import( true === $call['active'] && 0 === $call['insert_calls'], "{$case_name} ran the edit helper outside the read-only import transaction" );
		assert_lms_library_import( 0 === $call['version_reads'], "{$case_name} ran the edit helper after version reads" );
		assert_lms_library_import( 1 + count( $item_reads ) - count( $mapping_reads ) === $call['query_count'], "{$case_name} added SQL in the pure edit-policy shim" );
	}
}

/** Assert one root-only catalogue decision on the raw locked item row.
 *
 * @param IARF_Library_Import_Test_DB $database  Fixture database after import.
 * @param int                         $item_id   Root item ID.
 * @param string                      $case_name Case name for failure output.
 * @return void
 */
function lms_library_import_assert_policy_call( IARF_Library_Import_Test_DB $database, int $item_id, string $case_name ): void {
	$calls      = Free_Library_Policy_Service::$calls;
	$item_reads    = array_filter( $database->admission_reads, static fn( $read ) => ! in_array( $read['kind'], array( 'version', 'candidates', 'languages' ), true ) );
	$mapping_reads = array_filter( $database->admission_reads, static fn( $read ) => 'mapping' === $read['kind'] );
	assert_lms_library_import( 1 === count( $calls ), "{$case_name} did not make exactly one root catalogue policy call" );
	$call = $calls[0];
	$row  = lms_library_import_row_fields( $call['item'] );
	assert_lms_library_import( $database->library_item_rows[ $item_id ] === $row, "{$case_name} did not pass the raw locked root row to the catalogue policy" );
	assert_lms_library_import( 1 === $call['argument_count'], "{$case_name} did not pass exactly one catalogue policy argument" );
	assert_lms_library_import( true === $call['active'] && 0 === $call['insert_calls'], "{$case_name} ran the catalogue policy outside the read-only import transaction" );
	assert_lms_library_import( 0 === $call['version_reads'], "{$case_name} ran the catalogue policy after version reads" );
	assert_lms_library_import( 1 + count( $item_reads ) - count( $mapping_reads ) === $call['query_count'], "{$case_name} added SQL in the pure catalogue policy shim" );
}

/** Assert no authorization shim was called before row admission completed.
 *
 * @param string $case_name Case name for failure output.
 * @return void
 */
function lms_library_import_assert_no_authority_calls( string $case_name ): void {
	assert_lms_library_import( array() === $GLOBALS['library_import_edit_calls'], "{$case_name} called the edit helper before row admission completed" );
	assert_lms_library_import( array() === Free_Library_Policy_Service::$calls, "{$case_name} called catalogue policy before row admission completed" );
}

/** Assert the exact no-write rollback response for an admission rejection.
 *
 * @param mixed                       $result                Import result.
 * @param IARF_Library_Import_Test_DB $database              Fixture database after import.
 * @param string                      $case_name             Import case name.
 * @param string                      $expected_error_code   Expected finite error code.
 * @param int                         $expected_status       Expected HTTP status in WP_Error data.
 * @param bool                        $initial_suppression   Initial error-suppression setting.
 * @param bool                        $expect_admission_read Whether the control should have recorded a Library read.
 * @return void
 */
function lms_library_import_assert_admission_rejection( $result, IARF_Library_Import_Test_DB $database, string $case_name, string $expected_error_code, int $expected_status, bool $initial_suppression, bool $expect_admission_read = true ): void {
	lms_library_import_assert_owned_rollback( $result, $database, $case_name, $expected_error_code );
	assert_lms_library_import( (int) ( $result->get_error_data()['status'] ?? 0 ) === $expected_status, "{$case_name} returned an unexpected HTTP status" );
	assert_lms_library_import( 0 === $database->insert_calls && array() === $database->inserted_rows, "{$case_name} performed LMS DML before rejecting the reference" );
	assert_lms_library_import( array() === IARF_LMS_Contributor_Service::$course_calls && array() === IARF_LMS_Contributor_Service::$syllabus_calls, "{$case_name} invoked a contributor helper before rejecting the reference" );
	assert_lms_library_import( $initial_suppression === $database->errors_suppressed, "{$case_name} did not restore the initial error-suppression setting" );
	assert_lms_library_import( '' === $database->last_error, "{$case_name} left a database diagnostic behind" );
	assert_lms_library_import( 3 === Free_Library_Transaction_State::$calls, "{$case_name} added an unexpected transaction-state probe" );
	if ( $expect_admission_read ) {
		lms_library_import_assert_admission_precedes_write( $database, $case_name );
	}
}

$GLOBALS['library_import_atomic_cases'] = 0;
$clean_zero_controls                    = array(
	'START TRANSACTION'              => array( 'result' => 0 ),
	'COMMIT AND NO CHAIN NO RELEASE' => array( 'result' => 0 ),
);
foreach ( array( false, true ) as $initial_suppression ) {
	[ $result, $database ] = lms_library_import_run_atomic_case( array( false, true, false ), array(), $clean_zero_controls, $initial_suppression );
	lms_library_import_assert_success( $result, $database, $initial_suppression, 'healthy import with clean zero controls' );
}

foreach ( array( true, null ) as $caller_probe_state ) {
	[ $result, $database ] = lms_library_import_run_atomic_case(
		array( $caller_probe_state ),
		array(),
		array(),
		false,
		true,
		array(),
		static function ( IARF_Library_Import_Test_DB $database ): void {
			lms_library_import_seed_atomic_media( $database, lms_library_import_atomic_media_item() );
			$pending                        = array(
				array(
					'table' => 'wp_iarf_lms_courses',
					'data'  => array( 'title' => 'caller pending row' ),
					'id'    => 900,
				),
			);
			$database->rows                 = $pending;
			$database->transaction_snapshot = array();
			$database->in_transaction       = true;
		}
	);
	lms_library_import_assert_error( $result, 'course_import_transaction_unavailable', 'active or unknown caller transaction' );
	assert_lms_library_import( 0 === $database->insert_calls && array() === $database->queries, 'active or unknown caller transaction ran mutation or transaction controls' );
	assert_lms_library_import( $database->in_transaction && 1 === count( $database->rows ) && 'caller pending row' === $database->rows[0]['data']['title'], 'active or unknown caller transaction did not retain caller-pending work' );
}

$start_failures = array(
	'false START'      => array(
		'result'               => false,
		'apply_before_failure' => true,
	),
	'diagnostic START' => array(
		'result'               => 0,
		'diagnostic'           => 'fixture START diagnostic',
		'apply_before_failure' => true,
	),
	'throwing START'   => array(
		'throw'              => true,
		'apply_before_throw' => true,
	),
);
foreach ( $start_failures as $label => $control ) {
	[ $result, $database ] = lms_library_import_run_atomic_case( array( false ), array(), array( 'START TRANSACTION' => $control ) );
	lms_library_import_assert_owned_rollback( $result, $database, $label, 'course_import_transaction_unavailable' );
	assert_lms_library_import( 0 === $database->insert_calls, "{$label} wrote before START was proven" );
}

[ $result, $database ] = lms_library_import_run_atomic_case( array( false, null ) );
lms_library_import_assert_owned_rollback( $result, $database, 'unknown active proof after START', 'course_import_transaction_unavailable' );
assert_lms_library_import( 0 === $database->insert_calls, 'unknown active proof after START allowed body writes' );

$canonical_import_item = lms_library_import_atomic_media_item();
foreach ( array( false, true ) as $initial_suppression ) {
	[ $baseline_result, $baseline_database ] = lms_library_import_run_atomic_case();
	lms_library_import_assert_success( $baseline_result, $baseline_database, false, 'no selectable attachment primary' );
	$baseline_course_credits = IARF_LMS_Contributor_Service::$course_calls;
	$baseline_child_credits  = IARF_LMS_Contributor_Service::$syllabus_calls;
	[ $result, $database ]   = lms_library_import_run_atomic_case(
		array( false, true, false ),
		array(),
		array(),
		$initial_suppression,
		true,
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $canonical_import_item ): void {
			lms_library_import_seed_atomic_media( $database, $canonical_import_item );
		}
	);
	assert_lms_library_import( ! is_wp_error( $result ), 'canonical attachment import failed after ' . $database->insert_calls . ' writes: ' . ( is_wp_error( $result ) ? $result->get_error_code() : 'invalid result' ) );
	lms_library_import_assert_success( $result, $database, $initial_suppression, 'canonical attachment import at all levels', 3 );
	assert_lms_library_import( IARF_LMS_Contributor_Service::$course_calls === $baseline_course_credits && IARF_LMS_Contributor_Service::$syllabus_calls === $baseline_child_credits, 'canonical attachment writes changed contributor saves' );
	$attachments = lms_library_import_rows_for_table( $database, 'attachments' );
	$tracks      = lms_library_import_rows_for_table( $database, 'media_tracks' );
	$sources     = lms_library_import_rows_for_table( $database, 'media_sources' );
	$expected    = array(
		44 => array( 4401, 'und', 'occurrence-final', '', '', 'occurrence.pdf', 1 ),
		43 => array( 4301, 'pt-BR', 'session-v2', 'session-drive', '', 'session.pdf', 0 ),
		42 => array( 4201, 'en', 'original', '', 'https://example.test/course.pdf', 'course.pdf', 0 ),
	);
	foreach ( $attachments as $attachment ) {
		$pin        = $expected[ $attachment['data']['library_item_id'] ];
		$own_tracks = array_values( array_filter( $tracks, static fn( $row ) => $row['data']['entity_id'] === $attachment['id'] ) );
		assert_lms_library_import( 1 === count( $own_tracks ), 'attachment did not receive exactly one own main track' );
		$track = $own_tracks[0];
		assert_lms_library_import(
			array(
				'course_id'        => $result['id'],
				'entity_type'      => 'attachment',
				'entity_id'        => $attachment['id'],
				'role'             => 'main',
				'dub_mode'         => '',
				'language_code'    => $pin[1],
				'timeline_group'   => $pin[2],
				'label'            => '',
				'readiness_status' => 'ready',
				'is_default'       => 1,
				'sort_order'       => 0,
				'source_hash'      => '',
			) === array_diff_key( $track['data'], array( 'created_at' => true, 'updated_at' => true ) )
			&& abs( strtotime( (string) ( $track['data']['created_at'] ?? '' ) . ' UTC' ) - time() ) < 120
			&& abs( strtotime( (string) ( $track['data']['updated_at'] ?? '' ) . ' UTC' ) - time() ) < 120,
			'canonical track changed exact role, language, timeline, scope, or empty provenance, or its stamps are not UTC'
		);
		$own_sources = array_values( array_filter( $sources, static fn( $row ) => $row['data']['track_id'] === $track['id'] ) );
		assert_lms_library_import( 1 === count( $own_sources ), 'attachment track did not receive exactly one own source' );
		assert_lms_library_import(
			array(
				'track_id'           => $track['id'],
				'provider'           => 'library',
				'provider_ref'       => '',
				'library_version_id' => $pin[0],
				'source_url'         => null,
				'readiness_status'   => 'ready',
				'is_default'         => 1,
				'provider_managed'   => 0,
				'source_hash'        => '',
			) === array_diff_key( $own_sources[0]['data'], array( 'created_at' => true, 'updated_at' => true ) )
			&& abs( strtotime( (string) ( $own_sources[0]['data']['created_at'] ?? '' ) . ' UTC' ) - time() ) < 120
			&& abs( strtotime( (string) ( $own_sources[0]['data']['updated_at'] ?? '' ) . ' UTC' ) - time() ) < 120,
			'canonical source changed the admitted pin or copied provider locators/provenance, or its stamps are not UTC'
		);
		assert_lms_library_import( lms_library_import_mirrors_absent( $attachment['data'] ) && $pin[4] === $attachment['data']['url'], 'canonical attachment omitted mirror fields while retaining only its admitted URL' );
		assert_lms_library_import( 'linked' === $attachment['data']['library_sync_mode'] && ! array_key_exists( 'document_options', $attachment['data'] ), 'canonical attachment expansion changed ownership or curated choices' );
	}
	assert_lms_library_import( array_reduce( $database->inserted_rows, static fn( $active, $row ) => $active && $row['active'], true ), 'a canonical import write escaped its owning transaction' );
	lms_library_import_assert_admission_readset( $database, array( 32, 33, 34, 42, 43, 44 ), array( 4201, 4301, 4401 ), 'canonical attachment exact locked pins', array( 33, 34, 42, 43, 44 ) );
}

// Each new track/source write uses the existing owned transaction fault protocol.
$media_write_sites  = array(
	'occurrence track'  => 5,
	'occurrence source' => 6,
	'session track'     => 8,
	'session source'    => 9,
	'course track'      => 11,
	'course source'     => 12,
);
$media_write_faults = array(
	'false with stale prior ID' => array( 'result' => false ),
	'zero with stale prior ID'  => array( 'result' => 0 ),
	'false after row apply'     => array(
		'result'               => false,
		'apply_before_failure' => true,
	),
	'throw after row apply'     => array(
		'throw'              => true,
		'apply_before_throw' => true,
	),
	'fresh diagnostic'          => array(
		'result'     => 1,
		'diagnostic' => 'private canonical insert diagnostic',
	),
	'zero ID'                   => array(
		'result'    => 1,
		'insert_id' => 0,
	),
	'negative ID'               => array(
		'result'    => 1,
		'insert_id' => -1,
	),
	'two-row result'            => array( 'result' => 2 ),
);
$media_fault_index  = 0;
foreach ( $media_write_sites as $site => $insert_call ) {
	foreach ( $media_write_faults as $fault => $control ) {
		$initial_suppression = 0 === $media_fault_index % 2;
		++$media_fault_index;
		[ $result, $database ] = lms_library_import_run_atomic_case(
			array( false, true, false ),
			array( $insert_call => $control ),
			array(),
			$initial_suppression,
			true,
			array(),
			static function ( IARF_Library_Import_Test_DB $database ) use ( $canonical_import_item ): void {
				lms_library_import_seed_atomic_media( $database, $canonical_import_item );
			}
		);
		lms_library_import_assert_owned_rollback( $result, $database, "{$site}: {$fault}", 'course_import_write_failed' );
		assert_lms_library_import( 500 === $result->get_error_data()['status'] && $insert_call === $database->insert_calls, "{$site}: {$fault} changed status or continued later writes" );
		assert_lms_library_import( $initial_suppression === $database->errors_suppressed && '' === $database->last_error, "{$site}: {$fault} leaked suppression or diagnostics" );
		if ( in_array( $fault, array( 'false with stale prior ID', 'zero with stale prior ID' ), true ) ) {
			assert_lms_library_import( 500 + $insert_call - 1 === $database->insert_id, "{$site}: {$fault} did not retain the stale ID fixture" );
		}
	}
}

$invalid_media_metadata = array(
	'invalid language'      => array( 'language_code', 'en@invalid' ),
	'overlong language'     => array( 'language_code', 'en-abcdefgh-abcdefgh-abcdefgh-abcdefgh' ),
	'noncanonical timeline' => array( 'timeline_group', 'Final Timeline' ),
	'overlong timeline'     => array( 'timeline_group', str_repeat( 'a', 65 ) ),
);
foreach ( $invalid_media_metadata as $label => $mutation ) {
	$item = $canonical_import_item;
	$item['auxiliary'][0]['versions'][0][ $mutation[0] ] = $mutation[1];
	[ $result, $database ]                               = lms_library_import_run_atomic_case(
		array( false, true, false ),
		array(),
		array(),
		true,
		true,
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $item ): void {
			lms_library_import_seed_atomic_media( $database, $item );
		}
	);
	lms_library_import_assert_owned_rollback( $result, $database, $label, 'course_import_reference_unavailable' );
	assert_lms_library_import( 503 === $result->get_error_data()['status'] && 'Course import Library references are unavailable.' === $result->get_error_message(), "{$label} did not retain the existing finite reference failure" );
	assert_lms_library_import( 10 === $database->insert_calls && count( array_filter( $database->inserted_rows, static fn( $row ) => 'wp_iarf_lms_media_sources' === $row['table'] ) ) === 2, "{$label} did not exercise rollback after earlier canonical writes" );
	assert_lms_library_import( $database->errors_suppressed && '' === $database->last_error, "{$label} leaked suppression or diagnostics" );
}

$insert_failures = array(
	'root'                  => 1,
	'direct child'          => 2,
	'occurrence'            => 3,
	'occurrence attachment' => 4,
	'session attachment'    => 5,
	'course attachment'     => 6,
);
foreach ( $insert_failures as $label => $insert_call ) {
	[ $result, $database ] = lms_library_import_run_atomic_case( array( false, true ), array( $insert_call => array( 'result' => false ) ) );
	lms_library_import_assert_owned_rollback( $result, $database, "{$label} insert failure", 'course_import_write_failed' );
	assert_lms_library_import( $insert_call === $database->insert_calls, "{$label} insert failure continued with later writes" );
}

[ $result, $database ] = lms_library_import_run_atomic_case( array( false, true ), array( 3 => array( 'result' => false ) ) );
lms_library_import_assert_owned_rollback( $result, $database, 'stale insert ID after failed occurrence', 'course_import_write_failed' );
assert_lms_library_import( 502 === $database->insert_id && 3 === $database->insert_calls, 'failed occurrence did not leave a stale prior ID for the guard to reject' );
assert_lms_library_import( ! array_filter( $database->inserted_rows, static fn( $row ) => 'wp_iarf_lms_attachments' === $row['table'] ), 'stale insert ID was used for a later attachment' );

[ $result, $database ] = lms_library_import_run_atomic_case(
	array( false, true ),
	array(
		1 => array(
			'result'     => 1,
			'diagnostic' => 'fresh fixture insert diagnostic',
		),
	)
);
lms_library_import_assert_owned_rollback( $result, $database, 'direct insert with a fresh diagnostic', 'course_import_write_failed' );
assert_lms_library_import( 1 === $database->insert_calls, 'direct insert with a fresh diagnostic continued with later writes' );

[ $result, $database ] = lms_library_import_run_atomic_case(
	array( false, true ),
	array(
		1 => array(
			'throw'              => true,
			'apply_before_throw' => true,
		),
	)
);
lms_library_import_assert_owned_rollback( $result, $database, 'direct insert throwing after applying its row', 'course_import_write_failed' );
assert_lms_library_import( 1 === $database->insert_calls, 'direct insert throwing after applying its row continued with later writes' );

[ $result, $database ] = lms_library_import_run_atomic_case(
	array( false, true ),
	array( 1 => array( 'result' => 0 ) ),
	array(),
	false,
	true,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->insert_id = 900;
	}
);
lms_library_import_assert_owned_rollback( $result, $database, 'zero-row insert with a stale positive ID', 'course_import_write_failed' );
assert_lms_library_import( 1 === $database->insert_calls && 900 === $database->insert_id, 'zero-row insert with a stale positive ID was accepted or continued' );

[ $result, $database ] = lms_library_import_run_atomic_case(
	array( false, true ),
	array(
		1 => array(
			'result'    => 1,
			'insert_id' => 0,
		),
	)
);
lms_library_import_assert_owned_rollback( $result, $database, 'one-row insert with a non-positive ID', 'course_import_write_failed' );
assert_lms_library_import( 1 === $database->insert_calls && 0 === $database->insert_id, 'one-row insert with a non-positive ID was accepted or continued' );

$course_helper_error   = new WP_Error( 'fixture_course_contributor_failure', 'Fixture course contributor failure.' );
[ $result, $database ] = lms_library_import_run_atomic_case( array( false, true ), array(), array(), false, $course_helper_error );
lms_library_import_assert_owned_rollback( $result, $database, 'late course contributor helper error', 'fixture_course_contributor_failure' );
assert_lms_library_import( 1 === count( IARF_LMS_Contributor_Service::$course_calls ) && false === IARF_LMS_Contributor_Service::$course_calls[0]['borrowed'] && IARF_LMS_Contributor_Service::$course_calls[0]['borrowed_argument_supplied'], 'course contributor helper did not receive its explicit false borrowed flag on failure' );

$syllabus_helper_error = new WP_Error( 'fixture_syllabus_contributor_failure', 'Fixture syllabus contributor failure.' );
[ $result, $database ] = lms_library_import_run_atomic_case( array( false, true ), array(), array(), false, true, array( 2 => $syllabus_helper_error ) );
lms_library_import_assert_owned_rollback( $result, $database, 'late occurrence contributor helper error', 'fixture_syllabus_contributor_failure' );
assert_lms_library_import( 2 === count( IARF_LMS_Contributor_Service::$syllabus_calls ) && false === IARF_LMS_Contributor_Service::$syllabus_calls[1]['borrowed'] && IARF_LMS_Contributor_Service::$syllabus_calls[1]['borrowed_argument_supplied'], 'syllabus contributor helper did not receive its explicit false borrowed flag on failure' );

$commit_failures = array(
	'false COMMIT'      => array( 'result' => false ),
	'diagnostic COMMIT' => array(
		'result'     => 0,
		'diagnostic' => 'fixture COMMIT diagnostic',
	),
	'throwing COMMIT'   => array( 'throw' => true ),
);
foreach ( $commit_failures as $label => $control ) {
	[ $result, $database ] = lms_library_import_run_atomic_case( array( false, true ), array(), array( 'COMMIT AND NO CHAIN NO RELEASE' => $control ) );
	lms_library_import_assert_owned_rollback( $result, $database, $label, 'course_import_commit_failed', true );
	assert_lms_library_import( 6 === $database->insert_calls, "{$label} did not reach the complete import before commit" );
}

$rollback_failures = array(
	'false ROLLBACK'      => array( 'result' => false ),
	'diagnostic ROLLBACK' => array(
		'result'     => 0,
		'diagnostic' => 'fixture ROLLBACK diagnostic',
	),
	'throwing ROLLBACK'   => array( 'throw' => true ),
);
foreach ( $rollback_failures as $label => $control ) {
	foreach ( array( false, true ) as $initial_suppression ) {
		$helper_error          = new WP_Error( 'fixture_course_contributor_failure', 'Fixture course contributor failure.' );
		[ $result, $database ] = lms_library_import_run_atomic_case( array( false, true ), array(), array( 'ROLLBACK AND NO CHAIN NO RELEASE' => $control ), $initial_suppression, $helper_error );
		lms_library_import_assert_error( $result, 'course_import_rollback_failed', "{$label} containment" );
		assert_lms_library_import( array( 'START TRANSACTION', 'ROLLBACK AND NO CHAIN NO RELEASE' ) === $database->transaction_queries, "{$label} did not attempt one no-chain rollback" );
		assert_lms_library_import( $initial_suppression === $database->errors_suppressed, "{$label} did not restore suppression={$initial_suppression}" );
		assert_lms_library_import( '' === $database->last_error, "{$label} did not clear its diagnostic" );
		assert_lms_library_import( array() === $database->committed_rows, "{$label} committed uncommitted helper-failure rows" );
	}
}

$GLOBALS['library_import_admission_cases'] = 0;
$admission_item                            = lms_library_import_admission_item();
$expected_admission_item_ids               = array( 10, 14, 20, 40, 60, 80 );
$expected_admission_version_ids            = array( 1001, 1401, 2001, 4001, 4002, 6001, 6002 );
$expected_admission_candidate_item_ids     = array( 10, 14, 20, 40, 60 );
[ $result, $database ]                     = lms_library_import_run_admission_case( $admission_item );
++$GLOBALS['library_import_admission_cases'];
assert_lms_library_import( lms_library_import_imported( $result ), 'healthy mixed graph was rejected by reference admission' );
lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, $expected_admission_version_ids, 'healthy mixed graph', $expected_admission_candidate_item_ids );
assert_lms_library_import( array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE' ) === $database->transaction_queries, 'healthy mixed graph did not commit its owned transaction' );
assert_lms_library_import( 23 === count( $database->rows ) && $database->rows === $database->committed_rows, 'healthy mixed graph did not commit the duplicate-root-auxiliary write graph atomically' );
assert_lms_library_import( ! $database->in_transaction && '' === $database->last_error, 'healthy mixed graph left transaction or diagnostic state behind' );
assert_lms_library_import( 1 === count( IARF_LMS_Contributor_Service::$course_calls ) && false === IARF_LMS_Contributor_Service::$course_calls[0]['borrowed'] && array() === IARF_LMS_Contributor_Service::$syllabus_calls, 'healthy mixed graph did not reach only its normal course contributor save' );

$missing_item_ids     = array(
	'root item'            => 80,
	'session item'         => 60,
	'occurrence item'      => 40,
	'course auxiliary'     => 10,
	'session auxiliary'    => 20,
	'occurrence auxiliary' => 14,
);
$admission_case_index = 0;

$youtube_pinned_item                                = $admission_item;
$youtube_pinned_item['structure'][0]['youtube_id']  = 'stale-child-youtube';
$youtube_pinned_item['structure'][0]['versions'][0] = array_merge(
	$youtube_pinned_item['structure'][0]['versions'][0],
	array(
		'source_type'       => 'youtube',
		'source_value'      => 'AbCdEfGhI_1',
		'original_filename' => 'canonical-youtube.mp4',
		'is_primary'        => 1,
	)
);
$youtube_pinned_database                            = lms_library_import_assert_media_admission_success( $youtube_pinned_item, 'canonical YouTube primary overrides the raw child field', $expected_admission_version_ids );
assert_lms_library_import( 'AbCdEfGhI_1' === lms_library_import_rows_for_table( $youtube_pinned_database, 'media_sources' )[0]['data']['provider_ref'] && lms_library_import_mirrors_absent( lms_library_import_rows_for_table( $youtube_pinned_database, 'syllabus' )[0]['data'] ), 'raw child YouTube text overrode the selected canonical source or wrote a mirror' );
assert_lms_library_import( ! array_key_exists( 'original_filename', lms_library_import_rows_for_table( $youtube_pinned_database, 'syllabus' )[0]['data'] ), 'canonical YouTube import wrote a retired filename mirror' );

$legacy_youtube_item                               = $admission_item;
$legacy_youtube_item['structure'][0]['versions']   = array();
$legacy_youtube_item['structure'][0]['youtube_id'] = 'legacy-session-youtube';
$legacy_youtube_item['structure'][0]['structure'][0]['versions']   = array();
$legacy_youtube_item['structure'][0]['structure'][0]['youtube_id'] = 'legacy-occurrence-youtube';
$legacy_youtube_versions = array( 1001, 1401, 2001 );
$legacy_youtube_database = lms_library_import_assert_media_admission_success( $legacy_youtube_item, 'unversioned child YouTube alias is not media authority', $legacy_youtube_versions );
assert_lms_library_import( lms_library_import_mirrors_absent( lms_library_import_rows_for_table( $legacy_youtube_database, 'syllabus' )[0]['data'] ), 'unversioned child YouTube alias became an unpinned recording' );
assert_lms_library_import( lms_library_import_mirrors_absent( lms_library_import_rows_for_table( $legacy_youtube_database, 'syllabus' )[1]['data'] ), 'unversioned occurrence YouTube alias became an unpinned recording' );
$ignored_youtube_database = lms_library_import_assert_media_admission_success(
	$legacy_youtube_item,
	'unconsumed stored YouTube projection drift',
	$legacy_youtube_versions,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[60]['youtube_id'] = 'changed-legacy-session-youtube';
		$database->library_item_rows[40]['youtube_id'] = 'changed-legacy-occurrence-youtube';
	}
);
assert_lms_library_import( lms_library_import_mirrors_absent( lms_library_import_rows_for_table( $ignored_youtube_database, 'syllabus' )[0]['data'] ), 'stored projection drift restored a retired fallback' );
assert_lms_library_import( lms_library_import_mirrors_absent( lms_library_import_rows_for_table( $ignored_youtube_database, 'syllabus' )[1]['data'] ), 'stored occurrence projection drift restored a retired fallback' );
$legacy_item_reads = array_values(
	array_filter(
		$ignored_youtube_database->admission_reads,
		static fn( $read ) => 'item' === $read['kind'] && 60 === $read['target']
	)
);
assert_lms_library_import( 1 === count( $legacy_item_reads ) && false === stripos( $legacy_item_reads[0]['query'], 'youtube_id' ), 'canonical import still queried the retired item locator column' );

$counter_stable_item                                     = $admission_item;
$counter_stable_item['auxiliary'][0]['content_revision'] = 17;
$counter_stable_item['auxiliary'][1]['content_revision'] = 17;
$version_source_fact_drifts                              = array(
	'null selected source type'   => array( 'source_type', null ),
	'null selected source value'  => array( 'source_value', null ),
	'selected filename drift'     => array( 'original_filename', 'changed-file.mp4' ),
	'selected encryption drift'   => array( 'is_encrypted', 1 ),
	'selected language drift'     => array( 'language_code', 'de' ),
	'selected primary flag drift' => array( 'is_primary', 1 ),
	'selected timeline drift'     => array( 'timeline_group', 'alternate' ),
	'selected replacement drift'  => array( 'source_metadata', '{"pdf_replacement":{"replaced_by":"5.0"}}' ),
);
foreach ( $version_source_fact_drifts as $case_name => $change ) {
	[ $field, $value ] = $change;
	$suppression       = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$counter_stable_item,
		array(),
		array(),
		$suppression,
		static function ( IARF_Library_Import_Test_DB $database ) use ( $field, $value ): void {
			$database->library_item_rows[10]['content_revision'] = 17;
			$database->library_version_rows[1001][ $field ]      = $value;
		}
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $case_name, 'course_import_reference_changed', 409, $suppression );
	$version_targets = array_column( array_filter( $database->admission_reads, static fn( $read ) => 'version' === $read['kind'] ), 'target' );
	assert_lms_library_import( in_array( 1001, $version_targets, true ), "{$case_name} did not lock the selected version ID" );
	assert_lms_library_import( 17 === $database->library_item_rows[10]['content_revision'] && 17 === $counter_stable_item['auxiliary'][0]['content_revision'], "{$case_name} changed the unchanged Library item counter" );
	assert_lms_library_import( false === stripos( implode( ' ', $database->queries ), 'content_revision' ), "{$case_name} queried an item counter instead of comparing selected source facts" );
}

$malformed_version_facts = array(
	'missing current source metadata'   => static function ( IARF_Library_Import_Test_DB $database ): void {
		unset( $database->library_version_rows[1001]['source_metadata'] );
	},
	'non-scalar current source value'   => static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_version_rows[1001]['source_value'] = array( 'malformed' );
	},
	'malformed current encryption flag' => static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_version_rows[1001]['is_encrypted'] = array( 1 );
	},
);
foreach ( $malformed_version_facts as $case_name => $mutate ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case( $admission_item, array(), array(), $suppression, $mutate );
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $case_name, 'course_import_reference_unavailable', 503, $suppression );
}

$conflicting_duplicate_locator = $admission_item;
$conflicting_duplicate_locator['auxiliary'][1]['versions'][0]['source_value'] = 'conflicting-duplicate-drive';
$duplicate_locator_suppression = 0 === $admission_case_index % 2;
++$admission_case_index;
[ $result, $database ] = lms_library_import_run_admission_case( $conflicting_duplicate_locator, array(), array(), $duplicate_locator_suppression );
++$GLOBALS['library_import_admission_cases'];
lms_library_import_assert_admission_rejection( $result, $database, 'duplicate selected version with conflicting locator', 'course_import_reference_changed', 409, $duplicate_locator_suppression );

$unselected_version_item                               = $admission_item;
$unselected_version_item['structure'][0]['versions'][] = lms_library_import_media_version(
	6003,
	array(
		'source_type'       => 'local_file',
		'source_value'      => 'unselected-session-version',
		'original_filename' => 'unselected-session.mp4',
	)
);
$unselected_tolerance_database                         = lms_library_import_assert_media_admission_success(
	$unselected_version_item,
	'unselected root, auxiliary caption, secondary media, and unused metadata remain outside the witness',
	$expected_admission_version_ids,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_version_rows[8080]['source_value']    = 'changed-unselected-root';
		$database->library_version_rows[8081]['source_metadata'] = '{malformed-root-subtitle-json';
		$database->library_version_rows[1002]['source_value']    = 'changed-unselected-auxiliary-caption';
		$database->library_version_rows[6003]['source_value']    = 'changed-unselected-secondary-media';
		$database->library_version_rows[1001]['source_metadata'] = '{malformed-selected-metadata-json';
	}
);
$unselected_version_reads                              = array_column( array_filter( $unselected_tolerance_database->admission_reads, static fn( $read ) => 'version' === $read['kind'] ), 'target' );
foreach ( array( 8080, 8081, 1002, 6003 ) as $unselected_version_id ) {
	assert_lms_library_import( ! in_array( $unselected_version_id, $unselected_version_reads, true ), "unselected version {$unselected_version_id} entered the scalar selected-pin lockset" );
}

$promoted_unselected_primary_item = $unselected_version_item;
lms_library_import_assert_candidate_rejection(
	$promoted_unselected_primary_item,
	'current unselected primary promotion changes the selected file',
	'course_import_reference_changed',
	409,
	$expected_admission_version_ids,
	$expected_admission_candidate_item_ids,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_version_rows[6003]['is_primary'] = 1;
	}
);

lms_library_import_assert_candidate_rejection(
	$admission_item,
	'new preferred current main changes the selected file',
	'course_import_reference_changed',
	409,
	$expected_admission_version_ids,
	$expected_admission_candidate_item_ids,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->seed_library_version(
			1099,
			lms_library_import_fixture_storage_version(
				10,
				lms_library_import_media_version(
					1099,
					array(
						'is_primary'        => 1,
						'source_value'      => 'new-preferred-current-main',
						'original_filename' => 'new-preferred-current-main.mp4',
					)
				)
			)
		);
	}
);

lms_library_import_assert_candidate_rejection(
	$admission_item,
	'selected current file missing from the full candidate set changes the reference',
	'course_import_reference_changed',
	409,
	$expected_admission_version_ids,
	$expected_admission_candidate_item_ids,
	array( 'candidates:10' => array( 'rows' => array() ) )
);

$empty_auxiliary_item = $admission_item;
$empty_auxiliary_item['structure'][0]['structure'][0]['auxiliary'][0]['versions'] = array();
$empty_auxiliary_version_ids = array_values( array_diff( $expected_admission_version_ids, array( 1401 ) ) );
lms_library_import_assert_candidate_rejection(
	$empty_auxiliary_item,
	'new current primary acquired by a previously empty auxiliary',
	'course_import_reference_changed',
	409,
	$empty_auxiliary_version_ids,
	$expected_admission_candidate_item_ids,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->seed_library_version(
			1499,
			lms_library_import_fixture_storage_version(
				14,
				lms_library_import_media_version(
					1499,
					array(
						'source_value'      => 'newly-acquired-current-main',
						'original_filename' => 'newly-acquired-current-main.mp4',
					)
				)
			)
		);
	}
);

lms_library_import_assert_media_admission_success(
	$empty_auxiliary_item,
	'empty current candidate set is a valid no-media choice',
	$empty_auxiliary_version_ids
);

lms_library_import_assert_candidate_rejection(
	$admission_item,
	'new current subtitle winner changes a consumed caption',
	'course_import_reference_changed',
	409,
	$expected_admission_version_ids,
	$expected_admission_candidate_item_ids,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->seed_library_version(
			6004,
			lms_library_import_fixture_storage_version(
				60,
				lms_library_import_media_version(
					6004,
					array(
						'version_role'      => 'subtitle',
						'source_value'      => 'new-current-caption',
						'original_filename' => 'new-current-caption.vtt',
						'is_primary'        => 1,
					)
				)
			)
		);
	}
);

$empty_caption_item = $admission_item;
$empty_caption_item['structure'][0]['structure'][0]['versions'] = array( $admission_item['structure'][0]['structure'][0]['versions'][0] );
$empty_caption_version_ids                                      = array_values( array_diff( $expected_admission_version_ids, array( 4002 ) ) );
lms_library_import_assert_candidate_rejection(
	$empty_caption_item,
	'new current subtitle acquired by a previously captionless occurrence',
	'course_import_reference_changed',
	409,
	$empty_caption_version_ids,
	$expected_admission_candidate_item_ids,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->seed_library_version(
			4004,
			lms_library_import_fixture_storage_version(
				40,
				lms_library_import_media_version(
					4004,
					array(
						'version_role'      => 'subtitle',
						'source_value'      => 'new-current-occurrence-caption',
						'original_filename' => 'new-current-occurrence-caption.vtt',
					)
				)
			)
		);
	}
);

$timeline_caption_item = $admission_item;
$timeline_caption_item['structure'][0]['versions'][0]['timeline_group'] = 'cut-v2';
$timeline_caption_item['structure'][0]['versions'][1]['timeline_group'] = 'cut-v2';
lms_library_import_assert_media_admission_success(
	$timeline_caption_item,
	'preferred subtitle on an incompatible timeline does not replace the compatible caption',
	$expected_admission_version_ids,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->seed_library_version(
			6003,
			lms_library_import_fixture_storage_version(
				60,
				lms_library_import_media_version(
					6003,
					array(
						'version_role'      => 'subtitle',
						'timeline_group'    => 'original',
						'source_value'      => 'incompatible-current-caption',
						'original_filename' => 'incompatible-current-caption.vtt',
						'is_primary'        => 1,
					)
				)
			)
		);
	}
);
lms_library_import_assert_candidate_rejection(
	$timeline_caption_item,
	'new preferred subtitle on the compatible file timeline changes the consumed caption',
	'course_import_reference_changed',
	409,
	$expected_admission_version_ids,
	$expected_admission_candidate_item_ids,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->seed_library_version(
			6004,
			lms_library_import_fixture_storage_version(
				60,
				lms_library_import_media_version(
					6004,
					array(
						'version_role'      => 'subtitle',
						'timeline_group'    => 'cut-v2',
						'source_value'      => 'compatible-current-caption',
						'original_filename' => 'compatible-current-caption.vtt',
						'is_primary'        => 1,
					)
				)
			)
		);
	}
);

$unready_candidate_item                               = $admission_item;
$unready_candidate_item['auxiliary'][0]['versions'][] = lms_library_import_media_version(
	1003,
	array(
		'readiness_status'  => 'processing',
		'is_primary'        => 1,
		'source_value'      => 'processing-current-main',
		'original_filename' => 'processing-current-main.mp4',
	)
);
lms_library_import_assert_candidate_rejection(
	$unready_candidate_item,
	'unready candidate made ready changes the selected file',
	'course_import_reference_changed',
	409,
	$expected_admission_version_ids,
	$expected_admission_candidate_item_ids,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_version_rows[1003]['readiness_status'] = 'ready';
	}
);

$conflicting_duplicate_descriptors                             = $admission_item;
$conflicting_duplicate_descriptors['auxiliary'][1]['versions'] = array(
	lms_library_import_media_version(
		1003,
		array(
			'source_value'      => 'conflicting-duplicate-descriptor-file',
			'original_filename' => 'conflicting-duplicate-descriptor-file.mp4',
		)
	),
);
$conflicting_duplicate_version_ids                             = array_merge( $expected_admission_version_ids, array( 1003 ) );
sort( $conflicting_duplicate_version_ids, SORT_NUMERIC );
lms_library_import_assert_candidate_rejection(
	$conflicting_duplicate_descriptors,
	'repeated item descriptors independently match the current media winner',
	'course_import_reference_changed',
	409,
	$conflicting_duplicate_version_ids,
	$expected_admission_candidate_item_ids
);

$unselected_current_change = lms_library_import_assert_media_admission_success(
	$unselected_version_item,
	'irrelevant fields on an unselected current candidate may change',
	$expected_admission_version_ids,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_version_rows[6003]['source_value']      = 'changed-unselected-but-still-valid';
		$database->library_version_rows[6003]['original_filename'] = 'changed-unselected-but-still-valid.mp4';
	}
);
$candidate_read_items      = array_column( array_filter( $unselected_current_change->admission_reads, static fn( $read ) => 'candidates' === $read['kind'] ), 'target' );
assert_lms_library_import( $expected_admission_candidate_item_ids === $candidate_read_items, 'unselected candidate change did not use one current read per consumed non-root item' );

$candidate_row_for_malformed = lms_library_import_fixture_storage_version( 10, $admission_item['auxiliary'][0]['versions'][0] );
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'failed current candidate query result is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array( 'candidates:10' => array( 'result' => false ) )
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'malformed outer current candidate result is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array( 'candidates:10' => array( 'result' => new stdClass() ) )
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'non-array current candidate row is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array( 'candidates:10' => array( 'rows' => array( 'malformed candidate row' ) ) )
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'wrong-owner current candidate row is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array( 'candidates:10' => array( 'rows' => array( array_merge( $candidate_row_for_malformed, array( 'item_id' => 999 ) ) ) ) )
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'non-positive current candidate identity is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array( 'candidates:10' => array( 'rows' => array( array_merge( $candidate_row_for_malformed, array( 'id' => 0 ) ) ) ) )
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'duplicate current candidate row identity is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array( 'candidates:10' => array( 'rows' => array( $candidate_row_for_malformed, $candidate_row_for_malformed ) ) )
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'missing column on an unselected current candidate is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		unset( $database->library_version_rows[1002]['source_metadata'] );
	}
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'non-scalar field on an unselected current candidate is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_version_rows[1002]['source_value'] = array( 'malformed candidate locator' );
	}
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'thrown current candidate read is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array( 'candidates:10' => array( 'throw' => true ) )
);
lms_library_import_assert_candidate_rejection(
	$admission_item,
	'diagnostic current candidate read is unavailable',
	'course_import_reference_unavailable',
	503,
	$expected_admission_version_ids,
	array( 10 ),
	array( 'candidates:10' => array( 'diagnostic' => 'fixture candidate read diagnostic' ) )
);

foreach ( $missing_item_ids as $label => $item_id ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		array(),
		array(),
		$suppression,
		static function ( IARF_Library_Import_Test_DB $database ) use ( $item_id ): void {
			unset( $database->library_item_rows[ $item_id ] );
		}
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, "missing {$label}", 'course_import_reference_changed', 409, $suppression );
	assert_lms_library_import( in_array( $item_id, array_column( array_filter( $database->admission_reads, static fn( $read ) => 'item' === $read['kind'] ), 'target' ), true ), "missing {$label} did not attempt its exact row lookup" );
}

$missing_selected_versions = array(
	'session file version'     => 6001,
	'session subtitle version' => 6002,
);
foreach ( $missing_selected_versions as $label => $version_id ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		array(),
		array(),
		$suppression,
		static function ( IARF_Library_Import_Test_DB $database ) use ( $version_id ): void {
			unset( $database->library_version_rows[ $version_id ] );
		}
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, "missing selected {$label}", 'course_import_reference_changed', 409, $suppression );
	assert_lms_library_import( in_array( $version_id, array_column( array_filter( $database->admission_reads, static fn( $read ) => 'version' === $read['kind'] ), 'target' ), true ), "missing selected {$label} did not attempt its exact row lookup" );
}

$session_file_storage      = lms_library_import_fixture_storage_version( 60, $admission_item['structure'][0]['versions'][0] );
$session_subtitle_storage  = lms_library_import_fixture_storage_version( 60, $admission_item['structure'][0]['versions'][1] );
$version_reference_changes = array(
	'wrong selected version owner' => array(
		'id'              => 6001,
		'row'             => array_merge( $session_file_storage, array( 'item_id' => 999 ) ),
		'expected_error'  => 'course_import_reference_changed',
		'expected_status' => 409,
	),
	'selected version not ready'   => array(
		'id'              => 6001,
		'row'             => array_merge( $session_file_storage, array( 'readiness_status' => 'processing' ) ),
		'expected_error'  => 'course_import_reference_changed',
		'expected_status' => 409,
	),
	'subtitle role mismatch'       => array(
		'id'              => 6002,
		'row'             => array_merge( $session_subtitle_storage, array( 'version_role' => 'main' ) ),
		'expected_error'  => 'course_import_reference_changed',
		'expected_status' => 409,
	),
	'file role is subtitle'        => array(
		'id'              => 6001,
		'row'             => array_merge( $session_file_storage, array( 'version_role' => 'subtitle' ) ),
		'expected_error'  => 'course_import_reference_changed',
		'expected_status' => 409,
	),
);
foreach ( $version_reference_changes as $label => $case ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		array(
			'version:' . $case['id'] => array( 'row' => $case['row'] ),
		),
		array(),
		$suppression
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, $case['expected_error'], $case['expected_status'], $suppression );
}

$malformed_read_cases = array(
	'malformed item row'           => array(
		'control_key' => 'item:40',
		'control'     => array( 'row' => 'malformed item row' ),
	),
	'wrong returned version ID'    => array(
		'control_key' => 'version:6001',
		'control'     => array(
			'row' => lms_library_import_fixture_storage_version(
				60,
				array_merge( $admission_item['structure'][0]['versions'][0], array( 'id' => 6999 ) )
			),
		),
	),
	'fresh item lookup diagnostic' => array(
		'control_key' => 'item:40',
		'control'     => array( 'diagnostic' => 'fixture fresh item lookup diagnostic' ),
	),
	'throwing version lookup'      => array(
		'control_key' => 'version:6001',
		'control'     => array( 'throw' => true ),
	),
);
foreach ( $malformed_read_cases as $label => $case ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		array( $case['control_key'] => $case['control'] ),
		array(),
		$suppression
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, 'course_import_reference_unavailable', 503, $suppression );
}

$engine_failure_cases = array(
	'items engine is non-InnoDB'       => array(
		'overrides' => array( 'items' => 'MyISAM' ),
		'controls'  => array(),
	),
	'versions engine is non-InnoDB'    => array(
		'overrides' => array( 'item_versions' => 'MyISAM' ),
		'controls'  => array(),
	),
	'items engine is unknown'          => array(
		'overrides' => array( 'items' => null ),
		'controls'  => array(),
	),
	'fresh engine metadata diagnostic' => array(
		'overrides' => array(),
		'controls'  => array(
			'engine:items' => array(
				'result'     => 'InnoDB',
				'diagnostic' => 'fixture fresh engine diagnostic',
			),
		),
	),
	'throwing engine metadata lookup'  => array(
		'overrides' => array(),
		'controls'  => array( 'engine:item_versions' => array( 'throw' => true ) ),
	),
);
foreach ( $engine_failure_cases as $label => $case ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		$case['controls'],
		$case['overrides'],
		$suppression
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, 'course_import_reference_unavailable', 503, $suppression );
	assert_lms_library_import( ! empty( array_filter( $database->admission_reads, static fn( $read ) => 'engine' === $read['kind'] ) ), "{$label} did not attempt its ENGINE metadata read" );
}

$malformed_node_item = $admission_item;
$malformed_node_item['structure'][0]['structure'][0]['auxiliary'][0]['id'] = 0;
$malformed_node_suppression = 0 === $admission_case_index % 2;
++$admission_case_index;
[ $result, $database ] = lms_library_import_run_admission_case( $malformed_node_item, array(), array(), $malformed_node_suppression );
++$GLOBALS['library_import_admission_cases'];
lms_library_import_assert_admission_rejection( $result, $database, 'malformed non-positive node ID', 'course_import_reference_changed', 409, $malformed_node_suppression, false );

$root_security_drift_cases = array(
	'root unpublished'    => array( 'status' => 'draft' ),
	'root private'        => array( 'visibility' => 'private' ),
	'root unlisted'       => array( 'is_unlisted' => 1 ),
	'root recommendation' => array( 'is_recommendation' => 1 ),
	'root members-only'   => array( 'access_level' => 'members_only' ),
);
foreach ( $root_security_drift_cases as $label => $changes ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		array(),
		array(),
		$suppression,
		static function ( IARF_Library_Import_Test_DB $database ) use ( $changes ): void {
			$database->library_item_rows[80] = array_merge( $database->library_item_rows[80], $changes );
		}
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, 'course_import_reference_changed', 409, $suppression );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), $label );
	lms_library_import_assert_no_authority_calls( $label );
}

$nested_security_drift_cases = array(
	'child draft status'                    => array( 60, 'status', 'draft' ),
	'occurrence private visibility'         => array( 40, 'visibility', 'private' ),
	'session auxiliary members-only access' => array( 20, 'access_level', 'members_only' ),
	'occurrence auxiliary unlisted'         => array( 14, 'is_unlisted', 1 ),
	'course auxiliary recommendation'       => array( 10, 'is_recommendation', 1 ),
);
foreach ( $nested_security_drift_cases as $label => $change ) {
	[ $item_id, $field, $value ] = $change;
	$suppression                 = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		array(),
		array(),
		$suppression,
		static function ( IARF_Library_Import_Test_DB $database ) use ( $item_id, $field, $value ): void {
			$database->library_item_rows[ $item_id ][ $field ] = $value;
		}
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, 'course_import_reference_changed', 409, $suppression );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), $label );
	lms_library_import_assert_no_authority_calls( $label );
}

$inconsistent_duplicate_item                                 = $admission_item;
$inconsistent_duplicate_item['auxiliary'][1]['access_level'] = 'members_only';
$duplicate_security_suppression                              = 0 === $admission_case_index % 2;
++$admission_case_index;
[ $result, $database ] = lms_library_import_run_admission_case( $inconsistent_duplicate_item, array(), array(), $duplicate_security_suppression );
++$GLOBALS['library_import_admission_cases'];
lms_library_import_assert_admission_rejection( $result, $database, 'inconsistent duplicate item security snapshot', 'course_import_reference_changed', 409, $duplicate_security_suppression );
lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), 'inconsistent duplicate item security snapshot' );
lms_library_import_assert_no_authority_calls( 'inconsistent duplicate item security snapshot' );

$missing_snapshot_item = $admission_item;
unset( $missing_snapshot_item['access_level'] );
$missing_snapshot_suppression = 0 === $admission_case_index % 2;
++$admission_case_index;
[ $result, $database ] = lms_library_import_run_admission_case(
	$missing_snapshot_item,
	array(),
	array(),
	$missing_snapshot_suppression,
	static function (): void {
		$GLOBALS['library_import_security_enrichment'] = false;
	}
);
++$GLOBALS['library_import_admission_cases'];
lms_library_import_assert_admission_rejection( $result, $database, 'missing item security snapshot field', 'course_import_reference_unavailable', 503, $missing_snapshot_suppression );
lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), 'missing item security snapshot field' );
lms_library_import_assert_no_authority_calls( 'missing item security snapshot field' );

$malformed_snapshot_item                 = $admission_item;
$malformed_snapshot_item['access_level'] = array( 'members_only' );
$malformed_snapshot_suppression          = 0 === $admission_case_index % 2;
++$admission_case_index;
[ $result, $database ] = lms_library_import_run_admission_case(
	$malformed_snapshot_item,
	array(),
	array(),
	$malformed_snapshot_suppression,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['access_level'] = 'public';
	}
);
++$GLOBALS['library_import_admission_cases'];
lms_library_import_assert_admission_rejection( $result, $database, 'malformed item security snapshot field', 'course_import_reference_unavailable', 503, $malformed_snapshot_suppression );
lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), 'malformed item security snapshot field' );
lms_library_import_assert_no_authority_calls( 'malformed item security snapshot field' );

$malformed_current_cases = array(
	'missing locked access field'       => static function ( IARF_Library_Import_Test_DB $database ): void {
		unset( $database->library_item_rows[80]['access_level'] );
	},
	'malformed locked visibility field' => static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['visibility'] = array( 'private' );
	},
);
foreach ( $malformed_current_cases as $label => $mutate ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case( $admission_item, array(), array(), $suppression, $mutate );
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, 'course_import_reference_unavailable', 503, $suppression );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), $label );
	lms_library_import_assert_no_authority_calls( $label );
}

$root_title_drift                     = $admission_item;
$root_title_drift['content_revision'] = 17;
lms_library_import_assert_metadata_rejection(
	$root_title_drift,
	'root title drift despite unchanged supplied revision',
	'course_import_reference_changed',
	409,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['content_revision'] = 17;
		$database->library_item_rows[80]['title']            = addslashes( 'Changed admission course' );
	}
);

$root_description_drift = $admission_item;
lms_library_import_assert_metadata_rejection(
	$root_description_drift,
	'root description drift',
	'course_import_reference_changed',
	409,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['description'] = addslashes( 'Changed description' );
	}
);

// The description comparison applies the allow-list to both sides (Library
// 1.7.183), but markup the allow-list keeps remains content. A description
// differing only by kept markup is still changed, in either direction; a
// flattening pass would wrongly admit both.
foreach ( array(
	'prepared description kept markup against stored text' => array( '<b>' . $admission_item['description'] . '</b>', $admission_item['description'] ),
	'stored description kept markup against prepared text' => array( $admission_item['description'], '<b>' . $admission_item['description'] . '</b>' ),
) as $case_name => $descriptions ) {
	[ $prepared_description, $stored_description ] = $descriptions;
	$kept_markup_description_item                   = $admission_item;
	$kept_markup_description_item['description']    = $prepared_description;
	lms_library_import_assert_metadata_rejection(
		$kept_markup_description_item,
		$case_name,
		'course_import_reference_changed',
		409,
		static function ( IARF_Library_Import_Test_DB $database ) use ( $stored_description ): void {
			$database->library_item_rows[80]['description'] = addslashes( $stored_description );
		}
	);
}

$root_cover_drift = $admission_item;
lms_library_import_assert_metadata_rejection(
	$root_cover_drift,
	'root thumbnail path drift',
	'course_import_reference_changed',
	409,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['thumbnail_path'] = 'covers/replacement.png';
	}
);

$root_type_drift               = $admission_item;
$root_type_drift['extra_data'] = array( 'lms_course_type' => 'live' );
lms_library_import_assert_metadata_rejection(
	$root_type_drift,
	'root effective LMS course type drift',
	'course_import_reference_changed',
	409,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = '{"lms_course_type":"self-paced"}';
	}
);

$metadata_drift_cases = array(
	'session title drift'         => array( 60, 'title', addslashes( 'Changed session' ) ),
	'session description drift'   => array( 60, 'description', addslashes( 'Changed session description' ) ),
	'session date drift'          => array( 60, 'date_display', '2026-10-04 09:00:00' ),
	'occurrence title drift'      => array( 40, 'title', addslashes( 'Changed occurrence' ) ),
	'occurrence date drift'       => array( 40, 'date_display', '2026-10-05 09:00:00' ),
	'auxiliary title drift'       => array( 10, 'title', addslashes( 'Changed auxiliary' ) ),
	'auxiliary description drift' => array( 10, 'description', addslashes( 'Changed auxiliary description' ) ),
);
foreach ( $metadata_drift_cases as $case_name => $change ) {
	[ $item_id, $field, $value ] = $change;
	lms_library_import_assert_metadata_rejection(
		$admission_item,
		$case_name,
		'course_import_reference_changed',
		409,
		static function ( IARF_Library_Import_Test_DB $database ) use ( $item_id, $field, $value ): void {
			$database->library_item_rows[ $item_id ][ $field ] = $value;
		}
	);
}

$conflicting_auxiliary_snapshot                          = $admission_item;
$conflicting_auxiliary_snapshot['auxiliary'][1]['title'] = 'Conflicting duplicate title';
lms_library_import_assert_metadata_rejection(
	$conflicting_auxiliary_snapshot,
	'conflicting duplicate auxiliary title snapshot',
	'course_import_reference_changed',
	409
);

$missing_metadata_rows = array(
	'missing current root title'       => array( 80, 'title' ),
	'missing current root description' => array( 80, 'description' ),
	'missing current root thumbnail'   => array( 80, 'thumbnail_path' ),
	'missing current session date'     => array( 60, 'date_display' ),
);
foreach ( $missing_metadata_rows as $case_name => $missing ) {
	[ $item_id, $field ] = $missing;
	lms_library_import_assert_metadata_rejection(
		$admission_item,
		$case_name,
		'course_import_reference_unavailable',
		503,
		static function ( IARF_Library_Import_Test_DB $database ) use ( $item_id, $field ): void {
			unset( $database->library_item_rows[ $item_id ][ $field ] );
		}
	);
}

$malformed_current_metadata = array(
	'malformed current description' => static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['description'] = array( 'malformed' );
	},
	'malformed current extra data'  => static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = array( 'lms_course_type' => 'live' );
	},
	'malformed current course type' => static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = '{"lms_course_type":7}';
	},
);
foreach ( $malformed_current_metadata as $case_name => $mutate ) {
	lms_library_import_assert_metadata_rejection(
		$admission_item,
		$case_name,
		'course_import_reference_unavailable',
		503,
		$mutate
	);
}

$malformed_snapshot_title          = $admission_item;
$malformed_snapshot_title['title'] = 7;
lms_library_import_assert_metadata_rejection(
	$malformed_snapshot_title,
	'malformed numeric snapshot title',
	'course_import_reference_unavailable',
	503,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['title'] = addslashes( 'Admission course' );
	}
);

$malformed_snapshot_date                                 = $admission_item;
$malformed_snapshot_date['structure'][0]['date_display'] = 123;
lms_library_import_assert_metadata_rejection(
	$malformed_snapshot_date,
	'malformed snapshot session date',
	'course_import_reference_unavailable',
	503,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[60]['date_display'] = '';
	}
);

$malformed_snapshot_extra_data               = $admission_item;
$malformed_snapshot_extra_data['extra_data'] = 7;
lms_library_import_assert_metadata_rejection(
	$malformed_snapshot_extra_data,
	'malformed numeric snapshot extra data',
	'course_import_reference_unavailable',
	503,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = '{}';
	}
);

$malformed_snapshot_type               = $admission_item;
$malformed_snapshot_type['extra_data'] = array( 'lms_course_type' => 7 );
lms_library_import_assert_metadata_rejection(
	$malformed_snapshot_type,
	'malformed snapshot LMS course type',
	'course_import_reference_unavailable',
	503,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = '{}';
	}
);

$slash_metadata_item                                 = $admission_item;
$slash_metadata_item['title']                        = "O'Reilly\\course";
$slash_metadata_item['description']                  = "A reader's path is C:\\Library\\Texts.";
$slash_metadata_item['thumbnail_path']               = 'covers/course\\cover.png';
$slash_metadata_item['content_revision']             = 88;
$slash_metadata_item['extra_data']                   = array(
	'lms_course_type' => 'LIVE',
	'internal_flag'   => 'snapshot value',
);
$slash_metadata_item['structure'][0]['title']        = "Session's \\title";
$slash_metadata_item['structure'][0]['description']  = "Session's \\description";
$slash_metadata_item['structure'][0]['date_display'] = '2026-10-03 09:15:00';
$slash_metadata_item['structure'][0]['structure'][0]['title']        = "Occurrence's \\title";
$slash_metadata_item['structure'][0]['structure'][0]['description']  = "Occurrence's \\description";
$slash_metadata_item['structure'][0]['structure'][0]['date_display'] = '2026-10-04 09:15:00';
$slash_metadata_item['auxiliary'][0]['title']                        = "Course file's \\title";
$slash_metadata_item['auxiliary'][0]['description']                  = "Course file's \\description";
$slash_metadata_item['auxiliary'][1]                                 = $slash_metadata_item['auxiliary'][0];
$slash_metadata_item['structure'][0]['auxiliary'][0]['title']        = "Session file's \\title";
$slash_metadata_item['structure'][0]['auxiliary'][0]['description']  = "Session file's \\description";
$slash_metadata_item['structure'][0]['structure'][0]['auxiliary'][0]['title']       = "Occurrence file's \\title";
$slash_metadata_item['structure'][0]['structure'][0]['auxiliary'][0]['description'] = "Occurrence file's \\description";
lms_library_import_assert_metadata_success(
	$slash_metadata_item,
	'unchanged slashed text with recognized equivalent course type and irrelevant JSON differences',
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = '{"lms_course_type":"live","internal_flag":"storage value","unrelated":true}';
	}
);

foreach ( array( 'live', 'self-paced', 'webinar', 'series', 'event' ) as $course_type ) {
	$type_snapshot               = $admission_item;
	$type_snapshot['extra_data'] = array( 'lms_course_type' => strtoupper( $course_type ) );
	lms_library_import_assert_metadata_success(
		$type_snapshot,
		"recognized {$course_type} course type survives key sanitization",
		static function ( IARF_Library_Import_Test_DB $database ) use ( $course_type ): void {
			$database->library_item_rows[80]['extra_data'] = wp_json_encode( array( 'lms_course_type' => $course_type ) );
		}
	);
}

$invalid_type_snapshot               = $admission_item;
$invalid_type_snapshot['extra_data'] = array(
	'lms_course_type' => 'not-a-course-type',
	'internal_flag'   => 'snapshot value',
);
lms_library_import_assert_metadata_success(
	$invalid_type_snapshot,
	'invalid course type matches an absent effective override',
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = '{"storage_only":true}';
	}
);

$missing_extra_data_snapshot = $admission_item;
unset( $missing_extra_data_snapshot['extra_data'] );
lms_library_import_assert_metadata_success(
	$missing_extra_data_snapshot,
	'missing snapshot extra data matches current null',
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = null;
	}
);

$projected_extra_data_snapshot               = $admission_item;
$projected_extra_data_snapshot['extra_data'] = '{malformed json';
lms_library_import_assert_metadata_success(
	$projected_extra_data_snapshot,
	'malformed snapshot JSON and current JSON scalar project to no override',
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['extra_data'] = '"scalar"';
	}
);

$optional_null_snapshot                                 = $admission_item;
$optional_null_snapshot['description']                  = null;
$optional_null_snapshot['thumbnail_path']               = null;
$optional_null_snapshot['structure'][0]['description']  = null;
$optional_null_snapshot['structure'][0]['date_display'] = null;
$optional_null_snapshot['structure'][0]['structure'][0]['description']  = null;
$optional_null_snapshot['structure'][0]['structure'][0]['date_display'] = null;
lms_library_import_assert_metadata_success(
	$optional_null_snapshot,
	'optional null metadata matches empty storage values',
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['description']    = '';
		$database->library_item_rows[80]['thumbnail_path'] = '';
		$database->library_item_rows[60]['description']    = '';
		$database->library_item_rows[60]['date_display']   = '';
		$database->library_item_rows[40]['description']    = '';
		$database->library_item_rows[40]['date_display']   = '';
	}
);

lms_library_import_assert_metadata_success(
	$admission_item,
	'unused auxiliary dates and child thumbnail paths do not affect admission',
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['date_display'] = '2026-12-01';
		foreach ( array( 60, 40 ) as $item_id ) {
			$database->library_item_rows[ $item_id ]['thumbnail_path'] = "child/{$item_id}.png";
		}
		foreach ( array( 10, 20, 14 ) as $item_id ) {
			$database->library_item_rows[ $item_id ]['date_display']   = '2026-12-02';
			$database->library_item_rows[ $item_id ]['thumbnail_path'] = "auxiliary/{$item_id}.png";
		}
	}
);

$policy_cases = array(
	'root catalogue denial'           => array(
		'control' => array(
			'result' => array(
				'schema_version' => 1,
				'allowed'        => false,
				'operation'      => 'index',
				'subject'        => array(
					'kind' => 'item',
					'id'   => 80,
				),
				'principal'      => array( 'kind' => 'anonymous' ),
				'reason'         => array( 'code' => 'item_index_denied' ),
			),
		),
		'error'   => 'course_import_reference_changed',
		'status'  => 409,
	),
	'root catalogue query failure'    => array(
		'control' => array(
			'result' => array(
				'schema_version' => 1,
				'allowed'        => false,
				'operation'      => 'index',
				'subject'        => array(
					'kind' => 'item',
					'id'   => 80,
				),
				'principal'      => array( 'kind' => 'anonymous' ),
				'reason'         => array( 'code' => 'item_index_query_failed' ),
			),
		),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
	'malformed root allowed decision' => array(
		'control' => array(
			'result' => array(
				'schema_version' => 1,
				'allowed'        => 'true',
				'operation'      => 'index',
				'subject'        => array(
					'kind' => 'item',
					'id'   => 80,
				),
				'principal'      => array( 'kind' => 'anonymous' ),
				'reason'         => array( 'code' => 'item_index_allowed' ),
			),
		),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
	'root catalogue policy error'     => array(
		'control' => array( 'result' => new WP_Error( 'fixture_policy_failure', 'Fixture policy failure.' ) ),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
	'throwing root catalogue policy'  => array(
		'control' => array( 'throw' => true ),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
	'fresh root catalogue diagnostic' => array(
		'control' => array(
			'result'     => array(
				'schema_version' => 1,
				'allowed'        => true,
				'operation'      => 'index',
				'subject'        => array(
					'kind' => 'item',
					'id'   => 80,
				),
				'principal'      => array( 'kind' => 'anonymous' ),
				'reason'         => array( 'code' => 'item_index_allowed' ),
			),
			'diagnostic' => 'fixture fresh root policy diagnostic',
		),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
);
foreach ( $policy_cases as $label => $case ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		array(),
		array(),
		$suppression,
		static function () use ( $case ): void {
			Free_Library_Policy_Service::configure( $case['control'] );
		}
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, $case['error'], $case['status'], $suppression );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), $label );
	lms_library_import_assert_edit_calls( $database, $expected_admission_item_ids, 7, $label );
	lms_library_import_assert_policy_call( $database, 80, $label );
}

$edit_helper_cases = array(
	'child edit denial'             => array(
		'control' => array( 'result' => false ),
		'error'   => 'course_import_not_allowed',
		'status'  => 403,
	),
	'malformed child edit decision' => array(
		'control' => array( 'result' => 'true' ),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
	'child edit policy error'       => array(
		'control' => array( 'result' => new WP_Error( 'fixture_edit_failure', 'Fixture edit failure.' ) ),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
	'throwing child edit policy'    => array(
		'control' => array( 'throw' => true ),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
	'fresh child edit diagnostic'   => array(
		'control' => array(
			'result'     => true,
			'diagnostic' => 'fixture fresh edit diagnostic',
		),
		'error'   => 'course_import_reference_unavailable',
		'status'  => 503,
	),
);
foreach ( $edit_helper_cases as $label => $case ) {
	$suppression = 0 === $admission_case_index % 2;
	++$admission_case_index;
	[ $result, $database ] = lms_library_import_run_admission_case(
		$admission_item,
		array(),
		array(),
		$suppression,
		static function () use ( $case ): void {
			$GLOBALS['library_import_edit_controls'][60] = $case['control'];
		}
	);
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, $case['error'], $case['status'], $suppression );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, array(), $label );
	lms_library_import_assert_edit_calls( $database, null, 7, $label );
	$edit_ids = array_map(
		static function ( $call ): int {
			$row = lms_library_import_row_fields( $call['item'] );
			return (int) ( $row['id'] ?? 0 );
		},
		$GLOBALS['library_import_edit_calls']
	);
	assert_lms_library_import( in_array( 60, $edit_ids, true ), "{$label} did not reach the controlled child edit decision" );
	assert_lms_library_import( array() === Free_Library_Policy_Service::$calls, "{$label} called root catalogue policy after a child edit failure" );
}

$private_child_item                                      = $admission_item;
$private_child_item['structure'][0]['status']            = 'draft';
$private_child_item['structure'][0]['visibility']        = 'private';
$private_child_item['structure'][0]['access_level']      = 'members_only';
$private_child_item['structure'][0]['is_unlisted']       = true;
$private_child_item['structure'][0]['is_recommendation'] = '1';
$private_child_suppression                               = true;
++$admission_case_index;
[ $result, $database ] = lms_library_import_run_admission_case(
	$private_child_item,
	array(),
	array(),
	$private_child_suppression,
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_item_rows[80]['is_unlisted']       = '0';
		$database->library_item_rows[80]['is_recommendation'] = false;
		$database->library_item_rows[60]['is_unlisted']       = '1';
		$database->library_item_rows[60]['is_recommendation'] = 1;
	},
	23,
	91
);
++$GLOBALS['library_import_admission_cases'];
assert_lms_library_import( lms_library_import_imported( $result ), 'unchanged private, draft, unlisted, members-only child was rejected by the explicit allow fixture' );
lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, $expected_admission_version_ids, 'unchanged private child with binary flag representations', $expected_admission_candidate_item_ids );
assert_lms_library_import( array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE' ) === $database->transaction_queries, 'unchanged private child did not commit its owned import transaction' );
assert_lms_library_import( 23 === count( $database->rows ) && $database->rows === $database->committed_rows, 'unchanged private child did not persist its complete import atomically' );
assert_lms_library_import( ! $database->in_transaction && $private_child_suppression === $database->errors_suppressed && '' === $database->last_error, 'unchanged private child did not restore transaction, suppression, or diagnostic state' );
lms_library_import_assert_edit_calls( $database, $expected_admission_item_ids, 23, 'unchanged private child with a non-ambient importer principal' );
lms_library_import_assert_policy_call( $database, 80, 'unchanged private child with a non-ambient importer principal' );
assert_lms_library_import( 91 === get_current_user_id(), 'private-child import leaked the explicit importer principal into ambient state' );

// Root taxonomy admission: independently mutate prepared proof and current rows.
$type_rejections = array(
	'prepared missing terms' => array( 'prepared' => array( 'terms' => null ), 'status' => 503, 'last' => 'engine' ),
	'prepared missing type list' => array( 'prepared' => array( 'terms' => array() ), 'status' => 503, 'last' => 'engine' ),
	'prepared malformed type list' => array( 'types' => 'course', 'status' => 503, 'last' => 'engine' ),
	'prepared empty type list' => array( 'types' => array(), 'status' => 503, 'last' => 'engine' ),
	'prepared malformed term row' => array( 'types' => array( 'course' ), 'status' => 503, 'last' => 'engine' ),
	'prepared missing term identity' => array( 'types' => array( array( 'slug' => 'course' ) ), 'status' => 503, 'last' => 'engine' ),
	'prepared invalid term identity' => array( 'types' => array( array( 'term_id' => 0, 'slug' => 'course' ) ), 'status' => 503, 'last' => 'engine' ),
	'prepared malformed term identity' => array( 'types' => array( array( 'term_id' => array( 77 ), 'slug' => 'course' ) ), 'status' => 503, 'last' => 'engine' ),
	'prepared missing slug' => array( 'types' => array( array( 'term_id' => 77 ) ), 'status' => 503, 'last' => 'engine' ),
	'prepared malformed slug' => array( 'types' => array( array( 'term_id' => 77, 'slug' => array( 'course' ) ) ), 'status' => 503, 'last' => 'engine' ),
	'prepared nonexact slug' => array( 'types' => array( array( 'term_id' => 77, 'slug' => ' Course ' ) ), 'status' => 503, 'last' => 'engine' ),
	'prepared unsupported slug' => array( 'types' => array( array( 'term_id' => 77, 'slug' => 'book' ) ), 'status' => 503, 'last' => 'engine' ),
	'prepared multiple coherent types' => array( 'types' => array( array( 'term_id' => 77, 'slug' => 'course' ), array( 'term_id' => 78, 'slug' => 'webinar' ) ), 'status' => 409, 'last' => 'engine' ),
	'prepared incoherent public type' => array( 'types' => array( array( 'term_id' => 77, 'slug' => 'webinar' ) ), 'status' => 409, 'last' => 'engine' ),
	'current missing term' => array( 'key' => 'term:77', 'control' => array( 'result' => null ), 'status' => 409, 'last' => 'term' ),
	'current changed term slug' => array( 'key' => 'term:77', 'control' => array( 'row' => array( 'term_id' => 77, 'taxonomy' => 'type', 'slug' => 'webinar' ) ), 'status' => 409, 'last' => 'term' ),
	'current unsupported term slug' => array( 'key' => 'term:77', 'control' => array( 'row' => array( 'term_id' => 77, 'taxonomy' => 'type', 'slug' => 'book' ) ), 'status' => 409, 'last' => 'term' ),
	'current changed taxonomy' => array( 'key' => 'term:77', 'control' => array( 'row' => array( 'term_id' => 77, 'taxonomy' => 'category', 'slug' => 'course' ) ), 'status' => 409, 'last' => 'term' ),
	'current changed term identity' => array( 'key' => 'term:77', 'control' => array( 'row' => array( 'term_id' => 78, 'taxonomy' => 'type', 'slug' => 'course' ) ), 'status' => 409, 'last' => 'term' ),
	'current failed term read' => array( 'key' => 'term:77', 'control' => array( 'result' => false ), 'status' => 503, 'last' => 'term' ),
	'current malformed term read' => array( 'key' => 'term:77', 'control' => array( 'result' => (object) array( 'term_id' => 77 ) ), 'status' => 503, 'last' => 'term' ),
	'current missing term scalar' => array( 'key' => 'term:77', 'control' => array( 'row' => array( 'term_id' => 77, 'taxonomy' => 'type' ) ), 'status' => 503, 'last' => 'term' ),
	'current malformed term scalar' => array( 'key' => 'term:77', 'control' => array( 'row' => array( 'term_id' => 77, 'taxonomy' => array( 'type' ), 'slug' => 'course' ) ), 'status' => 503, 'last' => 'term' ),
	'current invalid term identity' => array( 'key' => 'term:77', 'control' => array( 'row' => array( 'term_id' => 0, 'taxonomy' => 'type', 'slug' => 'course' ) ), 'status' => 503, 'last' => 'term' ),
	'current blank term scalar' => array( 'key' => 'term:77', 'control' => array( 'row' => array( 'term_id' => 77, 'taxonomy' => 'type', 'slug' => '' ) ), 'status' => 503, 'last' => 'term' ),
	'current missing membership' => array( 'key' => 'membership:80', 'control' => array( 'rows' => array() ), 'status' => 409, 'last' => 'membership' ),
	'current null membership' => array( 'key' => 'membership:80', 'control' => array( 'result' => null ), 'status' => 503, 'last' => 'membership' ),
	'current failed membership' => array( 'key' => 'membership:80', 'control' => array( 'result' => false ), 'status' => 503, 'last' => 'membership' ),
	'current malformed membership collection' => array( 'key' => 'membership:80', 'control' => array( 'result' => (object) array() ), 'status' => 503, 'last' => 'membership' ),
	'current malformed membership row' => array( 'key' => 'membership:80', 'control' => array( 'rows' => array( 'bad row' ) ), 'status' => 503, 'last' => 'membership' ),
);
$membership_row = array( 'item_id' => 80, 'term_id' => 77, 'taxonomy' => 'type', 'slug' => 'course' );
foreach ( array(
	'wrong echoed root owner' => array( 'item_id' => 81 ),
	'invalid membership identity' => array( 'term_id' => 0 ),
	'malformed membership owner' => array( 'item_id' => array( 80 ) ),
	'malformed membership slug' => array( 'slug' => array( 'course' ) ),
	'null membership taxonomy' => array( 'taxonomy' => null ),
	'blank membership slug' => array( 'slug' => '' ),
) as $label => $fields ) {
	$type_rejections[ $label ] = array( 'key' => 'membership:80', 'control' => array( 'rows' => array( array_merge( $membership_row, $fields ) ) ), 'status' => 503, 'last' => 'membership' );
}
foreach ( array( 'item_id', 'term_id', 'taxonomy', 'slug' ) as $field ) {
	$row = $membership_row;
	unset( $row[ $field ] );
	$type_rejections[ "missing membership {$field}" ] = array( 'key' => 'membership:80', 'control' => array( 'rows' => array( $row ) ), 'status' => 503, 'last' => 'membership' );
}
foreach ( array(
	'different membership identity' => array( 'term_id' => 78 ),
	'different membership slug' => array( 'slug' => 'webinar' ),
	'unsupported membership slug' => array( 'slug' => 'book' ),
	'different membership taxonomy' => array( 'taxonomy' => 'category' ),
) as $label => $fields ) {
	$type_rejections[ $label ] = array( 'key' => 'membership:80', 'control' => array( 'rows' => array( array_merge( $membership_row, $fields ) ) ), 'status' => 409, 'last' => 'membership' );
}
$type_rejections['multiple current memberships'] = array( 'key' => 'membership:80', 'control' => array( 'rows' => array( $membership_row, array_merge( $membership_row, array( 'term_id' => 78, 'slug' => 'webinar' ) ) ) ), 'status' => 409, 'last' => 'membership' );
$type_rejections['duplicate current membership identity'] = array( 'key' => 'membership:80', 'control' => array( 'rows' => array( $membership_row, $membership_row ) ), 'status' => 503, 'last' => 'membership' );
foreach ( array( 'term:77' => 'term', 'membership:80' => 'membership', 'engine:terms' => 'engine', 'engine:term_relationships' => 'engine' ) as $key => $last ) {
	foreach ( array( 'diagnostic' => array( 'diagnostic' => 'Injected immediate diagnostic.' ), 'malformed diagnostic' => array( 'diagnostic' => array( 'malformed' ) ), 'throw' => array( 'throw' => true ) ) as $kind => $control ) {
		$type_rejections[ "{$key} {$kind}" ] = array( 'key' => $key, 'control' => $control, 'status' => 503, 'last' => $last );
	}
}
foreach ( array( 'terms', 'term_relationships' ) as $table ) {
	foreach ( array( 'nontransactional' => 'MyISAM', 'missing' => null, 'malformed' => array( 'InnoDB' ) ) as $kind => $engine ) {
		$type_rejections[ "{$table} {$kind} engine" ] = array( 'engines' => array( $table => $engine ), 'status' => 503, 'last' => 'engine' );
	}
}
foreach ( $type_rejections as $label => $case ) {
	$item = array_merge( $admission_item, $case['prepared'] ?? array() );
	if ( array_key_exists( 'types', $case ) ) {
		$item['terms']['type'] = $case['types'];
	}
	$suppression = 0 === $admission_case_index++ % 2;
	[ $result, $database ] = lms_library_import_run_admission_case( $item, isset( $case['key'] ) ? array( $case['key'] => $case['control'] ) : array(), $case['engines'] ?? array(), $suppression );
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, 409 === $case['status'] ? 'course_import_reference_changed' : 'course_import_reference_unavailable', $case['status'], $suppression );
	lms_library_import_assert_no_authority_calls( $label );
	assert_lms_library_import( 7 === get_current_user_id(), "{$label} changed the ambient principal" );
	$reads = $database->admission_reads;
	assert_lms_library_import( end( $reads )['kind'] === $case['last'], "{$label} continued reads after its immediate failure diagnostic" );
}

// Drive actual independent taxonomy state, rather than only controlled result overrides.
foreach ( array( 'replaced relationship', 'ambiguous assigned types' ) as $label ) {
	[ $result, $database ] = lms_library_import_run_admission_case( $admission_item, array(), array(), false, static function ( IARF_Library_Import_Test_DB $database ) use ( $label ): void {
		$database->library_term_rows[78] = array( 'term_id' => 78, 'taxonomy' => 'type', 'slug' => 'webinar' );
		$database->library_type_relationships = array( array( 'item_id' => 80, 'term_id' => 78 ) );
		if ( 'ambiguous assigned types' === $label ) {
			$database->library_type_relationships[] = array( 'item_id' => 80, 'term_id' => 77 );
		}
	} );
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, 'course_import_reference_changed', 409, false );
	lms_library_import_assert_no_authority_calls( $label );
}

foreach ( array(
	'course' => array( 'title' => 'Ordinary course', 'expected' => 'self-paced' ),
	'webinar' => array( 'title' => 'Ordinary discussion', 'expected' => 'webinar' ),
	'event-recording' => array( 'title' => 'Ordinary recording', 'expected' => 'event' ),
	'course title fallback' => array( 'title' => 'A webinar discussion', 'expected' => 'webinar' ),
	'course explicit override' => array( 'title' => 'A webinar discussion', 'expected' => 'live', 'extra_data' => array( 'lms_course_type' => 'live' ) ),
) as $label => $case ) {
	$item = $admission_item;
	$slug = in_array( $label, IARF_LMS_Library_Import_Eligibility::SUPPORTED_TYPES, true ) ? $label : 'course';
	$item['type_slug'] = $slug;
	$item['title'] = $case['title'];
	$item['extra_data'] = $case['extra_data'] ?? array();
	$item['terms']['type'] = array( (object) array( 'term_id' => '77', 'slug' => $slug, 'name' => array( 'unconsumed' ) ) );
	$item['terms']['category'] = array( array( 'term_id' => 88, 'slug' => 'arbitrary' ) );
	[ $result, $database ] = lms_library_import_run_admission_case( $item, array(), array(), true, static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_term_rows[77]['term_id'] = '77';
		$database->library_term_rows[77]['name'] = 'Changed name';
		$database->library_type_relationships[0] = array( 'item_id' => '80', 'term_id' => '77' );
		$database->library_term_rows[88] = array( 'term_id' => 88, 'taxonomy' => 'category', 'slug' => 'changed category' );
		$database->library_type_relationships[] = array( 'item_id' => 80, 'term_id' => 88 );
		$database->library_type_relationships[] = array( 'item_id' => 99, 'term_id' => 77 );
	}, 23, 91 );
	++$GLOBALS['library_import_admission_cases'];
	assert_lms_library_import( lms_library_import_imported( $result ), "{$label} rejected coherent numeric-string/object type proof or irrelevant taxonomy facts" );
	lms_library_import_assert_admission_readset( $database, $expected_admission_item_ids, $expected_admission_version_ids, $label, $expected_admission_candidate_item_ids );
	assert_lms_library_import( $case['expected'] === $database->rows[0]['data']['type'], "{$label} changed established course mapping" );
	assert_lms_library_import( array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE' ) === $database->transaction_queries && $database->rows === $database->committed_rows, "{$label} did not commit the entire import" );
	lms_library_import_assert_edit_calls( $database, $expected_admission_item_ids, 23, $label );
	lms_library_import_assert_policy_call( $database, 80, $label );
	assert_lms_library_import( 91 === get_current_user_id() && true === $database->errors_suppressed, "{$label} leaked principal or suppression state" );
}

// Ordered canonical credits have independent profile and membership preimages.
$credit_item = $admission_item;
$credit_item['authors'] = array(
	array( 'id' => 301, 'role' => 'instructor', 'display_name' => 'Root Credit' ),
	array( 'id' => 302, 'role' => 'organiser', 'display_name' => 'Organiser Credit' ),
);
$credit_item['structure'][0]['authors'] = array( array( 'author_id' => '303', 'role' => 'speaker', 'display_name' => "Child's \\credit" ) );
$credit_item['structure'][0]['structure'][0]['authors'] = array( array( 'id' => 304, 'role' => 'host', 'display_name' => 'Occurrence Credit' ) );
// The deeper node has the full shape the Library sends at every depth, so it is admitted like an occurrence.
$deep_credit_node                = $credit_item['structure'][0]['structure'][0];
$deep_credit_node['id']         = 42;
$deep_credit_node['authors']    = array( array( 'id' => 305, 'role' => 'author', 'display_name' => 'Deep Credit' ) );
$deep_credit_node['structure'] = array();
$deep_credit_node['auxiliary'] = array();
$deep_credit_node['versions']  = array();
$credit_item['structure'][0]['structure'][0]['structure'] = array( $deep_credit_node );
$credit_item['auxiliary'][0]['authors'] = array( array( 'id' => 399, 'role' => 'author', 'display_name' => 'Ignored auxiliary credit' ) );

/** Exercise exact finite credit refusal, owned rollback and pre-policy timing. */
function lms_library_import_credit_rejection( array $item, string $label, int $status, array $controls = array(), array $engines = array(), ?callable $mutate = null ): IARF_Library_Import_Test_DB {
	global $admission_case_index;
	$suppression = 0 === $admission_case_index++ % 2;
	[ $result, $database ] = lms_library_import_run_admission_case( $item, $controls, $engines, $suppression, $mutate );
	++$GLOBALS['library_import_admission_cases'];
	lms_library_import_assert_admission_rejection( $result, $database, $label, 409 === $status ? 'course_import_reference_changed' : 'course_import_reference_unavailable', $status, $suppression );
	lms_library_import_assert_no_authority_calls( $label );
	assert_lms_library_import( 7 === get_current_user_id(), "{$label} changed the ambient principal" );
	return $database;
}

/** Check accepted credit mapping and exact profile/membership readsets. */
function lms_library_import_credit_success( array $item, string $label, array $author_ids, array $item_ids, ?callable $mutate = null ): IARF_Library_Import_Test_DB {
	[ $result, $database ] = lms_library_import_run_admission_case( $item, array(), array(), true, $mutate, 23, 91 );
	++$GLOBALS['library_import_admission_cases'];
	assert_lms_library_import( lms_library_import_imported( $result ), "{$label} rejected coherent credits" );
	lms_library_import_assert_admission_precedes_write( $database, $label );
	assert_lms_library_import( array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE' ) === $database->transaction_queries && $database->rows === $database->committed_rows, "{$label} did not commit all imported rows" );
	assert_lms_library_import( $author_ids === array_column( array_filter( $database->admission_reads, static fn( $read ) => 'author' === $read['kind'] ), 'target' ), "{$label} locked unexpected profiles" );
	$admitted_profiles = IARF_LMS_Contributor_Service::$course_calls[0]['classification_profiles'];
	assert_lms_library_import( is_array( $admitted_profiles ) && $author_ids === array_keys( $admitted_profiles ), "{$label} did not forward the complete sorted admitted profile map" );
	foreach ( $author_ids as $author_id ) {
		assert_lms_library_import( IARF_LMS_Contributor_Classification_Admission::required_profile( $database->library_author_rows[ $author_id ], $author_id ) === $admitted_profiles[ $author_id ], "{$label} changed admitted raw classification facts" );
	}
	assert_lms_library_import( $item_ids === array_column( array_filter( $database->admission_reads, static fn( $read ) => 'credits' === $read['kind'] ), 'target' ), "{$label} read an unexpected credit scope" );
	assert_lms_library_import( 91 === get_current_user_id() && $database->errors_suppressed && ! $database->in_transaction, "{$label} leaked transaction, principal or suppression state" );
	return $database;
}

$database = lms_library_import_credit_success( $credit_item, 'root, organiser, child and deep credits omit auxiliary rosters', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ) );
assert_lms_library_import( array( 301, 303, 304, 305 ) === array_column( IARF_LMS_Contributor_Service::$course_calls[0]['contributors'], 'library_author_id' ) && array( 302 ) === array_column( IARF_LMS_Contributor_Service::$course_calls[0]['organisers'], 'library_author_id' ), 'credit admission changed course/organiser promotion or included auxiliary authors' );
assert_lms_library_import( "Child's \\credit" === IARF_LMS_Contributor_Service::$syllabus_calls[0]['contributors'][0]['display_name'], 'credit admission changed the child display transform' );

foreach ( array(
	'malformed prepared authors list' => 7,
	'null prepared authors list' => null,
	'malformed prepared author row' => array( 7 ),
	'missing prepared canonical identity' => array( array( 'role' => 'instructor' ) ),
	'negative prepared canonical identity' => array( array( 'id' => -1 ) ),
	'fractional prepared identity' => array( array( 'id' => 301.5 ) ),
	'malformed prepared identity' => array( array( 'id' => 'not-an-id' ) ),
	'malformed prepared role' => array( array( 'id' => 301, 'role' => 7 ) ),
	'malformed prepared display' => array( array( 'id' => 301, 'display_name' => 7 ) ),
	'negative prepared source index' => array( -1 => array( 'id' => 301 ) ),
	'malformed prepared source index' => array( 'credit' => array( 'id' => 301 ) ),
) as $label => $authors ) {
	$item = $credit_item;
	$item['authors'] = $authors;
	$database = lms_library_import_credit_rejection( $item, $label, 503 );
	assert_lms_library_import( array() === array_filter( $database->admission_reads, static fn( $read ) => in_array( $read['kind'], array( 'author', 'term', 'item', 'credits' ), true ) ), "{$label} began locks before completing prepared proof" );
}

$root_profile = array(
	'id'              => 301,
	'name'            => 'Root Credit',
	'author_type'     => 'custom',
	'entity_type'     => 'person',
	'network_user_id' => null,
	'slug'            => 'fixture-credit',
	'bio'             => '',
	'override_bio'    => null,
	'photo_path'      => null,
	'override_photo'  => null,
);
foreach ( array(
	'missing canonical author' => array( 'result' => null ),
	'failed canonical author read' => array( 'result' => false ),
	'malformed canonical author result' => array( 'result' => (object) $root_profile ),
	'missing echoed author identity' => array( 'row' => array( 'name' => 'Root Credit' ) ),
	'wrong echoed author identity' => array( 'row' => array_merge( $root_profile, array( 'id' => 306 ) ) ),
	'malformed canonical author name' => array( 'row' => array_merge( $root_profile, array( 'name' => null ) ) ),
	'missing canonical author name' => array( 'row' => array( 'id' => 301 ) ),
	'author diagnostic before resetting reads' => array( 'diagnostic' => 'Lock wait failed.' ),
	'author malformed diagnostic' => array( 'diagnostic' => array( 'bad' ) ),
	'author lock exception' => array( 'throw' => true ),
) as $label => $control ) {
	$database = lms_library_import_credit_rejection( $credit_item, $label, 'missing canonical author' === $label ? 409 : 503, array( 'author:301' => $control ) );
	assert_lms_library_import( 'author' === end( $database->admission_reads )['kind'], "{$label} continued after immediate profile failure" );
}

foreach ( array( 'name', 'slug', 'bio', 'override_bio', 'photo_path', 'override_photo' ) as $profile_field ) {
	$profile_input = $root_profile;
	unset( $profile_input[ $profile_field ] );
	$label    = 'missing complete canonical profile field ' . $profile_field;
	$database = lms_library_import_credit_rejection( $credit_item, $label, 503, array( 'author:301' => array( 'row' => $profile_input ) ) );
	assert_lms_library_import( 'author' === end( $database->admission_reads )['kind'], $label . ' continued after immediate profile failure' );
}
foreach ( array(
	'slug'            => array( null, false, 7 ),
	'bio'             => array( false, 7, array() ),
	'photo_path'      => array( false, 7 ),
	'override_bio'    => array( false, -1, '999999999999999999999999' ),
	'override_photo'  => array( false, -1, '999999999999999999999999' ),
) as $profile_field => $profile_values ) {
	foreach ( $profile_values as $profile_value ) {
		$profile_input                   = $root_profile;
		$profile_input[ $profile_field ] = $profile_value;
		$label                           = 'malformed complete canonical profile field ' . $profile_field;
		$database                        = lms_library_import_credit_rejection( $credit_item, $label, 503, array( 'author:301' => array( 'row' => $profile_input ) ) );
		assert_lms_library_import( 'author' === end( $database->admission_reads )['kind'], $label . ' continued after immediate profile failure' );
	}
}

$root_credit = array( 'id' => 1, 'item_id' => 80, 'author_id' => 301, 'author_role' => 'instructor', 'display_name' => 'Root Credit', 'sort_order' => 0 );
foreach ( array(
	'failed credit collection' => false,
	'null credit collection' => null,
	'malformed credit collection' => (object) array(),
	'non-list credit collection' => array( 'row' => $root_credit ),
	'malformed credit row' => array( 'bad row' ),
	'duplicate credit identities' => array( $root_credit, $root_credit ),
) as $label => $rows ) {
	lms_library_import_credit_rejection( $credit_item, $label, 503, array( 'credits:80' => array( 'result' => $rows ) ) );
}
foreach ( array( 'id', 'item_id', 'author_id', 'author_role', 'display_name', 'sort_order' ) as $field ) {
	$row = $root_credit;
	unset( $row[ $field ] );
	lms_library_import_credit_rejection( $credit_item, "missing credit {$field}", 503, array( 'credits:80' => array( 'rows' => array( $row ) ) ) );
}
foreach ( array(
	'invalid credit identity' => array( 'id' => 0 ),
	'wrong echoed credit owner' => array( 'item_id' => 81 ),
	'malformed author identity' => array( 'author_id' => array( 301 ) ),
	'invalid credit author identity' => array( 'author_id' => 0 ),
	'malformed credit role' => array( 'author_role' => 7 ),
	'malformed credit display' => array( 'display_name' => false ),
	'malformed credit sort order' => array( 'sort_order' => 'not-an-integer' ),
	'overflow credit sort order' => array( 'sort_order' => '92233720368547758080' ),
) as $label => $fields ) {
	lms_library_import_credit_rejection( $credit_item, $label, 503, array( 'credits:80' => array( 'rows' => array( array_merge( $root_credit, $fields ) ) ) ) );
}
$second_credit = array_merge( $root_credit, array( 'id' => 2, 'author_id' => 302, 'author_role' => 'organiser', 'display_name' => 'Organiser Credit', 'sort_order' => 1 ) );
lms_library_import_credit_rejection( $credit_item, 'unordered credit results', 503, array( 'credits:80' => array( 'rows' => array( $second_credit, $root_credit ) ) ) );
foreach ( array( 'credits:80', 'engine:authors', 'engine:item_author_relationships' ) as $key ) {
	foreach ( array( 'diagnostic' => array( 'diagnostic' => 'Deadlock or read failure.' ), 'malformed diagnostic' => array( 'diagnostic' => array( 'bad' ) ), 'exception' => array( 'throw' => true ) ) as $kind => $control ) {
		$database = lms_library_import_credit_rejection( $credit_item, "{$key} {$kind}", 503, array( $key => $control ) );
		assert_lms_library_import( str_starts_with( $key, 'engine:' ) ? 'engine' === end( $database->admission_reads )['kind'] : 'credits' === end( $database->admission_reads )['kind'], "{$key} {$kind} continued after its diagnostic" );
	}
}
foreach ( array( 'authors', 'item_author_relationships' ) as $table ) {
	foreach ( array( 'MyISAM', null, array( 'InnoDB' ) ) as $engine ) {
		lms_library_import_credit_rejection( $credit_item, "unready {$table} engine", 503, array(), array( $table => $engine ) );
	}
}

foreach ( array( 'removed root credit', 'added unknown canonical credit', 'changed canonical identity', 'changed role', 'changed display', 'reordered root credits', 'renamed fallback profile', 'removed deep credit' ) as $label ) {
	lms_library_import_credit_rejection( $credit_item, $label, 409, array(), array(), static function ( IARF_Library_Import_Test_DB $database ) use ( $label ): void {
		if ( 'removed root credit' === $label ) unset( $database->library_credit_rows[0] );
		if ( 'added unknown canonical credit' === $label ) $database->library_credit_rows[] = array( 'id' => 99, 'item_id' => 80, 'author_id' => 999, 'author_role' => 'author', 'display_name' => 'Unprepared', 'sort_order' => 99 );
		if ( 'changed canonical identity' === $label ) $database->library_credit_rows[0]['author_id'] = 303;
		if ( 'changed role' === $label ) $database->library_credit_rows[0]['author_role'] = 'speaker';
		if ( 'changed display' === $label ) $database->library_credit_rows[0]['display_name'] = 'Changed credit';
		if ( 'reordered root credits' === $label ) $database->library_credit_rows[0]['sort_order'] = 9;
		if ( 'renamed fallback profile' === $label ) { $database->library_credit_rows[0]['display_name'] = null; $database->library_author_rows[301]['name'] = 'Renamed profile'; }
		if ( 'removed deep credit' === $label ) $database->library_credit_rows = array_values( array_filter( $database->library_credit_rows, static fn( $row ) => 42 !== $row['item_id'] ) );
	} );
}

$conflicting_credit_item = $credit_item;
$conflicting_credit_item['structure'][] = $credit_item['structure'][0];
$conflicting_credit_item['structure'][1]['authors'][0]['display_name'] = 'Conflicting repeated item credit';
lms_library_import_credit_rejection( $conflicting_credit_item, 'repeated conflicting credit descriptors', 409 );

lms_library_import_credit_success( $credit_item, 'root alias tolerates profile rename and signed/raw order changes', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ), static function ( IARF_Library_Import_Test_DB $database ): void {
	$database->library_author_rows[301]['name'] = 'Unused changed profile';
	$database->library_author_rows[303]['name'] = 'Unused changed child profile';
	$database->library_author_rows[301]['classification'] = 'Unused';
	$database->library_credit_rows[0]['sort_order'] = '-20';
	$database->library_credit_rows[1]['sort_order'] = -10;
	$database->library_credit_rows[0]['id'] = '1';
	$database->library_credit_rows[0]['item_id'] = '80';
	$database->library_credit_rows[0]['author_id'] = '301';
} );
lms_library_import_credit_success( $credit_item, 'unchanged root fallback name survives null display', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ), static function ( IARF_Library_Import_Test_DB $database ): void { $database->library_author_rows[301]['name'] = 'Root Credit'; $database->library_credit_rows[0]['display_name'] = null; } );

$skipped_organiser_item = $credit_item;
array_unshift( $skipped_organiser_item['structure'][0]['authors'], array( 'id' => 398, 'role' => 'organiser', 'display_name' => 'Ignored child organiser' ) );
lms_library_import_credit_success( $skipped_organiser_item, 'skipped child organiser retains subsequent source positions with profile lock', array( 301, 302, 303, 304, 305, 398 ), array( 40, 42, 60, 80 ) );
assert_lms_library_import( array( 301, 303, 304, 305 ) === array_column( IARF_LMS_Contributor_Service::$course_calls[0]['contributors'], 'library_author_id' ) && array( 302 ) === array_column( IARF_LMS_Contributor_Service::$course_calls[0]['organisers'], 'library_author_id' ), 'skipped child organiser leaked into course credits' );
assert_lms_library_import( array( 303 ) === array_column( IARF_LMS_Contributor_Service::$syllabus_calls[0]['contributors'], 'library_author_id' ) && 1 === IARF_LMS_Contributor_Service::$syllabus_calls[0]['contributors'][0]['sort_order'], 'skipped child organiser leaked into syllabus credits or lost its source position' );
$database = lms_library_import_credit_rejection( $skipped_organiser_item, 'missing skipped child organiser profile invalidates source positions', 409, array(), array(), static function ( IARF_Library_Import_Test_DB $database ): void { unset( $database->library_author_rows[398] ); } );
assert_lms_library_import( array( 301, 302, 303, 304, 305, 398 ) === array_column( array_filter( $database->admission_reads, static fn( $read ) => 'author' === $read['kind'] ), 'target' ) && array() === array_filter( $database->admission_reads, static fn( $read ) => in_array( $read['kind'], array( 'term', 'item', 'credits' ), true ) ), 'missing skipped child organiser profile did not stop at its ordered profile lock' );
lms_library_import_credit_rejection( $credit_item, 'added child organiser shifts consumed source position', 409, array(), array(), static function ( IARF_Library_Import_Test_DB $database ): void { $database->library_credit_rows[] = array( 'id' => 99, 'item_id' => 60, 'author_id' => 398, 'author_role' => 'organiser', 'display_name' => null, 'sort_order' => -1 ); } );

$escaped_credit_item = $credit_item;
$escaped_credit_item['authors'][0]['display_name'] = "Root's credit";
$escaped_credit_item['structure'][0]['authors'][0]['display_name'] = "Child's \\credit";
lms_library_import_credit_success( $escaped_credit_item, 'root strips slashes while child retains slashes and sanitizes', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ), static function ( IARF_Library_Import_Test_DB $database ): void { $database->library_credit_rows[0]['display_name'] = " <b>Root\\'s credit</b> "; $database->library_credit_rows[2]['display_name'] = " <b>Child's \\credit</b> "; } );
$empty_credit_item = $admission_item;
unset( $empty_credit_item['authors'] );
lms_library_import_credit_success( $empty_credit_item, 'missing prepared authors proves complete empty membership', array(), array( 40, 60, 80 ) );
$empty_credit_item['authors'] = array( array( 'id' => 0 ), array( 'author_id' => '0' ) );
lms_library_import_credit_success( $empty_credit_item, 'established zero identities skip against empty membership', array(), array( 40, 60, 80 ) );

lms_library_import_credit_success( $credit_item, 'root PHP-empty zero override falls back to locked name', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ), static function ( IARF_Library_Import_Test_DB $database ): void { $database->library_author_rows[301]['name'] = 'Root Credit'; $database->library_credit_rows[0]['display_name'] = '0'; } );
$child_zero_display_item = $credit_item;
$child_zero_display_item['structure'][0]['authors'][0]['display_name'] = '0';
lms_library_import_credit_success( $child_zero_display_item, 'child zero display remains literal without root fallback', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ) );
// The Library's edit response gives a root credit's own override, null when the
// credit has none (Library d0773b47); the stored null resolves to the locked
// name. Unchanged, the import is admitted and still writes the empty override.
$null_override_item = $credit_item;
$null_override_item['authors'][0]['display_name'] = null;
lms_library_import_credit_success( $null_override_item, 'root edit override null against a stored null override', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ), static function ( IARF_Library_Import_Test_DB $database ): void { $database->library_author_rows[301]['name'] = 'Root Credit'; $database->library_credit_rows[0]['display_name'] = null; } );
assert_lms_library_import( '' === IARF_LMS_Contributor_Service::$course_calls[0]['contributors'][0]['display_name'], 'a null root override was written as a resolved name' );
lms_library_import_credit_rejection( $null_override_item, 'root edit override null against an override added since', 409, array(), array(), static function ( IARF_Library_Import_Test_DB $database ): void { $database->library_author_rows[301]['name'] = 'Root Credit'; $database->library_credit_rows[0]['display_name'] = 'Added override'; } );
// A canonical rename after the snapshot is an intended pass for a root credit
// with no override: the prepared null and the stored fallback both take the
// current locked name, so the unchanged credit compares equal. The import must
// still write the empty override, leaving the name to resolve at render time.
lms_library_import_credit_success( $null_override_item, 'root edit override null after a canonical rename is an intended pass', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ), static function ( IARF_Library_Import_Test_DB $database ): void { $database->library_author_rows[301]['name'] = 'Renamed Root Credit'; $database->library_credit_rows[0]['display_name'] = null; } );
assert_lms_library_import( '' === IARF_LMS_Contributor_Service::$course_calls[0]['contributors'][0]['display_name'], 'a canonical rename leaked into the prepared root override' );
// The Library's edit response passes descriptions through the allow-list (Library
// 1.7.183), so a stored description holding markup that pass drops still matches.
lms_library_import_credit_success( $credit_item, 'stored description markup the allow-list drops', array( 301, 302, 303, 304, 305 ), array( 40, 42, 60, 80 ), static function ( IARF_Library_Import_Test_DB $database ): void { $database->library_item_rows[60]['description'] .= '<script>alert(1)</script>'; } );

// The local tables that receive imported rows must all participate in rollback.
$local_import_tables = array(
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
foreach ( $local_import_tables as $local_table ) {
	foreach ( array( 'missing', 'MyISAM', 'malformed' ) as $failure_kind ) {
		$case_name = "local {$local_table} {$failure_kind} engine rejection";
		[ $result, $database ] = lms_library_import_run_atomic_case(
			array( false, true, false ),
			array(),
			$clean_zero_controls,
			false,
			true,
			array(),
			static function ( IARF_Library_Import_Test_DB $database ) use ( $local_table, $failure_kind ): void {
				$table_name = 'wp_' . $local_table;
				if ( 'missing' === $failure_kind ) {
					unset( $database->lms_table_engines[ $table_name ] );
				} else {
					$database->lms_table_engines[ $table_name ] = 'malformed' === $failure_kind ? array( 'invalid engine' ) : 'MyISAM';
				}
			}
		);
		lms_library_import_assert_admission_rejection( $result, $database, $case_name, 'course_import_transaction_unavailable', 503, false );
		lms_library_import_assert_transaction_admission_reads( $database, $case_name, false );
		lms_library_import_assert_generic_admission_error( $result, 'course_import_transaction_unavailable', 'Course import transaction is unavailable.', $case_name );
	}
}

$malformed_local_rows = array(
	'row missing engine' => array( 'result' => array( array( 'TABLE_NAME' => 'wp_iarf_lms_courses' ) ) ),
	'duplicate table' => array(
		'result' => array(
			array(
				'TABLE_NAME' => 'wp_iarf_lms_courses',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_course_contributors',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_enrollment',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_syllabus',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_syllabus_contributors',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_media_tracks',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_media_sources',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_courses',
				'ENGINE'     => 'InnoDB',
			),
		),
	),
	'unknown table' => array(
		'result' => array(
			array(
				'TABLE_NAME' => 'wp_iarf_lms_courses',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_course_contributors',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_enrollment',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_syllabus',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_syllabus_contributors',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_media_tracks',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_iarf_lms_media_sources',
				'ENGINE'     => 'InnoDB',
			),
			array(
				'TABLE_NAME' => 'wp_unexpected_import_table',
				'ENGINE'     => 'InnoDB',
			),
		),
	),
	'false result' => array( 'result' => false ),
	'database diagnostic' => array( 'diagnostic' => 'private information_schema diagnostic' ),
	'malformed diagnostic' => array( 'diagnostic' => array( 'private information_schema diagnostic' ) ),
	'thrown query' => array( 'throw' => true, 'diagnostic' => 'private information_schema exception' ),
);
foreach ( $malformed_local_rows as $case_name => $control ) {
	[ $result, $database ] = lms_library_import_run_atomic_case(
		array( false, true, false ),
		array(),
		$clean_zero_controls,
		false,
		true,
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $control ): void {
			$database->admission_controls['lms_tables'] = $control;
		}
	);
	lms_library_import_assert_admission_rejection( $result, $database, "local table metadata {$case_name}", 'course_import_transaction_unavailable', 503, false );
	lms_library_import_assert_transaction_admission_reads( $database, "local table metadata {$case_name}", false );
	lms_library_import_assert_generic_admission_error( $result, 'course_import_transaction_unavailable', 'Course import transaction is unavailable.', "local table metadata {$case_name}" );
}

// The locked current read must catch a mapping committed after the preparatory list read.
[ $mapped_result, $mapped_database ] = lms_library_import_run_atomic_case(
	array( false, true, false ),
	array(),
	$clean_zero_controls,
	false,
	true,
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->mapping_after_mapped_ids = 901;
	}
);
lms_library_import_assert_admission_rejection( $mapped_result, $mapped_database, 'late committed course mapping', IARF_LMS_Library_Import_Eligibility::ERROR_CODE, 409, false );
lms_library_import_assert_transaction_admission_reads( $mapped_database, 'late committed course mapping', true, 901 );
assert_lms_library_import(
	array( 'status' => 409, 'reason' => 'already_imported', 'library_item_id' => 32 ) === $mapped_result->get_error_data(),
	'late current mapping did not use the existing already-imported eligibility response'
);

$malformed_mapping_results = array(
	'false result' => array( 'result' => false ),
	'zero result' => array( 'result' => 0 ),
	'unexpected scalar' => array( 'result' => 'not-a-course-id' ),
	'unexpected row result' => array( 'result' => array( 'id' => 901 ) ),
	'database diagnostic' => array( 'result' => null, 'diagnostic' => 'private mapping diagnostic' ),
	'malformed diagnostic' => array( 'result' => null, 'diagnostic' => array( 'private mapping diagnostic' ) ),
	'thrown query' => array( 'throw' => true, 'diagnostic' => 'private mapping exception' ),
);
foreach ( $malformed_mapping_results as $case_name => $control ) {
	[ $result, $database ] = lms_library_import_run_atomic_case(
		array( false, true, false ),
		array(),
		$clean_zero_controls,
		false,
		true,
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $control ): void {
			$database->admission_controls['lms_mapping'] = $control;
		}
	);
	$case_name = "current mapping {$case_name}";
	lms_library_import_assert_admission_rejection( $result, $database, $case_name, 'course_import_mapping_unavailable', 503, false );
	$check_result = empty( $control['throw'] );
	lms_library_import_assert_transaction_admission_reads( $database, $case_name, true, $control['result'] ?? null, $check_result );
	lms_library_import_assert_generic_admission_error( $result, 'course_import_mapping_unavailable', 'Course import mapping is unavailable.', $case_name );
}

/** Build two playable syllabus primaries without changing attachment semantics. */
function lms_library_import_syllabus_primary_item(): array {
	$item                             = lms_library_import_atomic_item();
	$item['language_code']            = 'FR';
	$item['structure'][0]['versions'] = array(
		lms_library_import_media_version(
			3301,
			array(
				'version_role'        => 'dub',
				'source_type'         => 'youtube',
				'source_value'        => ' AbCdEfGhI_1 ',
				'language_code'       => 'EN',
				'timeline_group'      => 'session-final',
				'provider_managed'    => true,
				'playback_compatible' => false,
				'source_hash'         => str_repeat( 'a', 64 ),
			)
		),
	);
	$item['structure'][0]['structure'][0]['versions'] = array(
		lms_library_import_media_version(
			3401,
			array(
				'source_value'        => ' occurrence-drive ',
				'language_code'       => '',
				'timeline_group'      => '',
				'playback_compatible' => true,
			)
		),
	);
	return $item;
}

/** Execute a prepared primary graph through the existing import/fault protocol.
 *
 * @param array         $item Prepared Library graph.
 * @param array         $controls Current read controls.
 * @param array         $writes Existing insert-fault controls.
 * @param callable|null $mutate Current-row mutation after independent seeding.
 * @return array Import result and database fixture.
 */
function lms_library_import_run_primary_case( array $item, array $controls = array(), array $writes = array(), ?callable $mutate = null ): array {
	return lms_library_import_run_atomic_case(
		array( false, true, false ),
		$writes,
		array(),
		false,
		true,
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $item, $controls, $mutate ): void {
			lms_library_import_seed_atomic_media( $database, $item );
			$database->admission_controls = $controls;
			if ( null !== $mutate ) {
				$mutate( $database );
			}
		}
	);
}

$primary_item          = lms_library_import_syllabus_primary_item();
[ $result, $database ] = lms_library_import_run_primary_case( $primary_item );
lms_library_import_assert_success( $result, $database, false, 'truthful session and occurrence primaries', 2, 1 );
$course = lms_library_import_rows_for_table( $database, 'courses' )[0];
assert_lms_library_import( 'fr' === $course['data']['source_language'], 'root source language was not normalized or was inferred from its children' );
assert_lms_library_import(
	array(
		'course_id'          => $course['id'],
		'language_code'      => 'en',
		'delivery_level'     => 'text',
		'workflow_status'    => 'draft',
		'completion_percent' => 0,
		'translator_user_id' => 0,
		'reviewer_user_id'   => 0,
	) === array_diff_key( lms_library_import_rows_for_table( $database, 'course_languages' )[0]['data'], array( 'created_at' => true, 'updated_at' => true ) )
		&& lms_library_import_stamps_are_utc( lms_library_import_rows_for_table( $database, 'course_languages' )[0]['data'] ),
	'secondary media language invented approval or source-target overlap, or its stamps are not UTC'
);
$tracks   = lms_library_import_rows_for_table( $database, 'media_tracks' );
$sources  = lms_library_import_rows_for_table( $database, 'media_sources' );
$syllabus = lms_library_import_rows_for_table( $database, 'syllabus' );
foreach ( array( array( 'dub', 'separate_video', 'en', 'session-final', 'youtube', 'AbCdEfGhI_1', 3301, 1, str_repeat( 'a', 64 ) ), array( 'main', '', 'und', 'original', 'google_drive', 'occurrence-drive', 3401, 0, '' ) ) as $index => $expected ) {
	assert_lms_library_import(
		array(
			'course_id'        => $course['id'],
			'entity_type'      => 'syllabus',
			'entity_id'        => $syllabus[ $index ]['id'],
			'role'             => $expected[0],
			'dub_mode'         => $expected[1],
			'language_code'    => $expected[2],
			'timeline_group'   => $expected[3],
			'label'            => '',
			'readiness_status' => 'ready',
			'is_default'       => 1,
			'sort_order'       => 0,
			'source_hash'      => '',
		) === array_diff_key( $tracks[ $index ]['data'], array( 'created_at' => true, 'updated_at' => true ) )
		&& lms_library_import_stamps_are_utc( $tracks[ $index ]['data'] ),
		'syllabus primary changed its scope, role, language, timeline or readiness'
	);
	assert_lms_library_import(
		array(
			'track_id'           => $tracks[ $index ]['id'],
			'provider'           => $expected[4],
			'provider_ref'       => $expected[5],
			'library_version_id' => $expected[6],
			'source_url'         => '',
			'readiness_status'   => 'ready',
			'is_default'         => 1,
			'provider_managed'   => $expected[7],
			'source_hash'        => $expected[8],
		) === array_diff_key( $sources[ $index ]['data'], array( 'created_at' => true, 'updated_at' => true ) )
		&& lms_library_import_stamps_are_utc( $sources[ $index ]['data'] ),
		'syllabus source changed its exact admitted pin, provider or provenance'
	);
	assert_lms_library_import( lms_library_import_mirrors_absent( $syllabus[ $index ]['data'] ), 'canonical primary wrote a compatibility mirror' );
}
$registry_reads = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'languages' === $read['kind'] ) );
assert_lms_library_import( 1 === count( $registry_reads ) && 'en,fr' === $registry_reads[0]['target'] && $registry_reads[0]['active'] && 0 === $registry_reads[0]['insert_calls'], 'import did not retain one finite sorted language lockset before destination DML' );

foreach ( array(
	'local_file'       => 'library',
	'media_library_id' => 'library',
	'google_drive'     => 'google_drive',
	'url'              => 'url',
) as $source_type => $provider ) {
	$item                        = $primary_item;
	$file                        = &$item['structure'][0]['versions'][0];
	$file['source_type']         = $source_type;
	$file['source_value']        = 'url' === $source_type ? ' https://media.example.invalid/video.mp4 ' : ' canonical-locator ';
	$file['playback_compatible'] = '1';
	$file['provider_managed']    = '1';
	$file['source_hash']         = 'invalid-hash';
	$file['language_code']       = 'pt_br';
	unset( $file );
	[ $result, $database ] = lms_library_import_run_primary_case( $item );
	lms_library_import_assert_success( $result, $database, false, "standalone {$source_type} primary", 2, 1 );
	$source  = lms_library_import_rows_for_table( $database, 'media_sources' )[0]['data'];
	$locator = trim( $item['structure'][0]['versions'][0]['source_value'] );
	assert_lms_library_import( $provider === $source['provider'] && $locator === $source['provider_ref'] && ( 'url' === $source_type ? $locator : '' ) === $source['source_url'] && '' === $source['source_hash'] && 1 === $source['provider_managed'], "{$source_type} provider projection did not use normalized admitted facts" );
	assert_lms_library_import( 'pt-BR' === lms_library_import_rows_for_table( $database, 'media_tracks' )[0]['data']['language_code'], 'valid version language was not normalized' );
}

foreach ( array( '', 'und' ) as $root_language ) {
	$item                  = $primary_item;
	$item['language_code'] = $root_language;
	$item['structure'][0]['versions'][0]['language_code'] = '';
	[ $result, $database ]                                = lms_library_import_run_primary_case( $item );
	lms_library_import_assert_success( $result, $database, false, 'empty or und root keeps en and fileless language stays und', 2 );
	assert_lms_library_import( 'en' === lms_library_import_rows_for_table( $database, 'courses' )[0]['data']['source_language'] && 'und' === lms_library_import_rows_for_table( $database, 'media_tracks' )[0]['data']['language_code'], 'root fallback altered the selected unknown media language' );
}
$item                             = $primary_item;
$item['structure'][0]['versions'] = array();
$item['structure'][0]['structure'][0]['versions'] = array();
[ $result, $database ]                            = lms_library_import_run_primary_case( $item );
lms_library_import_assert_success( $result, $database, false, 'no selectable syllabus primaries' );

// Reuse every existing insert-fault mode at each new persisted write placement.
foreach ( array(
	'draft target'              => 2,
	'session primary track'     => 4,
	'session primary source'    => 5,
	'occurrence primary track'  => 7,
	'occurrence primary source' => 8,
) as $site => $position ) {
	foreach ( $media_write_faults as $fault => $control ) {
		[ $result, $database ] = lms_library_import_run_primary_case( $primary_item, array(), array( $position => $control ) );
		lms_library_import_assert_owned_rollback( $result, $database, "{$site}: {$fault}", 'course_import_write_failed' );
		assert_lms_library_import( 500 === $result->get_error_data()['status'] && $position === $database->insert_calls && ! $database->errors_suppressed && '' === $database->last_error, "{$site}: {$fault} continued writes or leaked diagnostics/suppression" );
	}
}

$primary_invalid = array(
	'invalid YouTube id'    => array( 'source_value' => 'short' ),
	'generated URL'         => array(
		'source_type'         => 'url',
		'source_value'        => 'https://example.test/wp-json/free-library/v1/downloads/version/3301',
		'playback_compatible' => true,
	),
	'invalid language'      => array( 'language_code' => 'en@invalid' ),
	'overlong language'     => array( 'language_code' => 'en-abcdefgh-abcdefgh-abcdefgh-abcdefgh' ),
	'noncanonical timeline' => array( 'timeline_group' => 'Upper Timeline' ),
	'overlong timeline'     => array( 'timeline_group' => str_repeat( 'a', 65 ) ),
	'malformed managed'     => array( 'provider_managed' => 2 ),
	'malformed playback'    => array( 'playback_compatible' => null ),
	'malformed hash'        => array( 'source_hash' => array( 'invalid' ) ),
);
foreach ( $primary_invalid as $label => $fields ) {
	$item                                = $primary_item;
	$item['structure'][0]['versions'][0] = array_merge( $item['structure'][0]['versions'][0], $fields );
	[ $result, $database ]               = lms_library_import_run_primary_case( $item );
	lms_library_import_assert_admission_rejection( $result, $database, $label, 'course_import_reference_unavailable', 503, false );
}
// A file the course page cannot play stays with its session as a material. The import is not refused.
$pdf_item                             = $primary_item;
$pdf_item['structure'][0]['versions'] = array(
	lms_library_import_media_version(
		3501,
		array(
			'version_role'        => 'main',
			'source_type'         => 'local_file',
			'source_value'        => 'slides-3501',
			'original_filename'   => 'slides.pdf',
			'language_code'       => 'EN',
			'timeline_group'      => 'session-final',
			'playback_compatible' => 0,
		)
	),
);
[ $result, $database ] = lms_library_import_run_primary_case( $pdf_item );
assert_lms_library_import( lms_library_import_imported( $result ), 'a session whose only file is a PDF was refused' );
assert_lms_library_import(
	array( array( 'kind' => 'session_video', 'title' => $pdf_item['structure'][0]['title'], 'reason' => 'not_playable' ) ) === $result['skipped'],
	'the PDF session did not report that its file became a material'
);
$pdf_session  = array_values( array_filter( lms_library_import_rows_for_table( $database, 'syllabus' ), static fn( $row ) => 0 === ( $row['data']['parent_id'] ?? 0 ) ) )[0];
$pdf_material = array_values( array_filter( lms_library_import_rows_for_table( $database, 'attachments' ), static fn( $row ) => $pdf_session['id'] === ( $row['data']['syllabus_id'] ?? null ) && $pdf_item['structure'][0]['id'] === ( $row['data']['library_item_id'] ?? null ) ) );
assert_lms_library_import(
	1 === count( $pdf_material ) && $pdf_item['structure'][0]['id'] === $pdf_material[0]['data']['library_item_id'] && 'resource' === $pdf_material[0]['data']['context'],
	'the PDF did not become one resource of its session'
);
$pdf_tracks = lms_library_import_rows_for_table( $database, 'media_tracks' );
assert_lms_library_import(
	array() === array_filter( $pdf_tracks, static fn( $row ) => 'syllabus' === $row['data']['entity_type'] && $pdf_session['id'] === $row['data']['entity_id'] ),
	'the session kept a video track for a file the course page cannot play'
);
$pdf_track = array_values( array_filter( $pdf_tracks, static fn( $row ) => 'attachment' === $row['data']['entity_type'] && $pdf_material[0]['id'] === $row['data']['entity_id'] ) );
$pdf_source = array_values( array_filter( lms_library_import_rows_for_table( $database, 'media_sources' ), static fn( $row ) => ! empty( $pdf_track ) && $pdf_track[0]['id'] === $row['data']['track_id'] ) );
assert_lms_library_import(
	1 === count( $pdf_track ) && 1 === count( $pdf_source ) && 3501 === $pdf_source[0]['data']['library_version_id'],
	'the PDF material does not play back from its own Library version'
);
assert_lms_library_import( ! $database->in_transaction && '' === $database->last_error, 'the PDF import left its transaction or a database diagnostic behind' );

// A node below an occurrence is imported as the next time of its session, and the answer names it as flattened.
$deep_item                                             = $primary_item;
$deep_time                                             = $deep_item['structure'][0]['structure'][0];
$deep_time['id']                                       = 35;
$deep_time['title']                                    = 'Deep time';
$deep_time['authors']                                  = array(
	array(
		'id'           => 204,
		'role'         => 'instructor',
		'display_name' => 'Deep author',
	),
);
$deep_time['structure']                                = array();
$deep_time['auxiliary']                                = array();
$deep_time['versions']                                 = array(
	lms_library_import_media_version(
		3601,
		array(
			'source_value'        => 'deep-drive',
			'language_code'       => '',
			'timeline_group'      => '',
			'playback_compatible' => true,
		)
	),
);
$deep_item['structure'][0]['structure'][0]['structure'] = array( $deep_time );
[ $result, $database ] = lms_library_import_run_primary_case( $deep_item );
assert_lms_library_import( lms_library_import_imported( $result ), 'a course with a third level was refused' );
assert_lms_library_import(
	array( array( 'kind' => 'time', 'title' => 'Deep time', 'reason' => 'flattened' ) ) === $result['skipped'],
	'the flattened third level was not named in the answer'
);
$deep_syllabus = lms_library_import_rows_for_table( $database, 'syllabus' );
$deep_session  = array_values( array_filter( $deep_syllabus, static fn( $row ) => 0 === ( $row['data']['parent_id'] ?? 0 ) ) )[0];
$deep_times    = array_values( array_filter( $deep_syllabus, static fn( $row ) => $deep_session['id'] === ( $row['data']['parent_id'] ?? null ) ) );
assert_lms_library_import(
	array( 34, 35 ) === array_column( array_column( $deep_times, 'data' ), 'library_item_id' ) && array( 0, 1 ) === array_column( array_column( $deep_times, 'data' ), 'sort_order' ),
	'the third level was not written as the next time of its session'
);
$deep_track = array_values( array_filter( lms_library_import_rows_for_table( $database, 'media_tracks' ), static fn( $row ) => 'syllabus' === $row['data']['entity_type'] && $deep_times[1]['id'] === $row['data']['entity_id'] ) );
$deep_source = array_values( array_filter( lms_library_import_rows_for_table( $database, 'media_sources' ), static fn( $row ) => ! empty( $deep_track ) && $deep_track[0]['id'] === $row['data']['track_id'] ) );
assert_lms_library_import(
	1 === count( $deep_track ) && 1 === count( $deep_source ) && 3601 === $deep_source[0]['data']['library_version_id'],
	'the third level lost its own playable file'
);

// A webinar or recording whose video sits on the item itself, with no sessions, becomes one session that plays it.
$webinar_item                  = lms_library_import_atomic_item();
$webinar_item['language_code'] = 'FR';
$webinar_item['structure']     = array();
$webinar_item['versions']      = array(
	lms_library_import_media_version(
		3001,
		array(
			'source_value'        => 'webinar-drive',
			'language_code'       => 'EN',
			'timeline_group'      => 'original',
			'playback_compatible' => true,
		)
	),
);
[ $result, $database ] = lms_library_import_run_primary_case( $webinar_item );
assert_lms_library_import( lms_library_import_imported( $result ), 'a webinar with its own recording was refused' );
assert_lms_library_import( array() === $result['skipped'], 'a webinar recording that became the session was also reported as left out' );
$webinar_sessions = array_values( array_filter( lms_library_import_rows_for_table( $database, 'syllabus' ), static fn( $row ) => 0 === ( $row['data']['parent_id'] ?? 0 ) ) );
assert_lms_library_import( 1 === count( $webinar_sessions ) && $webinar_item['id'] === $webinar_sessions[0]['data']['library_item_id'], 'a webinar with its own recording did not become one session' );
$webinar_track  = array_values( array_filter( lms_library_import_rows_for_table( $database, 'media_tracks' ), static fn( $row ) => 'syllabus' === $row['data']['entity_type'] && $webinar_sessions[0]['id'] === $row['data']['entity_id'] ) );
$webinar_source = array_values( array_filter( lms_library_import_rows_for_table( $database, 'media_sources' ), static fn( $row ) => ! empty( $webinar_track ) && $webinar_track[0]['id'] === $row['data']['track_id'] ) );
assert_lms_library_import( 1 === count( $webinar_track ) && 1 === count( $webinar_source ) && 3001 === $webinar_source[0]['data']['library_version_id'], 'the webinar session does not play the recording on its item' );

// A recording on an item that already has sessions is not imported, and the answer names it.
$root_recording_item             = lms_library_import_syllabus_primary_item();
$root_recording_item['versions'] = array(
	lms_library_import_media_version(
		3001,
		array(
			'source_value'        => 'root-drive',
			'language_code'       => 'EN',
			'timeline_group'      => 'original',
			'playback_compatible' => true,
		)
	),
);
[ $result, $database ] = lms_library_import_run_primary_case( $root_recording_item );
assert_lms_library_import( lms_library_import_imported( $result ), 'a course with sessions and its own recording was refused' );
assert_lms_library_import(
	array( array( 'kind' => 'course_video', 'title' => $root_recording_item['title'], 'reason' => 'sessions_present' ) ) === $result['skipped'],
	'the recording left out of a course with sessions was not named in the answer'
);
$root_sessions = array_values( array_filter( lms_library_import_rows_for_table( $database, 'syllabus' ), static fn( $row ) => 0 === ( $row['data']['parent_id'] ?? 0 ) ) );
assert_lms_library_import( 1 === count( $root_sessions ) && 33 === $root_sessions[0]['data']['library_item_id'], 'the recording became a session of a course that already has sessions' );

// Missing flags in a snapshot have defaults, but the actual stored columns remain required.
$item = $primary_item;
foreach ( array( 'provider_managed', 'source_hash', 'playback_compatible' ) as $field ) {
	unset( $item['structure'][0]['versions'][0][ $field ] );
}
[ $result, $database ] = lms_library_import_run_primary_case( $item );
lms_library_import_assert_success( $result, $database, false, 'missing snapshot supplemental defaults with real storage columns', 2, 1 );
assert_lms_library_import( 0 === lms_library_import_rows_for_table( $database, 'media_sources' )[0]['data']['provider_managed'] && '' === lms_library_import_rows_for_table( $database, 'media_sources' )[0]['data']['source_hash'], 'missing snapshot defaults invented provenance' );

foreach ( array(
	'provider_managed'    => false,
	'playback_compatible' => true,
	'source_hash'         => str_repeat( 'b', 64 ),
) as $field => $value ) {
	[ $result, $database ] = lms_library_import_run_primary_case(
		$primary_item,
		array(),
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $field, $value ): void {
			$database->library_version_rows[3301][ $field ] = $value;
		}
	);
	lms_library_import_assert_admission_rejection( $result, $database, "current supplemental {$field} drift", 'course_import_reference_changed', 409, false );
}
foreach ( array( 'provider_managed', 'playback_compatible', 'source_hash' ) as $field ) {
	foreach ( array( 'missing', 'malformed' ) as $kind ) {
		[ $result, $database ] = lms_library_import_run_primary_case(
			$primary_item,
			array(),
			array(),
			static function ( IARF_Library_Import_Test_DB $database ) use ( $field, $kind ): void {
				if ( 'missing' === $kind ) {
					unset( $database->library_version_rows[3301][ $field ] );
				} else {
					$database->library_version_rows[3301][ $field ] = array( 'malformed' );
				}
			}
		);
		lms_library_import_assert_admission_rejection( $result, $database, "{$kind} current {$field}", 'course_import_reference_unavailable', 503, false );
	}
}
$candidate                     = lms_library_import_fixture_storage_version( 33, $primary_item['structure'][0]['versions'][0] );
$candidate['provider_managed'] = false;
[ $result, $database ]         = lms_library_import_run_primary_case( $primary_item, array( 'candidates:33' => array( 'result' => array( $candidate ) ) ) );
lms_library_import_assert_admission_rejection( $result, $database, 'candidate reproof supplemental drift', 'course_import_reference_changed', 409, false );

foreach ( array(
	'root drift'     => array( 'language_code' => 'de' ),
	'malformed root' => array( 'language_code' => array( 'fr' ) ),
) as $label => $fields ) {
	[ $result, $database ] = lms_library_import_run_primary_case(
		$primary_item,
		array(),
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $fields ): void {
			$database->library_item_rows[32] = array_merge( $database->library_item_rows[32], $fields );
		}
	);
	$failure_status        = 'root drift' === $label ? 409 : 503;
	lms_library_import_assert_admission_rejection( $result, $database, $label, 409 === $failure_status ? 'course_import_reference_changed' : 'course_import_reference_unavailable', $failure_status, false );
}
// The new canonical rows must remain part of rollback when later legacy writes fail.
[ $result, $database ] = lms_library_import_run_primary_case(
	$primary_item,
	array(),
	array(
		11 => array(
			'throw'              => true,
			'apply_before_throw' => true,
		),
	)
);
lms_library_import_assert_owned_rollback( $result, $database, 'later attachment failure rolls back primaries and target', 'course_import_write_failed' );
assert_lms_library_import( 2 === count( array_filter( $database->inserted_rows, static fn( $row ) => 'wp_iarf_lms_media_tracks' === $row['table'] ) ) && 1 === count( array_filter( $database->inserted_rows, static fn( $row ) => 'wp_iarf_lms_course_languages' === $row['table'] ) ), 'later failure did not exercise earlier canonical and target writes' );

foreach ( array( 'missing', 'bad scalar', 'null flag', 'invalid hash type' ) as $kind ) {
	$field     = 'invalid hash type' === $kind ? 'source_hash' : 'provider_managed';
	$candidate = lms_library_import_fixture_storage_version( 33, $primary_item['structure'][0]['versions'][0] );
	if ( 'missing' === $kind ) {
		unset( $candidate[ $field ] );
	} else {
		$candidate[ $field ] = 'null flag' === $kind ? null : 2;
	}
	[ $result, $database ] = lms_library_import_run_primary_case( $primary_item, array( 'candidates:33' => array( 'result' => array( $candidate ) ) ) );
	lms_library_import_assert_admission_rejection( $result, $database, "candidate supplementary {$kind}", 'course_import_reference_unavailable', 503, false );
}
foreach ( array( 'en@invalid', 'en-abcdefgh-abcdefgh-abcdefgh-abcdefgh' ) as $language ) {
	$item                  = $primary_item;
	$item['language_code'] = $language;
	[ $result, $database ] = lms_library_import_run_primary_case( $item );
	lms_library_import_assert_admission_rejection( $result, $database, 'invalid root language', 'course_import_reference_unavailable', 503, false );
}
$item = $primary_item;
$item['structure'][0]['structure'][0]['versions'][0]['language_code'] = 'en';
[ $result, $database ] = lms_library_import_run_primary_case( $item );
lms_library_import_assert_success( $result, $database, false, 'repeated secondary language gets one target', 2, 1 );
assert_lms_library_import( 'en' === lms_library_import_rows_for_table( $database, 'course_languages' )[0]['data']['language_code'], 'repeated primary languages changed target identity' );
foreach ( array( '', '0', 'null', 'undefined' ) as $locator ) {
	$item = $primary_item;
	$item['structure'][0]['versions'][0]['source_value'] = $locator;
	[ $result, $database ]                               = lms_library_import_run_primary_case( $item );
	lms_library_import_assert_success( $result, $database, false, 'unselectable sentinel locator creates no invented primary', 1 );
	assert_lms_library_import( 3401 === lms_library_import_rows_for_table( $database, 'media_sources' )[0]['data']['library_version_id'], 'sentinel locator restored an unselectable primary' );
}

$registry_failures = array(
	'failed registry query'      => array( 'result' => false ),
	'throwing registry query'    => array( 'throw' => true ),
	'fresh registry diagnostic'  => array( 'diagnostic' => 'private registry diagnostic' ),
	'malformed registry list'    => array( 'result' => null ),
	'malformed registry flag'    => array(
		'result' => array(
			array(
				'language_code' => 'en',
				'enabled'       => 2,
			),
		),
	),
	'malformed registry code'    => array(
		'result' => array(
			array(
				'language_code' => array( 'en' ),
				'enabled'       => 1,
			),
		),
	),
	'duplicate registry rows'    => array(
		'result' => array(
			array(
				'language_code' => 'en',
				'enabled'       => 1,
			),
			array(
				'language_code' => 'en',
				'enabled'       => 1,
			),
		),
	),
	'missing registry language'  => array(
		'result' => array(
			array(
				'language_code' => 'fr',
				'enabled'       => 1,
			),
		),
		'status' => 409,
	),
	'disabled registry language' => array(
		'result' => array(
			array(
				'language_code' => 'en',
				'enabled'       => 0,
			),
			array(
				'language_code' => 'fr',
				'enabled'       => 1,
			),
		),
		'status' => 409,
	),
);
foreach ( $registry_failures as $label => $control ) {
	$failure_status = $control['status'] ?? 503;
	unset( $control['status'] );
	[ $result, $database ] = lms_library_import_run_primary_case( $primary_item, array( 'languages' => $control ) );
	$language_refusal = in_array( $label, array( 'missing registry language', 'disabled registry language' ), true );
	lms_library_import_assert_admission_rejection( $result, $database, $label, $language_refusal ? 'course_import_language_not_enabled' : ( 409 === $failure_status ? 'course_import_reference_changed' : 'course_import_reference_unavailable' ), $language_refusal ? 422 : $failure_status, false );
	assert_lms_library_import( 'languages' === end( $database->admission_reads )['kind'], "{$label} did not exercise the retained registry lock read" );
	if ( $language_refusal ) {
		$named = $result->get_error_data()['params']['languages'] ?? null;
		assert_lms_library_import( is_array( $named ) && array() !== $named, "{$label} did not name the languages that are not enabled" );
		if ( 'disabled registry language' === $label ) {
			assert_lms_library_import( array( 'en' ) === $named, 'the disabled language was not named exactly' );
		}
	}
}
/** Build exact playable session and occurrence captions on the existing graph. */
function lms_library_import_caption_item(): array {
	$item                               = lms_library_import_syllabus_primary_item();
	$item['structure'][0]['versions'][] = lms_library_import_media_version(
		3302,
		array(
			'version_role'        => 'subtitle',
			'language_code'       => 'FR',
			'timeline_group'      => 'session-final',
			'source_value'        => 'caption-drive',
			'playback_compatible' => true,
			'provider_managed'    => true,
			'source_hash'         => str_repeat( 'c', 64 ),
		)
	);
	$item['structure'][0]['structure'][0]['versions'][] = lms_library_import_media_version(
		3402,
		array(
			'version_role'        => 'subtitle',
			'language_code'       => 'pt_br',
			'source_type'         => 'url',
			'source_value'        => ' https://media.example.invalid/caption.vtt ',
			'playback_compatible' => true,
		)
	);
	return $item;
}

$caption_item          = lms_library_import_caption_item();
[ $result, $database ] = lms_library_import_run_primary_case( $caption_item );
lms_library_import_assert_success( $result, $database, false, 'canonical session and occurrence captions', 4, 2 );
$tracks   = lms_library_import_rows_for_table( $database, 'media_tracks' );
$sources  = lms_library_import_rows_for_table( $database, 'media_sources' );
$syllabus = lms_library_import_rows_for_table( $database, 'syllabus' );
foreach ( array( array( 1, 0, 'fr', 'session-final', 'google_drive', 'caption-drive', 3302, 1, str_repeat( 'c', 64 ), '' ), array( 3, 1, 'pt-BR', 'original', 'url', 'https://media.example.invalid/caption.vtt', 3402, 0, '', 'https://media.example.invalid/caption.vtt' ) ) as $expected ) {
	$track  = $tracks[ $expected[0] ];
	$source = $sources[ $expected[0] ]['data'];
	assert_lms_library_import( 'subtitle' === $track['data']['role'] && '' === $track['data']['dub_mode'] && 'ready' === $track['data']['readiness_status'] && 1 === $track['data']['is_default'] && 0 === $track['data']['sort_order'] && $syllabus[ $expected[1] ]['id'] === $track['data']['entity_id'] && $expected[2] === $track['data']['language_code'] && $expected[3] === $track['data']['timeline_group'], 'caption inherited dub behavior or guessed scope/language/timeline' );
	assert_lms_library_import( $track['id'] === $source['track_id'] && $expected[4] === $source['provider'] && $expected[5] === $source['provider_ref'] && $expected[6] === $source['library_version_id'] && $expected[7] === $source['provider_managed'] && $expected[8] === $source['source_hash'] && $expected[9] === $source['source_url'], 'caption changed exact validated supplemental or source facts' );
	assert_lms_library_import( lms_library_import_mirrors_absent( $syllabus[ $expected[1] ]['data'] ), 'caption restored a legacy mirror writer' );
}
$caption_targets = lms_library_import_rows_for_table( $database, 'course_languages' );
assert_lms_library_import( array( 'en', 'pt-BR' ) === array_column( array_column( $caption_targets, 'data' ), 'language_code' ), 'source caption language became a target or secondary caption language was omitted' );
foreach ( $caption_targets as $target ) {
	assert_lms_library_import( 'draft' === $target['data']['workflow_status'] && 0 === $target['data']['completion_percent'] && 0 === $target['data']['translator_user_id'] && 0 === $target['data']['reviewer_user_id'], 'caption language invented translation approval' );
}
$locks = array_values( array_filter( $database->admission_reads, static fn( $read ) => 'languages' === $read['kind'] ) );
assert_lms_library_import( 1 === count( $locks ) && 'en,fr,pt-BR' === $locks[0]['target'] && $locks[0]['active'] && 0 === $locks[0]['insert_calls'], 'caption language did not join the same sorted pre-write locks' );

foreach ( array(
	'local_file'       => 'library',
	'media_library_id' => 'library',
	'google_drive'     => 'google_drive',
	'url'              => 'url',
) as $kind => $provider ) {
	$item = $caption_item;
	$item['structure'][0]['versions'][1]['source_type']  = $kind;
	$item['structure'][0]['versions'][1]['source_value'] = 'url' === $kind ? 'https://media.example.invalid/session.vtt' : 'exact-caption-locator';
	[ $result, $database ]                               = lms_library_import_run_primary_case( $item );
	lms_library_import_assert_success( $result, $database, false, 'supported caption provider', 4, 2 );
	$source = lms_library_import_rows_for_table( $database, 'media_sources' )[1]['data'];
	assert_lms_library_import( $provider === $source['provider'] && $item['structure'][0]['versions'][1]['source_value'] === $source['provider_ref'] && ( 'url' === $kind ? $source['provider_ref'] : '' ) === $source['source_url'], 'caption provider borrowed locator facts' );
}
$item                             = $caption_item;
$item['structure'][0]['versions'] = array( array_merge( $item['structure'][0]['versions'][1], array( 'timeline_group' => 'original' ) ) );
$item['structure'][0]['structure'][0]['versions'] = array( $item['structure'][0]['structure'][0]['versions'][1] );
[ $result, $database ]                            = lms_library_import_run_primary_case( $item );
lms_library_import_assert_success( $result, $database, false, 'subtitle-only original timeline', 2, 1 );
assert_lms_library_import( array( 'subtitle', 'subtitle' ) === array_column( array_column( lms_library_import_rows_for_table( $database, 'media_tracks' ), 'data' ), 'role' ), 'subtitle-only selection invented primary rows' );
foreach ( array(
	'timeline_group'   => 'incompatible',
	'readiness_status' => 'processing',
) as $field => $value ) {
	$item = $caption_item;
	$item['structure'][0]['versions'][1][ $field ]                 = $value;
	$item['structure'][0]['structure'][0]['versions'][1][ $field ] = $value;
	[ $result, $database ] = lms_library_import_run_primary_case( $item );
	lms_library_import_assert_success( $result, $database, false, 'no selectable caption', 2, 1 );
}
foreach ( array(
	'empty language'         => array( 'language_code' => '' ),
	'und language'           => array( 'language_code' => 'und' ),
	'invalid language'       => array( 'language_code' => str_repeat( 'a', 36 ) ),
	'youtube caption'        => array(
		'source_type'  => 'youtube',
		'source_value' => 'AbCdEfGhI_1',
	),
	'delivery locator'       => array(
		'source_type'  => 'url',
		'source_value' => 'https://example.invalid/wp-json/free-library/v1/downloads/version/3302',
	),
	'incompatible playback'  => array( 'playback_compatible' => false ),
	'malformed supplemental' => array( 'provider_managed' => array() ),
) as $label => $patch ) {
	$item                                = $caption_item;
	$item['structure'][0]['versions'][1] = array_replace( $item['structure'][0]['versions'][1], $patch );
	[ $result, $database ]               = lms_library_import_run_primary_case( $item );
	lms_library_import_assert_admission_rejection( $result, $database, $label, 'course_import_reference_unavailable', 503, false );
}
foreach ( array(
	'provider_managed'    => false,
	'playback_compatible' => false,
	'source_hash'         => str_repeat( 'd', 64 ),
) as $field => $value ) {
	[ $result, $database ] = lms_library_import_run_primary_case(
		$caption_item,
		array(),
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $field, $value ): void {
			$database->library_version_rows[3302][ $field ] = $value;
		}
	);
	lms_library_import_assert_admission_rejection( $result, $database, 'held caption supplemental drift', 'course_import_reference_changed', 409, false );
	$candidates              = array_map( static fn( $row ) => lms_library_import_fixture_storage_version( 33, $row ), $caption_item['structure'][0]['versions'] );
	$candidates[1][ $field ] = $value;
	[ $result, $database ]   = lms_library_import_run_primary_case( $caption_item, array( 'candidates:33' => array( 'result' => $candidates ) ) );
	lms_library_import_assert_admission_rejection( $result, $database, 'whole-choice caption supplemental drift', 'course_import_reference_changed', 409, false );
}
[ $result, $database ] = lms_library_import_run_primary_case(
	$caption_item,
	array(),
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->library_version_rows[3302]['source_hash'] = array();
	}
);
lms_library_import_assert_admission_rejection( $result, $database, 'malformed held caption evidence', 'course_import_reference_unavailable', 503, false );
[ $result, $database ] = lms_library_import_run_primary_case(
	$caption_item,
	array(),
	array(),
	static function ( IARF_Library_Import_Test_DB $database ): void {
		$database->content_language_rows['pt-BR']['enabled'] = 0;
	}
);
lms_library_import_assert_admission_rejection( $result, $database, 'disabled caption language', 'course_import_language_not_enabled', 422, false );
foreach ( array(
	'session caption track'     => 7,
	'session caption source'    => 8,
	'occurrence caption track'  => 12,
	'occurrence caption source' => 13,
) as $label => $position ) {
	foreach ( array( 'false with stale prior ID', 'fresh diagnostic' ) as $fault ) {
		[ $result, $database ] = lms_library_import_run_primary_case( $caption_item, array(), array( $position => $media_write_faults[ $fault ] ) );
		lms_library_import_assert_owned_rollback( $result, $database, $label . ' ' . $fault, 'course_import_write_failed' );
		assert_lms_library_import( $position === $database->insert_calls && 500 === $result->get_error_data()['status'], 'caption write failure continued or changed the finite response' );
	}
}

// The course picture is the Library's full cover; the thumbnail path stays for the small slots.
$cover_item                   = lms_library_import_syllabus_primary_item();
$cover_item['cover_url']      = 'https://site.test/free-library/cover-og.webp';
$cover_item['thumbnail_url']  = 'https://site.test/free-library/cover-thumb.webp';
$cover_item['thumbnail_path'] = 'covers/cover-thumb.webp';
[ $result, $database ] = lms_library_import_run_admission_case( $cover_item );
assert_lms_library_import( lms_library_import_imported( $result ), 'a course with a Library cover was refused' );
$cover_course = lms_library_import_rows_for_table( $database, 'courses' )[0]['data'];
assert_lms_library_import( 'https://site.test/free-library/cover-og.webp' === $cover_course['image_url'] && 'covers/cover-thumb.webp' === $cover_course['image_thumbnail_path'], 'the course picture was not the full cover, or the thumbnail path was lost' );

// Library credit roles the LMS names keep them, other roles are credited as guests, and a person whose roles
// coincide after that mapping is credited once.
$credit_item                                = lms_library_import_syllabus_primary_item();
$credit_item['authors'][]                   = array( 'id' => 301, 'role' => 'translator', 'display_name' => 'Translator name' );
$credit_item['authors'][]                   = array( 'id' => 302, 'role' => 'narrator', 'display_name' => 'Narrator name' );
$credit_item['authors'][]                   = array( 'id' => 302, 'role' => 'reviewer', 'display_name' => 'Narrator name' );
$credit_item['structure'][0]['authors'][]   = array( 'id' => 303, 'role' => 'translation_editor', 'display_name' => 'Editor name' );
[ $result, $database ] = lms_library_import_run_admission_case( $credit_item );
assert_lms_library_import( lms_library_import_imported( $result ), 'Library credit roles without an LMS name were refused' );
$course_credits   = array_map( static fn( $row ) => $row['library_author_id'] . ':' . $row['role'], IARF_LMS_Contributor_Service::$course_calls[0]['contributors'] );
$session_credits  = array_map( static fn( $row ) => $row['library_author_id'] . ':' . $row['role'], IARF_LMS_Contributor_Service::$syllabus_calls[0]['contributors'] );
assert_lms_library_import( in_array( '301:translator', $course_credits, true ) && 1 === count( array_keys( $course_credits, '302:guest', true ) ), 'Library translator or guest credits were not mapped once to LMS roles' );
assert_lms_library_import( in_array( '303:translation_editor', $session_credits, true ), 'a session translation editor credit was not kept as its own role' );

// Library date text becomes a session or time-slot date only when it is a full ISO date or datetime.
$library_dates = array(
	array( '2024', null, '<p>2024</p>' ),
	array( 'Spring 2021', null, '<p>Spring 2021</p>' ),
	array( '12/2020', null, '<p>12/2020</p>' ),
	array( '1850-1860', null, '<p>1850-1860</p>' ),
	array( 'May 2021', null, '<p>May 2021</p>' ),
	array( '2024-02-30', null, '<p>2024-02-30</p>' ),
	array( '2024-05-12', '2024-05-12 00:00:00', '' ),
	array( '2024-05-12T18:30', '2024-05-12 18:30:00', '' ),
);
foreach ( $library_dates as [ $date_text, $expected_start, $expected_description ] ) {
	$date_item = lms_library_import_syllabus_primary_item();
	$date_item['structure'][0]['date_display']                 = $date_text;
	$date_item['structure'][0]['structure'][0]['date_display'] = $date_text;
	[ $result, $database ] = lms_library_import_run_primary_case(
		$date_item,
		array(),
		array(),
		static function ( IARF_Library_Import_Test_DB $database ) use ( $date_text ): void {
			$database->library_item_rows[33]['date_display'] = $date_text;
			$database->library_item_rows[34]['date_display'] = $date_text;
		}
	);
	lms_library_import_assert_success( $result, $database, false, "Library date text {$date_text}", 2, 1 );
	foreach ( lms_library_import_rows_for_table( $database, 'syllabus' ) as $syllabus_row ) {
		assert_lms_library_import(
			$expected_start === $syllabus_row['data']['start_date'] && $expected_description === $syllabus_row['data']['description'],
			"Library date text '{$date_text}' was taken as a start date or lost its description line"
		);
	}
}

// Library rows that hold JSON escapes as text: a surrogate pair is one character.
$escaped_item          = lms_library_import_syllabus_primary_item();
$escaped_item['title'] = 'Live \\ud83d\\ude00 talk caf\\u00e9';
[ $result, $database ] = lms_library_import_run_primary_case( $escaped_item );
lms_library_import_assert_success( $result, $database, false, 'escaped surrogate pair title', 2, 1 );
assert_lms_library_import( "Live \u{1F600} talk caf\u{e9}" === lms_library_import_rows_for_table( $database, 'courses' )[0]['data']['title'], 'an escaped surrogate pair was stored as question marks' );

echo esc_html(
	sprintf(
		"LMS library import eligibility and atomicity tests passed (%d assertions, %d atomicity cases, %d reference admission cases; probe is a pure fixture shim).\n",
		$GLOBALS['library_import_assertions'] ?? 0,
		$GLOBALS['library_import_atomic_cases'] ?? 0,
		$GLOBALS['library_import_admission_cases'] ?? 0
	)
);
