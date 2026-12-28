<?php
/**
 * The signed-in member's replies to a meeting, a private meeting or a calendar event: read them, answer, and take the answer
 * back. All three routes answer with the same body. Counts go to everybody who may see the gathering; names and the number
 * still waiting go only to its organisers.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Attendance_Controller {
    private const ROUTE         = '/attendance/(?P<kind>meeting|private_meeting|event)/(?P<id>\d+)';
    private const START_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})$/';

    public function register_routes(): void {
        register_rest_route( 'iarf/v1', self::ROUTE, [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_gathering' ],
                'permission_callback' => [ $this, 'can_use' ],
                'iarf_mcp'            => [
                    'summary'      => 'Read a meeting, private meeting or calendar event as the signed-in member may see its replies: the counts for everybody who may see it, and the names and the number still waiting for organisers only.',
                    'side_effects' => 'none',
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $this, 'put_answer' ],
                'permission_callback' => [ $this, 'can_use' ],
                'args'                => [
                    'answer'   => [ 'type' => 'string', 'required' => true, 'enum' => IARF_Attendance_Replies::ANSWERS, 'description' => 'yes, maybe or no.' ],
                    'start_at' => [
                        'type'              => 'string',
                        'required'          => true,
                        'validate_callback' => [ __CLASS__, 'is_start' ],
                        'description'       => 'The start the member saw, as an RFC 3339 time with an offset or Z. It is compared as a moment.',
                    ],
                ],
                'iarf_mcp'            => [
                    'summary'      => 'Answer yes, maybe or no for the signed-in member to a meeting, private meeting or calendar event that is open and asks them. The answer counts only for the start that was sent; a moved or closed gathering refuses it.',
                    'semantics'    => 'replace',
                    'idempotency'  => 'Sending the same answer for the same start changes nothing.',
                    'side_effects' => 'Stores or replaces the member\'s own answer. Sends no message.',
                ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $this, 'delete_answer' ],
                'permission_callback' => [ $this, 'can_use' ],
                'iarf_mcp'            => [
                    'summary'      => 'Take back the signed-in member\'s answer to a meeting, private meeting or calendar event, for whichever start it was given. Taking back nothing is fine.',
                    'semantics'    => 'delete',
                    'side_effects' => 'Removes the member\'s own answer. Sends no message.',
                ],
            ],
        ] );
    }

    /** Approved accounts only, as for the other member routes; the object checks follow in the handlers. */
    public function can_use(): bool {
        $user_id = get_current_user_id();
        return $user_id > 0 && iarf_user_is_approved( $user_id );
    }

    public static function is_start( $value ): bool {
        return is_string( $value ) && null !== self::moment( $value );
    }

    public function get_gathering( $request ) {
        $user_id = get_current_user_id();
        $kind    = (string) $request->get_param( 'kind' );
        $id      = absint( $request->get_param( 'id' ) );
        try {
            $gathering = IARF_Attendance_Replies::resolve( $kind, $id, $user_id );
            if ( null === $gathering ) return self::not_found();
            return rest_ensure_response( $this->body( $kind, $id, $gathering, $user_id ) );
        } catch ( RuntimeException $error ) {
            return self::unavailable();
        }
    }

    public function put_answer( $request ) {
        $user_id = get_current_user_id();
        $kind    = (string) $request->get_param( 'kind' );
        $id      = absint( $request->get_param( 'id' ) );
        $answer  = (string) $request->get_param( 'answer' );
        $sent    = self::moment( (string) $request->get_param( 'start_at' ) );
        try {
            $gathering = IARF_Attendance_Replies::resolve( $kind, $id, $user_id );
            if ( null === $gathering ) return self::not_found();
            if ( ! $gathering['may_answer'] ) return self::not_asked();
            if ( ! $gathering['open'] ) return self::closed();
            if ( $sent !== $gathering['start_ts'] ) return self::moved( $gathering );

            IARF_Attendance_Reply_Store::save( $gathering['kind'], $gathering['id'], $user_id, $answer, $gathering['start_utc'] );
            return rest_ensure_response( $this->body( $kind, $id, $gathering, $user_id ) );
        } catch ( RuntimeException $error ) {
            return self::unavailable();
        }
    }

    public function delete_answer( $request ) {
        $user_id = get_current_user_id();
        $kind    = (string) $request->get_param( 'kind' );
        $id      = absint( $request->get_param( 'id' ) );
        try {
            $gathering = IARF_Attendance_Replies::resolve( $kind, $id, $user_id );
            if ( null === $gathering ) return self::not_found();
            if ( ! $gathering['may_answer'] ) return self::not_asked();
            if ( ! $gathering['open'] ) return self::closed();

            IARF_Attendance_Reply_Store::forget_user( $gathering['kind'], $gathering['id'], $user_id );
            return rest_ensure_response( $this->body( $kind, $id, $gathering, $user_id ) );
        } catch ( RuntimeException $error ) {
            return self::unavailable();
        }
    }

    /** The body all three routes answer with. $kind and $id are the ones asked for, also for an event that is a meeting. */
    private function body( string $kind, int $id, array $gathering, int $user_id ): array {
        $answers = IARF_Attendance_Replies::still_asked(
            $gathering,
            IARF_Attendance_Reply_Store::answers_for_start( $gathering['kind'], $gathering['id'], $gathering['start_utc'] )
        );
        $own     = IARF_Attendance_Reply_Store::own( $gathering['kind'], $gathering['id'], $user_id );

        $counts   = [ 'yes' => 0, 'maybe' => 0, 'no' => 0 ];
        $answered = [];
        foreach ( $answers as $row ) {
            $answer = (string) $row->answer;
            if ( isset( $counts[ $answer ] ) ) $counts[ $answer ]++;
            $answered[ (int) $row->user_id ] = true;
        }

        $waiting = null;
        $people  = null;
        if ( $gathering['organiser'] ) {
            $people = self::people( $answers );
            $asked  = IARF_Attendance_Replies::asked_user_ids( $gathering );
            if ( null !== $asked ) {
                // Counted once per person, and never below zero: only people asked, each at most once.
                $waiting = count( array_filter( $asked, static fn( int $asked_id ): bool => ! isset( $answered[ $asked_id ] ) ) );
            }
        }

        $own_answer = null;
        $earlier    = null;
        if ( null !== $own ) {
            if ( (string) $own->start_at === $gathering['start_utc'] ) {
                $own_answer = (string) $own->answer;
            } else {
                $earlier = (string) $own->answer;
            }
        }

        return [
            'kind'           => $kind,
            'id'             => $id,
            'start_at'       => gmdate( 'c', $gathering['start_ts'] ),
            'open'           => $gathering['open'],
            'can_answer'     => $gathering['open'] && $gathering['may_answer'],
            'answer'         => $own_answer,
            'earlier_answer' => $earlier,
            'counts'         => $counts,
            'waiting'        => $waiting,
            'people'         => $people,
        ];
    }

    /** Names and pictures of the people who answered. The users are primed once for the whole list, not read for each person. */
    private static function people( array $answers ): array {
        cache_users( array_map( static fn( object $row ): int => (int) $row->user_id, $answers ) );
        $people = [];
        foreach ( $answers as $row ) {
            $user_id  = (int) $row->user_id;
            $people[] = [
                'user_id' => $user_id,
                'name'    => bp_core_get_user_displayname( $user_id ),
                'avatar'  => get_avatar_url( $user_id, [ 'size' => 48 ] ),
                'answer'  => (string) $row->answer,
            ];
        }
        usort( $people, static fn( array $left, array $right ): int =>
            [ array_search( $left['answer'], IARF_Attendance_Replies::ANSWERS, true ), $left['name'] ]
            <=> [ array_search( $right['answer'], IARF_Attendance_Replies::ANSWERS, true ), $right['name'] ]
        );
        return $people;
    }

    /** A start that is a moment with an offset or Z, as a Unix time; null for anything else. */
    private static function moment( string $value ): ?int {
        if ( 1 !== preg_match( self::START_PATTERN, $value ) ) return null;
        try {
            return ( new DateTimeImmutable( $value ) )->getTimestamp();
        } catch ( Exception $error ) {
            return null;
        }
    }

    /** The same answer for a gathering nobody may see and one that does not exist, so the answer shows nothing about either. */
    private static function not_found(): WP_Error {
        return new WP_Error( 'attendance_not_found', __( 'Not found.', 'iarf-network' ), [ 'status' => 404 ] );
    }

    private static function not_asked(): WP_Error {
        return new WP_Error( 'attendance_not_asked', __( 'Only people who are invited can answer.', 'iarf-network' ), [ 'status' => 403 ] );
    }

    private static function closed(): WP_Error {
        return new WP_Error( 'attendance_closed', __( 'Your answer was not saved, because it has already started or was cancelled.', 'iarf-network' ), [ 'status' => 409 ] );
    }

    private static function moved( array $gathering ): WP_Error {
        return new WP_Error(
            'attendance_moved',
            __( 'The time has changed. Please look at the new time and answer again.', 'iarf-network' ),
            [ 'status' => 409, 'start_at' => gmdate( 'c', $gathering['start_ts'] ) ]
        );
    }

    private static function unavailable(): WP_Error {
        return new WP_Error(
            'attendance_unavailable',
            __( 'The replies could not be loaded or saved. Please try again.', 'iarf-network' ),
            [ 'status' => 503, 'retryable' => true ]
        );
    }
}
