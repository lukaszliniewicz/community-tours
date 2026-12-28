<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
require_once __DIR__ . '/class-access-policy-service.php';
require_once __DIR__ . '/class-media-url-service.php';

/**
 * Resolves media ownership/references and enforces protected-media access.
 */
class Community_Tour_Media_Reference_Service {
    public static function can_request_access_media( $row, $request = null ) {
        $media_id = (int) ( $row['id'] ?? 0 );
        $tour_id = $request instanceof WP_REST_Request ? (int) $request->get_param( 'tour_id' ) : 0;

        // Signed URLs are only put into responses for people who may see the
        // media there, so they need no further look at the tour's content.
        if ( Community_Tour_Signed_Media_URL::verify_request( $request, 'media:' . $media_id, $tour_id ) ) {
            return true;
        }

        $current_user_id = get_current_user_id();
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }
        if ( $current_user_id > 0 && isset( $row['user_id'] ) && (int) $row['user_id'] === $current_user_id ) {
            return true;
        }
        if ( self::is_public_media( $row ) ) {
            return true;
        }

        if ( $tour_id <= 0 ) {
            $tour_id = (int) ( $row['tour_id'] ?? 0 );
        }
        if ( ! self::row_belongs_to_tour( $row, $tour_id ) ) {
            return false;
        }

