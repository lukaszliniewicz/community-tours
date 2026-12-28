<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_Access_Policy_Service {
    /**
     * Resolve access for the current request identity, including optional share-token access.
     *
     * @param array                $tour
     * @param WP_REST_Request|null $request
     *
     * @return array{
     *     can_view: bool,
     *     can_comment: bool,
     *     can_post_story: bool,
     *     can_edit: bool,
     *     is_participant: bool,
     *     can_generate_access_link: bool
     * }
     */
    public static function resolve_current_user_access( $tour, $request = null ) {
        if ( ! is_array( $tour ) ) {
            return self::get_default_access( true );
        }

        $token = '';
        if ( $request && method_exists( $request, 'get_param' ) ) {
            $token = sanitize_text_field( (string) $request->get_param( 'token' ) );
        }
        if ( '' === $token && $request && method_exists( $request, 'get_header' ) ) {
            $token = sanitize_text_field( (string) $request->get_header( 'x-community-tour-token' ) );
        }

        $user_id = get_current_user_id();
        $token_links_enabled = ! isset( $tour['token_links_enabled'] ) || 1 === (int) $tour['token_links_enabled'];
        $is_valid_token = (
            $token_links_enabled
            && '' !== $token
            && ! empty( $tour['share_token'] )
            && hash_equals( (string) $tour['share_token'], $token )
        );

        return self::resolve_access(
            $tour,
            $user_id,
            is_user_logged_in(),
            current_user_can( 'manage_options' ),
            $is_valid_token,
            true
        );
    }

    /**
     * Resolve access for a specific authenticated user without request-token privileges.
     *
     * This path is used by asynchronous notification and visibility checks where the
     * current WordPress identity may not be the target user.
     *
     * @param array $tour
     * @param int   $user_id
     *
     * @return array{
     *     can_view: bool,
     *     can_comment: bool,
     *     can_post_story: bool,
     *     can_edit: bool,
     *     is_participant: bool
     * }
     */
    public static function resolve_user_access( $tour, $user_id ) {
        $user_id = absint( $user_id );
        if ( ! is_array( $tour ) || $user_id <= 0 ) {
            return self::get_default_access();
        }

        return self::resolve_access(
            $tour,
            $user_id,
            true,
            user_can( $user_id, 'manage_options' ),
            false,
            false
        );
    }

    /**
     * @param array $tour
     * @param int   $user_id
     * @param bool  $is_logged_in
     * @param bool  $is_admin
     * @param bool  $has_valid_token
     * @param bool  $include_generation_access
     *
     * @return array
     */
    private static function resolve_access( $tour, $user_id, $is_logged_in, $is_admin, $has_valid_token, $include_generation_access ) {
        $user_id = absint( $user_id );
        $is_editor = self::csv_contains_user( $tour['allowed_editors'] ?? '', $user_id );

        $is_bp_admin = false;
        if ( ! empty( $tour['bp_integration'] ) && ! empty( $tour['bp_group_id'] ) && function_exists( 'groups_is_user_admin' ) ) {
            $is_bp_admin = (bool) groups_is_user_admin( $user_id, $tour['bp_group_id'] );
        }

        $is_bp_member = false;
        if ( ! empty( $tour['bp_integration'] ) && ! empty( $tour['bp_group_id'] ) && function_exists( 'groups_is_user_member' ) ) {
            $is_bp_member = (bool) groups_is_user_member( $user_id, $tour['bp_group_id'] );
        }

        $can_edit = ! empty( $is_admin ) || $is_editor || $is_bp_admin;
        $is_participant = self::csv_contains_user( $tour['allowed_participants'] ?? '', $user_id );
        if ( 'entire_group' === ( $tour['participant_mode'] ?? 'select_users' ) && $is_bp_member ) {
            $is_participant = true;
        }

        $visibility = $tour['visibility'] ?? 'public';
        $can_view = (
            $can_edit
            || ! empty( $has_valid_token )
            || 'public' === $visibility
            || 'public_no_stories' === $visibility
        );
        if ( ! $can_view && $is_logged_in ) {
            $can_view = (
                'logged_in' === $visibility
                || ( 'bp_group' === $visibility && $is_bp_member )
                || ( 'participants_only' === $visibility && $is_participant )
            );
        }

        $interaction_access = self::derive_interaction_access(
            $can_view,
            $can_edit,
            $is_logged_in,
            $is_participant,
            $tour['interaction_mode'] ?? 'participants_only',
            'public_no_stories' === $visibility
        );

        $access = array(
            'can_view'       => $can_view,
            'can_comment'    => $interaction_access['can_comment'],
            'can_post_story' => $interaction_access['can_post_story'],
            'can_edit'       => $can_edit,
            'is_participant' => $is_participant,
        );

        if ( $include_generation_access ) {
            $token_links_enabled = ! isset( $tour['token_links_enabled'] ) || 1 === (int) $tour['token_links_enabled'];
            $generation_scope = $tour['token_link_generation_scope'] ?? 'admins';
            $access['can_generate_access_link'] = (
                $token_links_enabled
                && ( $can_edit || ( 'participants' === $generation_scope && $is_participant ) )
            );
        }

        return $access;
    }

    private static function get_default_access( $include_generation_access = false ) {
        $access = array(
            'can_view'       => false,
            'can_comment'    => false,
            'can_post_story' => false,
            'can_edit'       => false,
            'is_participant' => false,
        );
        if ( $include_generation_access ) {
            $access['can_generate_access_link'] = false;
        }
        return $access;
    }

    private static function csv_contains_user( $csv, $user_id ) {
        if ( empty( $csv ) || $user_id <= 0 ) {
            return false;
        }

        $ids = array_map( 'absint', array_filter( array_map( 'trim', explode( ',', (string) $csv ) ) ) );
        return in_array( absint( $user_id ), $ids, true );
    }

    /**
     * Derive interaction permissions from a normalized access context.
     *
     * @param bool   $can_view
     * @param bool   $can_edit
     * @param bool   $is_logged_in
     * @param bool   $is_participant
     * @param string $interaction_mode
     * @param bool   $story_publishing_disabled
     *
     * @return array{can_comment: bool, can_post_story: bool}
     */
    public static function derive_interaction_access( $can_view, $can_edit, $is_logged_in, $is_participant, $interaction_mode = 'participants_only', $story_publishing_disabled = false ) {
        $can_view = ! empty( $can_view );
        $can_edit = ! empty( $can_edit );
        $is_logged_in = ! empty( $is_logged_in );
        $is_participant = ! empty( $is_participant );
        $story_publishing_disabled = ! empty( $story_publishing_disabled );
        $interaction_mode = sanitize_text_field( (string) $interaction_mode );
        if ( ! in_array( $interaction_mode, array( 'participants_only', 'logged_in' ), true ) ) {
            $interaction_mode = 'participants_only';
        }

        $can_comment = $can_view && $is_logged_in;
        $can_post_story = false;

        if ( $can_edit ) {
            $can_post_story = true;
        } elseif ( $story_publishing_disabled ) {
            $can_post_story = false;
        } elseif ( $can_view && $is_logged_in ) {
            if ( 'logged_in' === $interaction_mode ) {
                $can_post_story = true;
            } elseif ( 'participants_only' === $interaction_mode && $is_participant ) {
                $can_post_story = true;
            }
        }

        return array(
            'can_comment'    => $can_comment,
            'can_post_story' => $can_post_story,
        );
    }
}
