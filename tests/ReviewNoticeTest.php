<?php
/**
 * Review / tips notice: timing and the "shown once, Maybe later once,
 * then never" rule (pure parts of Admin\ReviewNotice).
 *
 *   php tests/ReviewNoticeTest.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
$root = dirname( __DIR__ );

require $root . '/modules/admin/ReviewNotice.php';

use NeuralForms\Admin\ReviewNotice;

$passed = 0; $failed = 0;
function check( $label, $cond ) {
	global $passed, $failed;
	if ( $cond ) { $passed++; echo "PASS  $label\n"; } else { $failed++; echo "FAIL  $label\n"; }
}

$t0    = 1_700_000_000;
$day   = DAY_IN_SECONDS;
$fresh = array( 'activated' => $t0, 'snoozed' => 0, 'until' => 0, 'done' => false, 'subscribed' => false );

// Timing.
check( 'hidden right after activation', ! ReviewNotice::is_due( $fresh, $t0 ) );
check( 'hidden on day 6', ! ReviewNotice::is_due( $fresh, $t0 + 7 * $day - 1 ) );
check( 'shown from day 7', ReviewNotice::is_due( $fresh, $t0 + 7 * $day ) );

// Maybe later → 30 days → once more → never.
$now   = $t0 + 10 * $day;
$later = ReviewNotice::apply_choice( $fresh, 'later', $now );
check( 'first later snoozes', $later['snoozed'] === 1 && $later['until'] === $now + 30 * $day && ! $later['done'] );
check( 'hidden during snooze', ! ReviewNotice::is_due( $later, $now + 30 * $day - 1 ) );
check( 'shown again after 30 days', ReviewNotice::is_due( $later, $now + 30 * $day ) );
$again = ReviewNotice::apply_choice( $later, 'later', $now + 31 * $day );
check( 'second later (or X) ends it', $again['done'] && ! ReviewNotice::is_due( $again, $now + 400 * $day ) );

// Forever choices.
foreach ( array( 'done', 'never' ) as $choice ) {
	$s = ReviewNotice::apply_choice( $fresh, $choice, $now );
	check( "$choice hides forever", $s['done'] && ! ReviewNotice::is_due( $s, $now + 1000 * $day ) );
	$s = ReviewNotice::apply_choice( $later, $choice, $now );
	check( "$choice during the second showing hides forever", $s['done'] );
}

// Unknown choice changes nothing.
check( 'unknown choice refused', ReviewNotice::apply_choice( $fresh, 'subscribe', $now ) === null );
check( 'empty choice refused', ReviewNotice::apply_choice( $fresh, '', $now ) === null );

// Source guards: no request unless clicked, nonce + cap, escaping.
$src = file_get_contents( $root . '/modules/admin/ReviewNotice.php' );
check( 'one outgoing request, inside subscribe()', preg_match_all( '/wp_(safe_)?remote_(post|get|request|head)\(/', $src ) === 1
	&& strpos( $src, 'wp_remote_post(' ) > strpos( $src, 'private static function subscribe' ) );
check( 'ajax checks nonce first', strpos( $src, "check_ajax_referer( self::action(), 'nonce' )" ) !== false );
check( 'manage_options gate', strpos( $src, "const CAP         = 'manage_options'" ) !== false );
check( 'review link opens a new tab safely', strpos( $src, 'target="_blank" rel="noopener noreferrer"' ) !== false );
check( 'no pre-ticked checkbox', stripos( $src, 'type="checkbox"' ) === false && preg_match( '/<input[^>]*\schecked/', $src ) === 0 );

echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
