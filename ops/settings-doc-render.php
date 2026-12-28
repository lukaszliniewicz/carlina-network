<?php

/**
 * Renders docs/SETTINGS.md from the code: every IARF_ constant the plugin defines or reads, with what
 * ops/settings-constants.php says about it, and the values that inc/site-values.php sets through filters.
 *
 * ops/build-settings-doc.php writes the page. tests/settings_doc_contract_test.php fails while the committed page
 * differs from this rendering, or while the code and ops/settings-constants.php disagree.
 */

require_once __DIR__ . '/extending-doc-render.php';

/** Whether a name is an IARF_ constant name: upper-case letters, digits and underscores. */
function settings_doc_is_name( string $name ): bool {
    return 1 === preg_match( '/^IARF_[A-Z][A-Z0-9_]*$/', $name );
}

/** The index of the nearest token before $from that is not whitespace or a comment, or null. */
function settings_doc_previous( array $tokens, int $from ): ?int {
    for ( $i = $from; $i >= 0; $i-- ) {
        if ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
            continue;
        }
        return $i;
    }
    return null;
}

/** Whether the call whose opening parenthesis is at $paren is define(). */
function settings_doc_calls_define( array $tokens, int $paren ): bool {
    $name = settings_doc_previous( $tokens, $paren - 1 );
    return $name !== null && is_array( $tokens[ $name ] ) && $tokens[ $name ][0] === T_STRING && $tokens[ $name ][1] === 'define';
}

/**
 * Where the plugin's code defines or reads each IARF_ constant. The plugin's own tests and tools are left out: they are
 * not part of the running plugin.
 *
 * @return array<string, array{defined: string[], read: string[]}> The files that define or read each constant, sorted.
 */
function settings_doc_constants( string $plugin_dir ): array {
    $found = [];
    $not_a_read_before = [ T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_CONST, T_FUNCTION, T_NEW, T_USE, T_NAMESPACE ];
    $record = static function ( string $name, string $kind, string $location ) use ( &$found ): void {
        $found[ $name ] ??= [ 'defined' => [], 'read' => [] ];
        $found[ $name ][ $kind ][] = $location;
    };

    foreach ( extending_doc_files( $plugin_dir ) as $file ) {
        $where = substr( $file, strlen( rtrim( $plugin_dir, '/' ) ) + 1 );
        if ( str_starts_with( $where, 'tests/' ) || str_starts_with( $where, 'tools/' ) || str_contains( $where, '/tests/' ) ) {
            continue;
        }
        $tokens = token_get_all( (string) file_get_contents( $file ) );
        $stack = [];
        $pending_class = false;
        foreach ( $tokens as $i => $token ) {
            if ( $token === '{' ) {
                $stack[] = $pending_class;
                $pending_class = false;
                continue;
            }
            if ( $token === '}' ) {
                array_pop( $stack );
                continue;
            }
            if ( $token === ';' ) {
                $pending_class = false;
                continue;
            }
            if ( ! is_array( $token ) ) {
                continue;
            }
            $previous = settings_doc_previous( $tokens, $i - 1 );
            $previous_id = $previous === null ? null : ( is_array( $tokens[ $previous ] ) ? $tokens[ $previous ][0] : $tokens[ $previous ] );
            if ( in_array( $token[0], [ T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ], true ) && $previous_id !== T_DOUBLE_COLON ) {
                $pending_class = true;
                continue;
            }
            $next = extending_doc_next( $tokens, $i + 1 );
            $next_token = $next === null ? null : $tokens[ $next ];
            $in_class = in_array( true, $stack, true );

            // const IARF_NAME = ... at the top level of a file.
            if ( $token[0] === T_CONST && ! $in_class && is_array( $next_token ) && $next_token[0] === T_STRING && settings_doc_is_name( $next_token[1] ) ) {
                $record( $next_token[1], 'defined', $where );
                continue;
            }
            // define( 'IARF_NAME', ... )
            if ( $token[0] === T_STRING && $token[1] === 'define' && $next_token === '(' ) {
                $argument = extending_doc_next( $tokens, $next + 1 );
                if ( $argument !== null && is_array( $tokens[ $argument ] ) && $tokens[ $argument ][0] === T_CONSTANT_ENCAPSED_STRING ) {
                    $name = substr( $tokens[ $argument ][1], 1, -1 );
                    if ( settings_doc_is_name( $name ) ) {
                        $record( $name, 'defined', $where );
                    }
                }
                continue;
            }
            // 'IARF_NAME' as a string: defined(), constant(), a class constant that names it, a map of names.
            if ( $token[0] === T_CONSTANT_ENCAPSED_STRING ) {
                $name = substr( $token[1], 1, -1 );
                $is_define_name = $previous_id === '(' && settings_doc_calls_define( $tokens, $previous );
                if ( settings_doc_is_name( $name ) && ! $is_define_name ) {
                    $record( $name, 'read', $where );
                }
                continue;
            }
            // IARF_NAME used as a constant: not a call, not a label, not a class constant.
            if ( $token[0] === T_STRING && settings_doc_is_name( $token[1] ) ) {
                if ( $next_token === '(' ) {
                    continue;
                }
                if ( is_array( $next_token ) && $next_token[0] === T_DOUBLE_COLON ) {
                    continue;
                }
                if ( in_array( $previous_id, $not_a_read_before, true ) ) {
                    continue;
                }
                $record( $token[1], 'read', $where );
            }
        }
    }

    ksort( $found );
    foreach ( $found as $name => $where ) {
        $defined = array_values( array_unique( $where['defined'] ) );
        $read = array_values( array_unique( $where['read'] ) );
        sort( $defined );
        sort( $read );
        $found[ $name ]['defined'] = $defined;
        $found[ $name ]['read'] = $read;
    }
    return $found;
}

