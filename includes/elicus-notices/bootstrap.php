<?php
/**
 * Elicus Notices: shared loader.
 *
 * Copy the whole elicus-notices folder into each product unchanged and require this file
 * at top level of the plugin's main file or the theme's functions.php (not inside a hook).
 * When several Elicus products ship a copy, the newest copy runs, once.
 *
 * @package Elicus_Notices
 * @version 1.1.0
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

$elicus_notices_copy_version = '1.1.0';

if ( ! isset( $GLOBALS['elicus_notices_copies'] ) ) {
	$GLOBALS['elicus_notices_copies']  = array();
	$GLOBALS['elicus_notices_products'] = array();
}
if ( ! isset( $GLOBALS['elicus_notices_copies'][ $elicus_notices_copy_version ] ) ) {
	$GLOBALS['elicus_notices_copies'][ $elicus_notices_copy_version ] = __DIR__;
}
unset( $elicus_notices_copy_version );

if ( ! function_exists( 'elicus_notices_register' ) ) {

	/**
	 * Register a product (plugin or theme). See README.md for the keys.
	 *
	 * @param array $args Product settings.
	 */
	function elicus_notices_register( array $args ) {
		$GLOBALS['elicus_notices_products'][] = $args;
	}

	/**
	 * Print the notice inside a product's own page, for products registered with
	 * 'placement' => 'inline' (themes). Prints nothing when nothing is due.
	 *
	 * @param string $slug Product slug.
	 */
	function elicus_notices_inline( $slug ) {
		if ( class_exists( 'Elicus_Notices' ) ) {
			Elicus_Notices::inline( (string) $slug );
		}
	}

	/**
	 * Load the newest copy once plugins and the active theme have registered.
	 * after_setup_theme runs after the theme's functions.php, so themes are included.
	 */
	function elicus_notices_boot() {
		$copies = $GLOBALS['elicus_notices_copies'];
		uksort( $copies, 'version_compare' );
		require_once end( $copies ) . '/class-elicus-notices.php';
		Elicus_Notices::boot( $GLOBALS['elicus_notices_products'] );
	}
	add_action( 'after_setup_theme', 'elicus_notices_boot', 1 );
}
