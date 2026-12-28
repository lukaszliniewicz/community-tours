<?php
/**
 * The life of a tour, told with the tools of AI assistants alone, and at the end the proof that
 * they cover every route of the plugin.
 */

declare( strict_types=1 );

require __DIR__ . '/support/mcp-support.php';

$seen_routes = array();
add_filter( 'rest_pre_dispatch', static function( $answer, $server, $request ) use ( &$seen_routes ) {
    $seen_routes[] = array( $request->get_method(), $request->get_route() );
    return $answer;
}, 10, 3 );
$seen_tools = array();
add_action( 'community_tour_mcp_tool_call', static function( $call ) use ( &$seen_tools ) {
    $seen_tools[ $call['tool'] ][] = $call['ok'];
} );
update_option( 'ct_stadia_server_api_key', 'stadia-secret' );
list( 'anna' => $anna, 'ben' => $ben, 'cleo' => $cleo ) = mcp_people( array( 'anna', 'ben', 'cleo' ) );

// An administrator starts a tour and lets people in.
$check = mcp_data( 'connection_check' );
itinerary_same( array( 'administrator of this website', true ), array( $check['role'], $check['assistants_may_write'] ), 'the assistant learns what it may do' );
$new = array( 'name' => 'Fjords 2027', 'year' => '2027', 'timezone' => 'Europe/Oslo', 'description' => "Welcome!\n\nBring a raincoat." );
$tour = mcp_data( 'tour_create', $new );
$id = array( 'tour_id' => $tour['tour_id'] );
itinerary_same( 'participants_only', $tour['visibility'], 'a new tour is closed' );
itinerary_same( array( true, $tour['tour_id'] ), array( mcp_data( 'tour_create', $new )['already_done'], mcp_data( 'tour_create', $new )['tour_id'] ), 'an assistant that asks again makes no second tour' );
itinerary_same( "<p>Welcome!</p>\n<p>Bring a raincoat.</p>", itinerary_rest( 'GET', "/tours/{$id['tour_id']}" )['description'], 'plain text becomes paragraphs' );
itinerary_same( array( array( 'user_id' => $anna, 'name' => 'Anna Berg' ) ), mcp_data( 'people_search', $id + array( 'purpose' => 'to_add', 'query' => 'ann' ) )['people'], 'people are found by name' );
itinerary_same( array(), mcp_data( 'people_search', $id + array( 'purpose' => 'groups', 'query' => 'fjord' ) )['groups'], 'and groups, where there are any' );
$let_in = $id + array( 'revision' => $tour['revision'], 'add_organisers' => array( $anna ), 'add_participants' => array( $ben ) );
$shared = mcp_confirmed( 'sharing_update', $let_in, 'Change who can see and edit this tour.' );
itinerary_same( 'Ben Berg', $shared['changes']['participants']['added'][0]['name'], 'the answer names the people' );
itinerary_same( 'tour_changed', mcp_error( 'sharing_update', array( 'who_can_see' => 'everyone', 'confirm' => true ) + $let_in ), 'an old revision changes nothing' );

