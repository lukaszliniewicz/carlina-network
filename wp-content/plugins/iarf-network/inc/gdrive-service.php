<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/services/class-group-documents-access.php';
require_once __DIR__ . '/services/class-group-documents-change.php';

class IARF_GDrive_Service {
    
    private $client;
    private $service;
    private $inactive_error = 'Google Drive not connected via the Library.';
    private $folder_parent_cache = [];
    private $folder_parent_unknown = [];
    private $folder_parent_metadata_budget = 240;
    private $search_truncated = false;
    private const MAX_CANDIDATES_READ = 200;
    
    public function __construct() {
        // Hook into the Library's Google Drive API instance
        if ( class_exists( 'Free_Library_Google_Drive_API' ) ) {
            $fl_api = Free_Library_Google_Drive_API::instance();
            
            if ( $fl_api->is_authorized() ) {
                try {
                    $this->client = $fl_api->get_client();
                    if ( ! $this->client ) {
                        $this->inactive_error = method_exists( $fl_api, 'get_authorization_error_message' )
                            ? $fl_api->get_authorization_error_message()
                            : 'The Library\'s Google Drive client is unavailable.';
                        return;
                    }
                     
                    // Use the class provided by the Library vendor (usually Google_Service_Drive)
                    if ( class_exists( 'Google_Service_Drive' ) ) {
                        $this->service = new Google_Service_Drive( $this->client );
                    } else {
                        $this->inactive_error = 'Google Drive client library is unavailable.';
                    }
                } catch ( Exception $e ) {
                    $this->inactive_error = $e->getMessage();
                    error_log( 'iarf-network: GDrive Service Error: ' . $e->getMessage() );
                }
            } elseif ( method_exists( $fl_api, 'get_authorization_error_message' ) ) {
                $this->inactive_error = $fl_api->get_authorization_error_message();
            }
        } else {
            $this->inactive_error = 'The Library\'s Google Drive integration is unavailable.';
        }
    }

    public function is_active() {
        return $this->service !== null;
    }

    private function inactive_wp_error() {
        return new WP_Error( 'gdrive_config', $this->inactive_error );
    }

