<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Projection as Projection;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Schema as Schema;

/**
 * The tools for the help pages and the settings of the site.
 */
class Community_Tour_MCP_Tools_Site {
    /** What a setting is called here, and in the API. Those that are left out are described in read_settings(). */
    private const SETTINGS = array(
        'directory_page_id'     => 'directory_page_id',
        'web_address'           => 'tour_base_slug',
        'who_sees_the_list'     => 'directory_visibility',
        'story_mail_minutes'    => 'new_story_email_digest_delay_minutes',
        'help_heading'          => 'docs_heading',
        'help_introduction'     => 'docs_intro',
        'can_be_installed'      => 'pwa_enable',
        'app_name'              => 'pwa_app_name',
        'app_short_name'        => 'pwa_short_name',
        'app_colour'            => 'pwa_theme_color',
        'app_background_colour' => 'pwa_bg_color',
        'app_icon'              => 'pwa_icon_url',
        'google_map_id'         => 'google_maps_map_id',
    );
    /** Their values never leave the site. */
    private const SECRETS = array(
        'google_browser_key'    => 'google_maps_browser_api_key',
        'google_server_key'     => 'google_maps_server_api_key',
        'stadia_browser_key'    => 'stadia_browser_api_key',
        'stadia_server_key'     => 'stadia_server_api_key',
        'openverse_client'      => 'openverse_client_secret',
        'push_messages_key'     => 'vapid_private_key',
    );

