<?php
namespace NeuralForms\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Neural Forms admin menu and enqueues assets.
 *
 * Each page renders a single <div id="neural-forms-app"> mount point.
 * The React app (Step 7) handles all routing and UI from there.
 *
 * Assets are enqueued only on Neural Forms pages - never on unrelated
 * WP admin screens.
 */
class AdminPanel {

	/** Slug of the top-level menu item. Used to detect Neural Forms pages. */
	const MENU_SLUG = 'neural-forms';

	/**
	 * Maps WP page slugs to clean screen identifiers passed to the React app.
	 * The first entry is also the default - no magic string needed anywhere.
	 */
	const SCREENS = array(
		'neural-forms'              => 'forms',
		'neural-forms-entries'      => 'entries',
		'neural-forms-stats'        => 'stats',
		'neural-forms-settings'     => 'settings',
		'neural-forms-migration'    => 'migration',
		'neural-forms-results'      => 'results',
		// 1.1.0: Integrations page (HubSpot / WhatsApp / Mailchimp /
		// Google Forms / …). Lite ships the shell + a locked Pro
		// upsell card; Pro flips Capabilities::INTEGRATIONS true to
		// unlock the provider tabs (which still show "Coming soon"
		// until the actual provider work ships).
		'neural-forms-integrations' => 'integrations',
		// 1.2.0 part B: quote branding / numbering (own page, not Settings).
		'neural-forms-quotes'       => 'quotes',
		'neural-forms-payments'     => 'payments',
	);

	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'in_admin_header', array( self::class, 'suppress_third_party_notices' ), 1000 );
		// Add a "Neural Form" entry to the admin bar +New menu (both
		// front-end and back-end), parity with Post / Page / Media so
		// builders can start a new form from any screen.
		add_action( 'admin_bar_menu', array( self::class, 'register_admin_bar_new_node' ), 80 );
	}

	/**
	 * Register a "Neural Forms" item under the admin bar's "+ New" menu.
	 *
	 * Clicking lands on the Forms screen with `?new=1` which the
	 * Forms-list bundle reads as a "open new form builder immediately"
	 * signal. Capability-gated to the same cap that owns the menu
	 * registration so users without form-management rights don't see
	 * an orphan entry that 403s on click.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar
	 * @return void
	 */
	public static function register_admin_bar_new_node( $wp_admin_bar ): void {
		if ( ! ( $wp_admin_bar instanceof \WP_Admin_Bar ) ) {
			return;
		}
		if ( ! current_user_can( NEURAL_FORMS_CAP_MANAGE_FORMS ) ) {
			return;
		}
		$wp_admin_bar->add_node(
			array(
				'parent' => 'new-content',
				'id'     => 'new-neural-form',
				'title'  => __( 'Neural Forms', 'neural-forms-lite' ),
				'href'   => admin_url( 'admin.php?page=neural-forms&new=1' ),
			)
		);
	}

	/**
	 * Strip third-party admin_notices on Neural Forms screens so they don't
	 * crash into the React layout. Mirrors the pattern Yoast / Rank Math /
	 * Wordfence use on their own admin pages. We keep WordPress core notices
	 * (security updates, etc.) - only callbacks registered by *other* plugins
	 * are removed.
	 */
	public static function suppress_third_party_notices(): void {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || strpos( (string) $screen->id, 'neural-forms' ) === false ) {
			return;
		}
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		// The shared Elicus sign-up / review notice (includes/elicus-notices)
		// is ours and is meant for exactly these screens, so it stays.
		if ( class_exists( 'Elicus_Notices' ) ) {
			add_action( 'admin_notices', array( 'Elicus_Notices', 'admin_notices' ) );
		}
	}

	// Menus

	public static function register_menus(): void {
		// Top-level menu - slug 'neural-forms' so clicking the parent item
		// opens the Forms screen directly. MENU_SLUG is used by
		// is_neural_forms_page() for hook detection.
		add_menu_page(
			__( 'Neural Forms', 'neural-forms-lite' ),           // page <title>
			__( 'Neural Forms', 'neural-forms-lite' ),           // menu label
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms',                      // landing page = Forms
			array( self::class, 'render_page' ),
			'dashicons-feedback',
			30
		);

		// Submenu order is driven by the sequence of add_submenu_page()
		// calls below. Intentional ordering (Forms first, Import last):
		// Grouped by use case (owner request 2026-10-29): build → handle
		// leads and money → measure → connect and configure.
		// 1. Forms          ← landing page (matches the parent slug)
		// 2. Entries        ← submissions inbox (carries unread bubble)
		// 3. Business Details ← identity, logo, numbering, terms printed on quotes + invoices (slug stays neural-forms-quotes)
		// 4. Payments       ← every payment, invoices, refunds (1.2.0 part B)
		// 5. Analytics      ← form-level conversion / drop-off
		// 6. Stats          ← admin dashboard KPIs
		// 7. Integrations   ← provider config (Pro-gated, Lite shows shell)
		// 8. Settings       ← email / CAPTCHA / Cloud AI
		// 9. Import         ← CF7 migration, conditional on CF7 active
		//
		// Templates used to be its own submenu (slug 'neural-forms-templates')
		// in 1.1.0 — removed once the popup variant landed on the Forms list.
		// The library itself (catalog fetch + grid + import flow) still ships
		// as part of the forms bundle; the TemplateLibraryModal in Forms.js
		// opens it inline so users don't need to leave the page to start
		// from a template.

		// 1. Forms — WordPress auto-creates a first submenu item with
		// slug 'neural-forms'; we re-register it so the label is the
		// explicit "Forms" string instead of WP's auto-cloned parent
		// label.
		add_submenu_page(
			'neural-forms',
			__( 'Forms - Neural Forms', 'neural-forms-lite' ),
			__( 'Forms', 'neural-forms-lite' ),
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms',
			array( self::class, 'render_page' )
		);

		// 3. Entries. Match WP core's Plugins-update bubble: same
		// markup, same classes, so the existing admin CSS styles it
		// without any new rules.
		$unread_count  = self::unread_entries_count();
		$entries_label = __( 'Entries', 'neural-forms-lite' );
		if ( $unread_count > 0 ) {
			$entries_label .= sprintf(
				' <span class="awaiting-mod count-%1$d"><span class="pending-count">%2$s</span></span>',
				(int) $unread_count,
				esc_html( number_format_i18n( $unread_count ) )
			);
		}

		add_submenu_page(
			'neural-forms',
			__( 'Entries - Neural Forms', 'neural-forms-lite' ),
			$entries_label,
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms-entries',
			array( self::class, 'render_page' )
		);

		// 3. Quotes (1.2.0 part B): business details, numbering and terms
		// for quotes. Lite shows the menu with a Pro lock card; Pro flips
		// Capabilities::QUOTES.
		add_submenu_page(
			'neural-forms',
			__( 'Business Details - Neural Forms', 'neural-forms-lite' ),
			__( 'Business Details', 'neural-forms-lite' ),
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms-quotes',
			array( self::class, 'render_page' )
		);

		// 4. Payments (1.2.0 part B): every payment, invoices, refunds.
		add_submenu_page(
			'neural-forms',
			__( 'Payments - Neural Forms', 'neural-forms-lite' ),
			__( 'Payments', 'neural-forms-lite' ),
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms-payments',
			array( self::class, 'render_page' )
		);

		// 5. Analytics screen (1.1.0). Independent split bundle.
		// render_results_page() emits the #neural-forms-results-app root
		// that the analytics bundle mounts into; the rest of the screens
		// (Forms / Entries / Settings / Stats / Import) each have their
		// own per-screen bundle and mount under #neural-forms-app.
		//
		// The route slug stays `neural-forms-results` for backwards
		// compatibility with any deep links / bookmarks that already
		// exist in the wild — only the user-facing label moved from
		// "Results" to "Analytics".
		add_submenu_page(
			'neural-forms',
			__( 'Form Analytics - Neural Forms', 'neural-forms-lite' ),
			__( 'Analytics', 'neural-forms-lite' ),
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms-results',
			array( self::class, 'render_results_page' )
		);

		// 6. Stats.
		add_submenu_page(
			'neural-forms',
			__( 'Stats - Neural Forms', 'neural-forms-lite' ),
			__( 'Stats', 'neural-forms-lite' ),
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms-stats',
			array( self::class, 'render_page' )
		);

		// 7. Integrations (1.1.0). Lite always shows the menu entry;
		// the page renders in a locked Pro-upsell state when
		// Capabilities::INTEGRATIONS is false (default in Lite). Pro
		// flips the filter and the provider tabs become live.
		add_submenu_page(
			'neural-forms',
			__( 'Integrations - Neural Forms', 'neural-forms-lite' ),
			__( 'Integrations', 'neural-forms-lite' ),
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms-integrations',
			array( self::class, 'render_page' )
		);

		// 8. Settings.
		add_submenu_page(
			'neural-forms',
			__( 'Settings - Neural Forms', 'neural-forms-lite' ),
			__( 'Settings', 'neural-forms-lite' ),
			NEURAL_FORMS_CAP_MANAGE_FORMS,
			'neural-forms-settings',
			array( self::class, 'render_page' )
		);

		// Import is only useful when there's something to import from. CF7
		// is the only supported source today, so hide the menu entry on
		// sites that don't have it active.
		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( 'contact-form-7/wp-contact-form-7.php' ) ) {
			add_submenu_page(
				'neural-forms',
				__( 'Import - Neural Forms', 'neural-forms-lite' ),
				__( 'Import', 'neural-forms-lite' ),
				NEURAL_FORMS_CAP_MANAGE_FORMS,
				'neural-forms-migration',
				array( self::class, 'render_page' )
			);
		}
	}

	/**
	 * Unread (status='new') entry count across all forms, for the menu badge.
	 *
	 * Wrapped in try/catch so a DB hiccup during admin_menu (e.g. mid-upgrade
	 * before dbDelta has run) never fatals the menu - we just skip the badge.
	 */
	private static function unread_entries_count(): int {
		try {
			$counts = \NeuralForms\Storage\EntryRepository::count_by_view();
			return isset( $counts['unread'] ) ? (int) $counts['unread'] : 0;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	// Page renderer

	/**
	 * All Neural Forms pages share one render callback.
	 * The React app reads window.neuralFormsAdmin.screen - set by PHP - to decide
	 * which screen to show. It never parses the URL itself.
	 */
	public static function render_page(): void {
		?>
		<div class="wrap">
			<?php // WordPress moves admin notices to just after this; without it they land under the React page title. ?>
			<hr class="wp-header-end">
			<div id="neural-forms-app"></div>
		</div>
		<?php
	}

	/**
	 * Dedicated render callback for the Results / Analytics screen.
	 * Emits #neural-forms-results-app so the analytics bundle mounts
	 * into its own root, isolated from the per-screen bundles that
	 * mount under #neural-forms-app.
	 */
	public static function render_results_page(): void {
		$bundle_missing = ! file_exists( NEURAL_FORMS_PATH . 'modules/admin/build/results.js' );
		?>
		<div class="wrap">
			<?php // WordPress moves admin notices to just after this; without it they land under the React page title. ?>
			<hr class="wp-header-end">
			<?php if ( $bundle_missing ) : ?>
				<div class="notice notice-warning"><p>
					<strong><?php esc_html_e( 'Neural Forms: Results bundle not built.', 'neural-forms-lite' ); ?></strong>
					<?php esc_html_e( 'Run', 'neural-forms-lite' ); ?>
					<code>npm run build:results</code>
					<?php esc_html_e( 'inside modules/admin/ to enable this screen.', 'neural-forms-lite' ); ?>
				</p></div>
			<?php endif; ?>
			<div id="neural-forms-results-app"></div>
		</div>
		<?php
	}

	// Assets

	/**
	 * Enqueue the compiled admin bundle only on Neural Forms screens.
	 *
	 * $hook examples:
	 *   toplevel_page_neural-forms
	 *   neural-forms_page_neural-forms-entries
	 *   neural-forms_page_neural-forms-stats
	 *   neural-forms_page_neural-forms-settings
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( ! self::is_neural_forms_page( $hook ) ) {
			return;
		}

		$build_dir = NEURAL_FORMS_PATH . 'modules/admin/build/';
		$build_url = NEURAL_FORMS_URL . 'modules/admin/build/';

		// Results / Analytics screen — independent bundle mounted on
		// #neural-forms-results-app. Always short-circuit out of this
		// function for that screen, even when the bundle is missing,
		// so the per-screen bundles for Forms / Entries / etc. never
		// co-mount on a different root. The render callback shows a
		// graceful "missing bundle" notice instead.
		if ( self::is_results_screen() ) {
			if ( file_exists( $build_dir . 'results.js' ) ) {
				$asset_file = $build_dir . 'results.asset.php';
				$asset      = file_exists( $asset_file )
					? require $asset_file
					: array(
						'dependencies' => array(),
						'version'      => NEURAL_FORMS_VERSION,
					);

				// Defensive: results.asset.php should be an array with
				// 'dependencies' and 'version' keys, but a malformed
				// file should never fatal the admin page.
				if ( ! is_array( $asset ) ) {
					$asset = array(
						'dependencies' => array(),
						'version'      => NEURAL_FORMS_VERSION,
					);
				}
				$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
				$version = isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : NEURAL_FORMS_VERSION;

				wp_enqueue_script(
					'neural-forms-results',
					$build_url . 'results.js',
					$deps,
					$version,
					true
				);

				wp_localize_script( 'neural-forms-results', 'neuralFormsAdmin', self::script_data() );

				if ( file_exists( $build_dir . 'results.css' ) ) {
					wp_enqueue_style(
						'neural-forms-results',
						$build_url . 'results.css',
						array( 'wp-components' ),
						(string) filemtime( $build_dir . 'results.css' )
					);
				}
			}
			return;
		}

		// Entries screen split: build/entries.js + build/entries.css.
		// Self-contained — every rule the screen needs lives in the
		// entries bundle.
		if (
			self::is_entries_screen()
			&& file_exists( $build_dir . 'entries.js' )
		) {
			$asset_file = $build_dir . 'entries.asset.php';
			$asset      = file_exists( $asset_file )
				? require $asset_file
				: array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);

			if ( ! is_array( $asset ) ) {
				$asset = array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);
			}
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$bust    = (string) filemtime( $build_dir . 'entries.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script(
				'neural-forms-entries',
				$build_url . 'entries.js',
				$deps,
				$version,
				true
			);

			wp_localize_script( 'neural-forms-entries', 'neuralFormsAdmin', self::script_data() );

			if ( file_exists( $build_dir . 'entries.css' ) ) {
				wp_enqueue_style(
					'neural-forms-entries',
					$build_url . 'entries.css',
					array( 'wp-components' ),
					(string) filemtime( $build_dir . 'entries.css' )
				);
			}

			return;
		}

		// Builder screen — when the URL is the form editor
		// (?page=neural-forms&edit=N or &new=1), enqueue build/builder.js.
		// The 3-panel builder ships independently from the Forms-list
		// bundle so a Forms-list visit doesn't pull in the heavier
		// builder code. The two bundles are never both alive on the
		// same page.

		$is_builder_screen = self::is_builder_screen();
		$use_builder_split = $is_builder_screen && file_exists( $build_dir . 'builder.js' );

		if ( $use_builder_split ) {
			$asset_file = $build_dir . 'builder.asset.php';
			$asset      = file_exists( $asset_file )
				? require $asset_file
				: array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);

			// Cache-bust: combine webpack's content hash with the file
			// mtime. The hash alone is supposed to change on every code
			// change, but a stale `builder.asset.php` (e.g. partial
			// rebuild, webpack quirk on a no-op recompile, or a
			// committed older version) can leave the URL unchanged and
			// make the browser serve the cached bundle. The mtime suffix
			// guarantees a fresh URL whenever the file actually changes
			// on disk — at the cost of one extra cache-miss per real
			// edit, which is what we want during development.
			$bust    = (string) filemtime( $build_dir . 'builder.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script(
				'neural-forms-builder',
				$build_url . 'builder.js',
				is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array(),
				$version,
				true
			);

			wp_localize_script( 'neural-forms-builder', 'neuralFormsAdmin', self::script_data() );

			if ( file_exists( $build_dir . 'builder.css' ) ) {
				wp_enqueue_style(
					'neural-forms-builder',
					$build_url . 'builder.css',
					array( 'wp-components' ),
					(string) filemtime( $build_dir . 'builder.css' )
				);
			}

			return;
		}

		// Forms-list screen — on ?page=neural-forms (the default
		// Forms-list view, NOT the Builder edit/new flow above),
		// enqueue build/forms.js + build/forms.css.
		//
		// The Forms-screen-only injectors (shortcode column, builder-
		// navigation, forms-list-meta, new-form-dropdown) below
		// target the `.neural-forms-forms-list__*` BEM hooks the
		// bundle emits, so the PHP-side enhancements work unchanged.
		if (
			self::get_current_screen() === 'forms'
			&& ! self::is_builder_screen()
			&& file_exists( $build_dir . 'forms.js' )
		) {
			$asset_file = $build_dir . 'forms.asset.php';
			$asset      = file_exists( $asset_file )
				? require $asset_file
				: array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);

			if ( ! is_array( $asset ) ) {
				$asset = array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);
			}
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$bust    = (string) filemtime( $build_dir . 'forms.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script(
				'neural-forms-admin',  // keep handle name so wp_add_inline_*
				// calls elsewhere still attach.
				$build_url . 'forms.js',
				$deps,
				$version,
				true
			);

			wp_localize_script( 'neural-forms-admin', 'neuralFormsAdmin', self::script_data() );

			if ( file_exists( $build_dir . 'forms.css' ) ) {
				wp_enqueue_style(
					'neural-forms-admin',
					$build_url . 'forms.css',
					array( 'wp-components' ),
					(string) filemtime( $build_dir . 'forms.css' )
				);
			}
		}

		// Stats screen — enqueue build/stats.js + build/stats.css
		// on ?page=neural-forms-stats. Handle name `neural-forms-admin`
		// is shared across the per-screen bundles (one bundle per
		// request) so wp_add_inline_* attachments and any Stats-screen
		// injectors target a stable handle.
		if (
			self::get_current_screen() === 'stats'
			&& file_exists( $build_dir . 'stats.js' )
		) {
			$asset_file = $build_dir . 'stats.asset.php';
			$asset      = file_exists( $asset_file )
				? require $asset_file
				: array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);

			if ( ! is_array( $asset ) ) {
				$asset = array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);
			}
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$bust    = (string) filemtime( $build_dir . 'stats.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script(
				'neural-forms-admin',  // shared handle so wp_add_inline_*
				// attaches; no clash with other screens
										// because each request enqueues only one
										// bundle.
				$build_url . 'stats.js',
				$deps,
				$version,
				true
			);

			wp_localize_script( 'neural-forms-admin', 'neuralFormsAdmin', self::script_data() );

			if ( file_exists( $build_dir . 'stats.css' ) ) {
				wp_enqueue_style(
					'neural-forms-admin',
					$build_url . 'stats.css',
					array( 'wp-components' ),
					(string) filemtime( $build_dir . 'stats.css' )
				);
			}
		}

		// Settings screen — enqueue build/settings.js + build/settings.css
		// on ?page=neural-forms-settings. Same shared `neural-forms-admin`
		// handle pattern as stats / forms above.
		if (
			self::get_current_screen() === 'settings'
			&& file_exists( $build_dir . 'settings.js' )
		) {
			$asset_file = $build_dir . 'settings.asset.php';
			$asset      = file_exists( $asset_file )
				? require $asset_file
				: array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);

			if ( ! is_array( $asset ) ) {
				$asset = array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);
			}
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$bust    = (string) filemtime( $build_dir . 'settings.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script(
				'neural-forms-admin',  // shared handle so wp_add_inline_*
				// attaches; no clash with other screens
										// because each request enqueues only one
										// bundle.
				$build_url . 'settings.js',
				$deps,
				$version,
				true
			);

			wp_localize_script( 'neural-forms-admin', 'neuralFormsAdmin', self::script_data() );

			if ( file_exists( $build_dir . 'settings.css' ) ) {
				wp_enqueue_style(
					'neural-forms-admin',
					$build_url . 'settings.css',
					array( 'wp-components' ),
					(string) filemtime( $build_dir . 'settings.css' )
				);
			}
		}

		// Import (CF7 migration) screen — enqueue build/import.js +
		// build/import.css on ?page=neural-forms-migration. Same
		// shared `neural-forms-admin` handle pattern as the other
		// per-screen bundles.
		if (
			self::get_current_screen() === 'migration'
			&& file_exists( $build_dir . 'import.js' )
		) {
			$asset_file = $build_dir . 'import.asset.php';
			$asset      = file_exists( $asset_file )
				? require $asset_file
				: array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);

			if ( ! is_array( $asset ) ) {
				$asset = array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);
			}
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$bust    = (string) filemtime( $build_dir . 'import.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script(
				'neural-forms-admin',  // shared handle so wp_add_inline_*
				// attaches; no clash with other screens
										// because each request enqueues only one
										// bundle.
				$build_url . 'import.js',
				$deps,
				$version,
				true
			);

			wp_localize_script( 'neural-forms-admin', 'neuralFormsAdmin', self::script_data() );

			if ( file_exists( $build_dir . 'import.css' ) ) {
				wp_enqueue_style(
					'neural-forms-admin',
					$build_url . 'import.css',
					array( 'wp-components' ),
					(string) filemtime( $build_dir . 'import.css' )
				);
			}
		}

		// Integrations screen — enqueue build/integrations.js +
		// build/integrations.css on ?page=neural-forms-integrations.
		// Mirrors the settings / stats / forms / import per-screen
		// pattern. The React screen reads
		// window.neuralFormsAdmin.plugin.capabilities.integrations
		// (localized below via script_data) to choose between the
		// locked Pro-upsell card (Lite) and the provider tabs (Pro).
		if (
			self::get_current_screen() === 'integrations'
			&& file_exists( $build_dir . 'integrations.js' )
		) {
			$asset_file = $build_dir . 'integrations.asset.php';
			$asset      = file_exists( $asset_file )
				? require $asset_file
				: array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);

			if ( ! is_array( $asset ) ) {
				$asset = array(
					'dependencies' => array(),
					'version'      => NEURAL_FORMS_VERSION,
				);
			}
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$bust    = (string) filemtime( $build_dir . 'integrations.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script(
				'neural-forms-admin',
				$build_url . 'integrations.js',
				$deps,
				$version,
				true
			);

			wp_localize_script( 'neural-forms-admin', 'neuralFormsAdmin', self::script_data() );

			if ( file_exists( $build_dir . 'integrations.css' ) ) {
				wp_enqueue_style(
					'neural-forms-admin',
					$build_url . 'integrations.css',
					array( 'wp-components' ),
					(string) filemtime( $build_dir . 'integrations.css' )
				);
			}
		}

		// Quotes page (1.2.0 part B) — build/quotes.js + build/quotes.css
		// on ?page=neural-forms-quotes. Same per-screen pattern as above.
		if (
			self::get_current_screen() === 'quotes'
			&& file_exists( $build_dir . 'quotes.js' )
		) {
			$asset_file = $build_dir . 'quotes.asset.php';
			$asset      = file_exists( $asset_file ) ? require $asset_file : array();
			if ( ! is_array( $asset ) ) {
				$asset = array();
			}
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$bust    = (string) filemtime( $build_dir . 'quotes.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script( 'neural-forms-admin', $build_url . 'quotes.js', $deps, $version, true );
			wp_localize_script( 'neural-forms-admin', 'neuralFormsAdmin', self::script_data() );
			if ( file_exists( $build_dir . 'quotes.css' ) ) {
				wp_enqueue_style( 'neural-forms-admin', $build_url . 'quotes.css', array( 'wp-components' ), (string) filemtime( $build_dir . 'quotes.css' ) );
			}
			wp_enqueue_media();
		}

		// Payments page (1.2.0 part B) — build/payments.js + build/payments.css.
		if (
			self::get_current_screen() === 'payments'
			&& file_exists( $build_dir . 'payments.js' )
		) {
			$asset_file = $build_dir . 'payments.asset.php';
			$asset      = file_exists( $asset_file ) ? require $asset_file : array();
			if ( ! is_array( $asset ) ) {
				$asset = array();
			}
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$bust    = (string) filemtime( $build_dir . 'payments.js' );
			$version = ( $asset['version'] ?? NEURAL_FORMS_VERSION ) . '.' . $bust;

			wp_enqueue_script( 'neural-forms-admin', $build_url . 'payments.js', $deps, $version, true );
			wp_localize_script( 'neural-forms-admin', 'neuralFormsAdmin', self::script_data() );
			if ( file_exists( $build_dir . 'payments.css' ) ) {
				wp_enqueue_style( 'neural-forms-admin', $build_url . 'payments.css', array( 'wp-components' ), (string) filemtime( $build_dir . 'payments.css' ) );
			}
		}

		// Page-header unifier — applies the canonical Templates-style
		// hero card to every Neural Forms admin screen. Attaches to
		// EACH handle separately because the per-screen bundles use
		// distinct stylesheet handles:
		// - neural-forms-admin   → Forms / Stats / Settings / Import /
		// Integrations / Templates (catch-all
		// handle name used by every split
		// branch above)
		// - neural-forms-results → Analytics (own bundle handle)
		// - neural-forms-entries → Entries  (own bundle handle)
		// Without all three attachments the unifier would silently
		// skip Analytics + Entries, leaving them with plain white
		// headers instead of the gradient panel.
		//
		// wp_add_inline_style is a no-op when the target handle isn't
		// registered, so calling all three is safe regardless of
		// which screen is active.
		$hero_css = self::page_hero_unifier_css();
		wp_add_inline_style( 'neural-forms-admin', $hero_css );
		wp_add_inline_style( 'neural-forms-results', $hero_css );
		wp_add_inline_style( 'neural-forms-entries', $hero_css );

		// Forms-screen-only: inject a Shortcode column into the React-rendered
		// forms table. Lives outside the React bundle so it can ship without
		// rebuilding (the Node 18+ toolchain isn't available in every dev env
		// yet). Removed once the React Forms screen is rebuilt with the column
		// baked in. The injector reads the slug'->->name map localized below; no
		// extra REST round-trip on page load.
		if ( self::get_current_screen() === 'forms' ) {
			self::enqueue_shortcode_column_injector();
			self::enqueue_builder_navigation_injector();
			self::enqueue_forms_list_meta_injector();
			self::enqueue_new_form_dropdown_injector();
		}
	}

	/**
	 * Forms-list-only: redirect "+ New Form" and row "Edit" clicks to
	 * the URL query that the 1.1.0 split-bundle enqueue swap recognises
	 * (?new=1 / ?edit=N). Without this, those buttons in the rich 1.0.0
	 * bundle flip an internal React state to render the old inline
	 * editor without changing the URL - so builder.js never loads and
	 * users keep seeing the legacy UI.
	 *
	 * Strategy: localize a slug->id map at PHP enqueue time, then run a
	 * tiny capture-phase delegator on document.click that:
	 *   - intercepts `.neural-forms-forms-list__new-btn` -> goes to ?new=1
	 *   - intercepts `.neural-forms-forms-list__action-btn--edit` and
	 *     `.neural-forms-forms-list__form-name` -> reads the row's
	 *     .neural-forms-forms-list__form-slug, looks up id, goes to ?edit=N
	 *
	 * Capture-phase fires before React's bubble-phase onClick listeners,
	 * so e.preventDefault() + e.stopPropagation() suppresses the rich
	 * bundle's in-page state swap.
	 *
	 * Removed once the rich bundle is replaced with a split forms.js
	 * that uses href URLs natively. Until then, this is the cheapest
	 * non-rebuild fix.
	 */
	private static function enqueue_builder_navigation_injector(): void {
		$result = \NeuralForms\Forms\FormRepository::list(
			array(
				'status'   => 'any',
				'per_page' => 200,
				'page'     => 1,
				'orderby'  => 'name',
				'order'    => 'ASC',
			)
		);

		$items      = is_array( $result['items'] ?? null ) ? $result['items'] : array();
		$slug_to_id = array();
		foreach ( $items as $form ) {
			$slug = (string) ( $form['slug'] ?? '' );
			$id   = (int) ( $form['id'] ?? 0 );
			if ( $slug !== '' && $id > 0 ) {
				$slug_to_id[ $slug ] = $id;
			}
		}

		$base = admin_url( 'admin.php?page=neural-forms' );
		$boot = sprintf(
			'window.NeuralFormsBuilderNav = { slugToId: %s, base: %s };',
			wp_json_encode( $slug_to_id ),
			wp_json_encode( $base )
		);
		wp_add_inline_script( 'neural-forms-admin', $boot, 'before' );

		// Note: the delegator binds at script-eval time. The Forms list
		// is React-rendered async, but document-level capture-phase
		// listeners persist regardless of when the buttons appear.
		$delegator = <<<'JS'
( function () {
    var nav = window.NeuralFormsBuilderNav;
    if ( ! nav || ! nav.base ) return;

    function go( extra ) {
        // base already contains '?page=neural-forms', so '&new=1' / '&edit=N' is correct.
        window.location.href = nav.base + extra;
    }

    document.addEventListener( 'click', function ( e ) {
        if ( ! e.target || typeof e.target.closest !== 'function' ) return;

        // "+ New Form" button on the Forms list.
        if ( e.target.closest( '.neural-forms-forms-list__new-btn' ) ) {
            e.preventDefault();
            e.stopPropagation();
            go( '&new=1' );
            return;
        }

        // Row "Edit" button or clickable form-name cell.
        var editTrigger = e.target.closest(
            '.neural-forms-forms-list__action-btn--edit, .neural-forms-forms-list__form-name'
        );
        if ( editTrigger ) {
            var row = editTrigger.closest( '.neural-forms-forms-list__row' );
            if ( ! row ) return;
            var slugEl = row.querySelector( '.neural-forms-forms-list__form-slug' );
            if ( ! slugEl ) return;
            var slug = ( slugEl.textContent || '' ).trim();
            var id = ( nav.slugToId || {} )[ slug ];
            if ( ! id ) return;
            e.preventDefault();
            e.stopPropagation();
            go( '&edit=' + encodeURIComponent( id ) );
        }
    }, true ); // useCapture: true - fires before React's onClick.
} )();
JS;
		wp_add_inline_script( 'neural-forms-admin', $delegator, 'after' );
	}

	/**
	 * Enqueue the inline JS that adds a Shortcode column to the Forms table.
	 *
	 * Runs after the admin bundle (depends on 'neural-forms-admin') so React
	 * has had a tick to mount before the MutationObserver starts watching.
	 * The map of shortcodes is localized as a JS global rather than fetched
	 * via REST - saves a round-trip and avoids a flash of "no shortcode"
	 * before the fetch resolves.
	 */
	private static function enqueue_shortcode_column_injector(): void {
		$result = \NeuralForms\Forms\FormRepository::list(
			array(
				'status'   => 'any',
				'per_page' => 200,
				'page'     => 1,
				'orderby'  => 'name',
				'order'    => 'ASC',
			)
		);

		$items      = is_array( $result['items'] ?? null ) ? $result['items'] : array();
		$by_slug    = array();
		$by_id      = array();
		$name_count = array();
		$by_name    = array();
		// First pass: count names so we know which are unique. Forms
		// sharing a name (e.g. three "Contact Form" rows) cannot be
		// distinguished by name alone, so we MUST drop them from the
		// byName fallback — keeping them would let a row resolve to
		// the wrong duplicate and copy the wrong shortcode.
		foreach ( $items as $form ) {
			$name = strtolower( (string) ( $form['name'] ?? '' ) );
			if ( $name === '' ) {
				continue;
			}
			$name_count[ $name ] = ( $name_count[ $name ] ?? 0 ) + 1;
		}
		foreach ( $items as $form ) {
			$id    = (int) ( $form['id'] ?? 0 );
			$slug  = (string) ( $form['slug'] ?? '' );
			$name  = (string) ( $form['name'] ?? '' );
			$entry = array(
				'id'        => $id,
				'slug'      => $slug,
				'name'      => $name,
				// 0.2.0: ID-based shortcode is the canonical embed format.
				// Slugs change (renames) and can collide; ids don't.
				// ShortcodeHandler::for_form() returns the id form when
				// possible and falls back to slug only when the row has
				// no id (shouldn't happen for saved forms — defensive).
				// ShortcodeHandler::handle() still accepts slug= for
				// back-compat with pages that embedded slug-shortcodes
				// before this change.
				'shortcode' => \NeuralForms\Frontend\ShortcodeHandler::for_form( $form ),
			);
			// Primary key (1.1.0): the row's edit link carries the
			// form id in its href, so the injector can resolve every
			// row reliably even when the React UI doesn't render the
			// slug as plain text. byId is keyed by string so JS
			// lookup is allocation-free.
			if ( $id > 0 ) {
				$by_id[ (string) $id ] = $entry;
			}
			if ( $slug !== '' ) {
				$by_slug[ $slug ] = $entry;
			}
			// byName is intentionally LOSSY-SAFE: only populated when
			// exactly one form bears this name. The previous logic
			// wrote each duplicate over the last and silently bound
			// every duplicate row to whichever form was iterated last
			// — the source of the "every row shows id=33" bug.
			if ( $name !== '' && ( $name_count[ strtolower( $name ) ] ?? 0 ) === 1 ) {
				$by_name[ strtolower( $name ) ] = $entry;
			}
		}

		// The injector script is registered against the same handle used as a
		// dependency, so ordering is deterministic. We use wp_add_inline_script
		// rather than a separate file so the markup remains a single source of
		// truth - no extra round-trip, no risk of a stale cached file.
		$payload = wp_json_encode(
			array(
				'byId'   => $by_id,
				'bySlug' => $by_slug,
				'byName' => $by_name,
				'i18n'   => array(
					'header' => __( 'Shortcode', 'neural-forms-lite' ),
					'copy'   => __( 'Copy', 'neural-forms-lite' ),
					'copied' => __( 'Copied', 'neural-forms-lite' ),
					'aria'   => __( 'Copy shortcode', 'neural-forms-lite' ),
				),
			)
		);

		$injector = self::shortcode_column_injector_js();

		wp_add_inline_script(
			'neural-forms-admin',
			'window.neuralFormsShortcodeData = ' . $payload . ';',
			'before'
		);
		wp_add_inline_script(
			'neural-forms-admin',
			$injector,
			'after'
		);

		wp_add_inline_style( 'neural-forms-admin', self::shortcode_column_injector_css() );
	}

	/** Vanilla-JS injector - no React, walks the DOM produced by the bundle. */
	private static function shortcode_column_injector_js(): string {
		return <<<'JS'
(function () {
    var data = window.neuralFormsShortcodeData;
    if ( ! data || ! data.bySlug ) { return; }

    var mount = document.getElementById( 'neural-forms-app' );
    if ( ! mount ) { return; }

    /**
     * Resolve the form for a row in priority order:
     *
     *   1. Edit-link id — every Forms list row has an
     *      <a href="...&edit=N"> link. N is the form's primary key,
     *      sourced directly from the React UI's own data, so it is
     *      always correct (even when multiple forms share a name).
     *      This is the canonical resolver.
     *   2. Slug regex against textContent — works when the React UI
     *      renders the slug as plain text. Word-boundary-ish.
     *   3. byName — ONLY for names that are unique across the list.
     *      Duplicate-named forms are deliberately omitted from byName
     *      on the PHP side because resolving by name alone would bind
     *      every duplicate row to whichever form happened to be last.
     *
     * Returns the form record from the localized map, or null.
     */
    function resolveFormForRow( row ) {
        var byId   = data.byId   || {};
        var bySlug = data.bySlug || {};
        var byName = data.byName || {};

        // 1. Edit-link id. Match an `edit=N` query in any anchor href
        //    within the row. Works when the React UI renders Edit as
        //    a real <a href="...&edit=N">.
        var anchors = row.querySelectorAll( 'a[href]' );
        for ( var a = 0; a < anchors.length; a++ ) {
            var href = anchors[ a ].getAttribute( 'href' ) || '';
            var m = href.match( /[?&]edit=(\d+)/ );
            if ( m && byId[ m[ 1 ] ] ) {
                return byId[ m[ 1 ] ];
            }
        }

        // 2. data-* attributes — many React UIs expose the row's
        //    primary key on the row or on action buttons.
        var dataIdNodes = row.querySelectorAll( '[data-form-id], [data-id], [data-form], [data-key]' );
        for ( var d = 0; d < dataIdNodes.length; d++ ) {
            var attrs = [ 'data-form-id', 'data-id', 'data-form', 'data-key' ];
            for ( var ai = 0; ai < attrs.length; ai++ ) {
                var v = dataIdNodes[ d ].getAttribute( attrs[ ai ] );
                if ( v && /^\d+$/.test( v ) && byId[ v ] ) {
                    return byId[ v ];
                }
            }
        }

        // 3. Slug match per descendant. The React Forms list renders
        //    the slug in its own small <code>/<span>, so that
        //    element's textContent equals the slug exactly. This is
        //    far more robust than a regex against the row's full
        //    textContent because React doesn't add whitespace
        //    between adjacent elements — slugs like "contact-form-2"
        //    end up concatenated to the form name (e.g.
        //    "Formcontact-form-2") and a word-boundary regex misses.
        var descendants = row.querySelectorAll( '*' );
        for ( var s = 0; s < descendants.length; s++ ) {
            // Skip nodes with element children — we want the
            // innermost text leaf so we don't false-match a parent
            // that wraps the slug along with other text.
            if ( descendants[ s ].children && descendants[ s ].children.length > 0 ) continue;
            var nodeText = ( descendants[ s ].textContent || '' ).trim();
            if ( nodeText && bySlug[ nodeText ] ) {
                return bySlug[ nodeText ];
            }
        }

        // 4. Unique-name fallback. Only triggers for names appearing
        //    exactly once in the list (PHP filtered duplicates out).
        var nameNodes = row.querySelectorAll( 'a, h1, h2, h3, strong, [class*="name"], [class*="title"]' );
        for ( var i = 0; i < nameNodes.length; i++ ) {
            var t = ( nameNodes[ i ].textContent || '' ).trim().toLowerCase();
            if ( t && byName[ t ] ) {
                return byName[ t ];
            }
        }
        return null;
    }

    function copy( text, btn ) {
        var done = function () {
            var original = btn.dataset.originalLabel || btn.textContent;
            btn.dataset.originalLabel = original;
            btn.classList.add( 'is-copied' );
            btn.textContent = ( data.i18n && data.i18n.copied ) || 'Copied';
            setTimeout( function () {
                btn.classList.remove( 'is-copied' );
                btn.textContent = original;
            }, 1500 );
        };
        var fallback = function () {
            var ta = document.createElement( 'textarea' );
            ta.value = text;
            ta.setAttribute( 'readonly', '' );
            ta.style.position = 'absolute';
            ta.style.left = '-9999px';
            document.body.appendChild( ta );
            ta.select();
            try { document.execCommand( 'copy' ); done(); }
            catch ( _ ) { /* swallow */ }
            document.body.removeChild( ta );
        };
        if ( navigator.clipboard && window.isSecureContext ) {
            navigator.clipboard.writeText( text ).then( done, fallback );
        } else {
            fallback();
        }
    }

    /**
     * Add the Shortcode column to a header <tr>. Idempotent - running twice
     * on the same row is a no-op so MutationObserver re-fires don't duplicate.
     */
    function augmentHeader( headerRow ) {
        if ( headerRow.querySelector( '[data-nf-shortcode-th]' ) ) { return; }
        var th = document.createElement( 'th' );
        th.setAttribute( 'data-nf-shortcode-th', '1' );
        th.className = 'nf-shortcode-col__th';
        th.textContent = ( data.i18n && data.i18n.header ) || 'Shortcode';
        headerRow.appendChild( th );
    }

    /**
     * Add or REFRESH the Shortcode <td> on a body <tr>. Re-entrant —
     * called once per scan() pass plus whenever MutationObserver
     * fires.
     *
     * The previous implementation skipped any row that already had a
     * shortcode cell. That broke when React reused a <tr> across
     * status-tab switches / filter changes / pagination: the stale
     * <td> from the prior render persisted and the row showed the
     * WRONG form's shortcode (different name, same id) — exactly
     * the "two rows show id=28" bug from 0.2.0 QA.
     *
     * New behaviour:
     *   1. Resolve the form for the CURRENT row text.
     *   2. If the row already has a shortcode cell whose
     *      data-nf-form-id matches the resolved form id, no-op.
     *   3. Otherwise, remove the stale cell (if any) and append a
     *      fresh one stamped with data-nf-form-id.
     *
     * Resolved-form-id is the source of truth — slug or name text
     * inside the row drives resolveFormForRow, but it's the form's
     * primary key that goes onto the <td> as the cache identity.
     */
    function augmentRow( row ) {
        var form   = resolveFormForRow( row );
        var formId = form ? String( form.id || '' ) : '';

        var existing = row.querySelector( '[data-nf-shortcode-cell]' );
        if ( existing ) {
            // The cell already shows the right form — leave it alone.
            if ( form && existing.getAttribute( 'data-nf-form-id' ) === formId ) {
                return;
            }
            // Row was reused for a different form (or now resolves
            // differently) — drop the stale cell so we re-render.
            existing.parentNode.removeChild( existing );
        }

        // Always append a <td>, even when the form can't be
        // resolved. The header always has a "Shortcode" <th>, so
        // every <tr> needs a matching <td> to keep the table
        // columns aligned. An unresolved row gets an empty
        // placeholder cell that any later resolution pass can
        // replace once the row's DOM stabilises.
        var td = document.createElement( 'td' );
        td.setAttribute( 'data-nf-shortcode-cell', '1' );
        td.setAttribute( 'data-nf-form-id', formId );
        td.className = 'nf-shortcode-col__td';

        if ( ! form ) {
            // Empty placeholder — matches column widths so the
            // table doesn't collapse rows that we couldn't resolve.
            row.appendChild( td );
            return;
        }

        var wrap = document.createElement( 'div' );
        wrap.className = 'nf-shortcode-col__wrap';

        var code = document.createElement( 'code' );
        code.className = 'nf-shortcode-col__code';
        code.textContent = form.shortcode;
        code.title = form.shortcode; // tooltip when ellipsis-truncated
        code.tabIndex = 0;
        code.addEventListener( 'click', function () {
            var range = document.createRange();
            range.selectNodeContents( code );
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange( range );
        } );

        var btn = document.createElement( 'button' );
        btn.type = 'button';
        btn.className = 'button nf-shortcode-col__copy';
        btn.textContent = ( data.i18n && data.i18n.copy ) || 'Copy';
        btn.setAttribute( 'aria-label', ( data.i18n && data.i18n.aria ) || 'Copy shortcode' );
        // Capture the shortcode by closure so a stale callback
        // never copies the wrong form's value (defensive — the
        // <td>/<button> are recreated on form-id change anyway).
        var shortcodeAtClickTime = form.shortcode;
        btn.addEventListener( 'click', function () { copy( shortcodeAtClickTime, btn ); } );

        wrap.appendChild( code );
        wrap.appendChild( btn );
        td.appendChild( wrap );
        row.appendChild( td );
    }

    /**
     * Scan the mount for any forms tables and inject the column into each.
     * Identifies a forms table heuristically - at least one body row whose
     * textContent contains a known slug.
     */
    function scan() {
        var tables = mount.querySelectorAll( 'table' );
        for ( var i = 0; i < tables.length; i++ ) {
            var table = tables[ i ];
            var bodyRows = table.querySelectorAll( 'tbody tr' );
            if ( bodyRows.length === 0 ) { continue; }

            // Quick heuristic: does at least one body row resolve to a known form?
            var matches = false;
            for ( var j = 0; j < bodyRows.length; j++ ) {
                if ( resolveFormForRow( bodyRows[ j ] ) ) { matches = true; break; }
            }
            if ( ! matches ) { continue; }

            var headerRow = table.querySelector( 'thead tr' );
            if ( headerRow ) { augmentHeader( headerRow ); }

            for ( var k = 0; k < bodyRows.length; k++ ) {
                augmentRow( bodyRows[ k ] );
            }
        }
    }

    // Run once now (in case the table mounted before this script ran), then
    // observe for future renders (tab switch, status filter, route change).
    scan();

    var observer = new MutationObserver( function () { scan(); } );
    observer.observe( mount, { childList: true, subtree: true } );
})();
JS;
	}

	/**
	 * Unified page-header CSS shipped on every Neural Forms admin
	 * screen. The TEMPLATES screen's `__hero` is now the visual
	 * source of truth (soft gradient panel, navy title, brand
	 * subtitle, subtle 1-px shadow); this CSS applies the same look
	 * to every other admin screen by retargeting their existing
	 * `__header` + `__title` markup.
	 *
	 * Covered screens:
	 *   - Forms list (`.neural-forms-forms-list__*`)
	 *   - Entries    (`.neural-forms-entries-page-header*` — see note)
	 *   - Analytics  (`.nf-analytics-hero*`)
	 *   - Stats      (`.neural-forms-stats__*`)
	 *   - Integrations (`.neural-forms-integrations__*`)
	 *   - Settings   (`.neural-forms-settings__*`)
	 *   - Import     (`.neural-forms-import__*`)
	 *
	 * Templates intentionally owns its OWN copy in
	 * src/templates.css — the unifier mirrors those values; if
	 * Templates' hero is restyled, propagate the change here too.
	 *
	 * Entries note: the existing Gmail-style 2-pane layout doesn't
	 * have a top-of-page card — its inbox header sits INSIDE the
	 * pane frame. We don't retarget any entries class today (would
	 * fight the inbox layout); if a unified entries hero is wanted,
	 * Entries.js needs its own JSX-side change. The exclusion is
	 * documented here so a future contributor doesn't try to add
	 * `.neural-forms-entries-*` and discover the conflict at
	 * runtime.
	 */
	private static function page_hero_unifier_css(): string {
		// Single source of truth — values copied from
		// .neural-forms-templates__hero / __title / __subtitle in
		// modules/admin/src/templates.css. Keep in sync.
		return <<<'CSS'
/* ── Shared hero card (canonical class names) ──────────────────── */
#neural-forms-app .nf-page-hero,
#neural-forms-results-app .nf-page-hero {
    box-sizing: border-box;
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 24px;
    flex-wrap: wrap;
    padding: 24px 28px;
    margin-bottom: 24px;
    background: linear-gradient( 135deg, #f5f6fb 0%, #ffffff 100% );
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    box-shadow: 0 1px 2px rgba( 8, 15, 91, 0.04 );
}

#neural-forms-app .nf-page-hero__copy,
#neural-forms-results-app .nf-page-hero__copy {
    flex: 1 1 360px;
    min-width: 0;
}

#neural-forms-app .nf-page-hero__title,
#neural-forms-results-app .nf-page-hero__title {
    margin: 0 0 8px;
    color: #080f5b;
    font-size: 26px;
    font-weight: 700;
    letter-spacing: -0.01em;
    line-height: 1.2;
}

#neural-forms-app .nf-page-hero__subtitle,
#neural-forms-results-app .nf-page-hero__subtitle {
    margin: 0;
    color: #4b5563;
    font-size: 14px;
    line-height: 1.5;
}

