<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path( __FILE__ ) . 'class-mention-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-story-access-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-upload-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-photo-removal-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-story-report-service.php';

class Community_Tour_Story_Service {
    private const MAX_STORIES_PER_PAGE = 50;
    private const MAX_REPLIES_PER_PAGE = 500;
    private const MAX_STORY_CONTENT_BYTES = 50000;
    private const MAX_STORY_MEDIA_BYTES = 60 * 1024;

    private $mention_service = null;
    private $upload_service = null;

    private function get_mention_service() {
        if ( ! $this->mention_service ) {
            $this->mention_service = new Community_Tour_Mention_Service();
        }
        return $this->mention_service;
    }

    private function get_upload_service() {
        if ( ! $this->upload_service ) {
            $this->upload_service = new Community_Tour_Upload_Service();
        }
        return $this->upload_service;
    }

    private function normalize_mention_token( $token ) {
        return $this->get_mention_service()->normalize_mention_token( $token );
    }

    private function resolve_mention_user( $token ) {
        return $this->get_mention_service()->resolve_mention_user( $token );
    }

    private function build_mentions_map( $content, $media ) {
        return $this->get_mention_service()->build_mentions_map( $content, $media );
    }

    public function get_story_mentions( $content, $media ) {
        return $this->build_mentions_map( $content, $media );
    }

    private function extract_mentions( $content, $media ) {
        return array_slice( (array) $this->get_mention_service()->extract_mentions( $content, $media ), 0, 20 );
    }

    private function get_full_text( $content, $media ) {
        return $this->get_mention_service()->get_full_text( $content, $media );
    }

    private function notify_mentioned_users( $usernames, $tour_id, $stop_id, $story_id, $full_text = '', $actor_id = null ) {
        if ( empty($usernames) || ! class_exists( 'Community_Tour_Notification_Service' ) ) return;
        $notification_service = new Community_Tour_Notification_Service();
        $notification_service->send_mention_notifications( $usernames, $tour_id, $stop_id, $story_id, $full_text, $actor_id );
    }

    private function get_story_page_args( $request ) {
        $page = is_object( $request ) && method_exists( $request, 'get_param' )
            ? absint( $request->get_param( 'page' ) )
            : 1;
        $per_page = is_object( $request ) && method_exists( $request, 'get_param' )
            ? absint( $request->get_param( 'per_page' ) )
            : self::MAX_STORIES_PER_PAGE;

        $page = max( 1, $page );
        $per_page = max( 1, min( self::MAX_STORIES_PER_PAGE, $per_page ?: self::MAX_STORIES_PER_PAGE ) );
        return array(
            'page'     => $page,
            'per_page' => $per_page,
            'offset'   => ( $page - 1 ) * $per_page,
        );
    }

