<?php
/**
 * Stage 1 trust-boundary helpers.
 *
 * Secrets used here must be supplied by protected host configuration. This
 * file deliberately has no database or source-code fallback for them.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/security/client-address.php';

function iarf_get_config_secret( $constant_name, $minimum_bytes = 32 ) {
    $constant_name = (string) $constant_name;
    $gateway = $GLOBALS['iarf_integration_gateway'] ?? null;
    if ( $gateway instanceof IARF_Integration_Gateway ) {
        $material = $gateway->secret_for_constant( $constant_name );
        if ( is_wp_error( $material ) ) return $material;
        $secret = $material->reveal();
        if ( is_string( $secret ) && strlen( $secret ) >= (int) $minimum_bytes ) return $secret;
        return new WP_Error(
            'integration_not_configured',
            'This integration is not configured.',
            [ 'status' => 503 ]
        );
    }

    return new WP_Error(
        'integration_not_configured',
        'This integration is not configured.',
        [ 'status' => 503 ]
    );
}

function iarf_security_audit_event( $event, $context = [] ) {
    $allowed_keys = [
        'actor_id',
        'group_id',
        'protected_group_id',
        'page_id',
        'item_count',
        'result',
        'setting',
        'source',
        'route',
        'method',
        'route_ids',
        'reason',
        'policy_version',
        'key_id',
        'correlation_id',
        'event_id',
        'command',
        'duration_ms',
        'redirects',
        'target_type',
        'target_id',
        'target_user_id',
        'state',
    ];
    $safe_context = [];

    foreach ( (array) $context as $key => $value ) {
        if ( ! in_array( (string) $key, $allowed_keys, true ) || ! is_scalar( $value ) ) {
            continue;
        }
        $safe_context[ (string) $key ] = is_bool( $value ) ? $value : sanitize_text_field( (string) $value );
    }

    error_log( '[IARF security] ' . wp_json_encode( [
        'event'   => sanitize_key( (string) $event ),
        'time'    => gmdate( 'c' ),
        'context' => $safe_context,
    ] ) );
}

/**
 * The account state every access check reads. Suspension comes first, whatever the role;
 * then an administrator is approved; then the stored status; then the cutoff.
 */
function iarf_user_approval_status( $user_id ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 ) return 'anonymous';

    $status = sanitize_key( (string) get_user_meta( $user_id, 'iarf_approval_status', true ) );
    if ( in_array( $status, [ 'suspended', 'deleted' ], true ) ) return $status;
    if ( iarf_user_is_site_administrator( $user_id ) ) return 'approved';
    if ( $status !== '' ) return $status;
    // Preserve historical accounts; missing approval is no longer an implicit
    // approval for an account created after the explicit migration cutoff.
    $cutoff = get_option( 'iarf_registration_approval_cutoff_v1', '' );
    if ( is_string( $cutoff ) && $cutoff !== '' ) {
        $user = get_userdata( $user_id );
        if ( ! $user || (string) $user->user_registered >= $cutoff ) return 'pending';
    }
    return 'approved';
}

function iarf_user_is_site_administrator( $user_id ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 ) return false;

    if ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'bp_moderate' ) ) {
        return true;
    }

    return function_exists( 'is_super_admin' ) && is_super_admin( $user_id );
}

function iarf_user_is_approved( $user_id ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 ) return false;

    return iarf_user_approval_status( $user_id ) === 'approved';
}

/**
 * Whom a member can write to about their account, as the site gives it, or null.
 *
 * @return array{email: string, label: string}|null
 */
function iarf_account_support_contact(): ?array {
    /**
     * Filters the support contact the app and the sign-in page offer, for example to members awaiting approval or suspended.
     * Return an array with an email and a label, or null to show none. The label is the text of a link, such as "Contact the office".
     */
    $support = apply_filters( 'iarf_account_support_contact', null );
    return is_array( $support ) && is_string( $support['email'] ?? null ) && is_email( $support['email'] )
        && is_string( $support['label'] ?? null ) && '' !== trim( $support['label'] )
        ? [ 'email' => $support['email'], 'label' => sanitize_text_field( $support['label'] ) ] : null;
}

/**
 * Return the request's bounded list of users who must not own public activity.
 * A failed query is distinct from an empty result so callers can fail closed.
 *
 * @return int[]|false
 */
