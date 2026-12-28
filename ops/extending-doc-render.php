<?php

/**
 * Renders docs/EXTENDING.md from the code: every filter and action whose name starts with `iarf_`, with the
 * comment written above its call, and the names in ops/extension-seams.php.
 *
 * ops/build-extending-doc.php writes the page; tests/extension_contract_test.php fails while the committed page
 * differs from this rendering, so a hook added without a rebuild cannot pass.
 */

/**
 * The PHP files of the plugin that the page reads: the plugin's own code, without vendored or built files.
 *
 * @return string[]
 */
function extending_doc_files( string $plugin_dir ): array {
    $skip = [ 'vendor', 'node_modules', 'assets', 'languages', 'build' ];
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator( $plugin_dir, FilesystemIterator::SKIP_DOTS ),
            static fn( SplFileInfo $file ): bool => $file->isDir() ? ! in_array( $file->getFilename(), $skip, true ) : $file->getExtension() === 'php'
        )
    );
    foreach ( $iterator as $file ) {
        $files[] = $file->getPathname();
    }
    sort( $files );
    return $files;
}

/**
 * The hook calls of the plugin with literal names starting `iarf_`.
 *
 * @return array{filter: array<string,array{file:string,summary:string,internal:bool}>, action: array<string,array{file:string,summary:string,internal:bool}>}
 */
function extending_doc_hooks( string $plugin_dir ): array {
    $files = extending_doc_files( $plugin_dir );
    $constants = extending_doc_class_constants( $files );
    $hooks = [ 'filter' => [], 'action' => [] ];
    foreach ( $files as $file ) {
        $tokens = token_get_all( (string) file_get_contents( $file ) );
        $count = count( $tokens );
        $class = null;
        for ( $i = 0; $i < $count; $i++ ) {
            if ( is_array( $tokens[ $i ] ) && $tokens[ $i ][0] === T_CLASS ) {
                $class = extending_doc_declared_class( $tokens, $i ) ?? $class;
                continue;
            }
            if ( ! is_array( $tokens[ $i ] ) || $tokens[ $i ][0] !== T_STRING ) continue;
            $function = $tokens[ $i ][1];
            if ( $function !== 'apply_filters' && $function !== 'do_action' ) continue;
            $next = extending_doc_next( $tokens, $i + 1 );
            if ( $next === null || $tokens[ $next ] !== '(' ) continue;
            $name_at = extending_doc_next( $tokens, $next + 1 );
            $name = $name_at === null ? null : extending_doc_hook_name( $tokens, $name_at, $class, $constants );
            if ( $name === null || ! str_starts_with( $name, 'iarf_' ) ) continue;
            $kind = $function === 'apply_filters' ? 'filter' : 'action';
            $comment = extending_doc_comment_above( $tokens, $i );
            $known = $hooks[ $kind ][ $name ] ?? null;
            // A hook can be called in several places: the first call that has a comment describes it, and a hook
            // is internal only when every call of it is marked @internal.
            $internal = ( $known === null || $known['internal'] ) && $comment['internal'];
            if ( $known === null || ( $known['summary'] === '' && $comment['summary'] !== '' ) ) {
                $hooks[ $kind ][ $name ] = [
                    'file' => substr( $file, strlen( rtrim( $plugin_dir, '/' ) ) + 1 ),
                    'summary' => $comment['summary'],
                    'internal' => $internal,
                ];
            } else {
                $hooks[ $kind ][ $name ]['internal'] = $internal;
            }
        }
    }
    foreach ( [ 'filter', 'action' ] as $kind ) {
        // A hook marked @internal serves the Network's own code and tests, so the page leaves it out.
        $hooks[ $kind ] = array_filter( $hooks[ $kind ], static fn( array $hook ): bool => ! $hook['internal'] );
        ksort( $hooks[ $kind ] );
    }
    return $hooks;
}

/** The name of the class that a T_CLASS token declares, or null for an anonymous class. */
function extending_doc_declared_class( array $tokens, int $at ): ?string {
    $name_at = extending_doc_next( $tokens, $at + 1 );
    return $name_at !== null && is_array( $tokens[ $name_at ] ) && $tokens[ $name_at ][0] === T_STRING ? $tokens[ $name_at ][1] : null;
}

