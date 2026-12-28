<?php
/**
 * How announcements travel: by e-mail, on the site and to phones.
 */

require __DIR__ . '/support/notify-bootstrap.php';

$GLOBALS['t']['network_push'] = array();
$GLOBALS['t']['bp'] = array();
$GLOBALS['t']['network_push_off'] = array( 4 );
function iarf_send_web_push( $user_id, $payload ) {
    $GLOBALS['t']['network_push'][ $user_id ][] = $payload;
    if ( ! empty( $GLOBALS['t']['while_pushing'] ) ) {
        $GLOBALS['t']['while_pushing']();
    }
    return true;
}
function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id, $context ) {
    check( array( 'push', 0, 'transactional' ) === array( $channel, $group_id, $context ), 'the Network is asked about its alerts' );
    return ! in_array( $user_id, $GLOBALS['t']['network_push_off'], true );
}
// User 8 looks after the group of the second tour, and is on no list of it.
function groups_get_group_admins( $group_id ) { return 27 === $group_id ? array( (object) array( 'user_id' => 8 ) ) : array(); }
function groups_is_user_admin( $user_id, $group_id ) { return 27 === (int) $group_id && 8 === (int) $user_id; }
function groups_is_user_member( $user_id, $group_id ) { return groups_is_user_admin( $user_id, $group_id ); }
function bp_notifications_add_notification( $notice ) { $GLOBALS['t']['bp'][] = $notice; return true; }

foreach ( range( 1, 8 ) as $id ) {
    add_user( $id, "user{$id}", "user{$id}" );
}
$wpdb->insert( 'wp_ct_tours', array( 'id' => 1, 'name' => 'Japan', 'visibility' => 'participants_only', 'allowed_editors' => '2,3', 'allowed_participants' => '3,4,5,6,99' ) );
$wpdb->insert( 'wp_ct_user_notification_settings', array( 'user_id' => 6, 'notify_announcements' => 0 ) );
$recipients = new Community_Tour_Notification_Recipient_Service();
$jobs = fn() => run_cron( Community_Tour_Notification_Service::MENTION_FANOUT_HOOK, array( 'Community_Tour_Notification_Service', 'process_mention_fanout_job' ) );
$announce = fn( $message, $until = 0, $author = 2 ) => Community_Tour_Announcement_Service::add( 1, $author, $message, $until, 'participants' );
$mailed_to = fn() => array_column( $GLOBALS['t']['mail'], 'to' );
$start_over = function() {
    $GLOBALS['t'] = array( 'mail' => array(), 'cron' => array(), 'network_push' => array(), 'bp' => array(), 'rates' => array(), 'mail_works' => true, 'while_pushing' => null ) + $GLOBALS['t'];
};

check( array( 3, 4, 5 ) === $recipients->get_announcement_recipients( 1, 2 ), 'everybody on the tour, once, but not the author, a deleted account or whoever switched it off' );
$wpdb->insert( 'wp_ct_tours', array( 'id' => 2, 'name' => 'Group tour', 'visibility' => 'participants_only', 'allowed_editors' => '2', 'allowed_participants' => '4', 'bp_integration' => 1, 'bp_group_id' => 27, 'participant_mode' => 'select_users' ) );
check( array( 2, 8 ) === $recipients->get_announcement_recipients( 2, 4 ) && $recipients->should_be_told( 8, $announce_in_group = Community_Tour_Announcement_Service::add( 2, 4, 'For the organisers', 0, 'participants' )['id'] ), 'whoever looks after the group of the tour gets it too' );
Community_Tour_Announcement_Service::delete( 2, $announce_in_group );
$jobs();
$start_over();

