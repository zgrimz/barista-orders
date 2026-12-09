<?php
/**
 * Database tables, capability, upgrades and uninstall.
 *
 * @package BaristaOrders
 */

defined( 'ABSPATH' ) || exit;

class Barista_Install {

	const DB_VERSION        = '10';
	const DB_VERSION_OPTION = 'barista_db_version';
	const CAPABILITY        = 'manage_barista_orders';

	public static function init() {
		// Runs on every load but only does work when the stored version is behind,
		// which also covers updates where the activation hook doesn't fire.
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ) );
	}

	public static function activate() {
		self::maybe_upgrade();
	}

	public static function maybe_upgrade() {
		$from = get_option( self::DB_VERSION_OPTION );
		if ( $from === self::DB_VERSION ) {
			return;
		}
		self::create_tables();
		self::add_capability();
		if ( $from && (int) $from < 6 ) {
			// Orders from before new-order alerts existed count as already seen,
			// so turning alerts on doesn't set off a chime for every old order.
			global $wpdb;
			$wpdb->query( 'UPDATE ' . self::orders_table() . ' SET acknowledged_at = created_at WHERE acknowledged_at IS NULL' ); // phpcs:ignore WordPress.DB
		}
		if ( $from && (int) $from < 7 ) {
			// Drinks get their own status (2.31). Existing drinks take their
			// order's, so nothing already in the queue moves.
			global $wpdb;
			$items  = self::items_table();
			$orders = self::orders_table();
			$wpdb->query( "UPDATE {$items} SET status = COALESCE( ( SELECT CASE WHEN o.status IN ('in_progress','complete') THEN o.status ELSE 'new' END FROM {$orders} o WHERE o.id = {$items}.order_id ), 'new' )" ); // phpcs:ignore WordPress.DB
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
	}

	public static function orders_table() {
		global $wpdb;
		return $wpdb->prefix . 'barista_orders';
	}

	public static function items_table() {
		global $wpdb;
		return $wpdb->prefix . 'barista_order_items';
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$orders  = self::orders_table();
		$items   = self::items_table();

		dbDelta(
			"CREATE TABLE {$orders} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				code varchar(8) NOT NULL DEFAULT '',
				name varchar(100) NOT NULL DEFAULT '',
				pickup_at datetime NOT NULL,
				asap tinyint(1) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'new',
				public_token varchar(64) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				archived_at datetime DEFAULT NULL,
				acknowledged_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY code (code),
				KEY status_pickup (status,pickup_at),
				KEY created_at (created_at),
				KEY archived_at (archived_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$items} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint(20) unsigned NOT NULL,
				position smallint(5) unsigned NOT NULL DEFAULT 0,
				drink varchar(200) NOT NULL DEFAULT '',
				featured varchar(200) NOT NULL DEFAULT '',
				iced varchar(3) NOT NULL DEFAULT '',
				milk varchar(200) NOT NULL DEFAULT '',
				syrup varchar(200) NOT NULL DEFAULT '',
				syrup_amount smallint(5) unsigned NOT NULL DEFAULT 0,
				syrup_measure varchar(60) NOT NULL DEFAULT '',
				extras text NOT NULL,
				note text NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'new',
				PRIMARY KEY  (id),
				KEY order_id (order_id)
			) {$charset};"
		);
	}

	private static function add_capability() {
		$role = get_role( 'administrator' );
		if ( $role && ! $role->has_cap( self::CAPABILITY ) ) {
			$role->add_cap( self::CAPABILITY );
		}
	}

	/**
	 * Remove everything only when the admin opted in, so deleting the plugin
	 * by accident doesn't lose order history.
	 */
	public static function uninstall() {
		$settings = get_option( Barista_Admin::SETTINGS_OPTION, array() );
		if ( empty( $settings['delete_data'] ) ) {
			return;
		}
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::items_table() );  // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::orders_table() ); // phpcs:ignore WordPress.DB
		foreach ( array( Barista_Menu::OPTION, Barista_Menu::FEATURED_OPTION, Barista_Menu::BACKUP_OPTION, Barista_Menu::SOURCE_OPTION, Barista_Admin::SETTINGS_OPTION, Barista_Admin::HAND_SET_OPTION, self::DB_VERSION_OPTION, 'barista_accepting_orders', Barista_Orders::STATE_OPTION ) as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( Barista_Menu::CRON_HOOK );
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->remove_cap( self::CAPABILITY );
		}
	}
}
