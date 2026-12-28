<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

// Scoped TOPIC-GUEST OPINION POLL permission behavior tests.
//
// Exercises the real IARF_Polls_Service::get_poll_response() / cast_vote()
// against the real iarf_user_can_view_activity() canonical guard with stubbed
// WP/BuddyPress storage. Covers: invited topic guest read+vote on the owning
// topic only, outsider/revoked/cross-topic denial, mods still allowed, course
// restricted polls not leaking via the poll endpoint, orphan/broken activity
// links handled conservatively, anonymous ballot privacy preserved, and the
// unrelated scheduling-poll gate left untouched.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

class WP_Error {
    private string $code;
    private string $message;
    private mixed $data;
    public function __construct( string $code = '', string $message = '', mixed $data = '' ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $thing ): bool {
    return $thing instanceof WP_Error;
}

// ---------------------------------------------------------------- Fixtures.

$GLOBALS['poll_access_groups'] = [
    10 => [ 'id' => 10, 'status' => 'private' ],
    20 => [ 'id' => 20, 'status' => 'public' ],
];
$GLOBALS['poll_access_members'] = [ 10 => [ 9 ] ];
$GLOBALS['poll_access_admins'] = [ 10 => [ 2 ] ];
$GLOBALS['poll_access_mods'] = [ 10 => [ 8 ] ];
$GLOBALS['poll_access_super_admins'] = [];
$GLOBALS['poll_access_invites'] = [
    [ 'group_id' => 10, 'topic' => 'Alpha', 'user_id' => 5, 'status' => 'active' ],
    [ 'group_id' => 10, 'topic' => 'Alpha', 'user_id' => 7, 'status' => 'revoked' ],
];
$GLOBALS['poll_access_activities'] = [
    1001 => [ 'id' => 1001, 'component' => 'groups', 'item_id' => 10, 'user_id' => 9, 'hide_sitewide' => 1, 'is_spam' => 0, 'type' => 'iarf_poll' ],
    1002 => [ 'id' => 1002, 'component' => 'groups', 'item_id' => 10, 'user_id' => 9, 'hide_sitewide' => 1, 'is_spam' => 0, 'type' => 'iarf_poll' ],
    1003 => [ 'id' => 1003, 'component' => 'groups', 'item_id' => 20, 'user_id' => 9, 'hide_sitewide' => 0, 'is_spam' => 0, 'type' => 'iarf_poll' ],
    1004 => [ 'id' => 1004, 'component' => 'groups', 'item_id' => 10, 'user_id' => 9, 'hide_sitewide' => 1, 'is_spam' => 0, 'type' => 'iarf_poll' ],
    1005 => [ 'id' => 1005, 'component' => 'groups', 'item_id' => 10, 'user_id' => 9, 'hide_sitewide' => 1, 'is_spam' => 0, 'type' => 'iarf_poll' ],
    1006 => [ 'id' => 1006, 'component' => 'activity', 'item_id' => 0, 'user_id' => 9, 'hide_sitewide' => 1, 'is_spam' => 0, 'type' => 'iarf_poll' ],
];
$GLOBALS['poll_access_meta'] = [
    1001 => [ 'iarf_topic_title' => 'Alpha', 'iarf_meeting_id' => 0, 'iarf_activity_tags' => '' ],
    1002 => [ 'iarf_topic_title' => 'Beta', 'iarf_meeting_id' => 0, 'iarf_activity_tags' => '' ],
    1003 => [ 'iarf_topic_title' => '', 'iarf_meeting_id' => 0, 'iarf_activity_tags' => '' ],
    1004 => [ 'iarf_topic_title' => 'Alpha', 'iarf_meeting_id' => 0, 'iarf_activity_tags' => 'course-999' ],
    1005 => [ 'iarf_topic_title' => 'Alpha', 'iarf_meeting_id' => 0, 'iarf_activity_tags' => '' ],
    1006 => [ 'iarf_topic_title' => '', 'iarf_meeting_id' => 0, 'iarf_activity_tags' => 'course-1' ],
];
$GLOBALS['poll_access_polls'] = [
    100 => [ 'id' => 100, 'question' => 'Owning topic poll', 'is_anonymous' => 0, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 1, 'show_results_to_voters' => 0, 'expires_at' => null ],
    200 => [ 'id' => 200, 'question' => 'Other topic poll', 'is_anonymous' => 0, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 1, 'show_results_to_voters' => 0, 'expires_at' => null ],
    300 => [ 'id' => 300, 'question' => 'Public group poll', 'is_anonymous' => 0, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 1, 'show_results_to_voters' => 0, 'expires_at' => null ],
    400 => [ 'id' => 400, 'question' => 'Course restricted poll', 'is_anonymous' => 0, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 1, 'show_results_to_voters' => 0, 'expires_at' => null ],
    500 => [ 'id' => 500, 'question' => 'Unlinked poll', 'is_anonymous' => 0, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 1, 'show_results_to_voters' => 0, 'expires_at' => null ],
    600 => [ 'id' => 600, 'question' => 'Broken link poll', 'is_anonymous' => 0, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 1, 'show_results_to_voters' => 0, 'expires_at' => null ],
    700 => [ 'id' => 700, 'question' => 'Anonymous topic poll', 'is_anonymous' => 1, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 0, 'show_results_to_voters' => 0, 'expires_at' => null ],
    800 => [ 'id' => 800, 'question' => 'Course discussion poll', 'is_anonymous' => 0, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 1, 'show_results_to_voters' => 0, 'expires_at' => null ],
];
$GLOBALS['poll_access_poll_activity'] = [
    100 => 1001,
    200 => 1002,
    300 => 1003,
    400 => 1004,
    600 => 9999, // Linked activity does not exist.
    700 => 1005,
    800 => 1006,
];
$GLOBALS['poll_access_options'] = [
    100 => [ [ 'id' => 11, 'text' => 'A', 'vote_count' => 0 ], [ 'id' => 12, 'text' => 'B', 'vote_count' => 0 ] ],
    200 => [ [ 'id' => 21, 'text' => 'A', 'vote_count' => 0 ], [ 'id' => 22, 'text' => 'B', 'vote_count' => 0 ] ],
    300 => [ [ 'id' => 31, 'text' => 'A', 'vote_count' => 0 ], [ 'id' => 32, 'text' => 'B', 'vote_count' => 0 ] ],
    400 => [ [ 'id' => 41, 'text' => 'A', 'vote_count' => 0 ], [ 'id' => 42, 'text' => 'B', 'vote_count' => 0 ] ],
    500 => [ [ 'id' => 51, 'text' => 'A', 'vote_count' => 0 ] ],
    600 => [ [ 'id' => 61, 'text' => 'A', 'vote_count' => 0 ] ],
    700 => [ [ 'id' => 71, 'text' => 'A', 'vote_count' => 0 ] ],
    800 => [ [ 'id' => 81, 'text' => 'A', 'vote_count' => 0 ], [ 'id' => 82, 'text' => 'B', 'vote_count' => 0 ] ],
];
$GLOBALS['poll_access_votes'] = [];    // Each: ['poll_id'=>, 'option_id'=>, 'user_id'=>].
$GLOBALS['poll_access_tracking'] = []; // Each: ['poll_id'=>, 'user_id'=>].

// ---------------------------------------------------------------- WP/BP stubs.

function add_action( mixed ...$args ): void {}
function add_filter( mixed ...$args ): void {}
function get_option( string $name, mixed $default = false ): mixed { return $default; }
function update_option( string $name, mixed $value ): bool { return true; }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_current_user_id(): int { return 0; }
function user_can( int $user_id, string $cap ): bool { return false; }
function is_super_admin( mixed $user_id = null ): bool {
    return in_array( (int) $user_id, $GLOBALS['poll_access_super_admins'] ?? [], true );
}
function is_user_logged_in(): bool { return false; }
function get_avatar_url( mixed $id, array $args = [] ): string { return 'https://example.invalid/avatar'; }
function bp_core_get_user_displayname( int $user_id ): string { return 'User ' . $user_id; }
function bp_activity_get_meta( int $activity_id, string $key, bool $single = true ): mixed {
    return $GLOBALS['poll_access_meta'][ $activity_id ][ $key ] ?? '';
}
function groups_get_group( array $args ): ?object {
    $group = $GLOBALS['poll_access_groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null;
    return $group ? (object) $group : null;
}
function groups_is_user_member( int $user_id, int $group_id ): bool {
    return in_array( $user_id, $GLOBALS['poll_access_members'][ $group_id ] ?? [], true );
}
function groups_is_user_admin( int $user_id, int $group_id ): bool {
    return in_array( $user_id, $GLOBALS['poll_access_admins'][ $group_id ] ?? [], true );
}
function groups_is_user_mod( int $user_id, int $group_id ): bool {
    return in_array( $user_id, $GLOBALS['poll_access_mods'][ $group_id ] ?? [], true );
}

final class BP_Activity_Activity {
    public mixed $id = null;
    public string $component = '';
    public int $item_id = 0;
    public int $user_id = 0;
    public mixed $hide_sitewide = 0;
    public mixed $is_spam = 0;
    public string $type = '';
    public function __construct( int $id = 0 ) {
        $row = $GLOBALS['poll_access_activities'][ (int) $id ] ?? null;
        if ( is_array( $row ) ) {
            foreach ( $row as $key => $value ) {
                $this->$key = $value;
            }
        }
    }
}

final class Poll_Access_Test_DB {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    private int $next_id = 9000;

    public function prepare( string $query, mixed ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) || is_float( $arg ) || ( is_string( $arg ) && preg_match( '/^-?\d+$/', $arg ) )
                ? (string) (int) $arg
                : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[ds]/', $replacement, $query, 1 );
        }
        return $query;
    }

