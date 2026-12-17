<?php
defined( 'ABSPATH' ) || exit;

class KDPPT_Admin {

	const STATUS_LABELS = array(
		'review'   => 'Needs review',
		'partial'  => 'Partly granted, needs review',
		'complete' => 'Granted',
		'rejected' => 'Rejected',
	);

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'load-post.php', array( __CLASS__, 'redirect_editor' ) );
		add_filter( 'get_edit_post_link', array( __CLASS__, 'edit_link' ), 10, 3 );
		add_filter( 'parent_file', array( __CLASS__, 'menu_highlight' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_highlight' ) );
		add_filter( 'manage_' . KDPPT_Claims::CPT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . KDPPT_Claims::CPT . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'views_edit-' . KDPPT_Claims::CPT, array( __CLASS__, 'views' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_list' ) );
		add_action( 'admin_post_kdppt_decide', array( __CLASS__, 'decide' ) );
		add_action( 'admin_post_kdppt_receipt', array( __CLASS__, 'serve_receipt' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( KDPPT_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu_count' ), 999 );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
		add_filter( 'posts_search', array( __CLASS__, 'search_meta' ), 10, 2 );
		add_action( 'admin_post_kdppt_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_kdppt_create_page', array( __CLASS__, 'create_page' ) );
		add_action( 'admin_head-index.php', array( __CLASS__, 'dashboard_bubble_css' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'review_assets' ), 20 );
		add_action( 'admin_notices', array( __CLASS__, 'completed_email_warning' ) );
	}

	/**
	 * Claims still waiting on a decision, newest first.
	 */
	public static function open_claims( $limit = -1 ) {
		return get_posts( array(
			'post_type'      => KDPPT_Claims::CPT,
			'post_status'    => 'any',
			'posts_per_page' => $limit,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'ASC',
			'meta_query'     => array(
				array( 'key' => '_kdppt_status', 'value' => array( 'review', 'partial' ), 'compare' => 'IN' ),
			),
		) );
	}

	public static function open_count() {
		static $count = null;
		if ( null === $count ) {
			$count = count( self::open_claims() );
		}
		return $count;
	}

	/**
	 * WordPress's own count bubble (same markup as WooCommerce's Orders count).
	 */
	public static function bubble( $count ) {
		$count = (int) $count;
		return '<span class="awaiting-mod update-plugins count-' . $count . '"><span class="processing-count">' . number_format_i18n( $count ) . '</span></span>';
	}

	/**
	 * Outside the side menu WordPress doesn't style the bubble, so match the menu's look in the Dashboard box title.
	 */
	public static function dashboard_bubble_css() {
		echo '<style>#kdppt_open_claims .hndle .awaiting-mod{display:inline-block;box-sizing:border-box;min-width:18px;height:18px;margin:0 0 0 6px;padding:0 5px;border-radius:9px;background:#d63638;color:#fff;font-size:11px;font-weight:400;line-height:18px;text-align:center;vertical-align:middle}</style>';
	}

	public static function open_url() {
		return admin_url( 'edit.php?post_type=' . KDPPT_Claims::CPT . '&kdppt_status=open' );
	}

	/**
	 * Red count bubble on WooCommerce > KD Purchase Transfer, like Woo's Orders count.
	 */
	public static function menu_count() {
		global $submenu;
		if ( empty( $submenu['woocommerce'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$count = self::open_count();
		if ( ! $count ) {
			return;
		}
		foreach ( $submenu['woocommerce'] as $i => $item ) {
			if ( 'edit.php?post_type=' . KDPPT_Claims::CPT === $item[2] ) {
				$submenu['woocommerce'][ $i ][0] .= ' ' . self::bubble( $count );
			}
		}
	}

	/**
	 * Dashboard box listing claims waiting for review. Pinned to the top while any are waiting.
	 */
	public static function dashboard_widget() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$count = self::open_count();
		$title = 'Purchase transfer claims waiting for review' . ( $count ? ' ' . self::bubble( $count ) : '' );
		wp_add_dashboard_widget( 'kdppt_open_claims', $title, array( __CLASS__, 'render_dashboard_widget' ) );

		if ( $count ) {
			global $wp_meta_boxes;
			$normal = $wp_meta_boxes['dashboard']['normal']['core'];
			$mine   = array( 'kdppt_open_claims' => $normal['kdppt_open_claims'] );
			unset( $normal['kdppt_open_claims'] );
			$wp_meta_boxes['dashboard']['normal']['core'] = array_merge( $mine, $normal );
		}
	}

	public static function render_dashboard_widget() {
		$ids = self::open_claims( 10 );
		if ( ! $ids ) {
			echo '<p>Nothing waiting. New claims that need a look will show up here.</p>';
			return;
		}
		echo '<table class="widefat striped" style="border:0"><thead><tr><th>Buyer</th><th>Receipt #</th><th>Waiting</th><th>Sent</th><th></th></tr></thead><tbody>';
		foreach ( $ids as $id ) {
			$items   = (array) KDPPT_Claims::get( $id, 'items' );
			$pending = count( array_filter( $items, function ( $i ) {
				return is_array( $i ) && 'pending' === $i['state'];
			} ) );
			printf(
				'<tr><td>%s<br><small>%s</small></td><td>%s</td><td>%s</td><td>%s ago</td><td><a class="button button-small" href="%s">Review</a></td></tr>',
				esc_html( trim( KDPPT_Claims::get( $id, 'first_name' ) . ' ' . KDPPT_Claims::get( $id, 'last_name' ) ) ),
				esc_html( KDPPT_Claims::get( $id, 'email' ) ),
				esc_html( KDPPT_Claims::get( $id, 'order_no' ) ?: '-' ),
				$pending ? (int) $pending . ' item' . ( 1 === $pending ? '' : 's' ) : 'needs products',
				esc_html( human_time_diff( get_post_time( 'U', true, $id ), time() ) ),
				esc_url( self::review_url( $id ) )
			);
		}
		echo '</tbody></table>';
		$count = self::open_count();
		printf( '<p style="margin-bottom:0"><a href="%s">%s</a></p>', esc_url( self::open_url() ), $count > 10 ? 'See all ' . (int) $count . ' waiting' : 'Open the review list' );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::settings_url() ) . '">Settings</a>', '<a href="' . esc_url( admin_url( 'edit.php?post_type=' . KDPPT_Claims::CPT ) ) . '">Claims</a>' );
		return $links;
	}

	public static function menu() {
		// Hidden page: reached from the Settings button on the KD Purchase Transfer screen.
		add_submenu_page( 'options.php', 'KD Purchase Transfer Settings', 'KD Purchase Transfer Settings', 'manage_woocommerce', 'kdppt-settings', array( __CLASS__, 'settings_page' ) );
		add_submenu_page( 'options.php', 'Review Claim', 'Review Claim', 'manage_woocommerce', 'kdppt-review', array( __CLASS__, 'review_page' ) );
	}

	public static function settings_url() {
		return admin_url( 'options.php?page=kdppt-settings' );
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------- */

	public static function register_settings() {
		register_setting( 'kdppt', KDPPT_Settings::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $input ) {
		$d   = KDPPT_Settings::defaults();
		$out = array();
		$out['mode']               = ( isset( $input['mode'] ) && 'auto' === $input['mode'] ) ? 'auto' : 'review';
		$out['receipt_retention']  = ( isset( $input['receipt_retention'] ) && in_array( $input['receipt_retention'], array( 'forever', 'after_claim', '30', '90' ), true ) ) ? $input['receipt_retention'] : 'forever';
		$out['auto_threshold']     = isset( $input['auto_threshold'] ) ? min( 100, max( 1, (int) $input['auto_threshold'] ) ) : $d['auto_threshold'];
		$out['review_threshold']   = isset( $input['review_threshold'] ) ? min( 100, max( 1, (int) $input['review_threshold'] ) ) : $d['review_threshold'];
		$out['max_auto_items']     = isset( $input['max_auto_items'] ) ? max( 1, (int) $input['max_auto_items'] ) : $d['max_auto_items'];
		$out['daily_limit']        = isset( $input['daily_limit'] ) ? max( 1, (int) $input['daily_limit'] ) : $d['daily_limit'];
		foreach ( array( 'require_order_no', 'login_new_customer', 'admin_new_order' ) as $key ) {
			$out[ $key ] = empty( $input[ $key ] ) ? 'no' : 'yes';
		}
		$regex = isset( $input['order_regex'] ) ? trim( wp_unslash( $input['order_regex'] ) ) : '';
		$out['order_regex'] = ( '' !== $regex && false !== @preg_match( $regex, '' ) ) ? $regex : $d['order_regex'];
		foreach ( array( 'button_text', 'upload_help', 'payment_title', 'ignore_words', 'form_heading', 'review_heading', 'success_heading', 'thankyou_heading' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? sanitize_text_field( $input[ $key ] ) : $d[ $key ];
		}
		foreach ( array( 'form_intro', 'review_message', 'received_email', 'partial_message', 'email_instructions', 'success_message', 'thankyou_message' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? wp_kses_post( $input[ $key ] ) : $d[ $key ];
		}
		$out['admin_email'] = isset( $input['admin_email'] ) ? sanitize_email( $input['admin_email'] ) : '';
		return $out;
	}

	public static function settings_page() {
		$s    = KDPPT_Settings::all();
		$name = KDPPT_Settings::OPTION;
		$text = function ( $key, $type = 'text', $attrs = '' ) use ( $s, $name ) {
			printf( '<input type="%s" name="%s[%s]" value="%s" class="regular-text" %s>', esc_attr( $type ), esc_attr( $name ), esc_attr( $key ), esc_attr( $s[ $key ] ), $attrs ); // phpcs:ignore
		};
		$area = function ( $key ) use ( $s, $name ) {
			printf( '<textarea name="%s[%s]" rows="4" class="large-text">%s</textarea>', esc_attr( $name ), esc_attr( $key ), esc_textarea( $s[ $key ] ) );
		};
		$check = function ( $key, $label ) use ( $s, $name ) {
			printf( '<label><input type="checkbox" name="%s[%s]" value="yes" %s> %s</label>', esc_attr( $name ), esc_attr( $key ), checked( $s[ $key ], 'yes', false ), esc_html( $label ) );
		};
		?>
		<div class="wrap">
			<h1>KD Purchase Transfer Settings</h1>
			<p><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . KDPPT_Claims::CPT ) ); ?>">&larr; Back to claims</a></p>
			<?php $page = self::claim_page(); ?>
			<div style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #2271b1;padding:12px 16px;margin:16px 0;max-width:900px">
				<h2 style="margin:0 0 6px">Claim page</h2>
				<?php if ( $page ) : ?>
					<p style="margin:0 0 10px">Your claim page is <strong><?php echo esc_html( get_the_title( $page ) ); ?></strong> (<?php echo esc_html( 'publish' === $page->post_status ? 'published' : $page->post_status ); ?>)<?php if ( 'publish' === $page->post_status ) : ?> at <a href="<?php echo esc_url( get_permalink( $page ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( get_permalink( $page ) ); ?></a><?php endif; ?>.</p>
					<p style="margin:0"><a class="button button-primary" href="<?php echo esc_url( get_edit_post_link( $page->ID, 'raw' ) ); ?>">Edit claim page</a></p>
				<?php else : ?>
					<p style="margin:0 0 10px">Makes a private page called "Claim Past Purchases" with the form centered on it, then opens it. Only logged-in admins can see a private page, so you can test it before you publish it for buyers.</p>
					<p style="margin:0"><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kdppt_create_page' ), 'kdppt_create_page' ) ); ?>">Create claim page</a></p>
				<?php endif; ?>
				<p class="description" style="margin:10px 0 0">Or add <code>[past_purchase_transfer]</code> to any page yourself. Add <code>align="center"</code> to center it.</p>
			</div>
			<form method="post" action="options.php">
				<?php settings_fields( 'kdppt' ); ?>
				<h2>Approvals</h2>
				<table class="form-table" role="presentation">
					<tr><th>Approving claims</th><td>
						<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[mode]" value="review" <?php checked( $s['mode'], 'review' ); ?>> <strong>I'll approve every claim myself</strong></label>
						<p class="description" style="margin:2px 0 10px 24px">Nothing is granted until you click Grant. Best while you're testing, or if you want to see every claim.</p>
						<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[mode]" value="auto" <?php checked( $s['mode'], 'auto' ); ?>> <strong>Auto-approve confident matches</strong></label>
						<p class="description" style="margin:2px 0 0 24px">Products that score at or above the auto-grant score below are granted right away. Everything else still comes to you for review.</p>
					</td></tr>
					<tr><th>Auto-grant score</th><td><?php $text( 'auto_threshold', 'number', 'min="1" max="100" style="width:6em"' ); ?><p class="description">0-100. Matches at or above this are granted without review. 85 is a safe start. Exact SKU matches score 100.</p></td></tr>
					<tr><th>Suggest score</th><td><?php $text( 'review_threshold', 'number', 'min="1" max="100" style="width:6em"' ); ?><p class="description">Weaker matches down to this score show up as suggestions in the review screen.</p></td></tr>
					<tr><th>Max auto-granted items</th><td><?php $text( 'max_auto_items', 'number', 'min="1" style="width:6em"' ); ?><p class="description">Receipts with more confident matches than this go to review instead.</p></td></tr>
					<tr><th>Order number</th><td><?php $check( 'require_order_no', 'Require an order number (each one can only be used once)' ); ?></td></tr>
					<tr><th>Order number pattern</th><td><?php $text( 'order_regex', 'text', 'class="large-text code"' ); ?><p class="description">PHP regex used to spot the order number in the PDF. The first capture group is the number.</p></td></tr>
					<tr><th>Words to ignore</th><td><?php $text( 'ignore_words' ); ?><p class="description">Comma-separated. Your shop name and anything else printed next to every item on the receipt.</p></td></tr>
					<tr><th>Claims per day</th><td><?php $text( 'daily_limit', 'number', 'min="1" style="width:6em"' ); ?><p class="description">Per visitor IP address.</p></td></tr>
					<tr><th>New customers</th><td><?php $check( 'login_new_customer', 'Log new accounts in and send them to the order thank-you page with their downloads' ); ?></td></tr>
					<tr><th>Review emails go to</th><td><?php $text( 'admin_email', 'email' ); ?><p class="description">Blank uses <?php echo esc_html( get_option( 'admin_email' ) ); ?>.</p></td></tr>
					<tr><th>Admin order emails</th><td><?php $check( 'admin_new_order', 'Also send WooCommerce\'s "New order" admin email for each transfer order' ); ?></td></tr>
				</table>
				<h2>Receipt privacy</h2>
				<table class="form-table" role="presentation">
					<tr><th>Keep uploaded receipts</th><td>
						<?php
						$ret = array(
							'forever'     => array( 'Keep them', 'Receipts stay on the site until you delete the claim.' ),
							'after_claim' => array( 'Delete once the claim is finished', 'Deleted as soon as a claim is fully granted or rejected.' ),
							'30'          => array( 'Delete after 30 days', 'Finished claims lose their receipt 30 days after they were sent.' ),
							'90'          => array( 'Delete after 90 days', 'Finished claims lose their receipt 90 days after they were sent.' ),
						);
						foreach ( $ret as $val => $r ) {
							printf(
								'<label><input type="radio" name="%s[receipt_retention]" value="%s" %s> <strong>%s</strong></label><p class="description" style="margin:2px 0 10px 24px">%s</p>',
								esc_attr( $name ), esc_attr( $val ), checked( $s['receipt_retention'], $val, false ), esc_html( $r[0] ), esc_html( $r[1] )
							);
						}
						?>
						<p class="description">Deleting removes the receipt file and the text read from it. The claim log stays (name, email, receipt #, products, orders), so you can still check for abuse, and a deleted receipt still can't be used twice. Claims waiting for review always keep their receipt. Cleanup runs once a day.</p>
					</td></tr>
				</table>

				<p class="description" style="margin-top:2em">Text boxes accept simple formatting: blank lines make paragraphs, and &lt;strong&gt;, &lt;em&gt; and links work. Leave a heading blank to hide it.</p>

				<h2>The form</h2>
				<table class="form-table" role="presentation">
					<tr><th>Heading</th><td><?php $text( 'form_heading' ); ?></td></tr>
					<tr><th>Text</th><td><?php $area( 'form_intro' ); ?><p class="description">Override either one on a page: <code>[past_purchase_transfer heading="..." intro="..."]</code>. An empty value hides it there.</p></td></tr>
					<tr><th>Upload help</th><td><?php $area( 'upload_help' ); ?><p class="description">Shown under the receipt upload box.</p></td></tr>
					<tr><th>Button</th><td><?php $text( 'button_text' ); ?></td></tr>
				</table>

				<h2>After sending: needs review</h2>
				<table class="form-table" role="presentation">
					<tr><th>Heading</th><td><?php $text( 'review_heading' ); ?></td></tr>
					<tr><th>Text</th><td><?php $area( 'review_message' ); ?><p class="description">Replaces the form when nothing could be granted right away.</p></td></tr>
				</table>

				<h2>After sending: existing customer, granted</h2>
				<table class="form-table" role="presentation">
					<tr><th>Heading</th><td><?php $text( 'success_heading' ); ?></td></tr>
					<tr><th>Text</th><td><?php $area( 'success_message' ); ?><p class="description">Replaces the form. Their download links show under this text.</p></td></tr>
				</table>

				<h2>Order thank-you page: new customer, granted</h2>
				<table class="form-table" role="presentation">
					<tr><th>Heading</th><td><?php $text( 'thankyou_heading' ); ?></td></tr>
					<tr><th>Text</th><td><?php $area( 'thankyou_message' ); ?><p class="description">Shows above Woo's order details and download links.</p></td></tr>
				</table>

				<h2>Some items still need review</h2>
				<table class="form-table" role="presentation">
					<tr><th>Text</th><td><?php $area( 'partial_message' ); ?><p class="description">Added under the success or thank-you text when part of a receipt is still waiting.</p></td></tr>
				</table>

				<h2>Emails to the buyer</h2>
				<table class="form-table" role="presentation">
					<tr><th>Receipt received</th><td><?php $area( 'received_email' ); ?><p class="description">Sent when their claim goes to review. Leave blank to skip.</p></td></tr>
					<tr><th>Access instructions</th><td><?php $area( 'email_instructions' ); ?><p class="description">Added to Woo's Completed Order email for transfer orders.</p></td></tr>
					<tr><th>Payment method label</th><td><?php $text( 'payment_title' ); ?><p class="description">Shows on the order and the receipt email.</p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Claims list
	 * ------------------------------------------------------------------- */

	public static function columns( $cols ) {
		return array(
			'cb'            => $cols['cb'],
			'title'         => 'Claim',
			'kdppt_email'   => 'Email / IP',
			'kdppt_receipt' => 'Receipt #',
			'kdppt_items'   => 'Items',
			'kdppt_orders'  => 'Orders',
			'kdppt_status'  => 'Status',
			'kdppt_flags'   => 'Flags',
			'date'          => 'Submitted',
		);
	}

	public static function column( $col, $post_id ) {
		if ( 'kdppt_email' === $col ) {
			echo esc_html( KDPPT_Claims::get( $post_id, 'email' ) );
			$ip = KDPPT_Claims::get( $post_id, 'ip' );
			if ( $ip ) {
				echo '<br><small style="color:#646970">' . esc_html( $ip ) . '</small>';
			}
		} elseif ( 'kdppt_receipt' === $col ) {
			echo esc_html( KDPPT_Claims::get( $post_id, 'order_no' ) ?: '-' );
		} elseif ( 'kdppt_orders' === $col ) {
			$links = array();
			foreach ( (array) KDPPT_Claims::get( $post_id, 'orders' ) as $oid ) {
				$o = $oid ? wc_get_order( $oid ) : false;
				if ( $o ) {
					$links[] = '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a>';
				}
			}
			echo $links ? implode( ', ', $links ) : '-'; // phpcs:ignore -- escaped above.
		} elseif ( 'kdppt_flags' === $col ) {
			$flags = self::flags( $post_id );
			echo $flags ? '<span style="color:#b32d2e">' . implode( '<br>', array_map( 'esc_html', $flags ) ) . '</span>' : '-'; // phpcs:ignore
		} elseif ( 'kdppt_items' === $col ) {
			$items  = (array) KDPPT_Claims::get( $post_id, 'items' );
			$counts = array( 'granted' => 0, 'pending' => 0, 'rejected' => 0 );
			foreach ( $items as $i ) {
				$counts[ $i['state'] ]++;
			}
			printf( '%d granted, %d waiting', (int) $counts['granted'], (int) $counts['pending'] );
		} elseif ( 'kdppt_status' === $col ) {
			$status = KDPPT_Claims::get( $post_id, 'status' );
			$label  = isset( self::STATUS_LABELS[ $status ] ) ? self::STATUS_LABELS[ $status ] : $status;
			$style  = in_array( $status, array( 'review', 'partial' ), true ) ? 'color:#b32d2e;font-weight:600' : '';
			printf( '<span style="%s">%s</span>', esc_attr( $style ), esc_html( $label ) );
		}
	}

	public static function views( $views ) {
		$base    = admin_url( 'edit.php?post_type=' . KDPPT_Claims::CPT );
		$current = isset( $_GET['kdppt_status'] ) ? sanitize_key( $_GET['kdppt_status'] ) : '';
		$views['kdppt_settings'] = '<a href="' . esc_url( self::settings_url() ) . '">Settings</a>';
		$views['kdppt_open'] = sprintf(
			'<a href="%s"%s>Needs review</a>',
			esc_url( add_query_arg( 'kdppt_status', 'open', $base ) ),
			'open' === $current ? ' class="current"' : ''
		);
		$views['kdppt_redeemed'] = sprintf(
			'<a href="%s"%s>Redeemed</a>',
			esc_url( add_query_arg( 'kdppt_status', 'redeemed', $base ) ),
			'redeemed' === $current ? ' class="current"' : ''
		);
		$views['kdppt_export'] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kdppt_export' ), 'kdppt_export' ) ) . '">Download redeemed log (CSV)</a>';
		return $views;
	}

	/**
	 * Abuse hints for one claim: the same IP behind several emails, the same person
	 * sending lots of receipts, or a claim whose products were already claimed by other people.
	 */
	public static function flags( $claim_id ) {
		$flags = array();
		$email = KDPPT_Claims::get( $claim_id, 'email' );
		$ip    = KDPPT_Claims::get( $claim_id, 'ip' );

		if ( $ip ) {
			$emails = array();
			foreach ( self::claims_where( '_kdppt_ip', $ip ) as $id ) {
				$emails[ strtolower( KDPPT_Claims::get( $id, 'email' ) ) ] = true;
			}
			if ( count( $emails ) > 1 ) {
				$flags[] = sprintf( 'IP used by %d emails', count( $emails ) );
			}
		}
		if ( $email ) {
			$n = count( self::claims_where( '_kdppt_email', $email ) );
			if ( $n > 2 ) {
				$flags[] = sprintf( '%d claims from this email', $n );
			}
		}
		return $flags;
	}

	protected static function claims_where( $key, $value ) {
		static $cache = array();
		$k = $key . '|' . strtolower( $value );
		if ( ! isset( $cache[ $k ] ) ) {
			$cache[ $k ] = get_posts( array(
				'post_type'      => KDPPT_Claims::CPT,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array( array( 'key' => $key, 'value' => $value ) ),
			) );
		}
		return $cache[ $k ];
	}

	/**
	 * Let the claims search box find email, IP, and receipt numbers too.
	 */
	public static function search_meta( $search, $query ) {
		global $wpdb;
		if ( ! is_admin() || ! $query->is_main_query() || KDPPT_Claims::CPT !== $query->get( 'post_type' ) ) {
			return $search;
		}
		$term = $query->get( 's' );
		if ( '' === (string) $term || '' === $search ) {
			return $search;
		}
		$like = '%' . $wpdb->esc_like( $term ) . '%';
		$sub  = $wpdb->prepare(
			"{$wpdb->posts}.ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_kdppt_email','_kdppt_ip','_kdppt_order_no') AND meta_value LIKE %s ) OR ",
			$like
		);
		return preg_replace( '/^\s*AND\s*\(/', ' AND ( ' . $sub, $search, 1 );
	}

	/**
	 * CSV of every granted item: one row per product.
	 */
	public static function export() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'kdppt_export' ) ) {
			wp_die( 'Not allowed.' );
		}
		$ids = get_posts( array(
			'post_type'      => KDPPT_Claims::CPT,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
		) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="redeemed-past-purchases-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Claim date', 'Name', 'Email', 'IP', 'Receipt #', 'Product', 'Order #', 'Granted by', 'Flags' ) );
		foreach ( $ids as $id ) {
			$flags = implode( '; ', self::flags( $id ) );
			foreach ( (array) KDPPT_Claims::get( $id, 'items' ) as $item ) {
				if ( ! is_array( $item ) || 'granted' !== $item['state'] ) {
					continue;
				}
				$order = ! empty( $item['order_id'] ) ? wc_get_order( $item['order_id'] ) : false;
				fputcsv( $out, array(
					get_the_date( 'Y-m-d H:i', $id ),
					trim( KDPPT_Claims::get( $id, 'first_name' ) . ' ' . KDPPT_Claims::get( $id, 'last_name' ) ),
					KDPPT_Claims::get( $id, 'email' ),
					KDPPT_Claims::get( $id, 'ip' ),
					KDPPT_Claims::get( $id, 'order_no' ),
					html_entity_decode( get_the_title( $item['product_id'] ), ENT_QUOTES, 'UTF-8' ),
					$order ? $order->get_order_number() : '',
					isset( $item['granted_by'] ) ? $item['granted_by'] : '',
					$flags,
				) );
			}
		}
		fclose( $out );
		exit;
	}

	public static function filter_list( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || KDPPT_Claims::CPT !== $query->get( 'post_type' ) ) {
			return;
		}
		$filter = isset( $_GET['kdppt_status'] ) ? sanitize_key( $_GET['kdppt_status'] ) : '';
		if ( 'open' === $filter ) {
			$query->set( 'meta_query', array(
				array( 'key' => '_kdppt_status', 'value' => array( 'review', 'partial' ), 'compare' => 'IN' ),
			) );
		} elseif ( 'redeemed' === $filter ) {
			$query->set( 'meta_query', array(
				array( 'key' => '_kdppt_status', 'value' => array( 'complete', 'partial' ), 'compare' => 'IN' ),
			) );
		}
	}

	/* ---------------------------------------------------------------------
	 * Review screen
	 * ------------------------------------------------------------------- */

	/**
	 * The page holding the claim form: the one this button made, or any page using the shortcode.
	 */
	public static function claim_page() {
		$id = (int) get_option( 'kdppt_page_id' );
		if ( $id ) {
			$page = get_post( $id );
			if ( $page && 'trash' !== $page->post_status && has_shortcode( $page->post_content, 'past_purchase_transfer' ) ) {
				return $page;
			}
		}
		$found = get_posts( array(
			'post_type'      => 'page',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			's'              => '[past_purchase_transfer',
			'posts_per_page' => 1,
		) );
		if ( $found ) {
			update_option( 'kdppt_page_id', $found[0]->ID, false );
			return $found[0];
		}
		return null;
	}

	public static function create_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_pages' ) || ! check_admin_referer( 'kdppt_create_page' ) ) {
			wp_die( 'Not allowed.' );
		}
		$page = self::claim_page();
		if ( ! $page ) {
			$id = wp_insert_post( array(
				'post_type'    => 'page',
				'post_status'  => 'private',
				'post_title'   => 'Claim Past Purchases',
				'post_content' => "<!-- wp:shortcode -->\n[past_purchase_transfer align=\"center\"]\n<!-- /wp:shortcode -->",
			), true );
			if ( is_wp_error( $id ) ) {
				wp_die( esc_html( $id->get_error_message() ) );
			}
			update_option( 'kdppt_page_id', $id, false );
			$page = get_post( $id );
		}
		wp_safe_redirect( get_edit_post_link( $page->ID, 'raw' ) );
		exit;
	}

	public static function review_url( $claim_id ) {
		return admin_url( 'options.php?page=kdppt-review&claim=' . (int) $claim_id );
	}

	public static function list_url() {
		return admin_url( 'edit.php?post_type=' . KDPPT_Claims::CPT );
	}

	/**
	 * Claims open on their own review page, never the post editor.
	 */
	public static function redirect_editor() {
		$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( $id && KDPPT_Claims::CPT === get_post_type( $id ) ) {
			wp_safe_redirect( self::review_url( $id ) );
			exit;
		}
	}

	public static function edit_link( $link, $post_id, $context ) {
		if ( KDPPT_Claims::CPT !== get_post_type( $post_id ) ) {
			return $link;
		}
		$url = self::review_url( $post_id );
		return 'display' === $context ? str_replace( '&', '&amp;', $url ) : $url;
	}

	protected static function on_our_page() {
		return isset( $_GET['page'] ) && in_array( $_GET['page'], array( 'kdppt-review', 'kdppt-settings' ), true );
	}

	public static function menu_highlight( $parent ) {
		return self::on_our_page() ? 'woocommerce' : $parent;
	}

	public static function submenu_highlight( $sub ) {
		return self::on_our_page() ? 'edit.php?post_type=' . KDPPT_Claims::CPT : $sub;
	}

	public static function review_page() {
		$id   = isset( $_GET['claim'] ) ? absint( $_GET['claim'] ) : 0;
		$post = $id ? get_post( $id ) : null;
		echo '<div class="wrap">';
		echo '<p><a href="' . esc_url( self::list_url() ) . '">&larr; All claims</a></p>';
		if ( ! $post || KDPPT_Claims::CPT !== $post->post_type ) {
			echo '<h1>Claim not found</h1></div>';
			return;
		}
		echo '<h1>Review: ' . esc_html( get_the_title( $post ) ) . '</h1>';
		echo '<div style="display:grid;grid-template-columns:minmax(0,1fr) 260px;gap:20px;align-items:start;margin-top:16px">';
		echo '<div class="postbox" style="padding:4px 16px 16px">';
		self::review_box( $post );
		echo '</div><div class="postbox" style="padding:4px 16px 16px"><h2 style="padding:0;font-size:14px">Receipt</h2>';
		self::receipt_box( $post );
		echo '</div></div>';
		echo '<div class="postbox" style="padding:4px 16px 16px"><h2 style="padding:0;font-size:14px">Text read from the receipt</h2>';
		self::text_box( $post );
		echo '</div></div>';
	}

	protected static function product_options() {
		static $options = null;
		if ( null === $options ) {
			$options = array();
			$ids     = get_posts( array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			) );
			foreach ( $ids as $id ) {
				$options[ $id ] = get_the_title( $id );
			}
		}
		return $options;
	}

	protected static function product_select( $name, $selected, $priority = array() ) {
		$html = '<select name="' . esc_attr( $name ) . '" class="kdppt-product wc-enhanced-select" data-placeholder="Type to search products..." data-allow_clear="true" style="max-width:100%;width:100%">';
		$html .= '<option value=""></option>';
		if ( $priority ) {
			$html .= '<optgroup label="Suggested">';
			foreach ( $priority as $id => $score ) {
				$html .= sprintf( '<option value="%d" %s>%s (%d)</option>', $id, selected( $selected, $id, false ), esc_html( get_the_title( $id ) ), $score );
			}
			$html .= '</optgroup><optgroup label="All products">';
		}
		foreach ( self::product_options() as $id => $title ) {
			$html .= sprintf( '<option value="%d" %s>%s</option>', $id, ( ! isset( $priority[ $id ] ) ) ? selected( $selected, $id, false ) : '', esc_html( $title ) );
		}
		$html .= $priority ? '</optgroup>' : '';
		return $html . '</select>';
	}

	public static function review_box( $post ) {
		$id     = $post->ID;
		$items  = (array) KDPPT_Claims::get( $id, 'items' );
		$status = KDPPT_Claims::get( $id, 'status' );
		$orders = (array) KDPPT_Claims::get( $id, 'orders' );
		$open   = in_array( $status, array( 'review', 'partial' ), true );
		$user   = get_user_by( 'email', KDPPT_Claims::get( $id, 'email' ) );
		?>
		<p>
			<strong><?php echo esc_html( KDPPT_Claims::get( $id, 'first_name' ) . ' ' . KDPPT_Claims::get( $id, 'last_name' ) ); ?></strong>
			&lt;<?php echo esc_html( KDPPT_Claims::get( $id, 'email' ) ); ?>&gt;
			<?php echo $user ? '(existing customer)' : '(no account yet, one will be created on approval)'; ?><br>
			Receipt #: <strong><?php echo esc_html( KDPPT_Claims::get( $id, 'order_no' ) ?: 'none given' ); ?></strong>
			&nbsp;|&nbsp; Status: <strong><?php echo esc_html( isset( self::STATUS_LABELS[ $status ] ) ? self::STATUS_LABELS[ $status ] : $status ); ?></strong>
			<?php foreach ( $orders as $oid ) : $o = wc_get_order( $oid ); if ( $o ) : ?>
				&nbsp;|&nbsp; <a href="<?php echo esc_url( $o->get_edit_order_url() ); ?>">Order #<?php echo esc_html( $o->get_order_number() ); ?></a>
			<?php endif; endforeach; ?>
		</p>

		<?php $problems = (array) get_post_meta( $id, '_kdppt_download_problems', true ); $problems = array_filter( $problems ); ?>
		<?php if ( $problems ) : ?>
			<div class="notice notice-error inline"><p><strong>The order was created, but some files couldn't be given:</strong></p><ul style="list-style:disc;margin-left:1.5em">
				<?php foreach ( $problems as $p ) : ?><li><?php echo esc_html( $p ); ?></li><?php endforeach; ?>
			</ul><p>Fix the product, then open the order and use "Grant access" in the Downloadable product permissions box.</p></div>
		<?php endif; ?>

		<?php if ( ! $items && '' === trim( (string) KDPPT_Claims::get( $id, 'text' ) ) ) : ?>
			<p><em>No text could be read from this receipt (likely an image). Open the receipt and add the products below.</em></p>
		<?php elseif ( ! $items ) : ?>
			<p><em>No products on this receipt matched the store. Check the receipt and add any products below.</em></p>
		<?php endif; ?>

		<?php if ( $open ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="if(this.dataset.sent){return false;}this.dataset.sent=1;">
			<?php wp_nonce_field( 'kdppt_decide_' . $id ); ?>
			<input type="hidden" name="action" value="kdppt_decide">
			<input type="hidden" name="claim_id" value="<?php echo (int) $id; ?>">
		<?php endif; ?>

		<table class="widefat striped kdppt-review" style="margin-top:12px">
			<thead><tr><th style="width:70px">Grant</th><th style="width:38%">On the receipt</th><th>Store product</th><th style="width:60px">Score</th><th style="width:90px">Status</th></tr></thead>
			<tbody>
			<?php foreach ( $items as $idx => $item ) : ?>
				<tr>
					<td>
						<?php if ( $open && 'pending' === $item['state'] ) : ?>
							<input type="checkbox" name="grant[<?php echo (int) $idx; ?>]" value="1" <?php checked( $item['score'] >= 70 ); ?>>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $item['source'] ); ?></td>
					<td>
						<?php
						if ( $open && 'pending' === $item['state'] ) {
							$priority = array( $item['product_id'] => $item['score'] ) + (array) $item['alternatives'];
							echo self::product_select( 'product[' . (int) $idx . ']', $item['product_id'], $priority ); // phpcs:ignore -- escaped inside.
						} else {
							echo esc_html( get_the_title( $item['product_id'] ) );
						}
						?>
					</td>
					<td><?php echo (int) $item['score']; ?></td>
					<td><?php echo esc_html( ucfirst( $item['state'] ) ); ?><?php if ( ! empty( $item['granted_by'] ) ) : ?><br><small><?php echo esc_html( $item['granted_by'] . ( ! empty( $item['granted_at'] ) ? ', ' . wp_date( 'M j, Y', $item['granted_at'] ) : '' ) ); ?></small><?php endif; ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( $open ) : ?>
				<?php for ( $i = 0; $i < 3; $i++ ) : ?>
				<tr>
					<td><input type="checkbox" name="extra_grant[<?php echo (int) $i; ?>]" value="1"></td>
					<td><em>Add a product that wasn't matched</em></td>
					<td><?php echo self::product_select( 'extra[' . (int) $i . ']', 0 ); // phpcs:ignore ?></td>
					<td></td><td></td>
				</tr>
				<?php endfor; ?>
			<?php endif; ?>
			</tbody>
		</table>

		<?php if ( $open ) : ?>
			<p style="margin-top:16px">
				<button type="submit" name="decision" value="approve" class="button button-primary">Grant checked products</button>
				<button type="submit" name="decision" value="reject" class="button" onclick="return confirm('Reject the remaining items on this claim?');">Reject remaining</button>
			</p>
			<p>
				<label for="kdppt-reject-note"><strong>Note to customer if rejecting</strong> (optional, emailed to them)</label><br>
				<textarea id="kdppt-reject-note" name="reject_note" rows="3" class="large-text"></textarea>
			</p>
			<p class="description">Granting creates their account if needed and a $0 completed order, which emails them a receipt with download links. Unchecked items stay waiting until you grant or reject them.</p>
		</form>
		<script>
		jQuery( function ( $ ) {
			// Picking a product checks its row, so "Grant checked products" always matches what's on screen.
			$( '.kdppt-review' ).on( 'change', 'select.kdppt-product', function () {
				if ( $( this ).val() ) {
					$( this ).closest( 'tr' ).find( 'input[type=checkbox]' ).prop( 'checked', true );
				}
			} );
		} );
		</script>
		<?php endif; ?>

		<?php
		$has_rejected = (bool) array_filter( $items, function ( $i ) {
			return is_array( $i ) && 'rejected' === $i['state'];
		} );
		if ( $orders || ( ! $open && $has_rejected ) || 'rejected' === $status ) :
			?>
			<hr style="margin:24px 0 16px">
			<h3 style="margin:0 0 8px">Fix this claim</h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'kdppt_decide_' . $id ); ?>
				<input type="hidden" name="action" value="kdppt_decide">
				<input type="hidden" name="claim_id" value="<?php echo (int) $id; ?>">
				<?php if ( $orders ) : ?>
					<p>
						<button type="submit" name="decision" value="regrant" class="button">Re-grant file access</button>
						<label style="margin-left:8px"><input type="checkbox" name="resend" value="1" checked> Email the buyer their download links again</label>
					</p>
					<p class="description">Use this after fixing a product (adding its files, approving its download directory). It gives access to any files on the granted products that the buyer doesn't have yet. It won't create a new order or duplicate anything.</p>
				<?php endif; ?>
				<?php if ( ( ! $open && $has_rejected ) || 'rejected' === $status ) : ?>
					<p style="margin-top:16px">
						<button type="submit" name="decision" value="reopen" class="button">Reopen rejected items</button>
					</p>
					<p class="description">Moves rejected items back to Needs review so you can grant them. Items already granted stay granted.</p>
				<?php endif; ?>
			</form>
		<?php endif;
	}

	public static function receipt_box( $post ) {
		$file    = KDPPT_Claims::get( $post->ID, 'file' );
		$deleted = (int) get_post_meta( $post->ID, '_kdppt_receipt_deleted', true );
		if ( ! $file && $deleted ) {
			echo '<p>Deleted on ' . esc_html( wp_date( 'M j, Y', $deleted ) ) . ' (receipt privacy setting).</p>';
			return;
		}
		if ( ! $file ) {
			echo '<p>No file.</p>';
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=kdppt_receipt&claim_id=' . $post->ID ), 'kdppt_receipt_' . $post->ID );
		echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url( $url ) . '">Open receipt</a></p>';
		$ip = KDPPT_Claims::get( $post->ID, 'ip' );
		if ( $ip ) {
			echo '<p class="description">Sent from IP ' . esc_html( $ip ) . '</p>';
		}
	}

	public static function text_box( $post ) {
		$text = (string) KDPPT_Claims::get( $post->ID, 'text' );
		if ( '' === $text && get_post_meta( $post->ID, '_kdppt_receipt_deleted', true ) ) {
			echo '<p>Deleted with the receipt.</p>';
			return;
		}
		echo '<textarea readonly rows="12" class="large-text code">' . esc_textarea( $text ?: '(none)' ) . '</textarea>';
	}

	public static function serve_receipt() {
		$claim_id = isset( $_GET['claim_id'] ) ? absint( $_GET['claim_id'] ) : 0;
		if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '', 'kdppt_receipt_' . $claim_id ) ) {
			wp_die( 'Not allowed.' );
		}
		$name = basename( (string) KDPPT_Claims::get( $claim_id, 'file' ) );
		$path = KDPPT_Claims::upload_dir() . '/' . $name;
		if ( ! $name || ! is_file( $path ) ) {
			wp_die( 'Receipt file not found.' );
		}
		$type = wp_check_filetype( $name, KDPPT_Claims::allowed_mimes() );
		nocache_headers();
		header( 'Content-Type: ' . ( $type['type'] ?: 'application/octet-stream' ) );
		header( 'Content-Disposition: inline; filename="receipt-' . $claim_id . '.' . $type['ext'] . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path );
		exit;
	}

	public static function decide() {
		$claim_id = isset( $_POST['claim_id'] ) ? absint( $_POST['claim_id'] ) : 0;
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'kdppt_decide_' . $claim_id ) ) {
			wp_die( 'Not allowed.' );
		}
		$back     = self::list_url();
		$review   = self::review_url( $claim_id );

		// One decision per claim at a time (a double click sends the form twice).
		$lock = 'kdppt_lock_' . $claim_id;
		if ( ! add_option( $lock, time(), '', 'no' ) ) {
			if ( time() - (int) get_option( $lock ) < 60 ) {
				wp_safe_redirect( add_query_arg( 'kdppt_msg', 'busy', $review ) );
				exit;
			}
			update_option( $lock, time(), 'no' ); // Stale lock from a request that died.
		}
		register_shutdown_function( function () use ( $lock ) {
			delete_option( $lock );
		} );

		$items    = (array) KDPPT_Claims::get( $claim_id, 'items' );
		$decision = isset( $_POST['decision'] ) ? sanitize_key( $_POST['decision'] ) : '';
		$checked  = isset( $_POST['grant'] ) ? array_map( 'absint', array_keys( (array) $_POST['grant'] ) ) : array();
		$chosen   = isset( $_POST['product'] ) ? array_map( 'absint', (array) $_POST['product'] ) : array();
		$extra    = array();
		$extra_on = isset( $_POST['extra_grant'] ) ? array_map( 'absint', array_keys( (array) $_POST['extra_grant'] ) ) : array();
		foreach ( isset( $_POST['extra'] ) ? (array) $_POST['extra'] : array() as $i => $pid ) {
			if ( absint( $pid ) && in_array( absint( $i ), $extra_on, true ) ) {
				$extra[] = absint( $pid );
			}
		}

		if ( 'approve' === $decision ) {
			$grant = array();
			foreach ( $checked as $idx ) {
				if ( isset( $items[ $idx ] ) && 'pending' === $items[ $idx ]['state'] && ! empty( $chosen[ $idx ] ) ) {
					$grant[ $idx ] = $chosen[ $idx ];
				}
			}
			// Admin-added products become new claim items.
			foreach ( $extra as $pid ) {
				$items[] = array(
					'product_id'   => $pid,
					'score'        => 0,
					'source'       => '(added by admin)',
					'alternatives' => array(),
					'state'        => 'pending',
					'order_id'     => 0,
				);
				end( $items );
				$grant[ key( $items ) ] = $pid;
			}
			if ( ! $grant ) {
				wp_safe_redirect( add_query_arg( 'kdppt_msg', 'nothing', $review ) );
				exit;
			}
			// Unchecked items stay waiting. Only "Reject remaining" rejects.
			update_post_meta( $claim_id, '_kdppt_items', $items );

			if ( $grant ) {
				$result = KDPPT_Claims::grant( $claim_id, $grant, wp_get_current_user()->display_name );
				if ( is_wp_error( $result ) ) {
					wp_safe_redirect( add_query_arg( 'kdppt_msg', 'error', $review ) );
					exit;
				}
			}
			KDPPT_Claims::refresh_status( $claim_id );
			$left = 'granted';
			foreach ( (array) KDPPT_Claims::get( $claim_id, 'items' ) as $item ) {
				if ( is_array( $item ) && 'pending' === $item['state'] ) {
					$left = 'granted_some';
					break;
				}
			}
			wp_safe_redirect( add_query_arg( 'kdppt_msg', $left, 'granted' === $left ? $back : $review ) );
			exit;
		}

		if ( 'regrant' === $decision ) {
			$problems = array();
			foreach ( (array) KDPPT_Claims::get( $claim_id, 'orders' ) as $oid ) {
				$order = $oid ? wc_get_order( $oid ) : false;
				if ( ! $order ) {
					continue;
				}
				$found    = KDPPT_Claims::grant_downloads( $oid );
				$problems = array_merge( $problems, $found );
				$order    = wc_get_order( $oid );
				$order->add_order_note( $found ? "Re-granted file access. Still a problem:\n- " . implode( "\n- ", $found ) : 'Re-granted file access from the past purchase claim.' );
				if ( ! empty( $_POST['resend'] ) ) {
					$emails = WC()->mailer()->get_emails();
					if ( isset( $emails['WC_Email_Customer_Completed_Order'] ) ) {
						$emails['WC_Email_Customer_Completed_Order']->trigger( $oid, $order );
					}
				}
			}
			update_post_meta( $claim_id, '_kdppt_download_problems', array_values( array_unique( $problems ) ) );
			wp_safe_redirect( add_query_arg( 'kdppt_msg', $problems ? 'regrant_issues' : 'regranted', $review ) );
			exit;
		}

		if ( 'reopen' === $decision ) {
			foreach ( $items as $idx => $item ) {
				if ( is_array( $item ) && 'rejected' === $item['state'] ) {
					$items[ $idx ]['state'] = 'pending';
				}
			}
			update_post_meta( $claim_id, '_kdppt_items', $items );
			update_post_meta( $claim_id, '_kdppt_status', 'review' ); // Clear a whole-claim rejection.
			KDPPT_Claims::refresh_status( $claim_id );
			wp_safe_redirect( add_query_arg( 'kdppt_msg', 'reopened', $review ) );
			exit;
		}

		if ( 'reject' === $decision ) {
			foreach ( $items as $idx => $item ) {
				if ( 'pending' === $item['state'] ) {
					$items[ $idx ]['state'] = 'rejected';
				}
			}
			update_post_meta( $claim_id, '_kdppt_items', $items );
			$status = KDPPT_Claims::refresh_status( $claim_id );
			if ( ! $items ) {
				update_post_meta( $claim_id, '_kdppt_status', 'rejected' );
			}
			$note = isset( $_POST['reject_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reject_note'] ) ) : '';
			if ( $note ) {
				$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
				wp_mail(
					KDPPT_Claims::get( $claim_id, 'email' ),
					sprintf( 'About your receipt for %s', $site ),
					sprintf( "Hi %s,\n\n%s\n\n%s", KDPPT_Claims::get( $claim_id, 'first_name' ), $note, $site )
				);
			}
			wp_safe_redirect( add_query_arg( 'kdppt_msg', 'rejected', $back ) );
			exit;
		}

		wp_safe_redirect( $back );
		exit;
	}

	public static function review_assets() {
		if ( isset( $_GET['page'] ) && 'kdppt-review' === $_GET['page'] ) {
			wp_enqueue_script( 'wc-enhanced-select' );
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
	}

	/**
	 * Buyers only get their links through Woo's Completed Order email, so say loudly when it's off.
	 */
	public static function completed_email_warning() {
		$screen = get_current_screen();
		$ours   = ( $screen && 'edit-' . KDPPT_Claims::CPT === $screen->id ) || ( isset( $_GET['page'] ) && in_array( $_GET['page'], array( 'kdppt-review', 'kdppt-settings' ), true ) );
		if ( ! $ours || ! function_exists( 'WC' ) ) {
			return;
		}
		$emails = WC()->mailer()->get_emails();
		$email  = isset( $emails['WC_Email_Customer_Completed_Order'] ) ? $emails['WC_Email_Customer_Completed_Order'] : null;
		if ( $email && ! $email->is_enabled() ) {
			printf(
				'<div class="notice notice-error"><p><strong>WooCommerce\'s Completed order email is turned off.</strong> Buyers won\'t get an email with their download links when a claim is granted. <a href="%s">Turn it on</a></p></div>',
				esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=wc_email_customer_completed_order' ) )
			);
		}
	}

	public static function notices() {
		if ( empty( $_GET['kdppt_msg'] ) ) {
			return;
		}
		$messages = array(
			'granted'  => array( 'success', 'Products granted. The customer has been emailed their receipt and download links.' ),
			'nothing'  => array( 'warning', 'Nothing was granted. Check the box next to each product you want to give (picking a product checks it for you), then click Grant checked products.' ),
			'granted_some' => array( 'success', 'Checked products granted. The unchecked ones are still waiting, so grant or reject them when you\'re ready.' ),
			'busy'     => array( 'warning', 'That claim was already being processed, so the second click was ignored. Refresh to see the result.' ),
			'rejected' => array( 'success', 'Claim rejected.' ),
			'regranted'      => array( 'success', 'File access re-granted. Every file on the granted products is now available to the buyer.' ),
			'regrant_issues' => array( 'warning', 'Re-granted what could be granted, but some files still have a problem. See the red box below.' ),
			'reopened'       => array( 'success', 'Rejected items are back in Needs review.' ),
			'error'    => array( 'error', 'Something went wrong creating the order. Check that the products still exist.' ),
		);
		$key = sanitize_key( $_GET['kdppt_msg'] );
		if ( isset( $messages[ $key ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $messages[ $key ][0] ), esc_html( $messages[ $key ][1] ) );
		}
	}
}
