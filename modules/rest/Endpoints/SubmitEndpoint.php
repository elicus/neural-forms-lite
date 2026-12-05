<?php
namespace NeuralForms\Rest\Endpoints;

use NeuralForms\Captcha\CaptchaManager;
use NeuralForms\Core\Capabilities;
use NeuralForms\Core\Config;
use NeuralForms\Core\Logger;
use NeuralForms\Forms\ConditionEngine;
use NeuralForms\Forms\FormRepository;
use NeuralForms\Forms\SchemaHelper;
use NeuralForms\Forms\ExtraFields;
use NeuralForms\Forms\SubmissionValidator;
use NeuralForms\Storage\EntryRepository;
use WP_REST_Request;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// 1.3.0 field types; loaded here too so standalone tests work without the autoloader.
require_once dirname( __DIR__, 2 ) . '/forms/ExtraFields.php';

/**
 * Public REST endpoint for form submissions.
 *
 * Route:  POST /wp-json/neural-forms/v1/forms/{id}/submit
 * Auth:   None - public endpoint, no capability required.
 *
 * Processing order
 *
 *  1. Load form from DB; 404 if not found.
 *  2. Verify form status is 'active'; 403 otherwise.
 *  3. Extract full body; honeypot check (before key-stripping).
 *  4. Rate-limit check via filter. Keyed per form + client IP; IP comes
 *     from REMOTE_ADDR unless it is a trusted proxy (see resolve_ip()).
 *  4b. CAPTCHA verification - if form has captcha_enabled, verify token
 *      before the body is stripped. Fails closed: missing token '->-> 400,
 *      bad token '->-> 400, misconfigured provider '->-> 400. Entry is never saved.
 *  5. Strip body to schema-known keys; spam check via filter.
 *  6. Validate with SubmissionValidator; return field-keyed 422 on failure.
 *  7. Sanitize each value by field type.
 *  8. Assemble server-side context (IP, UA, page URL, timestamps, schema hash).
 *  9. Persist entry via EntryRepository; 500 on DB failure.
 * 10. Fire post-save action hooks (created, notifications, AI queue).
 * 11. Return 201 { success: true, entry_id: ... }.
 *
 * Error codes
 *
 *  form_not_found          404  Form ID does not exist.
 *  form_not_active         403  Form is draft or archived.
 *  rate_limit_exceeded     429  Too many requests from this IP for this form.
 *  spam_detected           400  Submission flagged as spam (honeypot or filter).
 *  captcha_missing         400  CAPTCHA token absent (provider fully configured but no token sent).
 *  captcha_failed          400  Token rejected by provider; failure is logged.
 *  invalid_submission      422  Validation errors; data.fields has per-field details.
 *  entry_save_failed       500  DB write failed; raw error is logged, not exposed.
 */
class SubmitEndpoint {

	/**
	 * Transient name prefix for the per-IP rate-limit counter.
	 *
	 * Plugin-specific prefix per the WordPress.org plugin guidelines: any
	 * option/transient must be uniquely namespaced to avoid collisions with
	 * other plugins. Keep this in sync with any cleanup tooling that removes
	 * stale rate-limit transients.
	 */
	private const RATE_LIMIT_TRANSIENT_PREFIX = 'neural_forms_lite_rate_limit_';

