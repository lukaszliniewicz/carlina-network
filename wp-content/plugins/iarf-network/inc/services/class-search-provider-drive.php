<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Drive extends IARF_Search_Provider_Base {
    const DEFAULT_TRUSTEE_GROUP_SLUG = 'trustees-work-group';

    protected $key = 'gdrive';
    protected $result_noun = 'file';
    protected $icon = 'drive';
    protected $order = 100;
    protected $scopes = [ 'global' ];
    protected $audience = 'member';
    protected $default_enabled = false;
    protected $execution = 'remote';
    private $root_ids = null;
    protected $truncated = false;

    protected function display_label( $scope ) {
        unset( $scope );
        // Filters the name of the Drive source in search.
        return apply_filters( 'iarf_drive_source_label', _x( 'Drive', 'search source', 'iarf-network' ) );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $scope, $group );
        if ( ! $this->actor_can_search_drive( $context ) ) return false;
        if ( ! class_exists( 'IARF_GDrive_Service' ) ) return false;
        $service = new IARF_GDrive_Service();
        return $service->is_active() && ! empty( $this->trustee_root_ids( $service ) );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $context, $group );
        $service = new IARF_GDrive_Service();
        $root_ids = $this->trustee_root_ids( $service );
        if ( empty( $root_ids ) ) return [];
        $files = $service->search_within_roots(
            $query->strongest_term(),
            $root_ids,
            min( 24, $query->candidate_limit() )
        );
        $this->truncated = $service->last_search_was_truncated();
        if ( is_wp_error( $files ) ) return $files;
        return $this->format_files( $files, $query );
    }

    /** Whether the last search stopped at its candidate cap while Drive had more name matches. */
    public function search_truncated() {
        return $this->truncated;
    }

    private function actor_can_search_drive( IARF_Search_Access_Context $context ) {
        if ( $context->is_admin() ) return true;
        /**
         * Filters the member types whose holders, besides administrators, may search the trustee Drive. Return a list
         * of BuddyPress member type slugs.
         */
        $member_types = (array) apply_filters(
            'iarf_network_trustee_member_type_slugs',
            [ 'trustees', 'trustee' ]
        );
        foreach ( $member_types as $member_type ) {
            if ( $context->has_member_type( $member_type ) ) return true;
        }
        return false;
    }

    private function trustee_group_id() {
        $configured_id = defined( 'IARF_TRUSTEE_DRIVE_GROUP_ID' )
            ? (int) IARF_TRUSTEE_DRIVE_GROUP_ID
            : 0;
        /**
         * Filters the ID of the group whose Drive folders the trustee search covers. Return 0 to have the group
         * looked up by its slug instead.
         */
        $configured_id = (int) apply_filters(
            'iarf_network_trustee_drive_group_id',
            $configured_id
        );
        if ( $configured_id > 0 ) return $configured_id;
        if ( ! function_exists( 'groups_get_id' ) ) return 0;

        /**
         * Filters the group slugs tried, in order, to find the group whose Drive folders the trustee search covers.
         * Return a list of slugs; it is only used when no group ID is set.
         */
        $slugs = (array) apply_filters(
            'iarf_network_trustee_drive_group_slugs',
            [ self::DEFAULT_TRUSTEE_GROUP_SLUG ]
        );
        foreach ( $slugs as $slug ) {
            $group_id = (int) groups_get_id( sanitize_title( (string) $slug ) );
            if ( $group_id > 0 ) return $group_id;
        }
        return 0;
    }

    private function trustee_root_ids( IARF_GDrive_Service $service ) {
        if ( is_array( $this->root_ids ) ) return $this->root_ids;
        $this->root_ids = [];
        $group_id = $this->trustee_group_id();
        if ( $group_id <= 0 ) return $this->root_ids;

        foreach ( (array) $service->get_group_folders( $group_id ) as $folder ) {
            if ( is_array( $folder ) ) {
                $root_id = $folder['id'] ?? '';
            } elseif ( is_object( $folder ) ) {
                $root_id = $folder->id ?? '';
            } else {
                $root_id = $folder;
            }
            $root_id = trim( (string) $root_id );
            if ( preg_match( '/^[A-Za-z0-9_-]+$/', $root_id ) ) {
                $this->root_ids[] = $root_id;
            }
        }
        $this->root_ids = array_values( array_unique( $this->root_ids ) );
        return $this->root_ids;
    }

    protected function format_files( $files, IARF_Search_Query $query ) {
        $results = [];
        foreach ( (array) $files as $file ) {
            $file = (array) $file;
            $type = self::type_key( $file['mime'] ?? '' );
            $type_label = self::type_label( $type );
            $type_search = $type . ' ' . $type_label;
            if ( ! $query->matches( $file['name'] ?? '', '', $type_search ) ) continue;
            $results[] = $this->result( [
                'id'          => $file['id'] ?? md5( $file['url'] ?? '' ),
                'type'        => $type,
                'title'       => $file['name'] ?? __( 'Drive item', 'iarf-network' ),
                'excerpt'     => sprintf(
                    /* translators: %s: kind of Google Drive file, such as "PDF" or "Spreadsheet". */
                    __( 'Google Drive %s', 'iarf-network' ),
                    $type_label
                ),
                'url'         => $file['url'] ?? '',
                'image'       => $file['thumbnail'] ?? '',
                'image_shape' => 'landscape',
                'meta'        => ! empty( $file['modified'] )
                    ? sprintf(
                        /* translators: %s: date the Google Drive file was last changed. */
                        __( 'Modified %s', 'iarf-network' ),
                        wp_date( get_option( 'date_format' ), strtotime( $file['modified'] ) )
                    )
                    : __( 'Google Drive', 'iarf-network' ),
                'score'       => $query->score( $file['name'] ?? '', '', $type_search, $file['modified'] ?? '' ),
                'sort_date'   => $file['modified'] ?? '',
            ] );
        }
        return $results;
    }

    /**
     * The result type key for a Drive MIME type. Clients read these keys, so
     * they stay English whatever the request's language.
     *
     * @param string $mime Drive MIME type.
     * @return string
     */
    protected static function type_key( $mime ) {
        $mime = strtolower( (string) $mime );
        if ( str_contains( $mime, 'folder' ) ) return 'folder';
        if ( str_contains( $mime, 'pdf' ) ) return 'pdf';
        if ( str_contains( $mime, 'sheet' ) || str_contains( $mime, 'excel' ) ) return 'spreadsheet';
        if ( str_contains( $mime, 'document' ) || str_contains( $mime, 'word' ) ) return 'document';
        if ( str_contains( $mime, 'image' ) ) return 'image';
        if ( str_contains( $mime, 'presentation' ) || str_contains( $mime, 'powerpoint' ) ) return 'presentation';
        return 'file';
    }

    /**
     * The reader's name for a Drive result type.
     *
     * @param string $type Key from type_key().
     * @return string
     */
    protected static function type_label( $type ) {
        switch ( $type ) {
            case 'folder':
                return __( 'Folder', 'iarf-network' );
            case 'pdf':
                return __( 'PDF', 'iarf-network' );
            case 'spreadsheet':
                return __( 'Spreadsheet', 'iarf-network' );
            case 'document':
                return __( 'Document', 'iarf-network' );
            case 'image':
                return __( 'Image', 'iarf-network' );
            case 'presentation':
                return __( 'Presentation', 'iarf-network' );
            default:
                return __( 'File', 'iarf-network' );
        }
    }
}
