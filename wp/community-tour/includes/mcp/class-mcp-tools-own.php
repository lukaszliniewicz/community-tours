<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Content as Content;
use Community_Tour_MCP_Projection as Projection;
use Community_Tour_MCP_Tools_Read as Read;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Schema as Schema;

/**
 * The tools for what belongs to one person only: saved places, drafts and which messages they get.
 */
class Community_Tour_MCP_Tools_Own {
    /** Under this name the website keeps what is written for photos away from the stops. */
    private const AWAY = 'custom';
    private const MESSAGES = array(
        'new_stories'   => 'notify_new_story',
        'mentions'      => 'notify_mentions',
        'likes'         => 'notify_likes',
        'announcements' => 'notify_announcements',
    );

    public static function tools() {
        $words = array(
            'text'              => Schema::text( 'Plain text without HTML: the person checks it in a plain field.', 50000 ),
            'only_participants' => Schema::flag( 'Shows it only to people who are on the tour.' ),
            'rating'            => Schema::whole_number( 1, 5 ),
        );

        return array(
            'my_tour_get' => array(
                'title'       => 'Read one\'s own things in a tour',
                'description' => 'Reads the places the person saved in a tour, their drafts, and whether they share their stories with a link. For what they wrote, use story_list with mine.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id(), 'page' => Schema::page() ), array( 'tour_id' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'my_tour_get' ),
            ),
            'bookmark_add' => array(
                'title'       => 'Save a place',
                'description' => 'Saves a stop, or any other place, for the person alone.',
                'input'       => Schema::input( array(
                    'tour_id' => Schema::tour_id(),
                    'stop_id' => Schema::id( 'From tour_get.' ),
                    'title'   => Schema::text( 'For a place that is no stop, together with lat and lng.', 200 ),
                    'lat'     => Schema::number( -90, 90 ),
                    'lng'     => Schema::number( -180, 180 ),
                ), array( 'tour_id' ) ),
                'annotations' => Schema::WRITES,
                'for'         => 'everyone',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'bookmark_add' ),
            ),
            'bookmark_delete' => array(
                'title'       => 'Remove a saved place',
                'description' => 'Removes a place from the list the person saved.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id(), 'bookmark_id' => Schema::id( 'From my_tour_get.' ) ), array( 'tour_id', 'bookmark_id' ) ),
                'annotations' => Schema::WRITES,
                'for'         => 'everyone',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'bookmark_delete' ),
            ),
            'draft_get' => array(
                'title'       => 'Read a draft',
                'description' => 'Reads stories that the person has prepared but not posted.',
                'input'       => Schema::input( array( 'draft_id' => Schema::id( 'From my_tour_get.' ) ), array( 'draft_id' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.read' ),
                'handler'     => array( self::class, 'draft_get' ),
            ),
            'draft_save' => array(
                'title'       => 'Prepare stories',
                'description' => 'Prepares stories, one for each stop, which only the person sees. They open the draft in the tour under "My photos and stories", check it and post it. Good for sorting many photos. With draft_id it replaces that draft: read it with draft_get, and send back all that should stay.',
                'input'       => Schema::input( array(
                    'tour_id'  => Schema::tour_id(),
                    'title'    => Schema::text( '', 200 ),
                    'stories'  => Schema::list_of( Schema::input( array(
                        'stop_id'           => Schema::id( 'From tour_get.' ),
                        'photos'            => Content::photo_list( '' ),
                    ) + $words, array( 'stop_id' ) ), '', 200 ),
                    'other_photos' => Content::photo_list( 'Photos without a stop. The website sorts them by place and time, or the person chooses.', 200, array(
                        'taken_on'        => Schema::text( 'Not needed.', 40 ),
                        'lat'             => Schema::number( -90, 90 ),
                        'lng'             => Schema::number( -180, 180 ),
                        'away_from_stops' => Schema::flag( 'Not needed. It stays as it is.' ),
                    ) ),
                    'away_from_stops' => array( 'description' => 'The words for photos that were taken away from the stops. Without it, they stay as they are.' ) + Schema::input( $words ),
                    'draft_id' => Schema::id( 'Replaces this draft.' ),
                    'confirm'  => Schema::flag( 'Only needed with draft_id.' ),
                ), array( 'tour_id', 'title', 'stories' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.write' ),
                'handler'     => array( self::class, 'draft_save' ),
            ),
            'draft_delete' => array(
                'title'       => 'Delete a draft',
                'description' => 'Deletes stories that the person has prepared but not posted. The photos stay in the library.',
                'input'       => Schema::input( array( 'draft_id' => Schema::id( 'From my_tour_get.' ), 'confirm' => Schema::confirm() ), array( 'draft_id' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.write' ),
                'handler'     => array( self::class, 'draft_delete' ),
            ),
            'my_settings_get' => array(
                'title'       => 'Read which messages one gets',
                'description' => 'Tells you which messages about tours the person gets.',
                'input'       => Schema::input( array() ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'my_settings_get' ),
            ),
            'my_settings_update' => array(
                'title'       => 'Change which messages one gets',
                'description' => 'Switches messages about tours on or off for the person. Send only what changes.',
                'input'       => Schema::input( array_map( static fn() => Schema::flag(), self::MESSAGES ) ),
                'annotations' => Schema::WRITES,
                'for'         => 'everyone',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'my_settings_update' ),
            ),
        );
    }

    public static function my_tour_get( $arguments ) {
        $page = (int) ( $arguments['page'] ?? 1 );
        $profile = Access::must( REST_Client::get( "/tours/{$arguments['tour_id']}/profile", array( 'per_page' => 1, 'bookmark_page' => $page ) ) )->get_data();

        return array(
            'tour_id'                  => (int) $arguments['tour_id'],
            'page'                     => $page,
            'has_more'                 => $profile['pagination']['bookmarks_has_more'],
            'saved_places'             => array_map( array( self::class, 'describe_place' ), $profile['bookmarks'] ),
            'drafts'                   => array_map( array( self::class, 'describe_draft' ), $profile['story_drafts'] ),
            'shares_stories_by_link'   => '' !== $profile['share_token'],
            'link_shows_saved_places'  => $profile['share_places'],
        );
    }

    private static function describe_place( $place ) {
        return array( 'bookmark_id' => (int) $place['id'] ) + array_filter( array(
            'stop_id' => (int) $place['stop_id'],
            'title'   => Projection::text( $place['title'] ),
            'lat'     => (float) $place['lat'],
            'lng'     => (float) $place['lng'],
        ) );
    }

    private static function describe_draft( $draft ) {
        return array(
            'draft_id'   => $draft['id'],
            'title'      => Projection::text( $draft['title'] ),
            'photos'     => $draft['summary']['photo_count'],
            'changed_at' => $draft['updated_at'],
        );
    }

    public static function bookmark_add( $arguments ) {
        $added = Access::must( REST_Client::change( 'POST', "/tours/{$arguments['tour_id']}/bookmarks", array_intersect_key( $arguments, array_flip( array( 'stop_id', 'title', 'lat', 'lng' ) ) ) ) );

        return array( 'bookmark_id' => (int) $added['id'] );
    }

    public static function bookmark_delete( $arguments ) {
        Access::must( REST_Client::change( 'DELETE', "/tours/{$arguments['tour_id']}/bookmarks/{$arguments['bookmark_id']}" ) );

        return array( 'deleted' => true );
    }

    /** The texts and photos of a draft, so that draft_save takes them back. */
    public static function draft_get( $arguments ) {
        $draft = Access::must( REST_Client::get( "/story-drafts/{$arguments['draft_id']}" ) )->get_data();
        $stories = array();
        $away = array();
        foreach ( $draft['state']['bucketMeta'] ?? array() as $key => $story ) {
            $stop_id = (int) substr( $key, strlen( 'stop-' ) );
            $words = array_filter( array(
                'text'              => Projection::html( $story['content'] ?? '' ),
                'only_participants' => 'participants_only' === ( $story['visibility'] ?? '' ),
                'rating'            => (int) ( $story['rating'] ?? 0 ),
            ) );
            if ( self::AWAY === $key ) {
                $away = $words;
            } elseif ( $stop_id ) {
                $stories[ $stop_id ] = array( 'stop_id' => $stop_id ) + $words;
            }
        }
        $others = array();
        list( $files, $waiting ) = self::draft_uploads( $draft );
        foreach ( $files as $file ) {
            $stop_id = (int) ( $file['manualStopId'] ?? 0 );
            $item = array( 'caption' => $file['caption'] ?? '', 'annotations' => $file['annotations'] ?? $file['uploadedMedia']['annotations'] ?? null );
            $photo = Projection::photo_of_item( $item + $file['uploadedMedia'], true );
            if ( $stop_id ) {
                $stories[ $stop_id ] ??= array( 'stop_id' => $stop_id );
                $stories[ $stop_id ]['photos'][] = $photo;
            } else {
                $others[] = $photo + array_filter( array(
                    'taken_on'        => $file['capturedDate'] ?? '',
                    'lat'             => $file['lat'] ?? null,
                    'lng'             => $file['lng'] ?? null,
                    'away_from_stops' => 0 === ( $file['manualStopId'] ?? null ),
                ) );
            }
        }

        return self::describe_draft( $draft ) + array_filter( array(
            'tour_id'         => (int) $draft['tour_id'],
            'stories'         => array_values( $stories ),
            'other_photos'    => $others,
            'away_from_stops' => $away,
            'note'            => $waiting ? count( $waiting ) . ' more photos are in this draft but not on the website yet. They stay in it, and the person adds them again there.' : '',
        ) );
    }

    /** @return array[] The files in a draft that are on the website, and those that are not yet. */
    private static function draft_uploads( $draft ) {
        $files = array_values( $draft['state']['files'] ?? array() );
        $is_there = static fn( $file ) => ! empty( $file['uploadedMedia']['media_id'] );

        return array( array_filter( $files, $is_there ), array_values( array_filter( $files, static fn( $file ) => ! $is_there( $file ) ) ) );
    }

    private static function draft_words( $story, $earlier ) {
        return array(
            // As it was sent, because the person sees it in a plain field.
            'content'    => $story['text'] ?? '',
            'visibility' => empty( $story['only_participants'] ) ? 'tour' : 'participants_only',
            'rating'     => $story['rating'] ?? 0,
        ) + (array) $earlier;
    }

    /** Writes a draft in the form in which frontend/src/components/batch-upload/batchUploadModel.js keeps it. */
    public static function draft_save( $arguments ) {
        $tour_id = (int) $arguments['tour_id'];
        $draft_id = $arguments['draft_id'] ?? 0;
        $draft = $draft_id ? Access::must( REST_Client::get( "/story-drafts/{$draft_id}" ) )->get_data() : null;
        $earlier = (array) ( $draft['state']['bucketMeta'] ?? array() );
        list( $stored, $waiting ) = self::draft_uploads( $draft );
        $stored = array_column( array_map( static fn( $file ) => array( $file['uploadedMedia']['media_id'], $file ), $stored ), 1, 0 );
        $stops = array_column( array_merge( array(), ...array_column( Read::days( $tour_id, false ), 'stops' ) ), 'id' );
        $files = self::draft_files( $arguments['other_photos'] ?? array(), null, $stored );
        $texts = array();
        foreach ( $arguments['stories'] as $story ) {
            $stop_id = (int) $story['stop_id'];
            $key = "stop-{$stop_id}";
            if ( isset( $texts[ $key ] ) ) {
                Access::refuse( 'one_story_a_stop', 'A draft has one story for each stop.' );
            }
            if ( ! in_array( $stop_id, $stops, true ) ) {
                Access::refuse( 'unknown_stop', "Stop {$stop_id} is not in this tour.", 404 );
            }
            $texts[ $key ] = self::draft_words( $story, $earlier[ $key ] ?? array() );
            array_push( $files, ...self::draft_files( $story['photos'] ?? array(), $stop_id, $stored ) );
        }
        if ( isset( $arguments['away_from_stops'] ) ) {
            $texts[ self::AWAY ] = self::draft_words( $arguments['away_from_stops'], $earlier[ self::AWAY ] ?? array() );
        }
        if ( ! $texts && ! $files ) {
            Access::refuse( 'missing_content', 'A draft needs at least one story or photo.' );
        }
        if ( $draft ) {
            $left_out = count( $stored ) - count( array_intersect( array_keys( $stored ), array_column( array_column( $files, 'uploadedMedia' ), 'media_id' ) ) );
            $question = Access::ask_first( $arguments, 'Replace the draft that is there, with its texts' . ( $left_out ? ". Photos that will no longer be in it: {$left_out}." : ' and captions.' ) );
            if ( $question ) {
                return $question;
            }
        }
        // Whatever else the website keeps in a draft stays: files that are not uploaded, with what was written for their stops, and more.
        $kept = array_merge( array( self::AWAY ), array_map( static fn( $file ) => 'stop-' . ( $file['manualStopId'] ?? '' ), $waiting ) );
        $texts += array_intersect_key( $earlier, array_flip( $kept ) );
        array_push( $files, ...$waiting );
        $state = array( 'bucketMeta' => $texts, 'files' => $files ) + ( $draft['state'] ?? array() ) + array( 'version' => 1, 'radiusMeters' => 500, 'authorUser' => null );
        $values = array( 'title' => $arguments['title'], 'state' => $state );
        if ( $draft ) {
            return self::describe_draft( Access::must( REST_Client::change( 'PUT', "/story-drafts/{$draft_id}", $values ) ) );
        }

        return Access::once(
            'draft_save',
            $arguments,
            static fn() => self::describe_draft( Access::must( REST_Client::change( 'POST', "/tours/{$tour_id}/story-drafts", $values ) ) ),
            static fn( $earlier ) => ! is_wp_error( REST_Client::get( "/story-drafts/{$earlier['draft_id']}" ) )
        );
    }

    /**
     * @param int|null $stop_id Null for photos without a stop. Those that had none stay where the website has them: away
     *                          from the stops (0), for later ('unassigned') or sorted by the website (null).
     * @param array    $stored  The photos in the draft so far, by their number. They keep their drawings, place and time.
     */
    private static function draft_files( $photos, $stop_id, $stored ) {
        return array_map(
            static function( $photo ) use ( $stop_id, $stored ) {
                $file = $stored[ $photo['photo_id'] ?? 0 ] ?? null;
                $place = $file['manualStopId'] ?? null;
                if ( ! $file ) {
                    $item = Content::photos( array( $photo ) )[0];
                    $file = array(
                        'id'            => wp_generate_password( 11, false ),
                        'name'          => "Photo {$item['media_id']}",
                        'uploadedMedia' => array( 'id' => $item['media_id'] ) + $item,
                        'isVideo'       => 'video' === $item['type'],
                        'caption'       => $item['caption'],
                    );
                }

                return array( 'manualStopId' => $stop_id ?? ( (int) $place > 0 ? 'unassigned' : $place ) ) + ( isset( $photo['caption'] ) ? array( 'caption' => $photo['caption'] ) : array() ) + $file;
            },
            $photos
        );
    }

    public static function draft_delete( $arguments ) {
        $draft = Access::must( REST_Client::get( "/story-drafts/{$arguments['draft_id']}" ) )->get_data();
        $question = Access::ask_first( $arguments, 'Delete this draft for good.', array( 'draft' => self::describe_draft( $draft ) ) );
        if ( ! $question ) {
            Access::must( REST_Client::change( 'DELETE', "/story-drafts/{$arguments['draft_id']}" ) );
        }

        return $question ?? array( 'deleted' => true );
    }

    public static function my_settings_get() {
        return self::describe_messages( Access::must( REST_Client::get( '/users/me/settings' ) )->get_data() );
    }

    public static function my_settings_update( $arguments ) {
        $values = array();
        foreach ( array_intersect_key( self::MESSAGES, $arguments ) as $name => $field ) {
            $values[ $field ] = (int) $arguments[ $name ];
        }

        return self::describe_messages( Access::must( REST_Client::change( 'PUT', '/users/me/settings', $values ) )['settings'] );
    }

    private static function describe_messages( $settings ) {
        return array( 'messages_about' => array_map( static fn( $field ) => (bool) (int) $settings[ $field ], self::MESSAGES ) );
    }
}