/**
 * The string constants each class declares, by class, so that a hook named by a class constant resolves to its value.
 *
 * @return array<string, array<string, string>>
 */
function extending_doc_class_constants( array $files ): array {
    $constants = [];
    foreach ( $files as $file ) {
        $tokens = token_get_all( (string) file_get_contents( $file ) );
        $class = null;
        foreach ( $tokens as $i => $token ) {
            if ( is_array( $token ) && $token[0] === T_CLASS ) {
                $class = extending_doc_declared_class( $tokens, $i ) ?? $class;
                continue;
            }
            if ( $class === null || ! is_array( $token ) || $token[0] !== T_CONST ) continue;
            $name_at = extending_doc_next( $tokens, $i + 1 );
            $equals_at = $name_at === null ? null : extending_doc_next( $tokens, $name_at + 1 );
            $value_at = $equals_at === null ? null : extending_doc_next( $tokens, $equals_at + 1 );
            if ( $name_at === null || ! is_array( $tokens[ $name_at ] ) || $tokens[ $name_at ][0] !== T_STRING ) continue;
            if ( $value_at === null || $tokens[ $equals_at ] !== '=' || ! is_array( $tokens[ $value_at ] ) || $tokens[ $value_at ][0] !== T_CONSTANT_ENCAPSED_STRING ) continue;
            $constants[ $class ][ $tokens[ $name_at ][1] ] = substr( $tokens[ $value_at ][1], 1, -1 );
        }
    }
    return $constants;
}

/**
 * The hook a call names: a string literal, or a class constant written as self::NAME, static::NAME or Class::NAME,
 * which resolves to the value the plugin gives it. Null when the call names no hook this can read.
 */
function extending_doc_hook_name( array $tokens, int $at, ?string $class, array $constants ): ?string {
    $token = $tokens[ $at ];
    if ( is_array( $token ) && $token[0] === T_CONSTANT_ENCAPSED_STRING ) return substr( $token[1], 1, -1 );
    if ( ! is_array( $token ) || ! in_array( $token[0], [ T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ], true ) ) return null;
    $colon = extending_doc_next( $tokens, $at + 1 );
    $constant_at = $colon === null ? null : extending_doc_next( $tokens, $colon + 1 );
    if ( $colon === null || ! is_array( $tokens[ $colon ] ) || $tokens[ $colon ][0] !== T_DOUBLE_COLON ) return null;
    if ( $constant_at === null || ! is_array( $tokens[ $constant_at ] ) ) return null;
    $parts = explode( '\\', $token[1] );
    $owner = end( $parts );
    if ( in_array( strtolower( $owner ), [ 'self', 'static' ], true ) ) $owner = $class;
    if ( $owner === null ) return null;
    return $constants[ $owner ][ $tokens[ $constant_at ][1] ] ?? null;
}

/** The index of the next token that is not whitespace or a comment. */
function extending_doc_next( array $tokens, int $from ): ?int {
    for ( $i = $from, $count = count( $tokens ); $i < $count; $i++ ) {
        if ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) continue;
        return $i;
    }
    return null;
}

/**
 * The first sentence of the comment above the statement that holds the call, and whether that comment marks the hook
 * as @internal. The comment read is the one nearest the statement. Line comments on adjacent lines are read as one note,
 * so a note written over several lines is not cut to its last line. The summary is empty when there is no comment.
 *
 * @return array{summary:string,internal:bool}
 */