#neural-forms-app .nf-page-hero__actions,
#neural-forms-results-app .nf-page-hero__actions {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 6px;
    flex: 0 0 auto;
}

/* ── Per-screen bundles: skin existing __header / __title ──
 *
 * One :is() rule per visual property keeps the selector list
 * compact — adding a new screen is two-or-three line changes
 * (add the screen's __header class to the card rule + its
 * __title class to the title rule + its subtitle class to the
 * subtitle rule).
 *
 * Entries is intentionally NOT in this list — see method docblock.
 */

#neural-forms-app :is(
    .neural-forms-stats__header,
    .neural-forms-forms-list__header,
    .neural-forms-settings__header,
    .neural-forms-import__header,
    .neural-forms-integrations__header,
    .neural-forms-entries-header
),
#neural-forms-results-app .nf-analytics-hero {
    box-sizing: border-box;
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 24px;
    flex-wrap: wrap;
    padding: 24px 28px;
    margin-bottom: 24px;
    background: linear-gradient( 135deg, #f5f6fb 0%, #ffffff 100% );
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    box-shadow: 0 1px 2px rgba( 8, 15, 91, 0.04 );
}

/* Title rules target the actual H1 elements (NOT the wrapper divs).
 * wp-admin ships a `h1 { font-weight: 400 }` rule that beats inherited
 * font-weight cascading from a parent, so the weight has to be applied
 * directly to the H1 — otherwise Settings / Integrations title text
 * stays at 400 weight even with 700 on the wrapper. */
