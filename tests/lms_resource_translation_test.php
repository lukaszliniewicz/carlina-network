<?php
/** Resource translation backend: pointer stability, resolver, persistence, publication. */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');

class WP_Error {
    private $code; private $message; private $data;
    public function __construct($code = '', $message = '', $data = []) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
    public function add_data($data) { $this->data = $data; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function sanitize_text_field($value) { return trim((string) $value); }
function wp_json_encode($value) { return json_encode($value); }
function wp_list_pluck($list, $field) {
    $out = [];
    foreach ((array) $list as $row) { $row = (array) $row; $out[] = $row[$field] ?? null; }
    return $out;
}
function check_translation($ok, string $message): void {
    if (!$ok) { fwrite(STDERR, "Resource translation test failed: {$message}\n"); exit(1); }
}

/** Fake Library descriptor service implementing the local contract. */
final class Free_Library_Document_Resource_Service {
    public static array $forbidden_users = [];
    public static array $unauthorized_users = [];
    public static array $seen_requests = [];
    public static function describe_many(array $requests, $user_id = 0, $context = 'view') {
        foreach ($requests as $request) self::$seen_requests[] = (array) $request;
        $out = [];
        foreach ($requests as $request) {
            $request = (array) $request;
            $out[(int) $request['item_id']] = self::describe((int) $request['item_id'], $user_id, $request['version_ids'] ?? [], $context);
        }
        return $out;
    }
    public static function describe($item_id, $user_id = 0, $version_ids = [], $context = 'view') {
        unset($context);
        if (in_array((int) $user_id, self::$unauthorized_users, true)) {
            return new WP_Error('library_unauthorized', 'Sign-in required.', ['status' => 401]);
        }
        if (in_array((int) $user_id, self::$forbidden_users, true)) {
            return new WP_Error('library_forbidden', 'Access revoked.', ['status' => 403]);
        }
        $catalogue = [
            100 => [
                'item_id' => 100, 'title' => 'Source document', 'language_codes' => ['en'],
                'edition_label' => '1st ed.', 'metadata_only' => false, 'permalink' => 'https://library.test/items/100',
                'contributors' => [['id' => 9, 'name' => 'Source Author', 'role' => 'author']],
                'provenance' => ['supplier' => 'Test Press'],
                'versions' => [
                    ['id' => 50, 'language_codes' => ['en'], 'file_type' => 'pdf', 'label' => 'PDF',
                     'reader_url' => 'https://library.test/reader/50', 'download_url' => 'https://library.test/dl/50', 'external_url' => ''],
                ],
            ],
            200 => [
                'item_id' => 200, 'title' => 'German translation', 'language_codes' => ['de'],
                'edition_label' => '', 'metadata_only' => false, 'permalink' => 'https://library.test/items/200',
                'contributors' => [['id' => 42, 'name' => 'Combined Translator', 'role' => 'translator']],
                'provenance' => ['supplier' => 'Test Press', 'authorisation' => 'approved'],
                'versions' => [
                    ['id' => 60, 'language_codes' => ['de'], 'file_type' => 'pdf', 'label' => 'PDF (DE)',
                     'reader_url' => 'https://library.test/reader/60', 'download_url' => 'https://library.test/dl/60', 'external_url' => ''],
                    ['id' => 61, 'language_codes' => ['de'], 'file_type' => 'epub', 'label' => 'EPUB (DE)',
                     'reader_url' => 'https://library.test/reader/61', 'download_url' => 'https://library.test/dl/61', 'external_url' => ''],
                ],
            ],
            201 => [
                'item_id' => 201, 'title' => 'German translation, second translator', 'language_codes' => ['de'],
                'edition_label' => '', 'metadata_only' => false, 'permalink' => 'https://library.test/items/201',
                'contributors' => [['id' => 43, 'name' => 'Second Translator', 'role' => 'translator']],
                'provenance' => [],
                'versions' => [
                    ['id' => 62, 'language_codes' => ['de'], 'file_type' => 'pdf', 'label' => 'PDF (DE 2)',
                     'reader_url' => 'https://library.test/reader/62', 'download_url' => 'https://library.test/dl/62', 'external_url' => ''],
                ],
            ],
            300 => [
                'item_id' => 300, 'title' => 'External French edition', 'language_codes' => ['fr'],
                'edition_label' => '', 'metadata_only' => true, 'permalink' => 'https://library.test/items/300',
                'contributors' => [], 'provenance' => [],
                'versions' => [
                    ['id' => 70, 'language_codes' => ['fr'], 'file_type' => 'pdf', 'label' => 'External PDF',
                     'reader_url' => '', 'download_url' => '', 'external_url' => 'https://extern.example/doc-fr.pdf'],
                ],
            ],
            400 => [
                'item_id' => 400, 'title' => 'Shared edition record', 'language_codes' => ['en'],
                'edition_label' => '', 'metadata_only' => false, 'permalink' => 'https://library.test/items/400',
                'contributors' => [], 'provenance' => [],
                'versions' => [
                    ['id' => 300, 'language_codes' => ['en'], 'file_type' => 'pdf', 'label' => 'Print PDF',
                     'reader_url' => 'https://library.test/reader/300', 'download_url' => 'https://library.test/dl/300', 'external_url' => ''],
                    ['id' => 301, 'language_codes' => ['en'], 'file_type' => 'epub', 'label' => 'EPUB',
                     'reader_url' => 'https://library.test/reader/301', 'download_url' => 'https://library.test/dl/301', 'external_url' => ''],
                ],
            ],
            656 => [
                'item_id' => 656, 'title' => 'Owned container document', 'language_codes' => ['en'],
                'edition_label' => '', 'metadata_only' => false, 'permalink' => 'https://library.test/items/656',
                'contributors' => [], 'provenance' => [],
                'versions' => [
                    ['id' => 956, 'language_codes' => ['en'], 'file_type' => 'pdf', 'label' => 'Published copy',
                     'reader_url' => 'https://library.test/reader/956', 'download_url' => 'https://library.test/dl/956', 'external_url' => ''],
                ],
            ],
        ];
        if (!isset($catalogue[(int) $item_id])) {
            return new WP_Error('library_document_not_found', 'No such item.', ['status' => 404]);
        }
        $descriptor = $catalogue[(int) $item_id];
        $pins = array_values(array_unique(array_map('intval', (array) $version_ids)));
        if ($pins) {
            $known = array_map('intval', wp_list_pluck($descriptor['versions'], 'id'));
            foreach ($pins as $pin) {
                if (!in_array($pin, $known, true)) {
                    return new WP_Error('pinned_version_unavailable', 'A pinned version is not a ready file of this item.', ['status' => 404]);
                }
            }
        }
        return $descriptor;
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-document-resource-resolver.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

$attachment = [
    'id' => 11, 'library_item_id' => 100, 'file_version_id' => 50, 'url' => '',
    'document_options' => [
        ['library_item_id' => 200, 'version_ids' => [60], 'preferred_languages' => ['de'], 'label' => 'Deutsch', 'suitability' => 'complete', 'scope_note' => ''],
    ],
];
// Explicit canonical readiness for the existing synthetic primary documents.
$primary_tuples = array(
	array( 11, 50, 'en' ),
	array( 12, 50, 'en' ),
	array( 13, 60, 'de' ),
	array( 14, 50, 'en' ),
	array( 21, 50, 'en' ),
	array( 22, 50, 'en' ),
	array( 31, 50, 'en' ),
	array( 112, 903, 'en' ),
);
$primary_tracks = array_map(
	static fn( array $tuple ): array => array(
		'id'               => $tuple[0],
		'entity_type'      => 'attachment',
		'entity_id'        => $tuple[0],
		'role'             => 'main',
		'language_code'    => $tuple[2],
		'timeline_group'   => 'original',
		'readiness_status' => 'ready',
		'is_default'       => 1,
		'sources'          => array(
			array(
				'library_version_id' => $tuple[1],
				'readiness_status'   => 'ready',
				'is_default'         => 1,
			),
		),
	),
	$primary_tuples
);
$base_args      = array(
	'course_source_language' => 'en',
	'user_id'                => 5,
	'context'                => 'view',
	'media_tracks'           => $primary_tracks,
);
// A flat pin alone cannot admit the same primary document as ready.
$flat_only    = IARF_LMS_Document_Resource_Resolver::resolve(
	$attachment,
	array_merge(
		$base_args,
		array(
			'media_tracks' => array(),
			'for_editors'  => true,
		)
	)
);
$flat_primary = array_values( array_filter( $flat_only['choices'], static fn( array $choice ): bool => 100 === $choice['library_item_id'] ) );
check_translation( 1 === count( $flat_primary ) && ! $flat_primary[0]['available'] && 'pinned_version_unavailable' === $flat_primary[0]['unavailable_reason'], 'flat primary pin bypassed canonical readiness' );


// 1. Default selection is the primary; languages come from Library, not the course registry.
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, $base_args);
check_translation(2 === count($resolution['choices']), 'primary plus one alternative expected');
check_translation($resolution['selected_document_item_id'] === 100, 'default selection must be the primary');
check_translation($resolution['document_selection_reason'] === 'default_primary', 'default reason wrong');
check_translation($resolution['document_fallback_used'] === false, 'default primary must not flag fallback');
check_translation($resolution['document_coverage'] === ['de', 'en'], 'document coverage must list ready descriptor languages');

// 2. Requested DE selects the curated alternative, independent of any course target list.
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['requested_language' => 'de']));
check_translation($resolution['selected_document_item_id'] === 200, 'requested DE must select the curated alternative');
check_translation($resolution['document_selection_reason'] === 'preferred_language', 'DE selection reason wrong');
check_translation($resolution['document_fallback_used'] === false, 'exact DE match must not flag fallback');

// 3. Partial tag de-AT falls back through the chain to DE and flags it.
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['requested_language' => 'de-AT']));
check_translation($resolution['selected_document_item_id'] === 200, 'de-AT must resolve to the DE alternative');
check_translation($resolution['document_fallback_used'] === true, 'chain fallback must be flagged');