/**
 * The constants that the secret provider reads, with the purpose each one serves.
 *
 * @return array<string, string> Constant => purpose.
 */
function settings_doc_provider_constants( string $plugin_dir ): array {
    $source = (string) file_get_contents( $plugin_dir . '/inc/integrations/class-secret-provider.php' );
    if ( ! preg_match( '~PURPOSES\s*=\s*\[(.*?)\];~s', $source, $block ) ) {
        return [];
    }
    preg_match_all( "~'([a-z_]+)'\s*=>\s*'(IARF_[A-Z0-9_]+)'~", $block[1], $pairs, PREG_SET_ORDER );
    $map = [];
    foreach ( $pairs as $pair ) {
        $map[ $pair[2] ] = $pair[1];
    }
    return $map;
}

/**
 * The filters of inc/site-values.php: one row for each function whose comment names a filter.
 *
 * @return list<array{function: string, used_for: string, filter: string, default: string}>
 */
function settings_doc_site_values( string $plugin_dir ): array {
    $tokens = token_get_all( (string) file_get_contents( $plugin_dir . '/inc/site-values.php' ) );
    $rows = [];
    foreach ( $tokens as $i => $token ) {
        if ( ! is_array( $token ) || $token[0] !== T_FUNCTION ) {
            continue;
        }
        $name_at = extending_doc_next( $tokens, $i + 1 );
        if ( $name_at === null || ! is_array( $tokens[ $name_at ] ) || $tokens[ $name_at ][0] !== T_STRING ) {
            continue;
        }
        $before = $i - 1;
        while ( $before >= 0 && is_array( $tokens[ $before ] ) && $tokens[ $before ][0] === T_WHITESPACE ) {
            $before--;
        }
        if ( $before < 0 || ! is_array( $tokens[ $before ] ) || $tokens[ $before ][0] !== T_DOC_COMMENT ) {
            continue;
        }
        $text = (string) preg_replace( '~^\s*(?:/\*\*|\*/|\*)\s?~m', '', $tokens[ $before ][1] );
        $text = trim( (string) preg_replace( '~\s+~', ' ', $text ) );
        if ( ! preg_match( '~Filter:\s*`([^`]+)`~', $text, $filter ) ) {
            continue;
        }
        $used_for = preg_match( '~Needed by:\s*(.*?)\.?\s*Filter:~', $text, $needed ) ? trim( $needed[1] ) : '';
        $default = preg_match( '~Default:\s*(.*?)(?:\s@\w+.*)?$~', $text, $found_default ) ? ucfirst( rtrim( trim( $found_default[1] ), '.' ) ) : '';
        $rows[] = [
            'function' => $tokens[ $name_at ][1],
            'used_for' => $used_for,
            'filter' => $filter[1],
            'default' => $default,
        ];
    }
    return $rows;
}

/** One Markdown table cell: no line breaks and no pipes. */
function settings_doc_cell( string $text ): string {
    return str_replace( [ "\r", "\n", '|' ], [ '', ' ', '/' ], trim( $text ) );
}

/** The first file that defines or reads a constant, and how many more there are. */
function settings_doc_where( array $locations ): string {
    if ( $locations === [] ) {
        return '';
    }
    $first = '`' . $locations[0] . '`';
    $more = count( $locations ) - 1;
    return $more > 0 ? "{$first} and {$more} more" : $first;
}

/**
 * @param string $plugin_dir The plugin directory, without a trailing slash.
 */
