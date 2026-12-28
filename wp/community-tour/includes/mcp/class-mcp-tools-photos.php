<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mcp-file-transfer.php';

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_File_Transfer as Transfer;
use Community_Tour_MCP_Projection as Projection;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Schema as Schema;

/**
 * The tools for the photo library, and for files that do not fit into a conversation.
 */
class Community_Tour_MCP_Tools_Photos {
    private const FOLDERS = array( 'all' => '', 'tour' => 'current', 'without_tour' => 'unassigned', 'starred' => 'starred' );
    private const PHOTOS_AT_ONCE = 4;
    /** Large enough to see details, small enough for an assistant to take in. */
    private const MAX_PICTURE_BYTES = 1024 * 1024;

    public static function tools() {
        return array(
            'photo_list' => array(
                'title'       => 'List photos',
                'description' => 'Lists the photos and videos in the library, newest first: for organisers all of the tour, for travellers their own. 50 on a page.',
                'input'       => Schema::input( array(
                    'tour_id' => Schema::tour_id(),
                    'folder'  => Schema::choice( array_keys( self::FOLDERS ) ) + array( 'default' => 'all' ),
                    'page'    => Schema::page(),
                ), array( 'tour_id' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'photo_list' ),
            ),
            'photo_view' => array(
                'title'       => 'Look at photos',
                'description' => 'Shows you up to 4 photos, so that you can describe or choose them. Works for photos of tours and stories, not for videos.',
                'input'       => Schema::input( array(
                    'tour_id'   => Schema::tour_id(),
                    'photo_ids' => Schema::ids( '', self::PHOTOS_AT_ONCE ) + array( 'minItems' => 1 ),
                ), array( 'tour_id', 'photo_ids' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'photo_view' ),
            ),
            'photo_search' => array(
                'title'       => 'Search free photos',
                'description' => 'Searches Openverse for photos with an open licence. Add one that fits with photo_add. Check that it really shows the place: the titles come from their photographers.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id(), 'query' => Schema::text( '', 200 ) ), array( 'tour_id', 'query' ) ),
                'annotations' => Schema::LOOKS_UP,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'photo_search' ),
            ),
            'photo_add' => array(
                'title'       => 'Add a photo',
                'description' => 'Adds one photo or video to the library, from Openverse, from a public address or from the WordPress media library. Then put it into a stop with itinerary_edit or into a story with story_post. For files on the computer of the person, use file_send.',
                'input'       => Schema::input( array(
                    'tour_id'      => Schema::tour_id(),
                    'openverse_id' => Schema::text( 'From photo_search. The credit is added by itself.', 100 ),
                    'address'      => Schema::text( 'The public address of the file itself, up to 32 MB. Use only what the person may use.', 2048 ),
                    'wordpress_id' => Schema::id( 'The number of a file in the WordPress media library.' ),
                    'credit'       => Schema::text( 'With address: who made it and under which licence.', 2000 ),
                ), array( 'tour_id' ) ),
                'annotations' => array( 'openWorldHint' => true ) + Schema::WRITES,
                'for'         => 'everyone',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'photo_add' ),
            ),
            'photo_star' => array(
                'title'       => 'Star a photo',
                'description' => 'Puts a star on a photo that the person uploaded, or takes it off. A photo with a star stays in the library when the story it belongs to is deleted.',
                'input'       => Schema::input( array( 'photo_id' => Schema::id( 'From photo_list.' ), 'starred' => Schema::flag() ), array( 'photo_id', 'starred' ) ),
                'annotations' => Schema::WRITES,
                'for'         => 'everyone',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'photo_star' ),
            ),
            'photo_delete' => array(
                'title'       => 'Delete photos',
                'description' => 'Deletes photos from the library for good. Those that a tour or story still uses are refused.',
                'input'       => Schema::input( array( 'photo_ids' => Schema::ids( 'From photo_list.', 20 ) + array( 'minItems' => 1 ), 'confirm' => Schema::confirm() ), array( 'photo_ids' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'everyone',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'photo_delete' ),
            ),
            'file_send' => array(
                'title'       => 'Send files from a computer',
                'description' => 'Gives you a command that sends files to the website from a computer on which you can run commands. It works for 15 minutes. Files never go through the conversation.',
                'input'       => Schema::input( array(
                    'what'         => Schema::choice( Transfer::SENDING, 'photos: photos and videos for the library of a tour. help_picture: fills a place in a help page. tour: for administrators, makes a new tour from a file that file_fetch gave.' ),
                    'tour_id'      => Schema::id( 'Needed for photos, and for the help page of a tour.' ),
                    'help_picture' => Schema::text( 'The name of the place in the help page, from help_get.', 200 ),
                    'confirm'      => Schema::flag( 'Only needed for a help_picture that has a file already.' ),
                ), array( 'what' ) ),
                'annotations' => Schema::WRITES,
                'for'         => 'everyone',
                'scopes'      => array( 'write' ),
                'more_scopes' => array( 'admin' ),
                'scopes_for'  => array( Transfer::class, 'scopes_to_send' ),
                'handler'     => array( Transfer::class, 'start_sending' ),
            ),
            'file_fetch' => array(
                'title'       => 'Fetch a file to a computer',
                'description' => 'Gives you a command that fetches a file to a computer on which you can run commands: the programme of a tour as PDF or text, or for administrators the whole tour as JSON, as a backup or for another website. It works for 15 minutes.',
                'input'       => Schema::input( array( 'what' => Schema::choice( Transfer::FETCHING ), 'tour_id' => Schema::tour_id() ), array( 'what', 'tour_id' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'more_scopes' => array( 'admin', 'stories.read' ),
                'scopes_for'  => array( Transfer::class, 'scopes_to_fetch' ),
                'handler'     => array( Transfer::class, 'start_fetching' ),
            ),
        );
    }

    public static function photo_list( $arguments ) {
        $page = (int) ( $arguments['page'] ?? 1 );
        $response = Access::must( REST_Client::get( '/media', array(
            'tour_id'  => $arguments['tour_id'],
            'folder'   => self::FOLDERS[ $arguments['folder'] ?? 'all' ],
            'page'     => $page,
            'per_page' => 50,
        ) ) );

        return array(
            'page'     => $page,
            'has_more' => REST_Client::has_more( $response ),
            'photos'   => array_map( array( Projection::class, 'library_photo' ), $response->get_data() ),
        );
    }

    public static function photo_view( $arguments ) {
        $request = new WP_REST_Request( 'GET' );
        $request->set_param( 'tour_id', (int) $arguments['tour_id'] );
        $photos = array();
        $files = array();
        foreach ( array_unique( $arguments['photo_ids'] ) as $photo_id ) {
            $row = Community_Tour_Media_Derivative_Service::get_media_row( $photo_id );
            $path = $row && Community_Tour_Media_Derivative_Service::can_request_access_media( $row, $request )
                ? self::picture_file( $row )
                : new WP_Error( 'not_found', 'There is no such photo, or the person may not see it.' );
            if ( is_wp_error( $path ) ) {
                $photos[] = array( 'photo_id' => $photo_id, 'error' => $path->get_error_message() );
            } else {
                $files[] = $path;
                $photos[] = array( 'photo_id' => $photo_id, 'picture' => count( $files ), 'credit' => Projection::text( $row['attribution'] ) );
            }
        }

        return array( 'photos' => $photos, 'pictures' => $files );
    }

    private static function picture_file( $row ) {
        if ( ! str_starts_with( (string) $row['mime_type'], 'image/' ) ) {
            return new WP_Error( 'not_a_photo', 'This is a video, which cannot be shown here.' );
        }
        $path = self::smaller_copy( $row );
        // Nobody else makes one for a photo that no tour and no story shows.
        if ( '' === $path && ! is_wp_error( Community_Tour_Media_Derivative_Service::create_derivatives( $row['id'] ) ) ) {
            $path = self::smaller_copy( Community_Tour_Media_Derivative_Service::get_media_row( $row['id'] ) );
        }

        return '' !== $path ? $path : new WP_Error( 'no_copy', 'A copy of this photo that can be shown here could not be made. Its file may be lost.' );
    }

    private static function smaller_copy( $row ) {
        foreach ( array( 'large', 'card', 'thumb' ) as $size ) {
            $path = Community_Tour_Media_Derivative_Service::current_derivative_path( $row, $size );
            if ( ! is_wp_error( $path ) && filesize( $path ) <= self::MAX_PICTURE_BYTES ) {
                return $path;
            }
        }

        return '';
    }

    public static function photo_search( $arguments ) {
        $found = Access::must( REST_Client::get( '/media/openverse', array( 'q' => $arguments['query'], 'tour_id' => $arguments['tour_id'] ) ) )->get_data()['results'];
        // Kept, so that the credit comes from Openverse and not from the assistant.
        $kept = array_slice( array_column( $found, null, 'id' ) + self::found_photos(), 0, 100 );
        set_transient( self::found_photos_key(), $kept, HOUR_IN_SECONDS );

        return array( 'photos' => array_map( static fn( $photo ) => array(
            'openverse_id' => $photo['id'],
            'title'        => Projection::text( $photo['title'] ),
            'creator'      => Projection::text( $photo['creator'] ),
            'licence'      => $photo['license'],
            'preview'      => $photo['thumbnail'],
            'page'         => $photo['foreign_landing_url'],
        ), $found ) );
    }

    private static function found_photos() {
        return get_transient( self::found_photos_key() ) ?: array();
    }

    private static function found_photos_key() {
        return 'ct_mcp_openverse_' . get_current_user_id();
    }

    public static function photo_add( $arguments ) {
        if ( 1 !== count( array_intersect_key( $arguments, array_flip( array( 'openverse_id', 'address', 'wordpress_id' ) ) ) ) ) {
            Access::refuse( 'one_source', 'Name exactly one of openverse_id, address and wordpress_id.' );
        }
        $photo = isset( $arguments['openverse_id'] ) ? ( self::found_photos()[ $arguments['openverse_id'] ] ?? Access::refuse( 'search_again', 'This photo is not among the last results. Search for it again.', 404 ) ) : null;
        $sent = match ( true ) {
            null !== $photo                    => array(
                'source'      => 'openverse',
                'url'         => $photo['url'],
                'attribution' => $photo['html_attribution'] ?: $photo['attribution'],
                'creator'     => $photo['creator'],
                'license'     => $photo['license'],
                'source_url'  => $photo['foreign_landing_url'],
            ),
            isset( $arguments['wordpress_id'] ) => array( 'source' => 'wp_gallery', 'attachment_id' => $arguments['wordpress_id'] ),
            default                            => array( 'source' => 'external', 'url' => $arguments['address'] ),
        };
        $added = Access::must( REST_Client::change( 'POST', '/media/sideload', $sent + array( 'tour_id' => $arguments['tour_id'], 'attribution' => $arguments['credit'] ?? '' ) ) );

        return self::added( $added );
    }

    /** What to say about a file that has just been added. */
    public static function added( $file ) {
        return array(
            'photo_id' => (int) $file['media_id'],
            'kind'     => str_starts_with( (string) ( $file['mime_type'] ?? '' ), 'video/' ) ? 'video' : 'photo',
        ) + ( empty( $file['attribution'] ) ? array() : array( 'credit' => Projection::text( $file['attribution'] ) ) );
    }

    public static function photo_star( $arguments ) {
        $row = Community_Tour_Media_Derivative_Service::get_media_row( $arguments['photo_id'] );
        $starred = (bool) ( $row['is_protected'] ?? ! $arguments['starred'] );
        // The API turns the star over, and checks whose photo it is. When two calls come at once, the later one turns it back.
        if ( $starred !== $arguments['starred'] ) {
            for ( $tries = 0; $starred !== $arguments['starred'] && $tries < 2; $tries++ ) {
                $starred = (bool) Access::must( REST_Client::change( 'POST', "/media/{$arguments['photo_id']}/toggle-protect" ) )['is_protected'];
            }
        } elseif ( (int) $row['user_id'] !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
            Access::refuse( 'forbidden', 'Only the person who added a photo can star it.', 403 );
        }

        return array( 'photo_id' => $arguments['photo_id'], 'is_starred' => $starred );
    }

    public static function photo_delete( $arguments ) {
        $photo_ids = array_values( array_unique( $arguments['photo_ids'] ) );
        $what = 1 === count( $photo_ids ) ? 'this photo' : count( $photo_ids ) . ' photos';
        $question = Access::ask_first( $arguments, "Delete {$what} from the library for good. This cannot be undone." );
        if ( $question ) {
            return $question;
        }
        $deleted = array();
        $refused = array();
        foreach ( $photo_ids as $photo_id ) {
            $answer = REST_Client::change( 'DELETE', "/media/{$photo_id}" );
            if ( is_wp_error( $answer ) ) {
                $refused[] = array( 'photo_id' => $photo_id, 'reason' => $answer->get_error_message() );
            } else {
                $deleted[] = $photo_id;
            }
        }

        return array( 'deleted' => $deleted ) + ( $refused ? array( 'refused' => $refused ) : array() );
    }
}
