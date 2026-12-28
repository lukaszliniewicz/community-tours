<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mention-service.php';

/**
 * Owns participant CSV normalization, BuddyPress membership projection, and
 * mention/user search for a tour.
 */
class Community_Tour_Tour_Participant_Service {
    private const SEARCH_LIMIT = 10;
    private const MIN_SITE_SEARCH_LENGTH = 2;
    /** Lets somebody who is no administrator create tours. Nobody has it until an administrator chooses them. */
    public const CREATE_TOURS = 'create_community_tours';
    private const OPEN_VISIBILITIES = array( 'public', 'public_no_stories', 'logged_in' );

    private $tour_service;

    public function __construct( $tour_service = null ) {
        $this->tour_service = $tour_service;
    }

    public function csv_list_contains_user( $csv, $user_id ) {
        if ( empty( $csv ) || ! $user_id ) {
            return false;
        }

        $ids = array_map( 'absint', array_filter( array_map( 'trim', explode( ',', (string) $csv ) ) ) );
        return in_array( $user_id, $ids, true );
    }

    public function sanitize_user_id_csv( $csv ) {
        $ids = array_values(
            array_unique(
                array_filter(
                    array_map( 'absint', explode( ',', (string) $csv ) )
                )
            )
        );
        return implode( ',', array_slice( $ids, 0, 500 ) );
    }

    public function prepare_tour_user_details( $csv ) {
        $ids = array_slice( $this->csv_user_ids( $csv ), 0, 500 );
        if ( empty( $ids ) ) {
            return array();
        }
        $users = get_users(
            array(
                'include' => $ids,
                'number'  => count( $ids ),
                'orderby' => 'include',
            )
        );
        $details = array();
        foreach ( (array) $users as $user ) {
            $details[] = array(
                'id'       => (int) $user->ID,
                'username' => Community_Tour_Mention_Service::get_handle( $user ),
                'name'     => Community_Tour_Mention_Service::get_public_name( $user ),
                'avatar'   => Community_Tour_Mention_Service::get_avatar( $user->ID ),
            );
        }
        return $details;
    }

    public function csv_user_ids( $csv ) {
        if ( empty( $csv ) ) {
            return array();
        }

        return array_values( array_unique( array_filter( array_map( 'absint', array_map( 'trim', explode( ',', (string) $csv ) ) ) ) ) );
    }

    public function get_bp_group_member_ids( $group_id ) {
        $group_id = absint( $group_id );
        if ( $group_id <= 0 ) {
            return array();
        }

        $ids = array();
        if ( function_exists( 'groups_get_group_members' ) ) {
            $members = groups_get_group_members( array(
                'group_id'            => $group_id,
                'per_page'            => 500,
                'page'                => 1,
                'exclude_admins_mods' => false,
            ) );
            $member_list = array();
            if ( is_array( $members ) && isset( $members['members'] ) ) {
                $member_list = $members['members'];
            } elseif ( is_object( $members ) && isset( $members->members ) ) {
                $member_list = $members->members;
            }

            foreach ( (array) $member_list as $member ) {
                $ids[] = absint( is_object( $member ) ? ( $member->ID ?? $member->id ?? $member->user_id ?? 0 ) : ( $member['ID'] ?? $member['id'] ?? $member['user_id'] ?? 0 ) );
            }
        } elseif ( class_exists( 'BP_Groups_Member' ) && method_exists( 'BP_Groups_Member', 'get_all_for_group' ) ) {
            $members = BP_Groups_Member::get_all_for_group( $group_id, 500, 1 );
            foreach ( (array) ( $members['members'] ?? array() ) as $member ) {
                $ids[] = absint( is_object( $member ) ? ( $member->user_id ?? $member->ID ?? 0 ) : ( $member['user_id'] ?? $member['ID'] ?? 0 ) );
            }
        }

        return array_values( array_unique( array_filter( $ids ) ) );
    }

