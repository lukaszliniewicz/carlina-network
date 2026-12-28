<?php
/** Regression: publication must not silently remove already published translation overlays. */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );

final class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code, $message, $data = [] ) {
        $this->code = $code; $this->message = $message; $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-translation-loss-guard.php';

$assert = static function ( $condition, $message ) {
    if ( ! $condition ) throw new RuntimeException( $message );
};

$previous = [
    'localizations' => [
        [ 'id' => 12, 'entity_type' => 'attachment', 'entity_id' => 110, 'language_code' => 'de', 'status' => 'published' ],
        [ 'id' => 13, 'entity_type' => 'attachment', 'entity_id' => 110, 'language_code' => 'nl', 'status' => 'published' ],
        [ 'id' => 14, 'entity_type' => 'attachment', 'entity_id' => 110, 'language_code' => 'ja', 'status' => 'published' ],
        [ 'id' => 15, 'entity_type' => 'syllabus', 'entity_id' => 122, 'language_code' => 'de', 'status' => 'published' ],
    ],
];
$candidate = [
    'localizations' => [
        [ 'id' => 99, 'entity_type' => 'attachment', 'entity_id' => 110, 'language' => 'de', 'source_hash' => str_repeat('a', 64) ],
        [ 'id' => 15, 'entity_type' => 'syllabus', 'entity_id' => 122, 'language' => 'de' ],
    ],
];
$lost = IARF_LMS_Publication_Translation_Loss_Guard::detect( $previous, $candidate );
$assert( count($lost) === 2, 'Must identify only previously published translations excluded from candidate.' );
$assert( array_column($lost, 'language') === [ 'nl', 'ja' ], 'Must report exact missing languages in stable order.' );
$assert( is_wp_error(IARF_LMS_Publication_Translation_Loss_Guard::check($lost, false, str_repeat('a', 64))), 'No silent removal even with review token.' );
$assert( is_wp_error(IARF_LMS_Publication_Translation_Loss_Guard::check($lost, true, null)), 'Acknowledgement must have reviewed token.' );
$assert( is_wp_error(IARF_LMS_Publication_Translation_Loss_Guard::check($lost, true, 'invalid')), 'Unreviewed acknowledgement rejected.' );
$assert( true === IARF_LMS_Publication_Translation_Loss_Guard::check($lost, true, str_repeat('b', 64)), 'Explicit reviewed removal should be allowed.' );
$assert( true === IARF_LMS_Publication_Translation_Loss_Guard::check([], false, null), 'Ordinary publication must remain unaffected.' );
$assert( [] === IARF_LMS_Publication_Translation_Loss_Guard::detect( $previous, $previous ), 'Unchanged localizations must be preserved.' );
$assert( [] === IARF_LMS_Publication_Translation_Loss_Guard::detect( $previous, [ 'localizations' => array_merge( $previous['localizations'], [ [ 'id' => 16, 'entity_type' => 'attachment', 'entity_id' => 111, 'language' => 'fr' ] ] ) ] ), 'Adding a localization must not count as loss.' );
$assert( is_wp_error(IARF_LMS_Publication_Translation_Loss_Guard::check(IARF_LMS_Publication_Translation_Loss_Guard::detect($previous, ['localizations'=>[]]), false, null)), 'Removing all published translations must be fenced.' );
// Ready text translations have the same guard; dropping one is a loss.
$published_pages = [
    'structure' => [ 'pages' => [
        [ 'id' => 100, 'translations' => [
            [ 'language' => 'de', 'title' => 'Leser', 'body_hash' => str_repeat( 'a', 64 ), 'word_count' => 5 ],
            [ 'language' => 'pt-BR', 'title' => 'Leitor', 'body_hash' => str_repeat( 'b', 64 ), 'word_count' => 6 ],
        ] ],
        [ 'id' => 101, 'translations' => [ [ 'language' => 'de', 'title' => 'Zweiter', 'body_hash' => str_repeat( 'c', 64 ), 'word_count' => 2 ] ] ],
    ] ],
];
$candidate_pages = [
    'structure' => [ 'pages' => [
        [ 'id' => 100, 'translations' => [ [ 'language' => 'pt-BR', 'title' => 'Leitor', 'body_hash' => str_repeat( 'b', 64 ), 'word_count' => 6 ] ] ],
        [ 'id' => 101, 'translations' => [] ],
    ] ],
];
$page_lost = IARF_LMS_Publication_Translation_Loss_Guard::detect_pages( $published_pages, $candidate_pages );
$assert( 2 === count( $page_lost ), 'Must identify each dropped ready text translation.' );
$assert( [ 'page', 'page' ] === array_column( $page_lost, 'entity_type' ) && [ 100, 101 ] === array_column( $page_lost, 'entity_id' ) && [ 'de', 'de' ] === array_column( $page_lost, 'language' ), 'Page loss rows must name page and language in stable order: ' . json_encode( $page_lost ) );
$assert( [] === IARF_LMS_Publication_Translation_Loss_Guard::detect_pages( $published_pages, $published_pages ), 'Unchanged page translations must be preserved.' );
$assert( [] === IARF_LMS_Publication_Translation_Loss_Guard::detect_pages( [], $candidate_pages ), 'A first publication has no page loss.' );
$assert( 3 === count( IARF_LMS_Publication_Translation_Loss_Guard::detect_pages( $published_pages, [ 'structure' => [ 'pages' => [] ] ] ) ), 'Removing every text must still be reported as page loss.' );
$assert( is_wp_error( IARF_LMS_Publication_Translation_Loss_Guard::check( array_merge( $lost, $page_lost ), false, null ) ), 'Page and localization losses share the review fence.' );
$assert( true === IARF_LMS_Publication_Translation_Loss_Guard::check( array_merge( $lost, $page_lost ), true, str_repeat( 'b', 64 ) ), 'A reviewed acknowledgement clears page and localization losses.' );

echo "LMS publication translation-loss guard passed.\n";
