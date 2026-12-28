<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Owns bounded documentation Markdown and media-placeholder parsing/formatting.
 */
class Community_Tour_Docs_Markdown_Service {
    private const MAX_MARKDOWN_BYTES = 512 * 1024;
    private const MAX_PLACEHOLDERS = 200;
    private const MAX_ALT_TEXT_BYTES = 500;
    private const MAX_CAPTION_BYTES = 10 * 1024;
    private const MAX_POSTER_URL_BYTES = 2048;
    private const MAX_ANNOTATION_ELEMENTS = 80;

    public function normalize_scope( $scope, $tour_id = 0 ) {
        $scope = sanitize_key( $scope );
        if ( 'tour' !== $scope ) {
            return array( 'global', 0 );
        }

        return array( 'tour', max( 0, (int) $tour_id ) );
    }

    public function default_markdown() {
        return "# Viewer / Participant

## Open a tour
Choose a tour from the list. The map shows the route, and \"Day by day\" shows the stops of each day.

{{media:viewer-tour-catalogue}}

## Find your way in a tour
Tap a stop on the map, then \"Open stop\", to read about it, see photos, and find out what comes next. Everything else is in the menu: the itinerary, accommodation, stories, documents, and logging in and out.

{{media:viewer-map-timeline}}

## Add stories and photos
Log in first. \"Add story\" takes a text with a few photos. \"Add many photos\" sorts a whole day of photos by the place where they were taken. You find your own stories, bookmarks and drafts in the menu, under \"My stories and bookmarks\".

{{media:viewer-share-story}}

# Creator / Admin

## Create a tour
Start in the Community Tours dashboard, create a tour and press \"Open Creator\". Add days, stops, photos and the travel between the stops. Later you can also open it from the tour itself, with \"Edit this tour\" in the menu.

{{media:creator-create-tour}}

## Shape the experience
Under \"Settings\" you choose who can see the tour, who can add stories, how it opens and what the map looks like.

{{media:creator-settings}}

## Publish and improve
Preview the public tour, invite participants, and keep improving the help text, images, clips, and tour stops over time.

{{media:creator-publish}}";
    }

    private function clean_placeholder_meta_value( $value ) {
        $value = trim( (string) $value );
        if ( '' === $value ) {
            return '';
        }

        $first = substr( $value, 0, 1 );
        $last  = substr( $value, -1 );
        if ( ( '"' === $first || "'" === $first ) && $last === $first ) {
            $value = substr( $value, 1, -1 );
            $value = str_replace( array( '\\"', "\\'" ), array( '"', "'" ), $value );
        }

        return trim( $value );
    }

    private function parse_placeholder_metadata( $raw_meta ) {
        $metadata = array();
        $body     = trim( (string) $raw_meta );

        if ( 0 === strpos( $body, '|' ) ) {
            $body = trim( substr( $body, 1 ) );
        }

        if ( '' === $body ) {
            return $metadata;
        }

        // Split on "|", except inside a double-quoted value.
        preg_match_all( '/(?:"(?:\\\\.|[^"\\\\])*"|[^|])+/', $body, $segments );
        $parts = array_filter( array_map( 'trim', $segments[0] ) );
        foreach ( $parts as $part ) {
            if ( preg_match( '/^(caption|alt|alt_text|poster|poster_url)\s*=\s*(.+)$/i', $part, $match ) ) {
                $key = strtolower( $match[1] );
                if ( 'alt' === $key ) {
                    $key = 'alt_text';
                } elseif ( 'poster' === $key ) {
                    $key = 'poster_url';
                }

                $value = $this->clean_placeholder_meta_value( $match[2] );
                if ( '' !== $value ) {
                    $metadata[ $key ] = $value;
                }
                continue;
            }

            if ( empty( $metadata['caption'] ) ) {
                $caption = $this->clean_placeholder_meta_value( $part );
                if ( '' !== $caption ) {
                    $metadata['caption'] = $caption;
                }
            }
        }

        return $metadata;
    }

