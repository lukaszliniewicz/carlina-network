<?php
/**
 * A small, honest hook registry for the translation work notification
 * test. Like WordPress, each listener receives only its accepted number
 * of arguments, in order: a listener registered for one argument gets
 * only the first, so a wrong argument count cannot hide behind a stub
 * that passes everything (the failure mode behind LOC-04f4).
 */
if ( ! function_exists( 'translation_work_fixture_listeners' ) ) {
    function translation_work_fixture_listeners( string $tag, string $kind = 'action' ): array {
        $registry = $GLOBALS['translation_work_hook_registry'] ?? [];
        $listeners = $registry[ $kind ][ $tag ] ?? [];
        usort( $listeners, static fn( $a, $b ) => $a[0] <=> $b[0] );
        return $listeners;
    }
}

if ( ! function_exists( 'add_action' ) ) {
    function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ): void {
        $GLOBALS['translation_work_hook_registry']['action'][ (string) $tag ][] = [ (int) $priority, (int) $accepted_args, $callback ];
    }
}

if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ): void {
        $GLOBALS['translation_work_hook_registry']['filter'][ (string) $tag ][] = [ (int) $priority, (int) $accepted_args, $callback ];
    }
}

if ( ! function_exists( 'remove_filter' ) ) {
    function remove_filter( $tag, $callback, $priority = 10 ): bool {
        $listeners = $GLOBALS['translation_work_hook_registry']['filter'][ (string) $tag ] ?? [];
        $GLOBALS['translation_work_hook_registry']['filter'][ (string) $tag ] = array_values( array_filter(
            $listeners,
            static fn( $listener ) => !( $listener[0] === (int) $priority && $listener[2] === $callback )
        ) );
        return true;
    }
}

if ( ! function_exists( 'remove_action' ) ) {
    function remove_action( $tag, $callback, $priority = 10 ): bool {
        $listeners = $GLOBALS['translation_work_hook_registry']['action'][ (string) $tag ] ?? [];
        $GLOBALS['translation_work_hook_registry']['action'][ (string) $tag ] = array_values( array_filter(
            $listeners,
            static fn( $listener ) => !( $listener[0] === (int) $priority && $listener[2] === $callback )
        ) );
        return true;
    }
}

if ( ! function_exists( 'do_action' ) ) {
    function do_action( $tag, ...$args ): void {
        foreach ( translation_work_fixture_listeners( (string) $tag, 'action' ) as [ $priority, $accepted_args, $callback ] ) {
            unset( $priority );
            call_user_func_array( $callback, array_slice( $args, 0, max( 0, $accepted_args ) ) );
        }
    }
}

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $tag, $value = null, ...$args ) {
        $passed = [ $value, ...$args ];
        foreach ( translation_work_fixture_listeners( (string) $tag, 'filter' ) as [ $priority, $accepted_args, $callback ] ) {
            unset( $priority );
            $value = call_user_func_array( $callback, array_slice( $passed, 0, max( 0, $accepted_args ) ) );
            $passed[0] = $value;
        }
        return $value;
    }
}

if ( ! function_exists( 'has_action' ) ) {
    function has_action( $tag, $callback = false ) {
        foreach ( translation_work_fixture_listeners( (string) $tag, 'action' ) as $listener ) {
            if ( false === $callback || $listener[2] === $callback ) return true;
        }
        return false;
    }
}
