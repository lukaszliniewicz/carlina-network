<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The one client for every call to Pandrator (TR-63a1, design sections 6
 * and 7). Base `{origin}/api/v1`, bearer token plus the Cloudflare Access
 * service-token headers when configured, JSON in and out, `Idempotency-Key`
 * where the shape asks for one.
 *
 * Failures classify as the design's table:
 * - offline: no connection, a time-out, any 5xx from Pandrator or the
 *   tunnel in front of it, 408, 429, and 503 `starting`/`maintenance`
 *   (Retry-After kept when sent);
 * - refused: 401, 403, and any 3xx (Cloudflare Access answers a redirect
 *   to its login page for a missing, expired or revoked service token);
 * - conflict: 409, with Pandrator's code and details;
 * - invalid: 422 (and other client errors), with details;
 * - not found: 404, 410.
 *
 * The Network's own HTTP status for a failure comes from the
 * classification (offline 503, refused 502, conflict 409, invalid 422,
 * not found 404), never from Pandrator's status, which stays in the
 * error data as `pandrator_status`.
 *
 * Times Pandrator returns with an offset are converted to the contract's
 * `Z` form. Passage text is trimmed before it is hashed or sent, as
 * Pandrator trims on write. Every call records the connection's last
 * contact or last failure in the settings state option.
 */
final class IARF_Pandrator_Client {
    public const SHORT_TIMEOUT = 5;
    public const LONG_TIMEOUT = 30;

    private $origin;
    private $enabled;
    private $secrets;
    private $recorder;

    public function __construct( array $settings, $secret_provider = null, $recorder = null ) {
        $this->origin = isset( $settings['origin'] ) ? rtrim( (string) $settings['origin'], '/' ) : '';
        $this->enabled = array_key_exists( 'enabled', $settings ) ? (bool) $settings['enabled'] : true;
        $this->secrets = $secret_provider;
        if ( null === $this->secrets && class_exists( 'IARF_Pandrator_Settings' ) ) {
            $this->secrets = IARF_Pandrator_Settings::secret_provider();
        }
        $this->recorder = $recorder;
    }

    /** The production client, from the stored connection settings. */
    public static function from_settings() {
        $settings = class_exists( 'IARF_Pandrator_Settings' ) ? IARF_Pandrator_Settings::get() : [];
        return new self( $settings );
    }

    /** Whether each secret is configured, by purpose (never a value). */
    public function secrets_status() {
        return class_exists( 'IARF_Pandrator_Settings' )
            ? IARF_Pandrator_Settings::secrets_status( $this->secrets )
            : [];
    }

    /**
     * Trim as Pandrator does: Python's str.strip() over its whitespace set
     * (which includes no-break and ideographic spaces PHP's trim leaves,
     * and leaves NUL alone where PHP's trim would not).
     */
    public static function trim_text( $text ) {
        $text = (string) $text;
        $whitespace = '[\x{09}-\x{0D}\x{1C}-\x{20}\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';
        $trimmed = preg_replace( '/^' . $whitespace . '+|' . $whitespace . '+$/u', '', $text );
        return null === $trimmed ? trim( $text ) : $trimmed;
    }

    public static function text_sha256( $text ) {
        return hash( 'sha256', self::trim_text( $text ) );
    }

    /** ISO 8601 with an offset becomes the contract's `Z` form. */
    public static function to_z( $time ) {
        if ( null === $time || '' === $time ) return null;
        $timestamp = strtotime( (string) $time );
        if ( false === $timestamp ) return (string) $time;
        return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
    }