// The organiser writes the programme.
wp_set_current_user( $anna );
itinerary_same( 'organiser of at least one tour', mcp_data( 'connection_check' )['role'], 'the organiser is one' );
foreach ( array( 'mine', 'directory' ) as $scope ) {
    itinerary_same( array( $id['tour_id'] ), array_column( mcp_data( 'tour_list', array( 'scope' => $scope ) )['tours'], 'tour_id' ), "and finds the tour, {$scope}" );
}
$place = mcp_data( 'place_search', $id + array( 'queries' => array( 'Bryggen, Bergen' ) ) )['places'][0]['candidates'][0];
$edit = $id + array( 'revision' => $shared['revision'], 'days' => array(
    array( 'title' => 'Bergen', 'date' => '2027-09-10', 'stops' => array(
        array( 'title' => 'Bryggen', 'type' => 'landmark', 'lat' => $place['lat'], 'lng' => $place['lng'], 'start_time' => '10:00', 'end_time' => '11:30', 'description' => 'Old *wharf*. Ask @ben.', 'transport_to_next' => array( 'mode' => 'car', 'notes' => 'Blue van' ) ),
        array( 'title' => 'Hotel', 'type' => 'accommodation', 'lat' => 60.39, 'lng' => 5.33, 'start_time' => '15:00', 'check_in' => '2027-09-10', 'phone' => '+47 55' ),
    ) ),
    array( 'title' => 'Flåm', 'date' => '2027-09-11', 'stops' => array( array( 'title' => 'Railway', 'lat' => 60.86, 'lng' => 7.11 ) ) ),
) );
$saved = mcp_data( 'itinerary_edit', $edit );
itinerary_same( array( 2, 3 ), array( count( $saved['new_days'] ), count( $saved['new_stops'] ) ), 'two days and three stops are new' );
list( $bryggen, $hotel, $railway ) = array_column( $saved['new_stops'], 'stop_id' );
$route = mcp_data( 'route_update', $id + array( 'revision' => $saved['revision'] ) );
itinerary_same( array( 1, false ), array( $route['lines_set'], isset( $route['failed'] ) ), 'the line for the car is calculated' );
$settings = mcp_data( 'tour_update', $id + array( 'revision' => $route['revision'], 'views' => array( 'timeline', 'stories' ), 'opening_sign' => 'none', 'stop_type_names' => array( 'landmark' => 'Sight' ), 'show_notice' => true, 'notice_title' => 'Before you go' ) );
itinerary_same( array( 'pin', false ), array( $settings['before']['opening_sign'], $settings['before']['show_notice'] ), 'the answer has what was there before' );
$stored = mcp_data( 'tour_get', $id + array( 'for_editing' => true ) );
itinerary_same( array( array( 'timeline', 'stories' ), 'none', 'Sight', true, 'Before you go' ), array_map( static fn( $name ) => 'stop_type_names' === $name ? $stored['settings'][ $name ]['landmark'] : $stored['settings'][ $name ], array( 'views', 'opening_sign', 'stop_type_names', 'show_notice', 'notice_title' ) ), 'the settings can be read again' );
$revision = $settings['revision'];

// Photos.
$found = mcp_data( 'photo_search', $id + array( 'query' => 'Bryggen' ) )['photos'][0];
$free = mcp_data( 'photo_add', $id + array( 'openverse_id' => $found['openverse_id'], 'credit' => 'me' ) );
itinerary_same( '"Bryggen" by Kari, CC BY', $free['credit'], 'the credit is what Openverse says' );
itinerary_same( 'search_again', mcp_error( 'photo_add', $id + array( 'openverse_id' => 'made-up' ) ), 'and only what was found can be added' );
itinerary_same( 'one_source', mcp_error( 'photo_add', $id ), 'a photo needs a source' );
$own = mcp_data( 'photo_add', $id + array( 'address' => 'https://photos.test/own.jpg', 'credit' => 'Anna' ) );
Community_Tour_Media_Derivative_Service::process_queue( 10, 20 );
$listed = mcp_data( 'photo_list', $id )['photos'];
itinerary_same( array( $own['photo_id'], $free['photo_id'] ), array_column( $listed, 'photo_id' ), 'both are in the library' );
// A photo from before there were these copies gets them when somebody looks at it.
$details = json_decode( itinerary_value( "SELECT metadata FROM {$wpdb->prefix}ct_media WHERE id = %d", $free['photo_id'] ), true );
unset( $details['derivatives'] );
$wpdb->update( "{$wpdb->prefix}ct_media", array( 'metadata' => wp_json_encode( $details ) ), array( 'id' => $free['photo_id'] ) );
$looked = Community_Tour_MCP_Catalog::call( 'photo_view', $id + array( 'photo_ids' => array( $free['photo_id'], 9999 ) ) )['data'];
itinerary_same( array( 1, true, true ), array( count( $looked['pictures'] ), is_readable( $looked['pictures'][0] ), isset( $looked['photos'][1]['error'] ) ), 'the assistant can look at a photo' );
$photos = mcp_data( 'itinerary_edit', $id + array( 'revision' => $revision, 'days' => array( array( 'day' => 1, 'stops' => array( array( 'stop_id' => $bryggen, 'cover_photos' => array( array( 'photo_id' => $free['photo_id'] ) ), 'add_photos' => array( array( 'photo_id' => $free['photo_id'], 'caption' => 'The wharf' ) ) ) ) ) ) ) );
$revision = $photos['revision'];
$stop = mcp_data( 'stop_get', $id + array( 'stop_ids' => array( $bryggen ), 'for_editing' => true ) )['stops'][0];
itinerary_same( array( array( 'photo_id' => $free['photo_id'], 'kind' => 'photo', 'caption' => 'The wharf', 'credit' => '"Bryggen" by Kari, CC BY' ) ), $stop['photos'], 'the photo is at the stop, with its credit' );
itinerary_same( array( array( 'photo_id' => $free['photo_id'] ) ), $stop['cover_photos'], 'and on top of it' );
itinerary_same( 'Blue van', $stop['transport_to_next']['notes'], 'nothing else has changed' );
mcp_data( 'photo_star', array( 'photo_id' => $own['photo_id'], 'starred' => true ) );
mcp_data( 'photo_star', array( 'photo_id' => $own['photo_id'], 'starred' => true ) );
itinerary_same( array( $own['photo_id'] ), array_column( mcp_data( 'photo_list', $id + array( 'folder' => 'starred' ) )['photos'], 'photo_id' ), 'starring twice leaves the star' );
$gone = mcp_confirmed( 'photo_delete', array( 'photo_ids' => array( $own['photo_id'], $free['photo_id'] ) ), 'Delete 2 photos' );
itinerary_same( array( array( $own['photo_id'] ), $free['photo_id'] ), array( $gone['deleted'], $gone['refused'][0]['photo_id'] ), 'a photo in use is kept' );

