<?php
declare(strict_types=1);

function decomposition_contract_assert( bool $condition, string $message ): void {
    static $assertions = 0;
    $assertions++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL {$assertions}: {$message}\n" );
        exit( 1 );
    }
}

function decomposition_contract_source( string $relative ): string {
    $path = dirname( __DIR__ ) . '/' . ltrim( $relative, '/' );
    $source = file_get_contents( $path );
    decomposition_contract_assert( is_string( $source ), "read {$relative}" );
    return (string) $source;
}

$story = decomposition_contract_source( 'includes/controllers/class-story-controller.php' );
$story_policy = decomposition_contract_source( 'includes/services/class-story-write-policy.php' );
$story_media = decomposition_contract_source( 'includes/services/class-story-media-service.php' );
$story_drafts = decomposition_contract_source( 'includes/services/class-story-draft-service.php' );
decomposition_contract_assert(
    str_contains( $story, 'new Community_Tour_Story_Write_Policy()' )
        && str_contains( $story, 'new Community_Tour_Story_Media_Service(' )
        && str_contains( $story, 'new Community_Tour_Story_Draft_Service(' ),
    'story controller composes the extracted write, media, and draft boundaries'
);
decomposition_contract_assert(
    str_contains( $story, '$this->media_service->rotate_story_media( $request )' )
        && str_contains( $story, '$this->draft_service->update_draft( $request )' )
        && str_contains( $story_policy, 'community_tour_rate_limit_identity(' ),
    'story REST callbacks preserve names while delegating guarded workflows'
);
decomposition_contract_assert(
    str_contains( $story_media, 'canonicalize_media_item_for_storage(' )
        && str_contains( $story_media, 'MAX_STORY_ANNOTATION_BYTES' )
        && str_contains( $story_drafts, 'MAX_DRAFT_BYTES_PER_USER_TOUR' ),
    'story media and draft storage remain bounded and canonicalized'
);

$derivatives = decomposition_contract_source( 'includes/services/class-media-derivative-service.php' );
$derivative_queue = decomposition_contract_source( 'includes/services/class-media-derivative-queue.php' );
$conversion = decomposition_contract_source( 'includes/services/class-image-conversion-service.php' );
decomposition_contract_assert(
    str_contains( $derivatives, 'Community_Tour_Media_Reference_Service::can_request_access_media(' )
        && str_contains( $derivatives, 'Community_Tour_Media_Derivative_Queue::process_queue(' )
        && str_contains( $derivatives, 'Community_Tour_Image_Conversion_Service::create_derivative(' ),
    'derivative facade delegates reference, queue, and conversion responsibilities'
);
decomposition_contract_assert(
    str_contains( $derivative_queue, 'private const MAX_ATTEMPTS = 3;' )
        && str_contains( $derivative_queue, 'Community_Tour_Media_Queue_Store::worker_lock_name' )
        && str_contains( $derivative_queue, 'revision_token' )
        && str_contains( $conversion, 'escapeshellarg( $source[\'path\'] )' ),
    'derivative queue retries are bounded and converter shell arguments remain escaped'
);

$notifications = decomposition_contract_source( 'includes/services/class-notification-service.php' );
$recipients = decomposition_contract_source( 'includes/services/class-notification-recipient-service.php' );
$delivery = decomposition_contract_source( 'includes/services/class-notification-delivery-service.php' );
$story_queue = decomposition_contract_source( 'includes/services/class-story-notification-queue.php' );
$mention_queue = decomposition_contract_source( 'includes/services/class-mention-notification-queue.php' );
decomposition_contract_assert(
    str_contains( $notifications, 'new Community_Tour_Notification_Recipient_Service()' )
        && str_contains( $notifications, 'new Community_Tour_Story_Notification_Queue(' )
        && str_contains( $notifications, 'new Community_Tour_Mention_Notification_Queue(' ),
    'notification facade composes recipient, delivery, and queue collaborators'
);
decomposition_contract_assert(
    str_contains( $delivery, 'Community_Tour_Story_Access_Service::can_user_view_story(' )
        && str_contains( $delivery, '$this->recipient_service->user_can_view_tour(' )
        && str_contains( $recipients, 'private const MAX_MENTION_RECIPIENTS = 500;' ),
    'notification delivery rechecks story/tour access and recipient resolution is bounded'
);
decomposition_contract_assert(
    str_contains( $story_queue, 'private const MAX_DIGEST_STORIES = 100;' )
        && str_contains( $story_queue, 'locked_until' )
        && str_contains( $mention_queue, "(int) \$context['story']->tour_id === (int) \$tour_id" )
        && str_contains( $mention_queue, "(int) \$context['stop']->tour_id === (int) \$tour_id" ),
    'notification queues bound work, claim jobs, and reject cross-tour mention contexts'
);

$access_policy = decomposition_contract_source( 'includes/services/class-access-policy-service.php' );
$tour_controller = decomposition_contract_source( 'includes/controllers/class-tour-controller.php' );
$story_access = decomposition_contract_source( 'includes/services/class-story-access-service.php' );
decomposition_contract_assert(
    str_contains( $access_policy, 'public static function resolve_current_user_access(' )
        && str_contains( $access_policy, 'public static function resolve_user_access(' )
        && str_contains(
            $tour_controller,
            'return Community_Tour_Access_Policy_Service::resolve_current_user_access( $tour, $request );'
        )
        && str_contains(
            $story_access,
            'return Community_Tour_Access_Policy_Service::resolve_user_access( $tour, $user_id );'
        ),
    'tour access decisions are owned by the policy service and exposed through compatibility facades'
);

$service_paths = glob( dirname( __DIR__ ) . '/includes/services/*.php' );
decomposition_contract_assert( is_array( $service_paths ), 'enumerate service dependency boundaries' );
foreach ( $service_paths as $service_path ) {
    $service_source = file_get_contents( $service_path );
    decomposition_contract_assert( is_string( $service_source ), 'read service dependency boundary' );
    decomposition_contract_assert(
        ! str_contains( (string) $service_source, '/controllers/' )
            && ! preg_match( '/Community_Tour_[A-Za-z_]+_Controller/', (string) $service_source ),
        'services do not import or instantiate REST controllers: ' . basename( $service_path )
    );
}

fwrite( STDOUT, "Community Tour decomposition contract passed.\n" );