function iarf_unapproved_user_ids(): array|false {
    static $cache = [];
    static $hooks_registered = false;

    if ( ! $hooks_registered ) {
        if ( function_exists( 'add_action' ) ) {
            $invalidate = static function( ...$args ) use ( &$cache ): void {
                $cache = [];
            };
            foreach ( [ 'user_register', 'delete_user', 'deleted_user', 'profile_update', 'switch_blog' ] as $hook ) {
                add_action( $hook, $invalidate, 10, 3 );
            }

            $invalidate_user_meta = static function( $meta_id, $user_id, $meta_key ) use ( &$cache ): void {
                $meta_key = (string) $meta_key;
                if ( 'iarf_approval_status' === $meta_key || preg_match( '/(?:^|_)(?:capabilities|user_level)$/D', $meta_key ) ) {
                    $cache = [];
                }
            };
            foreach ( [ 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ] as $hook ) {
                add_action( $hook, $invalidate_user_meta, 10, 3 );
            }
        }
        $hooks_registered = true;
    }

    if ( ! class_exists( 'WP_User_Query' ) || ! function_exists( 'cache_users' ) || ! function_exists( 'iarf_user_is_approved' ) ) {
        return false;
    }

    try {
        $cutoff = get_option( 'iarf_registration_approval_cutoff_v1', '' );
    } catch ( Throwable $error ) {
        return false;
    }
    if ( false === $cutoff || null === $cutoff ) $cutoff = '';
    if ( ! is_string( $cutoff ) ) return false;
    if ( '' !== $cutoff ) {
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $cutoff, $parts ) ) return false;
        if ( ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) return false;
        if ( (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59 ) return false;
    }

    $blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
    if ( $blog_id <= 0 ) return false;
    $cache_key = $blog_id . "\0" . $cutoff;
    if ( array_key_exists( $cache_key, $cache ) ) return $cache[ $cache_key ];

    $normalize_id = static function( $candidate ): int|false {
        if ( is_object( $candidate ) ) {
            if ( ! property_exists( $candidate, 'ID' ) ) return false;
            $candidate = $candidate->ID;
        }
        if ( is_int( $candidate ) ) return $candidate > 0 ? $candidate : false;
        if ( ! is_string( $candidate ) || ! preg_match( '/^[0-9]+$/D', $candidate ) ) return false;
        $digits = ltrim( $candidate, '0' );
        if ( '' === $digits ) return false;
        $max = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $max ) || ( strlen( $digits ) === strlen( $max ) && strcmp( $digits, $max ) > 0 ) ) return false;
        return (int) $digits;
    };

    $read_ids = static function( array $args ) use ( $normalize_id ): array|false {
        try {
            global $wpdb;
            // A query that failed before this one, perhaps another plugin's, says nothing about this list.
            if ( isset( $wpdb->last_error ) ) $wpdb->last_error = '';
            $query = new WP_User_Query( $args );
            $results = $query->get_results();
            if ( ! array_is_list( $results ) || count( $results ) > 10000 ) return false;
            if ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) return false;

            $ids = [];
            foreach ( $results as $result ) {
                $id = $normalize_id( $result );
                if ( false === $id ) return false;
                $ids[] = $id;
            }
            return $ids;
        } catch ( Throwable $error ) {
            return false;
        }
    };

    $base_query = [
        'fields'      => 'ID',
        'number'      => 10001,
        'count_total' => false,
        // WordPress would keep the empty answer of a failed query, and later requests would exclude nobody.
        'cache_results' => false,
    ];
    $explicit_ids = $read_ids( $base_query + [
        'meta_query' => [
            [
                'key'     => 'iarf_approval_status',
                'value'   => [ 'approved', '' ],
                'compare' => 'NOT IN',
                'type'    => 'CHAR',
            ],
        ],
    ] );
    if ( false === $explicit_ids ) {
        $cache[ $cache_key ] = false;
        return false;
    }

    $candidate_ids = $explicit_ids;
    if ( '' !== $cutoff ) {
        $missing_ids = $read_ids( $base_query + [
            'date_query' => [
                [
                    'column'    => 'user_registered',
                    'after'     => $cutoff,
                    'inclusive' => true,
                ],
            ],
            'meta_query' => [
                'relation' => 'OR',
                [
                    'key'     => 'iarf_approval_status',
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key'     => 'iarf_approval_status',
                    'value'   => '',
                    'compare' => '=',
                    'type'    => 'CHAR',
                ],
            ],
        ] );
        if ( false === $missing_ids ) {
            $cache[ $cache_key ] = false;
            return false;
        }
        $candidate_ids = array_values( array_unique( array_merge( $candidate_ids, $missing_ids ) ) );
    }
    if ( count( $candidate_ids ) > 10000 ) {
        $cache[ $cache_key ] = false;
        return false;
    }

    if ( $candidate_ids ) {
        try {
            cache_users( $candidate_ids );
        } catch ( Throwable $error ) {
            $cache[ $cache_key ] = false;
            return false;
        }
    }

    $unapproved_ids = [];
    try {
        foreach ( $candidate_ids as $candidate_id ) {
            if ( ! iarf_user_is_approved( $candidate_id ) ) $unapproved_ids[] = $candidate_id;
        }
    } catch ( Throwable $error ) {
        $cache[ $cache_key ] = false;
        return false;
    }

    sort( $unapproved_ids, SORT_NUMERIC );
    $cache[ $cache_key ] = $unapproved_ids;
    return $unapproved_ids;
}

/**
 * Owners whose activity a reader must not see: pending or rejected accounts other than the
 * reader. Administrators see every owner. False when the approval lookup cannot be read, so
 * callers fail closed. One rule for BuddyPress queries (the approval guard) and for the
 * Network's own SQL (topic lists).
 *
 * @return int[]|false
 */