// 4. Unavailable language falls back to the primary and flags it.
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['requested_language' => 'fr']));
check_translation($resolution['selected_document_item_id'] === 100, 'uncovered language must fall back to primary');
check_translation($resolution['document_fallback_used'] === true && $resolution['document_selection_reason'] === 'fallback_to_primary', 'fallback reason wrong');

// 5. Explicit approved item wins; unknown items fail closed, never guessed.
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['explicit_item_id' => 200]));
check_translation($resolution['selected_document_item_id'] === 200 && $resolution['document_selection_reason'] === 'explicit_choice', 'explicit choice must win');
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['explicit_item_id' => 400]));
check_translation(null !== $resolution['selection_error'] && $resolution['selected_document_item_id'] === 100, 'unknown explicit item must fail closed to primary display');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($attachment, array_merge($base_args, ['explicit_item_id' => 400]));
check_translation(is_wp_error($download), 'unknown explicit download must be an error, not a guess');

// 6. Download serves exact pinned versions; never an arbitrary sibling file.
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($attachment, array_merge($base_args, ['explicit_item_id' => 200]));
check_translation(!is_wp_error($download) && $download === ['route' => '/free-library/v1/downloads/version/60'], 'DE download must pin version 60');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($attachment, $base_args);
check_translation(!is_wp_error($download) && $download === ['route' => '/free-library/v1/downloads/version/50'], 'default download must serve the primary pin');

