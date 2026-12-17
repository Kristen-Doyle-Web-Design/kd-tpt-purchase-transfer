<?php
defined( 'ABSPATH' ) || exit;

/**
 * Claim storage, account creation, $0 order creation, and the order/email touches.
 */
class KDPPT_Claims {

	const CPT        = 'kdppt_claim';
	const UPLOAD_DIR = 'kdppt-receipts';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_cpt' ) );

		// Daily receipt cleanup (scheduled here too, since plugin updates don't re-run activation).
		add_action( 'kdppt_daily_cleanup', array( __CLASS__, 'cleanup' ) );
		add_action( 'init', function () {
			if ( ! wp_next_scheduled( 'kdppt_daily_cleanup' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'kdppt_daily_cleanup' );
			}
		} );

		// Email + thank-you page touches for transfer orders.
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email_instructions' ), 5, 4 );
		add_filter( 'woocommerce_email_subject_customer_completed_order', array( __CLASS__, 'email_subject' ), 10, 2 );
		add_filter( 'woocommerce_email_heading_customer_completed_order', array( __CLASS__, 'email_heading' ), 10, 2 );
		add_filter( 'woocommerce_email_enabled_new_order', array( __CLASS__, 'maybe_skip_admin_new_order' ), 10, 2 );
		add_action( 'woocommerce_thankyou_kdppt', array( __CLASS__, 'thankyou_message' ) );
		add_action( 'wp_enqueue_scripts', function () {
			if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
				wp_enqueue_style( 'kdppt-form', KDPPT_URL . 'assets/form.css', array(), KDPPT_VERSION );
			}
		} );
	}

	public static function register_cpt() {
		register_post_type( self::CPT, array(
			'labels'          => array(
				'name'          => 'Purchase Transfer Claims',
				'menu_name'     => 'KD Purchase Transfer',
				'singular_name' => 'Past Purchase Claim',
				'edit_item'     => 'Review Claim',
				'all_items'     => 'KD Purchase Transfer',
				'search_items'  => 'Search Claims',
				'not_found'     => 'No claims yet.',
			),
			'public'          => false,
			'show_ui'         => true,
			'show_in_menu'    => 'woocommerce',
			'supports'        => array( 'title' ),
			'capability_type' => 'post',
			'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
			'map_meta_cap'    => true,
		) );
	}

	/* ---------------------------------------------------------------------
	 * Receipt files (kept private, never in the media library)
	 * ------------------------------------------------------------------- */

	public static function upload_dir() {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . self::UPLOAD_DIR;
	}

	public static function protect_upload_dir() {
		$dir = self::upload_dir();
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php // Silence.\n" );
		}
	}

	/**
	 * Move an uploaded receipt into the private folder under a random name.
	 *
	 * @return string|WP_Error Stored file name.
	 */
	public static function store_file( array $file ) {
		self::protect_upload_dir();
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], self::allowed_mimes() );
		if ( empty( $check['ext'] ) ) {
			return new WP_Error( 'kdppt_type', 'Please upload your receipt as a PDF or an image (JPG or PNG).' );
		}
		$name = gmdate( 'Ymd' ) . '-' . wp_generate_password( 20, false ) . '.' . $check['ext'];
		$dest = self::upload_dir() . '/' . $name;
		$ok   = is_uploaded_file( $file['tmp_name'] ) ? move_uploaded_file( $file['tmp_name'], $dest ) : @rename( $file['tmp_name'], $dest );
		if ( ! $ok ) {
			return new WP_Error( 'kdppt_move', 'We couldn\'t save your receipt. Please try again.' );
		}
		return $name;
	}

	public static function allowed_mimes() {
		return array(
			'pdf'          => 'application/pdf',
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
		);
	}

	/* ---------------------------------------------------------------------
	 * Claims
	 * ------------------------------------------------------------------- */

	public static function normalize_order_no( $no ) {
		return strtoupper( preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $no ) );
	}

	/**
	 * Has this order number (or this exact file) already been used on a claim that wasn't rejected?
	 */
	public static function find_duplicate( $order_no, $file_hash ) {
		$meta = array( 'relation' => 'OR' );
		if ( '' !== $order_no ) {
			$meta[] = array( 'key' => '_kdppt_order_no', 'value' => $order_no );
		}
		if ( '' !== $file_hash ) {
			$meta[] = array( 'key' => '_kdppt_file_hash', 'value' => $file_hash );
		}
		if ( count( $meta ) < 2 ) {
			return 0;
		}
		$found = get_posts( array(
			'post_type'      => self::CPT,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array(
				$meta,
				array( 'key' => '_kdppt_status', 'value' => 'rejected', 'compare' => '!=' ),
			),
		) );
		return $found ? (int) $found[0] : 0;
	}

	public static function create_claim( array $data ) {
		$claim_id = wp_insert_post( array(
			'post_type'   => self::CPT,
			'post_status' => 'publish',
			'post_title'  => trim( $data['first_name'] . ' ' . $data['last_name'] ) . ( $data['order_no'] ? ' - #' . $data['order_no'] : '' ),
		), true );
		if ( is_wp_error( $claim_id ) ) {
			return $claim_id;
		}
		foreach ( array( 'first_name', 'last_name', 'email', 'order_no', 'file', 'file_hash', 'text', 'ip' ) as $key ) {
			update_post_meta( $claim_id, '_kdppt_' . $key, isset( $data[ $key ] ) ? $data[ $key ] : '' );
		}
		update_post_meta( $claim_id, '_kdppt_items', isset( $data['items'] ) ? $data['items'] : array() );
		update_post_meta( $claim_id, '_kdppt_orders', array() );
		update_post_meta( $claim_id, '_kdppt_status', 'review' );
		return $claim_id;
	}

	public static function get( $claim_id, $key ) {
		return get_post_meta( $claim_id, '_kdppt_' . $key, true );
	}

	/**
	 * Recalculate claim status from its items.
	 */
	public static function refresh_status( $claim_id ) {
		if ( 'rejected' === self::get( $claim_id, 'status' ) ) {
			return 'rejected';
		}
		$items   = (array) self::get( $claim_id, 'items' );
		$pending = 0;
		$granted = 0;
		foreach ( $items as $item ) {
			if ( 'pending' === $item['state'] ) {
				$pending++;
			} elseif ( 'granted' === $item['state'] ) {
				$granted++;
			}
		}
		if ( $pending || ! $items ) {
			$status = $granted ? 'partial' : 'review';
		} else {
			$status = $granted ? 'complete' : 'rejected';
		}
		update_post_meta( $claim_id, '_kdppt_status', $status );
		if ( in_array( $status, array( 'complete', 'rejected' ), true ) && 'after_claim' === KDPPT_Settings::get( 'receipt_retention' ) ) {
			self::purge_receipt( $claim_id );
		}
		return $status;
	}

	/* ---------------------------------------------------------------------
	 * Receipt retention
	 * ------------------------------------------------------------------- */

	/**
	 * Delete a claim's receipt file and the text read from it. The claim itself
	 * (name, email, receipt #, products, orders) stays for the redeemed log, and the
	 * file fingerprint stays so the same receipt still can't be reused.
	 */
	public static function purge_receipt( $claim_id ) {
		$name = basename( (string) self::get( $claim_id, 'file' ) );
		if ( $name ) {
			$path = self::upload_dir() . '/' . $name;
			if ( is_file( $path ) ) {
				@unlink( $path );
			}
		}
		if ( $name || '' !== (string) self::get( $claim_id, 'text' ) ) {
			update_post_meta( $claim_id, '_kdppt_file', '' );
			update_post_meta( $claim_id, '_kdppt_text', '' );
			update_post_meta( $claim_id, '_kdppt_receipt_deleted', time() );
		}
	}

	/**
	 * Daily cleanup. Claims still waiting for review always keep their receipt.
	 */
	public static function cleanup() {
		$rule = KDPPT_Settings::get( 'receipt_retention' );
		if ( 'forever' === $rule || ! $rule ) {
			return;
		}
		$args = array(
			'post_type'      => self::CPT,
			'post_status'    => 'any',
			'posts_per_page' => 200,
			'fields'         => 'ids',
			'meta_query'     => array(
				array( 'key' => '_kdppt_status', 'value' => array( 'complete', 'rejected' ), 'compare' => 'IN' ),
				array( 'key' => '_kdppt_file', 'value' => '', 'compare' => '!=' ),
			),
		);
		if ( ctype_digit( (string) $rule ) ) {
			$args['date_query'] = array( array( 'before' => (int) $rule . ' days ago' ) );
		}
		foreach ( get_posts( $args ) as $id ) {
			self::purge_receipt( $id );
		}
	}

	/* ---------------------------------------------------------------------
	 * Accounts and orders
	 * ------------------------------------------------------------------- */

	/**
	 * Find or create the customer account.
	 *
	 * @return array|WP_Error array( user_id, is_new )
	 */
	public static function get_or_create_customer( $email, $first_name, $last_name ) {
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			return array( (int) $user->ID, false );
		}

		// Force Woo to generate the username and password so the New Account email
		// includes a "set your password" link instead of asking us to pick one.
		$yes = function () {
			return 'yes';
		};
		add_filter( 'pre_option_woocommerce_registration_generate_username', $yes );
		add_filter( 'pre_option_woocommerce_registration_generate_password', $yes );
		$user_id = wc_create_new_customer( $email, '', '', array(
			'first_name' => $first_name,
			'last_name'  => $last_name,
		) );
		remove_filter( 'pre_option_woocommerce_registration_generate_username', $yes );
		remove_filter( 'pre_option_woocommerce_registration_generate_password', $yes );

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		update_user_meta( $user_id, 'billing_first_name', $first_name );
		update_user_meta( $user_id, 'billing_last_name', $last_name );
		update_user_meta( $user_id, 'billing_email', $email );
		return array( (int) $user_id, true );
	}

	/**
	 * Create a completed $0 order for the given products. Completing it grants
	 * download access and sends Woo's normal Completed Order email (the receipt).
	 *
	 * @return WC_Order|WP_Error
	 */
	public static function create_order( $claim_id, $user_id, array $product_ids ) {
		$order_no = self::get( $claim_id, 'order_no' );
		$order    = wc_create_order( array(
			'customer_id' => $user_id,
			'created_via' => 'kdppt',
		) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$added = 0;
		foreach ( $product_ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$order->add_product( $product, 1, array( 'subtotal' => 0, 'total' => 0 ) );
			$added++;
		}
		if ( ! $added ) {
			$order->delete( true );
			return new WP_Error( 'kdppt_no_products', 'None of the selected products exist anymore.' );
		}

		$order->set_billing_first_name( self::get( $claim_id, 'first_name' ) );
		$order->set_billing_last_name( self::get( $claim_id, 'last_name' ) );
		$order->set_billing_email( self::get( $claim_id, 'email' ) );
		$order->set_payment_method( 'kdppt' );
		$order->set_payment_method_title( KDPPT_Settings::get( 'payment_title' ) );
		$order->update_meta_data( '_kdppt_claim_id', $claim_id );
		$order->update_meta_data( '_kdppt_receipt_no', $order_no );
		$order->calculate_totals( false );
		$order->save();

		$order_id = $order->get_id();

		// Grant file access before completing so the Completed Order email includes the links.
		self::grant_downloads( $order_id );

		// Reload so the status change doesn't save a stale copy over what was just granted.
		$order = wc_get_order( $order_id );
		$note  = sprintf( 'Past purchase transfer from claim #%d%s.', $claim_id, $order_no ? ' (receipt #' . $order_no . ')' : '' );
		$order->update_status( 'completed', $note );

		// Double-check every file has access, and explain anything that couldn't be granted.
		$problems = self::grant_downloads( $order_id );
		$order    = wc_get_order( $order_id );
		if ( $problems ) {
			$order->add_order_note( "Download access problems:\n- " . implode( "\n- ", $problems ) );
			update_post_meta( $claim_id, '_kdppt_download_problems', array_merge( (array) get_post_meta( $claim_id, '_kdppt_download_problems', true ), $problems ) );
		}

		$orders   = (array) self::get( $claim_id, 'orders' );
		$orders[] = $order->get_id();
		update_post_meta( $claim_id, '_kdppt_orders', array_values( array_unique( $orders ) ) );

		do_action( 'kdppt_order_created', $order, $claim_id );
		return $order;
	}

	/**
	 * Create a download permission for every file on every product in the order
	 * (skipping any that already exist). Works for simple and variation products.
	 *
	 * @return string[] Plain-English problems, e.g. a product with no files attached.
	 */
	public static function grant_downloads( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'Order not found.' );
		}
		$store    = WC_Data_Store::load( 'customer-download' );
		$problems = array();

		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$name    = $item->get_name();
			if ( ! $product || ! $product->exists() ) {
				$problems[] = sprintf( '"%s" no longer exists.', $name );
				continue;
			}
			if ( ! $product->is_downloadable() ) {
				$problems[] = sprintf( '"%s" isn\'t marked Downloadable, so there are no files to give.', $name );
				continue;
			}
			$downloads = $product->get_downloads();
			if ( ! $downloads ) {
				$problems[] = sprintf( '"%s" is Downloadable but has no files attached.', $name );
				continue;
			}
			foreach ( $downloads as $download_id => $download ) {
				if ( method_exists( $download, 'get_enabled' ) && ! $download->get_enabled() ) {
					$problems[] = sprintf( 'A file on "%s" is turned off by WooCommerce, usually because its URL isn\'t in an approved download directory (WooCommerce > Settings > Products > Approved download directories).', $name );
				}
				$existing = $store->get_downloads( array(
					'order_id'    => $order_id,
					'product_id'  => $product->get_id(),
					'download_id' => $download_id,
					'return'      => 'ids',
				) );
				if ( ! $existing ) {
					$ok = wc_downloadable_file_permission( $download_id, $product, $order, $item->get_quantity(), $item );
					if ( ! $ok ) {
						$problems[] = sprintf( 'WooCommerce refused access to a file on "%s".', $name );
					}
				}
			}
		}
		$order->get_data_store()->set_download_permissions_granted( $order, true );
		return array_values( array_unique( $problems ) );
	}

	/**
	 * Grant the given claim items (by index), creating the account if needed.
	 *
	 * @param int   $claim_id
	 * @param array $grant   item index => product_id (product may be swapped by an admin).
	 * @return array|WP_Error array( order, user_id, is_new_user )
	 */
	public static function grant( $claim_id, array $grant, $granted_by = 'Automatic' ) {
		if ( ! $grant ) {
			return new WP_Error( 'kdppt_nothing', 'Nothing to grant.' );
		}
		$customer = self::get_or_create_customer(
			self::get( $claim_id, 'email' ),
			self::get( $claim_id, 'first_name' ),
			self::get( $claim_id, 'last_name' )
		);
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		list( $user_id, $is_new ) = $customer;

		$order = self::create_order( $claim_id, $user_id, array_values( array_unique( array_map( 'intval', $grant ) ) ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$items = (array) self::get( $claim_id, 'items' );
		foreach ( $grant as $idx => $pid ) {
			if ( isset( $items[ $idx ] ) ) {
				$items[ $idx ]['product_id'] = (int) $pid;
				$items[ $idx ]['state']      = 'granted';
				$items[ $idx ]['order_id']   = $order->get_id();
				$items[ $idx ]['granted_by'] = $granted_by;
				$items[ $idx ]['granted_at'] = time();
			}
		}
		update_post_meta( $claim_id, '_kdppt_items', $items );
		update_post_meta( $claim_id, '_kdppt_user_id', $user_id );
		self::refresh_status( $claim_id );

		return array( $order, $user_id, $is_new );
	}

	/* ---------------------------------------------------------------------
	 * Notifications
	 * ------------------------------------------------------------------- */

	public static function notify_admin( $claim_id ) {
		$items   = (array) self::get( $claim_id, 'items' );
		$pending = count( array_filter( $items, function ( $i ) {
			return 'pending' === $i['state'];
		} ) );
		$subject = sprintf( '[%s] Purchase transfer claim needs review: %s', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), get_the_title( $claim_id ) );
		$body    = sprintf(
			"A past purchase claim needs a look.\n\nName: %s %s\nEmail: %s\nReceipt #: %s\nItems waiting: %d\n\nReview it here:\n%s\n",
			self::get( $claim_id, 'first_name' ),
			self::get( $claim_id, 'last_name' ),
			self::get( $claim_id, 'email' ),
			self::get( $claim_id, 'order_no' ) ?: '(none)',
			$pending,
			KDPPT_Admin::review_url( $claim_id )
		);
		wp_mail( KDPPT_Settings::admin_email(), $subject, $body );
	}

	/**
	 * Let the buyer know their receipt arrived and is waiting on a check.
	 */
	public static function notify_customer_received( $claim_id ) {
		$text = KDPPT_Settings::get( 'received_email' );
		if ( ! $text ) {
			return;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		wp_mail(
			self::get( $claim_id, 'email' ),
			sprintf( 'We got your receipt - %s', $site ),
			sprintf( "Hi %s,\n\n%s\n\n%s", self::get( $claim_id, 'first_name' ), wp_strip_all_tags( $text ), $site )
		);
	}

	public static function is_transfer_order( $order ) {
		return $order instanceof WC_Order && $order->get_meta( '_kdppt_claim_id' );
	}

	public static function email_instructions( $order, $sent_to_admin, $plain_text, $email = null ) {
		if ( $sent_to_admin || ! self::is_transfer_order( $order ) ) {
			return;
		}
		if ( $email && 'customer_completed_order' !== $email->id ) {
			return;
		}
		$text = KDPPT_Settings::get( 'email_instructions' );
		if ( ! $text ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . wp_strip_all_tags( $text ) . "\n\n";
		} else {
			echo '<div style="margin-bottom:24px;">' . wp_kses_post( wpautop( $text ) ) . '</div>';
		}
	}

	public static function email_subject( $subject, $order ) {
		if ( self::is_transfer_order( $order ) ) {
			return sprintf( 'Your resources from %s are ready', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		}
		return $subject;
	}

	public static function email_heading( $heading, $order ) {
		return self::is_transfer_order( $order ) ? 'Your resources are ready' : $heading;
	}

	public static function maybe_skip_admin_new_order( $enabled, $order ) {
		if ( $enabled && self::is_transfer_order( $order ) && 'yes' !== KDPPT_Settings::get( 'admin_new_order' ) ) {
			return false;
		}
		return $enabled;
	}

	public static function thankyou_message( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		echo '<div class="kdppt-result kdppt-result--success kdppt-thankyou">';
		echo KDPPT_Form::heading( KDPPT_Settings::get( 'thankyou_heading' ) ); // phpcs:ignore -- escaped.
		echo '<div class="kdppt-text">' . wp_kses_post( wpautop( KDPPT_Settings::get( 'thankyou_message' ) ) ) . '</div>';
		if ( ! empty( $_GET['kdppt_more'] ) ) {
			echo '<div class="kdppt-note">' . wp_kses_post( wpautop( KDPPT_Settings::get( 'partial_message' ) ) ) . '</div>';
		}
		echo '</div>';
	}
}
