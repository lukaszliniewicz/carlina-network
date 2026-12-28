<?php

declare(strict_types=1);

// Who may see the voters of a poll: names, ids and pictures go only to an approved account.
//
// Runs the real IARF_Polls_Service over stand-ins for WordPress and its database, as a
// signed-out visitor, a pending account and an approved member. Covers the activity poll
// (GET and the vote response), the scheduling poll by id and by its public link, and the
// group's list of scheduling polls. Tallies and counts stay readable for everyone.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
    public function get_error_code(): string { return $this->code; }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function add_action( mixed ...$args ): void {}
function add_filter( mixed ...$args ): void {}
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function remove_accents( string $text ): string { return $text; }
function sanitize_title( mixed $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_-]+/i', '-', (string) $value ) ); }
function get_current_user_id(): int { return 0; }
function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function is_super_admin( mixed $user_id = null ): bool { return false; }
function get_avatar_url( mixed $id, array $args = [] ): string { return 'https://example.test/avatar/' . (int) $id; }
function bp_core_get_user_displayname( int $user_id ): string { return 'User ' . $user_id; }
function groups_get_group( array $args ): ?object {
    $groups = [ 10 => 'private', 20 => 'public' ];
    $id = (int) ( $args['group_id'] ?? 0 );
    return isset( $groups[ $id ] ) ? (object) [ 'id' => $id, 'status' => $groups[ $id ] ] : null;
}
function groups_is_user_member( int $user_id, int $group_id ): bool { return false; }
function groups_is_user_admin( int $user_id, int $group_id ): bool { return false; }
function groups_is_user_mod( int $user_id, int $group_id ): bool { return false; }

// Approved accounts are 9 (a member) and 2 (an administrator). User 4 is awaiting approval.
function iarf_user_is_approved( int $user_id ): bool { return in_array( $user_id, [ 2, 9 ], true ); }

final class BP_Activity_Activity {
    public int $id = 0;
    public string $component = '';
    public int $item_id = 0;
    public function __construct( int $id = 0 ) {
        $row = $GLOBALS['voter_test']['activities'][ $id ] ?? null;
        if ( $row ) { $this->id = $id; $this->component = $row['component']; $this->item_id = $row['item_id']; }
    }
}

final class Voter_Test_DB {
    public string $prefix = 'wp_';

