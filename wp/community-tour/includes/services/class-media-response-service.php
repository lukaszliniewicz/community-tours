<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Projects media into protected, derivative-aware REST response variants.
 */
class Community_Tour_Media_Response_Service {
    /** The address of a private file has no ending, and a list of addresses has no other place to say that one is a video. */
    public const VIDEO_MARK = '#video.mp4';

    private $lookup_service;

    public function __construct( $lookup_service ) {
        $this->lookup_service = $lookup_service;
    }

    private function guess_media_type( $url = '', $mime_type = '' ) {
        $mime_type = strtolower( (string) $mime_type );
        if ( 0 === strpos( $mime_type, 'video/' ) ) {
            return 'video';
        }
        if ( 0 === strpos( $mime_type, 'image/' ) ) {
            return 'image';
        }

        return preg_match( '/\.(mp4|webm|mov|m4v|avi|ogg)(\?|#|$)/i', (string) $url ) ? 'video' : 'image';
    }

    /**
     * Sign the media the current user may use, for content that has not been
     * checked by saving it, such as a draft. The rest is left out.
     */
    public function sign_media_items_for_current_user( $media_items, $request, $tour_id ) {
        $allowed = array();
        foreach ( (array) $media_items as $item ) {
            $row = is_array( $item ) ? $this->find_row_for_item( $item ) : null;
            if ( is_array( $row ) && $this->lookup_service->can_reference_media_row( $row, $tour_id ) ) {
                $allowed[] = $item;
            }
        }
        return $this->enrich_media_items_for_response( $allowed, $request, $tour_id );
    }

