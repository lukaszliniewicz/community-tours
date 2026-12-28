<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path( __FILE__ ) . 'services/class-story-access-service.php';
require_once plugin_dir_path( __FILE__ ) . 'services/class-upload-service.php';
require_once plugin_dir_path( __FILE__ ) . 'services/class-mention-service.php';

class Community_Tour_BuddyPress {

    public function __construct() {
        add_action( 'bp_init', array( $this, 'register_buddypress_action' ) );
        add_filter( 'bp_get_activity_content_body', array( $this, 'render_activity_card' ) );
        add_filter( 'bp_notifications_get_registered_components', array( $this, 'register_notification_component' ) );
        add_filter( 'bp_notifications_get_notifications_for_user', array( $this, 'format_notification' ), 10, 8 );
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
        add_action( 'bp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
    }

    public function enqueue_styles() {
        $this->register_styles();

        if ( ! $this->should_enqueue_styles() ) {
            return;
        }

        wp_enqueue_style( 'community-tour-bp' );
    }

    private function register_styles() {
        $css_path = dirname( __DIR__ ) . '/assets/buddypress.css';
        $css_ver = file_exists( $css_path ) ? filemtime( $css_path ) : COMMUNITY_TOUR_VERSION;
        wp_register_style( 'community-tour-bp', plugins_url( 'assets/buddypress.css', dirname( __DIR__ ) . '/community-tour.php' ), array(), $css_ver );
    }

    private function should_enqueue_styles() {
        if ( is_admin() ) {
            return false;
        }

        $should_enqueue = false;

        if (
            ( function_exists( 'bp_is_activity_component' ) && bp_is_activity_component() )
            || ( function_exists( 'bp_is_group' ) && bp_is_group() )
            || ( function_exists( 'bp_is_user' ) && bp_is_user() )
            || ( function_exists( 'bp_is_current_component' ) && (
                bp_is_current_component( 'activity' )
                || bp_is_current_component( 'groups' )
                || bp_is_current_component( 'members' )
            ) )
        ) {
            $should_enqueue = true;
        }

        global $post;
        if ( ! $should_enqueue && $post instanceof WP_Post && false !== strpos( $post->post_content, '[community-tour-story' ) ) {
            $should_enqueue = true;
        }

        return (bool) apply_filters( 'community_tour_should_enqueue_buddypress_styles', $should_enqueue );
    }

    public function register_buddypress_action() {
        if ( function_exists( 'bp_activity_set_action' ) ) {
            bp_activity_set_action( 
                'community_tour',
                'new_story',
                __( 'A new community story was added', 'community-tour' ),
                false,
                __( 'Tour Stories', 'community-tour' )
            );
            bp_activity_set_action(
                'community_tour',
                'community_tour_new_story',
                __( 'A new community story was added', 'community-tour' ),
                false,
                __( 'Tour Stories', 'community-tour' )
            );
            bp_activity_set_action(
                'groups',
                'community_tour_new_story',
                __( 'A new community story was added', 'community-tour' ),
                false,
                __( 'Tour Stories', 'community-tour' )
            );
        }
    }

    public function register_notification_component( $components ) {
        if ( ! in_array( Community_Tour_Notification_Service::COMPONENT, $components, true ) ) {
            $components[] = Community_Tour_Notification_Service::COMPONENT;
        }
        return $components;
    }

    public function format_notification( $content, $item_id, $secondary_item_id, $total_items, $format = 'string', $component_action = '', $component_name = '', $notification_id = 0 ) {
        if ( Community_Tour_Notification_Service::COMPONENT !== $component_name ) {
            return $content;
        }

        $actor = get_userdata( $secondary_item_id );
        $actor_name = $actor ? Community_Tour_Mention_Service::get_public_name( $actor ) : __( 'Someone', 'community-tour' );

        if ( Community_Tour_Notification_Service::ACTION_STOP_MENTION === $component_action ) {
            $context = Community_Tour_Notification_Service::get_stop_context( $item_id );
            if ( ! $context ) {
                return $content;
            }

            /* translators: %s: name of a person */
            $text = sprintf( _n( '%s mentioned you in a tour stop', '%s mentioned you in tour stops', $total_items, 'community-tour' ), $actor_name );
            if ( 'string' === $format ) {
                return '<a href="' . esc_url( $context['link'] ) . '">' . esc_html( $text ) . '</a>';
            }

            return array(
                'text' => $text,
                'link' => $context['link'],
            );
        }

        if ( Community_Tour_Notification_Service::ACTION_TOUR_MENTION === $component_action ) {
            $context = Community_Tour_Notification_Service::get_tour_context( $item_id );
            if ( ! $context ) {
                return $content;
            }

            /* translators: %s: name of a person */
            $text = sprintf( _n( '%s mentioned you in a tour', '%s mentioned you in tours', $total_items, 'community-tour' ), $actor_name );
            if ( 'string' === $format ) {
                return '<a href="' . esc_url( $context['link'] ) . '">' . esc_html( $text ) . '</a>';
            }

            return array(
                'text' => $text,
                'link' => $context['link'],
            );
        }

        if ( Community_Tour_Notification_Service::ACTION_ANNOUNCEMENT === $component_action ) {
            $announcement = Community_Tour_Announcement_Service::get( $item_id );
            $context = $announcement ? Community_Tour_Notification_Service::get_tour_context( $announcement['tour_id'] ) : null;
            if ( ! $context ) {
                return $content;
            }

            $link = Community_Tour_Notification_Service::get_announcements_link( $announcement['tour_id'] );
            $text = (int) $total_items > 1
                /* translators: %d: number of announcements */
                ? sprintf( __( 'You have %d new announcements for your tours', 'community-tour' ), (int) $total_items )
                /* translators: 1: name of the tour, 2: the announcement */
                : sprintf( __( 'Announcement for %1$s: %2$s', 'community-tour' ), $context['tour']->name, Community_Tour_Announcement_Notification_Queue::shorten( $announcement['message'], 120 ) );
            // Some of BuddyPress prints this as it is. A space after "<" keeps every word and makes no tag.
            $text = preg_replace( '/<(?=[a-z\/!?])/i', '< ', $text );

            return 'string' === $format
                ? '<a href="' . esc_url( $link ) . '">' . esc_html( $text ) . '</a>'
                : array( 'text' => $text, 'link' => $link );
        }

        $context = Community_Tour_Notification_Service::get_story_context( $item_id );
        if ( ! $context ) {
            return $content;
        }

        $tour_name = $context['tour']->name;
        $link = $context['link'];

        if ( Community_Tour_Notification_Service::ACTION_MENTION === $component_action ) {
            /* translators: %s: name of a person */
            $text = sprintf( _n( '%s mentioned you in a tour story', '%s mentioned you in tour stories', $total_items, 'community-tour' ), $actor_name );
        } elseif ( Community_Tour_Notification_Service::ACTION_LIKE === $component_action ) {
            /* translators: %s: name of a person */
            $text = sprintf( _n( '%s liked your tour story', '%s liked your tour stories', $total_items, 'community-tour' ), $actor_name );
        } elseif ( Community_Tour_Notification_Service::ACTION_NEW_STORY === $component_action ) {
            /* translators: 1: name of a person, 2: name of a tour */
            $text = sprintf( _n( '%1$s added a new story to %2$s', '%1$s added new stories to %2$s', $total_items, 'community-tour' ), $actor_name, $tour_name );
        } elseif ( Community_Tour_Notification_Service::ACTION_REPLY === $component_action ) {
            /* translators: %s: name of a person */
            $text = sprintf( _n( '%s replied to your tour story', '%s replied to your tour stories', $total_items, 'community-tour' ), $actor_name );
        } elseif ( Community_Tour_Notification_Service::ACTION_REPORT === $component_action ) {
            /* translators: %s: name of the tour */
            $text = sprintf( _n( 'A story on %s was reported', 'Stories on %s were reported', $total_items, 'community-tour' ), $tour_name );
        } else {
            return $content;
        }

        if ( 'string' === $format ) {
            return '<a href="' . esc_url( $link ) . '">' . esc_html( $text ) . '</a>';
        }

        return array(
            'text' => $text,
            'link' => $link,
        );
    }

    public static function post_story_activity( $story_id, $actor_id = 0, $options = array() ) {
        if ( ! function_exists( 'bp_activity_add' ) ) {
            return 0;
        }

        $story_id = absint( $story_id );
        $actor_id = absint( $actor_id );
        $existing = $story_id ? self::find_existing_activity( $story_id ) : null;
        // The post about the story of an erased person has nobody's name, and is brought up to date like any other.
        if ( ! $story_id || ( ! $actor_id && ! $existing ) ) {
            return 0;
        }

        global $wpdb;
        $story = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d", $story_id ) );
        if ( ! $story || (int) $story->parent_id > 0 ) {
            return 0;
        }

        if ( 'participants_only' === Community_Tour_Story_Access_Service::get_effective_story_visibility( $story ) ) {
            return 0;
        }

        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, slug, bp_integration, bp_activity_enabled, bp_activity_main_feed_override, bp_group_id, visibility FROM {$wpdb->prefix}ct_tours WHERE id = %d", $story->tour_id ) );
        if ( ! $tour || empty( $tour->bp_integration ) || ( isset( $tour->bp_activity_enabled ) && ! (int) $tour->bp_activity_enabled ) ) {
            return 0;
        }

        $visibility = ! empty( $tour->visibility ) ? $tour->visibility : 'public';
        $group_id   = absint( $tour->bp_group_id );
        $main_feed_activity = 'public' === $visibility;
        $group_feed_activity = false;
        if ( 'bp_group' === $visibility && $group_id && function_exists( 'groups_get_group' ) ) {
            $group = groups_get_group( array( 'group_id' => $group_id ) );
            // A restricted tour may be represented only inside a BuddyPress
            // group whose own membership boundary is private or hidden.
            $group_feed_activity = $group
                && ! empty( $group->status )
                && in_array( $group->status, array( 'private', 'hidden' ), true );
        }

        if ( ! $main_feed_activity && ! $group_feed_activity ) {
            return 0;
        }

        // An edit keeps the row, and with it its comments, likes and date.
        if ( $existing ) {
            $actor_id = (int) $existing->user_id;
            if ( empty( $options ) && preg_match( '/\[community-tour-story\s+([^\]]+)\]/', (string) $existing->content, $matches ) ) {
                $options = (array) shortcode_parse_atts( $matches[1] );
            }
        }

        $story_url = self::get_story_url( $story );
        $content   = '[community-tour-story id="' . $story_id . '"';
        $photo_count = ! empty( $options['photo_count'] ) ? absint( $options['photo_count'] ) : 0;

        if ( ! empty( $options['batch_count'] ) ) {
            $content .= ' batch_count="' . absint( $options['batch_count'] ) . '"';
        }
        if ( $photo_count ) {
            $content .= ' photo_count="' . $photo_count . '"';
        }
        $content .= ']';

        $activity_args = array(
            'user_id'           => $actor_id,
            'component'         => 'community_tour',
            'type'              => 'community_tour_new_story',
            'action'            => self::describe_story( $actor_id, $photo_count, $tour, $group_feed_activity ? $group_id : 0 ),
            'primary_link'      => $story_url,
            'item_id'           => $story_id,
            'secondary_item_id' => $story_id,
            'content'           => $content,
        );
        if ( $existing ) {
            $activity_args['id']            = (int) $existing->id;
            $activity_args['recorded_time'] = $existing->date_recorded;
        } elseif ( ! empty( $options['recorded_time'] ) ) {
            $activity_args['recorded_time'] = $options['recorded_time'];
        }

        if ( $group_feed_activity ) {
            if ( ! function_exists( 'groups_record_activity' ) ) {
                return 0;
            }

            $activity_args['component']         = 'groups';
            $activity_args['item_id']           = $group_id;
            $activity_args['secondary_item_id'] = $story_id;
            $activity_args['hide_sitewide']     = self::should_hide_group_activity_sitewide( $group_id, $visibility );
            return groups_record_activity( array_filter( $activity_args, array( __CLASS__, 'filter_empty_activity_arg' ) ) );
        }

        return bp_activity_add( array_filter( $activity_args, array( __CLASS__, 'filter_empty_activity_arg' ) ) );
    }

    /** The sentence above a post, such as "Anna shared a story on Harbour walk". */
    private static function describe_story( $actor_id, $photo_count, $tour, $group_id ) {
        $user_link = self::get_user_link( $actor_id );
        $group_link = $group_id ? self::get_group_link( $group_id ) : '';
        if ( $group_link ) {
            return $photo_count > 1
                /* translators: 1: link to a person, 2: number of photos, 3: link to a group */
                ? sprintf( __( '%1$s uploaded %2$d photos in the group %3$s', 'community-tour' ), $user_link, $photo_count, $group_link )
                /* translators: 1: link to a person, 2: link to a group */
                : sprintf( __( '%1$s shared a story in the group %2$s', 'community-tour' ), $user_link, $group_link );
        }

        $tour_link = '<a href="' . esc_url( self::get_tour_url( $tour->id ) ) . '">' . esc_html( $tour->name ) . '</a>';
        return $photo_count > 1
            /* translators: 1: link to a person, 2: number of photos, 3: link to a tour */
            ? sprintf( __( '%1$s uploaded %2$d photos to %3$s', 'community-tour' ), $user_link, $photo_count, $tour_link )
            /* translators: 1: link to a person, 2: link to a tour */
            : sprintf( __( '%1$s shared a story on %2$s', 'community-tour' ), $user_link, $tour_link );
    }

    /**
     * Brings the activity of an edited story up to date, removing it only when
     * the story may no longer appear there.
     *
     * @param bool $add_missing Whether to add a story that has no activity, such
     *                          as one that has just been opened to everyone.
     */
    public static function sync_story_activity( $story_id, $add_missing = false ) {
        if ( ! function_exists( 'bp_activity_add' ) || ( ! $add_missing && ! self::find_existing_activity( $story_id ) ) ) {
            return;
        }

        global $wpdb;
        $story = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT user_id, UNIX_TIMESTAMP(created_at) AS created_ts FROM {$wpdb->prefix}ct_stories WHERE id = %d",
                absint( $story_id )
            )
        );
        $options = $story && ! self::find_existing_activity( $story_id )
            ? array( 'recorded_time' => gmdate( 'Y-m-d H:i:s', (int) $story->created_ts ) )
            : array();
        // 0 means the story does not belong in the stream; false, a failed save.
        if ( ! $story || 0 === self::post_story_activity( $story_id, (int) $story->user_id, $options ) ) {
            self::delete_story_activity( $story_id );
        }
    }

    public static function delete_story_activity( $story_id ) {
        if ( ! function_exists( 'bp_activity_delete' ) ) {
            return;
        }

        $story_id = absint( $story_id );
        if ( ! $story_id ) {
            return;
        }

        bp_activity_delete( array( 'secondary_item_id' => $story_id, 'type' => 'community_tour_new_story' ) );
        bp_activity_delete( array( 'item_id' => $story_id, 'type' => 'community_tour_new_story', 'component' => 'community_tour' ) );
        bp_activity_delete( array( 'secondary_item_id' => $story_id, 'type' => 'new_story' ) );
        bp_activity_delete( array( 'item_id' => $story_id, 'type' => 'new_story', 'component' => 'community_tour' ) );
    }

    /**
     * Deleting an activity takes the comments of others with it, so one that somebody else has
     * commented on stays without the name. BuddyPress deletes what still belongs to an account
     * together with the account, so the post lets go of that as well.
     *
     * @return bool Whether it stays.
     */
    public static function erase_story_activity( $story_id, $user_id ) {
        $table = function_exists( 'buddypress' ) ? ( buddypress()->activity->table_name ?? '' ) : '';
        if ( ! $table ) {
            return false;
        }

        global $wpdb;
        $story_id = absint( $story_id );
        $answered = Community_Tour_Tour_Write_Service::select(
            $wpdb->prepare(
                "SELECT activity.id, activity.content, IF(activity.component = 'groups', activity.item_id, 0) AS group_id FROM {$table} activity
                WHERE activity.type IN ('community_tour_new_story', 'new_story')
                    AND (activity.secondary_item_id = %d OR (activity.component = 'community_tour' AND activity.item_id = %d))
                    AND EXISTS (SELECT 1 FROM {$table} answer WHERE answer.type = 'activity_comment' AND answer.item_id = activity.id AND answer.user_id <> %d)",
                $story_id,
                $story_id,
                $user_id
            )
        );
        if ( ! $answered ) {
            self::delete_story_activity( $story_id );
            return false;
        }
        $tour = Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT tour.id, tour.name FROM {$wpdb->prefix}ct_tours tour INNER JOIN {$wpdb->prefix}ct_stories story ON story.tour_id = tour.id WHERE story.id = %d", $story_id ) )[0] ?? array( 'id' => 0, 'name' => '' );
        foreach ( $answered as $activity ) {
            $photo_count = preg_match( '/\bphoto_count="(\d+)"/', $activity['content'], $matches ) ? (int) $matches[1] : 0;
            // Saving through BuddyPress would notify people again.
            Community_Tour_Tour_Write_Service::query(
                $wpdb->prepare( "UPDATE {$table} SET user_id = 0, action = %s WHERE id = %d", self::describe_story( 0, $photo_count, (object) $tour, (int) $activity['group_id'] ), $activity['id'] ),
                __( 'Post', 'community-tour' )
            );
            wp_cache_delete( $activity['id'], 'bp_activity' );
        }
        if ( function_exists( 'bp_activity_reset_cache_incrementor' ) ) {
            bp_activity_reset_cache_incrementor();
        }
        return true;
    }

    /**
     * After a tour's visibility, group or activity setting has changed. What may
     * stay keeps its comments and likes.
     */
    public static function sync_tour_story_activities( $tour_id ) {
        if ( ! function_exists( 'bp_activity_add' ) ) {
            return;
        }

        global $wpdb;
        $tour_id = absint( $tour_id );
        if ( ! $tour_id ) {
            return;
        }

        $cursor = 0;
        do {
            $story_ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}ct_stories
                    WHERE tour_id = %d AND id > %d
                    ORDER BY id ASC
                    LIMIT 500",
                    $tour_id,
                    $cursor
                )
            );
            foreach ( (array) $story_ids as $story_id ) {
                $cursor = max( $cursor, (int) $story_id );
                self::sync_story_activity( (int) $story_id );
            }
        } while ( count( (array) $story_ids ) === 500 );
    }

    public static function filter_empty_activity_arg( $value ) {
        return null !== $value && false !== $value && '' !== $value;
    }

    private static function get_tour_url( $tour_id ) {
        if ( class_exists( 'Community_Tour_Notification_Service' ) ) {
            return Community_Tour_Notification_Service::get_tour_link( $tour_id );
        }

        return home_url();
    }

    private static function get_story_url( $story ) {
        if ( class_exists( 'Community_Tour_Notification_Service' ) ) {
            return Community_Tour_Notification_Service::get_story_link( $story->tour_id, $story->id, $story->stop_id );
        }

        return add_query_arg( array( 'story' => absint( $story->id ) ), self::get_tour_url( $story->tour_id ) );
    }

    private static function get_group_link( $group_id ) {
        if ( ! function_exists( 'groups_get_group' ) ) {
            return '';
        }

        $group = groups_get_group( array( 'group_id' => absint( $group_id ) ) );
        if ( ! $group || empty( $group->name ) ) {
            return '';
        }

        $url = '';
        if ( function_exists( 'bp_get_group_url' ) ) {
            $url = bp_get_group_url( $group );
        } elseif ( function_exists( 'bp_get_group_permalink' ) ) {
            $url = bp_get_group_permalink( $group );
        }

        return $url
            ? '<a href="' . esc_url( $url ) . '">' . esc_html( $group->name ) . '</a>'
            : esc_html( $group->name );
    }

    private static function get_user_link( $user_id ) {
        $user = get_userdata( $user_id );
        $name = esc_html( Community_Tour_Mention_Service::get_public_name( $user ) );
        $url  = Community_Tour_Mention_Service::get_profile_url( $user );
        return $url ? '<a href="' . esc_url( $url ) . '">' . $name . '</a>' : $name;
    }

    private static function should_hide_group_activity_sitewide( $group_id, $visibility ) {
        if ( in_array( $visibility, array( 'bp_group', 'participants_only' ), true ) ) {
            return true;
        }

        if ( function_exists( 'groups_get_group' ) ) {
            $group = groups_get_group( array( 'group_id' => absint( $group_id ) ) );
            if ( $group && ! empty( $group->status ) && in_array( $group->status, array( 'private', 'hidden' ), true ) ) {
                return true;
            }
        }

        return false;
    }

    private static function find_existing_activity( $story_id ) {
        if ( ! function_exists( 'buddypress' ) ) {
            return null;
        }

        $bp = buddypress();
        if ( empty( $bp->activity ) || empty( $bp->activity->table_name ) ) {
            return null;
        }

        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, user_id, content, date_recorded FROM {$bp->activity->table_name}
                WHERE type = %s AND secondary_item_id = %d ORDER BY id DESC LIMIT 1",
                'community_tour_new_story',
                absint( $story_id )
            )
        );
    }

    private static function get_first_image_from_csv( $value ) {
        foreach ( explode( ',', (string) $value ) as $url ) {
            $url = trim( $url );
            if ( $url && ! preg_match( '/\.(mp4|webm|ogg|mov|m4v)(\?.*)?$/i', $url ) ) {
                return $url;
            }
        }

        return '';
    }

    private static function get_upload_service() {
        static $service = null;

        if ( null === $service && class_exists( 'Community_Tour_Upload_Service' ) ) {
            $service = new Community_Tour_Upload_Service();
        }

        return $service;
    }

    private static function get_preferred_media_url( $media_items, $profile = 'card' ) {
        if ( ! is_array( $media_items ) ) {
            return '';
        }

        $field_priority = array(
            'thumb' => array( 'thumb_url', 'card_url', 'large_url', 'hero_url', 'url' ),
            'card'  => array( 'card_url', 'large_url', 'thumb_url', 'hero_url', 'url' ),
            'hero'  => array( 'hero_url', 'large_url', 'card_url', 'thumb_url', 'url' ),
            'large' => array( 'large_url', 'card_url', 'hero_url', 'thumb_url', 'url' ),
        );

        $fields = isset( $field_priority[ $profile ] ) ? $field_priority[ $profile ] : $field_priority['card'];
        foreach ( $media_items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }

            $type = isset( $item['type'] ) ? $item['type'] : '';
            if ( 'video' === $type ) {
                continue;
            }

            foreach ( $fields as $field ) {
                if ( ! empty( $item[ $field ] ) ) {
                    return $item[ $field ];
                }
            }
        }

        return '';
    }

    private static function get_story_image_url( $story, $stop = null, $tour = null ) {
        $upload_service = self::get_upload_service();
        // Signatures are only added for a REST request; the card is loaded by
        // a background image, which cannot authenticate in any other way.
        $request = class_exists( 'WP_REST_Request' ) ? new WP_REST_Request() : null;
        $media = ! empty( $story->media ) ? json_decode( $story->media, true ) : array();
        if ( $upload_service ) {
            $media = $upload_service->enrich_media_items_for_response( $media, $request, (int) $story->tour_id );
        }

        $preferred_story_media = self::get_preferred_media_url( $media, 'card' );
        if ( '' !== $preferred_story_media ) {
            return $preferred_story_media;
        }

        if ( ! empty( $story->photo_url ) ) {
            if ( $upload_service ) {
                $story_media = $upload_service->normalize_image_url_list_for_response( $story->photo_url, $request, (int) $story->tour_id );
                $preferred_story_photo = self::get_preferred_media_url( $story_media, 'card' );
                if ( '' !== $preferred_story_photo ) {
                    return $preferred_story_photo;
                }
            }

            return $story->photo_url;
        }

        if ( $stop && ! empty( $stop->image_url ) ) {
            if ( $upload_service ) {
                $stop_media = $upload_service->normalize_image_url_list_for_response( $stop->image_url, $request, (int) $story->tour_id );
                $preferred_stop_media = self::get_preferred_media_url( $stop_media, 'card' );
                if ( '' !== $preferred_stop_media ) {
                    return $preferred_stop_media;
                }
            }

            return self::get_first_image_from_csv( $stop->image_url );
        }

        if ( $tour && ! empty( $tour->loading_bg_url ) ) {
            if ( $upload_service ) {
                $tour_media = $upload_service->normalize_image_url_list_for_response( $tour->loading_bg_url, $request, (int) $tour->id );
                $preferred_tour_media = self::get_preferred_media_url( $tour_media, 'card' );
                if ( '' !== $preferred_tour_media ) {
                    return $preferred_tour_media;
                }
            }

            return self::get_first_image_from_csv( $tour->loading_bg_url );
        }

        return '';
    }

    private static function icon( $name ) {
        $paths = array(
            'comment' => '<path d="M21 12a8 8 0 0 1-8 8H4l2-3a8 8 0 1 1 15-5z"/>',
            'clock'   => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'pin'     => '<path d="M12 21s-7-6-7-11a7 7 0 0 1 14 0c0 5-7 11-7 11z"/><circle cx="12" cy="10" r="2"/>',
        );
        return '<svg class="ct-card-icon" viewBox="0 0 24 24" width="1.2em" height="1.2em" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[ $name ] . '</svg>';
    }

    private static function get_activity_card_html( $story_id, $atts = array() ) {
        global $wpdb;

        $story = $wpdb->get_row( $wpdb->prepare( "SELECT *, UNIX_TIMESTAMP(created_at) AS created_ts FROM {$wpdb->prefix}ct_stories WHERE id = %d", absint( $story_id ) ) );
        if ( ! $story ) {
            return '';
        }
        if ( ! Community_Tour_Story_Access_Service::can_current_user_view_story( $story ) ) {
            return '';
        }

        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, loading_bg_url FROM {$wpdb->prefix}ct_tours WHERE id = %d", $story->tour_id ) );
        $stop = null;
        if ( ! empty( $story->stop_id ) ) {
            $stop = $wpdb->get_row( $wpdb->prepare( "SELECT id, title, location_name, image_url, sort_order FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $story->stop_id ) );
        }

        $story_url = self::get_story_url( $story );
        $title     = $stop ? $stop->title : ( $tour ? $tour->name : __( 'Tour Story', 'community-tour' ) );
        /* translators: 1: number of a stop, 2: name of a stop */
        $location  = $stop ? ( ! empty( $stop->sort_order ) ? sprintf( __( 'Stop %1$s: %2$s', 'community-tour' ), $stop->sort_order, $stop->title ) : $stop->title ) : __( 'Custom Map Location', 'community-tour' );
        if ( ! empty( $stop->location_name ) ) {
            $location .= ' - ' . $stop->location_name;
        }

        $date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $story->created_ts );
        $thumb = self::get_story_image_url( $story, $stop, $tour );
        $excerpt = wp_trim_words( wp_strip_all_tags( $story->content ), 25, '...' );
        $photo_count = ! empty( $atts['photo_count'] ) ? absint( $atts['photo_count'] ) : 0;
        $batch_count = ! empty( $atts['batch_count'] ) ? absint( $atts['batch_count'] ) : 0;

        if ( '' === $excerpt ) {
            if ( $photo_count > 0 ) {
                /* translators: %d: number of photos */
                $excerpt = sprintf( _n( '%d photo was added to this tour.', '%d photos were added to this tour.', $photo_count, 'community-tour' ), $photo_count );
            } else {
                $excerpt = __( 'A new community story was added to this tour.', 'community-tour' );
            }
        }

        $badge = $batch_count > 1 ? __( 'Photo Update', 'community-tour' ) : __( 'Community Story', 'community-tour' );

        $html  = '<div class="ct-bp-card">';
        $html .= '<a href="' . esc_url( $story_url ) . '" class="ct-card-thumb" aria-label="' . esc_attr( $title ) . '">';
        if ( $thumb ) {
            $html .= '<div class="ct-card-bg" style="background-image: url(\'' . esc_url( $thumb ) . '\');"></div>';
        } else {
            $html .= '<div class="ct-card-placeholder">' . self::icon( 'comment' ) . '</div>';
        }
        $html .= '</a>';
        $html .= '<div class="ct-card-content">';
        $html .= '<span class="ct-badge">' . esc_html( $badge ) . '</span>';
        $html .= '<h4 class="ct-card-title"><a href="' . esc_url( $story_url ) . '">' . esc_html( $title ) . '</a></h4>';
        $html .= '<div class="ct-card-meta">';
        $html .= '<div>' . self::icon( 'clock' ) . ' ' . esc_html( $date ) . '</div>';
        $html .= '<div>' . self::icon( 'pin' ) . ' ' . esc_html( $location ) . '</div>';
        $html .= '</div>';
        $html .= '<div class="ct-excerpt">' . esc_html( $excerpt ) . '</div>';
        $html .= '</div>';
        $html .= '</div>';

        return $html;
    }

    public function render_activity_card( $content ) {
        if ( false === strpos( $content, '[community-tour-story' ) ) {
            return $content;
        }

        $this->register_styles();
        wp_enqueue_style( 'community-tour-bp' );

        if ( ! preg_match( '/\[community-tour-story\s+([^\]]+)\]/', $content, $matches ) ) {
            return $content;
        }

        $atts = shortcode_parse_atts( $matches[1] );
        if ( empty( $atts['id'] ) ) {
            return $content;
        }

        $html = self::get_activity_card_html( absint( $atts['id'] ), $atts );
        // Fail closed: leaving the raw shortcode in place exposes its story
        // identifier and may be rendered later outside this access check.
        return $html ? $html : '';
    }
}