// Ben travels, and writes.
wp_set_current_user( $ben );
itinerary_same( 'member', mcp_data( 'connection_check' )['role'], 'a traveller is a member' );
itinerary_same( 'forbidden', mcp_error( 'tour_update', $id + array( 'revision' => $revision, 'name' => 'Mine' ) ), 'a traveller cannot change the tour' );
itinerary_same( 'forbidden', mcp_error( 'sharing_get', $id ), 'or see who may' );
$bens = mcp_data( 'photo_add', $id + array( 'address' => 'https://photos.test/ben.jpg' ) );
$story = $id + array( 'stories' => array( array( 'stop_id' => $bryggen, 'text' => 'What a *place*! Thanks @anna', 'rating' => 5, 'photos' => array( array( 'photo_id' => $bens['photo_id'] ) ) ) ) );
$asked = mcp_data( 'story_post', $story );
itinerary_same( array( 'Ben Berg', 'Fjords 2027', array( array( 'text' => "What a *place*! Thanks Anna Berg", 'photos' => 1, 'stop_id' => $bryggen, 'rating' => 5 ) ) ), array( $asked['in_the_name_of'], $asked['tour'], $asked['stories'] ), 'he sees what would be posted' );
$posted = mcp_confirmed( 'story_post', $story, 'So does everybody who is mentioned.' );
itinerary_same( $posted['story_ids'], mcp_data( 'story_post', $story + array( 'confirm' => true ) )['story_ids'], 'a story is posted once' );
$both = mcp_confirmed( 'story_post', $id + array( 'stories' => array( array( 'text' => 'Rain' ), array( 'stop_id' => $railway, 'text' => 'Sun', 'only_participants' => true ) ) ), 'Post 2 stories' )['story_ids'];
$about = $id + array( 'story_id' => $posted['story_ids'][0] );
itinerary_same( array( 'What a *place*! Thanks Anna Berg', 5, true ), array_map( static fn( $field ) => mcp_data( 'story_list', $id + array( 'stop_id' => $bryggen ) )['stories'][0][ $field ], array( 'text', 'rating', 'is_yours' ) ), 'the story is at its stop' );
itinerary_same( 3, count( mcp_data( 'story_list', $id + array( 'mine' => true ) )['stories'] ), 'he finds all of his own' );
$before = mcp_data( 'story_update', $about + array( 'text' => 'What a place!', 'rating' => 0 ) )['before'];
itinerary_assert( str_contains( $before['text'], '@anna' ), 'the text before is given as it was stored' );
mcp_data( 'story_photo_edit', array( 'story_id' => $posted['story_ids'][0], 'photo_id' => $bens['photo_id'], 'turn' => 'right' ) );
mcp_data( 'story_photo_edit', array( 'story_id' => $posted['story_ids'][0], 'photo_id' => $bens['photo_id'], 'to_stop_id' => $railway ) );
mcp_data( 'bookmark_add', $id + array( 'stop_id' => $hotel ) );
$kept = mcp_data( 'bookmark_add', $id + array( 'title' => 'Bakery', 'lat' => 60.4, 'lng' => 5.3 ) );
$draft = mcp_data( 'draft_save', $id + array( 'title' => 'Evening', 'stories' => array( array( 'stop_id' => $hotel, 'text' => 'Sleepy', 'photos' => array( array( 'photo_id' => $bens['photo_id'], 'caption' => 'View' ) ) ) ) ) );
$draft = mcp_confirmed( 'draft_save', $id + array( 'draft_id' => $draft['draft_id'], 'title' => 'Evening 2', 'stories' => array( array( 'stop_id' => $hotel, 'text' => 'Awake', 'photos' => array( array( 'photo_id' => $bens['photo_id'], 'caption' => 'View' ) ) ) ) ), 'Replace the draft' );
$read = mcp_data( 'draft_get', array( 'draft_id' => $draft['draft_id'] ) );
itinerary_same( array( 'Evening 2', 'Awake', 'View', $hotel ), array( $read['title'], wp_strip_all_tags( $read['stories'][0]['text'] ), $read['stories'][0]['photos'][0]['caption'], $read['stories'][0]['stop_id'] ), 'a draft waits for him' );
$mine = mcp_data( 'my_tour_get', $id );
itinerary_same( array( 2, 1 ), array( count( $mine['saved_places'] ), count( $mine['drafts'] ) ), 'he sees what he saved' );
mcp_data( 'bookmark_delete', $id + array( 'bookmark_id' => $kept['bookmark_id'] ) );
mcp_confirmed( 'draft_delete', array( 'draft_id' => $draft['draft_id'] ), 'Delete this draft' );
itinerary_same( array( 'new_stories' => true, 'mentions' => true, 'likes' => false, 'announcements' => true ), mcp_data( 'my_settings_update', array( 'likes' => false ) )['messages_about'], 'he wants no messages about likes' );
itinerary_same( false, mcp_data( 'my_settings_get' )['messages_about']['likes'], 'and gets none' );