#neural-forms-app :is(
    .neural-forms-stats__title,
    .neural-forms-forms-list__title,
    .neural-forms-settings__page-title,
    .neural-forms-import__title,
    .neural-forms-integrations__page-title,
    .neural-forms-entries-title
),
#neural-forms-results-app .nf-analytics-hero__title {
    margin: 0 0 8px;
    color: #080f5b;
    font-size: 26px;
    font-weight: 700;
    letter-spacing: -0.01em;
    line-height: 1.2;
}

/* Subtitle / page-description text. Every screen that ships a
 * subtitle uses one of these class names; the rule normalises them
 * to the canonical Templates subtitle look. */
#neural-forms-app :is(
    .neural-forms-stats__subtitle,
    .neural-forms-settings__page-desc,
    .neural-forms-integrations__page-desc,
    .neural-forms-entries-subtitle
),
#neural-forms-results-app .nf-analytics-hero__subtitle {
    margin: 0;
    color: #4b5563;
    font-size: 14px;
    line-height: 1.5;
}

/* Header text wrappers — the div that holds title + subtitle on
 * screens that wrap them (Settings, Stats post-fix, Integrations,
 * Entries header-copy). Flex-grows to fill the left side so the
 * title/subtitle stack vertically while actions (Save / Refresh /
 * etc.) sit aligned to the right edge. */