// 7. External/catalogue-only choices are honest: external URL, never a fake Download.
$external_attachment = $attachment;
$external_attachment['document_options'][] = ['library_item_id' => 300, 'version_ids' => [], 'preferred_languages' => ['fr'], 'label' => 'FR externe', 'suitability' => 'supplementary', 'scope_note' => ''];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($external_attachment, array_merge($base_args, ['requested_language' => 'fr']));
check_translation($resolution['selected_document_item_id'] === 100 && $resolution['document_selection_reason'] === 'fallback_to_primary', 'supplementary catalogue-only FR must not auto-replace the primary');
check_translation(!in_array('fr', $resolution['document_coverage'], true) && !in_array('fr', $resolution['document_coverage_partial'], true), 'catalogue-only FR must not count readable coverage');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($external_attachment, array_merge($base_args, ['explicit_item_id' => 300]));
check_translation(!is_wp_error($download) && ($download['url'] ?? '') === 'https://extern.example/doc-fr.pdf', 'external choice must expose its honest URL');

// 8. Invalid pins fail closed (unavailable alternative, erroring download).
$invalid_attachment = $attachment;
$invalid_attachment['document_options'] = [
    ['library_item_id' => 200, 'version_ids' => [999], 'preferred_languages' => ['de'], 'label' => '', 'suitability' => 'complete', 'scope_note' => ''],
];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($invalid_attachment, array_merge($base_args, ['requested_language' => 'de']));
check_translation($resolution['selected_document_item_id'] === 100, 'invalid pins must not win selection');
$unavailable = array_values(array_filter($resolution['choices'], static fn($choice) => 200 === $choice['library_item_id']));
check_translation($unavailable && !$unavailable[0]['available'], 'invalid-pin alternative must be unavailable');

// 9. Revoked access overrides snapshots: choices unavailable, downloads error.
Free_Library_Document_Resource_Service::$forbidden_users = [7];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['user_id' => 7, 'requested_language' => 'de']));
check_translation($resolution['selected_document_item_id'] === 100, 'revoked access must fall back to primary display');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($attachment, array_merge($base_args, ['user_id' => 7, 'explicit_item_id' => 200]));
check_translation(is_wp_error($download), 'revoked alternative download must error');
Free_Library_Document_Resource_Service::$forbidden_users = [];

// 10. Persistence normalization: sorted unique pins, duplicates rejected.
$normalized = IARF_LMS_Document_Resource_Resolver::normalize_options([
    ['library_item_id' => 200, 'version_ids' => [60, 60, 55], 'preferred_languages' => ['de'], 'label' => 'x', 'suitability' => 'complete', 'scope_note' => ''],
], 100);
check_translation(!is_wp_error($normalized) && $normalized[0]['version_ids'] === [55, 60], 'pins must be sorted unique');
$duplicates = IARF_LMS_Document_Resource_Resolver::normalize_options([
    ['library_item_id' => 200, 'version_ids' => [60], 'preferred_languages' => [], 'label' => '', 'suitability' => 'unknown', 'scope_note' => ''],
    ['library_item_id' => 200, 'version_ids' => [61], 'preferred_languages' => [], 'label' => '', 'suitability' => 'unknown', 'scope_note' => ''],
], 100);
check_translation(is_wp_error($duplicates) && $duplicates->get_error_code() === 'duplicate_document_option', 'duplicate EN/DE items must be rejected');
$self_ref = IARF_LMS_Document_Resource_Resolver::normalize_options([
    ['library_item_id' => 100, 'version_ids' => [50], 'preferred_languages' => [], 'label' => '', 'suitability' => 'unknown', 'scope_note' => ''],
], 100);
check_translation(is_wp_error($self_ref), 'option equal to the primary item must be rejected');
$too_many = [];
for ($i = 1; $i <= 21; $i++) $too_many[] = ['library_item_id' => 1000 + $i, 'version_ids' => [], 'preferred_languages' => [], 'label' => '', 'suitability' => 'unknown', 'scope_note' => ''];
check_translation(is_wp_error(IARF_LMS_Document_Resource_Resolver::normalize_options($too_many, 100)), 'more than 20 options must be rejected');
check_translation(is_wp_error(IARF_LMS_Document_Resource_Resolver::normalize_options([['library_item_id' => 0]], 100)), 'zero item must be rejected');
check_translation(is_wp_error(IARF_LMS_Document_Resource_Resolver::normalize_options([['library_item_id' => 200, 'version_ids' => [0]]], 100)), 'zero version pin must be rejected');
check_translation(is_wp_error(IARF_LMS_Document_Resource_Resolver::normalize_options([['library_item_id' => 200, 'preferred_languages' => ['xx!']]], 100)), 'invalid BCP47 must be rejected');
check_translation(IARF_LMS_Document_Resource_Resolver::encode_stored_options([]) === null, 'empty options must encode to null');
check_translation(IARF_LMS_Document_Resource_Resolver::decode_stored_options(null) === [], 'null must decode to []');
$roundtrip = IARF_LMS_Document_Resource_Resolver::decode_stored_options(IARF_LMS_Document_Resource_Resolver::encode_stored_options($normalized));
check_translation($roundtrip === $normalized, 'options must survive storage roundtrip');

