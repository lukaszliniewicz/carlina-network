<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Admin-only configuration and transport diagnostics for outbound email. */
final class IARF_Email_Admin_Controller {
    const LAST_TEST_OPTION = 'iarf_email_last_test_v1';

    public static function register_routes() {
        register_rest_route( 'iarf/v1', '/admin/email/settings', [
            'methods' => 'GET',
            'callback' => [ __CLASS__, 'get_settings' ],
            'permission_callback' => [ __CLASS__, 'can_manage' ],
            'iarf_mcp' => [
                'summary' => 'Read the global outbound email settings and redacted diagnostics.',
                'semantics' => 'read',
                'patch_supported' => true,
                'side_effects' => 'none',
                'idempotency' => 'Read-only; repeated reads do not change email configuration.',
                'concurrency' => 'Read immediately before a settings write and read back after the write.',
                'live_change' => 'none',
                'targeting' => 'Global network email configuration; administrator only.',
                'strict_fields' => 'Read-only. The returned locks map and revision are read-only metadata. Submit a revision only as expected_revision request control.',
                'response_contract' => 'Returns public settings and redacted diagnostics. Provider credentials, recipient data, tokens, and writable lock fields are not returned.',
            ],
        ] );
        register_rest_route( 'iarf/v1', '/admin/email/settings', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'update_settings' ],
            'permission_callback' => [ __CLASS__, 'can_manage' ],
            'args' => self::settings_route_args(),
            'iarf_mcp' => [
                'summary' => 'Replace the complete global outbound email settings object.',
                'semantics' => 'replace',
                'patch_supported' => false,
                'replacement_fields' => [ 'schema_version', 'brand', 'identities', 'streams' ],
                'side_effects' => 'Persists validated sender identities, branding, and stream policy for future email sends. It does not create Workspace aliases/send-as identities, DNS records, or mail-provider credentials; protected host configuration remains authoritative.',
                'idempotency' => 'State-idempotent: the same complete settings object produces the same effective state, but it is not a send operation.',
                'concurrency' => 'Read current settings and send their revision as optional expected_revision control with a complete replacement. A stale or competing write returns 409: reread and review before retrying. Without expected_revision, only changes during request execution are guarded.',
                'live_change' => 'Takes effect for future sends immediately; it does not rewrite already-submitted messages.',
                'targeting' => 'Global network email configuration; administrator only.',
                'strict_fields' => 'Settings content is exactly schema_version, brand, identities, and streams; expected_revision is optional request control. Submit the complete object, never submit locks or revision as content, and keep mandatory streams enabled.',
                'response_contract' => 'Returns saved=true plus the effective public settings and redacted diagnostics. Locks and revision are read-only metadata; expected_revision is not persisted.',
            ],
        ] );
        register_rest_route( 'iarf/v1', '/admin/email/settings', [
            'methods' => 'PATCH',
            'callback' => [ __CLASS__, 'update_settings' ],
            'permission_callback' => [ __CLASS__, 'can_manage' ],
            'args' => self::settings_route_args( true ),
            'iarf_mcp' => [
                'summary' => 'Merge a partial update into the global outbound email settings.',
                'semantics' => 'merge',
                'patch_supported' => true,
                'replacement_fields' => [],
                'side_effects' => 'Persists validated sender identities, branding, and stream policy for future email sends. It does not create Workspace aliases/send-as identities, DNS records, or mail-provider credentials; protected host configuration remains authoritative.',
                'idempotency' => 'State-idempotent: applying the same merge patch produces the same effective state, but it is not a send operation.',
                'concurrency' => 'Read current settings and send their revision as optional expected_revision control with a partial update. A stale or competing write returns 409: reread and review before retrying. Without expected_revision, only changes during request execution are guarded.',
                'live_change' => 'Takes effect for future sends immediately; it does not rewrite already-submitted messages.',
                'targeting' => 'Global network email configuration; administrator only.',
                'strict_fields' => 'Settings content is schema_version, brand, identities, and streams; expected_revision is optional request control. Omitted fields retain their values; null is invalid. Clear optional text with an empty string. Prefer a narrow patch, never submit locks or revision as content, and do not disable mandatory streams.',
                'response_contract' => 'Returns saved=true plus the effective public settings and redacted diagnostics. Locks and revision are read-only metadata; expected_revision is not persisted.',
            ],
        ] );
        register_rest_route( 'iarf/v1', '/admin/email/status', [
            'methods' => 'GET',
            'callback' => [ __CLASS__, 'get_status' ],
            'permission_callback' => [ __CLASS__, 'can_manage' ],
            'iarf_mcp' => [
                'summary' => 'Read outbound email transport, identity, schema, reply, suppression, delivery, and notification-catalogue status.',
                'semantics' => 'read',
                'side_effects' => 'none',
                'idempotency' => 'Read-only; repeated reads do not change email state.',
                'concurrency' => 'Configuration reflects current effective state; delivery/provider observations are bounded to the latest 24 hours. Read settings before acting on a diagnostic.',
                'live_change' => 'none',
                'targeting' => 'Global network email health; administrator only.',
                'strict_fields' => 'Read-only. Provider-event ingestion, replay, acknowledgement, and mutation are intentionally unavailable through this route.',
                'response_contract' => 'Returns configured sender identities, content-free aggregate delivery/provider observations, and a safe notification-catalogue projection with version, validation, and counts. It never returns recipient addresses, message IDs, provider event IDs, subjects, bodies, raw headers, source hashes, or tokens.',
            ],
        ] );
        register_rest_route( 'iarf/v1', '/admin/email/suppressions', [
            'methods' => 'GET',
            'callback' => [ __CLASS__, 'get_suppressions' ],
            'permission_callback' => [ __CLASS__, 'can_manage' ],
            'iarf_mcp' => [
                'summary' => 'Read aggregate email suppression readiness and counts.',
                'semantics' => 'read',
                'side_effects' => 'none',
                'idempotency' => 'Read-only; repeated reads do not change suppression state.',
                'concurrency' => 'Aggregate snapshot only; individual suppression records are intentionally unavailable through MCP.',
                'live_change' => 'none',
                'targeting' => 'Global suppression readiness; administrator only.',
                'strict_fields' => 'Read-only aggregate output. Recipient-level suppression records and mutations are intentionally unavailable through MCP.',
                'response_contract' => 'Returns aggregate readiness/counts only. Never returns recipient hashes, suppression rows, unsubscribe tokens, message IDs, or provider IDs.',
            ],
        ] );
        register_rest_route( 'iarf/v1', '/admin/email/test', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'send_test' ],
            'permission_callback' => [ __CLASS__, 'can_manage' ],
            'args' => [
                'stream' => [
                    'type' => 'string',
                    'description' => 'Configured stream to exercise. The message is always addressed to the authenticated administrator account email.',
                    'enum' => IARF_Email_Stream_Registry::keys(),
                    'default' => 'account',
                    'maxLength' => 64,
                    'pattern' => '^[a-z0-9_-]+$',
                    'required' => false,
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'Send one bounded outbound email transport test to the authenticated administrator.',
                'semantics' => 'send_test',
                'patch_supported' => false,
                'side_effects' => 'Sends one real test message through the configured transport and records a redacted outcome.',
                'idempotency' => 'Non-idempotent: every successful call attempts one real message and may produce another email. Never retry automatically.',
                'concurrency' => 'Rate limited to 3 calls per authenticated administrator per hour; do not retry blindly.',
                'live_change' => 'The test message is a live outbound send; transport acceptance is not inbox delivery.',
                'targeting' => 'The recipient is always the authenticated administrator account email. Callers cannot supply a recipient.',
                'strict_fields' => 'The only accepted input is an optional registered stream key. Recipient, subject, body, headers, and provider controls are not accepted.',
                'response_contract' => 'Returns a redacted transport outcome and late header-conformance status only; no recipient address, message content, token, provider ID, or raw headers.',
            ],
        ] );
    }

    /**
     * Expose the complete settings contract to native REST/MCP discovery.
     * Service validation remains authoritative; these schemas describe the
     * accepted public shape and deliberately omit the diagnostic-only locks.
     */
    private static function settings_route_args( $patch = false ) {
        $required = ! $patch;
        $optional_email = [
            'type' => 'string',
            'maxLength' => 254,
            'anyOf' => [
                [ 'type' => 'string', 'maxLength' => 0 ],
                [ 'type' => 'string', 'format' => 'email', 'maxLength' => 254 ],
            ],
        ];
        $brand = [
            'type' => 'object',
            'description' => 'Public sender branding used by email templates.',
            'properties' => [
                'organisation_name' => [ 'type' => 'string', 'description' => 'Visible organisation/network name.', 'maxLength' => 160, 'required' => $required ],
                'legal_name' => [ 'type' => 'string', 'description' => 'Legal organisation name.', 'maxLength' => 200, 'required' => $required ],
                'postal_address' => [ 'type' => 'string', 'description' => 'Postal address included where required by the sending policy.', 'maxLength' => 1000, 'required' => $required ],
                'logo_url' => [ 'type' => 'string', 'description' => 'Absolute HTTP(S) logo URL, or an empty string to clear it.', 'format' => 'uri', 'maxLength' => 2048, 'required' => $required ],
                'support_email' => array_merge( $optional_email, [ 'description' => 'Support mailbox shown in email templates, or an empty string to clear it.', 'required' => $required ] ),
                'preference_center_url' => [ 'type' => 'string', 'description' => 'Absolute HTTP(S) subscription-preference URL, or an empty string to use the application default.', 'format' => 'uri', 'maxLength' => 2048, 'required' => $required ],
            ],
            'additionalProperties' => false,
        ];
        $identity = [
            'type' => 'object',
            'description' => 'Visible sender identity. Provider credentials are not part of this object.',
            'properties' => [
                'from_name' => [ 'type' => 'string', 'description' => 'Display name used in the From header.', 'maxLength' => 160, 'required' => $required ],
                'from_address' => [ 'type' => 'string', 'description' => 'Mailbox used in the From header; domain policy is validated server-side.', 'format' => 'email', 'maxLength' => 254, 'required' => $required ],
                'fixed_reply_to' => array_merge( $optional_email, [ 'description' => 'Optional fixed Reply-To mailbox, or an empty string to clear it.', 'required' => $required ] ),
                'list_id' => [ 'type' => 'string', 'description' => 'Optional RFC 2919 List-ID domain-style value, or an empty string to clear it.', 'maxLength' => 255, 'required' => $required ],
            ],
            'additionalProperties' => false,
        ];
        $identities = [
            'type' => 'object',
            'description' => 'The four stable visible identities used by email streams.',
            'properties' => [],
            'additionalProperties' => false,
        ];
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $key ) {
            $identities['properties'][ $key ] = array_merge( $identity, [ 'required' => $required ] );
        }

        $streams = [
            'type' => 'object',
            'description' => 'Per-stream policy. Every registered stream is described; stream identity and enabled values are validated server-side.',
            'properties' => [],
            'additionalProperties' => false,
        ];
        foreach ( IARF_Email_Stream_Registry::all() as $key => $policy ) {
            $streams['properties'][ $key ] = [
                'type' => 'object',
                'description' => ( ! empty( $policy['optional'] ) ? 'Optional' : 'Mandatory' ) . ' email stream policy.',
                'properties' => [
                    'identity' => [ 'type' => 'string', 'description' => 'Visible identity key used by this stream.', 'enum' => [ 'account', 'notifications', 'updates', 'newsletter' ], 'required' => $required ],
                    'transport' => [ 'type' => 'string', 'description' => 'Transport boundary for this stream.', 'enum' => [ 'wp_mail' ], 'required' => $required ],
                    'enabled' => [ 'type' => 'boolean', 'description' => ! empty( $policy['optional'] ) ? 'Whether this optional stream may send.' : 'Mandatory streams cannot be disabled.', 'required' => $required ],
                ],
                'additionalProperties' => false,
                'required' => $required,
            ];
        }

        return [
            'expected_revision' => [
                'type' => 'string',
                'description' => 'Optional 64-character settings revision from a previous read. When supplied, the write is rejected if the settings changed since that snapshot.',
                'pattern' => '^[a-f0-9]{64}$',
                'required' => false,
            ],
            'schema_version' => [
                'type' => 'integer',
                'description' => 'Email settings schema version.',
                'enum' => [ 1 ],
                'required' => $required,
            ],
            'brand' => array_merge( $brand, [ 'required' => $required ] ),
            'identities' => array_merge( $identities, [ 'required' => $required ] ),
            'streams' => array_merge( $streams, [ 'required' => $required ] ),
        ];
    }

    public static function can_manage() {
        return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
    }

    public static function get_settings() {
        $snapshot = ( new IARF_Email_Settings_Store() )->read();
        if ( empty( $snapshot['ok'] ) ) {
            return self::error( 'email_settings_unavailable', 'Email settings are temporarily unavailable.', 503 );
        }
        $response = [
            'settings' => IARF_Email_Settings_Service::public_settings( $snapshot ),
            'diagnostics' => self::diagnostics( $snapshot['settings'] ),
        ];
        return self::response( $response );
    }

    public static function get_status() {
        return self::response( self::diagnostics() );
    }

    public static function get_suppressions() {
        return self::response( [ 'readiness' => self::suppression_summary() ] );
    }

    public static function update_settings( $request ) {
        $payload = is_object( $request ) && method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : [];
        $is_patch = is_object( $request ) && method_exists( $request, 'get_method' ) && 'PATCH' === strtoupper( (string) $request->get_method() );
        if ( ! is_array( $payload ) || empty( $payload ) ) {
            $message = $is_patch ? 'Email settings patch must be a non-empty object.' : 'Email settings must be a complete object.';
            return self::error( 'email_settings_invalid', $message, 400, [ 'fields' => [ 'settings' => $message ] ] );
        }
        $has_expected_revision = array_key_exists( 'expected_revision', $payload );
        $expected_revision = $has_expected_revision ? $payload['expected_revision'] : null;
        unset( $payload['expected_revision'] );
        if ( $has_expected_revision && ( ! is_string( $expected_revision ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $expected_revision ) ) ) {
            $message = 'Expected revision must be a 64-character lowercase hexadecimal token.';
            self::audit( 'email_settings_updated', 'rejected', 'invalid_revision', 'email_settings' );
            return self::error( 'email_settings_invalid', $message, 400, [ 'fields' => [ 'expected_revision' => $message ] ] );
        }
        if ( $is_patch && empty( $payload ) ) {
            $message = 'Email settings patch must include settings content.';
            return self::error( 'email_settings_invalid', $message, 400, [ 'fields' => [ 'settings' => $message ] ] );
        }

        $snapshot = ( new IARF_Email_Settings_Store() )->read();
        if ( empty( $snapshot['ok'] ) ) {
            self::audit( 'email_settings_updated', 'failed', 'storage_unavailable', 'email_settings' );
            return self::error( 'email_settings_unavailable', 'Email settings are temporarily unavailable.', 503 );
        }
        $before = IARF_Email_Settings_Service::effective_settings( $snapshot['settings'] );
        if ( $is_patch ) {
            $base = IARF_Email_Settings_Service::public_settings( $snapshot );
            unset( $base['locks'], $base['revision'] );
            $payload = self::merge_patch( $base, $payload );
        }
        $saved = IARF_Email_Settings_Service::save( $payload, $snapshot, $expected_revision );
        if ( empty( $saved['ok'] ) ) {
            $status = (int) ( $saved['status'] ?? 400 );
            if ( 409 === $status ) {
                self::audit( 'email_settings_updated', 'conflict', 'stale_revision', 'email_settings' );
                return self::error( 'email_settings_conflict', 'Email settings changed after they were read. Read the current settings and submit again.', 409, [ 'fields' => $saved['errors'] ?? [] ] );
            }
            if ( 503 === $status ) {
                self::audit( 'email_settings_updated', 'failed', 'storage_unavailable', 'email_settings' );
                return self::error( 'email_settings_unavailable', 'Email settings could not be saved because storage is unavailable.', 503, [ 'fields' => $saved['errors'] ?? [] ] );
            }
            self::audit( 'email_settings_updated', 'rejected', 'validation', 'email_settings' );
            return self::error( 'email_settings_invalid', 'Email settings were not saved. Correct the highlighted fields.', 400, [ 'fields' => $saved['errors'] ?? [] ] );
        }
        $after = $saved['effective'];
        $changed = self::changed_paths( $before, $after );
        if ( empty( $changed ) ) self::audit( 'email_settings_updated', 'unchanged', 'no_changes', 'email_settings' );
        else foreach ( $changed as $path ) self::audit( 'email_settings_updated', 'updated', 'changed', $path );
        return self::response( [ 'settings' => $saved['settings'], 'diagnostics' => self::diagnostics( $saved['snapshot']['settings'] ), 'saved' => true ] );
    }

    public static function send_test( $request ) {
        $stream = is_object( $request ) && method_exists( $request, 'get_param' ) ? sanitize_key( (string) $request->get_param( 'stream' ) ) : 'account';
        if ( '' === $stream ) $stream = 'account';
        $limited = function_exists( 'iarf_rate_limit_current_user' ) ? iarf_rate_limit_current_user( 'email_admin_test', 3, defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600 ) : false;
        if ( self::is_error( $limited ) ) {
            self::audit( 'email_test_attempt', 'rejected', 'rate_limited', 'email_test' );
            return $limited;
        }
        if ( ! IARF_Email_Stream_Registry::has( $stream ) ) {
            self::audit( 'email_test_attempt', 'rejected', 'invalid_stream', 'email_test' );
            return self::error( 'email_test_invalid_stream', 'Choose a valid email stream.', 400 );
        }

        $user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
        $email = $user && ! empty( $user->user_email ) ? IARF_Email_Suppression_Repository::normalize_email( $user->user_email ) : '';
        if ( '' === $email ) {
            self::audit( 'email_test_attempt', 'rejected', 'recipient_invalid', 'email_test' );
            return self::error( 'email_test_recipient_invalid', 'The current administrator has no valid account email address.', 400 );
        }

        $message = new IARF_Outbound_Email( [
            'stream' => $stream,
            'to' => $email,
            'subject' => 'Email transport test',
            'html' => '<p>This is a transport test from the configured network email system.</p><p>Acceptance by the mail transport does not guarantee inbox delivery.</p>',
            'recipient_user_id' => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
            'metadata' => [ 'admin_test' => true ],
        ] );
        $result = IARF_Email_Delivery_Service::instance()->deliver( $message );
        $status = $result instanceof IARF_Email_Transport_Result
            ? ( $result->is_skipped() ? 'skipped' : ( $result->is_success() ? 'accepted' : 'failed' ) )
            : 'failed';
        $code = $result instanceof IARF_Email_Transport_Result ? self::safe_code( $result->code() ) : 'transport_invalid_result';
        $metadata = $result instanceof IARF_Email_Transport_Result ? $result->metadata() : [];
        $identity_conformance = self::sanitize_conformance( $metadata['header_conformance'] ?? null );
        if ( null === $identity_conformance ) {
            $identity_conformance = [
                'status' => 'not_checked',
                'checked' => false,
                'redacted' => true,
                'mismatches' => [],
            ];
        }
        $outcome = [
            'status' => $status,
            'code' => $code,
            'stream' => $stream,
            // These are intentionally separate: wp_mail acceptance is only
            // submission acknowledgement, while conformance is a late
            // PHPMailer identity/header observation.
            'wp_mail_accepted' => 'accepted' === $status,
            'identity_conformance' => $identity_conformance,
            'at' => gmdate( 'c' ),
        ];
        self::record_last_test( $outcome );
        self::audit( 'email_test_attempt', $status, $code, 'email_test.' . $stream );
        if ( 'failed' === $status ) return self::error( 'email_test_failed', 'The test message was not accepted by the configured transport.', 502, [ 'outcome' => $outcome ] );
        if ( 'skipped' === $status ) return self::error( 'email_test_skipped', 'The test message was skipped by the email suppression policy.', 409, [ 'outcome' => $outcome ] );
        $message = 'The message was accepted by the configured transport; inbox delivery is not guaranteed.';
        if ( 'mismatch' === $identity_conformance['status'] ) $message .= ' Final sender identity/header conformance reported a mismatch.';
        elseif ( 'unavailable' === $identity_conformance['status'] ) $message .= ' Final sender identity/header conformance could not be observed.';
        return self::response( [ 'success' => true, 'outcome' => $outcome, 'message' => $message ] );
    }

    public static function diagnostics( $stored_settings = null ) {
        $has_stored_settings = func_num_args() > 0;
        $settings = $has_stored_settings
            ? IARF_Email_Settings_Service::effective_settings( $stored_settings )
            : IARF_Email_Settings_Service::effective_settings();
        $identities = [];
        $identity_errors = [];
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $key ) {
            $identity = $has_stored_settings
                ? IARF_Email_Identity_Resolver::resolve( 'activity', [ 'identity_key' => $key ], $stored_settings )
                : IARF_Email_Identity_Resolver::resolve( 'activity', [ 'identity_key' => $key ] );
            if ( $identity instanceof IARF_Email_Identity ) $identities[ $key ] = $identity->to_array();
            $errors = IARF_Email_Identity_Resolver::errors();
            if ( ! empty( $errors ) ) $identity_errors[ $key ] = $errors;
        }
        $settings_errors = IARF_Email_Settings_Service::validate( $settings );
        if ( ! empty( $settings_errors ) ) $identity_errors['settings'] = $settings_errors;
        $stream_identities = [];
        foreach ( IARF_Email_Stream_Registry::all() as $key => $stream ) {
            $mapped_identity = sanitize_key( (string) ( $settings['streams'][ $key ]['identity'] ?? $stream['identity'] ) );
            if ( ! IARF_Email_Identity_Resolver::known_identity( $mapped_identity ) ) {
                $identity_errors[ 'streams.' . $key ] = [ 'identity' => 'Unknown identity mapping.' ];
                $mapped_identity = (string) $stream['identity'];
            }
            $stream_identities[ $key ] = $mapped_identity;
        }
        $stream_effective_identities = [];
        foreach ( $stream_identities as $stream => $identity_key ) {
            $stream_effective_identities[ $stream ] = [
                'identity' => $identity_key,
                'values' => $identities[ $identity_key ] ?? null,
            ];
        }
        $home_host = self::home_host();
        $from_domains = [];
        foreach ( $identities as $identity ) {
            $parts = explode( '@', (string) ( $identity['from_address'] ?? '' ) );
            if ( isset( $parts[1] ) ) $from_domains[] = strtolower( $parts[1] );
        }
        $warnings = [];
        $critical = [];
        $allowed_domains = IARF_Email_Identity_Resolver::allowed_domains();
        $suppression_ready = class_exists( 'IARF_Email_Schema' ) && IARF_Email_Schema::is_ready();
        $suppression_available = class_exists( 'IARF_Email_Suppression_Repository' ) && ( new IARF_Email_Suppression_Repository() )->is_available();
        $token_available = class_exists( 'IARF_Email_Unsubscribe_Token_Store' ) && ( new IARF_Email_Unsubscribe_Token_Store() )->is_available();
        if ( empty( $allowed_domains ) ) $warnings[] = 'No protected From-domain allowlist is configured.';
        if ( '' === $home_host ) $warnings[] = 'The site home URL has no safe domain for email alignment.';
        elseif ( ! empty( $from_domains ) && ! in_array( $home_host, array_unique( $from_domains ), true ) ) $warnings[] = 'The effective From domains do not align with the site home domain; verify SPF, DKIM, DMARC, and provider policy.';
        if ( ! $suppression_ready ) $critical[] = 'Email suppression schema is not ready; optional mail will fail closed.';
        elseif ( ! $suppression_available || ! $token_available ) $critical[] = 'Email suppression storage is unavailable; optional mail will fail closed.';
        if ( ! function_exists( 'wp_mail' ) ) $critical[] = 'The built-in wp_mail boundary is unavailable.';
        if ( ! empty( $identity_errors ) ) $critical[] = 'One or more effective email identities are invalid.';

        $reply_warnings = [];
        if ( ! defined( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN' ) && class_exists( 'IARF_Email_Reply_Address' ) ) {
            $reply_warnings[] = 'Reply-by-email issuance is not explicitly configured for this deployment; post-by-reply remains optional until a current domain is supplied.';
        }

        $last = function_exists( 'get_option' ) ? get_option( self::LAST_TEST_OPTION, [] ) : [];
        if ( ! is_array( $last ) ) $last = [];
        $sanitized_last = self::sanitize_last_test( $last );
        // Migrate the pre-correction option shape on read so a legacy
        // recipient hash is not retained after diagnostics are viewed.
        if ( isset( $last['recipient_hash'] ) && function_exists( 'update_option' ) ) update_option( self::LAST_TEST_OPTION, $sanitized_last, false );
        $last = $sanitized_last;
        return [
            // Alignment and reply hardening are actionable warnings, but do
            // not make basic transport/policy health false by themselves.
            'healthy' => empty( $critical ),
            'identities' => $identities,
            'identity_errors' => $identity_errors,
            'streams' => $stream_identities,
            'stream_effective_identities' => $stream_effective_identities,
            'allowed_from_domains' => $allowed_domains,
            'transport' => [
                'active' => function_exists( 'wp_mail' ) ? 'wp_mail' : '',
                'wp_mail_available' => function_exists( 'wp_mail' ),
                'wp_mail_smtp_detected' => self::wp_mail_smtp_detected(),
                'provider_credentials_managed_externally' => true,
            ],
            'schema' => [
                'suppression_ready' => $suppression_ready,
                'suppression_repository_available' => $suppression_available,
                'unsubscribe_token_store_available' => $token_available,
                'unsubscribe_enabled' => class_exists( 'IARF_Email_Subscription_Service' ) && IARF_Email_Subscription_Service::enabled(),
            ],
            'reply' => [
                'current_domain' => class_exists( 'IARF_Email_Reply_Address' ) ? IARF_Email_Reply_Address::current_domain() : '',
                'accepted_domains' => class_exists( 'IARF_Email_Reply_Address' ) ? IARF_Email_Reply_Address::accepted_domains() : [],
                'issuance_configured' => defined( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN' ) && '' !== (string) IARF_Email_Reply_Address::current_domain(),
                'warnings' => $reply_warnings,
            ],
            'alignment_warnings' => $warnings,
            'critical_errors' => $critical,
            'suppression_summary' => self::suppression_summary(),
            'delivery_observability' => self::delivery_observability_summary(),
            'notification_catalogue' => self::notification_catalogue_summary(),
            'last_test' => self::public_last_test( $last ),
        ];
    }

    /**
     * Return only the static, content-free notification catalogue projection.
     * A missing or invalid catalogue is a bounded diagnostic state, not a
     * reason for the admin status endpoint to fail.
     */
    private static function notification_catalogue_summary() {
        $summary = [
            'available' => false,
            'state' => 'unavailable',
            'version' => '',
            'schema_version' => 0,
            'validation' => [
                'ready' => false,
                'valid' => false,
                'error_count' => 0,
            ],
            'counts' => [
                'events' => 0,
                'mandatory' => 0,
                'optional' => 0,
                'by_stream' => [],
                'by_channel' => [],
                'by_classification' => [],
            ],
            'projection' => [],
            'reason' => 'class_unavailable',
        ];
        if ( ! class_exists( 'IARF_Notification_Catalogue' ) ) return $summary;

        try {
            if ( ! is_callable( [ 'IARF_Notification_Catalogue', 'version' ] )
                || ! is_callable( [ 'IARF_Notification_Catalogue', 'schema_version' ] )
                || ! is_callable( [ 'IARF_Notification_Catalogue', 'validate' ] )
                || ! is_callable( [ 'IARF_Notification_Catalogue', 'admin_projection' ] ) ) return $summary;

            $version = IARF_Notification_Catalogue::version();
            $schema_version = IARF_Notification_Catalogue::schema_version();
            $errors = IARF_Notification_Catalogue::validate();
            $projection = IARF_Notification_Catalogue::admin_projection();
        } catch ( Throwable $error ) {
            $summary['reason'] = 'catalogue_error';
            return $summary;
        }

        if ( ! is_string( $version ) || ! preg_match( '/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version )
            || ! is_int( $schema_version ) || $schema_version < 1
            || ! is_array( $errors ) || ! is_array( $projection ) ) {
            $summary['reason'] = 'catalogue_invalid';
            return $summary;
        }

        $summary['available'] = true;
        $summary['version'] = $version;
        $summary['schema_version'] = min( 1000, $schema_version );
        $summary['validation'] = [
            'ready' => true,
            'valid' => empty( $errors ),
            'error_count' => min( 1000, self::nested_count( $errors ) ),
        ];
        if ( ! empty( $errors ) ) {
            $summary['state'] = 'invalid';
            $summary['reason'] = 'catalogue_validation_failed';
            return $summary;
        }

        $safe_projection = self::safe_catalogue_projection( $projection );
        if ( count( $safe_projection ) !== count( $projection ) ) {
            $summary['state'] = 'invalid';
            $summary['validation']['valid'] = false;
            $summary['validation']['error_count'] = 1;
            $summary['reason'] = 'projection_invalid';
            return $summary;
        }
        $summary['state'] = 'ready';
        $summary['reason'] = 'ok';
        $summary['projection'] = $safe_projection;
        $summary['counts'] = self::catalogue_counts( $safe_projection );
        return $summary;
    }

    private static function safe_catalogue_projection( $projection ) {
        $safe = [];
        foreach ( $projection as $key => $descriptor ) {
            if ( ! is_string( $key ) || ! preg_match( '/\A[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*\.v[1-9][0-9]*\z/', $key ) || ! is_array( $descriptor ) ) continue;
            $required_strings = [ 'event', 'producer', 'audience', 'preference_source', 'management_url', 'unsubscribe_behavior', 'owner', 'telemetry', 'retry' ];
            $item = [];
            foreach ( $required_strings as $field ) {
                if ( ! isset( $descriptor[ $field ] ) || ! self::safe_catalogue_text( $descriptor[ $field ] ) ) continue 2;
                $item[ $field ] = (string) $descriptor[ $field ];
            }
            if ( $item['event'] !== $key || ! isset( $descriptor['channels'] ) || ! is_array( $descriptor['channels'] ) ) continue;
            $channels = [];
            foreach ( $descriptor['channels'] as $channel ) {
                if ( ! is_string( $channel ) || ! in_array( $channel, [ 'email', 'push', 'in_app', 'external' ], true ) ) continue 2;
                $channels[] = $channel;
            }
            if ( array_keys( $channels ) !== array_keys( array_unique( $channels ) ) ) continue;
            if ( ! array_key_exists( 'mandatory', $descriptor ) || ! is_bool( $descriptor['mandatory'] ) ) continue;
            $item['channels'] = $channels;
            $item['mandatory'] = $descriptor['mandatory'];
            foreach ( [ 'stream', 'external', 'in_app_only', 'none' ] as $classification ) {
                if ( array_key_exists( $classification, $descriptor ) ) {
                    if ( 'stream' === $classification ) {
                        if ( null === $descriptor[ $classification ] || '' === $descriptor[ $classification ] ) continue;
                        if ( ! is_string( $descriptor[ $classification ] ) || ! preg_match( '/\A[a-z0-9_-]{1,64}\z/', $descriptor[ $classification ] ) ) continue 2;
                        $item[ $classification ] = $descriptor[ $classification ];
                    } elseif ( false === $descriptor[ $classification ] || null === $descriptor[ $classification ] ) {
                        continue;
                    } elseif ( true === $descriptor[ $classification ] ) {
                        $item[ $classification ] = true;
                    } else continue 2;
                }
            }
            $safe[ $key ] = $item;
        }
        return $safe;
    }

    private static function safe_catalogue_text( $value ) {
        return is_string( $value ) && '' !== trim( $value ) && strlen( $value ) <= 500
            && false === strpos( $value, "\0" ) && ! preg_match( '/[\r\n]/', $value )
            && ! preg_match( '/(?:password|secret|private[_ -]?key|access[_ -]?token)\s*[:=]/i', $value );
    }

    private static function catalogue_counts( $projection ) {
        $counts = [
            'events' => count( $projection ),
            'mandatory' => 0,
            'optional' => 0,
            'by_stream' => [],
            'by_channel' => [],
            'by_classification' => [],
        ];
        foreach ( $projection as $descriptor ) {
            if ( ! empty( $descriptor['mandatory'] ) ) $counts['mandatory']++;
            else $counts['optional']++;
            foreach ( (array) $descriptor['channels'] as $channel ) $counts['by_channel'][ $channel ] = ( $counts['by_channel'][ $channel ] ?? 0 ) + 1;
            $classification = isset( $descriptor['stream'] ) ? 'stream' : ( ! empty( $descriptor['external'] ) ? 'external' : ( ! empty( $descriptor['in_app_only'] ) ? 'in_app_only' : 'none' ) );
            $counts['by_classification'][ $classification ] = ( $counts['by_classification'][ $classification ] ?? 0 ) + 1;
            if ( isset( $descriptor['stream'] ) ) $counts['by_stream'][ $descriptor['stream'] ] = ( $counts['by_stream'][ $descriptor['stream'] ] ?? 0 ) + 1;
        }
        ksort( $counts['by_stream'] );
        ksort( $counts['by_channel'] );
        ksort( $counts['by_classification'] );
        return $counts;
    }

    private static function nested_count( $value ) {
        if ( ! is_array( $value ) ) return 1;
        $count = 0;
        foreach ( $value as $item ) $count += is_array( $item ) ? self::nested_count( $item ) : 1;
        return max( 1, $count );
    }

    /**
     * Return bounded, content-free delivery/provider aggregates only.
     * Observability is optional and must never make the status endpoint fail.
     */
    private static function delivery_observability_summary() {
        $window = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
        $summary = [
            'available' => false,
            'content_free' => true,
            'window_seconds' => $window,
            'generated_at' => gmdate( 'c' ),
            'counts' => [],
            'recent_failures' => [],
            'reason' => 'unavailable',
        ];
        if ( ! class_exists( 'IARF_Email_Event_Recorder' ) ) return $summary;

        try {
            $snapshot = IARF_Email_Event_Recorder::instance()->snapshot( $window );
        } catch ( Throwable $error ) {
            return $summary;
        }
        if ( ! is_array( $snapshot ) ) return $summary;

        $summary['available'] = true;
        $summary['reason'] = 'ok';
        if ( isset( $snapshot['generated_at'] ) ) {
            $generated = is_numeric( $snapshot['generated_at'] )
                ? (int) $snapshot['generated_at']
                : strtotime( (string) $snapshot['generated_at'] );
            if ( $generated > 0 ) $summary['generated_at'] = gmdate( 'c', $generated );
        }

        $known_streams = array_merge(
            class_exists( 'IARF_Email_Stream_Registry' ) ? IARF_Email_Stream_Registry::keys() : [],
            [ 'provider', 'unknown' ]
        );
        foreach ( (array) ( $snapshot['counts'] ?? [] ) as $stream => $outcomes ) {
            $stream = sanitize_key( (string) $stream );
            if ( ! in_array( $stream, $known_streams, true ) ) continue;
            foreach ( (array) $outcomes as $outcome => $count ) {
                $outcome = sanitize_key( (string) $outcome );
                $known_outcomes = class_exists( 'IARF_Email_Event_Recorder' )
                    ? IARF_Email_Event_Recorder::OUTCOMES
                    : [ 'submitted', 'failed', 'suppressed', 'delivered', 'deferred', 'bounced', 'complained' ];
                if ( ! in_array( $outcome, $known_outcomes, true ) ) continue;
                $summary['counts'][ $stream ][ $outcome ] = min( 1000000, max( 0, (int) $count ) );
            }
        }

        // Failure codes may be provider-specific and must not become an
        // accidental identifier channel. Keep only the bounded category.
        $categories = [ 'none', 'normalization', 'policy', 'suppression', 'transport', 'provider', 'configuration', 'unknown' ];
        foreach ( (array) ( $snapshot['recent_failures'] ?? [] ) as $failure => $count ) {
            $category = sanitize_key( (string) $failure );
            if ( false !== strpos( $category, ':' ) ) $category = substr( $category, 0, strpos( $category, ':' ) );
            else foreach ( $categories as $candidate ) {
                // The recorder's key sanitizer may remove the separator;
                // recognize the bounded category prefix without retaining
                // the provider-specific failure code.
                if ( 0 === strpos( $category, $candidate ) ) { $category = $candidate; break; }
            }
            if ( ! in_array( $category, $categories, true ) ) continue;
            $summary['recent_failures'][ $category ] = ( $summary['recent_failures'][ $category ] ?? 0 ) + min( 1000000, max( 0, (int) $count ) );
        }
        arsort( $summary['recent_failures'] );
        return $summary;
    }

    private static function public_last_test( $last ) {
        $last = self::sanitize_last_test( $last );
        if ( empty( $last ) ) return null;
        return [
            'status' => self::safe_code( $last['status'] ?? '' ),
            'code' => self::safe_code( $last['code'] ?? '' ),
            'stream' => sanitize_key( (string) ( $last['stream'] ?? '' ) ),
            'wp_mail_accepted' => ! empty( $last['wp_mail_accepted'] ),
            'identity_conformance' => self::sanitize_conformance( $last['identity_conformance'] ?? null ),
            'at' => preg_match( '/\A\d{4}-\d{2}-\d{2}T/', (string) ( $last['at'] ?? '' ) ) ? (string) $last['at'] : '',
        ];
    }

    private static function sanitize_last_test( $last ) {
        if ( ! is_array( $last ) ) return [];
        $clean = [
            'status' => self::safe_code( $last['status'] ?? '' ),
            'code' => self::safe_code( $last['code'] ?? '' ),
            'stream' => sanitize_key( (string) ( $last['stream'] ?? '' ) ),
            'wp_mail_accepted' => ! empty( $last['wp_mail_accepted'] ),
            'at' => preg_match( '/\A\d{4}-\d{2}-\d{2}T/', (string) ( $last['at'] ?? '' ) ) ? (string) $last['at'] : '',
        ];
        $conformance = self::sanitize_conformance( $last['identity_conformance'] ?? null );
        if ( null !== $conformance ) $clean['identity_conformance'] = $conformance;
        return array_filter( $clean, static function( $value ) { return '' !== $value; } );
    }

    private static function record_last_test( $outcome ) {
        if ( function_exists( 'update_option' ) ) update_option( self::LAST_TEST_OPTION, self::sanitize_last_test( $outcome ), false );
    }

    private static function safe_code( $code ) {
        $code = strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $code ) );
        return substr( $code, 0, 64 );
    }

    /** Keep only redacted, bounded final-header diagnostics in REST/options. */
    private static function sanitize_conformance( $value ) {
        if ( ! is_array( $value ) ) return null;
        $statuses = [ 'pass', 'mismatch', 'unavailable', 'not_checked' ];
        $status = in_array( (string) ( $value['status'] ?? '' ), $statuses, true ) ? (string) $value['status'] : 'not_checked';
        $fields = [ 'from', 'reply_to', 'list_id', 'list_unsubscribe', 'list_unsubscribe_post' ];
        $mismatches = [];
        foreach ( (array) ( $value['mismatches'] ?? [] ) as $field ) {
            if ( in_array( (string) $field, $fields, true ) ) $mismatches[] = (string) $field;
        }
        $out = [
            'status' => $status,
            'checked' => ! empty( $value['checked'] ),
            'redacted' => true,
            'mismatches' => array_values( array_unique( $mismatches ) ),
        ];
        foreach ( [ 'expected', 'actual' ] as $side ) {
            if ( isset( $value[ $side ] ) && is_array( $value[ $side ] ) ) $out[ $side ] = self::sanitize_header_summary( $value[ $side ] );
        }
        $reason = self::safe_code( $value['reason'] ?? '' );
        if ( '' !== $reason ) $out['reason'] = $reason;
        return $out;
    }

    private static function sanitize_header_summary( $summary ) {
        $out = [];
        $out['from'] = self::sanitize_address_summary( $summary['from'] ?? [] );
        $out['reply_to'] = self::sanitize_address_summary( $summary['reply_to'] ?? [] );
        $out['list_id'] = self::sanitize_list_summary( $summary['list_id'] ?? [] );
        $out['list_unsubscribe'] = self::sanitize_unsubscribe_summary( $summary['list_unsubscribe'] ?? [] );
        $out['list_unsubscribe_post'] = self::sanitize_post_summary( $summary['list_unsubscribe_post'] ?? [] );
        return $out;
    }

    private static function sanitize_address_summary( $values ) {
        $out = [];
        foreach ( (array) $values as $value ) {
            if ( ! is_array( $value ) ) continue;
            $out[] = [
                'present' => ! empty( $value['present'] ),
                'name_present' => ! empty( $value['name_present'] ),
                'domain' => self::safe_domain( $value['domain'] ?? '' ),
            ];
        }
        return $out;
    }

    private static function sanitize_list_summary( $values ) {
        $out = [];
        foreach ( (array) $values as $value ) {
            if ( ! is_array( $value ) ) continue;
            $out[] = [ 'present' => ! empty( $value['present'] ), 'domain' => self::safe_domain( $value['domain'] ?? '' ) ];
        }
        return $out;
    }

    private static function sanitize_unsubscribe_summary( $values ) {
        $out = [];
        foreach ( (array) $values as $value ) {
            if ( ! is_array( $value ) ) continue;
            $keys = [];
            foreach ( (array) ( $value['query_keys'] ?? [] ) as $key ) {
                $key = strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $key ) );
                if ( '' !== $key ) $keys[] = substr( $key, 0, 32 );
            }
            $out[] = [
                'present' => ! empty( $value['present'] ),
                'scheme' => self::safe_component( $value['scheme'] ?? '' ),
                'host' => self::safe_domain( $value['host'] ?? '' ),
                'path_present' => ! empty( $value['path_present'] ),
                'query_keys' => array_values( array_unique( $keys ) ),
            ];
        }
        return $out;
    }

    private static function sanitize_post_summary( $values ) {
        $out = [];
        foreach ( (array) $values as $value ) {
            if ( ! is_array( $value ) ) continue;
            $out[] = [ 'present' => ! empty( $value['present'] ), 'one_click' => ! empty( $value['one_click'] ) ];
        }
        return $out;
    }

    private static function safe_domain( $domain ) {
        $domain = strtolower( trim( (string) $domain ) );
        return preg_match( '/\A[a-z0-9.-]{1,253}\z/', $domain ) ? $domain : '';
    }

    private static function safe_component( $value ) {
        return preg_match( '/\A[a-z0-9+.-]{1,16}\z/i', (string) $value ) ? strtolower( (string) $value ) : '';
    }

    private static function home_host() {
        $url = function_exists( 'home_url' ) ? home_url() : '';
        $host = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, PHP_URL_HOST ) : parse_url( $url, PHP_URL_HOST );
        return strtolower( trim( (string) $host ) );
    }

    private static function wp_mail_smtp_detected() {
        return defined( 'WPMS_PLUGIN_VER' ) || class_exists( 'WPMailSMTP\\Core' ) || class_exists( 'WPMailSMTP\\WPMS' );
    }

    private static function is_error( $value ) {
        return function_exists( 'is_wp_error' ) ? is_wp_error( $value ) : ( class_exists( 'WP_Error' ) && $value instanceof WP_Error );
    }

    /** Merge omitted settings from the snapshot; explicit null remains invalid. */
    private static function merge_patch( $base, $patch ) {
        if ( ! is_array( $base ) || ! is_array( $patch ) ) return $patch;
        foreach ( $patch as $key => $value ) {
            if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) ) $base[ $key ] = self::merge_patch( $base[ $key ], $value );
            else $base[ $key ] = $value;
        }
        return $base;
    }

    private static function changed_paths( $before, $after ) {
        $paths = [];
        $brand_keys = [ 'organisation_name', 'legal_name', 'postal_address', 'logo_url', 'support_email', 'preference_center_url' ];
        foreach ( $brand_keys as $field ) {
            if ( (string) ( $before['brand'][ $field ] ?? '' ) !== (string) ( $after['brand'][ $field ] ?? '' ) ) $paths[] = 'brand.' . $field;
        }
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $identity ) {
            foreach ( [ 'from_name', 'from_address', 'fixed_reply_to', 'list_id' ] as $field ) {
                if ( (string) ( $before['identities'][ $identity ][ $field ] ?? '' ) !== (string) ( $after['identities'][ $identity ][ $field ] ?? '' ) ) $paths[] = 'identities.' . $identity . '.' . $field;
            }
        }
        foreach ( IARF_Email_Stream_Registry::keys() as $stream ) {
            foreach ( [ 'identity', 'transport', 'enabled' ] as $field ) {
                $left = $before['streams'][ $stream ][ $field ] ?? null;
                $right = $after['streams'][ $stream ][ $field ] ?? null;
                if ( $left !== $right ) $paths[] = 'streams.' . $stream . '.' . $field;
            }
        }
        return $paths;
    }

    private static function audit( $event, $result, $reason = '', $setting = '' ) {
        if ( ! function_exists( 'iarf_security_audit_event' ) ) return;
        $actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $context = [ 'actor_id' => $actor, 'result' => self::safe_code( $result ) ];
        if ( '' !== $reason ) $context['reason'] = self::safe_code( $reason );
        if ( '' !== $setting ) $context['setting'] = substr( preg_replace( '/[^a-z0-9_.-]/i', '', (string) $setting ), 0, 160 );
        iarf_security_audit_event( $event, $context );
    }

    /**
     * Return aggregate suppression readiness/counts only. No recipient hash,
     * event ID, row, or token data is ever returned by this endpoint.
     */
    private static function suppression_summary() {
        $ready = class_exists( 'IARF_Email_Schema' ) && IARF_Email_Schema::is_ready();
        $summary = [ 'available' => false, 'schema_ready' => $ready, 'reason' => $ready ? 'aggregate_unavailable' : 'schema_not_ready', 'total' => 0, 'by_scope' => [] ];
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if ( ! $ready || ! $wpdb || ! method_exists( $wpdb, 'get_results' ) ) return $summary;
        $table = IARF_Email_Schema::suppression_table( $wpdb );
        $rows = $wpdb->get_results( "SELECT scope, reason, COUNT(*) AS count FROM {$table} WHERE revoked_at IS NULL GROUP BY scope, reason", defined( 'ARRAY_A' ) ? ARRAY_A : null );
        if ( false === $rows || ( isset( $wpdb->last_error ) && '' !== trim( (string) $wpdb->last_error ) ) ) {
            $summary['reason'] = 'database_error';
            return $summary;
        }
        $summary['available'] = true;
        $summary['reason'] = 'ok';
        foreach ( (array) $rows as $row ) {
            $scope = IARF_Email_Suppression_Repository::valid_scope( is_array( $row ) ? ( $row['scope'] ?? '' ) : ( $row->scope ?? '' ) );
            $reason = IARF_Email_Suppression_Repository::valid_reason( is_array( $row ) ? ( $row['reason'] ?? '' ) : ( $row->reason ?? '' ) );
            $count = is_array( $row ) ? (int) ( $row['count'] ?? 0 ) : (int) ( $row->count ?? 0 );
            if ( '' === $scope || '' === $reason || $count < 0 ) continue;
            $summary['total'] += $count;
            $summary['by_scope'][] = [ 'scope' => $scope, 'reason' => $reason, 'count' => $count ];
        }
        return $summary;
    }

    private static function response( $data, $status = 200 ) {
        $response = class_exists( 'WP_REST_Response' ) ? new WP_REST_Response( $data, $status ) : $data;
        if ( is_object( $response ) && method_exists( $response, 'header' ) ) {
            $response->header( 'Cache-Control', 'no-store, private' );
            $response->header( 'X-Robots-Tag', 'noindex, nofollow' );
        }
        return $response;
    }

    private static function error( $code, $message, $status, $data = [] ) {
        if ( class_exists( 'WP_Error' ) ) return new WP_Error( $code, $message, array_merge( [ 'status' => $status ], $data ) );
        return self::response( array_merge( [ 'code' => $code, 'message' => $message ], $data ), $status );
    }
}

if ( function_exists( 'add_action' ) ) add_action( 'rest_api_init', [ 'IARF_Email_Admin_Controller', 'register_routes' ], 20 );
