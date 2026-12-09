<?php
/**
 * Orders: validation, storage, the barista queue and statuses.
 *
 * @package BaristaOrders
 */

defined( 'ABSPATH' ) || exit;

class Barista_Orders {

	const STATUSES         = array( 'new', 'in_progress', 'complete', 'cancelled' );
	const DRINK_STATUSES   = array( 'new', 'in_progress', 'complete' ); // Cancelling is for whole orders.
	const ACCEPTING_OPTION = 'barista_accepting_orders'; // Pre-2.26 on/off flag, kept in step.
	const STATE_OPTION     = 'barista_order_state';
	const ORDER_STATES     = array( 'open', 'break', 'closed' );
	const MAX_DRINKS       = 12;

	public static function default_required() {
		return array(
			'name'    => true,
			'drink'   => true,
			'iced'    => false,
			'milk'    => false,
			'syrup'   => false,
			'arrival' => true,
			'note'    => false,
		);
	}

	/**
	 * Taking orders ("open"), taking a break ("break") or closed ("closed").
	 * Sites that were paused before the three states existed are on a break.
	 */
	public static function state() {
		$state = get_option( self::STATE_OPTION );
		if ( in_array( $state, self::ORDER_STATES, true ) ) {
			return $state;
		}
		return '0' === (string) get_option( self::ACCEPTING_OPTION, '1' ) ? 'break' : 'open';
	}

	public static function set_state( $state ) {
		if ( ! in_array( $state, self::ORDER_STATES, true ) ) {
			return;
		}
		update_option( self::STATE_OPTION, $state, true );
		update_option( self::ACCEPTING_OPTION, 'open' === $state ? '1' : '0', true );
	}

	public static function is_accepting() {
		return 'open' === self::state();
	}

	/** On = open; off = a break. */
	public static function set_accepting( $on ) {
		self::set_state( $on ? 'open' : 'break' );
	}

	// ── Create ───────────────────────────────────────────────

