<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/services/class-mention-service.php';

/**
 * Decides what leaves the site. Each result is built from the fields named here, so a new column
 * stays inside until someone adds it. Left out on purpose: people, apart from the names of authors
 * and what organisers ask for by name, share tokens, addresses of files, map keys and route lines.
 */
class Community_Tour_MCP_Projection {
    private const LISTED_DESCRIPTION = 300;
    private const MAX_HANDLES = 200;
    private const DETAILS = array(
        'location_detail'         => 'location_detail',
        'accommodation_check_in'  => 'check_in',
        'accommodation_check_out' => 'check_out',
        'accommodation_phone'     => 'phone',
        'accommodation_email'     => 'email',
    );

    public static function listed_tour( $tour ) {
        return self::filled( array(
            'tour_id'     => (int) $tour['id'],
            'name'        => self::text( $tour['name'] ),
            'year'        => self::text( $tour['year'] ),
            'description' => mb_strimwidth( self::text( $tour['description'] ), 0, self::LISTED_DESCRIPTION, '…', 'UTF-8' ),
            'days_count'  => $tour['days_count'] ?? null,
            'url'         => self::address( $tour['url'] ),
        ) );
    }

    public static function tour( $tour ) {
        $role = $tour['is_participant'] ? 'participant' : 'viewer';
        return self::filled( array(
            'tour_id'         => (int) $tour['id'],
            'name'            => self::text( $tour['name'] ),
            'year'            => self::text( $tour['year'] ),
            'url'             => self::address( $tour['url'] ),
            'timezone'        => $tour['timezone'],
            'revision'        => $tour['revision'],
            'your_role'       => $tour['can_edit'] ? 'editor' : $role,
            'you_can_post'    => $tour['can_post_story'],
            'visibility'      => $tour['can_edit'] ? $tour['visibility'] : null,
            'announcements'   => array_map( array( self::class, 'announcement' ), $tour['announcements'] ),
            'description'     => self::text( $tour['description'] ),
            'opening_notice'  => (int) $tour['ack_enable'] ? self::filled( array(
                'title' => self::text( $tour['ack_title'] ),
                'text'  => self::text( $tour['ack_message'] ),
            ) ) : null,
            'sections'        => self::sections( $tour['content_sections'] ),
            'documents'       => self::documents( $tour['documents'] ),
            'stop_type_names' => array_filter( array_map( array( self::class, 'text' ), (array) $tour['stop_type_labels'] ) ),
        ) );
    }

    /** @param bool $for_editing Gives the description as it is stored, in HTML. */
    public static function day( $day, $with_descriptions, $for_editing = false ) {
        $outline = self::filled( array(
            'day'             => $day['day_number'],
            'date'            => (string) $day['actual_date'],
            'date_label'      => self::words( $day['date_string'], $for_editing ),
            'title'           => self::words( $day['title'], $for_editing ),
            'description'     => $for_editing ? self::html( $day['description'] ) : ( $with_descriptions ? self::text( $day['description'] ) : null ),
            'cover_photos'    => $for_editing ? self::pictures( $day['image_url'] ) : null,
        ) );
        $outline['stops'] = array_map(
            static fn( $stop ) => self::stop_outline( $stop, $for_editing )
                + self::filled( array( 'description' => $with_descriptions ? self::text( $stop['desc'] ) : null ) ),
            $day['stops']
        );

        return $outline;
    }

