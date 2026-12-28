<?php

declare(strict_types=1);

function phase2_permission_contract_assert( bool $condition, string $message ): void {
    static $assertions = 0;
    $assertions++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL {$assertions}: {$message}\n" );
        exit( 1 );
    }
}

function phase2_permission_contract_source( string $relative ): string {
    $path = dirname( __DIR__ ) . '/' . ltrim( $relative, '/' );
    $source = file_get_contents( $path );
    phase2_permission_contract_assert( is_string( $source ), "read {$relative}" );
    return (string) $source;
}

$tour = phase2_permission_contract_source( 'includes/controllers/class-tour-controller.php' );
$access_policy = phase2_permission_contract_source( 'includes/services/class-access-policy-service.php' );
$tour_response = phase2_permission_contract_source( 'includes/services/class-tour-response-service.php' );
$tour_routing = phase2_permission_contract_source( 'includes/services/class-tour-routing-service.php' );
phase2_permission_contract_assert(
    str_contains( $tour, "'callback'            => array( \$this, 'generate_access_token' )" )
        && str_contains( $tour, "'permission_callback' => array( \$this, 'check_access_token_permission' )" ),
    'tour access-token generation has a named resource-aware permission callback'
);
phase2_permission_contract_assert(
    1 === preg_match(
        "/'callback'\\s*=>\\s*array\\(\\s*\\\$this,\\s*'get_tours'\\s*\\).*?'permission_callback'\\s*=>\\s*function\\(\\)\\s*\\{\\s*return\\s+current_user_can\\(\\s*'manage_options'\\s*\\);\\s*\\}/s",
        $tour
    ),
    'the all-tours administration endpoint requires the same administrator capability as its UI'
);
phase2_permission_contract_assert(
    str_contains( $tour, "'callback'            => array( \$this, 'get_tour_attributions' )" )
        && str_contains( $tour, "'permission_callback' => array( \$this, 'check_tour_view_permission' )" )
        && str_contains( $tour, 'public function check_tour_view_permission(' ),
    'tour attributions have a named visibility-aware permission callback'
);
phase2_permission_contract_assert(
    str_contains( $tour, 'WHERE (tour_id = %d OR tour_id = 0)' ),
    'tour attribution candidates are constrained to the requested tour and legacy global media'
);
phase2_permission_contract_assert(
    str_contains( $tour, 'Community_Tour_Media_Derivative_Service::reference_patterns_for_row( $row )' )
        && str_contains( $tour, 'strpos( $reference_haystack, $pattern )' )
        && str_contains( $tour, 'SELECT image_url, media, documents, content_sections' )
        && substr_count( $tour, '$this->filter_documents_for_response(' ) >= 2
        && str_contains( $tour, '$this->get_response_service()->filter_documents_for_response( $documents, $can_edit )' )
        && str_contains( $tour_response, 'array_slice( $documents, 0, self::MAX_DOCUMENTS )' )
        && str_contains( $tour_response, "\$is_logged_in && 'logged_in' === \$visibility" ),
    'attributions use bounded non-story references after applying document visibility'
);
phase2_permission_contract_assert(
    str_contains( $tour, '$this->get_routing_service()->bulk_search_locations( $request )' )
        && str_contains( $tour_routing, 'private const MAX_BULK_LOCATION_QUERIES = 20;' )
        && str_contains( $tour_routing, 'count( $queries ) > self::MAX_BULK_LOCATION_QUERIES' )
        && str_contains( $tour_routing, 'strlen( $query ) > self::MAX_LOCATION_QUERY_BYTES' )
        && 1 === preg_match(
            '/function\s+bulk_search_locations\b.*foreach\s*\(\s*\$queries\s+as\s+\$query\s*\).*foreach\s*\(\s*array_values\s*\(\s*\$validated_queries\s*\)/s',
            $tour_routing
        ),
    'bulk geocoding is fully prevalidated and bounded before external requests begin'
);

