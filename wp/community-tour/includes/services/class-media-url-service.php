<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Decides which media row a stored URL names, by comparing whole parsed URLs.
 *
 * A stored reference opens a photo to other people, so nothing here looks for
 * an address inside a longer text.
 */
class Community_Tour_Media_URL {
    public const PROFILES = array( 'thumb', 'card', 'large', 'hero' );

    /**
     * Host and path of a URL, without scheme, query or fragment. With plain
     * permalinks the REST route takes the place of the path.
     */
    private static function key( $url ) {
        $parts = wp_parse_url( trim( (string) $url ) );
        if (
            ! is_array( $parts )
            || empty( $parts['path'] )
            || isset( $parts['user'] )
            || ! in_array( strtolower( $parts['scheme'] ?? 'https' ), array( 'http', 'https' ), true )
        ) {
            return '';
        }
        if ( empty( $parts['host'] ) ) {
            return '/' === $parts['path'][0] ? self::own_host() . $parts['path'] : '';
        }

        $host = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
        if ( preg_match( '/(?:^|&)rest_route=([^&]+)/', $parts['query'] ?? '', $matches ) ) {
            return $host . '?' . str_ireplace( '%2F', '/', $matches[1] );
        }
        return $host . $parts['path'];
    }

    /**
     * The media ID a delivery URL claims to name. Anyone can write such a URL
     * for any host, so compare it with the row through matches_row().
     */
    public static function claimed_media_id( $url ) {
        return preg_match( '#/community-tour/v1/media/(\d+)/[a-z/]+$#D', self::key( $url ), $matches )
            ? (int) $matches[1]
            : 0;
    }

    /**
     * Whether a URL has the form of a media delivery address, valid or not.
     */
    public static function is_media_route( $url ) {
        return false !== stripos( rawurldecode( (string) $url ), '/community-tour/v1/media/' );
    }

    public static function matches_row( $url, $row ) {
        $key = self::key( $url );
        if ( '' === $key || ! is_array( $row ) ) {
            return false;
        }
        if ( in_array( $key, self::route_keys( $row ), true ) ) {
            return true;
        }

        $key = rawurldecode( $key );
        $stem = preg_match( '#^(.+)-(?:thumb|large|card|hero)\.[a-z0-9]+$#iD', $key, $matches ) ? $matches[1] : '';
        foreach ( self::legacy_keys( $row ) as $legacy_key ) {
            if ( $legacy_key === $key || ( '' !== $stem && preg_replace( '#\.[a-z0-9]+$#iD', '', $legacy_key ) === $stem ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an editor's text or HTML contains the address of the row.
     */
    public static function text_names_row( $text, $row ) {
        $text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        preg_match_all( '#(?:https?://|(?<=["\'(=])/)[^\s"\'<>()\\\\]+#i', $text, $matches );
        foreach ( $matches[0] as $url ) {
            if ( self::matches_row( $url, $row ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Addresses at which the row is delivered: on this site, and on the host
     * recorded in the row itself, which differs after a site has been cloned.
     */
    private static function route_keys( $row ) {
        $media_id = (int) ( $row['id'] ?? 0 );
        if ( $media_id <= 0 ) {
            return array();
        }
        $route = '/community-tour/v1/media/' . $media_id;
        $bases = array( self::key( rest_url( ltrim( $route, '/' ) ) ) );
        if ( self::claimed_media_id( $row['file_url'] ?? '' ) === $media_id ) {
            $recorded = self::key( $row['file_url'] );
            $bases[] = substr( $recorded, 0, strrpos( $recorded, $route ) ) . $route;
        }

        $keys = array();
        foreach ( array_unique( $bases ) as $base ) {
            $keys[] = $base . '/original';
            foreach ( self::PROFILES as $profile ) {
                $keys[] = $base . '/derivative/' . $profile;
            }
        }
        return $keys;
    }

    /**
     * Public file addresses the server recorded before media became private,
     * on the recorded host and on this one.
     */
    private static function legacy_keys( $row ) {
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        $keys = array();
        foreach ( array_merge( array( $row['file_url'] ?? '' ), (array) ( $metadata['legacy_urls'] ?? array() ) ) as $url ) {
            $key = is_string( $url ) && ! self::is_media_route( $url ) ? rawurldecode( self::key( $url ) ) : '';
            if ( false !== strpos( $key, '/' ) ) {
                $keys[] = $key;
                $keys[] = self::own_host() . substr( $key, strpos( $key, '/' ) );
            }
        }
        return array_values( array_unique( $keys ) );
    }

    private static function own_host() {
        $port = wp_parse_url( rest_url(), PHP_URL_PORT );
        return strtolower( (string) wp_parse_url( rest_url(), PHP_URL_HOST ) ) . ( $port ? ':' . $port : '' );
    }
}