// Links.
itinerary_assert( str_contains( mcp_data( 'share_link', $id + array( 'kind' => 'my_stories' ) )['link'], "/?ct_journey={$id['tour_id']}-" ), 'he gets a link to his own stories' );
mcp_confirmed( 'share_link', $id + array( 'kind' => 'my_stories', 'with_places' => true ), 'Show the places that the person saved' );
itinerary_same( true, mcp_data( 'my_tour_get', $id )['link_shows_saved_places'], 'and to his places, once he has agreed' );
itinerary_same( true, mcp_data( 'my_tour_get', $id )['shares_stories_by_link'], 'which can be seen' );
$calendar = mcp_data( 'share_link', $id + array( 'kind' => 'calendar' ) )['link'];
itinerary_assert( $calendar !== mcp_confirmed( 'share_link', $id + array( 'kind' => 'calendar', 'action' => 'replace' ), 'stop working' )['link'], 'a calendar can get another address' );
itinerary_same( array( 'stopped' => true ), mcp_confirmed( 'share_link', $id + array( 'kind' => 'my_stories', 'action' => 'stop' ), 'stop working' ), 'and a link can end' );

// Anna answers.
wp_set_current_user( $anna );
mcp_confirmed( 'story_post', $id + array( 'reply_to' => $both[0], 'stories' => array( array( 'text' => 'Bring boots' ) ) ), 'Post this reply' );
itinerary_same( array( true, 1 ), array_values( array_slice( mcp_data( 'story_like', $id + array( 'story_id' => $both[0], 'like' => true ) ), 1 ) ), 'she likes it' );
itinerary_same( 1, mcp_data( 'story_like', $id + array( 'story_id' => $both[0], 'like' => true ) )['likes'], 'once, however often she says so' );
mcp_confirmed( 'story_report', $id + array( 'story_id' => $both[0], 'reason' => 'Too wet' ), 'Report this story' );
$reported = mcp_data( 'story_list', $id + array( 'reported' => true ) )['stories'];
itinerary_same( array( array( 'Too wet' ), 'Bring boots' ), array( array_column( $reported[0]['reports'], 'reason' ), $reported[1]['text'] ), 'an organiser reads the report, with the replies to the story' );
mcp_confirmed( 'story_report', $id + array( 'story_id' => $both[0], 'dismiss' => true ), 'Remove the reports' );
itinerary_same( array(), mcp_data( 'story_list', $id + array( 'reported' => true ) )['stories'], 'and dismisses it' );
mcp_confirmed( 'story_update', $id + array( 'story_id' => $both[1], 'text' => 'Sunny' ), 'that somebody else wrote' );
mcp_confirmed( 'story_delete', $id + array( 'story_id' => $both[1] ), 'which somebody else wrote, for good' );
$news = mcp_confirmed( 'announcement_post', $id + array( 'text' => 'The bus leaves at nine.', 'at_the_top_until' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3600 ) ), 'send it to 1 people. In the tour, only the people on it can read it.' );
itinerary_same( 'The bus leaves at nine.', mcp_data( 'tour_get', $id )['announcements'][0]['text'], 'the announcement is in the tour' );
mcp_confirmed( 'announcement_delete', $id + array( 'announcement_id' => $news['announcement_id'] ), 'Delete this announcement' );
itinerary_same( 'Ben Berg', mcp_data( 'people_search', $id + array( 'purpose' => 'participants', 'query' => 'ben' ) )['people'][0]['name'], 'she finds her travellers' );
itinerary_same( '@ben', mcp_data( 'people_search', $id + array( 'purpose' => 'to_mention', 'query' => 'ben' ) )['people'][0]['mention'], 'and how to mention them' );

