<?php
/**
 * Elicus Notices: one email sign-up form per site and rationed review requests,
 * shared by every Elicus plugin and theme on the site.
 *
 * Rules (defaults, see settings()):
 * - Email form: from 7 days after the first product of a brand was seen. One form for the
 *   whole site, one unticked box per brand. Answered once, never asked again for that brand.
 * - Review request: from 21 days after the product was seen, on that product's own screen,
 *   one per family, at most 2 per site.
 * - Never two notices on one page, and at least 7 days between notices. A product registered
 *   with 'together' => true shows the email form and its review request on the same page
 *   when both are due (still at least 7 days after the last answer).
 * - "Later" hides for 30 days; after 2 it stops.
 *
 * The email form sends only email, product slug, the site's other active product slugs of
 * that brand, consent, a request id and a honeypot. The review request sends nothing.
 *
 * @package Elicus_Notices
 * @version 1.1.0
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'Elicus_Notices' ) ) {
	return;
}

final class Elicus_Notices {

	const API    = 'https://subscribe.elicus.com/v1';
	const OPTION = 'elicus_notices';
	const NONCE  = 'elicus_notices';

	/** @var array<string,array> Registered products by slug. */
	private static $products = array();

	/** @var bool One notice per page load (two for 'together' products). */
	private static $rendered = false;

	/** @var bool Style + script printed once per page. */
	private static $assets_printed = false;

	/* =========================================================
	 * Setup
	 * ======================================================= */

	public static function boot( array $registered ) {
		if ( ! is_admin() ) {
			return;
		}
		foreach ( $registered as $args ) {
			$args = wp_parse_args(
				$args,
				array(
					'slug'        => '',
					'name'        => '',
					'type'        => 'plugin',  // plugin | theme
					'brand'       => '',        // WPMozo | Neural Forms | Divi Extended
					'family'      => '',
					'file'        => '',        // plugin main file (__FILE__), to read Update URI
					'screens'     => array(),
					'placement'   => 'notice',  // notice | inline (themes: print with elicus_notices_inline())
					'privacy_url' => '',
					'email'       => true,      // false until the brand's audience is live
					'review'      => false,     // URL, or array( 'host' => URL ) chosen by Update URI
					'together'    => false,     // true: email form and review request on the same page when both are due
					'strings'     => array(),
				)
			);
			if ( '' === $args['slug'] || '' === $args['brand'] ) {
				continue;
			}
			if ( '' === $args['family'] ) {
				$args['family'] = $args['slug'];
			}
			self::$products[ $args['slug'] ] = $args;
		}
		if ( ! self::$products ) {
			return;
		}
		add_action( 'admin_init', array( __CLASS__, 'note_first_seen' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_action( 'wp_ajax_elicus_notices', array( __CLASS__, 'ajax' ) );
	}

	private static function settings() {
		return wp_parse_args(
			apply_filters( 'elicus_notices_settings', array() ),
			array(
				'email_delay'  => 7,  // days
				'review_delay' => 21, // days
				'gap'          => 7,  // days between any two notices
				'snooze'       => 30, // days for "later"
				'max_later'    => 2,
				'max_reviews'  => 2,  // per site
			)
		);
	}

	private static function api_url() {
		return defined( 'ELICUS_SUBSCRIBE_API' ) ? (string) ELICUS_SUBSCRIBE_API : self::API;
	}

	/** Local testing only: ignore delays, snoozes and the gap (answers still count). */
	private static function debug() {
		return defined( 'ELICUS_NOTICES_DEBUG' ) && ELICUS_NOTICES_DEBUG;
	}

	/* =========================================================
	 * State (one option for the whole site, not autoloaded)
	 * ======================================================= */

	private static function state() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return wp_parse_args(
			$s,
			array(
				'seen'   => array(), // slug => first seen (unix)
				'last'   => 0,       // last answer to any notice
				'email'  => array(), // brand => [ s => status, n => next show, d => laters, rid, ek ]
				'review' => array( 'count' => 0, 'fam' => array() ), // fam: family => [ s, n, d ]
			)
		);
	}

	private static function save( array $s ) {
		update_option( self::OPTION, $s, false );
	}

	public static function note_first_seen() {
		$s       = self::state();
		$changed = false;
		foreach ( self::$products as $slug => $p ) {
			if ( empty( $s['seen'][ $slug ] ) ) {
				$s['seen'][ $slug ] = time();
				$changed            = true;
			}
		}
		if ( $changed ) {
			self::save( $s );
		}
	}

	private static function gap_ok( array $s ) {
		return self::debug() || time() >= (int) $s['last'] + DAY_IN_SECONDS * (int) self::settings()['gap'];
	}

	/* =========================================================
	 * What is due
	 * ======================================================= */

	/** Brands whose email box is due now. */
	private static function email_brands_due( array $s ) {
		$cfg    = self::settings();
		$now    = time();
		$brands = array();
		foreach ( self::$products as $slug => $p ) {
			if ( ! $p['email'] ) {
				continue;
			}
			$b  = $p['brand'];
			$st = isset( $s['email'][ $b ] ) ? $s['email'][ $b ] : array();
			$status = isset( $st['s'] ) ? $st['s'] : 'new';
			if ( in_array( $status, array( 'done', 'off' ), true ) ) {
				continue;
			}
			if ( ! self::debug() && ! empty( $st['n'] ) && $now < (int) $st['n'] ) {
				continue;
			}
			$seen = isset( $s['seen'][ $slug ] ) ? (int) $s['seen'][ $slug ] : $now;
			if ( self::debug() || $now >= $seen + DAY_IN_SECONDS * (int) $cfg['email_delay'] ) {
				$brands[ $b ] = true;
			}
		}
		return array_keys( $brands );
	}

	/** Review link for a product, or '' when it has none. */
	private static function review_url( array $p ) {
		if ( is_string( $p['review'] ) ) {
			return $p['review'];
		}
		if ( ! is_array( $p['review'] ) || '' === $p['file'] || ! function_exists( 'get_file_data' ) ) {
			return '';
		}
		$data = get_file_data( $p['file'], array( 'uri' => 'Update URI' ) );
		$host = strtolower( (string) wp_parse_url( (string) $data['uri'], PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		return isset( $p['review'][ $host ] ) ? (string) $p['review'][ $host ] : '';
	}

	private static function review_due( array $s, array $p ) {
		$cfg = self::settings();
		$now = time();
		if ( '' === self::review_url( $p ) ) {
			return false;
		}
		if ( (int) $s['review']['count'] >= (int) $cfg['max_reviews'] ) {
			return false;
		}
		$f = isset( $s['review']['fam'][ $p['family'] ] ) ? $s['review']['fam'][ $p['family'] ] : array();
		if ( isset( $f['s'] ) && in_array( $f['s'], array( 'done', 'off' ), true ) ) {
			return false;
		}
		if ( self::debug() ) {
			return true;
		}
		if ( ! empty( $f['n'] ) && $now < (int) $f['n'] ) {
			return false;
		}
		$seen = isset( $s['seen'][ $p['slug'] ] ) ? (int) $s['seen'][ $p['slug'] ] : $now;
		return $now >= $seen + DAY_IN_SECONDS * (int) $cfg['review_delay'];
	}

	/* =========================================================
	 * Output
	 * ======================================================= */

	private static function product_for_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return null;
		}
		foreach ( self::$products as $p ) {
			if ( in_array( $screen->id, (array) $p['screens'], true ) ) {
				return $p;
			}
		}
		return null;
	}

	public static function admin_notices() {
		$p = self::product_for_screen();
		if ( $p && 'inline' !== $p['placement'] ) {
			self::render( $p );
		}
	}

	public static function inline( $slug ) {
		if ( isset( self::$products[ $slug ] ) ) {
			self::render( self::$products[ $slug ] );
		}
	}

	private static function render( array $p ) {
		if ( self::$rendered || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = self::state();
		if ( ! self::gap_ok( $s ) ) {
			return;
		}
		$brands = self::email_brands_due( $s );
		if ( $brands ) {
			self::$rendered = true;
			self::render_email( $p, $brands );
		}
		if ( ( ! $brands || ! empty( $p['together'] ) ) && self::review_due( $s, $p ) ) {
			self::$rendered = true;
			self::render_review( $p );
		}
		if ( self::$rendered ) {
			self::assets(); // after every box, so the script sees them all
		}
	}

	private static function strings( array $p ) {
		return wp_parse_args(
			$p['strings'],
			array(
				'email_heading' => 'Get product news by email',
				'email_text'    => 'Tips, new features and offers for the products you use. We send a confirmation email first.',
				'brand_label'   => '%s product news',
				'consent'       => 'Yes, email me. I can unsubscribe at any time.',
				'privacy'       => 'Privacy policy',
				'email'         => 'Email address',
				'subscribe'     => 'Subscribe',
				'later'         => 'Not now',
				'never'         => 'No thanks',
				'review_heading' => 'Enjoying %s?',
				'review_text'   => 'If it is useful to you, a short review helps other people find it.',
				'review_go'     => 'Leave a review',
				'review_later'  => 'Maybe later',
				'review_done'   => 'I already did',
				'close'         => 'Dismiss this notice.',
			)
		);
	}

	private static function privacy_for_brand( $brand ) {
		foreach ( self::$products as $p ) {
			if ( $p['brand'] === $brand && '' !== $p['privacy_url'] ) {
				return $p['privacy_url'];
			}
		}
		return '';
	}

	private static function render_email( array $p, array $brands ) {
		$t    = self::strings( $p );
		$user = wp_get_current_user();
		?>
		<div class="notice elicus-notice" data-kind="email" data-product="<?php echo esc_attr( $p['slug'] ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>">
			<p class="elicus-notice__head"><strong><?php echo esc_html( $t['email_heading'] ); ?></strong> <?php echo esc_html( $t['email_text'] ); ?></p>
			<form class="elicus-notice__row">
				<?php foreach ( $brands as $b ) : ?>
					<input type="hidden" name="offered[]" value="<?php echo esc_attr( $b ); ?>" />
					<span class="elicus-notice__brand">
						<label><input type="checkbox" name="brands[]" value="<?php echo esc_attr( $b ); ?>" /> <?php echo esc_html( sprintf( $t['brand_label'], $b ) ); ?></label>
						<?php $privacy = self::privacy_for_brand( $b ); ?>
						<?php if ( $privacy ) : ?>
							<a href="<?php echo esc_url( $privacy ); ?>" target="_blank" rel="noopener">(<?php echo esc_html( $t['privacy'] ); ?>)</a>
						<?php endif; ?>
					</span>
				<?php endforeach; ?>
				<label><input type="checkbox" name="consent" value="1" required /> <?php echo esc_html( $t['consent'] ); ?></label>
				<label class="screen-reader-text" for="elicus-notice-email"><?php echo esc_html( $t['email'] ); ?></label>
				<input type="email" id="elicus-notice-email" name="email" required class="elicus-notice__email" value="<?php echo esc_attr( $user->user_email ); ?>" />
				<span class="elicus-notice__hp" aria-hidden="true"><input type="text" name="hp" tabindex="-1" autocomplete="off" value="" /></span>
				<span class="elicus-notice__actions">
					<button type="submit" class="button button-small elicus-notice__primary" data-op="email_subscribe"><?php echo esc_html( $t['subscribe'] ); ?></button>
					<button type="button" class="button-link" data-op="email_later"><?php echo esc_html( $t['later'] ); ?></button>
					<button type="button" class="button-link" data-op="email_never"><?php echo esc_html( $t['never'] ); ?></button>
				</span>
				<span class="elicus-notice__msg" role="status" aria-live="polite"></span>
			</form>
			<button type="button" class="notice-dismiss" data-op="email_later"><span class="screen-reader-text"><?php echo esc_html( $t['close'] ); ?></span></button>
		</div>
		<?php
	}

	private static function render_review( array $p ) {
		$t = self::strings( $p );
		?>
		<div class="notice elicus-notice" data-kind="review" data-product="<?php echo esc_attr( $p['slug'] ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>">
			<p class="elicus-notice__row">
				<span class="elicus-notice__head"><strong><?php echo esc_html( sprintf( $t['review_heading'], $p['name'] ) ); ?></strong> <?php echo esc_html( $t['review_text'] ); ?></span>
				<span class="elicus-notice__actions">
				<a class="button button-small elicus-notice__primary" href="<?php echo esc_url( self::review_url( $p ) ); ?>" target="_blank" rel="noopener" data-op="review_go"><?php echo esc_html( $t['review_go'] ); ?></a>
				<button type="button" class="button-link" data-op="review_later"><?php echo esc_html( $t['review_later'] ); ?></button>
				<button type="button" class="button-link" data-op="review_done"><?php echo esc_html( $t['review_done'] ); ?></button>
				</span>
			</p>
			<button type="button" class="notice-dismiss" data-op="review_later"><span class="screen-reader-text"><?php echo esc_html( $t['close'] ); ?></span></button>
		</div>
		<?php
	}

	private static function assets() {
		if ( self::$assets_printed ) {
			return;
		}
		self::$assets_printed = true;
		?>
		<style>
			.elicus-notice__hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
			.elicus-notice .elicus-notice__primary,.elicus-notice .elicus-notice__primary:hover,.elicus-notice .elicus-notice__primary:focus{background:#3DDA85;color:#fff;border:0}
			.elicus-notice .elicus-notice__primary:hover{opacity:.9}
			.elicus-notice{position:relative;padding:6px 38px 6px 12px}
			.elicus-notice p{margin:4px 0}
			.elicus-notice .elicus-notice__row{display:flex;flex-wrap:wrap;align-items:center;gap:6px 16px;margin:4px 0}
			.elicus-notice .elicus-notice__head{margin:0}
			.elicus-notice__row label{white-space:nowrap}
			.elicus-notice__brand a{margin-left:4px}
			.elicus-notice .elicus-notice__email{width:220px;min-height:26px;line-height:1.5;padding:0 8px}
			.elicus-notice__actions{display:inline-flex;align-items:center;gap:12px}
			.elicus-notice__msg:empty{display:none}
			.elicus-notice__msg{flex-basis:100%}
			.elicus-notice + .elicus-notice{margin-top:6px}
		</style>
		<script>
		(function () {
			Array.prototype.forEach.call(document.querySelectorAll('.elicus-notice'), function (box) {
			if (box.getAttribute('data-ready')) { return; }
			box.setAttribute('data-ready', '1');
			var busy = false;
			function send(op) {
				if (busy) { return; }
				busy = true;
				var form = box.querySelector('form');
				var data = form ? new FormData(form) : new FormData();
				data.append('action', 'elicus_notices');
				data.append('op', op);
				data.append('product', box.getAttribute('data-product'));
				data.append('_ajax_nonce', box.getAttribute('data-nonce'));
				var msg = box.querySelector('.elicus-notice__msg');
				var buttons = box.querySelectorAll('button');
				Array.prototype.forEach.call(buttons, function (b) { b.disabled = true; });
				fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: data })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						if (!res || typeof res !== 'object') { throw new Error('expired'); } // -1 / 0: nonce expired or not logged in
						var d = (res && res.data) || {};
						if (d.hide) {
							if (d.message) { box.innerHTML = '<p></p>'; box.firstChild.textContent = d.message; } else { box.remove(); }
						} else if (msg) { msg.textContent = d.message || ''; }
					})
					.catch(function () { if (msg) { msg.textContent = 'Something went wrong. Please reload the page and try again.'; } })
					.finally(function () { busy = false; Array.prototype.forEach.call(buttons, function (b) { b.disabled = false; }); });
			}
			var form = box.querySelector('form');
			if (form) { form.addEventListener('submit', function (e) { e.preventDefault(); send('email_subscribe'); }); }
			Array.prototype.forEach.call(box.querySelectorAll('[data-op]'), function (el) {
				var op = el.getAttribute('data-op');
				if (op === 'email_subscribe') { return; }
				el.addEventListener('click', function () { send(op); }); // the review link still opens in its new tab
			});
			});
		})();
		</script>
		<?php
	}

	/* =========================================================
	 * Answers
	 * ======================================================= */

	public static function ajax() {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		$slug = isset( $_POST['product'] ) ? sanitize_key( wp_unslash( $_POST['product'] ) ) : '';
		if ( ! isset( self::$products[ $slug ] ) ) {
			wp_send_json_error( array( 'message' => 'Unknown product.' ), 400 );
		}
		$p   = self::$products[ $slug ];
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$s   = self::state();
		$cfg = self::settings();
		$now = time();

		// Brands the form offered, limited to brands that are really due.
		$offered = isset( $_POST['offered'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['offered'] ) ) : array();
		$offered = array_values( array_intersect( $offered, self::email_brands_due( $s ) ) );

		switch ( $op ) {
			case 'email_never':
				foreach ( $offered as $b ) {
					$s['email'][ $b ]['s'] = 'off';
				}
				$s['last'] = $now;
				self::save( $s );
				wp_send_json_success( array( 'hide' => true ) );
				break;

			case 'email_later':
				foreach ( $offered as $b ) {
					$d                     = (int) ( isset( $s['email'][ $b ]['d'] ) ? $s['email'][ $b ]['d'] : 0 ) + 1;
					$s['email'][ $b ]['d'] = $d;
					$s['email'][ $b ]['s'] = $d >= (int) $cfg['max_later'] ? 'off' : 'snoozed';
					$s['email'][ $b ]['n'] = $now + DAY_IN_SECONDS * (int) $cfg['snooze'];
				}
				$s['last'] = $now;
				self::save( $s );
				wp_send_json_success( array( 'hide' => true ) );
				break;

			case 'email_subscribe':
				self::subscribe( $p, $s, $offered );
				break;

			case 'review_go':
			case 'review_done':
				$s['review']['fam'][ $p['family'] ]['s'] = 'done';
				$s['review']['count']                    = (int) $s['review']['count'] + 1;
				$s['last']                               = $now;
				self::save( $s );
				wp_send_json_success( array( 'hide' => true ) );
				break;

			case 'review_later':
				$f      = isset( $s['review']['fam'][ $p['family'] ] ) ? $s['review']['fam'][ $p['family'] ] : array();
				$f['d'] = (int) ( isset( $f['d'] ) ? $f['d'] : 0 ) + 1;
				if ( $f['d'] >= (int) $cfg['max_later'] ) {
					$f['s']               = 'off';
					$s['review']['count'] = (int) $s['review']['count'] + 1;
				} else {
					$f['s'] = 'snoozed';
					$f['n'] = $now + DAY_IN_SECONDS * (int) $cfg['snooze'];
				}
				$s['review']['fam'][ $p['family'] ] = $f;
				$s['last']                          = $now;
				self::save( $s );
				wp_send_json_success( array( 'hide' => true ) );
				break;
		}
		wp_send_json_error( array( 'message' => 'Unknown action.' ), 400 );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce and capability are checked in ajax() before this runs.
	private static function subscribe( array $p, array $s, array $offered ) {
		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$consent = isset( $_POST['consent'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['consent'] ) );
		$hp      = isset( $_POST['hp'] ) ? sanitize_text_field( wp_unslash( $_POST['hp'] ) ) : '';
		$ticked  = isset( $_POST['brands'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['brands'] ) ) : array();
		$ticked  = array_values( array_intersect( $ticked, $offered ) );

		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => 'Please enter a valid email address.' ) );
		}
		if ( ! $ticked ) {
			wp_send_json_error( array( 'message' => 'Please tick at least one product news box.' ) );
		}
		if ( ! $consent ) {
			wp_send_json_error( array( 'message' => 'Please tick the box to agree.' ) );
		}
		if ( get_transient( 'elicus_notices_lock' ) ) {
			wp_send_json_error( array( 'message' => 'Already sending. Please wait a moment.' ) );
		}
		set_transient( 'elicus_notices_lock', 1, 30 );

		$now      = time();
		$key      = hash_hmac( 'sha256', strtolower( $email ), wp_salt( 'auth' ) ); // never store the address itself
		$accepted = 0;
		$retry    = 0;
		$invalid  = '';

		foreach ( $ticked as $brand ) {
			// The product shown, if it is of this brand; else this brand's first product. Then the rest.
			$slugs = array();
			foreach ( self::$products as $q ) {
				if ( $q['brand'] === $brand && $q['email'] ) {
					$slugs[] = $q['slug'];
				}
			}
			if ( ! $slugs ) {
				continue;
			}
			$main = in_array( $p['slug'], $slugs, true ) ? $p['slug'] : $slugs[0];
			$also = array_values( array_diff( $slugs, array( $main ) ) );

			$st  = isset( $s['email'][ $brand ] ) ? $s['email'][ $brand ] : array();
			$rid = ( ! empty( $st['rid'] ) && isset( $st['ek'] ) && $st['ek'] === $key ) ? $st['rid'] : wp_generate_uuid4();
			$s['email'][ $brand ]['rid'] = $rid;
			$s['email'][ $brand ]['ek']  = $key;
			self::save( $s );

			$response = wp_remote_post(
				self::api_url(),
				array(
					'timeout'    => 10,
					'user-agent' => 'Elicus-Notices/1.0', // WordPress's default user agent carries the site URL.
					'headers'    => array( 'Content-Type' => 'application/json' ),
					'body'       => wp_json_encode(
						array(
							'email'      => $email,
							'product'    => $main,
							'also'       => $also,
							'consent'    => true,
							'request_id' => $rid,
							'hp'         => $hp,
						)
					),
				)
			);
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$body = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );
			$body = is_array( $body ) ? $body : array();

			if ( 202 === $code || 200 === $code ) {
				$s['email'][ $brand ]['s'] = 'done';
				++$accepted;
			} elseif ( 400 === $code ) {
				$invalid = isset( $body['error'] ) ? (string) $body['error'] : 'invalid_request';
			} elseif ( 404 === $code || 409 === $code ) {
				// Not accepted by the API yet: ask again in a month, quietly.
				$s['email'][ $brand ]['s'] = 'snoozed';
				$s['email'][ $brand ]['n'] = $now + 30 * DAY_IN_SECONDS;
			} else {
				$wait = HOUR_IN_SECONDS;
				if ( 429 === $code ) {
					$wait = max( $wait, (int) wp_remote_retrieve_header( $response, 'retry-after' ) );
				}
				$s['email'][ $brand ]['s'] = 'retry';
				$s['email'][ $brand ]['n'] = $now + $wait;
				++$retry;
			}
		}
		delete_transient( 'elicus_notices_lock' );

		if ( $invalid && ! $accepted ) {
			self::save( $s );
			$map = array(
				'invalid_email'    => 'Please enter a valid email address.',
				'consent_required' => 'Please tick the box to agree.',
			);
			wp_send_json_error( array( 'message' => isset( $map[ $invalid ] ) ? $map[ $invalid ] : 'Something is wrong with this request.' ) );
		}

		// Boxes shown but not ticked count as declined.
		foreach ( array_diff( $offered, $ticked ) as $b ) {
			$s['email'][ $b ]['s'] = 'off';
		}
		$s['last'] = $now;
		self::save( $s );

		if ( $accepted ) {
			$message = 'Thanks. Please check your inbox and confirm your email.';
			if ( $retry ) {
				$message .= ' One sign-up could not be sent just now; we will ask again later.';
			}
			wp_send_json_success( array( 'hide' => true, 'message' => $message ) );
		}
		if ( $retry ) {
			wp_send_json_success( array( 'hide' => true, 'message' => 'We could not sign you up just now. We will ask again later.' ) );
		}
		wp_send_json_success( array( 'hide' => true ) );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}
