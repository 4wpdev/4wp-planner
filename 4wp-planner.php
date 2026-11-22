<?php
/**
 * Plugin Name:       4WP Planner
 * Description:       Internal planner for content, plugins, releases, and calendar-driven planning.
 * Version:           0.10.10
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            4wpdev
 * License:           GPL v2 or later
 * Text Domain:       4wp-planner
 *
 * @package ForWP\Planner
 */

defined( 'ABSPATH' ) || exit;

define( 'FWPP_VERSION', '0.10.10' );
define( 'FWPP_FILE', __FILE__ );
define( 'FWPP_PATH', plugin_dir_path( __FILE__ ) );
define( 'FWPP_URL', plugin_dir_url( __FILE__ ) );

require_once FWPP_PATH . 'includes/class-plugin.php';

ForWP\Planner\Plugin::instance()->boot();

register_activation_hook(
	FWPP_FILE,
	static function (): void {
		ForWP\Planner\Plugin::instance()->activate();
	}
);