    public function get_row( string $query ): ?object {
        if ( str_contains( $query, 'iarf_activity_polls' ) && preg_match( '/WHERE id\s*=\s*(\d+)/', $query, $m ) ) {
            $poll = $GLOBALS['poll_access_polls'][ (int) $m[1] ] ?? null;
            return $poll ? (object) $poll : null;
        }
        return null;
    }

    public function get_var( string $query ): mixed {
        if ( str_contains( $query, "meta_key = 'iarf_poll_id'" ) && preg_match( "/meta_value\s*=\s*'?(\d+)'?/", $query, $m ) ) {
            return $GLOBALS['poll_access_poll_activity'][ (int) $m[1] ] ?? null;
        }
        if ( str_contains( $query, 'iarf_topic_access' ) ) {
            preg_match( '/group_id\s*=\s*(\d+)/', $query, $g );
            preg_match( "/topic_title\s*=\s*'((?:[^'\\\\]|\\\\.)*)'/", $query, $t );
            preg_match( '/user_id\s*=\s*(\d+)/', $query, $u );
            $topic = isset( $t[1] ) ? stripslashes( $t[1] ) : '';
            foreach ( $GLOBALS['poll_access_invites'] as $invite ) {
                if ( (int) $invite['group_id'] === (int) ( $g[1] ?? 0 )
                    && trim( $invite['topic'] ) === trim( $topic )
                    && (int) $invite['user_id'] === (int) ( $u[1] ?? 0 )
                    && $invite['status'] === 'active'
                    && str_contains( $query, "'active'" )
                ) {
                    return '1';
                }
            }
            return null;
        }
        if ( preg_match( '/SELECT 1 FROM \S*iarf_activity_poll_tracking/', $query )
            && preg_match( '/poll_id\s*=\s*(\d+)/', $query, $p )
            && preg_match( '/user_id\s*=\s*(\d+)/', $query, $u )
        ) {
            foreach ( $GLOBALS['poll_access_tracking'] as $row ) {
                if ( (int) $row['poll_id'] === (int) $p[1] && (int) $row['user_id'] === (int) $u[1] ) return '1';
            }
            return null;
        }
        if ( preg_match( '/SELECT 1 FROM \S*iarf_activity_poll_votes/', $query )
            && preg_match( '/poll_id\s*=\s*(\d+)/', $query, $p )
            && preg_match( '/user_id\s*=\s*(\d+)/', $query, $u )
        ) {
            foreach ( $GLOBALS['poll_access_votes'] as $row ) {
                if ( (int) $row['poll_id'] === (int) $p[1] && (int) $row['user_id'] === (int) $u[1] ) return '1';
            }
            return null;
        }
        if ( preg_match( '/COUNT\(\*\) FROM \S*iarf_activity_poll_tracking/', $query )
            && preg_match( '/poll_id\s*=\s*(\d+)/', $query, $p )
        ) {
            $count = 0;
            foreach ( $GLOBALS['poll_access_tracking'] as $row ) {
                if ( (int) $row['poll_id'] === (int) $p[1] ) $count++;
            }
            return $count;
        }
        if ( preg_match( '/COUNT\(DISTINCT user_id\) FROM \S*iarf_activity_poll_votes/', $query )
            && preg_match( '/poll_id\s*=\s*(\d+)/', $query, $p )
        ) {
            $users = [];
            foreach ( $GLOBALS['poll_access_votes'] as $row ) {
                if ( (int) $row['poll_id'] === (int) $p[1] && (int) $row['user_id'] > 0 ) $users[ (int) $row['user_id'] ] = true;
            }
            return count( $users );
        }
        return null;
    }