// 11. Publication validation BLOCKS on invalid pins (never drops and publishes altered).
$validated = IARF_LMS_Document_Resource_Resolver::validate_options_for_publication($attachment, [], []);
check_translation(!is_wp_error($validated) && count($validated['options']) === 1 && !$validated['warnings'], 'valid alternative must survive publication validation');
$blocked = IARF_LMS_Document_Resource_Resolver::validate_options_for_publication($invalid_attachment, [], []);
check_translation(is_wp_error($blocked) && $blocked->get_error_code() === 'invalid_document_alternative', 'invalid pins must block the candidate, not publish an altered course');
$blocked_data = $blocked->get_error_data();
check_translation(11 === ($blocked_data['attachment_id'] ?? 0) && 200 === ($blocked_data['library_item_id'] ?? 0), 'blocking error must identify attachment and item');
$malformed_attachment = $attachment;
$malformed_attachment['document_options'] = [['library_item_id' => 0]];
$blocked = IARF_LMS_Document_Resource_Resolver::validate_options_for_publication($malformed_attachment, [], []);
check_translation(is_wp_error($blocked), 'malformed stored options must block publication');
// Pure last-good comparison needs no Library service.
$retained = IARF_LMS_Document_Resource_Resolver::retain_last_good_options(
    [['library_item_id' => 200, 'version_ids' => [60], 'preferred_languages' => ['de'], 'label' => '', 'suitability' => 'complete', 'scope_note' => '']],
    [['library_item_id' => 200, 'version_ids' => [60], 'preferred_languages' => ['de'], 'label' => '', 'suitability' => 'complete', 'scope_note' => '']],
    100
);
check_translation(isset($retained[200]), 'byte-identical last-good pins must be retained');
$retained = IARF_LMS_Document_Resource_Resolver::retain_last_good_options(
    [['library_item_id' => 200, 'version_ids' => [61], 'preferred_languages' => [], 'label' => '', 'suitability' => 'complete', 'scope_note' => '']],
    [['library_item_id' => 200, 'version_ids' => [60], 'preferred_languages' => [], 'label' => '', 'suitability' => 'complete', 'scope_note' => '']],
    100
);
check_translation(!isset($retained[200]), 'changed pins must not pass as last-good');

// 12. Canonical readback preserves original/derivative identities and flat attachment fields.
final class Pointer_DB {
    public string $prefix = 'wp_';
    public array $tracks = [];
    public array $sources = [];
    public array $versions = [];
    public array $projection_rows = [];
    public ?array $last_update = null;
	/**
	 * Legacy attachment preimage.
	 *
	 * @var array
	 */
	public array $flat_row = array();
    public int $updates = 0;
    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        foreach ($args as $arg) {
            $replacement = is_int($arg) || is_float($arg) ? (string) $arg : "'" . addslashes((string) $arg) . "'";
            $query = preg_replace('/%[dsf]/', $replacement, $query, 1);
        }
        return $query;
    }
    public function get_results($query, $output = ARRAY_A) {
        unset($output);
        if (str_contains((string) $query, 'free_library_item_versions') && !str_contains((string) $query, 'iarf_lms_media_sources')) return $this->projection_rows;
        if (str_contains((string) $query, 'iarf_lms_media_sources')) return $this->sources;
        if (str_contains((string) $query, 'iarf_lms_media_tracks')) return $this->tracks;
        return [];
    }
    public function get_row($query, $output = ARRAY_A) {
        unset($output);
        if (str_contains((string) $query, 'free_library_item_versions')) return $this->versions;
        return null;
    }
    public function get_var($query) { return null; }
    public function update($table, $data, $where) {
        $this->updates++;
        $this->last_update = ['table' => $table, 'data' => $data, 'where' => $where];
        return 1;
    }
}
$track = fn(int $id, string $role, string $lang) => [
    'id' => $id, 'course_id' => 63, 'entity_type' => 'attachment', 'entity_id' => 11,
    'role' => $role, 'dub_mode' => '', 'language_code' => $lang, 'timeline_group' => 'original',
    'label' => '', 'readiness_status' => 'ready', 'is_default' => 1, 'sort_order' => 0,
    'announce_on_publish' => 1, 'source_hash' => str_repeat('b', 64),
];
$source = fn(int $id, int $track_id, int $version) => [
    'id' => $id, 'track_id' => $track_id, 'provider' => 'library', 'provider_ref' => (string) $version,
    'library_version_id' => $version, 'source_url' => '', 'readiness_status' => 'ready',
    'source_hash' => str_repeat('c', 64), 'provider_managed' => 1, 'is_default' => 1,
];
$localization = new IARF_LMS_Media_Variant_Writer(
    new IARF_LMS_Localization_Workflow( new IARF_LMS_Language_Registry(), new IARF_LMS_Translation_Source_Reader(), new IARF_LMS_Course_Revision_Store() ),
    new IARF_LMS_Course_Revision_Store(),
	new IARF_LMS_Media_Track_Reader()
);
$reader       = new IARF_LMS_Media_Track_Reader();
check_translation( ! method_exists( $localization, 'project_legacy_media' ), 'canonical writer still exposes the retired flat projector' );
/**
 * Read canonical document tracks without moving a flat attachment pointer.
 *
 * @param array $tracks Logical document tracks.
 * @param array $sources Canonical sources.
 * @return array Readback keyed by track ID.
 */