function iarf_activity_hidden_owner_ids( int $viewer_id ): array|false {
    try {
        if ( $viewer_id > 0 && iarf_user_is_site_administrator( $viewer_id ) ) return [];
        $unapproved_ids = iarf_unapproved_user_ids();
    } catch ( Throwable $error ) {
        return false;
    }
    if ( false === $unapproved_ids || count( $unapproved_ids ) > 10000 ) return false;

    $ids = [];
    foreach ( $unapproved_ids as $owner_id ) {
        $owner_id = filter_var( $owner_id, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
        if ( false === $owner_id ) return false;
        if ( $owner_id !== $viewer_id ) $ids[] = $owner_id;
    }
    // A suspended author whose posts stay visible is not hidden. The list is not queried again for each author.
    try {
        $kept_ids = IARF_Account_Suspension::ids_keeping_posts_visible( array_values( array_unique( $ids ) ) );
    } catch ( Throwable $error ) {
        return false;
    }
    return array_values( array_diff( array_unique( $ids ), $kept_ids ) );
}

/**
 * Check activity-owner approval without granting access to the activity's resource.
 */
function iarf_activity_owner_is_visible( int $owner_id, int $viewer_id ): bool {
    if ( $owner_id <= 0 ) return true;
    if ( $viewer_id > 0 && $owner_id === $viewer_id ) return true;
    try {
        if ( $viewer_id > 0 && function_exists( 'iarf_user_is_site_administrator' ) && iarf_user_is_site_administrator( $viewer_id ) ) return true;
    } catch ( Throwable $error ) {
        return false;
    }
    if ( ! function_exists( 'iarf_unapproved_user_ids' ) || ! function_exists( 'iarf_user_is_approved' ) ) return false;

    try {
        $unapproved_ids = iarf_unapproved_user_ids();
        if ( false === $unapproved_ids ) return false;
        // Of the unapproved accounts only a suspended one may stay visible, and only when its posts are not to be hidden.
        if ( in_array( $owner_id, $unapproved_ids, true ) ) return IARF_Account_Suspension::keeps_posts_visible( $owner_id );
        return iarf_user_is_approved( $owner_id );
    } catch ( Throwable $error ) {
        return false;
    }
}

function iarf_pending_approval_error() {
    return new WP_Error(
        'pending_approval',
        'Your account is pending approval.',
        [ 'status' => 403, 'approval_status' => 'pending' ]
    );
}

function iarf_user_approval_error( $user_id ) {
    $status = iarf_user_approval_status( $user_id );
    if ( $status === 'pending' ) return iarf_pending_approval_error();

    return new WP_Error(
        'account_suspended',
        'This account cannot access the Network.',
        [ 'status' => 403, 'approval_status' => $status ]
    );
}

function iarf_rest_require_approved_user() {
    $user_id = get_current_user_id();
    if ( $user_id <= 0 ) {
        return new WP_Error( 'rest_not_logged_in', 'Authentication is required.', [ 'status' => 401 ] );
    }

    return iarf_user_is_approved( $user_id ) ? true : iarf_user_approval_error( $user_id );
}

function iarf_rate_limit_identity( $bucket, $identity, $limit, $window_seconds ) {
    $bucket = sanitize_key( (string) $bucket );
    $identity = (string) $identity;
    if ( $bucket === '' || $identity === '' ) return false;

    $limit = max( 1, (int) $limit );
    $window_seconds = max( 1, (int) $window_seconds );
    $window = (int) floor( time() / $window_seconds );
    $key = 'iarf_rate_' . $bucket . '_' . substr( hash( 'sha256', $identity ), 0, 20 ) . '_' . $window;
    $ttl = $window_seconds + 5;
    $persistent = function_exists( 'wp_using_ext_object_cache' )
        && wp_using_ext_object_cache()
        && function_exists( 'wp_cache_add' )
        && function_exists( 'wp_cache_incr' );
    // Without a persistent object cache each count is a transient, which is a write to wp_options on every
    // request. A signed-in person's reads are not counted then; their writes and anonymous requests still are.
    // Outside HTTP there is no visitor reading a page, so counting stays as it was.
    $method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) );
    if ( ! $persistent && strpos( $identity, 'user:' ) === 0 && in_array( $method, [ 'GET', 'HEAD', 'OPTIONS' ], true ) ) {
        return false;
    }
    if ( $persistent ) {
        if ( wp_cache_add( $key, 1, 'iarf_rate_limits', $ttl ) ) {
            $count = 1;
        } else {
            $count = (int) wp_cache_incr( $key, 1, 'iarf_rate_limits' );
            if ( $count <= 0 ) {
                // Some object caches pack the number they store and then cannot add to it.
                // Read it back past this request's own copy, or every request would count as the first.
                $count = max( 1, (int) wp_cache_get( $key, 'iarf_rate_limits', true ) ) + 1;
                wp_cache_set( $key, $count, 'iarf_rate_limits', $ttl );
            }
        }
    } else {
        $count = (int) get_transient( $key ) + 1;
        set_transient( $key, $count, $ttl );
    }

    if ( $count > $limit ) {
        return new WP_Error(
            'rate_limited',
            'Too many requests. Please try again shortly.',
            [ 'status' => 429, 'retry_after' => $window_seconds ]
        );
    }
    return false;
}

function iarf_rate_limit_current_user( $bucket, $limit, $window_seconds ) {
    $user_id = get_current_user_id();
    if ( $user_id <= 0 ) return false;

    return iarf_rate_limit_identity( $bucket, 'user:' . $user_id, $limit, $window_seconds );
}

function iarf_rest_enforce_account_approval( $result, $server, $request ) {
    if ( is_wp_error( $result ) ) return $result;

    $route = is_object( $request ) && method_exists( $request, 'get_route' )
        ? (string) $request->get_route()
        : '';
    if ( ! preg_match( '#^/iarf(?:-[a-z0-9]+)?/v\d+(?:/|$)#i', $route ) ) {
        return $result;
    }

    $method = is_object( $request ) && method_exists( $request, 'get_method' )
        ? strtoupper( (string) $request->get_method() )
        : '';
    if ( $method === 'OPTIONS' ) return $result;

    // Account containment runs before registered permission callbacks so a
    // pending or suspended actor receives one stable denial across the
    // ecosystem. The inventory-backed gate still performs the final,
    // resource-specific authorization before the endpoint callback.
    $user_id = get_current_user_id();
    if ( $user_id <= 0 || iarf_user_is_approved( $user_id ) ) {
        return $result;
    }

    if (
        iarf_user_approval_status( $user_id ) === 'pending'
        && iarf_rest_is_pending_visitor_read( $method, $route )
        && iarf_rest_begin_visitor_read( $request, $user_id )
    ) {
        return $result;
    }

    $exceptions = [
        'POST /iarf/v1/register',
        'GET /iarf/v1/members/me',
        // Global search is also an anonymous public-read surface. Its own
        // server-derived access context deliberately reduces pending and
        // suspended accounts to the anonymous provider/result projection.
        'GET /iarf/v1/search',
        // Account lifecycle remains available when an account is pending or
        // suspended. The inventory-backed policy gate still verifies that
        // these routes resolve only to the current actor.
        'GET /iarf/v1/privacy/status',
        'POST /iarf/v1/privacy/requests',
    ];
    if ( in_array( $method . ' ' . $route, $exceptions, true ) ) {
        return $result;
    }

    return iarf_user_approval_error( $user_id );
}
add_filter( 'rest_pre_dispatch', 'iarf_rest_enforce_account_approval', 5, 3 );

/**
 * BuddyPress answers these writes on admin-ajax.php, which skips the Network's approval, suspension,
 * notification and privacy rules that the REST routes apply. The React app does not call them.
 * Their handlers come from BuddyPress' template packs, which register on init, so this runs later.
 */
function iarf_unhook_buddypress_ajax_writes() {
    foreach ( [
        'post_update', 'new_activity_comment', 'delete_activity', 'delete_activity_comment',
        'accept_friendship', 'addremove_friend', 'reject_friendship',
        'friends_accept_friendship', 'friends_add_friend', 'friends_reject_friendship',
        'friends_remove_friend', 'friends_withdraw_friendship',
        'groups_invite_user', 'joinleave_group',
        'messages_send_reply', 'messages_send_message', 'messages_delete',
    ] as $action ) {
        remove_all_actions( 'wp_ajax_' . $action );
        remove_all_actions( 'wp_ajax_nopriv_' . $action );
    }
}
add_action( 'wp_loaded', 'iarf_unhook_buddypress_ajax_writes', 999 );

