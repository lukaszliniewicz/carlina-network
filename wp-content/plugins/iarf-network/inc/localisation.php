<?php
/** Network-owned locale metadata and Jed catalogue delivery. */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$iarf_network_locale_helper = __DIR__ . '/appearance-v1/locale.php';
if ( is_file( $iarf_network_locale_helper ) ) {
    require_once $iarf_network_locale_helper;
}

function iarf_network_register_locale_scripts_v1( array $handles ): void {
    if ( function_exists( 'iarf_locale_register_scripts_v1' ) ) {
        iarf_locale_register_scripts_v1( $handles, 'iarf-network', dirname( __DIR__ ) . '/languages' );
        foreach ( $handles as $handle ) {
            if ( is_string( $handle ) ) {
                iarf_network_serve_script_translations_as_file_v1( $handle );
            }
        }
    }
}

/**
 * The translation parts of the members app for a locale: the address of each part's file, versioned by the hash of the
 * file. A part without a file is left out; the app then shows English for its messages and logs one warning.
 *
 * @param string $languages_dir Folder of the compiled catalogues.
 * @param string $locale        Locale the page is in, as iarf_locale_selected_v1() names it.
 * @param string $base_url      Address of the languages folder.
 * @return array{locale: string, urls: array<string, string>}
 */
function iarf_network_translation_parts_v1( string $languages_dir, string $locale, string $base_url ): array {
    $urls = array();
    // A WordPress locale name: a language, then country or variant parts, and an @ modifier (es_419, de_DE_formal,
    // sr_RS@latin). No dots or slashes, so the name cannot leave the folder; the glob signs are escaped as well.
    if ( 1 === preg_match( '/^[a-z]{2,3}(?:_[A-Za-z0-9]+)*(?:@[A-Za-z0-9]+)?$/D', $locale ) ) {
        $pattern = rtrim( $languages_dir, '/' ) . '/iarf-network-' . addcslashes( $locale, '*?[]{}' ) . '-iarf-react-*.js';
        foreach ( glob( $pattern ) ?: array() as $path ) {
            if ( 1 !== preg_match( '/-iarf-react-([a-z]+)\.js$/', $path, $match ) ) {
                continue;
            }
            $urls[ $match[1] ] = rtrim( $base_url, '/' ) . '/' . basename( $path ) . '?ver=' . substr( (string) md5_file( $path ), 0, 12 );
        }
    }
    return array(
        'locale' => $locale,
        'urls'   => $urls,
    );
}

/**
 * Name the script handles whose catalogue this request serves as a file.
 *
 * @param string|null $handle Handle to record, or null to only read.
 * @return array<string,true>
 */
function iarf_network_script_translation_files_v1( ?string $handle = null ): array {
    static $served = array();
    if ( null !== $handle ) {
        $served[ $handle ] = true;
    }
    return $served;
}

/**
 * Keep core from inlining the catalogue of a script that has its own file.
 *
 * @param mixed $translations Translations already supplied, or null.
 * @param mixed $file         Catalogue file core would read.
 * @param mixed $handle       Script handle.
 * @param mixed $domain       Text domain.
 * @return mixed False for a served handle, otherwise the translations unchanged.
 */
function iarf_network_skip_inline_translations_v1( $translations, $file, $handle, $domain ) {
    unset( $file );
    if ( 'iarf-network' === $domain && is_string( $handle ) && isset( iarf_network_script_translation_files_v1()[ $handle ] ) ) {
        return false;
    }
    return $translations;
}

/**
 * Serve a script's catalogue as a versioned file instead of inline.
 *
 * Core prints a script's whole catalogue into every page that prints the
 * script: 370 KB for the app on a German Network page, 7.5 KB for the header
 * search on every translated page. The compile step writes the same call as a
 * file beside the JSON (translationScript in scripts/i18n.mjs); the page links
 * to it with a hash of the file in the address, so the browser keeps it until
 * it changes. Without the file (English, or a locale with no catalogue) core's
 * delivery stands. The Library does the same since 1.7.155.
 *
 * @param string $handle Registered script handle.
 * @return void
 */
