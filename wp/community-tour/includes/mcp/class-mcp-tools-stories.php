<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mcp-content.php';

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Content as Content;
use Community_Tour_MCP_Projection as Projection;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Schema as Schema;
use Community_Tour_MCP_Tools_Read as Read;

/**
 * The tools for the stories of travellers, and the replies to them.
 */
class Community_Tour_MCP_Tools_Stories {
    private const STORY_HINT = 'Plain text, or simple HTML. Write in the words of the person: it appears under their name.';

    public static function tools() {
        $story = array(
            'stop_id'           => Schema::id( 'The stop it is about. Leave out for a story about the whole tour.' ),
            'text'              => Schema::text( self::STORY_HINT, 50000 ),
            'photos'            => Content::photo_list( '', 20 ),
            'only_participants' => Schema::flag( 'Shows it only to people who are on the tour.' ),
            'rating'            => Schema::whole_number( 1, 5 ),
        );

        return array(
            'story_list' => array(
                'title'       => 'Read stories',
                'description' => 'Reads the stories people wrote in a tour, with replies, newest first. Choose one of stop_id, story_id, mine and reported, or none for all.',
                'input'       => Schema::input( array(
                    'tour_id'     => Schema::tour_id(),
                    'stop_id'     => Schema::id( 'Only those about this stop.' ),
                    'story_id'    => Schema::id( 'Only this story with its replies.' ),
                    'mine'        => Schema::flag( 'Only what the person wrote.' ),
                    'reported'    => Schema::flag( 'For organisers: only those that somebody reported.' ),
                    'for_editing' => Schema::flag( 'Gives the texts that the person may change in HTML with their mentions, as story_update takes them.' ),
                    'page'        => Schema::page(),
                ), array( 'tour_id' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.read' ),
                'handler'     => array( self::class, 'story_list' ),
            ),
            'story_post' => array(
                'title'       => 'Post stories or a reply',
                'description' => 'Posts up to 50 stories at once, or one reply, in the name of the person. The others on the tour get a message. To let the person check first on the website, use draft_save instead.',
                'input'       => Schema::input( array(
                    'tour_id'  => Schema::tour_id(),
                    'stories'  => Schema::list_of( Schema::input( $story ), '', 50, 1 ),
                    'reply_to' => Schema::id( 'The story_id to reply to. Then send one story.' ),
                    'for_user' => Schema::id( 'For organisers: posts it in the name of this participant, who asked for it.' ),
                    'confirm'  => Schema::confirm(),
                ), array( 'tour_id', 'stories' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.write' ),
                'handler'     => array( self::class, 'story_post' ),
            ),
            'story_update' => array(
                'title'       => 'Change a story',
                'description' => 'Changes a story or reply of the person. Organisers can also change those of others. Send only what changes. photos replaces the list there is.',
                'input'       => Schema::input( array(
                    'tour_id'  => Schema::tour_id(),
                    'story_id' => Schema::id( 'From story_list.' ),
                    'stop_id'  => Schema::whole_number( 0, PHP_INT_MAX, 'Moves the story to this stop, or with 0 to the whole tour.' ),
                    'rating'   => Schema::whole_number( 0, 5, '0 for none.' ),
                    'confirm'  => Schema::flag( 'Only needed if it is the story of somebody else, if more people will see it, or if it mentions people it did not mention before. The answer says so.' ),
                ) + $story, array( 'tour_id', 'story_id' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.read', 'stories.write' ),
                'handler'     => array( self::class, 'story_update' ),
            ),
            'story_delete' => array(
                'title'       => 'Delete a story',
                'description' => 'Deletes a story with its replies for good, or one reply. People can delete their own, organisers all.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id(), 'story_id' => Schema::id( 'From story_list.' ), 'confirm' => Schema::confirm() ), array( 'tour_id', 'story_id' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.read', 'stories.write' ),
                'handler'     => array( self::class, 'story_delete' ),
            ),
            'story_like' => array(
                'title'       => 'Like a story',
                'description' => 'Likes a story in the name of the person, or takes the like back. Its author gets a message.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id(), 'story_id' => Schema::id( 'From story_list.' ), 'like' => Schema::flag() ), array( 'tour_id', 'story_id', 'like' ) ),
                'annotations' => Schema::WRITES,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.write' ),
                'handler'     => array( self::class, 'story_like' ),
            ),
            'story_report' => array(
                'title'       => 'Report a story',
                'description' => 'Tells the organisers that something is wrong with a story. Organisers use dismiss when they have looked and the story stays.',
                'input'       => Schema::input( array(
                    'tour_id'  => Schema::tour_id(),
                    'story_id' => Schema::id( 'From story_list.' ),
                    'reason'   => Schema::text( 'What is wrong, in the words of the person.', 1000 ),
                    'dismiss'  => Schema::flag( 'For organisers: removes the reports.' ),
                    'confirm'  => Schema::confirm(),
                ), array( 'tour_id', 'story_id' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.read', 'stories.write' ),
                'handler'     => array( self::class, 'story_report' ),
            ),
            'story_photo_edit' => array(
                'title'       => 'Turn or move a photo of a story',
                'description' => 'Turns a photo of the person\'s own story, or moves it into a story at another stop. Organisers can move photos of others too. Every call turns it once more, so look at the photo before you repeat one that did not answer.',
                'input'       => Schema::input( array(
                    'story_id'   => Schema::id( 'From story_list.' ),
                    'photo_id'   => Schema::id( 'From story_list.' ),
                    'turn'       => Schema::choice( array( 'left', 'right', 'upside_down' ) ),
                    'to_stop_id' => Schema::id( 'The stop to move it to.' ),
                ), array( 'story_id', 'photo_id' ) ),
                'annotations' => Schema::WRITES,
                'for'         => 'everyone',
                'scopes'      => array( 'stories.write' ),
                'handler'     => array( self::class, 'story_photo_edit' ),
            ),
        );
    }

    public static function story_list( $arguments ) {
        $tour_id = (int) $arguments['tour_id'];
        $page = (int) ( $arguments['page'] ?? 1 );
        if ( ! empty( $arguments['mine'] ) ) {
            $profile = Access::must( REST_Client::get( "/tours/{$tour_id}/profile", array( 'page' => $page, 'bookmark_per_page' => 1 ) ) )->get_data();
            $rows = $profile['stories'];
            $has_more = $profile['pagination']['stories_has_more'];
        } else {
            if ( ! empty( $arguments['reported'] ) ) {
                Read::tour_to_edit( $tour_id );
            }
            $response = Access::must( REST_Client::get(
                isset( $arguments['stop_id'] ) ? "/stops/{$arguments['stop_id']}/stories" : "/tours/{$tour_id}/stories",
                array_filter( array( 'page' => $page, 'story' => $arguments['story_id'] ?? 0, 'reported' => ! empty( $arguments['reported'] ) ) )
            ) );
            $rows = $response->get_data();
            $has_more = REST_Client::has_more( $response );
        }
        $for_editing = ! empty( $arguments['for_editing'] );
        $edits_all = $for_editing && Read::tour( $tour_id )['can_edit'];
        $stories = array();
        foreach ( $rows as $row ) {
            $stories[ (int) $row['id'] ] = Projection::story( $row, $for_editing && ( $edits_all || get_current_user_id() === (int) $row['user_id'] ) );
        }

        return Read::add_what_fits( array( 'tour_id' => $tour_id, 'page' => $page, 'has_more' => (bool) $has_more ), 'stories', $stories );
    }

    /** A story as the API gives it to this person. */
    private static function story( $arguments ) {
        $rows = Access::must( REST_Client::get( '/tours/' . (int) $arguments['tour_id'] . '/stories', array( 'story' => $arguments['story_id'] ) ) )->get_data();

        return array_column( $rows, null, 'id' )[ $arguments['story_id'] ] ?? Access::refuse( 'not_found', 'There is no such story in this tour, or the person may not see it.', 404 );
    }

    /**
     * Stories from before 2025 keep some photos in a field of their own, which nobody can edit.
     *
     * @return array The photos without these.
     */
    private static function without_older_photos( $photos, $story ) {
        $older = Projection::photo_ids( $story['photo_url'] ?? '' );
        if ( array_diff( $older, array_column( $photos, 'photo_id' ) ) ) {
            Access::refuse( 'older_photo', 'The first ' . ( 1 === count( $older ) ? 'photo' : count( $older ) . ' photos' ) . ' of this older story cannot be taken out one by one. Leave them in the list, or delete the story.' );
        }

        return array_values( array_filter( $photos, static fn( $photo ) => ! in_array( $photo['photo_id'] ?? 0, $older, true ) ) );
    }

    private static function values( $story, $stored_photos = array() ) {
        return array_filter( array(
            'stop_id'    => $story['stop_id'] ?? null,
            'content'    => isset( $story['text'] ) ? Content::html( $story['text'] ) : null,
            'media'      => isset( $story['photos'] ) ? Content::photos( $story['photos'], $stored_photos ) : null,
            'visibility' => isset( $story['only_participants'] ) ? ( $story['only_participants'] ? 'participants_only' : 'tour' ) : null,
            'rating'     => $story['rating'] ?? null,
        ), static fn( $value ) => null !== $value );
    }

    /** What an assistant wants to write, as others would read it. */
    private static function describe( $story ) {
        return array_filter( array(
            'text'     => isset( $story['text'] ) ? Projection::text( Content::html( $story['text'] ) ) : null,
            'photos'   => isset( $story['photos'] ) ? count( $story['photos'] ) : null,
            'captions' => array_values( array_filter( array_column( $story['photos'] ?? array(), 'caption' ) ) ),
        ), static fn( $value ) => null !== $value && array() !== $value ) + array_intersect_key( $story, array_flip( array( 'stop_id', 'rating', 'only_participants' ) ) );
    }

    /** The people a text and its captions mention, in lower case. */
    private static function mentions( $values ) {
        static $service = null;
        $service ??= new Community_Tour_Mention_Service();

        return array_map( 'mb_strtolower', (array) $service->extract_mentions( $values['content'] ?? '', $values['media'] ?? array() ) );
    }

    public static function story_post( $arguments ) {
        $tour_id = (int) $arguments['tour_id'];
        $stories = $arguments['stories'];
        $reply_to = $arguments['reply_to'] ?? 0;
        if ( $reply_to && 1 !== count( $stories ) ) {
            Access::refuse( 'one_reply', 'A reply is one story.' );
        }
        foreach ( $stories as $number => $story ) {
            if ( empty( $story['photos'] ) && '' === Projection::text( Content::html( $story['text'] ?? '' ) ) ) {
                Access::refuse( 'missing_content', sprintf( 'Story %d has no text and no photo. Nothing was posted.', $number + 1 ) );
            }
        }
        $tour = Read::tour( $tour_id );
        $author = get_userdata( $arguments['for_user'] ?? get_current_user_id() );
        if ( ! $author ) {
            Access::refuse( 'unknown_person', 'There is no member with this number.', 404 );
        }
        $mentions = array_filter( $stories, static fn( $story ) => self::mentions( self::values( $story ) ) );
        $question = Access::ask_first(
            $arguments,
            sprintf( 'Post %s in the name of %s. ', $reply_to ? 'this reply' : ( 1 === count( $stories ) ? 'this story' : count( $stories ) . ' stories' ), get_current_user_id() === $author->ID ? 'the person' : 'somebody else' )
                . ( $reply_to ? 'The author of the story gets a message.' : 'The others on the tour get a message.' )
                . ( $mentions ? ' So does everybody who is mentioned.' : '' ),
            array(
                'in_the_name_of'       => Community_Tour_Mention_Service::get_public_name( $author ),
                'tour'                 => Projection::text( $tour['name'] ),
                'who_can_see_the_tour' => $tour['visibility'],
                'stories'              => array_map( array( self::class, 'describe' ), $stories ),
            )
        );
        if ( $question ) {
            return $question;
        }

        unset( $arguments['confirm'] );
        return Access::once( 'story_post', $arguments, static function() use ( $tour_id, $stories, $reply_to, $author ) {
            $as = get_current_user_id() === $author->ID ? array() : array( 'author_user_id' => $author->ID );
            if ( 1 < count( $stories ) ) {
                $posted = Access::must( REST_Client::change( 'POST', "/tours/{$tour_id}/batch-stories", $as + array( 'batches' => array_map( static fn( $story ) => self::values( $story ), $stories ) ) ) );
                return array( 'story_ids' => array_map( 'intval', $posted['ids'] ) );
            }
            $values = self::values( $stories[0] );
            $route = empty( $values['stop_id'] ) ? "/tours/{$tour_id}/stories" : "/stops/{$values['stop_id']}/stories";
            if ( ! empty( $values['stop_id'] ) && ! in_array( $values['stop_id'], array_column( array_merge( array(), ...array_column( Read::days( $tour_id, false ), 'stops' ) ), 'id' ), true ) ) {
                Access::refuse( 'unknown_stop', 'This stop is not in this tour.', 404 );
            }
            unset( $values['stop_id'] );
            $posted = Access::must( REST_Client::change( 'POST', $route, $as + $values + ( $reply_to ? array( 'parent_id' => $reply_to ) : array() ) ) );

            return array( 'story_ids' => array( (int) $posted['id'] ) );
        }, static function( $earlier ) use ( $tour_id ) {
            $there = REST_Client::get( "/tours/{$tour_id}/stories", array( 'story' => $earlier['story_ids'][0] ?? 0 ) );
            return ! is_wp_error( $there ) && in_array( $earlier['story_ids'][0] ?? 0, array_map( 'intval', array_column( $there->get_data(), 'id' ) ), true );
        } );
    }

    public static function story_update( $arguments ) {
        $story = self::story( $arguments );
        if ( isset( $arguments['photos'] ) ) {
            $arguments['photos'] = self::without_older_photos( $arguments['photos'], $story );
        }
        $values = self::values( $arguments, $story['media'] );
        if ( ! $values ) {
            Access::refuse( 'nothing_to_change', 'Name at least one thing to change.' );
        }
        $consequences = array_keys( array_filter( array(
            'Change a story that somebody else wrote.' => get_current_user_id() !== (int) $story['user_id'],
            'Show it to everybody who can see the tour, not only to the people on it.' => 'participants_only' === $story['visibility'] && 'tour' === ( $values['visibility'] ?? '' ),
            'Send a message to everybody it mentions for the first time.' => (bool) array_diff( self::mentions( $values ), self::mentions( $story ) ),
        ) ) );
        $question = $consequences ? Access::ask_first( $arguments, implode( ' ', $consequences ), array( 'changes' => self::describe( $arguments ), 'story' => Projection::story( $story ) ) ) : null;
        if ( $question ) {
            return $question;
        }
        Access::must( REST_Client::change( 'PUT', "/stories/{$story['id']}", $values ) );

        return array( 'story_id' => (int) $story['id'], 'before' => Projection::story( $story, true ) );
    }

    public static function story_delete( $arguments ) {
        $story = self::story( $arguments );
        $has_photos = $story['media'] || ! empty( $story['photo_url'] );
        $question = Access::ask_first(
            $arguments,
            sprintf(
                'Delete this %1$s%2$s for good%3$s. This cannot be undone.',
                (int) $story['parent_id'] ? 'reply' : 'story and all replies to it',
                get_current_user_id() === (int) $story['user_id'] ? '' : ', which somebody else wrote,',
                $has_photos ? ', together with its photos, except those that are also used elsewhere' : ''
            ),
            array( 'story' => Projection::story( $story ) )
        );
        if ( $question ) {
            return $question;
        }
        $kept = Access::must( REST_Client::change( 'DELETE', "/stories/{$story['id']}" ) )['photos_kept'];

        return array( 'deleted' => true ) + ( $kept ? array( 'photos_kept' => $kept ) : array() );
    }

    public static function story_like( $arguments ) {
        $story = self::story( $arguments );
        $likes = (int) $story['likes_count'];
        $liked = (bool) $story['user_has_liked'];
        // The API turns the like over. When two calls come at once, the later one turns it back.
        for ( $tries = 0; $liked !== $arguments['like'] && $tries < 2; $tries++ ) {
            $answer = Access::must( REST_Client::change( 'POST', "/stories/{$story['id']}/like" ) );
            list( $liked, $likes ) = array( (bool) $answer['liked'], (int) $answer['likes_count'] );
        }

        return array( 'story_id' => (int) $story['id'], 'you_like_it' => $liked, 'likes' => $likes );
    }

    public static function story_report( $arguments ) {
        $story = self::story( $arguments );
        $route = "/stories/{$story['id']}/report";
        if ( ! empty( $arguments['dismiss'] ) ) {
            $question = Access::ask_first( $arguments, 'Remove the reports about this story. It stays in the tour.', array( 'story' => Projection::story( $story ) ) );
            if ( ! $question ) {
                Access::must( REST_Client::change( 'DELETE', $route ) );
            }
            return $question ?? array( 'dismissed' => true );
        }
        $question = Access::ask_first( $arguments, 'Report this story to the organisers, in the name of the person.', array( 'reason' => $arguments['reason'] ?? '', 'story' => Projection::story( $story ) ) );
        if ( ! $question ) {
            Access::must( REST_Client::change( 'POST', $route, array( 'reason' => $arguments['reason'] ?? '' ) ) );
        }

        return $question ?? array( 'reported' => true );
    }

    public static function story_photo_edit( $arguments ) {
        if ( isset( $arguments['turn'] ) === isset( $arguments['to_stop_id'] ) ) {
            Access::refuse( 'one_change', 'Name either turn or to_stop_id.' );
        }
        $route = "/stories/{$arguments['story_id']}";
        $photo = array( 'media_id' => $arguments['photo_id'] );
        if ( isset( $arguments['turn'] ) ) {
            Access::must( REST_Client::change( 'POST', "{$route}/media/0/rotate", $photo + array( 'angle' => array( 'left' => -90, 'right' => 90, 'upside_down' => 180 )[ $arguments['turn'] ] ) ) );
            return array( 'turned' => true );
        }
        Access::must( REST_Client::change( 'POST', "{$route}/move-media", $photo + array( 'target_stop_id' => $arguments['to_stop_id'] ) ) );

        return array( 'moved' => true );
    }
}