$run_canonical = static function ( array $tracks, array $sources ) use ( $reader ): array {
	$db           = new Pointer_DB();
	$db->tracks   = $tracks;
	$db->sources  = $sources;
	$flat         = array(
		'file_version_id'   => 50,
		'original_filename' => 'source-en.pdf',
		'is_encrypted'      => 0,
	);
	$db->flat_row = $flat;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Own the isolated canonical media database double.
	$GLOBALS['wpdb'] = $db;
	$canonical       = $reader->get_media_tracks( 63, true );
	check_translation( 0 === $db->updates && $flat === $db->flat_row, 'canonical document read moved flat attachment fields' );
	$result = array();
	foreach ( $canonical as $row ) {
		$result[ $row['id'] ] = $row;
	}
	return $result;
};
// Saving a retained translated_document exposes its separate source identity.
$canonical = $run_canonical( array( $track( 1, 'main', 'en' ), $track( 2, 'translated_document', 'de' ) ), array( $source( 10, 1, 50 ), $source( 20, 2, 60 ) ) );
check_translation( 50 === $canonical[1]['sources'][0]['library_version_id'] && 60 === $canonical[2]['sources'][0]['library_version_id'] && 'translated_document' === $canonical[2]['role'], 'retained translation replaced the canonical original identity' );
// Deleting the translated track leaves the original canonical source.
$canonical = $run_canonical( array( $track( 1, 'main', 'en' ) ), array( $source( 10, 1, 50 ) ) );
check_translation( array( 1 ) === array_keys( $canonical ) && 50 === $canonical[1]['sources'][0]['library_version_id'], 'translation deletion changed the original canonical source' );
// Deleting the main track preserves a derivative under its own role.
$canonical = $run_canonical( array( $track( 2, 'translated_document', 'de' ) ), array( $source( 20, 2, 60 ) ) );
check_translation( array( 2 ) === array_keys( $canonical ) && 'translated_document' === $canonical[2]['role'] && 60 === $canonical[2]['sources'][0]['library_version_id'], 'main deletion substituted or discarded the retained derivative identity' );
// Working rows without a source remain visible with an explicit empty source list.
$canonical = $run_canonical( array( $track( 1, 'main', 'en' ) ), array() );
check_translation( array( 1 ) === array_keys( $canonical ) && array() === $canonical[1]['sources'], 'working source absence was hidden or populated from a flat pointer' );

// 13. Legacy inventory is read-only review guidance, never auto-lineage.
$inventory = IARF_LMS_Document_Resource_Resolver::legacy_inventory([
    ['entity_type' => 'attachment', 'entity_id' => 11, 'id' => 2, 'role' => 'translated_document', 'language_code' => 'de', 'readiness_status' => 'ready'],
    ['entity_type' => 'attachment', 'entity_id' => 11, 'id' => 1, 'role' => 'main', 'language_code' => 'en', 'readiness_status' => 'ready'],
], 11);
check_translation(1 === count($inventory) && 2 === $inventory[0]['track_id'] && str_contains($inventory[0]['review_note'], 'document_options'), 'legacy inventory must list only derivative tracks with review guidance');

// 14. A preferred SECOND EN translation beats the first exact match.
$two_en = ['id' => 12, 'library_item_id' => 100, 'file_version_id' => 50, 'url' => '', 'document_options' => [
    ['library_item_id' => 400, 'version_ids' => [300], 'preferred_languages' => [], 'label' => 'First EN', 'suitability' => 'complete', 'scope_note' => ''],
    ['library_item_id' => 656, 'version_ids' => [956], 'preferred_languages' => ['en'], 'label' => 'Preferred EN', 'suitability' => 'complete', 'scope_note' => ''],
]];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($two_en, array_merge($base_args, ['requested_language' => 'en']));
check_translation($resolution['selected_document_item_id'] === 656 && $resolution['document_selection_reason'] === 'preferred_language', 'preferred second EN must beat the first exact match');
// Without the preference the canonical primary wins over same-language alternatives.
$two_en['document_options'][1]['preferred_languages'] = [];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($two_en, array_merge($base_args, ['requested_language' => 'en']));
check_translation($resolution['selected_document_item_id'] === 100, 'unpreferred same-language alternatives must not displace the primary');