	/**
	 * Validate and store an order.
	 *
	 * @param array $input { name, arrival: "HH:MM", items: [ { drink, featured, iced, milk, syrup, syrup_amount, extras, note } ], required }
	 * @return array|WP_Error { id, code, token, pickup }
	 */
	/**
	 * The order form sends a random ID with each order and keeps it until it
	 * gets our answer. If the answer is lost (flaky Wi-Fi) and the customer
	 * taps Place order again, the same ID arrives with the same drinks.
	 *
	 * @return array|null { key: transient name, sig: fingerprint of the name and drinks }
	 */
	private static function request_mark( array $input ) {
		$request = isset( $input['request'] ) && is_string( $input['request'] ) ? $input['request'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $request ) ) {
			return null;
		}
		$what = array(
			isset( $input['name'] ) ? $input['name'] : '',
			isset( $input['items'] ) ? $input['items'] : array(),
		);
		return array(
			'key' => 'barista_req_' . md5( $request ),
			'sig' => md5( (string) wp_json_encode( $what ) ),
		);
	}

	/**
	 * The order this very request already placed in the last ten minutes, so
	 * a retry gets its confirmation instead of a second order. A changed
	 * basket is a new order, whatever ID it carries.
	 *
	 * @return array|null { id, code, token, pickup }
	 */
	public static function replayed( array $input ) {
		$mark = self::request_mark( $input );
		$done = $mark ? get_transient( $mark['key'] ) : false;
		if ( ! is_array( $done ) || ! isset( $done['sig'], $done['order']['id'] ) || $done['sig'] !== $mark['sig'] ) {
			return null;
		}
		return self::get( $done['order']['id'] ) ? $done['order'] : null;
	}

	public static function create( array $input ) {
		if ( ! self::is_accepting() ) {
			return new WP_Error( 'barista_paused', Barista_Admin::paused_message(), array( 'status' => 409 ) );
		}

		$clip = static function ( $value, $max, $textarea = false ) {
			$value = is_scalar( $value ) ? (string) $value : '';
			$value = $textarea ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
			return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
		};

		$name    = $clip( isset( $input['name'] ) ? $input['name'] : '', 100 );
		$arrival = $clip( isset( $input['arrival'] ) ? $input['arrival'] : '', 10 );
		$items   = isset( $input['items'] ) && is_array( $input['items'] ) ? array_values( array_filter( $input['items'], 'is_array' ) ) : array();

		// Required flags come from the block that rendered the form.
		$required = isset( $input['required'] ) && is_array( $input['required'] ) ? array_map( 'rest_sanitize_boolean', $input['required'] ) : array();
		$required = wp_parse_args( $required, self::default_required() );

		$errors = array();
		if ( ! $items ) {
			$errors['items'] = __( 'Add at least one drink to your order.', 'barista-orders' );
		} elseif ( count( $items ) > self::MAX_DRINKS ) {
			/* translators: %d: maximum drinks */
			$errors['items'] = sprintf( __( 'Please split this into orders of %d drinks or fewer.', 'barista-orders' ), self::MAX_DRINKS );
		}
		if ( ! empty( $required['name'] ) && '' === $name ) {
			$errors['name'] = __( 'Add a name so we know whose order it is.', 'barista-orders' );
		}

		// "As soon as possible": the pickup time is when it was placed, and the
		// queue gives the barista a grace period before calling it late.
		$asap   = ! empty( $input['asap'] ) && rest_sanitize_boolean( $input['asap'] );
		$pickup = self::pickup_from_instant( isset( $input['pickupAt'] ) ? $input['pickupAt'] : '' );
		if ( ! $pickup ) {
			$pickup = self::pickup_datetime( $arrival );
		}
		if ( ! $pickup ) {
			$errors['arrival'] = __( 'Please choose a valid pickup time.', 'barista-orders' );
		} elseif ( ! $asap ) {
			// A set time must leave the bar its prep time. Two minutes of slack
			// covers a phone clock that runs slow and time spent submitting.
			$lead = (int) Barista_Admin::setting( 'min_lead' );
			if ( $lead > 0 && $pickup->getTimestamp() < time() + ( $lead - 2 ) * MINUTE_IN_SECONDS ) {
				/* translators: %d: minutes */
				$errors['arrival'] = sprintf( __( 'Please pick a time at least %d minutes from now.', 'barista-orders' ), $lead );
			}
		}

		$lists = Barista_Menu::lists();
		$clean = array();
		foreach ( $items as $n => $item ) {
			$drink = array(
				'drink' => $clip( isset( $item['drink'] ) ? $item['drink'] : '', 200 ),
				'iced'  => strtolower( $clip( isset( $item['iced'] ) ? $item['iced'] : '', 3 ) ),
				'milk'  => $clip( isset( $item['milk'] ) ? $item['milk'] : '', 200 ),
				'syrup' => $clip( isset( $item['syrup'] ) ? $item['syrup'] : '', 200 ),
				'note'  => $clip( isset( $item['note'] ) ? $item['note'] : '', 500, true ),
			);
			$extras = array();
			foreach ( isset( $item['extras'] ) && is_array( $item['extras'] ) ? $item['extras'] : array() as $extra ) {
				$extra = $clip( $extra, 200 );
				if ( '' !== $extra && ! in_array( $extra, $extras, true ) ) {
					$extras[] = $extra;
				}
			}
			// Which questions this drink asks: Mulled Wine might ask none of them.
			$options = Barista_Menu::drink_options( $drink['drink'], $lists );
			$asks    = array(
				'milk'  => 'none' !== $options['milk'],
				'syrup' => 'none' !== $options['syrup'],
				'iced'  => 'both' === $options['temp'],
			);
			// A featured drink only counts if the drink still matches it (same base and syrup; its extras can come off).
			$featured = Barista_Menu::match_featured( $clip( isset( $item['featured'] ) ? $item['featured'] : '', 200 ), $drink['drink'], $drink['syrup'] );
			/* translators: %d: drink number in the order */
			$prefix = sprintf( __( 'Drink %d: ', 'barista-orders' ), $n + 1 );
			foreach ( $drink as $field => $value ) {
				if ( ! empty( $required[ $field ] ) && '' === $value && ( ! isset( $asks[ $field ] ) || $asks[ $field ] ) ) {
					$errors['items'] = $prefix . __( 'a required choice is missing.', 'barista-orders' );
				}
			}
			foreach ( array( 'drink' => 'drinks', 'milk' => 'milks', 'syrup' => 'syrups' ) as $field => $list ) {
				if ( '' !== $drink[ $field ] && ! Barista_Menu::is_allowed( $list, $drink[ $field ] ) ) {
					$errors['items'] = $prefix . __( 'that option is no longer on the menu.', 'barista-orders' );
				}
			}
			// Sold out since the customer opened the form.
			$picked = array( array( 'drink', $drink['drink'] ), array( 'milk', $drink['milk'] ), array( 'syrup', $drink['syrup'] ) );
			foreach ( $extras as $extra ) {
				$picked[] = array( 'extra', $extra );
			}
			foreach ( $picked as list( $category, $label ) ) {
				if ( Barista_Menu::is_sold_out( $category, $label, $lists ) ) {
					/* translators: %s: drink, milk, sweetener or extra */
					$errors['items'] = $prefix . sprintf( __( 'sorry, %s just sold out. Please pick something else.', 'barista-orders' ), $label );
				}
			}
			if ( $featured ) {
				// Judge it by the milk the customer picked, not the one it starts
				// with: swapping away from a sold-out milk is fine.
				$gone = Barista_Menu::featured_sold_out( array_merge( $featured, array( 'sold_out' => $featured['sold_out_itself'], 'milk' => $drink['milk'] ) ), $lists );
				if ( '' !== $gone ) {
					/* translators: %s: featured drink, or what it's made with */
					$errors['items'] = $prefix . sprintf( __( 'sorry, %s just sold out. Please pick something else.', 'barista-orders' ), $gone );
				}
			}
			foreach ( array( 'milk', 'syrup' ) as $field ) {
				if ( ! $asks[ $field ] && '' !== $drink[ $field ] ) {
					/* translators: %s: drink name */
					$errors['items'] = $prefix . sprintf( 'milk' === $field ? __( '%s isn\'t made with milk.', 'barista-orders' ) : __( '%s doesn\'t take a sweetener.', 'barista-orders' ), $drink['drink'] );
				}
			}
			$milk_required = ! empty( $required['milk'] ) || 'required' === $options['milk'] || ( $featured && $featured['needs_milk'] );
			if ( '' !== $drink['drink'] && '' === $drink['milk'] && $asks['milk'] && $milk_required ) {
				$errors['items'] = $prefix . __( 'please choose a milk.', 'barista-orders' );
			}
			if ( '' !== $drink['iced'] && ! in_array( $drink['iced'], array( 'yes', 'no' ), true ) ) {
				$errors['items'] = $prefix . __( 'please choose hot or iced.', 'barista-orders' );
			}
			// A drink served one way only is stored that way, whatever was sent.
			if ( 'hot' === $options['temp'] || 'iced' === $options['temp'] ) {
				$only = 'iced' === $options['temp'] ? 'yes' : 'no';
				if ( '' !== $drink['iced'] && $only !== $drink['iced'] ) {
					/* translators: %s: drink name */
					$errors['items'] = $prefix . sprintf( 'yes' === $only ? __( '%s is only served iced.', 'barista-orders' ) : __( '%s is only served hot.', 'barista-orders' ), $drink['drink'] );
				}
				$drink['iced'] = $only;
			}
			if ( count( $extras ) > Barista_Menu::MAX_EXTRAS || array_diff( $extras, $options['extras'] ) ) {
				$errors['items'] = $prefix . __( 'one of its extras isn\'t offered with that drink any more.', 'barista-orders' );
			}
			$drink['extras']   = wp_json_encode( array_values( $extras ) );
			$drink['featured'] = $featured ? $featured['label'] : '';

			// How much sweetener: what was chosen, else what the featured drink
			// starts with, else the sweetener's default. Unmeasured sweeteners have none.
			$measure = Barista_Menu::syrup_amount_for( $drink['syrup'], $lists );
			$amount  = 0;
			if ( $measure ) {
				$sent = isset( $item['syrup_amount'] ) && is_scalar( $item['syrup_amount'] ) ? trim( (string) $item['syrup_amount'] ) : '';
				if ( '' === $sent || '0' === $sent ) {
					$amount = $featured && $featured['syrup'] === $drink['syrup'] && $featured['syrup_amount'] ? $featured['syrup_amount'] : $measure['default'];
				} elseif ( ctype_digit( $sent ) && (int) $sent >= 1 && (int) $sent <= $measure['max'] ) {
					$amount = (int) $sent;
				} else {
					/* translators: 1: most allowed, 2: unit, plural (pumps), 3: sweetener */
					$errors['items'] = $prefix . sprintf( __( 'choose 1 to %1$d %2$s of %3$s.', 'barista-orders' ), $measure['max'], $measure['units'], $drink['syrup'] );
				}
			}
			$drink['syrup_amount']  = $amount;
			$drink['syrup_measure'] = Barista_Menu::measure_text( $amount, $measure );
			$clean[]                = $drink;
		}

		if ( $errors ) {
			return new WP_Error(
				'barista_invalid_order',
				isset( $errors['items'] ) ? $errors['items'] : __( 'Please check the highlighted fields.', 'barista-orders' ),
				array(
					'status' => 400,
					'fields' => $errors,
				)
			);
		}

		global $wpdb;
		$now   = current_time( 'mysql' );
		$code  = self::unique_code();
		$token = wp_generate_password( 24, false, false );

		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Barista_Install::orders_table(),
			array(
				'code'         => $code,
				'name'         => $name,
				'pickup_at'    => $pickup->format( 'Y-m-d H:i:s' ),
				'asap'         => $asap ? 1 : 0,
				'status'       => 'new',
				'public_token' => $token,
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		if ( ! $ok ) {
			return new WP_Error( 'barista_db', __( 'Sorry, we couldn\'t save your order. Please try again.', 'barista-orders' ), array( 'status' => 500 ) );
		}
		$order_id = (int) $wpdb->insert_id;

		foreach ( $clean as $position => $drink ) {
			$wpdb->insert( Barista_Install::items_table(), array_merge( $drink, array( 'order_id' => $order_id, 'position' => $position ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * Fires after an order is stored.
		 *
		 * @param int   $order_id Order ID.
		 * @param array $order    The order as returned by get().
		 */
		do_action( 'barista_order_created', $order_id, self::get( $order_id ) );

		$result = array(
			'id'     => $order_id,
			'code'   => $code,
			'token'  => $token,
			'pickup' => $pickup->format( 'H:i' ),
		);
		$mark   = self::request_mark( $input );
		if ( $mark ) {
			set_transient( $mark['key'], array( 'sig' => $mark['sig'], 'order' => $result ), 10 * MINUTE_IN_SECONDS );
		}
		return $result;
	}

	/**
	 * The exact pickup moment from the customer's device (ISO 8601 with
	 * offset), converted to the site's time zone. Independent of whether the
	 * site's time zone setting matches the customer's phone. Accepts from an
	 * hour ago to a day ahead.
	 */
	private static function pickup_from_instant( $iso ) {
		if ( ! is_string( $iso ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $iso ) ) {
			return null;
		}
		try {
			$when = new DateTimeImmutable( $iso );
		} catch ( Exception $e ) {
			return null;
		}
		$ts = $when->getTimestamp();
		if ( $ts < time() - HOUR_IN_SECONDS || $ts > time() + DAY_IN_SECONDS ) {
			return null;
		}
		return $when->setTimezone( wp_timezone() );
	}

	/**
	 * Fallback: "HH:MM" from the customer's device → today in the site's time zone. A
	 * time well before now is read as tomorrow (ordering after midnight for
	 * an early pickup).
	 */
	private static function pickup_datetime( $hhmm ) {
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $hhmm, $m ) ) {
			return null;
		}
		$tz     = wp_timezone();
		$now    = new DateTimeImmutable( 'now', $tz );
		$pickup = $now->setTime( (int) $m[1], (int) $m[2] );
		if ( $pickup < $now->modify( '-6 hours' ) ) {
			$pickup = $pickup->modify( '+1 day' );
		}
		return $pickup;
	}

	/**
	 * A short code to call out at pickup, not in use by an order from the
	 * last two days. Codes are recycled after that, so they aren't unique
	 * forever; orders are keyed by id. If ten 4-character tries all clash,
	 * it moves to 5 characters rather than hand out a duplicate.
	 */
	private static function unique_code() {
		global $wpdb;
		$chars  = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
		$since  = wp_date( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
		$code   = '';
		foreach ( array( 4, 5 ) as $length ) {
			for ( $attempt = 0; $attempt < 10; $attempt++ ) {
				$code = '';
				for ( $i = 0; $i < $length; $i++ ) {
					$code .= $chars[ wp_rand( 0, strlen( $chars ) - 1 ) ];
				}
				$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Barista_Install::orders_table() . ' WHERE code = %s AND created_at > %s', $code, $since ) ); // phpcs:ignore WordPress.DB
				if ( ! $exists ) {
					return $code;
				}
			}
		}
		// 20 clashes in a row: effectively impossible. A shared code is still
		// safe, because get_public() matches on code and token together.
		return $code;
	}

	// ── Read ─────────────────────────────────────────────────

	public static function get( $id ) {
		$orders = self::query( array( 'id' => (int) $id ) );
		return $orders ? $orders[0] : null;
	}

	/**
	 * Customer status lookup: needs both the code and the private token.
	 * Codes get recycled, so several orders can share one; the token picks
	 * out the customer's own.
	 */
	public static function get_public( $code, $token ) {
		global $wpdb;
		$token = (string) $token;
		if ( '' === $token ) {
			return null;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, public_token FROM ' . Barista_Install::orders_table() . ' WHERE code = %s ORDER BY id DESC', strtoupper( (string) $code ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $row ) {
			if ( '' !== $row['public_token'] && hash_equals( $row['public_token'], $token ) ) {
				return self::get( $row['id'] );
			}
		}
		return null;
	}

	/**
	 * Orders for the barista queue: everything not finished, plus orders
	 * finished in the last two hours.
	 */
	public static function queue() {
		return self::query( array( 'queue' => true ) );
	}

	/**
	 * @param array $args { id, queue, status, limit, offset }
	 * @return array[]
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$orders = Barista_Install::orders_table();
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['id'] ) ) {
			$where[]  = 'id = %d';
			$params[] = (int) $args['id'];
		}
		// Archived orders stay in WordPress but never show in the queue.
		$archived = isset( $args['archived'] ) ? $args['archived'] : ( ! empty( $args['queue'] ) ? false : 'any' );
		if ( true === $archived ) {
			$where[] = 'archived_at IS NOT NULL';
		} elseif ( false === $archived ) {
			$where[] = 'archived_at IS NULL';
		}
		if ( ! empty( $args['queue'] ) ) {
			$where[]  = "( status IN ('new','in_progress') OR updated_at >= %s )";
			$params[] = wp_date( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS );
		}
		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		$order_by = ! empty( $args['queue'] ) ? 'pickup_at ASC, id ASC' : ( true === $archived ? 'archived_at DESC, id DESC' : 'id DESC' );
		$limit    = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 200;
		$offset   = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;

		$sql  = "SELECT id, code, name, pickup_at, asap, status, created_at, updated_at, archived_at, acknowledged_at FROM {$orders} WHERE " . implode( ' AND ', $where ) . " ORDER BY {$order_by} LIMIT {$limit} OFFSET {$offset}";
		$rows = $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $rows ) {
			return array();
		}

		$ids   = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$items = $wpdb->get_results( 'SELECT id, order_id, drink, featured, iced, milk, syrup, syrup_amount, syrup_measure, extras, note, status FROM ' . Barista_Install::items_table() . ' WHERE order_id IN (' . implode( ',', $ids ) . ') ORDER BY order_id, position', ARRAY_A ); // phpcs:ignore WordPress.DB
		$by    = array();
		foreach ( $items as $item ) {
			$extras = json_decode( (string) $item['extras'], true ); // Drinks from before extras existed have ''.
			$extras = is_array( $extras ) ? array_values( array_filter( $extras, 'is_string' ) ) : array();
			$by[ (int) $item['order_id'] ][] = array(
				'id'           => (int) $item['id'],
				'status'       => in_array( $item['status'], self::DRINK_STATUSES, true ) ? $item['status'] : 'new',
				'drink'        => $item['drink'],
				'featured'     => $item['featured'],
				'iced'         => $item['iced'],
				'milk'         => $item['milk'],
				'syrup'        => $item['syrup'],
				// "3 pumps", as it was when ordered; '' for sweeteners with no amount.
				'syrupAmount'  => (int) $item['syrup_amount'],
				'syrupMeasure' => (string) $item['syrup_measure'],
				'extras'       => $extras,
				// Extras its featured recipe comes with that were taken off ("No Whipped Cream").
				'without'      => Barista_Menu::left_out( array( 'featured' => $item['featured'], 'extras' => $extras ) ),
				'note'         => $item['note'],
			);
		}

		$tz = wp_timezone();
		return array_map(
			static function ( $row ) use ( $by, $tz ) {
				$pickup = new DateTimeImmutable( $row['pickup_at'], $tz );
				return array(
					'id'        => (int) $row['id'],
					'code'      => $row['code'],
					'name'      => $row['name'],
					'status'    => $row['status'],
					'pickup'    => $pickup->format( DATE_ATOM ),
					'asap'      => ! empty( $row['asap'] ),
					'createdAt' => ( new DateTimeImmutable( $row['created_at'], $tz ) )->format( DATE_ATOM ),
					'updatedAt' => ( new DateTimeImmutable( $row['updated_at'], $tz ) )->format( DATE_ATOM ),
					'archived'  => null !== $row['archived_at'],
					// A barista has seen it (tapped it, or moved it on from "new").
					'acknowledged' => null !== $row['acknowledged_at'],
					'items'     => isset( $by[ (int) $row['id'] ] ) ? $by[ (int) $row['id'] ] : array(),
				);
			},
			$rows
		);
	}

	/**
	 * @param string    $status   Status filter, or '' for any.
	 * @param bool|null $archived true = archived only, false = not archived, null = both.
	 */
	public static function count( $status = '', $archived = false ) {
		global $wpdb;
		$table = Barista_Install::orders_table();
		$where = array( '1=1' );
		if ( true === $archived ) {
			$where[] = 'archived_at IS NOT NULL';
		} elseif ( false === $archived ) {
			$where[] = 'archived_at IS NULL';
		}
		if ( $status && in_array( $status, self::STATUSES, true ) ) {
			$where[] = $wpdb->prepare( 'status = %s', $status );
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE " . implode( ' AND ', $where ) ); // phpcs:ignore WordPress.DB
	}

	// ── Update ───────────────────────────────────────────────

	/**
	 * An order's status from its drinks: complete once every drink is,
	 * in progress as soon as any one is started, otherwise new.
	 *
	 * @param string[] $statuses Drink statuses.
	 */
	public static function rollup( array $statuses ) {
		if ( ! $statuses ) {
			return 'new';
		}
		if ( ! array_diff( $statuses, array( 'complete' ) ) ) {
			return 'complete';
		}
		return array_diff( $statuses, array( 'new' ) ) ? 'in_progress' : 'new';
	}

	/**
	 * Set a whole order's status. New, in progress and complete apply to every
	 * drink in it too; cancelling leaves the drinks as they were, so undoing a
	 * cancel puts the order back exactly.
	 */
	public static function set_status( $id, $status ) {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return new WP_Error( 'barista_status', __( 'Unknown status.', 'barista-orders' ), array( 'status' => 400 ) );
		}
		global $wpdb;
		if ( in_array( $status, self::DRINK_STATUSES, true ) ) {
			$wpdb->update( Barista_Install::items_table(), array( 'status' => $status ), array( 'order_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Barista_Install::orders_table(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => (int) $id )
		);
		if ( false !== $updated && 'new' !== $status ) {
			self::acknowledge( $id ); // Starting (or cancelling) an order means it's been seen.
		}
		if ( false === $updated ) {
			return new WP_Error( 'barista_db', __( 'Could not update the order.', 'barista-orders' ), array( 'status' => 500 ) );
		}
		$order = self::get( $id );
		if ( ! $order ) {
			return new WP_Error( 'barista_not_found', __( 'Order not found.', 'barista-orders' ), array( 'status' => 404 ) );
		}
		do_action( 'barista_order_status_changed', (int) $id, $status, $order );
		return $order;
	}

	/**
	 * Set the status of some drinks in an order (the Barista Queue works drink
	 * by drink), then the order's own status from all of its drinks. This also
	 * brings back a cancelled order, which is how a cancel is undone.
	 *
	 * @param int    $id       Order ID.
	 * @param int[]  $item_ids Drink IDs in that order.
	 * @param string $status   new, in_progress or complete.
	 * @param string $seen     The order's status on the device that sent this, or '' when
	 *                         it didn't say. A device can be a few seconds behind, so a
	 *                         tap there doesn't bring back an order that another device
	 *                         cancelled or archived meanwhile; only seen = cancelled
	 *                         (undoing a cancel) does.
	 * @param string $from     The status those drinks had on that device, or ''. Given,
	 *                         only drinks still in that status change, so a tap on a
	 *                         stale screen can't undo what another device just did.
	 * @return array|WP_Error The order.
	 */
	public static function set_drink_status( $id, array $item_ids, $status, $seen = '', $from = '' ) {
		if ( ! in_array( $status, self::DRINK_STATUSES, true ) ) {
			return new WP_Error( 'barista_status', __( 'Unknown status.', 'barista-orders' ), array( 'status' => 400 ) );
		}
		$id       = (int) $id;
		$item_ids = array_values( array_unique( array_filter( array_map( 'absint', $item_ids ) ) ) );
		$order    = self::get( $id );
		if ( ! $order ) {
			return new WP_Error( 'barista_not_found', __( 'Order not found.', 'barista-orders' ), array( 'status' => 404 ) );
		}
		if ( '' !== (string) $seen ) {
			if ( $order['archived'] ) {
				return new WP_Error( 'barista_order_moved', __( 'That order was archived on another device.', 'barista-orders' ), array( 'status' => 409 ) );
			}
			if ( 'cancelled' === $order['status'] && 'cancelled' !== $seen ) {
				return new WP_Error( 'barista_order_moved', __( 'That order was cancelled on another device.', 'barista-orders' ), array( 'status' => 409 ) );
			}
		}
		$before = $order['status'];
		global $wpdb;
		$items   = Barista_Install::items_table();
		$changed = 0;
		if ( $item_ids ) {
			$in   = implode( ',', $item_ids ); // Integers only, so safe to inline.
			$sql  = "UPDATE {$items} SET status = %s WHERE order_id = %d AND id IN ({$in})";
			$args = array( $status, $id );
			if ( 'new' === $from ) {
				$sql .= " AND status NOT IN ('in_progress','complete')";
			} elseif ( in_array( $from, self::DRINK_STATUSES, true ) ) {
				$sql   .= ' AND status = %s';
				$args[] = $from;
			}
			$changed = (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB
		}
		if ( ! $changed && '' !== (string) $from && 'cancelled' !== $order['status'] ) {
			// Another device got there first. Leave the order alone (and its
			// "last changed" time); the answer brings this device up to date.
			return $order;
		}
		$statuses = $wpdb->get_col( $wpdb->prepare( "SELECT status FROM {$items} WHERE order_id = %d", $id ) ); // phpcs:ignore WordPress.DB
		$overall  = self::rollup( $statuses );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Barista_Install::orders_table(),
			array(
				'status'     => $overall,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $id )
		);
		if ( 'new' !== $status ) {
			self::acknowledge( $id );
		}
		$order = self::get( $id );
		if ( $overall !== $order['status'] ) {
			return new WP_Error( 'barista_db', __( 'Could not update the order.', 'barista-orders' ), array( 'status' => 500 ) );
		}
		/**
		 * Fires after drinks in an order change status.
		 *
		 * @param int    $id       Order ID.
		 * @param int[]  $item_ids Drink IDs changed.
		 * @param string $status   Their new status.
		 * @param array  $order    The order, with its overall status.
		 */
		do_action( 'barista_drink_status_changed', $id, $item_ids, $status, $order );
		if ( $before !== $overall ) {
			do_action( 'barista_order_status_changed', $id, $overall, $order );
		}
		return $order;
	}

	/**
	 * Mark a new order as seen by a barista, which stops the repeating
	 * new-order alert on every barista device.
	 *
	 * @return array|WP_Error The order.
	 */
	public static function acknowledge( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Barista_Install::orders_table() . ' SET acknowledged_at = %s WHERE id = %d AND acknowledged_at IS NULL', current_time( 'mysql' ), (int) $id ) ); // phpcs:ignore WordPress.DB
		$order = self::get( $id );
		if ( ! $order ) {
			return new WP_Error( 'barista_not_found', __( 'Order not found.', 'barista-orders' ), array( 'status' => 404 ) );
		}
		return $order;
	}

	// ── Delete ───────────────────────────────────────────────

	/** SQL condition for a cleanup scope (orders table aliased as o). */
	private static function scope_where( $scope ) {
		switch ( $scope ) {
			case 'finished':
				return "o.archived_at IS NULL AND o.status IN ('complete','cancelled')";
			case 'active':
				return 'o.archived_at IS NULL';
			case 'archived':
				return 'o.archived_at IS NOT NULL';
			default:
				return '1=1';
		}
	}

	/**
	 * Permanently delete orders and their drinks.
	 *
	 * @param string $scope 'finished', 'active' (everything not archived), 'archived' or 'all'.
	 * @return int Number of orders deleted.
	 */
	public static function delete_orders( $scope = 'all' ) {
		global $wpdb;
		$orders = Barista_Install::orders_table();
		$items  = Barista_Install::items_table();
		$where  = 'WHERE ' . self::scope_where( $scope );

		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$orders} o {$where}" ); // phpcs:ignore WordPress.DB
		if ( ! $count ) {
			return 0;
		}
		$wpdb->query( "DELETE i FROM {$items} i INNER JOIN {$orders} o ON o.id = i.order_id {$where}" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE o FROM {$orders} o {$where}" ); // phpcs:ignore WordPress.DB

		/**
		 * Fires after orders are deleted from Barista → Orders.
		 *
		 * @param string $scope Cleanup scope.
		 * @param int    $count Orders deleted.
		 */
		do_action( 'barista_orders_deleted', $scope, $count );
		return $count;
	}

	/**
	 * Archive orders: they stay in WordPress (Barista → Orders → Archived, CSV
	 * export) but leave the Barista Queue.
	 *
	 * @param string $scope 'finished' or 'active'.
	 * @return int Number of orders archived.
	 */
	public static function archive_orders( $scope = 'finished' ) {
		global $wpdb;
		$scope = 'active' === $scope ? 'active' : 'finished';
		$count = $wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare( 'UPDATE ' . Barista_Install::orders_table() . ' SET archived_at = %s WHERE ' . str_replace( 'o.', '', self::scope_where( $scope ) ), current_time( 'mysql' ) ) // phpcs:ignore WordPress.DB
		);
		do_action( 'barista_orders_archived', $scope, (int) $count );
		return (int) $count;
	}

	/**
	 * Archive, restore or permanently delete chosen orders (the Barista
	 * Queue's select mode).
	 *
	 * @param int[]  $ids    Order IDs.
	 * @param string $action 'archive', 'unarchive' or 'delete'.
	 * @return int Orders affected.
	 */
	public static function bulk( array $ids, $action ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$in     = implode( ',', $ids ); // Integers only, so safe to inline.
		$orders = Barista_Install::orders_table();
		if ( 'delete' === $action ) {
			$wpdb->query( 'DELETE FROM ' . Barista_Install::items_table() . " WHERE order_id IN ({$in})" ); // phpcs:ignore WordPress.DB
			$count = (int) $wpdb->query( "DELETE FROM {$orders} WHERE id IN ({$in})" ); // phpcs:ignore WordPress.DB
			/** This action is documented in delete_orders(). */
			do_action( 'barista_orders_deleted', 'selected', $count );
			return $count;
		}
		if ( 'archive' === $action ) {
			$count = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$orders} SET archived_at = %s WHERE archived_at IS NULL AND id IN ({$in})", current_time( 'mysql' ) ) ); // phpcs:ignore WordPress.DB
			do_action( 'barista_orders_archived', 'selected', $count );
			return $count;
		}
		if ( 'unarchive' === $action ) {
			return (int) $wpdb->query( "UPDATE {$orders} SET archived_at = NULL WHERE id IN ({$in})" ); // phpcs:ignore WordPress.DB
		}
		return 0;
	}

	/**
	 * Archive or restore one order.
	 */
	public static function set_archived( $id, $archived ) {
		global $wpdb;
		return false !== $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Barista_Install::orders_table(),
			array( 'archived_at' => $archived ? current_time( 'mysql' ) : null ),
			array( 'id' => (int) $id )
		);
	}

	// ── Abuse protection ─────────────────────────────────────

	/**
	 * Simple per-IP limit on new orders (default 10 per 10 minutes).
	 */
	/**
	 * Orders per browser per 10 minutes, so customers sharing the café's
	 * Wi-Fi don't share a limit.
	 *
	 * The browser ID comes from the order form (kept in the browser), so it
	 * can be thrown away; a network-wide ceiling well above the setting still
	 * stops a flood. Requests without an ID get the setting per network, as
	 * before.
	 *
	 * @param string $device Browser ID sent by the order form, or ''.
	 * @return bool True when this order should be refused.
	 */
	public static function rate_limited( $device = '' ) {
		$now = time();
		foreach ( self::rate_buckets( $device ) as $key => $max ) {
			$bucket = self::rate_bucket( $key, $now );
			if ( $bucket['n'] >= $max ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Count an order that was stored. Only stored orders count, so a guest who
	 * is turned away (no milk picked, something sold out) doesn't use up the
	 * allowance of everyone on the same Wi-Fi.
	 */
	public static function rate_count( $device = '' ) {
		$now = time();
		foreach ( self::rate_buckets( $device ) as $key => $max ) {
			$bucket = self::rate_bucket( $key, $now );
			++$bucket['n'];
			// Keep the window's own end: re-setting a transient with a fresh
			// 10 minutes each time would only empty it after 10 quiet minutes.
			set_transient( $key, $bucket, max( 1, $bucket['until'] - $now ) );
		}
	}

	/** Transient key => most orders per 10 minutes, for this browser and its network. */
	private static function rate_buckets( $device ) {
		$limit = (int) Barista_Admin::setting( 'rate_limit' );
		if ( $limit <= 0 ) {
			return array();
		}
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$device = is_string( $device ) && preg_match( '/^[A-Za-z0-9-]{16,64}$/', $device ) ? $device : '';

		return $device
			? array(
				'barista_rl_d_' . md5( $device ) => $limit,
				'barista_rl_n_' . md5( $ip )     => self::network_limit( $limit ),
			)
			: array( 'barista_rl_' . md5( $ip ) => $limit );
	}

	/** A bucket's count and when its 10 minutes end; a new one if it has run out. */
	private static function rate_bucket( $key, $now ) {
		$bucket = get_transient( $key );
		if ( is_array( $bucket ) && isset( $bucket['n'], $bucket['until'] ) && (int) $bucket['until'] > $now ) {
			return array(
				'n'     => (int) $bucket['n'],
				'until' => (int) $bucket['until'],
			);
		}
		// Counts saved before 2.47.1 were plain numbers with no end time: start over.
		return array(
			'n'     => 0,
			'until' => $now + 10 * MINUTE_IN_SECONDS,
		);
	}

	/** Ceiling for one network (e.g. the café Wi-Fi) when browsers send an ID. */
	public static function network_limit( $limit ) {
		return max( 50, 5 * (int) $limit );
	}
}
