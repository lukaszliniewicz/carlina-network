<?php
/** Closed native REST and MCP transport for private activity translations. */
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-translation-language-policy.php';
require_once __DIR__ . '/class-translation-source-adapter.php';

final class IARF_Translation_Controller {
    private $service;
    private $runs;
    /** The resource is scoped to an admitted MCP call, never request parameters. */
    private static ?string $mcp_resource = null;

    public function __construct( $service = null, $runs = null ) {
        $this->service = $service;
        $this->runs = $runs;
    }

    public function authorize_admin() {
        return get_current_user_id() > 0 && current_user_can( 'manage_options' )
            ? true : new WP_Error( 'translation_forbidden', 'Administrator authority is required.', [ 'status' => 403 ] );
    }

    public static function schema( string $action ): array {
        $id = [ 'type' => 'integer', 'minimum' => 1 ];
        $hash = [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ];
        $uuid = [ 'type' => 'string', 'pattern' => '^[a-f0-9-]{36}$' ];
        $key = [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'pattern' => '^[\x21-\x7e]+$' ];
        // Language tags stay small here; the registry decides which tags are
        // enabled at runtime for both source kinds.
        $language = [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'pattern' => '^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$' ];
        $source = [ 'activity_id' => $id, 'source_language' => $language + [ 'default' => IARF_Translation_Language_Policy::source_language() ] ];
        $guards = $source + [
            'target_language' => $language,
            'source_hash' => $hash, 'binding_hash' => $hash, 'context_hash' => $hash,
            'expected_working_revision' => [ 'type' => 'integer', 'minimum' => 0 ], 'idempotency_key' => $key,
            'replace_person_version' => [ 'type' => 'boolean' ],
        ];
        $properties = [];
        $required = [];
        switch ( $action ) {
            case 'settings':
                $properties = [ 'install' => [ 'type' => 'boolean', 'enum' => [ true ] ], 'enabled' => [ 'type' => 'boolean' ] ];
                break;
            case 'source': case 'list':
                $properties = $source + [ 'target_language' => $language + [ 'default' => IARF_Translation_Language_Policy::default_target() ] ]; $required = [ 'activity_id' ];
                break;
            case 'save_draft':
                $properties = $guards + [ 'html' => [ 'type' => 'string', 'maxLength' => 262144 ] ];
                $required = array_values( array_diff( array_keys( $properties ), [ 'source_language', 'replace_person_version' ] ) );
                break;
            case 'transition':
                $properties = $guards + [ 'expected_active_revision' => [ 'type' => 'integer', 'minimum' => 0 ], 'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'in_review', 'approved', 'activate', 'unpublish' ] ] ];
                $required = array_values( array_diff( array_keys( $properties ), [ 'source_language', 'replace_person_version' ] ) );
                break;
            case 'start':
                $properties = [
                    'source_kind' => [ 'type' => 'string', 'enum' => [ 'activity', 'cal_event' ], 'default' => 'activity' ],
                    'activity_ids' => [ 'type' => 'array', 'items' => $id, 'minItems' => 1, 'maxItems' => 100, 'uniqueItems' => true ],
                    'event_ids' => [ 'type' => 'array', 'items' => $id, 'minItems' => 1, 'maxItems' => 100, 'uniqueItems' => true ],
                    'source_language' => $language + [ 'default' => IARF_Translation_Language_Policy::source_language() ],
                    'target_language' => $language + [ 'default' => IARF_Translation_Language_Policy::default_target() ],
                    'intent' => [ 'type' => 'string', 'enum' => [ 'draft', 'activate_private' ] ],
                    'pass' => [ 'type' => 'string', 'enum' => [ 'translate', 'check' ] ],
                    'ending' => [ 'type' => 'string', 'enum' => [ 'draft', 'review', 'publish' ] ],
                    'replace_person_version' => [ 'type' => 'boolean' ],
                    'selector' => [ 'type' => 'object' ],
                    'cursor' => [ 'type' => 'string', 'maxLength' => 512 ],
                    'idempotency_key' => $key,
                    'max_units' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 32 ],
                    'claim' => [ 'type' => 'boolean', 'default' => true ],
                    'lease_seconds' => [ 'type' => 'integer', 'minimum' => 60, 'maximum' => 3600 ],
                ];
                $required = [ 'idempotency_key' ];
                break;
            case 'claim': case 'get_batch': case 'renew': case 'release': case 'submit': case 'status': case 'cancel':
                $properties = [ 'run_id' => $uuid ]; $required = [ 'run_id' ];
                if ( ! in_array( $action, [ 'status', 'cancel' ], true ) ) {
                    $properties['idempotency_key'] = $key; $required[] = 'idempotency_key';
                }
                if ( in_array( $action, [ 'get_batch', 'renew', 'release', 'submit' ], true ) ) {
                    $properties['batch_id'] = $uuid;
                    $properties['lease_token'] = $hash;
                    $required = array_merge( $required, [ 'batch_id', 'lease_token' ] );
                }
                if ( 'claim' === $action ) $properties['known_manifest_hash'] = $hash;
                if ( in_array( $action, [ 'claim', 'submit' ], true ) ) $properties['worker'] = [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9 ._:/()+-]{0,79}$' ];
                if ( 'status' === $action ) $properties['detail'] = [ 'type' => 'boolean', 'default' => false ];
                if ( 'submit' === $action ) {
                    // The service validates the result against the frozen manifest.
                    $properties['result'] = [ 'type' => 'object' ];
                    $properties['claim_next'] = [ 'type' => 'boolean' ];
                    $required[] = 'result';
                }
                break;
            case 'overview':
                $properties = [
                    'source_kind' => [ 'type' => 'string', 'enum' => [ 'activity', 'cal_event' ] ],
                    'target_language' => $language,
                    'pass' => [ 'type' => 'string', 'enum' => [ 'translate', 'check' ] ],
                    'states' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'minItems' => 1 ],
                    'kinds' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'activity', 'event' ] ], 'minItems' => 1 ],
                    'since' => [ 'type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' ],
                    'made_by_run' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9-]{1,64}$' ],
                    'within' => [ 'type' => 'string' ],
                    'replace_person_version' => [ 'type' => 'boolean' ],
                ];
                $required = [ 'target_language' ];
                break;
            case 'runs_list':
                $properties = [
                    'page' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ],
                    'all' => [ 'type' => 'boolean' ],
                ];
                $required = [];
                break;
            default: throw new InvalidArgumentException( 'Unknown translation action.' );
        }
        return [ 'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false ];
    }

    public static function validate( string $action, array $args ) {
        $schema = self::schema( $action );
        if ( array_diff( array_keys( $args ), array_keys( $schema['properties'] ) ) !== [] ) {
            return new WP_Error( 'translation_unknown_parameter', 'Unknown translation parameter.', [ 'status' => 400 ] );
        }
        // Native schema validation also checks nested closed objects and required guards.
        return rest_validate_value_from_schema( $args, $schema, 'translation' );
    }

    public function handle( $request ) {
        $allowed = $this->authorize_admin();
        if ( is_wp_error( $allowed ) ) return self::response( $allowed );
        $route = $request->get_route();
        $method = $request->get_method();
        $args = $request->get_params();
        if ( preg_match( '#^/iarf/v1/translations/settings$#', $route ) ) {
            $action = 'settings';
            if ( 'GET' === $method && $args !== [] ) return self::response( new WP_Error( 'translation_unknown_parameter', 'Settings reads accept no parameters.', [ 'status' => 400 ] ) );
        } elseif ( preg_match( '#^/iarf/v1/translations/activity/(\d+)(?:/(draft|transition))?$#', $route, $matches ) ) {
            $action = isset( $matches[2] ) ? ( 'draft' === $matches[2] ? 'save_draft' : 'transition' ) : ( $args['action'] ?? 'source' );
            if ( ! in_array( $action, [ 'source', 'list', 'save_draft', 'transition' ], true ) ) return self::response( new WP_Error( 'translation_invalid_action', 'Unknown translation action.', [ 'status' => 400 ] ) );
            if ( isset( $args['activity_id'] ) && (int) $args['activity_id'] !== (int) $matches[1] ) return self::response( new WP_Error( 'translation_path_conflict', 'Activity identity conflicts with the route.', [ 'status' => 400 ] ) );
            if ( isset( $args['id'] ) && (int) $args['id'] !== (int) $matches[1] ) return self::response( new WP_Error( 'translation_path_conflict', 'Activity identity conflicts with the route.', [ 'status' => 400 ] ) );
            if ( isset( $matches[2] ) && array_key_exists( 'action', $args ) ) return self::response( new WP_Error( 'translation_unknown_parameter', 'Activity writes do not accept an action parameter.', [ 'status' => 400 ] ) );
            unset( $args['id'], $args['action'] ); $args['activity_id'] = (int) $matches[1];
        } elseif ( preg_match( '#^/iarf/v1/translations/runs/overview$#', $route ) ) {
            // Read-only counts; registered before the run-id pattern.
            if ( 'GET' !== $method ) return self::response( new WP_Error( 'translation_unknown_route', 'Unknown translation route.', [ 'status' => 404 ] ) );
            $action = 'overview';
        } elseif ( preg_match( '#^/iarf/v1/translations/runs(?:/([a-f0-9-]{36})(?:/(claim|get_batch|renew|release|submit|cancel))?)?$#', $route, $matches ) ) {
            $action = empty( $matches[1] ) ? ( 'GET' === $method ? 'runs_list' : 'start' ) : ( $matches[2] ?? 'status' );
            if ( ! empty( $matches[1] ) ) {
                if ( isset( $args['run_id'] ) && $args['run_id'] !== $matches[1] ) return self::response( new WP_Error( 'translation_path_conflict', 'Run identity conflicts with the route.', [ 'status' => 400 ] ) );
                $args['run_id'] = $matches[1];
            }
            if ( empty( $matches[2] ) && array_key_exists( 'action', $args ) ) return self::response( new WP_Error( 'translation_unknown_parameter', 'This run route does not accept an action parameter.', [ 'status' => 400 ] ) );
            if ( isset( $args['action'] ) && $args['action'] !== $action ) return self::response( new WP_Error( 'translation_path_conflict', 'Run action conflicts with the route.', [ 'status' => 400 ] ) );
            unset( $args['action'] );
        } else return self::response( new WP_Error( 'translation_unknown_route', 'Unknown translation route.', [ 'status' => 404 ] ) );
        $valid = self::validate( $action, $args );
        if ( is_wp_error( $valid ) ) return self::response( $valid );
        return self::response( $this->execute( $action, $args, get_current_user_id(), self::$mcp_resource ?? 'network-rest' ) );
    }

    private function execute( string $action, array $args, int $actor, string $resource ) {
        if ( 'settings' === $action ) {
            if ( ! empty( $args['install'] ) ) {
                $installed = IARF_Activity_Translation_Schema::install();
                if ( is_wp_error( $installed ) ) return $installed;
                // Both translation stores are installed together.
                $content_installed = IARF_Content_Translation_Schema::install();
                if ( is_wp_error( $content_installed ) ) return $content_installed;
            }
            $status = IARF_Activity_Translation_Schema::status();
            if ( array_key_exists( 'enabled', $args ) ) {
                if ( $args['enabled'] && empty( $status['ready'] ) ) return new WP_Error( 'translation_schema_unavailable', 'Install the translation schema before enabling it.', [ 'status' => 409 ] );
                update_option( 'iarf_activity_translations_enabled', $args['enabled'], false );
                $status = IARF_Activity_Translation_Schema::status();
                if ( (bool) $status['enabled'] !== $args['enabled'] ) return new WP_Error( 'translation_settings_write_failed', 'Translation settings could not be verified.', [ 'status' => 503 ] );
            }
            return $status;
        }
        $status = IARF_Activity_Translation_Schema::status();
        // The run journal lives in the activity store, so every run action
        // needs it ready; only the source kind decides its own feature flag.
        if ( empty( $status['ready'] ) ) return new WP_Error( 'translation_unavailable', 'Activity translations are unavailable.', [ 'status' => 503 ] );
        if ( 'runs_list' === $action ) {
            if ( null === $this->runs ) {
                global $wpdb;
                $this->runs = new IARF_Translation_Run_Service( $wpdb, $this->service );
            }
            return $this->runs->execute( 'list', $args, $actor, $resource );
        }
        $direct = in_array( $action, [ 'source', 'list', 'save_draft', 'transition' ], true );
        if ( $direct ) {
            if ( empty( $status['enabled'] ) ) return new WP_Error( 'translation_unavailable', 'Activity translations are unavailable.', [ 'status' => 503 ] );
            $pair = IARF_Translation_Language_Policy::activity_pair( $args['source_language'] ?? IARF_Translation_Language_Policy::source_language(), $args['target_language'] ?? IARF_Translation_Language_Policy::default_target() );
            if ( is_wp_error( $pair ) ) return $pair;
            if ( null === $this->service ) $this->service = new IARF_Activity_Translation_Service();
            return $this->service->execute( $action, $args, $actor );
        }
        if ( null === $this->runs ) {
            global $wpdb;
            $this->runs = new IARF_Translation_Run_Service( $wpdb, $this->service );
        }
        return $this->runs->execute( $action, $args, $actor, $resource );
    }

    public static function response( $result ) {
        $response = is_wp_error( $result ) ? rest_convert_error_to_response( $result ) : rest_ensure_response( $result );
        if ( is_wp_error( $result ) && isset( $result->get_error_data()['retry_after'] ) ) $response->header( 'Retry-After', (string) $result->get_error_data()['retry_after'] );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        $response->header( 'Vary', 'Authorization, Cookie' );
        return $response;
    }

    /** Re-entrant scoped transport binding; cannot be supplied by any REST caller. */
    public static function with_mcp_resource( string $resource, callable $callback ) {
        if ( '' === $resource || strlen( $resource ) > 191 ) throw new InvalidArgumentException( 'Invalid admitted resource.' );
        $prior = self::$mcp_resource;
        try { self::$mcp_resource = $resource; return $callback(); }
        finally { self::$mcp_resource = $prior; }
    }

    /** The run tool is listed only where an administrator could actually use it. */
    private static function translation_runs_listable(): bool {
        if ( get_current_user_id() < 1 || ! current_user_can( 'manage_options' ) ) return false;
        $activity = class_exists( 'IARF_Activity_Translation_Schema' ) ? IARF_Activity_Translation_Schema::status() : [];
        if ( ! empty( $activity['enabled'] ) ) return true;
        $event = class_exists( 'IARF_Content_Translation_Schema' ) ? IARF_Content_Translation_Schema::status() : [];
        return ! empty( $event['ready'] ) && ! empty( $event['enabled'] );
    }

    /**
     * One flat schema for the run tool: per-action requirements live in
     * validate(), which resolve_tool() applies to the selected action.
     */
    private static function run_tool_schema(): array {
        $uuid = [ 'type' => 'string', 'pattern' => '^[a-f0-9-]{36}$' ];
        $hash = [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ];
        return [
            'type' => 'object',
            'properties' => [
                'action' => [ 'type' => 'string', 'enum' => [ 'start', 'claim', 'get_batch', 'submit', 'status', 'cancel', 'renew', 'release', 'overview', 'list' ] ],
                'run_id' => $uuid,
                'batch_id' => $uuid,
                'lease_token' => $hash,
                'idempotency_key' => [ 'type' => 'string' ],
                'source_kind' => [ 'type' => 'string', 'enum' => [ 'activity', 'cal_event' ] ],
                'activity_ids' => [ 'type' => 'array' ],
                'event_ids' => [ 'type' => 'array' ],
                'source_language' => [ 'type' => 'string' ],
                'target_language' => [ 'type' => 'string' ],
                'intent' => [ 'type' => 'string', 'enum' => [ 'draft', 'activate_private' ] ],
                'pass' => [ 'type' => 'string', 'enum' => [ 'translate', 'check' ] ],
                'ending' => [ 'type' => 'string', 'enum' => [ 'draft', 'review', 'publish' ] ],
                'replace_person_version' => [ 'type' => 'boolean' ],
                'selector' => [ 'type' => 'object' ],
                'cursor' => [ 'type' => 'string' ],
                'worker' => [ 'type' => 'string' ],
                'max_units' => [ 'type' => 'integer' ],
                'lease_seconds' => [ 'type' => 'integer' ],
                'claim' => [ 'type' => 'boolean' ],
                'claim_next' => [ 'type' => 'boolean' ],
                'known_manifest_hash' => $hash,
                'result' => [ 'type' => 'object', 'description' => "The manifest's result object: {kind, items}." ],
                'detail' => [ 'type' => 'boolean' ],
                'page' => [ 'type' => 'integer' ],
                'per_page' => [ 'type' => 'integer' ],
                'all' => [ 'type' => 'boolean' ],
                'states' => [ 'type' => 'array' ],
                'kinds' => [ 'type' => 'array' ],
                'since' => [ 'type' => 'string' ],
                'made_by_run' => [ 'type' => 'string' ],
                'within' => [ 'type' => 'string' ],
            ],
            'required' => [ 'action' ],
            'additionalProperties' => false,
        ];
    }

    public static function tool_definitions(): array {
        $tools = [];
        $branches = [];
        foreach ( [ 'settings', 'source', 'list', 'save_draft', 'transition' ] as $action ) {
            $schema = self::schema( $action );
            $schema['properties'] = [ 'action' => [ 'type' => 'string', 'enum' => [ $action ], 'const' => $action ] ] + $schema['properties'];
            $schema['required'][] = 'action';
            $branches[] = $schema;
        }
        $tools[] = [
            'name' => 'iarf_activity_translations',
            'description' => 'Private native activity translation operations with current administrator and source-access checks. Run submit currently requires network.publish for every intent, including draft; this is a conservative delegation ceiling. Activating a translation makes it active: everybody who reads in that language reads it. The older intent name activate_private is still accepted.',
            'inputSchema' => [ 'type' => 'object', 'properties' => [ 'action' => [ 'type' => 'string', 'enum' => [ 'settings', 'source', 'list', 'save_draft', 'transition' ] ] ], 'required' => [ 'action' ], 'oneOf' => $branches ],
            'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false ],
        ];
        if ( self::translation_runs_listable() ) {
            $tools[] = [
                'name' => 'iarf_translation_runs',
                'description' => 'Translate or check posts and events passively by list or selector, with draft, review or publish endings. Read network://translation/guidance before a first run.',
                'inputSchema' => self::run_tool_schema(),
                'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false ],
            ];
        }
        return $tools;
    }

    public static function resolve_tool( string $name, array $args ) {
        $actions = 'iarf_activity_translations' === $name ? [ 'settings', 'source', 'list', 'save_draft', 'transition' ] : ( 'iarf_translation_runs' === $name ? [ 'start', 'claim', 'get_batch', 'renew', 'release', 'submit', 'status', 'cancel', 'overview', 'list' ] : [] );
        $action = $args['action'] ?? null;
        if ( ! is_string( $action ) || ! in_array( $action, $actions, true ) ) return new WP_Error( 'translation_invalid_action', 'Unknown translation action.', [ 'status' => 400 ] );
        unset( $args['action'] );
        $valid = self::validate( 'iarf_translation_runs' === $name && 'list' === $action ? 'runs_list' : $action, $args );
        if ( is_wp_error( $valid ) ) return $valid;
        $method = 'POST'; $path = '/iarf/v1/translations';
        if ( 'settings' === $action ) {
            $path .= '/settings'; $method = [] === $args ? 'GET' : 'POST';
        } elseif ( 'iarf_translation_runs' !== $name && in_array( $action, [ 'source', 'list', 'save_draft', 'transition' ], true ) ) {
            $path .= '/activity/' . $args['activity_id']; unset( $args['activity_id'] );
            if ( in_array( $action, [ 'source', 'list' ], true ) ) { $method = 'GET'; $args['action'] = $action; }
            else $path .= 'save_draft' === $action ? '/draft' : '/transition';
        } elseif ( 'start' === $action ) $path .= '/runs';
        elseif ( 'list' === $action ) { $path .= '/runs'; $method = 'GET'; }
        elseif ( 'overview' === $action ) { $path .= '/runs/overview'; $method = 'GET'; }
        else {
            $path .= '/runs/' . $args['run_id']; unset( $args['run_id'] );
            if ( 'status' === $action ) $method = 'GET'; else $path .= '/' . $action;
        }
        return [ 'method' => $method, 'arguments' => [ 'path' => $path, 'GET' === $method ? 'query' : 'body' => $args ], 'translation_status' => $args['status'] ?? null, 'translation_intent' => $args['intent'] ?? null, 'translation_ending' => $args['ending'] ?? null ];
    }
}