// 15. German primary on an English course: fallback follows the document, not the course.
$german_primary = ['id' => 13, 'library_item_id' => 200, 'file_version_id' => 60, 'url' => '', 'document_options' => []];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($german_primary, $base_args);
check_translation($resolution['selected_document_item_id'] === 200 && $resolution['document_fallback_used'] === true, 'EN request against a German primary must flag fallback');
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($german_primary, array_merge($base_args, ['requested_language' => 'de']));
check_translation($resolution['selected_document_item_id'] === 200 && $resolution['document_selection_reason'] === 'language_match' && $resolution['document_fallback_used'] === false, 'DE request must match the German primary without fallback');

// 16. Supplementary options never auto-replace the primary; they count partial coverage only.
$supplementary = ['id' => 14, 'library_item_id' => 100, 'file_version_id' => 50, 'url' => '', 'document_options' => [
    ['library_item_id' => 200, 'version_ids' => [60], 'preferred_languages' => ['de'], 'label' => 'DE subset', 'suitability' => 'supplementary', 'scope_note' => ''],
]];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($supplementary, array_merge($base_args, ['requested_language' => 'de']));
check_translation($resolution['selected_document_item_id'] === 100 && $resolution['document_selection_reason'] === 'fallback_to_primary', 'supplementary DE must not auto-replace the primary');
check_translation($resolution['document_coverage'] === ['en'] && $resolution['document_coverage_partial'] === ['de'], 'supplementary DE must count partial coverage only');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($supplementary, array_merge($base_args, ['explicit_item_id' => 200]));
check_translation(!is_wp_error($download) && $download === ['route' => '/free-library/v1/downloads/version/60'], 'explicit supplementary choice must still download');

// 17. Canonical translator and provenance travel with the choice.
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['requested_language' => 'de']));
$selected_choice = null;
foreach ($resolution['choices'] as $choice) {
    if (200 === $choice['library_item_id']) $selected_choice = $choice;
}
check_translation(null !== $selected_choice, 'DE choice missing');
check_translation([['id' => 42, 'name' => 'Combined Translator', 'role' => 'translator']] === $selected_choice['contributors'], 'canonical translator missing from Network choice');
check_translation('approved' === ($selected_choice['provenance']['authorisation'] ?? ''), 'provenance missing from Network choice');

// 18. Unauthorized records omitted for learners, kept as editor diagnostics.
Free_Library_Document_Resource_Service::$forbidden_users = [7];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['user_id' => 7, 'requested_language' => 'de']));
$learner_items = array_map(static fn($choice) => $choice['library_item_id'], $resolution['choices']);
check_translation(!in_array(100, $learner_items, true) && !in_array(200, $learner_items, true), 'denied private items must be omitted from learner choices');
foreach ($resolution['choices'] as $choice) {
    check_translation('' !== ($choice['title'] ?? ''), 'learner choice must never be an empty-label denied record');
}
$editor_resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['user_id' => 7, 'requested_language' => 'de', 'for_editors' => true]));
$editor_items = array_map(static fn($choice) => $choice['library_item_id'], $editor_resolution['choices']);
check_translation(in_array(200, $editor_items, true), 'editors must keep denied records as diagnostics');
$editor_denied = null;
foreach ($editor_resolution['choices'] as $choice) {
    if (200 === $choice['library_item_id']) $editor_denied = $choice;
}
check_translation(null !== $editor_denied && !$editor_denied['available'] && 'library_forbidden' === $editor_denied['unavailable_reason'], 'editor diagnostic must carry the denial reason');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($attachment, array_merge($base_args, ['user_id' => 7, 'explicit_item_id' => 200]));
check_translation(is_wp_error($download), 'explicit denied choice must fail closed');
Free_Library_Document_Resource_Service::$forbidden_users = [];

// 19. Same Library item in two placements with pins [300] vs [301] stays per-placement.
$placement_a = ['id' => 21, 'library_item_id' => 100, 'file_version_id' => 50, 'url' => '', 'document_options' => [
    ['library_item_id' => 400, 'version_ids' => [300], 'preferred_languages' => [], 'label' => 'Print', 'suitability' => 'complete', 'scope_note' => ''],
]];
$placement_b = ['id' => 22, 'library_item_id' => 100, 'file_version_id' => 50, 'url' => '', 'document_options' => [
    ['library_item_id' => 400, 'version_ids' => [301], 'preferred_languages' => [], 'label' => 'EPUB', 'suitability' => 'complete', 'scope_note' => ''],
]];
$many = IARF_LMS_Document_Resource_Resolver::resolve_many([$placement_a, $placement_b], $base_args);
$choice_a = null;
foreach ($many[0]['choices'] as $choice) {
    if (400 === $choice['library_item_id']) $choice_a = $choice;
}
$choice_b = null;
foreach ($many[1]['choices'] as $choice) {
    if (400 === $choice['library_item_id']) $choice_b = $choice;
}
check_translation(null !== $choice_a && [300] === array_map(static fn($v) => $v['id'], $choice_a['versions']), 'placement A must pin only version 300');
check_translation(null !== $choice_b && [301] === array_map(static fn($v) => $v['id'], $choice_b['versions']), 'placement B must pin only version 301');
// A foreign pin in one placement must not sink the other placement.
$placement_bad = $placement_b;
$placement_bad['document_options'][0]['version_ids'] = [999];
$many = IARF_LMS_Document_Resource_Resolver::resolve_many([$placement_a, $placement_bad], $base_args);
$choice_a = null;
foreach ($many[0]['choices'] as $choice) {
    if (400 === $choice['library_item_id']) $choice_a = $choice;
}
$choice_bad = null;
foreach ($many[1]['choices'] as $choice) {
    if (400 === $choice['library_item_id']) $choice_bad = $choice;
}
check_translation(null !== $choice_a && $choice_a['available'], 'valid placement must survive a sibling placement foreign pin');
check_translation(null !== $choice_bad && !$choice_bad['available'], 'foreign-pin placement must be unavailable on its own');