$docs = phase2_permission_contract_source( 'includes/controllers/class-docs-controller.php' );
phase2_permission_contract_assert(
    str_contains( $docs, "'callback'            => array( \$this, 'get_public_docs' )" )
        && str_contains( $docs, "'permission_callback' => array( \$this, 'can_view_public_docs' )" ),
    'tour-scoped public documentation has a named visibility-aware permission callback'
);
phase2_permission_contract_assert(
    str_contains( $docs, 'public function can_view_public_docs(' )
        && 1 === preg_match(
            '/function\s+can_view_public_docs\b.*get_tour_access_state\s*\(\s*\$tour\s*,\s*\$request\s*\).*can_view/s',
            $docs
        ),
    'public documentation reuses the tour can_view policy with the original token-bearing request'
);

$docs_service = phase2_permission_contract_source( 'includes/services/class-docs-service.php' );
$docs_media_service = phase2_permission_contract_source( 'includes/services/class-docs-media-service.php' );
phase2_permission_contract_assert(
    1 === preg_match(
        '/function\s+copy_attachment_media\b.*current_user_can\s*\(\s*[\'"]read_post[\'"]\s*,\s*\$attachment_id\s*\)/s',
        $docs_media_service
    ),
    'docs attachment copies require read_post for the selected attachment'
);
phase2_permission_contract_assert(
    ! preg_match(
        '/function\s+allowed_docs_media_extensions\b(?:(?!\n\s*(?:private|public) function).)*[\'"]svg[\'"]/s',
        $docs_media_service
    )
        && substr_count( $docs_media_service, 'validate_docs_media_file_content(' ) >= 3,
    'docs uploads and attachment copies share content-aware validation and do not allow SVG extensions'
);

$story = phase2_permission_contract_source( 'includes/controllers/class-story-controller.php' );
$story_write_policy = phase2_permission_contract_source( 'includes/services/class-story-write-policy.php' );
foreach (
    [
        'check_create_story_permission',
        'check_batch_story_permission',
        'check_list_drafts_permission',
        'check_create_draft_permission',
        'check_draft_permission',
        'check_story_write_permission',
        'check_story_media_rotation_permission',
    ] as $permission_callback
) {
    phase2_permission_contract_assert(
        str_contains( $story, "'permission_callback' => array( \$this, '{$permission_callback}' )" ),
        "story routes register {$permission_callback}"
    );
    phase2_permission_contract_assert(
        str_contains( $story, "public function {$permission_callback}(" ),
        "story controller implements {$permission_callback}"
    );
}
phase2_permission_contract_assert(
    str_contains( $access_policy, "! empty( \$tour['bp_integration'] ) && ! empty( \$tour['bp_group_id'] )" )
        && str_contains( $story_write_policy, '! empty( $tour->bp_integration )' ),
    'BuddyPress group membership affects tour and delegated-story ACLs only while integration is enabled'
);

$stop = phase2_permission_contract_source( 'includes/controllers/class-stop-controller.php' );
$stop_service = phase2_permission_contract_source( 'includes/services/class-stop-service.php' );
phase2_permission_contract_assert(
    str_contains( $stop, "'callback'            => array( \$this, 'get_tour_stops' )" )
        && str_contains( $stop, "'permission_callback' => array( \$this, 'check_tour_view_permission' )" )
        && str_contains( $stop, 'Community_Tour_Story_Access_Service::get_current_tour_access(' ),
    'standalone stops endpoint enforces tour visibility'
);
phase2_permission_contract_assert(
    str_contains( $stop_service, '$documents = $responses->filter_documents_for_response( $documents );' )
        && str_contains( phase2_permission_contract_source( 'includes/services/class-tour-response-service.php' ), "\$is_logged_in && 'logged_in' === \$visibility" ),
    'standalone stops endpoint filters logged-in-only document metadata for anonymous and token viewers'
);

$profile = phase2_permission_contract_source( 'includes/controllers/class-profile-controller.php' );
phase2_permission_contract_assert(
    substr_count( $profile, "'permission_callback' => array( \$this, 'check_tour_view_permission' )" ) >= 3
        && str_contains( $profile, 'Community_Tour_Story_Access_Service::get_current_tour_access(' )
        && str_contains( $profile, '$stop_tour_id !== $tour_id' ),
    'profile, bookmark, and profile-token operations enforce tour and stop scope'
);

