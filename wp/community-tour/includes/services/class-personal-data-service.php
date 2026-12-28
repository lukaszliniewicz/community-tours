<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-storage.php';
require_once __DIR__ . '/class-chunked-upload-service.php';
require_once __DIR__ . '/class-tour-service.php';
require_once __DIR__ . '/class-photo-removal-service.php';

/**
 * Answers "Export Personal Data" and "Erase Personal Data" in the Tools menu of WordPress, and erases
 * a person whose account is deleted.
 *
 * Erasing removes a person's stories and photos. What others rely on stays without the name: a
 * story that somebody answered becomes an empty one, and a photo that a tour or somebody else's
 * story shows stays where it is.
 */
class Community_Tour_Personal_Data_Service {
    private const EXPORT_BATCH = 100;
    private const ERASE_BATCH = 20;

    /** Rows that go with the person, by the column that names them. An announcement can hold a phone number. */
    private const PRIVATE_ROWS = array(
        'ct_tour_bookmarks'          => 'user_id',
        'ct_story_batch_drafts'      => 'user_id',
        'ct_story_likes'             => 'user_id',
        'ct_story_reports'           => 'user_id',
        'ct_announcements'           => 'user_id',
        'ct_push_subscriptions'      => 'user_id',
        'ct_new_story_email_batches' => 'recipient_id',
    );

    public static function register() {
        add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add_exporters' ) );
        add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
        add_action( 'admin_init', array( self::class, 'suggest_policy_text' ) );
        add_action( 'delete_user_form', array( self::class, 'warn_before_deleting_accounts' ), 10, 2 );
        add_action( 'delete_user', array( self::class, 'erase_account' ), 3 );
    }

    public static function add_exporters( $exporters ) {
        $exporters['community-tour-stories'] = array(
            'exporter_friendly_name' => __( 'Tour stories', 'community-tour' ),
            'callback'               => array( self::class, 'export_stories' ),
        );
        $exporters['community-tour-photos'] = array(
            'exporter_friendly_name' => __( 'Tour photos and files', 'community-tour' ),
            'callback'               => array( self::class, 'export_media' ),
        );
        $exporters['community-tour-activity'] = array(
            'exporter_friendly_name' => __( 'Tour bookmarks, likes, reports, announcements and settings', 'community-tour' ),
            'callback'               => array( self::class, 'export_activity' ),
        );
        return $exporters;
    }

    public static function add_eraser( $erasers ) {
        $erasers['community-tour'] = array(
            'eraser_friendly_name' => __( 'Tours', 'community-tour' ),
            'callback'             => array( self::class, 'erase' ),
        );
        return $erasers;
    }