// 20. Primary projection mapping: item 656 file 903 resolves to published copy 956.
$projection_db = new Pointer_DB();
$projection_db->projection_rows = [['id' => 956, 'item_id' => 656, 'source_version_id' => 903]];
$GLOBALS['wpdb'] = $projection_db;
Free_Library_Document_Resource_Service::$seen_requests = [];
$owned = ['id' => 112, 'library_item_id' => 656, 'file_version_id' => 903, 'url' => '', 'document_options' => []];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($owned, $base_args);
$pins_seen = [];
foreach (Free_Library_Document_Resource_Service::$seen_requests as $request) {
    if (656 === (int) ($request['item_id'] ?? 0)) $pins_seen = $request['version_ids'] ?? [];
}
check_translation([956] === array_values(array_map('intval', (array) $pins_seen)), 'descriptor must be asked for mapped copy 956, never raw 903 or an arbitrary latest');
check_translation($resolution['selected_document_item_id'] === 656, 'mapped primary must stay selected');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($owned, $base_args);
check_translation(!is_wp_error($download) && $download === ['route' => '/free-library/v1/downloads/version/956'], 'mapped primary must download the exact published copy');
// Without a published projection the raw foreign pointer is rejected honestly.
$projection_db->projection_rows = [];
Free_Library_Document_Resource_Service::$seen_requests = [];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($owned, $base_args);
$primary_choice = null;
foreach ($resolution['choices'] as $choice) {
    if (656 === $choice['library_item_id']) $primary_choice = $choice;
}
check_translation(null !== $primary_choice && !$primary_choice['available'], 'unmapped foreign pointer must be unavailable, never silently remapped');
unset($GLOBALS['wpdb']);

// 21. Download route exposes resource_item_id/language args in schema.
$routes_source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php');
check_translation(str_contains($routes_source, "'resource_item_id'") && str_contains($routes_source, "'language'"), 'download route must declare resource_item_id/language args');

// 22. Library not-found 404: omitted for learners on non-primary choices,
// kept for editors, kept when it is the primary, and distinct from other
// unavailable reasons. The fake Library answers an item it does not hold
// with library_document_not_found at status 404.
$missing_attachment = $attachment;
$missing_attachment['document_options'] = [
    ['library_item_id' => 999, 'version_ids' => [1], 'preferred_languages' => ['de'], 'label' => 'Missing DE', 'suitability' => 'complete', 'scope_note' => ''],
];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($missing_attachment, $base_args);
$learner_items = array_map(static fn($choice) => $choice['library_item_id'], $resolution['choices']);
check_translation(!in_array(999, $learner_items, true) && in_array(100, $learner_items, true), 'learner must not see a non-primary choice the Library answered 404 not found for');
check_translation($resolution['selected_document_item_id'] === 100 && null === $resolution['selection_error'], 'hiding a missing alternative must not disturb the primary selection');
$editor_resolution = IARF_LMS_Document_Resource_Resolver::resolve($missing_attachment, array_merge($base_args, ['for_editors' => true]));
$missing_choice = null;
foreach ($editor_resolution['choices'] as $choice) {
    if (999 === $choice['library_item_id']) $missing_choice = $choice;
}
check_translation(null !== $missing_choice && !$missing_choice['available'] && 'library_document_not_found' === $missing_choice['unavailable_reason'] && 404 === $missing_choice['unavailable_status'], 'editors must keep the Library 404 choice as a diagnostic');
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($missing_attachment, array_merge($base_args, ['explicit_item_id' => 999]));
check_translation(null !== $resolution['selection_error'] && 'unknown_document_item' === $resolution['selection_error']['code'] && $resolution['selected_document_item_id'] === 100 && 'fallback_to_primary' === $resolution['document_selection_reason'], 'explicit learner request for a hidden 404 choice must fail closed as unknown');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($missing_attachment, array_merge($base_args, ['explicit_item_id' => 999]));
check_translation(is_wp_error($download) && 'unknown_document_item' === $download->get_error_code(), 'explicit download for a hidden 404 choice must error as unknown');