/** WordPress sets the new password from pass1 only when no error was added here. */
function iarf_validate_password_reset( $errors, $user ) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress checks the reset key before this runs.
    $password = isset( $_POST['pass1'] ) && is_string( $_POST['pass1'] ) ? $_POST['pass1'] : '';
    if ( '' === $password || ! $errors instanceof WP_Error || ! class_exists( 'IARF_Password_Policy' ) ) return;
    $problem = IARF_Password_Policy::problem( $password );
    if ( 'short' === $problem ) {
        $errors->add( 'iarf_password_short', sprintf( __( 'Use at least %d characters for your password.', 'iarf-network' ), IARF_Password_Policy::minimum() ) );
    } elseif ( 'common' === $problem ) {
        $errors->add( 'iarf_password_common', __( 'This password is too common. Choose one that is harder to guess.', 'iarf-network' ) );
    }
}
add_action( 'validate_password_reset', 'iarf_validate_password_reset', 10, 2 );

/**
 * The route WordPress is serving to an HTTP client, or '' outside one.
 *
 * rest_api_loaded() serves the `rest_route` query variable without its
 * trailing slash, so only the client's own request carries that route.
 * Requests dispatched while serving it (rest_do_request(), _embed) carry their
 * own routes; WP-Cron, WP-CLI and page loads serve no REST route.
 */
function iarf_rest_served_route(): string {
    if ( ! wp_is_serving_rest_request() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) return '';
    $wp = $GLOBALS['wp'] ?? null;
    $route = is_object( $wp ) && is_array( $wp->query_vars ?? null ) ? ( $wp->query_vars['rest_route'] ?? '' ) : '';
    if ( ! is_string( $route ) || $route === '' ) return '';
    $route = untrailingslashit( $route );
    return $route === '' ? '/' : $route;
}

/**
 * Whether a REST request is one the HTTP client made: the served request, or
 * one of the requests in a served batch, which the client chose one by one.
 */
function iarf_rest_is_client_request( $request ): bool {
    $served = iarf_rest_served_route();
    if ( $served === '' || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) return false;
    return (string) $request->get_route() === $served || strcasecmp( $served, '/batch/v1' ) === 0;
}

/**
 * BuddyPress (all of it), the WordPress user routes, and the Network's own reads of
 * discussions and groups: topics, tags, the pinned post, a group's settings and
 * documents, and the calendar's list of groups.
 */
function iarf_rest_is_member_data_route( string $route ): bool {
    return preg_match( '#\A/(?:buddypress/v1|wp/v2/users)(?:/|\z)#i', $route ) === 1
        || preg_match( '#\A/iarf/v1/(?:activity/(?:topics|pinned)|topics|tags(?:/[^/]+/topics)?|groups/\d+/(?:topics|settings))/?\z#i', $route ) === 1
        || preg_match( '#\A/iarf/v1/groups/\d+/docs(?:/(?:folder|create-file|upload|sharing/retry)|/[\w-]+(?:/(?:rename|move|share|change-policy))?)?/?\z#i', $route ) === 1
        || preg_match( '#\A/iarf-cal/v1/groups/?\z#i', $route ) === 1;
}

/**
 * Member data is for signed-in, approved members only: close the routes above as the
 * Network's own member routes are closed.
 *
 * Only requests the HTTP client made are checked (iarf_rest_is_client_request()),
 * so the Network's own internal dispatches keep working (the member directory
 * reads /buddypress/v1/members through rest_do_request()), as do WP-Cron and
 * WP-CLI. BuddyPress's own permission checks still run after this one.
 * Resources WordPress embeds itself (`_embed`) keep their own checks; to a
 * signed-out visitor core embeds only users who have published posts.
 *
 * There are no pending-account exceptions: the screens a pending account can
 * reach (the pending notice, public learning, personal data, shared poll links
 * and Google onboarding) call no BuddyPress or user route, and the shell reads
 * BuddyPress notifications only for approved accounts.
 */
function iarf_rest_require_approved_member_data_access( $result, $server, $request ) {
    if ( is_wp_error( $result ) ) return $result;

    $route = is_object( $request ) && method_exists( $request, 'get_route' )
        ? (string) $request->get_route()
        : '';
    if ( ! iarf_rest_is_member_data_route( $route ) ) return $result;

    $method = is_object( $request ) && method_exists( $request, 'get_method' )
        ? strtoupper( (string) $request->get_method() )
        : '';
    if ( $method === 'OPTIONS' || ! iarf_rest_is_client_request( $request ) ) return $result;

    $allowed = iarf_rest_require_approved_user();
    return $allowed === true ? $result : $allowed;
}
add_filter( 'rest_pre_dispatch', 'iarf_rest_require_approved_member_data_access', 5, 3 );

/**
 * Public reads that a pending account makes as a signed-out visitor.
 *
 * Registration tells new members they can sign in while approval is pending,
 * so the public site must work for them at least as well as for a visitor
 * (docs/CUSTOM_API_ENDPOINTS.md). Each pattern is a GET route (HEAD too where
 * the route declares it, as LMS downloads do) that a signed-out visitor can
 * read: public learning, the events carousel, calendar pages and shared roster
 * links, handbook documents, shared scheduling-poll links, and the theme's
 * volunteering and congress reads. Suspended accounts stay contained.
 *
 * Deliberately absent (tests/lms_pending_visitor_read_test.php lists them):
 * media delivery, which loads without a REST nonce, so this gate already sees
 * a visitor, and which resolves its own viewer; BuddyPress-backed reads, which
 * only member pages use; and the sign-in and registration helpers.
 *
 * @return string[] Route patterns without delimiters or anchors.
 */