    /**
     * Sign the addresses of the tour's own media inside a link or an editor's
     * text. Saving does not check texts, so any other media stays unsigned.
     */
    public function sign_text( $text, $request, $tour_id ) {
        if ( ! Community_Tour_Media_URL::is_media_route( $text ) ) {
            return $text;
        }
        return preg_replace_callback(
            Community_Tour_Signed_Media_URL::ADDRESS_IN_TEXT,
            function( $matches ) use ( $request, $tour_id ) {
                $url = Community_Tour_Signed_Media_URL::unsign_text( html_entity_decode( $matches[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
                $row = Community_Tour_Media_URL::is_media_route( $url ) ? $this->lookup_service->find_media_row_for_url( $url ) : null;
                return is_array( $row ) && Community_Tour_Media_Reference_Service::row_belongs_to_tour( $row, $tour_id )
                    ? Community_Tour_Signed_Media_URL::add_signature( $url, 'media:' . (int) $row['id'], (int) $tour_id, $request )
                    : $matches[0];
            },
            (string) $text
        );
    }

    private function find_row_for_item( $item ) {
        $media_id = (int) ( ! empty( $item['media_id'] ) ? $item['media_id'] : ( $item['id'] ?? 0 ) );
        return $media_id > 0
            ? $this->lookup_service->find_media_row_by_id( $media_id )
            : $this->lookup_service->find_media_row_for_url( $item['url'] ?? ( $item['file_url'] ?? '' ) );
    }

    /**
     * Without a request the URLs are unsigned, which is the form to store.
     */
    public function build_response_media_item( $item, $request = null, $access_tour_id = 0 ) {
        if ( ! is_array( $item ) ) {
            return null;
        }

        $row = $this->find_row_for_item( $item );
        $mime_type = sanitize_text_field( ! empty( $item['mime_type'] ) ? $item['mime_type'] : ( $row['mime_type'] ?? '' ) );
        $item['url'] = is_array( $row )
            ? Community_Tour_Media_Storage::delivery_url( $row, $request, (int) $access_tour_id )
            : esc_url_raw( ! empty( $item['url'] ) ? $item['url'] : ( $item['file_url'] ?? '' ) );
        $item['type'] = ! empty( $item['type'] )
            ? sanitize_text_field( $item['type'] )
            : $this->guess_media_type( $item['url'], $mime_type );
        $item['id'] = (int) ( $row['id'] ?? ( $item['media_id'] ?? 0 ) );
        $item['media_id'] = $item['id'];
        $item['caption'] = sanitize_text_field( $item['caption'] ?? '' );
        $item['derivative_status'] = sanitize_key( $item['derivative_status'] ?? '' );
        foreach ( array( 'thumb_url', 'large_url', 'card_url', 'hero_url' ) as $field ) {
            $url = esc_url_raw( $item[ $field ] ?? '' );
            // Delivery addresses that came with the item may have expired.
            $item[ $field ] = is_array( $row ) && Community_Tour_Media_URL::is_media_route( $url ) ? '' : $url;
        }

        if ( is_array( $row ) && 'image' === $item['type'] ) {
            $item = array_merge(
                $item,
                Community_Tour_Media_Derivative_Service::get_media_response_fields( $row, $request, $access_tour_id )
            );
        } elseif ( 'video' === $item['type'] ) {
            $item['thumb_url'] = $item['thumb_url'] ?: esc_url_raw( $item['poster_url'] ?? '' );
            $item['large_url'] = $item['large_url'] ?: $item['url'];
        }

        $item['large_url'] = $item['large_url'] ?: $item['url'];
        $item['thumb_url'] = $item['thumb_url'] ?: $item['large_url'];
        $item['card_url'] = $item['card_url'] ?: $item['large_url'];
        $item['hero_url'] = $item['hero_url'] ?: $item['large_url'];
        return $item;
    }

    public function enrich_media_items_for_response( $media_items, $request = null, $access_tour_id = 0 ) {
        $normalized_items = array();
        if ( ! is_array( $media_items ) ) {
            return $normalized_items;
        }

        $this->lookup_service->prime_media_rows_for_response( $media_items );
        foreach ( $media_items as $item ) {
            $normalized = $this->build_response_media_item( is_array( $item ) ? $item : array(), $request, $access_tour_id );
            if ( is_array( $normalized ) && ! empty( $normalized['url'] ) ) {
                if ( 'image' === ( $normalized['type'] ?? '' ) ) {
                    $normalized['url'] = $this->get_preferred_response_image_url( $normalized, 'large' );
                }
                $normalized_items[] = $normalized;
            }
        }

        return $normalized_items;
    }

    public function normalize_image_url_list_for_response( $image_urls, $request = null, $access_tour_id = 0 ) {
        $normalized = array();
        $urls = array_filter( array_map( 'trim', explode( ',', (string) $image_urls ) ) );
        foreach ( $urls as $url ) {
            $item = $this->build_response_media_item(
                array( 'url' => esc_url_raw( $url ) ),
                $request,
                $access_tour_id
            );
            if ( is_array( $item ) && ! empty( $item['url'] ) ) {
                $item['url'] = $this->get_preferred_response_image_url( $item, 'large' );
                $normalized[] = $item;
            }
        }

        return $normalized;
    }

    public function get_preferred_image_url_list_for_response( $image_urls, $profile = 'large', $request = null, $access_tour_id = 0 ) {
        $urls = array();
        foreach ( $this->normalize_image_url_list_for_response( $image_urls, $request, $access_tour_id ) as $item ) {
            $url = $this->get_preferred_response_image_url( $item, $profile );
            if ( 'video' === $item['type'] && 'video' !== $this->guess_media_type( $url ) ) {
                $url .= self::VIDEO_MARK;
            }
            if ( '' !== $url && ! in_array( $url, $urls, true ) ) {
                $urls[] = $url;
            }
        }

        return implode( ',', $urls );
    }

    private function get_preferred_response_image_url( $item, $profile = 'large' ) {
        if ( ! is_array( $item ) ) {
            return '';
        }

        $profiles = array(
            'thumb' => array( 'thumb_url', 'card_url', 'large_url', 'hero_url', 'url' ),
            'card'  => array( 'card_url', 'large_url', 'thumb_url', 'hero_url', 'url' ),
            'hero'  => array( 'hero_url', 'large_url', 'card_url', 'thumb_url', 'url' ),
            'large' => array( 'large_url', 'hero_url', 'card_url', 'thumb_url', 'url' ),
        );
        $fields = isset( $profiles[ $profile ] ) ? $profiles[ $profile ] : $profiles['large'];
        foreach ( $fields as $field ) {
            if ( ! empty( $item[ $field ] ) ) {
                return esc_url_raw( $item[ $field ] );
            }
        }

        return '';
    }
}
