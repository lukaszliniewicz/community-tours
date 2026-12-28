<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-access-policy-service.php';
require_once __DIR__ . '/class-rate-limit-service.php';
require_once __DIR__ . '/class-tour-document-export-service.php';
require_once __DIR__ . '/class-tour-service.php';

/**
 * The tour as a calendar that updates itself. Calendar apps read its address, /?ct_calendar=<tour>-<key>.ics,
 * again and again and without a login, so the key says who is asking.
 *
 * frontend/src/utils/itineraryFiles.js writes the same entries into the file that people download.
 */
class Community_Tour_Calendar_Service {
    private const KEY_META = 'ct_calendar_token_';
    private const MAX_DESCRIPTION = 600;

    /**
     * The person's own key, made when they have none. Somebody who sees the tour only through its
     * share link reads the calendar with the key of that link.
     */
    public static function get_key( $tour, $user_id ) {
        if ( ! Community_Tour_Access_Policy_Service::resolve_user_access( $tour, $user_id )['can_view'] ) {
            return (string) $tour['share_token'];
        }
        // Unique, so that two requests at once end up with the same key.
        add_user_meta( $user_id, self::KEY_META . (int) $tour['id'], wp_generate_password( 24, false ), true );

        return (string) get_user_meta( $user_id, self::KEY_META . (int) $tour['id'], true );
    }

    public static function forget_key( $tour_id, $user_id ) {
        delete_user_meta( $user_id, self::KEY_META . (int) $tour_id );
    }