#neural-forms-app :is(
    .neural-forms-stats__header-text,
    .neural-forms-settings__header-text,
    .neural-forms-integrations__header-text,
    .neural-forms-entries-header-copy
) {
    flex: 1 1 360px;
    min-width: 0;
}

@media (max-width: 900px) {
    #neural-forms-app :is(
        .neural-forms-stats__header,
        .neural-forms-forms-list__header,
        .neural-forms-settings__header,
        .neural-forms-import__header,
        .neural-forms-integrations__header,
        .neural-forms-entries-header
    ),
    #neural-forms-results-app .nf-analytics-hero {
        flex-direction: column;
        align-items: stretch;
    }
}
CSS;
	}

	/** Scoped CSS for the injected column. */
	private static function shortcode_column_injector_css(): string {
		return <<<'CSS'
/* Shortcode column header.
 * Compact, fixed width so the table doesn't visually split into two
 * sections. text-align matches the other forms-list headers.
 *
 * Padding mirrors the rich bundle's native TH (11px vertical, 16px
 * horizontal) but adds extra horizontal breathing room — without
 * this rule our injected TH inherits no padding from the bundle's
 * .neural-forms-forms-list__th selector (different classname) and
 * the "Shortcode" label sits flush against the table border. */
#neural-forms-app .nf-shortcode-col__th {
    text-align: left;
    white-space: nowrap;
    width: 460px;
    max-width: 460px;
    padding: 11px 28px 11px 16px;
    box-sizing: border-box;
}

/* Shortcode body cell. Same width as the TH for column alignment.
 * The 28px right padding is what lifts the pill off the table edge
 * so the copy button no longer hugs the border. Without it the pill
 * sits flush — our TD has no className overlap with the bundle's
 * own .neural-forms-forms-list__cell padding rules. */
#neural-forms-app .nf-shortcode-col__td {
    width: 460px;
    max-width: 460px;
    padding: 14px 28px 14px 16px;
    vertical-align: middle;
    box-sizing: border-box;
}

/* The pill wrapping <code> + Copy button. Was inline-flex without
 * width constraints — that's what caused the column to look broken
 * on long shortcodes. Now: full-width inside the cell, min-width:0
 * so flex truncation propagates to the <code> child, single-row
 * layout that aligns code-text left and copy button right. */
#neural-forms-app .nf-shortcode-col__wrap {
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;
    max-width: 100%;
    padding: 4px 4px 4px 10px;
    background: #f5f6f8;
    border: 1px solid #e2e5ea;
    border-radius: 6px;
    box-sizing: border-box;
}

/* The shortcode text itself. flex:1 takes remaining space; min-width:0
 * lets it shrink below its intrinsic width (otherwise the long
 * shortcode forces the pill to overflow); ellipsis truncation when
 * the cell can't show the full text. The full shortcode is still
 * accessible via title= and via click-to-select-all. */
#neural-forms-app .nf-shortcode-col__code {
    flex: 1 1 auto;
    min-width: 0;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    color: #353941;
    background: transparent;
    cursor: text;
    user-select: all;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
#neural-forms-app .nf-shortcode-col__code:focus {
    outline: 2px solid #1a2351;
    outline-offset: 1px;
}

/* Copy button never shrinks. Compact size so it doesn't dominate
 * the pill on short shortcodes. */
#neural-forms-app .nf-shortcode-col__copy {
    flex: 0 0 auto;
    min-height: 26px;
    padding: 2px 10px;
    font-size: 12px;
    line-height: 1;
    transition: background-color 120ms ease, color 120ms ease, border-color 120ms ease;
}
#neural-forms-app .nf-shortcode-col__copy.is-copied {
    background: #10b981 !important;
    border-color: #10b981 !important;
    color: #fff !important;
}

/* Wide screens: bump shortcode column to 500px so the pill keeps the
 * same effective width it had before we added 44px of horizontal
 * padding (16 left + 28 right) for breathing room from the table
 * border. */
@media ( min-width: 1281px ) {
    #neural-forms-app .nf-shortcode-col__th,
    #neural-forms-app .nf-shortcode-col__td {
        width: 500px;
        max-width: 500px;
    }
}

/* Medium screens: column width tightens, padding stays so the right
 * edge still has room. */
@media ( max-width: 1280px ) {
    #neural-forms-app .nf-shortcode-col__th,
    #neural-forms-app .nf-shortcode-col__td {
        width: 400px;
        max-width: 400px;
        padding-right: 24px;
    }
}

/* Narrow screens: drop the explicit width so the cell grows / shrinks
 * with the table; the pill itself stays full-width inside whatever
 * the cell ends up being. Right padding still gives ~16px lift off
 * the table edge so the copy button never hugs the border. */
