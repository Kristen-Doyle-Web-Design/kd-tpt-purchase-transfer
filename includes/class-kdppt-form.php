<?php
defined( 'ABSPATH' ) || exit;

/**
 * Public claim form: [past_purchase_transfer]
 */
class KDPPT_Form {

	const MAX_BYTES = 8388608; // 8 MB.

	public static function init() {
		add_shortcode( 'past_purchase_transfer', array( __CLASS__, 'render' ) );
		add_action( 'wp_ajax_kdppt_submit', array( __CLASS__, 'submit' ) );
		add_action( 'wp_ajax_nopriv_kdppt_submit', array( __CLASS__, 'submit' ) );
	}

	public static function heading( $text, $tag = 'h2' ) {
		return '' === trim( (string) $text ) ? '' : '<' . $tag . ' class="kdppt-heading">' . esc_html( $text ) . '</' . $tag . '>';
	}

	/**
	 * [past_purchase_transfer heading="..." intro="..."] - an empty value hides that part on this page.
	 */
	public static function render( $atts = array() ) {
		$atts = shortcode_atts( array(
			'heading' => KDPPT_Settings::get( 'form_heading' ),
			'intro'   => KDPPT_Settings::get( 'form_intro' ),
			'align'   => '',
		), $atts, 'past_purchase_transfer' );
		wp_enqueue_style( 'kdppt-form', KDPPT_URL . 'assets/form.css', array(), KDPPT_VERSION );
		wp_enqueue_script( 'pdfjs', 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js', array(), '3.11.174', true );
		wp_enqueue_script( 'kdppt-form', KDPPT_URL . 'assets/form.js', array( 'pdfjs' ), KDPPT_VERSION, true );
		wp_localize_script( 'kdppt-form', 'KDPPT', array(
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'workerSrc'  => 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js',
			'orderRegex' => KDPPT_Settings::get( 'order_regex' ),
			'maxBytes'   => self::MAX_BYTES,
		) );

		$user     = wp_get_current_user();
		$first    = $user->exists() ? $user->first_name : '';
		$last     = $user->exists() ? $user->last_name : '';
		$email    = $user->exists() ? $user->user_email : '';
		$required = 'yes' === KDPPT_Settings::get( 'require_order_no' );

		ob_start();
		?>
		<div class="kdppt<?php echo 'center' === $atts['align'] ? ' kdppt--center' : ''; ?>">
			<?php echo self::heading( $atts['heading'] ); // phpcs:ignore -- escaped. ?>
			<?php if ( '' !== trim( (string) $atts['intro'] ) ) : ?>
				<div class="kdppt-intro"><?php echo wp_kses_post( wpautop( $atts['intro'] ) ); ?></div>
			<?php endif; ?>
			<form class="kdppt-form" enctype="multipart/form-data" novalidate>
				<div class="kdppt-row kdppt-row--half">
					<p>
						<label for="kdppt-first">First name</label>
						<input type="text" id="kdppt-first" name="first_name" autocomplete="given-name" value="<?php echo esc_attr( $first ); ?>" required>
					</p>
					<p>
						<label for="kdppt-last">Last name</label>
						<input type="text" id="kdppt-last" name="last_name" autocomplete="family-name" value="<?php echo esc_attr( $last ); ?>" required>
					</p>
				</div>
				<p>
					<label for="kdppt-email">Email</label>
					<input type="email" id="kdppt-email" name="email" autocomplete="email" value="<?php echo esc_attr( $email ); ?>" required>
					<small>We'll send your download links here. If you already have an account with us, use that email.</small>
				</p>
				<p>
					<label for="kdppt-file">Your receipt</label>
					<input type="file" id="kdppt-file" name="receipt" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/*" required>
					<?php if ( KDPPT_Settings::get( 'upload_help' ) ) : ?><small><?php echo wp_kses_post( KDPPT_Settings::get( 'upload_help' ) ); ?></small><?php endif; ?>
				</p>
				<p>
					<label for="kdppt-order">Order number<?php echo $required ? '' : ' (optional)'; ?></label>
					<input type="text" id="kdppt-order" name="order_no" <?php echo $required ? 'required' : ''; ?>>
					<small>We'll fill this in from your PDF if we can find it. Double-check it matches your receipt.</small>
				</p>
				<p class="kdppt-hp" aria-hidden="true">
					<label for="kdppt-website">Leave this blank</label>
					<input type="text" id="kdppt-website" name="website" tabindex="-1" autocomplete="off">
				</p>
				<input type="hidden" name="receipt_text" value="">
				<input type="hidden" name="action" value="kdppt_submit">
				<div class="kdppt-message" role="alert" hidden></div>
				<p><button type="submit" class="button kdppt-submit"><?php echo esc_html( KDPPT_Settings::get( 'button_text' ) ); ?></button></p>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	protected static function fail( $message ) {
		wp_send_json_error( array( 'message' => $message ) );
	}

	public static function submit() {
		// Bots fill every field.
		if ( ! empty( $_POST['website'] ) ) {
			self::fail( 'Something went wrong. Please try again.' );
		}

		// Rate limit by IP (no nonce on purpose: cached pages break nonces for logged-out visitors).
		$ip     = class_exists( 'WC_Geolocation' ) ? WC_Geolocation::get_ip_address() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		$rl_key = 'kdppt_rl_' . md5( $ip );
		$tries  = (int) get_transient( $rl_key );
		$limit  = max( 1, (int) KDPPT_Settings::get( 'daily_limit' ) );
		if ( $tries >= $limit && ! current_user_can( 'manage_woocommerce' ) ) {
			self::fail( 'You\'ve sent a few receipts already today. Please try again tomorrow or contact us for help.' );
		}

		$first = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
		$last  = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$text  = isset( $_POST['receipt_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['receipt_text'] ) ) : '';
		$text  = substr( $text, 0, 60000 );

		if ( '' === $first || '' === $last ) {
			self::fail( 'Please enter your first and last name.' );
		}
		if ( ! is_email( $email ) ) {
			self::fail( 'Please enter a valid email address.' );
		}
		if ( empty( $_FILES['receipt']['tmp_name'] ) || ! empty( $_FILES['receipt']['error'] ) ) {
			self::fail( 'Please attach your receipt.' );
		}
		if ( (int) $_FILES['receipt']['size'] > self::MAX_BYTES ) {
			self::fail( 'That file is too big. Please upload a file under 8 MB.' );
		}

		$order_no = isset( $_POST['order_no'] ) ? KDPPT_Claims::normalize_order_no( wp_unslash( $_POST['order_no'] ) ) : '';
		if ( '' === $order_no && '' !== $text ) {
			$order_no = KDPPT_Claims::normalize_order_no( KDPPT_Matcher::find_order_number( $text, KDPPT_Settings::get( 'order_regex' ) ) );
		}
		if ( '' === $order_no && 'yes' === KDPPT_Settings::get( 'require_order_no' ) ) {
			self::fail( 'Please enter the order number from your receipt.' );
		}

		$hash = sha1_file( $_FILES['receipt']['tmp_name'] );
		if ( KDPPT_Claims::find_duplicate( $order_no, $hash ) ) {
			self::fail( 'This receipt has already been submitted. If you think that\'s a mistake, contact us and we\'ll sort it out.' );
		}

		set_transient( $rl_key, $tries + 1, DAY_IN_SECONDS );

		$stored = KDPPT_Claims::store_file( $_FILES['receipt'] );
		if ( is_wp_error( $stored ) ) {
			self::fail( $stored->get_error_message() );
		}

		// Match receipt text to products.
		$items = array();
		if ( '' !== $text ) {
			$matcher = KDPPT_Matcher::from_store();
			$ignore  = array_filter( array_map( 'trim', preg_split( '/[,\n]/', (string) KDPPT_Settings::get( 'ignore_words' ) ) ) );
			foreach ( $matcher->match( $text, (int) KDPPT_Settings::get( 'review_threshold' ), $ignore ) as $m ) {
				$items[] = array(
					'product_id'   => (int) $m['product_id'],
					'score'        => (int) $m['score'],
					'source'       => $m['source'],
					'alternatives' => $m['alternatives'],
					'state'        => 'pending',
					'order_id'     => 0,
				);
			}
		}

		$claim_id = KDPPT_Claims::create_claim( array(
			'first_name' => $first,
			'last_name'  => $last,
			'email'      => $email,
			'order_no'   => $order_no,
			'file'       => $stored,
			'file_hash'  => $hash,
			'text'       => $text,
			'ip'         => $ip,
			'items'      => $items,
		) );
		if ( is_wp_error( $claim_id ) ) {
			self::fail( 'We couldn\'t save your claim. Please try again.' );
		}

		// Decide what to grant right now.
		$grant = array();
		if ( 'auto' === KDPPT_Settings::get( 'mode' ) && '' !== $order_no ) {
			$threshold = (int) KDPPT_Settings::get( 'auto_threshold' );
			foreach ( $items as $idx => $item ) {
				if ( $item['score'] >= $threshold ) {
					$grant[ $idx ] = $item['product_id'];
				}
			}
			if ( count( $grant ) > (int) KDPPT_Settings::get( 'max_auto_items' ) ) {
				$grant = array();
			}
		}
		$grant = apply_filters( 'kdppt_auto_grant', $grant, $claim_id, $items );

		$result = null;
		if ( $grant ) {
			$result = KDPPT_Claims::grant( $claim_id, $grant );
			if ( is_wp_error( $result ) ) {
				$result = null;
			}
		}

		$status = KDPPT_Claims::refresh_status( $claim_id );
		if ( 'complete' !== $status ) {
			KDPPT_Claims::notify_admin( $claim_id );
		}

		if ( ! $result ) {
			KDPPT_Claims::notify_customer_received( $claim_id );
			wp_send_json_success( array( 'html' => '<div class="kdppt-result kdppt-result--review">' . self::heading( KDPPT_Settings::get( 'review_heading' ) ) . '<div class="kdppt-text">' . wp_kses_post( wpautop( KDPPT_Settings::get( 'review_message' ) ) ) . '</div></div>' ) );
		}

		list( $order, $user_id, $is_new ) = $result;
		$more = 'partial' === $status;

		// New account: log them in and send them to Woo's normal thank-you page with downloads.
		if ( $is_new && 'yes' === KDPPT_Settings::get( 'login_new_customer' ) && ! is_user_logged_in() ) {
			wc_set_customer_auth_cookie( $user_id );
		}
		if ( get_current_user_id() === (int) $user_id ) {
			$url = $order->get_checkout_order_received_url();
			if ( $more ) {
				$url = add_query_arg( 'kdppt_more', 1, $url );
			}
			wp_send_json_success( array( 'redirect' => $url ) );
		}

		// Existing account we won't log into: show the links right here.
		wp_send_json_success( array( 'html' => self::success_html( $order, $more ) ) );
	}

	public static function success_html( WC_Order $order, $more ) {
		$html  = '<div class="kdppt-result kdppt-result--success">';
		$html .= self::heading( KDPPT_Settings::get( 'success_heading' ) );
		$html .= '<div class="kdppt-text">' . wp_kses_post( wpautop( KDPPT_Settings::get( 'success_message' ) ) ) . '</div>';
		$html .= '<ul class="kdppt-downloads">';
		foreach ( $order->get_downloadable_items() as $d ) {
			$html .= sprintf(
				'<li><a href="%s">%s</a>%s</li>',
				esc_url( $d['download_url'] ),
				esc_html( $d['product_name'] ),
				$d['download_name'] !== $d['product_name'] ? ' <span>(' . esc_html( $d['download_name'] ) . ')</span>' : ''
			);
		}
		$html .= '</ul>';
		$html .= '<p>You already have an account with us, so you can also <a href="' . esc_url( wc_get_account_endpoint_url( 'downloads' ) ) . '">log in</a> and find everything under My Account &gt; Downloads.</p>';
		if ( $more ) {
			$html .= '<div class="kdppt-note">' . wpautop( esc_html( KDPPT_Settings::get( 'partial_message' ) ) ) . '</div>';
		}
		$html .= '</div>';
		return $html;
	}
}