function extending_doc_comment_above( array $tokens, int $at ): array {
    $boundary = -1;
    for ( $i = $at - 1; $i >= 0; $i-- ) {
        if ( $tokens[ $i ] === ';' || $tokens[ $i ] === '{' || $tokens[ $i ] === '}' ) {
            $boundary = $i;
            break;
        }
    }
    $comments = [];
    for ( $i = $boundary + 1; $i < $at; $i++ ) {
        $token = $tokens[ $i ];
        if ( is_array( $token ) && in_array( $token[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ) {
            $comments[] = $token;
            continue;
        }
        if ( is_array( $token ) && $token[0] === T_WHITESPACE ) continue;
        break;
    }
    if ( $comments === [] ) return [ 'summary' => '', 'internal' => false ];

    $group = [ array_pop( $comments ) ];
    if ( ! str_starts_with( $group[0][1], '/*' ) ) {
        while ( $comments !== [] ) {
            $line = end( $comments );
            if ( str_starts_with( $line[1], '/*' ) || $line[2] + 1 !== $group[0][2] ) break;
            array_unshift( $group, array_pop( $comments ) );
        }
    }

    $parts = [];
    foreach ( $group as $token ) {
        $part = (string) preg_replace( '~^\s*(/\*\*?|\*/|//|#)~', '', $token[1] );
        $parts[] = (string) preg_replace( '~^\s*\*\s?~m', '', $part );
    }
    $raw = implode( "\n", $parts );
    $text = preg_replace( '~\s+~', ' ', $raw );
    $text = trim( (string) preg_replace( '~@\w+.*$~s', '', trim( (string) $text ) ) );
    $dot = strpos( $text, '. ' );
    return [
        'summary' => $dot === false ? rtrim( $text, '.' ) : substr( $text, 0, $dot ),
        'internal' => str_contains( $raw, '@internal' ),
    ];
}

/**
 * @param string $plugin_dir The plugin directory, without a trailing slash.
 * @param string $main_file  The plugin's main file, which defines the version and the API number.
 */
function extending_doc_render( string $plugin_dir, string $main_file ): string {
    $main = (string) file_get_contents( $main_file );
    preg_match( "/IARF_NETWORK_VERSION',\s*'([^']+)'/", $main, $version );
    preg_match( "/IARF_NETWORK_API',\s*(\d+)/", $main, $api );
    $version_text = $version[1] ?? 'unknown';
    $api_text = $api[1] ?? 'unknown';

    $hooks = extending_doc_hooks( $plugin_dir );
    $seams = require __DIR__ . '/extension-seams.php';

    $out = [];
    $out[] = '# Extending Carlina Network';
    $out[] = '';
    $out[] = "This page lists what other plugins and themes may call: the filters and actions whose names start with `iarf_`, and the classes and functions that the Network offers to other code. The Network's version is {$version_text} and its extension API is {$api_text} (`IARF_NETWORK_VERSION` and `IARF_NETWORK_API`).";
    $out[] = '';
    $out[] = 'A name listed here keeps its meaning under the same API number. The API number changes only when a listed name is removed or changes its meaning. Any other class or function may change in any release. Check `IARF_NETWORK_API` before you depend on a name.';
    $out[] = '';
    $out[] = 'This page is generated by `php ops/build-extending-doc.php` from the code and `ops/extension-seams.php`. Rebuild it after adding a hook.';
    $out[] = '';

    $out[] = '## Names other code calls';
    $out[] = '';
    $out[] = '| Name | Kind | What it is for |';
    $out[] = '|---|---|---|---|';
    foreach ( $seams as $seam ) {
        $name = $seam['kind'] === 'action' && isset( $seam['constant'] ) ? $seam['name'] . ' (`' . $seam['constant'] . '`)' : $seam['name'];
        $out[] = "| `{$name}` | {$seam['kind']} | {$seam['summary']} |";
    }
    $out[] = '';

    foreach ( [ 'filter' => 'Filters', 'action' => 'Actions' ] as $kind => $heading ) {
        $out[] = "## {$heading}";
        $out[] = '';
        $out[] = '| Name | Where | What it is for |';
        $out[] = '|---|---|---|';
        foreach ( $hooks[ $kind ] as $name => $hook ) {
            $summary = $hook['summary'] !== '' ? $hook['summary'] : 'No description yet.';
            $out[] = "| `{$name}` | `{$hook['file']}` | {$summary} |";
        }
        $out[] = '';
    }

    return implode( "\n", $out ) . "\n";
}
