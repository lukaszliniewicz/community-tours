<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_Mention_Service {
    private const MAX_MENTIONS_PER_CONTENT_ITEM = 25;
    private const MAX_ANALYZED_TEXT_BYTES = 256 * 1024;
    private const MAX_MEDIA_CAPTIONS = 50;
    private const MAX_EXTRA_CONTENT_ITEMS = 50;

    private $resolved_users = array();

    public function normalize_mention_token( $token ) {
        $token = trim( (string) $token, " \t\n\r\0\x0B@.,;:!?)]}'\"" );
        return strtolower( $token );
    }

    /**
     * The one public identifier of an account in mentions. It is the
     * WordPress slug, or `member.<ID>` when the slug cannot be typed or was
     * made from an e-mail address. Never the login name as such.
     */
    public static function get_handle( $user ) {
        $slug = (string) $user->user_nicename;
        if ( ! preg_match( '/^[a-z0-9_][a-z0-9_.-]*$/i', $slug ) || self::slug_reveals_email( $user ) ) {
            return 'member.' . (int) $user->ID;
        }
        return $slug;
    }

    /** The name to show other people: never an e-mail address. */
    public static function get_public_name( $user ) {
        if ( ! $user ) {
            return __( 'Community member', 'community-tour' );
        }
        $names = array(
            function_exists( 'bp_core_get_user_displayname' ) ? bp_core_get_user_displayname( $user->ID ) : '',
            $user->display_name,
            $user->nickname ?? '',
        );
        foreach ( $names as $name ) {
            $name = trim( (string) $name );
            if ( '' !== $name && ! preg_match( '/\S@\S+\.\S/', $name ) ) {
                return $name;
            }
        }
        return __( 'Community member', 'community-tour' );
    }

    public static function get_profile_url( $user ) {
        if ( ! $user || self::slug_reveals_email( $user ) ) {
            return '';
        }
        if ( function_exists( 'bp_members_get_user_url' ) ) {
            $url = bp_members_get_user_url( $user->ID );
        } elseif ( function_exists( 'bp_core_get_user_domain' ) ) {
            $url = bp_core_get_user_domain( $user->ID );
        } else {
            $url = '';
        }
        $url = $url ? $url : get_author_posts_url( $user->ID );
        // BuddyPress compatibility mode puts the login in the address.
        return false !== strpos( rawurldecode( (string) $url ), '@' ) ? '' : esc_url_raw( $url );
    }

    public static function get_avatar( $user_id ) {
        if ( function_exists( 'bp_core_fetch_avatar' ) ) {
            $avatar = bp_core_fetch_avatar( array( 'item_id' => $user_id, 'type' => 'thumb', 'html' => false ) );
            if ( $avatar ) {
                return esc_url_raw( $avatar );
            }
        }
        return esc_url_raw( (string) get_avatar_url( $user_id, array( 'size' => 32 ) ) );
    }

    private static function slug_reveals_email( $user ) {
        foreach ( array( $user->user_login, $user->user_email ?? '' ) as $address ) {
            if ( false === strpos( (string) $address, '@' ) ) {
                continue;
            }
            // WordPress cuts slugs at 50 characters.
            $derived = substr( sanitize_title( $address ), 0, 45 );
            if ( '' !== $derived && 0 === strpos( (string) $user->user_nicename, $derived ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Accepts a handle, and the login names that older stories stored.
     */
    public function resolve_mention_user( $token ) {
        $token = trim( (string) $token, " \t\n\r\0\x0B@.,;:!?)]}'\"" );
        if ( '' === $token ) {
            return null;
        }
        $cache_key = $this->normalize_mention_token( $token );
        if ( array_key_exists( $cache_key, $this->resolved_users ) ) {
            return $this->resolved_users[ $cache_key ];
        }

        $user = false;
        if ( preg_match( '/^member\.(\d+)$/i', $token, $matches ) ) {
            $user = get_user_by( 'id', (int) $matches[1] );
        }
        $lookups = array(
            array( 'slug', $token ),
            array( 'login', $token ),
            array( 'slug', sanitize_title( $token ) ),
            array( 'login', sanitize_user( $token, false ) ),
        );
        foreach ( $lookups as $lookup ) {
            if ( $user ) {
                break;
            }
            if ( '' !== $lookup[1] ) {
                $user = get_user_by( $lookup[0], $lookup[1] );
            }
        }

        $this->resolved_users[ $cache_key ] = $user ? $user : null;
        return $this->resolved_users[ $cache_key ];
    }

    public function get_user_profile_url( $user_id ) {
        return self::get_profile_url( get_userdata( absint( $user_id ) ) );
    }

    public function get_user_mention_aliases( $user, $original_token = '' ) {
        if ( ! $user ) {
            return array();
        }

        // Only what is already written in the text, and the handle.
        $aliases = array_map( array( $this, 'normalize_mention_token' ), array( $original_token, self::get_handle( $user ) ) );
        return array_values( array_unique( array_filter( $aliases ) ) );
    }

    public function prepare_mention_user_for_response( $user, $original_token = '' ) {
        if ( ! $user ) {
            return null;
        }

        return array(
            'id'          => absint( $user->ID ),
            'username'    => self::get_handle( $user ),
            'name'        => self::get_public_name( $user ),
            'avatar'      => self::get_avatar( $user->ID ),
            'profile_url' => self::get_profile_url( $user ),
            'aliases'     => $this->get_user_mention_aliases( $user, $original_token ),
        );
    }

    public function build_mentions_map( $content, $media = array(), $extra_content = array() ) {
        $mentions = array();
        foreach ( $this->extract_mentions( $content, $media, $extra_content ) as $token ) {
            $key = $this->normalize_mention_token( $token );
            // An address written after @ is left as plain text.
            if ( '' === $key || false !== strpos( $key, '@' ) || isset( $mentions[ $key ] ) ) {
                continue;
            }

            $user = $this->resolve_mention_user( $token );
            if ( ! $user ) {
                continue;
            }

            $item = $this->prepare_mention_user_for_response( $user, $token );
            if ( ! $item ) {
                continue;
            }

            foreach ( $item['aliases'] as $alias ) {
                $mentions[ $alias ] = $item;
            }
        }

        return $mentions;
    }

    public function extract_mentions( $content, $media = array(), $extra_content = array() ) {
        $texts = array( $content );
        $media_arr = is_string( $media ) ? json_decode( $media, true ) : $media;
        if ( is_array( $media_arr ) ) {
            foreach ( array_slice( $media_arr, 0, self::MAX_MEDIA_CAPTIONS ) as $m ) {
                if ( ! empty( $m['caption'] ) ) {
                    $texts[] = $m['caption'];
                }
            }
        }

        foreach ( array_slice( (array) $extra_content, 0, self::MAX_EXTRA_CONTENT_ITEMS ) as $extra ) {
            $texts[] = $extra;
        }

        $text = '';
        foreach ( $texts as $item ) {
            $remaining = self::MAX_ANALYZED_TEXT_BYTES - strlen( $text );
            if ( $remaining <= 0 ) {
                break;
            }
            $text .= mb_strcut( $this->html_to_text( $item ), 0, $remaining, 'UTF-8' ) . ' ';
        }

        // Accented Latin names count; other scripts end a mention, because
        // Japanese text runs straight on after a name. The third group is the
        // rest of an e-mail login, so that it is not cut to someone else.
        preg_match_all(
            '/(^|[^\p{Latin}\p{M}0-9_.-])@([\p{Latin}0-9_][\p{Latin}\p{M}0-9_.-]*)(@[a-z0-9-]+(?:\.[a-z0-9-]+)+)?/iu',
            mb_scrub( $text, 'UTF-8' ),
            $matches
        );
        if ( empty( $matches[2] ) ) {
            return array();
        }

        $mentions = array();
        foreach ( $matches[2] as $index => $mention ) {
            $mention = trim( $mention . $matches[3][ $index ], " \t\n\r\0\x0B.,;:!?)]}'\"" );
            if ( '' !== $mention ) {
                $mentions[ strtolower( $mention ) ] = $mention;
                if ( count( $mentions ) >= self::MAX_MENTIONS_PER_CONTENT_ITEM ) {
                    break;
                }
            }
        }

        return array_values( $mentions );
    }

    public function get_full_text( $content, $media = array(), $extra_content = array() ) {
        $parts = array();
        $content = trim( $this->html_to_text( $content ) );
        if ( '' !== $content ) {
            $parts[] = $content;
        }

        $media_arr = is_string( $media ) ? json_decode( $media, true ) : $media;
        if ( is_array( $media_arr ) ) {
            foreach ( $media_arr as $m ) {
                if ( ! empty( $m['caption'] ) ) {
                    $caption = trim( $this->html_to_text( $m['caption'] ) );
                    if ( '' !== $caption ) {
                        $parts[] = $caption;
                    }
                }
            }
        }

        foreach ( (array) $extra_content as $extra ) {
            $extra = trim( $this->html_to_text( $extra ) );
            if ( '' !== $extra ) {
                $parts[] = $extra;
            }
        }

        return trim( implode( "\n", $parts ) );
    }

    public function get_content_section_texts( $content_sections ) {
        $sections = is_string( $content_sections ) ? json_decode( $content_sections, true ) : $content_sections;
        if ( ! is_array( $sections ) ) {
            return array();
        }

        $texts = array();
        foreach ( $sections as $section ) {
            if ( ! is_array( $section ) ) {
                continue;
            }
            if ( ! empty( $section['title'] ) ) {
                $texts[] = $section['title'];
            }
            if ( ! empty( $section['content'] ) ) {
                $texts[] = $section['content'];
            }
        }

        return $texts;
    }

    public function extract_stop_mentions( $description, $media = array(), $content_sections = array() ) {
        return $this->extract_mentions( $description, $media, $this->get_content_section_texts( $content_sections ) );
    }

    public function get_stop_mentions( $description, $media = array(), $content_sections = array() ) {
        return $this->build_mentions_map( $description, $media, $this->get_content_section_texts( $content_sections ) );
    }

    public function get_stop_full_text( $description, $media = array(), $content_sections = array() ) {
        return $this->get_full_text( $description, $media, $this->get_content_section_texts( $content_sections ) );
    }

    private function html_to_text( $value ) {
        return html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, get_bloginfo( 'charset' ) );
    }
}