    /** A value written between single quotes in a Drive query: backslashes first, so a trailing one cannot close the quote. */
    private static function quote_query_value( $value ) {
        return str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value );
    }

    public function get_group_root( $group_id ) {
        return groups_get_groupmeta( $group_id, 'iarf_gdrive_folder_id', true );
    }

    public function get_group_folders( $group_id ) {
        $folders = groups_get_groupmeta( $group_id, 'iarf_gdrive_folders', true );
        // Fallback to legacy single folder
        if ( empty( $folders ) ) {
            $single = groups_get_groupmeta( $group_id, 'iarf_gdrive_folder_id', true );
            if ( $single ) {
                return [ [ 'id' => $single, 'name' => 'Documents' ] ];
            }
            return [];
        }
        return $folders;
    }

    /**
     * SEARCH FIX:
     * 1. Sorts alphabetically ('name') to ensure "1 Example" appears before recent junk.
     * 2. Increases result limit to 100.
     * 3. Includes Shortcuts and standardizes the ID.
     */
    public function search_folders( $query ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        
        $results = [];
        $escaped_query = self::quote_query_value( $query );

        try {
            // Search for (Folders OR Shortcuts) AND Name contains Query
            // Note: 'name contains' matches the START of words (tokens). 
            // "13 Trustees" matches "Trustees". "13_Trustees" does NOT match "Trustees".
            $q = "(mimeType='application/vnd.google-apps.folder' or mimeType='application/vnd.google-apps.shortcut') and trashed=false and name contains '" . $escaped_query . "'";
            
            $optParams = array(
                'pageSize' => 100, // Increased from 20 to 100 to catch older folders
                'orderBy'  => 'name', // FORCE Alphabetical sort. This fixes the "1 Example" issue.
                'fields'   => 'files(id, name, mimeType, iconLink, webViewLink, shortcutDetails)',
                'q'        => $q,
                'supportsAllDrives' => true,
                'includeItemsFromAllDrives' => true
            );
            
            $filesList = $this->service->files->listFiles( $optParams );
            
            foreach ( $filesList->getFiles() as $file ) {
                
                // Case A: Standard Folder
                if ( $file->mimeType === 'application/vnd.google-apps.folder' ) {
                    $results[] = $file;
                } 
                // Case B: Shortcut to Folder
                // We resolve the ID to the TARGET ID so the app saves the real location, not the shortcut link.
                else if ( $file->mimeType === 'application/vnd.google-apps.shortcut' ) {
                    if ( isset($file->shortcutDetails) && $file->shortcutDetails->targetMimeType === 'application/vnd.google-apps.folder' ) {
                        
                        $resolved = new stdClass();
                        $resolved->id = $file->shortcutDetails->targetId; // Use Real ID
                        $resolved->name = $file->name;
                        $resolved->webViewLink = $file->webViewLink;
                        
                        $results[] = $resolved;
                    }
                }
            }

            return $results;

        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', 'Search failed: ' . $e->getMessage() );
        }
    }

    /**
     * NEW: Generic File Search for Global Search
     */
    public function search_everything( $query, $limit = 20 ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        
        $results = [];
        $query = mb_substr( trim( (string) $query ), 0, 64 );
        if ( $query === '' ) return [];
        $escaped_query = self::quote_query_value( $query );
        $limit = max( 1, min( 100, (int) $limit ) );

        try {
            // Search for Files AND Folders, excluding trashed
            // Note: We search the entire service account scope. 
            // Restricting strictly to Group 10 hierarchy via query is complex/slow without Drive UI.
            $q = "trashed=false and name contains '" . $escaped_query . "'";
            
            $optParams = array(
                'pageSize' => $limit,
                'fields'   => 'files(id, name, mimeType, iconLink, webViewLink, thumbnailLink, modifiedTime, parents)',
                'q'        => $q,
                'supportsAllDrives' => true,
                'includeItemsFromAllDrives' => true
            );
            
            $filesList = $this->service->files->listFiles( $optParams );
            
            foreach ( $filesList->getFiles() as $file ) {
                $results[] = [
                    'id' => $file->id,
                    'name' => $file->name,
                    'url' => $file->webViewLink,
                    'mime' => $file->mimeType,
                    'thumbnail' => $file->thumbnailLink,
                    'modified' => $file->modifiedTime,
                    'parents' => array_values( (array) $file->getParents() ),
                ];
            }

            return $results;

        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', 'Search failed: ' . $e->getMessage() );
        }
    }

    /**
     * Search only files whose canonical ancestry reaches one of the supplied
     * group roots. Drive search cannot express arbitrary descendant queries, so
     * candidate lookup and bounded ancestry validation are intentionally split.
     */
    public function search_within_roots( $query, $root_ids, $limit = 30 ) {
        $roots = array_values( array_unique( array_filter( array_map( static function( $root_id ) {
            $root_id = trim( (string) $root_id );
            return preg_match( '/^[A-Za-z0-9_-]+$/', $root_id ) ? $root_id : '';
        }, (array) $root_ids ) ) ) );
        if ( empty( $roots ) ) return [];
        if ( ! $this->is_active() ) return $this->inactive_wp_error();

        $limit = max( 1, min( 24, (int) $limit ) );
        $page_size = min( 48, max( 18, $limit * 2 ) );
        $root_lookup = array_fill_keys( $roots, true );
        $results = [];
        $read = 0;
        $page_token = '';
        $this->search_truncated = false;
        do {
            $page = $this->name_match_page( $query, $page_size, $page_token );
            if ( is_wp_error( $page ) ) return $page;
            $candidates = array_values( array_map( static function( $candidate ) {
                return (array) $candidate;
            }, $page['files'] ) );
            $read += count( $candidates );
            $matches = $this->candidate_root_matches( $candidates, $root_lookup );
            foreach ( $candidates as $index => $candidate ) {
                if ( 'contained' !== ( $matches[ $index ] ?? '' ) ) continue;
                $results[] = $candidate;
                if ( count( $results ) >= $limit ) return $results;
            }
            $page_token = $page['next'];
            // Few matches lie in these folders: read on in larger steps, so the cap is reached in a few calls.
            $page_size = 100;
        } while ( $page_token !== '' && $read < self::MAX_CANDIDATES_READ );
        $this->search_truncated = $page_token !== '';
        return $results;
    }

    /** Whether the last search_within_roots() stopped at its candidate cap while Drive had more name matches. */
    public function last_search_was_truncated(): bool {
        return $this->search_truncated;
    }

    /**
     * One page of Drive's name matches, and the token for the page after it.
     *
     * @return array{files: array, next: string}|WP_Error
     */
    private function name_match_page( $query, $page_size, $page_token ) {
        $query = mb_substr( trim( (string) $query ), 0, 64 );
        if ( $query === '' ) return [ 'files' => [], 'next' => '' ];
        $escaped_query = self::quote_query_value( $query );

        $optParams = [
            'pageSize'                  => max( 1, min( 100, (int) $page_size ) ),
            'fields'                    => 'nextPageToken, files(id, name, mimeType, iconLink, webViewLink, thumbnailLink, modifiedTime, parents)',
            'q'                         => "trashed=false and name contains '" . $escaped_query . "'",
            'supportsAllDrives'         => true,
            'includeItemsFromAllDrives' => true,
        ];
        if ( $page_token !== '' ) $optParams['pageToken'] = $page_token;

        try {
            $filesList = $this->service->files->listFiles( $optParams );
            $files = [];
            foreach ( $filesList->getFiles() as $file ) {
                $files[] = [
                    'id' => $file->id,
                    'name' => $file->name,
                    'url' => $file->webViewLink,
                    'mime' => $file->mimeType,
                    'thumbnail' => $file->thumbnailLink,
                    'modified' => $file->modifiedTime,
                    'parents' => array_values( (array) $file->getParents() ),
                ];
            }
            return [ 'files' => $files, 'next' => (string) $filesList->getNextPageToken() ];
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', 'Search failed: ' . $e->getMessage() );
        }
    }

    /**
     * Verify that an opaque Drive object belongs to one of the configured roots.
     *
     * All document mutations must use this server-side check rather than trusting
     * a file or folder ID supplied by the browser.
     *
     * @return bool|WP_Error True when contained, false when outside or absent, and a
     *                       retryable WP_Error when Drive did not answer.
     */
    public function object_is_within_roots( $file_id, $root_ids, $allow_root = true ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();

        $file_ids = $this->valid_drive_ids( [ $file_id ] );
        $roots = $this->valid_drive_ids( (array) $root_ids );
        if ( count( $file_ids ) !== 1 || empty( $roots ) ) {
            return new WP_Error( 'gdrive_invalid_object', 'A valid Drive object and root are required.' );
        }

        $file_id = $file_ids[0];
        $root_lookup = array_fill_keys( $roots, true );
        if ( isset( $root_lookup[ $file_id ] ) ) return (bool) $allow_root;

        $status = $this->candidate_root_matches( [ [ 'id' => $file_id ] ], $root_lookup )[0] ?? 'outside';
        if ( 'unknown' === $status ) return $this->drive_unavailable();
        return 'contained' === $status;
    }

    /**
     * Folder IDs that bound a group's Drive use: its configured folders only.
     *
     * The meeting parent setting is not a root. Group settings store it without a
     * containment check, so it is verified where it is used.
     *
     * @return string[]
     */
    public function group_root_ids( $group_id ) {
        $ids = [];
        foreach ( (array) $this->get_group_folders( (int) $group_id ) as $folder ) {
            if ( is_array( $folder ) ) $ids[] = (string) ( $folder['id'] ?? '' );
        }
        return $this->valid_drive_ids( $ids );
    }

    /**
     * The one Drive object a group may act on for an ID it supplied.
     *
     * A shortcut resolves to its target, and the target is what is checked and
     * returned. An object outside the group's folders, one that does not exist and
     * one that Drive cannot describe all get the same refusal, so the answer reveals
     * nothing about the object. Administrators are bound by the same folders here.
     *
     * @param string $object_id  Drive ID from a request or from stored data.
     * @param int    $group_id   Group whose configured folders bound the object.
     * @param bool   $allow_root Whether the object may be one of the group's roots.
     * @return string|WP_Error The Drive ID to act on, or a refusal.
     */
    public function resolve_group_object( $object_id, $group_id, $allow_root = true ) {
        $roots = $this->group_root_ids( $group_id );
        if ( empty( $roots ) ) return $this->object_refusal();
        return $this->resolve_within_roots( $object_id, $roots, $allow_root );
    }

    /**
     * The Drive object a meeting may use for this group. Administrators
     * (manage_options) may reach any object; everyone else is bound as in
     * resolve_group_object().
     */
    public function resolve_meeting_object( $object_id, $group_id, $allow_root = true ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        if ( current_user_can( 'manage_options' ) ) {
            $ids = $this->valid_drive_ids( [ $object_id ] );
            return 1 === count( $ids ) ? $ids[0] : $this->object_refusal();
        }
        return $this->resolve_group_object( $object_id, $group_id, $allow_root );
    }

    private function drive_unavailable() {
        return new WP_Error(
            'gdrive_unavailable',
            'Google Drive did not answer. Try again.',
            [ 'status' => 503, 'retryable' => true ]
        );
    }

    private function object_refusal() {
        return new WP_Error(
            'gdrive_object_unavailable',
            'That Google Drive item is not available to this group.',
            [ 'status' => 404 ]
        );
    }

    private function resolve_within_roots( $object_id, array $roots, $allow_root ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        $ids = $this->valid_drive_ids( [ $object_id ] );
        if ( count( $ids ) !== 1 ) return $this->object_refusal();
        $file_id = $ids[0];

        try {
            $meta = $this->service->files->get( $file_id, [
                'fields' => 'id, mimeType, shortcutDetails',
                'supportsAllDrives' => true,
            ] );
        } catch ( Throwable $error ) {
            return $this->drive_says_absent( $error ) ? $this->object_refusal() : $this->drive_unavailable();
        }
        if ( ! is_object( $meta ) || is_wp_error( $meta ) ) return $this->object_refusal();

        if ( 'application/vnd.google-apps.shortcut' === $meta->getMimeType() ) {
            $details = $meta->getShortcutDetails();
            $target = $details ? $this->valid_drive_ids( [ (string) $details->getTargetId() ] ) : [];
            if ( count( $target ) !== 1 ) return $this->object_refusal();
            $file_id = $target[0];
        }

        $contained = $this->object_is_within_roots( $file_id, $roots, $allow_root );
        if ( is_wp_error( $contained ) ) {
            return 'gdrive_unavailable' === $contained->get_error_code() ? $contained : $this->object_refusal();
        }
        return true === $contained ? $file_id : $this->object_refusal();
    }

    /**
     * Search for a group's Drive material. Administrators search the connected
     * Drive as a whole; everyone else only finds items inside the group's folders,
     * so a group without a folder finds nothing.
     */
    public function search_for_group( $query, $group_id, $limit = 20 ) {
        if ( current_user_can( 'manage_options' ) ) return $this->search_everything( $query, $limit );
        $roots = $this->group_root_ids( $group_id );
        if ( empty( $roots ) ) return [];
        return $this->search_within_roots( $query, $roots, $limit );
    }

    /**
     * Resolve candidate ancestry breadth-first. Parent metadata is fetched in
     * Google batch requests and cached by opaque ID, avoiding a multi-page scan
     * of every folder visible to the service account on each search.
     *
     * @return array<int,string> Per candidate: 'contained', 'unknown' when an
     *                           ancestor could not be read, or 'outside'.
     */
    private function candidate_root_matches( array $candidates, array $root_lookup ) {
        $states = [];
        foreach ( $candidates as $index => $candidate ) {
            $file_id = trim( (string) ( $candidate['id'] ?? '' ) );
            if ( $file_id === '' ) continue;
            if ( array_key_exists( 'parents', $candidate ) ) {
                $this->folder_parent_cache[ $file_id ] = $this->valid_drive_ids(
                    (array) $candidate['parents']
                );
            }
            $states[ $index ] = [
                'frontier' => [ $file_id ],
                'visited'  => [],
                'matched'  => false,
                'unknown'  => false,
                'complete' => false,
            ];
        }

        for ( $depth = 0; $depth < 16; $depth++ ) {
            $metadata_ids = [];
            foreach ( $states as $state ) {
                if ( $state['matched'] || $state['complete'] ) continue;
                foreach ( $state['frontier'] as $file_id ) {
                    if (
                        ! isset( $root_lookup[ $file_id ] )
                        && ! array_key_exists( $file_id, $this->folder_parent_cache )
                    ) {
                        $metadata_ids[ $file_id ] = true;
                    }
                }
            }
            $this->load_parent_metadata( array_keys( $metadata_ids ) );

            $advanced = false;
            foreach ( $states as &$state ) {
                if ( $state['matched'] || $state['complete'] ) continue;
                $next = [];
                foreach ( $state['frontier'] as $file_id ) {
                    if ( isset( $root_lookup[ $file_id ] ) ) {
                        $state['matched'] = true;
                        break;
                    }
                    if ( isset( $state['visited'][ $file_id ] ) ) continue;
                    $state['visited'][ $file_id ] = true;
                    if ( isset( $this->folder_parent_unknown[ $file_id ] ) ) {
                        $state['unknown'] = true;
                        continue;
                    }
                    foreach ( (array) ( $this->folder_parent_cache[ $file_id ] ?? [] ) as $parent_id ) {
                        if ( isset( $root_lookup[ $parent_id ] ) ) {
                            $state['matched'] = true;
                            break 2;
                        }
                        if ( ! isset( $state['visited'][ $parent_id ] ) ) {
                            $next[ $parent_id ] = true;
                        }
                    }
                }
                if ( $state['matched'] ) continue;
                $state['frontier'] = array_keys( $next );
                $state['complete'] = empty( $state['frontier'] );
                if ( ! $state['complete'] ) $advanced = true;
            }
            unset( $state );
            if ( ! $advanced ) break;
        }

        $results = [];
        foreach ( $states as $index => $state ) {
            $results[ $index ] = $state['matched'] ? 'contained' : ( $state['unknown'] ? 'unknown' : 'outside' );
        }
        return $results;
    }

    private function load_parent_metadata( array $file_ids ) {
        $file_ids = $this->valid_drive_ids( $file_ids );
        if ( empty( $file_ids ) ) return;

        $uncached = [];
        foreach ( $file_ids as $file_id ) {
            if ( array_key_exists( $file_id, $this->folder_parent_cache ) ) continue;
            $uncached[] = $file_id;
        }
        if ( empty( $uncached ) ) return;

        $allowed = min( count( $uncached ), $this->folder_parent_metadata_budget );
        $lookup_ids = array_slice( $uncached, 0, $allowed );
        $this->folder_parent_metadata_budget -= $allowed;
        $loaded = $this->fetch_parent_metadata( $lookup_ids );
        foreach ( $lookup_ids as $file_id ) {
            $parents = array_key_exists( $file_id, $loaded ) ? $loaded[ $file_id ] : [];
            if ( null === $parents ) {
                // Drive did not answer: the object is unknown, not absent.
                $this->folder_parent_unknown[ $file_id ] = true;
                $parents = [];
            }
            $this->folder_parent_cache[ $file_id ] = $this->valid_drive_ids( (array) $parents );
        }
        foreach ( array_slice( $uncached, $allowed ) as $file_id ) {
            // Beyond this request's lookup budget nothing is proven, so the answer is outside.
            $this->folder_parent_cache[ $file_id ] = [];
        }
    }

    /**
     * Parent IDs per requested file. An array is an answer (empty when Drive says
     * the file is absent or invisible); null means Drive did not answer.
     */
    private function fetch_parent_metadata( array $file_ids ) {
        $loaded = [];
        if ( empty( $file_ids ) ) return $loaded;

        if (
            method_exists( $this->service, 'createBatch' )
            && method_exists( $this->client, 'setUseBatch' )
        ) {
            try {
                $this->client->setUseBatch( true );
                foreach ( array_chunk( $file_ids, 100 ) as $chunk ) {
                    $batch = $this->service->createBatch();
                    foreach ( $chunk as $file_id ) {
                        $request = $this->service->files->get( $file_id, [
                            'fields' => 'id, parents',
                            'supportsAllDrives' => true,
                        ] );
                        $batch->add( $request, $file_id );
                    }
                    try {
                        $responses = (array) $batch->execute();
                    } catch ( Throwable $error ) {
                        error_log( 'iarf-network: GDrive ancestry batch failed: ' . get_class( $error ) );
                        foreach ( $chunk as $file_id ) $loaded[ $file_id ] = null;
                        continue;
                    }
                    foreach ( $responses as $key => $response ) {
                        $file_id = str_starts_with( (string) $key, 'response-' )
                            ? substr( (string) $key, 9 )
                            : '';
                        if ( $file_id === '' ) continue;
                        if ( is_object( $response ) && method_exists( $response, 'getParents' ) ) {
                            $loaded[ $file_id ] = (array) $response->getParents();
                        } elseif ( $response instanceof Throwable ) {
                            $loaded[ $file_id ] = $this->drive_says_absent( $response ) ? [] : null;
                        } else {
                            $loaded[ $file_id ] = [];
                        }
                    }
                    foreach ( $chunk as $file_id ) {
                        if ( ! array_key_exists( $file_id, $loaded ) ) $loaded[ $file_id ] = null;
                    }
                }
            } catch ( Throwable $error ) {
                error_log( 'iarf-network: GDrive ancestry batch failed: ' . get_class( $error ) );
                foreach ( $file_ids as $file_id ) {
                    if ( ! array_key_exists( $file_id, $loaded ) ) $loaded[ $file_id ] = null;
                }
            } finally {
                $this->client->setUseBatch( false );
            }
            return $loaded;
        }

        // Compatibility fallback for an older Google client. The global budget
        // keeps this path bounded.
        foreach ( $file_ids as $file_id ) {
            try {
                $meta = $this->service->files->get( $file_id, [
                    'fields' => 'id, parents',
                    'supportsAllDrives' => true,
                ] );
                $loaded[ $file_id ] = (array) $meta->getParents();
            } catch ( Throwable $error ) {
                $loaded[ $file_id ] = $this->drive_says_absent( $error ) ? [] : null;
            }
        }
        return $loaded;
    }

    /** Drive's own answer that an object is not there or not visible, as opposed to a request that failed. */
    private function drive_says_absent( Throwable $error ) {
        $code = (int) $error->getCode();
        if ( 404 === $code ) return true;
        return 403 === $code && ! preg_match( '/rate|quota/i', $error->getMessage() );
    }

    private function valid_drive_ids( array $values ) {
        return array_values( array_unique( array_filter( array_map( static function( $value ) {
            $value = trim( (string) $value );
            return preg_match( '/^[A-Za-z0-9_-]+$/', $value ) ? $value : '';
        }, $values ) ) ) );
    }

    public function list_files( $folder_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $files = [];
            $pageToken = null;
            
            do {
                $optParams = array(
                    'pageSize' => 100,
                    'fields' => 'nextPageToken, files(id, name, mimeType, iconLink, webViewLink, thumbnailLink, size, createdTime, modifiedTime, parents, appProperties)',
                    'q' => sprintf( "'%s' in parents and trashed = false", $folder_id ),
                    'orderBy' => 'folder, name',
                    'supportsAllDrives' => true,
                    'includeItemsFromAllDrives' => true,
                    'pageToken' => $pageToken
                );
                
                $results = $this->service->files->listFiles( $optParams );
                $files = array_merge($files, $results->getFiles());
                $pageToken = $results->getNextPageToken();
                
            } while ($pageToken);
            
            return $files;
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    public function get_file_ancestry( $file_id, $root_ids = [] ) {
        if ( ! $this->is_active() ) return [];
        $ancestry = [];
        $current_id = $file_id;
        $visited = [];
        $depth = 0;
        
        try {
            while ( $current_id && $depth < 64 && ! isset( $visited[ $current_id ] ) ) {
                $visited[ $current_id ] = true;
                $depth++;
                $meta = $this->service->files->get($current_id, [
                    'fields' => 'id, name, parents',
                    'supportsAllDrives' => true
                ]);
                
                array_unshift($ancestry, ['id' => $meta->id, 'name' => $meta->name]);
                
                // FIX: Check for root AFTER adding the folder to the ancestry array
                if ( in_array($current_id, $root_ids) ) break;
                
                $parents = $meta->getParents();
                if ( empty($parents) ) break;
                $current_id = $parents[0];
            }
            return $ancestry;
        } catch (Exception $e) {
            return [];
        }
    }

    public function move_file( $file_id, $new_parent_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $file = $this->service->files->get($file_id, ['fields' => 'parents', 'supportsAllDrives' => true]);
            $previousParents = join(',', $file->getParents());

            $emptyFileMetadata = new Google_Service_Drive_DriveFile();
            return $this->service->files->update($file_id, $emptyFileMetadata, array(
                'addParents' => $new_parent_id,
                'removeParents' => $previousParents,
                'fields' => 'id, parents',
                'supportsAllDrives' => true
            ));
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    public function set_file_permissions( $file_id, $role = 'reader' ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $permission = new Google_Service_Drive_Permission(array(
                'type' => 'anyone',
                'role' => $role
            ));
            
            $this->service->permissions->create($file_id, $permission, array('supportsAllDrives' => true));
            
            return $this->service->files->get($file_id, ['fields' => 'webViewLink', 'supportsAllDrives' => true]);
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    /**
     * Reader access for one Google account on a folder, without a notification e-mail. Files inside the folder
     * inherit it. Returns the permission ID, or an error whose data says whether to retry, whether the
     * address is refused and whether Drive no longer has the folder.
     */
    public function grant_folder_reader( $folder_id, $email ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $permission = new Google_Service_Drive_Permission( array(
                'type' => 'user',
                'role' => 'reader',
                'emailAddress' => $email
            ) );
            $created = $this->service->permissions->create( $folder_id, $permission, array(
                'sendNotificationEmail' => false,
                'supportsAllDrives' => true
            ) );
            return (string) $created->getId();
        } catch ( Throwable $error ) {
            return $this->sharing_error( $error );
        }
    }

    /**
     * The addresses that already have access to a Drive folder, in any role, the owner's included. Every page is read.
     * Returns the addresses in lower case as keys, or the failure to ask.
     */
    public function folder_access_emails( $folder_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $emails = [];
            foreach ( $this->all_permissions( $folder_id, 'id, type, role, emailAddress' ) as $permission ) {
                $address = strtolower( (string) $permission->getEmailAddress() );
                if ( '' !== $address ) $emails[ $address ] = true;
            }
            return $emails;
        } catch ( Throwable $error ) {
            return $this->sharing_error( $error );
        }
    }

    /** Every permission on a Drive item, read page by page. A page that cannot be read is thrown to the caller. */
    private function all_permissions( $file_id, $fields ) {
        $permissions = [];
        $pageToken = null;
        do {
            $optParams = [
                'fields' => 'nextPageToken, permissions(' . $fields . ')',
                'pageSize' => 100,
                'supportsAllDrives' => true,
            ];
            if ( null !== $pageToken ) $optParams['pageToken'] = $pageToken;
            $list = $this->service->permissions->listPermissions( $file_id, $optParams );
            foreach ( (array) $list->getPermissions() as $permission ) $permissions[] = $permission;
            $pageToken = $list->getNextPageToken();
        } while ( null !== $pageToken && '' !== (string) $pageToken );
        return $permissions;
    }

    /** Whether Google holds a public link on a Drive item: true, false, or a failure to ask. Every page of its permissions is read. */
    public function has_public_link( $file_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        $ids = $this->valid_drive_ids( [ $file_id ] );
        if ( count( $ids ) !== 1 ) return $this->object_refusal();
        try {
            foreach ( $this->all_permissions( $ids[0], 'id, type, role' ) as $permission ) {
                if ( 'anyone' === (string) $permission->getType() ) return true;
            }
            return false;
        } catch ( Throwable $error ) {
            return 404 === (int) $error->getCode() ? false : $this->sharing_error( $error );
        }
    }

    /** Takes Google's anyone permission, the public link, off a Drive item. A link Drive no longer has is already gone. */
    public function revoke_public_link( $file_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $this->service->permissions->delete( $file_id, 'anyone', array( 'supportsAllDrives' => true ) );
            return true;
        } catch ( Throwable $error ) {
            if ( 404 === (int) $error->getCode() ) return true;
            return $this->sharing_error( $error );
        }
    }

    /** Takes one permission off a folder. A permission Drive no longer has is already gone. */
    public function revoke_folder_access( $folder_id, $permission_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $this->service->permissions->delete( $folder_id, $permission_id, array( 'supportsAllDrives' => true ) );
            return true;
        } catch ( Throwable $error ) {
            if ( 404 === (int) $error->getCode() ) return true;
            return $this->sharing_error( $error );
        }
    }

    /** Sorts a Google failure into what the caller does next: retry, refused, absent or failed. */
    private function sharing_error( Throwable $error ) {
        $code = (int) $error->getCode();
        $message = (string) $error->getMessage();
        if ( 429 === $code || $code >= 500 || ( 403 === $code && preg_match( '/rate|quota/i', $message ) ) ) {
            $kind = 'retry';
        } elseif ( 404 === $code ) {
            $kind = 'absent';
        } elseif ( in_array( $code, [ 400, 403 ], true ) ) {
            $kind = 'refused';
        } else {
            $kind = 'failed';
        }
        return new WP_Error( 'gdrive_sharing_' . $kind, substr( $message, 0, 200 ), [ 'kind' => $kind, 'status' => $code ] );
    }

    public function get_file_metadata( $file_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            return $this->service->files->get($file_id, array(
                'fields' => 'id, name, mimeType, webViewLink, iconLink, parents',
                'supportsAllDrives' => true
            ));
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    public function create_folder( $name, $parent_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            // Check if folder exists
            $escaped_name = self::quote_query_value( $name );
            $q = sprintf("mimeType='application/vnd.google-apps.folder' and trashed=false and name='%s' and '%s' in parents", $escaped_name, $parent_id);
            $files = $this->service->files->listFiles(array(
                'q' => $q,
                'fields' => 'files(id, name, mimeType)',
                'supportsAllDrives' => true,
                'includeItemsFromAllDrives' => true
            ));
            
            if ( count( $files->getFiles() ) > 0 ) {
                return $files->getFiles()[0];
            }

            // Create new
            $fileMetadata = new Google_Service_Drive_DriveFile(array(
                'name' => $name,
                'mimeType' => 'application/vnd.google-apps.folder',
                'parents' => array($parent_id)
            ));
            return $this->service->files->create($fileMetadata, array(
                'fields' => 'id, name, mimeType',
                'supportsAllDrives' => true
            ));
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    public function create_unique_folder( $name, $parent_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $fileMetadata = new Google_Service_Drive_DriveFile(array(
                'name' => $name,
                'mimeType' => 'application/vnd.google-apps.folder',
                'parents' => array($parent_id)
            ));
            return $this->service->files->create($fileMetadata, array(
                'fields' => 'id, name, mimeType, webViewLink',
                'supportsAllDrives' => true
            ));
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    /** Create a native Doc with inherited folder access and a reconciliation tag. */
    public function create_draft_document( $name, $parent_id, $effect_key ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $metadata = new Google_Service_Drive_DriveFile( [
                'name' => $name,
                'mimeType' => 'application/vnd.google-apps.document',
                'parents' => [ $parent_id ],
                'appProperties' => [ 'iarf_meeting_draft_effect' => $effect_key ],
            ] );
            // Deliberately do not call set_file_permissions: inherit the folder's access.
            return $this->service->files->create( $metadata, [
                'fields' => 'id,name,mimeType,webViewLink',
                'supportsAllDrives' => true,
            ] );
        } catch ( Throwable $error ) {
            // A transport error does not prove that files.create had no effect.
            return new WP_Error( 'gdrive_draft_document_ambiguous', 'The document creation outcome requires reconciliation.', [ 'status' => 503, 'reconciliation_required' => true ] );
        }
    }

    /** Find at most one tagged native Doc. Never create as a recovery fallback. */
    public function find_draft_document( $parent_id, $effect_key ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        $escape = static function ( $value ) { return self::quote_query_value( $value ); };
        try {
            $result = $this->service->files->listFiles( [
                'q' => "trashed=false and mimeType='application/vnd.google-apps.document' and '" . $escape( $parent_id ) . "' in parents and appProperties has { key='iarf_meeting_draft_effect' and value='" . $escape( $effect_key ) . "' }",
                'fields' => 'nextPageToken,incompleteSearch,files(id,name,mimeType,webViewLink)',
                'pageSize' => 2,
                'supportsAllDrives' => true,
                'includeItemsFromAllDrives' => true,
            ] );
            $files = $result->getFiles();
            if ( count( $files ) > 1 || $result->getNextPageToken() || $result->getIncompleteSearch() ) {
                return new WP_Error( 'gdrive_draft_document_reconciliation', 'The document search could not establish one unique result.', [ 'status' => 409, 'reconciliation_required' => true ] );
            }
            return $files[0] ?? null;
        } catch ( Throwable $error ) {
            return new WP_Error( 'gdrive_draft_document_reconciliation', 'The document search requires reconciliation.', [ 'status' => 503, 'reconciliation_required' => true ] );
        }
    }

    /**
     * A new file takes its folder's access. Only the group's "anyone with the link" setting adds a link, and
     * callers pass the setting of the group the folder belongs to.
     */
    public function create_google_file( $name, $mimeType, $parent_id, $open_to = IARF_Group_Documents_Access::MEMBERS, $uploader = 0 ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $fileMetadata = $this->file_metadata( array(
                'name' => $name,
                'mimeType' => $mimeType,
                'parents' => array($parent_id)
            ), (int) $uploader );
            $file = $this->service->files->create($fileMetadata, array(
                'fields' => 'id, name, mimeType, webViewLink, iconLink',
                'supportsAllDrives' => true
            ));

            if ( ! is_wp_error( $file ) && isset( $file->id ) && IARF_Group_Documents_Access::grants_links( $open_to ) ) {
                $sharing_res = $this->set_file_permissions( $file->id, 'reader' );
                if ( is_wp_error( $sharing_res ) ) {
                    error_log( 'iarf-network: GDrive Auto-share Error in create_google_file: ' . $sharing_res->get_error_message() );
                }
            }

            return $file;
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    public function copy_file( $file_id, $name, $parent_id, $open_to = IARF_Group_Documents_Access::MEMBERS ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $fileMetadata = new Google_Service_Drive_DriveFile(array(
                'name' => $name,
                'parents' => array($parent_id)
            ));
            $file = $this->service->files->copy($file_id, $fileMetadata, array(
                'fields' => 'id, name, mimeType, webViewLink, iconLink',
                'supportsAllDrives' => true
            ));

            if ( ! is_wp_error( $file ) && isset( $file->id ) && IARF_Group_Documents_Access::grants_links( $open_to ) ) {
                $sharing_res = $this->set_file_permissions( $file->id, 'reader' );
                if ( is_wp_error( $sharing_res ) ) {
                    error_log( 'iarf-network: GDrive Auto-share Error in copy_file: ' . $sharing_res->get_error_message() );
                }
            }

            return $file;
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    public function create_shortcut( $name, $target_id, $parent_id, $open_to = IARF_Group_Documents_Access::MEMBERS ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $shortcutDetails = new Google_Service_Drive_DriveFileShortcutDetails();
            $shortcutDetails->setTargetId( $target_id );

            $fileMetadata = new Google_Service_Drive_DriveFile(array(
                'name' => $name,
                'mimeType' => 'application/vnd.google-apps.shortcut',
                'parents' => array($parent_id),
                'shortcutDetails' => $shortcutDetails
            ));

            $file = $this->service->files->create($fileMetadata, array(
                'fields' => 'id, name, mimeType, webViewLink, iconLink',
                'supportsAllDrives' => true
            ));

            if ( ! is_wp_error( $file ) && isset( $file->id ) && IARF_Group_Documents_Access::grants_links( $open_to ) ) {
                $sharing_res = $this->set_file_permissions( $file->id, 'reader' );
                if ( is_wp_error( $sharing_res ) ) {
                    error_log( 'iarf-network: GDrive Auto-share Error in create_shortcut: ' . $sharing_res->get_error_message() );
                }
                // The target is shared only where links are open: a target outside the group keeps its own access otherwise.
                $target_sharing_res = $this->set_file_permissions( $target_id, 'reader' );
                if ( is_wp_error( $target_sharing_res ) ) {
                    error_log( 'iarf-network: GDrive Auto-share Target Error in create_shortcut: ' . $target_sharing_res->get_error_message() );
                }
            }

            return $file;
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    public function upload_file( $file_array, $parent_id, $open_to = IARF_Group_Documents_Access::MEMBERS, $uploader = 0 ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        
        try {
            // Use chunked upload if class available (Resumable)
            if ( class_exists( 'Google_Http_MediaFileUpload' ) ) {
                $this->client->setDefer(true);
                
                $fileMetadata = $this->file_metadata( array(
                    'name' => $file_array['name'],
                    'parents' => array($parent_id)
                ), (int) $uploader );
                
                $request = $this->service->files->create($fileMetadata, array('supportsAllDrives' => true));
                
                // 1MB Chunk
                $chunkSizeBytes = 1 * 1024 * 1024;
                
                $media = new Google_Http_MediaFileUpload(
                    $this->client,
                    $request,
                    $file_array['type'],
                    null,
                    true,
                    $chunkSizeBytes
                );
                $media->setFileSize(filesize($file_array['tmp_name']));

                $status = false;
                $handle = fopen($file_array['tmp_name'], "rb");
                while (!$status && !feof($handle)) {
                    $chunk = fread($handle, $chunkSizeBytes);
                    $status = $media->nextChunk($chunk);
                }
                fclose($handle);
                
                $this->client->setDefer(false);
                
                // Fetch fields for the new file
                if ( $status && isset($status->id) ) {
                     $file = $this->service->files->get($status->id, array('fields' => 'id, name, mimeType, thumbnailLink, webViewLink'));
                     
                     if ( ! is_wp_error( $file ) && isset( $file->id ) && IARF_Group_Documents_Access::grants_links( $open_to ) ) {
                         $sharing_res = $this->set_file_permissions( $file->id, 'reader' );
                         if ( is_wp_error( $sharing_res ) ) {
                             error_log( 'iarf-network: GDrive Auto-share Error in upload_file (chunked): ' . $sharing_res->get_error_message() );
                         }
                     }
                     return $file;
                }
                return new WP_Error( 'gdrive_upload', 'Upload failed to complete' );

            } else {
                // Fallback to simple upload (not optimal for large files)
                $fileMetadata = $this->file_metadata( array(
                    'name' => $file_array['name'],
                    'parents' => array($parent_id)
                ), (int) $uploader );
                $content = file_get_contents($file_array['tmp_name']);
                $file = $this->service->files->create($fileMetadata, array(
                    'data' => $content,
                    'mimeType' => $file_array['type'],
                    'uploadType' => 'multipart',
                    'fields' => 'id, name, mimeType, thumbnailLink, webViewLink',
                    'supportsAllDrives' => true
                ));

                if ( ! is_wp_error( $file ) && isset( $file->id ) && IARF_Group_Documents_Access::grants_links( $open_to ) ) {
                    $sharing_res = $this->set_file_permissions( $file->id, 'reader' );
                    if ( is_wp_error( $sharing_res ) ) {
                        error_log( 'iarf-network: GDrive Auto-share Error in upload_file (simple): ' . $sharing_res->get_error_message() );
                    }
                }
                
                return $file;
            }
        } catch ( Exception $e ) {
            if ( $this->client ) $this->client->setDefer(false);
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    /** A new file's metadata. A member's upload or new document carries the uploader's private property; other files carry none. */
    private function file_metadata( array $fields, int $uploader ) {
        $properties = IARF_Group_Documents_Change::app_properties( $uploader );
        if ( $properties ) $fields['appProperties'] = $properties;
        return new Google_Service_Drive_DriveFile( $fields );
    }

    /**
     * What a change to a Drive item needs to know: whether it is a folder, its parent IDs and its uploader.
     * A refusal from Drive that says the item is absent is the same as one outside the group; any other
     * failure is retried later, never taken for permission.
     */
    public function item_change_state( $file_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        $ids = $this->valid_drive_ids( [ $file_id ] );
        if ( count( $ids ) !== 1 ) return $this->object_refusal();
        try {
            $meta = $this->service->files->get( $ids[0], [
                'fields' => 'id, mimeType, parents, appProperties',
                'supportsAllDrives' => true,
            ] );
        } catch ( Throwable $error ) {
            return $this->drive_says_absent( $error ) ? $this->object_refusal() : $this->drive_unavailable();
        }
        if ( ! is_object( $meta ) ) return $this->object_refusal();
        return [
            'is_folder' => 'application/vnd.google-apps.folder' === $meta->getMimeType(),
            'parents'   => $this->valid_drive_ids( (array) $meta->getParents() ),
            'uploader'  => IARF_Group_Documents_Change::uploader_of( $meta->getAppProperties() ),
        ];
    }

    /**
     * The folders from a folder up to the group's root, nearest first. A folder with other than one parent, or
     * one that does not lead to a root within the lookup budget, is refused: the chain must be certain.
     *
     * @param string   $folder_id Folder ID from a request or from Drive.
     * @param string[] $root_ids  The group's configured folders.
     * @return string[]|WP_Error
     */
    public function folder_chain( $folder_id, array $root_ids ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        $ids = $this->valid_drive_ids( [ $folder_id ] );
        $roots = $this->valid_drive_ids( $root_ids );
        if ( count( $ids ) !== 1 || empty( $roots ) ) return $this->object_refusal();

        $root_lookup = array_fill_keys( $roots, true );
        $chain = [];
        $current = $ids[0];
        for ( $depth = 0; $depth < 16; $depth++ ) {
            $chain[] = $current;
            if ( isset( $root_lookup[ $current ] ) ) return $chain;

            $this->load_parent_metadata( [ $current ] );
            if ( isset( $this->folder_parent_unknown[ $current ] ) ) return $this->drive_unavailable();
            $parents = (array) ( $this->folder_parent_cache[ $current ] ?? [] );
            if ( count( $parents ) !== 1 ) return $this->object_refusal();
            $current = $parents[0];
        }
        return $this->object_refusal();
    }

    public function delete_file( $file_id ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            // Google Drive API uses 'trashed' metadata to "delete" without permanent removal immediately
            $fileMetadata = new Google_Service_Drive_DriveFile(array(
                'trashed' => true
            ));
            // Request 'parents' to allow cache invalidation
            return $this->service->files->update($file_id, $fileMetadata, array('fields' => 'id, parents', 'supportsAllDrives' => true));
        } catch ( Exception $e ) {
            // A folder that was already removed manually is already in the
            // desired lifecycle state and must not make its meeting undeletable.
            if ( (int) $e->getCode() === 404 ) return true;
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }

    public function rename_file( $file_id, $new_name ) {
        if ( ! $this->is_active() ) return $this->inactive_wp_error();
        try {
            $fileMetadata = new Google_Service_Drive_DriveFile(array(
                'name' => $new_name
            ));
            // Request 'parents' to allow cache invalidation
            return $this->service->files->update($file_id, $fileMetadata, array('fields' => 'id, name, parents', 'supportsAllDrives' => true));
        } catch ( Exception $e ) {
            return new WP_Error( 'gdrive_api', $e->getMessage() );
        }
    }
}
