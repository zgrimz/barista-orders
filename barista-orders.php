<?php
/**
 * Plugin Name:       Barista Orders
 * Description:       Run a coffee bar at home: guests order drinks from their phones and you make them from a live queue, all inside WordPress. Manage the menu in WP admin or import it from a Google Sheet or CSV.
 * Version:           2.48.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Zachary Grimshaw
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       barista-orders
 *
 * @package BaristaOrders
 */

defined( 'ABSPATH' ) || exit;

define( 'BARISTA_VERSION', '2.48.0' );
define( 'BARISTA_FILE', __FILE__ );
define( 'BARISTA_DIR', plugin_dir_path( __FILE__ ) );
define( 'BARISTA_URL', plugin_dir_url( __FILE__ ) );

require_once BARISTA_DIR . 'includes/class-install.php';
require_once BARISTA_DIR . 'includes/class-menu.php';
require_once BARISTA_DIR . 'includes/class-orders.php';
require_once BARISTA_DIR . 'includes/class-access.php';
require_once BARISTA_DIR . 'includes/class-rest.php';
require_once BARISTA_DIR . 'includes/class-admin.php';
require_once BARISTA_DIR . 'includes/class-block.php';

register_activation_hook( __FILE__, array( 'Barista_Install', 'activate' ) );
register_uninstall_hook( __FILE__, array( 'Barista_Install', 'uninstall' ) );

Barista_Install::init();
Barista_Menu::init();
Barista_Rest::init();
Barista_Admin::init();
Barista_Block::init();