// Help pages.
$help = mcp_data( 'help_get', $id + array( 'for_editing' => true ) );
$help = mcp_data( 'help_save', $id + array( 'text' => "# Fjords\n\n{{media:van}}\n", 'revision' => $help['revision'] ) );
itinerary_same( array( 'van' ), array_column( $help['pictures'], 'name' ), 'the help page has a place for a picture' );
itinerary_same( 'docs_conflict', mcp_error( 'help_save', $id + array( 'text' => 'x', 'revision' => 'old' ) ), 'an old revision changes nothing' );
$attachment = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'van', 'post_status' => 'inherit' ), wp_upload_dir()['basedir'] . '/van.jpg' );
file_put_contents( wp_upload_dir()['basedir'] . '/van.jpg', mcp_picture() );
$picture = $id + array( 'help_picture' => 'van' );
mcp_data( 'help_picture_edit', $picture + array( 'wordpress_id' => $attachment, 'description' => 'A blue van' ) );
itinerary_same( array( true, 'Our van', 'A blue van' ), array_map( static fn( $field ) => mcp_data( 'help_picture_edit', $picture + array( 'caption' => 'Our van' ) )[ $field ], array( 'has_file', 'caption', 'description' ) ), 'it is filled and described' );
mcp_confirmed( 'help_picture_edit', $picture + array( 'wordpress_id' => $attachment ), 'The old one is deleted for good' );
itinerary_same( true, mcp_data( 'file_send', $picture + array( 'what' => 'help_picture' ) )['needs_confirmation'], 'sending another file asks as well' );
mcp_confirmed( 'help_picture_edit', $picture + array( 'remove' => true ), 'Remove this file' );
itinerary_same( array( 'the tours in general', 'this tour' ), array_column( mcp_data( 'help_get', $id )['pages'], 'about' ), 'everybody can read it' );
itinerary_same( 'rest_forbidden', mcp_error( 'help_save', array( 'text' => 'x', 'revision' => 'x' ) ), 'the general page belongs to administrators' );
itinerary_same( false, mcp_data( 'connection_check' )['may_create_tours'], 'organising a tour is not enough to create another' );
foreach ( array( 'tour_delete' => $id + array( 'confirm' => true ), 'tour_create' => array( 'name' => 'x' ) ) as $tool => $arguments ) {
    itinerary_same( 'rest_forbidden', mcp_error( $tool, $arguments ), "{$tool} is for administrators" );
}
itinerary_same( 'forbidden', mcp_error( 'sharing_update', $id + array( 'revision' => $revision, 'group_id' => 3, 'confirm' => true ) ), 'and so is the group' );