$upload = phase2_permission_contract_source( 'includes/controllers/class-upload-controller.php' );
foreach (
    [
        'check_media_upload_permission',
        'check_media_library_permission',
        'check_media_owner_permission',
    ] as $permission_callback
) {
    phase2_permission_contract_assert(
        str_contains( $upload, "'permission_callback' => array( \$this, '{$permission_callback}' )" ),
        "media routes register {$permission_callback}"
    );
    phase2_permission_contract_assert(
        str_contains( $upload, "public function {$permission_callback}(" ),
        "upload controller implements {$permission_callback}"
    );
}
phase2_permission_contract_assert(
    preg_match(
        "/register_rest_route\\(\\s*'community-tour\\/v1',\\s*'\\/media\\/openverse'.*?'permission_callback'\\s*=>\\s*array\\(\\s*\\\$this,\\s*'check_media_library_permission'\\s*\\)/s",
        $upload
    ) === 1,
    'Openverse search requires the authenticated media-library permission callback'
);
$pwa = phase2_permission_contract_source( 'includes/controllers/class-pwa-controller.php' );
phase2_permission_contract_assert(
    str_contains( $pwa, "'permission_callback' => array( \$this, 'check_story_like_permission' )" )
        && str_contains( $pwa, 'public function check_story_like_permission(' ),
    'story reactions have a named visibility-aware permission callback'
);

$plugin = phase2_permission_contract_source( 'community-tour.php' );
phase2_permission_contract_assert(
    str_contains( $plugin, 'Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id, $access_request )' )
        && str_contains( $plugin, "if ( ! empty( \$access['can_view'] ) )" ),
    'tour-specific PWA manifest metadata is gated by tour visibility'
);

$tour_service = phase2_permission_contract_source( 'includes/services/class-tour-service.php' );
phase2_permission_contract_assert(
    ! preg_match( '/function\s+get_tour\b(?:(?!\n\s*public function).)*(?:get_userdata|get_avatar_url)\s*\(/s', $tour_service )
        && str_contains( $tour, 'prepare_tour_user_details( $tour[\'allowed_editors\'] )' )
        && str_contains( $tour, "if ( \$access['can_edit'] )" ),
    'public tour lookup defers batched user-detail enrichment until edit access is established'
);
phase2_permission_contract_assert(
    str_contains( $tour, "community_tour_rate_limit_request( 'my_tours_read'" )
        && str_contains( $tour, 'get_user_tours_page(' )
        && ! preg_match( '/function\s+get_my_tours\b(?:(?!\n\s*public function).)*get_all_tours\s*\(/s', $tour )
        && str_contains( $tour_service, 'LIMIT %d OFFSET %d' )
        && str_contains( $tour_service, 'FIND_IN_SET(%d' ),
    'my-tours lookup is rate-limited, paginated, and user-scoped instead of decoding the full tour corpus'
);
phase2_permission_contract_assert(
    str_contains( $tour_service, '$directory_tours[] = $tour;' )
        && str_contains( $tour_service, "'tours'    => \$directory_tours" )
        && str_contains( $tour, "\$directory_item = \$tour_ref['directory_item'];" )
        && str_contains( $tour, 'prepare_directory_images_for_response(' )
        && str_contains( $tour, '$filtered_directory[] = $directory_item;' )
        && str_contains( $tour_response, 'public function prepare_directory_images_for_response(' )
        && str_contains( $tour_response, "'card'," ),
    'the directory preserves each ACL-filtered projection and signs browser-native cover images'
);

$signed_media = phase2_permission_contract_source( 'includes/services/class-signed-media-url-service.php' );
phase2_permission_contract_assert(
    str_contains( $signed_media, "hash_hmac( 'sha256'" )
        && str_contains( $signed_media, 'hash_equals( $expected, $provided )' )
        && ! str_contains( $signed_media, 'share_token' ),
    'browser-native protected media uses short-lived resource-scoped signatures without embedding share tokens'
);

$template = phase2_permission_contract_source( 'templates/tour-fullscreen.php' );
phase2_permission_contract_assert(
    str_contains( $template, '$social_title = $can_view ?' )
        && str_contains( $template, 'if ( $can_view && empty( $og_image ) )' )
        && str_contains( $template, '<meta name="referrer" content="no-referrer">'),
    'private tour metadata is gated and token-bearing pages suppress referrers'
);

fwrite( STDOUT, "PASS: Community Tour Phase 2 permission callback contract\n" );
