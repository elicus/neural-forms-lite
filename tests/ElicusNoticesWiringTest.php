<?php
/**
 * The shared Elicus notices library (includes/elicus-notices, copied
 * unchanged from elicus/elicus-product-notices) is wired the way its
 * product file and RULES.md require, in Lite and (when present) Pro.
 *
 *   php tests/ElicusNoticesWiringTest.php
 */
$root = dirname( __DIR__ );
$pro  = dirname( $root ) . '/neural-forms-pro';

$passed = 0; $failed = 0;
function check( $label, $cond ) {
	global $passed, $failed;
	if ( $cond ) { $passed++; echo "PASS  $label\n"; } else { $failed++; echo "FAIL  $label\n"; }
}

$lib = $root . '/includes/elicus-notices/class-elicus-notices.php';
check( 'library present', is_file( $lib ) && is_file( $root . '/includes/elicus-notices/bootstrap.php' ) );
$src = (string) file_get_contents( $lib );
check( 'library posts to the subscribe API', strpos( $src, "const API    = 'https://subscribe.elicus.com/v1';" ) !== false );
check( 'library hooks admin_notices', strpos( $src, "add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );" ) !== false );

$screens = array(
	'toplevel_page_neural-forms',
	'neural-forms_page_neural-forms-entries',
	'neural-forms_page_neural-forms-quotes',
	'neural-forms_page_neural-forms-payments',
	'neural-forms_page_neural-forms-results',
	'neural-forms_page_neural-forms-stats',
	'neural-forms_page_neural-forms-integrations',
	'neural-forms_page_neural-forms-settings',
	'neural-forms_page_neural-forms-migration',
);

$main = (string) file_get_contents( $root . '/neural-forms-lite.php' );
check( 'Lite requires the bootstrap at top level', preg_match( "/^require_once __DIR__ \. '\/includes\/elicus-notices\/bootstrap\.php';$/m", $main ) === 1 );
check( 'Lite registers on after_setup_theme before the library boots', preg_match( "/add_action\(\s*'after_setup_theme',\s*function \(\) \{\s*elicus_notices_register\(.*?\},\s*0\s*\);/s", $main ) === 1 );
check( "Lite slug / brand / family", strpos( $main, "'slug'        => 'neural-forms-lite'" ) && strpos( $main, "'brand'       => 'Neural Forms'" ) && strpos( $main, "'family'      => 'neural-forms'" ) );
check( 'Lite review link is the plain WordPress.org one', strpos( $main, "'review'      => 'https://wordpress.org/support/plugin/neural-forms-lite/reviews/#new-post'" ) !== false );
check( 'Lite shows sign-up and review together', strpos( $main, "'together'    => true," ) !== false );
check( 'library is 1.1.0 or newer (has together)', strpos( $src, "'together'    => false," ) !== false );
check( 'no rating is pre-selected', ! preg_match( '/[?&]rate=|filter=5|(5|five)[- ]?stars?/i', $main ) );
foreach ( $screens as $id ) {
	check( "Lite screen $id", strpos( $main, "'$id'" ) !== false );
}
preg_match( "/'screens'\s*=>\s*array\((.*?)\),/s", $main, $sm );
check( 'deactivation pages are not notice screens', isset( $sm[1] ) && strpos( $sm[1], 'deactivation' ) === false && substr_count( $sm[1], "'" ) === 2 * count( $screens ) );
check( 'strings use the Lite text domain only', substr_count( $main, "'neural-forms-lite' )" ) >= 14 && strpos( $main, "'neural-forms-pro' )" ) === false );

$panel = (string) file_get_contents( $root . '/modules/admin/AdminPanel.php' );
$rm    = strpos( $panel, "remove_all_actions( 'admin_notices' );" );
$add   = strpos( $panel, "add_action( 'admin_notices', array( 'Elicus_Notices', 'admin_notices' ) );" );
check( 'notice suppression keeps the Elicus notice', $rm !== false && $add !== false && $add > $rm );

$un = (string) file_get_contents( $root . '/uninstall.php' );
check( 'uninstall never deletes the shared elicus_notices option', strpos( $un, 'elicus_notices' ) === false );
check( 'old ReviewNotice is gone', ! is_file( $root . '/modules/admin/ReviewNotice.php' ) && strpos( (string) file_get_contents( $root . '/includes/class-neuralforms.php' ), 'ReviewNotice' ) === false );

$readme = (string) file_get_contents( $root . '/readme.txt' );
check( 'readme discloses the sign-up (External services)', strpos( $readme, 'https://subscribe.elicus.com/v1' ) !== false && strpos( $readme, 'nf/v1/subscribe' ) === false );

if ( is_dir( $pro ) ) {
	check( 'Pro ships the same library copy', is_file( $pro . '/includes/elicus-notices/class-elicus-notices.php' ) && md5_file( $pro . '/includes/elicus-notices/class-elicus-notices.php' ) === md5_file( $lib ) && md5_file( $pro . '/includes/elicus-notices/bootstrap.php' ) === md5_file( $root . '/includes/elicus-notices/bootstrap.php' ) );
	$pm = (string) file_get_contents( $pro . '/neural-forms-pro.php' );
	check( 'Pro registers on after_setup_theme', preg_match( "/add_action\(\s*'after_setup_theme',\s*function \(\) \{\s*elicus_notices_register\(.*?\},\s*0\s*\);/s", $pm ) === 1 );
	check( 'Pro slug / family, no review link', strpos( $pm, "'slug'        => 'neural-forms-pro'" ) && strpos( $pm, "'family'      => 'neural-forms'" ) && strpos( $pm, "'review'" ) === false );
	$all = true;
	foreach ( $screens as $id ) { $all = $all && strpos( $pm, "'$id'" ) !== false; }
	check( 'Pro registers the same screens', $all );
	check( 'Pro readme discloses the sign-up', strpos( (string) file_get_contents( $pro . '/readme.txt' ), 'https://subscribe.elicus.com/v1' ) !== false );
}

echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