    public function get_results( string $query ): array {
        if ( str_contains( $query, 'iarf_activity_poll_options' ) && preg_match( '/poll_id\s*=\s*(\d+)/', $query, $m ) ) {
            $out = [];
            foreach ( $GLOBALS['poll_access_options'][ (int) $m[1] ] ?? [] as $option ) {
                $out[] = (object) $option;
            }
            return $out;
        }
        return [];
    }

    public function get_col( string $query ): array {
        if ( str_contains( $query, 'iarf_activity_poll_options' )
            && str_contains( $query, 'id IN' )
            && preg_match( '/poll_id\s*=\s*(\d+)/', $query, $p )
            && preg_match( '/IN\s*\(([^)]+)\)/', $query, $in )
        ) {
            $valid = array_map( 'intval', array_column( $GLOBALS['poll_access_options'][ (int) $p[1] ] ?? [], 'id' ) );
            $requested = array_map( 'intval', explode( ',', $in[1] ) );
            return array_values( array_intersect( $valid, $requested ) );
        }
        if ( preg_match( '/SELECT option_id FROM \S*iarf_activity_poll_votes/', $query )
            && preg_match( '/poll_id\s*=\s*(\d+)/', $query, $p )
            && preg_match( '/user_id\s*=\s*(\d+)/', $query, $u )
        ) {
            $out = [];
            foreach ( $GLOBALS['poll_access_votes'] as $row ) {
                if ( (int) $row['poll_id'] === (int) $p[1] && (int) $row['user_id'] === (int) $u[1] ) $out[] = $row['option_id'];
            }
            return $out;
        }
        if ( preg_match( '/SELECT user_id FROM \S*iarf_activity_poll_votes/', $query )
            && preg_match( '/option_id\s*=\s*(\d+)/', $query, $o )
        ) {
            $out = [];
            foreach ( $GLOBALS['poll_access_votes'] as $row ) {
                if ( (int) $row['option_id'] === (int) $o[1] ) $out[] = $row['user_id'];
            }
            return array_slice( $out, 0, 5 );
        }
        return [];
    }