    /**
     * The people a tour's mention suggestions may name: its editors and
     * participants, the linked group, and on open tours whoever has posted.
     */
    public function get_mention_candidate_ids_for_tour( $tour ) {
        $visibility = $tour['visibility'] ?? 'public';
        $ids = array_merge(
            $this->csv_user_ids( $tour['allowed_editors'] ?? '' ),
            $this->get_participant_candidate_ids_for_tour( $tour )
        );

        if ( 'participants_only' !== $visibility && ! empty( $tour['bp_integration'] ) ) {
            $ids = array_merge( $ids, $this->get_bp_group_member_ids( $tour['bp_group_id'] ?? 0 ) );
        }
        if ( in_array( $visibility, self::OPEN_VISIBILITIES, true ) ) {
            global $wpdb;
            $ids = array_merge(
                $ids,
                (array) $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT DISTINCT user_id FROM {$wpdb->prefix}ct_stories WHERE tour_id = %d LIMIT 500",
                        absint( $tour['id'] ?? 0 )
                    )
                )
            );
        }

        return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
    }

    /**
     * The tour's actual participants: those picked by hand, and the whole
     * group only when the tour says so.
     */
    public function get_participant_candidate_ids_for_tour( $tour ) {
        $ids = $this->csv_user_ids( $tour['allowed_participants'] ?? '' );
        if ( ! empty( $tour['bp_integration'] ) && isset( $tour['participant_mode'] ) && 'entire_group' === $tour['participant_mode'] ) {
            $ids = array_merge( $ids, $this->get_bp_group_member_ids( $tour['bp_group_id'] ?? 0 ) );
        }

        return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
    }

    public function get_all_participants_mention_item( $query, $tour, $access ) {
        if ( empty( $access['can_edit'] ) ) {
            return null;
        }

        $query = strtolower( trim( (string) $query ) );
        $matches = '' === $query || 0 === strpos( 'all', $query ) || 0 === strpos( 'participants', $query ) || 0 === strpos( 'everyone', $query );
        if ( ! $matches || empty( $this->get_participant_candidate_ids_for_tour( $tour ) ) ) {
            return null;
        }

        return array(
            'id'          => 'all_participants',
            'username'    => 'all',
            'name'        => __( 'All participants', 'community-tour' ),
            'avatar'      => '',
            'profile_url' => '',
            'special'     => 'all_participants',
        );
    }

    public function prepare_mention_user( $user_id ) {
        $user = get_user_by( 'id', absint( $user_id ) );
        if ( ! $user ) {
            return null;
        }

        return array(
            'id'          => (int) $user->ID,
            'username'    => Community_Tour_Mention_Service::get_handle( $user ),
            'name'        => Community_Tour_Mention_Service::get_public_name( $user ),
            'avatar'      => Community_Tour_Mention_Service::get_avatar( $user->ID ),
            'profile_url' => Community_Tour_Mention_Service::get_profile_url( $user ),
        );
    }

    /**
     * Matches display names and slugs only, so that a search cannot be used to
     * probe login names or e-mail addresses.
     */
    public function query_mention_users( $query, $include_ids = null ) {
        $query = trim( (string) $query );
        $args = array(
            'number'  => self::SEARCH_LIMIT,
            'orderby' => 'display_name',
            'order'   => 'ASC',
            'fields'  => 'ID',
        );
        if ( is_array( $include_ids ) ) {
            $args['include'] = array_values( array_unique( array_filter( array_map( 'absint', $include_ids ) ) ) );
            if ( empty( $args['include'] ) ) {
                return array();
            }
        }
        if ( '' !== $query ) {
            $args['search'] = '*' . $query . '*';
            $args['search_columns'] = array( 'user_nicename', 'display_name' );
        }

        $results = array();
        $user_query = new WP_User_Query( $args );
        foreach ( $user_query->get_results() as $user_id ) {
            $item = $this->prepare_mention_user( $user_id );
            if ( $item && ( '' === $query || $this->matches_public_text( $query, $item ) ) ) {
                $results[] = $item;
            }
        }
        return $results;
    }

    /**
     * Some accounts have an address as display name or slug. Only the part
     * before the @ may be searched, so the rest cannot be guessed letter by letter.
     */
    private function matches_public_text( $query, $item ) {
        $local_part = strstr( (string) get_userdata( $item['id'] )->display_name, '@', true );
        foreach ( array( $item['username'], $item['name'], (string) $local_part ) as $text ) {
            if ( false !== mb_stripos( $text, $query ) ) {
                return true;
            }
        }
        return false;
    }

    public function search_users( $request, $access_resolver ) {
        $limited = community_tour_rate_limit_request( 'user_search', 60, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $query = mb_substr( sanitize_text_field( (string) $request->get_param( 'q' ) ), 0, 60 );
        $tour_id = absint( $request->get_param( 'tour_id' ) );
        $scope = sanitize_key( (string) $request->get_param( 'scope' ) );
        $forbidden = new WP_Error( 'forbidden', __( 'You cannot search for people here.', 'community-tour' ), array( 'status' => 403 ) );

        if ( $tour_id <= 0 ) {
            return self::user_edits_a_tour( get_current_user_id() ) ? $this->search_site_users( $query ) : $forbidden;
        }

        $tour = $this->tour_service->get_tour( $tour_id );
        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found', 'community-tour' ), array( 'status' => 404 ) );
        }
        $access = call_user_func( $access_resolver, $tour, $request );
        if ( empty( $access['can_view'] ) ) {
            return $forbidden;
        }

        if ( 'manage' === $scope ) {
            return ! empty( $access['can_edit'] ) ? $this->search_site_users( $query ) : $forbidden;
        }
        if ( 'participants' === $scope ) {
            return ! empty( $access['can_edit'] )
                ? rest_ensure_response( $this->query_mention_users( $query, $this->get_participant_candidate_ids_for_tour( $tour ) ) )
                : $forbidden;
        }

        $candidate_ids = $this->get_mention_candidate_ids_for_tour( $tour );
        $takes_part_in_open_tour = in_array( $tour['visibility'] ?? 'public', self::OPEN_VISIBILITIES, true )
            && ( ! empty( $access['can_comment'] ) || ! empty( $access['can_post_story'] ) );
        if (
            empty( $access['can_edit'] )
            && ! $takes_part_in_open_tour
            && ! in_array( get_current_user_id(), $candidate_ids, true )
        ) {
            return $forbidden;
        }

        $all = $this->get_all_participants_mention_item( $query, $tour, $access );
        return rest_ensure_response(
            array_merge( $all ? array( $all ) : array(), $this->query_mention_users( $query, $candidate_ids ) )
        );
    }

    private function search_site_users( $query ) {
        return rest_ensure_response(
            mb_strlen( $query ) < self::MIN_SITE_SEARCH_LENGTH ? array() : $this->query_mention_users( $query )
        );
    }

    public static function can_create_tours( $user_id ) {
        return user_can( $user_id, 'manage_options' ) || user_can( $user_id, self::CREATE_TOURS );
    }

    /** The people whom an administrator chose. Whoever has the capability through a role is not among them. */
    public function get_tour_creators() {
        $users = array_filter(
            get_users( array( 'capability' => self::CREATE_TOURS ) ),
            static fn( $user ) => ! empty( $user->caps[ self::CREATE_TOURS ] )
        );

        return $users ? $this->prepare_tour_user_details( implode( ',', wp_list_pluck( $users, 'ID' ) ) ) : array();
    }

    public function set_tour_creators( $user_ids ) {
        $user_ids = array_map( 'absint', (array) $user_ids );
        $before = wp_list_pluck( $this->get_tour_creators(), 'id' );
        foreach ( array_diff( $before, $user_ids ) as $user_id ) {
            get_userdata( $user_id )->remove_cap( self::CREATE_TOURS );
        }
        foreach ( array_filter( array_map( 'get_userdata', array_diff( $user_ids, $before ) ) ) as $user ) {
            $user->add_cap( self::CREATE_TOURS );
        }
    }

    public static function user_edits_a_tour( $user_id ) {
        if ( ! $user_id ) {
            return false;
        }
        if ( user_can( $user_id, 'manage_options' ) ) {
            return true;
        }

        global $wpdb;
        $listed = $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ct_tours WHERE FIND_IN_SET(%d, allowed_editors)", $user_id )
        );
        if ( $listed ) {
            return true;
        }
        if ( function_exists( 'groups_is_user_admin' ) ) {
            $group_ids = $wpdb->get_col(
                "SELECT DISTINCT bp_group_id FROM {$wpdb->prefix}ct_tours WHERE bp_integration = 1 AND bp_group_id > 0"
            );
            foreach ( (array) $group_ids as $group_id ) {
                if ( groups_is_user_admin( $user_id, (int) $group_id ) ) {
                    return true;
                }
            }
        }
        return false;
    }
}
