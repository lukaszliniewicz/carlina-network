<?php

/**
 * Shared comparison for the route callback agreement tests. Each route family has its own test file, because
 * the stand-ins of two families define the same WordPress functions in different ways and cannot share a process.
 *
 * A route is open to an actor only when both gates admit them: the policy kernel and the route's own permission
 * callback. A family test asks the real callbacks, over the stand-ins its neighbouring tests use, as the thirteen
 * actors of the actor matrix, and compares each answer with the kernel. A disagreement must appear in
 * tests/fixtures/route-policy-known-differences.json with its family and its reason. A new disagreement, a listed
 * one that now runs the other way, and a listed one that no longer occurs all fail the test.
 *
 * A route whose callback only checks that the account is signed in (is_user_logged_in), or admits everyone
 * (__return_true), is not checked: its handler decides. Each family records such routes once under
 * "decided_in_handler", with the handler methods. This runner checks that the record names exactly those routes
 * and that the handler methods exist.
 */

declare(strict_types=1);

require_once __DIR__ . '/route_policy_actor_matrix_fixture.php';

const ROUTE_POLICY_AGREEMENT_HANDLER_CALLBACKS = [ 'is_user_logged_in', '__return_true' ];

// The acting user for the WordPress readers the family stand-ins define. Set by the runner for each check.
$GLOBALS['route_policy_callback_user'] = 0;

if ( ! class_exists( 'WP_Error', false ) ) {
    class WP_Error {
        public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {
        }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ): bool {
        return $thing instanceof WP_Error;
    }
}

/**
 * The request the callbacks read: URL parameters by name, through ArrayAccess, get_param and get_url_params.
 */
function route_policy_agreement_request( array $url_params, string $method = 'GET' ): object {
    return new class( $url_params, $method ) implements ArrayAccess {
        private array $params;
        private string $method;

        public function __construct( array $params, string $method ) {
            $this->params = $params;
            $this->method = $method;
        }

        public function get_method(): string {
            return $this->method;
        }

        // The matrix's requests carry no body.
        public function get_json_params(): array {
            return [];
        }

        public function offsetExists( mixed $offset ): bool {
            return isset( $this->params[ $offset ] );
        }

        public function offsetGet( mixed $offset ): mixed {
            return $this->params[ $offset ] ?? null;
        }

        public function offsetSet( mixed $offset, mixed $value ): void {
        }

        public function offsetUnset( mixed $offset ): void {
        }

        public function get_param( string $name ) {
            return $this->params[ $name ] ?? null;
        }

        public function get_params(): array {
            return $this->params;
        }

        // The matrix's requests carry no headers: a token header is never sent.
        public function get_header( string $name ) {
            return null;
        }

        public function get_url_params(): array {
            return $this->params;
        }
    };
}

/**
 * A callback's result as WordPress reads it: an error or a false value refuses, anything else admits.
 */
function route_policy_agreement_answer( mixed $result ): bool {
    return ! is_wp_error( $result ) && (bool) $result;
}

function route_policy_agreement_inventory(): IARF_Route_Policy_Inventory {
    return IARF_Route_Policy_Inventory::from_file(
        dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
    );
}

/**
 * @return array<string,mixed>
 */
