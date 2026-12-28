<?php
/**
 * The activity feed's tag filter matches a whole tag, not a part of one.
 *
 * Tags are stored as one comma-separated string, as save_activity_tags_meta() writes it. Filtering by "art"
 * must find "art" and "art,policy" but not "heart" or "martial", and "course-1" must not find "course-10".
 * The filter is the real closure registered on bp_rest_activity_get_items_query_args; add_filter() and
 * add_action() are the only stand-ins, and the query is matched here with PCRE, which reads these patterns
 * the way MySQL's REGEXP does.
 */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['tag_filter_test_hooks'] = [];
$GLOBALS['tag_filter_test_assertions'] = 0;

function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    unset( $priority, $accepted_args );
    $GLOBALS['tag_filter_test_hooks'][ $hook ][] = $callback;
    return true;
}

function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    unset( $hook, $callback, $priority, $accepted_args );
    return true;
}

function __return_true(): bool {
    return true;
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
}

function tag_filter_assert( bool $condition, string $message ): void {
    $GLOBALS['tag_filter_test_assertions']++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL activity tag filter: {$message}\n" );
        exit( 1 );
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-hooks.php';

final class Tag_Filter_Request {
    public function __construct( private array $params ) {}

    public function get_param( string $name ) {
        return $this->params[ $name ] ?? null;
    }
}

$query_filters = $GLOBALS['tag_filter_test_hooks']['bp_rest_activity_get_items_query_args'] ?? [];
tag_filter_assert( 1 === count( $query_filters ), 'the activity query filter is registered once' );

$filter = $query_filters[0];
$args   = $filter( [], new Tag_Filter_Request( [ 'tag' => 'art' ] ) );

$tag_clause = $args['meta_query'][0] ?? [];
tag_filter_assert( 'iarf_activity_tags' === ( $tag_clause['key'] ?? '' ), 'the tag clause reads the stored tags' );
tag_filter_assert( 'REGEXP' === ( $tag_clause['compare'] ?? '' ), 'a tag is matched as a whole value, not with LIKE' );

// The stored strings, in the shape save_activity_tags_meta() writes them.
$stored = [
    'art'         => true,
    'art,policy'  => true,
    'policy,art'  => true,
    'policy, art' => true,
    'art , policy' => true,
    'heart'       => false,
    'martial'     => false,
    'art-school'  => false,
    'modern art'  => false,
];

$pattern = '~' . $tag_clause['value'] . '~'; // PCRE reads the POSIX class [[:space:]] as MySQL does.
foreach ( $stored as $value => $should_match ) {
    $matched = 1 === preg_match( $pattern, $value );
    tag_filter_assert( $should_match === $matched, "the tag 'art' against stored '{$value}'" );
}

$course_args   = $filter( [], new Tag_Filter_Request( [ 'tag' => 'course-1' ] ) );
$course_clause = $course_args['meta_query'][0];
$course_pattern = '~' . $course_clause['value'] . '~';
tag_filter_assert( 0 === preg_match( $course_pattern, 'course-10,type:discussion' ), 'course-1 does not match course-10' );
tag_filter_assert( 1 === preg_match( $course_pattern, 'type:discussion,course-1' ), 'course-1 matches a course-1 tag in a list' );

echo "PASS activity tag filter matches whole tags ({$GLOBALS['tag_filter_test_assertions']} assertions)\n";