    public static function tools() {
        $tour_id = Schema::id( 'The help page of this tour. Leave out for the general one, which administrators edit.' );
        $colour = array( 'type' => 'string', 'pattern' => '^#[0-9a-fA-F]{6}$' );

        return array(
            'help_get' => array(
                'title'       => 'Read the help page',
                'description' => 'Reads the help page for travellers, in Markdown: the general one, and with tour_id also the one of that tour. With for_editing, organisers get the page with its revision and the places for pictures.',
                'input'       => Schema::input( array( 'tour_id' => $tour_id, 'for_editing' => Schema::flag() ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'help_get' ),
            ),
            'help_save' => array(
                'title'       => 'Change a help page',
                'description' => 'Saves a help page. The text replaces the one there is, so read it with help_get and for_editing first, and keep the lines that place pictures.',
                'input'       => Schema::input( array(
                    'tour_id'  => $tour_id,
                    'text'     => Schema::text( 'The whole page in Markdown.', 500000 ),
                    'revision' => Schema::text( 'From help_get. If somebody else has changed the page since, nothing is saved.', 64 ),
                ), array( 'text', 'revision' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'organisers',
                'scopes'      => array( 'write' ),
                'more_scopes' => array( 'admin' ),
                'scopes_for'  => array( self::class, 'scopes_for_help' ),
                'handler'     => array( self::class, 'help_save' ),
            ),
            'help_picture_edit' => array(
                'title'       => 'Change a picture of a help page',
                'description' => 'Describes a picture or clip of a help page, fills its place from the WordPress media library, or removes it. For files on the computer of the person, use file_send.',
                'input'       => Schema::input( array(
                    'tour_id'      => $tour_id,
                    'help_picture' => Schema::text( 'The name of the place, from help_get.', 200 ),
                    'description'  => Schema::text( 'For people who cannot see it.', 1000 ),
                    'caption'      => Schema::text( '', 2000 ),
                    'wordpress_id' => Schema::id( 'The number of a file in the WordPress media library.' ),
                    'remove'       => Schema::flag( 'Removes the file. The place stays.' ),
                    'confirm'      => Schema::flag( 'Only needed with remove, or to replace a file that is there.' ),
                ), array( 'help_picture' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'organisers',
                'scopes'      => array( 'write' ),
                'more_scopes' => array( 'admin' ),
                'scopes_for'  => array( self::class, 'scopes_for_help' ),
                'handler'     => array( self::class, 'help_picture_edit' ),
            ),
            'site_settings_get' => array(
                'title'       => 'Read the site settings',
                'description' => 'Reads the settings of the tours for the whole website, and which keys are set. The keys themselves are never shown.',
                'input'       => Schema::input( array() ),
                'annotations' => Schema::READS,
                'for'         => 'administrators',
                'scopes'      => array( 'admin' ),
                'handler'     => array( self::class, 'site_settings_get' ),
            ),
            'site_settings_update' => array(
                'title'       => 'Change the site settings',
                'description' => 'Changes the settings of the tours for the whole website. Send only what changes. Keys, what assistants may do, and what goes when the plugin is deleted can only be changed on the website.',
                'input'       => Schema::input( array(
                    'directory_page_id'     => Schema::whole_number( 0, PHP_INT_MAX, 'The WordPress page with the list of tours, from site_settings_get. Its address becomes the first part of the address of every tour.' ),
                    'web_address'           => Schema::text( 'Without such a page: the first part of the address of every tour. Links with the old one stop working.', 100 ),
                    'who_sees_the_list'     => Schema::choice( array( 'public', 'logged_in' ) ),
                    'add_tour_creators'     => Schema::ids( 'By user_id, from people_search: they can create tours, which otherwise only administrators can.' ),
                    'remove_tour_creators'  => Schema::ids( 'By user_id. They keep the tours they organise.' ),
                    'story_mail_minutes'    => Schema::whole_number( 0, 10080, 'How long to collect new stories before an e-mail about them.' ),
                    'help_heading'          => Schema::text( '', 200 ),
                    'help_introduction'     => Schema::text( '', 2000 ),
                    'can_be_installed'      => Schema::flag( 'Lets people install the tours like an app.' ),
                    'app_name'              => Schema::text( '', 100 ),
                    'app_short_name'        => Schema::text( '', 30 ),
                    'app_colour'            => $colour,
                    'app_background_colour' => $colour,
                    'app_icon'              => Schema::text( 'The address of a square PNG picture.', 2048 ),
                    'google_map_id'         => Schema::text( '', 120 ),
                    'confirm'               => Schema::confirm(),
                ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'administrators',
                'scopes'      => array( 'admin' ),
                'handler'     => array( self::class, 'site_settings_update' ),
            ),
        );
    }

    /** The general help page belongs to the site. */
    public static function scopes_for_help( $arguments ) {
        return empty( $arguments['tour_id'] ) ? array( 'admin' ) : array();
    }

    private static function page( $arguments ) {
        return empty( $arguments['tour_id'] ) ? array( 'scope' => 'global' ) : array( 'scope' => 'tour', 'tour_id' => $arguments['tour_id'] );
    }

    public static function help_get( $arguments ) {
        if ( ! empty( $arguments['for_editing'] ) ) {
            $page = Access::must( REST_Client::get( '/docs', self::page( $arguments ) ) )->get_data();
            return array(
                'text'     => $page['markdown'],
                'revision' => $page['revision'],
                'pictures' => array_map( array( self::class, 'describe_picture' ), $page['media'] ),
            );
        }
        $pages = Access::must( REST_Client::get( '/docs/public', array( 'tour_id' => $arguments['tour_id'] ?? 0 ) ) )->get_data();

        return array( 'url' => $pages['docs_page_url'], 'pages' => array_map(
            static fn( $page ) => array( 'about' => 'tour' === $page['scope'] ? 'this tour' : 'the tours in general', 'text' => $page['markdown'] ),
            $pages['parts']
        ) );
    }

    private static function describe_picture( $item ) {
        return array_filter( array(
            'name'        => $item['placeholder_id'],
            'has_file'    => self::has_file( $item ),
            'kind'        => str_starts_with( (string) $item['mime_type'], 'video/' ) ? 'clip' : 'picture',
            'description' => Projection::text( $item['alt_text'] ),
            'caption'     => Projection::text( $item['caption'] ),
        ) );
    }

    /** An empty place has an address as well. */
    private static function has_file( $item ) {
        return '' !== (string) $item['mime_type'];
    }

    public static function help_save( $arguments ) {
        $before = Access::must( REST_Client::get( '/docs', self::page( $arguments ) ) )->get_data()['markdown'];
        $saved = Access::must( REST_Client::change( 'POST', '/docs', self::page( $arguments ) + array( 'markdown' => $arguments['text'], 'base_revision' => $arguments['revision'] ) ) );

        return array( 'revision' => $saved['revision'], 'pictures' => array_map( array( self::class, 'describe_picture' ), $saved['media'] ) )
            + ( strlen( $before ) > 100000 ? array( 'note' => 'The earlier text is too long to repeat here.' ) : array( 'before' => $before ) );
    }

    /** A place for a picture in a help page that the person can edit. */
    public static function find_picture( $arguments ) {
        $page = Access::must( REST_Client::get( '/docs', self::page( $arguments ) ) )->get_data();

        return array_column( $page['media'], null, 'placeholder_id' )[ $arguments['help_picture'] ?? '' ]
            ?? Access::refuse( 'unknown_picture', 'This help page has no place with this name. The names are in help_get.', 404 );
    }

    public static function ask_to_replace( $item, $arguments ) {
        return ! self::has_file( $item ) ? null : Access::ask_first( $arguments, 'Replace the file that is in this place of the help page. The old one is deleted for good.', array( 'picture' => self::describe_picture( $item ) ) );
    }

    public static function help_picture_edit( $arguments ) {
        $item = self::find_picture( $arguments );
        if ( ! empty( $arguments['remove'] ) ) {
            $question = Access::ask_first( $arguments, 'Remove this file from the help page for good.', array( 'picture' => self::describe_picture( $item ) ) );
            if ( ! $question ) {
                Access::must( REST_Client::change( 'DELETE', "/docs/media/{$item['id']}" ) );
            }
            return $question ?? array( 'removed' => true );
        }
        if ( isset( $arguments['wordpress_id'] ) ) {
            $question = self::ask_to_replace( $item, $arguments );
            if ( $question ) {
                return $question;
            }
        }
        $texts = array( 'alt_text' => $arguments['description'] ?? $item['alt_text'], 'caption' => $arguments['caption'] ?? $item['caption'], 'poster_url' => $item['poster_url'] ?? '' );
        $saved = Access::must( isset( $arguments['wordpress_id'] )
            ? REST_Client::change( 'POST', '/docs/media', self::page( $arguments ) + array( 'placeholder_id' => $arguments['help_picture'], 'attachment_id' => $arguments['wordpress_id'] ) + $texts )
            : REST_Client::change( 'PUT', "/docs/media/{$item['id']}", $texts ) );

        return self::describe_picture( $saved );
    }

    public static function site_settings_get() {
        $settings = Access::must( REST_Client::get( '/settings' ) )->get_data();
        $pages = Access::must( REST_Client::get( '/wp-pages' ) )->get_data();

        return self::read_settings( $settings ) + array(
            'keys_that_are_set' => array_map( static fn( $field ) => '' !== (string) $settings[ $field ], self::SECRETS ),
            'pages'             => array_map( static fn( $page ) => array( 'page_id' => $page['id'], 'title' => Projection::text( $page['title'] ) ), array_slice( $pages, 0, 200 ) ),
        );
    }

    private static function read_settings( $settings ) {
        $read = array_map( static fn( $field ) => $settings[ $field ], self::SETTINGS );

        return array(
            'directory_page_id'  => (int) $read['directory_page_id'],
            'story_mail_minutes' => (int) $read['story_mail_minutes'],
            'can_be_installed'   => (bool) (int) $read['can_be_installed'],
            'tour_creators'      => array_map( array( Projection::class, 'person' ), $settings['tour_creators'] ),
        ) + $read;
    }

    public static function site_settings_update( $arguments ) {
        $before = self::read_settings( Access::must( REST_Client::get( '/settings' ) )->get_data() );
        $changes = array();
        $values = array();
        foreach ( array_intersect_key( self::SETTINGS, $arguments ) as $name => $field ) {
            if ( $before[ $name ] !== $arguments[ $name ] ) {
                $changes[ $name ] = array( 'before' => $before[ $name ], 'after' => $arguments[ $name ] );
                $values[ $field ] = is_bool( $arguments[ $name ] ) ? (int) $arguments[ $name ] : $arguments[ $name ];
            }
        }
        list( $creators, $creators_change ) = Community_Tour_MCP_Tools_Sharing::change_people( $arguments, 'tour_creators', array_column( $before['tour_creators'], 'user_id' ) );
        if ( $creators_change ) {
            $values['tour_creators'] = $creators;
        }
        if ( ! $values ) {
            Access::refuse( 'nothing_to_change', 'All of this is so already.' );
        }
        $people = $creators_change ? array( 'tour_creators' => $creators_change ) : array();
        $question = Access::ask_first( $arguments, 'Change these settings for the whole website.', array( 'changes' => $changes + $people ) );
        if ( $question ) {
            return $question;
        }
        Access::must( REST_Client::change( 'POST', '/settings', $values ) );
        $after = self::read_settings( Access::must( REST_Client::get( '/settings' ) )->get_data() );

        return array( 'changes' => array_map( static fn( $name, $change ) => array( 'setting' => $name, 'before' => $change['before'], 'after' => $after[ $name ] ), array_keys( $changes ), $changes ) ) + $people;
    }
}