function route_policy_agreement_known(): array {
    return json_decode(
        (string) file_get_contents( dirname( __DIR__, 2 ) . '/tests/fixtures/route-policy-known-differences.json' ),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
}

/**
 * Compare one family's callbacks with the kernel, and its handler records with the inventory, then report.
 * Exits with status 1 and names each problem when the list does not explain the family.
 *
 * @param string                               $family    The family name the list uses in its "family" fields.
 * @param callable(array<string,mixed>):bool   $in_family Selects the family's inventory entries.
 * @param array<string,callable(object):mixed> $answers   The real callbacks by "Class::method", called with the
 *                                                        request. They read the acting user from
 *                                                        $GLOBALS['route_policy_callback_user'].
 * @param string[]                             $login_closures "METHOD path" routes whose callback is an anonymous
 *                                                        closure that only checks sign-in. The family reads the
 *                                                        registration and lists them here; they count as decided
 *                                                        in the handler, not as checked.
 * @param array<string,callable(object):mixed> $closure_answers "METHOD path" routes whose callback is an anonymous
 *                                                        closure the family compares: the family copies the closure's
 *                                                        body from its registration and checks it like a named callback.
 */
function route_policy_agreement_run( string $family, callable $in_family, array $answers, array $login_closures = [], array $closure_answers = [] ): void {
    $inventory = route_policy_agreement_inventory();
    $known = route_policy_agreement_known();
    $actors = route_policy_actor_matrix_actors();
    $login_closures = array_flip( $login_closures );
    $failures = [];

    // Each route and actor is listed at most once in the whole file, whichever family it belongs to.
    $listed = [];
    foreach ( $known['differences'] as $difference ) {
        foreach ( $difference['routes'] as $route ) {
            foreach ( str_split( (string) $difference['actors'] ) as $code ) {
                $key = $route . '|' . $code;
                if ( isset( $listed[ $key ] ) ) {
                    fwrite( STDERR, "FAIL: {$route} for actor {$code} is listed twice.\n" );
                    exit( 1 );
                }
                $listed[ $key ] = $difference;
            }
        }
    }
    $family_listed = [];
    foreach ( $listed as $key => $difference ) {
        if ( ( $difference['family'] ?? '' ) === $family ) {
            $family_listed[ $key ] = $difference;
        }
    }

    $disagreements = [];
    $tested = [];
    $checked_routes = 0;
    $handled = [];
    $not_covered = [];
    foreach ( $inventory->entries() as $entry ) {
        if ( ! $in_family( $entry ) ) {
            continue;
        }
        $callback = (string) $entry['permission_callback'];
        if ( in_array( $callback, ROUTE_POLICY_AGREEMENT_HANDLER_CALLBACKS, true ) ) {
            foreach ( $entry['methods'] as $method ) {
                $handled[ $method . ' ' . $entry['path'] ] = $callback;
            }
            continue;
        }
        [ , $url_params ] = route_policy_actor_matrix_concrete( (string) $entry['path'] );
        foreach ( $entry['methods'] as $method ) {
            $route = $method . ' ' . $entry['path'];
            $request = route_policy_agreement_request( $url_params, $method );
            $call = $callback === 'Closure' ? ( $closure_answers[ $route ] ?? null ) : ( $answers[ $callback ] ?? null );
            if ( $call === null ) {
                if ( $callback === 'Closure' && isset( $login_closures[ $route ] ) ) {
                    $handled[ $route ] = $callback;
                } else {
                    $not_covered[ $callback ] = ( $not_covered[ $callback ] ?? 0 ) + 1;
                }
                continue;
            }
            ++$checked_routes;
            foreach ( $actors as $code => $actor ) {
                $kernel = route_policy_actor_matrix_admits( $entry, $actor['user'], $url_params );
                $GLOBALS['route_policy_callback_user'] = $actor['user'];
                $answer = route_policy_agreement_answer( $call( $request ) );
                $tested[ $route . '|' . $code ] = true;
                if ( $kernel === $answer ) {
                    continue;
                }
                $disagreements[ $route . '|' . $code ] = [
                    'route'    => $route,
                    'actor'    => $code,
                    'callback' => $callback,
                    'kernel'   => $kernel ? 'admits' : 'refuses',
                    'answer'   => $answer ? 'admits' : 'refuses',
                ];
            }
        }
    }
    $GLOBALS['route_policy_callback_user'] = 0;

    foreach ( $disagreements as $key => $found ) {
        if ( ! isset( $family_listed[ $key ] ) ) {
            $failures[] = sprintf(
                '  new: %s, actor %s: the kernel %s, the callback %s (%s)',
                $found['route'],
                $found['actor'],
                $found['kernel'],
                $found['answer'],
                $found['callback']
            );
            continue;
        }
        $difference = $family_listed[ $key ];
        if ( ( $difference['kernel'] ?? '' ) !== $found['kernel'] || ( $difference['callback_answer'] ?? '' ) !== $found['answer'] ) {
            $failures[] = sprintf(
                '  listed with another direction: %s, actor %s: the kernel %s, the callback %s',
                $found['route'],
                $found['actor'],
                $found['kernel'],
                $found['answer']
            );
        }
    }
    foreach ( $family_listed as $key => $difference ) {
        [ $route, $code ] = explode( '|', $key, 2 );
        if ( isset( $disagreements[ $key ] ) ) {
            continue;
        }
        if ( ! isset( $tested[ $key ] ) ) {
            $failures[] = "  listed for this family, but the family does not test it: {$route}, actor {$code}";
            continue;
        }
        $failures[] = "  no longer differs, remove it from the list: {$route}, actor {$code}";
    }

    $decided = [];
    foreach ( $known['decided_in_handler'] as $record ) {
        if ( ( $record['family'] ?? '' ) !== $family ) {
            continue;
        }
        foreach ( $record['handlers'] as $handler ) {
            [ $class, $method ] = array_pad( explode( '::', (string) $handler, 2 ), 2, '' );
            if ( ! method_exists( $class, $method ) ) {
                $failures[] = "  handler named in the list does not exist: {$handler}";
            }
        }
        foreach ( $record['routes'] as $route ) {
            if ( isset( $decided[ $route ] ) ) {
                $failures[] = "  decided in the handler, listed twice: {$route}";
            }
            $decided[ $route ] = array_map( 'strval', (array) $record['callbacks'] );
        }
    }
    foreach ( $handled as $route => $callback ) {
        if ( ! isset( $decided[ $route ] ) ) {
            $failures[] = "  decided in the handler, not recorded: {$route} ({$callback})";
        } elseif ( ! in_array( $callback, $decided[ $route ], true ) ) {
            $failures[] = "  decided in the handler, recorded with another callback: {$route} ({$callback})";
        }
    }
    foreach ( $decided as $route => $callback ) {
        if ( ! isset( $handled[ $route ] ) ) {
            $failures[] = "  recorded as decided in the handler, but no longer is: {$route}";
        }
    }

    if ( $failures !== [] ) {
        fwrite( STDERR, "FAIL: the {$family} route callbacks and the kernel disagree in ways the list does not explain:\n" );
        fwrite( STDERR, implode( "\n", $failures ) . "\n" );
        fwrite( STDERR, "Explain each difference in tests/fixtures/route-policy-known-differences.json, or change the route's gate.\n" );
        exit( 1 );
    }

    foreach ( $not_covered as $callback => $count ) {
        fwrite( STDOUT, "  not covered here: {$count} route method(s) use {$callback}\n" );
    }
    fwrite(
        STDOUT,
        "{$family}: {$checked_routes} route methods checked against the kernel, " . count( $disagreements )
        . ' listed differences; ' . count( $handled ) . " route methods decided in the handler.\n"
    );
}