function iarf_network_serve_script_translations_as_file_v1( string $handle ): void {
    if ( ! function_exists( 'iarf_locale_selected_v1' ) || ! wp_script_is( $handle, 'registered' ) ) {
        return;
    }
    $relative = 'languages/iarf-network-' . iarf_locale_selected_v1() . '-' . $handle . '.js';
    $path     = dirname( __DIR__ ) . '/' . $relative;
    $hash     = is_file( $path ) ? md5_file( $path ) : false;
    $script   = wp_scripts()->query( $handle, 'registered' );
    if ( false === $hash || ! $script instanceof _WP_Dependency ) {
        return;
    }
    $file_handle = $handle . '-i18n';
    wp_register_script( $file_handle, plugins_url( $relative, dirname( __DIR__ ) . '/iarf-network.php' ), array( 'wp-i18n' ), substr( $hash, 0, 12 ), true );
    if ( ! in_array( $file_handle, $script->deps, true ) ) {
        $script->deps[] = $file_handle;
    }
    iarf_network_script_translation_files_v1( $handle );
    add_filter( 'pre_load_script_translations', 'iarf_network_skip_inline_translations_v1', 10, 4 );
}

/**
 * The interface language the app is told to use, as a BCP 47 tag.
 *
 * A member who chose an account language keeps it. Everyone else, visitors
 * and members who never chose one, gets the request's locale:
 * get_user_locale() would return the unfiltered site locale, while
 * determine_locale() is what Site Platform sets from a language prefix and
 * what this page's translations were loaded in.
 *
 * @param WP_User|int|null $user Current user.
 * @return string
 */
function iarf_network_frontend_interface_locale( $user = null ): string {
    $user_id = $user instanceof WP_User ? (int) $user->ID : (int) $user;
    if ( $user_id < 1 && is_user_logged_in() ) {
        $user_id = get_current_user_id();
    }
    $chosen = is_user_logged_in() && $user_id > 0 && '' !== (string) get_user_meta( $user_id, 'locale', true );
    $locale = $chosen ? get_user_locale( $user_id ) : determine_locale();
    return str_replace( '_', '-', (string) $locale );
}

/**
 * Whether the app asks for activity translations: the switch is on and the
 * store's schema is the one this release installs. Read from the store's own
 * status, so the app's flag cannot fall behind a schema version again (from
 * 1.1.819 to 1.1.840 it demanded version 1 while the store was at 2, and the
 * app showed no translated post).
 *
 * @return bool
 */
function iarf_network_activity_translation_enabled(): bool {
    if ( ! class_exists( 'IARF_Activity_Translation_Schema' ) ) {
        require_once __DIR__ . '/localization/class-activity-translation-schema.php';
    }
    $status = IARF_Activity_Translation_Schema::status();
    return ! empty( $status['enabled'] );
}

/**
 * The translations workbench URL for a member's interface language, if the
 * host declares one.
 *
 * When a site declares a translations workbench (a theme may do so), the app
 * does not offer its own Translations screen there:
 * volunteers must not meet two screens for the same posts. The declaration
 * is the `iarf_network_translation_workbench_url` filter, arguments
 * `(string $url = '', string $language)`, $language a lowercase primary
 * subtag such as `pl`, or '' when the interface locale names no language,
 * returning an absolute URL string or ''. The answer is kept only as an
 * absolute http(s) URL on this host; anything else is ''.
 *
 * @param string $interface_locale The member's interface locale, as a BCP 47 tag.
 * @return string Absolute URL, or ''.
 */
function iarf_network_translation_workbench_url( string $interface_locale = '' ): string {
    $primary = strtolower( (string) strtok( $interface_locale, '_-' ) );
    $language = 1 === preg_match( '/^[a-z]{2,3}$/D', $primary ) ? $primary : '';
    /**
     * Filter the translations workbench URL offered to a member whose
     * interface language is $language ('' when it names none).
     *
     * @param mixed  $url      Absolute URL string, or '' when no workbench is declared.
     * @param string $language Lowercase primary subtag, or ''.
     */
    $url = apply_filters( 'iarf_network_translation_workbench_url', '', $language );
    if ( ! is_string( $url ) || '' === trim( $url ) ) {
        return '';
    }
    $url = esc_url_raw( trim( $url ) );
    $parts = parse_url( $url );
    $home = parse_url( home_url( '/' ) );
    if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
        || '' === (string) ( $parts['host'] ?? '' )
        || ! is_array( $home )
        || strtolower( (string) $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
        return '';
    }
    return $url;
}