// The site.
wp_set_current_user( 1 );
$sharing = mcp_data( 'sharing_get', $id );
itinerary_same( array( 'Anna Berg', 'Ben Berg', 'participants' ), array( $sharing['organisers'][0]['name'], $sharing['participants'][0]['name'], $sharing['who_can_see'] ), 'who is on the tour' );
$open = mcp_confirmed( 'sharing_update', $id + array( 'revision' => $sharing['revision'], 'who_can_make_links' => 'participants' ), 'Change who' );
$link = mcp_data( 'share_link', $id + array( 'kind' => 'tour' ) )['link'];
itinerary_assert( str_contains( $link, 'token=' ), 'a link without a login' );
mcp_confirmed( 'sharing_update', $id + array( 'revision' => $open['revision'], 'replace_link' => true ), 'Change who' );
itinerary_assert( $link !== mcp_data( 'share_link', $id + array( 'kind' => 'tour' ) )['link'], 'which can be replaced' );
$site = mcp_data( 'site_settings_get' );
itinerary_same( array( true, false ), array( $site['keys_that_are_set']['stadia_server_key'], str_contains( wp_json_encode( $site ), 'stadia-secret' ) ), 'keys are never shown' );
mcp_confirmed( 'site_settings_update', array( 'app_name' => 'Our tours' ), 'for the whole website' );
itinerary_same( array( 'Our tours', 'stadia-secret' ), array( get_option( 'ct_pwa_app_name' ), get_option( 'ct_stadia_server_api_key' ) ), 'only the named setting changes' );

// Somebody who is no administrator may create tours.
$chosen = mcp_confirmed( 'site_settings_update', array( 'add_tour_creators' => array( $cleo ) ), 'for the whole website' );
itinerary_same( array( 'Cleo Berg', array( array( 'user_id' => $cleo, 'name' => 'Cleo Berg' ) ) ), array( $chosen['tour_creators']['added'][0]['name'], mcp_data( 'site_settings_get' )['tour_creators'] ), 'an administrator chooses who may' );
itinerary_same( 'nothing_to_change', mcp_error( 'site_settings_update', array( 'add_tour_creators' => array( $cleo ), 'remove_tour_creators' => array( $ben ) ) ), 'she has it already, and Ben never had' );
itinerary_same( 'unknown_person', mcp_error( 'site_settings_update', array( 'add_tour_creators' => array( 99999 ) ) ), 'nobody has this number' );
wp_set_current_user( $cleo );
$own = array( 'tour_id' => mcp_data( 'tour_create', array( 'name' => 'Harbours' ) )['tour_id'] );
$sharing = mcp_data( 'sharing_get', $own );
itinerary_same( array( array( $cleo ), 'participants' ), array( array_column( $sharing['organisers'], 'user_id' ), $sharing['who_can_see'] ), 'she organises the tour she made, and nobody else sees it' );
mcp_data( 'tour_update', $own + array( 'revision' => $sharing['revision'], 'name' => 'Harbours and lighthouses' ) );
itinerary_same( 'rest_forbidden', mcp_error( 'tour_create', array( 'name' => 'x', 'copy_tour_id' => $id['tour_id'] ) ), 'she cannot copy a tour of others' );
itinerary_same( array( 'rest_forbidden', 'rest_forbidden' ), array( mcp_error( 'tour_delete', $own + array( 'confirm' => true ) ), mcp_error( 'site_settings_get' ) ), 'and administers nothing' );
$made = itinerary_rest( 'POST', '/tours', array( 'name' => 'Piers', 'allowed_editors' => "{$anna}", 'bp_integration' => 1, 'bp_group_id' => 3 ) );
$row = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}ct_tours WHERE id = " . (int) $made['id'], ARRAY_A );
itinerary_same( array( "{$anna},{$cleo}", 0, 0 ), array( $row['allowed_editors'], (int) $row['bp_integration'], (int) $row['bp_group_id'] ), 'she can name others, and cannot put a tour into a group' );
wp_set_current_user( 1 );
mcp_confirmed( 'site_settings_update', array( 'remove_tour_creators' => array( $cleo ) ), 'for the whole website' );
wp_set_current_user( $cleo );
itinerary_same( array( 'rest_forbidden', 'organiser of at least one tour' ), array( mcp_error( 'tour_create', array( 'name' => 'x' ) ), mcp_data( 'connection_check' )['role'] ), 'without the right she keeps her tours and makes no more' );
wp_set_current_user( 1 );
$copy = mcp_data( 'tour_create', array( 'name' => 'Fjords 2028', 'copy_tour_id' => $id['tour_id'], 'first_day' => '2028-09-08' ) );
itinerary_same( array( 2, 3 ), array( $copy['days'], $copy['stops'] ), 'the next group gets a copy' );
$days = mcp_data( 'tour_get', array( 'tour_id' => $copy['tour_id'] ) )['days'];
itinerary_same( array( '2028-09-08', '2028-09-09' ), array_column( $days, 'date' ), 'on its own dates' );
itinerary_same( '2028-09-08', mcp_data( 'stop_get', array( 'tour_id' => $copy['tour_id'], 'stop_ids' => array( $days[0]['stops'][1]['stop_id'] ) ) )['stops'][0]['check_in'], 'and so are the nights' );
mcp_data( 'file_send', $id + array( 'what' => 'photos' ) );
mcp_data( 'file_fetch', $id + array( 'what' => 'tour' ) );
mcp_confirmed( 'tour_delete', array( 'tour_id' => $copy['tour_id'] ), 'Delete this tour for good, with 2 days, 3 stops' );
itinerary_same( 'not_found', mcp_error( 'tour_get', array( 'tour_id' => $copy['tour_id'] ) ), 'it is gone' );

