<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Turns submitted images and media into the form that is stored: addresses
 * without signatures, and only media the author may show to others.
 */
class Community_Tour_Media_Canonicalization_Service {
    private $lookup_service;
    private $response_service;
    private $rejected = array();

    public function __construct( $lookup_service, $response_service ) {
        $this->lookup_service = $lookup_service;
        $this->response_service = $response_service;
    }

    /**
     * What has been left out since the last call, so that the caller can say so
     * instead of saving without the photo.
     *
     * @return array List of array( 'url', 'media_id', 'reason' ), where the
     *               reason is 'not_allowed' or 'missing'.
     */
    public function take_rejected_media() {
        $rejected = $this->rejected;
        $this->rejected = array();
        return $rejected;
    }

    private function reject( $url, $media_id, $row ) {
        $this->rejected[] = array(
            'url'      => esc_url_raw( (string) $url ),
            'media_id' => (int) $media_id,
            'reason'   => is_array( $row ) ? 'not_allowed' : 'missing',
        );
    }

    /**
     * esc_url_raw() drops characters, which can turn a harmless address into that
     * of a photo. So an address is cleaned first, and then checked as it is stored.
     */
    private static function clean_url( $url ) {
        return is_string( $url ) ? esc_url_raw( trim( $url ) ) : '';
    }

    public function canonicalize_source_url( $file_url ) {
        $file_url = self::clean_url( $file_url );
        $row = $this->lookup_service->find_media_row_for_url( $file_url );
        return is_array( $row ) ? $this->stored_url( $row ) : $file_url;
    }

    private function stored_url( $row ) {
        return esc_url_raw( Community_Tour_Media_Storage::delivery_url( $row ) );
    }

    public function canonicalize_image_url_list( $image_urls, $expected_tour_id = 0, $trusted = false ) {
        $canonical_urls = array();
        foreach ( array_filter( array_map( array( __CLASS__, 'clean_url' ), explode( ',', (string) $image_urls ) ) ) as $url ) {
            $row = $this->lookup_service->find_media_row_for_url( $url );
            $allowed = is_array( $row )
                ? $this->lookup_service->can_reference_media_row( $row, $expected_tour_id, $trusted )
                : ! Community_Tour_Media_URL::is_media_route( $url );
            if ( ! $allowed ) {
                $this->reject( $url, Community_Tour_Media_URL::claimed_media_id( $url ), $row );
                continue;
            }
            $canonical_urls[] = is_array( $row ) ? $this->stored_url( $row ) : $url;
        }

        return implode( ',', array_unique( array_filter( $canonical_urls ) ) );
    }

    public function canonicalize_media_item_for_storage( $item, $expected_tour_id = 0, $trusted = false ) {
        if ( ! is_array( $item ) ) {
            return array();
        }

        $urls = array();
        foreach ( array( 'url', 'large_url', 'card_url', 'hero_url', 'thumb_url', 'poster_url' ) as $field ) {
            if ( isset( $item[ $field ] ) ) {
                $item[ $field ] = self::clean_url( $item[ $field ] );
                $urls[] = $item[ $field ];
            }
        }
        $urls = array_values( array_filter( $urls ) );
        $media_id = (int) ( ! empty( $item['media_id'] ) ? $item['media_id'] : ( $item['id'] ?? 0 ) );
        $row = $this->lookup_service->find_media_row_by_id( $media_id );
        if ( $media_id <= 0 ) {
            foreach ( $urls as $url ) {
                $row = $row ?? $this->lookup_service->find_media_row_for_url( $url );
            }
        }

        $allowed = is_array( $row )
            ? $this->lookup_service->can_reference_media_row( $row, $expected_tour_id, $trusted )
            : $media_id <= 0 && ! array_filter( $urls, array( 'Community_Tour_Media_URL', 'is_media_route' ) );
        if ( ! $allowed ) {
            $this->reject( $urls[0] ?? '', $media_id, $row );
            return array();
        }

        if ( is_array( $row ) ) {
            $item['id'] = (int) $row['id'];
            $item['media_id'] = (int) $row['id'];
            $item['url'] = $this->stored_url( $row );
            $item = $this->response_service->build_response_media_item( $item );
        } elseif ( ! empty( $urls ) ) {
            $item['url'] = $urls[0];
        }

        return $item;
    }

    public function canonicalize_media_payload_for_storage( $media_raw, $expected_tour_id = 0, $trusted = false ) {
        $items = is_string( $media_raw ) ? json_decode( $media_raw, true ) : $media_raw;
        if ( ! is_array( $items ) || empty( $items ) ) {
            return '';
        }

        $this->lookup_service->prime_media_rows_for_response( $items );
        $canonical = array();
        foreach ( $items as $item ) {
            $canonical[] = $this->canonicalize_media_item_for_storage( $item, $expected_tour_id, $trusted );
        }
        return wp_json_encode( array_values( array_filter( $canonical ) ) );
    }
}
