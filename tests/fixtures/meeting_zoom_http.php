<?php

function meeting_zoom_http_response( int $status, array|string $body = [] ): array {
    return [
        'response' => [ 'code' => $status ],
        'headers' => [],
        'body' => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
    ];
}

/** Fake Zoom HTTP endpoint with persistent remote state and one-shot faults. */
final class Meeting_Zoom_Fixture_HTTP {
    public array $requests = [];
    public array $meetings = [];
    public array $plans = [];
    public $after_request = null;
    public int $next_meeting_id = 9400000001;

    public function reset(): void {
        $this->requests = [];
        $this->meetings = [];
        $this->plans = [];
        $this->after_request = null;
        $this->next_meeting_id = 9400000001;
    }

    public function plan( string $method, array $plan ): void {
        $plan['method'] = strtoupper( $method );
        $this->plans[] = $plan;
    }

    private function takePlan( string $method, string $path ): array {
        foreach ( $this->plans as $index => $plan ) {
            if ( $plan['method'] !== $method ) continue;
            if ( isset( $plan['path_contains'] ) && ! str_contains( $path, (string) $plan['path_contains'] ) ) continue;
            array_splice( $this->plans, $index, 1 );
            return $plan;
        }
        return [];
    }

    private function meetingIdFromPath( string $path ): string {
        if ( preg_match( '#/meetings/([^/?]+)#', $path, $matches ) ) return rawurldecode( $matches[1] );
        return '';
    }

    private function applyRequestEffect( string $method, string $path, array $body, bool &$effectApplied ): array {
        $effectApplied = false;
        if ( $method === 'POST' && str_ends_with( strtok( $path, '?' ) ?: $path, '/meetings' ) ) {
            $id = (string) $this->next_meeting_id++;
            $meeting = array_merge( $body, [
                'id' => $id,
                'join_url' => 'https://zoom.example.test/join/fixture-sensitive-join',
                'start_url' => 'https://zoom.example.test/start/fixture-sensitive-start',
                'password' => 'fixture-sensitive-password',
                'status' => 'waiting',
            ] );
            $this->meetings[$id] = $meeting;
            $effectApplied = true;
            return meeting_zoom_http_response( 201, $meeting );
        }

        if ( $method === 'GET' && preg_match( '#/users/[^/]+/meetings(?:\\?.*)?$#', $path ) ) {
            return meeting_zoom_http_response( 200, [
                'meetings' => array_values( $this->meetings ),
                'next_page_token' => '',
            ] );
        }

        if ( $method === 'GET' && str_contains( $path, '/meetings/' ) ) {
            $id = $this->meetingIdFromPath( $path );
            return isset( $this->meetings[$id] )
                ? meeting_zoom_http_response( 200, $this->meetings[$id] )
                : meeting_zoom_http_response( 404, [ 'code' => 3001, 'message' => 'Fixture missing.' ] );
        }

        if ( $method === 'PATCH' && str_contains( $path, '/meetings/' ) ) {
            $id = $this->meetingIdFromPath( $path );
            if ( ! isset( $this->meetings[$id] ) ) {
                return meeting_zoom_http_response( 404, [ 'code' => 3001, 'message' => 'Fixture meeting does not exist.' ] );
            }
            $this->meetings[$id] = array_merge( $this->meetings[$id], $body );
            $effectApplied = true;
            return meeting_zoom_http_response( 204 );
        }

        return meeting_zoom_http_response( 404, [ 'message' => 'Unmatched fixture route.' ] );
    }

    public function request( string $method, string $url, array $args = [] ): mixed {
        $method = strtoupper( $method );
        $path = (string) ( parse_url( $url, PHP_URL_PATH ) ?: '' );
        $query = (string) ( parse_url( $url, PHP_URL_QUERY ) ?: '' );
        if ( $query !== '' ) $path .= '?' . $query;
        $body = [];
        if ( isset( $args['body'] ) && is_string( $args['body'] ) ) {
            $decoded = json_decode( $args['body'], true );
            if ( is_array( $decoded ) ) $body = $decoded;
        } elseif ( isset( $args['body'] ) && is_array( $args['body'] ) ) {
            $body = $args['body'];
        }
        $record = [ 'method' => $method, 'path' => $path, 'body' => $body ];
        $this->requests[] = $record;
        $plan = $this->takePlan( $method, $path );
        $effectApplied = false;
        $response = $this->applyRequestEffect( $method, $path, $body, $effectApplied );

        if ( $effectApplied && isset( $plan['after_effect'] ) && is_callable( $plan['after_effect'] ) ) {
            $callback = $plan['after_effect'];
            $callback( $this, $record );
        }
        if ( $effectApplied && is_callable( $this->after_request ) ) {
            $callback = $this->after_request;
            $callback( $method, $path, $body, $this );
        }
        if ( ( $plan['mode'] ?? '' ) === 'throw' ) {
            throw new RuntimeException( (string) ( $plan['message'] ?? 'Fixture private provider exception.' ) );
        }
        if ( ( $plan['mode'] ?? '' ) === 'wp_error' ) {
            return $plan['error'] ?? new WP_Error( 'fixture_provider_transport', 'Fixture provider transport failed.' );
        }
        if ( array_key_exists( 'response', $plan ) ) return $plan['response'];
        return $response;
    }
}