function iarf_rest_pending_visitor_read_routes(): array {
    return [
        '/iarf-lms/v1/courses',
        '/iarf-lms/v1/courses/\d+',
        '/iarf-lms/v1/courses/by-slug/[a-z0-9][a-z0-9-]*',
        '/iarf-lms/v1/courses/\d+/(?:languages|localizations|media-tracks)',
        '/iarf-lms/v1/courses/\d+/pages/\d+',
        '/iarf-lms/v1/courses/\d+/attachments/\d+/download',
        '/iarf-lms/v1/courses/\d+/syllabus/\d+/download/(?:media|subtitle)',
        '/iarf-lms/v1/(?:languages|settings|partner-learning)',
        '/iarf-lms/v1/certificates/verify/[a-f0-9]{32}',
        '/iarf-cal/v1/(?:events|categories|organisers|organiser-types)',
        '/iarf-cal/v1/events/\d+',
        '/iarf-cal/v1/rosters/token/[a-z0-9]+',
        '/iarf-cal/v1/rosters/\d+(?:/(?:context|items))?',
        '/iarf-cal/v1/rosters/items/\d+',
        '/iarf-docs/v1/docs/[\w-]+/(?:document/[a-z0-9-]+|markdown)',
        '/iarf-polls/v1/public/[\w-]+/[a-z0-9]+',
        '/iarf/v1/congresses(?:/\d+)?',
        '/iarf/v1/volunteer/(?:config|listings(?:/\d+)?)',
    ];
}

function iarf_rest_is_pending_visitor_read( $method, $route ): bool {
    if ( ! in_array( strtoupper( (string) $method ), [ 'GET', 'HEAD' ], true ) ) return false;
    foreach ( iarf_rest_pending_visitor_read_routes() as $pattern ) {
        if ( preg_match( '#\A' . $pattern . '\z#i', (string) $route ) === 1 ) return true;
    }
    return false;
}

/**
 * Holds the account to restore for each request read as a visitor.
 *
 * Keyed by the request object, so an entry disappears with its request.
 */
function iarf_rest_visitor_read_scopes(): WeakMap {
    static $scopes = null;
    if ( $scopes === null ) $scopes = new WeakMap();
    return $scopes;
}

/**
 * Run one REST dispatch as a signed-out visitor.
 *
 * Permission callbacks, the policy decision and the response projection all
 * see the anonymous actor, so the response is exactly a guest's: no enrolment,
 * translator, preview or member data. The account is restored after the
 * endpoint callbacks; the post-dispatch hook covers a request that never
 * reached a handler. If neither runs (an unmatched route reached through
 * rest_do_request(), which skips post-dispatch), the rest of the process
 * stays anonymous, which can only remove access.
 * BuddyPress keeps its own logged-in ID through the switch, so none of these
 * routes may rely on bp_loggedin_user_id().
 *
 * A refusal that would tell a visitor to sign in (401) is answered with the
 * account's pending-approval error instead: the person is signed in, and the
 * client would otherwise report an expired session.
 */
function iarf_rest_begin_visitor_read( $request, int $user_id ): bool {
    if ( ! is_object( $request ) || $user_id <= 0 ) return false;
    $scopes = iarf_rest_visitor_read_scopes();
    $scopes[ $request ] = $user_id;
    wp_set_current_user( 0 );
    return get_current_user_id() === 0;
}

function iarf_rest_end_visitor_read( $response, $context = null, $request = null ) {
    if ( ! is_object( $request ) ) return $response;
    $scopes = iarf_rest_visitor_read_scopes();
    if ( ! isset( $scopes[ $request ] ) ) return $response;
    $user_id = (int) $scopes[ $request ];
    unset( $scopes[ $request ] );
    wp_set_current_user( $user_id );
    if ( is_wp_error( $response ) ) {
        $error_data = $response->get_error_data();
        if ( is_array( $error_data ) && (int) ( $error_data['status'] ?? 0 ) === 401 ) {
            return iarf_pending_approval_error();
        }
    }
    return $response;
}
add_filter( 'rest_request_after_callbacks', 'iarf_rest_end_visitor_read', PHP_INT_MAX, 3 );
add_filter( 'rest_post_dispatch', 'iarf_rest_end_visitor_read', PHP_INT_MAX, 3 );

function iarf_base64url_encode( $value ) {
    return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' );
}

function iarf_base64url_decode( $value ) {
    $value = (string) $value;
    if ( $value === '' || ! preg_match( '/^[A-Za-z0-9_-]+$/', $value ) ) return false;

    $padding = strlen( $value ) % 4;
    if ( $padding ) $value .= str_repeat( '=', 4 - $padding );
    return base64_decode( strtr( $value, '-_', '+/' ), true );
}

function iarf_socket_token_version( $user_id ) {
    return max( 0, (int) get_user_meta( (int) $user_id, 'iarf_socket_token_version', true ) );
}

function iarf_revoke_socket_user_access( $user_id ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 ) return 0;
    $version = iarf_socket_token_version( $user_id ) + 1;
    update_user_meta( $user_id, 'iarf_socket_token_version', $version );
    if ( function_exists( 'iarf_publish_socket_event' ) ) {
        iarf_publish_socket_event( 'user_access_revoked', [
            'user_id'       => $user_id,
            'token_version' => $version,
        ] );
    }
    return $version;
}

function iarf_revoke_socket_thread_access( $user_id, $thread_id ) {
    $user_id = (int) $user_id;
    $thread_id = (int) $thread_id;
    return $user_id > 0
        && $thread_id > 0
        && function_exists( 'iarf_publish_socket_event' )
        && iarf_publish_socket_event( 'thread_access_revoked', [
            'thread_id' => $thread_id,
            'user_id'   => $user_id,
        ] );
}

function iarf_record_initial_approval_time( $user_id, $approval_status ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 || 'approved' !== sanitize_key( (string) $approval_status ) ) return false;
    if ( get_user_meta( $user_id, 'iarf_approved_at', true ) !== '' ) return true;

    // add_user_meta(..., true) makes the first approval timestamp immutable,
    // so a suspension/reapproval does not advertise an existing account as a
    // new member again.
    if ( add_user_meta( $user_id, 'iarf_approved_at', current_time( 'mysql', true ), true ) ) return true;

    // A competing request may have won the unique insert. Treat that as
    // success, while preserving a genuine database failure for retry.
    return get_user_meta( $user_id, 'iarf_approved_at', true ) !== '';
}

