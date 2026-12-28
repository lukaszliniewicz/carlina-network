<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The folders in which the Network keeps files that must not be served to the web.
 *
 * A folder qualifies when this process can write to it and it lies outside every public folder. The owner of the
 * WordPress files does not matter. A folder the Network creates is private from the start (0700). An existing folder
 * keeps its mode and is used as it is: where other accounts can open it, the Site Health page says so.
 * Where no folder beside WordPress qualifies, a folder inside the uploads directory is used, once a request to it over
 * the web has shown that the server does not serve its files. Until then protected files are refused.
 */
final class IARF_Media_Private_Folder {
    const NAME_OPTION = 'iarf_network_private_folder_name';
    const CHECK_OPTION = 'iarf_network_private_folder_check';
    const DIRECTORY_MODE = 0700;
    const FILE_MODE = 0600;

    /**
     * The folders that hold the Network's files: the constant that names each one, its name beside WordPress, and the
     * filter that may change it.
     */
    const FOLDERS = [
        'private-media' => [ 'constant' => 'IARF_NETWORK_MEDIA_PRIVATE_DIR', 'name' => '.iarf-network-media', 'filter' => '' ],
        'work'          => [ 'constant' => 'IARF_NETWORK_MEDIA_WORK_DIR', 'name' => '.iarf-network-media-work', 'filter' => '' ],
        'meetings'      => [ 'constant' => 'IARF_NETWORK_MEETING_STORAGE_DIR', 'name' => '.iarf-network-meetings', 'filter' => '' ],
        'calendar'      => [ 'constant' => 'IARF_CAL_PROTECTED_MEDIA_DIR', 'name' => '.iarf-calendar-media', 'filter' => 'iarf_cal_protected_media_dir' ],
    ];

    /** The Site Health scan goes this many folders deep, and visits this many folders at most. */
    const SCAN_DEPTH = 3;
    const SCAN_LIMIT = 5000;

    /**
     * The one answer to "is this folder public?": inside WordPress, its content or uploads folder, or the web
     * server's document root, with links resolved. A path that cannot be resolved is treated as public.
     */
    public static function is_public( $path ): bool {
        $candidate = self::absolute( (string) $path );
        if ( '' === $candidate ) {
            return true;
        }
        $resolved = self::resolve_links( $candidate );
        if ( null === $resolved ) {
            return true;
        }
        foreach ( self::public_roots() as $root ) {
            if ( self::within( $candidate, $root ) || self::within( $resolved, $root ) ) {
                return true;
            }
        }
        return false;
    }

    /** The value of a folder constant, or an empty string when it is not set. */
    public static function constant_value( string $name ): string {
        return defined( $name ) ? trim( (string) constant( $name ) ) : '';
    }

    /**
     * The folder for one purpose. A configured folder is used or refused, never replaced. The default folder
     * beside WordPress is kept when it works; when it is missing and cannot be created, the uploads fallback is used.
     *
     * @return string|WP_Error The folder, or the reason protected files cannot be stored.
     */
    public static function choose( string $explicit, string $default, string $purpose ) {
        if ( '' !== $explicit ) {
            $dir = self::absolute( $explicit );
            if ( '' === $dir || self::is_public( $dir ) ) {
                return self::refusal( 'media_folder_public', __( 'Protected files cannot be kept in a folder that the web can reach. Choose a folder outside the site in the constant that names this folder.', 'iarf-network' ) );
            }
            $ready = self::ensure( $dir );
            return is_wp_error( $ready ) ? $ready : $dir;
        }

        $dir = self::absolute( $default );
        if ( file_exists( $dir ) || is_link( $dir ) ) {
            if ( self::is_public( $dir ) ) {
                return self::refusal( 'media_folder_public', sprintf(
                    /* translators: %s: the folder in which protected files were to be kept. */
                    __( 'Protected files cannot be kept in %s, as the web can reach that folder. Move it outside the site and name the new folder in the constant that sets this folder.', 'iarf-network' ),
                    $dir
                ) );
            }
            $ready = self::usable( $dir );
            return is_wp_error( $ready ) ? $ready : $dir;
        }

        if ( ! self::is_public( $dir ) && ! is_wp_error( self::ensure( $dir ) ) ) {
            return $dir;
        }
        return self::fallback_folder( $purpose );
    }