    /**
     * One Pandrator call. Options: query (values are stringified, never
     * booleans), body (array, JSON), idempotency_key, timeout_mode
     * ('short' default, or 'long' for jobs), raw (return bytes undecoded).
     *
     * @return array{ok:bool,classification:string,status:int,data:mixed,body:string,error:array{code:string,message:string,details:mixed,request_id:string}|null,retry_after:int|null}
     */
    public function request( $method, $path, array $options = [] ) {
        $method = strtoupper( (string) $method );
        $now = gmdate( 'Y-m-d\TH:i:s\Z' );
        // Checked before every call: a switched-off connection and an
        // invalid stored origin refuse locally, without a request and
        // without recording a Pandrator contact or failure.
        $preflight = $this->preflight_error();
        if ( null !== $preflight ) {
            $envelope = $this->failure_envelope( 'offline', 0, $preflight['code'], $preflight['message'], null, '', null );
            $envelope['wp_error_code'] = $preflight['code'];
            $envelope['http_status'] = $preflight['status'];
            return $envelope;
        }
        $url = $this->origin . '/api/v1' . $path;
        if ( ! empty( $options['query'] ) && is_array( $options['query'] ) ) {
            $query = [];
            foreach ( $options['query'] as $key => $value ) {
                if ( null === $value ) continue;
                if ( is_bool( $value ) ) $value = $value ? 'true' : 'false';
                if ( ! is_scalar( $value ) ) continue;
                $query[ (string) $key ] = (string) $value;
            }
            if ( $query ) $url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
        }
        $headers = [ 'Accept' => 'application/json' ];
        $token = $this->secret( IARF_Pandrator_Settings::PURPOSE_TOKEN );
        if ( '' !== $token ) $headers['Authorization'] = 'Bearer ' . $token;
        $access_id = $this->secret( IARF_Pandrator_Settings::PURPOSE_ACCESS_CLIENT_ID );
        $access_secret = $this->secret( IARF_Pandrator_Settings::PURPOSE_ACCESS_CLIENT_SECRET );
        if ( '' !== $access_id && '' !== $access_secret ) {
            $headers['CF-Access-Client-Id'] = $access_id;
            $headers['CF-Access-Client-Secret'] = $access_secret;
        }
        if ( ! empty( $options['idempotency_key'] ) ) {
            $headers['Idempotency-Key'] = (string) $options['idempotency_key'];
        }
        $args = [
            'method' => $method,
            'headers' => $headers,
            'timeout' => ( isset( $options['timeout_mode'] ) && 'long' === $options['timeout_mode'] ) ? self::LONG_TIMEOUT : self::SHORT_TIMEOUT,
            'redirection' => 0,
        ];
        if ( array_key_exists( 'body', $options ) && null !== $options['body'] ) {
            $headers['Content-Type'] = 'application/json';
            $args['headers'] = $headers;
            $args['body'] = wp_json_encode( $options['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        }
        $response = wp_remote_request( $url, $args );
        if ( is_wp_error( $response ) ) {
            $envelope = $this->failure_envelope( 'offline', 0, '', $response->get_error_message(), null, '', null );
            $this->record( $envelope, $now );
            return $envelope;
        }
        $status = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : (int) ( $response['response']['code'] ?? 0 );
        $body = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : (string) ( $response['body'] ?? '' );
        $response_headers = function_exists( 'wp_remote_retrieve_headers' ) ? wp_remote_retrieve_headers( $response ) : [];
        $retry_after = self::retry_after_seconds( $response_headers );
        $decoded = null;
        if ( empty( $options['raw'] ) && '' !== $body ) {
            $json = json_decode( $body, true );
            if ( JSON_ERROR_NONE === json_last_error() ) $decoded = $json;
        }
        if ( $status >= 200 && $status < 300 ) {
            $envelope = [
                'ok' => true,
                'classification' => 'ok',
                'status' => $status,
                'data' => $decoded,
                'body' => $body,
                'error' => null,
                'retry_after' => $retry_after,
                'headers' => $response_headers,
            ];
            $this->record( $envelope, $now );
            return $envelope;
        }
        $error = is_array( $decoded ) && isset( $decoded['error'] ) && is_array( $decoded['error'] ) ? $decoded['error'] : [];
        $code = (string) ( $error['code'] ?? '' );
        $message = (string) ( $error['message'] ?? '' );
        $envelope = $this->failure_envelope(
            self::classify_status( $status, $code ),
            $status,
            $code,
            '' !== $message ? $message : 'Pandrator answered ' . $status . '.',
            $error['details'] ?? null,
            (string) ( $error['request_id'] ?? '' ),
            $retry_after
        );
        $envelope['headers'] = $response_headers;
        $envelope['body'] = $body;
        $this->record( $envelope, $now );
        return $envelope;
    }

    public static function classify_status( $status, $code = '' ) {
        unset( $code );
        $status = (int) $status;
        if ( $status <= 0 || $status >= 500 ) return 'offline';
        // A request time-out or a rate limit is waiting, not refusal:
        // Retry-After (kept on the envelope) says how long to wait.
        if ( 408 === $status || 429 === $status ) return 'offline';
        // Any redirect is refused credentials: Cloudflare Access answers
        // 302 to its login page for a missing, expired or revoked service
        // token unless its application returns 401 for Service Auth.
        if ( $status >= 300 && $status < 400 ) return 'refused';
        if ( 401 === $status || 403 === $status ) return 'refused';
        if ( 409 === $status ) return 'conflict';
        if ( 404 === $status || 410 === $status ) return 'not_found';
        return 'invalid';
    }

    /** Seconds from a Retry-After header (delta-seconds or an HTTP date). */
    public static function retry_after_seconds( $headers ) {
        $value = null;
        if ( is_object( $headers ) && method_exists( $headers, 'get' ) ) {
            $value = $headers->get( 'Retry-After' );
        } elseif ( is_array( $headers ) ) {
            foreach ( $headers as $key => $candidate ) {
                if ( 'retry-after' === strtolower( (string) $key ) ) { $value = $candidate; break; }
            }
        }
        if ( null === $value || false === $value || '' === trim( (string) $value ) ) return null;
        $value = trim( (string) $value );
        if ( is_numeric( $value ) ) return max( 0, (int) $value );
        $when = strtotime( $value );
        return false === $when ? null : max( 0, $when - time() );
    }

    /** P1/S1: one translation project with its branches. */
    public function get_translation_project( $translation_project_id, $timeout_mode = 'short' ) {
        $id = rawurlencode( (string) $translation_project_id );
        $envelope = $this->request( 'GET', '/translation-projects/' . $id, [ 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $project = is_array( $envelope['data'] ) ? ( $envelope['data']['project'] ?? [] ) : [];
        if ( ! is_array( $project ) || ! isset( $project['id'] ) ) {
            return new WP_Error( 'pandrator_invalid_response', 'Pandrator answered a translation project without its id.', [ 'status' => 422, 'classification' => 'invalid' ] );
        }
        $branches = [];
        foreach ( (array) ( $project['branches'] ?? [] ) as $branch ) {
            if ( ! is_array( $branch ) ) continue;
            $selected = isset( $branch['selected_translation'] ) && is_array( $branch['selected_translation'] )
                ? $this->typed_head( $branch['selected_translation'] ) : null;
            $branches[] = [
                'id' => (string) ( $branch['id'] ?? '' ),
                'session_id' => (string) ( $branch['session_id'] ?? '' ),
                'target_language' => (string) ( $branch['target_language'] ?? '' ),
                'translation_artifact_id' => isset( $branch['translation_artifact_id'] ) ? (string) $branch['translation_artifact_id'] : null,
                'translation_status' => (string) ( $branch['translation_status'] ?? '' ),
                'status' => (string) ( $branch['status'] ?? '' ),
                'trashed_at' => self::to_z( $branch['trashed_at'] ?? null ),
                'selected_translation' => $selected,
                'holds' => isset( $branch['holds'] ) && is_array( $branch['holds'] ) ? $branch['holds'] : [],
            ];
        }
        return [
            'id' => (string) $project['id'],
            'revision' => (int) ( $project['revision'] ?? 0 ),
            'source_session_id' => (string) ( $project['source_session_id'] ?? '' ),
            'source_content_hash' => (string) ( $project['source_content_hash'] ?? '' ),
            'source_language' => (string) ( $project['source_language'] ?? '' ),
            'source_media_edit_revision_id' => isset( $project['source_media_edit_revision_id'] ) ? (string) $project['source_media_edit_revision_id'] : null,
            'source_media_edit_content_hash' => isset( $project['source_media_edit_content_hash'] ) ? (string) $project['source_media_edit_content_hash'] : null,
            'branches' => $branches,
        ];
    }

    /**
     * This credential's own token id, from GET /auth/status: a token
     * principal's subject is api-token:<token id> (Pandrator 0.17.0
     * sets that subject when a token carries no explicit subject).
     * Null when Pandrator does not tell us, which leaves attribution
     * trust at its recorded-shape reading.
     */
    public function get_current_token_id( $timeout_mode = 'short' ) {
        $envelope = $this->request( 'GET', '/auth/status', [ 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return null;
        $subject = (string) ( $envelope['data']['principal']['subject'] ?? '' );
        return 1 === preg_match( '/^api-token:([A-Za-z0-9-]{36})$/D', $subject, $match ) ? $match[1] : null;
    }

    /** P2: one Pandrator session (a branch session, when binding). */
    public function get_session( $session_id, $timeout_mode = 'short' ) {
        $id = rawurlencode( (string) $session_id );
        $envelope = $this->request( 'GET', '/sessions/' . $id, [ 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $data = is_array( $envelope['data'] ) ? $envelope['data'] : [];
        return [
            'id' => (string) ( $data['id'] ?? '' ),
            'project_id' => (string) ( $data['project_id'] ?? '' ),
            'revision' => (int) ( $data['revision'] ?? 0 ),
            'trashed_at' => self::to_z( $data['trashed_at'] ?? null ),
        ];
    }

    /** S2: one page of a branch's passages at its head (or a named artifact). */
    public function get_branch_passages( $branch_id, $offset = 0, $limit = 200, $artifact_id = null, $timeout_mode = 'short' ) {
        $query = [ 'offset' => (int) $offset, 'limit' => (int) $limit ];
        if ( null !== $artifact_id && '' !== $artifact_id ) $query['artifact_id'] = (string) $artifact_id;
        $id = rawurlencode( (string) $branch_id );
        $envelope = $this->request( 'GET', '/translation-branches/' . $id . '/passages', [ 'query' => $query, 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $doc = is_array( $envelope['data'] ) ? $envelope['data'] : [];
        $passages = [];
        foreach ( (array) ( $doc['passages'] ?? [] ) as $passage ) {
            if ( ! is_array( $passage ) ) continue;
            $passages[] = [
                'id' => (string) ( $passage['id'] ?? '' ),
                'ordinal' => isset( $passage['ordinal'] ) ? (int) $passage['ordinal'] : null,
                'start_ms' => isset( $passage['start_ms'] ) ? (int) $passage['start_ms'] : null,
                'end_ms' => isset( $passage['end_ms'] ) ? (int) $passage['end_ms'] : null,
                'text' => (string) ( $passage['text'] ?? '' ),
                'text_sha256' => (string) ( $passage['text_sha256'] ?? '' ),
                'source_text' => (string) ( $passage['source_text'] ?? '' ),
                'source_sha256' => (string) ( $passage['source_sha256'] ?? '' ),
                'speaker' => isset( $passage['speaker'] ) ? (string) $passage['speaker'] : null,
                'review_state' => isset( $passage['review_state'] ) ? (string) $passage['review_state'] : null,
                'review_note' => isset( $passage['review_note'] ) ? (string) $passage['review_note'] : null,
            ];
        }
        $media = isset( $doc['media'] ) && is_array( $doc['media'] ) ? [
            'artifact_id' => (string) ( $doc['media']['artifact_id'] ?? '' ),
            'kind' => (string) ( $doc['media']['kind'] ?? '' ),
            'mime_type' => (string) ( $doc['media']['mime_type'] ?? '' ),
            'media_edit_revision_id' => isset( $doc['media']['media_edit_revision_id'] ) ? (string) $doc['media']['media_edit_revision_id'] : null,
        ] : null;
        return [
            'branch_id' => (string) ( $doc['branch_id'] ?? '' ),
            'session_id' => (string) ( $doc['session_id'] ?? '' ),
            'project_id' => (string) ( $doc['project_id'] ?? '' ),
            'source_language' => (string) ( $doc['source_language'] ?? '' ),
            'target_language' => (string) ( $doc['target_language'] ?? '' ),
            'head' => isset( $doc['head'] ) && is_array( $doc['head'] ) ? $this->typed_head( $doc['head'] ) : null,
            'source' => isset( $doc['source'] ) && is_array( $doc['source'] ) ? [
                'artifact_id' => (string) ( $doc['source']['artifact_id'] ?? '' ),
                'content_hash' => (string) ( $doc['source']['content_hash'] ?? '' ),
            ] : null,
            'media' => $media,
            'total' => (int) ( $doc['total'] ?? 0 ),
            'offset' => (int) ( $doc['offset'] ?? $offset ),
            'limit' => (int) ( $doc['limit'] ?? $limit ),
            'passages' => $passages,
        ];
    }

    /** S3: write passages to a branch head, guarded per passage. */
    public function post_branch_passages( $branch_id, array $body, $idempotency_key, $timeout_mode = 'short' ) {
        if ( isset( $body['passages'] ) && is_array( $body['passages'] ) ) {
            foreach ( $body['passages'] as &$passage ) {
                if ( is_array( $passage ) && isset( $passage['text'] ) && is_string( $passage['text'] ) ) {
                    $passage['text'] = self::trim_text( $passage['text'] );
                }
            }
            unset( $passage );
        }
        $id = rawurlencode( (string) $branch_id );
        $envelope = $this->request( 'POST', '/translation-branches/' . $id . '/passages', [
            'body' => $body,
            'idempotency_key' => (string) $idempotency_key,
            'timeout_mode' => $timeout_mode,
        ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $data = is_array( $envelope['data'] ) ? $envelope['data'] : [];
        return [
            'head' => isset( $data['head'] ) && is_array( $data['head'] ) ? $this->typed_head( $data['head'] ) : null,
            'applied' => array_values( (array) ( $data['applied'] ?? [] ) ),
            'conflicts' => array_values( (array) ( $data['conflicts'] ?? [] ) ),
            'rebased_from' => isset( $data['rebased_from'] ) ? (string) $data['rebased_from'] : null,
        ];
    }

    /** S4: a branch's revision catalogue. */
    public function get_branch_revisions( $branch_id, $offset = 0, $limit = 50, $timeout_mode = 'short' ) {
        $id = rawurlencode( (string) $branch_id );
        $envelope = $this->request( 'GET', '/translation-branches/' . $id . '/revisions', [
            'query' => [ 'offset' => (int) $offset, 'limit' => (int) $limit ],
            'timeout_mode' => $timeout_mode,
        ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $items = [];
        foreach ( (array) ( $envelope['data']['items'] ?? [] ) as $item ) {
            if ( ! is_array( $item ) ) continue;
            $items[] = [
                'artifact_id' => (string) ( $item['artifact_id'] ?? '' ),
                'revision' => isset( $item['revision'] ) ? (int) $item['revision'] : null,
                'created_at' => self::to_z( $item['created_at'] ?? null ),
                'selected' => ! empty( $item['selected'] ),
                'attribution' => isset( $item['attribution'] ) && is_array( $item['attribution'] ) ? $item['attribution'] : null,
            ];
        }
        return [ 'items' => $items ];
    }

    /** P8, preview half: start an export (or refresh) preview. */
    public function preview_operation( $translation_project_id, array $body, $idempotency_key, $timeout_mode = 'long' ) {
        $id = rawurlencode( (string) $translation_project_id );
        $envelope = $this->request( 'POST', '/translation-projects/' . $id . '/operations/preview', [
            'body' => $body,
            'idempotency_key' => (string) $idempotency_key,
            'timeout_mode' => $timeout_mode,
        ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $data = is_array( $envelope['data'] ) ? $envelope['data'] : [];
        return [
            'id' => (string) ( $data['id'] ?? '' ),
            'status' => (string) ( $data['status'] ?? '' ),
            'preview_digest' => (string) ( $data['preview_digest'] ?? '' ),
            'expires_at' => self::to_z( $data['expires_at'] ?? null ),
        ];
    }

    /** P8, execute half. */
    public function execute_operation( $operation_id, array $body, $idempotency_key, $timeout_mode = 'long' ) {
        $id = rawurlencode( (string) $operation_id );
        $envelope = $this->request( 'POST', '/translation-project-operations/' . $id . '/execute', [
            'body' => $body,
            'idempotency_key' => (string) $idempotency_key,
            'timeout_mode' => $timeout_mode,
        ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        return $this->typed_operation( is_array( $envelope['data'] ) ? $envelope['data'] : [] );
    }

    /** P9: one operation's state. */
    public function get_operation( $operation_id, $timeout_mode = 'long' ) {
        $id = rawurlencode( (string) $operation_id );
        $envelope = $this->request( 'GET', '/translation-project-operations/' . $id, [ 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        return $this->typed_operation( is_array( $envelope['data'] ) ? $envelope['data'] : [] );
    }

    /** P10: an operation's export manifest. */
    public function get_operation_manifest( $operation_id, $timeout_mode = 'long' ) {
        $id = rawurlencode( (string) $operation_id );
        $envelope = $this->request( 'GET', '/translation-project-operations/' . $id . '/exports/manifest', [ 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $manifest = is_array( $envelope['data'] ) ? ( $envelope['data']['manifest'] ?? [] ) : [];
        if ( ! is_array( $manifest ) ) $manifest = [];
        $languages = [];
        foreach ( (array) ( $manifest['languages'] ?? [] ) as $language ) {
            if ( ! is_array( $language ) ) continue;
            $artifacts = [];
            foreach ( (array) ( $language['artifacts'] ?? [] ) as $artifact ) {
                if ( ! is_array( $artifact ) ) continue;
                $artifacts[] = [
                    'artifact_id' => (string) ( $artifact['artifact_id'] ?? '' ),
                    'sha256' => (string) ( $artifact['sha256'] ?? '' ),
                    'size_bytes' => (int) ( $artifact['size_bytes'] ?? 0 ),
                    'output_kind' => (string) ( $artifact['output_kind'] ?? '' ),
                    'filename' => (string) ( $artifact['filename'] ?? '' ),
                    'source_translation_artifact_id' => isset( $artifact['source_translation_artifact_id'] ) ? (string) $artifact['source_translation_artifact_id'] : null,
                    'source_translation_revision' => isset( $artifact['source_translation_revision'] ) ? (int) $artifact['source_translation_revision'] : null,
                ];
            }
            $languages[] = [
                'branch_id' => (string) ( $language['branch_id'] ?? '' ),
                'language' => (string) ( $language['language'] ?? '' ),
                'state' => (string) ( $language['state'] ?? '' ),
                'reason' => isset( $language['reason'] ) ? (string) $language['reason'] : null,
                'artifacts' => $artifacts,
            ];
        }
        return [
            'manifest_version' => (int) ( $manifest['manifest_version'] ?? 0 ),
            'project_id' => (string) ( $manifest['project_id'] ?? '' ),
            'project_revision' => isset( $manifest['project_revision'] ) ? (int) $manifest['project_revision'] : null,
            'operation_id' => (string) ( $manifest['operation_id'] ?? '' ),
            'export_kind' => (string) ( $manifest['export_kind'] ?? '' ),
            'complete' => ! empty( $manifest['complete'] ),
            'languages' => $languages,
            'manifest_digest' => (string) ( $manifest['manifest_digest'] ?? ( $envelope['data']['manifest_digest'] ?? '' ) ),
        ];
    }

    /** P11: one artifact's context and parents. */
    public function get_artifact_context( $artifact_id, $timeout_mode = 'long' ) {
        $id = rawurlencode( (string) $artifact_id );
        $envelope = $this->request( 'GET', '/artifacts/' . $id . '/context', [ 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $data = is_array( $envelope['data'] ) ? $envelope['data'] : [];
        $typed = static function( $row ) {
            if ( ! is_array( $row ) ) return null;
            return [
                'id' => (string) ( $row['id'] ?? '' ),
                'session_id' => (string) ( $row['session_id'] ?? '' ),
                'kind' => (string) ( $row['kind'] ?? '' ),
                'role' => (string) ( $row['role'] ?? '' ),
                'content_hash' => (string) ( $row['content_hash'] ?? '' ),
                'metadata_json' => isset( $row['metadata_json'] ) && is_array( $row['metadata_json'] ) ? $row['metadata_json'] : [],
            ];
        };
        $parents = [];
        foreach ( (array) ( $data['parents'] ?? [] ) as $parent ) {
            $typed_parent = $typed( $parent );
            if ( null !== $typed_parent ) $parents[] = $typed_parent;
        }
        return [ 'artifact' => $typed( $data['artifact'] ?? [] ), 'parents' => $parents ];
    }

    /** P12: one artifact's bytes. */
    public function get_artifact_content( $artifact_id, $timeout_mode = 'long' ) {
        $id = rawurlencode( (string) $artifact_id );
        $envelope = $this->request( 'GET', '/artifacts/' . $id . '/content', [ 'raw' => true, 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $etag = '';
        $headers = $envelope['headers'] ?? [];
        if ( is_object( $headers ) && method_exists( $headers, 'get' ) ) {
            $etag = (string) ( $headers->get( 'ETag' ) ?? '' );
        } elseif ( is_array( $headers ) ) {
            foreach ( $headers as $key => $value ) {
                if ( 'etag' === strtolower( (string) $key ) ) { $etag = (string) $value; break; }
            }
        }
        return [
            'body' => (string) $envelope['body'],
            'etag' => trim( $etag, '"' ),
            'sha256' => hash( 'sha256', (string) $envelope['body'] ),
        ];
    }

    /** P13: one work job's state. */
    public function get_work( $job_id, $timeout_mode = 'long' ) {
        $id = rawurlencode( (string) $job_id );
        $envelope = $this->request( 'GET', '/work/' . $id, [ 'timeout_mode' => $timeout_mode ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $data = is_array( $envelope['data'] ) ? $envelope['data'] : [];
        return [
            'id' => (string) ( $data['id'] ?? '' ),
            'state' => (string) ( $data['state'] ?? '' ),
            'poll_after_ms' => (int) ( $data['poll_after_ms'] ?? 0 ),
            'error' => isset( $data['error'] ) ? $data['error'] : null,
        ];
    }

    /** S7: one branch's outputs of one kind, with the translation each came from. */
    public function get_branch_outputs( $branch_id, $kind, $timeout_mode = 'long' ) {
        $kind = (string) $kind;
        if ( ! in_array( $kind, [ 'dub_audio', 'dub_video', 'subtitles' ], true ) ) {
            return new WP_Error( 'pandrator_invalid_response', 'An output kind is required.', [ 'status' => 422, 'classification' => 'invalid' ] );
        }
        $id = rawurlencode( (string) $branch_id );
        $envelope = $this->request( 'GET', '/translation-branches/' . $id . '/outputs', [
            'query' => [ 'kind' => $kind ],
            'timeout_mode' => $timeout_mode,
        ] );
        if ( ! $envelope['ok'] ) return $this->as_error( $envelope );
        $items = [];
        foreach ( (array) ( $envelope['data']['items'] ?? [] ) as $item ) {
            if ( ! is_array( $item ) ) continue;
            $items[] = [
                'artifact_id' => (string) ( $item['artifact_id'] ?? '' ),
                'kind' => (string) ( $item['kind'] ?? $kind ),
                'sha256' => strtolower( (string) ( $item['sha256'] ?? '' ) ),
                'size_bytes' => (int) ( $item['size_bytes'] ?? 0 ),
                'created_at' => self::to_z( $item['created_at'] ?? null ),
                'source_translation_artifact_id' => isset( $item['source_translation_artifact_id'] ) ? (string) $item['source_translation_artifact_id'] : null,
                'source_translation_revision' => isset( $item['source_translation_revision'] ) ? (int) $item['source_translation_revision'] : null,
                'operation_id' => isset( $item['operation_id'] ) ? (string) $item['operation_id'] : null,
            ];
        }
        return [ 'items' => $items ];
    }

    private function typed_head( array $head ) {
        return [
            'artifact_id' => (string) ( $head['artifact_id'] ?? '' ),
            'revision_id' => isset( $head['revision_id'] ) ? (string) $head['revision_id'] : null,
            'revision' => isset( $head['revision'] ) ? (int) $head['revision'] : null,
            'content_hash' => (string) ( $head['content_hash'] ?? '' ),
            'composition_hash' => isset( $head['composition_hash'] ) ? (string) $head['composition_hash'] : null,
            'created_at' => self::to_z( $head['created_at'] ?? null ),
            'attribution' => isset( $head['attribution'] ) && is_array( $head['attribution'] ) ? $head['attribution'] : null,
        ];
    }

    private function typed_operation( array $data ) {
        $children = [];
        foreach ( (array) ( $data['children'] ?? [] ) as $child ) {
            if ( ! is_array( $child ) ) continue;
            $children[] = [
                'branch_id' => (string) ( $child['branch_id'] ?? '' ),
                'job_id' => isset( $child['job_id'] ) ? (string) $child['job_id'] : null,
                'state' => (string) ( $child['state'] ?? '' ),
                'reason' => isset( $child['reason'] ) ? (string) $child['reason'] : null,
            ];
        }
        return [
            'id' => (string) ( $data['id'] ?? '' ),
            'status' => (string) ( $data['status'] ?? '' ),
            'expired' => ! empty( $data['expired'] ),
            'children' => $children,
        ];
    }

    private function failure_envelope( $classification, $status, $code, $message, $details, $request_id, $retry_after ) {
        return [
            'ok' => false,
            'classification' => $classification,
            'status' => (int) $status,
            'data' => null,
            'body' => '',
            'error' => [
                'code' => (string) $code,
                'message' => (string) $message,
                'details' => $details,
                'request_id' => (string) $request_id,
            ],
            'retry_after' => $retry_after,
            'headers' => [],
        ];
    }

    /** @return array{code:string,message:string,status:int}|null */
    private function preflight_error() {
        if ( ! $this->enabled ) {
            return [ 'code' => 'pandrator_connection_disabled', 'message' => 'The Pandrator connection is disabled.', 'status' => 409 ];
        }
        $valid = '' !== $this->origin && class_exists( 'IARF_Pandrator_Settings' )
            && ! is_wp_error( IARF_Pandrator_Settings::validate_origin( $this->origin ) );
        if ( ! $valid ) {
            return [ 'code' => 'pandrator_origin_invalid', 'message' => 'The configured Pandrator origin is invalid.', 'status' => 422 ];
        }
        return null;
    }

    private function as_error( array $envelope ) {
        $classification = (string) $envelope['classification'];
        $status = (int) $envelope['status'];
        // The Network's own status comes from the classification, never
        // from Pandrator's (a tunnel's 502 is our 503, a redirect is our
        // 502); Pandrator's status stays in the error data.
        $http_status = isset( $envelope['http_status'] ) ? (int) $envelope['http_status'] : ( [
            'offline' => 503,
            'refused' => 502,
            'conflict' => 409,
            'invalid' => 422,
            'not_found' => 404,
        ][ $classification ] ?? 503 );
        return new WP_Error(
            isset( $envelope['wp_error_code'] ) ? (string) $envelope['wp_error_code'] : 'pandrator_' . $classification,
            (string) ( $envelope['error']['message'] ?? 'Pandrator did not answer.' ),
            [
                'status' => $http_status,
                'classification' => $classification,
                'pandrator_code' => (string) ( $envelope['error']['code'] ?? '' ),
                'details' => $envelope['error']['details'] ?? null,
                'request_id' => (string) ( $envelope['error']['request_id'] ?? '' ),
                'retry_after' => $envelope['retry_after'] ?? null,
                'pandrator_status' => $status,
            ]
        );
    }

    private function secret( $purpose ) {
        if ( ! $this->secrets instanceof IARF_Secret_Provider ) return '';
        $material = $this->secrets->get( $purpose );
        return $material instanceof IARF_Secret_Material ? $material->reveal() : '';
    }

    private function record( array $envelope, $now ) {
        if ( is_callable( $this->recorder ) ) {
            call_user_func( $this->recorder, $envelope, $now );
            return;
        }
        if ( ! class_exists( 'IARF_Pandrator_Settings' ) ) return;
        if ( ! empty( $envelope['ok'] ) ) {
            IARF_Pandrator_Settings::record_contact( $now );
        } else {
            IARF_Pandrator_Settings::record_failure(
                (string) $envelope['classification'],
                (string) ( $envelope['error']['code'] ?? '' ),
                (int) $envelope['status'],
                $now
            );
        }
    }
}
