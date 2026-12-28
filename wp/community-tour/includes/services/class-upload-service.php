<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-upload-metadata-service.php';
require_once __DIR__ . '/class-upload-reservation-service.php';
require_once __DIR__ . '/class-media-lookup-service.php';
require_once __DIR__ . '/class-media-canonicalization-service.php';
require_once __DIR__ . '/class-media-response-service.php';
require_once __DIR__ . '/class-media-transform-service.php';
require_once __DIR__ . '/class-chunked-upload-service.php';

/**
 * The one entrance to media for controllers and other services.
 */
class Community_Tour_Upload_Service {
    private $metadata_service;
    private $reservation_service;
    private $lookup_service;
    private $canonicalization_service;
    private $response_service;
    private $transform_service;
    private $chunked_upload_service;

    public function __construct() {
        $this->metadata_service = new Community_Tour_Upload_Metadata_Service();
        $this->reservation_service = new Community_Tour_Upload_Reservation_Service();
        $this->lookup_service = new Community_Tour_Media_Lookup_Service();
        $this->response_service = new Community_Tour_Media_Response_Service( $this->lookup_service );
        $this->canonicalization_service = new Community_Tour_Media_Canonicalization_Service(
            $this->lookup_service,
            $this->response_service
        );
        $this->transform_service = new Community_Tour_Media_Transform_Service(
            $this->lookup_service,
            $this->metadata_service,
            $this->reservation_service
        );
        $this->chunked_upload_service = new Community_Tour_Chunked_Upload_Service(
            $this->transform_service,
            $this->reservation_service
        );
    }

    public function prime_media_rows_for_response( $media_items ) {
        return $this->lookup_service->prime_media_rows_for_response( $media_items );
    }

    public function metadata_for_response( $metadata ) {
        return $this->metadata_service->metadata_for_response( $metadata );
    }

    public function resolve_media_path_for_request( $file_url, $tour_id, $request = null ) {
        return $this->lookup_service->resolve_media_path_for_request( $file_url, $tour_id, $request );
    }

    public function canonicalize_source_url( $file_url ) {
        return $this->canonicalization_service->canonicalize_source_url( $file_url );
    }

    public function canonicalize_image_url_list( $image_urls, $expected_tour_id = 0, $trusted = false ) {
        return $this->canonicalization_service->canonicalize_image_url_list( $image_urls, $expected_tour_id, $trusted );
    }

    public function canonicalize_media_item_for_storage( $item, $expected_tour_id = 0, $trusted = false ) {
        return $this->canonicalization_service->canonicalize_media_item_for_storage( $item, $expected_tour_id, $trusted );
    }

    public function canonicalize_media_payload_for_storage( $media_raw, $expected_tour_id = 0, $trusted = false ) {
        return $this->canonicalization_service->canonicalize_media_payload_for_storage( $media_raw, $expected_tour_id, $trusted );
    }

    /**
     * What the canonicalize methods have left out since the last call. See
     * Community_Tour_Media_Canonicalization_Service::take_rejected_media().
     */
    public function take_rejected_media() {
        return $this->canonicalization_service->take_rejected_media();
    }

    /**
     * For stored media only: every item gets an address that opens it.
     */
    public function enrich_media_items_for_response( $media_items, $request = null, $access_tour_id = 0 ) {
        return $this->response_service->enrich_media_items_for_response( $media_items, $request, $access_tour_id );
    }

    /**
     * For media straight from a browser, such as a draft: only items that the
     * current user may use are signed, and the others are left out.
     */
    public function sign_text( $text, $request, $tour_id ) {
        return $this->response_service->sign_text( $text, $request, $tour_id );
    }

    public function sign_media_items_for_current_user( $media_items, $request, $tour_id ) {
        return $this->response_service->sign_media_items_for_current_user( $media_items, $request, $tour_id );
    }

    public function normalize_image_url_list_for_response( $image_urls, $request = null, $access_tour_id = 0 ) {
        return $this->response_service->normalize_image_url_list_for_response( $image_urls, $request, $access_tour_id );
    }

    public function get_preferred_image_url_list_for_response( $image_urls, $profile = 'large', $request = null, $access_tour_id = 0 ) {
        return $this->response_service->get_preferred_image_url_list_for_response( $image_urls, $profile, $request, $access_tour_id );
    }

    /**
     * Addresses an img or video element can load, for a row the current user
     * has already been allowed to see.
     */
    public function signed_media_fields( $row, $tour_id ) {
        return $this->transform_service->signed_media_fields( $row, $tour_id );
    }

    public function rotate_image_by_url( $file_url, $clockwise_degrees, $media_id = 0, $expected_tour_id = 0 ) {
        return $this->transform_service->rotate_image_by_url( $file_url, $clockwise_degrees, $media_id, $expected_tour_id );
    }

    public function finalize_media_file( $source_path, $file_name, $tour_id = 0, $source = 'local', $attribution = '', $metadata = array() ) {
        return $this->transform_service->finalize_media_file( $source_path, $file_name, $tour_id, $source, $attribution, $metadata );
    }

    public function handle_chunked_upload( $file, $chunk_index, $total_chunks, $file_name, $upload_id, $tour_id = 0, $metadata = array(), $expected_bytes = 0 ) {
        return $this->chunked_upload_service->handle_chunked_upload(
            $file,
            $chunk_index,
            $total_chunks,
            $file_name,
            $upload_id,
            $tour_id,
            $metadata,
            $expected_bytes
        );
    }
}