    public function parse_placeholder_tokens( $markdown ) {
        preg_match_all( '/\{\{\s*media:([a-z0-9][a-z0-9_-]*)([\s\S]*?)\}\}/i', (string) $markdown, $matches, PREG_SET_ORDER );
        $placeholders = array();

        foreach ( $matches as $match ) {
            $clean = sanitize_title( $match[1] );
            if ( ! $clean ) {
                continue;
            }

            $existing = isset( $placeholders[ $clean ] ) ? $placeholders[ $clean ] : array(
                'placeholder_id' => $clean,
            );
            $metadata = $this->parse_placeholder_metadata( isset( $match[2] ) ? $match[2] : '' );

            foreach ( array( 'caption', 'alt_text', 'poster_url' ) as $field ) {
                if ( isset( $metadata[ $field ] ) && '' !== $metadata[ $field ] ) {
                    $existing[ $field ] = $metadata[ $field ];
                }
            }

            $placeholders[ $clean ] = $existing;
        }

        return array_values( $placeholders );
    }

    public function extract_placeholders( $markdown ) {
        return array_map(
            function( $item ) {
                return $item['placeholder_id'];
            },
            $this->parse_placeholder_tokens( $markdown )
        );
    }

    public function parse_sections( $markdown ) {
        $sections = array();
        $used_ids = array();
        $lines    = preg_split( "/\r\n|\n|\r/", (string) $markdown );

        foreach ( $lines as $line ) {
            if ( preg_match( '/^(#{1,6})\s+(.+)$/', trim( $line ), $match ) ) {
                $title = trim( preg_replace( '/\s+#*$/', '', $match[2] ) );
                $base  = sanitize_title( $title );
                if ( empty( $base ) ) {
                    $base = 'section';
                }

                $id = $base;
                $i  = 2;
                while ( in_array( $id, $used_ids, true ) ) {
                    $id = $base . '-' . $i;
                    $i++;
                }
                $used_ids[] = $id;

                $sections[] = array(
                    'id'    => $id,
                    'title' => sanitize_text_field( $title ),
                    'level' => strlen( $match[1] ),
                );
            }
        }

        return $sections;
    }

    public function escape_placeholder_meta( $value ) {
        $value = preg_replace( "/\r\n|\n|\r/", ' ', (string) $value );
        return str_replace( '"', '\\"', trim( $value ) );
    }

    public function format_media_placeholder( $placeholder_id, $metadata = array() ) {
        $parts = array();
        if ( ! empty( $metadata['caption'] ) ) {
            $parts[] = 'caption="' . $this->escape_placeholder_meta( $metadata['caption'] ) . '"';
        }
        if ( ! empty( $metadata['alt_text'] ) ) {
            $parts[] = 'alt="' . $this->escape_placeholder_meta( $metadata['alt_text'] ) . '"';
        }
        if ( ! empty( $metadata['poster_url'] ) ) {
            $parts[] = 'poster="' . $this->escape_placeholder_meta( $metadata['poster_url'] ) . '"';
        }

        return '{{media:' . sanitize_title( $placeholder_id ) . ( $parts ? ' | ' . implode( ' | ', $parts ) : '' ) . '}}';
    }

    public function annotate_markdown_placeholders( $markdown, $media ) {
        $media_by_id = array();
        foreach ( $media as $item ) {
            if ( ! empty( $item['placeholder_id'] ) ) {
                $media_by_id[ $item['placeholder_id'] ] = $item;
            }
        }

        return preg_replace_callback(
            '/\{\{\s*media:([a-z0-9][a-z0-9_-]*)([\s\S]*?)\}\}/i',
            function( $match ) use ( $media_by_id ) {
                $placeholder_id = sanitize_title( $match[1] );
                $existing_meta  = $this->parse_placeholder_metadata( isset( $match[2] ) ? $match[2] : '' );
                $stored_meta    = isset( $media_by_id[ $placeholder_id ] ) ? $media_by_id[ $placeholder_id ] : array();

                return $this->format_media_placeholder(
                    $placeholder_id,
                    array(
                        'caption'    => ! empty( $stored_meta['caption'] ) ? $stored_meta['caption'] : ( $existing_meta['caption'] ?? '' ),
                        'alt_text'   => ! empty( $stored_meta['alt_text'] ) ? $stored_meta['alt_text'] : ( $existing_meta['alt_text'] ?? '' ),
                        'poster_url' => ! empty( $stored_meta['poster_url'] ) ? $stored_meta['poster_url'] : ( $existing_meta['poster_url'] ?? '' ),
                    )
                );
            },
            (string) $markdown
        );
    }
}
