<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Turns what an assistant writes into what the REST API stores. The API checks and cleans it as it
 * does for the web app.
 */
class Community_Tour_MCP_Content {
    /** For the schemas: what a text may contain. */
    public const TEXT_HINT = 'Plain text, or simple HTML: p, h3, strong, em, a, ul, ol, li, blockquote.';

    /** Plain text becomes paragraphs. An address in angle brackets is no HTML, and would be lost as such. */
    public static function html( $text ) {
        $text = preg_replace( '#<((?:https?://|mailto:|[^\s<>@"\'=]+@)[^\s<>"\']+)>#i', '&lt;$1&gt;', $text );
        if ( preg_match( '#</?(?:' . implode( '|', array_keys( wp_kses_allowed_html( 'post' ) ) ) . ')(?:\s[^>]*)?/?>#i', $text ) ) {
            return $text;
        }

        return trim( wpautop( esc_html( $text ) ) );
    }

    public static function sections( $sections ) {
        return array_map( static fn( $section ) => array( 'title' => $section['title'], 'content' => self::html( $section['text'] ?? '' ) ), $sections );
    }

    /**
     * Links to documents. One that is there already stays as open or closed as it is, unless the assistant says
     * otherwise, and so does one that comes from another place in the tour.
     *
     * @param array $stored    The links there are now.
     * @param array $elsewhere All others in the tour.
     */
    public static function documents( $documents, $stored = array(), $elsewhere = array() ) {
        $closed = self::closed_by_address( $stored ) + self::closed_by_address( $elsewhere );

        return array_map(
            static fn( $document ) => array(
                'title'      => $document['title'],
                'url'        => $document['url'],
                'visibility' => $document['only_with_login'] ?? $closed[ $document['url'] ] ?? false ? 'logged_in' : 'public',
            ),
            $documents
        );
    }

    /** Whether people without a login would get a link that only others have now. */
    public static function opens_documents( $documents, $stored, $elsewhere = array() ) {
        $closed = self::closed_by_address( $stored ) + self::closed_by_address( $elsewhere );

        return array() !== array_filter( $documents, static fn( $document ) => 'public' === $document['visibility'] && ( $closed[ $document['url'] ] ?? false ) );
    }

    public static function documents_of_stops( $days ) {
        $stops = array_merge( array(), ...array_column( $days, 'stops' ) );

        return array_merge( array(), ...array_map( static fn( $stop ) => (array) ( $stop['documents'] ?? array() ), $stops ) );
    }

    /** @return bool[] By address, whether only people with a login get the link. */
    private static function closed_by_address( $documents ) {
        $closed = array();
        foreach ( (array) $documents as $document ) {
            $address = Community_Tour_Signed_Media_URL::unsign_text( (string) ( $document['url'] ?? '' ) );
            $closed[ $address ] = ( $closed[ $address ] ?? false ) || 'logged_in' === ( $document['visibility'] ?? '' );
        }

        return $closed;
    }

    /**
     * Pictures without captions, as the list of addresses that is stored.
     *
     * @param array  $photos Each with 'photo_id', or 'address' for one that is kept elsewhere.
     * @param string $stored The list there is now.
     */
    public static function addresses( $photos, $stored = '' ) {
        $known = array_column( Community_Tour_MCP_Projection::pictures( $stored ), 'address' );

        return implode( ',', array_map(
            static fn( $photo ) => match ( true ) {
                isset( $photo['photo_id'] ) => Community_Tour_Media_Storage::original_route_url( $photo['photo_id'] ),
                in_array( $photo['address'] ?? '', $known, true ) => $photo['address'],
                default => self::refuse_photo(),
            },
            $photos
        ) );
    }

    /** @return never */
    private static function refuse_photo() {
        Community_Tour_MCP_Access::refuse( 'unknown_photo', 'Each photo needs its photo_id. An address is only for photos that are there already. Add others with photo_add first.' );
    }

    /**
     * Photos with captions. Those that are there already keep all else, such as what was drawn on them.
     *
     * @param array $photos Each with 'photo_id', or 'address' for one that is kept elsewhere, and 'caption'.
     * @param array $stored The photos there are now.
     */
    public static function photos( $photos, $stored = array() ) {
        $known = array();
        foreach ( $stored as $item ) {
            $known[ (int) ( $item['media_id'] ?? 0 ) ?: (string) ( $item['url'] ?? '' ) ] = $item;
        }

        return array_map(
            static function( $photo ) use ( $known ) {
                $item = $known[ $photo['photo_id'] ?? $photo['address'] ?? '' ] ?? null;
                if ( ! $item && empty( $photo['photo_id'] ) ) {
                    self::refuse_photo();
                }
                $item ??= self::from_library( (int) $photo['photo_id'] );

                return isset( $photo['caption'] ) ? array( 'caption' => $photo['caption'] ) + $item : $item;
            },
            $photos
        );
    }

    private static function from_library( $photo_id ) {
        $row = Community_Tour_Media_Derivative_Service::get_media_row( $photo_id );

        return array(
            'media_id'    => $photo_id,
            'type'        => str_starts_with( (string) ( $row['mime_type'] ?? '' ), 'video/' ) ? 'video' : 'image',
            'caption'     => '',
            'attribution' => (string) ( $row['attribution'] ?? '' ),
        );
    }

    /**
     * The schema of photos(). What a stop or story says about its photos can be sent back as it is, also where
     * there are more than the web app would take now.
     */
    public static function photo_list( $description, $maximum = 200, $more = array() ) {
        return self::list_of_pictures( $description, $maximum, array(
            'caption' => Community_Tour_MCP_Schema::text( '', 2000 ),
            'credit'  => Community_Tour_MCP_Schema::text( 'Not needed. It stays as it is.' ),
            'has_drawings' => Community_Tour_MCP_Schema::flag( 'Not needed. They stay as they are.' ),
        ) + $more );
    }

    /** The schema of addresses(). */
    public static function picture_list( $description, $maximum = 200 ) {
        return self::list_of_pictures( $description, $maximum );
    }

    private static function list_of_pictures( $description, $maximum, $more = array() ) {
        return Community_Tour_MCP_Schema::list_of(
            Community_Tour_MCP_Schema::input( array(
                'photo_id' => Community_Tour_MCP_Schema::id( 'From photo_list, photo_add or file_send.' ),
                'address'  => Community_Tour_MCP_Schema::text( 'Only for a photo that is there already and has no photo_id.', 2048 ),
                'kind'     => Community_Tour_MCP_Schema::text( 'Not needed.', 20 ),
            ) + $more ),
            $description,
            $maximum
        );
    }

    public static function section_list() {
        return Community_Tour_MCP_Schema::list_of(
            Community_Tour_MCP_Schema::input( array( 'title' => Community_Tour_MCP_Schema::text( '', 500 ), 'text' => Community_Tour_MCP_Schema::text( self::TEXT_HINT ) ), array( 'title' ) ),
            'More information under headings of its own. Replaces all sections there are.',
            50
        );
    }

    public static function document_list() {
        return Community_Tour_MCP_Schema::list_of(
            Community_Tour_MCP_Schema::input( array(
                'title'           => Community_Tour_MCP_Schema::text( '', 500 ),
                'url'             => Community_Tour_MCP_Schema::text( '', 2048 ),
                'only_with_login' => Community_Tour_MCP_Schema::flag( 'Show it only to people who are logged in. Without it, a link that is there already stays as it is.' ),
            ), array( 'title', 'url' ) ),
            'Links to documents. Replaces all links there are.',
            50
        );
    }
}
