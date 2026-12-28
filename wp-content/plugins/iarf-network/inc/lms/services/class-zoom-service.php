<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-publication-notices.php';

class IARF_LMS_Zoom_Service {
    private $account_id;
    private $client_id;
    private $client_secret;

    public function __construct() {
        $this->account_id = get_option('iarf_zoom_account_id');
        $this->client_id = get_option('iarf_zoom_client_id');
        $client_secret = iarf_get_config_secret( 'IARF_ZOOM_CLIENT_SECRET' );
        $this->client_secret = is_wp_error( $client_secret ) ? '' : $client_secret;
    }
    
    public function get_settings() {
        $host_managed = defined( 'IARF_ZOOM_HOST_USER' );
        $host_user = $host_managed ? constant( 'IARF_ZOOM_HOST_USER' ) : get_option( 'iarf_zoom_host_user', '' );
        return [
            'account_id' => get_option('iarf_zoom_account_id'),
            'client_id' => get_option('iarf_zoom_client_id'),
            'host_user' => trim( sanitize_text_field( (string) $host_user ) ),
            'host_user_managed' => $host_managed,
            'waiting_room' => $this->waiting_room_enabled(),
            'join_before_host' => $this->join_before_host_enabled(),
            'client_secret' => '',
            'webhook_secret' => '',
            'client_secret_configured' => is_string( $this->client_secret ) && $this->client_secret !== '',
            'webhook_secret_configured' => ! is_wp_error( iarf_get_config_secret( 'IARF_ZOOM_WEBHOOK_SECRET' ) ),
            'client_secret_managed' => true,
            'webhook_secret_managed' => true,
        ];
    }

    /**
     * Whether people may join a meeting before its host. An installation that has never saved the setting keeps the
     * value it has always used; a new installation stores its own default when it is set up.
     */
    public function join_before_host_enabled() {
        return '0' !== (string) get_option( 'iarf_zoom_join_before_host', '1' );
    }

    /** Whether a meeting holds each person in a waiting room until the host admits them. */
    public function waiting_room_enabled() {
        return '1' === (string) get_option( 'iarf_zoom_waiting_room', '0' );
    }