        global $wpdb;
        $tour = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_tours WHERE id = %d",
                $tour_id
            ),
            ARRAY_A
        );
        if ( ! $tour ) {
            return false;
        }

        $access = Community_Tour_Access_Policy_Service::resolve_current_user_access( $tour, $request );
        if ( empty( $access['can_view'] ) ) {
            return false;
        }
        if ( self::has_tour_content_reference( $row, $tour_id ) ) {
            return true;
        }
        if (
            'public_no_stories' === (string) ( $tour['visibility'] ?? '' )
            && empty( $access['can_edit'] )
            && empty( $access['is_participant'] )
        ) {
            return false;
        }

        require_once __DIR__ . '/class-story-access-service.php';
        foreach ( self::get_story_references( $row, $tour_id ) as $story ) {
            if ( Community_Tour_Story_Access_Service::can_view_story( $story, $access ) ) {
                return true;
            }
        }
        return false;
    }

    public static function row_belongs_to_tour( $row, $tour_id ) {
        return (
            (int) ( $row['tour_id'] ?? 0 ) > 0
            && (int) ( $row['tour_id'] ?? 0 ) === (int) $tour_id
        );
    }

    public static function is_media_referenced_by_tour( $row, $tour_id ) {
        return self::has_tour_content_reference( $row, $tour_id )
            || ! empty( self::get_story_references( $row, $tour_id ) );
    }

    /**
     * Whether the tour itself, one of its days or one of its stops shows the
     * media. Everyone who may open the tour then sees it.
     */
    public static function has_tour_content_reference( $row, $tour_id ) {
        global $wpdb;
        $tour_id = (int) $tour_id;
        if ( $tour_id <= 0 || ! is_array( $row ) || empty( $row['id'] ) ) {
            return false;
        }

        // Columns: a list of URLs, a list of media items, or an editor's text.
        $tables = array(
            'ct_tours'      => array(
                'key'     => 'id',
                'columns' => array(
                    'loading_bg_url'   => 'urls',
                    'loading_icon_url' => 'urls',
                    'description'      => 'text',
                    'documents'        => 'text',
                    'content_sections' => 'text',
                ),
            ),
            'ct_tour_days'  => array(
                'key'     => 'tour_id',
                'columns' => array(
                    'image_url'   => 'urls',
                    'description' => 'text',
                ),
            ),
            'ct_tour_stops' => array(
                'key'     => 'tour_id',
                'columns' => array(
                    'image_url'        => 'urls',
                    'media'            => 'items',
                    'description'      => 'text',
                    'documents'        => 'text',
                    'content_sections' => 'text',
                ),
            ),
        );
        // A tour's editors may paste addresses into their texts, which are not
        // checked when saved, so texts only count for the tour's own media.
        $counts_texts = self::row_belongs_to_tour( $row, $tour_id );

        foreach ( $tables as $table => $source ) {
            $columns = array_filter(
                $source['columns'],
                static function( $kind ) use ( $counts_texts ) {
                    return 'text' !== $kind || $counts_texts;
                }
            );
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- fixed column names, and prefilter_sql() prepares each clause
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT ' . implode( ', ', array_keys( $columns ) ) . " FROM {$wpdb->prefix}{$table}
                    WHERE {$source['key']} = %d AND (" . self::prefilter_sql( array_keys( $columns ), $row ) . ')',
                    $tour_id
                ),
                ARRAY_A
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
            foreach ( (array) $rows as $content ) {
                foreach ( $columns as $column => $kind ) {
                    if ( self::column_names_row( $content[ $column ] ?? '', $kind, $row ) ) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Whether one of a person's own stories in the tour shows the media.
     */
    public static function is_in_own_story( $row, $tour_id, $user_id ) {
        foreach ( self::get_story_references( $row, $tour_id ) as $story ) {
            if ( (int) $user_id > 0 && (int) $story['user_id'] === (int) $user_id ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a story already names a media ID that has only just been given
     * out. Such a reference was written before the photo existed, so it must
     * not become valid for it.
     */
    public static function is_named_before_upload( $media_id ) {
        global $wpdb;
        $row = array( 'id' => (int) $media_id );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- fixed column names, and prefilter_sql() prepares each clause
        $stories = $wpdb->get_results(
            "SELECT photo_url, media FROM {$wpdb->prefix}ct_stories
            WHERE " . self::prefilter_sql( array( 'photo_url', 'media' ), $row ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        foreach ( (array) $stories as $story ) {
            if ( self::story_names_row( $story, $row ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Addresses and markers under which a row may be found in stored content.
     */
    public static function reference_patterns_for_row( $row ) {
        $row = is_array( $row ) ? $row : array();
        $media_id = (int) ( $row['id'] ?? 0 );
        $patterns = array();
        if ( $media_id > 0 ) {
            $patterns[] = '/community-tour/v1/media/' . $media_id . '/';
            $patterns[] = '"media_id":' . $media_id . ',';
            $patterns[] = '"media_id":' . $media_id . '}';
            $patterns[] = '"media_id":"' . $media_id . '"';
        }
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        foreach ( array_merge( array( $row['file_url'] ?? '' ), (array) ( $metadata['legacy_urls'] ?? array() ) ) as $url ) {
            $path = is_string( $url ) ? wp_parse_url( $url, PHP_URL_PATH ) : '';
            if ( ! is_string( $path ) || '' === $path || Community_Tour_Media_URL::is_media_route( $url ) ) {
                continue;
            }
            // JSON spells letters like é in its own way.
            foreach ( array( $path, rawurldecode( $path ), str_replace( '\\/', '/', trim( (string) wp_json_encode( rawurldecode( $path ) ), '"' ) ) ) as $address ) {
                $patterns[] = $address;
                // Older versions kept the smaller pictures next to the photo, in any format.
                foreach ( Community_Tour_Media_URL::PROFILES as $profile ) {
                    $patterns[] = preg_replace( '#\.[a-z0-9]+$#iD', '', $address ) . "-{$profile}.";
                }
            }
        }
        return array_values( array_unique( $patterns ) );
    }

    /**
     * A cheap condition that lets through every text that could name the row,
     * and some that do not. The caller checks what comes back exactly.
     */
    private static function prefilter_sql( $columns, $row ) {
        global $wpdb;
        $media_id = (int) $row['id'];
        $needles = array(
            "/media/{$media_id}/",
            "\\/media\\/{$media_id}\\/",
            "%2Fmedia%2F{$media_id}%2F",
            "\"media_id\":{$media_id}",
            "\"id\":{$media_id}",
        );
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        foreach ( array_merge( array( $row['file_url'] ?? '' ), (array) ( $metadata['legacy_urls'] ?? array() ) ) as $url ) {
            if ( ! is_string( $url ) || '' === $url || Community_Tour_Media_URL::is_media_route( $url ) ) {
                continue;
            }
            $stem = pathinfo( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ), PATHINFO_FILENAME );
            if ( '' !== $stem ) {
                $needles[] = $stem;
                $needles[] = rawurldecode( $stem );
                $needles[] = trim( (string) wp_json_encode( rawurldecode( $stem ) ), '"' );
            }
        }

        $clauses = array();
        foreach ( array_unique( $needles ) as $needle ) {
            foreach ( $columns as $column ) {
                $clauses[] = $wpdb->prepare( "{$column} LIKE %s", '%' . $wpdb->esc_like( $needle ) . '%' );
            }
        }
        return implode( ' OR ', $clauses );
    }

    private static function column_names_row( $value, $kind, $row ) {
        $value = (string) $value;
        if ( '' === trim( $value ) ) {
            return false;
        }
        if ( 'items' === $kind ) {
            return self::items_name_row( $value, $row );
        }
        if ( 'urls' === $kind ) {
            return self::url_list_names_row( $value, $row );
        }

        $decoded = json_decode( $value, true );
        $texts = array( $value );
        if ( is_array( $decoded ) ) {
            $texts = array();
            array_walk_recursive(
                $decoded,
                static function( $text ) use ( &$texts ) {
                    if ( is_string( $text ) ) {
                        $texts[] = $text;
                    }
                }
            );
        }
        foreach ( $texts as $text ) {
            if ( Community_Tour_Media_URL::matches_row( $text, $row ) || Community_Tour_Media_URL::text_names_row( $text, $row ) ) {
                return true;
            }
        }
        return false;
    }

    private static function url_list_names_row( $urls, $row ) {
        foreach ( explode( ',', (string) $urls ) as $url ) {
            if ( Community_Tour_Media_URL::matches_row( $url, $row ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * A stored media item names its row by ID. Captions and other addresses in
     * it are the author's own words and count for nothing.
     */
    private static function items_name_row( $media, $row ) {
        $items = json_decode( (string) $media, true );
        foreach ( is_array( $items ) ? $items : array() as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $media_id = (int) ( ! empty( $item['media_id'] ) ? $item['media_id'] : ( $item['id'] ?? 0 ) );
            if ( $media_id > 0 ? $media_id === (int) $row['id'] : Community_Tour_Media_URL::matches_row( $item['url'] ?? '', $row ) ) {
                return true;
            }
        }
        return false;
    }

    private static function get_story_references( $row, $tour_id ) {
        global $wpdb;
        $tour_id = (int) $tour_id;
        if ( $tour_id <= 0 || ! is_array( $row ) || empty( $row['id'] ) ) {
            return array();
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- fixed column names, and prefilter_sql() prepares each clause
        $stories = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, tour_id, stop_id, parent_id, user_id, visibility, media, photo_url
                FROM {$wpdb->prefix}ct_stories
                WHERE tour_id = %d AND (" . self::prefilter_sql( array( 'media', 'photo_url' ), $row ) . ')
                ORDER BY id DESC
                LIMIT 200',
                $tour_id
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        return array_values(
            array_filter(
                (array) $stories,
                static function( $story ) use ( $row ) {
                    return self::story_names_row( $story, $row );
                }
            )
        );
    }

    private static function story_names_row( $story, $row ) {
        return self::items_name_row( $story['media'] ?? '', $row )
            || self::url_list_names_row( $story['photo_url'] ?? '', $row );
    }

    public static function is_public_media( $row ) {
        $visibility = isset( $row['tour_visibility'] ) ? (string) $row['tour_visibility'] : '';
        if ( ! empty( $row['is_protected'] ) || ! in_array( $visibility, array( 'public', 'public_no_stories' ), true ) ) {
            return false;
        }

        $tour_id = (int) ( $row['tour_id'] ?? 0 );
        if ( $tour_id <= 0 ) {
            return false;
        }
        if ( self::has_tour_content_reference( $row, $tour_id ) ) {
            return true;
        }
        if ( 'public' !== $visibility ) {
            return false;
        }

        require_once __DIR__ . '/class-story-access-service.php';
        foreach ( self::get_story_references( $row, $tour_id ) as $story ) {
            if ( 'tour' === Community_Tour_Story_Access_Service::get_effective_story_visibility( $story ) ) {
                return true;
            }
        }
        return false;
    }
}