@media ( max-width: 1024px ) {
    #neural-forms-app .nf-shortcode-col__th,
    #neural-forms-app .nf-shortcode-col__td {
        width: auto;
        max-width: 360px;
        padding-right: 16px;
    }
}
CSS;
	}

	/**
	 * Forms-list-only: turn the rich bundle's "+ New Form" button into
	 * a split dropdown when Neural Forms Pro + AI form-generation are
	 * available.
	 *
	 *   Lite-only / Pro inactive          → no change. The plain
	 *                                       "+ New Form" button stays.
	 *   Pro + AI configured + eligible    → dropdown with three items:
	 *                                         Blank Form
	 *                                         Use Template
	 *                                         Create Form with AI ✨
	 *   Pro installed but AI not ready    → AI item visible but
	 *                                       disabled, with a "Connect
	 *                                       Neural Forms Cloud..."
	 *                                       hint pointing at Settings.
	 *
	 * Same vanilla-JS DOM-augmentation pattern as the shortcode column
	 * injector. The rich bundle's React tree is not modified — we
	 * locate the original button via its title/aria text, render a
	 * sibling caret button, and emit a dropdown menu rooted in
	 * #neural-forms-app.
	 *
	 * The "Create with AI" flow opens its own modal (rendered into a
	 * portal under document.body so it isn't constrained by the rich
	 * bundle's container CSS). The modal POSTs the prompt to Lite's
	 * /neural-forms/v1/ai/generate-form endpoint, then on Create
	 * persists the returned schema via /neural-forms/v1/forms with
	 * status=draft and redirects to ?page=neural-forms&edit=N so the
	 * builder split-bundle picks up where the user left off.
	 */
	private static function enqueue_new_form_dropdown_injector(): void {
		$cloud_ai_enabled = (bool) \NeuralForms\Core\Config::get( 'cloud_ai_enabled' );
		$cloud_key_set    = \NeuralForms\Core\Config::get( 'cloud_api_key' ) !== '';

		// The dropdown ships on every install — Lite users still need
		// access to Blank Form + Use Template (the Template Library
		// hosts the Block Editor catalog Lite ships). "Create form with
		// Neural AI" ships in Lite (since 2026-10-30): it only needs the
		// cloud connection, otherwise the click routes to Settings.

		$payload = wp_json_encode(
			array(
				'available'      => $cloud_ai_enabled && $cloud_key_set,
				'settingsUrl'    => esc_url_raw( admin_url( 'admin.php?page=neural-forms-settings' ) ),
				'editFormUrl'    => esc_url_raw( admin_url( 'admin.php?page=neural-forms&edit=__ID__' ) ),
				'i18n'           => array(
					'caretLabel'   => __( 'New form options', 'neural-forms-lite' ),
					'blank'        => __( 'Blank Form', 'neural-forms-lite' ),
					'template'     => __( 'Use Template', 'neural-forms-lite' ),
					'ai'           => __( 'Create form with Neural AI', 'neural-forms-lite' ),
					'aiBadge'      => __( 'AI', 'neural-forms-lite' ),
					'aiSetup'      => __( 'Connect Neural Forms Cloud to use Neural AI', 'neural-forms-lite' ),
					'modalTitle'   => __( 'Create form with Neural AI', 'neural-forms-lite' ),
					'modalDesc'    => __( 'Describe the form you want. Neural Forms will draft the fields for you.', 'neural-forms-lite' ),
					'placeholder'  => __( 'e.g. Create a dental appointment form with name, email, phone, preferred date, and message.', 'neural-forms-lite' ),
					'cancel'       => __( 'Cancel', 'neural-forms-lite' ),
					'generate'     => __( 'Generate form', 'neural-forms-lite' ),
					'generating'   => __( 'Generating...', 'neural-forms-lite' ),
					'creating'     => __( 'Creating draft...', 'neural-forms-lite' ),
					'createDraft'  => __( 'Create draft and edit', 'neural-forms-lite' ),
					'editPrompt'   => __( 'Edit prompt', 'neural-forms-lite' ),
					/* translators: %d is the number of form fields the AI just generated, e.g. "12 fields generated". */
					'fieldsCount'  => __( '%d fields generated', 'neural-forms-lite' ),
					'genericError' => __( 'Neural AI generation failed. Please try again.', 'neural-forms-lite' ),
					'createError'  => __( 'Could not create the form. Please try again.', 'neural-forms-lite' ),
					'safetyBlock'  => __( 'Neural AI skipped this prompt because it appears unsafe.', 'neural-forms-lite' ),
					'safetyDown'   => __( 'Neural AI safety check is temporarily unavailable. Please try again in a few minutes.', 'neural-forms-lite' ),
					'noCharge'     => __( 'No credits were deducted.', 'neural-forms-lite' ),
					/* translators: %s is the number of credits this AI call consumed, e.g. "0.30 credits used". */
					'creditsUsed'  => __( '%s credits used', 'neural-forms-lite' ),
					/* translators: %s is the number of credits remaining on the plan after the call, e.g. "· 1,993.70 remaining". */
					'creditsLeft'  => __( '· %s remaining', 'neural-forms-lite' ),
				),
			)
		);

		wp_add_inline_script(
			'neural-forms-admin',
			'window.neuralFormsNewFormDropdown = ' . $payload . ';',
			'before'
		);
		wp_add_inline_script(
			'neural-forms-admin',
			self::new_form_dropdown_injector_js(),
			'after'
		);
		wp_add_inline_style(
			'neural-forms-admin',
			self::new_form_dropdown_injector_css()
		);
	}

	/**
	 * Vanilla-JS DOM augmentation for the "+ New Form" button.
	 */
	private static function new_form_dropdown_injector_js(): string {
		return <<<'JS'
(function () {
    var data = window.neuralFormsNewFormDropdown;
    if ( ! data ) { return; }

    var mount = document.getElementById( 'neural-forms-app' );
    if ( ! mount ) { return; }

    /**
     * Locate the rich bundle's "+ New Form" button. The button has no
     * stable class, so we match on visible text content (case-insensitive,
     * trimmed). The first match wins — in the Forms list UI there is only
     * ever one button labeled "New Form" / "+ New Form".
     */
    function findNewFormButton( root ) {
        var candidates = root.querySelectorAll( 'button, a' );
        for ( var i = 0; i < candidates.length; i++ ) {
            var t = ( candidates[ i ].textContent || '' ).trim().toLowerCase();
            if ( t === '+ new form' || t === 'new form' || t === '+new form' ) {
                return candidates[ i ];
            }
        }
        return null;
    }

    function safeEscape( s ) {
        var d = document.createElement( 'div' );
        d.textContent = s == null ? '' : String( s );
        // innerHTML round-trip leaves quotes alone; this helper is also used inside attributes.
        return d.innerHTML.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
    }

    function format( tmpl, args ) {
        var i = 0;
        return String( tmpl ).replace( /%[ds]/g, function () {
            return args[ i++ ] != null ? args[ i - 1 ] : '';
        } );
    }

    /**
     * Render the modal that hosts the AI generation flow. Lives outside
     * #neural-forms-app on document.body so React re-renders never wipe
     * it. State is held in a closure-private object passed between
     * step renderers.
     */
    function openAiModal() {
        var i18n = data.i18n || {};
        var state = { phase: 'compose', prompt: '', generated: null, warnings: [], usage: null, busy: null, error: '' };

        var wrap = document.createElement( 'div' );
        wrap.className = 'nf-aiform-modal';
        wrap.setAttribute( 'role', 'dialog' );
        wrap.setAttribute( 'aria-modal', 'true' );
        wrap.setAttribute( 'aria-label', i18n.modalTitle || 'Create form with Neural AI' );
        document.body.appendChild( wrap );

        function close() {
            if ( wrap.parentNode ) wrap.parentNode.removeChild( wrap );
            document.removeEventListener( 'keydown', onKey );
        }

        function onKey( e ) {
            if ( e.key === 'Escape' && state.busy == null ) close();
        }
        document.addEventListener( 'keydown', onKey );

        function renderUsage( usage ) {
            if ( ! usage ) return '';
            if ( usage.credits_deducted === false ) {
                return '<p class="nf-aiform-modal__usage">' + safeEscape( i18n.noCharge ) + '</p>';
            }
            if ( usage.credits_deducted === true ) {
                var used = usage.credits_used != null ? Number( usage.credits_used ).toFixed( 2 ) : '';
                var left = usage.credits_remaining != null ? Number( usage.credits_remaining ).toFixed( 2 ) : '';
                var line = format( i18n.creditsUsed || '%s credits used', [ used ] );
                if ( left !== '' ) line += ' ' + format( i18n.creditsLeft || '· %s remaining', [ left ] );
                return '<p class="nf-aiform-modal__usage">' + safeEscape( line ) + '</p>';
            }
            return '';
        }

        function fieldCountOf( gen ) {
            if ( ! gen || ! gen.form_schema || ! Array.isArray( gen.form_schema.fields ) ) return 0;
            return gen.form_schema.fields.length;
        }

        function render() {
            // Markup mirrors UnsavedChangesModal: overlay → panel →
            // header → body → footer. Header/footer are stable shells;
            // only the body slot reflows between compose/preview phases.
            wrap.innerHTML =
                '<div class="nf-aiform-modal__backdrop"></div>' +
                '<div class="nf-aiform-modal__panel" role="dialog" aria-modal="true" aria-labelledby="nf-aiform-modal-title">' +
                    '<header class="nf-aiform-modal__head">' +
                        '<h2 id="nf-aiform-modal-title" class="nf-aiform-modal__title">' + safeEscape( state.phase === 'preview' && state.generated ? ( state.generated.name || i18n.modalTitle ) : i18n.modalTitle ) + '</h2>' +
                    '</header>' +
                    '<div class="nf-aiform-modal__body" data-nf-body></div>' +
                    '<footer class="nf-aiform-modal__foot" data-nf-foot></footer>' +
                '</div>';

            wrap.querySelector( '.nf-aiform-modal__backdrop' ).addEventListener( 'click', function () {
                if ( state.busy == null ) close();
            } );

            var body = wrap.querySelector( '[data-nf-body]' );
            var foot = wrap.querySelector( '[data-nf-foot]' );

            if ( state.phase === 'compose' ) {
                body.innerHTML =
                    '<p class="nf-aiform-modal__desc">' + safeEscape( i18n.modalDesc ) + '</p>' +
                    '<textarea class="nf-aiform-modal__textarea" rows="6" maxlength="1500" placeholder="' + safeEscape( i18n.placeholder ) + '"></textarea>' +
                    ( state.error ? '<p class="nf-aiform-modal__error">' + safeEscape( state.error ) + '</p>' : '' ) +
                    renderUsage( state.usage );

                var ta = body.querySelector( 'textarea' );
                ta.value = state.prompt;
                ta.addEventListener( 'input', function () { state.prompt = ta.value; updateGenerateBtn(); } );
                setTimeout( function () { ta.focus(); }, 0 );

                // Buttons use ONLY the local .nf-aiform-modal__btn
                // classes so they inherit the modal's own typography
                // tokens — NOT the WP-admin .button / .button-primary
                // styling, which would force a light-blue secondary
                // and a WP-native blue primary that don't match the
                // Unsaved modal's muted-grey + dark-navy pair.
                foot.innerHTML =
                    '<button type="button" class="nf-aiform-modal__btn nf-aiform-modal__btn--cancel" data-nf-cancel>' + safeEscape( i18n.cancel ) + '</button>' +
                    '<button type="button" class="nf-aiform-modal__btn nf-aiform-modal__btn--primary" data-nf-generate>' + safeEscape( state.busy === 'generate' ? i18n.generating : i18n.generate ) + '</button>';

                foot.querySelector( '[data-nf-cancel]' ).addEventListener( 'click', function () {
                    if ( state.busy == null ) close();
                } );
                var genBtn = foot.querySelector( '[data-nf-generate]' );
                genBtn.addEventListener( 'click', generate );
                updateGenerateBtn();

                function updateGenerateBtn() {
                    var ok = state.prompt.trim().length >= 5 && state.busy == null;
                    genBtn.disabled = ! ok;
                }
                return;
            }

            // preview phase
            var gen = state.generated;
            var count = fieldCountOf( gen );
            var fieldsList = '<ul class="nf-aiform-modal__fields">';
            if ( gen && gen.form_schema && Array.isArray( gen.form_schema.fields ) ) {
                gen.form_schema.fields.slice( 0, 12 ).forEach( function ( f ) {
                    fieldsList += '<li><span class="nf-aiform-modal__type">' + safeEscape( f.type || '?' ) + '</span> ' + safeEscape( f.label || f.id || '' ) + '</li>';
                } );
                if ( gen.form_schema.fields.length > 12 ) {
                    fieldsList += '<li class="nf-aiform-modal__more">…</li>';
                }
            }
            fieldsList += '</ul>';

            var warningsBlock = '';
            if ( state.warnings && state.warnings.length ) {
                warningsBlock = '<ul class="nf-aiform-modal__warnings">';
                state.warnings.forEach( function ( w ) { warningsBlock += '<li>' + safeEscape( w ) + '</li>'; } );
                warningsBlock += '</ul>';
            }

            body.innerHTML =
                '<p class="nf-aiform-modal__subtitle">' + safeEscape( format( i18n.fieldsCount || '%d fields generated', [ count ] ) ) + '</p>' +
                fieldsList +
                warningsBlock +
                ( state.error ? '<p class="nf-aiform-modal__error">' + safeEscape( state.error ) + '</p>' : '' ) +
                renderUsage( state.usage );

            foot.innerHTML =
                '<button type="button" class="nf-aiform-modal__btn nf-aiform-modal__btn--cancel" data-nf-edit-prompt>' + safeEscape( i18n.editPrompt ) + '</button>' +
                '<button type="button" class="nf-aiform-modal__btn nf-aiform-modal__btn--cancel" data-nf-cancel>' + safeEscape( i18n.cancel ) + '</button>' +
                '<button type="button" class="nf-aiform-modal__btn nf-aiform-modal__btn--primary" data-nf-create>' + safeEscape( state.busy === 'create' ? i18n.creating : i18n.createDraft ) + '</button>';

            foot.querySelector( '[data-nf-edit-prompt]' ).addEventListener( 'click', function () {
                if ( state.busy != null ) return;
                state.phase = 'compose';
                state.error = '';
                render();
            } );
            foot.querySelector( '[data-nf-cancel]' ).addEventListener( 'click', function () {
                if ( state.busy == null ) close();
            } );
            var createBtn = foot.querySelector( '[data-nf-create]' );
            createBtn.disabled = state.busy != null;
            createBtn.addEventListener( 'click', createDraft );
        }

        function generate() {
            var prompt = state.prompt.trim();
            if ( prompt.length < 5 ) return;
            state.busy = 'generate';
            state.error = '';
            render();

            var apiSettings = ( window.wpApiSettings || {} );
            var rootUrl = apiSettings.root || ( window.neuralFormsAdmin && window.neuralFormsAdmin.api && window.neuralFormsAdmin.api.root ) || '/wp-json/';
            var nonce   = apiSettings.nonce || ( window.neuralFormsAdmin && window.neuralFormsAdmin.api && window.neuralFormsAdmin.api.nonce ) || '';

            var url = ( rootUrl.replace( /\/$/, '' ) ) + '/neural-forms/v1/ai/generate-form';

            fetch( url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
                body: JSON.stringify( { prompt: prompt } )
            } ).then( function ( resp ) {
                return resp.json().then( function ( body ) { return { ok: resp.ok, body: body }; } );
            } ).then( function ( res ) {
                state.busy = null;
                if ( ! res.ok || ! res.body || ! res.body.form ) {
                    var i18n2 = window.neuralFormsNewFormDropdown.i18n;
                    var code  = res.body && res.body.code;
                    var msg;
                    if ( code === 'blocked_by_safety' ) {
                        msg = i18n2.safetyBlock;
                        // SafetyGate guarantees credits_deducted=false on
                        // this code; surface the no-charge confirmation
                        // alongside the message so the user trusts the
                        // failed call didn't burn their balance.
                        if ( res.body.usage && res.body.usage.credits_deducted === false ) {
                            msg += ' ' + i18n2.noCharge;
                        }
                    } else if ( code === 'ai_safety_unavailable' ) {
                        msg = i18n2.safetyDown;
                    } else {
                        msg = ( res.body && ( res.body.message || res.body.code ) ) || i18n2.genericError;
                    }
                    state.error = msg;
                    state.usage = ( res.body && res.body.usage ) || null;
                    render();
                    return;
                }
                state.generated = res.body.form;
                state.warnings  = Array.isArray( res.body.warnings ) ? res.body.warnings : [];
                state.usage     = res.body.usage || null;
                state.phase     = 'preview';
                render();
            } ).catch( function () {
                state.busy = null;
                state.error = window.neuralFormsNewFormDropdown.i18n.genericError;
                render();
            } );
        }

        function createDraft() {
            if ( ! state.generated ) return;
            state.busy = 'create';
            state.error = '';
            render();

            var apiSettings = ( window.wpApiSettings || {} );
            var rootUrl = apiSettings.root || ( window.neuralFormsAdmin && window.neuralFormsAdmin.api && window.neuralFormsAdmin.api.root ) || '/wp-json/';
            var nonce   = apiSettings.nonce || ( window.neuralFormsAdmin && window.neuralFormsAdmin.api && window.neuralFormsAdmin.api.nonce ) || '';

            var url = ( rootUrl.replace( /\/$/, '' ) ) + '/neural-forms/v1/forms';

            // Generated payload may use either 'form_schema' or
            // already-flattened keys; FormsEndpoint expects name/slug
            // top-level + form_schema object.
            var gen = state.generated;
            var body = {
                name:        gen.name || 'AI form',
                slug:        gen.slug || '',
                description: gen.description || '',
                form_schema: gen.form_schema || gen.schema || { fields: [] },
                settings:    gen.settings || {},
                status:      'draft'
            };

            fetch( url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
                body: JSON.stringify( body )
            } ).then( function ( resp ) {
                return resp.json().then( function ( jsonBody ) { return { ok: resp.ok, body: jsonBody }; } );
            } ).then( function ( res ) {
                if ( ! res.ok || ! res.body || ! res.body.id ) {
                    state.busy = null;
                    state.error = ( res.body && res.body.message ) || window.neuralFormsNewFormDropdown.i18n.createError;
                    render();
                    return;
                }
                // Redirect to the builder for review/edit. The builder
                // split-bundle picks up ?edit=N.
                var target = window.neuralFormsNewFormDropdown.editFormUrl.replace( '__ID__', String( res.body.id ) );
                window.location.href = target;
            } ).catch( function () {
                state.busy = null;
                state.error = window.neuralFormsNewFormDropdown.i18n.createError;
                render();
            } );
        }

        render();
    }

    /**
     * Inject a sibling caret + dropdown menu next to the original
     * "+ New Form" button. Idempotent - we tag the wrapper with
     * data-nf-new-form-dropdown so a re-scan won't duplicate it.
     * If React unmounts the original button, the next MutationObserver
     * pass re-runs scan() and we re-augment whatever new button
     * appears.
     */
    function augment() {
        var btn = findNewFormButton( mount );
        if ( ! btn ) return;
        if ( btn.getAttribute( 'data-nf-new-form-augmented' ) === '1' ) return;
        btn.setAttribute( 'data-nf-new-form-augmented', '1' );

        var wrapper = document.createElement( 'span' );
        wrapper.className = 'nf-newform-split';
        wrapper.setAttribute( 'data-nf-new-form-dropdown', '1' );

        var parent = btn.parentNode;
        if ( ! parent ) return;
        parent.insertBefore( wrapper, btn );
        wrapper.appendChild( btn );

        var caret = document.createElement( 'button' );
        caret.type = 'button';
        caret.className = 'nf-newform-split__caret';
        caret.setAttribute( 'aria-label', data.i18n.caretLabel );
        caret.setAttribute( 'aria-haspopup', 'menu' );
        caret.setAttribute( 'aria-expanded', 'false' );
        caret.innerHTML = '<span aria-hidden="true">▾</span>';
        wrapper.appendChild( caret );

        var menu = document.createElement( 'ul' );
        menu.className = 'nf-newform-split__menu';
        menu.setAttribute( 'role', 'menu' );
        menu.hidden = true;
        wrapper.appendChild( menu );

        // Build menu items.
        // "template" opens the in-page Template Library popup rendered
        // by the Forms React bundle (TemplateLibraryModal). Forms.js
        // signals readiness via window.neuralFormsTemplateModalReady so
        // this injector can dispatch the open event instead of
        // navigating away. The legacy navigation is intentionally
        // dropped — the Templates admin page no longer exists.
        function openTemplateLibrary() {
            try {
                document.dispatchEvent(
                    new CustomEvent( 'neural-forms:open-template-library' )
                );
            } catch ( e ) {
                // CustomEvent is supported everywhere we care about,
                // but if a polyfill is missing fall back to a no-op
                // rather than throwing inside the dropdown click
                // handler.
            }
        }
        // Programmatic click on the main button. allowNativeClick flips
        // the suppression flag below so our capture-phase interceptor
        // lets the click through to the React onClick handler that
        // actually navigates to the new-form page. Without the flag,
        // calling btn.click() from the Blank Form menu item would just
        // re-open the dropdown.
        var allowNativeClick = false;
        function fireBlankForm() {
            allowNativeClick = true;
            try { btn.click(); } catch ( e ) { /* noop */ }
            // Reset on the next tick so any defensive re-fire (e.g. a
            // second click from rapid menu interaction) can't slip
            // through under the same flag value.
            setTimeout( function () { allowNativeClick = false; }, 0 );
        }

        var items = [
            { id: 'blank',    label: data.i18n.blank,    enabled: true,  action: fireBlankForm },
            { id: 'template', label: data.i18n.template, enabled: true,  action: openTemplateLibrary },
        ];

        // Two AI-item states, in priority order:
        //   1. Cloud not connected  → AI badge, hint, click → Settings
        //   2. Cloud ready          → AI badge, click → AI modal
        var aiReady       = !! data.available;
        var aiBadges      = [];
        var aiHint        = '';
        var aiAction;

        if ( ! aiReady ) {
            // Cloud not connected — route to Settings.
            aiBadges.push( data.i18n.aiBadge || 'AI' );
            aiHint   = data.i18n.aiSetup || '';
            aiAction = function () { window.location.href = data.settingsUrl; };
        } else {
            aiBadges.push( data.i18n.aiBadge || 'AI' );
            aiAction = openAiModal;
        }

        items.push( {
            id: 'ai',
            label: data.i18n.ai,
            // `enabled` is purely a click-state concern: false only when
            // the action is missing entirely.
            enabled: typeof aiAction === 'function',
            badges:  aiBadges,
            hint:    aiHint,
            action:  aiAction
        } );

        items.forEach( function ( it ) {
            var li = document.createElement( 'li' );
            li.className = 'nf-newform-split__item' + ( it.enabled ? '' : ' is-disabled' );
            li.setAttribute( 'role', 'none' );
            var b = document.createElement( 'button' );
            b.type = 'button';
            b.setAttribute( 'role', 'menuitem' );
            b.className = 'nf-newform-split__menuitem';
            var html = '<span class="nf-newform-split__label">' + safeEscape( it.label ) + '</span>';
            // Render every badge in declaration order so PRO sits to
            // the left of AI when both apply. Older callers that pass
            // a single `badge` string still render via the same loop.
            // Badges live inside a single .nf-newform-split__badges
            // wrapper so the menuitem's flex-column layout treats
            // them as ONE row — without the wrapper each badge would
            // claim its own line and stack vertically.
            var badgeList = Array.isArray( it.badges )
                ? it.badges
                : ( it.badge ? [ it.badge ] : [] );
            if ( badgeList.length > 0 ) {
                html += '<span class="nf-newform-split__badges">';
                for ( var bi = 0; bi < badgeList.length; bi++ ) {
                    var badgeText = badgeList[ bi ];
                    if ( ! badgeText ) continue;
                    html += '<span class="nf-newform-split__badge">' + safeEscape( badgeText ) + '</span>';
                }
                html += '</span>';
            }
            if ( it.hint  ) html += '<span class="nf-newform-split__hint">'  + safeEscape( it.hint  ) + '</span>';
            b.innerHTML = html;
            b.addEventListener( 'click', function ( e ) {
                e.stopPropagation();
                hideMenu();
                it.action();
            } );
            li.appendChild( b );
            menu.appendChild( li );
        } );

        // Debounced close so a mouse moving from the button → menu
        // (over the small gap between them) doesn't close the menu
        // mid-transit. 200ms is long enough to bridge the gap and
        // short enough that an actual mouse-out feels responsive.
        var hideTimer = null;
        function cancelHideTimer() {
            if ( hideTimer ) { clearTimeout( hideTimer ); hideTimer = null; }
        }
        function scheduleHide() {
            cancelHideTimer();
            hideTimer = setTimeout( hideMenu, 200 );
        }

        function showMenu() {
            cancelHideTimer();
            menu.hidden = false;
            caret.setAttribute( 'aria-expanded', 'true' );
            setTimeout( function () { document.addEventListener( 'click', onDoc ); document.addEventListener( 'keydown', onKey ); }, 0 );
        }
        function hideMenu() {
            cancelHideTimer();
            menu.hidden = true;
            caret.setAttribute( 'aria-expanded', 'false' );
            document.removeEventListener( 'click', onDoc );
            document.removeEventListener( 'keydown', onKey );
        }
        function onDoc( e ) {
            if ( ! wrapper.contains( e.target ) ) hideMenu();
        }
        function onKey( e ) {
            if ( e.key === 'Escape' ) hideMenu();
        }

        // Hover-to-open. The wrapper covers the button + caret + menu
        // so mouseenter on any of them keeps the menu open.
        wrapper.addEventListener( 'mouseenter', showMenu );
        wrapper.addEventListener( 'mouseleave', scheduleHide );

        // Click-to-open behaviour for keyboard / touch users. Intercept
        // clicks on the main btn in the CAPTURE phase so the React
        // onClick (which would otherwise navigate straight to the new
        // form page) is preempted. Caret clicks and menu-item clicks
        // are routed through their own handlers — we skip the
        // interceptor for those targets so they still fire normally.
        // The Blank Form menu item flips allowNativeClick so its
        // programmatic btn.click() reaches React unhindered.
        wrapper.addEventListener( 'click', function ( e ) {
            if ( allowNativeClick ) return;
            var t = e.target;
            if ( caret.contains( t ) ) return;
            if ( menu.contains( t ) )  return;
            // Click landed on the main "+ New Form" btn (or its
            // children) — suppress the native navigation and toggle
            // the dropdown instead.
            e.preventDefault();
            e.stopImmediatePropagation();
            if ( menu.hidden ) showMenu(); else hideMenu();
        }, true );

        // Caret retains its own click handler as a visual / keyboard
        // affordance — same toggle semantics as clicking the main btn.
        caret.addEventListener( 'click', function ( e ) {
            e.stopPropagation();
            if ( menu.hidden ) showMenu(); else hideMenu();
        } );
    }

    function scan() { augment(); }

    scan();

    var observer = new MutationObserver( function () { scan(); } );
    observer.observe( mount, { childList: true, subtree: true } );
})();
JS;
	}

	private static function new_form_dropdown_injector_css(): string {
		return <<<'CSS'
/* Split button for "+ New Form".
 *
 * The wrapper holds the rich bundle's original primary button on the
 * left and our injected caret on the right, joined by a shared border
 * so they read as a single control. The dropdown menu is rendered in
 * the same wrapper (right-aligned) and absolutely positioned so the
 * Forms list layout doesn't reflow when it opens.
 */
#neural-forms-app .nf-newform-split {
    position: relative;
    display: inline-flex;
    align-items: stretch;
}
#neural-forms-app .nf-newform-split > button:first-of-type,
#neural-forms-app .nf-newform-split > a:first-of-type {
    border-top-right-radius: 0;
    border-bottom-right-radius: 0;
}
#neural-forms-app .nf-newform-split__caret {
    margin: 0;
    padding: 0 8px;
    border: 1px solid #1d4ed8;
    border-left: 1px solid rgba( 255, 255, 255, 0.35 );
    background: #2563eb;
    color: #fff;
    cursor: pointer;
    border-top-left-radius: 0;
    border-bottom-left-radius: 0;
    border-top-right-radius: 4px;
    border-bottom-right-radius: 4px;
    font-size: 12px;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 28px;
}
#neural-forms-app .nf-newform-split__caret:hover {
    background: #1d4ed8;
}
#neural-forms-app .nf-newform-split__caret:focus-visible {
    outline: 2px solid #1d4ed8;
    outline-offset: 2px;
}