function iarf_retry_initial_approval_time( $user_id, $attempt = 0 ) {
    $user_id = (int) $user_id;
    $attempt = max( 0, (int) $attempt );
    $status = get_user_meta( $user_id, 'iarf_approval_status', true );
    if ( 'approved' !== sanitize_key( (string) $status ) || iarf_record_initial_approval_time( $user_id, $status ) ) return;

    $scheduled = function_exists( 'iarf_notification_schedule_retry' )
        ? iarf_notification_schedule_retry( 'iarf_retry_initial_approval_time', [ $user_id, $attempt + 1 ], $attempt )
        : false;
    if ( ! $scheduled ) {
        error_log( '[IARF approval] Initial approval timestamp retries exhausted for user ' . $user_id . '.' );
    }
}
add_action( 'iarf_retry_initial_approval_time', 'iarf_retry_initial_approval_time', 10, 2 );

function iarf_schedule_initial_approval_time_retry( $user_id ) {
    $scheduled = function_exists( 'iarf_notification_schedule_action' )
        ? iarf_notification_schedule_action( 'iarf_retry_initial_approval_time', [ (int) $user_id, 0 ], 30 )
        : wp_schedule_single_event( time() + 30, 'iarf_retry_initial_approval_time', [ (int) $user_id, 0 ] );
    if ( ! $scheduled ) error_log( '[IARF approval] Could not queue initial approval timestamp recovery for user ' . (int) $user_id . '.' );
}

add_action( 'updated_user_meta', static function( $meta_id, $user_id, $meta_key, $meta_value ) {
    if ( $meta_key === 'iarf_approval_status' ) {
        // A restore writes approved back without stamping the first approval time: the account may never have had one.
        if ( ! IARF_Account_Suspension::restoring() && ! iarf_record_initial_approval_time( (int) $user_id, $meta_value ) && 'approved' === sanitize_key( (string) $meta_value ) ) {
            iarf_schedule_initial_approval_time_retry( (int) $user_id );
        }
        iarf_revoke_socket_user_access( (int) $user_id );
    }
}, 10, 4 );
add_action( 'added_user_meta', static function( $meta_id, $user_id, $meta_key, $meta_value ) {
    if ( $meta_key === 'iarf_approval_status' ) {
        // A restore writes approved back without stamping the first approval time: the account may never have had one.
        if ( ! IARF_Account_Suspension::restoring() && ! iarf_record_initial_approval_time( (int) $user_id, $meta_value ) && 'approved' === sanitize_key( (string) $meta_value ) ) {
            iarf_schedule_initial_approval_time_retry( (int) $user_id );
        }
        iarf_revoke_socket_user_access( (int) $user_id );
    }
}, 10, 4 );
add_action( 'delete_user', 'iarf_revoke_socket_user_access', 10, 1 );

function iarf_generate_socket_jwt( $user_id, $now = null ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 || ! iarf_user_is_approved( $user_id ) ) {
        return $user_id > 0
            ? iarf_user_approval_error( $user_id )
            : new WP_Error( 'rest_not_logged_in', 'Authentication is required.', [ 'status' => 401 ] );
    }

    $secret = iarf_get_config_secret( 'IARF_SOCKET_JWT_SECRET' );
    if ( is_wp_error( $secret ) ) return $secret;

    $issued_at = $now === null ? time() : (int) $now;
    try {
        $jti = bin2hex( random_bytes( 16 ) );
    } catch ( Throwable $error ) {
        return new WP_Error( 'token_generation_failed', 'A realtime token could not be issued.', [ 'status' => 503 ] );
    }

    $header = [ 'typ' => 'JWT', 'alg' => 'HS256' ];
    $payload = [
        'sub' => (string) $user_id,
        'id'  => $user_id,
        'iss' => 'iarf-network',
        'aud' => 'iarf-socket',
        'iat' => $issued_at,
        'nbf' => $issued_at - 5,
        'exp' => $issued_at + ( 15 * 60 ),
        'jti' => $jti,
        'ver' => iarf_socket_token_version( $user_id ),
    ];

    $header_part = iarf_base64url_encode( wp_json_encode( $header ) );
    $payload_part = iarf_base64url_encode( wp_json_encode( $payload ) );
    $signature = hash_hmac( 'sha256', $header_part . '.' . $payload_part, $secret, true );

    return $header_part . '.' . $payload_part . '.' . iarf_base64url_encode( $signature );
}

function iarf_verify_socket_jwt( $token, $now = null ) {
    $secret = iarf_get_config_secret( 'IARF_SOCKET_JWT_SECRET' );
    if ( is_wp_error( $secret ) ) return $secret;

    $parts = explode( '.', (string) $token );
    if ( count( $parts ) !== 3 ) {
        return new WP_Error( 'invalid_socket_token', 'The realtime token is invalid.', [ 'status' => 401 ] );
    }

    [ $header_part, $payload_part, $signature_part ] = $parts;
    $header_json = iarf_base64url_decode( $header_part );
    $payload_json = iarf_base64url_decode( $payload_part );
    $provided_signature = iarf_base64url_decode( $signature_part );
    if ( $header_json === false || $payload_json === false || $provided_signature === false ) {
        return new WP_Error( 'invalid_socket_token', 'The realtime token is invalid.', [ 'status' => 401 ] );
    }

    $header = json_decode( $header_json, true );
    $payload = json_decode( $payload_json, true );
    if ( ! is_array( $header ) || ! is_array( $payload ) || ( $header['alg'] ?? '' ) !== 'HS256' ) {
        return new WP_Error( 'invalid_socket_token', 'The realtime token is invalid.', [ 'status' => 401 ] );
    }

    $expected_signature = hash_hmac( 'sha256', $header_part . '.' . $payload_part, $secret, true );
    if ( ! hash_equals( $expected_signature, $provided_signature ) ) {
        return new WP_Error( 'invalid_socket_token', 'The realtime token is invalid.', [ 'status' => 401 ] );
    }

    $clock = $now === null ? time() : (int) $now;
    $user_id = (int) ( $payload['id'] ?? 0 );
    $valid_claims = ( $payload['iss'] ?? '' ) === 'iarf-network'
        && ( $payload['aud'] ?? '' ) === 'iarf-socket'
        && (string) ( $payload['sub'] ?? '' ) === (string) $user_id
        && $user_id > 0
        && ! empty( $payload['jti'] )
        && (int) ( $payload['iat'] ?? 0 ) <= $clock + 30
        && (int) ( $payload['nbf'] ?? 0 ) <= $clock + 30
        && (int) ( $payload['exp'] ?? 0 ) > $clock - 30
        && (int) ( $payload['ver'] ?? -1 ) === iarf_socket_token_version( $user_id )
        && iarf_user_is_approved( $user_id );
    if ( ! $valid_claims ) {
        return new WP_Error( 'invalid_socket_token', 'The realtime token is invalid or expired.', [ 'status' => 401 ] );
    }

    return $payload;
}