$message = "The coach leaves at 08:30, not 09:00 & <not> later.\nMeet at https://maps.example.test/?q=1%2C2";
$sent = $announce( $message );
check( 3 === $sent['recipients'] && $message === $sent['message'] && 'User2' === $sent['author_name'], 'the author hears how many people get it' );
check( array() === $GLOBALS['t']['mail'], 'without waiting for the mail server' );
$jobs();
check( array( 'u3@example.test', 'u4@example.test', 'u5@example.test' ) === $mailed_to(), 'one mail each' );
$mail = $GLOBALS['t']['mail'][0];
check( 'Japan: The coach leaves at 08:30, not 09:00 & <not> later. Meet at...' === $mail['subject'], 'the subject says what it is about: ' . $mail['subject'] );
check( str_contains( $mail['message'], '08:30, not 09:00 &amp; &lt;not&gt; later.<br />' ) && str_contains( $mail['message'], 'User2 wrote to everybody on the tour:' ), 'the mail has the whole text, escaped' );
check( str_contains( $mail['message'], '<a href="https://maps.example.test/?q=1%2C2">' ), 'links can be followed' );
check( str_contains( implode( "\n", $mail['headers'] ), 'k=notify_announcements' ), 'and it can be switched off' );
check( array( 3, 4, 5 ) === array_column( $GLOBALS['t']['bp'], 'user_id' ) && array( 'announcement' ) === array_values( array_unique( array_column( $GLOBALS['t']['bp'], 'component_action' ) ) ), 'each finds a notice on the site' );
check( array( 3, 5 ) === array_keys( $GLOBALS['t']['network_push'] ), 'phones are told through the Network, unless its member does not want that' );
$first = $GLOBALS['t']['network_push'][3][0];
check( array( 'Japan', $message, 'https://example.test/tour/tour/?view=tour&tab=overview' ) === array( $first['title'], $first['body'], $first['url'] ), 'with the tour, the text and the way there' );
check( 0 === $jobs(), 'and that is all' );

// A correction makes a sound of its own, and does not only replace the first one.
$announce( 'At 08:45 after all' );
$jobs();
check( $first['tag'] !== $GLOBALS['t']['network_push'][3][1]['tag'], 'two announcements are two alerts' );

// A second click, or a phone that got no answer.
$start_over();
$once = $announce( 'Lunch is at noon' );
$twice = $announce( ' Lunch is at noon ' );
check( $once === $twice && 1 === $jobs() && 3 === count( $GLOBALS['t']['mail'] ), 'the same text again is not sent twice' );
check( $once['id'] !== $announce( 'Lunch is at noon', 0, 3 )['id'], 'somebody else may say the same' );
check( $once['id'] === $announce( 'Lunch is at noon' )['id'], 'also when somebody else wrote in between' );
$other = Community_Tour_Announcement_Service::add( 1, 2, 'Lunch is at noon', 0, 'everyone' );
check( is_wp_error( $other ) && 'announced_already' === $other->get_error_code(), 'nobody hears "sent" when the new settings were not taken' );
$wpdb->query( "UPDATE wp_ct_announcements SET created_at = '2020-01-01 00:00:00'" );
check( $once['id'] !== $announce( 'Lunch is at noon' )['id'], 'and tomorrow so may the author' );
$jobs();

// Deleted, or over, before everybody has been told.
$start_over();
$wrong = $announce( 'Wrong day' );
Community_Tour_Announcement_Service::delete( 1, $wrong['id'] );
$late = $announce( 'Boat at ten', time() + 60 );
$wpdb->query( "UPDATE wp_ct_announcements SET pinned_until = '2020-01-01 00:00:00' WHERE id = {$late['id']}" );
$jobs();
check( array() === $GLOBALS['t']['mail'] && array() === $GLOBALS['t']['bp'] && array() === $GLOBALS['t']['network_push'], 'nobody is told what no longer holds' );
check( 0 === $jobs(), 'and the jobs are gone' );

$start_over();
$deleted = $announce( 'Never mind' );
$GLOBALS['t']['while_pushing'] = static fn() => Community_Tour_Announcement_Service::delete( 1, $deleted['id'] );
$jobs();
check( array( 3 ) === array_keys( $GLOBALS['t']['network_push'] ) && array() === $GLOBALS['t']['mail'] && array() === $GLOBALS['t']['bp'], 'one deleted while a phone is told goes no further' );