    /** Answers a calendar app and ends the request. */
    public static function serve() {
        if ( ! isset( $_GET['ct_calendar'] ) ) {
            return;
        }
        $name = is_string( $_GET['ct_calendar'] ) ? sanitize_text_field( wp_unslash( $_GET['ct_calendar'] ) ) : '';
        $known_version = sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) );

        list( $status, $body, $version ) = self::answer( $name, $known_version );
        status_header( $status );
        header( 'Cache-Control: private, no-cache, max-age=0' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'X-Robots-Tag: noindex' );
        header( 'Content-Type: ' . ( $version ? 'text/calendar' : 'text/plain' ) . '; charset=utf-8' );
        if ( $version ) {
            header( "ETag: \"{$version}\"" );
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a calendar file or plain text, not HTML
        echo $body;
        exit;
    }

    /**
     * @param string $name          What the address asks for: 16-key.ics, or 14.ics for a public tour.
     * @param string $known_version The If-None-Match header.
     * @return array{0: int, 1: string, 2: string} The status, the answer and, of a calendar, its version.
     */
    public static function answer( $name, $known_version = '' ) {
        // Whoever is logged in to this browser does not matter: only the address does.
        wp_set_current_user( 0 );
        $limited = community_tour_rate_limit_identity( 'calendar_read_site', 'site:' . home_url( '/' ), 1200, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return array( 429, __( 'Too many requests. Please try again in a minute.', 'community-tour' ), '' );
        }

        $service = new Community_Tour_Tour_Service();
        $tour = preg_match( '/^(\d{1,9})(?:-([A-Za-z0-9]{1,64}))?\.ics$/', $name, $match ) ? $service->get_tour_without_route( (int) $match[1] ) : null;
        if ( ! $tour || ! self::can_read( $tour, $match[2] ?? '' ) ) {
            return array( 404, __( 'There is no calendar at this address. It may have been switched off.', 'community-tour' ), '' );
        }
        if ( isset( $match[2] ) && $match[2] === $tour['share_token'] ) {
            // Whoever came with a share link needs it for the links in the calendar as well.
            $tour['url'] = add_query_arg( 'token', $tour['share_token'], $tour['url'] );
        }
        $itinerary = $service->get_tour_itinerary( (int) $tour['id'] );
        if ( is_wp_error( $itinerary ) ) {
            return array( 503, $itinerary->get_error_message(), '' );
        }

        $version = md5( self::build( $tour, $itinerary, '' ) );
        // A proxy that compresses the answer marks the version as weak: W/"...".
        if ( str_contains( $known_version, $version ) ) {
            return array( 304, '', $version );
        }

        return array( 200, self::build( $tour, $itinerary, gmdate( 'Ymd\THis\Z' ) ), $version );
    }

    private static function can_read( $tour, $key ) {
        if ( '' === $key || hash_equals( (string) $tour['share_token'], $key ) ) {
            $request = new WP_REST_Request();
            $request->set_param( 'token', $key );

            return Community_Tour_Access_Policy_Service::resolve_current_user_access( $tour, $request )['can_view'];
        }
        $people = get_users( array( 'meta_key' => self::KEY_META . (int) $tour['id'], 'meta_value' => $key, 'number' => 1, 'fields' => 'ID' ) );

        return $people && Community_Tour_Access_Policy_Service::resolve_user_access( $tour, $people[0] )['can_view'];
    }

    /**
     * Every dated day as an all-day entry that lists its stops, and every stop with a time as an entry of its own.
     *
     * @param string $stamp When this was written, as calendars write it.
     */
    public static function build( $tour, $itinerary, $stamp ) {
        $zone = self::get_zone( $tour['timezone'] ?? '' );
        $host = wp_parse_url( $tour['url'], PHP_URL_HOST );
        $lines = array(
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Community Tours//Itinerary//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escape( $tour['name'] ),
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
            'X-PUBLISHED-TTL:PT1H',
        );
        $add_entry = static function( $name, $properties ) use ( &$lines, $host, $stamp, $tour ) {
            array_push( $lines, 'BEGIN:VEVENT', "UID:{$name}-tour-{$tour['id']}@{$host}", "DTSTAMP:{$stamp}", 'SEQUENCE:' . (int) $tour['revision'], ...array_filter( $properties ) );
            $lines[] = 'END:VEVENT';
        };

        foreach ( $itinerary as $index => $day ) {
            $date = preg_match( '/^[1-9]\d{3}-\d{2}-\d{2}$/', (string) $day['actual_date'] ) ? new DateTimeImmutable( $day['actual_date'], $zone ?: new DateTimeZone( 'UTC' ) ) : null;
            if ( ! $date ) {
                continue;
            }
            /* translators: %s: number of the day */
            $number = sprintf( __( 'Day %s', 'community-tour' ), $day['day_number'] ?: $index + 1 );
            $title = $day['title'] && $day['title'] !== $number ? "{$number}: {$day['title']}" : $number;
            $overview = array_map(
                static function( $stop ) {
                    $time = Community_Tour_Tour_Document_Export_Service::format_time( $stop );
                    return ( $time ? "{$time}  " : '' ) . $stop['title'];
                },
                $day['stops']
            );
            $add_entry( "day-{$day['id']}", array(
                'DTSTART;VALUE=DATE:' . $date->format( 'Ymd' ),
                'DTEND;VALUE=DATE:' . $date->modify( '+1 day' )->format( 'Ymd' ),
                'SUMMARY:' . self::escape( "{$tour['name']}, {$title}" ),
                /* translators: %s: web address of the tour */
                'DESCRIPTION:' . self::describe( array( implode( "\n", $overview ), sprintf( __( 'In the tour: %s', 'community-tour' ), $tour['url'] ) ) ),
                "URL:{$tour['url']}",
                // It must not mark the whole day as busy.
                'TRANSP:TRANSPARENT',
            ) );

            foreach ( $day['stops'] as $stop ) {
                $start = self::parse_time( $stop['start_time'] );
                // Without the time zone of the tour, Google would show the times of another one.
                if ( ! $zone || null === $start ) {
                    continue;
                }
                $end = self::parse_time( $stop['end_time'] );
                $link = add_query_arg( 'stop', $stop['id'], $tour['url'] );
                $place = implode( ', ', array_filter( array( $stop['custom_data']['location_detail'] ?? '', $stop['location'] ) ) );
                $add_entry( "stop-{$stop['id']}", array(
                    'DTSTART:' . self::to_moment( $date, $start ),
                    null === $end || $end === $start ? '' : 'DTEND:' . self::to_moment( $date, $end < $start ? $end + DAY_IN_SECONDS / MINUTE_IN_SECONDS : $end ),
                    'SUMMARY:' . self::escape( $stop['title'] ),
                    $place ? 'LOCATION:' . self::escape( $place ) : '',
                    'DESCRIPTION:' . self::describe( array(
                        /* translators: %s: time, or start and end time */
                        sprintf( __( 'Local time: %s', 'community-tour' ), Community_Tour_Tour_Document_Export_Service::format_time( $stop ) ),
                        self::shorten( $stop['desc'] ),
                        /* translators: %s: web address of the stop */
                        sprintf( __( 'In the tour: %s', 'community-tour' ), $link ),
                    ) ),
                    "URL:{$link}",
                ) );
            }
        }
        $lines[] = 'END:VCALENDAR';

        return implode( '', array_map( static fn( $line ) => self::fold( $line ) . "\r\n", $lines ) );
    }

    /** @return DateTimeZone|null Nothing for a tour that still has the zone it was made with. */
    private static function get_zone( $name ) {
        if ( in_array( $name, array( '', 'UTC', '+00:00' ), true ) ) {
            return null;
        }
        try {
            return new DateTimeZone( $name );
        } catch ( Exception $exception ) {
            return null;
        }
    }

    /** The moment at which clocks in the zone of this day show the time. */
    private static function to_moment( $date, $minutes ) {
        return $date->setTime( 0, $minutes )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
    }

    /** Minutes since midnight of "9:05", "14:30" or "2 pm". See parseTimeToMinutes() in tourUtils.js. */
    public static function parse_time( $time ) {
        if ( ! preg_match( '/^\s*([0-9]{1,2})(?::([0-9]{2}))?(?::[0-9]{2})?\s*([ap]\.m\.|[ap]m)?/iu', (string) $time, $match, PREG_UNMATCHED_AS_NULL ) || ( null === $match[2] && null === $match[3] ) ) {
            return null;
        }
        $hours = (int) $match[1];
        $minutes = (int) $match[2];
        $half = strtolower( substr( (string) $match[3], 0, 1 ) );
        if ( $minutes > 59 || ( $half ? $hours < 1 || $hours > 12 : $hours > 23 ) ) {
            return null;
        }
        if ( $half ) {
            $hours = $hours % 12 + ( 'p' === $half ? 12 : 0 );
        }

        return $hours * 60 + $minutes;
    }

    private static function shorten( $html ) {
        $text = trim( preg_replace( '/\s+/u', ' ', Community_Tour_Tour_Document_Export_Service::plain_text( $html ) ) );

        return mb_strlen( $text ) > self::MAX_DESCRIPTION ? rtrim( mb_substr( $text, 0, self::MAX_DESCRIPTION - 1 ) ) . '…' : $text;
    }

    private static function describe( $parts ) {
        return self::escape( implode( "\n\n", array_filter( $parts ) ) );
    }

    /** Control characters are not allowed at all, and one of them can make an app refuse everything. */
    private static function escape( $text ) {
        $text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $text );
        return preg_replace( '/\r\n?|\n/', '\n', preg_replace( '/[\\\\,;]/', '\\\\$0', $text ) );
    }

    /** Calendar programs expect lines of at most 75 bytes; the rest continues after a space. */
    private static function fold( $line ) {
        $folded = '';
        $length = 0;
        foreach ( mb_str_split( $line ) as $character ) {
            if ( $length + strlen( $character ) > 75 ) {
                $folded .= "\r\n ";
                $length = 1;
            }
            $folded .= $character;
            $length += strlen( $character );
        }

        return $folded;
    }
}
