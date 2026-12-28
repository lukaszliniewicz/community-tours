<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-upload-rate-limits.php';

/**
 * Puts uploads together from their parts.
 *
 * Every upload has two files in the private folder: the bytes received so far,
 * and a small state file. The state file is locked while a request works on
 * the upload, and stays for a day after it has finished, so that a browser
 * that missed an answer can ask again without making a second copy.
 */
class Community_Tour_Chunked_Upload_Service {
    public const DIRECTORY = 'uploads-in-progress';
    private const MAX_ASSEMBLED_UPLOAD_BYTES = 64 * 1024 * 1024;

    private $transform_service;
    private $reservation_service;

    public function __construct( $transform_service, $reservation_service ) {
        $this->transform_service = $transform_service;
        $this->reservation_service = $reservation_service;
    }

    public function handle_chunked_upload( $file, $chunk_index, $total_chunks, $file_name, $upload_id, $tour_id = 0, $metadata = array(), $expected_bytes = 0 ) {
        $source_path = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
        if ( '' === $source_path || ! is_file( $source_path ) || ! is_readable( $source_path ) || filesize( $source_path ) <= 0 ) {
            return new WP_Error( 'invalid_upload_chunk', __( 'The upload chunk is missing or unreadable.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( $expected_bytes <= 0 || $expected_bytes > self::MAX_ASSEMBLED_UPLOAD_BYTES ) {
            return new WP_Error( 'invalid_upload_size', __( 'The declared upload size is invalid.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $directory = $this->transform_service->prepare_upload_directory( self::DIRECTORY );
        if ( is_wp_error( $directory ) ) {
            return $directory;
        }
        $upload = array(
            'key'            => $this->reservation_service->upload_reservation_key( get_current_user_id(), $tour_id, $upload_id, $file_name ),
            'upload_id'      => (string) $upload_id,
            'file_name'      => (string) $file_name,
            'tour_id'        => (int) $tour_id,
            'total_chunks'   => (int) $total_chunks,
            'expected_bytes' => (int) $expected_bytes,
        );
        $upload['part_path'] = $directory . '/' . $upload['key'] . '.part';
        $upload['state_path'] = $directory . '/' . $upload['key'] . '.json';

        $lock = @fopen( $upload['state_path'], 'c+b' );
        if ( ! $lock ) {
            return new WP_Error( 'upload_failed', __( 'The upload could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }
        if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
            fclose( $lock );
            return new WP_Error( 'upload_busy', __( 'The previous part of this file is still being saved.', 'community-tour' ), array( 'status' => 409, 'retry_after' => 2 ) );
        }

        try {
            $state = json_decode( (string) stream_get_contents( $lock ), true );
            $result = $this->receive_chunk( $upload, is_array( $state ) ? $state : null, (int) $chunk_index, $source_path, $lock );
            if ( null === $result ) {
                $result = $this->finish_upload( $upload, $metadata, $lock );
            }
        } finally {
            $is_abandoned = 0 === fstat( $lock )['size'];
            flock( $lock, LOCK_UN );
            fclose( $lock );
            if ( $is_abandoned ) {
                @unlink( $upload['state_path'] );
            }
        }
        return $result;
    }

    /**
     * @return array|WP_Error|null The answer, or null once every part is there.
     */
    private function receive_chunk( $upload, $state, $chunk_index, $source_path, $lock ) {
        if ( ! empty( $state['media_id'] ) ) {
            $finished = $this->transform_service->describe_upload( $state['media_id'], $upload['tour_id'] );
            if ( null !== $finished ) {
                return array_merge( $finished, array( 'complete' => true ) );
            }
            // The photo has been deleted since, so this adds it again.
            $state = null;
        }
        // The state may be newer than the parts, never the other way round.
        if ( null !== $state && ( ! is_file( $upload['part_path'] ) || filesize( $upload['part_path'] ) < $state['received_bytes'] ) ) {
            $state = null;
        }

        if ( null === $state ) {
            if ( 0 !== $chunk_index ) {
                ftruncate( $lock, 0 );
                return new WP_Error( 'upload_restart_required', __( 'This upload has to start again from the beginning.', 'community-tour' ), array( 'status' => 409, 'next_index' => 0 ) );
            }
            $started = $this->start_upload( $upload );
            if ( is_wp_error( $started ) ) {
                ftruncate( $lock, 0 );
                return $started;
            }
            $state = array(
                'total_chunks'   => $upload['total_chunks'],
                'expected_bytes' => $upload['expected_bytes'],
                'next_index'     => 0,
                'received_bytes' => 0,
            );
        } elseif ( $state['total_chunks'] !== $upload['total_chunks'] || $state['expected_bytes'] !== $upload['expected_bytes'] ) {
            return new WP_Error( 'upload_reservation_mismatch', __( 'This file is not the one whose upload was started.', 'community-tour' ), array( 'status' => 409 ) );
        }

        if ( $chunk_index > $state['next_index'] ) {
            return new WP_Error( 'unexpected_upload_chunk', __( 'An earlier part of this file is still missing.', 'community-tour' ), array( 'status' => 409, 'next_index' => $state['next_index'] ) );
        }
        if ( $chunk_index === $state['next_index'] ) {
            $received = $this->append_chunk( $upload, $state['received_bytes'], $source_path );
            if ( is_wp_error( $received ) ) {
                return $received;
            }
            $state['received_bytes'] = $received;
            $state['next_index']++;
            $is_complete = $state['next_index'] === $state['total_chunks'];
            if ( $received > $state['expected_bytes'] || $is_complete !== ( $received === $state['expected_bytes'] ) ) {
                $this->discard( $upload, $lock );
                return new WP_Error( 'upload_size_mismatch', __( 'The file changed while it was being uploaded. Please add it again.', 'community-tour' ), array( 'status' => 413 ) );
            }
            if ( ! $this->write_state( $lock, $state ) ) {
                return new WP_Error( 'upload_failed', __( 'The upload could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
            }
            $this->reservation_service->update_chunked_upload_reservation( $upload['key'], $received );
        }

        return $state['next_index'] === $state['total_chunks']
            ? null
            : array(
                'success'        => true,
                'complete'       => false,
                'upload_id'      => $upload['upload_id'],
                'next_index'     => $state['next_index'],
                'received_bytes' => $state['received_bytes'],
                'total_chunks'   => $state['total_chunks'],
            );
    }

    private function start_upload( $upload ) {
        touch( $upload['state_path'] );
        foreach ( array( dirname( $upload['part_path'] ), dirname( $upload['part_path'], 2 ) . '/tour_' . $upload['tour_id'] ) as $directory ) {
            $this->reservation_service->cleanup_stale_upload_parts( $directory );
        }
        $reserved = $this->reservation_service->reserve_chunked_upload(
            $upload['key'],
            $upload['upload_id'],
            $upload['file_name'],
            get_current_user_id(),
            $upload['tour_id'],
            $upload['expected_bytes']
        );
        if ( is_wp_error( $reserved ) ) {
            return $reserved;
        }

        // Counted here, so that another try at the same file is free.
        $allowed = Community_Tour_Upload_Rate_Limits::check( 'upload_start' );
        if ( is_wp_error( $allowed ) ) {
            $this->reservation_service->release_chunked_upload_reservation( $upload['key'] );
        }
        return $allowed;
    }

    /**
     * @return int|WP_Error The number of bytes there are now.
     */
    private function append_chunk( $upload, $received_bytes, $source_path ) {
        $in = @fopen( $source_path, 'rb' );
        $out = @fopen( $upload['part_path'], 'c+b' );
        // Cuts off what an interrupted attempt at this part may have left.
        $is_written = $in && $out
            && ftruncate( $out, $received_bytes )
            && 0 === fseek( $out, $received_bytes )
            && stream_copy_to_stream( $in, $out ) === filesize( $source_path )
            && fflush( $out );
        foreach ( array_filter( array( $in, $out ) ) as $handle ) {
            fclose( $handle );
        }
        return $is_written
            ? $received_bytes + filesize( $source_path )
            : new WP_Error( 'upload_failed', __( 'The upload could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
    }

    private function finish_upload( $upload, $metadata, $lock ) {
        $result = $this->transform_service->finalize_media_file( $upload['part_path'], $upload['file_name'], $upload['tour_id'], 'local', '', $metadata );
        if ( is_wp_error( $result ) ) {
            // Keep the parts when the server is at fault, so that sending the
            // last one again is enough.
            if ( (int) ( $result->get_error_data()['status'] ?? 500 ) < 500 ) {
                $this->discard( $upload, $lock );
            }
            return $result;
        }

        $this->write_state( $lock, array( 'media_id' => (int) $result['media_id'] ) );
        $this->reservation_service->release_chunked_upload_reservation( $upload['key'] );
        return array_merge( $result, array( 'complete' => true ) );
    }

    private function discard( $upload, $lock ) {
        ftruncate( $lock, 0 );
        @unlink( $upload['part_path'] );
        $this->reservation_service->release_chunked_upload_reservation( $upload['key'] );
    }

    private function write_state( $lock, $state ) {
        $json = (string) wp_json_encode( $state );
        return ftruncate( $lock, 0 ) && rewind( $lock ) && strlen( $json ) === fwrite( $lock, $json ) && fflush( $lock );
    }
}
