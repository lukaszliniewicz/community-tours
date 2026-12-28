<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Projection as Projection;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Schema as Schema;
use Community_Tour_MCP_Tools_Read as Read;

/**
 * The tools that decide who sees a tour, those for finding people and links, and announcements.
 */
class Community_Tour_MCP_Tools_Sharing {
    /** What each choice is called here, and in the API. */
    private const WHO_SEES = array(
        'everyone'            => 'public',
        'everyone_no_stories' => 'public_no_stories',
        'logged_in'           => 'logged_in',
        'group'               => 'bp_group',
        'participants'        => 'participants_only',
    );
    private const WHO_POSTS = array( 'participants' => 'participants_only', 'logged_in' => 'logged_in' );
    private const WHO_LINKS = array( 'organisers' => 'admins', 'participants' => 'participants' );
    private const WHO_TRAVELS = array( 'named_people' => 'select_users', 'whole_group' => 'entire_group' );
    private const PEOPLE = array( 'organisers' => 'allowed_editors', 'participants' => 'allowed_participants' );

    public static function tools() {
        return array(
            'sharing_get' => array(
                'title'       => 'See who can see and edit a tour',
                'description' => 'For organisers: who can see, edit and write in a tour, with names, and whether there are links that work without a login.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id() ), array( 'tour_id' ) ),
                'annotations' => Schema::READS,
                'for'         => 'organisers',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'sharing_get' ),
            ),
            'sharing_update' => array(
                'title'       => 'Change who can see and edit a tour',
                'description' => 'Changes who can see, edit and write in a tour. Send only what changes. Find the user_id of people with people_search.',
                'input'       => Schema::input( array(
                    'tour_id'                   => Schema::tour_id(),
                    'revision'                  => Schema::revision(),
                    'who_can_see'               => Schema::choice( array_keys( self::WHO_SEES ), 'everyone includes people without an account. everyone_no_stories also stops everybody from writing stories. group needs a group.' ),
                    'who_can_write'             => Schema::choice( array_keys( self::WHO_POSTS ), 'Who can write stories and replies.' ),
                    'add_organisers'            => Schema::ids( 'By user_id. Organisers can change everything about the tour.' ),
                    'remove_organisers'         => Schema::ids( 'By user_id.' ),
                    'add_participants'          => Schema::ids( 'By user_id.', 500 ),
                    'remove_participants'       => Schema::ids( 'By user_id.', 500 ),
                    'who_travels'               => Schema::choice( array_keys( self::WHO_TRAVELS ), 'whole_group counts every member of the group as a participant.' ),
                    'links_without_login'       => Schema::flag( 'Allows links that open the tour without an account.' ),
                    'who_can_make_links'        => Schema::choice( array_keys( self::WHO_LINKS ) ),
                    'replace_link'              => Schema::flag( 'Makes the link without login that was sent so far stop working. Get the new one with share_link.' ),
                    'group_id'                  => Schema::whole_number( 0, PHP_INT_MAX, 'For administrators: the BuddyPress group of the tour, or 0 for none.' ),
                    'stories_in_group_activity' => Schema::flag( 'For administrators: shows new stories in the activity of the group.' ),
                    'stories_in_site_activity'  => Schema::flag( 'For administrators: shows them in the activity of the whole site too.' ),
                    'confirm'                   => Schema::confirm(),
                ), array( 'tour_id', 'revision' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'organisers',
                'scopes'      => array( 'sharing.write' ),
                'handler'     => array( self::class, 'sharing_update' ),
            ),
            'people_search' => array(
                'title'       => 'Find people or groups',
                'description' => 'Finds members by name. For to_add, write at least 2 letters. The mention is what you write in a text to mention somebody.',
                'input'       => Schema::input( array(
                    'tour_id' => Schema::tour_id(),
                    'purpose' => Schema::choice( array( 'to_mention', 'to_add', 'participants', 'groups' ), 'to_mention: people of this tour. to_add: all members of the site, for organisers. participants: those of this tour, for organisers. groups: for administrators.' ),
                    'query'   => Schema::text( 'Part of the name.', 60 ),
                ), array( 'tour_id', 'purpose', 'query' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'people_search' ),
            ),
            'share_link' => array(
                'title'       => 'Get a link to share',
                'description' => 'Gets a link that works without a login: to the tour, to a page with only the person\'s own stories, or to a calendar that updates itself. Whoever has the link can open it.',
                'input'       => Schema::input( array(
                    'tour_id'     => Schema::tour_id(),
                    'kind'        => Schema::choice( array( 'tour', 'my_stories', 'calendar' ) ),
                    'action'      => Schema::choice( array( 'get', 'replace', 'stop' ), 'For my_stories and calendar: replace makes the earlier link stop working. For the tour, use sharing_update.' ) + array( 'default' => 'get' ),
                    'with_places' => Schema::flag( 'For my_stories: also shows the places the person saved.' ),
                    'confirm'     => Schema::flag( 'Only needed with replace, stop or with_places. The answer then says what would happen.' ),
                ), array( 'tour_id', 'kind' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'everyone',
                'scopes'      => array( 'sharing.write' ),
                'handler'     => array( self::class, 'share_link' ),
            ),
            'announcement_post' => array(
                'title'       => 'Announce something',
                'description' => 'Posts an announcement in the tour and sends it to all participants, by e-mail and as a message on their devices if they allow it.',
                'input'       => Schema::input( array(
                    'tour_id'          => Schema::tour_id(),
                    'text'             => Schema::text( 'Plain text.', 5000 ),
                    'also_for_readers' => Schema::flag( 'Shows it to everybody who can see the tour, too. The messages still go to participants only.' ),
                    'at_the_top_until' => array( 'type' => 'string', 'format' => 'date-time', 'description' => 'Keeps it at the top of the tour until then, for example 2027-09-12T18:00:00+09:00.' ),
                    'confirm'          => Schema::confirm(),
                ), array( 'tour_id', 'text' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'organisers',
                'scopes'      => array( 'stories.write' ),
                'handler'     => array( self::class, 'announcement_post' ),
            ),
            'announcement_delete' => array(
                'title'       => 'Delete an announcement',
                'description' => 'Deletes an announcement from the tour. E-mails that were sent already stay.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id(), 'announcement_id' => Schema::id( 'From tour_get.' ), 'confirm' => Schema::confirm() ), array( 'tour_id', 'announcement_id' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'organisers',
                'scopes'      => array( 'stories.write' ),
                'handler'     => array( self::class, 'announcement_delete' ),
            ),
        );
    }

    public static function sharing_get( $arguments ) {
        $tour = Read::tour_to_edit( $arguments['tour_id'] );

        return array( 'tour_id' => (int) $tour['id'], 'revision' => $tour['revision'] ) + self::describe( $tour );
    }

    private static function describe( $tour ) {
        return array(
            'who_can_see'               => array_search( $tour['visibility'], self::WHO_SEES, true ) ?: $tour['visibility'],
            'who_can_write'             => array_search( $tour['interaction_mode'], self::WHO_POSTS, true ) ?: 'participants',
            'organisers'                => array_map( array( Projection::class, 'person' ), $tour['editor_details'] ),
            'who_travels'               => array_search( $tour['participant_mode'], self::WHO_TRAVELS, true ) ?: 'named_people',
            'participants'              => array_map( array( Projection::class, 'person' ), $tour['participant_details'] ),
            'links_without_login'       => (bool) (int) $tour['token_links_enabled'],
            'who_can_make_links'        => array_search( $tour['token_link_generation_scope'], self::WHO_LINKS, true ) ?: 'organisers',
            'group_id'                  => empty( $tour['bp_integration'] ) ? 0 : (int) $tour['bp_group_id'],
            'stories_in_group_activity' => ! empty( $tour['bp_activity_enabled'] ),
            'stories_in_site_activity'  => ! empty( $tour['bp_activity_main_feed_override'] ),
        );
    }

    public static function sharing_update( $arguments ) {
        $tour = Read::tour_to_edit( $arguments['tour_id'] );
        $before = self::describe( $tour );
        $values = array();
        $changes = array();
        foreach ( self::choices() as $name => list( $field, $choices ) ) {
            if ( isset( $arguments[ $name ] ) && $arguments[ $name ] !== $before[ $name ] ) {
                $values[ $field ] = $choices ? $choices[ $arguments[ $name ] ] : (int) $arguments[ $name ];
                $changes[ $name ] = array( 'before' => $before[ $name ], 'after' => $arguments[ $name ] );
            }
        }
        if ( isset( $changes['group_id'] ) ) {
            $values['bp_integration'] = $arguments['group_id'] ? 1 : 0;
        }
        foreach ( self::PEOPLE as $name => $field ) {
            list( $ids, $change ) = self::change_people( $arguments, $name, wp_parse_id_list( $tour[ $field ] ) );
            if ( $change ) {
                $values[ $field ] = implode( ',', $ids );
                $changes[ $name ] = $change;
            }
        }
        if ( ! empty( $arguments['replace_link'] ) ) {
            $values['regenerate_token'] = true;
            $changes['link_without_login'] = 'The link that was sent so far stops working.';
        }
        if ( ! $changes ) {
            Access::refuse( 'nothing_to_change', 'All of this is so already.' );
        }
        if ( array_intersect_key( $changes, array_flip( array( 'group_id', 'stories_in_group_activity', 'stories_in_site_activity' ) ) ) && ! current_user_can( 'manage_options' ) ) {
            Access::refuse( 'forbidden', 'Only administrators of the website can change the group of a tour.', 403 );
        }

        $question = Access::ask_first( $arguments, 'Change who can see and edit this tour.', array( 'tour' => Projection::text( $tour['name'] ), 'changes' => $changes ) );
        if ( $question ) {
            return $question;
        }
        $saved = Access::must( REST_Client::change( 'PUT', '/tours/' . (int) $tour['id'], $values + array( 'revision' => $arguments['revision'] ) ) );

        return array( 'tour_id' => (int) $tour['id'], 'revision' => $saved['revision'], 'changes' => $changes );
    }

    private static function choices() {
        return array(
            'who_can_see'               => array( 'visibility', self::WHO_SEES ),
            'who_can_write'             => array( 'interaction_mode', self::WHO_POSTS ),
            'who_travels'               => array( 'participant_mode', self::WHO_TRAVELS ),
            'who_can_make_links'        => array( 'token_link_generation_scope', self::WHO_LINKS ),
            'links_without_login'       => array( 'token_links_enabled', null ),
            'group_id'                  => array( 'bp_group_id', null ),
            'stories_in_group_activity' => array( 'bp_activity_enabled', null ),
            'stories_in_site_activity'  => array( 'bp_activity_main_feed_override', null ),
        );
    }

    /** @return array{0:int[], 1:array} The people after add_… and remove_…, and what that changes. */
    public static function change_people( $arguments, $name, $ids ) {
        $added = array_diff( $arguments[ "add_{$name}" ] ?? array(), $ids );
        $removed = array_intersect( $arguments[ "remove_{$name}" ] ?? array(), $ids );

        return array(
            array_values( array_diff( array_merge( $ids, $added ), $removed ) ),
            array_filter( array( 'added' => self::people( $added ), 'removed' => self::people( $removed ) ) ),
        );
    }

    /** Names, so that the person sees whom they let in. */
    private static function people( $ids ) {
        return array_values( array_map( static function( $id ) {
            $user = get_userdata( $id );
            return $user
                ? array( 'user_id' => $user->ID, 'name' => Community_Tour_Mention_Service::get_public_name( $user ) )
                : Access::refuse( 'unknown_person', "There is no member with the number {$id}.", 404 );
        }, $ids ) );
    }

    public static function people_search( $arguments ) {
        if ( 'groups' === $arguments['purpose'] ) {
            $groups = Access::must( REST_Client::get( '/bp-groups', array( 'search' => $arguments['query'] ) ) )->get_data();
            return array( 'groups' => array_map( static fn( $group ) => array( 'group_id' => (int) $group['id'], 'name' => Projection::text( $group['name'] ) ), $groups ) );
        }
        $people = Access::must( REST_Client::get( '/users/search', array(
            'tour_id' => $arguments['tour_id'],
            'q'       => $arguments['query'],
            'scope'   => array( 'to_mention' => 'mention', 'to_add' => 'manage', 'participants' => 'participants' )[ $arguments['purpose'] ],
        ) ) )->get_data();

        return array( 'people' => array_map(
            static fn( $person ) => ( 'to_mention' === $arguments['purpose'] ? array( 'mention' => '@' . $person['username'], 'name' => Projection::text( $person['name'] ) ) : Projection::person( $person ) ),
            $people
        ) );
    }

    public static function share_link( $arguments ) {
        $tour_id = (int) $arguments['tour_id'];
        $action = $arguments['action'] ?? 'get';
        if ( 'tour' === $arguments['kind'] ) {
            if ( 'get' !== $action ) {
                Access::refuse( 'use_sharing_update', 'To replace or stop the link of the whole tour, use sharing_update with replace_link or links_without_login.' );
            }
            $token = Access::must( REST_Client::change( 'POST', "/tours/{$tour_id}/access-token" ) )['share_token'];
            return array( 'link' => add_query_arg( 'token', $token, Read::tour( $tour_id )['url'] ) );
        }

        $shows_places = 'stop' !== $action && 'my_stories' === $arguments['kind'] && ! empty( $arguments['with_places'] );
        $consequences = array_keys( array_filter( array(
            'Make the link that was sent so far stop working.' => 'get' !== $action,
            'Show the places that the person saved to everybody who has the link, also if they have it already.' => $shows_places,
        ) ) );
        $question = $consequences ? Access::ask_first( $arguments, implode( ' ', $consequences ) ) : null;
        if ( $question ) {
            return $question;
        }
        $route = "/tours/{$tour_id}/profile/token";
        $values = 'calendar' === $arguments['kind'] ? array( 'kind' => 'calendar' ) : array();
        if ( 'replace' === $action && ! $values && ! isset( $arguments['with_places'] ) ) {
            // A new link shows what the old one did.
            $arguments['with_places'] = (bool) Access::must( REST_Client::get( "/tours/{$tour_id}/profile", array( 'per_page' => 1, 'bookmark_per_page' => 1 ) ) )->get_data()['share_places'];
        }
        if ( 'get' !== $action ) {
            Access::must( REST_Client::change( 'POST', $route, $values + array( 'action' => 'revoke' ) ) );
        }
        if ( 'stop' === $action ) {
            return array( 'stopped' => true );
        }
        $made = Access::must( REST_Client::change( 'POST', $route, $values + ( isset( $arguments['with_places'] ) ? array( 'include_places' => $arguments['with_places'] ) : array() ) ) );

        return array( 'link' => home_url( '/' ) . ( $values ? "?ct_calendar={$tour_id}-{$made['calendar_token']}.ics" : "?ct_journey={$tour_id}-{$made['share_token']}" ) );
    }

    public static function announcement_post( $arguments ) {
        $tour = Read::tour_to_edit( $arguments['tour_id'] );
        $route = '/tours/' . (int) $tour['id'] . '/announcements';
        $recipients = Access::must( REST_Client::get( $route ) )->get_data()['recipients'];
        $question = Access::ask_first(
            $arguments,
            sprintf(
                'Post this in the name of the person and send it to %1$d people. In the tour, %2$s can read it.',
                $recipients,
                empty( $arguments['also_for_readers'] ) ? 'only the people on it' : 'everybody who can open it'
            ),
            array( 'tour' => Projection::text( $tour['name'] ), 'who_can_see_the_tour' => $tour['visibility'], 'text' => $arguments['text'] ) + ( isset( $arguments['at_the_top_until'] ) ? array( 'at_the_top_until' => $arguments['at_the_top_until'] ) : array() )
        );
        if ( $question ) {
            return $question;
        }
        // The same text a second time within ten minutes gives the first announcement again.
        $posted = Access::must( REST_Client::change( 'POST', $route, array( 'message' => $arguments['text'], 'audience' => empty( $arguments['also_for_readers'] ) ? 'participants' : 'everyone' )
            + ( isset( $arguments['at_the_top_until'] ) ? array( 'pinned_until' => $arguments['at_the_top_until'] ) : array() ) ) );

        return Projection::announcement( $posted ) + array( 'sent_to' => $posted['recipients'] );
    }

    public static function announcement_delete( $arguments ) {
        $tour = Read::tour_to_edit( $arguments['tour_id'] );
        $announcement = array_column( $tour['announcements'], null, 'id' )[ $arguments['announcement_id'] ] ?? Access::refuse( 'not_found', 'There is no such announcement in this tour.', 404 );
        $question = Access::ask_first( $arguments, 'Delete this announcement from the tour. People who got it by e-mail still have it.', array( 'text' => Projection::text( $announcement['message'] ) ) );
        if ( $question ) {
            return $question;
        }
        Access::must( REST_Client::change( 'DELETE', "/tours/{$tour['id']}/announcements/{$announcement['id']}" ) );

        return array( 'deleted' => true );
    }
}