// Nor is a failed mail tried again for somebody who has left the tour or switched announcements off.
$start_over();
$announce( 'Last call' );
$GLOBALS['t']['mail_works'] = false;
$jobs();
$GLOBALS['t']['mail_works'] = true;
$wpdb->update( 'wp_ct_tours', array( 'allowed_participants' => '3,5,6,99' ), array( 'id' => 1 ) );
$wpdb->insert( 'wp_ct_user_notification_settings', array( 'user_id' => 5, 'notify_announcements' => 0 ) );
$jobs();
check( array( 'u3@example.test' ) === $mailed_to(), 'the second try reaches only who still should hear it' );
$wpdb->delete( 'wp_ct_user_notification_settings', array( 'user_id' => 5 ) );
$wpdb->update( 'wp_ct_tours', array( 'allowed_participants' => '3,4,5,6,99' ), array( 'id' => 1 ) );

// A mail that fails is tried again only while the announcement stands.
foreach ( array( 3 => false, 0 => true ) as $expected => $delete ) {
    $start_over();
    $failing = $announce( "Try {$expected}" );
    $GLOBALS['t']['mail_works'] = false;
    $jobs();
    $GLOBALS['t']['mail_works'] = true;
    if ( $delete ) {
        Community_Tour_Announcement_Service::delete( 1, $failing['id'] );
    }
    check( 3 === $jobs() && $expected === count( $GLOBALS['t']['mail'] ), "{$expected} mails on the second try" );
}

// Many people: the rest follow in the next runs, and a run that dies leaves out nobody.
$start_over();
foreach ( range( 100, 159 ) as $id ) {
    add_user( $id, "user{$id}", "user{$id}" );
}
$wpdb->update( 'wp_ct_tours', array( 'allowed_participants' => implode( ',', range( 100, 159 ) ), 'allowed_editors' => '2' ), array( 'id' => 1 ) );
$announce( 'For sixty people' );
$GLOBALS['t']['mail_works'] = 'dies';
try {
    $jobs();
    check( false, 'the run dies' );
} catch ( RuntimeException $error ) {
    $start_over();
}
$wpdb->query( "DELETE FROM wp_options WHERE option_name LIKE 'ct_notify_lock_%'" ); // Five minutes later.
sync_job_options();
Community_Tour_Notification_Service::sweep();
for ( $runs = 0; $jobs() > 0; $runs++ ) {
    check( $runs < 5, 'the job ends' );
}
check( 3 === $runs && 60 === count( array_unique( $mailed_to() ) ) && 60 === count( $GLOBALS['t']['mail'] ), 'sixty people in three runs, each once' );

// A device registered with the tours themselves gets the alert from here, and not twice.
$start_over();
$wpdb->update( 'wp_ct_tours', array( 'allowed_participants' => '3,5' ), array( 'id' => 1 ) );
$wpdb->insert( 'wp_ct_push_subscriptions', array( 'user_id' => 3, 'endpoint' => 'https://push.example.test/3' ) );
update_option( 'ct_vapid_public_key', 'public' );
update_option( 'ct_vapid_private_key', 'private' );
$tours_push = new class() {
    public $gone = false;
    public $sent = 0;
    public function send_push_notification( $user_id ) {
        $this->sent++;
        if ( $this->gone ) {
            Community_Tour_Push_Service::delete_user_subscriptions( $user_id );
        }
        return array();
    }
};
$tell = static function() use ( $recipients, $tours_push ) {
    ( new Community_Tour_Notification_Delivery_Service( $recipients, $tours_push ) )->send_push_notification( 3, 'Japan', 'Phones', 'https://example.test/', array(), true );
    return count( $GLOBALS['t']['network_push'][3] ?? array() );
};
check( 0 === $tell() && 1 === $tours_push->sent, 'nobody gets two alerts' );
delete_option( 'ct_vapid_private_key' );
check( 1 === $tell(), 'without keys the tours reach nobody, so the Network does it' );
update_option( 'ct_vapid_private_key', 'private' );
$tours_push->gone = true;
check( 2 === $tell(), 'so it does when the only device turns out to be gone' );

echo "Announcement delivery tests passed.\n";
