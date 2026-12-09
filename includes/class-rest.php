<?php
/**
 * REST routes under barista/v1.
 *
 * Public:  POST /order, GET /order/{code}?token=, GET /status
 * Barista: GET /queue, POST /queue/{id}, POST /queue/{id}/ack, POST /accepting   (page token or capability)
 * Editor:  GET /menu
 *
 * @package BaristaOrders
 */

defined( 'ABSPATH' ) || exit;

class Barista_Rest {

	const NS = 'barista/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$barista = array( 'Barista_Access', 'check_request' );

		register_rest_route(
			self::NS,
			'/order',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_order' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/order/(?P<code>[A-Za-z0-9]{4,8})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'order_status' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/queue',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'queue' ),
				'permission_callback' => $barista,
			)
		);

		register_rest_route(
			self::NS,
			'/queue/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'set_status' ),
				'permission_callback' => $barista,
				'args'                => array(
					'status' => array(
						'type'     => 'string',
						'enum'     => Barista_Orders::STATUSES,
						'required' => true,
					),
				),
			)
		);

		// The queue works drink by drink: set the status of some drinks in an order.
		register_rest_route(
			self::NS,
			'/queue/(?P<id>\d+)/drinks',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'set_drink_status' ),
				'permission_callback' => $barista,
				'args'                => array(
					'items'  => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
					'status' => array(
						'type'     => 'string',
						'enum'     => Barista_Orders::DRINK_STATUSES,
						'required' => true,
					),
					// What the device showed when it was tapped: the order's status and
					// those drinks' status. See Barista_Orders::set_drink_status().
					'seen'   => array(
						'type' => 'string',
						'enum' => Barista_Orders::STATUSES,
					),
					'from'   => array(
						'type' => 'string',
						'enum' => Barista_Orders::DRINK_STATUSES,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/queue/(?P<id>\d+)/ack',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'acknowledge' ),
				'permission_callback' => $barista,
			)
		);

		register_rest_route(
			self::NS,
			'/queue/bulk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'bulk' ),
				'permission_callback' => $barista,
				'args'                => array(
					'ids'    => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
					'action' => array(
						'type'     => 'string',
						'enum'     => array( 'archive', 'unarchive', 'delete' ),
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/accepting',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'set_accepting' ),
				'permission_callback' => $barista,
				'args'                => array(
					// "open", "break" or "closed"; the older on/off "accepting" still works.
					'state'     => array(
						'type' => 'string',
						'enum' => Barista_Orders::ORDER_STATES,
					),
					'accepting' => array(
						'type' => 'boolean',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/menu',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'menu' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);
	}

	/** Never let a page or proxy cache these answers. */
	private static function fresh( $data, $status = 200 ) {
		$response = rest_ensure_response( $data );
		$response->set_status( $status );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}

	public static function create_order( WP_REST_Request $request ) {
		$input = (array) $request->get_json_params();
		// The same order sent again because its answer never arrived: confirm
		// the one already placed rather than make the drinks twice.
		$again = Barista_Orders::replayed( $input );
		if ( $again ) {
			unset( $again['id'] );
			return self::fresh( $again );
		}
		$device = (string) $request->get_param( 'device' );
		if ( Barista_Orders::rate_limited( $device ) ) {
			return new WP_Error( 'barista_rate_limited', __( 'Too many orders from this device. Please wait a few minutes or order at the counter.', 'barista-orders' ), array( 'status' => 429 ) );
		}
		$result = Barista_Orders::create( $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		Barista_Orders::rate_count( $device );
		// The customer only needs the code and token; the internal id would
		// reveal how many orders the café has taken.
		unset( $result['id'] );
		return self::fresh( $result, 201 );
	}

	public static function order_status( WP_REST_Request $request ) {
		$order = Barista_Orders::get_public( $request['code'], $request['token'] );
		if ( ! $order ) {
			return new WP_Error( 'barista_not_found', __( 'Order not found.', 'barista-orders' ), array( 'status' => 404 ) );
		}
		// Only the customer holds the token, so returning their own order is fine.
		return self::fresh(
			array(
				'code'   => $order['code'],
				'status' => $order['status'],
				// When it last changed, so Past orders can tell how long ago it was ready.
				'updatedAt' => $order['updatedAt'],
				'pickup' => $order['pickup'],
				'asap'   => $order['asap'],
				// With new-order alerts on, the customer also sees when a barista has seen it.
				'accepted'   => $order['acknowledged'],
				'acceptStep' => (bool) Barista_Admin::setting( 'alert_repeat' ),
				'name'   => $order['name'],
				'items'  => $order['items'],
			)
		);
	}

	/** What the order form shows: the state, its status text and message. */
	private static function state_payload() {
		$state = Barista_Orders::state();
		return array(
			'accepting' => 'open' === $state,
			'state'     => $state,
			'label'     => Barista_Admin::state_label( $state ),
			'openLabel' => Barista_Admin::state_label( 'open' ),
			'message'   => 'open' === $state ? '' : Barista_Admin::paused_message( $state ),
			// So order forms that are already open grey out what has run out since.
			'soldOut'   => self::sold_out(),
		);
	}

	/**
	 * What's sold out right now: drinks, milks, sweeteners, extras, the
	 * featured drinks that can't be ordered, and those ticked Sold out
	 * themselves (rather than because something they're made with ran out).
	 */
	private static function sold_out() {
		$out = array_map( 'array_values', Barista_Menu::lists()['sold_out'] );
		$out['featured']       = array();
		$out['featuredItself'] = array();
		foreach ( Barista_Menu::featured_for_form() as $f ) {
			if ( $f['sold_out'] ) {
				$out['featured'][] = $f['label'];
			}
			if ( $f['sold_out_itself'] ) {
				$out['featuredItself'][] = $f['label'];
			}
		}
		return $out;
	}

	public static function status() {
		return self::fresh( self::state_payload() );
	}

	public static function queue() {
		return self::fresh(
			array(
				'accepting' => Barista_Orders::is_accepting(),
				'state'     => Barista_Orders::state(),
				'now'       => ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( DATE_ATOM ),
				'orders'    => Barista_Orders::queue(),
			)
		);
	}

	public static function set_status( WP_REST_Request $request ) {
		$order = Barista_Orders::set_status( (int) $request['id'], $request['status'] );
		return is_wp_error( $order ) ? $order : self::fresh( $order );
	}

	public static function set_drink_status( WP_REST_Request $request ) {
		$order = Barista_Orders::set_drink_status( (int) $request['id'], (array) $request['items'], $request['status'], (string) $request['seen'], (string) $request['from'] );
		return is_wp_error( $order ) ? $order : self::fresh( $order );
	}

	public static function bulk( WP_REST_Request $request ) {
		if ( 'delete' === $request['action'] && ! Barista_Admin::setting( 'barista_delete' ) ) {
			return new WP_Error( 'barista_no_delete', __( 'Deleting orders from the Barista Queue is turned off in Barista → Settings. Archive them instead.', 'barista-orders' ), array( 'status' => 403 ) );
		}
		$count = Barista_Orders::bulk( (array) $request['ids'], $request['action'] );
		return self::fresh( array( 'count' => $count ) );
	}

	public static function acknowledge( WP_REST_Request $request ) {
		$order = Barista_Orders::acknowledge( (int) $request['id'] );
		return is_wp_error( $order ) ? $order : self::fresh( $order );
	}

	public static function set_accepting( WP_REST_Request $request ) {
		if ( null !== $request['state'] ) {
			Barista_Orders::set_state( $request['state'] );
		} elseif ( null !== $request['accepting'] ) {
			Barista_Orders::set_accepting( (bool) $request['accepting'] );
		} else {
			return new WP_Error( 'barista_state', __( 'Choose open, break or closed.', 'barista-orders' ), array( 'status' => 400 ) );
		}
		return self::fresh( self::state_payload() );
	}

	public static function menu() {
		$lists = Barista_Menu::lists();
		return self::fresh(
			array(
				'drinks'       => $lists['drinks'],
				'milks'        => $lists['milks'],
				'syrups'       => $lists['syrups'],
				'extras'       => $lists['extras'],
				'milkRequired' => $lists['milk_required'],
				'drinkOptions' => (object) $lists['drink_options'],
				'syrupAmounts' => (object) $lists['syrup_amounts'],
				'soldOut'      => $lists['sold_out'],
				'openLabel'    => Barista_Admin::state_label( 'open' ),
				'featured'     => array_map(
					static function ( $f ) {
						return array(
							'label'       => $f['label'],
							'drink'       => $f['drink'],
							'syrup'       => $f['syrup'],
							'syrupAmount' => $f['syrup_amount'],
							'milk'        => $f['milk'],
							'extras'      => $f['extras'],
							'group'       => $f['group'],
							'description' => $f['description'],
							'soldOut'     => $f['sold_out'],
						);
					},
					Barista_Menu::featured_for_form()
				),
				'menuUrl'      => admin_url( 'admin.php?page=barista-menu' ),
			)
		);
	}
}