    public static function suggest_policy_text() {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }
        wp_add_privacy_policy_content(
            'Community Tours',
            wp_kses_post(
                '<p>' . __( 'When you take part in a tour, we keep the stories, photos and places you add, your likes and bookmarks, and drafts you have not posted yet. If you report a story, the organisers see what you wrote and your name, and we keep it until they have dealt with it. If you are an organiser, we keep your announcements with the tour and send them to everybody on it. Who can see a story depends on the settings of the tour and on what you choose when you post it.', 'community-tour' ) . '</p>'
                . '<p>' . __( 'If you switch on notifications, we keep the address your browser gives us for them, and the messages travel through the maker of your browser. The map loads its pictures from the map service, which sees your IP address.', 'community-tour' ) . '</p>'
                . '<p>' . __( 'If this website is open to AI assistants, somebody on a tour may connect one. It can then read what that person can read, including your stories on that tour, and the company that runs the assistant receives it.', 'community-tour' ) . '</p>'
                . '<p>' . __( 'When your account is deleted, your stories, photos and announcements on tours are deleted with it. A photo that a tour shows stays without your name, and a story that others answered stays empty, so that their answers keep their place.', 'community-tour' ) . '</p>'
                . '<p>' . __( 'A tour you save on your phone or computer is kept there until you remove it or log out.', 'community-tour' ) . '</p>'
            )
        );
    }

    public static function export_stories( $email, $page = 1 ) {
        global $wpdb;
        return self::export(
            $email,
            $page,
            "SELECT story.*, tour.name AS tour_name, stop.title AS stop_title
            FROM {$wpdb->prefix}ct_stories story
            LEFT JOIN {$wpdb->prefix}ct_tours tour ON tour.id = story.tour_id
            LEFT JOIN {$wpdb->prefix}ct_tour_stops stop ON stop.id = story.stop_id
            WHERE story.user_id = %d ORDER BY story.id",
            static function( $story ) {
                $files = array_map( array( self::class, 'describe_story_file' ), Community_Tour_Media_Storage::metadata_array( $story['media'] ) );
                return self::item( 'stories', __( 'Tour stories', 'community-tour' ), $story['id'], array(
                    __( 'Tour', 'community-tour' )               => $story['tour_name'],
                    __( 'Stop', 'community-tour' )               => $story['stop_title'],
                    __( 'Posted', 'community-tour' )             => $story['created_at'],
                    __( 'Text', 'community-tour' )               => $story['content'],
                    __( 'Rating', 'community-tour' )             => (int) $story['rating'] ?: '',
                    __( 'Place', 'community-tour' )              => self::place( $story ),
                    __( 'Only for participants', 'community-tour' ) => 'participants_only' === $story['visibility'] ? __( 'Yes', 'community-tour' ) : '',
                    __( 'Photos and videos', 'community-tour' )  => implode( '; ', array_filter( array_merge( explode( ',', (string) $story['photo_url'] ), $files ) ) ),
                ) );
            }
        );
    }

    public static function export_media( $email, $page = 1 ) {
        global $wpdb;
        return self::export(
            $email,
            $page,
            "SELECT media.*, tour.name AS tour_name
            FROM {$wpdb->prefix}ct_media media
            LEFT JOIN {$wpdb->prefix}ct_tours tour ON tour.id = media.tour_id
            WHERE media.user_id = %d ORDER BY media.id",
            static function( $row ) {
                $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] );
                return self::item( 'photos', __( 'Tour photos and files', 'community-tour' ), $row['id'], array(
                    __( 'Tour', 'community-tour' )    => $row['tour_name'],
                    __( 'File', 'community-tour' )    => $row['file_name'],
                    __( 'Sent', 'community-tour' )    => $row['created_at'],
                    __( 'Taken', 'community-tour' )   => self::time_taken( $metadata ),
                    __( 'Place', 'community-tour' )   => self::place( $metadata ),
                    __( 'Credit', 'community-tour' )  => $row['attribution'],
                    __( 'Address', 'community-tour' ) => $row['file_url'],
                ) );
            }
        );
    }

    private static function describe_story_file( $file ) {
        $drawings = empty( $file['annotations'] ) ? '' : __( 'drawings:', 'community-tour' ) . ' ' . esc_html( wp_json_encode( $file['annotations'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
        return implode( ', ', array_filter( array( $file['url'] ?? '', esc_html( $file['caption'] ?? '' ), self::time_taken( $file ), self::place( $file ), $drawings ) ) );
    }

    private static function time_taken( $file ) {
        $minutes = $file['capturedMinutes'] ?? null;
        return trim( ( $file['capturedDate'] ?? '' ) . ( is_numeric( $minutes ) ? sprintf( ' %02d:%02d', intdiv( (int) $minutes, 60 ), $minutes % 60 ) : '' ) );
    }

    /** Everything else is short enough for one page. */
    public static function export_activity( $email ) {
        global $wpdb;
        $user = get_user_by( 'email', $email );
        if ( ! $user ) {
            return array( 'data' => array(), 'done' => true );
        }
        $prefix = $wpdb->prefix;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the callers pass fixed text, prepared here
        $rows = static fn( $sql ) => (array) $wpdb->get_results( $wpdb->prepare( $sql, $user->ID ), ARRAY_A );
        $tour = __( 'Tour', 'community-tour' );
        $when = __( 'Date', 'community-tour' );
        $data = array();

        foreach ( $rows( "SELECT mark.*, tour.name AS tour_name, stop.title AS stop_title FROM {$prefix}ct_tour_bookmarks mark LEFT JOIN {$prefix}ct_tours tour ON tour.id = mark.tour_id LEFT JOIN {$prefix}ct_tour_stops stop ON stop.id = mark.stop_id WHERE mark.user_id = %d ORDER BY mark.id" ) as $mark ) {
            $data[] = self::item( 'bookmarks', __( 'Tour bookmarks', 'community-tour' ), $mark['id'], array(
                $tour                             => $mark['tour_name'],
                __( 'Stop', 'community-tour' )  => $mark['stop_title'],
                __( 'Name', 'community-tour' )  => $mark['title'],
                __( 'Place', 'community-tour' ) => self::place( $mark ),
                $when                             => $mark['created_at'],
            ) );
        }
        foreach ( $rows( "SELECT report.id, report.created_at, report.reason, tour.name AS tour_name FROM {$prefix}ct_story_reports report LEFT JOIN {$prefix}ct_tours tour ON tour.id = report.tour_id WHERE report.user_id = %d ORDER BY report.id" ) as $report ) {
            $data[] = self::item( 'reports', __( 'Tour stories you reported', 'community-tour' ), $report['id'], array(
                $tour                              => $report['tour_name'],
                __( 'Reason', 'community-tour' ) => esc_html( $report['reason'] ),
                $when                              => $report['created_at'],
            ) );
        }
        foreach ( $rows( "SELECT announcement.id, announcement.created_at, announcement.message, tour.name AS tour_name FROM {$prefix}ct_announcements announcement LEFT JOIN {$prefix}ct_tours tour ON tour.id = announcement.tour_id WHERE announcement.user_id = %d ORDER BY announcement.id" ) as $announcement ) {
            $data[] = self::item( 'announcements', __( 'Tour announcements you wrote', 'community-tour' ), $announcement['id'], array(
                $tour                            => $announcement['tour_name'],
                __( 'Text', 'community-tour' ) => esc_html( $announcement['message'] ),
                $when                            => $announcement['created_at'],
            ) );
        }
        foreach ( $rows( "SELECT liked.id, liked.created_at, tour.name AS tour_name, story.content FROM {$prefix}ct_story_likes liked INNER JOIN {$prefix}ct_stories story ON story.id = liked.story_id LEFT JOIN {$prefix}ct_tours tour ON tour.id = story.tour_id WHERE liked.user_id = %d ORDER BY liked.id" ) as $like ) {
            $data[] = self::item( 'likes', __( 'Tour stories you liked', 'community-tour' ), $like['id'], array(
                $tour                             => $like['tour_name'],
                __( 'Story', 'community-tour' ) => wp_trim_words( wp_strip_all_tags( $like['content'] ), 12 ),
                $when                             => $like['created_at'],
            ) );
        }
        foreach ( $rows( "SELECT draft.*, tour.name AS tour_name FROM {$prefix}ct_story_batch_drafts draft LEFT JOIN {$prefix}ct_tours tour ON tour.id = draft.tour_id WHERE draft.user_id = %d ORDER BY draft.id" ) as $draft ) {
            $data[] = self::item( 'drafts', __( 'Tour stories you have not posted', 'community-tour' ), $draft['id'], array(
                $tour                               => $draft['tour_name'],
                __( 'Name', 'community-tour' )    => $draft['title'],
                __( 'Content', 'community-tour' ) => esc_html( $draft['state'] ),
                $when                               => $draft['updated_at'],
            ) );
        }
        foreach ( $rows( "SELECT id, endpoint, created_at FROM {$prefix}ct_push_subscriptions WHERE user_id = %d ORDER BY id" ) as $device ) {
            $data[] = self::item( 'devices', __( 'Devices that get tour notifications', 'community-tour' ), $device['id'], array(
                __( 'Address for notifications', 'community-tour' ) => $device['endpoint'],
                $when                                                 => $device['created_at'],
            ) );
        }
        foreach ( $rows( "SELECT * FROM {$prefix}ct_user_notification_settings WHERE user_id = %d" ) as $settings ) {
            $yes_no = static fn( $value ) => $value ? __( 'Yes', 'community-tour' ) : __( 'No', 'community-tour' );
            $data[] = self::item( 'settings', __( 'Tour notifications', 'community-tour' ), $user->ID, array(
                __( 'New stories', 'community-tour' )       => $yes_no( $settings['notify_new_story'] ),
                __( 'Mentions', 'community-tour' )          => $yes_no( $settings['notify_mentions'] ),
                __( 'Likes and replies', 'community-tour' ) => $yes_no( $settings['notify_likes'] ),
                __( 'Announcements', 'community-tour' )     => $yes_no( $settings['notify_announcements'] ?? 1 ),
            ) );
        }
        foreach ( $rows( "SELECT id, file_name, caption, created_at FROM {$prefix}ct_docs_media WHERE user_id = %d ORDER BY id" ) as $file ) {
            $data[] = self::item( 'help', __( 'Files on the help pages of tours', 'community-tour' ), $file['id'], array(
                __( 'File', 'community-tour' )    => $file['file_name'],
                __( 'Caption', 'community-tour' ) => esc_html( (string) $file['caption'] ),
                $when                               => $file['created_at'],
            ) );
        }
        foreach ( $rows( "SELECT id, name, FIND_IN_SET( %d, REPLACE( allowed_editors, ' ', '' ) ) AS is_editor FROM {$prefix}ct_tours WHERE allowed_editors <> '' OR allowed_participants <> '' ORDER BY id" ) as $listed ) {
            $is_participant = $wpdb->get_var( $wpdb->prepare( "SELECT FIND_IN_SET( %d, REPLACE( allowed_participants, ' ', '' ) ) FROM {$prefix}ct_tours WHERE id = %d", $user->ID, $listed['id'] ) );
            if ( $listed['is_editor'] || $is_participant ) {
                $data[] = self::item( 'tours', __( 'Tours that list you', 'community-tour' ), $listed['id'], array(
                    $tour                          => $listed['name'],
                    __( 'As', 'community-tour' ) => $listed['is_editor'] ? __( 'Organiser', 'community-tour' ) : __( 'Participant', 'community-tour' ),
                ) );
            }
        }

        return array( 'data' => $data, 'done' => true );
    }

    /**
     * WordPress calls this again until it is done. Every call takes the next few rows that still
     * carry the person's name, so the number of the page does not matter, and a run that was cut
     * short can be started again.
     */
    public static function erase( $email ) {
        $user = get_user_by( 'email', $email );
        $nothing = array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );

        return $user ? self::erase_next( $user->ID ) : $nothing;
    }

    /**
     * Runs before BuddyPress (10), which deletes the posts of the account together with the comments of
     * others, and after the IARF Network (1 and 2), which can refuse the deletion.
     *
     * Nobody could find later what is left without an account, so the account stays when this fails, and
     * deleting it again goes on from there.
     *
     * @throws RuntimeException Where nobody shows it, in wp-admin, the message is a page of its own.
     */
    public static function erase_account( $user_id ) {
        global $wpdb;
        try {
            do {
                $step = self::erase_next( (int) $user_id );
                if ( is_wp_error( $step ) ) {
                    throw new Community_Tour_Tour_Write_Exception( $step );
                }
            } while ( ! $step['done'] );
            self::write( "DELETE FROM {$wpdb->prefix}ct_user_notification_settings WHERE user_id = %d", $user_id );
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            $message = __( 'The stories and photos of this member on tours could not be deleted, so the account was not deleted. Please try again.', 'community-tour' );
            if ( is_admin() && ! wp_doing_ajax() ) {
                wp_die( esc_html( $message ), '', array( 'response' => 500, 'back_link' => true ) );
            }
            throw new RuntimeException( $message, 0, $exception );
        }
    }

    /** @return array|WP_Error The answer of one step, in the form WordPress expects from an eraser. */
    private static function erase_next( $user_id ) {
        $result = array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => false );
        try {
            // First, so that a photo that only a draft of this person used does not count as used.
            $has_removed = self::delete_private_rows( $user_id ) > 0;
            $step = self::erase_stories( $user_id ) ?? self::erase_media( $user_id ) ?? self::erase_traces( $user_id );
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            $step = $exception->error;
        }
        if ( is_wp_error( $step ) ) {
            return $step;
        }
        $step['items_removed'] = $has_removed || ! empty( $step['items_removed'] );

        return $step + $result;
    }

    /** What only its owner could see. */
    private static function delete_private_rows( $user_id ) {
        global $wpdb;
        $uploads = ( new Community_Tour_Protected_Local_Media_Storage() )->get_root() . '/' . Community_Tour_Chunked_Upload_Service::DIRECTORY;
        $removed = ( new Community_Tour_Upload_Reservation_Service() )->delete_uploads_of_person( $user_id, $uploads );
        foreach ( self::PRIVATE_ROWS as $table => $column ) {
            $removed += self::write( "DELETE FROM {$wpdb->prefix}{$table} WHERE {$column} = %d", $user_id );
        }
        return $removed;
    }

    /** @return array|WP_Error|null Null when no story is left. */
    private static function erase_stories( $user_id ) {
        global $wpdb;
        // Replies first, so that a story counts as answered only when somebody else has answered it.
        $stories = self::read( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE user_id = %d ORDER BY parent_id > 0 DESC, id DESC LIMIT %d", $user_id, self::ERASE_BATCH );
        if ( ! $stories ) {
            return null;
        }

        $announced = array();
        foreach ( $stories as $story ) {
            ( new Community_Tour_Notification_Service() )->delete_story_notifications( $story['id'] );
            if ( Community_Tour_BuddyPress::erase_story_activity( $story['id'], $user_id ) ) {
                $announced[] = $story['id'];
            }
        }
        $left = self::count_photos_of_others( $stories, $user_id );
        $emptied = Community_Tour_Tour_Write_Service::transaction(
            static fn() => count( array_filter( array_map( static fn( $story ) => self::erase_story( $story, in_array( $story['id'], $announced, true ) ), $stories ) ) )
        );
        if ( is_wp_error( $emptied ) ) {
            return $emptied;
        }
        $announced = count( $announced );

        return array(
            'items_removed'  => true,
            'items_retained' => $announced + $left > 0,
            'messages'       => array_values( array_filter( array(
                /* translators: %d: number of stories */
                $emptied ? sprintf( _n( '%d story was emptied and lost its name, but keeps its place because others answered it.', '%d stories were emptied and lost their name, but keep their place because others answered them.', $emptied, 'community-tour' ), $emptied ) : '',
                /* translators: %d: number of posts */
                $announced ? sprintf( _n( '%d post about a story stays in the activity stream without the name, because others commented on it.', '%d posts about stories stay in the activity stream without the name, because others commented on them.', $announced, 'community-tour' ), $announced ) : '',
                /* translators: %d: number of photos and files */
                $left ? sprintf( _n( '%d photo in these stories was sent by somebody else and stays in the photo library of the tour.', '%d photos in these stories were sent by somebody else and stay in the photo library of the tour.', $left, 'community-tour' ), $left ) : '',
            ) ) ),
        );
    }

    /**
     * A post in the activity stream needs its story, or it would stay there when the tour is closed or deleted.
     *
     * @return bool Whether the story stays, empty, for the sake of its replies.
     */
    private static function erase_story( $story, $has_answered_post ) {
        global $wpdb;
        $id = (int) $story['id'];
        $table = $wpdb->prefix . 'ct_stories';
        $is_answered = $has_answered_post || array() !== self::read( "SELECT id FROM {$table} WHERE parent_id = %d LIMIT 1", $id );
        if ( $is_answered ) {
            self::write( "UPDATE {$table} SET user_id = 0, content = %s, photo_url = '', media = '[]', lat = NULL, lng = NULL, rating = 0 WHERE id = %d", __( 'This story was deleted.', 'community-tour' ), $id );
        } else {
            self::write( "DELETE FROM {$table} WHERE id = %d", $id );
        }
        self::write( "DELETE FROM {$wpdb->prefix}ct_story_likes WHERE story_id = %d", $id );
        self::write( "DELETE FROM {$wpdb->prefix}ct_story_reports WHERE story_id = %d", $id );
        self::write( "DELETE FROM {$wpdb->prefix}ct_story_notification_jobs WHERE story_id = %d", $id );

        return $is_answered;
    }

    /**
     * An organiser can send photos in somebody else's name, and anybody can pick a photo that is already
     * in the tour. Nothing tells the two apart later, so whoever sent a photo keeps it.
     */
    private static function count_photos_of_others( $stories, $user_id ) {
        $photos = array_replace( ...array_map( array( Community_Tour_Photo_Removal_Service::class, 'photos_of_story' ), $stories ) );

        return count( array_filter( $photos, static fn( $row ) => (int) $row['user_id'] !== (int) $user_id ) );
    }

    /** @return array|WP_Error|null Null when no photo is left. */
    private static function erase_media( $user_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'ct_media';
        $media = self::read( "SELECT * FROM {$table} WHERE user_id = %d ORDER BY id LIMIT %d", $user_id, self::ERASE_BATCH );
        if ( ! $media ) {
            return null;
        }

        $done = Community_Tour_Tour_Write_Service::transaction(
            static function() use ( $media, $table ) {
                $in_use = Community_Tour_Media_Usage_Service::find_in_use( $media );
                $stuck = 0;
                foreach ( $media as $row ) {
                    $deleted = isset( $in_use[ (int) $row['id'] ] ) ? false : Community_Tour_Media_Storage::delete_row_files( $row );
                    if ( is_wp_error( $deleted ) ) {
                        $stuck++;
                        // The address of a private file says nothing about its place on the disk.
                        $place = Community_Tour_Media_Storage::metadata_array( $row['metadata'] )['storage']['key'] ?? $row['file_name'];
                        error_log( sprintf( 'Community Tour: the file %1$s (%2$s) of an erased person could not be deleted. %3$s', $row['file_url'], $place, $deleted->get_error_message() ) );
                    }
                    // The row of a file that is still there stays, or nobody would find the file again.
                    self::write( true === $deleted ? "DELETE FROM {$table} WHERE id = %d" : "UPDATE {$table} SET user_id = 0 WHERE id = %d", $row['id'] );
                }
                return array( count( $in_use ), $stuck );
            }
        );
        if ( is_wp_error( $done ) ) {
            return $done;
        }

        list( $shown, $stuck ) = $done;
        return array(
            'items_removed'  => count( $media ) > $shown + $stuck,
            'items_retained' => $shown + $stuck > 0,
            'messages'       => array_values( array_filter( array(
                /* translators: %d: number of photos and files */
                $shown ? sprintf( _n( '%d photo or file stays without the name, because a tour, a help page or somebody else\'s story shows it.', '%d photos and files stay without the name, because a tour, a help page or somebody else\'s story shows them.', $shown, 'community-tour' ), $shown ) : '',
                /* translators: %d: number of photos and files */
                $stuck ? sprintf( _n( '%d file could not be deleted from the server and has to be removed by hand. Its name is in the error log.', '%d files could not be deleted from the server and have to be removed by hand. Their names are in the error log.', $stuck, 'community-tour' ), $stuck ) : '',
            ) ) ),
        );
    }

    /** The last step: what is left of the person in places that others use as well. */
    private static function erase_traces( $user_id ) {
        global $wpdb;
        ( new Community_Tour_Notification_Service() )->delete_notifications_of_person( $user_id );
        $removed = self::write( "UPDATE {$wpdb->prefix}ct_docs SET updated_by = 0 WHERE updated_by = %d", $user_id );
        $removed += self::write( "UPDATE {$wpdb->prefix}ct_docs_media SET user_id = 0 WHERE user_id = %d", $user_id );
        foreach ( array_keys( (array) get_user_meta( $user_id ) ) as $key ) {
            if ( preg_match( '/^ct_(?:share_token|share_places|calendar_token)_\d+$/', $key ) ) {
                $removed += (int) delete_user_meta( $user_id, $key );
            }
        }

        // Without this row everything counts as wanted, and the mails would start again.
        $settings = "{$wpdb->prefix}ct_user_notification_settings";
        $removed += self::write( "DELETE FROM {$settings} WHERE user_id = %d AND notify_new_story = 1 AND notify_mentions = 1 AND notify_likes = 1 AND notify_announcements = 1", $user_id );
        $has_opted_out = array() !== self::read( "SELECT user_id FROM {$settings} WHERE user_id = %d", $user_id );
        $listed = count( self::read( "SELECT id FROM {$wpdb->prefix}ct_tours WHERE FIND_IN_SET( %d, REPLACE( allowed_editors, ' ', '' ) ) OR FIND_IN_SET( %d, REPLACE( allowed_participants, ' ', '' ) )", $user_id, $user_id ) );

        return array(
            'done'           => true,
            'items_removed'  => $removed > 0,
            'items_retained' => $has_opted_out || $listed > 0,
            'messages'       => array_values( array_filter( array(
                $has_opted_out ? __( 'The choice not to get some tour notifications stays, because they would start again without it.', 'community-tour' ) : '',
                /* translators: %d: number of tours */
                $listed ? sprintf( _n( '%d tour still lists this account as an organiser or participant. Change that in the settings of the tour if the person no longer takes part.', '%d tours still list this account as an organiser or participant. Change that in the settings of the tours if the person no longer takes part.', $listed, 'community-tour' ), $listed ) : '',
            ) ) ),
        );
    }

    /** A database that fails must not look like a person without data, so both of these throw. */
    private static function read( $sql, ...$values ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the callers pass fixed text, prepared here
        return Community_Tour_Tour_Write_Service::select( $wpdb->prepare( $sql, ...$values ) );
    }

    private static function write( $sql, ...$values ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the callers pass fixed text, prepared here
        return (int) Community_Tour_Tour_Write_Service::query( $wpdb->prepare( $sql, ...$values ), __( 'Personal data', 'community-tour' ) );
    }

    public static function warn_before_deleting_accounts( $current_user, $user_ids ) {
        global $wpdb;
        $ids = implode( ',', wp_parse_id_list( $user_ids ) );
        if ( ! $ids || ! $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}ct_stories WHERE user_id IN ({$ids}) UNION SELECT 1 FROM {$wpdb->prefix}ct_media WHERE user_id IN ({$ids}) LIMIT 1" ) ) {
            return;
        }
        echo '<p><strong>' . esc_html__( 'Tours:', 'community-tour' ) . '</strong> '
            . esc_html__( 'Stories and photos on tours are deleted with the account, even if you attribute its content to somebody else. A photo that a tour shows stays without the name, and a story that others answered stays empty.', 'community-tour' ) . '</p>';
    }

    private static function export( $email, $page, $sql, callable $describe ) {
        global $wpdb;
        $user = get_user_by( 'email', $email );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- fixed text from the callers, with their placeholder and two more
        $rows = $user ? (array) $wpdb->get_results( $wpdb->prepare( $sql . ' LIMIT %d OFFSET %d', $user->ID, self::EXPORT_BATCH, ( max( 1, (int) $page ) - 1 ) * self::EXPORT_BATCH ), ARRAY_A ) : array();

        return array( 'data' => array_map( $describe, $rows ), 'done' => count( $rows ) < self::EXPORT_BATCH );
    }

    private static function item( $group, $label, $id, $values ) {
        $data = array();
        foreach ( $values as $name => $value ) {
            if ( '' !== (string) $value ) {
                $data[] = array( 'name' => $name, 'value' => (string) $value );
            }
        }
        return array( 'group_id' => 'community-tour-' . $group, 'group_label' => $label, 'item_id' => "{$group}-{$id}", 'data' => $data );
    }

    private static function place( $row ) {
        return isset( $row['lat'], $row['lng'] ) ? (float) $row['lat'] . ', ' . (float) $row['lng'] : '';
    }
}