/* Dropdown menu. Right-aligned so it doesn't trigger horizontal
 * overflow when the parent column is narrow. */
#neural-forms-app .nf-newform-split__menu {
    position: absolute;
    top: calc( 100% + 4px );
    right: 0;
    min-width: 240px;
    margin: 0;
    padding: 4px;
    list-style: none;
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    box-shadow: 0 8px 24px rgba( 15, 23, 42, 0.12 );
    z-index: 10000;
}
#neural-forms-app .nf-newform-split__item {
    margin: 0;
    padding: 0;
}
#neural-forms-app .nf-newform-split__menuitem {
    width: 100%;
    text-align: left;
    background: transparent;
    border: 0;
    border-radius: 4px;
    padding: 8px 10px;
    cursor: pointer;
    font-size: 13px;
    line-height: 1.4;
    color: #0f172a;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
}
#neural-forms-app .nf-newform-split__menuitem:hover,
#neural-forms-app .nf-newform-split__menuitem:focus-visible {
    background: #eff6ff;
    color: #1d4ed8;
    outline: none;
}
#neural-forms-app .nf-newform-split__item.is-disabled .nf-newform-split__menuitem {
    color: #94a3b8;
    cursor: not-allowed;
}
#neural-forms-app .nf-newform-split__label {
    font-weight: 500;
}
/* Wrapper that groups every badge into a single flex-item so the
 * parent .nf-newform-split__menuitem (flex-direction: column) doesn't
 * stack badges vertically. `gap` controls the horizontal spacing
 * between sibling badges; `margin-left` is zeroed below because the
 * old single-badge layout used left-margin off the label. */
#neural-forms-app .nf-newform-split__badges {
    display: inline-flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}
#neural-forms-app .nf-newform-split__badge {
    display: inline-block;
    padding: 1px 6px;
    border-radius: 999px;
    background: linear-gradient(90deg, #6366f1, #d946ef);
    color: #fff;
    font-size: 10px;
    font-weight: 600;
    letter-spacing: 0.04em;
}
#neural-forms-app .nf-newform-split__hint {
    font-size: 11px;
    color: #94a3b8;
}

/* AI generation modal — visual baseline matches the builder bundle's
 * .nf-unsaved-modal__* spec exactly so users perceive both modals as
 * the same product surface. The unified tokens are:
 *   overlay     rgba(17,24,39,0.45) + 24px outer padding + flex center
 *   card        14px radius, 0 12px 40px shadow, white, max-h 86vh
 *   head        18px 22px 10px + bottom rule #f1f5f9
 *   title       17px / 600 / #111827
 *   body        16px 22px 4px
 *   foot        16px 22px 18px + top rule #f1f5f9 + 16px margin-top
 *   button      .neural-forms-btn baseline + 108px min-width
 *   error       8px 10px / 6px radius / #fef2f2 + #fecaca / #b91c1c
 *
 * AI modal rendered into document.body (vanilla JS injector path,
 * not React) so we re-emit the exact same numbers here rather than
 * sharing classes with the builder bundle. Unsaved modal stays the
 * authoritative spec — change there first, then mirror here.
 *
 * Card width is 760px max (vs Unsaved's 480px) because the AI prompt
 * textarea benefits from a wider canvas; everything else matches. */
.nf-aiform-modal {
    position: fixed;
    inset: 0;
    z-index: 100001;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
}
.nf-aiform-modal__backdrop {
    position: absolute;
    inset: 0;
    background: rgba( 17, 24, 39, 0.45 );
}
.nf-aiform-modal__panel {
    position: relative;
    background: #ffffff;
    border-radius: 14px;
    box-shadow: 0 12px 40px rgba( 0, 0, 0, 0.18 );
    width: min( 760px, calc( 100vw - 40px ) );
    max-height: 86vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}
.nf-aiform-modal__head {
    padding: 18px 22px 10px;
    border-bottom: 1px solid #f1f5f9;
}
.nf-aiform-modal__title {
    margin: 0;
    font-size: 17px;
    font-weight: 600;
    color: #111827;
}
.nf-aiform-modal__body {
    padding: 16px 22px 4px;
    overflow-y: auto;
}
.nf-aiform-modal__desc,
.nf-aiform-modal__subtitle {
    margin: 0 0 12px;
    font-size: 14px;
    color: #1f2937;
    line-height: 1.5;
}
.nf-aiform-modal__textarea {
    width: 100%;
    min-height: 180px;
    padding: 10px 12px;
    font-size: 14px;
    line-height: 1.5;
    border: 1px solid #d1d5db;
    border-radius: 6px;
    resize: vertical;
    box-sizing: border-box;
    color: #111827;
    background: #ffffff;
    font-family: inherit;
    transition: border-color 120ms ease, box-shadow 120ms ease;
}
.nf-aiform-modal__textarea:focus {
    outline: none;
    border-color: #080f5b;
    box-shadow: 0 0 0 3px rgba( 8, 15, 91, 0.14 );
}
.nf-aiform-modal__error {
    margin: 12px 0 0;
    padding: 8px 10px;
    background: #fef2f2;
    border: 1px solid #fecaca;
    border-radius: 6px;
    color: #b91c1c;
    font-size: 12px;
}
.nf-aiform-modal__usage {
    margin: 12px 0 0;
    color: #475569;
    font-size: 12px;
    line-height: 1.4;
}
.nf-aiform-modal__foot {
    display: flex;
    gap: 8px;
    justify-content: flex-end;
    flex-wrap: wrap;
    padding: 16px 22px 18px;
    border-top: 1px solid #f1f5f9;
    margin-top: 16px;
}
/* Self-contained button rules — the AI modal renders into
 * document.body so it CAN'T inherit the rich bundle's
 * .neural-forms-btn primary token; specifying everything inline
 * here keeps the look stable wherever the modal is mounted, and
 * avoids cascading conflicts with WP's .button / .button-primary
 * (those classes are intentionally NOT applied to the markup so
 * their high-specificity rules don't win the cascade either). */
.nf-aiform-modal__btn {
    min-width: 108px;
    height: 36px;
    padding: 0 16px;
    border-radius: 6px;
    font-size: 13px;
    font-weight: 600;
    line-height: 1;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-sizing: border-box;
    border: 1px solid transparent;
    transition: background 120ms ease, color 120ms ease, border-color 120ms ease;
    font-family: inherit;
}
.nf-aiform-modal__btn:focus-visible {
    outline: 2px solid #2563eb;
    outline-offset: 2px;
}
.nf-aiform-modal__btn:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

