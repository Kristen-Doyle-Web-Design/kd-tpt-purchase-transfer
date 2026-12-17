<?php
defined( 'ABSPATH' ) || exit;

/**
 * A payment method that never shows at checkout. It only exists so transfer orders
 * read "Payment via Past purchase transfer" instead of the raw code "kdppt".
 */
class KDPPT_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = 'kdppt';
		$this->method_title       = 'Past purchase transfer';
		$this->method_description = 'Used by KD Purchase Transfer for the $0 orders it creates from claims. It never shows at checkout, so there is nothing to set up here.';
		$this->title              = KDPPT_Settings::get( 'payment_title' );
		$this->has_fields         = false;
		$this->enabled            = 'no';
		$this->supports           = array( 'products' );
		$this->form_fields        = array();
	}

	public function is_available() {
		return false;
	}

	public function process_payment( $order_id ) {
		return array( 'result' => 'failure' );
	}
}

/**
 * Transfer-order touches on the order edit screen.
 */
class KDPPT_Order {

	public static function init() {
		add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
			$gateways[] = 'KDPPT_Gateway';
			return $gateways;
		} );
		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_box' ), 30, 2 );
		}
	}

	protected static function order_from( $obj ) {
		if ( $obj instanceof WC_Order ) {
			return $obj;
		}
		if ( $obj instanceof WP_Post ) {
			return wc_get_order( $obj->ID );
		}
		return null;
	}

	public static function add_box( $screen_id, $obj = null ) {
		$order = self::order_from( $obj );
		if ( ! $order || ! KDPPT_Claims::is_transfer_order( $order ) ) {
			return;
		}
		add_meta_box( 'kdppt_order_files', 'Past purchase files', array( __CLASS__, 'render_box' ), $screen_id, 'side', 'high' );
	}

	/**
	 * Lists the files this buyer can download from this order, straight from Woo's permission records.
	 */
	public static function render_box( $obj ) {
		$order = self::order_from( $obj );
		if ( ! $order ) {
			return;
		}
		$claim_id = (int) $order->get_meta( '_kdppt_claim_id' );
		$rows     = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id() ) );

		if ( ! $rows ) {
			echo '<p style="color:#b32d2e"><strong>No file access found for this order.</strong> Open the claim and use Re-grant file access.</p>';
		} else {
			echo '<ul style="margin:0">';
			foreach ( $rows as $row ) {
				$product = wc_get_product( $row->get_product_id() );
				$name    = $product ? $product->get_name() : 'Deleted product';
				$file    = $product ? $product->get_file( $row->get_download_id() ) : null;
				$expires = $row->get_access_expires();
				$left    = $row->get_downloads_remaining();
				printf(
					'<li style="margin-bottom:10px"><strong>%s</strong>%s<br><small>Downloaded %d %s &middot; %s &middot; %s</small></li>',
					esc_html( $name ),
					$file && $file->get_name() !== $name ? '<br><small>' . esc_html( $file->get_name() ) . '</small>' : '',
					(int) $row->get_download_count(),
					1 === (int) $row->get_download_count() ? 'time' : 'times',
					'' === $left || null === $left ? 'unlimited downloads' : esc_html( $left . ' left' ),
					$expires ? 'expires ' . esc_html( wc_format_datetime( $expires ) ) : 'never expires'
				);
			}
			echo '</ul>';
		}
		if ( $claim_id && get_post( $claim_id ) ) {
			echo '<p style="margin-bottom:0"><a href="' . esc_url( KDPPT_Admin::review_url( $claim_id ) ) . '">Open the claim</a></p>';
		}
	}
}