    /** @param bool $for_editing Gives texts as they are stored, in HTML, and what only organisers need. */
    public static function stop( $stop, $for_editing = false ) {
        $transport = $stop['transit_to_next'];
        $details = array();
        foreach ( self::DETAILS as $key => $name ) {
            $details[ $name ] = self::words( $stop['custom_data'][ $key ] ?? '', $for_editing );
        }
        $link = array( self::class, $for_editing ? 'html' : 'address' );

        return self::stop_outline( $stop, $for_editing ) + self::filled( $details + array(
            'description'       => $for_editing ? self::html( $stop['desc'] ) : self::text( $stop['desc'] ),
            'sections'          => self::sections( $stop['content_sections'], $for_editing ),
            'documents'         => self::documents( $stop['documents'], $for_editing ),
            'photos'            => array_map( static fn( $item ) => self::photo_of_item( $item, $for_editing ), $stop['media'] ),
            'cover_photos'      => $for_editing ? self::pictures( $stop['image'] ) : null,
            'extra_fields'      => $for_editing ? array_diff_key( (array) $stop['custom_data'], self::DETAILS ) : null,
            'map_url'           => $link( $stop['gmaps'] ),
            'wikipedia_url'     => $link( $stop['wiki'] ),
            'website_url'       => $link( $stop['website'] ),
            'transport_to_next' => empty( $transport['enabled'] ) ? null : self::filled( array_map(
                static fn( $text ) => self::words( $text, $for_editing ),
                array_intersect_key( $transport, array_flip( array( 'mode', 'duration', 'provider', 'identifier', 'notes' ) ) )
            ) ),
        ) );
    }

    private static function stop_outline( $stop, $for_editing ) {
        list( $latitude, $longitude ) = $stop['coords'];
        $has_place = 0.0 !== $latitude || 0.0 !== $longitude;

        return self::filled( array(
            'stop_id'    => $stop['id'],
            'marker'     => $stop['marker_label'],
            'title'      => self::words( $stop['title'], $for_editing ),
            'type'       => self::words( $stop['type'], $for_editing ),
            'start_time' => self::words( $stop['start_time'], $for_editing ),
            'end_time'   => self::words( $stop['end_time'], $for_editing ),
            'time_note'  => self::words( $stop['time_string'], $for_editing ),
            'location'   => self::words( $stop['location'], $for_editing ),
            'lat'        => $has_place ? $latitude : null,
            'lng'        => $has_place ? $longitude : null,
        ) );
    }

    public static function announcement( $announcement ) {
        return self::filled( array(
            'announcement_id'  => $announcement['id'],
            'text'             => self::text( $announcement['message'] ),
            'author'           => self::text( $announcement['author_name'] ),
            'posted_at'        => $announcement['created_at'],
            'at_the_top_until' => $announcement['pinned_until'],
            'only_travellers'  => 'participants' === $announcement['audience'],
        ) );
    }

    /** A story or a reply, with the name of its author as on the page. */
    public static function story( $story, $for_editing = false ) {
        $older_photos = array_map( static fn( $id ) => array( 'photo_id' => $id, 'kind' => 'photo' ), self::photo_ids( $story['photo_url'] ?? '' ) );

        return self::filled( array(
            'story_id'          => (int) $story['id'],
            'reply_to'          => (int) $story['parent_id'] ?: null,
            'author'            => self::text( $story['author_name'] ),
            'is_yours'          => get_current_user_id() === (int) $story['user_id'],
            'posted_at'         => $story['created_at'],
            'stop_id'           => (int) $story['stop_id'] ?: null,
            'text'              => $for_editing ? self::html( $story['content'] ) : self::text( $story['content'] ),
            'only_participants' => 'participants_only' === $story['visibility'],
            'rating'            => (int) ( $story['rating'] ?? 0 ) ?: null,
            'likes'             => (int) $story['likes_count'],
            'you_like_it'       => (bool) $story['user_has_liked'],
            'photos'            => array_merge( $older_photos, array_map( static fn( $item ) => self::photo_of_item( $item, $for_editing ), $story['media'] ) ),
            'reports'           => array_map(
                static fn( $report ) => self::filled( array( 'by' => self::text( $report['author_name'] ), 'reason' => self::text( $report['reason'] ), 'at' => $report['created_at'] ) ),
                $story['reports'] ?? array()
            ),
        ) );
    }

