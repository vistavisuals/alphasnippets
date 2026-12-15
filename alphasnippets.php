<?php
/**
 * Plugin Name: Alpha Snippets
 * Description: Lightweight PHP, PHP + HTML, CSS and JavaScript snippets with zero bloat, tag-style groups, advanced conditional logic, and no paywalls.
 * Version: 1.0
 * Requires at least: 6.0
 * Tested up to: 7.2
 * Requires PHP: 7.4
 * Author: Vista Visuals
 * Author URI: https://vistavisuals.in
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: alphasnippets
 *
 * @package AlphaSnippets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ALPHA_SNIPPETS_VERSION', '1.0' );
define( 'ALPHA_SNIPPETS_FILE', __FILE__ );
define( 'ALPHA_SNIPPETS_DIR', plugin_dir_path( __FILE__ ) );
define( 'ALPHA_SNIPPETS_URL', plugin_dir_url( __FILE__ ) );

require_once ALPHA_SNIPPETS_DIR . 'assets/conditions.php';
require_once ALPHA_SNIPPETS_DIR . 'assets/core.php';

register_activation_hook( __FILE__, array( 'Alpha_Snippets_Core', 'install' ) );
add_action( 'plugins_loaded', array( 'Alpha_Snippets_Core', 'boot' ), 1 );
