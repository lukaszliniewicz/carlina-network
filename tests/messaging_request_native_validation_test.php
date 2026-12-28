<?php
/**
 * Run inside a loaded WordPress CLI: wp eval-file <this file>.
 * Exercises native REST validation and sanitization with registered route args.
 * A service spy prevents message reads, read-state changes and message sends.
 */

if ( ! defined( 'WP_CLI' ) || WP_CLI !== true || ! class_exists( 'WP_REST_Request' ) ) {
    throw new RuntimeException( 'Run this integration test inside WordPress CLI.' );
}

$thread_endpoint = null;
foreach ( rest_get_server()->get_routes()['/iarf/v1/messages/thread/(?P<id>\d+)'] ?? [] as $endpoint ) {
    if ( is_array( $endpoint ) && ! empty( $endpoint['methods']['GET'] ) ) {
        $thread_endpoint = $endpoint;
        break;
    }
}
if ( ! is_array( $thread_endpoint ) ) {
    throw new RuntimeException( 'The conversation GET route is not registered.' );
}

$service = new class extends IARF_Messaging_Service {
    public $requests = [];

    public function get_single_thread( $thread_id, $user_id, $before_id = 0 ) {
        $this->requests[] = [ $thread_id, $user_id, $before_id ];
        return [ 'thread_id' => $thread_id, 'before_id' => $before_id ];
    }
};
$controller = new IARF_Messaging_Controller( $service );
$cases = [
    'latest_omitted' => [ [], 0 ],
    'latest_browser_query' => [ [ 'before_id' => '0' ], 0 ],
    'latest_integer_zero' => [ [ 'before_id' => 0 ], 0 ],
    'older_query' => [ [ 'before_id' => '24' ], 24 ],
    'older_integer' => [ [ 'before_id' => 24 ], 24 ],
    'negative_query' => [ [ 'before_id' => '-1' ], null ],
    'negative_integer' => [ [ 'before_id' => -1 ], null ],
    'fractional_query' => [ [ 'before_id' => '1.5' ], null ],
    'nonnumeric_query' => [ [ 'before_id' => 'abc' ], null ],
    'array_query' => [ [ 'before_id' => [ '0' ] ], null ],
];
$previous_get = $_GET;
$results = [];
$passed = true;
try {
    // A global query must not override the request's own cursor or its absence.
    $_GET['before_id'] = '900';
    foreach ( $cases as $name => [ $query, $expected_cursor ] ) {
        $request = new WP_REST_Request( 'GET', '/iarf/v1/messages/thread/73' );
        $request->set_url_params( [ 'id' => '73' ] );
        $request->set_query_params( $query );
        $request->set_attributes( $thread_endpoint );
        $error = $request->has_valid_params();
        if ( ! is_wp_error( $error ) ) $error = $request->sanitize_params();
        $calls_before = count( $service->requests );
        if ( is_wp_error( $error ) ) {
            $status = (int) ( $error->get_error_data()['status'] ?? 0 );
            $case_passed = $expected_cursor === null && $status === 400;
            $results[ $name ] = [ 'passed' => $case_passed, 'status' => $status, 'code' => $error->get_error_code() ];
        } else {
            $response = $controller->get_single_thread( $request );
            $case_passed = $expected_cursor !== null
                && $response === [ 'thread_id' => 73, 'before_id' => $expected_cursor ]
                && count( $service->requests ) === $calls_before + 1;
            $results[ $name ] = [ 'passed' => $case_passed, 'status' => 200, 'cursor' => $response['before_id'] ];
        }
        $passed = $passed && $case_passed;
    }
} finally {
    $_GET = $previous_get;
}
echo wp_json_encode( [ 'passed' => $passed, 'cases' => $results, 'real_message_service_calls' => 0 ] ) . "\n";
if ( ! $passed ) exit( 1 );
