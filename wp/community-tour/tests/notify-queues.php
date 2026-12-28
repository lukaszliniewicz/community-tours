<?php

require __DIR__ . '/support/notify-bootstrap.php';

foreach ( range( 1, 6 ) as $id ) {
    add_user( $id, "user{$id}", "user{$id}" );
}
function get_group_stub() {}
function groups_get_group_members() { return array( 'members' => array( (object) array( 'ID' => 5 ), (object) array( 'ID' => 6 ) ) ); }
function groups_is_user_member() { return true; }
function groups_is_user_admin() { return false; }
$wpdb->insert( 'wp_ct_tours', array( 'id' => 1, 'allowed_participants' => '2,3', 'bp_integration' => 1, 'bp_group_id' => 9 ) );
$story = function( $id, $author, $content = 'Hello' ) use ( $wpdb ) {
    $wpdb->insert( 'wp_ct_stories', array( 'id' => $id, 'tour_id' => 1, 'user_id' => $author, 'content' => $content ) );
};
$service = new Community_Tour_Notification_Service();
$recipients = new Community_Tour_Notification_Recipient_Service();
$mailed_to = fn() => array_column( $GLOBALS['t']['mail'], 'to' );
$fanout = fn() => run_cron( Community_Tour_Notification_Service::NEW_STORY_FANOUT_HOOK, array( 'Community_Tour_Notification_Service', 'process_new_story_fanout_jobs' ) );
$jobs = fn() => run_cron( Community_Tour_Notification_Service::MENTION_FANOUT_HOOK, array( 'Community_Tour_Notification_Service', 'process_mention_fanout_job' ) );
$digests = function() use ( $wpdb ) {
    $wpdb->query( "UPDATE wp_ct_new_story_email_batches SET send_after = '2000-01-01 00:00:00' WHERE sent_at IS NULL" );
    run_cron( Community_Tour_Notification_Service::NEW_STORY_EMAIL_BATCH_HOOK, array( 'Community_Tour_Notification_Service', 'process_due_new_story_email_batches' ) );
    Community_Tour_Notification_Service::process_due_new_story_email_batches();
};

check( array( 2, 3 ) === $recipients->get_new_story_recipients( 1 ), 'hand-picked participants, not the whole group' );

