<?php
/**
 * WP admin: Barista → Orders, Menu, Settings.
 *
 * @package BaristaOrders
 */

defined( 'ABSPATH' ) || exit;

class Barista_Admin {

	const SETTINGS_OPTION = 'barista_settings';
	const SLUG            = 'barista-orders';

	/**
	 * Sold-out ticks set by hand in the Menu or Featured form, so the hourly
	 * re-import doesn't quietly undo them. Keys: "category|label" for menu
	 * rows, "featured|label" for featured drinks (labels lower-cased).
	 */
	const HAND_SET_OPTION = 'barista_hand_sold_out';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menus' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_barista_save_menu', array( __CLASS__, 'save_menu' ) );
		add_action( 'admin_post_barista_save_featured', array( __CLASS__, 'save_featured' ) );
		add_action( 'admin_post_barista_clear_menu', array( __CLASS__, 'clear_menu' ) );
		add_action( 'admin_post_barista_restore_menu', array( __CLASS__, 'restore_menu' ) );
		add_action( 'admin_post_barista_import_preview', array( __CLASS__, 'import_preview' ) );
		add_action( 'admin_post_barista_import_apply', array( __CLASS__, 'import_apply' ) );
		add_action( 'admin_post_barista_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_barista_export', array( __CLASS__, 'export_csv' ) );
		add_action( 'admin_post_barista_cleanup_orders', array( __CLASS__, 'cleanup_orders' ) );
		add_action( 'admin_post_barista_archive_order', array( __CLASS__, 'archive_order' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BARISTA_FILE ), array( __CLASS__, 'action_links' ) );
	}

	// ── Settings helpers ─────────────────────────────────────

	public static function settings() {
		$saved = get_option( self::SETTINGS_OPTION, array() );
		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'open_label'     => __( 'Open and taking orders', 'barista-orders' ),
				'break_label'    => __( 'Taking a break', 'barista-orders' ),
				'paused_message' => __( 'We\'re not taking orders right now. Please check back soon!', 'barista-orders' ), // The break message.
				'closed_label'   => __( 'Closed', 'barista-orders' ),
				'closed_message' => __( 'We\'re closed right now. See you next time!', 'barista-orders' ),
				'rate_limit'     => 10,
				'delete_data'    => false,
				'queue_sort'     => 'pickup',
				'queue_drink'    => '',
				'alert_sound'    => 0,
				'asap_grace'     => 5,
				'min_lead'       => 10,
				'alert_repeat'   => false,
				'barista_delete' => true,
				'alert_every'    => 30,
				// Order numbers on the order form and in the Barista Queue.
				'show_code_customer' => true,
				'show_code_barista'  => true,
			)
		);
	}

	/** Longest a custom new-order sound plays, in seconds. */
	const ALERT_MAX_SECONDS = 10;

	/**
	 * The custom new-order sound from the Media Library, if one is set and
	 * still exists.
	 *
	 * @return array|null { id, url, name }
	 */
	public static function alert_sound() {
		$id = (int) self::setting( 'alert_sound' );
		if ( ! $id || 0 !== strpos( (string) get_post_mime_type( $id ), 'audio/' ) ) {
			return null;
		}
		$url = wp_get_attachment_url( $id );
		if ( ! $url ) {
			return null;
		}
		$file = get_attached_file( $id );
		return array(
			'id'   => $id,
			'url'  => $url,
			'name' => $file ? wp_basename( $file ) : get_the_title( $id ),
		);
	}

	/** Sort orders the Barista Queue offers, keyed by value. */
	public static function queue_sorts() {
		return array(
			'pickup' => __( 'Pickup / arrival time (soonest first)', 'barista-orders' ),
			'placed' => __( 'Order placed (oldest first)', 'barista-orders' ),
			'name'   => __( 'Customer name (A–Z)', 'barista-orders' ),
		);
	}

	/**
	 * Default filters for the Barista Queue, as set in Barista → Settings.
	 *
	 * @return array { sort: string, drink: string }
	 */
	public static function queue_defaults() {
		$s     = self::settings();
		$sort  = isset( self::queue_sorts()[ $s['queue_sort'] ] ) ? $s['queue_sort'] : 'pickup';
		$drink = (string) $s['queue_drink'];
		if ( '' !== $drink && ! in_array( $drink, Barista_Menu::lists()['drinks'], true ) ) {
			$drink = ''; // That drink is no longer on the menu.
		}
		return array(
			'sort'  => $sort,
			'drink' => $drink,
		);
	}

	public static function setting( $key ) {
		$s = self::settings();
		return isset( $s[ $key ] ) ? $s[ $key ] : null;
	}

	/** The message customers see for a state (or the current one): break or closed. */
	public static function paused_message( $state = null ) {
		$state = $state ? $state : Barista_Orders::state();
		return (string) self::setting( 'closed' === $state ? 'closed_message' : 'paused_message' );
	}

	/** The short status beside the dot: "Open and taking orders", "Taking a break", "Closed". */
	public static function state_label( $state = null ) {
		$state = $state ? $state : Barista_Orders::state();
		$key   = array(
			'open'   => 'open_label',
			'break'  => 'break_label',
			'closed' => 'closed_label',
		);
		return (string) self::setting( isset( $key[ $state ] ) ? $key[ $state ] : 'open_label' );
	}

	/** Names for the three states, for the Barista Queue and Settings. */
	public static function state_names() {
		return array(
			'open'   => __( 'Taking orders', 'barista-orders' ),
			'break'  => __( 'Taking a break', 'barista-orders' ),
			'closed' => __( 'Closed', 'barista-orders' ),
		);
	}

	// ── Menus & assets ───────────────────────────────────────

	public static function menus() {
		$new = Barista_Orders::count( 'new' );
		add_menu_page(
			__( 'Barista Orders', 'barista-orders' ),
			$new ? sprintf( '%s <span class="awaiting-mod">%d</span>', esc_html__( 'Barista', 'barista-orders' ), $new ) : __( 'Barista', 'barista-orders' ),
			Barista_Install::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'orders_page' ),
			'dashicons-coffee',
			26
		);
		add_submenu_page( self::SLUG, __( 'Orders', 'barista-orders' ), __( 'Orders', 'barista-orders' ), Barista_Install::CAPABILITY, self::SLUG, array( __CLASS__, 'orders_page' ) );
		add_submenu_page( self::SLUG, __( 'Menu', 'barista-orders' ), __( 'Menu', 'barista-orders' ), 'manage_options', 'barista-menu', array( __CLASS__, 'menu_page' ) );
		add_submenu_page( self::SLUG, __( 'Barista Settings', 'barista-orders' ), __( 'Settings', 'barista-orders' ), 'manage_options', 'barista-settings', array( __CLASS__, 'settings_page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=barista-menu' ) ) . '">' . esc_html__( 'Menu', 'barista-orders' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'barista' ) ) {
			return;
		}
		wp_enqueue_style( 'barista-admin', BARISTA_URL . 'admin/admin.css', array(), BARISTA_VERSION );
		if ( false !== strpos( $hook, 'barista-menu' ) ) {
			wp_enqueue_script( 'barista-menu-editor', BARISTA_URL . 'admin/menu-editor.js', array(), BARISTA_VERSION, true );
		}
		if ( false !== strpos( $hook, 'barista-settings' ) ) {
			wp_enqueue_media(); // The Media Library picker for the new-order sound.
			wp_enqueue_script( 'barista-settings', BARISTA_URL . 'admin/settings.js', array( 'jquery' ), BARISTA_VERSION, true );
		}
	}

	private static function notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['barista_notice'] ) ) {
			return;
		}
		$type = ! empty( $_GET['barista_error'] ) ? 'error' : 'success';
		$text = sanitize_text_field( wp_unslash( $_GET['barista_notice'] ) );
		// phpcs:enable
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	private static function back( $page, $message, $error = false ) {
		$args = array(
			'page'           => $page,
			'barista_notice' => rawurlencode( $message ),
		);
		if ( $error ) {
			$args['barista_error'] = 1;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function guard( $action, $cap = 'manage_options' ) {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'barista-orders' ), 403 );
		}
		check_admin_referer( $action );
	}

	// ── Orders ───────────────────────────────────────────────

	public static function orders_page() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$view   = isset( $_GET['view'] ) && 'archived' === $_GET['view'] ? 'archived' : 'active';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$manage = ! empty( $_GET['manage'] ) && current_user_can( 'manage_options' );
		// phpcs:enable
		$archived = 'archived' === $view;
		$per      = 50;
		$orders   = Barista_Orders::query(
			array(
				'status'   => $archived ? '' : $status,
				'archived' => $archived,
				'limit'    => $per,
				'offset'   => ( $paged - 1 ) * $per,
			)
		);
		$total    = Barista_Orders::count( $archived ? '' : $status, $archived );
		$labels   = self::status_labels();
		$base     = admin_url( 'admin.php?page=' . self::SLUG );
		?>
		<div class="wrap barista-admin">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Orders', 'barista-orders' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=barista_export' ), 'barista_export' ) ); ?>"><?php esc_html_e( 'Export CSV', 'barista-orders' ); ?></a>
			<?php if ( current_user_can( 'manage_options' ) && Barista_Orders::count( '', null ) ) : ?>
				<a class="page-title-action" href="<?php echo esc_url( add_query_arg( 'manage', 1, $archived ? add_query_arg( 'view', 'archived', $base ) : $base ) ); ?>"><?php esc_html_e( 'Archive or delete…', 'barista-orders' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end" />
			<?php self::notice(); ?>
			<?php
			if ( $manage ) {
				self::cleanup_panel( $archived );
			}
			?>
			<p class="barista-admin__lede">
				<?php
				echo $archived
					? esc_html__( 'Archived orders are kept here and in the CSV export, but don\'t appear in the Barista Queue.', 'barista-orders' )
					: esc_html__( 'Work orders live on your Barista Queue page. Archive old ones to keep them here without cluttering the queue.', 'barista-orders' );
				?>
				<?php if ( ! Barista_Orders::is_accepting() ) : ?>
					<strong class="barista-admin__paused">
						<?php
						/* translators: %s: Taking a break / Closed */
						printf( esc_html__( 'Not taking orders: %s.', 'barista-orders' ), esc_html( self::state_names()[ Barista_Orders::state() ] ) );
						?>
					</strong>
				<?php endif; ?>
			</p>

			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( $base ); ?>" class="<?php echo ! $archived && '' === $status ? 'current' : ''; ?>"><?php esc_html_e( 'All', 'barista-orders' ); ?> <span class="count">(<?php echo (int) Barista_Orders::count(); ?>)</span></a></li>
				<?php foreach ( $labels as $key => $label ) : ?>
					<li>| <a href="<?php echo esc_url( add_query_arg( 'status', $key, $base ) ); ?>" class="<?php echo ! $archived && $status === $key ? 'current' : ''; ?>"><?php echo esc_html( $label ); ?> <span class="count">(<?php echo (int) Barista_Orders::count( $key ); ?>)</span></a></li>
				<?php endforeach; ?>
				<li>| <a href="<?php echo esc_url( add_query_arg( 'view', 'archived', $base ) ); ?>" class="<?php echo $archived ? 'current' : ''; ?>"><?php esc_html_e( 'Archived', 'barista-orders' ); ?> <span class="count">(<?php echo (int) Barista_Orders::count( '', true ); ?>)</span></a></li>
			</ul>

			<table class="widefat striped barista-admin__orders">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Order', 'barista-orders' ); ?></th>
						<th><?php esc_html_e( 'Name', 'barista-orders' ); ?></th>
						<th><?php esc_html_e( 'Pickup', 'barista-orders' ); ?></th>
						<th><?php esc_html_e( 'Drinks', 'barista-orders' ); ?></th>
						<th><?php esc_html_e( 'Status', 'barista-orders' ); ?></th>
						<th><?php esc_html_e( 'Placed', 'barista-orders' ); ?></th>
						<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'barista-orders' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $orders ) : ?>
						<tr><td colspan="7"><?php echo $archived ? esc_html__( 'No archived orders.', 'barista-orders' ) : esc_html__( 'No orders here.', 'barista-orders' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $orders as $order ) : ?>
						<tr>
							<td><code><?php echo esc_html( $order['code'] ); ?></code></td>
							<td><?php echo esc_html( $order['name'] ); ?></td>
							<td>
								<?php if ( ! empty( $order['asap'] ) ) : ?>
									<strong><?php esc_html_e( 'ASAP', 'barista-orders' ); ?></strong><br />
									<span class="description">
										<?php
										/* translators: %s: date and time the order was placed */
										printf( esc_html__( 'placed %s', 'barista-orders' ), esc_html( self::when( $order['pickup'] ) ) );
										?>
									</span>
								<?php else : ?>
									<?php echo esc_html( self::when( $order['pickup'] ) ); ?>
								<?php endif; ?>
							</td>
							<td>
								<ul class="barista-admin__drinks">
									<?php foreach ( $order['items'] as $item ) : ?>
										<li><?php echo esc_html( self::drink_text( $item ) ); ?><?php echo $item['note'] ? ' — <em>' . esc_html( $item['note'] ) . '</em>' : ''; ?></li>
									<?php endforeach; ?>
								</ul>
							</td>
							<td><span class="barista-admin__status barista-admin__status--<?php echo esc_attr( $order['status'] ); ?>"><?php echo esc_html( isset( $labels[ $order['status'] ] ) ? $labels[ $order['status'] ] : $order['status'] ); ?></span></td>
							<td><?php echo esc_html( self::when( $order['createdAt'] ) ); ?></td>
							<td class="barista-admin__row-actions">
								<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'barista_archive_order', 'id' => $order['id'], 'archive' => $order['archived'] ? 0 : 1 ), admin_url( 'admin-post.php' ) ), 'barista_archive_order_' . $order['id'] ) ); ?>">
									<?php echo $order['archived'] ? esc_html__( 'Restore', 'barista-orders' ) : esc_html__( 'Archive', 'barista-orders' ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php
			$pages = (int) ceil( $total / $per );
			if ( $pages > 1 ) {
				echo '<div class="tablenav"><div class="tablenav-pages">';
				echo wp_kses_post(
					paginate_links(
						array(
							'base'    => add_query_arg( 'paged', '%#%' ),
							'format'  => '',
							'current' => $paged,
							'total'   => $pages,
						)
					)
				);
				echo '</div></div>';
			}
			?>
		</div>
		<?php
	}

	/**
	 * "Archive or delete orders" panel. Archive is the default; delete needs
	 * an explicit choice.
	 *
	 * @param bool $archived_view Opened from the Archived view.
	 */
	private static function cleanup_panel( $archived_view ) {
		$finished = Barista_Orders::count( 'complete' ) + Barista_Orders::count( 'cancelled' );
		$active   = Barista_Orders::count();
		$open     = $active - $finished;
		$archived = Barista_Orders::count( '', true );
		$action   = $archived_view ? 'delete' : 'archive';
		$scope    = $archived_view ? 'archived' : ( $finished ? 'finished' : 'active' );

		$scopes = array(
			'finished' => array(
				/* translators: %d: number of orders */
				sprintf( _n( 'Completed and cancelled (%d order)', 'Completed and cancelled (%d orders)', $finished, 'barista-orders' ), $finished ),
				$finished,
				'',
			),
			'active'   => array(
				/* translators: %d: number of orders */
				sprintf( _n( 'All orders not yet archived (%d order)', 'All orders not yet archived (%d orders)', $active, 'barista-orders' ), $active ),
				$active,
				/* translators: %d: number of orders */
				$open ? sprintf( _n( 'includes %d order still being worked on', 'includes %d orders still being worked on', $open, 'barista-orders' ), $open ) : '',
			),
			'archived' => array(
				/* translators: %d: number of orders */
				sprintf( _n( 'Archived orders (%d order)', 'Archived orders (%d orders)', $archived, 'barista-orders' ), $archived ),
				$archived,
				'',
			),
		);
		?>
		<div class="barista-admin__clear" data-cleanup>
			<h2><?php esc_html_e( 'Archive or delete orders', 'barista-orders' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'barista_cleanup_orders' ); ?>
				<input type="hidden" name="action" value="barista_cleanup_orders" />

				<fieldset class="barista-admin__choice">
					<legend><?php esc_html_e( 'What to do', 'barista-orders' ); ?></legend>
					<label>
						<input type="radio" name="do" value="archive" <?php checked( 'archive', $action ); ?> />
						<strong><?php esc_html_e( 'Archive', 'barista-orders' ); ?></strong>
						<span class="description"><?php esc_html_e( 'Keep them in WordPress and the CSV export, but remove them from the Barista Queue.', 'barista-orders' ); ?></span>
					</label>
					<label>
						<input type="radio" name="do" value="delete" <?php checked( 'delete', $action ); ?> />
						<strong><?php esc_html_e( 'Delete permanently', 'barista-orders' ); ?></strong>
						<span class="description"><?php esc_html_e( 'Gone for good, including customers\' status pages. Export a CSV first if you want a record.', 'barista-orders' ); ?></span>
					</label>
				</fieldset>

				<fieldset class="barista-admin__choice">
					<legend><?php esc_html_e( 'Which orders', 'barista-orders' ); ?></legend>
					<?php foreach ( $scopes as $key => $choice ) : ?>
						<label data-scope="<?php echo esc_attr( $key ); ?>">
							<input type="radio" name="scope" value="<?php echo esc_attr( $key ); ?>" <?php checked( $key, $scope ); ?> <?php disabled( 0 === $choice[1] ); ?> />
							<?php echo esc_html( $choice[0] ); ?>
							<?php if ( $choice[2] ) : ?>
								<span class="barista-admin__warn"><?php echo esc_html( $choice[2] ); ?></span>
							<?php endif; ?>
						</label>
					<?php endforeach; ?>
				</fieldset>

				<p class="barista-admin__clear-actions">
					<button type="submit" class="button button-primary" data-submit><?php echo 'delete' === $action ? esc_html__( 'Delete orders', 'barista-orders' ) : esc_html__( 'Archive orders', 'barista-orders' ); ?></button>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=barista_export' ), 'barista_export' ) ); ?>"><?php esc_html_e( 'Export CSV', 'barista-orders' ); ?></a>
					<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . ( $archived_view ? '&view=archived' : '' ) ) ); ?>"><?php esc_html_e( 'Cancel', 'barista-orders' ); ?></a>
				</p>
			</form>
		</div>
		<script>
		( function () {
			// "Archived orders" only makes sense for Delete; the button says what will happen.
			var panel = document.querySelector( '[data-cleanup]' );
			var submit = panel.querySelector( '[data-submit]' );
			var archivedScope = panel.querySelector( '[data-scope="archived"] input' );
			var archivedEmpty = archivedScope.disabled;
			function sync() {
				var del = panel.querySelector( 'input[name="do"]:checked' ).value === 'delete';
				submit.textContent = del ? <?php echo wp_json_encode( __( 'Delete orders', 'barista-orders' ) ); ?> : <?php echo wp_json_encode( __( 'Archive orders', 'barista-orders' ) ); ?>;
				submit.classList.toggle( 'barista-admin__danger', del );
				submit.classList.toggle( 'button-primary', ! del );
				archivedScope.disabled = archivedEmpty || ! del;
				if ( archivedScope.disabled && archivedScope.checked ) {
					var first = panel.querySelector( 'input[name="scope"]:not(:disabled)' );
					if ( first ) { first.checked = true; }
				}
			}
			panel.addEventListener( 'change', sync );
			sync();
		} )();
		</script>
		<?php
	}

	public static function cleanup_orders() {
		self::guard( 'barista_cleanup_orders' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$do    = isset( $_POST['do'] ) && 'delete' === $_POST['do'] ? 'delete' : 'archive';
		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
		// phpcs:enable
		if ( ! in_array( $scope, array( 'finished', 'active', 'archived' ), true ) || ( 'archive' === $do && 'archived' === $scope ) ) {
			self::back( self::SLUG, __( 'Choose which orders to archive or delete.', 'barista-orders' ), true );
		}
		if ( 'delete' === $do ) {
			$count = Barista_Orders::delete_orders( $scope );
			/* translators: %d: number of orders */
			$msg = $count ? sprintf( _n( 'Deleted %d order.', 'Deleted %d orders.', $count, 'barista-orders' ), $count ) : __( 'There were no orders to delete.', 'barista-orders' );
		} else {
			$count = Barista_Orders::archive_orders( $scope );
			/* translators: %d: number of orders */
			$msg = $count ? sprintf( _n( 'Archived %d order. It\'s no longer in the Barista Queue.', 'Archived %d orders. They\'re no longer in the Barista Queue.', $count, 'barista-orders' ), $count ) : __( 'There were no orders to archive.', 'barista-orders' );
		}
		self::back( self::SLUG, $msg );
	}

	public static function archive_order() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in guard().
		self::guard( 'barista_archive_order_' . $id, Barista_Install::CAPABILITY );
		$archive = ! empty( $_GET['archive'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		Barista_Orders::set_archived( $id, $archive );
		$args = array(
			'page'           => self::SLUG,
			'barista_notice' => rawurlencode( $archive ? __( 'Order archived. It\'s no longer in the Barista Queue.', 'barista-orders' ) : __( 'Order restored to the queue.', 'barista-orders' ) ),
		);
		if ( ! $archive ) {
			$args['view'] = 'archived';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function status_labels() {
		return array(
			'new'         => __( 'Not started', 'barista-orders' ),
			'in_progress' => __( 'In progress', 'barista-orders' ),
			'complete'    => __( 'Complete', 'barista-orders' ),
			'cancelled'   => __( 'Cancelled', 'barista-orders' ),
		);
	}

	private static function when( $iso ) {
		$ts = strtotime( $iso );
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}

	public static function drink_text( array $item ) {
		$temp  = 'yes' === $item['iced'] ? __( 'Iced', 'barista-orders' ) : ''; // Hot is the default, so only Iced is spelled out.
		$extras = isset( $item['extras'] ) && is_array( $item['extras'] ) ? $item['extras'] : array();
		$parts  = array_filter(
			array_merge(
				array( trim( $temp . ' ' . Barista_Menu::item_title( $item ) ), $item['milk'], Barista_Menu::syrup_text( $item['syrup'], isset( $item['syrupMeasure'] ) ? $item['syrupMeasure'] : '' ) ),
				array_map(
					static function ( $extra ) {
						/* translators: %s: an extra a featured drink comes with, taken off ("No Whipped Cream"). */
						return sprintf( __( 'No %s', 'barista-orders' ), $extra );
					},
					isset( $item['without'] ) ? (array) $item['without'] : Barista_Menu::left_out( $item )
				),
				array_map(
					static function ( $extra ) {
						return '+ ' . $extra;
					},
					$extras
				)
			)
		);
		return implode( ' · ', $parts );
	}

	public static function export_csv() {
		self::guard( 'barista_export', Barista_Install::CAPABILITY );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="barista-orders-' . wp_date( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $out, array( 'Order', 'Name', 'Pickup', 'ASAP', 'Status', 'Placed', 'Archived', 'Drink', 'Featured', 'Iced', 'Milk', 'Syrup', 'Syrup amount', 'Extras', 'Note' ) );
		$offset = 0;
		do {
			$orders = Barista_Orders::query(
				array(
					'limit'  => 500,
					'offset' => $offset,
				)
			);
			foreach ( $orders as $order ) {
				foreach ( $order['items'] as $item ) {
					fputcsv(
						$out,
						array_map(
							array( __CLASS__, 'csv_safe' ),
							array( $order['code'], $order['name'], $order['pickup'], $order['asap'] ? 'yes' : '', $order['status'], $order['createdAt'], $order['archived'] ? 'yes' : '', $item['drink'], $item['featured'], $item['iced'], $item['milk'], $item['syrup'], isset( $item['syrupMeasure'] ) ? $item['syrupMeasure'] : '', implode( '; ', isset( $item['extras'] ) ? (array) $item['extras'] : array() ), $item['note'] )
						)
					);
				}
			}
			$offset += 500;
		} while ( count( $orders ) === 500 );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/** Stop spreadsheet apps treating customer text as a formula. */
	private static function csv_safe( $value ) {
		$value = (string) $value;
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	// ── Menu ─────────────────────────────────────────────────

	public static function menu_page() {
		$rows     = Barista_Menu::all();
		$featured = Barista_Menu::featured();
		$source   = Barista_Menu::source();
		$preview  = get_transient( self::preview_key() );
		$last     = $source['last_import'];
		$cats     = array(
			'drink' => __( 'Drink', 'barista-orders' ),
			'milk'  => __( 'Milk', 'barista-orders' ),
			'syrup' => __( 'Sweetener', 'barista-orders' ),
			'extra' => __( 'Extra', 'barista-orders' ),
		);
		$choices  = array_fill_keys( Barista_Menu::CATEGORIES, array() );
		foreach ( $rows as $row ) {
			$choices[ $row['category'] ][] = $row['label'];
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$asking_clear = ! empty( $_GET['clear'] ) && ( $rows || $featured );
		$just_cleared = ! empty( $_GET['barista_cleared'] );
		// phpcs:enable
		?>
		<div class="wrap barista-admin">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Menu', 'barista-orders' ); ?></h1>
			<?php if ( $rows || $featured ) : ?>
				<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=barista-menu&clear=1' ) ); ?>"><?php esc_html_e( 'Clear menu…', 'barista-orders' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end" />
			<?php self::notice(); ?>
			<?php
			if ( $just_cleared ) {
				self::cleared_notice();
			}
			if ( $asking_clear ) {
				self::clear_menu_panel( $rows, $featured, $source );
			}
			?>

			<?php
			if ( is_array( $preview ) && ! empty( $preview['bundle']['rows'] ) ) {
				self::import_preview_panel( $preview['bundle'], $cats );
			}
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="barista-menu-form" data-menu-editor data-template="barista-menu-row-template">
				<?php wp_nonce_field( 'barista_save_menu' ); ?>
				<input type="hidden" name="action" value="barista_save_menu" />
				<input type="hidden" name="menu_fingerprint" value="<?php echo esc_attr( self::fingerprint( $rows ) ); ?>" />
				<p class="barista-admin__lede"><?php esc_html_e( 'Drag rows (or use the arrows) to set the order customers see. Hidden items stay here but don\'t show on the order form. Sold-out items still show, greyed out, but can\'t be picked; a featured drink is sold out when its drink, sweetener or milk is. For each drink, choose whether it asks for milk (required, optional or no milk), a sweetener, and hot or iced. For a sweetener customers can have more or less of, give its unit (like pump or squeeze), how many by default, and the most; leave the unit blank if there\'s no amount to choose. For each extra, list the drinks it goes with, separated by commas.', 'barista-orders' ); ?></p>
				<table class="widefat barista-admin__menu">
					<thead>
						<tr>
							<th class="barista-admin__handle-col"><span class="screen-reader-text"><?php esc_html_e( 'Order', 'barista-orders' ); ?></span></th>
							<th><?php esc_html_e( 'Category', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Name', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Show', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Sold out', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Options', 'barista-orders' ); ?></th>
							<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'barista-orders' ); ?></span></th>
						</tr>
					</thead>
					<tbody data-menu-rows>
						<?php foreach ( $rows as $i => $row ) : ?>
							<?php self::menu_row( $i, $row, $cats ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				<template id="barista-menu-row-template">
					<?php
					self::menu_row(
						'__i__',
						array(
							'category' => 'drink',
							'label'    => '',
							'active'   => true,
							'sold_out' => false,
						),
						$cats
					);
					?>
				</template>
				<datalist id="barista-drink-names">
					<?php foreach ( $choices['drink'] as $drink_name ) : ?>
						<option value="<?php echo esc_attr( $drink_name ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
				<datalist id="barista-extra-names">
					<?php foreach ( $choices['extra'] as $extra_name ) : ?>
						<option value="<?php echo esc_attr( $extra_name ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
				<p class="barista-admin__actions">
					<button type="button" class="button" data-add-row><?php esc_html_e( 'Add item', 'barista-orders' ); ?></button>
					<?php submit_button( __( 'Save menu', 'barista-orders' ), 'primary', 'submit', false ); ?>
				</p>
			</form>

			<h2 id="featured"><?php esc_html_e( 'Featured drinks', 'barista-orders' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) . '#featured' ); ?>" id="barista-featured-form" data-menu-editor data-template="barista-featured-row-template">
				<?php wp_nonce_field( 'barista_save_featured' ); ?>
				<input type="hidden" name="action" value="barista_save_featured" />
				<input type="hidden" name="featured_fingerprint" value="<?php echo esc_attr( self::fingerprint( $featured ) ); ?>" />
				<p class="barista-admin__lede"><?php esc_html_e( 'Ready-made drinks shown as quick picks at the top of the order form. Picking one fills in its drink, sweetener, milk and extras; customers can still change the milk, how much sweetener, the temperature, extras and note. Leave Amount blank to start at the sweetener\'s default. Extras must be offered with the base drink. Save the menu above first if you\'ve just added a drink, sweetener or extra.', 'barista-orders' ); ?></p>
				<div class="barista-admin__scroll">
				<table class="widefat barista-admin__menu barista-admin__featured">
					<thead>
						<tr>
							<th class="barista-admin__handle-col"><span class="screen-reader-text"><?php esc_html_e( 'Order', 'barista-orders' ); ?></span></th>
							<th><?php esc_html_e( 'Name', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Drink', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Sweetener', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Amount', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Milk', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Extras', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Needs milk', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Group & description', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Show', 'barista-orders' ); ?></th>
							<th><?php esc_html_e( 'Sold out', 'barista-orders' ); ?></th>
							<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'barista-orders' ); ?></span></th>
						</tr>
					</thead>
					<tbody data-menu-rows>
						<?php foreach ( $featured as $i => $row ) : ?>
							<?php self::featured_row( $i, $row, $choices ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<template id="barista-featured-row-template">
					<?php
					self::featured_row(
						'__i__',
						array(
							'label'        => '',
							'drink'        => '',
							'syrup'        => '',
							'syrup_amount' => 0,
							'milk'         => '',
							'extras'       => array(),
							'needs_milk'   => false,
							'group'        => '',
							'description'  => '',
							'active'       => true,
							'sold_out'     => false,
						),
						$choices
					);
					?>
				</template>
				<p class="barista-admin__actions">
					<button type="button" class="button" data-add-row <?php disabled( ! $choices['drink'] ); ?>><?php esc_html_e( 'Add featured drink', 'barista-orders' ); ?></button>
					<?php submit_button( __( 'Save featured drinks', 'barista-orders' ), 'primary', 'submit', false ); ?>
				</p>
			</form>

			<h2><?php esc_html_e( 'Import', 'barista-orders' ); ?></h2>
			<p class="barista-admin__lede">
				<?php esc_html_e( 'Keep your menu in a spreadsheet if you prefer. Use one tab each for Drinks, Milks, Sweeteners, Extras and Featured, each with a Name column and optional Active and Sort columns. Any tab can have a Sold Out column (TRUE greys the item out on the order form). Drinks can also have Milk, Sweetener and Temp columns; extras need a Drinks column. You\'ll see a preview before anything is replaced.', 'barista-orders' ); ?>
				<a href="<?php echo esc_url( BARISTA_URL . 'templates/barista-menu-template.xlsx' ); ?>" download="Barista Menu Template.xlsx"><?php esc_html_e( 'Download the template (.xlsx)', 'barista-orders' ); ?></a>
			</p>
			<?php if ( ! empty( $last['at'] ) ) : ?>
				<p class="barista-admin__last">
					<?php
					$at = esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['at'] ) );
					if ( $last['error'] ) {
						/* translators: 1: date, 2: error */
						printf( esc_html__( 'Last import %1$s failed: %2$s', 'barista-orders' ), $at, esc_html( $last['error'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					} else {
						/* translators: 1: date, 2: source */
						printf( esc_html__( 'Last import %1$s from %2$s.', 'barista-orders' ), $at, 'sheet' === $last['from'] ? esc_html__( 'Google Sheet', 'barista-orders' ) : esc_html__( 'a file', 'barista-orders' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
						if ( ! empty( $last['warnings'] ) ) {
							echo ' ' . esc_html( implode( ' ', $last['warnings'] ) );
						}
					}
					?>
				</p>
			<?php endif; ?>

			<div class="barista-admin__import">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="barista-admin__card">
					<?php wp_nonce_field( 'barista_import_preview' ); ?>
					<input type="hidden" name="action" value="barista_import_preview" />
					<input type="hidden" name="from" value="sheet" />
					<h3><?php esc_html_e( 'Google Sheet', 'barista-orders' ); ?></h3>
					<p>
						<label for="barista-sheet-url"><?php esc_html_e( 'Sheet link', 'barista-orders' ); ?></label>
						<input type="url" id="barista-sheet-url" name="sheet_url" class="large-text" value="<?php echo esc_attr( $source['sheet_url'] ); ?>" placeholder="https://docs.google.com/spreadsheets/d/…/edit" />
						<span class="description"><?php esc_html_e( 'Copy the link from your browser\'s address bar. Share the sheet as "Anyone with the link" (Viewer).', 'barista-orders' ); ?></span>
					</p>
					<p>
						<label for="barista-api-key"><?php esc_html_e( 'Google API key (optional)', 'barista-orders' ); ?></label>
						<input type="password" id="barista-api-key" name="api_key" class="regular-text" autocomplete="off" value="" placeholder="<?php echo $source['api_key'] ? esc_attr__( 'Saved — leave blank to keep', 'barista-orders' ) : ''; ?>" />
						<span class="description"><?php esc_html_e( 'Uses the Google Sheets API instead of the public export. Create one in Google Cloud Console with the Sheets API enabled.', 'barista-orders' ); ?></span>
						<?php if ( $source['api_key'] ) : ?>
							<label class="barista-admin__check"><input type="checkbox" name="clear_api_key" value="1" /> <?php esc_html_e( 'Remove saved key', 'barista-orders' ); ?></label>
						<?php endif; ?>
					</p>
					<p>
						<label class="barista-admin__check"><input type="checkbox" name="auto_sync" value="1" <?php checked( $source['auto_sync'] ); ?> /> <?php esc_html_e( 'Re-import from this sheet every hour (replaces the menu automatically)', 'barista-orders' ); ?></label>
					</p>
					<?php self::column_fields( $source ); ?>
					<?php submit_button( __( 'Preview import', 'barista-orders' ), 'secondary', 'submit', false ); ?>
					<?php if ( $source['auto_sync'] ) : ?>
						<?php // Preview no longer saves the tick, so this turns the hourly re-import off without importing. ?>
						<button type="submit" class="button" name="stop_sync" value="1"><?php esc_html_e( 'Turn off hourly re-import', 'barista-orders' ); ?></button>
					<?php endif; ?>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="barista-admin__card">
					<?php wp_nonce_field( 'barista_import_preview' ); ?>
					<input type="hidden" name="action" value="barista_import_preview" />
					<input type="hidden" name="from" value="file" />
					<h3><?php esc_html_e( 'Spreadsheet file', 'barista-orders' ); ?></h3>
					<p>
						<label for="barista-file"><?php esc_html_e( 'File', 'barista-orders' ); ?></label>
						<input type="file" id="barista-file" name="menu_file" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required />
						<span class="description"><?php esc_html_e( 'An Excel workbook (.xlsx) with Drinks, Milks, Sweeteners, Extras and Featured tabs, or a one-tab CSV.', 'barista-orders' ); ?></span>
					</p>
					<?php self::column_fields( $source ); ?>
					<?php submit_button( __( 'Preview import', 'barista-orders' ), 'secondary', 'submit', false ); ?>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * "Clear the menu" confirmation: what goes, what customers see meanwhile,
	 * and the hourly re-import that would quietly refill it.
	 *
	 * @param array[] $rows     Menu rows, hidden ones included.
	 * @param array[] $featured Featured drinks.
	 * @param array   $source   Import settings.
	 */
	private static function clear_menu_panel( array $rows, array $featured, array $source ) {
		$total = array_fill_keys( Barista_Menu::CATEGORIES, 0 );
		foreach ( $rows as $row ) {
			++$total[ $row['category'] ];
		}
		$parts = array_filter(
			array(
				/* translators: %d: number of drinks */
				$total['drink'] ? sprintf( _n( '%d drink', '%d drinks', $total['drink'], 'barista-orders' ), $total['drink'] ) : '',
				/* translators: %d: number of milks */
				$total['milk'] ? sprintf( _n( '%d milk', '%d milks', $total['milk'], 'barista-orders' ), $total['milk'] ) : '',
				/* translators: %d: number of sweeteners */
				$total['syrup'] ? sprintf( _n( '%d sweetener', '%d sweeteners', $total['syrup'], 'barista-orders' ), $total['syrup'] ) : '',
				/* translators: %d: number of extras */
				$total['extra'] ? sprintf( _n( '%d extra', '%d extras', $total['extra'], 'barista-orders' ), $total['extra'] ) : '',
				/* translators: %d: number of featured drinks */
				$featured ? sprintf( _n( '%d featured drink', '%d featured drinks', count( $featured ), 'barista-orders' ), count( $featured ) ) : '',
			)
		);
		$last = array_pop( $parts );
		/* translators: 1: comma-separated list, 2: last item */
		$list = $parts ? sprintf( __( '%1$s and %2$s', 'barista-orders' ), implode( ', ', $parts ), $last ) : $last;
		?>
		<div class="barista-admin__clear">
			<h2><?php esc_html_e( 'Clear the menu', 'barista-orders' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'barista_clear_menu' ); ?>
				<input type="hidden" name="action" value="barista_clear_menu" />
				<p>
					<?php
					/* translators: %s: e.g. "6 drinks, 4 milks, 6 sweeteners and 5 featured drinks" */
					printf( esc_html__( 'This removes %s, hidden ones included. You can undo it straight after.', 'barista-orders' ), '<strong>' . esc_html( $list ) . '</strong>' );
					?>
				</p>
				<p class="description"><?php esc_html_e( 'Until you add items or import a menu, the order form asks customers to type their drink, milk and sweetener, and shows no featured drinks.', 'barista-orders' ); ?></p>
				<?php if ( $source['auto_sync'] && $source['sheet_url'] ) : ?>
					<p>
						<label class="barista-admin__check">
							<input type="checkbox" name="stop_sync" value="1" checked />
							<?php esc_html_e( 'Turn off the hourly re-import from Google Sheets', 'barista-orders' ); ?>
						</label>
						<span class="barista-admin__warn"><?php esc_html_e( 'If it stays on, it puts the sheet\'s menu back within the hour.', 'barista-orders' ); ?></span>
					</p>
				<?php endif; ?>
				<p class="barista-admin__clear-actions">
					<button type="submit" class="button barista-admin__danger"><?php esc_html_e( 'Clear menu', 'barista-orders' ); ?></button>
					<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=barista-menu' ) ); ?>"><?php esc_html_e( 'Cancel', 'barista-orders' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/** Success notice after clearing, with Undo while the copy is kept. */
	private static function cleared_notice() {
		$backup = get_option( Barista_Menu::BACKUP_OPTION );
		if ( ! is_array( $backup ) ) {
			return;
		}
		?>
		<div class="notice notice-success barista-admin__undo">
			<p>
				<?php
				echo ! empty( $backup['auto_sync'] )
					? esc_html__( 'Menu cleared, and the hourly re-import is off.', 'barista-orders' )
					: esc_html__( 'Menu cleared.', 'barista-orders' );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'barista_restore_menu' ); ?>
				<input type="hidden" name="action" value="barista_restore_menu" />
				<button type="submit" class="button"><?php esc_html_e( 'Undo', 'barista-orders' ); ?></button>
			</form>
		</div>
		<?php
	}

	public static function clear_menu() {
		self::guard( 'barista_clear_menu' );
		$stop_sync = ! empty( $_POST['stop_sync'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		delete_transient( self::preview_key() );
		Barista_Menu::clear();
		if ( $stop_sync ) {
			$source              = Barista_Menu::source();
			$source['auto_sync'] = false;
			Barista_Menu::save_source( $source );
			// Remember it was on, so Undo turns it back on too.
			$backup              = get_option( Barista_Menu::BACKUP_OPTION );
			$backup['auto_sync'] = true;
			update_option( Barista_Menu::BACKUP_OPTION, $backup, false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=barista-menu&barista_cleared=1' ) );
		exit;
	}

	public static function restore_menu() {
		self::guard( 'barista_restore_menu' );
		$backup = get_option( Barista_Menu::BACKUP_OPTION );
		if ( ! Barista_Menu::restore() ) {
			self::back( 'barista-menu', __( 'There\'s no cleared menu to restore.', 'barista-orders' ), true );
		}
		if ( ! empty( $backup['auto_sync'] ) ) {
			$source              = Barista_Menu::source();
			$source['auto_sync'] = true;
			Barista_Menu::save_source( $source );
		}
		self::back( 'barista-menu', __( 'Menu restored.', 'barista-orders' ) );
	}

	/**
	 * What an import will do, with Replace / Cancel.
	 *
	 * @param array $bundle As from the Barista_Menu::bundle_from_* methods.
	 * @param array $cats   Category labels.
	 */
	private static function import_preview_panel( array $bundle, array $cats ) {
		$c        = Barista_Menu::counts( $bundle['rows'] );
		$featured = $bundle['featured'];
		$by_cat   = array_fill_keys( Barista_Menu::CATEGORIES, array() );
		foreach ( $bundle['rows'] as $row ) {
			$is_drink = 'drink' === $row['category'];
			$flags    = array_filter(
				array(
					$is_drink && 'required' === $row['milk'] ? __( 'needs milk', 'barista-orders' ) : '',
					$is_drink && 'none' === $row['milk'] ? __( 'no milk', 'barista-orders' ) : '',
					$is_drink && 'none' === $row['syrup'] ? __( 'no sweetener', 'barista-orders' ) : '',
					$is_drink && 'hot' === $row['temp'] ? __( 'hot only', 'barista-orders' ) : '',
					$is_drink && 'iced' === $row['temp'] ? __( 'iced only', 'barista-orders' ) : '',
					/* translators: 1: unit, plural (pumps), 2: default amount, 3: most */
					'syrup' === $row['category'] && '' !== $row['unit'] ? sprintf( __( '%2$d %1$s, up to %3$d', 'barista-orders' ), 1 === $row['default'] ? $row['unit'] : $row['units'], $row['default'], $row['max'] ) : '',
					/* translators: %s: drink names */
					'extra' === $row['category'] ? ( $row['drinks'] ? sprintf( __( 'with %s', 'barista-orders' ), implode( ', ', $row['drinks'] ) ) : __( 'no drinks', 'barista-orders' ) ) : '',
					$row['active'] ? '' : __( 'hidden', 'barista-orders' ),
					$row['sold_out'] ? __( 'sold out', 'barista-orders' ) : '',
				)
			);
			$by_cat[ $row['category'] ][] = $row['label'] . ( $flags ? ' (' . implode( ', ', $flags ) . ')' : '' );
		}
		?>
		<div class="notice notice-warning barista-admin__preview">
			<p><strong>
				<?php
				if ( is_array( $featured ) ) {
					printf(
						/* translators: 1: drinks, 2: milks, 3: sweeteners, 4: extras, 5: featured drinks */
						esc_html__( 'Ready to import %1$d drinks, %2$d milks, %3$d sweeteners, %4$d extras and %5$d featured drinks. This replaces the current menu.', 'barista-orders' ),
						(int) $c['drink'],
						(int) $c['milk'],
						(int) $c['syrup'],
						(int) $c['extra'],
						count( $featured )
					);
				} else {
					printf(
						/* translators: 1: drinks, 2: milks, 3: sweeteners */
						esc_html__( 'Ready to import %1$d drinks, %2$d milks and %3$d sweeteners. This replaces the current menu.', 'barista-orders' ),
						(int) $c['drink'],
						(int) $c['milk'],
						(int) $c['syrup']
					);
				}
				?>
			</strong></p>
			<?php if ( $bundle['warnings'] ) : ?>
				<ul class="barista-admin__warnings">
					<?php foreach ( $bundle['warnings'] as $warning ) : ?>
						<li><?php echo esc_html( $warning ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<dl class="barista-admin__preview-list">
				<?php foreach ( $by_cat as $category => $labels ) : ?>
					<dt><?php echo esc_html( $cats[ $category ] ); ?></dt>
					<dd><?php echo $labels ? esc_html( implode( ', ', $labels ) ) : '<em>' . esc_html__( 'none', 'barista-orders' ) . '</em>'; ?></dd>
				<?php endforeach; ?>
				<?php if ( is_array( $featured ) ) : ?>
					<dt><?php esc_html_e( 'Featured', 'barista-orders' ); ?></dt>
					<dd>
						<?php if ( ! $featured ) : ?>
							<em><?php esc_html_e( 'none', 'barista-orders' ); ?></em>
						<?php endif; ?>
						<?php foreach ( $featured as $f ) : ?>
							<span class="barista-admin__preview-featured">
								<strong><?php echo esc_html( $f['label'] ); ?></strong>
								<?php
								$f_syrup = $f['syrup'];
								if ( '' !== $f_syrup && $f['syrup_amount'] ) {
									foreach ( $bundle['rows'] as $row ) {
										if ( 'syrup' === $row['category'] && $row['label'] === $f_syrup ) {
											$f_syrup = Barista_Menu::syrup_text( $f_syrup, Barista_Menu::measure_text( $f['syrup_amount'], $row ) );
										}
									}
								}
								echo esc_html( '= ' . implode( ' + ', array_filter( array_merge( array( $f['drink'], $f_syrup, $f['milk'] ), $f['extras'] ) ) ) . ( $f['active'] ? '' : ' (' . __( 'hidden', 'barista-orders' ) . ')' ) . ( $f['sold_out'] ? ' (' . __( 'sold out', 'barista-orders' ) . ')' : '' ) );
								?>
							</span>
						<?php endforeach; ?>
					</dd>
				<?php endif; ?>
			</dl>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="barista-admin__inline">
				<?php wp_nonce_field( 'barista_import_apply' ); ?>
				<input type="hidden" name="action" value="barista_import_apply" />
				<button class="button button-primary" name="apply" value="1"><?php esc_html_e( 'Replace menu', 'barista-orders' ); ?></button>
				<button class="button" name="apply" value="0"><?php esc_html_e( 'Cancel', 'barista-orders' ); ?></button>
			</form>
		</div>
		<?php
	}

	private static function menu_row( $i, array $row, array $cats ) {
		$name = 'menu[' . $i . ']';
		?>
		<tr class="barista-admin__row" draggable="true">
			<?php self::handle_cell(); ?>
			<td>
				<select name="<?php echo esc_attr( $name ); ?>[category]" data-category aria-label="<?php esc_attr_e( 'Category', 'barista-orders' ); ?>">
					<?php foreach ( $cats as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $row['category'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
			<td><input type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $row['label'] ); ?>" aria-label="<?php esc_attr_e( 'Name', 'barista-orders' ); ?>" maxlength="200" /></td>
			<td><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[active]" value="1" <?php checked( $row['active'] ); ?> aria-label="<?php esc_attr_e( 'Show on the order form', 'barista-orders' ); ?>" /></td>
			<td><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[sold_out]" value="1" <?php checked( ! empty( $row['sold_out'] ) ); ?> aria-label="<?php esc_attr_e( 'Sold out', 'barista-orders' ); ?>" /></td>
			<td class="barista-admin__options">
				<?php self::drink_option_fields( $name, $row ); ?>
			</td>
			<td><button type="button" class="button-link button-link-delete" data-remove><?php esc_html_e( 'Remove', 'barista-orders' ); ?></button></td>
		</tr>
		<?php
	}

	/**
	 * A menu row's Options cell: milk, sweetener and temperature for a drink,
	 * how a sweetener is measured, the drinks it goes with for an extra. All
	 * are in every row so the category can change; menu-editor.js shows the
	 * one that fits.
	 *
	 * @param string $name Field name prefix, e.g. menu[3].
	 * @param array  $row  As from Barista_Menu::all().
	 */
	private static function drink_option_fields( $name, array $row ) {
		$category = isset( $row['category'] ) ? $row['category'] : 'drink';
		$selects  = array(
			'milk'  => array(
				__( 'Milk', 'barista-orders' ),
				isset( $row['milk'] ) ? $row['milk'] : 'optional',
				array(
					'optional' => __( 'Milk: optional', 'barista-orders' ),
					'required' => __( 'Milk: required', 'barista-orders' ),
					'none'     => __( 'No milk', 'barista-orders' ),
				),
			),
			'syrup' => array(
				__( 'Sweetener', 'barista-orders' ),
				isset( $row['syrup'] ) ? $row['syrup'] : 'optional',
				array(
					'optional' => __( 'Sweetener: optional', 'barista-orders' ),
					'none'     => __( 'No sweetener', 'barista-orders' ),
				),
			),
			'temp'  => array(
				__( 'Temperature', 'barista-orders' ),
				isset( $row['temp'] ) ? $row['temp'] : 'both',
				array(
					'both' => __( 'Hot or iced', 'barista-orders' ),
					'hot'  => __( 'Hot only', 'barista-orders' ),
					'iced' => __( 'Iced only', 'barista-orders' ),
				),
			),
		);
		?>
		<span class="barista-admin__opts" data-opts="drink"<?php echo 'drink' === $category ? '' : ' hidden'; ?>>
			<?php foreach ( $selects as $field => list( $label, $value, $choices ) ) : ?>
				<select name="<?php echo esc_attr( $name . '[' . $field . ']' ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
					<?php foreach ( $choices as $key => $text ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $value, $key ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php endforeach; ?>
		</span>
		<span class="barista-admin__opts" data-opts="syrup"<?php echo 'syrup' === $category ? '' : ' hidden'; ?>>
			<?php $measured = ! empty( $row['unit'] ); ?>
			<input type="text" class="barista-admin__unit" name="<?php echo esc_attr( $name ); ?>[unit]" value="<?php echo esc_attr( Barista_Menu::unit_cell( $row ) ); ?>" aria-label="<?php esc_attr_e( 'Unit, e.g. pump (leave blank for no amount)', 'barista-orders' ); ?>" placeholder="<?php esc_attr_e( 'Unit, e.g. pump', 'barista-orders' ); ?>" maxlength="60" />
			<label><?php esc_html_e( 'Default', 'barista-orders' ); ?>
				<input type="number" class="small-text" name="<?php echo esc_attr( $name ); ?>[default]" value="<?php echo $measured ? (int) $row['default'] : ''; ?>" min="1" max="<?php echo (int) Barista_Menu::AMOUNT_LIMIT; ?>" step="1" placeholder="1" />
			</label>
			<label><?php esc_html_e( 'Max', 'barista-orders' ); ?>
				<input type="number" class="small-text" name="<?php echo esc_attr( $name ); ?>[max]" value="<?php echo $measured ? (int) $row['max'] : ''; ?>" min="1" max="<?php echo (int) Barista_Menu::AMOUNT_LIMIT; ?>" step="1" placeholder="<?php echo (int) Barista_Menu::AMOUNT_DEFAULT_MAX; ?>" />
			</label>
		</span>
		<span class="barista-admin__opts" data-opts="extra"<?php echo 'extra' === $category ? '' : ' hidden'; ?>>
			<input type="text" name="<?php echo esc_attr( $name ); ?>[drinks]" value="<?php echo esc_attr( implode( ', ', isset( $row['drinks'] ) ? (array) $row['drinks'] : array() ) ); ?>" list="barista-drink-names" aria-label="<?php esc_attr_e( 'Drinks it goes with', 'barista-orders' ); ?>" placeholder="<?php esc_attr_e( 'Drinks it goes with, e.g. Mulled Wine', 'barista-orders' ); ?>" maxlength="1000" />
		</span>
		<?php
	}

	/**
	 * One featured drink in the editor.
	 *
	 * @param int|string $i       Row index.
	 * @param array      $row     As from Barista_Menu::featured().
	 * @param array      $choices Menu names by category, hidden ones included.
	 */
	private static function featured_row( $i, array $row, array $choices ) {
		$name   = 'featured[' . $i . ']';
		$lists  = Barista_Menu::lists();
		$select = static function ( $field, $category, $empty, $label ) use ( $name, $row, $choices, $lists ) {
			$options = $choices[ $category ];
			// Keep a name that's no longer on the menu, so saving doesn't silently change it.
			if ( '' !== $row[ $field ] && ! in_array( $row[ $field ], $options, true ) ) {
				array_unshift( $options, $row[ $field ] );
			}
			?>
			<select name="<?php echo esc_attr( $name . '[' . $field . ']' ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
				<?php if ( null !== $empty ) : ?>
					<option value=""><?php echo esc_html( $empty ); ?></option>
				<?php endif; ?>
				<?php foreach ( $options as $option ) : ?>
					<?php
					$note = ! in_array( $option, $choices[ $category ], true )
						? __( 'not on menu', 'barista-orders' )
						: ( in_array( $option, $lists[ $category . 's' ], true ) ? '' : __( 'hidden', 'barista-orders' ) );
					?>
					<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $row[ $field ], $option ); ?>><?php echo esc_html( $option . ( $note ? ' (' . $note . ')' : '' ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php
		};
		$offered = '__i__' === $i || ! $row['active'] || in_array( $row['label'], wp_list_pluck( Barista_Menu::featured_for_form(), 'label' ), true );
		?>
		<tr class="barista-admin__row" draggable="true">
			<?php self::handle_cell(); ?>
			<td>
				<input type="text" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $row['label'] ); ?>" aria-label="<?php esc_attr_e( 'Name', 'barista-orders' ); ?>" maxlength="200" placeholder="<?php esc_attr_e( 'e.g. Vanilla Latte', 'barista-orders' ); ?>" />
				<?php if ( ! $offered ) : ?>
					<?php $problem = Barista_Menu::featured_problem( $row ); ?>
					<span class="barista-admin__warn"><?php echo esc_html( __( 'Not on the order form.', 'barista-orders' ) . ' ' . ( $problem ? $problem : __( 'Its drink, sweetener, milk or an extra is hidden, missing or not offered with that drink.', 'barista-orders' ) ) ); ?></span>
				<?php elseif ( '__i__' !== $i && $row['active'] && empty( $row['sold_out'] ) ) : ?>
					<?php $out = Barista_Menu::featured_sold_out( $row, $lists ); ?>
					<?php if ( '' !== $out ) : ?>
						<?php /* translators: %s: the sold-out drink, sweetener or milk */ ?>
						<span class="description"><?php echo esc_html( sprintf( __( 'Shows as sold out: %s is sold out.', 'barista-orders' ), $out ) ); ?></span>
					<?php endif; ?>
				<?php endif; ?>
			</td>
			<td><?php $select( 'drink', 'drink', null, __( 'Base drink', 'barista-orders' ) ); ?></td>
			<td><?php $select( 'syrup', 'syrup', __( 'None', 'barista-orders' ), __( 'Sweetener', 'barista-orders' ) ); ?></td>
			<td><input type="number" class="small-text" name="<?php echo esc_attr( $name ); ?>[syrup_amount]" value="<?php echo ! empty( $row['syrup_amount'] ) ? (int) $row['syrup_amount'] : ''; ?>" min="1" max="<?php echo (int) Barista_Menu::AMOUNT_LIMIT; ?>" step="1" aria-label="<?php esc_attr_e( 'Sweetener amount', 'barista-orders' ); ?>" placeholder="<?php esc_attr_e( 'Default', 'barista-orders' ); ?>" /></td>
			<td><?php $select( 'milk', 'milk', __( 'Customer picks', 'barista-orders' ), __( 'Milk', 'barista-orders' ) ); ?></td>
			<td><input type="text" name="<?php echo esc_attr( $name ); ?>[extras]" value="<?php echo esc_attr( implode( ', ', $row['extras'] ) ); ?>" list="barista-extra-names" aria-label="<?php esc_attr_e( 'Extras it comes with', 'barista-orders' ); ?>" placeholder="<?php esc_attr_e( 'None', 'barista-orders' ); ?>" maxlength="1000" /></td>
			<td><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[needs_milk]" value="1" <?php checked( $row['needs_milk'] ); ?> aria-label="<?php esc_attr_e( 'Needs milk', 'barista-orders' ); ?>" /></td>
			<td class="barista-admin__stack">
				<input type="text" name="<?php echo esc_attr( $name ); ?>[group]" value="<?php echo esc_attr( $row['group'] ); ?>" aria-label="<?php esc_attr_e( 'Group', 'barista-orders' ); ?>" maxlength="60" placeholder="<?php esc_attr_e( 'Group, e.g. Coffee', 'barista-orders' ); ?>" />
				<input type="text" name="<?php echo esc_attr( $name ); ?>[description]" value="<?php echo esc_attr( $row['description'] ); ?>" aria-label="<?php esc_attr_e( 'Description', 'barista-orders' ); ?>" maxlength="300" placeholder="<?php esc_attr_e( 'Description (optional)', 'barista-orders' ); ?>" />
			</td>
			<td><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[active]" value="1" <?php checked( $row['active'] ); ?> aria-label="<?php esc_attr_e( 'Show on the order form', 'barista-orders' ); ?>" /></td>
			<td><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[sold_out]" value="1" <?php checked( ! empty( $row['sold_out'] ) ); ?> aria-label="<?php esc_attr_e( 'Sold out', 'barista-orders' ); ?>" /></td>
			<td><button type="button" class="button-link button-link-delete" data-remove><?php esc_html_e( 'Remove', 'barista-orders' ); ?></button></td>
		</tr>
		<?php
	}

	private static function handle_cell() {
		?>
		<td class="barista-admin__handle-col">
			<span class="barista-admin__handle dashicons dashicons-menu" aria-hidden="true"></span>
			<button type="button" class="button-link" data-move="-1" aria-label="<?php esc_attr_e( 'Move up', 'barista-orders' ); ?>"><span class="dashicons dashicons-arrow-up-alt2"></span></button>
			<button type="button" class="button-link" data-move="1" aria-label="<?php esc_attr_e( 'Move down', 'barista-orders' ); ?>"><span class="dashicons dashicons-arrow-down-alt2"></span></button>
		</td>
		<?php
	}

	private static function column_fields( array $source ) {
		$fields = array(
			'col_category' => __( 'Category', 'barista-orders' ),
			'col_value'    => __( 'Name', 'barista-orders' ),
			'col_active'   => __( 'Show', 'barista-orders' ),
			'col_sort'     => __( 'Sort', 'barista-orders' ),
			'col_milk'     => __( 'Needs milk', 'barista-orders' ),
		);
		?>
		<details class="barista-admin__columns">
			<summary><?php esc_html_e( 'One-tab layout: column names', 'barista-orders' ); ?></summary>
			<p class="description"><?php esc_html_e( 'Only used when the spreadsheet has no Drinks, Milks, Sweeteners or Featured tabs, and lists everything on one tab with a Category column. Show, Sort and Needs milk are optional; leave blank if you don\'t use them.', 'barista-orders' ); ?></p>
			<?php foreach ( $fields as $key => $label ) : ?>
				<p>
					<label><?php echo esc_html( $label ); ?>
						<input type="text" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $source[ $key ] ); ?>" class="regular-text" />
					</label>
				</p>
			<?php endforeach; ?>
		</details>
		<?php
	}

	/** A short fingerprint of stored rows, to spot a form opened before they changed. */
	private static function fingerprint( array $rows ) {
		return md5( (string) wp_json_encode( $rows ) );
	}

	/**
	 * True when the form was rendered from what is stored now. A missing
	 * fingerprint counts as stale, so an old page can't overwrite newer data.
	 */
	private static function is_fresh( $field, array $stored ) {
		$posted = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		return '' !== $posted && hash_equals( self::fingerprint( $stored ), $posted );
	}

	/**
	 * Remember sold-out ticks changed by hand, so the hourly re-import keeps
	 * them. Only rows that existed before and whose tick changed are noted.
	 *
	 * @param string  $prefix Key prefix: '' for menu rows (key starts with the category), 'featured' for featured drinks.
	 * @param array[] $before Rows as stored before the save.
	 * @param array[] $after  Rows as stored after the save.
	 */
	private static function note_hand_set( $prefix, array $before, array $after ) {
		$key  = static function ( $row ) use ( $prefix ) {
			return ( '' === $prefix ? $row['category'] : $prefix ) . '|' . strtolower( $row['label'] );
		};
		$was  = array();
		foreach ( $before as $row ) {
			$was[ $key( $row ) ] = ! empty( $row['sold_out'] );
		}
		$hand = get_option( self::HAND_SET_OPTION, array() );
		$hand = is_array( $hand ) ? $hand : array();
		$old  = $hand;
		foreach ( $after as $row ) {
			$k = $key( $row );
			if ( isset( $was[ $k ] ) && $was[ $k ] !== ! empty( $row['sold_out'] ) ) {
				$hand[ $k ] = ! empty( $row['sold_out'] );
			}
		}
		if ( $hand !== $old ) {
			update_option( self::HAND_SET_OPTION, $hand, false );
		}
	}

	public static function save_menu() {
		self::guard( 'barista_save_menu' );
		$before = Barista_Menu::all();
		if ( ! self::is_fresh( 'menu_fingerprint', $before ) ) {
			// Saving would overwrite changes made since this page was opened.
			self::back( 'barista-menu', __( 'The menu was changed somewhere else after this page was opened (another tab or device, or an import), so nothing was saved. This page now shows the current menu: please make your change again.', 'barista-orders' ), true );
		}
		$posted = isset( $_POST['menu'] ) && is_array( $_POST['menu'] ) ? wp_unslash( $_POST['menu'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field in Barista_Menu::save().
		$rows   = array();
		$sort   = array();
		foreach ( $posted as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$category          = isset( $row['category'] ) ? sanitize_key( $row['category'] ) : '';
			$sort[ $category ] = isset( $sort[ $category ] ) ? $sort[ $category ] + 1 : 1;
			$rows[]            = array(
				'category' => $category,
				'label'    => isset( $row['label'] ) ? sanitize_text_field( $row['label'] ) : '',
				'active'   => ! empty( $row['active'] ),
				'sold_out' => ! empty( $row['sold_out'] ),
				'milk'     => isset( $row['milk'] ) ? sanitize_key( $row['milk'] ) : '',
				'syrup'    => isset( $row['syrup'] ) ? sanitize_key( $row['syrup'] ) : '',
				'temp'     => isset( $row['temp'] ) ? sanitize_key( $row['temp'] ) : '',
				'unit'     => isset( $row['unit'] ) ? sanitize_text_field( $row['unit'] ) : '',
				'default'  => isset( $row['default'] ) ? absint( $row['default'] ) : 0,
				'max'      => isset( $row['max'] ) ? absint( $row['max'] ) : 0,
				'drinks'   => isset( $row['drinks'] ) ? sanitize_text_field( $row['drinks'] ) : '',
				'sort'     => $sort[ $category ],
			);
		}
		$saved = Barista_Menu::save( $rows );
		self::note_hand_set( '', $before, $saved );
		$c     = Barista_Menu::counts( $saved );
		/* translators: 1: drinks, 2: milks, 3: sweeteners, 4: extras */
		self::back( 'barista-menu', sprintf( __( 'Menu saved: %1$d drinks, %2$d milks, %3$d sweeteners, %4$d extras on show.', 'barista-orders' ), $c['drink'], $c['milk'], $c['syrup'], $c['extra'] ) );
	}

	public static function save_featured() {
		self::guard( 'barista_save_featured' );
		$before = Barista_Menu::featured();
		if ( ! self::is_fresh( 'featured_fingerprint', $before ) ) {
			// Saving would overwrite changes made since this page was opened.
			self::back( 'barista-menu', __( 'The featured drinks were changed somewhere else after this page was opened (another tab or device, or an import), so nothing was saved. This page now shows the current featured drinks: please make your change again.', 'barista-orders' ), true );
		}
		$posted = isset( $_POST['featured'] ) && is_array( $_POST['featured'] ) ? wp_unslash( $_POST['featured'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field in Barista_Menu::save_featured().
		$rows   = array();
		foreach ( array_values( array_filter( $posted, 'is_array' ) ) as $n => $row ) {
			$rows[] = array(
				'label'        => isset( $row['label'] ) ? $row['label'] : '',
				'drink'        => isset( $row['drink'] ) ? $row['drink'] : '',
				'syrup'        => isset( $row['syrup'] ) ? $row['syrup'] : '',
				'syrup_amount' => isset( $row['syrup_amount'] ) && is_scalar( $row['syrup_amount'] ) ? absint( $row['syrup_amount'] ) : 0,
				'milk'         => isset( $row['milk'] ) ? $row['milk'] : '',
				'extras'       => isset( $row['extras'] ) && is_scalar( $row['extras'] ) ? $row['extras'] : '',
				'needs_milk'   => ! empty( $row['needs_milk'] ),
				'group'        => isset( $row['group'] ) ? $row['group'] : '',
				'description'  => isset( $row['description'] ) ? $row['description'] : '',
				'active'       => ! empty( $row['active'] ),
				'sold_out'     => ! empty( $row['sold_out'] ),
				'sort'         => $n + 1,
			);
		}
		self::note_hand_set( 'featured', $before, Barista_Menu::save_featured( $rows ) );
		$shown = count( Barista_Menu::featured_for_form() );
		/* translators: %d: number of featured drinks */
		self::back( 'barista-menu', sprintf( _n( 'Featured drinks saved: %d on the order form.', 'Featured drinks saved: %d on the order form.', $shown, 'barista-orders' ), $shown ) );
	}

	private static function preview_key() {
		return 'barista_import_preview_' . get_current_user_id();
	}

	public static function import_preview() {
		self::guard( 'barista_import_preview' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$source = Barista_Menu::source();
		// "Turn off hourly re-import": saved straight away, nothing imported.
		if ( ! empty( $_POST['stop_sync'] ) ) {
			$source['auto_sync'] = false;
			Barista_Menu::save_source( $source );
			self::back( 'barista-menu', __( 'The hourly re-import is off. The menu was not changed.', 'barista-orders' ) );
		}
		// The submitted settings are only saved if the import is confirmed with Replace.
		$changes = array();
		foreach ( array( 'col_category', 'col_value', 'col_active', 'col_sort', 'col_milk' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$source[ $key ]  = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
				$changes[ $key ] = $source[ $key ];
			}
		}
		if ( '' === $source['col_category'] || '' === $source['col_value'] ) {
			self::back( 'barista-menu', __( 'The Category and Name column names are required.', 'barista-orders' ), true );
		}
		$from = isset( $_POST['from'] ) && 'file' === $_POST['from'] ? 'file' : 'sheet';

		if ( 'sheet' === $from ) {
			$source['sheet_url'] = isset( $_POST['sheet_url'] ) ? esc_url_raw( wp_unslash( $_POST['sheet_url'] ), array( 'https' ) ) : '';
			$key                 = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
			if ( ! empty( $_POST['clear_api_key'] ) ) {
				$source['api_key'] = '';
			} elseif ( '' !== $key ) {
				$source['api_key'] = $key;
			}
			$source['auto_sync'] = ! empty( $_POST['auto_sync'] );
			$changes             = array_merge(
				$changes,
				array(
					'sheet_url' => $source['sheet_url'],
					'api_key'   => $source['api_key'],
					'auto_sync' => $source['auto_sync'],
				)
			);
			$bundle              = Barista_Menu::bundle_from_sheet( $source['sheet_url'], $source['api_key'] );
		} else {
			$file = isset( $_FILES['menu_file'] ) ? $_FILES['menu_file'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( ! $file || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
				self::back( 'barista-menu', __( 'Please choose a spreadsheet file to upload.', 'barista-orders' ), true );
			}
			if ( $file['size'] > Barista_Menu::MAX_FILE_BYTES ) {
				self::back( 'barista-menu', __( 'That file is too large for a menu (over 2 MB).', 'barista-orders' ), true );
			}
			$bundle = Barista_Menu::bundle_from_file( $file['tmp_name'], sanitize_file_name( (string) $file['name'] ) );
		}
		// phpcs:enable

		if ( is_wp_error( $bundle ) ) {
			Barista_Menu::record_import( $from, $bundle );
			self::back( 'barista-menu', $bundle->get_error_message(), true );
		}
		set_transient(
			self::preview_key(),
			array(
				'from'   => $from,
				'bundle' => $bundle,
				'source' => $changes,
			),
			HOUR_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'admin.php?page=barista-menu' ) );
		exit;
	}

	public static function import_apply() {
		self::guard( 'barista_import_apply' );
		$preview = get_transient( self::preview_key() );
		delete_transient( self::preview_key() );
		if ( empty( $_POST['apply'] ) || ! is_array( $preview ) || empty( $preview['bundle']['rows'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			self::back( 'barista-menu', __( 'Import cancelled. The menu was not changed.', 'barista-orders' ) );
		}
		// Now confirmed: save the link, key, hourly tick and column names sent with
		// the preview. Before apply(), so the import's result is recorded on top.
		// save_source() also sets or clears the hourly schedule.
		if ( ! empty( $preview['source'] ) && is_array( $preview['source'] ) ) {
			Barista_Menu::save_source( array_merge( Barista_Menu::source(), $preview['source'] ) );
		}
		$saved = Barista_Menu::apply( $preview['bundle'], $preview['from'] );
		// A confirmed import takes the sheet's sold-out values; forget hand-set ones.
		delete_option( self::HAND_SET_OPTION );
		$c     = Barista_Menu::counts( $saved['rows'] );
		if ( is_array( $saved['featured'] ) ) {
			/* translators: 1: drinks, 2: milks, 3: sweeteners, 4: extras, 5: featured drinks */
			$message = sprintf( __( 'Menu replaced: %1$d drinks, %2$d milks, %3$d sweeteners, %4$d extras and %5$d featured drinks.', 'barista-orders' ), $c['drink'], $c['milk'], $c['syrup'], $c['extra'], count( $saved['featured'] ) );
		} else {
			/* translators: 1: drinks, 2: milks, 3: sweeteners */
			$message = sprintf( __( 'Menu replaced: %1$d drinks, %2$d milks, %3$d sweeteners.', 'barista-orders' ), $c['drink'], $c['milk'], $c['syrup'] );
		}
		self::back( 'barista-menu', $message );
	}

	// ── Settings ─────────────────────────────────────────────

	public static function settings_page() {
		$s = self::settings();
		?>
		<div class="wrap barista-admin">
			<h1><?php esc_html_e( 'Barista Settings', 'barista-orders' ); ?></h1>
			<?php self::notice(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'barista_save_settings' ); ?>
				<input type="hidden" name="action" value="barista_save_settings" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Ordering', 'barista-orders' ); ?></th>
						<td>
							<fieldset class="barista-admin__states">
								<legend class="screen-reader-text"><?php esc_html_e( 'Ordering', 'barista-orders' ); ?></legend>
								<?php foreach ( self::state_names() as $value => $name ) : ?>
									<label><input type="radio" name="order_state" value="<?php echo esc_attr( $value ); ?>" <?php checked( Barista_Orders::state(), $value ); ?> /> <?php echo esc_html( $name ); ?></label>
								<?php endforeach; ?>
								<?php // The state when this page was opened, so saving only changes it if it was changed here. ?>
								<input type="hidden" name="order_state_was" value="<?php echo esc_attr( Barista_Orders::state() ); ?>" />
							</fieldset>
							<p class="description"><?php esc_html_e( 'You can also switch this from the Barista Queue page. On a break or closed, customers still see the menu, frozen, with your message.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'What customers see', 'barista-orders' ); ?></th>
						<td class="barista-admin__state-texts">
							<fieldset>
								<legend><?php esc_html_e( 'Taking orders', 'barista-orders' ); ?></legend>
								<label for="barista-open-label"><?php esc_html_e( 'Status', 'barista-orders' ); ?></label>
								<input type="text" id="barista-open-label" name="open_label" class="regular-text" maxlength="80" value="<?php echo esc_attr( $s['open_label'] ); ?>" />
							</fieldset>
							<fieldset>
								<legend><?php esc_html_e( 'Taking a break', 'barista-orders' ); ?></legend>
								<label for="barista-break-label"><?php esc_html_e( 'Status', 'barista-orders' ); ?></label>
								<input type="text" id="barista-break-label" name="break_label" class="regular-text" maxlength="80" value="<?php echo esc_attr( $s['break_label'] ); ?>" />
								<label for="barista-paused"><?php esc_html_e( 'Message', 'barista-orders' ); ?></label>
								<textarea id="barista-paused" name="paused_message" rows="2" class="large-text"><?php echo esc_textarea( $s['paused_message'] ); ?></textarea>
							</fieldset>
							<fieldset>
								<legend><?php esc_html_e( 'Closed', 'barista-orders' ); ?></legend>
								<label for="barista-closed-label"><?php esc_html_e( 'Status', 'barista-orders' ); ?></label>
								<input type="text" id="barista-closed-label" name="closed_label" class="regular-text" maxlength="80" value="<?php echo esc_attr( $s['closed_label'] ); ?>" />
								<label for="barista-closed"><?php esc_html_e( 'Message', 'barista-orders' ); ?></label>
								<textarea id="barista-closed" name="closed_message" rows="2" class="large-text"><?php echo esc_textarea( $s['closed_message'] ); ?></textarea>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="barista-rate"><?php esc_html_e( 'Orders per browser', 'barista-orders' ); ?></label></th>
						<td>
							<input type="number" id="barista-rate" name="rate_limit" min="0" max="100" value="<?php echo esc_attr( $s['rate_limit'] ); ?>" class="small-text" />
							<span><?php esc_html_e( 'per 10 minutes (0 = no limit)', 'barista-orders' ); ?></span>
							<p class="description"><?php esc_html_e( 'Counted per browser, so customers on the same Wi-Fi each get their own limit.', 'barista-orders' ); ?></p>
							<p class="description">
								<?php
								printf(
									/* translators: %d: orders per 10 minutes from one network */
									esc_html__( 'Clearing browser data resets a browser\'s count, so there\'s also a ceiling of %d orders per 10 minutes from one network to stop flooding.', 'barista-orders' ),
									(int) Barista_Orders::network_limit( max( 1, (int) $s['rate_limit'] ) )
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Order numbers', 'barista-orders' ); ?></th>
						<td>
							<label><input type="checkbox" name="show_code_customer" value="1" <?php checked( ! empty( $s['show_code_customer'] ) ); ?> /> <?php esc_html_e( 'Show customers their order number on the order form', 'barista-orders' ); ?></label><br />
							<label><input type="checkbox" name="show_code_barista" value="1" <?php checked( ! empty( $s['show_code_barista'] ) ); ?> /> <?php esc_html_e( 'Show order numbers in the Barista Queue', 'barista-orders' ); ?></label>
							<p class="description"><?php esc_html_e( 'Each order gets a short number like K7Q2 for calling out at pickup. Turn these off to go by name only; make the name required (Order Form block → Required fields) so the barista can tell orders apart. Order numbers always show on the Orders admin page and in exports.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<?php $sound = self::alert_sound(); ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'New order sound', 'barista-orders' ); ?></th>
						<td>
							<div class="barista-admin__sound" data-sound-picker data-url="<?php echo esc_url( $sound ? $sound['url'] : '' ); ?>" data-max="<?php echo (int) self::ALERT_MAX_SECONDS; ?>" data-builtin="<?php esc_attr_e( 'Built-in chime', 'barista-orders' ); ?>">
								<input type="hidden" name="alert_sound" value="<?php echo (int) ( $sound ? $sound['id'] : 0 ); ?>" data-sound-id />
								<p class="barista-admin__sound-name">
									<span class="dashicons dashicons-format-audio" aria-hidden="true"></span>
									<strong data-sound-name><?php echo esc_html( $sound ? $sound['name'] : __( 'Built-in chime', 'barista-orders' ) ); ?></strong>
								</p>
								<p class="barista-admin__sound-actions">
									<button type="button" class="button" data-sound-play><?php esc_html_e( 'Play', 'barista-orders' ); ?></button>
									<button type="button" class="button" data-sound-choose><?php esc_html_e( 'Choose sound…', 'barista-orders' ); ?></button>
									<button type="button" class="button-link" data-sound-reset <?php echo $sound ? '' : 'hidden'; ?>><?php esc_html_e( 'Use the built-in chime', 'barista-orders' ); ?></button>
								</p>
								<p class="description" data-sound-error hidden></p>
							</div>
							<p class="description">
								<?php
								printf(
									/* translators: %d: seconds */
									esc_html__( 'Plays in the Barista Queue when a new order arrives. Pick or upload an MP3, M4A, WAV or OGG; short is best, and anything longer than %d seconds is cut off. Save settings to use it. Sound is still turned on or off on each barista device.', 'barista-orders' ),
									(int) self::ALERT_MAX_SECONDS
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'New order alerts', 'barista-orders' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="alert_repeat" value="1" <?php checked( ! empty( $s['alert_repeat'] ) ); ?> />
								<?php esc_html_e( 'Keep alerting until a barista acknowledges each new order', 'barista-orders' ); ?>
							</label>
							<p>
								<label for="barista-alert-every"><?php esc_html_e( 'Repeat the sound every', 'barista-orders' ); ?></label>
								<input type="number" id="barista-alert-every" name="alert_every" min="10" max="600" step="5" value="<?php echo esc_attr( (int) $s['alert_every'] ); ?>" class="small-text" />
								<?php esc_html_e( 'seconds', 'barista-orders' ); ?>
							</p>
							<p class="description"><?php esc_html_e( 'New orders are highlighted in the Barista Queue and the sound repeats until someone taps the order (or starts or cancels it). Acknowledging on one device stops the alert on every barista device. When this is off, the sound plays once per new order.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="barista-asap-grace"><?php esc_html_e( 'ASAP orders', 'barista-orders' ); ?></label></th>
						<td>
							<?php esc_html_e( 'Count as late after', 'barista-orders' ); ?>
							<input type="number" id="barista-asap-grace" name="asap_grace" min="0" max="60" value="<?php echo esc_attr( (int) $s['asap_grace'] ); ?>" class="small-text" />
							<?php esc_html_e( 'minutes', 'barista-orders' ); ?>
							<p class="description"><?php esc_html_e( 'When a customer picks ASAP, the Barista Queue shows "ASAP" and gives you this long to make it before marking it late. Orders for a set time are late from that time.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="barista-min-lead"><?php esc_html_e( 'Earliest pickup', 'barista-orders' ); ?></label></th>
						<td>
							<?php esc_html_e( 'At least', 'barista-orders' ); ?>
							<input type="number" id="barista-min-lead" name="min_lead" min="0" max="120" step="5" value="<?php echo esc_attr( (int) $s['min_lead'] ); ?>" class="small-text" />
							<?php esc_html_e( 'minutes from when the order is placed', 'barista-orders' ); ?>
							<p class="description"><?php esc_html_e( 'The soonest time a customer can pick on the order form. Quick-pick times shorter than this are hidden. Doesn\'t apply to ASAP orders.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="barista-queue-sort"><?php esc_html_e( 'Queue: default sort', 'barista-orders' ); ?></label></th>
						<td>
							<select id="barista-queue-sort" name="queue_sort">
								<?php foreach ( self::queue_sorts() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $s['queue_sort'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'How the Not started and In progress columns are ordered when the Barista Queue opens. Completed orders always show the most recently finished first.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="barista-queue-drink"><?php esc_html_e( 'Queue: default drink filter', 'barista-orders' ); ?></label></th>
						<td>
							<select id="barista-queue-drink" name="queue_drink">
								<option value=""><?php esc_html_e( 'All drinks', 'barista-orders' ); ?></option>
								<?php foreach ( Barista_Menu::lists()['drinks'] as $drink ) : ?>
									<option value="<?php echo esc_attr( $drink ); ?>" <?php selected( $s['queue_drink'], $drink ); ?>><?php echo esc_html( $drink ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Showing one drink hides orders without it until a barista taps "Clear filters". "All drinks" is recommended.', 'barista-orders' ); ?></p>
							<p class="description"><?php esc_html_e( 'Baristas can still change the sort and filter on their device; it\'s remembered there until you change these defaults.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Barista Queue page', 'barista-orders' ); ?></th>
						<td>
							<p class="description"><?php esc_html_e( 'Add the "Barista Queue" block to a page, then set the page\'s Visibility to "Password protected" in the editor. Anyone with that password can work the queue; administrators can always open it.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Queue: select mode', 'barista-orders' ); ?></th>
						<td>
							<label><input type="checkbox" name="barista_delete" value="1" <?php checked( ! empty( $s['barista_delete'] ) ); ?> /> <?php esc_html_e( 'Let baristas delete orders from the Barista Queue', 'barista-orders' ); ?></label>
							<p class="description"><?php esc_html_e( 'In the queue, Select lets baristas archive orders (with Undo) and, if this is on, delete them permanently. Anyone with the queue page\'s password can do this. Turn it off to allow archiving only.', 'barista-orders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Uninstall', 'barista-orders' ); ?></th>
						<td><label><input type="checkbox" name="delete_data" value="1" <?php checked( $s['delete_data'] ); ?> /> <?php esc_html_e( 'Delete all orders and the menu when the plugin is deleted', 'barista-orders' ); ?></label></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/** The posted new-order sound: an audio attachment ID, or 0 for the chime. */
	private static function posted_sound() {
		$id = isset( $_POST['alert_sound'] ) ? absint( $_POST['alert_sound'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		return $id && 0 === strpos( (string) get_post_mime_type( $id ), 'audio/' ) ? $id : 0;
	}

	public static function save_settings() {
		self::guard( 'barista_save_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		update_option(
			self::SETTINGS_OPTION,
			array(
				'open_label'     => isset( $_POST['open_label'] ) && '' !== trim( wp_unslash( $_POST['open_label'] ) ) ? sanitize_text_field( wp_unslash( $_POST['open_label'] ) ) : __( 'Open and taking orders', 'barista-orders' ),
				'break_label'    => isset( $_POST['break_label'] ) && '' !== trim( wp_unslash( $_POST['break_label'] ) ) ? sanitize_text_field( wp_unslash( $_POST['break_label'] ) ) : __( 'Taking a break', 'barista-orders' ),
				'paused_message' => isset( $_POST['paused_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['paused_message'] ) ) : '',
				'closed_label'   => isset( $_POST['closed_label'] ) && '' !== trim( wp_unslash( $_POST['closed_label'] ) ) ? sanitize_text_field( wp_unslash( $_POST['closed_label'] ) ) : __( 'Closed', 'barista-orders' ),
				'closed_message' => isset( $_POST['closed_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['closed_message'] ) ) : '',
				'rate_limit'     => isset( $_POST['rate_limit'] ) ? min( 100, absint( $_POST['rate_limit'] ) ) : 10,
				'delete_data'    => ! empty( $_POST['delete_data'] ),
				'barista_delete' => ! empty( $_POST['barista_delete'] ),
				'queue_sort'     => isset( $_POST['queue_sort'] ) && isset( self::queue_sorts()[ sanitize_key( wp_unslash( $_POST['queue_sort'] ) ) ] ) ? sanitize_key( wp_unslash( $_POST['queue_sort'] ) ) : 'pickup',
				'queue_drink'    => isset( $_POST['queue_drink'] ) && in_array( wp_unslash( $_POST['queue_drink'] ), Barista_Menu::lists()['drinks'], true ) ? sanitize_text_field( wp_unslash( $_POST['queue_drink'] ) ) : '',
				'alert_sound'    => self::posted_sound(),
				'asap_grace'     => isset( $_POST['asap_grace'] ) ? min( 60, absint( $_POST['asap_grace'] ) ) : 5,
				'min_lead'       => isset( $_POST['min_lead'] ) ? min( 120, absint( $_POST['min_lead'] ) ) : 10,
				'alert_repeat'   => ! empty( $_POST['alert_repeat'] ),
				'alert_every'    => isset( $_POST['alert_every'] ) ? max( 10, min( 600, absint( $_POST['alert_every'] ) ) ) : 30,
				'show_code_customer' => ! empty( $_POST['show_code_customer'] ),
				'show_code_barista'  => ! empty( $_POST['show_code_barista'] ),
			),
			false
		);
		// Only change Open / Break / Closed if it was changed on this page, so an
		// old Settings tab doesn't undo a switch made since on the queue screen.
		// A page without the "was" field (opened before this update) leaves it alone.
		if ( isset( $_POST['order_state'], $_POST['order_state_was'] ) ) {
			$state = sanitize_key( wp_unslash( $_POST['order_state'] ) );
			if ( sanitize_key( wp_unslash( $_POST['order_state_was'] ) ) !== $state ) {
				Barista_Orders::set_state( $state );
			}
		}
		// phpcs:enable
		self::back( 'barista-settings', __( 'Settings saved.', 'barista-orders' ) );
	}
}
