<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-url-service.php';

/**
 * Finds media rows by ID or stored URL and decides who may reuse them.
 */
class Community_Tour_Media_Lookup_Service {
    private $media_rows_by_id = array();
    private $media_rows_by_url = array();
    private $tours_edited_by_user = array();

    /**
     * Load the rows for a page of media in a few queries.
     */
    public function prime_media_rows_for_response( $media_items ) {
        $ids = array();
        $urls = array();
        foreach ( (array) $media_items as $item ) {
            if ( is_string( $item ) ) {
                $urls = array_merge( $urls, array_filter( array_map( 'trim', explode( ',', $item ) ) ) );
            } elseif ( is_array( $item ) ) {
                $media_id = absint( ! empty( $item['media_id'] ) ? $item['media_id'] : ( $item['id'] ?? 0 ) );
                if ( $media_id > 0 ) {
                    $ids[] = $media_id;
                } elseif ( ! empty( $item['url'] ) && is_string( $item['url'] ) ) {
                    $urls[] = $item['url'];
                }
            }
        }

        $legacy_urls = array();
        foreach ( array_unique( $urls ) as $url ) {
            $media_id = Community_Tour_Media_URL::claimed_media_id( $url );
            if ( $media_id > 0 ) {
                $ids[] = $media_id;
            } elseif ( ! array_key_exists( $url, $this->media_rows_by_url ) && $this->is_managed_upload_url( $url ) ) {
                $legacy_urls[] = $url;
            }
        }

        global $wpdb;
        $ids = array_diff( array_unique( $ids ), array_keys( $this->media_rows_by_id ) );
        foreach ( array_chunk( $ids, 200 ) as $id_chunk ) {
            $this->media_rows_by_id += array_fill_keys( $id_chunk, null );
            $placeholders = implode( ',', array_fill( 0, count( $id_chunk ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are in the interpolated list
            foreach ( $this->query_rows( $wpdb->prepare( "m.id IN ({$placeholders})", $id_chunk ) ) as $row ) {
                $this->media_rows_by_id[ (int) $row['id'] ] = $row;
            }
        }
        foreach ( array_chunk( $legacy_urls, 100 ) as $url_chunk ) {
            $this->load_legacy_rows( $url_chunk );
        }
    }

    private function query_rows( $where ) {
        global $wpdb;
        return (array) $wpdb->get_results(
            "SELECT m.*, t.visibility AS tour_visibility
            FROM {$wpdb->prefix}ct_media m
            LEFT JOIN {$wpdb->prefix}ct_tours t ON t.id = m.tour_id
            WHERE {$where}
            ORDER BY m.id DESC
            LIMIT 500",
            ARRAY_A
        );
    }

    public function find_media_row_by_id( $media_id ) {
        $media_id = (int) $media_id;
        if ( $media_id > 0 && ! array_key_exists( $media_id, $this->media_rows_by_id ) ) {
            $this->prime_media_rows_for_response( array( array( 'media_id' => $media_id ) ) );
        }
        return $this->media_rows_by_id[ $media_id ] ?? null;
    }

    /**
     * Files uploaded before media became private were stored under their own
     * name, so the name in the URL finds the few rows worth comparing.
     */
    private function load_legacy_rows( $urls ) {
        global $wpdb;
        $names = array();
        $stems = array();
        foreach ( $urls as $url ) {
            $name = sanitize_file_name( wp_basename( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
            $names[] = $wpdb->prepare( 'm.file_name = %s', $name );
            // The row has the plain name. The file may have a size, and before it
            // the number WordPress adds to a name that is taken: photo-1-large.webp.
            $stem = pathinfo( $name, PATHINFO_FILENAME );
            foreach ( array( '/(?<=.)-(?:thumb|large|card|hero)$/i', '/(?<=.)-\d+$/' ) as $suffix ) {
                $shorter = preg_replace( $suffix, '', $stem );
                if ( $shorter !== $stem ) {
                    $stem    = $shorter;
                    $stems[] = $wpdb->prepare( 'm.file_name LIKE %s', $wpdb->esc_like( $stem ) . '.%' );
                }
            }
        }

        $rows = $this->query_rows( implode( ' OR ', array_unique( array_merge( $names, $stems ) ) ) );
        foreach ( $urls as $url ) {
            $this->media_rows_by_url[ $url ] = null;
            foreach ( $rows as $row ) {
                if ( Community_Tour_Media_URL::matches_row( $url, $row ) ) {
                    $this->media_rows_by_url[ $url ] = $row;
                    break;
                }
            }
        }
    }

    private function is_managed_upload_url( $url ) {
        $uploads = wp_upload_dir();
        $base = rawurldecode( (string) wp_parse_url( (string) ( $uploads['baseurl'] ?? '' ), PHP_URL_PATH ) );
        $path = rawurldecode( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) );
        return 0 === strpos( $path, rtrim( $base, '/' ) . '/community-tour/' );
    }

    public function find_media_row_for_url( $url ) {
        $url = trim( (string) $url );
        $media_id = Community_Tour_Media_URL::claimed_media_id( $url );
        if ( $media_id > 0 ) {
            $row = $this->find_media_row_by_id( $media_id );
            return Community_Tour_Media_URL::matches_row( $url, $row ) ? $row : null;
        }
        if ( ! array_key_exists( $url, $this->media_rows_by_url ) ) {
            if ( ! $this->is_managed_upload_url( $url ) ) {
                return null;
            }
            $this->load_legacy_rows( array( $url ) );
        }
        return $this->media_rows_by_url[ $url ];
    }

    /**
     * Whether the current user may put this media into something other people
     * will see. Being able to look at a photo is not enough: a story or a tour
     * shows it to its own audience, which may be a wider one.
     */
    public function can_reference_media_row( $row, $expected_tour_id = 0, $trusted = false ) {
        if ( ! is_array( $row ) ) {
            return false;
        }
        $user_id = (int) get_current_user_id();
        if (
            $trusted
            || current_user_can( 'manage_options' )
            || ( $user_id > 0 && (int) ( $row['user_id'] ?? 0 ) === $user_id )
        ) {
            return true;
        }

        $tour_id = (int) $expected_tour_id;
        if ( $tour_id <= 0 || $user_id <= 0 ) {
            return false;
        }
        if (
            Community_Tour_Media_Reference_Service::has_tour_content_reference( $row, $tour_id )
            || Community_Tour_Media_Reference_Service::is_in_own_story( $row, $tour_id, $user_id )
        ) {
            return true;
        }
        return $this->can_edit_tour( $tour_id, $user_id )
            && (
                Community_Tour_Media_Reference_Service::row_belongs_to_tour( $row, $tour_id )
                || Community_Tour_Media_Reference_Service::is_media_referenced_by_tour( $row, $tour_id )
            );
    }

    private function can_edit_tour( $tour_id, $user_id ) {
        $key = $tour_id . ':' . $user_id;
        if ( ! isset( $this->tours_edited_by_user[ $key ] ) ) {
            require_once __DIR__ . '/class-story-access-service.php';
            $access = Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id );
            $this->tours_edited_by_user[ $key ] = ! empty( $access['can_edit'] );
        }
        return $this->tours_edited_by_user[ $key ];
    }

    /**
     * The upright copy without location or device data that may be embedded in
     * a document. The original never leaves the server this way.
     */
    public function resolve_media_path_for_request( $file_url, $tour_id, $request = null ) {
        $row = $this->find_media_row_for_url( $file_url );
        if ( ! is_array( $row ) || (int) ( $row['tour_id'] ?? 0 ) !== (int) $tour_id ) {
            return new WP_Error( 'media_not_registered', __( 'The media URL is not registered to this tour.', 'community-tour' ), array( 'status' => 404 ) );
        }
        if ( ! Community_Tour_Media_Reference_Service::can_request_access_media( $row, $request ) ) {
            return new WP_Error( 'forbidden', __( 'Not authorized to access this media item.', 'community-tour' ), array( 'status' => 403 ) );
        }

        return Community_Tour_Media_Derivative_Service::current_derivative_path( $row, 'large' );
    }
}