function iarf_socket_url() {
    if ( ! defined( 'IARF_SOCKET_URL' ) || ! is_string( IARF_SOCKET_URL ) ) return '';

    $url = esc_url_raw( IARF_SOCKET_URL );
    $parts = wp_parse_url( $url );
    if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) ) {
        return '';
    }

    return untrailingslashit( $url );
}

function iarf_generate_meeting_ics_token( $group_id, $meeting_id, $expires_at = null ) {
    $secret = iarf_get_config_secret( 'IARF_MEETING_ICS_SECRET' );
    if ( is_wp_error( $secret ) ) return '';

    $group_id = (int) $group_id;
    $meeting_id = (int) $meeting_id;
    $expires_at = $expires_at === null ? time() + ( 7 * DAY_IN_SECONDS ) : (int) $expires_at;
    if ( $group_id <= 0 || $meeting_id <= 0 || $expires_at <= time() ) return '';

    $message = $group_id . ':' . $meeting_id . ':' . $expires_at;
    return $expires_at . '.' . hash_hmac( 'sha256', $message, $secret );
}

function iarf_verify_meeting_ics_token( $token, $group_id, $meeting_id, $now = null ) {
    $secret = iarf_get_config_secret( 'IARF_MEETING_ICS_SECRET' );
    if ( is_wp_error( $secret ) ) return false;
    if ( ! preg_match( '/^(\d{10})\.([a-f0-9]{64})$/', (string) $token, $matches ) ) return false;

    $clock = $now === null ? time() : (int) $now;
    $expires_at = (int) $matches[1];
    if ( $expires_at <= $clock || $expires_at > $clock + ( 8 * DAY_IN_SECONDS ) ) return false;

    $message = (int) $group_id . ':' . (int) $meeting_id . ':' . $expires_at;
    return hash_equals( hash_hmac( 'sha256', $message, $secret ), $matches[2] );
}

function iarf_vapid_public_key() {
    if ( defined( 'IARF_VAPID_PUBLIC_KEY' ) && is_string( IARF_VAPID_PUBLIC_KEY ) ) {
        return trim( IARF_VAPID_PUBLIC_KEY );
    }
    return '';
}

function iarf_vapid_private_key() {
    if ( defined( 'IARF_VAPID_PRIVATE_KEY' ) && is_string( IARF_VAPID_PRIVATE_KEY ) ) {
        return trim( IARF_VAPID_PRIVATE_KEY );
    }
    return '';
}

function iarf_claim_replay_nonce( $namespace, $nonce, $ttl = 600, $now = null ) {
    $clock = $now === null ? time() : (int) $now;
    $option_name = '_iarf_replay_' . substr( hash( 'sha256', sanitize_key( (string) $namespace ) . '|' . (string) $nonce ), 0, 48 );

    // Sweep expired rows under a short transient lock so hosts with external or
    // disabled WP-Cron cannot accumulate one permanent option per integration request.
    if ( get_transient( '_iarf_replay_cleanup_lock' ) === false ) {
        set_transient( '_iarf_replay_cleanup_lock', 1, 3600 );
        iarf_cleanup_expired_replay_claims( $clock );
    }

    $existing_expiry = get_option( $option_name, false );

    if ( $existing_expiry !== false && (int) $existing_expiry <= $clock ) {
        delete_option( $option_name );
        $existing_expiry = false;
    }
    if ( $existing_expiry !== false ) return false;

    return iarf_insert_replay_claim( $option_name, $clock + max( 60, (int) $ttl ) );
}

/**
 * Insert a replay claim only if no row exists. add_option() is not usable here:
 * it upserts on a duplicate key, so two claims racing for one nonce both succeed.
 */
function iarf_insert_replay_claim( $option_name, $expiry ) {
    global $wpdb;
    if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) ) return false;

    $inserted = $wpdb->query( $wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        $option_name,
        (string) $expiry
    ) );

    // Drop what get_option() cached for this name, so later reads in this request see the row.
    wp_cache_delete( $option_name, 'options' );
    $notoptions = wp_cache_get( 'notoptions', 'options' );
    if ( is_array( $notoptions ) && isset( $notoptions[ $option_name ] ) ) {
        unset( $notoptions[ $option_name ] );
        wp_cache_set( 'notoptions', $notoptions, 'options' );
    }

    return 1 === (int) $inserted;
}

function iarf_cleanup_expired_replay_claims( $now = null, $limit = 500 ) {
    global $wpdb;
    if (
        ! is_object( $wpdb )
        || empty( $wpdb->options )
        || ! method_exists( $wpdb, 'prepare' )
        || ! method_exists( $wpdb, 'query' )
    ) {
        return 0;
    }

    $clock = $now === null ? time() : (int) $now;
    $limit = max( 1, min( 5000, (int) $limit ) );
    $like = method_exists( $wpdb, 'esc_like' )
        ? $wpdb->esc_like( '_iarf_replay_' ) . '%'
        : '\\_iarf\\_replay\\_%';
    $deleted = $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE %s
           AND CAST(option_value AS UNSIGNED) <= %d
         LIMIT %d",
        $like,
        $clock,
        $limit
    ) );

    return $deleted === false ? 0 : (int) $deleted;
}

function iarf_release_replay_nonce( $namespace, $nonce ) {
    $option_name = '_iarf_replay_' . substr( hash( 'sha256', sanitize_key( (string) $namespace ) . '|' . (string) $nonce ), 0, 48 );
    return delete_option( $option_name );
}