    public function prepare( string $query, mixed ...$args ): string {
        $i = 0;
        return (string) preg_replace_callback( '/%([dsi])/', static function ( array $m ) use ( &$i, $args ): string {
            $value = $args[ $i++ ] ?? '';
            if ( $m[1] === 'i' ) return (string) $value;
            return $m[1] === 'd' ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, $query );
    }

    public function get_row( string $sql ): ?object {
        $d = &$GLOBALS['voter_test'];
        if ( preg_match( '/^SELECT \* FROM wp_iarf_activity_polls WHERE id = (\d+)$/', $sql, $m ) ) {
            return isset( $d['activity_polls'][ (int) $m[1] ] ) ? (object) $d['activity_polls'][ (int) $m[1] ] : null;
        }
        if ( preg_match( '/^SELECT \* FROM wp_iarf_polls WHERE poll_id = (\d+)$/', $sql, $m ) ) {
            return isset( $d['scheduler'][ (int) $m[1] ] ) ? clone $d['scheduler'][ (int) $m[1] ] : null;
        }
        if ( preg_match( "/^SELECT \* FROM wp_iarf_polls WHERE token = '([^']*)' LIMIT 1$/", $sql, $m ) ) {
            foreach ( $d['scheduler'] as $poll ) {
                if ( $poll->token === $m[1] ) return clone $poll;
            }
            return null;
        }
        if ( preg_match( "/^SELECT \* FROM wp_iarf_poll_responses WHERE poll_id = (\d+) AND participant_key = '([^']*)' LIMIT 1$/", $sql, $m ) ) {
            foreach ( $d['responses'] as $response ) {
                if ( $response->poll_id === (int) $m[1] && $response->participant_key === $m[2] ) return clone $response;
            }
            return null;
        }
        throw new RuntimeException( 'Unexpected get_row: ' . $sql );
    }

    public function get_results( string $sql ): array {
        $d = &$GLOBALS['voter_test'];
        if ( preg_match( '/^SELECT id, text, vote_count FROM wp_iarf_activity_poll_options WHERE poll_id = (\d+) ORDER BY sort_order ASC$/', $sql, $m ) ) {
            return array_map( static fn( array $o ): object => (object) $o, $d['options'][ (int) $m[1] ] ?? [] );
        }
        if ( preg_match( '/^SELECT \* FROM wp_iarf_poll_responses WHERE poll_id = (\d+) ORDER BY created_at ASC$/', $sql, $m ) ) {
            $rows = array_values( array_filter( $d['responses'], static fn( object $r ): bool => $r->poll_id === (int) $m[1] ) );
            return array_map( static fn( object $r ): object => clone $r, $rows );
        }
        if ( preg_match( '/^SELECT \* FROM wp_iarf_polls WHERE bp_group_id = (\d+) ORDER BY created_at DESC$/', $sql, $m ) ) {
            $rows = array_values( array_filter( $d['scheduler'], static fn( object $p ): bool => $p->bp_group_id === (int) $m[1] ) );
            return array_map( static fn( object $p ): object => clone $p, $rows );
        }
        throw new RuntimeException( 'Unexpected get_results: ' . $sql );
    }

    public function get_col( string $sql ): array {
        $d = &$GLOBALS['voter_test'];
        if ( preg_match( '/^SELECT option_id FROM wp_iarf_activity_poll_votes WHERE poll_id = (\d+) AND user_id = (\d+)$/', $sql, $m ) ) {
            return array_values( array_map( static fn( array $v ): int => $v['option_id'], array_filter( $d['votes'], static fn( array $v ): bool => $v['poll_id'] === (int) $m[1] && $v['user_id'] === (int) $m[2] ) ) );
        }
        if ( preg_match( '/^SELECT user_id FROM wp_iarf_activity_poll_votes WHERE option_id = (\d+) ORDER BY voted_at DESC LIMIT 5$/', $sql, $m ) ) {
            $rows = array_values( array_filter( $d['votes'], static fn( array $v ): bool => $v['option_id'] === (int) $m[1] ) );
            usort( $rows, static fn( array $a, array $b ): int => strcmp( $b['voted_at'], $a['voted_at'] ) );
            return array_map( static fn( array $v ): int => $v['user_id'], $rows );
        }
        if ( preg_match( '/^SELECT DISTINCT poll_id FROM wp_iarf_poll_responses WHERE user_id = (\d+) AND poll_id IN \(([\d,]+)\)$/', $sql, $m ) ) {
            $asked = array_map( 'intval', explode( ',', $m[2] ) );
            $rows  = array_filter( $d['responses'], static fn( object $r ): bool => (int) $r->user_id === (int) $m[1] && in_array( $r->poll_id, $asked, true ) );
            return array_map( static fn( object $r ): string => (string) $r->poll_id, array_values( $rows ) );
        }
        throw new RuntimeException( 'Unexpected get_col: ' . $sql );
    }

    public function get_var( string $sql ): mixed {
        $d = &$GLOBALS['voter_test'];
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $sql, $m ) ) return $m[1];
        if ( preg_match( '/^SELECT activity_id FROM wp_bp_activity_meta WHERE meta_key = \'iarf_poll_id\' AND meta_value = (\d+) LIMIT 1$/', $sql, $m ) ) {
            $activity = array_search( (int) $m[1], $d['poll_links'], true );
            return $activity === false ? null : $activity;
        }
        if ( preg_match( '/^SELECT COUNT\(\*\) FROM wp_iarf_poll_responses WHERE poll_id = (\d+)$/', $sql, $m ) ) {
            return count( array_filter( $d['responses'], static fn( object $r ): bool => $r->poll_id === (int) $m[1] ) );
        }
        if ( preg_match( '/^SELECT COUNT\(DISTINCT user_id\) FROM wp_iarf_activity_poll_votes WHERE poll_id = (\d+) AND user_id > 0$/', $sql, $m ) ) {
            $users = array_unique( array_map( static fn( array $v ): int => $v['user_id'], array_filter( $d['votes'], static fn( array $v ): bool => $v['poll_id'] === (int) $m[1] && $v['user_id'] > 0 ) ) );
            return count( $users );
        }
        throw new RuntimeException( 'Unexpected get_var: ' . $sql );
    }

    public function query( string $sql ): int|bool { return 1; }
}

$GLOBALS['wpdb'] = new Voter_Test_DB();
$GLOBALS['bp'] = (object) [ 'activity' => (object) [ 'table_name_meta' => 'wp_bp_activity_meta' ] ];

