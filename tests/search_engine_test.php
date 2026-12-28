<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

function __( $text, $domain = 'default' ) {
    unset( $domain );
    return $text;
}
function _x( $text, $context, $domain = 'default' ) {
    unset( $context, $domain );
    return $text;
}
function wp_unslash( $value ) {
    return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_strip_all_tags( $value ) {
    return strip_tags( (string) $value );
}
function strip_shortcodes( $value ) {
    return preg_replace( '/\[[^\]]+\]/', '', (string) $value );
}
function remove_accents( $value ) {
    return (string) $value;
}
function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function sanitize_title( $value ) {
    $value = strtolower( trim( (string) $value ) );
    return trim( preg_replace( '/[^a-z0-9_-]+/', '-', $value ), '-' );
}
function sanitize_text_field( $value ) {
    return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
}
function apply_filters( $hook, $value ) {
    return $GLOBALS['search_filters'][ $hook ] ?? $value;
}
function rest_sanitize_boolean( $value ) {
    return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
}
function wp_generate_uuid4() {
    static $id = 0;
    return 'search-test-' . ++$id;
}
function do_action( $hook, ...$args ) {
    unset( $hook, $args );
}
function wp_parse_url( $value ) {
    return parse_url( (string) $value );
}
function esc_url_raw( $value, $protocols = null ) {
    unset( $protocols );
    $value = trim( (string) $value );
    if ( str_starts_with( $value, '/' ) && ! str_starts_with( $value, '//' ) ) return $value;
    return filter_var( $value, FILTER_VALIDATE_URL ) ? $value : '';
}
function untrailingslashit( $value ) {
    return rtrim( (string) $value, '/\\' );
}
function get_current_user_id() {
    return (int) ( $GLOBALS['search_actor_id'] ?? 0 );
}
function current_user_can( $capability ) {
    return $capability === 'manage_options' && ! empty( $GLOBALS['search_actor_admin'] );
}
function is_super_admin( $user_id = 0 ) {
    unset( $user_id );
    return false;
}
function iarf_user_approval_status( $user_id ) {
    unset( $user_id );
    return (string) ( $GLOBALS['search_actor_state'] ?? 'approved' );
}
function bp_get_member_type( $user_id, $single = true ) {
    $types = array_values( (array) ( $GLOBALS['search_member_types'][ (int) $user_id ] ?? [] ) );
    return $single ? ( $types[0] ?? false ) : $types;
}
function groups_get_group( $args ) {
    $id = (int) ( $args['group_id'] ?? 0 );
    $status = $GLOBALS['search_group_statuses'][ $id ] ?? '';
    return $status === '' ? null : (object) [ 'id' => $id, 'status' => $status ];
}
function groups_get_id( $slug ) {
    return (int) ( $GLOBALS['search_group_ids'][ (string) $slug ] ?? 0 );
}
function groups_is_user_member( $user_id, $group_id ) {
    return in_array( (int) $group_id, (array) ( $GLOBALS['search_actor_groups'][ (int) $user_id ] ?? [] ), true );
}
function groups_is_user_admin( $user_id, $group_id ) {
    unset( $user_id, $group_id );
    return false;
}
function groups_is_user_mod( $user_id, $group_id ) {
    unset( $user_id, $group_id );
    return false;
}
function get_option( $key, $default = false ) {
    return $key === 'date_format' ? 'Y-m-d' : $default;
}
function date_i18n( $format, $timestamp ) {
    return gmdate( (string) $format, (int) $timestamp );
}
function wp_timezone() {
    return new DateTimeZone( 'UTC' );
}
function wp_date( $format, $timestamp = null, $timezone = null ) {
    $moment = new DateTimeImmutable( '@' . (int) ( $timestamp ?? time() ) );
    return $moment->setTimezone( $timezone ?? wp_timezone() )->format( (string) $format );
}

class WP_Error {
    private $code;

    public function __construct( $code = '' ) {
        $this->code = (string) $code;
    }

    public function get_error_code() {
        return $this->code;
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

class IARF_Course_Service {
    public static $last_get_courses = null;

    public function get_courses( $scope, $user_id, $options = [] ) {
        self::$last_get_courses = [ $scope, (int) $user_id, $options ];
        return [];
    }
}

class IARF_LMS_Access_Policy {}

class IARF_GDrive_Service {
    public function is_active() {
        return ! empty( $GLOBALS['search_drive_active'] );
    }

    public function get_group_folders( $group_id ) {
        $GLOBALS['search_drive_group_requested'] = (int) $group_id;
        return (array) ( $GLOBALS['search_drive_folders'][ (int) $group_id ] ?? [] );
    }

    public function last_search_was_truncated() {
        return false;
    }

    public function search_within_roots( $query, $root_ids, $limit = 30 ) {
        $GLOBALS['search_drive_call'] = [
            'query'    => (string) $query,
            'root_ids' => array_values( (array) $root_ids ),
            'limit'    => (int) $limit,
        ];
        return $GLOBALS['search_drive_results'] ?? [];
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-query.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-access-context.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-result.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-base.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-drive.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-posts.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-courses.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-groups.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-members.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-activity.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-messages.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-group-pages.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-meetings.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-group-documents.php';

class Search_Test_Request {
    private $params;

    public function __construct( array $params ) {
        $this->params = $params;
    }

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }
}

class Search_Test_Provider extends IARF_Search_Provider_Base {
    protected $audience = 'public';
    public $rows = [];
    public $returns_error = false;
    public $truncated = false;

    public function __construct( $key, array $rows = [], $returns_error = false ) {
        $this->key = sanitize_key( $key );
        $this->label = ucfirst( $this->key );
        $this->rows = $rows;
        $this->returns_error = (bool) $returns_error;
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $query, $context, $group );
        return $this->returns_error ? new WP_Error( 'search_test_provider_failed' ) : $this->rows;
    }

    public function search_truncated() {
        return $this->truncated;
    }
}

function search_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['search_test_passes'] = $passes;
}

$GLOBALS['search_actor_id'] = 0;
$GLOBALS['search_actor_state'] = 'anonymous';
$GLOBALS['search_actor_admin'] = false;
$anonymous_context = IARF_Search_Access_Context::current();
search_assert( $anonymous_context->actor_class() === 'anonymous', 'signed-out visitors receive the anonymous projection' );
search_assert( $anonymous_context->effective_user_id() === 0, 'anonymous search never gains a member identity' );

$GLOBALS['search_actor_id'] = 5;
$GLOBALS['search_actor_state'] = 'pending';
$restricted_context = IARF_Search_Access_Context::current();
search_assert( $restricted_context->actor_class() === 'restricted', 'pending accounts receive public-safe search semantics' );
search_assert( $restricted_context->effective_user_id() === 0, 'restricted accounts cannot reach member providers through an authenticated ID' );

$GLOBALS['search_actor_id'] = 6;
$GLOBALS['search_actor_state'] = 'approved';
$approved_context = IARF_Search_Access_Context::current();
search_assert( $approved_context->actor_class() === 'approved_member', 'approved accounts receive member search semantics' );
search_assert( $approved_context->effective_user_id() === 6, 'approved accounts retain their canonical actor ID' );

$GLOBALS['search_group_statuses'] = [ 10 => 'public', 11 => 'private' ];
$GLOBALS['search_actor_groups'] = [ 6 => [ 11 ] ];
search_assert( ! $restricted_context->can_search_group( 10 ), 'restricted accounts cannot invoke relationship-scoped group search' );
search_assert( $approved_context->can_search_group( 10 ), 'approved members may search an accessible public group' );
search_assert( $approved_context->can_search_group( 11 ), 'group members may search their private group' );

$GLOBALS['search_actor_id'] = 7;
$GLOBALS['search_actor_state'] = 'suspended';
$GLOBALS['search_actor_admin'] = true;
$admin_context = IARF_Search_Access_Context::current();
search_assert( $admin_context->actor_class() === 'administrator', 'site administrators retain audit search semantics' );
search_assert( $admin_context->effective_user_id() === 7, 'administrator policy is derived server-side' );

$GLOBALS['search_drive_active'] = true;
$GLOBALS['search_group_ids'] = [ 'trustees-work-group' => 10 ];
$GLOBALS['search_drive_folders'] = [
    10 => [
        [ 'id' => 'trustee-root-one', 'name' => 'Governance' ],
        (object) [ 'id' => 'trustee-root-two', 'name' => 'Meetings' ],
        [ 'id' => '../invalid-root', 'name' => 'Invalid' ],
    ],
];
$GLOBALS['search_member_types'] = [
    6 => [],
    8 => [ 'trustees' ],
    9 => [ 'trustee' ],
];

$GLOBALS['search_actor_id'] = 8;
$GLOBALS['search_actor_state'] = 'approved';
$GLOBALS['search_actor_admin'] = false;
$plural_trustee_context = IARF_Search_Access_Context::current();
$drive_provider = new IARF_Search_Provider_Drive();
search_assert(
    is_array( $drive_provider->descriptor( $plural_trustee_context, 'global' ) ),
    'the production canonical trustees member type receives Trustee Drive'
);
search_assert(
    $GLOBALS['search_drive_group_requested'] === 10,
    'Trustee Drive resolves the configured Trustees Working Group'
);

$GLOBALS['search_actor_id'] = 9;
$legacy_trustee_context = IARF_Search_Access_Context::current();
search_assert(
    is_array( ( new IARF_Search_Provider_Drive() )->descriptor( $legacy_trustee_context, 'global' ) ),
    'the legacy singular trustee member type remains compatible'
);
search_assert(
    is_array( ( new IARF_Search_Provider_Drive() )->descriptor( $admin_context, 'global' ) ),
    'site administrators receive Trustee Drive when its configured roots are active'
);
search_assert(
    ( new IARF_Search_Provider_Drive() )->descriptor( $approved_context, 'global' ) === null,
    'ordinary approved members cannot discover Trustee Drive'
);

$GLOBALS['search_drive_folders'][10] = [];
search_assert(
    ( new IARF_Search_Provider_Drive() )->descriptor( $plural_trustee_context, 'global' ) === null,
    'Trustee Drive fails closed when its configured roots are absent'
);
$GLOBALS['search_drive_folders'][10] = [
    [ 'id' => 'trustee-root-one', 'name' => 'Governance' ],
    [ 'id' => 'trustee-root-two', 'name' => 'Meetings' ],
];
$GLOBALS['search_drive_results'] = [
    [
        'id'        => 'board-minutes',
        'name'      => 'Board minutes',
        'url'       => 'https://drive.google.com/file/d/board-minutes/view',
        'mime'      => 'application/pdf',
        'thumbnail' => 'https://drive.google.com/thumbnail?id=board-minutes',
        'modified'  => '2026-07-01T12:00:00Z',
        'parents'   => [ 'trustee-root-one' ],
    ],
];
$drive_query = IARF_Search_Query::from_values( [ 'term' => 'board', 'per_page' => 6 ] );
$drive_results = ( new IARF_Search_Provider_Drive() )->search(
    $drive_query,
    $plural_trustee_context
);
search_assert(
    $GLOBALS['search_drive_call']['root_ids'] === [ 'trustee-root-one', 'trustee-root-two' ],
    'Trustee Drive searches only the configured group roots'
);
search_assert(
    $GLOBALS['search_drive_call']['limit'] === 24,
    'Trustee Drive requests the service maximum for its bounded 48-candidate lookup'
);
search_assert(
    count( $drive_results ) === 1 && $drive_results[0]['provider'] === 'gdrive',
    'root-contained Drive candidates retain the canonical provider projection'
);
$GLOBALS['search_drive_results'] = new WP_Error( 'drive_search_failed' );
search_assert(
    is_wp_error( $drive_provider->search( $drive_query, $plural_trustee_context ) ),
    'Trustee Drive preserves provider errors for partial search status'
);
$group_documents_provider = new IARF_Search_Provider_Group_Documents();
search_assert(
    is_wp_error( $group_documents_provider->search( $drive_query, $approved_context, (object) [ 'id' => 10 ] ) ),
    'group-document Drive preserves provider errors for partial search status'
);
search_assert(
    $GLOBALS['search_drive_call']['limit'] === 24,
    'group-document Drive requests a bounded page-independent candidate lookup'
);
$GLOBALS['search_drive_results'] = [];

$query = IARF_Search_Query::from_values( [
    'term'              => 'history "religious freedom" -archive',
    'filters'           => [ 'posts', 'posts', 'Events', 'bad key' ],
    'per_page'          => 99,
    'prioritize_titles' => true,
    'minimum_length'    => 3,
] );

search_assert( $query->raw() === 'history "religious freedom" -archive', 'raw query is bounded and retained' );
search_assert( $query->normalized() === 'history religious freedom', 'positive-term order follows user input' );
search_assert( $query->include_terms() === [ 'history' ], 'keywords are parsed once' );
search_assert( $query->exact_phrases() === [ 'religious freedom' ], 'quoted phrases are parsed' );
search_assert( $query->excluded_terms() === [ 'archive' ], 'excluded terms are parsed' );
search_assert( $query->requested_providers() === [ 'posts', 'events', 'badkey' ], 'provider keys are sanitized and deduplicated' );
search_assert( $query->per_provider() === 10, 'provider result limit is clamped' );
search_assert( $query->page() === 1 && $query->result_offset() === 0, 'search query defaults to its first result page' );
search_assert( $query->candidate_limit() === 120, 'candidate fetch limit is fixed independently of page size' );
search_assert( $query->is_executable(), 'valid query reaches providers' );
search_assert(
    $query->matches( 'A history', 'Work on religious freedom', 'Current' ),
    'required terms may match across title, body, and metadata'
);
search_assert(
    ! $query->matches( 'A history archive', 'Work on religious freedom', 'Current' ),
    'an exclusion rejects an otherwise matching result'
);

$rank_query = IARF_Search_Query::from_values( [
    'term'              => '"religious freedom"',
    'prioritize_titles' => true,
] );
$exact_score = $rank_query->score( 'Religious Freedom', '', '', gmdate( 'Y-m-d H:i:s' ) );
$prefix_score = $rank_query->score( 'Religious Freedom Today', '', '', '2010-01-01' );
$metadata_score = $rank_query->score( 'Annual report', '', 'Religious freedom', '2010-01-01' );
$body_score = $rank_query->score( 'Annual report', 'A religious freedom programme', '', '2010-01-01' );
search_assert( $exact_score > $prefix_score, 'exact titles outrank title prefixes' );
search_assert( $prefix_score > $metadata_score, 'title matches outrank metadata matches' );
search_assert( $metadata_score > $body_score, 'metadata matches outrank body-only matches' );

$duplicate = IARF_Search_Query::from_values( [ 'term' => 'freedom "freedom"' ] );
search_assert( $duplicate->include_terms() === [], 'quoted duplicates do not inflate keyword relevance' );
search_assert( $duplicate->exact_phrases() === [ 'freedom' ], 'quoted duplicates retain exact semantics' );
search_assert( $duplicate->normalized() === 'freedom', 'duplicate positive terms normalize once' );

$single_character = IARF_Search_Query::from_values( [ 'term' => 'a -x' ] );
search_assert( ! $single_character->has_positive_terms(), 'single-character fragments are ignored' );
search_assert( ! $single_character->is_executable(), 'single-character searches do not execute' );

$latin_anonymous = IARF_Search_Query::from_values( [ 'term' => 'ab' ] );
$latin_member = IARF_Search_Query::from_values( [ 'term' => 'ab', 'minimum_length' => 2 ] );
search_assert( $latin_anonymous->minimum_length() === 3 && ! $latin_anonymous->is_executable(), 'anonymous Latin searches retain a three-character minimum' );
search_assert( $latin_member->minimum_length() === 2 && $latin_member->is_executable(), 'member Latin searches retain a two-character minimum' );
foreach ( [ '東京', 'かな', 'カナ', '한글' ] as $cjk_term ) {
    $cjk_query = IARF_Search_Query::from_values( [ 'term' => $cjk_term ] );
    search_assert( $cjk_query->minimum_length() === 2 && $cjk_query->is_executable(), 'two-character Han, Hiragana, Katakana, and Hangul searches are executable' );
}
$excluded_cjk = IARF_Search_Query::from_values( [ 'term' => 'ab -自由' ] );
search_assert( $excluded_cjk->minimum_length() === 3 && ! $excluded_cjk->is_executable(), 'excluded CJK terms do not lower the anonymous Latin minimum' );

$bounded_low = IARF_Search_Query::from_values( [ 'term' => 'needle', 'page' => -8, 'per_page' => 3 ] );
$bounded_high = IARF_Search_Query::from_values( [ 'term' => 'needle', 'page' => 999, 'per_page' => 3 ] );
search_assert( $bounded_low->page() === 1 && $bounded_low->result_offset() === 0, 'from_values clamps invalid low pages to one' );
search_assert( $bounded_high->page() === 10 && $bounded_high->result_offset() === 27, 'from_values clamps high pages to ten and computes a finite offset' );
$request_query = IARF_Search_Query::from_request(
    new Search_Test_Request( [ 'term' => 'needle', 'filters' => [], 'per_page' => 3, 'page' => 2, 'prioritize_titles' => true ] ),
    $anonymous_context
);
search_assert( $request_query->page() === 2 && $request_query->result_offset() === 3, 'REST request page is retained by the immutable query' );
$rest_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-search-rest.php' );
search_assert(
    str_contains( $rest_source, "'page' => [" )
        && str_contains( $rest_source, "'minimum'     => 1" )
        && str_contains( $rest_source, "'maximum'     => IARF_Search_Query::MAX_PAGE" ),
    'REST exposes a validated finite page range'
);

$too_many = IARF_Search_Query::from_values( [
    'term' => implode( ' ', [ 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven' ] ),
] );
search_assert( $too_many->validation_error() === '' && $too_many->normalized() === 'one two three four five six seven eight nine ten', 'a search of more than ten words uses the first ten' );
search_assert( $too_many->is_executable(), 'a search of more than ten words is carried out' );

$too_many_excluded = IARF_Search_Query::from_values( [ 'term' => 'freedom -one -two -three -four -five -six' ] );
search_assert( $too_many_excluded->validation_error() !== '', 'excluded-term count is bounded with a validation error' );
search_assert( ! $too_many_excluded->is_executable(), 'invalid bounded queries never reach providers' );

$excerpt = $query->smart_excerpt(
    '<p>Long introductory material that should be omitted from the final result. '
    . 'The central section discusses religious freedom in considerable detail for readers.</p>',
    80
);
search_assert( str_contains( strtolower( $excerpt ), 'religious freedom' ), 'smart excerpt centers a positive match' );

$descriptor = [
    'key'         => 'library',
    'label'       => 'Free Library',
    'result_noun' => 'item',
    'order'       => 40,
];
$normalized = IARF_Search_Result::normalize( [
    'id'           => 42,
    'title'        => '<b>Freedom handbook</b>',
    'url'          => '/library/item/freedom-handbook/',
    'excerpt'      => '<script>alert(1)</script> A useful guide',
    'image'        => 'https://example.test/cover.jpg',
    'image_srcset' => 'https://example.test/cover-160.jpg 160w, javascript:alert(1) 2x',
    'image_width'  => 160,
    'image_height' => 240,
    'badges'       => [ '<em>Book</em>' ],
    'score'        => 123.5,
], $descriptor );
search_assert( is_array( $normalized ), 'valid provider result is normalized' );
search_assert( $normalized['title'] === 'Freedom handbook', 'result text is projected as plain text' );
search_assert( $normalized['excerpt'] === 'alert(1) A useful guide', 'result excerpts cannot inject markup' );
search_assert( $normalized['image_srcset'] === 'https://example.test/cover-160.jpg 160w', 'unsafe srcset candidates are removed' );
search_assert( $normalized['id'] === 'library:42', 'result identity is provider scoped' );
$public = IARF_Search_Result::public_projection( $normalized );
search_assert( ! array_key_exists( '_score', $public ), 'ranking internals are excluded from the response' );
search_assert( ! array_key_exists( '_sort_date', $public ), 'sort internals are excluded from the response' );

$unsafe = IARF_Search_Result::normalize( [
    'title' => 'Unsafe',
    'url'   => 'javascript:alert(1)',
], $descriptor );
search_assert( $unsafe === null, 'unsafe result URLs are discarded' );

$ranked = [
    [ 'id' => 'low', '_score' => 20, '_provider_order' => 10, '_sort_date' => 200 ],
    [ 'id' => 'high', '_score' => 30, '_provider_order' => 90, '_sort_date' => 100 ],
    [ 'id' => 'tie', '_score' => 20, '_provider_order' => 5, '_sort_date' => 50 ],
];
usort( $ranked, [ 'IARF_Search_Service', 'compare_results' ] );
search_assert( array_column( $ranked, 'id' ) === [ 'high', 'tie', 'low' ], 'merged ranking uses score before provider order and date' );

$course_query = IARF_Search_Query::from_values( [ 'term' => 'catalogue' ] );
( new IARF_Search_Provider_Courses() )->search( $course_query, $approved_context );
search_assert(
    IARF_Course_Service::$last_get_courses === [ 'catalog', 6, [ 'candidate_limit' => 120, 'fields' => 'card' ] ],
    'course search requests the bounded card projection for the effective actor'
);
// Production course-service option forwarding is exercised by lms_catalogue_permission_record_test.php.
$meetings_provider_source = file_get_contents(
    dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-meetings.php'
);
$meetings_service_source = file_get_contents(
    dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php'
);
$meetings_read_source = file_get_contents(
    dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-read-store.php'
);
search_assert(
    str_contains( $meetings_provider_source, "'per_page' => min( 100, \$candidate_limit )" )
        && str_contains( $meetings_provider_source, "'page'     => 1" )
        && str_contains( $meetings_service_source, '( new IARF_Meeting_Read_Store() )->search( $group_id, $term, $limit )' )
        && str_contains( $meetings_read_source, 'min( 120, (int) $limit )' ),
    'meeting search and its compatibility fallback use finite page-independent candidate bounds'
);

$ranked_rows = [
    [ 'id' => 'low', 'title' => 'Needle low', 'url' => '/search/low/', 'score' => 10 ],
    [ 'id' => 'high', 'title' => 'Needle high', 'url' => '/search/high/', 'score' => 30 ],
    [ 'id' => 'middle', 'title' => 'Needle middle', 'url' => '/search/middle/', 'score' => 20 ],
];
$ordered_provider = new Search_Test_Provider( 'ordered', $ranked_rows );
$error_provider = new Search_Test_Provider( 'broken', [], true );
$GLOBALS['search_filters']['iarf_network_search_providers'] = [ $ordered_provider, $error_provider ];
$page_one_query = IARF_Search_Query::from_values( [
    'term' => 'needle',
    'filters' => [ 'ordered' ],
    'page' => 1,
    'per_page' => 2,
] );
$page_two_query = IARF_Search_Query::from_values( [
    'term' => 'needle',
    'filters' => [ 'ordered' ],
    'page' => 2,
    'per_page' => 2,
] );
$search_service = new IARF_Search_Service();
$page_one = $search_service->search( $page_one_query, $approved_context );
$page_two = $search_service->search( $page_two_query, $approved_context );
$ordered_status = array_values( array_filter( $page_two['meta']['provider_status'], static function( $status ) {
    return $status['key'] === 'ordered';
} ) )[0];
search_assert( array_column( $page_one['results'], 'resource_id' ) === [ 'high', 'middle' ], 'provider results are sorted before page one is sliced' );
search_assert( array_column( $page_two['results'], 'resource_id' ) === [ 'low' ], 'provider page offsets preserve stable rank across pages' );
search_assert( $page_two['meta']['page'] === 2 && $page_two['meta']['total'] === 1, 'meta page and total describe the returned page' );
search_assert( $ordered_status['has_more'] === false && $ordered_status['limited'] === false, 'provider status describes the normalized candidate set' );

$ordered_provider->rows = [
    [ 'id' => 'duplicate-lower', 'title' => 'Needle shared', 'url' => '/search/shared/', 'score' => 20 ],
    [ 'id' => 'duplicate-higher', 'title' => 'Needle shared', 'url' => '/search/shared/', 'score' => 30 ],
    [ 'id' => 'unique', 'title' => 'Needle unique', 'url' => '/search/unique/', 'score' => 10 ],
];
$duplicate_page_one = $search_service->search( IARF_Search_Query::from_values( [
    'term' => 'needle', 'filters' => [ 'ordered' ], 'page' => 1, 'per_page' => 1,
] ), $approved_context );
$duplicate_page_two = $search_service->search( IARF_Search_Query::from_values( [
    'term' => 'needle', 'filters' => [ 'ordered' ], 'page' => 2, 'per_page' => 1,
] ), $approved_context );
$duplicate_page_three = $search_service->search( IARF_Search_Query::from_values( [
    'term' => 'needle', 'filters' => [ 'ordered' ], 'page' => 3, 'per_page' => 1,
] ), $approved_context );
$duplicate_page_two_status = array_values( array_filter( $duplicate_page_two['meta']['provider_status'], static function( $status ) {
    return $status['key'] === 'ordered';
} ) )[0];
$duplicate_page_three_status = array_values( array_filter( $duplicate_page_three['meta']['provider_status'], static function( $status ) {
    return $status['key'] === 'ordered';
} ) )[0];
search_assert( array_column( $duplicate_page_one['results'], 'resource_id' ) === [ 'duplicate-higher' ], 'the highest-ranked of several results sharing an address and title leads' );
search_assert( array_column( $duplicate_page_two['results'], 'resource_id' ) === [ 'duplicate-lower' ], 'a result with its own id keeps its page slot even when its address and title match another' );
search_assert( $duplicate_page_two_status['has_more'] === true, 'has_more counts results with different ids that share an address and title' );
search_assert( array_column( $duplicate_page_three['results'], 'resource_id' ) === [ 'unique' ] && $duplicate_page_three_status['has_more'] === false, 'paging reaches every distinct result and ends without a phantom later page' );

$ordered_provider->rows = [
    [ 'id' => 'repeated', 'title' => 'Needle same', 'url' => '/search/same/', 'score' => 20 ],
    [ 'id' => 'repeated', 'title' => 'Needle same', 'url' => '/search/same/', 'score' => 10 ],
];
$duplicate_only_page_one = $search_service->search( IARF_Search_Query::from_values( [
    'term' => 'needle', 'filters' => [ 'ordered' ], 'page' => 1, 'per_page' => 1,
] ), $approved_context );
search_assert( array_column( $duplicate_only_page_one['results'], 'resource_id' ) === [ 'repeated' ], 'the same provider and id is one result' );
$duplicate_only_page_two = $search_service->search( IARF_Search_Query::from_values( [
    'term' => 'needle', 'filters' => [ 'ordered' ], 'page' => 2, 'per_page' => 1,
] ), $approved_context );
$duplicate_only_status = array_values( array_filter( $duplicate_only_page_two['meta']['provider_status'], static function( $status ) {
    return $status['key'] === 'ordered';
} ) )[0];
search_assert( $duplicate_only_page_two['results'] === [] && $duplicate_only_status['has_more'] === false, 'duplicate-only candidates yield no empty page marked as more results' );

$ordered_provider->rows = [
    [ 'id' => 'one', 'title' => 'Needle one', 'url' => '/search/one/', 'score' => 2 ],
    [ 'id' => 'invalid', 'title' => 'Needle invalid', 'url' => 'javascript:alert(1)', 'score' => 3 ],
    [ 'id' => 'two', 'title' => 'Needle two', 'url' => '/search/two/', 'score' => 1 ],
];
$normalized_query = IARF_Search_Query::from_values( [
    'term' => 'needle',
    'filters' => [ 'ordered' ],
    'page' => 2,
    'per_page' => 1,
] );
$normalized_page = $search_service->search( $normalized_query, $approved_context );
$normalized_status = array_values( array_filter( $normalized_page['meta']['provider_status'], static function( $status ) {
    return $status['key'] === 'ordered';
} ) )[0];
search_assert( count( $normalized_page['results'] ) === 1 && $normalized_status['has_more'] === false, 'invalid results cannot create a false has_more state' );

$GLOBALS['search_filters']['iarf_network_search_providers'] = [ $ordered_provider, $error_provider ];
$ordered_provider->rows = $ranked_rows;
$partial_query = IARF_Search_Query::from_values( [
    'term' => 'needle',
    'filters' => [ 'ordered', 'broken' ],
    'per_page' => 2,
] );
$partial = $search_service->search( $partial_query, $approved_context );
$broken_status = array_values( array_filter( $partial['meta']['provider_status'], static function( $status ) {
    return $status['key'] === 'broken';
} ) )[0];
search_assert( count( $partial['results'] ) === 2, 'one provider failure does not discard another provider’s results' );
search_assert( $broken_status['status'] === 'unavailable' && $broken_status['has_more'] === false, 'provider WP_Error is represented as partial unavailable status' );

$ordered_provider->rows = [];
for ( $candidate_id = 1; $candidate_id <= 121; $candidate_id++ ) {
    $ordered_provider->rows[] = [
        'id' => (string) $candidate_id,
        'title' => 'Needle candidate ' . $candidate_id,
        'url' => '/search/candidate-' . $candidate_id . '/',
        'score' => 1,
    ];
}
$cap_query = IARF_Search_Query::from_values( [
    'term' => 'needle',
    'filters' => [ 'ordered' ],
    'page' => 10,
    'per_page' => 10,
] );
$capped_page = $search_service->search( $cap_query, $approved_context );
$capped_status = array_values( array_filter( $capped_page['meta']['provider_status'], static function( $status ) {
    return $status['key'] === 'ordered';
} ) )[0];
search_assert( count( $capped_page['results'] ) === 10 && $capped_page['meta']['page'] === 10, 'page ten stays within the finite candidate window' );
search_assert( $capped_status['limited'] === true && $capped_status['has_more'] === true, 'candidate cap and remaining normalized results are reported separately' );
unset( $GLOBALS['search_filters']['iarf_network_search_providers'] );

$capped_provider = new Search_Test_Provider( 'capped', [
    [ 'id' => 'capped-one', 'title' => 'Needle capped', 'url' => '/search/capped/', 'score' => 5 ],
] );
$capped_provider->truncated = true;
$GLOBALS['search_filters']['iarf_network_search_providers'] = [ $capped_provider ];
$capped_response = $search_service->search( IARF_Search_Query::from_values( [
    'term' => 'needle', 'filters' => [ 'capped' ],
] ), $approved_context );
$capped_source = array_values( array_filter( $capped_response['meta']['provider_status'], static function( $status ) {
    return $status['key'] === 'capped';
} ) )[0];
search_assert( $capped_source['limited'] === true, 'a source that stopped at its candidate cap is reported as limited, even with few results' );
unset( $GLOBALS['search_filters']['iarf_network_search_providers'] );

$messages_provider = file_get_contents(
    dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-messages.php'
);
search_assert( str_contains( $messages_provider, 'p.is_deleted = 0' ), 'message search requires an active participant relationship' );
search_assert( str_contains( $messages_provider, 'iarf_chat_threads' ), 'message search includes canonical conversation subjects' );
search_assert( str_contains( $messages_provider, 'p_lookup.user_id != %d' ), 'message search can match other participant names without turning the actor name into a universal hit' );
search_assert( str_contains( $messages_provider, 'IARF_User_Avatar_Media_Service' ), 'message results use the Network avatar derivative service' );

$security_core = file_get_contents(
    dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php'
);
search_assert(
    str_contains( $security_core, "'GET /iarf/v1/search'" )
        && str_contains( $security_core, 'anonymous provider/result projection' ),
    'restricted logged-in actors can reach only the explicitly anonymous-capable search projection'
);

echo 'Search engine tests passed (' . (int) $GLOBALS['search_test_passes'] . " assertions).\n";
