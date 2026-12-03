<?php
/**
 * Review + email tips admin notice.
 *
 * @package NeuralForms
 */

namespace NeuralForms\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One dismissible notice, shown to users who can manage_options, only on
 * the Plugins screen and this plugin's own admin pages, 7 days after
 * activation:
 *
 *   Line 1: review request: Leave a review (new tab), Maybe later
 *           (hide 30 days), I already did / Don't ask again (hide forever).
 *   Line 2: "Send me tips" email box, prefilled with the admin email.
 *
 * Rules: shown once; after "Maybe later" (or the X) nothing for 30 days,
 * then once more without a "Maybe later" button, then never. No request
 * leaves the site unless the user clicks "Send me tips"; that click is a
 * nonce-checked admin-ajax call and the server posts the JSON on.
 *
 * Portable: copy this file and review-notice.js (same folder) into another
 * plugin, change the namespace and the 'neural-forms-lite' text domain,
 * and call boot() with that plugin's config. Nothing else is
 * plugin-specific.
 */
class ReviewNotice {

	const DELAY_DAYS  = 7;
	const SNOOZE_DAYS = 30;
	const CAP         = 'manage_options';

	/**
	 * Settings passed to boot().
	 *
	 * @var array
	 */
	private static $config = array();

	/**
	 * Register the hooks.
	 *
	 * @param array $config {
	 *     Notice settings.
	 *
	 *     @type string   $id            Option / ajax prefix, e.g. 'neural_forms_lite'.
	 *     @type string   $name          Product name in the notice, e.g. 'Neural Forms'.
	 *     @type string   $slug          WordPress.org slug, also sent as `plugin`.
	 *     @type string   $version       Sent as `plugin_version`.
	 *     @type string[] $pages         admin.php?page= prefixes that count as the plugin's pages.
	 *     @type string[] $exclude       Page slugs never to show it on.
	 *     @type string   $subscribe_url Where "Send me tips" posts.
	 * }
	 */
	public static function boot( array $config ): void {
		self::$config = wp_parse_args(
			$config,
			array(
				'id'            => '',
				'name'          => '',
				'slug'          => '',
				'version'       => '',
				'pages'         => array(),
				'exclude'       => array(),
				'subscribe_url' => '',
			)
		);
		if ( '' === self::$config['id'] || '' === self::$config['slug'] ) {
			return;
		}

		add_action( 'admin_init', array( self::class, 'ensure_activation_time' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		// Some plugin pages strip every admin_notices callback at
		// in_admin_header (to keep React layouts clean), so register late.
		add_action( 'in_admin_header', array( self::class, 'hook_render' ), PHP_INT_MAX );
		add_action( 'wp_ajax_' . self::action(), array( self::class, 'ajax' ) );
	}

	/**
	 * Store the activation time. Call from the activation hook; an existing
	 * record is never reset, so deactivating and reactivating changes nothing.
	 *
	 * @param string $id The config id.
	 */
	public static function record_activation( string $id ): void {
		add_option( $id . '_review_notice', array( 'activated' => time() ), '', false );
	}

	/**
	 * Installs that were active before this shipped start counting now.
	 */
	public static function ensure_activation_time(): void {
		if ( false === get_option( self::option() ) ) {
			self::record_activation( self::$config['id'] );
		}
	}

	/**
	 * Attach the renderer after any notice stripping has run.
	 */
	public static function hook_render(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * The stored state with defaults.
	 *
	 * @return array{activated:int,snoozed:int,until:int,done:bool,subscribed:bool}
	 */
	public static function state(): array {
		$raw = get_option( self::option(), array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'activated'  => (int) ( $raw['activated'] ?? time() ),
			'snoozed'    => (int) ( $raw['snoozed'] ?? 0 ),
			'until'      => (int) ( $raw['until'] ?? 0 ),
			'done'       => ! empty( $raw['done'] ),
			'subscribed' => ! empty( $raw['subscribed'] ),
		);
	}

	/**
	 * Due once the delay has passed, not snoozed, and not finished.
	 *
	 * @param array $state State from state().
	 * @param int   $now   Unix time.
	 */
	public static function is_due( array $state, int $now ): bool {
		if ( ! empty( $state['done'] ) ) {
			return false;
		}
		if ( $now < (int) $state['activated'] + self::DELAY_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		return $now >= (int) $state['until'];
	}

	/**
	 * State after one button / X click. 'later' snoozes the first time and
	 * ends it the second time.
	 *
	 * @param array  $state  State from state().
	 * @param string $choice later | done | never.
	 * @param int    $now    Unix time.
	 * @return array|null New state, or null for an unknown choice.
	 */
	public static function apply_choice( array $state, string $choice, int $now ): ?array {
		switch ( $choice ) {
			case 'later':
				if ( (int) $state['snoozed'] < 1 ) {
					$state['snoozed'] = 1;
					$state['until']   = $now + self::SNOOZE_DAYS * DAY_IN_SECONDS;
				} else {
					$state['done'] = true;
				}
				return $state;
			case 'done':
			case 'never':
				$state['done'] = true;
				return $state;
		}
		return null;
	}

	/**
	 * Whether the current request should show the notice.
	 */
	public static function should_show(): bool {
		if ( ! current_user_can( self::CAP ) || ! self::on_allowed_screen() ) {
			return false;
		}
		return self::is_due( self::state(), time() );
	}

	/**
	 * The Plugins screen or one of the configured plugin pages.
	 */
	private static function on_allowed_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'plugins' === $screen->id ) {
			return true;
		}
		// Set by wp-admin/admin.php from ?page=, already sanitised there.
		global $plugin_page;
		$page = is_string( $plugin_page ) ? $plugin_page : '';
		if ( '' === $page || in_array( $page, (array) self::$config['exclude'], true ) ) {
			return false;
		}
		foreach ( (array) self::$config['pages'] as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( $page, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Load the small click handler, only where the notice shows.
	 */
	public static function enqueue(): void {
		if ( ! self::should_show() ) {
			return;
		}
		wp_enqueue_script(
			self::css_class(),
			plugins_url( 'review-notice.js', __FILE__ ),
			array(),
			self::$config['version'],
			true
		);
	}

	/**
	 * Print the notice.
	 */
	public static function render(): void {
		if ( ! self::should_show() ) {
			return;
		}
		$state  = self::state();
		$second = $state['snoozed'] >= 1;
		$cls    = self::css_class();
		$field  = self::$config['id'] . '_review_email';
		$review = 'https://wordpress.org/support/plugin/' . rawurlencode( self::$config['slug'] ) . '/reviews/#new-post';
		?>
		<div class="notice notice-info is-dismissible <?php echo esc_attr( $cls ); ?>" data-review-notice
			data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-action="<?php echo esc_attr( self::action() ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::action() ) ); ?>"
			data-second="<?php echo $second ? '1' : '0'; ?>"
			data-sending="<?php esc_attr_e( 'Sending…', 'neural-forms-lite' ); ?>"
			data-failed="<?php esc_attr_e( 'Could not sign you up right now. Please try again later.', 'neural-forms-lite' ); ?>">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: plugin name, e.g. "Neural Forms". */
						__( 'Enjoying %s? A review on WordPress.org helps us a lot.', 'neural-forms-lite' ),
						self::$config['name']
					)
				);
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $review ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'neural-forms-lite' ); ?></a>
				<?php if ( ! $second ) : ?>
					<button type="button" class="button" data-review-choice="later"><?php esc_html_e( 'Maybe later', 'neural-forms-lite' ); ?></button>
				<?php endif; ?>
				<button type="button" class="button-link" data-review-choice="done"><?php esc_html_e( 'I already did', 'neural-forms-lite' ); ?></button>
				&nbsp;
				<button type="button" class="button-link" data-review-choice="never"><?php esc_html_e( 'Don\'t ask again', 'neural-forms-lite' ); ?></button>
			</p>
			<?php if ( ! $state['subscribed'] ) : ?>
				<form class="<?php echo esc_attr( $cls ); ?>__tips" novalidate>
					<p>
						<label for="<?php echo esc_attr( $field ); ?>"><?php esc_html_e( 'Want setup tips and release news by email?', 'neural-forms-lite' ); ?></label>
						<br />
						<input type="email" id="<?php echo esc_attr( $field ); ?>" name="email" class="regular-text" value="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>" autocomplete="email" required />
						<button type="submit" class="button"><?php esc_html_e( 'Send me tips', 'neural-forms-lite' ); ?></button>
						<span role="status" aria-live="polite"></span>
					</p>
					<p class="description"><?php esc_html_e( 'One or two emails a month. Unsubscribe any time.', 'neural-forms-lite' ); ?></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Admin-ajax handler for every button and the tips form.
	 */
	public static function ajax(): void {
		check_ajax_referer( self::action(), 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';

		if ( 'subscribe' === $choice ) {
			$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
			self::subscribe( $email );
			return;
		}

		$next = self::apply_choice( self::state(), $choice, time() );
		if ( null === $next ) {
			wp_send_json_error( null, 400 );
		}
		update_option( self::option(), $next, false );
		wp_send_json_success();
	}

	/**
	 * Post the address to the subscribe endpoint (the only outgoing request).
	 *
	 * @param string $email Sanitised address.
	 */
	private static function subscribe( string $email ): void {
		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'neural-forms-lite' ) ) );
		}
		$response = wp_remote_post(
			self::$config['subscribe_url'],
			array(
				'timeout' => 10,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'email'          => $email,
						'plugin'         => self::$config['slug'],
						'plugin_version' => self::$config['version'],
						'site'           => home_url(),
					)
				),
			)
		);
		$body     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );

		$ok = ! is_wp_error( $response )
			&& 200 === (int) wp_remote_retrieve_response_code( $response )
			&& is_array( $body )
			&& true === ( $body['ok'] ?? null );
		if ( ! $ok ) {
			wp_send_json_error( array( 'message' => __( 'Could not sign you up right now. Please try again later.', 'neural-forms-lite' ) ) );
		}
		$state               = self::state();
		$state['subscribed'] = true;
		update_option( self::option(), $state, false );
		wp_send_json_success( array( 'message' => __( 'Done. Check your inbox.', 'neural-forms-lite' ) ) );
	}

	/**
	 * Option holding the state.
	 */
	private static function option(): string {
		return self::$config['id'] . '_review_notice';
	}

	/**
	 * Ajax action and nonce action.
	 */
	private static function action(): string {
		return self::$config['id'] . '_review_notice';
	}

	/**
	 * CSS class and script handle.
	 */
	private static function css_class(): string {
		return str_replace( '_', '-', self::$config['id'] ) . '-review-notice';
	}
}