/**
 * Whether a person may review translations in the Network, by the review
 * provider's own rule (its permission callback): signed in, the provider
 * ready, and staff or holding a review role in at least one served
 * language. The app's settings carry it as `translations.reviewer`, so the
 * sidebar can offer the Translations entry without reading the summary on
 * every page. The provider still decides every request; this only shapes
 * the navigation.
 *
 * @param int $user_id The person, or 0 for the signed-in one.
 */
function iarf_network_translation_reviewer( int $user_id = 0 ): bool {
    $user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
    if ( $user_id <= 0 || ! class_exists( 'IARF_Translation_Review_Provider', false ) ) {
        return false;
    }
    try {
        // Staff: a capability check, no query.
        if ( IARF_Translation_Review_Provider::is_staff( $user_id ) ) {
            return IARF_Translation_Review_Provider::ready();
        }
        // Everyone else is asked on every page load: at most one query says that
        // nothing could make them a reviewer, before any per-language read.
        if ( ! iarf_network_translation_review_candidate( $user_id ) ) {
            return false;
        }
        if ( ! IARF_Translation_Review_Provider::ready() ) {
            return false;
        }
        // As the provider's languages_for() !== [], stopping at the first language.
        foreach ( IARF_Translation_Review_Provider::served_languages() as $language ) {
            if ( null !== IARF_Translation_Review_Provider::access( $user_id, (string) $language ) ) {
                return true;
            }
        }
    } catch ( Throwable $error ) {
        return false;
    }
    return false;
}

/**
 * Whether anything could make this user a reviewer, the provider's access()
 * aside: a shared review grant (user meta, which WordPress has already read for
 * the signed-in user) or an LMS assignment (one query). Over-inclusive; the
 * provider's per-language access() decides for anyone it lets through.
 */
function iarf_network_translation_review_candidate( int $user_id ): bool {
    if ( class_exists( 'IARF_Translation_Review_V1', false ) && [] !== IARF_Translation_Review_V1::grants( $user_id ) ) {
        return true;
    }
    return class_exists( 'IARF_LMS_Translation_Access' ) && IARF_LMS_Translation_Access::may_grant_access( $user_id );
}

function iarf_network_register_locale_domain_v1(): void {
    if ( function_exists( 'iarf_locale_register_domain_v1' ) ) {
        iarf_locale_register_domain_v1( 'iarf-network', dirname( __DIR__ ) . '/languages' );
    }
}
add_action( 'init', 'iarf_network_register_locale_domain_v1', 0 );

add_action( 'init', static function() {
    load_plugin_textdomain( 'iarf-network', false, dirname( plugin_basename( dirname( __DIR__ ) . '/iarf-network.php' ) ) . '/languages' );
} );

/**
 * Drop the language flags from a REST request's query parameters.
 *
 * The app sends `_locale=user` with its REST requests so that WordPress,
 * BuddyPress and other plugins answer in a signed-in member's language, and,
 * on a page whose language differs from the site's, `_iarf_locale=<locale>`
 * (Site Platform answers in that language when no account language applies;
 * TR-69). determine_locale() reads both from $_GET while translations load,
 * long before dispatch, so the request object no longer needs them. They are
 * flags for the locale, not arguments: routes that refuse unknown query
 * parameters, and cache keys built from the parameters, must not see them
 * (a cache that holds translated text keys on determine_locale() instead).
 * Under plain permalinks WordPress also puts the route in `rest_route`, which
 * names the route rather than being one of its arguments, so it leaves the
 * query the same way.
 * Priority 0 runs before every other pre-dispatch check.
 *
 * @param mixed $result  Pre-dispatch result, returned unchanged.
 * @param mixed $server  REST server.
 * @param mixed $request REST request.
 * @return mixed
 */
function iarf_network_drop_rest_locale_flag_v1( $result, $server, $request ) {
    if ( $request instanceof WP_REST_Request ) {
        $query   = $request->get_query_params();
        $dropped = array_diff_key( $query, array_flip( array( '_locale', '_iarf_locale', 'rest_route' ) ) );
        if ( count( $dropped ) !== count( $query ) ) {
            $request->set_query_params( $dropped );
        }
    }
    return $result;
}
add_filter( 'rest_pre_dispatch', 'iarf_network_drop_rest_locale_flag_v1', 0, 3 );
