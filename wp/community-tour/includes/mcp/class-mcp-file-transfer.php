<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Connect_Adapter as Sign_In;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Tools_Read as Read;

/**
 * Files on their way between the site and a computer on which the assistant can run commands. The
 * assistant gets a command with a key that works for one purpose, for 15 minutes, and only while
 * the sign-in it was given under is in force. Everything else is decided by the REST API, as for
 * the person themselves.
 */
class Community_Tour_MCP_File_Transfer {
    public const SENDING = array( 'photos', 'help_picture', 'tour' );
    public const FETCHING = array( 'programme_pdf', 'programme_text', 'tour' );
    private const HEADER = 'X-Community-Tour-File-Key';
    private const SECONDS = 15 * MINUTE_IN_SECONDS;
    private const FILES = 50;
    /** What /upload takes at once. */
    private const PART_BYTES = 8 * 1024 * 1024;
    private const TOUR_BYTES = 16 * 1024 * 1024;

    public static function register_route() {
        register_rest_route( 'community-tour-mcp/v1', '/files', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( self::class, 'fetch' ),
                'permission_callback' => array( self::class, 'check_key' ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( self::class, 'receive' ),
                'permission_callback' => array( self::class, 'check_key' ),
            ),
        ) );
    }

    /** A whole tour, and the general help page, belong to the administrators. */
    public static function scopes_to_send( $arguments ) {
        return 'tour' === $arguments['what'] || ( 'help_picture' === $arguments['what'] && empty( $arguments['tour_id'] ) ) ? array( 'admin' ) : array();
    }

    /** The file of a whole tour has its stories. */
    public static function scopes_to_fetch( $arguments ) {
        return 'tour' === $arguments['what'] ? array( 'admin', 'stories.read' ) : array();
    }

    /** The tool file_send. */
    public static function start_sending( $arguments ) {
        $what = $arguments['what'];
        if ( 'photos' === $what ) {
            self::need_tour( $arguments );
            Access::must( REST_Client::get( '/media', array( 'tour_id' => $arguments['tour_id'], 'per_page' => 1 ) ) );
        } elseif ( 'help_picture' === $what ) {
            $question = Community_Tour_MCP_Tools_Site::ask_to_replace( Community_Tour_MCP_Tools_Site::find_picture( $arguments ), $arguments );
            if ( $question ) {
                return $question;
            }
        } else {
            self::need_administrator();
        }

        return array(
            'command'       => sprintf( "curl -sS '%s' -H '%s' -F 'files[]=@/path/to/file'", self::url(), self::hand_out( 'send', $arguments ) ),
            'how'           => 'photos' === $what
                ? 'Repeat -F for more files, at most 10 at once and 50 in all. Photos as JPEG, PNG, GIF or WebP, videos as MP4, MOV or WebM. Turn HEIC into JPEG first. The answer has a photo_id for each. The place and time in a photo are read from it, and removed from what others can download.'
                : 'Send one file. The answer says what became of it.',
            'largest_file'  => size_format( min( wp_max_upload_size(), 'tour' === $what ? self::TOUR_BYTES : 64 * MB_IN_BYTES ) ),
            'works_minutes' => self::SECONDS / MINUTE_IN_SECONDS,
        );
    }

    /** The tool file_fetch. */
    public static function start_fetching( $arguments ) {
        $name = sanitize_title( Read::tour( $arguments['tour_id'] )['name'], 'tour' );
        if ( 'tour' === $arguments['what'] ) {
            self::need_administrator();
        }
        $ending = array( 'programme_pdf' => 'pdf', 'programme_text' => 'txt', 'tour' => 'json' )[ $arguments['what'] ];

        return array(
            'command'       => sprintf( "curl -sS --fail-with-body '%s' -H '%s' -o 'tour-%s.%s'", self::url(), self::hand_out( 'fetch', $arguments ), substr( $name, 0, 60 ), $ending ),
            'works_minutes' => self::SECONDS / MINUTE_IN_SECONDS,
        );
    }

    private static function need_tour( $arguments ) {
        if ( empty( $arguments['tour_id'] ) ) {
            Access::refuse( 'missing_tour', 'Say which tour with tour_id.' );
        }
    }

    private static function need_administrator() {
        if ( ! current_user_can( 'manage_options' ) ) {
            Access::refuse( 'forbidden', 'Only administrators of the website can do this.', 403 );
        }
    }

    private static function url() {
        return rest_url( 'community-tour-mcp/v1/files' );
    }

    /** @return string The header with the key. */
    private static function hand_out( $direction, $arguments ) {
        $key = wp_generate_password( 40, false );
        self::keep( $key, array(
            'direction' => $direction,
            'arguments' => $arguments,
            'user_id'   => get_current_user_id(),
            'oauth'     => Sign_In::sign_in_reference(),
            'password'  => (string) rest_get_authenticated_app_password(),
            'files'     => self::FILES,
            'until'     => time() + self::SECONDS,
        ) );

        return self::HEADER . ': ' . $key;
    }

    private static function keep( $key, $grant ) {
        set_transient( self::name( $key ), $grant, max( 1, $grant['until'] - time() ) );
    }

    private static function name( $key ) {
        return 'ct_mcp_file_' . substr( hash( 'sha256', $key ), 0, 40 );
    }

    private static function grant( $request ) {
        $key = (string) $request->get_header( self::HEADER );

        return '' === $key ? false : get_transient( self::name( $key ) );
    }

    /** Signs in the person the key was made for, if it still counts. */
    public static function check_key( $request ) {
        $grant = self::grant( $request );
        $is_sending = 'POST' === $request->get_method();
        if ( ! $grant || time() >= $grant['until'] || ( $is_sending ? 'send' : 'fetch' ) !== $grant['direction'] || ! self::is_sign_in_valid( $grant ) ) {
            return new WP_Error( 'file_key_refused', 'This key does not work, or no longer. Ask for a new command.', array( 'status' => 401 ) );
        }
        if ( $is_sending && Access::is_read_only() ) {
            return new WP_Error( 'read_only', 'On this website, assistants may only read.', array( 'status' => 403 ) );
        }
        wp_set_current_user( $grant['user_id'] );

        return true;
    }

    private static function is_sign_in_valid( $grant ) {
        return $grant['oauth']
            ? Sign_In::is_sign_in_valid( $grant['oauth'], $grant['user_id'] )
            : (bool) WP_Application_Passwords::get_user_application_password( $grant['user_id'], $grant['password'] );
    }

    public static function fetch( $request ) {
        $arguments = self::grant( $request )['arguments'];
        $route = '/tours/' . (int) $arguments['tour_id'];
        if ( 'tour' === $arguments['what'] ) {
            return REST_Client::get( $route . '/export' );
        }

        // Sends the document and ends the request, unless it is refused.
        return REST_Client::get( $route . '/export-doc', array( 'format' => 'programme_pdf' === $arguments['what'] ? 'pdf' : 'text' ) );
    }

    public static function receive( $request ) {
        $grant = self::grant( $request );
        $files = self::files( $request );
        if ( ! $files ) {
            return new WP_Error( 'missing_file', 'No file arrived. Check the path, and that the file is not larger than this server accepts.', array( 'status' => 400 ) );
        }
        if ( count( $files ) > $grant['files'] || ( 'photos' !== $grant['arguments']['what'] && 1 < count( $files ) ) ) {
            return new WP_Error( 'too_many_files', 'These are more files than this key allows. Ask for a new command.', array( 'status' => 413 ) );
        }
        $grant['files'] -= count( $files );
        self::keep( (string) $request->get_header( self::HEADER ), $grant );

        $results = array();
        foreach ( $files as $file ) {
            $result = UPLOAD_ERR_OK === $file['error']
                ? self::take( $file, $grant['arguments'] )
                : new WP_Error( 'upload_failed', 'This file did not arrive. It may be larger than this server accepts.' );
            $results[] = array( 'file' => $file['name'] ) + ( is_wp_error( $result ) ? array( 'error' => $result->get_error_message() ) : $result );
        }

        return new WP_REST_Response( array( 'files' => $results ) );
    }

    /** The files of the form, whatever its fields are called. */
    private static function files( $request ) {
        $files = array();
        foreach ( $request->get_file_params() as $field ) {
            foreach ( (array) $field['name'] as $index => $name ) {
                $files[] = array( 'name' => (string) $name ) + array_map( static fn( $value ) => is_array( $value ) ? $value[ $index ] : $value, $field );
            }
        }

        return $files;
    }

    private static function take( $file, $arguments ) {
        if ( 'photos' === $arguments['what'] ) {
            $added = self::add_photo( $file, (int) $arguments['tour_id'] );
            return is_wp_error( $added ) ? $added : Community_Tour_MCP_Tools_Photos::added( $added );
        }
        if ( 'help_picture' === $arguments['what'] ) {
            $page = empty( $arguments['tour_id'] ) ? array( 'scope' => 'global' ) : array( 'scope' => 'tour', 'tour_id' => $arguments['tour_id'] );
            $saved = REST_Client::upload( '/docs/media', $file, $page + array( 'placeholder_id' => $arguments['help_picture'] ) );
            return is_wp_error( $saved ) ? $saved : array( 'saved' => true );
        }
        $tour = $file['size'] <= self::TOUR_BYTES ? json_decode( (string) file_get_contents( $file['tmp_name'] ), true ) : null;
        if ( ! is_array( $tour ) ) {
            return new WP_Error( 'unreadable_tour', 'This is not a tour that was fetched from Community Tours, or it is larger than 16 MB.' );
        }
        $made = REST_Client::change( 'POST', '/tours/import', $tour );

        return is_wp_error( $made ) ? $made : array( 'tour_id' => (int) $made['tour_id'], 'days' => $made['imported_days'], 'stops' => $made['imported_stops'], 'notes' => $made['notes'] );
    }

    /** Passes a file on in parts, as the web app does. */
    private static function add_photo( $file, $tour_id ) {
        $parts = max( 1, (int) ceil( $file['size'] / self::PART_BYTES ) );
        $values = array(
            'tour_id'      => $tour_id,
            'file_name'    => $file['name'],
            'file_size'    => $file['size'],
            'upload_id'    => wp_generate_password( 24, false ),
            'total_chunks' => $parts,
        );
        $source = fopen( $file['tmp_name'], 'rb' );
        $part_file = tempnam( get_temp_dir(), 'ct-part' );
        $added = new WP_Error( 'upload_failed', 'This file could not be read.' );
        try {
            for ( $index = 0; $source && $part_file && $index < $parts; $index++ ) {
                $bytes = file_put_contents( $part_file, stream_get_contents( $source, self::PART_BYTES ) );
                clearstatcache( true, $part_file );
                $added = REST_Client::upload( '/upload', array( 'name' => $file['name'], 'tmp_name' => $part_file, 'size' => $bytes, 'error' => UPLOAD_ERR_OK ), $values + array( 'chunk_index' => $index ) );
                if ( is_wp_error( $added ) ) {
                    break;
                }
            }
        } finally {
            wp_delete_file( $part_file );
        }

        return $added;
    }
}
