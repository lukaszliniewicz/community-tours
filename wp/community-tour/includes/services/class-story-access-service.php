<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
require_once plugin_dir_path( __FILE__ ) . 'class-access-policy-service.php';

class Community_Tour_Story_Access_Service {
    private const MAX_STORY_ANCESTORS = 20;

    public static function normalize_story_visibility( $visibility ) {
        $visibility = sanitize_text_field( (string) $visibility );
        return 'participants_only' === $visibility ? 'participants_only' : 'tour';
    }

    public static function can_mark_participants_only( $access ) {
        return ! empty( $access['can_edit'] ) || ! empty( $access['is_participant'] );
    }

    public static function get_default_access() {
        return array(
            'can_view'       => false,
            'can_comment'    => false,
            'can_post_story' => false,
            'can_edit'       => false,
            'is_participant' => false,
        );
    }

    public static function get_current_tour_access( $tour_id, $request = null ) {
        global $wpdb;
        $tour = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_tours WHERE id = %d", absint( $tour_id ) ),
            ARRAY_A
        );

        if ( ! $tour ) {
            return self::get_default_access();
        }

        return Community_Tour_Access_Policy_Service::resolve_current_user_access( $tour, $request );
    }

    public static function get_user_tour_access( $tour, $user_id ) {
        return Community_Tour_Access_Policy_Service::resolve_user_access( $tour, $user_id );
    }

    public static function filter_visible_stories( $stories, $access ) {
        if ( ! is_array( $stories ) || empty( $stories ) || empty( $access['can_view'] ) ) {
            return array();
        }

        $by_id = array();
        foreach ( $stories as $story ) {
            if ( is_array( $story ) && isset( $story['id'] ) ) {
                $by_id[ (int) $story['id'] ] = $story;
            }
        }

        $effective = array();
        $include_cache = array();
        $is_visible = function( $story ) use ( &$by_id, &$effective, &$include_cache, $access ) {
            $current = $story;
            $path = array();
            $seen = array();
            $result = false;

            for ( $depth = 0; $depth <= self::MAX_STORY_ANCESTORS; $depth++ ) {
                $story_id = (int) ( $current['id'] ?? 0 );
                if ( $story_id <= 0 || isset( $seen[ $story_id ] ) ) {
                    $result = false;
                    break;
                }
                if ( array_key_exists( $story_id, $include_cache ) ) {
                    $result = (bool) $include_cache[ $story_id ];
                    break;
                }

                $seen[ $story_id ] = true;
                $path[] = $story_id;
                $visibility = self::get_effective_visibility_from_story_map( $current, $by_id, $effective );
                if ( 'participants_only' === $visibility && ! self::can_mark_participants_only( $access ) ) {
                    $result = false;
                    break;
                }

                $parent_id = (int) ( $current['parent_id'] ?? 0 );
                if ( $parent_id <= 0 ) {
                    $result = true;
                    break;
                }
                if ( empty( $by_id[ $parent_id ] ) ) {
                    $result = false;
                    break;
                }
                $current = $by_id[ $parent_id ];
            }

            foreach ( $path as $path_story_id ) {
                $include_cache[ $path_story_id ] = $result;
            }

            return $result;
        };

        $visible = array();
        foreach ( $stories as $story ) {
            if ( ! is_array( $story ) || empty( $story['id'] ) ) {
                continue;
            }

            $story_id = (int) $story['id'];
            if ( ! $is_visible( $story ) ) {
                continue;
            }

            $story['visibility'] = self::get_effective_visibility_from_story_map( $story, $by_id, $effective );
            $visible[ $story_id ] = $story;
        }

        return array_values( $visible );
    }

    public static function can_view_story( $story, $access ) {
        if ( ! $story || empty( $access['can_view'] ) ) {
            return false;
        }

        $visibility = self::get_effective_story_visibility( $story );
        return 'participants_only' !== $visibility || self::can_mark_participants_only( $access );
    }

    public static function can_current_user_view_story( $story, $request = null ) {
        if ( ! $story ) {
            return false;
        }
        $tour_id = is_array( $story ) ? (int) ( $story['tour_id'] ?? 0 ) : (int) ( $story->tour_id ?? 0 );
        return self::can_view_story( $story, self::get_current_tour_access( $tour_id, $request ) );
    }

    public static function can_user_view_story( $user_id, $story_id ) {
        global $wpdb;
        $story = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d", absint( $story_id ) ), ARRAY_A );
        if ( ! $story ) {
            return false;
        }

        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_tours WHERE id = %d", (int) $story['tour_id'] ), ARRAY_A );
        if ( ! $tour ) {
            return false;
        }

        return self::can_view_story( $story, self::get_user_tour_access( $tour, $user_id ) );
    }

    public static function get_effective_story_visibility( $story ) {
        global $wpdb;
        $current = is_array( $story ) ? $story : (array) $story;
        $tour_id = (int) ( $current['tour_id'] ?? 0 );
        $seen = array();

        for ( $depth = 0; $depth <= self::MAX_STORY_ANCESTORS; $depth++ ) {
            $story_id = (int) ( $current['id'] ?? 0 );
            if ( $story_id > 0 ) {
                if ( isset( $seen[ $story_id ] ) ) {
                    return 'participants_only';
                }
                $seen[ $story_id ] = true;
            }

            $parent_id = (int) ( $current['parent_id'] ?? 0 );
            if ( $parent_id <= 0 ) {
                return self::normalize_story_visibility( $current['visibility'] ?? 'tour' );
            }

            $parent = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT id, tour_id, parent_id, visibility FROM {$wpdb->prefix}ct_stories WHERE id = %d",
                    $parent_id
                ),
                ARRAY_A
            );
            if ( ! is_array( $parent ) || ( $tour_id > 0 && (int) $parent['tour_id'] !== $tour_id ) ) {
                return 'participants_only';
            }
            $current = $parent;
        }

        return 'participants_only';
    }

    private static function get_effective_visibility_from_story_map( $story, $by_id, &$effective ) {
        $current = $story;
        $path = array();
        $seen = array();
        $resolved = 'participants_only';

        for ( $depth = 0; $depth <= self::MAX_STORY_ANCESTORS; $depth++ ) {
            $story_id = (int) ( $current['id'] ?? 0 );
            if ( $story_id <= 0 || isset( $seen[ $story_id ] ) ) {
                $resolved = 'participants_only';
                break;
            }
            if ( isset( $effective[ $story_id ] ) ) {
                $resolved = $effective[ $story_id ];
                break;
            }

            $seen[ $story_id ] = true;
            $path[] = $story_id;
            $parent_id = (int) ( $current['parent_id'] ?? 0 );
            if ( $parent_id <= 0 ) {
                $resolved = self::normalize_story_visibility( $current['visibility'] ?? 'tour' );
                break;
            }
            if ( ! isset( $by_id[ $parent_id ] ) ) {
                $resolved = 'participants_only';
                break;
            }
            $current = $by_id[ $parent_id ];
        }

        foreach ( $path as $path_story_id ) {
            $effective[ $path_story_id ] = $resolved;
        }

        return $resolved;
    }

}
