<?php
/**
 * Work that runs after the response has gone to the browser.
 *
 * Work is collected during the request and runs once, in a late shutdown action, after
 * fastcgi_finish_request() has closed the response. Where that function does not exist (command line,
 * other servers) nothing is collected: iarf_run_after_response() returns false, and the caller has to
 * queue the work instead. One shared budget covers all the work of one run.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Seconds that all the work of one after-response run may use together. */
const IARF_AFTER_RESPONSE_BUDGET_SECONDS = 20;

final class IARF_After_Response {
    /** Set by a test or a host to override whether the response can be finished; null leaves it to the server. */
    public static ?bool $available = null;

    /** @var callable[] Work collected for the shutdown run. */
    public static array $queue = [];

    /** Unix time (with microseconds) at which the shared budget runs out. */
    public static float $deadline = 0.0;
}

/**
 * Whether work can run after the response in this request.
 */
function iarf_after_response_available(): bool {
    return IARF_After_Response::$available ?? function_exists( 'fastcgi_finish_request' );
}

/**
 * Collects work to run after the response. Returns false, and keeps the work, when the response cannot be
 * finished: the caller then queues the same work for a scheduled run.
 */
function iarf_run_after_response( callable $work ): bool {
    if ( ! iarf_after_response_available() ) {
        return false;
    }
    if ( [] === IARF_After_Response::$queue ) {
        add_action( 'shutdown', 'iarf_after_response_flush', 100 );
    }
    IARF_After_Response::$queue[] = $work;
    return true;
}

/**
 * Finishes the response, then runs the collected work once, in order. Work that throws is logged without
 * the text of its error, and the next piece of work still runs.
 */
function iarf_after_response_flush(): void {
    $queue = IARF_After_Response::$queue;
    IARF_After_Response::$queue = [];
    if ( [] === $queue ) {
        return;
    }

    ignore_user_abort( true );
    if ( function_exists( 'fastcgi_finish_request' ) ) {
        fastcgi_finish_request();
    }
    iarf_after_response_set_deadline( microtime( true ) + IARF_AFTER_RESPONSE_BUDGET_SECONDS );

    foreach ( $queue as $work ) {
        try {
            $work();
        } catch ( Throwable $error ) {
            // The class and the place are enough to find the fault; the message can hold personal data.
            error_log( sprintf(
                'iarf-network: after-response work failed: %s at %s:%d',
                get_class( $error ),
                basename( $error->getFile() ),
                $error->getLine()
            ) );
        }
    }
}

/** Sets the Unix time at which the shared budget of the after-response run ends. */
function iarf_after_response_set_deadline( float $deadline ): void {
    IARF_After_Response::$deadline = $deadline;
}

/** Seconds left in the shared budget of the after-response run (zero or less when it is used up). */
function iarf_after_response_budget_left(): float {
    return IARF_After_Response::$deadline - microtime( true );
}