// Over budget, the eleventh story waits instead of vanishing.
foreach ( range( 1, 11 ) as $id ) {
    $story( $id, 4 );
    $service->send_new_story_notifications( $id, 4 );
}
check( 11 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_ct_story_notification_jobs' ), 'every story is queued' );
for ( $i = 0; $i < 3; $i++ ) {
    Community_Tour_Notification_Service::process_new_story_fanout_jobs();
}
check( 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_ct_story_notification_jobs WHERE completed_at IS NULL' ), 'the story over budget is still waiting' );

// A digest is marked sent only once the mail is accepted.
$GLOBALS['t']['mail_works'] = false;
$digests();
check( 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_ct_new_story_email_batches WHERE sent_at IS NOT NULL' ), 'a failed digest stays pending' );
$GLOBALS['t']['mail_works'] = true;
$digests();
check( 2 === count( $GLOBALS['t']['mail'] ), 'and is sent on the next run, once per person' );
$digests();
check( 2 === count( $GLOBALS['t']['mail'] ), 'never twice' );
check( str_contains( implode( "\n", $GLOBALS['t']['mail'][0]['headers'] ), 'List-Unsubscribe-Post' ), 'mails can be unsubscribed from' );

// Likes wait in the queue, and a second like after unliking sends nothing more.
$like = function( $story_id, $user_id ) use ( $wpdb, $service ) {
    $wpdb->delete( 'wp_ct_story_likes', array( 'story_id' => $story_id, 'user_id' => $user_id ) );
    $wpdb->insert( 'wp_ct_story_likes', array( 'story_id' => $story_id, 'user_id' => $user_id ) );
    $service->send_like_notification( $story_id, $user_id );
};
$GLOBALS['t']['mail'] = array();
$like( 1, 2 );
check( array() === $GLOBALS['t']['mail'], 'the button does not wait for the mail server' );
$jobs();
$like( 1, 2 );
$jobs();
check( array( 'u4@example.test' ) === $mailed_to(), 'one mail per liker and story, to the author' );
$like( 1, 4 );
check( 0 === $jobs(), 'nobody is told about their own like' );

// A like taken back before the queue runs is not announced, and does not count as announced.
$GLOBALS['t']['mail'] = array();
$like( 2, 3 );
$wpdb->delete( 'wp_ct_story_likes', array( 'story_id' => 2, 'user_id' => 3 ) );
$jobs();
check( array() === $GLOBALS['t']['mail'], 'a like taken back is not announced' );
$like( 2, 3 );
$jobs();
check( 1 === count( $GLOBALS['t']['mail'] ), 'liking again later is' );

// Replies reach the author of the story, unless the reply is gone by then.
$GLOBALS['t']['mail'] = array();
$reply = function( $id, $author ) use ( $wpdb, $service ) {
    $wpdb->insert( 'wp_ct_stories', array( 'id' => $id, 'tour_id' => 1, 'user_id' => $author, 'parent_id' => 1, 'content' => 'Well said' ) );
    $service->send_reply_notification( $id, $author );
};
$reply( 21, 2 );
$reply( 22, 3 );
$reply( 23, 4 );
$wpdb->delete( 'wp_ct_stories', array( 'id' => 22 ) );
check( 2 === $jobs(), 'an answer to oneself is not queued' );
check( array( 'u4@example.test' ) === $mailed_to(), 'the author hears about the reply that is still there' );
check( str_contains( $GLOBALS['t']['mail'][0]['message'], 'Well said' ) && str_contains( $GLOBALS['t']['mail'][0]['subject'], 'replied to your' ), 'with its text' );

// A run that dies while sending is repeated, and the mail still goes out.
$GLOBALS['t']['mail'] = array();
$like( 3, 2 );
$GLOBALS['t']['mail_works'] = 'dies';
try {
    $jobs();
    check( false, 'the run dies' );
} catch ( RuntimeException $error ) {
    $GLOBALS['t']['mail_works'] = true;
}
$wpdb->query( "DELETE FROM wp_options WHERE option_name LIKE 'ct_notify_lock_%'" ); // Five minutes later.
sync_job_options();
Community_Tour_Notification_Service::sweep();
$jobs();
check( 1 === count( $GLOBALS['t']['mail'] ), 'the like is announced after all' );

// A failed immediate mail is retried, three times at most.
$GLOBALS['t']['mail'] = array();
$GLOBALS['t']['cron'] = array();
$GLOBALS['t']['mail_works'] = false;
$like( 1, 3 );
$jobs();
check( 1 === $jobs(), 'a retry is queued' );
$GLOBALS['t']['mail_works'] = true;
$jobs();
check( array( 'u4@example.test' ) === $mailed_to(), 'and delivers' );
$GLOBALS['t']['mail_works'] = false;
$like( 1, 5 );
$jobs();
for ( $runs = 0; $jobs() > 0; $runs++ ) {
    check( $runs < 10, 'retries stop' );
}
check( 3 === $runs, 'three retries, then give up' );
$GLOBALS['t']['mail_works'] = true;

// The first report about a story reaches the organisers, whatever they switched off.
$GLOBALS['t']['mail'] = array();
$GLOBALS['t']['cron'] = array();
$GLOBALS['t']['rates'] = array();
$wpdb->update( 'wp_ct_tours', array( 'allowed_editors' => '4,5' ), array( 'id' => 1 ) );
foreach ( array( 4, 5 ) as $organiser ) {
    $wpdb->insert( 'wp_ct_user_notification_settings', array( 'user_id' => $organiser, 'notify_mentions' => 0, 'notify_likes' => 0, 'notify_new_story' => 0 ) );
}
$report = fn( $story_id, $user_id, $reason ) => Community_Tour_Story_Report_Service::add( $wpdb->get_row( "SELECT * FROM wp_ct_stories WHERE id = {$story_id}", ARRAY_A ), $user_id, $reason );
$report( 5, 2, 'This is <b>rude</b>' );
$report( 5, 3, 'I agree' );
check( array() === $GLOBALS['t']['mail'], 'whoever reports does not wait for the mail server' );
$jobs();
check( array( 'u4@example.test', 'u5@example.test' ) === $mailed_to(), 'each organiser gets one mail, although two people reported the story' );
check( str_contains( $GLOBALS['t']['mail'][1]['message'], 'User2 reported a story by User4' ) && str_contains( $GLOBALS['t']['mail'][1]['message'], 'This is rude' ), 'with the name and the reason' );
check( ! str_contains( $GLOBALS['t']['mail'][0]['message'], 'User2' ), 'the organiser who wrote the story does not learn who reported it' );
check( ! str_contains( implode( "\n", (array) $GLOBALS['t']['mail'][1]['headers'] ) . $GLOBALS['t']['mail'][1]['message'], 'nsubscribe' ), 'and there is nothing to unsubscribe from' );

$GLOBALS['t']['mail'] = array();
$report( 6, 5, 'Reported by an organiser' );
$report( 7, 0, 'Reported by a visitor' );
$wpdb->query( 'DELETE FROM wp_ct_story_reports WHERE story_id = 7' );
$jobs();
check( array( 'u4@example.test' ) === $mailed_to(), 'nobody hears of their own report, or of one that is settled already' );

$GLOBALS['t']['mail'] = array();
$wpdb->update( 'wp_ct_tours', array( 'allowed_editors' => '2', 'bp_integration' => 0 ), array( 'id' => 1 ) );
$report( 8, 2, 'By the only organiser' );
$jobs();
check( array( 'u1@example.test' ) === $mailed_to(), 'without another organiser the administrators hear of it' );

$GLOBALS['t']['mail'] = array();
$GLOBALS['t']['rates']['story_report_notice_visitor|tour:1'] = 5;
$report( 9, 0, 'One of very many' );
$jobs();
check( array() === $GLOBALS['t']['mail'] && 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_ct_story_reports WHERE story_id = 9' ), 'in a flood reports are kept without a mail' );
$report( 9, 3, 'A member agrees' );
$jobs();
check( array( 'u2@example.test' ) === $mailed_to() && str_contains( $GLOBALS['t']['mail'][0]['message'], 'A member agrees' ), 'but visitors cannot keep a report of a member from the organisers' );

// An organiser is faster than the mail.
$GLOBALS['t']['mail'] = array();
$settle = fn( $story_id ) => Community_Tour_Story_Report_Service::delete_for_stories( array( $story_id ) );
$settle( 9 );
$report( 9, 3, 'First' );
$settle( 9 );
$report( 9, 4, 'Second' );
$jobs();
check( 1 === count( $GLOBALS['t']['mail'] ) && str_contains( $GLOBALS['t']['mail'][0]['message'], 'User4 reported' ) && str_contains( $GLOBALS['t']['mail'][0]['message'], 'Second' ), 'only the report that is still open is announced, with its own name' );
$GLOBALS['t']['mail'] = array();
$settle( 9 );
$GLOBALS['t']['mail_works'] = false;
$report( 9, 3, 'Lost in the post' );
$jobs();
$GLOBALS['t']['mail_works'] = true;
$settle( 9 );
check( 1 === $jobs() && 0 === $jobs() && array() === $GLOBALS['t']['mail'], 'and a mail that failed is not tried again once the report is settled' );

// Mention jobs survive a lost event, wait over budget, and keep Japanese whole.
$GLOBALS['t']['mail'] = array();
$GLOBALS['t']['cron'] = array();
$GLOBALS['t']['current_user'] = 4;
$text = str_repeat( 'a', 2 ) . str_repeat( '日本', 400 );
$GLOBALS['t']['rates']['mention_notification_fanout_tour|tour:1'] = 20;
$service->send_mention_notifications( array( 'user2' ), 1, 0, 1, $text );
$jobs();
check( array() === $GLOBALS['t']['mail'], 'over budget nothing is sent yet' );
$GLOBALS['t']['cron'] = array(); // The event is lost.
$GLOBALS['t']['rates'] = array();
sync_job_options();
Community_Tour_Notification_Service::sweep();
$jobs();
check( array( 'u2@example.test' ) === $mailed_to(), 'the sweep brings the job back' );
check( str_contains( $GLOBALS['t']['mail'][0]['message'], '日本...' ) || str_contains( $GLOBALS['t']['mail'][0]['message'], '日...' ), 'a long Japanese excerpt is not blanked' );
check( 0 === $jobs() && array() === preg_grep( '/^ct_notify_job_/', array_keys( $GLOBALS['t']['options'] ) ), 'finished jobs are removed' );

// An event queued by 1.2.3 carries the whole payload and still works.
$GLOBALS['t']['mail'] = array();
Community_Tour_Notification_Service::process_mention_fanout_job(
    array( 'action' => 'new_mention', 'actor_id' => 4, 'tour_id' => 1, 'story_id' => 1, 'recipient_ids' => array( 3 ), 'cursor' => 0, 'full_text' => 'Hi' )
);
check( array( 'u3@example.test' ) === $mailed_to(), 'old events are delivered' );

// The unsubscribe link is bound to one person and one kind of mail.
$url = Community_Tour_Notification_Unsubscribe::get_url( 2, 'notify_mentions' );
parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
check( false === Community_Tour_Notification_Unsubscribe::unsubscribe( 3, 'notify_mentions', $query['s'] ), 'a signature cannot be moved to another account' );
check( Community_Tour_Notification_Unsubscribe::unsubscribe( 2, 'notify_mentions', $query['s'] ), 'the link works' );
check( ! $recipients->wants_notification( 2, 'new_mention' ) && $recipients->wants_notification( 2, 'story_like' ), 'only that kind is switched off' );

echo "notify queues: ok\n";