    public function insert( string $table, array $data, mixed $formats = null ): int|false {
        if ( str_contains( $table, 'iarf_activity_poll_tracking' ) ) {
            foreach ( $GLOBALS['poll_access_tracking'] as $row ) {
                if ( (int) $row['poll_id'] === (int) $data['poll_id'] && (int) $row['user_id'] === (int) $data['user_id'] ) {
                    return false; // Duplicate participation fence.
                }
            }
            $GLOBALS['poll_access_tracking'][] = $data;
        } elseif ( str_contains( $table, 'iarf_activity_poll_votes' ) ) {
            $GLOBALS['poll_access_votes'][] = $data;
        }
        $this->insert_id = $this->next_id++;
        return 1;
    }

    public function update( string $table, array $data, array $where, mixed $formats = null ): int|false {
        return 1;
    }

    public function query( string $query ): int|bool {
        if ( preg_match( '/^\s*UPDATE/i', $query ) ) return 1;
        return true;
    }

    public function delete( string $table, array $where, mixed $formats = null ): int|false {
        return 1;
    }
}

final class IARF_LMS_Access_Policy {
    public static function course( int $course_id ): ?object {
        // Course 1: user 8 reads but may not post (the analyst case), user 9 posts.
        // Every other course (including course-999 above) retains nobody.
        $readers = [ 1 => [ 8, 9 ] ][ $course_id ] ?? [];
        $posters = [ 1 => [ 9 ] ][ $course_id ] ?? [];
        return (object) [ 'id' => $course_id, 'readers' => $readers, 'posters' => $posters ];
    }
    public static function can_read_discussion( object $course, int $user_id ): bool {
        return in_array( $user_id, $course->readers ?? [], true );
    }
    public static function can_join_discussion( object $course, int $user_id ): bool {
        return in_array( $user_id, $course->posters ?? [], true );
    }
}

