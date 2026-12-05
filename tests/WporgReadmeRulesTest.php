<?php
/**
 * WordPress.org review rules that closed WPMozo Blocks and Addons on
 * 2026-12-04 (see CLAUDE.md "WordPress.org review rules"):
 * readme External services + source sections, no steered review link,
 * Description within 2,200 words as WordPress.org counts it, a
 * direct-access guard in every shipped PHP file, no remote calls with
 * WordPress's default user agent where we promise no site data.
 *
 *   php tests/WporgReadmeRulesTest.php
 */
$root = dirname( __DIR__ );

$passed = 0; $failed = 0;
function check( $label, $cond ) {
	global $passed, $failed;
	if ( $cond ) { $passed++; echo "PASS  $label\n"; } else { $failed++; echo "FAIL  $label\n"; }
}

$readme = (string) file_get_contents( $root . '/readme.txt' );
preg_match_all( '/^==\s*(.+?)\s*==\s*$/m', $readme, $m );
$sections = array_map( 'strtolower', $m[1] );

check( 'top-level == External services == section', in_array( 'external services', $sections, true ) );
check( 'top-level source / build section', (bool) preg_grep( '/^source code/', $sections ) );
check( 'source section links the public repo', strpos( $readme, 'https://github.com/elicus/neural-forms-lite' ) !== false );
check( 'build steps name npm install + npm run build', strpos( $readme, '`npm install`' ) !== false && strpos( $readme, '`npm run build`' ) !== false );
check( 'source section names the real webpack config', strpos( $readme, 'webpack.split.config.js' ) !== false && is_file( $root . '/modules/admin/webpack.split.config.js' ) );
check( 'no stale build file names', strpos( $readme, 'build/index.js' ) === false );
check( 'no steered review link', ! preg_match( '/[?&]rate=\d|filter=5|(5|five)[- ]?stars?/i', $readme ) );

// Each service the code calls is disclosed.
foreach ( array( 'api.neuralforms.ai', 'templates.neuralforms.ai', 'Turnstile', 'hCaptcha', 'reCAPTCHA', 'Akismet', 'subscribe.elicus.com' ) as $svc ) {
	check( "External services mentions $svc", stripos( $readme, $svc ) !== false );
}

// Description words, WordPress.org style: Description + unknown sections.
$known = array( 'description', 'installation', 'frequently asked questions', 'faq', 'screenshots', 'changelog', 'change log', 'upgrade notice' );
$parts = preg_split( '/^==\s*(.+?)\s*==\s*$/m', $readme, -1, PREG_SPLIT_DELIM_CAPTURE );
$words = 0;
for ( $i = 1; $i < count( $parts ); $i += 2 ) {
	$name = strtolower( trim( $parts[ $i ] ) );
	if ( 'description' === $name || ! in_array( $name, $known, true ) ) {
		$t      = preg_replace( array( '/\[([^\]]*)\]\([^)]*\)/', '#https?://\S+#', '/[`*#=_>|-]/' ), array( '$1', ' ', ' ' ), $parts[ $i + 1 ] );
		$words += preg_match_all( "/[A-Za-z0-9][A-Za-z0-9'’.,\/:+()&%$]*/u", $t );
	}
}
check( "Description within 2,200 words ($words)", $words <= 2200 );

// Direct-access guard in every shipped PHP file (generated *.asset.php only return arrays).
$it      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
$missing = array();
foreach ( $it as $file ) {
	$rel = substr( $file->getPathname(), strlen( $root ) + 1 );
	if ( substr( $rel, -4 ) !== '.php' || preg_match( '#^(tests|bin|docs|\.git)/|node_modules/|^modules/admin/build/#', $rel ) ) {
		continue;
	}
	$head = (string) file_get_contents( $file->getPathname(), false, null, 0, 4000 );
	if ( ! preg_match( "/defined\(\s*'(ABSPATH|WP_UNINSTALL_PLUGIN)'\s*\)/", $head ) ) {
		$missing[] = $rel;
	}
}
check( 'every shipped PHP file has a direct-access guard' . ( $missing ? ': ' . implode( ', ', $missing ) : '' ), ! $missing );

// Requests we describe as carrying no site data must not use WordPress's default user agent.
foreach ( array( 'modules/templates/TemplateLibrary.php', 'modules/captcha/SiteverifyVerifier.php' ) as $f ) {
	check( "$f sets its own user agent", strpos( (string) file_get_contents( $root . '/' . $f ), "'user-agent'" ) !== false );
}

echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