// 401 and 403 answers behave as before: hidden for learners, kept for editors.
Free_Library_Document_Resource_Service::$unauthorized_users = [8];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['user_id' => 8, 'requested_language' => 'de']));
$learner_items = array_map(static fn($choice) => $choice['library_item_id'], $resolution['choices']);
check_translation(!in_array(200, $learner_items, true), 'learner must not see a 401 choice');
$editor_resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['user_id' => 8, 'requested_language' => 'de', 'for_editors' => true]));
$denied_choice = null;
foreach ($editor_resolution['choices'] as $choice) {
    if (200 === $choice['library_item_id']) $denied_choice = $choice;
}
check_translation(null !== $denied_choice && !$denied_choice['available'] && 401 === $denied_choice['unavailable_status'], 'editors must keep the 401 choice as a diagnostic');
Free_Library_Document_Resource_Service::$unauthorized_users = [];
Free_Library_Document_Resource_Service::$forbidden_users = [7];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['user_id' => 7, 'requested_language' => 'de']));
$learner_items = array_map(static fn($choice) => $choice['library_item_id'], $resolution['choices']);
check_translation(!in_array(200, $learner_items, true), 'learner must not see a 403 choice');
$editor_resolution = IARF_LMS_Document_Resource_Resolver::resolve($attachment, array_merge($base_args, ['user_id' => 7, 'requested_language' => 'de', 'for_editors' => true]));
$denied_choice = null;
foreach ($editor_resolution['choices'] as $choice) {
    if (200 === $choice['library_item_id']) $denied_choice = $choice;
}
check_translation(null !== $denied_choice && !$denied_choice['available'] && 'library_forbidden' === $denied_choice['unavailable_reason'], 'editors must keep the 403 choice as a diagnostic');
Free_Library_Document_Resource_Service::$forbidden_users = [];

// Other unavailable reasons are still shown to learners, including a
// missing pinned version, which also arrives with status 404.
$bad_pin_attachment = $attachment;
$bad_pin_attachment['document_options'] = [
    ['library_item_id' => 200, 'version_ids' => [999], 'preferred_languages' => ['de'], 'label' => '', 'suitability' => 'complete', 'scope_note' => ''],
];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($bad_pin_attachment, array_merge($base_args, ['requested_language' => 'de']));
$bad_pin_choice = null;
foreach ($resolution['choices'] as $choice) {
    if (200 === $choice['library_item_id']) $bad_pin_choice = $choice;
}
check_translation(null !== $bad_pin_choice && !$bad_pin_choice['available'] && 'pinned_version_unavailable' === $bad_pin_choice['unavailable_reason'] && 404 === $bad_pin_choice['unavailable_status'], 'learner must still see a pinned-version unavailable choice');
$unpinned_attachment = $attachment;
$unpinned_attachment['document_options'] = [
    ['library_item_id' => 200, 'version_ids' => [], 'preferred_languages' => ['de'], 'label' => '', 'suitability' => 'complete', 'scope_note' => ''],
];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($unpinned_attachment, array_merge($base_args, ['requested_language' => 'de']));
$unpinned_choice = null;
foreach ($resolution['choices'] as $choice) {
    if (200 === $choice['library_item_id']) $unpinned_choice = $choice;
}
check_translation(null !== $unpinned_choice && !$unpinned_choice['available'] && 'version_pins_required' === $unpinned_choice['unavailable_reason'], 'learner must still see a choice unavailable for a non-404 reason');

// Primary answered 404 by the Library stays in the learner list: it is the
// selection fallback anchor, so selection and its error codes are unchanged
// and the selected id remains among the choices.
$primary_missing = ['id' => 31, 'library_item_id' => 999, 'file_version_id' => 50, 'url' => '', 'document_options' => [
    ['library_item_id' => 200, 'version_ids' => [60], 'preferred_languages' => ['de'], 'label' => 'Deutsch', 'suitability' => 'complete', 'scope_note' => ''],
]];
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($primary_missing, $base_args);
$primary_choice = null;
$alternative_choice = null;
foreach ($resolution['choices'] as $choice) {
    if (999 === $choice['library_item_id']) $primary_choice = $choice;
    if (200 === $choice['library_item_id']) $alternative_choice = $choice;
}
check_translation(null !== $primary_choice && !empty($primary_choice['is_primary']) && !$primary_choice['available'] && 'library_document_not_found' === $primary_choice['unavailable_reason'] && 404 === $primary_choice['unavailable_status'], 'learner must still see the primary choice the Library answered 404 not found for');
check_translation(null !== $alternative_choice && $alternative_choice['available'], 'available alternative must stay when the primary is unavailable');
check_translation($resolution['selected_document_item_id'] === 999 && null === $resolution['selection_error'] && $resolution['document_selection_reason'] === 'default_primary' && $resolution['document_fallback_used'] === false, 'keeping the 404 primary must leave default selection unchanged');
$resolution = IARF_LMS_Document_Resource_Resolver::resolve($primary_missing, array_merge($base_args, ['explicit_item_id' => 999]));
check_translation(null !== $resolution['selection_error'] && 'document_unavailable' === $resolution['selection_error']['code'] && 'library_document_not_found' === ($resolution['selection_error']['unavailable_reason'] ?? '') && $resolution['selected_document_item_id'] === 999, 'explicit learner request for the 404 primary must fail closed as unavailable, not unknown');
$download = IARF_LMS_Document_Resource_Resolver::resolve_download($primary_missing, array_merge($base_args, ['explicit_item_id' => 999]));
check_translation(is_wp_error($download) && 'document_unavailable' === $download->get_error_code(), 'explicit download for the 404 primary must error as unavailable');

echo "LMS resource translation backend tests passed.\n";