// Every tool was used, and every route is covered.
itinerary_same( array(), array_values( array_diff( array_keys( Community_Tour_MCP_Catalog::tools() ), array_keys( array_filter( $seen_tools, 'array_filter' ) ) ) ), 'every tool worked at least once' );
$reasons = array(
    'GET /docs/export'                                  => 'help_get gives the same text',
    'POST /docs/import'                                 => 'the same as POST /docs',
    'GET /docs/media'                                   => 'help_get names the pictures',
    'GET /docs/media/{}'                                => 'shows a picture to a browser',
    'GET /docs/media/{}/file'                           => 'shows a picture to a browser',
    'POST /locations/bulk-search'                       => 'place_search asks for one after the other, with all candidates',
    'POST /media/bulk-sideload'                         => 'photo_add, once for each',
    'GET /media/{}/derivative/{}'                       => 'photo_view reads the file',
    'GET /media/{}/original'                            => 'shows a photo to a browser',
    'POST /media/openverse/register'                    => 'gives out a key',
    'POST /push/subscribe'                              => 'works only in the browser of the device',
    'POST /upload'                                      => 'file_send, see mcp-files.php',
    'GET /tours'                                        => 'tour_list with directory',
    'GET /tours/{}/export-doc'                          => 'file_fetch, tried on a website',
    'GET /tours/{}/attributions'                        => 'each photo comes with its credit',
    'GET /tours/{}/context'                             => 'tour_get says more',
    'GET /tours/{}/shared-profile'                      => 'for visitors with a link',
    'GET /tours/{}/story-drafts'                        => 'my_tour_get lists them',
    'POST /tours/{}/bulk-delete'                        => 'itinerary_edit',
    'POST /tours/{}/days'                               => 'itinerary_edit',
    'PUT /tours/{}/days/{}'                             => 'itinerary_edit',
    'DELETE /tours/{}/days/{}'                          => 'itinerary_edit',
    'PUT /tours/{}/days/{}/stops/bulk'                  => 'itinerary_edit',
    'GET /tours/{}/stops'                               => 'tour_get and stop_get',
    'POST /tours/{}/stops'                              => 'itinerary_edit',
    'PUT /stops/{}'                                     => 'itinerary_edit',
    'DELETE /stops/{}'                                  => 'itinerary_edit',
    'POST /tours/{}/generate-route'                     => 'route_update, line by line',
);
$missing = array();
$names = array();
foreach ( rest_get_server()->get_routes( 'community-tour/v1' ) as $pattern => $handlers ) {
    foreach ( $handlers as $handler ) {
        foreach ( array_keys( $handler['methods'] ?? array() ) as $method ) {
            $name = $method . ' ' . preg_replace( '#\(\?P<\w+>[^/]*\)#', '{}', substr( $pattern, strlen( '/community-tour/v1' ) ) );
            $names[] = $name;
            $is_seen = array_filter( $seen_routes, static fn( $seen ) => $seen[0] === $method && preg_match( "#^{$pattern}$#", $seen[1] ) );
            // Several verbs that WordPress lists for one handler mean the same.
            if ( '/community-tour/v1' !== $pattern && ! $is_seen && ! isset( $reasons[ $name ] ) && 'PATCH' !== $method ) {
                $missing[] = $name;
            }
        }
    }
}
itinerary_same( array(), $missing, 'every route has a tool, or a reason to have none' );
itinerary_same( array(), array_values( array_diff( array_keys( $reasons ), $names ) ), 'and every reason is about a route that exists' );

fwrite( STDOUT, "MCP tool checks passed.\n" );
