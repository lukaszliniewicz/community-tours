<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Issues short-lived, resource-scoped capabilities for browser-native media
 * requests, which cannot attach the REST share-token header used by API calls.
 */
class Community_Tour_Signed_Media_URL {
    private const DEFAULT_PERIOD = 21600;
    private const MAX_PERIOD = 86400;
    private const EXPIRY_PARAM = 'ct_media_exp';
    private const SIGNATURE_PARAM = 'ct_media_sig';
    /** Addresses in an editor's text, in an HTML attribute, or on their own. */
    public const ADDRESS_IN_TEXT = '#(?:https?://|(?:^|(?<=["\'(=]))/)[^\s"\'<>()\\\\]+#i';

    public static function add_signature( $url, $resource, $tour_id, $request = null ) {
        $tour_id = (int) $tour_id;
        if ( ! ( $request instanceof WP_REST_Request ) || $tour_id <= 0 ) {
            return $tour_id > 0 ? add_query_arg( array( 'tour_id' => $tour_id ), $url ) : $url;
        }

        return self::sign( $url, $resource, $tour_id );
    }

    /**
     * Sign unconditionally. The URL is a capability, so the caller must have
     * checked that whoever receives it may see the resource. Tour 0 stands for
     * media that has not been given to a tour yet.
     */
    public static function sign( $url, $resource, $tour_id ) {
        $tour_id = (int) $tour_id;
        $resource = self::normalize_resource( $resource );
        $query = $tour_id > 0 ? array( 'tour_id' => $tour_id ) : array();
        $secret = self::secret();
        if ( '' !== $resource && '' !== $secret ) {
            $expires = self::expiry();
            $query[ self::EXPIRY_PARAM ] = $expires;
            $query[ self::SIGNATURE_PARAM ] = self::signature( $resource, $tour_id, $expires, $secret );
        }

        return empty( $query ) ? $url : add_query_arg( $query, $url );
    }

    /**
     * Texts come back from the editor with the temporary addresses that were
     * sent to it. They are stored without the parts that expire.
     */
    public static function unsign_text( $text ) {
        return preg_replace_callback(
            self::ADDRESS_IN_TEXT,
            static function( $matches ) {
                return Community_Tour_Media_URL::is_media_route( $matches[0] )
                    ? rtrim( preg_replace( '/(?:&amp;|&|(?<=\?))(?:ct_media_exp|ct_media_sig|tour_id|v)=[^&#]*/', '', $matches[0] ), '?' )
                    : $matches[0];
            },
            (string) $text
        );
    }

    /**
     * The end of the following period, so that a photo keeps the same URL, and
     * stays in the browser cache, for a whole period.
     */
    private static function expiry() {
        $period = (int) apply_filters( 'community_tour_signed_media_url_ttl', self::DEFAULT_PERIOD );
        $period = max( 60, min( self::MAX_PERIOD, $period ) );
        return ( intdiv( time(), $period ) + 2 ) * $period;
    }

    /**
     * Seconds until a request's signed URL expires.
     */
    public static function remaining_lifetime( $request ) {
        return max( 0, (int) $request->get_param( self::EXPIRY_PARAM ) - time() );
    }

    public static function verify_request( $request, $resource, $tour_id ) {
        if ( ! ( $request instanceof WP_REST_Request ) ) {
            return false;
        }

        $tour_id = (int) $tour_id;
        $resource = self::normalize_resource( $resource );
        $expires_raw = (string) $request->get_param( self::EXPIRY_PARAM );
        $provided = strtolower( trim( (string) $request->get_param( self::SIGNATURE_PARAM ) ) );

        if (
            $tour_id < 0
            || '' === $resource
            || ! preg_match( '/^\d{10}$/', $expires_raw )
            || ! preg_match( '/^[a-f0-9]{64}$/', $provided )
        ) {
            return false;
        }

        $expires = (int) $expires_raw;
        $now = time();
        if ( $expires < $now || $expires > $now + 2 * self::MAX_PERIOD ) {
            return false;
        }

        $secret = self::secret();
        if ( '' === $secret ) {
            return false;
        }

        $expected = self::signature( $resource, $tour_id, $expires, $secret );
        return hash_equals( $expected, $provided );
    }

    private static function normalize_resource( $resource ) {
        $resource = strtolower( trim( (string) $resource ) );
        return preg_match( '/^[a-z0-9:_-]{1,100}$/', $resource ) ? $resource : '';
    }

    private static function signature( $resource, $tour_id, $expires, $secret ) {
        $payload = implode(
            '|',
            array(
                'community-tour-media-v1',
                $resource,
                (int) $tour_id,
                (int) $expires,
            )
        );
        return hash_hmac( 'sha256', $payload, $secret );
    }

    private static function secret() {
        if ( ! function_exists( 'wp_salt' ) ) {
            return '';
        }
        return (string) wp_salt( 'auth' );
    }
}