$GLOBALS['voter_test'] = [
    'activities' => [
        1001 => [ 'component' => 'activity', 'item_id' => 0 ],
    ],
    'poll_links' => [ 100 => 1001 ],
    'activity_polls' => [
        100 => [ 'id' => 100, 'question' => 'Lunch?', 'is_anonymous' => 0, 'is_multiple' => 0, 'max_choices' => 0, 'allow_vote_change' => 1, 'show_results_to_voters' => 1, 'expires_at' => null ],
    ],
    'options' => [
        100 => [
            [ 'id' => 11, 'text' => 'Soup', 'vote_count' => 2 ],
            [ 'id' => 12, 'text' => 'Salad', 'vote_count' => 1 ],
        ],
    ],
    'votes' => [
        [ 'poll_id' => 100, 'option_id' => 11, 'user_id' => 9, 'voted_at' => '2030-01-01 10:00:00' ],
        [ 'poll_id' => 100, 'option_id' => 11, 'user_id' => 4, 'voted_at' => '2030-01-01 10:05:00' ],
        [ 'poll_id' => 100, 'option_id' => 12, 'user_id' => 2, 'voted_at' => '2030-01-01 10:06:00' ],
    ],
    'scheduler' => [
        900 => (object) [
            'poll_id' => 900, 'title' => 'Team call', 'description' => '',
            'poll_options' => json_encode( [ [ 'value' => '2030-01-01 10:00', 'label' => 'Tue 10:00' ], [ 'value' => '2030-01-02 11:00', 'label' => 'Wed 11:00' ] ] ),
            'settings' => json_encode( [ 'require_login' => false, 'allow_vote_editing' => true, 'timezone' => 'UTC', 'duration_minutes' => 60 ] ),
            'timezone' => 'UTC', 'slug' => 'team-call', 'token' => 'tok123abc', 'status' => 'open',
            'bp_group_id' => 20, 'meeting_id' => 0, 'created_by' => 2,
            'created_at' => '2030-01-01 09:00:00', 'updated_at' => '2030-01-01 09:00:00',
        ],
    ],
    'responses' => [
        (object) [ 'response_id' => 1, 'poll_id' => 900, 'user_id' => 9, 'participant_name' => 'Ada Approved', 'participant_key' => 'user:9', 'selected_options' => json_encode( [ '2030-01-01 10:00' ] ), 'created_at' => '2030-01-01 09:10:00' ],
        (object) [ 'response_id' => 2, 'poll_id' => 900, 'user_id' => 0, 'participant_name' => 'Gail Guest', 'participant_key' => 'guest:gkey', 'selected_options' => json_encode( [ '2030-01-02 11:00' ] ), 'created_at' => '2030-01-01 09:20:00' ],
        (object) [ 'response_id' => 3, 'poll_id' => 900, 'user_id' => 4, 'participant_name' => 'Pat Pending', 'participant_key' => 'user:4', 'selected_options' => json_encode( [ '2030-01-01 10:00', '2030-01-02 11:00' ] ), 'created_at' => '2030-01-01 09:30:00' ],
    ],
];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php';

$checks = 0;
function voter_check( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Poll voter visibility failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}

/** The wire shape the REST controller returns, so the test sees exactly what a visitor receives. */
function wire( mixed $value ): array {
    return json_decode( (string) json_encode( $value ), true, 512, JSON_THROW_ON_ERROR );
}

/** @return string[] names and ids that must never reach a viewer who is not an approved account. */
function voter_identities(): array {
    return [ 'User 9', 'User 4', 'User 2', 'Ada Approved', 'Gail Guest', 'Pat Pending', 'avatar/9', 'avatar/4' ];
}

function leaks_voter_identity( array $wire ): bool {
    $json = (string) json_encode( $wire );
    foreach ( voter_identities() as $identity ) {
        if ( str_contains( $json, $identity ) ) return true;
    }
    return false;
}

function leaks_scheduler_identity( array $wire ): bool {
    foreach ( $wire['responses'] ?? [] as $response ) {
        if ( array_key_exists( 'user_id', $response ) || array_key_exists( 'participant_name', $response ) ) return true;
    }
    return false;
}

$service = new IARF_Polls_Service();