/* Cancel / Edit-prompt — secondary muted (matches Unsaved modal's
 * .nf-unsaved-modal__btn--stay: bg #f3f4f6, text #1f2937,
 * border #e5e7eb). */
.nf-aiform-modal__btn--cancel {
    background: #f3f4f6;
    color: #1f2937;
    border-color: #e5e7eb;
}
.nf-aiform-modal__btn--cancel:hover:not(:disabled) {
    background: #e5e7eb;
}

/* Primary — dark navy, matches Unsaved modal's "Save as Draft"
 * .neural-forms-btn--primary (the rich bundle uses #080f5b for
 * --f-blue-600). Inline values so this works regardless of mount. */
.nf-aiform-modal__btn--primary {
    background: #080f5b;
    color: #ffffff;
    border-color: #080f5b;
}
.nf-aiform-modal__btn--primary:hover:not(:disabled) {
    background: #050942;
    border-color: #050942;
}
.nf-aiform-modal__fields {
    margin: 0;
    padding: 0;
    list-style: none;
    display: grid;
    grid-template-columns: repeat( auto-fill, minmax( 220px, 1fr ) );
    gap: 6px 12px;
    font-size: 12px;
    color: #334155;
}
.nf-aiform-modal__fields li {
    display: flex;
    align-items: center;
    gap: 6px;
}
.nf-aiform-modal__type {
    display: inline-block;
    padding: 1px 6px;
    border-radius: 4px;
    background: #e2e8f0;
    color: #1e293b;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.02em;
    text-transform: lowercase;
}
.nf-aiform-modal__more {
    color: #64748b;
}
.nf-aiform-modal__warnings {
    margin: 12px 0 0;
    padding: 10px 12px;
    background: #fffbeb;
    border: 1px solid #fde68a;
    border-radius: 4px;
    list-style: disc;
    padding-left: 28px;
    color: #92400e;
    font-size: 12px;
}
CSS;
	}

	/**
	 * Forms-list-only: inject auto-detected type badge + submission /
	 * spam counts under the form name, and an "Analytics" action link
	 * into the row's actions cell. The rich 1.0.0 admin bundle does
	 * not surface these natively and we cannot rebuild it (see
	 * "Admin build warning" in CLAUDE.md), so the metadata is
	 * delivered via a vanilla-JS injector + MutationObserver — same
	 * pattern as enqueue_shortcode_column_injector().
	 *
	 * Data flows from FormsEndpoint::get_forms() (which already
	 * computes detected_type / entry_count / spam_count for every
	 * row) — but the rich bundle's existing forms-list fetch does
	 * not redraw to consume those new keys. So we localise our own
	 * slug -> meta map at PHP enqueue time, identical in spirit to
	 * the shortcode payload, and bind row-level rendering against it.
	 *
	 * Removed once the rich bundle is replaced by a split forms.js
	 * that renders these chips natively.
	 */
	private static function enqueue_forms_list_meta_injector(): void {
		$result = \NeuralForms\Forms\FormRepository::list(
			array(
				'status'   => 'any',
				'per_page' => 200,
				'page'     => 1,
				'orderby'  => 'name',
				'order'    => 'ASC',
			)
		);

		$items = is_array( $result['items'] ?? null ) ? $result['items'] : array();
		$ids   = array();
		foreach ( $items as $form ) {
			$fid = (int) ( $form['id'] ?? 0 );
			if ( $fid > 0 ) {
				$ids[] = $fid;
			}
		}
		$totals = ! empty( $ids )
			? \NeuralForms\Storage\EntryRepository::count_form_totals( $ids )
			: array();

		// Poll/Quiz submission cap. Pro flips the capability via
		// `neural_forms_can_poll_quiz_unlimited_submissions`, so when
		// $cap_unlimited is true the cap notice is suppressed in the
		// UI. $cap_limit mirrors SubmitEndpoint::check_poll_quiz_
		// submission_limit() so the displayed limit always matches
		// the enforced one (filter override included).
		$cap_unlimited = \NeuralForms\Core\Capabilities::can(
			\NeuralForms\Core\Capabilities::POLL_QUIZ_UNLIMITED_SUBMISSIONS
		);
		$cap_limit     = (int) apply_filters( 'neural_forms_poll_quiz_submission_limit', 200 );
		// A 0/negative filter return means "no cap" — same semantics
		// the enforcer uses.
		if ( $cap_limit <= 0 ) {
			$cap_unlimited = true;
		}

		$capped_types = array(
			\NeuralForms\Forms\FormTypeDetector::TYPE_POLL,
			\NeuralForms\Forms\FormTypeDetector::TYPE_QUIZ,
			\NeuralForms\Forms\FormTypeDetector::TYPE_MIXED,
		);

		$by_slug = array();
		$by_name = array();
		foreach ( $items as $form ) {
			$slug = (string) ( $form['slug'] ?? '' );
			if ( $slug === '' ) {
				continue;
			}
			$fid              = (int) ( $form['id'] ?? 0 );
			$name             = (string) ( $form['name'] ?? '' );
			$type             = \NeuralForms\Forms\FormTypeDetector::detect( $form['form_schema'] ?? null );
			$row              = $totals[ $fid ] ?? array(
				'entry_count' => 0,
				'spam_count'  => 0,
			);
			$is_capped_type   = in_array( $type, $capped_types, true );
			$entry            = array(
				'id'           => $fid,
				'slug'         => $slug,
				'name'         => $name,
				'type'         => $type,
				'typeLabel'    => \NeuralForms\Forms\FormTypeDetector::label( $type ),
				'entryCount'   => (int) $row['entry_count'],
				'spamCount'    => (int) $row['spam_count'],
				'analyticsUrl' => admin_url( 'admin.php?page=neural-forms-results&form_id=' . $fid ),
				// Lite poll/quiz cap fields. `showCap` is the single
				// flag the JS injector reads; everything else is the
				// data the notice renders. Pro installs always get
				// showCap=false so the row stays clean.
				'showCap'      => $is_capped_type && ! $cap_unlimited,
				'capLimit'     => $is_capped_type ? $cap_limit : 0,
			);
			$by_slug[ $slug ] = $entry;
			if ( $name !== '' ) {
				$by_name[ strtolower( $name ) ] = $entry;
			}
		}

		$payload = wp_json_encode(
			array(
				'bySlug' => $by_slug,
				'byName' => $by_name,
				'i18n'   => array(
					'analytics'     => __( 'Analytics', 'neural-forms-lite' ),
					'submissions'   => __( 'submissions', 'neural-forms-lite' ),
					'submission'    => __( 'submission', 'neural-forms-lite' ),
					'spam'          => __( 'spam', 'neural-forms-lite' ),
					'analyticsAria' => __( 'Open analytics for this form', 'neural-forms-lite' ),
					/* translators: 1: current entry count, 2: cap (e.g. "200"). */
					'capNotice'     => __( '%1$s of %2$s entries used (Lite limit).', 'neural-forms-lite' ),
					'capReached'    => __( 'Lite entry limit reached.', 'neural-forms-lite' ),
					'capUpgrade'    => __( 'Upgrade to Pro for unlimited entries.', 'neural-forms-lite' ),
				),
				'upgradeUrl' => esc_url_raw( 'https://neuralforms.ai/pricing' ),
			)
		);

		wp_add_inline_script(
			'neural-forms-admin',
			'window.neuralFormsListMeta = ' . $payload . ';',
			'before'
		);
		wp_add_inline_script( 'neural-forms-admin', self::forms_list_meta_injector_js(), 'after' );
		wp_add_inline_style( 'neural-forms-admin', self::forms_list_meta_injector_css() );
	}

	/** Vanilla-JS injector that paints the badge + counts + Analytics action. */
	private static function forms_list_meta_injector_js(): string {
		return <<<'JS'
( function () {
    var data = window.neuralFormsListMeta;
    if ( ! data || ! data.bySlug ) return;
    var i18n = data.i18n || {};

    var mount = document.getElementById( 'neural-forms-app' );
    if ( ! mount ) return;

    function lookup( row ) {
        var slugEl = row.querySelector( '.neural-forms-forms-list__form-slug' );
        if ( slugEl ) {
            var slug = ( slugEl.textContent || '' ).trim();
            if ( slug && data.bySlug[ slug ] ) return data.bySlug[ slug ];
        }
        // Name fallback (parity with shortcode injector).
        var nameEl = row.querySelector( '.neural-forms-forms-list__form-name' );
        if ( nameEl ) {
            var name = ( nameEl.textContent || '' ).trim().toLowerCase();
            if ( name && data.byName[ name ] ) return data.byName[ name ];
        }
        return null;
    }

    function paintMeta( row, form ) {
        if ( row.querySelector( '[data-nf-form-meta]' ) ) return;
        var nameCell = row.querySelector( '.neural-forms-forms-list__cell--name' )
            || row.querySelector( '.neural-forms-forms-list__form-slug' );
        if ( ! nameCell ) return;

        var meta = document.createElement( 'div' );
        meta.setAttribute( 'data-nf-form-meta', '1' );
        meta.className = 'nf-list-meta';

        var badge = document.createElement( 'span' );
        badge.className = 'nf-list-meta__badge nf-list-meta__badge--' + ( form.type || 'simple' );
        badge.textContent = form.typeLabel || '';
        meta.appendChild( badge );

        var counts = document.createElement( 'span' );
        counts.className = 'nf-list-meta__counts';
        var n   = form.entryCount | 0;
        var lbl = ( n === 1 ? ( i18n.submission || 'submission' ) : ( i18n.submissions || 'submissions' ) );
        counts.appendChild( document.createTextNode( n + ' ' + lbl ) );
        if ( ( form.spamCount | 0 ) > 0 ) {
            var sep = document.createElement( 'span' );
            sep.className = 'nf-list-meta__sep';
            sep.textContent = ' · ';
            counts.appendChild( sep );
            var sp = document.createElement( 'span' );
            sp.className = 'nf-list-meta__spam';
            sp.textContent = ( form.spamCount | 0 ) + ' ' + ( i18n.spam || 'spam' );
            counts.appendChild( sp );
        }
        meta.appendChild( counts );

        // Append after slug if present, else into the name cell.
        var slugEl = nameCell.querySelector
            ? nameCell.querySelector( '.neural-forms-forms-list__form-slug' )
            : null;
        if ( slugEl && slugEl.parentNode ) {
            slugEl.parentNode.insertBefore( meta, slugEl.nextSibling );
        } else {
            nameCell.appendChild( meta );
        }

        // Lite poll/quiz cap notice. PHP sets showCap=true only when
        // the form is poll/quiz/mixed AND the unlimited capability is
        // off — Pro installs (or filter-overridden cap of 0) never
        // get here. We render a small mint-tinted notice below the
        // count + a "Upgrade to Pro" link to the pricing page.
        if ( form.showCap ) {
            var notice = document.createElement( 'div' );
            notice.className = 'nf-list-meta__cap';
            var cap     = form.capLimit | 0;
            var reached = n >= cap;

            // Format numbers with the browser's locale separators so
            // "1,000" reads naturally (CSV-friendly comma) without
            // forking the PHP-side i18n string.
            var nFmt   = ( typeof n.toLocaleString === 'function' )   ? n.toLocaleString()   : String( n );
            var capFmt = ( typeof cap.toLocaleString === 'function' ) ? cap.toLocaleString() : String( cap );

            var notice_text = reached
                ? ( i18n.capReached || 'Lite entry limit reached.' )
                : ( i18n.capNotice || '%1$s of %2$s entries used (Lite limit).' )
                    .replace( '%1$s', nFmt )
                    .replace( '%2$s', capFmt );

            notice.appendChild( document.createTextNode( notice_text + ' ' ) );

            var link = document.createElement( 'a' );
            link.className = 'nf-list-meta__cap-link';
            link.href = data.upgradeUrl || 'https://neuralforms.ai/pricing';
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = i18n.capUpgrade || 'Upgrade to Pro for unlimited entries.';
            notice.appendChild( link );

            if ( reached ) {
                notice.classList.add( 'nf-list-meta__cap--reached' );
            }

            meta.appendChild( notice );
        }
    }

    function paintAction( row, form ) {
        if ( row.querySelector( '[data-nf-analytics-btn]' ) ) return;
        var actions = row.querySelector( '.neural-forms-forms-list__cell--actions' );
        if ( ! actions ) return;

        var a = document.createElement( 'a' );
        a.setAttribute( 'data-nf-analytics-btn', '1' );
        a.className = 'neural-forms-forms-list__action-btn nf-list-meta__analytics-btn';
        a.href = form.analyticsUrl || '#';
        a.textContent = i18n.analytics || 'Analytics';
        a.setAttribute( 'aria-label', i18n.analyticsAria || 'Open analytics' );

        // Insert before the first existing action button so the row keeps
        // its visual rhythm — Edit | Analytics | Archive.
        var firstBtn = actions.querySelector( '.neural-forms-forms-list__action-btn' );
        if ( firstBtn ) {
            actions.insertBefore( a, firstBtn.nextSibling );
        } else {
            actions.appendChild( a );
        }
    }

    function scan() {
        var rows = mount.querySelectorAll( '.neural-forms-forms-list__row' );
        for ( var i = 0; i < rows.length; i++ ) {
            var form = lookup( rows[ i ] );
            if ( ! form ) continue;
            paintMeta( rows[ i ], form );
            paintAction( rows[ i ], form );
        }
    }

    scan();
    var observer = new MutationObserver( function () { scan(); } );
    observer.observe( mount, { childList: true, subtree: true } );
} )();
JS;
	}

	/** Scoped CSS for the badge / counts / Analytics action chips and the
	 *  surrounding Forms-list layout polish (wider container, balanced
	 *  columns, action button rhythm). All overrides are scoped under
	 *  #neural-forms-app so they cannot bleed onto other admin screens. */
	private static function forms_list_meta_injector_css(): string {
		return <<<'CSS'
/* Container widening — the rich bundle caps .neural-forms-forms-list at
 * --f-content-width (960px), which makes the table stop ~900px wide
 * even on a 1600px screen. Override to 1440px so wide screens use the
 * available horizontal space. WP admin chrome already provides the
 * outer left/right padding; we keep it. */
#neural-forms-app .neural-forms-forms-list {
    max-width: 1440px;
}

/* Header: title left, "+ New Form" right. The bundle already does this
 * at desktop widths but uses a column layout on narrow viewports —
 * that part is unchanged. We just widen the header to track the
 * widened table so the "+ New Form" button sits flush with the
 * right edge of the table instead of floating mid-page. */
#neural-forms-app .neural-forms-forms-list__header {
    width: 100%;
}

/* Column widths.
 *
 * The rich bundle's table is `width:100%` with no per-column widths,
 * so on a wide page each cell stretches to its content. We pin Status
 * and Actions to compact widths and let Name flex into the remainder;
 * the Shortcode column has its own widths from the shortcode injector. */
