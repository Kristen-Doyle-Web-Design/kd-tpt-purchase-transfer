<?php
/**
 * Plugin Name: KD Purchase Transfer
 * Description: Lets buyers upload a receipt from a past marketplace purchase and get free access to the same products in this WooCommerce store. Creates their account and a $0 order with download access, or queues the claim for review.
 * Version: 1.10.0
 * Author: Kristen Doyle Web Design
 * Author URI: https://kristendoyle.co
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * Text Domain: kd-tpt-purchase-transfer
 */

defined( 'ABSPATH' ) || exit;

// The Version line in the header above is the only place to change the version.
$kdppt_header = get_file_data( __FILE__, array( 'Version' => 'Version' ) );
define( 'KDPPT_VERSION', $kdppt_header['Version'] );
unset( $kdppt_header );

// Updates come from published GitHub Releases on this repo.
define( 'KDPPT_GITHUB_REPO', 'https://github.com/kristendoyleco/kd-tpt-purchase-transfer/' );
define( 'KDPPT_FILE', __FILE__ );
define( 'KDPPT_DIR', plugin_dir_path( __FILE__ ) );
define( 'KDPPT_URL', plugin_dir_url( __FILE__ ) );

require_once KDPPT_DIR . 'includes/class-kdppt-settings.php';
require_once KDPPT_DIR . 'includes/class-kdppt-matcher.php';
require_once KDPPT_DIR . 'includes/class-kdppt-claims.php';
require_once KDPPT_DIR . 'includes/class-kdppt-form.php';
require_once KDPPT_DIR . 'includes/class-kdppt-admin.php';

/*
 * Dashboard updates (Plugin Update Checker). The library is added to the zip by the
 * GitHub Action when a Release is published, so it isn't in the repo itself.
 * Only the zip attached to a published Release counts as an update.
 */
$kdppt_puc = KDPPT_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';
if ( file_exists( $kdppt_puc ) && false === strpos( KDPPT_GITHUB_REPO, 'GITHUB-USERNAME' ) ) {
	require_once $kdppt_puc;
	$kdppt_updates = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		KDPPT_GITHUB_REPO,
		__FILE__,
		'kd-tpt-purchase-transfer'
	);
	$kdppt_api      = $kdppt_updates->getVcsApi();
	$kdppt_required = get_class( $kdppt_api ) . '::REQUIRE_RELEASE_ASSETS';
	if ( defined( $kdppt_required ) ) {
		// Never fall back to GitHub's raw source zip (it wouldn't include this library).
		$kdppt_api->enableReleaseAssets( '/kd-tpt-purchase-transfer\.zip/', constant( $kdppt_required ) );
	} else {
		$kdppt_api->enableReleaseAssets( '/kd-tpt-purchase-transfer\.zip/' );
	}
	unset( $kdppt_api, $kdppt_required );
}
unset( $kdppt_puc );

// Works with WooCommerce High-Performance Order Storage.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>KD Purchase Transfer needs WooCommerce to be active.</p></div>';
		} );
		return;
	}
	require_once KDPPT_DIR . 'includes/class-kdppt-order.php';
	KDPPT_Order::init();
	KDPPT_Claims::init();
	KDPPT_Form::init();
	if ( is_admin() ) {
		KDPPT_Admin::init();
	}
} );

register_activation_hook( __FILE__, function () {
	KDPPT_Claims::protect_upload_dir();
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'kdppt_daily_cleanup' );
} );