$wpdb = new Poll_Access_Test_DB();
$GLOBALS['wpdb'] = $wpdb;
$bp = (object) [ 'activity' => (object) [ 'table_name_meta' => 'wp_bp_activity_meta' ] ];
$GLOBALS['bp'] = $bp;

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php';

// ---------------------------------------------------------------- Assertions.

$passed = 0;
function poll_access_assert( bool $condition, string $message ): void {
    global $passed;
    if ( ! $condition ) {
        fwrite( STDERR, "Activity poll topic-guest access test failed: {$message}\n" );
        exit( 1 );
    }
    $passed++;
}

function poll_access_forbidden( mixed $result ): bool {
    return is_wp_error( $result ) && $result->get_error_code() === 'rest_forbidden';
}

$service = new IARF_Polls_Service();

// Users: 5 invited guest (Alpha), 6 outsider, 7 revoked, 8 mod, 9 member, 0 anonymous.

// 1. Invited guest reads the owning-topic poll.
$response = $service->get_poll_response( 100, 5 );
poll_access_assert( is_array( $response ) && $response['id'] === 100, 'invited topic guest must read the owning-topic poll' );

// 2. Invited guest is denied the cross-topic poll.
poll_access_assert( poll_access_forbidden( $service->get_poll_response( 200, 5 ) ), 'invited topic guest must be denied a cross-topic poll' );

// 3. Arbitrary outsider is denied.
poll_access_assert( poll_access_forbidden( $service->get_poll_response( 100, 6 ) ), 'outsider must be denied a private topic poll' );

// 4. Revoked grant is denied.
poll_access_assert( poll_access_forbidden( $service->get_poll_response( 100, 7 ) ), 'revoked topic guest must be denied' );

// 5. Mods remain allowed.
$response = $service->get_poll_response( 100, 8 );
poll_access_assert( is_array( $response ) && $response['id'] === 100, 'group mod must still read the poll' );

// 6. Members remain allowed.
poll_access_assert( is_array( $service->get_poll_response( 100, 9 ) ), 'group member must still read the poll' );

