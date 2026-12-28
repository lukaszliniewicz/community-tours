<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-access-policy-service.php';
require_once __DIR__ . '/class-mention-service.php';
require_once __DIR__ . '/class-rate-limit-service.php';
require_once __DIR__ . '/class-story-access-service.php';
require_once __DIR__ . '/class-story-service.php';
require_once __DIR__ . '/class-tour-service.php';
require_once __DIR__ . '/class-upload-service.php';

/**
 * One traveller's stories and photos on a page of their own, /?ct_journey=<tour>-<key>, for people
 * who need not see the rest of the tour. The key is the one of "Share my stories": it ends when the
 * traveller stops sharing or may no longer see the tour.
 */
class Community_Tour_Journey_Service {
    private const MAX_STORIES = 200;

    /** @return array|WP_Error What the page shows, by the name in its address. */
    public static function find( $name ) {
        $limited = community_tour_rate_limit_identity( 'journey_read_site', 'site:' . home_url( '/' ), 600, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $service = new Community_Tour_Tour_Service();
        $gone = new WP_Error( 'journey_not_found', __( 'There is nothing at this address. The person who sent it may have stopped sharing.', 'community-tour' ), array( 'status' => 404 ) );
        $tour = preg_match( '/^(\d{1,9})-([A-Za-z0-9]{12,64})$/', $name, $match ) ? $service->get_tour_without_route( (int) $match[1] ) : null;
        if ( ! $tour ) {
            return $gone;
        }
        $people = get_users( array( 'meta_key' => 'ct_share_token_' . (int) $tour['id'], 'meta_value' => $match[2], 'number' => 1 ) );
        if ( ! $people || ! Community_Tour_Access_Policy_Service::resolve_user_access( $tour, $people[0]->ID )['can_view'] ) {
            return $gone;
        }

        $sees_tour = Community_Tour_Access_Policy_Service::resolve_current_user_access( $tour )['can_view'];
        if ( ! $sees_tour && isset( $tour['token_links_enabled'] ) && ! (int) $tour['token_links_enabled'] ) {
            return new WP_Error( 'journey_closed', __( 'Only people who can see the tour can open this page. Please log in first.', 'community-tour' ), array( 'status' => 403 ) );
        }

        return self::describe( $tour, $people[0], $service->get_tour_itinerary( (int) $tour['id'] ), $sees_tour );
    }

    private static function describe( $tour, $person, $itinerary, $sees_tour ) {
        global $wpdb;
        $tour_id = (int) $tour['id'];
        $stops = array();
        foreach ( is_wp_error( $itinerary ) ? array() : $itinerary as $index => $day ) {
            foreach ( $day['stops'] as $position => $stop ) {
                $stops[ (int) $stop['id'] ] = array( 'title' => $stop['title'], 'day' => $day, 'place_in_tour' => $index * 1000 + $position );
            }
        }

        // Replies belong to somebody else's story, and stories for participants stay among them.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, tour_id, stop_id, user_id, content, photo_url, media, created_at FROM {$wpdb->prefix}ct_stories
                WHERE tour_id = %d AND user_id = %d AND parent_id = 0 AND COALESCE( visibility, 'tour' ) <> 'participants_only'
                ORDER BY created_at, id LIMIT %d",
                $tour_id,
                $person->ID,
                self::MAX_STORIES
            ),
            ARRAY_A
        );
        $upload_service = new Community_Tour_Upload_Service();
        $story_service = new Community_Tour_Story_Service();
        // Signs the addresses of the photos: whoever may open this page may see them.
        $request = new WP_REST_Request();
        $stories = array();
        foreach ( $rows as $row ) {
            $stop = $stops[ (int) $row['stop_id'] ] ?? null;
            $media = json_decode( (string) $row['media'], true );
            $media = $upload_service->enrich_media_items_for_response( is_array( $media ) ? $media : array(), $request, $tour_id );
            if ( ! $media && $row['photo_url'] ) {
                foreach ( explode( ',', $upload_service->get_preferred_image_url_list_for_response( $row['photo_url'], 'large', $request, $tour_id ) ) as $url ) {
                    $media[] = array( 'type' => 'image', 'url' => trim( $url ), 'large_url' => trim( $url ) );
                }
            }
            $day = $stop && preg_match( '/^[1-9]\d{3}-\d{2}-\d{2}$/', (string) $stop['day']['actual_date'] ) ? $stop['day']['actual_date'] : substr( $row['created_at'], 0, 10 );
            $stories[] = array(
                'sort'     => array( $day, $stop['place_in_tour'] ?? PHP_INT_MAX, $row['created_at'], (int) $row['id'] ),
                'id'       => (int) $row['id'],
                'date'     => $day,
                'place'    => (string) ( $stop['title'] ?? '' ),
                'content'  => $row['content'],
                'mentions' => array_map( static fn( $entry ) => array( 'username' => $entry['name'] ?? '', 'name' => $entry['name'] ?? '' ), $story_service->get_story_mentions( $row['content'], $media ) ),
                'media'    => array_map( static fn( $item ) => array_intersect_key( $item, array_flip( array( 'type', 'url', 'large_url', 'thumb_url', 'caption', 'annotations' ) ) ), $media ),
            );
        }
        usort( $stories, static fn( $a, $b ) => $a['sort'] <=> $b['sort'] );

        $places = '1' === get_user_meta( $person->ID, 'ct_share_places_' . $tour_id, true )
            ? $wpdb->get_results( $wpdb->prepare( "SELECT id, title, lat, lng FROM {$wpdb->prefix}ct_tour_bookmarks WHERE tour_id = %d AND user_id = %d AND COALESCE( stop_id, 0 ) = 0 ORDER BY created_at, id LIMIT 200", $tour_id, $person->ID ), ARRAY_A )
            : array();

        return array(
            'name'     => Community_Tour_Mention_Service::get_public_name( $person ),
            'avatar'   => Community_Tour_Mention_Service::get_avatar( $person->ID ),
            'tourName' => $tour['name'],
            'tourUrl'  => $sees_tour ? $tour['url'] : '',
            'stories'  => array_map( static fn( $story ) => array_diff_key( $story, array( 'sort' => 1 ) ), $stories ),
            'places'   => $places,
        );
    }
}