function settings_doc_render( string $plugin_dir ): string {
    $described = require __DIR__ . '/settings-constants.php';
    $code = settings_doc_constants( $plugin_dir );
    $provider = settings_doc_provider_constants( $plugin_dir );

    $site = [];
    $secret = [];
    $network = [];
    foreach ( $code as $name => $where ) {
        $entry = $described[ $name ] ?? [
            'group' => $where['defined'] !== [] ? 'network' : 'site',
            'meaning' => 'Not described yet: see ops/settings-constants.php.',
            'default' => 'Not described yet.',
        ];
        if ( $where['defined'] !== [] || ( $entry['group'] ?? '' ) === 'network' ) {
            $network[ $name ] = $entry;
        } elseif ( ! empty( $entry['secret'] ) ) {
            $secret[ $name ] = $entry;
        } else {
            $site[ $name ] = $entry;
        }
    }

    $out = [];
    $out[] = '# Settings';
    $out[] = '';
    $out[] = 'This page lists the IARF_ constants that the Network reads or defines, and the values a site sets through filters.';
    $out[] = 'It is generated from the code by `php ops/build-settings-doc.php`: `ops/settings-doc-render.php` finds each constant and';
    $out[] = 'where it is read, and `ops/settings-constants.php` says what it is for. `tests/settings_doc_contract_test.php` fails when';
    $out[] = 'the code reads a constant that the page does not describe.';
    $out[] = '';
    $out[] = 'A site sets a constant in `wp-config.php`, above the line that loads WordPress, as `define( \'IARF_NAME\', value );`.';
    $out[] = 'A constant that is not set keeps the default in the table.';
    $out[] = '';

    $out[] = '## Settings the site sets';
    $out[] = '';
    $out[] = '| Constant | What it does | Default | Read in |';
    $out[] = '|---|---|---|---|';
    foreach ( $site as $name => $entry ) {
        $out[] = '| `' . $name . '` | ' . settings_doc_cell( $entry['meaning'] ) . ' | ' . settings_doc_cell( $entry['default'] ?? '' ) . ' | ' . settings_doc_where( $code[ $name ]['read'] ) . ' |';
    }
    $out[] = '';

    $out[] = '## Secrets';
    $out[] = '';
    $out[] = 'The page never shows a value. Secrets are set in the same way as the settings above.';
    $out[] = 'The secrets that the secret provider reads (its list is in `inc/integrations/class-secret-provider.php`) take two companions:';
    $out[] = '`NAME_NEXT` holds the next value while the secret is rotated, and `NAME_KEY_ID` and `NAME_NEXT_KEY_ID` name the key:';
    $out[] = 'letters, digits and `_.:-`, up to 128 characters, by default the purpose, the environment type and the slot, joined by hyphens.';
    $out[] = 'A value shorter than 32 bytes counts as not set. A feature that needs a secret the provider does not hold answers with the';
    $out[] = 'error `integration_not_configured` (HTTP 503).';
    $out[] = '';
    $out[] = '| Constant | What it is | Default | Read through the secret provider | Read in |';
    $out[] = '|---|---|---|---|---|';
    foreach ( $secret as $name => $entry ) {
        $via = isset( $provider[ $name ] ) ? 'yes, as `' . $provider[ $name ] . '`' : 'no';
        $out[] = '| `' . $name . '` | ' . settings_doc_cell( $entry['meaning'] ) . ' | ' . settings_doc_cell( $entry['default'] ?? '' ) . ' | ' . $via . ' | ' . settings_doc_where( $code[ $name ]['read'] ) . ' |';
    }
    $out[] = '';

    $out[] = '## Values set by a filter';
    $out[] = '';
    $out[] = 'Some values are not constants. Each is one filter with a neutral default, listed in `inc/site-values.php`. The site sets its own';
    $out[] = 'value by adding to the filter, in a must-use plugin or a plugin of its own. This table is taken from the comments of that file.';
    $out[] = '';
    $out[] = '| Function | Used for | Filter | Default |';
    $out[] = '|---|---|---|---|';
    foreach ( settings_doc_site_values( $plugin_dir ) as $row ) {
        $used_for = $row['used_for'] !== '' ? ucfirst( $row['used_for'] ) : '';
        $out[] = '| `' . $row['function'] . '()` | ' . settings_doc_cell( $used_for ) . ' | `' . $row['filter'] . '` | ' . settings_doc_cell( $row['default'] ) . ' |';
    }
    $out[] = '';

    $out[] = '## Constants the Network defines for itself';
    $out[] = '';
    $out[] = 'The site does not set these. They are listed because the code reads them.';
    $out[] = '';
    $out[] = '| Constant | What it is | Defined in |';
    $out[] = '|---|---|---|';
    foreach ( $network as $name => $entry ) {
        $defined = $code[ $name ]['defined'] !== [] ? $code[ $name ]['defined'] : $code[ $name ]['read'];
        $out[] = '| `' . $name . '` | ' . settings_doc_cell( $entry['meaning'] ) . ' | `' . $defined[0] . '` |';
    }

    return implode( "\n", $out ) . "\n";
}