    /** A photo or video in the library. */
    public static function library_photo( $row ) {
        $minutes = $row['capturedMinutes'] ?? null;

        return self::filled( array(
            'photo_id'   => (int) $row['id'],
            'kind'       => str_starts_with( (string) $row['mime_type'], 'video/' ) ? 'video' : 'photo',
            'file_name'  => self::text( $row['file_name'] ),
            'credit'     => self::text( $row['attribution'] ),
            'bytes'      => (int) $row['file_size'],
            'tour_id'    => (int) $row['tour_id'] ?: null,
            'taken_on'   => $row['capturedDate'] ?? null,
            'taken_at'   => null === $minutes ? null : sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 ),
            'lat'        => $row['lat'] ?? null,
            'lng'        => $row['lng'] ?? null,
            'added_at'   => $row['created_at'],
            'is_starred' => (bool) $row['is_protected'],
            'can_delete' => $row['can_delete'],
        ) );
    }

    /** Somebody an organiser asked for, or who can be mentioned. */
    public static function person( $person ) {
        return array( 'user_id' => (int) $person['id'], 'name' => self::text( $person['name'] ) );
    }

    public static function photo_of_item( $item, $for_editing = false ) {
        $photo_id = (int) ( $item['media_id'] ?? 0 );

        return self::filled( array(
            'photo_id' => $photo_id ?: null,
            'kind'     => 'video' === $item['type'] ? 'video' : 'photo',
            'caption'  => self::words( $item['caption'] ?? '', $for_editing ),
            'credit'   => self::text( $item['attribution'] ?? '' ),
            // Photos that are kept elsewhere have no number.
            'address'  => $for_editing && ! $photo_id ? self::html( $item['url'] ?? '' ) : null,
            // Somebody drew arrows or circles on it, which only the website shows.
            'has_drawings' => ! empty( $item['annotations']['elements'] ) || ! empty( $item['annotations']['paths'] ) ?: null,
        ) );
    }

    /** The pictures in a list of addresses, for somebody who edits it: by number, or by address if they are kept elsewhere. */
    public static function pictures( $addresses ) {
        return array_map(
            static function( $address ) {
                $photo_id = (int) Community_Tour_Media_URL::claimed_media_id( $address );
                return $photo_id ? array( 'photo_id' => $photo_id ) : array( 'address' => self::html( $address ) );
            },
            array_values( array_filter( array_map( 'trim', explode( ',', (string) $addresses ) ) ) )
        );
    }

    /** The numbers of the photos in a list of addresses. */
    public static function photo_ids( $addresses ) {
        return array_values( array_unique( array_filter( array_map( array( 'Community_Tour_Media_URL', 'claimed_media_id' ), explode( ',', (string) $addresses ) ) ) ) );
    }

    public static function sections( $sections, $for_editing = false ) {
        return array_values( array_filter( array_map(
            static fn( $section ) => self::filled( array( 'title' => self::words( $section['title'] ?? '', $for_editing ), 'text' => self::words( $section['content'] ?? '', $for_editing ) ) ),
            (array) $sections
        ) ) );
    }

    /** The address of a document is given only if anyone may open it, or to somebody who edits the list. */
    public static function documents( $documents, $for_editing = false ) {
        return array_values( array_filter( array_map(
            static function( $document ) use ( $for_editing ) {
                $is_public = 'public' === ( $document['visibility'] ?? 'public' );
                return self::filled( array(
                    'title'            => self::words( $document['title'] ?? '', $for_editing ),
                    'url'              => $for_editing ? self::html( $document['url'] ?? '' ) : ( $is_public ? self::address( $document['url'] ?? '' ) : null ),
                    'only_with_login'  => $for_editing ? ! $is_public : null,
                ) );
            },
            (array) $documents
        ) ) );
    }

    /** Leaves out what is empty: it would only cost the assistant room. */
    private static function filled( $fields ) {
        return array_filter( $fields, static fn( $value ) => ! in_array( $value, array( null, '', array() ), true ) );
    }

    /** A text for a reader, or as it is stored for somebody who edits it: writing it back must change nothing. */
    private static function words( $text, $for_editing ) {
        return $for_editing ? self::html( $text ) : self::text( $text );
    }

    /** A text as it is stored, for somebody who edits it. Addresses of files come without their signature. */
    public static function html( $text ) {
        return Community_Tour_Signed_Media_URL::unsign_text( (string) $text );
    }

    /**
     * Plain text, as people see it on the page: links with their address, and names instead of
     * the handles in mentions.
     */
    public static function text( $html ) {
        $text = preg_replace_callback(
            '#<a\b[^>]*\bhref=(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
            static function( $link ) {
                $address = self::address( $link[2] );
                return '' === $address || str_contains( $link[3], $link[2] ) ? $link[3] : $link[3] . ' (' . esc_html( $address ) . ')';
            },
            (string) $html
        );
        $text = preg_replace( '#<br\s*/?>|</(?:p|li|h[1-6]|blockquote|div)>#i', "\n", $text );
        $text = self::without_keys( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        $text = preg_replace_callback(
            Community_Tour_Signed_Media_URL::ADDRESS_IN_TEXT,
            static fn( $found ) => self::address( $found[0] ) ?: '(an address on this website)',
            $text
        );

        return trim( preg_replace( "/\n{3,}/", "\n\n", str_replace( "\u{00A0}", ' ', self::name_people( $text ) ) ) );
    }

    /**
     * A share link works for whoever has it, and so does a signed file address. Their key is cut
     * out wherever it stands, even inside a link that another service has wrapped around ours.
     */
    private static function without_keys( $text ) {
        return preg_replace( '/(?:(?:profile_|access_)?(?:token|ct_media_sig)(?:=|%(?:25)*3D)|ct_(?:journey|calendar)(?:=|%(?:25)*3D)\d+-)[a-z0-9]{20,}(?:\.ics)?(?:&|%(?:25)*26)?/i', '', $text );
    }

    private static function name_people( $text ) {
        // The pattern of the mention service, a little wider. The last part is the rest of an e-mail address used as a login.
        return preg_replace_callback(
            '/(?<![\p{Latin}\p{M}0-9_])@([\p{Latin}0-9_][\p{Latin}\p{M}0-9_.-]*(?:@[a-z0-9-]+(?:\.[a-z0-9-]+)+)?)/iu',
            static function( $found ) {
                // After a full stop there may be the next sentence instead of more of the handle.
                $first_part = preg_match( '/^member\.\d+/i', $found[1], $numbered ) ? $numbered[0] : strtok( $found[1], '.' );
                foreach ( array( rtrim( $found[1], '.-' ), $first_part ) as $handle ) {
                    $name = self::name_of( $handle );
                    if ( '' !== $name ) {
                        return $name . substr( $found[1], strlen( $handle ) );
                    }
                }
                return $found[0];
            },
            $text
        );
    }

    /** The public name behind a handle, or '' if it is nobody's. */
    private static function name_of( $handle ) {
        static $mentions = null;
        static $names = array();
        $mentions ??= new Community_Tour_Mention_Service();
        if ( ! isset( $names[ $handle ] ) ) {
            // Each new handle costs up to four queries. Past the limit nobody is looked up or named.
            $may_ask = count( $names ) < self::MAX_HANDLES;
            $user = $may_ask ? $mentions->resolve_mention_user( $handle ) : null;
            $is_person = $user || ! $may_ask || preg_match( '/^member\.\d+$/i', $handle );
            $names[ $handle ] = $is_person ? Community_Tour_Mention_Service::get_public_name( $user ) : '';
        }

        return $names[ $handle ];
    }

    /**
     * An address as it may leave the site, or '' for a file kept here, which opens only for
     * people who may see it, and for somebody's profile.
     */
    private static function address( $url ) {
        $url = self::without_keys( html_entity_decode( trim( (string) $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( Community_Tour_Media_URL::is_media_route( $url ) ) {
            return '';
        }
        if ( ! in_array( self::host( $url ), array( '', self::host( home_url() ) ), true ) ) {
            return $url;
        }
        $files = preg_quote( wp_parse_url( wp_upload_dir()['baseurl'], PHP_URL_PATH ), '#' );
        $members = function_exists( 'bp_get_members_root_slug' ) ? preg_quote( bp_get_members_root_slug(), '#' ) : 'members';

        return preg_match( "#{$files}/|/(?:author|{$members})/[^/?\#]|[?&]author=#i", rawurldecode( $url ) ) ? '' : $url;
    }

    private static function host( $url ) {
        return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
    }
}