function iarf_verify_service_request(
    $request,
    $secret_constant,
    $scope,
    $maximum_body_bytes = 65536,
    $content_types = [ 'application/json' ]
) {
    $content_types = array_values( array_filter( array_map(
        static fn( $type ) => strtolower( trim( (string) $type ) ),
        (array) $content_types
    ) ) );
    if ( $content_types === [] ) $content_types = [ 'application/json' ];

    $gateway = $GLOBALS['iarf_integration_gateway'] ?? null;
    if ( $gateway instanceof IARF_Integration_Gateway ) {
        $purpose = IARF_Host_Config_Secret_Provider::purpose_for_constant( $secret_constant );
        if ( $purpose === '' ) {
            return new WP_Error( 'integration_not_configured', 'This integration is not configured.', [ 'status' => 503 ] );
        }
        $authenticated = $gateway->verify_service_request(
            $request,
            $purpose,
            $scope,
            [
                'maximum_body_bytes' => (int) $maximum_body_bytes,
                'content_types'      => $content_types,
                'rate_limiter'       => static function( $verified_scope, $key_id ) {
                    $service_limit = sanitize_key( (string) $verified_scope ) === 'socket_authorize' ? 1200 : 600;
                    return iarf_rate_limit_identity(
                        'service_' . $verified_scope,
                        'authenticated-service:' . $key_id,
                        $service_limit,
                        MINUTE_IN_SECONDS
                    );
                },
            ]
        );
        if ( is_wp_error( $authenticated ) ) return $authenticated;
        iarf_security_audit_event( 'service_authenticated', [
            'source'         => sanitize_key( (string) $scope ),
            'key_id'         => $authenticated->key_id(),
            'correlation_id' => $authenticated->correlation_id(),
            'result'         => 'allow',
        ] );
        return true;
    }

    return new WP_Error(
        'integration_not_configured',
        'This integration is not configured.',
        [ 'status' => 503 ]
    );
}

function iarf_rest_issue_socket_token() {
    $user_id = get_current_user_id();
    $limited = iarf_rate_limit_current_user( 'socket_token', 60, MINUTE_IN_SECONDS );
    if ( is_wp_error( $limited ) ) return $limited;

    $token = iarf_generate_socket_jwt( $user_id );
    if ( is_wp_error( $token ) ) return $token;

    $socket_url = iarf_socket_url();
    if ( $socket_url === '' ) {
        return new WP_Error( 'integration_not_configured', 'Realtime messaging is not configured.', [ 'status' => 503 ] );
    }

    return rest_ensure_response( [
        'token'      => $token,
        'expires_at' => time() + ( 15 * 60 ),
        'socket_url' => $socket_url,
    ] );
}

function iarf_socket_service_request_permissions( $request ) {
    return iarf_verify_service_request( $request, 'IARF_SOCKET_SERVICE_SECRET', 'socket_authorize', 32768 );
}

function iarf_rest_authorize_socket_thread( $request ) {
    $params = $request->get_json_params();
    if (
        ! is_array( $params )
        || array_diff( array_keys( $params ), [ 'thread_id', 'token' ] ) !== []
        || ! isset( $params['thread_id'], $params['token'] )
        || ! is_int( $params['thread_id'] )
        || ! is_string( $params['token'] )
        || strlen( $params['token'] ) < 32
        || strlen( $params['token'] ) > 8192
    ) {
        return new WP_Error( 'socket_authorization_denied', 'Thread authorization was denied.', [ 'status' => 403 ] );
    }
    $thread_id = (int) ( $params['thread_id'] ?? 0 );
    $payload = iarf_verify_socket_jwt( (string) ( $params['token'] ?? '' ) );
    if ( $thread_id <= 0 || is_wp_error( $payload ) ) {
        return new WP_Error( 'socket_authorization_denied', 'Thread authorization was denied.', [ 'status' => 403 ] );
    }

    $adapter = $GLOBALS['iarf_socket_policy_adapter'] ?? null;
    if ( ! $adapter instanceof IARF_Socket_Policy_Adapter ) {
        return new WP_Error( 'socket_authorization_unavailable', 'Thread authorization is unavailable.', [ 'status' => 503 ] );
    }
    $decision = $adapter->authorize_thread( (int) $payload['id'], $thread_id );
    if ( ! $decision instanceof IARF_Policy_Decision || ! $decision->is_allowed() ) {
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'socket_thread_denied', [
                'actor_id'      => (int) $payload['id'],
                'reason'        => $decision instanceof IARF_Policy_Decision ? $decision->reason() : 'policy_unavailable',
                'policy_version'=> $decision instanceof IARF_Policy_Decision ? $decision->policy_version() : '',
                'result'        => 'deny',
            ] );
        }
        return new WP_Error( 'socket_authorization_denied', 'Thread authorization was denied.', [ 'status' => 403 ] );
    }

    return rest_ensure_response( [
        'allowed'        => true,
        'expires_in'     => 30,
        'policy_version' => $decision->policy_version(),
        'token_version'  => (int) $payload['ver'],
    ] );
}

/**
 * Tells the relay whether a member is listed as online and whether the member sends read receipts. The relay asks
 * when a member connects and again when the member changes either switch, so the change applies at once.
 */
function iarf_rest_socket_presence( $request ) {
    $params = $request->get_json_params();
    if (
        ! is_array( $params )
        || array_diff( array_keys( $params ), [ 'user_id' ] ) !== []
        || ! is_int( $params['user_id'] ?? null )
        || $params['user_id'] <= 0
    ) {
        return new WP_Error( 'socket_presence_denied', 'Presence was not answered.', [ 'status' => 400 ] );
    }
    return rest_ensure_response( [
        'shows_online'   => iarf_member_shows_online( $params['user_id'] ),
        'sends_receipts' => iarf_member_sends_read_receipts( $params['user_id'] ),
    ] );
}

add_action( 'rest_api_init', function() {
    register_rest_route( 'iarf/v1', '/socket/token', [
        'methods'             => 'POST',
        'callback'            => 'iarf_rest_issue_socket_token',
        'permission_callback' => 'iarf_rest_require_approved_user',
    ] );

    register_rest_route( 'iarf/v1', '/socket/authorize-thread', [
        'methods'             => 'POST',
        'callback'            => 'iarf_rest_authorize_socket_thread',
        'permission_callback' => 'iarf_socket_service_request_permissions',
    ] );

    register_rest_route( 'iarf/v1', '/socket/presence', [
        'methods'             => 'POST',
        'callback'            => 'iarf_rest_socket_presence',
        'permission_callback' => 'iarf_socket_service_request_permissions',
    ] );
} );