    /**
     * The folder inside the uploads directory that is closed to the web by rules: a random name, an empty index,
     * and the rules that Apache and IIS read. Nginx ignores those rules, so the folder is used only after the check.
     *
     * @return string|WP_Error
     */
    public static function fallback_root() {
        $uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : [];
        if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
            return self::refusal( 'media_fallback_uploads_unavailable', __( 'Protected files cannot be kept, as the uploads directory is not available.', 'iarf-network' ) );
        }
        $root = self::absolute( (string) $uploads['basedir'] ) . '/' . self::fallback_name();
        $ready = self::ensure( $root, false );
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }
        $written = self::write_closing_rules( $root );
        return $written ? $root : self::refusal( 'media_fallback_rules_failed', __( 'The folder for protected files could not be closed to the web.', 'iarf-network' ) );
    }

    /** Whether the web check has shown this fallback folder closed. */
    public static function fallback_verified( string $root ): bool {
        $check = get_option( self::CHECK_OPTION, [] );
        return is_array( $check ) && ( $check['root'] ?? '' ) === $root && ( $check['result'] ?? '' ) === 'closed';
    }

    /** Keep the result of the web check, so that protected uploads can use the folder without a request. */
    public static function record_check( string $root, string $result ): void {
        update_option( self::CHECK_OPTION, [ 'root' => $root, 'result' => $result, 'checked' => time() ], false );
    }

    /** @return array The stored result of the last web check, or an empty array. */
    public static function last_check(): array {
        $check = get_option( self::CHECK_OPTION, [] );
        return is_array( $check ) ? $check : [];
    }

    /** @return string|WP_Error */
    private static function fallback_folder( string $purpose ) {
        $root = self::fallback_root();
        if ( is_wp_error( $root ) ) {
            return $root;
        }
        if ( ! self::fallback_verified( $root ) ) {
            return self::refusal( 'media_fallback_unverified', __( 'Protected files cannot be stored yet, as the folder inside the uploads directory has not been checked. Open Site Health and run the private media check, or name a folder outside the site in the constant that sets this folder.', 'iarf-network' ) );
        }
        $dir = $root . '/' . sanitize_key( $purpose );
        $ready = self::ensure( $dir, false );
        return is_wp_error( $ready ) ? $ready : $dir;
    }

    private static function fallback_name(): string {
        $name = (string) get_option( self::NAME_OPTION, '' );
        if ( ! preg_match( '/^[a-f0-9]{32}$/', $name ) ) {
            add_option( self::NAME_OPTION, bin2hex( random_bytes( 16 ) ), '', 'no' );
            $name = (string) get_option( self::NAME_OPTION, '' );
        }
        return $name;
    }

    /**
     * Create the folder when it is missing, then check it. A folder created here is private from the start.
     * The public check is the caller's: the fallback is inside the uploads directory by design.
     */
    public static function ensure( string $dir, bool $public_check = true ) {
        if ( $public_check && self::is_public( $dir ) ) {
            return self::refusal( 'media_folder_public', __( 'Protected files cannot be kept in a folder that the web can reach.', 'iarf-network' ) );
        }
        if ( ! file_exists( $dir ) && ! is_link( $dir ) ) {
            $created = self::create_tree( $dir );
            if ( is_wp_error( $created ) ) {
                return $created;
            }
        }
        return self::usable( $dir );
    }

    /** Create the missing folders of the path with the private mode, as the runtime account. */
    private static function create_tree( string $dir ) {
        if ( self::runs_as_root() && ! self::root_may_create() ) {
            return self::refusal( 'media_folder_root_owner', __( 'Protected files folders must be created by the account that runs the website, not by root.', 'iarf-network' ) );
        }
        $pending = [];
        $current = $dir;
        while ( ! is_dir( $current ) ) {
            if ( is_link( $current ) || file_exists( $current ) ) {
                return self::refusal( 'media_folder_blocked', __( 'A file or link is in the way of the folder for protected files.', 'iarf-network' ) );
            }
            $pending[] = $current;
            $parent = dirname( $current );
            if ( $parent === $current ) {
                break;
            }
            $current = $parent;
        }
        if ( is_link( $current ) || ! is_dir( $current ) || ! is_writable( $current ) ) {
            return self::refusal( 'media_folder_parent_unwritable', __( 'The folder for protected files cannot be created: its parent folder is not writable by the website.', 'iarf-network' ) );
        }
        foreach ( array_reverse( $pending ) as $item ) {
            if ( ! @mkdir( $item, self::DIRECTORY_MODE ) && ! is_dir( $item ) ) {
                return self::refusal( 'media_folder_create_failed', __( 'The folder for protected files could not be created.', 'iarf-network' ) );
            }
            if ( self::supports_posix() ) {
                @chmod( $item, self::DIRECTORY_MODE );
            }
        }
        return true;
    }

    /**
     * A folder this process can write to, and that is not a link. Its mode is left as it is: the caller decides what
     * the modes its purpose accepts, and the Site Health page reports a folder that others can open.
     */
    public static function usable( string $dir ) {
        if ( is_link( $dir ) || ! is_dir( $dir ) ) {
            return self::refusal( 'media_folder_missing', __( 'The folder for protected files is missing or is a link.', 'iarf-network' ) );
        }
        if ( ! is_writable( $dir ) ) {
            return self::refusal( 'media_folder_unwritable', sprintf(
                /* translators: %s: the folder for protected files. */
                __( 'The website cannot write to the folder %s for protected files.', 'iarf-network' ),
                $dir
            ) );
        }
        return true;
    }

    /** Whether the folder has the mode 0700, so that the owner alone can read, write or enter it. Hosts without modes pass. */
    public static function is_owner_only( string $path ): bool {
        if ( ! self::supports_posix() ) {
            return true;
        }
        $permissions = @fileperms( $path );
        return false !== $permissions && ( $permissions & 0777 ) === self::DIRECTORY_MODE;
    }

    /** Make a protected file readable and writable by its owner alone. Hosts without modes pass. */
    public static function protect_file( string $path ): bool {
        if ( ! self::supports_posix() ) {
            return true;
        }
        return @chmod( $path, self::FILE_MODE );
    }

    /**
     * Create a folder and any missing parents, each one private. A folder that exists is left as it is, mode and all.
     */
    public static function make_dir( string $dir ): bool {
        if ( is_dir( $dir ) ) {
            return true;
        }
        return true === self::create_tree( $dir );
    }

    /** The folder for one purpose when nothing else is set: the folder beside WordPress. */
    public static function default_dir( string $purpose ): string {
        return dirname( self::absolute( (string) ABSPATH ) ) . '/' . self::FOLDERS[ $purpose ]['name'];
    }

    /** The folder for one purpose as it is set, or as it is by default. Nothing is created or checked here. */
    public static function folder_path( string $purpose ): string {
        $spec = self::FOLDERS[ $purpose ];
        $configured = self::constant_value( $spec['constant'] );
        $path = '' !== $configured ? $configured : self::default_dir( $purpose );
        if ( '' !== $spec['filter'] && function_exists( 'apply_filters' ) ) {
            $path = (string) apply_filters( $spec['filter'], $path );
        }
        return self::absolute( $path );
    }

    /**
     * The folders of the Network's purposes that other accounts on the server can open, with the folders inside them,
     * down to SCAN_DEPTH and up to SCAN_LIMIT. Folders that do not exist are left out.
     *
     * @return array{folders: array<int, array{purpose: string, path: string, mode: string}>, truncated: bool}
     */
    public static function other_readable_folders(): array {
        $found = [];
        $visited = 0;
        $truncated = false;
        if ( ! self::supports_posix() ) {
            return [ 'folders' => $found, 'truncated' => $truncated ];
        }
        foreach ( array_keys( self::FOLDERS ) as $purpose ) {
            $queue = [ [ self::folder_path( $purpose ), 0 ] ];
            for ( $index = 0; $index < count( $queue ); $index++ ) {
                [ $dir, $depth ] = $queue[ $index ];
                if ( '' === $dir || is_link( $dir ) || ! is_dir( $dir ) ) {
                    continue;
                }
                if ( $visited >= self::SCAN_LIMIT ) {
                    $truncated = true;
                    break;
                }
                $visited++;
                $permissions = @fileperms( $dir );
                if ( false !== $permissions && ( $permissions & 0007 ) !== 0 ) {
                    $found[] = [ 'purpose' => $purpose, 'path' => $dir, 'mode' => sprintf( '%04o', $permissions & 0777 ) ];
                }
                if ( $depth >= self::SCAN_DEPTH ) {
                    continue;
                }
                foreach ( (array) @scandir( $dir ) as $item ) {
                    if ( '.' !== $item && '..' !== $item ) {
                        $queue[] = [ $dir . '/' . $item, $depth + 1 ];
                    }
                }
            }
        }
        return [ 'folders' => $found, 'truncated' => $truncated ];
    }

    private static function write_closing_rules( string $root ): bool {
        $files = [
            'index.html'  => '',
            '.htaccess'   => "# Closed to the web: nothing in this folder is served.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
            'web.config'  => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <security>\n      <authorization>\n        <remove users=\"*\" roles=\"\" verbs=\"\" />\n        <add accessType=\"Deny\" users=\"*\" />\n      </authorization>\n    </security>\n  </system.webServer>\n</configuration>\n",
        ];
        foreach ( $files as $name => $contents ) {
            $path = $root . '/' . $name;
            if ( is_file( $path ) && (string) file_get_contents( $path ) === $contents ) {
                continue;
            }
            if ( false === file_put_contents( $path, $contents, LOCK_EX ) ) {
                return false;
            }
        }
        return true;
    }

    private static function public_roots(): array {
        $roots = [];
        if ( defined( 'ABSPATH' ) ) {
            $roots[] = (string) ABSPATH;
        }
        if ( defined( 'WP_CONTENT_DIR' ) ) {
            $roots[] = (string) WP_CONTENT_DIR;
        }
        if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
            $roots[] = (string) $_SERVER['DOCUMENT_ROOT'];
        }
        if ( function_exists( 'wp_upload_dir' ) ) {
            $uploads = wp_upload_dir();
            if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
                $roots[] = (string) $uploads['basedir'];
            }
        }
        $forms = [];
        foreach ( array_unique( array_filter( $roots ) ) as $root ) {
            $lexical = self::absolute( (string) $root );
            if ( '' === $lexical ) {
                continue;
            }
            $forms[] = $lexical;
            $real = @realpath( $lexical );
            if ( false !== $real ) {
                $forms[] = self::absolute( $real );
            }
        }
        return array_values( array_unique( $forms ) );
    }

    /**
     * Resolve the links of the longest existing part of the path, and keep the rest as written. Null means the
     * path ends in a link that points nowhere, which cannot be verified.
     */
    private static function resolve_links( string $path ): ?string {
        $missing = [];
        $current = $path;
        while ( ! file_exists( $current ) ) {
            if ( is_link( $current ) ) {
                return null;
            }
            $parent = dirname( $current );
            if ( $parent === $current ) {
                return $path;
            }
            array_unshift( $missing, basename( $current ) );
            $current = $parent;
        }
        $real = realpath( $current );
        if ( false === $real ) {
            return null;
        }
        $real = self::absolute( $real );
        return $missing ? rtrim( $real, '/' ) . '/' . implode( '/', $missing ) : $real;
    }

    private static function absolute( string $path ): string {
        $path = str_replace( '\\', '/', trim( $path ) );
        if ( '' === $path ) {
            return '';
        }
        if ( '/' !== $path[0] && ! preg_match( '/^[A-Za-z]:\//', $path ) ) {
            $path = str_replace( '\\', '/', (string) getcwd() ) . '/' . $path;
        }
        $prefix = preg_match( '/^[A-Za-z]:\//', $path ) ? substr( $path, 0, 3 ) : '/';
        $parts = [];
        foreach ( explode( '/', substr( $path, strlen( $prefix ) ) ) as $part ) {
            if ( '' === $part || '.' === $part ) {
                continue;
            }
            if ( '..' === $part ) {
                array_pop( $parts );
                continue;
            }
            $parts[] = $part;
        }
        $joined = implode( '/', $parts );
        return '' === $joined ? $prefix : rtrim( $prefix . $joined, '/' );
    }

    private static function within( string $path, string $root ): bool {
        if ( self::is_windows() ) {
            $path = strtolower( $path );
            $root = strtolower( $root );
        }
        return $path === $root || str_starts_with( $path, rtrim( $root, '/' ) . '/' );
    }

    private static function supports_posix(): bool {
        return ! self::is_windows();
    }

    private static function is_windows(): bool {
        return defined( 'PHP_OS_FAMILY' ) && 'Windows' === PHP_OS_FAMILY;
    }

    private static function runs_as_root(): bool {
        return function_exists( 'posix_geteuid' ) && 0 === (int) posix_geteuid();
    }

    /** Root may create a folder only where the WordPress files belong to root, or their owner cannot be read. */
    private static function root_may_create(): bool {
        $owner = defined( 'ABSPATH' ) && is_dir( ABSPATH ) ? @fileowner( ABSPATH ) : false;
        return false === $owner || 0 === (int) $owner;
    }

    private static function refusal( string $code, string $message ): WP_Error {
        return new WP_Error( $code, $message, [ 'status' => 503 ] );
    }
}
