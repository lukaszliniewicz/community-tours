<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * How often media may be uploaded, searched and viewed.
 *
 * A tour group often shares one hotel connection, so viewing is counted
 * generously, and not at all for the signed addresses in a page.
 */
class Community_Tour_Upload_Rate_Limits {
    // Per person (or address, for visitors), per site, and the period.
    private const LIMITS = array(
        'upload_start' => array( 300, 3000, 600 ),
        'upload_chunk' => array( 3000, 30000, 600 ),
        'library'      => array( 120, 1200, 60 ),
        'delivery'     => array( 1200, 20000, 60 ),
        'sideload'     => array( 60, 600, 3600 ),
        'openverse'    => array( 60, 300, 60 ),
    );

    /**
     * @return true|WP_Error
     */
    public static function check( $action ) {
        list( $per_person, $per_site, $seconds ) = self::LIMITS[ $action ];
        /**
         * Filters how often one person may do something with media.
         *
         * @param int    $limit  Times per period.
         * @param string $action One of the keys above.
         */
        $per_person = (int) apply_filters( 'community_tour_media_rate_limit', $per_person, $action );
        $limited = community_tour_rate_limit_request( 'media_' . $action, $per_person, $seconds );
        if ( ! is_wp_error( $limited ) ) {
            $limited = community_tour_rate_limit_identity(
                'media_' . $action . '_site',
                'site:' . home_url( '/' ),
                max( $per_site, $per_person ),
                $seconds
            );
        }
        return is_wp_error( $limited ) ? $limited : true;
    }
}