#neural-forms-app .neural-forms-forms-list__th--name,
#neural-forms-app .neural-forms-forms-list__cell--name {
    min-width: 260px;
}
#neural-forms-app .neural-forms-forms-list__th--status,
#neural-forms-app .neural-forms-forms-list__cell--status {
    width: 120px;
    min-width: 120px;
}
#neural-forms-app .neural-forms-forms-list__th--actions,
#neural-forms-app .neural-forms-forms-list__cell--actions {
    /* "width:1%" + white-space:nowrap is the classic shrink-to-fit
     * trick: the column claims only as much width as its longest
     * action-row needs, and Name absorbs the rest. */
    width: 1%;
    white-space: nowrap;
}

/* Cell padding nudge for breathing room in wide rows. */
#neural-forms-app .neural-forms-forms-list__cell {
    padding: 16px 18px;
}

/* Keep the slug visible on desktop — bundle hides it at the narrow
 * breakpoint via its own media query, which we don't touch. This rule
 * just confirms the desktop default. */
@media ( min-width: 769px ) {
    #neural-forms-app .neural-forms-forms-list__form-slug {
        display: block;
    }
}

/* Actions cell — replace ad-hoc margin-right between buttons with a
 * consistent rhythm. The bundle gives every action button
 * margin-right:6px individually; that's fine, we just align vertical. */
#neural-forms-app .neural-forms-forms-list__cell--actions .neural-forms-forms-list__action-btn {
    vertical-align: middle;
}

/* Analytics action button — brand mint accent on navy text so it reads
 * as a meaningful action without overpowering "+ New Form" or "Edit". */
#neural-forms-app .nf-list-meta__analytics-btn {
    background: rgba( 21, 219, 149, 0.12 );
    color: #080f5b;
    border: 1px solid rgba( 21, 219, 149, 0.45 );
    border-radius: 4px;
    text-decoration: none;
    margin-right: 6px;
    margin-left: 0;
    padding: 6px 14px;
    font-weight: 500;
    line-height: 1;
    transition: background 120ms ease, border-color 120ms ease;
}
#neural-forms-app .nf-list-meta__analytics-btn:hover,
#neural-forms-app .nf-list-meta__analytics-btn:focus {
    background: rgba( 21, 219, 149, 0.22 );
    border-color: rgba( 21, 219, 149, 0.65 );
    color: #080f5b;
    text-decoration: none;
    box-shadow: none;
}

/* Metadata row under the form name — the badge + counts chips. */
#neural-forms-app .nf-list-meta {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-top: 6px;
    flex-wrap: wrap;
    font-size: 11px;
    line-height: 1.4;
}
#neural-forms-app .nf-list-meta__badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    background: #eef0f4;
    color: #4b5563;
    border: 1px solid #e2e5ea;
}
#neural-forms-app .nf-list-meta__badge--poll {
    background: rgba( 21, 219, 149, 0.12 );
    color: #0f766e;
    border-color: rgba( 21, 219, 149, 0.32 );
}
#neural-forms-app .nf-list-meta__badge--quiz {
    background: rgba( 8, 15, 91, 0.08 );
    color: #080f5b;
    border-color: rgba( 8, 15, 91, 0.22 );
}
#neural-forms-app .nf-list-meta__badge--survey {
    background: rgba( 217, 119, 6, 0.10 );
    color: #b45309;
    border-color: rgba( 217, 119, 6, 0.28 );
}
#neural-forms-app .nf-list-meta__badge--mixed {
    background: #080f5b;
    color: #ffffff;
    border-color: #080f5b;
}
#neural-forms-app .nf-list-meta__counts {
    color: #6b7280;
    font-size: 11px;
    font-variant-numeric: tabular-nums;
}
#neural-forms-app .nf-list-meta__sep {
    color: #9ca3af;
}
#neural-forms-app .nf-list-meta__spam {
    color: #b45309;
    font-weight: 600;
}

/* Poll/quiz Lite-cap notice. Sits on its own line below the count
 * so the regular meta row stays compact. Mint-tinted background +
 * navy text mirrors the AI card on the empty inspector — same
 * "this is a Pro feature heads-up" visual family. The --reached
 * modifier swaps to the warning palette when the form already hit
 * the 200 entry cap and submissions are being rejected. */
#neural-forms-app .nf-list-meta__cap {
    margin-top: 4px;
    padding: 4px 8px;
    background: #ecfdf5;
    border: 1px solid rgba( 21, 219, 149, 0.35 );
    border-radius: 6px;
    color: #064e3b;
    font-size: 11px;
    line-height: 1.4;
    display: inline-block;
}
#neural-forms-app .nf-list-meta__cap--reached {
    background: #fef2f2;
    border-color: #fecaca;
    color: #991b1b;
}
#neural-forms-app .nf-list-meta__cap-link {
    color: #080f5b;
    font-weight: 600;
    text-decoration: underline;
    text-underline-offset: 2px;
}
#neural-forms-app .nf-list-meta__cap-link:hover,
#neural-forms-app .nf-list-meta__cap-link:focus-visible {
    color: #050942;
    outline: none;
}
#neural-forms-app .nf-list-meta__cap--reached .nf-list-meta__cap-link {
    color: #991b1b;
}

/* Tablet — give the shortcode column a bit more room than the bundle's
 * default and keep the name column readable. */
@media ( max-width: 1280px ) {
    #neural-forms-app .neural-forms-forms-list {
        max-width: 100%;
    }
    #neural-forms-app .neural-forms-forms-list__cell {
        padding: 14px 14px;
    }
}

/* Narrow / mobile — preserve readability without forcing horizontal
 * scroll. Status and Actions widths relax so the row doesn't squeeze. */
@media ( max-width: 768px ) {
    #neural-forms-app .neural-forms-forms-list__th--status,
    #neural-forms-app .neural-forms-forms-list__cell--status {
        width: auto;
        min-width: 0;
    }
    #neural-forms-app .nf-list-meta {
        gap: 6px;
    }
    #neural-forms-app .nf-list-meta__analytics-btn {
        padding: 5px 10px;
        font-size: 12px;
    }
}
CSS;
	}

	// Helpers

	/**
	 * True if the current screen belongs to Neural Forms.
	 */
	private static function is_neural_forms_page( string $hook ): bool {
		return strpos( $hook, self::MENU_SLUG ) !== false;
	}

	/**
	 * True when the URL identifies the form-builder editor screen
	 * (?page=neural-forms&edit=N or &new=1). Used by enqueue_assets()
	 * to swap to the split-bundle builder instead of the rich admin
	 * bundle. Capability is enforced upstream by add_menu_page().
	 */
	private static function is_builder_screen(): bool {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$edit   = isset( $_GET['edit'] ) ? (int) $_GET['edit'] : 0;
		$is_new = isset( $_GET['new'] ) && $_GET['new'] === '1';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $page === self::MENU_SLUG && ( $edit > 0 || $is_new );
	}

	/**
	 * True when ?page=neural-forms-results. The results / analytics
	 * screen ships as its own split bundle and mounts on
	 * #neural-forms-results-app — separate root from the per-screen
	 * bundles which all mount under #neural-forms-app.
	 */
	private static function is_results_screen(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return $page === 'neural-forms-results';
	}

	/**
	 * True when ?page=neural-forms-entries. The entries screen ships
	 * as its own split bundle in 1.1.0+ (build/entries.js +
	 * build/entries.css) so the inbox UI can iterate independently of
	 * the other admin screens.
	 */
	private static function is_entries_screen(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return $page === 'neural-forms-entries';
	}

	/**
	 * Resolve the current screen identifier from the ?page= query parameter.
	 *
	 * Falls back to the first entry in SCREENS - no magic string.
	 * If new screens are added to SCREENS, the fallback updates automatically.
	 */
	private static function get_current_screen(): string {
		// The ?page= param is WordPress's own admin-router input, not a
		// submitted form field. Capability is enforced by add_menu_page()
		// before this runs, and the value is whitelisted against SCREENS.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		// PHP 8.x: reset() requires a variable (pass-by-reference). A class
		// constant cannot be referenced directly, so copy SCREENS into a
		// local first. array_key_first() would also work but reset() keeps
		// the "first declared entry is the default" invariant explicit.
		$screens = self::SCREENS;
		return $screens[ $page ] ?? reset( $screens );
	}

	/**
	 * Data passed to window.neuralFormsAdmin in the browser.
	 * Grouped by concern so each consumer (middleware, router, UI) reads
	 * only its own namespace without touching unrelated values.
	 */
	/** Boot flags for AiPromptPanel (builder) — see FormGeneratorService::status(). */
	private static function ai_form_generate_boot(): array {
		$snap = \NeuralForms\AI\FormGeneratorService::status();
		return array(
			'configured'       => (bool) $snap['configured'],
			'cloudConnected'   => (bool) $snap['cloud_connected'],
			'aiEnabled'        => (bool) $snap['ai_enabled'],
			'plan'             => (string) $snap['plan'],
			'eligible'         => (bool) $snap['eligible'],
			'creditsAvailable' => (bool) $snap['credits']['available'],
			'maxPromptChars'   => (int) $snap['limits']['max_prompt_chars'],
		);
	}

	private static function script_data(): array {
		$data = array(
			'screen'    => self::get_current_screen(),

			'api'       => array(
				// Lite-namespace base for default short-form paths like '/forms'.
				'url'   => esc_url_raw( rest_url( \NeuralForms\Rest\RestAPI::NAMESPACE ) ),
				// REST root, used by the middleware when a caller passes a path
				// that already includes its own namespace (e.g. Pro's
				// '/neural-forms-pro/v1/...'). Without this, those paths get
				// double-prefixed against `url` and 404.
				'root'  => esc_url_raw( rest_url() ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
			),

			'admin'     => array(
				'ajaxUrl'    => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
				'adminEmail' => (string) get_option( 'admin_email' ),
				'siteName'   => (string) get_bloginfo( 'name' ),
			),

			// 1.2.0: BCP-47 site language for the "Translate to …" draft action.
			'siteLanguage' => str_replace( '_', '-', (string) get_locale() ),

			'user'      => array(
				'id'   => get_current_user_id(),
				'caps' => array(
					'manageForms' => current_user_can( NEURAL_FORMS_CAP_MANAGE_FORMS ),
				),
			),

			'plugin'    => array(
				'version'        => NEURAL_FORMS_VERSION,
				'features'       => \NeuralForms\Core\Config::features(),
				'cloudAiEnabled' => (bool) \NeuralForms\Core\Config::get( 'cloud_ai_enabled' ),
				'cloudApiKeySet' => \NeuralForms\Core\Config::get( 'cloud_api_key' ) !== '',
				// "Create form with Neural AI" boot flags (Lite-owned since
				// 2026-10-30). Flags only — never a key or model name.
				'aiFormGenerate' => self::ai_form_generate_boot(),
				// Email Settings > "Default reply subject" — the reply
				// composer pre-fills its Subject field from this (tokens
				// {site_name} / {form_name} resolved client-side).
				'replySubjectPattern' => (string) \NeuralForms\Core\Config::get( 'reply_subject_pattern', 'Re: Your submission' ),
				// Host upload cap in MB (wp_max_upload_size) — the builder's
				// File Upload "Maximum file size" control shows + caps to it.
				'maxUploadMb'         => function_exists( 'wp_max_upload_size' ) ? round( wp_max_upload_size() / 1048576, 1 ) : 0,
				// 1.3.0 Address field: default-country dropdown in the builder.
				'countries'           => \NeuralForms\Forms\Countries::all(),
				// 1.3.0 lead scoring: AI score at or above this = hot lead.
				'hotLeadScore'        => \NeuralForms\Workflows\LeadRouting::hot_score(),
				'frontendSubmissions' => array(
					'postTypes' => \NeuralForms\Submissions\PostSubmission::post_types(),
					'roles'     => \NeuralForms\Submissions\UserRegistration::safe_roles(),
					'authors'   => array_map(
						static function ( $u ) {
							return array( 'id' => (int) $u->ID, 'name' => (string) $u->display_name );
						},
						get_users( array( 'capability' => 'edit_posts', 'number' => 100, 'fields' => array( 'ID', 'display_name' ), 'orderby' => 'display_name' ) )
					),
					'currentUser' => get_current_user_id(),
				),
				'aiSpam'         => array(
					'enabled'   => (bool) \NeuralForms\Core\Config::get( 'ai_spam_enabled' ),
					'mode'      => (string) \NeuralForms\Core\Config::get( 'ai_spam_mode' ),
					'threshold' => (int) \NeuralForms\Core\Config::get( 'ai_spam_threshold' ),
				),
				// Plugin-level capability snapshot ("is Pro installed?"). The
				// React bundle consults this to pick the right upsell vs.
				// unlocked UI. Cloud-plan gating remains on the `plan` key.
				'capabilities'   => \NeuralForms\Core\Capabilities::all(),
				// 1.2.0 lead stages (id/label, display order) for the inbox
				// stage select + sidebar counts. Filterable via
				// `neural_forms_lead_stages`.
				'leadStages'     => \NeuralForms\Storage\LeadStages::for_script(),
				// True when Pro is active. When the user's cloud plan already
				// includes Pro features but the Pro plugin isn't installed,
				// the upsell modal swaps "Upgrade plan" for "Download Pro".
				'proInstalled'   => class_exists( '\\NeuralForms\\Pro\\NeuralFormsPro' ),
				'proDownloadUrl' => 'https://neuralforms.ai/my-account/downloads/',
			),

			// Plan + capabilities, identical shape to GET /settings.cloud_plan.
			// The JS PlanStore seeds from this on boot.
			'plan'      => \NeuralForms\Plan\PlanManager::public_payload(),

			'captcha'   => array(
				'configured'  => \NeuralForms\Captcha\CaptchaManager::is_configured(),
				'settingsUrl' => esc_url_raw( admin_url( 'admin.php?page=neural-forms-settings' ) ),
			),

			// 1.3.0: per-form Akismet check needs the Akismet plugin connected.
			'akismet'   => array(
				'available' => \NeuralForms\Spam\Akismet::available(),
				'installed' => class_exists( '\\Akismet' ),
				'pluginUrl' => esc_url_raw( admin_url( class_exists( '\\Akismet' ) ? 'options-general.php?page=akismet-key-config' : 'plugin-install.php?s=akismet&tab=search&type=term' ) ),
			),

			'migration' => array(
				'cf7Active' => is_plugin_active( 'contact-form-7/wp-contact-form-7.php' ),
			),
		);

		/**
		 * Filter the boot data localized into window.neuralFormsAdmin.
		 *
		 * Add-on plugins (e.g. Neural Forms Pro) can attach their own namespaced
		 * data here - e.g. $data['pro'] = [ 'license' => ..., 'slots' => [...] ] -
		 * so they can share the same localized payload rather than enqueuing an
		 * additional script just to carry a few values.
		 *
		 * Keep added keys namespaced to avoid colliding with Lite's existing
		 * shape. Never mutate or remove Lite's own keys.
		 *
		 * @param array $data The full localized payload.
		 */
		return apply_filters( 'neural_forms_admin_script_data', $data );
	}
}
