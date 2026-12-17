<?php
defined( 'ABSPATH' ) || exit;

class KDPPT_Settings {

	const OPTION = 'kdppt_settings';

	public static function defaults() {
		return array(
			// How claims are handled.
			'mode'               => 'review', // review = every claim waits for approval (start here), auto = grant confident matches right away.
			'receipt_retention'  => 'forever', // forever | after_claim | 30 | 90 days. Deletes the receipt file and its text; the claim log stays.
			'auto_threshold'     => 85,       // Match score (0-100) needed to grant without review.
			'review_threshold'   => 55,       // Lowest score still suggested to the admin.
			'max_auto_items'     => 15,       // Claims with more confident matches than this go to review.
			'require_order_no'   => 'yes',
			'login_new_customer' => 'yes',    // Log newly created accounts in so the order-received page shows downloads.
			'daily_limit'        => 10,       // Claims per IP address per day.
			// First capture group = order number. Must contain a digit so "Order Summary" isn't picked up.
			'order_regex'        => '/(?:order|receipt|invoice|transaction)\s*(?:number|no\.?|id|#)?\s*[:#]?\s*#?\s*((?=[A-Z\-]*\d)[A-Z0-9][A-Z0-9\-]{3,})/i',
			'ignore_words'       => '',       // Comma-separated: shop name, etc. Dropped from receipt text before matching.
			'admin_new_order'    => 'no',    // Send Woo's "New order" admin email for transfer orders.

			// Customer-facing copy.
			'form_heading'       => 'Already bought from us? Claim your resources',
			'review_heading'     => 'We got your receipt!',
			'success_heading'    => 'You\'re all set!',
			'thankyou_heading'   => 'Your resources are ready',
			'success_message'    => 'We added these to your account and emailed you a receipt with the links.',
			'thankyou_message'   => "Everything from your receipt is in your account now, at no charge. Your download links are below, and we emailed you a copy.\n\nNew here? Check your inbox for a separate email to set your password so you can log in anytime.",
			'form_intro'         => 'Bought something from us on another site? Upload your receipt and we\'ll add those resources to a free account here so you can download them anytime.',
			'upload_help'        => 'A PDF works best: go to My Purchases, click View Receipt, and save it as a PDF. A screenshot works too, but takes us longer to check.',
			'button_text'        => 'Claim my resources',
			'review_message'     => 'Thanks! We\'re checking your receipt and will email you as soon as your resources are ready (usually within 2 business days).',
			'received_email'     => "Thanks for sending your receipt! We're checking it now and will email you again as soon as your resources are in your account (usually within 2 business days). That email will have your download links.",
			'partial_message'    => 'A few items on your receipt need a quick check from us. We\'ll email you once they\'re added.',
			'email_instructions' => "Your past purchases are now in your account at no charge. Use the download links below anytime, or log in and go to My Account > Downloads.\n\nNew here? Check your inbox for a separate email to set your password.",
			'admin_email'        => '',       // Blank = site admin email.
			'payment_title'      => 'Past purchase transfer',
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function admin_email() {
		$email = self::get( 'admin_email' );
		return is_email( $email ) ? $email : get_option( 'admin_email' );
	}
}
