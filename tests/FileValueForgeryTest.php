<?php
/**
 * A file field's value may only come from a real upload: the request body
 * cannot point a submission at an existing attachment (which create_post
 * would then publish as a featured image).
 *
 *   php tests/FileValueForgeryTest.php
 */
$root = dirname( __DIR__ );
$src  = file_get_contents( $root . '/modules/rest/Endpoints/SubmitEndpoint.php' );

$passed = 0; $failed = 0;
function check( $label, $cond ) {
	global $passed, $failed;
	if ( $cond ) { $passed++; echo "PASS  $label\n"; } else { $failed++; echo "FAIL  $label\n"; }
}

if ( ! preg_match( '/public static function strip_client_file_values\(.+?\n\t\}/s', $src, $m ) ) {
	echo "FAIL  could not extract strip_client_file_values()\n";
	exit( 1 );
}
eval( 'final class Stripper { ' . $m[0] . ' }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test harness

$schema = array(
	array( 'id' => 'name', 'type' => 'text' ),
	array( 'id' => 'cv', 'type' => 'file' ),
	array( 'id' => 'docs', 'type' => 'repeater', 'fields' => array(
		array( 'id' => 'label', 'type' => 'text' ),
		array( 'id' => 'scan', 'type' => 'file' ),
	) ),
);
$forged = array( 'attachment_id' => 123, 'url' => 'https://evil.test/x.png', 'filename' => 'x.png' );
$body   = array(
	'name' => 'Ann',
	'cv'   => $forged,
	'docs' => array( array( 'label' => 'a', 'scan' => $forged ), array( 'label' => 'b' ), 'junk' ),
	'other' => 'kept',
);
$out = Stripper::strip_client_file_values( $schema, $body );

check( 'top-level file value dropped', ! array_key_exists( 'cv', $out ) );
check( 'repeater file child dropped', ! array_key_exists( 'scan', $out['docs'][0] ) );
check( 'repeater text kept', $out['docs'][0]['label'] === 'a' && $out['docs'][1]['label'] === 'b' );
check( 'non-array repeater rows left alone', $out['docs'][2] === 'junk' );
check( 'other fields untouched', $out['name'] === 'Ann' && $out['other'] === 'kept' );
check( 'empty body fine', Stripper::strip_client_file_values( $schema, array() ) === array() );
check( 'runs before the upload pass', strpos( $src, 'self::strip_client_file_values( $schema_fields_pre, $raw_body )' ) < strpos( $src, '$this->process_file_fields( $schema_fields_pre, $raw_body )' ) );

$ps = file_get_contents( $root . '/modules/submissions/PostSubmission.php' );
check( 'featured image only from a private, unattached upload', strpos( $ps, "get_post_status( \$att ) === 'private' && (int) wp_get_post_parent_id( \$att ) === 0" ) !== false );

echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