	public function register_routes(): void {
		register_rest_route(
			\NeuralForms\Rest\RestAPI::NAMESPACE,
			'/forms/(?P<id>[\d]+)/submit',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'submit' ),
				// Public - no authentication required.
				// Abuse prevention happens via the rate-limit and spam-check hooks.
				'permission_callback' => '__return_true',
			)
		);
	}

	// Handler

	/**
	 * Handle a form submission.
	 *
	 * @param WP_REST_Request $request
	 * @return \WP_REST_Response|WP_Error
	 */
	public function submit( WP_REST_Request $request ) {
		$form_id = (int) $request['id'];

		// ' Step 1: Load form '
		$form = FormRepository::find( $form_id );

		if ( ! $form ) {
			return new WP_Error(
				'form_not_found',
				__( 'Form not found.', 'neural-forms-lite' ),
				array( 'status' => 404 )
			);
		}

		// ' Step 2: Active-status gate '
		// Draft and archived forms must not accept public submissions.
		// This also closes the gap in SubmissionValidator's permissive select
		// handling - by the time we reach validation, the form is confirmed active.
		if ( $form['status'] !== 'active' ) {
			return new WP_Error(
				'form_not_active',
				__( 'This form is not currently accepting submissions.', 'neural-forms-lite' ),
				array( 'status' => 403 )
			);
		}

		// ' Step 2b: Lite poll/quiz submission cap '
		//
		// Poll and quiz forms (including mixed quiz+poll) are capped
		// at 200 non-trash entries per form on Lite. Pro flips
		// `poll_quiz_unlimited_submissions` via Capabilities to lift
		// the cap entirely. Plain contact / multi-step / rating-only
		// forms are NEVER limited regardless of plan.
		//
		// Spam entries count toward the cap (they consume storage
		// and represent real submissions); trashed entries do not,
		// so a site owner can recover capacity by emptying trash.
		//
		// Runs BEFORE the rate-limit, validation, and CAPTCHA gates
		// so a form already at cap doesn't burn IP rate slots or
		// CAPTCHA verifications. Rejection cost is one indexed
		// COUNT(*) per attempt against a capped form.
		$limit_error = $this->check_poll_quiz_submission_limit( $form );
		if ( is_wp_error( $limit_error ) ) {
			return $limit_error;
		}

		// ' Step 3: Extract submitted values '
		// Read the full body once so we can check the honeypot before stripping.
		// Detects multipart/form-data (file upload path) vs JSON automatically.
		$raw_body = $this->get_submission_params( $request );

		// ' Step 3a: Honeypot check '
		// FormRenderer renders a hidden field named "neural_forms_website".
		// Legitimate users never fill it; bots that auto-fill all inputs do.
		// Must be read from $raw_body BEFORE key-stripping removes unknown keys.
		// Runs BEFORE the rate-limit gate so obvious bot traffic never
		// consumes rate slots shared by legitimate users on the same IP
		// (office NAT, carrier-grade NAT, VPN exit).
		$honeypot = trim( (string) ( $raw_body['neural_forms_website'] ?? '' ) );
		if ( $honeypot !== '' ) {
			return new WP_Error(
				'spam_detected',
				__( 'Your submission could not be processed. Please try again.', 'neural-forms-lite' ),
				array( 'status' => 400 )
			);
		}

		// ' Step 4: Rate-limit gate '
		// Built-in transient-based limiter: max 10 submissions per form per
		// IP per 10 minutes. CAPTCHA failures and validation errors below
		// still count - that is what stops token/field brute-forcing. The
		// filter lets extensions replace or tighten this logic.
		$ip = $this->resolve_ip();

		// Privacy mode (Settings > General & Privacy): the IP may be USED
		// in memory for this request (rate limit, CAPTCHA verification)
		// but must never be PERSISTED or logged. Checked once here and
		// applied at the CAPTCHA log and at Step 8 (entry context).
		$privacy_mode = (bool) Config::get( 'privacy_mode', false );

		$rate_limited = apply_filters(
			'neural_forms_rate_limit',
			self::default_rate_limit( $ip, $form_id ),
			$request,
			$ip,
			$form_id
		);

		if ( $rate_limited ) {
			return new WP_Error(
				'rate_limit_exceeded',
				__( 'Too many requests. Please wait before submitting again.', 'neural-forms-lite' ),
				array( 'status' => 429 )
			);
		}

		// ' Step 4b: CAPTCHA verification '
		// Must happen here - after honeypot but BEFORE array_intersect_key strips
		// the body to schema-only keys. captcha_token is not a schema field so it
		// would be silently discarded if we read it any later.
		//
		// Fail-closed rules:
		// * form captcha_enabled = false '->-> skip entirely (no overhead).
		// * form captcha_enabled = true, provider not configured '->-> 400.
		// * form captcha_enabled = true, token missing '->-> 400.
		// * form captcha_enabled = true, token fails verification '->-> 400 + log.
		//
		// Entry is never written when this block returns a WP_Error.
		$form_settings   = is_array( $form['settings'] ) ? $form['settings'] : array();
		$captcha_enabled = ! empty( $form_settings['captcha_enabled'] );

		// Only enforce CAPTCHA when the form has it enabled AND the global
		// provider is fully configured (both site key and secret key present).
		// If captcha_enabled is true but the global keys are not set, the
		// FormRenderer does not render a widget - so no token is possible and
		// the check must be skipped to avoid blocking every submission with 400.
		if ( $captcha_enabled && CaptchaManager::is_configured() ) {

			$captcha_token = sanitize_text_field( (string) ( $raw_body['captcha_token'] ?? '' ) );

			if ( $captcha_token === '' ) {
				return new WP_Error(
					'captcha_missing',
					__( 'Please complete the CAPTCHA.', 'neural-forms-lite' ),
					array( 'status' => 400 )
				);
			}

			$captcha_result = CaptchaManager::verify( $captcha_token, $ip );

			if ( is_wp_error( $captcha_result ) ) {
				Logger::file(
					'captcha',
					'warning',
					sprintf( 'CAPTCHA verification failed for form %d', $form_id ),
					array(
						'provider'   => (string) Config::get( 'captcha_provider' ),
						'error_code' => $captcha_result->get_error_code(),
						'error_data' => $captcha_result->get_error_data(),
						'form_id'    => $form_id,
						'ip'         => $privacy_mode ? '' : $ip,
					)
				);

				return new WP_Error(
					'captcha_failed',
					__( 'CAPTCHA verification failed. Please try again.', 'neural-forms-lite' ),
					array( 'status' => 400 )
				);
			}
		}
		// ' end CAPTCHA '

		// Step 4c: File field processing.
		// Must happen before array_intersect_key so uploaded files (from $_FILES)
		// are processed and their metadata injected into $raw_body under the
		// field ID key. Only runs when the request is multipart/form-data.
		//
		// SchemaHelper::flatten_fields walks rows + columns and yields only
		// the leaf fields. Rows and columns are layout containers - they
		// never appear in the submission pipeline.
		$schema_fields_pre = SchemaHelper::flatten_fields(
			is_array( $form['form_schema']['fields'] ?? null ) ? $form['form_schema']['fields'] : array()
		);
		// Public submission endpoint - auth is by design open (CAPTCHA + honeypot
		// + rate limit gate above), so no nonce is sent. $_FILES is read here
		// only to detect the multipart upload path; values pulled from it are
		// validated and sanitized inside process_file_fields().
		// When a multipart request exceeds post_max_size, PHP discards the
		// entire body: $_POST and $_FILES both arrive empty, and without this
		// guard the user would see "X is required" for every field instead
		// of the real cause. CONTENT_LENGTH is still set, so compare it to
		// the server cap and report a size error up front.
		$content_type   = (string) ( $request->get_header( 'Content-Type' ) ?? '' );
		$content_length = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_FILES ) && empty( $raw_body ) && $content_length > 0
			&& strpos( $content_type, 'multipart/form-data' ) !== false
			&& function_exists( 'wp_max_upload_size' ) && $content_length > (int) wp_max_upload_size() ) {
			return new WP_Error(
				'file_too_large',
				sprintf(
					/* translators: %s: server upload limit, e.g. "2 MB" */
					__( 'The upload is larger than this server allows (maximum %s). Please choose a smaller file.', 'neural-forms-lite' ),
					SchemaHelper::format_file_size_label( (int) wp_max_upload_size() )
				),
				array( 'status' => 413 )
			);
		}

		// A file field's value may only come from a real upload handled
		// below. Drop anything the request body claims for it (an
		// attachment_id / url / filename array), otherwise a visitor could
		// point a submission at any existing attachment.
		$raw_body = self::strip_client_file_values( $schema_fields_pre, $raw_body );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_FILES ) ) {
			$file_result = $this->process_file_fields( $schema_fields_pre, $raw_body );
			if ( is_wp_error( $file_result ) ) {
				return $file_result;
			}
			$raw_body = $file_result;

			// Nested file fields inside Repeater iterations. PHP's
			// $_FILES parser emits a parallel-array shape for
			// bracketed names (name="rid[idx][cid]"), so the flat
			// loop above can't see them. This second pass walks every
			// repeater + its file children and uploads each cell into
			// $raw_body[rid][idx][cid] so the downstream sanitiser
			// treats it like any other file value.
			$nested_file_result = $this->process_repeater_file_fields( $schema_fields_pre, $raw_body );
			if ( is_wp_error( $nested_file_result ) ) {
				return $nested_file_result;
			}
			$raw_body = $nested_file_result;
		}
		// ' end file processing '

		// Only accept keys that correspond to field IDs in the stored schema.
		// Unknown keys are silently dropped here so the validator and sanitizer
		// never see data that has no corresponding schema definition.
		$schema_fields = $schema_fields_pre;
		$schema_ids    = array_column( $schema_fields, 'id' );
		$raw_data      = array_intersect_key( $raw_body, array_flip( $schema_ids ) );

		// ' Step 5a: Conditional logic - strip hidden fields '
		// Re-evaluate server-side so hidden fields can never sneak through via
		// direct API calls that bypass the frontend JS.
		//
		// Fields whose condition evaluates to false are unset from $raw_data here,
		// before validation. This ensures:
		// * Hidden required fields never fail validation.
		// * Hidden field values are never stored.
		// * Hidden file fields (already uploaded in step 4c) are not validated
		// or saved. The file will remain in the media library as an orphan;
		// this is an accepted V1 limitation.
		//
		// Hidden fields are removed from BOTH $raw_data and the local
		// $schema_fields copy (same pattern as the capability strip in
		// Step 5b). Before 1.1.3 only $raw_data was stripped, so the
		// validator still saw the hidden field and failed its `required`
		// check — the visitor got an error attached to a field they
		// could not see and no entry was saved.
		//
		// resolve_hidden_field_ids() also hides a field whose CONTROLLER
		// is hidden, and evaluate_conditional() treats an absent /
		// unticked checkbox or radio controller as empty (an unticked box
		// is not posted on the multipart path and posted as 0 by the JS
		// serializer; neither should count as "visible").
		$_top_nodes  = is_array( $form['form_schema']['fields'] ?? null ) ? $form['form_schema']['fields'] : array();
		$_hidden_ids = $this->resolve_hidden_field_ids( $schema_fields, $raw_data, $_top_nodes );
		if ( $_hidden_ids ) {
			foreach ( $_hidden_ids as $_hid ) {
				unset( $raw_data[ $_hid ] );
			}
			$_hidden_lookup = array_flip( $_hidden_ids );
			$schema_fields  = array_values(
				array_filter(
					$schema_fields,
					static function ( $f ) use ( $_hidden_lookup ) {
						$f = (array) $f;
						return ! isset( $_hidden_lookup[ (string) ( $f['id'] ?? '' ) ] );
					}
				)
			);
		}
		// 1.2.0: the effective payload (hidden fields removed) is what
		// conditional confirmations are evaluated against.
		$_effective_data  = $raw_data;
		$_effective_types = array();
		foreach ( $schema_fields as $_sf ) {
			$_sf = (array) $_sf;
			if ( ! empty( $_sf['id'] ) ) {
				$_effective_types[ (string) $_sf['id'] ] = (string) ( $_sf['type'] ?? 'text' );
			}
		}

		// ' Step 5b: Capability-locked field strip '
		// Capability-gated field types (currently: matrix) are skipped by
		// the renderer when locked, so the public form does not emit
		// inputs for them. A tampered client could still POST data under
		// the field id — strip it here so it never reaches validation or
		// storage. Required-on-a-locked-field never fatals: the field is
		// removed from BOTH $raw_data and the local $schema_fields copy
		// used by the rest of this method, so the validator never sees
		// the locked field and never produces a required error for it.
		// 1.2.0 part B: a Calculated value is never accepted from the client;
		// with the calculations capability locked, Product fields are not
		// rendered and must not be accepted either (same as Matrix below).
		$_strip_types = array( 'calculated', 'html' ); // html = 1.3.0 Content block, display-only
		if ( ! Capabilities::can( Capabilities::CALCULATIONS ) ) {
			$_strip_types[] = 'product';
		}
		foreach ( $schema_fields as $_pf ) {
			$_pf = (array) $_pf;
			if ( in_array( (string) ( $_pf['type'] ?? '' ), $_strip_types, true ) && ! empty( $_pf['id'] ) ) {
				unset( $raw_data[ (string) $_pf['id'] ] );
			}
		}
		$schema_fields = array_values(
			array_filter(
				$schema_fields,
				static function ( $f ) use ( $_strip_types ) {
					$f = (array) $f;
					return ! in_array( (string) ( $f['type'] ?? '' ), $_strip_types, true );
				}
			)
		);

		if ( ! Capabilities::can( Capabilities::FIELD_MATRIX ) ) {
			$matrix_ids = array();
			foreach ( $schema_fields as $_cap_field ) {
				$_cap_field = (array) $_cap_field;
				if ( ( $_cap_field['type'] ?? '' ) === 'matrix' && ! empty( $_cap_field['id'] ) ) {
					$matrix_ids[] = (string) $_cap_field['id'];
				}
			}
			foreach ( $matrix_ids as $_mid ) {
				unset( $raw_data[ $_mid ] );
			}
			$schema_fields = array_values(
				array_filter(
					$schema_fields,
					static function ( $f ) {
						$f = (array) $f;
						return ( $f['type'] ?? '' ) !== 'matrix';
					}
				)
			);
		}

		// ' Step 5: Spam-check gate '
		// Fires after body is available so filters can inspect field values.
		// Return truthy to block with 400. Response is intentionally vague -
		// leaking which heuristic triggered would help spammers bypass it.
		// Password values never leave this request except through
		// `neural_forms_password_submitted`, so the filter gets a copy without them.
		$_spam_view = $raw_data;
		foreach ( SchemaHelper::flatten_fields( $schema_fields ) as $_f ) {
			$_f = (array) $_f;
			if ( ( $_f['type'] ?? '' ) === 'password' && isset( $_f['id'] ) ) {
				unset( $_spam_view[ (string) $_f['id'] ] );
			}
		}
		$is_spam = apply_filters( 'neural_forms_spam_check', false, $_spam_view, $form );
		unset( $_spam_view );

		if ( $is_spam ) {
			return new WP_Error(
				'spam_detected',
				__( 'Your submission could not be processed. Please try again.', 'neural-forms-lite' ),
				array( 'status' => 400 )
			);
		}

		// ' Step 6: Validate '
		// SubmissionValidator returns true on success or a WP_Error whose
		// data['fields'] contains per-field [ 'code' => ..., 'message' => ... ].
		$validation = SubmissionValidator::validate( $schema_fields, $raw_data );

		if ( is_wp_error( $validation ) ) {
			// Pass the full WP_Error through - it already carries status 422
			// and the structured data.fields array. Do not rewrap.
			return $validation;
		}

		// ' Step 7: Sanitize '
		// Sanitization happens here, not in the validator.
		// The validator confirmed the values are structurally acceptable;
		// sanitization removes any remaining unsafe content before storage.
		// Null values are skipped - they represent optional absent fields and
		// should not appear in the stored entry data blob.
		// 1.3.0 Password fields: checked above, never stored. Kept in memory
		// only until the entry exists, for `neural_forms_password_submitted`.
		$_passwords = array();
		foreach ( SchemaHelper::flatten_fields( $schema_fields ) as $_pwf ) {
			$_pwf = (array) $_pwf;
			$_pid = (string) ( $_pwf['id'] ?? '' );
			if ( ( $_pwf['type'] ?? '' ) === 'password' && $_pid !== '' && is_array( $raw_data[ $_pid ] ?? null ) ) {
				$_pw = (string) ( $raw_data[ $_pid ]['password'] ?? '' );
				if ( $_pw !== '' ) {
					$_passwords[ $_pid ] = $_pw;
				}
			}
		}

		$sanitized_data = $this->sanitize_fields( $schema_fields, $raw_data );

		// 1.3.0 user registration: a taken email / username is a field
		// error BEFORE anything is saved (no half-done submissions).
		$_reg_check = \NeuralForms\Submissions\UserRegistration::precheck( $form, $sanitized_data );
		if ( is_wp_error( $_reg_check ) ) {
			return $_reg_check;
		}

		// 1.2.0 part B: authoritative totals. Computed from the SAVED form and
		// the sanitised (post-visibility) data — posted prices/totals are
		// never read. Stored on the entry as the pricing snapshot.
		$_pricing = null;
		if ( Capabilities::can( Capabilities::CALCULATIONS ) && \NeuralForms\Pricing\PriceEngine::form_has_pricing( $form ) ) {
			// 1.3.0 coupon codes: the typed code is checked again here (the
			// browser's check is only a preview). A bad code is a field error
			// on nf_coupon, so nothing is saved and the visitor can fix it.
			$_coupon      = null;
			$_coupon_code = \NeuralForms\Pricing\Coupons::clean_code( $request->get_param( 'nf_coupon' ) );
			if ( $_coupon_code !== '' ) {
				$_coupon = \NeuralForms\Pricing\Coupons::check( $form, $_coupon_code );
				if ( is_wp_error( $_coupon ) ) {
					return self::coupon_error( $_coupon->get_error_code(), $_coupon->get_error_message() );
				}
			}
			$_pricing = \NeuralForms\Pricing\PriceEngine::evaluate( $form, $sanitized_data, $_hidden_ids, $_coupon );
			if ( ! empty( $_pricing['coupon_error'] ) ) {
				return self::coupon_error(
					'coupon_min',
					sprintf(
						/* translators: %s: minimum order amount */
						__( 'Spend at least %s to use this code.', 'neural-forms-lite' ),
						\NeuralForms\Pricing\Money::format( (int) $_pricing['coupon_error']['min'], $_pricing['currency'] )
					)
				);
			}
		}

		// ' Step 8: Assemble server-side context '
		// These values are server-derived, never client-trusted.
		// form_version is an MD5 of the schema at the moment of submission -
		// useful later to detect entries captured against an older schema shape.
		//
		// Privacy mode: IP and user agent are blanked BEFORE persistence.
		// Before 1.1.3 nothing read privacy_mode at submit time, so the
		// toggle had no effect — see changelog.
		$context = array(
			'ip'           => $privacy_mode ? '' : $ip,
			'user_agent'   => $privacy_mode ? '' : sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
			'page_url'     => esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ) ),
			'submitted_at' => current_time( 'mysql', true ),   // UTC
			'form_version' => md5( (string) wp_json_encode( $form['form_schema'] ) ),
		);
		if ( $_pricing ) {
			$context['pricing'] = $_pricing;
		}

		// ' Step 8b: Akismet content check (1.3.0, per form) '
		// Never blocks: spam is SAVED with status "spam" so a false positive
		// can be recovered, and the visitor sees the normal confirmation.
		// Forms that take a payment skip it — the gateway is its own spam
		// barrier and a paying customer must never land in Spam unseen.
		// Akismet errors (unreachable, bad key) let the entry through.
		$_akismet = null;
		if ( ( ! $_pricing || (int) ( $_pricing['due_now'] ?? 0 ) <= 0 ) && \NeuralForms\Spam\Akismet::enabled_for( $form ) ) {
			$_akismet_request = \NeuralForms\Spam\Akismet::build_request( $schema_fields, $sanitized_data, \NeuralForms\Spam\Akismet::environment( $ip, $context['page_url'] ) );
			$_akismet_verdict = \NeuralForms\Spam\Akismet::check( $_akismet_request );
			if ( $_akismet_verdict !== \NeuralForms\Spam\Akismet::ERROR ) {
				$_akismet = array( 'request' => $_akismet_request, 'verdict' => $_akismet_verdict );
				if ( $_akismet_verdict === \NeuralForms\Spam\Akismet::SPAM ) {
					$context['status'] = 'spam';
				}
			}
		}
		$_is_akismet_spam = $_akismet && $_akismet['verdict'] === \NeuralForms\Spam\Akismet::SPAM;

		// ' Step 9: Persist '
		// EntryRepository::create() already logs the raw DB error internally.
		// We must not forward that message to the public response.
		$entry_id = EntryRepository::create( $form_id, $sanitized_data, $context );

		if ( is_wp_error( $entry_id ) ) {
			return new WP_Error(
				'entry_save_failed',
				__( 'Could not save your submission. Please try again.', 'neural-forms-lite' ),
				array( 'status' => 500 )
			);
		}

		// ' Step 10: Post-save hooks '
		// These hooks fire in a defined order after the entry is committed.
		// None of them can abort the response - the entry is already saved.
		//
		// IMPORTANT - hook implementations must be non-blocking:
		// * Do not deliver emails synchronously inside the hook.
		// * Do not call external AI APIs inline - enqueue a job instead.
		// Blocking here delays the HTTP response for every submission.
		//
		// IMPORTANT - hook failures are currently silent (fire-and-forget).
		// When notification and AI listeners are implemented, they must write
		// failures to neural_forms_logs or update queue row status so that:
		// * Failed email deliveries are visible in the admin entries view.
		// * Stuck AI jobs can be retried without re-processing the entry.
		// * Debugging does not require tailing server error logs.
		// The neural_forms_logs and neural_forms_queue tables already exist for this purpose.

		// Akismet: keep the request on the entry timeline so an inbox
		// Spam / Not spam click can be reported back. Privacy mode keeps the
		// visitor's IP and browser out of storage here too.
		if ( $_akismet ) {
			$_stored_request = $_akismet['request'];
			if ( $privacy_mode ) {
				unset( $_stored_request['user_ip'], $_stored_request['user_agent'] );
			}
			\NeuralForms\Spam\Akismet::remember( (int) $entry_id, $_stored_request, $_akismet['verdict'] );
		}

		// Akismet spam: stored for review only. No emails, AI, workflows or
		// integrations run for it; restoring it from Spam does not replay them.
		if ( $_is_akismet_spam ) {
			/**
			 * Fires when a new submission was saved straight into Spam.
			 *
			 * @param int    $entry_id
			 * @param int    $form_id
			 * @param string $source   'akismet'
			 */
			do_action( 'neural_forms_entry_spam_detected', $entry_id, $form_id, 'akismet' );
		}

		// Canonical "submission happened" event.
		// Listeners: CRM sync, webhook triggers, custom logging.
		if ( ! $_is_akismet_spam ) {
			do_action( 'neural_forms_entry_created', $entry_id, $form_id, $sanitized_data );
		}

		// 1.3.0 front-end submissions (Pro): register the visitor, then create
		// the post (authored by the new account when both are on). Never for spam.
		$_new_user_id = 0;
		if ( ! $_is_akismet_spam ) {
			$_new_user_id = \NeuralForms\Submissions\UserRegistration::register( (int) $entry_id, $form, $sanitized_data, $_passwords );
			\NeuralForms\Submissions\PostSubmission::create( (int) $entry_id, $form, $sanitized_data, $_new_user_id > 0 ? $_new_user_id : get_current_user_id() );
		}

		// 1.3.0 Password fields are never stored. Developers who need the
		// value (e.g. to create a user account) get it once, here.
		if ( ! $_is_akismet_spam ) {
			foreach ( $_passwords as $_pid => $_pw ) {
				/**
				 * Fires once per filled Password field after the entry is saved.
				 * The password is not stored anywhere by Neural Forms.
				 *
				 * @param string $password Plain text, as typed.
				 * @param string $field_id
				 * @param int    $entry_id
				 * @param int    $form_id
				 */
				do_action( 'neural_forms_password_submitted', $_pw, $_pid, $entry_id, $form_id );
			}
		}
		unset( $_passwords, $_pw );

		// Notification layer (email, Slack, etc.).
		// Receives $form so listeners can read form name and notification settings.
		// Failures must be caught inside the listener and written to neural_forms_logs.
		//
		// Deferral: when AI spam detection and email_skip_spam_notifications are
		// both active, skip this hook now and let AIQueueProcessor fire it
		// after analysis - suppressing it for spam entries. Auto-process is
		// not required because QueueListener now queues on spam_enabled alone,
		// so the queue still runs and drives the deferred notification.
		$defer_notifications = \NeuralForms\Core\Config::get( 'ai_enabled' )
			&& \NeuralForms\Core\Config::get( 'ai_spam_enabled' )
			&& \NeuralForms\Core\Config::get( 'email_skip_spam_notifications' );

		if ( ! $defer_notifications && ! $_is_akismet_spam ) {
			do_action( 'neural_forms_send_notifications', $entry_id, $form_id, $form );
		}

		// AI processing queue.
		// Intentionally last - depends on the entry existing (neural_forms_entry_created)
		// and notification config being available (neural_forms_send_notifications).
		// Listener must insert a row into neural_forms_queue, not call the AI API inline.
		if ( ! $_is_akismet_spam ) {
			do_action( 'neural_forms_queue_ai_processing', $entry_id, $form_id );
		}

		// ' Step 11: Success response '
		$body = array(
			'success'  => true,
			'entry_id' => $entry_id,
		);

		$_account_pending = $_new_user_id > 0 ? \NeuralForms\Submissions\AccountActivation::pending( $_new_user_id ) : null;
		if ( $_new_user_id > 0 ) {
			$body['account'] = array( 'created' => true, 'logged_in' => get_current_user_id() === $_new_user_id, 'pending' => $_account_pending ? $_account_pending['mode'] : false );
		}

		// 1.2.0 part B: totals for the confirmation (never trusted back).
		if ( $_pricing ) {
			$body['pricing'] = array(
				'currency'  => $_pricing['currency'],
				'total'     => $_pricing['total'],
				'due_now'   => $_pricing['due_now'],
				'remaining' => $_pricing['remaining'],
				'formatted' => array(
					'total'     => \NeuralForms\Pricing\Money::format( (int) $_pricing['total'], $_pricing['currency'] ),
					'due_now'   => \NeuralForms\Pricing\Money::format( (int) $_pricing['due_now'], $_pricing['currency'] ),
					'remaining' => \NeuralForms\Pricing\Money::format( (int) $_pricing['remaining'], $_pricing['currency'] ),
				),
			);
		}

		// 1.2.0: conditional confirmation / redirect chosen server-side.
		$outcome = $this->resolve_success_outcome( $form, $_effective_data, $_effective_types );
		if ( $outcome ) {
			$body['outcome'] = $outcome;
		}

		// 1.2.0 part B: hosted checkout. The entry is already stored (above);
		// a gateway failure never fails the submission — the inbox shows the
		// attempt as failed and the visitor sees the normal confirmation.
		if ( $_pricing && (int) ( $_pricing['due_now'] ?? 0 ) > 0 && \NeuralForms\Payments\PaymentService::enabled_for( $form ) ) {
			$_entry_row = \NeuralForms\Storage\EntryRepository::get( (int) $entry_id );
			$_chosen    = $request->get_param( 'nf_payment_provider' );
			$_checkout  = $_entry_row ? \NeuralForms\Payments\PaymentService::start_checkout( $_entry_row, $form, array( 'provider' => is_string( $_chosen ) ? sanitize_key( $_chosen ) : '' ) ) : null;
			if ( is_array( $_checkout ) && ! empty( $_checkout['url'] ) ) {
				$body['outcome'] = array( 'mode' => 'redirect', 'url' => (string) $_checkout['url'] );
				$body['payment'] = array( 'id' => (int) $_checkout['payment']['id'], 'provider' => (string) $_checkout['payment']['provider'], 'status' => (string) $_checkout['payment']['status'] );
			} elseif ( is_wp_error( $_checkout ) ) {
				$body['payment_error'] = __( 'The payment step could not be started. Your submission was saved and we will contact you.', 'neural-forms-lite' );
			}
		}

		// 1.3.0: a held account tells the visitor what happens next (unless
		// a redirect, e.g. a payment checkout, already takes them elsewhere).
		if ( $_account_pending && ( ( $body['outcome']['mode'] ?? '' ) !== 'redirect' ) ) {
			$_reg_settings = $form['settings']['register_user'] ?? array();
			$_pending_text = (string) ( $_reg_settings['pending_message'] ?? '' );
			if ( $_pending_text === '' ) {
				$_pending_text = $_account_pending['mode'] === 'admin'
					? __( 'Thanks! Your account will be active as soon as it has been approved. We will email you.', 'neural-forms-lite' )
					: __( 'Thanks! Please check your email and click the link to activate your account.', 'neural-forms-lite' );
			}
			$body['outcome'] = array( 'mode' => 'message', 'message' => esc_html( $_pending_text ), 'url' => '' );
		}

		// Poll Phase 3: piggyback poll results on the submit response so
		// after_vote / always polls can refresh visually without a second
		// round-trip. visibility="never" polls are intentionally omitted.
		// $sanitized_data is the just-saved row's values (entry already
		// inserted, so the totals reflect THIS submission too).
		$polls_payload = $this->build_poll_results_payload( $form_id, $form['form_schema'] ?? array() );
		if ( ! empty( $polls_payload ) ) {
			$body['polls'] = $polls_payload;
		}

		// Quiz Phase 1: piggyback quiz score on the submit response.
		// Computed purely from the schema + the row we just sanitised
		// — no extra DB round-trip. Privacy: when a question's
		// show_correct_answer === 'never', correct_value/correct_label/
		// explanation are stripped before the response leaves the
		// server (the user still sees their pass/fail verdict).
		$quiz_payload = $this->build_quiz_result_payload( $form['form_schema'] ?? array(), $sanitized_data );
		if ( null !== $quiz_payload ) {
			$body['quiz'] = $quiz_payload;
		}

		$response = rest_ensure_response( $body );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Build the poll-results payload attached to a successful submit.
	 *
	 * Walks every poll field on the form (root, row.column, step,
	 * step->row->column — flatten_fields handles all of those) and
	 * aggregates votes from EntryRepository. visibility="never" polls
	 * are skipped — those exist purely as admin-side data.
	 *
	 * Return shape (or [] when no eligible polls exist):
	 *
	 *   [ field_id => [
	 *       'total_votes'        => int,
	 *       'options'            => [ { label, value, votes, percentage }, ... ],
	 *       'chart_type'         => 'bar' | 'percentage',
	 *       'results_visibility' => 'after_vote' | 'always',
	 *   ] ]
	 *
	 * Enforce the Lite poll/quiz submission cap.
	 *
	 * Returns a WP_Error (403) when the cap is reached, true when the
	 * submission is allowed to proceed. Detection delegates to
	 * FormTypeDetector — same source of truth used by the Smart
	 * Folders backend, so "what counts as a poll/quiz form" is
	 * defined in exactly one place.
	 *
	 * The cap is hard-coded (200) but exposed via the
	 * `neural_forms_poll_quiz_submission_limit` filter so site owners
	 * can tighten it without forking the plugin. Returning 0 from
	 * the filter disables the cap entirely.
	 *
	 * ─── Security model ───────────────────────────────────────────
	 *
	 * This is a LOCAL PRODUCT LIMIT, not a security boundary. Since
	 * WordPress is self-hosted, site owners with code or database
	 * access can modify local behavior — flip a filter, swap a class,
	 * delete the table row, etc. The 200 cap exists to keep Lite's
	 * storage footprint predictable and to give Pro a clear value
	 * proposition; it is intentionally not designed to resist a
	 * determined operator on their own server.
	 *
	 * What this enforces well:
	 *   * The default Lite UX: paid users keep collecting responses,
	 *     unpaid users hit a clear upgrade prompt.
	 *   * Honest operators: the cap is server-side (not frontend JS),
	 *     applied before EntryRepository::create(), and survives
	 *     CSRF/replay/headless-client submissions.
	 *
	 * What this is NOT:
	 *   * A monetization-enforcement boundary. Cloud / AI credit
	 *     limits — anything that costs us provider tokens — MUST be
	 *     enforced on api.neuralforms.ai. Never trust a WordPress
	 *     plugin-side check alone for billable features. The cloud
	 *     re-validates plan, credits, feature availability, and rate
	 *     limits on every AI request; that is the source of truth.
	 *
	 * Why no cloud round-trip per submission:
	 *   * Forms must accept submissions even when api.neuralforms.ai
	 *     is unreachable (network partition, cloud incident, free
	 *     plan with no key). Calling the cloud here would couple
	 *     core form intake to an external service and degrade
	 *     reliability for every customer. Form storage is a
	 *     self-contained Lite responsibility; the cloud is involved
	 *     only when paid AI features run.
	 *
	 * Why no frontend-only check:
	 *   * The browser cannot be trusted to enforce caps — anyone can
	 *     curl /submit directly, disable JS, or replay the request.
	 *     The server is the only place a limit can actually take
	 *     effect.
	 *
	 * @param array $form  Full form row (id, status, form_schema).
	 * @return true|\WP_Error
	 */
	private function check_poll_quiz_submission_limit( array $form ) {
		$type          = \NeuralForms\Forms\FormTypeDetector::detect( $form['form_schema'] ?? null );
		$limited_types = array(
			\NeuralForms\Forms\FormTypeDetector::TYPE_POLL,
			\NeuralForms\Forms\FormTypeDetector::TYPE_QUIZ,
			\NeuralForms\Forms\FormTypeDetector::TYPE_MIXED,
		);
		if ( ! in_array( $type, $limited_types, true ) ) {
			return true;
		}

		// Pro lifts the cap entirely.
		if ( \NeuralForms\Core\Capabilities::can( \NeuralForms\Core\Capabilities::POLL_QUIZ_UNLIMITED_SUBMISSIONS ) ) {
			return true;
		}

		$limit = (int) apply_filters( 'neural_forms_poll_quiz_submission_limit', 200 );
		if ( $limit <= 0 ) {
			return true; // Filter disabled the cap.
		}

		$form_id = (int) ( $form['id'] ?? 0 );
		$count   = \NeuralForms\Storage\EntryRepository::count_non_trash_entries_for_form( $form_id );
		if ( $count < $limit ) {
			return true;
		}

		return new WP_Error(
			'poll_quiz_submission_limit_reached',
			sprintf(
				/* translators: %s: localised submission cap (e.g. "200"). */
				__(
					'This poll or quiz has reached the %s submission limit available in Lite. Upgrade to Pro to continue collecting responses.',
					'neural-forms-lite'
				),
				number_format_i18n( $limit )
			),
			array(
				'status'      => 403,
				'limit'       => $limit,
				'count'       => $count,
				'upgrade_url' => 'https://neuralforms.ai/pricing/',
			)
		);
	}

	/**
	 * @param int   $form_id
	 * @param array $form_schema  Decoded form_schema (already loaded by submit()).
	 * @return array              Map keyed by poll field id, or empty array.
	 */
	private function build_poll_results_payload( int $form_id, $form_schema ): array {
		if ( ! is_array( $form_schema ) ) {
			return array();
		}
		$fields = is_array( $form_schema['fields'] ?? null ) ? $form_schema['fields'] : array();
		if ( empty( $fields ) ) {
			return array();
		}

		$out = array();
		foreach ( SchemaHelper::flatten_fields( $fields ) as $field ) {
			if ( ( $field['type'] ?? '' ) !== 'poll' ) {
				continue;
			}

			$field_id = (string) ( $field['id'] ?? '' );
			if ( $field_id === '' ) {
				continue;
			}

			$settings   = SchemaHelper::normalize_poll_settings( $field['settings'] ?? null );
			$visibility = $settings['results_visibility'];
			if ( $visibility === 'never' ) {
				continue;
			}

			$agg    = EntryRepository::aggregate_poll_votes( $form_id, $field_id );
			$total  = (int) ( $agg['total'] ?? 0 );
			$counts = is_array( $agg['counts'] ?? null ) ? $agg['counts'] : array();

			$schema_options = is_array( $field['options'] ?? null ) ? $field['options'] : array();
			$known          = array();
			$response_opts  = array();

			foreach ( $schema_options as $opt ) {
				$opt   = (array) $opt;
				$label = (string) ( $opt['label'] ?? '' );
				$raw   = (string) ( $opt['value'] ?? '' );
				$value = $raw !== '' ? $raw : $label;
				if ( $value === '' ) {
					continue;
				}

				$known[] = $value;
				$votes   = (int) ( $counts[ $value ] ?? 0 );
				$pct     = $total > 0 ? round( ( $votes / $total ) * 100, 2 ) : 0.0;

				$response_opts[] = array(
					'label'      => $label !== '' ? $label : $value,
					'value'      => $value,
					'votes'      => $votes,
					'percentage' => $pct,
				);
			}

			// Synthetic Other bucket: only emit when > 0.
			$other = 0;
			foreach ( $counts as $value => $votes ) {
				if ( ! in_array( (string) $value, $known, true ) ) {
					$other += (int) $votes;
				}
			}
			if ( $other > 0 ) {
				$response_opts[] = array(
					'label'      => __( 'Other', 'neural-forms-lite' ),
					'value'      => '__other__',
					'votes'      => $other,
					'percentage' => $total > 0 ? round( ( $other / $total ) * 100, 2 ) : 0.0,
				);
			}

			$out[ $field_id ] = array(
				'total_votes'        => $total,
				'options'            => $response_opts,
				'chart_type'         => $settings['chart_type'],
				'results_visibility' => $visibility,
			);
		}

		return $out;
	}

	/**
	 * Build the quiz-result payload attached to a successful submit.
	 *
	 * Returns null when the form contains no quiz_question fields so
	 * the response simply omits the `quiz` key (backwards-compatible).
	 *
	 * Score is computed by matching $sanitized_data values against
	 * each quiz_question's options[*].is_correct === true. Each
	 * question contributes points_awarded = (selected is correct)
	 * ? settings.points : 0. percentage is 2dp; max_score === 0
	 * yields percentage = 0 (no /0).
	 *
	 * Privacy: per-question correct_value, correct_label, explanation
	 * are emitted ONLY when settings.show_correct_answer ===
	 * 'after_submit'. With 'never' the question entry still carries
	 * the user-facing verdict (correct: bool, points_awarded) so the
	 * aggregate score stays meaningful, but no cheating-relevant
	 * details leak.
	 *
	 * @param array $form_schema
	 * @param array $sanitized_data field_id => value (from sanitize_fields())
	 * @return array|null
	 */
	private function build_quiz_result_payload( $form_schema, array $sanitized_data ): ?array {
		if ( ! is_array( $form_schema ) ) {
			return null;
		}
		$fields = is_array( $form_schema['fields'] ?? null ) ? $form_schema['fields'] : array();
		if ( empty( $fields ) ) {
			return null;
		}

		$questions = array();
		$score     = 0;
		$max_score = 0;

		foreach ( SchemaHelper::flatten_fields( $fields ) as $field ) {
			if ( ( $field['type'] ?? '' ) !== 'quiz_question' ) {
				continue;
			}

			$field_id = (string) ( $field['id'] ?? '' );
			if ( $field_id === '' ) {
				continue;
			}

			$settings     = SchemaHelper::normalize_quiz_settings( $field['settings'] ?? null );
			$default_pts  = (int) $settings['points'];
			$show_correct = $settings['show_correct_answer'] === 'after_submit';

			$options = is_array( $field['options'] ?? null ) ? $field['options'] : array();

			// Detect whether this question uses weighted scoring (any
			// option with numeric `points` >= 0). When weighted, the
			// max possible is the highest option.points value, and
			// the awarded score is the selected option's points.
			// When NOT weighted, fall back to Phase 1 semantics:
			// correct -> default_pts, anything else -> 0.
			$has_weighted = false;
			$option_max   = 0;
			foreach ( $options as $opt ) {
				$opt = (array) $opt;
				if ( array_key_exists( 'points', $opt ) && is_numeric( $opt['points'] ) ) {
					$pts = (int) round( (float) $opt['points'] );
					if ( $pts < 0 ) {
						$pts = 0;
					}
					$has_weighted = true;
					if ( $pts > $option_max ) {
						$option_max = $pts;
					}
				}
			}
			$points_max = $has_weighted ? $option_max : $default_pts;
			$max_score += $points_max;

			// Locate correct option (the validator guarantees exactly
			// one at save time; defensive check here so a hand-edited
			// schema doesn't fatal the response).
			$correct_value = '';
			$correct_label = '';
			foreach ( $options as $opt ) {
				$opt = (array) $opt;
				if ( empty( $opt['is_correct'] ) ) {
					continue;
				}
				$opt_label     = (string) ( $opt['label'] ?? '' );
				$opt_raw       = (string) ( $opt['value'] ?? '' );
				$correct_value = $opt_raw !== '' ? $opt_raw : $opt_label;
				$correct_label = $opt_label !== '' ? $opt_label : $correct_value;
				break;
			}

			// Selected value (may be missing for optional/unanswered).
			$selected_raw   = $sanitized_data[ $field_id ] ?? null;
			$selected_value = ( null === $selected_raw || $selected_raw === '' ) ? null : (string) $selected_raw;

			// Selected label: look up the option whose effective
			// value matches the submission.
			$selected_label  = null;
			$selected_points = null; // for weighted scoring
			if ( null !== $selected_value ) {
				foreach ( $options as $opt ) {
					$opt       = (array) $opt;
					$opt_label = (string) ( $opt['label'] ?? '' );
					$opt_raw   = (string) ( $opt['value'] ?? '' );
					$effective = $opt_raw !== '' ? $opt_raw : $opt_label;
					if ( $effective === $selected_value ) {
						$selected_label = $opt_label !== '' ? $opt_label : $effective;
						if ( array_key_exists( 'points', $opt ) && is_numeric( $opt['points'] ) ) {
							$pts             = (int) round( (float) $opt['points'] );
							$selected_points = $pts < 0 ? 0 : $pts;
						}
						break;
					}
				}
			}

			$is_correct = ( null !== $selected_value && $correct_value !== '' && $selected_value === $correct_value );

			if ( $has_weighted ) {
				// Weighted: award the selected option's points (default 0
				// if the chosen option had no `points` key — partial
				// credit only counts where the schema declared it).
				$points_awarded = null !== $selected_points ? $selected_points : 0;
			} else {
				$points_awarded = $is_correct ? $default_pts : 0;
			}
			$score += $points_awarded;

			$entry = array(
				'field_id'            => $field_id,
				'label'               => (string) ( $field['label'] ?? '' ),
				'selected_value'      => $selected_value,
				'selected_label'      => $selected_label,
				'correct'             => $is_correct,
				'points_awarded'      => $points_awarded,
				'points_possible'     => $points_max,
				'show_correct_answer' => $show_correct,
			);

			if ( $show_correct ) {
				$entry['correct_value'] = $correct_value;
				$entry['correct_label'] = $correct_label;
				$entry['explanation']   = (string) $settings['explanation'];
			}

			$questions[] = $entry;
		}

		if ( empty( $questions ) ) {
			return null;
		}

		$percentage = $max_score > 0 ? round( ( $score / $max_score ) * 100, 2 ) : 0.0;

		$payload = array(
			'score'      => $score,
			'max_score'  => $max_score,
			'percentage' => $percentage,
			'questions'  => $questions,
		);

		// Form-level quiz settings (Phase 3): pass/fail + result
		// message. Lives at form_schema.settings.quiz so it never
		// collides with form.settings (submission/security namespace).
		// Defaults are no-op: show_pass_fail=false leaves the payload
		// shape identical to Phase 1/2.
		$schema_settings = is_array( $form_schema['settings'] ?? null ) ? $form_schema['settings'] : array();
		$quiz_form       = SchemaHelper::normalize_quiz_form_settings( $schema_settings['quiz'] ?? null );

		if ( ! empty( $quiz_form['show_pass_fail'] ) ) {
			$payload['passing_score'] = (int) $quiz_form['passing_score'];
			$payload['passed']        = $percentage >= (float) $quiz_form['passing_score'];
		}

		// Result message: first range whose [min, max] contains the
		// percentage wins. Independent of show_pass_fail — admins may
		// want feedback messages without a hard pass/fail badge.
		foreach ( $quiz_form['result_messages'] as $msg ) {
			if ( $percentage >= (float) $msg['min'] && $percentage <= (float) $msg['max'] ) {
				$payload['result_message'] = array(
					'title'   => (string) $msg['title'],
					'message' => (string) $msg['message'],
				);
				break;
			}
		}

		return $payload;
	}

	// Sanitization

	/**
	 * Sanitize all submitted field values by their declared type.
	 *
	 * Iterates the schema fields (not the raw data) so the output array
	 * preserves the order of fields as defined in the schema.
	 *
	 * Null values are excluded from the output - they represent optional
	 * fields that were not submitted and should not appear in the entry blob.
	 *
	 * @param array $schema_fields  The 'fields' array from form_schema.
	 * @param array $raw_data       Stripped submitted data (schema keys only).
	 * @return array                Associative array of field_id => sanitized value.
	 */
	/**
	 * Product value (1.2.0, part B): { choice: string|string[], qty: int, amount: string }.
	 * Only the keys the mode uses survive; prices never come from the client.
	 */
	private function sanitize_product( $value, array $field ): array {
		$p     = \NeuralForms\Pricing\PriceEngine::product_pricing( $field );
		$value = is_array( $value ) ? $value : array();
		$out   = array();
		if ( $p['mode'] === 'options' ) {
			$choices = $value['choice'] ?? array();
			$choices = is_array( $choices ) ? $choices : array( $choices );
			$choices = array_values( array_unique( array_map( 'sanitize_text_field', array_map( 'strval', array_filter( $choices, 'is_scalar' ) ) ) ) );
			$out['choice'] = $p['display'] === 'checkboxes' ? $choices : ( $choices[0] ?? '' );
		} elseif ( $p['mode'] === 'input' ) {
			$out['amount'] = isset( $value['amount'] ) && is_numeric( $value['amount'] ) ? (string) round( (float) $value['amount'], 3 ) : '';
		}
		if ( $p['quantity']['enabled'] ) {
			$q          = isset( $value['qty'] ) && is_numeric( $value['qty'] ) ? (int) $value['qty'] : $p['quantity']['default'];
			$out['qty'] = max( $p['quantity']['min'], min( $p['quantity']['max'], $q ) );
		}
		return $out;
	}

	private function sanitize_fields( array $schema_fields, array $raw_data ): array {
		$sanitized = array();

		foreach ( $schema_fields as $field ) {
			$field    = (array) $field;
			$field_id = $field['id'] ?? '';

			if ( $field_id === '' ) {
				continue;
			}

			// Only include fields that were actually submitted.
			if ( ! array_key_exists( $field_id, $raw_data ) ) {
				continue;
			}

			$value = $raw_data[ $field_id ];

			// Null means the client explicitly sent null - treat as absent.
			if ( null === $value ) {
				continue;
			}

			$clean = $this->sanitize_value( $value, $field );

			// 1.3.0 types: null = nothing to store (empty parts, password).
			if ( null === $clean && ExtraFields::handles( (string) ( $field['type'] ?? '' ) ) ) {
				continue;
			}

			$sanitized[ $field_id ] = $clean;
		}

		return $sanitized;
	}

	/**
	 * Sanitize a single value according to its field type.
	 *
	 * Checkbox notes:
	 * - SubmissionValidator::ACCEPTED_CHECKBOX_VALUES defines the valid input set.
	 * - SubmissionValidator::CHECKED_CHECKBOX_VALUES defines the checked subset.
	 * - Output is always int 0 or 1 (never bool, never string) so the JSON blob
	 *   is uniform for exports, filters, and AI context downstream.
	 *
	 * Number notes:
	 * - Uses floatval() to support decimal values. Integer-only enforcement
	 *   can be added later via a field-level 'step' or 'integer_only' property.
	 *
	 * @param mixed $value Raw submitted value (validated, not null).
	 * @param array $field Schema field (the type is read here; matrix also
	 *                     reads nested settings to build the allowlist).
	 * @return mixed       Sanitized value ready for JSON storage.
	 */
	private function sanitize_value( $value, array $field ) {
		$type = (string) ( $field['type'] ?? 'text' );

		switch ( $type ) {

			case 'email':
				return sanitize_email( (string) $value );

			case 'url':
				return esc_url_raw( (string) $value );

			case 'number':
			case 'range':
				return floatval( $value );

			case 'date':
				// Already validated as YYYY-MM-DD by SubmissionValidator.
				return sanitize_text_field( (string) $value );

			case 'textarea':
				// Allows newlines; strips HTML tags.
				return sanitize_textarea_field( (string) $value );

			case 'checkboxes':
				// Array of selected option values. Sanitize each element.
				if ( ! is_array( $value ) ) {
					return array();
				}
				// array_unique: a huge duplicate array must not bloat storage / AI payloads.
				return array_values( array_unique( array_map( 'sanitize_text_field', array_values( array_filter( $value, 'is_scalar' ) ) ) ) );

			case 'checkbox':
			case 'acceptance':
				// Cast to 0|1 integer. Cannot use (int)(bool) because (bool)'0' === true
				// in PHP (non-empty string). Check against CHECKED_CHECKBOX_VALUES instead.
				// Validation already confirmed the value is in ACCEPTED_CHECKBOX_VALUES.
				return $this->sanitize_checkbox( $value );

			// file:
			// Value is the structured metadata array injected by process_file_fields().
			// It has already been validated and sanitized during upload processing.
			// Pass through as-is - do not stringify it.
			case 'file':
				return is_array( $value ) ? $value : null;

			case 'product':
				return $this->sanitize_product( $value, $field );

			// 1.3.0
			case 'name':
			case 'address':
			case 'time':
				return ExtraFields::sanitize( $field, $value );

			case 'password':
			case 'html':
				return null; // never stored

			case 'signature':
				return is_string( $value ) && $value !== '' ? $this->store_signature( $value, $field ) : null;

			case 'matrix':
				// Stored shape mirrors what the validator accepted:
				// radio:    [ row_key => "col_value" ]
				// checkbox: [ row_key => [ "col_a", "col_b" ] ]
				// Unknown row keys and unknown column values are dropped
				// here as a defence-in-depth pass; the validator already
				// rejected invalid columns in column-tampering cases, but
				// unknown ROWS pass through validation silently so this
				// pass is the one that actually strips them. Rows with no
				// remaining valid columns drop out of storage entirely.
				return $this->sanitize_matrix( $value, $field );

			case 'repeater':
				// Stored shape mirrors what the validator accepted:
				// [ { child_id => value, ... }, { child_id => value, ... }, ... ]
				// where each iteration carries every child template's
				// value. Sanitizer dispatches per-child via
				// sanitize_value (recursive) so file children carry
				// their {filename,url,type,size} metadata through
				// untouched and choice children get sanitize_text_field
				// or array_map(sanitize_text_field) as usual.
				return $this->sanitize_repeater( $value, $field );

			case 'phone':
			case 'tel':
				// A dial-code-only value ("+1") means the visitor left the
				// picker-prefilled field alone — store '' so the entry,
				// exports and AI analysis don't carry a phantom "+1".
				return SubmissionValidator::normalize_phone( sanitize_text_field( (string) $value ) );

			// text, select:
			// sanitize_text_field() strips tags, encodes HTML entities, trims.
			// Select values are already validated against the allowed options list
			// in SubmissionValidator, so this is a belt-and-suspenders pass.
			default:
				return sanitize_text_field( (string) $value );
		}
	}

	/**
	 * Normalize a matrix submission into its stored shape.
	 *
	 * Reads the schema field's settings to build allowed-row and allowed-
	 * column allowlists, then walks the submitted payload and emits only
	 * the row→column combinations that match. Output:
	 *
	 *   radio:    [ row_key => "col_value" ]   (one column per row)
	 *   checkbox: [ row_key => [ "col" ... ] ] (deduped, allowlisted)
	 *
	 * Rows that end up with no valid column data are omitted entirely so
	 * the stored JSON stays compact and the entry detail UI can render
	 * "row N: <value>" without nullish-guard noise.
	 *
	 * @param mixed $value Raw submitted value (already passed the validator).
	 * @param array $field Schema field for the matrix.
	 * @return array
	 */
	private function sanitize_matrix( $value, array $field ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$settings  = is_array( $field['settings'] ?? null ) ? $field['settings'] : array();
		$selection = ( ( $settings['selection_type'] ?? 'radio' ) === 'checkbox' ) ? 'checkbox' : 'radio';

		// Build the allowlists locally (small, matrix-field-scoped) so
		// the endpoint does not need to depend on the validator's private
		// helpers. Same effective-value rule (value || label).
		$allowed_rows = array();
		foreach ( ( $settings['rows'] ?? array() ) as $row ) {
			$row = (array) $row;
			$v   = (string) ( $row['value'] ?? '' );
			$l   = (string) ( $row['label'] ?? '' );
			$eff = $v !== '' ? $v : $l;
			if ( $eff !== '' ) {
				$allowed_rows[ $eff ] = true;
			}
		}
		$allowed_cols = array();
		foreach ( ( $settings['columns'] ?? array() ) as $col ) {
			$col = (array) $col;
			$v   = (string) ( $col['value'] ?? '' );
			$l   = (string) ( $col['label'] ?? '' );
			$eff = $v !== '' ? $v : $l;
			if ( $eff !== '' ) {
				$allowed_cols[ $eff ] = true;
			}
		}

		$out = array();
		foreach ( $value as $row_key => $row_val ) {
			$row_key_str = sanitize_text_field( (string) $row_key );
			if ( ! isset( $allowed_rows[ $row_key_str ] ) ) {
				continue;
			}

			if ( 'checkbox' === $selection ) {
				if ( ! is_array( $row_val ) ) {
					continue;
				}
				$picked = array();
				foreach ( $row_val as $rv ) {
					if ( ! is_scalar( $rv ) ) {
						continue;
					}
					$rv_s = sanitize_text_field( (string) $rv );
					if ( $rv_s === '' || ! isset( $allowed_cols[ $rv_s ] ) ) {
						continue;
					}
					$picked[ $rv_s ] = true; // dedupe via key.
				}
				if ( ! empty( $picked ) ) {
					$out[ $row_key_str ] = array_keys( $picked );
				}
			} else {
				if ( is_array( $row_val ) || ! is_scalar( $row_val ) ) {
					continue;
				}
				$row_val_str = sanitize_text_field( (string) $row_val );
				if ( $row_val_str === '' || ! isset( $allowed_cols[ $row_val_str ] ) ) {
					continue;
				}
				$out[ $row_key_str ] = $row_val_str;
			}
		}

		return $out;
	}

	/**
	 * Normalize a repeater submission into the stored array-of-objects
	 * shape:
	 *
	 *   [
	 *     { child_id_1: <sanitized>, child_id_2: <sanitized>, ... },
	 *     ...,
	 *   ]
	 *
	 * Rules:
	 *   - Unknown child keys in an iteration are dropped (walk the
	 *     SCHEMA's children, not the submitted keys).
	 *   - Iterations whose children all resolve to null / empty
	 *     scalar / empty array are dropped UNLESS one of them is a
	 *     file metadata array (we never throw away an uploaded file).
	 *   - Each child runs through sanitize_value with the child's
	 *     own schema so radio/checkboxes/file/etc. all dispatch via
	 *     their existing sanitiser branches. Recursive dispatch is
	 *     fine — repeater inside repeater is rejected at save time,
	 *     so this terminates in one level.
	 *
	 * @param mixed $value
	 * @param array $field Repeater schema field (carries children template).
	 * @return array
	 */
	private function sanitize_repeater( $value, array $field ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$children_schema = is_array( $field['fields'] ?? null ) ? $field['fields'] : array();
		if ( empty( $children_schema ) ) {
			return array();
		}

		$out = array();
		foreach ( array_values( $value ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$cleaned      = array();
			$has_anything = false;
			$has_file     = false;

			foreach ( $children_schema as $child ) {
				if ( ! is_array( $child ) || empty( $child['id'] ) ) {
					continue;
				}
				$child_id    = (string) $child['id'];
				$child_value = array_key_exists( $child_id, $row ) ? $row[ $child_id ] : null;

				if ( null === $child_value ) {
					// Optional child absent — skip.
					continue;
				}

				$sanitized = $this->sanitize_value( $child_value, $child );

				// "Has anything" detection: skip empty strings, empty
				// arrays, and 0/0.0 numerics so a row full of
				// uninteresting defaults still drops cleanly.
				$is_empty = ( $sanitized === '' || null === $sanitized )
					|| ( is_array( $sanitized ) && empty( $sanitized ) );

				$is_file = (
					is_array( $sanitized )
					&& array_key_exists( 'filename', $sanitized )
					&& array_key_exists( 'url', $sanitized )
				);

				if ( $is_file ) {
					$has_file = true;
				}
				if ( ! $is_empty ) {
					$has_anything = true;
				}

				$cleaned[ $child_id ] = $sanitized;
			}

			// Drop iterations whose children all came back empty —
			// EXCEPT when one of them is a successfully-uploaded file.
			// An uploaded file is a real artefact we must preserve.
			if ( ! $has_anything && ! $has_file ) {
				continue;
			}
			$out[] = $cleaned;
		}
		return $out;
	}

	/**
	 * Normalize a checkbox value to integer 0 or 1.
	 *
	 * References SubmissionValidator::CHECKED_CHECKBOX_VALUES as the
	 * canonical "is this checked?" definition. The explicit loop matches
	 * the same === comparison used in the validator to guarantee consistency.
	 *
	 * @param mixed $value  Any value from SubmissionValidator::ACCEPTED_CHECKBOX_VALUES.
	 * @return int          1 if checked, 0 if unchecked.
	 */
	private function sanitize_checkbox( $value ): int {
		foreach ( SubmissionValidator::CHECKED_CHECKBOX_VALUES as $checked ) {
			if ( $value === $checked ) {
				return 1;
			}
		}
		return 0;
	}

	// File upload

	/**
	 * Allowed MIME type groups for file upload fields.
	 *
	 * Mirrors JS FILE_TYPE_OPTIONS in FieldItem.js - group slugs must match.
	 * Used in process_file_fields() to validate uploaded file MIME types.
	 */
	private const ALLOWED_MIME_GROUPS = array(
		'image'    => array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ),
		'pdf'      => array( 'application/pdf' ),
		'document' => array(
			'application/msword',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'application/vnd.oasis.opendocument.text',
		),
		'text'     => array( 'text/plain', 'text/csv' ),
	);

	/**
	 * Process file fields from $_FILES, upload them to the WordPress media
	 * library, and inject the resulting attachment metadata into $raw_body.
	 *
	 * For each file field in the schema:
	 *   - If required and no file uploaded '->-> 422 error returned.
	 *   - If optional and no file uploaded '->-> field skipped (absent = valid).
	 *   - If file present '->-> validate size and MIME, upload, inject metadata.
	 *
	 * Returns the updated $raw_body array on success, or a WP_Error.
	 *
	 * @param array $schema_fields  The 'fields' array from form_schema.
	 * @param array $raw_body       Current body params (text fields).
	 * @return array|\WP_Error
	 */
	/**
	 * Process file uploads nested inside Repeater iterations.
	 *
	 * Counterpart to process_file_fields() for the Repeater path. PHP's
	 * $_FILES parser converts a bracketed `name="rid[0][resume]"` into
	 * a parallel-array shape:
	 *
	 *   $_FILES['rid'] = [
	 *     'name'     => [ 0 => [ 'resume' => 'cv.pdf' ] ],
	 *     'type'     => [ 0 => [ 'resume' => 'application/pdf' ] ],
	 *     'tmp_name' => [ 0 => [ 'resume' => '/tmp/...' ] ],
	 *     'error'    => [ 0 => [ 'resume' => 0 ] ],
	 *     'size'     => [ 0 => [ 'resume' => 12345 ] ],
	 *   ];
	 *
	 * We reconstruct a flat file_info per cell, validate + upload it
	 * via upload_file_cell(), then inject the metadata into
	 * $raw_body[rid][idx][cid] so the validator + sanitizer treat it
	 * like any other file value.
	 *
	 * @param array $schema_fields  Flattened schema field list.
	 * @param array $raw_body       Submission body (mutated + returned).
	 * @return array|\WP_Error
	 */
	/**
	 * Remove body-supplied values for file fields (top level and Repeater
	 * children). Only process_file_fields() / process_repeater_file_fields()
	 * may put a file value into the submission.
	 *
	 * @param array $schema_fields Flattened schema fields.
	 * @param array $raw_body      Request body.
	 * @return array
	 */
	public static function strip_client_file_values( array $schema_fields, array $raw_body ): array {
		foreach ( $schema_fields as $field ) {
			$field = (array) $field;
			$id    = (string) ( $field['id'] ?? '' );
			$type  = (string) ( $field['type'] ?? '' );
			if ( $id === '' || ! array_key_exists( $id, $raw_body ) ) {
				continue;
			}
			if ( $type === 'file' ) {
				unset( $raw_body[ $id ] );
				continue;
			}
			if ( $type !== 'repeater' || ! is_array( $raw_body[ $id ] ) ) {
				continue;
			}
			foreach ( (array) ( $field['fields'] ?? array() ) as $child ) {
				if ( ! is_array( $child ) || ( $child['type'] ?? '' ) !== 'file' || (string) ( $child['id'] ?? '' ) === '' ) {
					continue;
				}
				foreach ( $raw_body[ $id ] as $idx => $row ) {
					if ( is_array( $row ) ) {
						unset( $raw_body[ $id ][ $idx ][ (string) $child['id'] ] );
					}
				}
			}
		}
		return $raw_body;
	}

	private function process_repeater_file_fields( array $schema_fields, array $raw_body ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_FILES ) ) {
			return $raw_body;
		}

		// Make sure WP upload functions are loaded — process_file_fields()
		// already requires them in the flat path but if the flat loop
		// returned early on the first iteration we may not have loaded
		// them yet.
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		foreach ( $schema_fields as $field ) {
			$field = (array) $field;
			if ( ( $field['type'] ?? '' ) !== 'repeater' ) {
				continue;
			}
			$repeater_id = (string) ( $field['id'] ?? '' );
			if ( $repeater_id === '' ) {
				continue;
			}

			$children      = is_array( $field['fields'] ?? null ) ? $field['fields'] : array();
			$file_children = array_filter(
				$children,
				static function ( $c ) {
					return is_array( $c ) && ( $c['type'] ?? '' ) === 'file'; }
			);
			if ( empty( $file_children ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! isset( $_FILES[ $repeater_id ] ) || ! is_array( $_FILES[ $repeater_id ] ) ) {
				continue;
			}
			// $_FILES is a PHP-managed superglobal whose top-level keys
			// (name / type / tmp_name / error / size) are set by PHP
			// itself, not by user input — there's no scalar to sanitize
			// at this level. Each name / type is sanitized further down
			// when it's read individually, and uploaded tmp files are
			// validated via wp_check_filetype_and_ext() before storage.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$files_root = $_FILES[ $repeater_id ];
			if ( ! is_array( $files_root['name'] ?? null ) ) {
				// Not the nested parallel-array shape — could be a flat
				// file field whose id collides with the repeater id.
				// Safer to skip the repeater path here than to misread.
				continue;
			}

			foreach ( $file_children as $child ) {
				$child    = (array) $child;
				$child_id = (string) ( $child['id'] ?? '' );
				if ( $child_id === '' ) {
					continue;
				}

				foreach ( $files_root['name'] as $idx => $children_names ) {
					if ( ! is_array( $children_names ) || ! isset( $children_names[ $child_id ] ) ) {
						continue;
					}

					$raw_name = $children_names[ $child_id ];
					if ( ! is_string( $raw_name ) || $raw_name === '' ) {
						continue;
					}

					// Reconstruct a flat file_info for this cell. Each
					// of the parallel arrays may or may not have the
					// matching path — guard each lookup.
					$file_info = array(
						// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing
						'name'     => sanitize_file_name( wp_unslash( $raw_name ) ),
						'type'     => isset( $files_root['type'][ $idx ][ $child_id ] )
							// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing
							? sanitize_mime_type( wp_unslash( (string) $files_root['type'][ $idx ][ $child_id ] ) )
							: '',
						'tmp_name' => isset( $files_root['tmp_name'][ $idx ][ $child_id ] )
							? (string) $files_root['tmp_name'][ $idx ][ $child_id ]
							: '',
						'error'    => isset( $files_root['error'][ $idx ][ $child_id ] )
							? (int) $files_root['error'][ $idx ][ $child_id ]
							: UPLOAD_ERR_NO_FILE,
						'size'     => isset( $files_root['size'][ $idx ][ $child_id ] )
							? (int) $files_root['size'][ $idx ][ $child_id ]
							: 0,
					);

					if ( $file_info['error'] === UPLOAD_ERR_NO_FILE ) {
						continue;
					}

					$path = $repeater_id . '[' . $idx . '][' . $child_id . ']';

					if ( self::is_size_upload_error( $file_info['error'] ) ) {
						return $this->file_too_large_error( $child, $path, SchemaHelper::file_size_limit( $child )['label'] );
					}
					if ( $file_info['error'] !== UPLOAD_ERR_OK ) {
						return new WP_Error(
							'file_upload_error',
							__( 'A file upload error occurred. Please try again.', 'neural-forms-lite' ),
							array( 'status' => 400 )
						);
					}

					$upload = $this->upload_file_cell( $file_info, $child, $path );
					if ( is_wp_error( $upload ) ) {
						return $upload;
					}

					// Inject into raw_body at the right nested path so
					// sanitize_repeater finds it later.
					if ( ! isset( $raw_body[ $repeater_id ] ) || ! is_array( $raw_body[ $repeater_id ] ) ) {
						$raw_body[ $repeater_id ] = array();
					}
					if ( ! isset( $raw_body[ $repeater_id ][ $idx ] ) || ! is_array( $raw_body[ $repeater_id ][ $idx ] ) ) {
						$raw_body[ $repeater_id ][ $idx ] = array();
					}
					$raw_body[ $repeater_id ][ $idx ][ $child_id ] = $upload;
				}
			}
		}

		return $raw_body;
	}

	/**
	 * True for the two PHP upload error codes that mean "too big":
	 * UPLOAD_ERR_INI_SIZE (upload_max_filesize) and UPLOAD_ERR_FORM_SIZE
	 * (MAX_FILE_SIZE form field). Both deserve the size message, not the
	 * generic "upload error" one.
	 */
	private static function is_size_upload_error( int $code ): bool {
		return $code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE;
	}

	/**
	 * Build the field-keyed 422 for a file that exceeds its limit.
	 *
	 * @param array  $field             File field schema (label / id).
	 * @param string $error_field_path  Field id, or `rid[idx][cid]` for repeater cells.
	 * @param string $limit_label       Human limit, e.g. "2 MB" (from SchemaHelper::file_size_limit()).
	 * @return WP_Error
	 */
	private function file_too_large_error( array $field, string $error_field_path, string $limit_label ): WP_Error {
		$label = trim( (string) ( $field['label'] ?? '' ) );
		if ( $label === '' ) {
			$label = (string) ( $field['id'] ?? 'file' );
		}
		return new WP_Error(
			'invalid_submission',
			__( 'The submission contains errors. Please check the fields below.', 'neural-forms-lite' ),
			array(
				'status' => 422,
				'fields' => array(
					$error_field_path => array(
						array(
							'code'    => 'file_too_large',
							'message' => sprintf(
								/* translators: 1: field label  2: maximum size, e.g. "5 MB" */
								__( '%1$s: file exceeds the maximum allowed size of %2$s.', 'neural-forms-lite' ),
								$label,
								$limit_label
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Validate + upload a single file cell. Extracted so both the flat
	 * file path (process_file_fields) and the nested repeater path
	 * (process_repeater_file_fields) share the same checks: size,
	 * allowed-types via custom mime list, wp_handle_upload, and
	 * attachment row creation. Returns the structured metadata array
	 * on success or a WP_Error on failure.
	 *
	 * @param array  $file_info        Sanitised $_FILES cell.
	 * @param array  $field            Child / leaf field schema
	 *                                 (carries allowed_types,
	 *                                 max_file_size, label).
	 * @param string $error_field_path For repeater children this is
	 *                                 `rid[idx][cid]`; for flat
	 *                                 fields it is just the field id.
	 * @return array|\WP_Error
	 */
	private function upload_file_cell( array $file_info, array $field, string $error_field_path ) {
		$allowed_types = is_array( $field['allowed_types'] ?? null ) ? $field['allowed_types'] : array();
		$limit         = SchemaHelper::file_size_limit( $field );

		if ( $file_info['size'] > $limit['bytes'] ) {
			return $this->file_too_large_error( $field, $error_field_path, $limit['label'] );
		}

		$upload_mimes = $this->build_allowed_mimes( $allowed_types );
		$check        = wp_check_filetype_and_ext( $file_info['tmp_name'], $file_info['name'], $upload_mimes );
		$actual_mime  = $check['type'] ?: '';

		// If wp_check_filetype_and_ext can't resolve a mime against our
		// custom $upload_mimes whitelist (file extension not in any of
		// our type groups, or file content doesn't match its extension),
		// the upload would be rejected later by wp_handle_upload with a
		// generic "Sorry, this file type is not permitted for security
		// reasons" message that we'd then surface as a vague 500
		// "Could not save the uploaded file. Please try again." Catch
		// it here instead so the user sees the same actionable 422 as
		// when an explicit allow-list rejects them.
		if ( $actual_mime === '' ) {
			$label = trim( $field['label'] ?? '' ) !== '' ? trim( $field['label'] ) : ( (string) ( $field['id'] ?? 'file' ) );
			return new WP_Error(
				'invalid_submission',
				__( 'The submission contains errors. Please check the fields below.', 'neural-forms-lite' ),
				array(
					'status' => 422,
					'fields' => array(
						$error_field_path => array(
							array(
								'code'    => 'invalid_file_type',
								/* translators: %s: field label */
								'message' => sprintf( __( '%s: file type not allowed.', 'neural-forms-lite' ), $label ),
							),
						),
					),
				)
			);
		}

		if ( ! empty( $allowed_types ) ) {
			$allowed_mimes = array();
			foreach ( $allowed_types as $group ) {
				if ( isset( self::ALLOWED_MIME_GROUPS[ $group ] ) ) {
					$allowed_mimes = array_merge( $allowed_mimes, self::ALLOWED_MIME_GROUPS[ $group ] );
				}
			}
			if ( ! in_array( $actual_mime, $allowed_mimes, true ) ) {
				$label = trim( $field['label'] ?? '' ) !== '' ? trim( $field['label'] ) : ( (string) ( $field['id'] ?? 'file' ) );
				return new WP_Error(
					'invalid_submission',
					__( 'The submission contains errors. Please check the fields below.', 'neural-forms-lite' ),
					array(
						'status' => 422,
						'fields' => array(
							$error_field_path => array(
								array(
									'code'    => 'invalid_file_type',
									/* translators: %s: field label */
									'message' => sprintf( __( '%s: file type not allowed.', 'neural-forms-lite' ), $label ),
								),
							),
						),
					)
				);
			}
		}

		$upload = wp_handle_upload(
			$file_info,
			array(
				'test_form'                => false,
				'mimes'                    => $upload_mimes,
				'unique_filename_callback' => array( self::class, 'randomize_upload_filename' ),
			)
		);
		if ( isset( $upload['error'] ) ) {
			Logger::file(
				'upload',
				'error',
				sprintf( 'wp_handle_upload() failed for "%s": %s', $error_field_path, $upload['error'] )
			);
			return new WP_Error(
				'file_upload_failed',
				__( 'Could not save the uploaded file. Please try again.', 'neural-forms-lite' ),
				array( 'status' => 500 )
			);
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $upload['type'],
				'post_title'     => sanitize_file_name( basename( $upload['file'] ) ),
				'post_content'   => '',
				// 'private', not 'inherit': an unattached 'inherit' attachment is
				// treated as published by core's REST media controller, so
				// anonymous GET /wp-json/wp/v2/media listed every visitor
				// upload (CVs, IDs…) with its source_url. Private attachments
				// fail the anonymous read check; the file itself still serves
				// from its randomised URL for the inbox download link.
				'post_status'    => 'private',
			),
			$upload['file']
		);
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			$err_msg = is_wp_error( $attachment_id ) ? $attachment_id->get_error_message() : 'returned 0/false';
			Logger::file(
				'upload',
				'error',
				sprintf( 'wp_insert_attachment() failed for "%s": %s', $error_field_path, $err_msg )
			);
			return new WP_Error(
				'file_upload_failed',
				__( 'Could not save the uploaded file. Please try again.', 'neural-forms-lite' ),
				array( 'status' => 500 )
			);
		}

		$attach_data = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
		wp_update_attachment_metadata( $attachment_id, $attach_data );

		return array(
			'attachment_id' => $attachment_id,
			'url'           => $upload['url'],
			'filename'      => sanitize_file_name( (string) $file_info['name'] ),
			'mime_type'     => $upload['type'],
			'size'          => (int) filesize( $upload['file'] ),
		);
	}

	/**
	 * 1.3.0 Signature: save the drawn PNG as a PRIVATE attachment (same rule
	 * as uploads) under a random name, and return file-style metadata so the
	 * inbox, emails and CSV show it like an upload. Null on failure (logged).
	 */
	private function store_signature( string $data_url, array $field ): ?array {
		$bin = ExtraFields::decode_signature( $data_url );
		if ( null === $bin ) {
			return null;
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$name   = 'signature-' . strtolower( wp_generate_password( 24, false ) ) . '.png';
		$upload = wp_upload_bits( $name, null, $bin );
		if ( ! empty( $upload['error'] ) ) {
			Logger::file( 'upload', 'error', sprintf( 'Signature for "%s" could not be saved: %s', (string) ( $field['id'] ?? '' ), $upload['error'] ) );
			return null;
		}
		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => $name,
				'post_content'   => '',
				'post_status'    => 'private',
			),
			$upload['file']
		);
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			Logger::file( 'upload', 'error', sprintf( 'Signature attachment for "%s" failed.', (string) ( $field['id'] ?? '' ) ) );
			return null;
		}
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );
		return array(
			'attachment_id' => (int) $attachment_id,
			'url'           => (string) $upload['url'],
			'filename'      => 'signature.png',
			'mime_type'     => 'image/png',
			'size'          => strlen( $bin ),
		);
	}

	private function process_file_fields( array $schema_fields, array $raw_body ) {
		// WordPress upload functions require this file to be loaded.
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		foreach ( $schema_fields as $field ) {
			$field    = (array) $field;
			$field_id = $field['id'] ?? '';

			if ( $field_id === '' || $field['type'] !== 'file' ) {
				continue;
			}

			$required      = ! empty( $field['required'] );
			$allowed_types = is_array( $field['allowed_types'] ?? null ) ? $field['allowed_types'] : array();
			$limit         = SchemaHelper::file_size_limit( $field );

			// Public endpoint - see the nonce-ignore on the $_FILES gate above.
			// File contents are validated below with wp_check_filetype_and_ext()
			// (reads via finfo) before ever being trusted; the string fields
			// from $_FILES (name, type) are run through sanitize_text_field()
			// here so phpcs sees explicit sanitization on the raw input.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$raw_file  = isset( $_FILES[ $field_id ] ) ? $_FILES[ $field_id ] : null;
			$file_info = is_array( $raw_file ) ? array(
				'name'     => isset( $raw_file['name'] ) ? sanitize_file_name( wp_unslash( $raw_file['name'] ) ) : '',
				'type'     => isset( $raw_file['type'] ) ? sanitize_mime_type( wp_unslash( $raw_file['type'] ) ) : '',
				'tmp_name' => isset( $raw_file['tmp_name'] ) ? $raw_file['tmp_name'] : '',
				'error'    => isset( $raw_file['error'] ) ? (int) $raw_file['error'] : UPLOAD_ERR_NO_FILE,
				'size'     => isset( $raw_file['size'] ) ? (int) $raw_file['size'] : 0,
			) : null;

			// No file uploaded for this field.
			if ( ! $file_info || $file_info['error'] === UPLOAD_ERR_NO_FILE || empty( $file_info['name'] ) ) {
				if ( $required ) {
					$label = trim( $field['label'] ?? '' ) ?: $field_id;
					return new WP_Error(
						'invalid_submission',
						__( 'The submission contains errors. Please check the fields below.', 'neural-forms-lite' ),
						array(
							'status' => 422,
							'fields' => array(
								$field_id => array(
									array(
										'code'    => 'required',
										/* translators: %s: field label */
										'message' => sprintf( __( '%s is required.', 'neural-forms-lite' ), $label ),
									),
								),
							),
						)
					);
				}
				// Optional and absent - skip.
				continue;
			}

			// PHP rejected the file for size (upload_max_filesize / MAX_FILE_SIZE):
			// surface the real reason as a field-level size error, not the
			// generic "upload error" below.
			if ( self::is_size_upload_error( $file_info['error'] ) ) {
				return $this->file_too_large_error( $field, $field_id, $limit['label'] );
			}

			// Any other upload error.
			if ( $file_info['error'] !== UPLOAD_ERR_OK ) {
				return new WP_Error(
					'file_upload_error',
					__( 'A file upload error occurred. Please try again.', 'neural-forms-lite' ),
					array( 'status' => 400 )
				);
			}

			// Server-side size check (limit already capped by wp_max_upload_size()).
			if ( $file_info['size'] > $limit['bytes'] ) {
				return $this->file_too_large_error( $field, $field_id, $limit['label'] );
			}

			// Build the custom mimes list once - used for both the pre-check and
			// the actual upload so the two are always in sync.
			$upload_mimes = $this->build_allowed_mimes( $allowed_types );

			// MIME type validation using wp_check_filetype_and_ext() which reads
			// actual file content via finfo - not the browser-reported type.
			// Pass our custom $upload_mimes so the result reflects what the upload
			// step will accept, not WordPress's global upload_mimes list.
			$check = wp_check_filetype_and_ext(
				$file_info['tmp_name'],
				$file_info['name'],
				$upload_mimes
			);

			// wp_check_filetype_and_ext() returns false (not null) for type/ext
			// when the file is unrecognised. Use ?: so false coalesces to ''.
			$actual_mime = $check['type'] ?: '';

			// Unknown type → fail fast with a clear 422 instead of
			// letting wp_handle_upload return its generic security
			// message which we'd otherwise surface as a vague 500.
			// Same actionable error as the explicit allow-list branch
			// below.
			if ( $actual_mime === '' ) {
				$label = trim( $field['label'] ?? '' ) ?: $field_id;
				return new WP_Error(
					'invalid_submission',
					__( 'The submission contains errors. Please check the fields below.', 'neural-forms-lite' ),
					array(
						'status' => 422,
						'fields' => array(
							$field_id => array(
								array(
									'code'    => 'invalid_file_type',
									/* translators: %s: field label */
									'message' => sprintf( __( '%s: file type not allowed.', 'neural-forms-lite' ), $label ),
								),
							),
						),
					)
				);
			}

			if ( ! empty( $allowed_types ) ) {
				$allowed_mimes = array();
				foreach ( $allowed_types as $group ) {
					if ( isset( self::ALLOWED_MIME_GROUPS[ $group ] ) ) {
						$allowed_mimes = array_merge( $allowed_mimes, self::ALLOWED_MIME_GROUPS[ $group ] );
					}
				}

				if ( ! in_array( $actual_mime, $allowed_mimes, true ) ) {
					$label = trim( $field['label'] ?? '' ) ?: $field_id;
					return new WP_Error(
						'invalid_submission',
						__( 'The submission contains errors. Please check the fields below.', 'neural-forms-lite' ),
						array(
							'status' => 422,
							'fields' => array(
								$field_id => array(
									array(
										'code'    => 'invalid_file_type',
										/* translators: %s: field label */
										'message' => sprintf( __( '%s: file type not allowed.', 'neural-forms-lite' ), $label ),
									),
								),
							),
						)
					);
				}
			}

			// Upload to WordPress media library.
			// test_form => false because this is not an admin form submission.
			//
			// unique_filename_callback randomizes the on-disk basename to a
			// 32-hex token (preserving extension) so the resulting URL is not
			// guessable from the original filename. Attachments live under
			// /wp-content/uploads/ which is publicly readable, so a random
			// path is the defense-in-depth layer that prevents enumeration of
			// other users' submitted files. The user-visible filename is kept
			// in the entry's `data` column for admin display + CSV export.
			$upload = wp_handle_upload(
				$file_info,
				array(
					'test_form'                => false,
					'mimes'                    => $upload_mimes,
					'unique_filename_callback' => array( self::class, 'randomize_upload_filename' ),
				)
			);

			if ( isset( $upload['error'] ) ) {
				Logger::file(
					'upload',
					'error',
					sprintf( 'wp_handle_upload() failed for field "%s": %s', $field_id, $upload['error'] )
				);
				return new WP_Error(
					'file_upload_failed',
					__( 'Could not save the uploaded file. Please try again.', 'neural-forms-lite' ),
					array( 'status' => 500 )
				);
			}

			// Insert into the media library.
			$attachment_id = wp_insert_attachment(
				array(
					'post_mime_type' => $upload['type'],
					'post_title'     => sanitize_file_name( basename( $upload['file'] ) ),
					'post_content'   => '',
					// 'private', not 'inherit': an unattached 'inherit' attachment is
				// treated as published by core's REST media controller, so
				// anonymous GET /wp-json/wp/v2/media listed every visitor
				// upload (CVs, IDs…) with its source_url. Private attachments
				// fail the anonymous read check; the file itself still serves
				// from its randomised URL for the inbox download link.
				'post_status'    => 'private',
				),
				$upload['file']
			);

			if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
				$err_msg = is_wp_error( $attachment_id ) ? $attachment_id->get_error_message() : 'returned 0/false';
				Logger::file(
					'upload',
					'error',
					sprintf( 'wp_insert_attachment() failed for field "%s": %s', $field_id, $err_msg )
				);
				return new WP_Error(
					'file_upload_failed',
					__( 'Could not save the uploaded file. Please try again.', 'neural-forms-lite' ),
					array( 'status' => 500 )
				);
			}

			// Generate attachment metadata (thumbnails, dimensions, etc.).
			$attach_data = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
			wp_update_attachment_metadata( $attachment_id, $attach_data );

			// Inject structured metadata into raw_body so downstream steps can
			// treat this field like any other submitted value.
			//
			// `filename` is the human-readable original (kept for admin UI +
			// CSV export); the on-disk basename is randomized and only
			// reflected in `url` so it can't be enumerated.
			$raw_body[ $field_id ] = array(
				'attachment_id' => $attachment_id,
				'url'           => $upload['url'],
				'filename'      => sanitize_file_name( (string) $file_info['name'] ),
				'mime_type'     => $upload['type'],
				'size'          => (int) filesize( $upload['file'] ),
			);
		}

		return $raw_body;
	}

	/**
	 * unique_filename_callback for wp_handle_upload(): replace the basename
	 * with a 32-hex token while preserving the extension. Result is e.g.
	 * "nf-3f2a...b91c.pdf" - unguessable so /wp-content/uploads/ URLs can't
	 * be enumerated by trying common filenames.
	 *
	 * @param string $dir   Target directory (unused - wp_handle_upload still
	 *                      resolves collisions itself, but our 128-bit token
	 *                      makes collisions vanishingly unlikely).
	 * @param string $name  Original filename including extension.
	 * @param string $ext   Extension with leading dot, e.g. '.pdf'.
	 * @return string       Randomized filename.
	 */
	public static function randomize_upload_filename( string $dir, string $name, string $ext ): string {
		$ext = strtolower( $ext );

		// wp_generate_password is cryptographically random; 32 alnum chars
		// is ~190 bits of entropy - plenty for an unguessable URL token.
		$token = strtolower( wp_generate_password( 32, false, false ) );

		return 'nf-' . $token . $ext;
	}

	/**
	 * Build the allowed_mimes array expected by wp_handle_upload().
	 *
	 * Maps type group slugs to extension => MIME entries.
	 *
	 * @param string[] $allowed_types  e.g. ['image', 'pdf']
	 * @return array  e.g. ['jpg|jpeg' => 'image/jpeg', ...]
	 */
	private function build_allowed_mimes( array $allowed_types ): array {
		$ext_map = array(
			'image'    => array(
				'jpg|jpeg' => 'image/jpeg',
				'png'      => 'image/png',
				'gif'      => 'image/gif',
				'webp'     => 'image/webp',
			),
			'pdf'      => array( 'pdf' => 'application/pdf' ),
			'document' => array(
				'doc'  => 'application/msword',
				'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'odt'  => 'application/vnd.oasis.opendocument.text',
			),
			'text'     => array(
				'txt' => 'text/plain',
				'csv' => 'text/csv',
			),
		);

		if ( empty( $allowed_types ) ) {
			// No restriction - merge all groups.
			$mimes = array();
			foreach ( $ext_map as $group_mimes ) {
				$mimes = array_merge( $mimes, $group_mimes );
			}
			return $mimes;
		}

		$mimes = array();
		foreach ( $allowed_types as $group ) {
			if ( isset( $ext_map[ $group ] ) ) {
				$mimes = array_merge( $mimes, $ext_map[ $group ] );
			}
		}
		return $mimes;
	}

	// Conditional logic

	/**
	 * Evaluate a conditional logic rule against submitted data.
	 *
	 * Returns true  '->-> dependent field is VISIBLE   (keep it in $raw_data).
	 * Returns false '->-> dependent field is HIDDEN    (strip it from $raw_data).
	 *
	 * Mirrors the JS evaluateCondition() function - both sides must be consistent.
	 *
	 * Fallback rules:
	 *   * Incomplete rule (missing field or operator) '->-> true (show).
	 *   * Controlling field absent from submitted data:
	 *       - checkbox / acceptance / radio / checkboxes controller '->-> treated
	 *         as EMPTY (an unticked box or unchecked radio is simply not
	 *         posted on the multipart path, and the JS serializer sends 0
	 *         for an unticked box) — mirrors getFieldValue() returning ''.
	 *       - any other type '->-> true (show) — a text-like field is always
	 *         posted, so absence means a schema / submission mismatch.
	 *   * Unknown operator '->-> true (show).
	 *
	 * Single-checkbox controllers are normalised to '1' (checked) or ''
	 * (unchecked) regardless of wire shape (1, '1', true vs 0, '0', false,
	 * ''), again mirroring the JS evaluator.
	 *
	 * @param array $logic        The conditional_logic object from the field schema.
	 * @param array $data         Submitted data keyed by field_id.
	 * @param array $field_types  Optional map field_id => type (from the schema).
	 * @return bool
	 */
	private function evaluate_conditional( array $logic, array $data, array $field_types = array() ): bool {
		// 1.2.0: delegates to the shared engine. Kept so existing callers
		// and tests keep working; the engine's evaluate_rule() is the
		// verbatim port of the body that used to live here.
		return ConditionEngine::evaluate( $logic, $data, $field_types );
	}

	/**
	 * Resolve which fields are hidden by conditional logic for this
	 * submission, including fields whose controller is itself hidden
	 * (chains). Evaluates every rule against the ORIGINAL submitted data
	 * and the schema's field types, so order of fields in the schema does
	 * not matter.
	 *
	 * @param array $schema_fields  Flattened leaf fields.
	 * @param array $raw_data       Submitted data keyed by field id.
	 * @return string[]  Field ids to strip from data + validation.
	 */
	private function resolve_hidden_field_ids( array $schema_fields, array $raw_data, array $top_nodes = array() ): array {
		$types = array();
		$rules = array();
		foreach ( $schema_fields as $f ) {
			$f  = (array) $f;
			$id = (string) ( $f['id'] ?? '' );
			if ( $id === '' ) {
				continue;
			}
			$types[ $id ] = (string) ( $f['type'] ?? 'text' );
			$cl = $f['conditional_logic'] ?? null;
			if ( is_array( $cl ) && ! empty( $cl['enabled'] ) && ConditionEngine::is_active( $cl ) ) {
				$rules[ $id ] = ConditionEngine::normalize( $cl );
			}
		}

		// 1.2.0: step eligibility (Pro). An ineligible step hides every
		// field it contains. Steps may only reference earlier steps'
		// fields (validator), so one forward pass per iteration suffices.
		$steps = array();
		if ( $top_nodes ) {
			foreach ( SchemaHelper::step_logic_map( $top_nodes ) as $st ) {
				$logic = $st['logic'];
				if ( is_array( $logic ) && ! empty( $logic['enabled'] ) && ConditionEngine::is_active( $logic ) && $st['field_ids'] ) {
					$steps[] = array( 'logic' => ConditionEngine::normalize( $logic ), 'field_ids' => $st['field_ids'] );
				}
			}
		}

		// Iterate to a fixed point: a rule that depends on a controller
		// hidden in an earlier pass fails (the engine treats hidden
		// controllers as unavailable), which can hide further fields.
		$hidden = array();
		$guard  = 0;
		do {
			$changed = false;
			foreach ( $steps as $st ) {
				if ( ! ConditionEngine::evaluate( $st['logic'], $raw_data, $types, array_keys( $hidden ) ) ) {
					foreach ( $st['field_ids'] as $fid ) {
						if ( ! isset( $hidden[ $fid ] ) ) {
							$hidden[ $fid ] = true;
							$changed        = true;
						}
					}
				}
			}
			foreach ( $rules as $id => $cl ) {
				if ( isset( $hidden[ $id ] ) ) {
					continue;
				}
				if ( ! ConditionEngine::evaluate( $cl, $raw_data, $types, array_keys( $hidden ) ) ) {
					$hidden[ $id ] = true;
					$changed       = true;
				}
			}
		} while ( $changed && ++$guard < 50 );

		return array_keys( $hidden );
	}

	/**
	 * Conditional confirmation (1.2.0, Pro): pick the first
	 * `settings.on_success.rules[]` entry whose conditions match the
	 * effective (post-visibility) submission. Returns null when no rule
	 * matches so the frontend falls back to the default outcome it
	 * already has in the form's data attributes.
	 *
	 * @param array $form        Stored form row.
	 * @param array $data        Effective submitted data (hidden fields removed).
	 * @param array $field_types field id => type.
	 * @return array|null { mode, message, url }
	 */
	private function resolve_success_outcome( array $form, array $data, array $field_types ) {
		$rules = $form['settings']['on_success']['rules'] ?? null;
		if ( ! is_array( $rules ) || ! $rules ) {
			return null;
		}
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || ! is_array( $rule['conditions'] ?? null ) || ! ConditionEngine::is_active( $rule['conditions'] ) ) {
				continue;
			}
			if ( ! ConditionEngine::evaluate( $rule['conditions'], $data, $field_types ) ) {
				continue;
			}
			$mode = ( $rule['mode'] ?? 'message' ) === 'redirect' ? 'redirect' : 'message';
			$url  = $mode === 'redirect' ? esc_url_raw( (string) ( $rule['url'] ?? '' ) ) : '';
			if ( $mode === 'redirect' && $url === '' ) {
				continue; // misconfigured rule: never redirect to nowhere
			}
			return array(
				'mode'    => $mode,
				'message' => $mode === 'message' ? wp_kses_post( (string) ( $rule['message'] ?? '' ) ) : '',
				'url'     => $url,
			);
		}
		return null;
	}

	// Utilities

	/**
	 * Extract submission parameters from the request.
	 *
	 * Detects whether the request is JSON or multipart/form-data and returns
	 * the appropriate params array. File fields are handled separately via
	 * $_FILES in process_file_fields(); this helper only returns text params.
	 *
	 * @param WP_REST_Request $request
	 * @return array
	 */
	private function get_submission_params( WP_REST_Request $request ): array {
		$content_type = $request->get_header( 'Content-Type' ) ?? '';

		if ( false !== strpos( $content_type, 'multipart/form-data' ) ) {
			// For multipart requests, WordPress parses text fields into body params.
			// File fields arrive separately in $_FILES.
			return $request->get_body_params() ?? array();
		}

		// Default: JSON submission.
		return $request->get_json_params() ?? array();
	}

	/**
	 * Resolve the client IP address.
	 *
	 * Defaults to REMOTE_ADDR, which is set by the web server from the TCP
	 * connection and cannot be forged by the client. Forwarding headers
	 * (X-Forwarded-For, CF-Connecting-IP) are plain HTTP headers that any
	 * client can send, so they are only honoured when REMOTE_ADDR itself is
	 * a trusted proxy - i.e. the header was written by infrastructure we
	 * control, not by the submitter.
	 *
	 * Trusted proxies are declared via the `neural_forms_trusted_proxies`
	 * filter as a list of IPs and/or CIDR ranges (IPv4 or IPv6):
	 *
	 *     add_filter( 'neural_forms_trusted_proxies', fn() => [ '10.0.0.0/8', '2400:cb00::/32' ] );
	 *
	 * The list is empty by default, so an untouched install never reads a
	 * forwarding header. When REMOTE_ADDR is trusted:
	 *
	 *  1. CF-Connecting-IP wins if present and valid - Cloudflare sets it to
	 *     exactly one address, the real client.
	 *  2. Otherwise X-Forwarded-For is walked from the RIGHT (the hop
	 *     appended by the nearest proxy) towards the left, skipping every
	 *     trusted address; the first untrusted hop is the client. Walking
	 *     from the left would let a client prepend any value it liked.
	 *  3. A malformed hop aborts the walk and REMOTE_ADDR is used. That
	 *     collapses traffic behind the proxy into one bucket, which is
	 *     stricter, never looser.
	 *
	 * Use the resolved IP for analytics and rate-limit heuristics only.
	 * Never use it for authentication, capability checks, or billing decisions.
	 *
	 * @return string  IPv4 or IPv6 address, or empty string if REMOTE_ADDR is unavailable.
	 */
	/** 422 shaped like any field error, on the coupon box (field id nf_coupon). */
	private static function coupon_error( string $code, string $message ): WP_Error {
		return new WP_Error(
			'invalid_submission',
			__( 'The submission contains errors. Please check the fields below.', 'neural-forms-lite' ),
			array( 'status' => 422, 'fields' => array( 'nf_coupon' => array( array( 'code' => $code, 'message' => $message ) ) ) )
		);
	}

	public function resolve_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] )
			? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) )
			: '';
		$remote = filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';

		/**
		 * Filter the list of trusted reverse-proxy addresses.
		 *
		 * @param string[] $proxies  IPs or CIDR ranges allowed to set forwarding headers.
		 */
		$trusted = apply_filters( 'neural_forms_trusted_proxies', array() );
		$trusted = is_array( $trusted ) ? array_filter( array_map( 'strval', $trusted ) ) : array();

		if ( $remote === '' || empty( $trusted ) || ! self::ip_in_list( $remote, $trusted ) ) {
			return $remote;
		}

		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$cf = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
			if ( filter_var( $cf, FILTER_VALIDATE_IP ) ) {
				return $cf;
			}
		}

		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$hops = array_map(
				'trim',
				explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) )
			);

			for ( $i = count( $hops ) - 1; $i >= 0; $i-- ) {
				$hop = (string) $hops[ $i ];
				if ( ! filter_var( $hop, FILTER_VALIDATE_IP ) ) {
					break;
				}
				if ( ! self::ip_in_list( $hop, $trusted ) ) {
					return $hop;
				}
			}
		}

		return $remote;
	}

	/**
	 * Check whether an IP matches any entry in a list of IPs / CIDR ranges.
	 *
	 * Supports IPv4 and IPv6. Entries without a prefix length are exact
	 * matches. Invalid entries are ignored.
	 *
	 * @param string   $ip    Valid IPv4 or IPv6 address.
	 * @param string[] $list  IPs or CIDR ranges.
	 * @return bool
	 */
	private static function ip_in_list( string $ip, array $list ): bool {
		$ip_bin = @inet_pton( $ip );
		if ( $ip_bin === false ) {
			return false;
		}

		foreach ( $list as $entry ) {
			$entry = trim( (string) $entry );
			if ( $entry === '' ) {
				continue;
			}

			$prefix = null;
			if ( strpos( $entry, '/' ) !== false ) {
				list( $entry, $prefix ) = explode( '/', $entry, 2 );
				$prefix = is_numeric( $prefix ) ? (int) $prefix : -1;
			}

			$entry_bin = @inet_pton( $entry );
			if ( $entry_bin === false || strlen( $entry_bin ) !== strlen( $ip_bin ) ) {
				continue; // Invalid, or IPv4 vs IPv6 mismatch.
			}

			$bits = strlen( $ip_bin ) * 8;
			if ( $prefix === null ) {
				$prefix = $bits;
			}
			if ( $prefix < 0 || $prefix > $bits ) {
				continue;
			}

			$full_bytes = intdiv( $prefix, 8 );
			$rem_bits   = $prefix % 8;

			if ( $full_bytes > 0 && substr( $ip_bin, 0, $full_bytes ) !== substr( $entry_bin, 0, $full_bytes ) ) {
				continue;
			}
			if ( $rem_bits > 0 ) {
				$mask = ( 0xFF << ( 8 - $rem_bits ) ) & 0xFF;
				if ( ( ord( $ip_bin[ $full_bytes ] ) & $mask ) !== ( ord( $entry_bin[ $full_bytes ] ) & $mask ) ) {
					continue;
				}
			}

			return true;
		}

		return false;
	}

	/**
	 * Built-in rate limiter: max 10 submissions per form per IP per 10-minute window.
	 *
	 * Uses WordPress transients for storage - works without external
	 * dependencies and self-cleans via TTL. The TTL is refreshed on every
	 * counted attempt, so the window slides until the cap is hit; once
	 * blocked, the block lasts 10 minutes from the last counted attempt.
	 *
	 * An empty IP (REMOTE_ADDR missing or malformed - only seen on broken
	 * server configs) is never a free pass: such requests share one
	 * "unknown" bucket so the gate still holds.
	 *
	 * @param string $ip       Resolved client IP address ('' if unavailable).
	 * @param int    $form_id  Form being submitted; keys the bucket per form.
	 * @return bool  True if the request should be blocked.
	 */
	public static function default_rate_limit( string $ip, int $form_id ): bool {
		$bucket = $ip === '' ? 'unknown' : $ip;

		$key   = self::RATE_LIMIT_TRANSIENT_PREFIX . md5( $form_id . '|' . $bucket );
		$count = (int) get_transient( $key );

		if ( $count >= 10 ) {
			return true;
		}

		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );

		return false;
	}
}
