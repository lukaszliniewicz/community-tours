<?php

require __DIR__ . '/support/notify-bootstrap.php';

add_user( 1, 'root', 'root', 'Site Admin' );
add_user( 2, 'anna@example.org', 'annaexample-org', 'anna@example.org' );
add_user( 3, 'bob.secret', 'bob-secret', 'Bob' );
add_user( 4, 'stranger', 'stranger', 'Sara Stranger' );
add_user( 5, 'kenji', '%e5%81%a5', '健二' );
$wpdb->insert( 'wp_ct_tours', array( 'id' => 1, 'allowed_participants' => '2,3,5' ) );
$wpdb->insert( 'wp_ct_tours', array( 'id' => 2, 'visibility' => 'participants_only', 'allowed_participants' => '3', 'allowed_editors' => '2' ) );

$mentions = new Community_Tour_Mention_Service();

$map = $mentions->build_mentions_map( 'Hi @annaexample-org, @member.5 and @bob.secret' );
$json = json_encode( $map );
check( ! str_contains( $json, 'anna@' ), 'no e-mail address in a mention map' );
check( 'member.2' === $map['annaexample-org']['username'], 'an e-mail login gets a neutral handle' );
check( 'member.5' === $map['member.5']['username'], 'a slug that cannot be typed gets a neutral handle' );
check( 3 === $map['bob.secret']['id'], 'a mention stored by login still renders' );
check( 3 === $mentions->resolve_mention_user( 'bob-secret' )->ID && 2 === $mentions->resolve_mention_user( 'member.2' )->ID, 'handles resolve' );
$by_slug = $mentions->build_mentions_map( '@bob-secret' );
check( ! str_contains( json_encode( $by_slug ), 'bob.secret' ), 'the login is not added to the map' );

check( array( 'anna@example.org' ) === $mentions->extract_mentions( 'see @anna@example.org' ), 'an e-mail login is not cut to another user' );
check( array( 'Józef' ) === $mentions->extract_mentions( 'ask @Józef' ), 'accented names are not cut' );
check( array( 'bob-secret' ) === $mentions->extract_mentions( 'こんにちは@bob-secretさん' ), 'Japanese text ends a mention' );

$participants = new Community_Tour_Tour_Participant_Service(
    new class() {
        public function get_tour( $id ) {
            global $wpdb;
            return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM wp_ct_tours WHERE id = %d', $id ), ARRAY_A );
        }
    }
);
$access = fn( $tour ) => Community_Tour_Access_Policy_Service::resolve_user_access( $tour, get_current_user_id() ) + array();
$search = function( $user, array $params ) use ( $participants, $access ) {
    $GLOBALS['t']['current_user'] = $user;
    $GLOBALS['t']['rates'] = array();
    $result = $participants->search_users( new WP_REST_Request( $params ), $access );
    return is_wp_error( $result ) ? $result->data['status'] : $result->data;
};

check( 403 === $search( 4, array( 'q' => 'bo' ) ), 'a subscriber cannot search the site' );
$found = $search( 4, array( 'q' => '', 'tour_id' => 1 ) );
check( array( 2, 3, 5 ) === array_column( $found, 'id' ), 'on an open tour only its people are suggested' );
check( ! str_contains( json_encode( $found ), 'anna@' ) && ! str_contains( json_encode( $found ), 'bob.secret' ), 'no logins or addresses in results' );
check( array() === $search( 3, array( 'q' => 'secret.', 'tour_id' => 1 ) ) && array() === $search( 2, array( 'q' => 'example.org', 'tour_id' => 1 ) ), 'logins and addresses cannot be probed' );
check( 403 === $search( 4, array( 'q' => '', 'tour_id' => 2 ) ), 'an outsider cannot list a private tour' );
check( 403 === $search( 3, array( 'q' => 'sa', 'tour_id' => 2, 'scope' => 'manage' ) ), 'only editors search the whole site' );
check( array() === $search( 2, array( 'q' => 's' ) ), 'the site search needs two characters' );
check( array( 4 ) === array_column( $search( 2, array( 'q' => 'sara' ) ), 'id' ), 'an editor can pick anyone' );

$GLOBALS['t']['current_user'] = 2;
for ( $i = 0; $i < 61; $i++ ) {
    $last = $participants->search_users( new WP_REST_Request( array( 'q' => 'sa' ) ), $access );
}
check( is_wp_error( $last ) && 429 === $last->data['status'], 'searching is rate limited' );

echo "notify mentions and search: ok\n";