    private function prepare_story_results( $results, $request, $access ) {
        global $wpdb;
        if ( empty( $results ) ) {
            return array();
        }

        $prime_media = array();
        foreach ( $results as &$result_row ) {
            if ( strlen( (string) ( $result_row['content'] ?? '' ) ) > self::MAX_STORY_CONTENT_BYTES ) {
                $result_row['content'] = mb_strcut( (string) $result_row['content'], 0, self::MAX_STORY_CONTENT_BYTES, 'UTF-8' );
                $result_row['content_truncated'] = true;
            }
            if ( strlen( (string) ( $result_row['media'] ?? '' ) ) > self::MAX_STORY_MEDIA_BYTES ) {
                $result_row['media'] = '';
                $result_row['media_truncated'] = true;
            }
            $decoded_media = ! empty( $result_row['media'] ) ? json_decode( $result_row['media'], true ) : array();
            $result_row['media'] = is_array( $decoded_media ) ? array_slice( $decoded_media, 0, 20 ) : array();
            $prime_media = array_merge( $prime_media, $result_row['media'] );
            if ( ! empty( $result_row['photo_url'] ) ) {
                $prime_media[] = (string) $result_row['photo_url'];
            }
        }
        unset( $result_row );
        $this->get_upload_service()->prime_media_rows_for_response( $prime_media );

        $story_ids = array_values( array_unique( array_filter( array_map( 'absint', array_column( $results, 'id' ) ) ) ) );
        $user_ids = array_values( array_unique( array_filter( array_map( 'absint', array_column( $results, 'user_id' ) ) ) ) );
        if ( function_exists( 'cache_users' ) && ! empty( $user_ids ) ) {
            cache_users( $user_ids );
        }

        $likes_by_story = array();
        $liked_by_current_user = array();
        if ( ! empty( $story_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $story_ids ), '%d' ) );
            $like_rows = $wpdb->get_results(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are in the interpolated list
                    "SELECT story_id, COUNT(id) AS likes_count FROM {$wpdb->prefix}ct_story_likes WHERE story_id IN ({$placeholders}) GROUP BY story_id",
                    $story_ids
                ),
                ARRAY_A
            );
            foreach ( (array) $like_rows as $like_row ) {
                $likes_by_story[ (int) $like_row['story_id'] ] = (int) $like_row['likes_count'];
            }

            $current_user_id = get_current_user_id();
            if ( $current_user_id > 0 ) {
                $user_like_rows = $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT story_id FROM {$wpdb->prefix}ct_story_likes WHERE user_id = %d AND story_id IN ({$placeholders})",
                        array_merge( array( $current_user_id ), $story_ids )
                    )
                );
                $liked_by_current_user = array_fill_keys( array_map( 'absint', (array) $user_like_rows ), true );
            }
        }

        foreach ( $results as &$row ) {
            foreach ( array( 'id', 'tour_id', 'stop_id', 'parent_id', 'user_id' ) as $id_field ) {
                $row[ $id_field ] = (int) $row[ $id_field ];
            }
            $user_info = get_userdata( $row['user_id'] );
            $row['author_name'] = Community_Tour_Mention_Service::get_public_name( $user_info );

            $avatar = get_avatar_url( $row['user_id'] );
            if ( function_exists( 'bp_core_fetch_avatar' ) ) {
                $bp_avatar = bp_core_fetch_avatar( array( 'item_id' => $row['user_id'], 'type' => 'thumb', 'html' => false ) );
                if ( $bp_avatar ) {
                    $avatar = $bp_avatar;
                }
            }
            $row['author_avatar'] = $avatar;
            $row['media'] = $this->get_upload_service()->enrich_media_items_for_response( $row['media'], $request, (int) $row['tour_id'] );
            if ( ! empty( $row['photo_url'] ) ) {
                $row['photo_url'] = $this->get_upload_service()->get_preferred_image_url_list_for_response( $row['photo_url'], 'large', $request, (int) $row['tour_id'] );
            }
            $row['visibility'] = Community_Tour_Story_Access_Service::normalize_story_visibility( $row['visibility'] ?? 'tour' );
            $row['mentions'] = $this->get_story_mentions( $row['content'], $row['media'] );
            $story_id = $row['id'];
            $row['likes_count'] = $likes_by_story[ $story_id ] ?? 0;
            $row['user_has_liked'] = ! empty( $liked_by_current_user[ $story_id ] );
        }
        unset( $row );

        return Community_Tour_Story_Report_Service::add_to_stories( $results, ! empty( $access['can_edit'] ) );
    }

    /**
     * One page of root stories, newest first, each with all of its replies.
     *
     * A reply is shown exactly where its root is, so visibility is decided on
     * the root in SQL and paging counts roots only.
     *
     * @param string               $column  `tour_id`, `stop_id` or `id`.
     * @param int                  $value
     * @param WP_REST_Request|null $request
     * @param array                $access
     * @param bool                 $only_reported Conversations in which a story or a reply was reported.
     * @return array{stories: array, has_more: bool}
     */
    private function get_story_page( $column, $value, $request, $access, $only_reported = false ) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'ct_stories';
        $pagination = $this->get_story_page_args( $request );
        $visibility_sql = Community_Tour_Story_Access_Service::can_mark_participants_only( $access )
            ? ''
            : "AND COALESCE(visibility, 'tour') != 'participants_only'";
        $reported_sql = $only_reported
            ? "AND id IN (
                SELECT CASE WHEN story.parent_id > 0 THEN story.parent_id ELSE story.id END
                FROM {$wpdb->prefix}ct_story_reports report INNER JOIN {$table_name} story ON story.id = report.story_id
            )"
            : '';
        $roots = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table_name}
                WHERE {$column} = %d AND parent_id = 0 {$visibility_sql} {$reported_sql}
                ORDER BY created_at DESC, id DESC
                LIMIT %d OFFSET %d",
                $value,
                $pagination['per_page'] + 1,
                $pagination['offset']
            ),
            ARRAY_A
        );
        $has_more = count( $roots ) > $pagination['per_page'];
        $roots = array_slice( $roots, 0, $pagination['per_page'] );

        $replies = array();
        if ( ! empty( $roots ) ) {
            $root_ids = array_map( 'absint', array_column( $roots, 'id' ) );
            $placeholders = implode( ',', array_fill( 0, count( $root_ids ), '%d' ) );
            $replies = (array) $wpdb->get_results(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the arguments are passed as an array of matching length
                $wpdb->prepare(
                    "SELECT * FROM {$table_name}
                    WHERE parent_id IN ({$placeholders}) AND tour_id = %d
                    ORDER BY created_at DESC, id DESC
                    LIMIT %d",
                    array_merge( $root_ids, array( (int) $roots[0]['tour_id'], self::MAX_REPLIES_PER_PAGE ) )
                ),
                ARRAY_A
            );
        }

        return array(
            'stories'  => $this->prepare_story_results( array_merge( $roots, $replies ), $request, $access ),
            'has_more' => $has_more,
        );
    }

    public function get_tour_stories( $tour_id, $request = null, $access = array(), $only_reported = false ) {
        return $this->get_story_page( 'tour_id', $tour_id, $request, $access, $only_reported );
    }

    public function get_stop_stories( $stop_id, $request = null, $access = array() ) {
        return $this->get_story_page( 'stop_id', $stop_id, $request, $access );
    }

    /**
     * The conversation a story or reply belongs to: its root and all replies.
     */
    public function get_story_thread( $story, $request = null, $access = array() ) {
        $root_id = (int) $story['parent_id'] > 0 ? (int) $story['parent_id'] : (int) $story['id'];
        return $this->get_story_page( 'id', $root_id, $request, $access );
    }

    public function create_tour_story( $tour_id, $data, $user_id, $skip_bp = false, $skip_notifications = false ) {
        return $this->insert_story( $tour_id, 0, $data, $user_id, $skip_bp, $skip_notifications );
    }

    public function create_stop_story( $stop_id, $data, $user_id, $skip_bp = false, $skip_notifications = false ) {
        global $wpdb;
        $tour_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tour_id FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $stop_id ) );
        return $this->insert_story( $tour_id, $stop_id, $data, $user_id, $skip_bp, $skip_notifications );
    }

    /**
     * @return int|WP_Error Story ID, or an error when the row was not stored.
     */
    private function insert_story( $tour_id, $stop_id, $data, $user_id, $skip_bp, $skip_notifications ) {
        global $wpdb;
        $parent_id = (int) ( $data['parent_id'] ?? 0 );
        if ( $parent_id > 0 ) {
            $stop_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT stop_id FROM {$wpdb->prefix}ct_stories WHERE id = %d", $parent_id ) );
        }

        $inserted = $wpdb->insert(
            $wpdb->prefix . 'ct_stories',
            array(
                'tour_id'    => $tour_id,
                'stop_id'    => $stop_id,
                'parent_id'  => $parent_id,
                'user_id'    => $user_id,
                'content'    => $data['content'],
                'photo_url'  => $data['photo_url'],
                'media'      => $data['media'],
                'visibility' => Community_Tour_Story_Access_Service::normalize_story_visibility( $data['visibility'] ?? 'tour' ),
                'lat'        => $data['lat'] ?? null,
                'lng'        => $data['lng'] ?? null,
                'rating'     => $data['rating'] ?? 0,
            ),
            array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%f', '%f', '%d' )
        );
        if ( ! $inserted ) {
            return new WP_Error( 'story_not_saved', __( 'Your story could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }
        $story_id = (int) $wpdb->insert_id;

        if ( ! $skip_notifications ) {
            $mentions = $this->extract_mentions( $data['content'], $data['media'] );
            $full_text = $this->get_full_text( $data['content'], $data['media'] );
            $this->notify_mentioned_users( $mentions, $tour_id, $stop_id, $story_id, $full_text, $user_id );

            if ( class_exists( 'Community_Tour_Notification_Service' ) ) {
                $notification_service = new Community_Tour_Notification_Service();
                if ( 0 === $parent_id ) {
                    $notification_service->send_new_story_notifications( $story_id, $user_id );
                } else {
                    $notification_service->send_reply_notification( $story_id, $user_id );
                }
            }
        }

        if ( ! $skip_bp && class_exists( 'Community_Tour_BuddyPress' ) ) {
            Community_Tour_BuddyPress::post_story_activity( $story_id, $user_id );
        }

        return $story_id;
    }

    /**
     * Tell each person mentioned anywhere in a batch once, about the first
     * story in it that mentions them and that they may read.
     *
     * @param int[] $story_ids
     * @param int   $tour_id
     * @param int   $actor_id
     */
    public function notify_batch_mentions( $story_ids, $tour_id, $actor_id ) {
        global $wpdb;
        $notified = array( (int) $actor_id => true );
        foreach ( $story_ids as $story_id ) {
            $story = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d", $story_id ) );
            if ( ! $story ) {
                continue;
            }
            $usernames = array();
            foreach ( $this->extract_mentions( $story->content, $story->media ) as $mention ) {
                $user = $this->resolve_mention_user( $mention );
                $mentioned_id = $user ? (int) $user->ID : 0;
                if (
                    $mentioned_id > 0
                    && ! isset( $notified[ $mentioned_id ] )
                    && Community_Tour_Story_Access_Service::can_user_view_story( $mentioned_id, $story_id )
                ) {
                    $notified[ $mentioned_id ] = true;
                    $usernames[] = $mention;
                }
            }
            $full_text = $this->get_full_text( $story->content, $story->media );
            $this->notify_mentioned_users( $usernames, $tour_id, (int) $story->stop_id, $story_id, $full_text, $actor_id );
        }
    }

    /**
     * @param string $known_media The photos the story had when the new ones were checked.
     * @return int|WP_Error How many of the photos that were taken out stay in the library.
     */
    public function update_story( $story_id, $data, $known_media, $removed_media_ids = array() ) {
        global $wpdb;
        $wpdb->query( 'START TRANSACTION' );
        $old_story = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d FOR UPDATE", $story_id ) );
        // Otherwise a photo that somebody has just deleted could come back into the story.
        if ( ! $old_story || ( isset( $data['media'] ) && $old_story->media !== $known_media ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'story_changed', __( 'Somebody else changed this story at the same moment, so nothing was saved. Please try again.', 'community-tour' ), array( 'status' => 409 ) );
        }
        $saved = false !== $wpdb->update( $wpdb->prefix . 'ct_stories', $data, array( 'id' => $story_id ) );
        if ( $saved && array_key_exists( 'stop_id', $data ) ) {
            $saved = false !== $wpdb->update(
                $wpdb->prefix . 'ct_stories',
                array( 'stop_id' => $data['stop_id'] ),
                array( 'parent_id' => $story_id )
            );
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of two fixed statements
        $wpdb->query( $saved ? 'COMMIT' : 'ROLLBACK' );
        if ( ! $saved ) {
            return new WP_Error( 'story_not_saved', __( 'Your changes could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }

        $old_mentions = $this->extract_mentions( $old_story->content, $old_story->media );
        $new_content = $data['content'] ?? $old_story->content;
        $new_media = $data['media'] ?? $old_story->media;
        $new_mentions = $this->extract_mentions( $new_content, $new_media );

        $old_mention_keys = array_map( array( $this, 'normalize_mention_token' ), $old_mentions );
        $new_users = array();
        foreach ( $new_mentions as $mention ) {
            if ( ! in_array( $this->normalize_mention_token( $mention ), $old_mention_keys, true ) ) {
                $new_users[] = $mention;
            }
        }
        if ( ! empty( $new_users ) ) {
            $full_text = $this->get_full_text( $new_content, $new_media );
            $this->notify_mentioned_users( $new_users, $old_story->tour_id, $data['stop_id'] ?? $old_story->stop_id, $story_id, $full_text );
        }

        if ( class_exists( 'Community_Tour_BuddyPress' ) ) {
            $visibility_changed = isset( $data['visibility'] )
                && Community_Tour_Story_Access_Service::normalize_story_visibility( $old_story->visibility ) !== $data['visibility'];
            Community_Tour_BuddyPress::sync_story_activity( $story_id, $visibility_changed );
        }

        return $removed_media_ids
            ? Community_Tour_Photo_Removal_Service::delete_after_edit( (array) $old_story, array_merge( (array) $old_story, $data ), $removed_media_ids )
            : 0;
    }
}