    public function update_settings( $params ) {
        if ( isset($params['account_id']) ) update_option('iarf_zoom_account_id', sanitize_text_field($params['account_id']));
        if ( isset($params['client_id']) ) update_option('iarf_zoom_client_id', sanitize_text_field($params['client_id']));
        if ( isset( $params['host_user'] ) && ! defined( 'IARF_ZOOM_HOST_USER' ) ) update_option( 'iarf_zoom_host_user', sanitize_text_field( $params['host_user'] ) );
        if ( isset( $params['waiting_room'] ) ) update_option( 'iarf_zoom_waiting_room', $params['waiting_room'] ? '1' : '0', false );
        if ( isset( $params['join_before_host'] ) ) update_option( 'iarf_zoom_join_before_host', $params['join_before_host'] ? '1' : '0', false );
        if ( function_exists( 'delete_transient' ) ) delete_transient( 'iarf_zoom_access_token' );
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'zoom_settings_updated', [
                'actor_id' => get_current_user_id(),
                'setting'  => 'zoom',
                'result'   => 'success',
            ] );
        }
    }

    public function verify_webhook_request( $request ) {
        $framework = $GLOBALS['iarf_webhook_framework'] ?? null;
        if ( ! $framework instanceof IARF_Signed_Webhook_Framework ) {
            return new WP_Error(
                'integration_not_configured',
                'The Zoom webhook integration is unavailable.',
                [ 'status' => 503 ]
            );
        }
        return $framework->authenticate( $request, 'zoom' );
    }

    public function handle_webhook_request( $request ) {
        $framework = $GLOBALS['iarf_webhook_framework'] ?? null;
        if ( ! $framework instanceof IARF_Signed_Webhook_Framework ) {
            return new WP_Error(
                'integration_not_configured',
                'The Zoom webhook integration is unavailable.',
                [ 'status' => 503 ]
            );
        }
        return $framework->dispatch(
            $request,
            'zoom',
            [ $this, 'apply_verified_webhook' ]
        );
    }

    public function apply_verified_webhook( IARF_Verified_Webhook $event ) {
        if ( $event->event_type() === 'endpoint.url_validation' ) {
            return (array) ( $event->payload()['response'] ?? [] );
        }
        if ( $event->event_type() !== 'recording.completed' ) {
            return new WP_Error( 'unsupported_zoom_event', 'The Zoom event is not supported.', [ 'status' => 422 ] );
        }

        global $wpdb;
        $payload = $event->payload();
        $meeting_id = (string) ( $payload['meeting_id'] ?? '' );
        $recording_url = (string) ( $payload['recording_url'] ?? '' );
        // A recording is not stored on the session: the course's managers are told, and attach it by hand.
        // An empty meeting ID would match every session without a Zoom meeting, so no session is looked up.
        $sessions = '' === $meeting_id ? [] : $wpdb->get_results( $wpdb->prepare(
            "SELECT id, course_id, title FROM {$wpdb->prefix}iarf_lms_syllabus WHERE zoom_meeting_id = %s",
            $meeting_id
        ) );
        if ( ! is_array( $sessions ) ) {
            return new WP_Error(
                'zoom_webhook_failed',
                'The Zoom recording could not be checked against the course sessions.',
                [ 'status' => 500 ]
            );
        }

        $recording_key = substr( sha1( $recording_url ), 0, 16 );
        return new IARF_Webhook_Dispatch_Result(
            [ 'status' => 'received' ],
            static function() use ( $meeting_id, $recording_url, $recording_key, $sessions ) {
                foreach ( $sessions as $session ) {
                    IARF_LMS_Publication_Notices::recording_ready( (int) $session->course_id, (int) $session->id, (string) $session->title, $recording_key );
                }
                if ( function_exists( 'iarf_meetings_handle_zoom_recording_completed' ) ) {
                    iarf_meetings_handle_zoom_recording_completed( $meeting_id, $recording_url );
                }
            }
        );
    }

    private function get_access_token() {
        if ( ! $this->account_id || ! $this->client_id || ! $this->client_secret ) {
            return new WP_Error('zoom_config_missing', 'Zoom API credentials missing.');
        }

        $transient_key = 'iarf_zoom_access_token';
        $token = get_transient($transient_key);

        if ( $token ) {
            return $token;
        }

        $url = "https://zoom.us/oauth/token?grant_type=account_credentials&account_id={$this->account_id}";
        $auth = base64_encode("{$this->client_id}:{$this->client_secret}");

        $response = wp_remote_post($url, [
            'headers' => [
                'Authorization' => "Basic $auth",
                'Content-Type'  => 'application/x-www-form-urlencoded'
            ]
        ]);

        if ( is_wp_error($response) ) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ( isset($body['access_token']) ) {
            set_transient($transient_key, $body['access_token'], $body['expires_in'] - 60);
            return $body['access_token'];
        }

        $auth_failure = in_array( $status, [ 400, 401, 403 ], true );
        return new WP_Error( $auth_failure ? 'zoom_auth_failed' : 'zoom_token_unavailable', 'Could not retrieve Zoom access token.', [
            'zoom_status' => $status,
            'zoom_error' => sanitize_text_field( (string) ( $body['error'] ?? '' ) ),
            'retryable' => ! $auth_failure,
        ] );
    }

    /**
     * Prove that publication can authenticate before any candidate or provider
     * mutation is created. Authentication/configuration failures are explicitly
     * non-retryable; transport failures remain retryable.
     */
    public function preflight() {
        $token = $this->get_access_token();
        if ( ! is_wp_error( $token ) ) {
            return [
                'healthy' => true,
                'integration' => 'zoom',
                'checked_at' => gmdate( 'c' ),
            ];
        }

        return $this->normalize_token_error( $token, true );
    }

    public function create_meeting($topic, $start_time, $duration, $timezone = 'UTC', $idempotency_key = '') {
        $created = false;
        return $this->create_meeting_result( $topic, $start_time, $duration, $timezone, $idempotency_key, $created );
    }

    /**
     * Create or recover a meeting while reporting whether this call completed a POST.
     *
     * @return array{meeting:array,created:bool}|WP_Error
     */
    public function create_meeting_with_outcome($topic, $start_time, $duration, $timezone = 'UTC', $idempotency_key = '') {
        $created = false;
        $meeting = $this->create_meeting_result( $topic, $start_time, $duration, $timezone, $idempotency_key, $created );
        if ( is_wp_error( $meeting ) ) return $meeting;
        return [ 'meeting' => $meeting, 'created' => $created ];
    }

    private function create_meeting_result( $topic, $start_time, $duration, $timezone, $idempotency_key, &$created ) {
        $created = false;
        $token = $this->get_access_token();
        if ( is_wp_error($token) ) return $this->normalize_token_error( $token );

        $marker = $idempotency_key ? 'IARF-PUBLISH:' . substr( preg_replace( '/[^a-f0-9]/i', '', (string) $idempotency_key ), 0, 64 ) : '';
        if ( $marker ) {
            $existing = $this->find_meeting_by_marker( $token, $marker );
            if ( is_wp_error( $existing ) ) return $existing;
            if ( $existing ) return $existing;
        }

        $url = "https://api.zoom.us/v2/users/me/meetings";
        $formatted_time = $this->format_meeting_start( $start_time, $timezone );
        if ( is_wp_error( $formatted_time ) ) return $formatted_time;

        $data = [
            // Zoom rejects overlong topics with a bare HTTP 400. Limit only
            // the provider label; retain the complete course/session titles.
            'topic' => mb_substr( (string) $topic, 0, 200, 'UTF-8' ),
            'type' => 2, // Scheduled meeting
            'start_time' => $formatted_time, 
            'duration' => (int)$duration,
            'timezone' => $timezone,
            'agenda' => $marker,
            'settings' => [
                'join_before_host' => $this->join_before_host_enabled(),
                'host_video' => true,
                'participant_video' => false,
                'mute_upon_entry' => true,
                'waiting_room' => $this->waiting_room_enabled()
            ]
        ];

        $response = wp_remote_post($url, [
            'headers' => [
                'Authorization' => "Bearer $token",
                'Content-Type'  => 'application/json'
            ],
            'body' => json_encode($data)
        ]);

        if ( is_wp_error($response) ) return $response;

        $status = (int) wp_remote_retrieve_response_code( $response );
        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        if ( $status >= 200 && $status < 300 && isset($body['id']) ) {
            $created = true;
            return [
                'id' => (string)$body['id'],
                'join_url' => $body['join_url'],
                'start_url' => $body['start_url'] ?? '',
                'password' => $body['password'] ?? '',
            ];
        }

        return $this->zoom_api_error( 'zoom_create_failed', 'Failed to create the Zoom meeting.', $response );
    }

    /**
     * Create a standalone administrator-requested meeting for the configured
     * service-account host. This deliberately does not alter the existing LMS
     * publication contract, which still uses the legacy users/me endpoint.
     *
     * The caller supplies an already-derived effect identity (never the raw
     * Idempotency-Key). The marker is written to Zoom's agenda field so an
     * ambiguous provider response can be reconciled before another meeting is
     * created.
     */
    public function create_standalone_meeting( array $params, $effect_key = '' ) {
        $host = $this->configured_meeting_host();
        if ( is_wp_error( $host ) ) return $host;

        $token = $this->get_access_token();
        if ( is_wp_error( $token ) ) return $this->normalize_token_error( $token );

        $marker = '' !== trim( (string) $effect_key )
            ? $this->standalone_marker( (string) $effect_key )
            : '';
        if ( '' !== $marker ) {
            $existing = $this->find_meeting_by_marker( $token, $marker, $host, true );
            if ( is_wp_error( $existing ) ) return $existing;
            if ( is_array( $existing ) ) {
                return [
                    'id'       => (string) ( $existing['id'] ?? '' ),
                    'join_url' => (string) ( $existing['join_url'] ?? '' ),
                    'status'   => (string) ( $existing['status'] ?? 'waiting' ),
                ];
            }
        }

        $formatted_time = $this->format_meeting_start(
            (string) ( $params['start_at'] ?? '' ),
            (string) ( $params['timezone'] ?? 'UTC' )
        );
        if ( is_wp_error( $formatted_time ) ) return $formatted_time;

        $agenda = sanitize_text_field( (string) ( $params['agenda'] ?? '' ) );
        if ( '' !== $marker ) {
            $agenda = $marker . ( '' !== $agenda ? ' | ' . $agenda : '' );
        }
        // Zoom's documented agenda limit is 2000 characters. The marker is
        // retained even when a caller supplied a long optional agenda.
        $agenda = function_exists( 'mb_substr' ) ? mb_substr( $agenda, 0, 2000 ) : substr( $agenda, 0, 2000 );

        $data = [
            'topic'      => sanitize_text_field( (string) ( $params['topic'] ?? '' ) ),
            'type'       => 2,
            'start_time' => $formatted_time,
            'duration'   => (int) ( $params['duration_minutes'] ?? 0 ),
            'timezone'   => (string) ( $params['timezone'] ?? 'UTC' ),
            'agenda'     => $agenda,
            // Keep the standalone tool conservative. These settings are
            // explicit so account-level defaults cannot silently widen access.
            'settings'   => [
                'join_before_host' => false,
                'host_video'       => false,
                'participant_video'=> false,
                'mute_upon_entry'  => true,
                'waiting_room'     => true,
                'auto_recording'   => 'none',
            ],
        ];

        $response = wp_remote_post( $this->meetings_endpoint( $host ), [
            'headers' => [
                'Authorization' => "Bearer $token",
                'Content-Type'  => 'application/json',
            ],
            'body'    => function_exists( 'wp_json_encode' ) ? wp_json_encode( $data ) : json_encode( $data ),
        ] );

        if ( is_wp_error( $response ) ) {
            // A transport error is ambiguous: Zoom may have accepted the
            // request before the client observed the failure. Keep this error
            // intentionally free of the underlying transport message.
            return new WP_Error( 'zoom_create_ambiguous', 'Zoom did not confirm whether the meeting was created.', [
                'status'    => 503,
                'retryable' => true,
                'ambiguous' => true,
            ] );
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( $status >= 200 && $status < 300 && is_array( $body ) && isset( $body['id'], $body['join_url'] ) ) {
            return [
                'id'       => (string) $body['id'],
                'join_url' => (string) $body['join_url'],
                'status'   => sanitize_text_field( (string) ( $body['status'] ?? 'waiting' ) ),
            ];
        }

        // Provider 429/5xx responses can also follow an accepted request.
        // Do not let an idempotent retry create a second meeting blindly.
        if ( 429 === $status || $status >= 500 ) {
            return new WP_Error( 'zoom_create_ambiguous', 'Zoom did not confirm whether the meeting was created.', [
                'status'     => 503,
                'retryable'  => true,
                'ambiguous'  => true,
                'zoom_status'=> $status,
            ] );
        }

        return $this->zoom_api_error( 'zoom_create_failed', 'The Zoom meeting could not be created.', $response );
    }

    /** Return the host configured by deployment, never a request parameter. */
    public function configured_meeting_host() {
        $host = defined( 'IARF_ZOOM_HOST_USER' ) ? constant( 'IARF_ZOOM_HOST_USER' ) : get_option( 'iarf_zoom_host_user', '' );
        $host = trim( sanitize_text_field( (string) $host ) );
        if ( '' === $host || 'me' === strtolower( $host ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9@._:+-]{0,190}$/', $host ) ) {
            return new WP_Error( 'zoom_host_missing', 'A configured Zoom meeting host is unavailable.', [
                'status'    => 409,
                'retryable' => false,
            ] );
        }
        return $host;
    }

    /** Internal read transport. Credentials and raw provider errors never leave this boundary. */
    public function read_resource( string $path, array $query = [], string $required_scope = '' ) {
        if ( ! preg_match( '#^/(?:users/[^/]+/(?:meetings|recordings)|report/users/[^/]+/meetings|meetings/[^/]+(?:/(?:recordings|transcript))?|past_meetings/[^/]+(?:/instances)?)$#D', $path ) ) {
            return new WP_Error( 'zoom_invalid_resource', 'Unsupported Zoom read resource.', [ 'status' => 400 ] );
        }
        $url = 'https://api.zoom.us/v2' . $path;
        if ( $query ) $url = add_query_arg( $query, $url );
		// Only the first expired-token response can continue; every later response returns.
		for ( $attempt = 0; ; $attempt++ ) {
            $token = $this->get_access_token();
            if ( is_wp_error( $token ) ) return new WP_Error( 'zoom_auth_required', 'Zoom authentication is unavailable. Check the server-side Zoom configuration.', [ 'status' => 503, 'retryable' => false ] );
            $response = wp_remote_get( $url, [
                'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ],
                'timeout' => 25, 'redirection' => 0, 'limit_response_size' => 2097153,
            ] );
            if ( is_wp_error( $response ) ) return new WP_Error( 'zoom_read_unavailable', 'Zoom could not be reached.', [ 'status' => 503, 'retryable' => true ] );
            $status = (int) wp_remote_retrieve_response_code( $response );
            $raw = wp_remote_retrieve_body( $response );
            if ( strlen( $raw ) > 2097152 ) return new WP_Error( 'zoom_response_too_large', 'Zoom returned too much metadata. Use a smaller page_size.', [ 'status' => 502 ] );
            $body = json_decode( $raw, true );
            $code = is_array( $body ) ? (int) ( $body['code'] ?? 0 ) : 0;
            if ( 0 === $attempt && 401 === $status && 124 === $code ) {
                delete_transient( 'iarf_zoom_access_token' );
                continue;
            }
            if ( 200 !== $status || $code ) return self::read_error( $status, $code, $required_scope, $response );
            if ( ! is_array( $body ) || array_is_list( $body ) ) return new WP_Error( 'zoom_invalid_response', 'Zoom returned invalid metadata.', [ 'status' => 502, 'retryable' => true ] );
            return $body;
        }
    }

    /** Fetch only a provider-returned transcript URL, with validated redirects and an 8 MiB cap. */
    public function download_transcript( string $url ) {
        $token = $this->get_access_token();
        if ( is_wp_error( $token ) ) return new WP_Error( 'zoom_auth_required', 'Zoom authentication is unavailable.', [ 'status' => 503 ] );
        $refreshed = false;
        $allow_credentials = true;
        for ( $hop = 0; $hop < 5; $hop++ ) {
            if ( ! self::safe_transcript_url( $url, $hop > 0 && ! $allow_credentials ) || str_contains( rawurldecode( $url ), $token ) ) return new WP_Error( 'zoom_unsafe_download', 'Zoom returned an unsupported transcript download location.', [ 'status' => 502 ] );
            $headers = [ 'Accept' => 'text/vtt, text/plain, application/octet-stream' ];
            if ( $allow_credentials ) $headers['Authorization'] = 'Bearer ' . $token;
            $response = wp_safe_remote_get( $url, [
                'headers' => $headers,
                'timeout' => 30, 'redirection' => 0, 'limit_response_size' => 8388609,
            ] );
            if ( is_wp_error( $response ) ) return new WP_Error( 'zoom_download_unavailable', 'The Zoom transcript could not be downloaded.', [ 'status' => 503, 'retryable' => true ] );
            $status = (int) wp_remote_retrieve_response_code( $response );
            if ( 401 === $status && ! $refreshed && $allow_credentials ) {
                $refreshed = true;
                delete_transient( 'iarf_zoom_access_token' );
                $token = $this->get_access_token();
                if ( is_wp_error( $token ) ) return new WP_Error( 'zoom_auth_required', 'Zoom authentication is unavailable.', [ 'status' => 503 ] );
                continue;
            }
            if ( in_array( $status, [ 301, 302, 303, 307, 308 ], true ) ) {
                $next = (string) wp_remote_retrieve_header( $response, 'location' );
                if ( str_starts_with( $next, '/' ) && ! str_starts_with( $next, '//' ) ) {
                    $next = 'https://' . wp_parse_url( $url, PHP_URL_HOST ) . $next;
                }
                if ( strtolower( (string) wp_parse_url( $next, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
                    // Never forward OAuth credentials to another origin, even another Zoom host.
                    // Keep this disabled for the remainder of the redirect chain.
                    $allow_credentials = false;
                }
                $url = $next;
                continue;
            }
            if ( 200 !== $status ) return self::read_error( $status, 0, 'recording:read:admin', $response );
            $raw = wp_remote_retrieve_body( $response );
            if ( strlen( $raw ) > 8388608 || (int) wp_remote_retrieve_header( $response, 'content-length' ) > 8388608 ) {
                return new WP_Error( 'zoom_transcript_too_large', 'The transcript exceeds the 8 MiB download limit.', [ 'status' => 413 ] );
            }
            $type = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
            if ( '' === trim( $raw ) || str_contains( $type, 'html' ) || str_contains( $type, 'json' ) || preg_match( '/^\s*(?:<!doctype|<html|\{\s*"|\[\s*\{)/i', $raw ) || str_contains( $raw, "\0" ) || ! preg_match( '//u', $raw ) ) {
                return new WP_Error( 'zoom_invalid_transcript', 'Zoom did not return a valid UTF-8 text transcript. It may have returned a sign-in or permission page.', [ 'status' => 502 ] );
            }
            return $raw;
        }
        return new WP_Error( 'zoom_download_redirects', 'The transcript download exceeded the safe redirect limit.', [ 'status' => 502 ] );
    }

    private static function safe_transcript_url( string $url, bool $allow_signed_storage = false ): bool {
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] ) ) return false;
        $host = strtolower( $parts['host'] ?? '' );
        $query = [];
        parse_str( $parts['query'] ?? '', $query );
        foreach ( array_keys( $query ) as $key ) {
            if ( in_array( strtolower( $key ), [ 'access_token', 'oauth_token', 'authorization', 'download_access_token', 'download_token' ], true ) ) return false;
        }
        if ( ( 'zoom.us' === $host || str_ends_with( $host, '.zoom.us' ) || 'zoom.com' === $host || str_ends_with( $host, '.zoom.com' ) ) && str_starts_with( $parts['path'] ?? '', '/rec/' ) ) return true;
        // Observed Zoom signed object-storage redirect. No broad CDN/S3 allowlist,
        // and this branch is reachable only after permanently stripping OAuth headers.
        if ( ! $allow_signed_storage || 'ssrweb.zoom.us' !== $host || empty( $parts['path'] ) ) return false;
        foreach ( [ 'Policy', 'Signature', 'Key-Pair-Id' ] as $field ) {
            if ( ! isset( $query[$field] ) || ! is_string( $query[$field] ) || '' === $query[$field] ) return false;
        }
        return true;
    }

    private static function read_error( int $status, int $code, string $scope, array $response ) {
        $data = [ 'provider_status' => $status, 'provider_code' => $code, 'retryable' => false ];
        if ( 429 === $status ) {
            $data['status'] = 429;
            $data['retryable'] = true;
            $data['retry_after_seconds'] = min( 3600, max( 1, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) );
            return new WP_Error( 'zoom_rate_limited', 'Zoom rate limit reached. Wait before retrying.', $data );
        }
        if ( 403 === $status || in_array( $code, [ 200, 4711 ], true ) ) {
            $data['status'] = 403;
            $data['required_scope'] = $scope;
            return new WP_Error( 'zoom_scope_or_plan_required', 'Zoom denied this read. Check the indicated OAuth scope, host permissions and Zoom plan; do not treat this as an empty result.', $data );
        }
        if ( 404 === $status || in_array( $code, [ 3001, 3301, 3322 ], true ) ) {
            $data['status'] = 404;
            return new WP_Error( 'zoom_not_found', 'Zoom has no accessible data for this meeting instance. Check the UUID, retention and transcript/recording availability.', $data );
        }
        $data['status'] = $status >= 500 || 401 === $status ? 503 : 400;
        $data['retryable'] = $status >= 500;
        return new WP_Error( 'zoom_read_failed', 'The Zoom read failed. Check the meeting identifier, date range and server-side integration.', $data );
    }

    /** Adopt a meeting whose create response was lost after provider success. */
    private function find_meeting_by_marker( $token, $marker, $host = 'me', $allow_agenda_suffix = false ) {
        $next_page_token = '';
        $matched_ids = [];
        $exhausted = false;
        for ( $page = 0; $page < 50; $page++ ) {
            $query = [ 'type' => 'scheduled', 'page_size' => 300 ];
            if ( $next_page_token !== '' ) $query['next_page_token'] = $next_page_token;
            $response = wp_remote_get( add_query_arg( $query, $this->meetings_endpoint( $host ) ), [
                'headers' => [ 'Authorization' => "Bearer $token" ],
            ] );
            if ( is_wp_error( $response ) ) return $response;
            $status = (int) wp_remote_retrieve_response_code( $response );
            if ( $status < 200 || $status >= 300 ) {
                return $this->zoom_api_error( 'zoom_idempotency_lookup_failed', 'Could not verify whether the Zoom publication operation already succeeded.', $response );
            }
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( ! is_array( $body ) || ! array_key_exists( 'meetings', $body ) || ! is_array( $body['meetings'] ) ) {
                return new WP_Error( 'zoom_idempotency_lookup_invalid_response', 'Zoom returned an invalid meeting-list response during reconciliation.', [
                    'status' => 503,
                    'retryable' => true,
                ] );
            }
            foreach ( $body['meetings'] as $meeting ) {
                if ( ! $this->marker_matches_agenda( $marker, (string) ( $meeting['agenda'] ?? '' ), $allow_agenda_suffix ) ) continue;
                $meeting_id = sanitize_text_field( (string) ( $meeting['id'] ?? '' ) );
                if ( $meeting_id === '' ) {
                    return new WP_Error( 'zoom_idempotency_lookup_invalid_response', 'Zoom returned a marker match without a meeting identifier.', [
                        'status' => 503,
                        'retryable' => true,
                    ] );
                }
                $matched_ids[ $meeting_id ] = true;
            }
            $next_page_token = sanitize_text_field( (string) ( $body['next_page_token'] ?? '' ) );
            if ( $next_page_token === '' ) {
                $exhausted = true;
                break;
            }
        }
        if ( ! $exhausted ) {
            return new WP_Error( 'zoom_idempotency_lookup_incomplete', 'Could not safely exhaust the Zoom meeting lookup.', [
                'status' => 503,
                'retryable' => true,
            ] );
        }
        $matched_ids = array_keys( $matched_ids );
        if ( ! $matched_ids ) return null;
        if ( count( $matched_ids ) !== 1 ) {
            return new WP_Error( 'zoom_idempotency_lookup_ambiguous', 'More than one Zoom meeting has the same reconciliation marker.', [
                'status' => 409,
                'retryable' => false,
            ] );
        }

        // List responses are projections and the agenda field has a documented
        // length limit. Verify the one candidate against its authoritative
        // resource before adopting provider state after a lost create response.
        $meeting_id = (string) $matched_ids[0];
        $response = wp_remote_get( 'https://api.zoom.us/v2/meetings/' . rawurlencode( $meeting_id ), [
            'headers' => [ 'Authorization' => "Bearer $token" ],
        ] );
        if ( is_wp_error( $response ) ) return $response;
        $status = (int) wp_remote_retrieve_response_code( $response );
        if ( $status === 401 || $status === 403 ) {
            return $this->zoom_api_error( 'zoom_idempotency_verify_failed', 'Zoom rejected the reconciliation lookup.', $response );
        }
        if ( $status < 200 || $status >= 300 ) {
            return new WP_Error( 'zoom_idempotency_verify_failed', 'Could not verify the matched Zoom meeting.', [
                'status' => 503,
                'zoom_status' => $status,
                'retryable' => true,
            ] );
        }
        $meeting = json_decode( wp_remote_retrieve_body( $response ), true );
        if (
            ! is_array( $meeting )
            || ! $this->marker_matches_agenda( $marker, (string) ( $meeting['agenda'] ?? '' ), $allow_agenda_suffix )
            || (string) ( $meeting['id'] ?? '' ) !== $meeting_id
        ) {
            return new WP_Error( 'zoom_idempotency_verify_invalid_response', 'Zoom returned an invalid meeting during reconciliation.', [
                'status' => 503,
                'retryable' => true,
            ] );
        }
        return [
            'id' => $meeting_id,
            'join_url' => (string) ( $meeting['join_url'] ?? '' ),
            'start_url' => (string) ( $meeting['start_url'] ?? '' ),
            'password' => (string) ( $meeting['password'] ?? '' ),
        ];
    }

    public function find_meeting_by_idempotency_key( $idempotency_key ) {
        $token = $this->get_access_token();
        if ( is_wp_error( $token ) ) return $this->normalize_token_error( $token );
        $marker = 'IARF-PUBLISH:' . substr( preg_replace( '/[^a-f0-9]/i', '', (string) $idempotency_key ), 0, 64 );
        return $this->find_meeting_by_marker( $token, $marker );
    }

    public function update_meeting( $meeting_id, $topic, $start_time, $duration, $timezone = 'UTC' ) {
        $token = $this->get_access_token();
        if ( is_wp_error( $token ) ) return $this->normalize_token_error( $token );

        $formatted_time = $this->format_meeting_start( $start_time, $timezone );
        if ( is_wp_error( $formatted_time ) ) return $formatted_time;

        $response = wp_remote_request( 'https://api.zoom.us/v2/meetings/' . rawurlencode( (string) $meeting_id ), [
            'method' => 'PATCH',
            'headers' => [
                'Authorization' => "Bearer $token",
                'Content-Type'  => 'application/json',
            ],
            'body' => wp_json_encode( [
                'topic' => mb_substr( (string) $topic, 0, 200, 'UTF-8' ),
                'start_time' => $formatted_time,
                'duration' => (int) $duration,
                'timezone' => $timezone,
            ] ),
        ] );
        if ( is_wp_error( $response ) ) return $response;

        $status = (int) wp_remote_retrieve_response_code( $response );
        if ( $status >= 200 && $status < 300 ) return true;
        return $this->zoom_api_error( 'zoom_update_failed', 'Failed to update the existing Zoom meeting.', $response );
    }

    public function delete_meeting( $meeting_id ) {
        $token = $this->get_access_token();
        if ( is_wp_error( $token ) ) return $this->normalize_token_error( $token );
        $response = wp_remote_request( 'https://api.zoom.us/v2/meetings/' . rawurlencode( (string) $meeting_id ), [
            'method' => 'DELETE',
            'headers' => [ 'Authorization' => "Bearer $token" ],
        ] );
        if ( is_wp_error( $response ) ) return $response;
        $status = (int) wp_remote_retrieve_response_code( $response );
        // Zoom returns 204 for deletion and 404 if an earlier idempotent attempt
        // already removed the meeting.
        if ( $status === 204 || $status === 404 ) return true;
        return $this->zoom_api_error( 'zoom_delete_failed', 'Failed to delete the existing Zoom meeting.', $response );
    }

    private function normalize_token_error( $error, $preflight = false ) {
        if ( ! is_wp_error( $error ) ) return $error;
        $source_code = (string) $error->get_error_code();
        $source_data = is_array( $error->get_error_data() ) ? $error->get_error_data() : [];
        if ( 'zoom_auth_required' === $source_code || in_array( $source_code, [ 'zoom_config_missing', 'zoom_auth_failed' ], true ) ) {
            return new WP_Error( 'zoom_auth_required', 'Zoom authentication is missing or invalid.', array_merge( $source_data, [
                'status' => 409,
                'retryable' => false,
                'integration' => 'zoom',
                'source_code' => $source_code,
                'remediation' => 'Configure valid Zoom account/client credentials and the managed client secret, then retry; or request publication with zoom_policy=defer.',
            ] ) );
        }
        if ( ! $preflight ) return $error;
        return new WP_Error( 'zoom_preflight_unavailable', 'Zoom could not be reached during publication preflight.', array_merge( $source_data, [
            'status' => 503,
            'retryable' => true,
            'integration' => 'zoom',
            'source_code' => $source_code,
            'remediation' => 'Retry after the provider or network recovers, or explicitly use zoom_policy=defer.',
        ] ) );
    }

    private function zoom_api_error( $code, $message, $response ) {
        $status = (int) wp_remote_retrieve_response_code( $response );
        $body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( in_array( $status, [ 401, 403 ], true ) ) {
            if ( function_exists( 'delete_transient' ) ) delete_transient( 'iarf_zoom_access_token' );
            return new WP_Error( 'zoom_auth_required', 'Zoom rejected the configured authentication.', [
                'status' => 409,
                'retryable' => false,
                'integration' => 'zoom',
                'source_code' => (string) $code,
                'zoom_status' => $status,
                'zoom_error' => sanitize_text_field( (string) ( $body['message'] ?? $body['reason'] ?? '' ) ),
                'remediation' => 'Restore valid Zoom credentials, then retry; or publish a new revision with zoom_policy=defer.',
            ] );
        }
        return new WP_Error( (string) $code, (string) $message, [
            'zoom_status' => $status,
            'zoom_error' => sanitize_text_field( (string) ( $body['message'] ?? $body['reason'] ?? '' ) ),
            'retryable' => 429 === $status || $status >= 500,
        ] );
    }

    private function format_meeting_start( $start_time, $timezone ) {
        try {
            $instant = new DateTimeImmutable( (string) $start_time, new DateTimeZone( 'UTC' ) );
            $target_timezone = new DateTimeZone( $timezone ?: 'UTC' );
            return $instant->setTimezone( $target_timezone )->format( 'Y-m-d\TH:i:s' );
        } catch ( Exception $e ) {
            return new WP_Error( 'invalid_zoom_start_time', 'Zoom start time or course timezone is invalid.' );
        }
    }

    private function standalone_marker( $effect_key ) {
        return 'IARF-ADMIN:' . hash( 'sha256', (string) $effect_key );
    }

    private function marker_matches_agenda( $marker, $agenda, $allow_agenda_suffix = false ) {
        if ( ! $allow_agenda_suffix ) return hash_equals( (string) $marker, (string) $agenda );
        return hash_equals( (string) $marker, substr( (string) $agenda, 0, strlen( (string) $marker ) ) )
            && ( (string) $agenda === (string) $marker || 0 === strpos( (string) $agenda, (string) $marker . ' | ' ) );
    }

    private function meetings_endpoint( $host ) {
        return 'https://api.zoom.us/v2/users/' . rawurlencode( (string) $host ) . '/meetings';
    }
}
