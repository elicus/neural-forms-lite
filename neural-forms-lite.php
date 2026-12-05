<?php
/**
 * Plugin Name:       Neural Forms Lite
 * Plugin URI:        https://neuralforms.ai
 * Description:       A modern lead inbox for WordPress. Build forms, triage submissions, and let AI summarize and draft replies for you. Upgrade to Neural Forms Pro for Divi 5, spam detection, and advanced AI tools.
 * Version:           1.3.0
 * Requires at least: 6.8
 * Requires PHP:      7.4
 * Author:            Elicus
 * Author URI:        https://elicus.com
 * License:           GPL-2.0-or-later
 * Text Domain:       neural-forms-lite
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

// --- Constants -----------------------------------------------------------
//
// NEURAL_FORMS_LITE_VERSION is the canonical Lite version for add-ons
// (e.g. Neural Forms Pro) to check against. NEURAL_FORMS_VERSION is kept
// as an alias so existing internal usages - enqueue versions, X-NeuralForms-Version
// headers, etc. - continue to work without a sweeping rename.

define( 'NEURAL_FORMS_LITE_VERSION', '1.3.0' );
define( 'NEURAL_FORMS_VERSION', NEURAL_FORMS_LITE_VERSION );
define( 'NEURAL_FORMS_DB_VERSION', '1.3.1' );
define( 'NEURAL_FORMS_CAP_MANAGE_FORMS', 'neural_forms_manage_forms' );
define( 'NEURAL_FORMS_FILE', __FILE__ );
define( 'NEURAL_FORMS_PATH', plugin_dir_path( __FILE__ ) );  // trailing slash
define( 'NEURAL_FORMS_URL', plugin_dir_url( __FILE__ ) );   // trailing slash
define( 'NEURAL_FORMS_BASENAME', plugin_basename( __FILE__ ) );

// --- Autoloader ----------------------------------------------------------

require_once NEURAL_FORMS_PATH . 'includes/class-autoloader.php';
NeuralForms_Autoloader::register();

// --- Activation / Deactivation hooks ------------------------------------
// These run before the main class boots so that DB setup happens first.

register_activation_hook( NEURAL_FORMS_FILE, array( 'NeuralForms\Activator', 'activate' ) );
register_deactivation_hook( NEURAL_FORMS_FILE, array( 'NeuralForms\Deactivator', 'deactivate' ) );

// --- Elicus notices (email sign-up + review request) --------------------
// Shared library, copied unchanged from elicus/elicus-product-notices. It
// only shows on the screens below, and only sends anything when an admin
// ticks the boxes and presses Subscribe. Pro registers the same screens.

require_once __DIR__ . '/includes/elicus-notices/bootstrap.php';

// Registered on after_setup_theme (the library reads registrations at priority 1)
// so the translated strings are not loaded before WordPress allows it.
add_action(
	'after_setup_theme',
	function () {
		elicus_notices_register(
			array(
				'slug'        => 'neural-forms-lite',
				'name'        => 'Neural Forms',
				'brand'       => 'Neural Forms',
				'family'      => 'neural-forms',
				'screens'     => array(
					'toplevel_page_neural-forms',
					'neural-forms_page_neural-forms-entries',
					'neural-forms_page_neural-forms-quotes',
					'neural-forms_page_neural-forms-payments',
					'neural-forms_page_neural-forms-results',
					'neural-forms_page_neural-forms-stats',
					'neural-forms_page_neural-forms-integrations',
					'neural-forms_page_neural-forms-settings',
					'neural-forms_page_neural-forms-migration',
				),
				'privacy_url' => 'https://neuralforms.ai/privacy-policy/',
				'review'      => 'https://wordpress.org/support/plugin/neural-forms-lite/reviews/#new-post',
				'together'    => true, // sign-up and review request on the same page when both are due
				'strings'     => array(
					'email_heading'  => __( 'Get product news by email', 'neural-forms-lite' ),
					'email_text'     => __( 'Tips, new features and offers for the products you use. We send a confirmation email first.', 'neural-forms-lite' ),
					/* translators: %s: brand name */
					'brand_label'    => __( '%s product news', 'neural-forms-lite' ),
					'consent'        => __( 'Yes, email me. I can unsubscribe at any time.', 'neural-forms-lite' ),
					'privacy'        => __( 'Privacy policy', 'neural-forms-lite' ),
					'email'          => __( 'Email address', 'neural-forms-lite' ),
					'subscribe'      => __( 'Subscribe', 'neural-forms-lite' ),
					'later'          => __( 'Not now', 'neural-forms-lite' ),
					'never'          => __( 'No thanks', 'neural-forms-lite' ),
					/* translators: %s: product name */
					'review_heading' => __( 'Enjoying %s?', 'neural-forms-lite' ),
					'review_text'    => __( 'If it is useful to you, a short review helps other people find it.', 'neural-forms-lite' ),
					'review_go'      => __( 'Leave a review', 'neural-forms-lite' ),
					'review_later'   => __( 'Maybe later', 'neural-forms-lite' ),
					'review_done'    => __( 'I already did', 'neural-forms-lite' ),
					'close'          => __( 'Dismiss this notice.', 'neural-forms-lite' ),
				),
			)
		);
	},
	0
);

// --- Boot ----------------------------------------------------------------

function neural_forms(): NeuralForms\NeuralForms {
	return NeuralForms\NeuralForms::instance();
}

add_action( 'plugins_loaded', 'neural_forms' );