// Activity poll, as its GET route and the vote response return it.
$viewers = [ 'visitor' => 0, 'pending account' => 4, 'approved member' => 9 ];
foreach ( $viewers as $label => $user_id ) {
    $result = wire( $service->get_poll_response( 100, $user_id ) );
    voter_check( (int) $result['selection_count'] === 3, "{$label}: selection count changed" );
    voter_check( (int) $result['respondent_count'] === 3, "{$label}: respondent count changed" );
    voter_check( array_column( $result['options'], 'vote_count' ) === [ 2, 1 ], "{$label}: tallies changed" );

    $voter_lists = array_column( $result['options'], 'voters' );
    if ( $user_id === 9 ) {
        $ids = array_map( static fn( array $voter ): int => (int) $voter['id'], $voter_lists[0] );
        sort( $ids );
        voter_check( $ids === [ 4, 9 ], 'approved member: voters of Soup are missing' );
        voter_check( ( $voter_lists[0][0]['name'] ?? '' ) !== '' && array_key_exists( 'avatar', $voter_lists[0][0] ), 'approved member: voter name or picture missing' );
    } else {
        voter_check( leaks_voter_identity( $result ) === false, "{$label}: voter names or ids leak from the activity poll" );
        voter_check( array_sum( array_map( 'count', $voter_lists ) ) === 0, "{$label}: voters listed on the activity poll" );
    }
}

$own = wire( $service->get_poll_response( 100, 4 ) );
voter_check( $own['has_voted'] === true && $own['user_selection'] === [ 11 ], 'pending account lost their own selection' );

// Scheduling poll by id: a visitor who holds the guest key, a pending account and an approved member.
foreach ( [ [ 'visitor', 0, 'gkey', 'Gail Guest' ], [ 'pending account', 4, '', 'Pat Pending' ], [ 'approved member', 9, '', 'Ada Approved' ] ] as [ $label, $user_id, $key, $own_name ] ) {
    $poll = wire( $service->get_scheduler_poll( 900, $user_id, $key ) );
    voter_check( is_array( $poll ) && ( $poll['poll_id'] ?? 0 ) === 900, "{$label}: scheduling poll no longer readable" );
    voter_check( (int) $poll['response_count'] === 3, "{$label}: scheduling response count changed" );
    if ( $user_id === 9 ) {
        voter_check( count( $poll['responses'] ) === 3 && count( array_filter( $poll['responses'], static fn( array $r ): bool => isset( $r['user_id'], $r['participant_name'] ) ) ) === 3, 'approved member: scheduling responses lost their names' );
    } else {
        voter_check( leaks_scheduler_identity( $poll ) === false, "{$label}: scheduling responses carry user ids or names" );
        voter_check( count( $poll['responses'] ) === 3 && isset( $poll['responses'][0]['selected_options'] ), "{$label}: scheduling selections are missing" );
    }
    voter_check( ( $poll['current_user_response']['participant_name'] ?? '' ) === $own_name, "{$label}: own response is not returned to its owner" );
}

// The same poll through its public link, which the guest form uses.
$public = wire( $service->get_public_scheduler_poll( 'team-call', 'tok123abc', 'gkey' ) );
voter_check( ( $public['poll_id'] ?? 0 ) === 900 && leaks_scheduler_identity( $public ) === false, 'public link: scheduling responses carry user ids or names' );
voter_check( ( $public['current_user_response']['participant_name'] ?? '' ) === 'Gail Guest', 'public link: guest lost their own response' );

// The group's list of scheduling polls, for each kind of viewer.
foreach ( [ 'visitor' => 0, 'pending account' => 4, 'approved member' => 9 ] as $label => $user_id ) {
    $list = wire( $service->get_group_polls( 20, $user_id ) );
    voter_check( count( $list ) === 1, "{$label}: group scheduling list changed" );
    voter_check( leaks_voter_identity( $list ) === false && ! array_key_exists( 'responses', $list[0] ), "{$label}: group list carries voters" );
}

// The list says whether the reader has answered; a visitor has no answer to look up.
$answered = static fn( int $user_id ): ?bool => wire( $service->get_group_polls( 20, $user_id ) )[0]['has_answered'] ?? null;
voter_check( true === $answered( 9 ), 'group list: a member who answered is not told so' );
voter_check( false === $answered( 2 ), 'group list: a member who has not answered is not told so' );
voter_check( null === $answered( 0 ), 'group list: a visitor is told about an answer' );

fwrite( STDOUT, "Poll voter visibility passed ({$checks} checks).\n" );