// 7. Public polls stay open, including anonymous readers.
poll_access_assert( is_array( $service->get_poll_response( 300, 6 ) ), 'public poll must stay visible to outsiders' );
poll_access_assert( is_array( $service->get_poll_response( 300, 0 ) ), 'public poll must stay visible anonymously' );

// 8. Course-restricted activity cannot leak via the poll endpoint.
poll_access_assert( poll_access_forbidden( $service->get_poll_response( 400, 5 ) ), 'course-restricted poll must not leak to a topic guest' );

// 9. Orphan/unlinked poll preserves legacy behavior; broken link denies.
poll_access_assert( is_array( $service->get_poll_response( 500, 9 ) ), 'unlinked orphan poll must preserve legacy readability' );
poll_access_assert( poll_access_forbidden( $service->get_poll_response( 600, 9 ) ), 'poll with an unresolvable activity must be denied' );

// 10. Anonymous ballot privacy is preserved for topic guests.
$response = $service->get_poll_response( 700, 5 );
poll_access_assert( is_array( $response ) && $response['user_selection'] === [] && $response['allow_vote_change'] === false, 'anonymous ballot must not reconstruct choices or allow edits' );

// 11. Invited guest can vote on the owning-topic poll.
$response = $service->cast_vote( 100, [ 11 ], 5 );
poll_access_assert( is_array( $response ) && $response['has_voted'] === true && $response['user_selection'] === [ 11 ], 'invited topic guest must vote on the owning-topic poll' );

// 12. Outsider and cross-topic votes are rejected through the visibility check.
poll_access_assert( poll_access_forbidden( $service->cast_vote( 100, [ 11 ], 6 ) ), 'outsider vote must be rejected' );
poll_access_assert( poll_access_forbidden( $service->cast_vote( 200, [ 21 ], 5 ) ), 'cross-topic vote must be rejected' );

// 13. Course-restricted poll cannot be voted on by the topic guest.
poll_access_assert( poll_access_forbidden( $service->cast_vote( 400, [ 41 ], 5 ) ), 'course-restricted vote must be rejected' );

// 14. Mods remain allowed to vote.
poll_access_assert( is_array( $service->cast_vote( 100, [ 12 ], 8 ) ), 'group mod must still vote' );

// 14b. A read-only course reader (course 1: user 8 reads, user 9 posts) still
// reads the course-discussion poll but may not vote in it; a participant may.
poll_access_assert( is_array( $service->get_poll_response( 800, 8 ) ), 'read-only course reader must still read the course poll' );
$readonly_vote = $service->cast_vote( 800, [ 81 ], 8 );
poll_access_assert( is_wp_error( $readonly_vote ) && $readonly_vote->get_error_code() === 'discussion_read_only' && ( $readonly_vote->get_error_data()['status'] ?? null ) === 403, 'read-only course reader must not vote in a course-discussion poll' );
$response = $service->cast_vote( 800, [ 81 ], 9 );
poll_access_assert( is_array( $response ) && $response['has_voted'] === true && $response['user_selection'] === [ 81 ], 'course participant must still vote in the course poll' );

// 14c. Non-course polls are unaffected by the course participation rule.
$response = $service->cast_vote( 300, [ 31 ], 6 );
poll_access_assert( is_array( $response ) && $response['has_voted'] === true, 'non-course public poll vote must be unaffected' );

// 15. Scheduling-poll gate is untouched: group authorization stays in place and
// the canonical activity check is scoped to the opinion-poll read path.
$source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php' );
poll_access_assert( false !== $source, 'service source must be readable for the scope guard' );
poll_access_assert( str_contains( $source, 'iarf_user_can_view_activity( $activity, $user_id )' ), 'canonical activity check must scope the opinion-poll read path' );
poll_access_assert( str_contains( $source, 'private function has_group_scheduler_poll_access' )
    && str_contains( $source, 'groups_is_user_mod( $user_id, $group_id )' ), 'scheduling-poll group gate must remain intact' );

echo 'Activity poll topic-guest access passed (' . $passed . " checks).\n";
