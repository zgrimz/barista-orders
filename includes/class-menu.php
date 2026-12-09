<?php
/**
 * The menu (drinks, milks, syrups and featured drinks): storage, lists for the
 * order form, and import from a Google Sheet, an Excel workbook or a CSV.
 *
 * @package BaristaOrders
 */

defined( 'ABSPATH' ) || exit;

class Barista_Menu {

	const OPTION          = 'barista_menu';
	const FEATURED_OPTION = 'barista_featured';
	const BACKUP_OPTION   = 'barista_menu_backup';
	const SOURCE_OPTION   = 'barista_menu_source';
	const CRON_HOOK       = 'barista_menu_sync';
	const CATEGORIES      = array( 'drink', 'milk', 'syrup', 'extra' );

	/** Per-drink questions: how the milk, sweetener and temperature questions behave. */
	const MILK_MODES  = array( 'required', 'optional', 'none' );
	const SYRUP_MODES = array( 'optional', 'none' );
	const TEMPS       = array( 'both', 'hot', 'iced' );

	/** Most extras one drink can carry. */
	const MAX_EXTRAS = 10;

	/** Sweetener amounts: the most any sweetener can be set to, and the Max when none is given. */
	const AMOUNT_LIMIT       = 20;
	const AMOUNT_DEFAULT_MAX = 6;

	/** Largest spreadsheet we'll read, compressed or not. */
	const MAX_FILE_BYTES = 2097152;

	/**
	 * Header names accepted on the workbook tabs, by field. Matched
	 * case-insensitively; the first one found wins.
	 */
	const HEADERS = array(
		'label'       => array( 'name', 'value', 'type', 'item', 'label', 'title' ),
		'active'      => array( 'active', 'show', 'available', 'on menu' ),
		// Shown on the order form but can't be picked today. Any tab.
		'sold_out'    => array( 'sold out', 'sold-out', 'soldout', 'out of stock', '86', '86\'d' ),
		'sort'        => array( 'sort', 'order', 'position' ),
		// Drinks tab: Required / Optional / None, and Hot or iced / Hot only / Iced only.
		'milk_mode'   => array( 'milk', 'milk options' ),
		'needs_milk'  => array( 'needs milk', 'milk required', 'requires milk' ), // Older templates: TRUE/FALSE.
		'syrup_mode'  => array( 'sweetener', 'sweeteners', 'syrup', 'syrups' ),
		'temp'        => array( 'temp', 'temperature', 'hot/iced', 'hot or iced' ),
		// Sweeteners tab: how it's measured ("pump"), how many by default, and the most.
		's_unit'      => array( 'unit', 'units', 'measure', 'measured in' ),
		's_default'   => array( 'default', 'default amount', 'usual' ),
		's_max'       => array( 'max', 'maximum', 'most', 'max amount' ),
		// Extras tab: the drinks each extra goes with.
		'x_drinks'    => array( 'drinks', 'drink', 'for drinks', 'available for', 'goes with' ),
		// Featured tab.
		'f_label'     => array( 'name', 'drink name', 'featured', 'title', 'label', 'value' ),
		'f_drink'     => array( 'base drink', 'drink', 'base' ),
		'f_syrup'     => array( 'sweetener', 'sweeteners', 'syrup', 'flavor', 'flavour' ),
		'f_amount'    => array( 'sweetener amount', 'amount', 'pumps', 'syrup amount' ),
		'f_milk'      => array( 'milk' ),
		'f_needsmilk' => array( 'needs milk', 'milk required', 'requires milk' ),
		'f_extras'    => array( 'extras', 'extra', 'add-ons', 'add ons', 'addons' ),
		'group'       => array( 'group', 'drink type', 'section', 'category' ),
		'description' => array( 'description', 'details' ),
	);

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_sync' ) );
	}

	// ── Storage ──────────────────────────────────────────────

	/**
	 * Every menu row, grouped by category then sorted.
	 *
	 * @return array[] { category, label, active, sort, sold_out, needs_milk } plus, for
	 *                 drinks, { milk, syrup, temp }, for sweeteners,
	 *                 { unit, units, default, max } and, for extras, { drinks }.
	 */
	public static function all() {
		$rows = get_option( self::OPTION, array() );
		$rows = is_array( $rows ) ? array_values( array_filter( array_map( array( __CLASS__, 'clean_row' ), $rows ) ) ) : array();
		usort(
			$rows,
			static function ( $a, $b ) {
				$cat = array_search( $a['category'], self::CATEGORIES, true ) - array_search( $b['category'], self::CATEGORIES, true );
				return $cat ? $cat : $a['sort'] - $b['sort'];
			}
		);
		return $rows;
	}

	/**
	 * Replace the menu.
	 *
	 * @param array[] $rows Rows as from all().
	 * @return array[] The saved rows.
	 */
	public static function save( array $rows ) {
		$clean = self::dedupe(
			array_values( array_filter( array_map( array( __CLASS__, 'clean_row' ), $rows ) ) ),
			static function ( $row ) {
				return $row['category'] . '|' . strtolower( $row['label'] );
			}
		);
		update_option( self::OPTION, $clean, true );
		return self::all();
	}

	private static function clean_row( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$category = self::category( isset( $row['category'] ) ? $row['category'] : '' );
		$label    = self::text( isset( $row['label'] ) ? $row['label'] : '' );
		if ( ! $category || '' === $label ) {
			return null;
		}
		$clean = array(
			'category'   => $category,
			'label'      => $label,
			'active'     => ! isset( $row['active'] ) || self::truthy( $row['active'], true ),
			'sort'       => isset( $row['sort'] ) && is_numeric( $row['sort'] ) ? (int) $row['sort'] : 0,
			'sold_out'   => isset( $row['sold_out'] ) && self::truthy( $row['sold_out'], false ),
			'needs_milk' => false,
		);
		if ( 'drink' === $category ) {
			// A Milk setting wins; otherwise the older "Needs milk" flag decides
			// between required and optional.
			$milk = isset( $row['milk'] ) && is_scalar( $row['milk'] ) && '' !== trim( (string) $row['milk'] )
				? self::mode( 'milk', $row['milk'] )
				: ( ! empty( $row['needs_milk'] ) && self::truthy( $row['needs_milk'], false ) ? 'required' : 'optional' );
			$clean['milk']       = $milk;
			$clean['syrup']      = self::mode( 'syrup', isset( $row['syrup'] ) ? $row['syrup'] : '' );
			$clean['temp']       = self::mode( 'temp', isset( $row['temp'] ) ? $row['temp'] : '' );
			$clean['needs_milk'] = 'required' === $milk;
		} elseif ( 'syrup' === $category ) {
			$clean = array_merge( $clean, self::measure( $row ) );
		} elseif ( 'extra' === $category ) {
			$clean['drinks'] = self::names( isset( $row['drinks'] ) ? $row['drinks'] : array() );
		}
		return $clean;
	}

	/**
	 * How a sweetener is measured. A blank unit means it isn't: customers
	 * just pick it, with no amount.
	 *
	 * Unit is singular ("pump"); the plural is worked out, or given after a
	 * slash ("scoop/scoops"). Default and Max are whole numbers: Max
	 * defaults to 6, Default to 1, and Default never goes above Max.
	 *
	 * @param array $row { unit, units?, default, max }.
	 * @return array { unit, units, default, max }, all empty or 0 when not measured.
	 */
	private static function measure( array $row ) {
		$raw   = isset( $row['unit'] ) && is_scalar( $row['unit'] ) ? (string) $row['unit'] : '';
		$parts = array_map( 'trim', explode( '/', $raw, 2 ) );
		$unit  = self::text( $parts[0], 40 );
		if ( '' === $unit ) {
			return array(
				'unit'    => '',
				'units'   => '',
				'default' => 0,
				'max'     => 0,
			);
		}
		if ( isset( $parts[1] ) && '' !== $parts[1] ) {
			$units = self::text( $parts[1], 40 );
		} elseif ( isset( $row['units'] ) && is_scalar( $row['units'] ) && '' !== trim( (string) $row['units'] ) ) {
			$units = self::text( $row['units'], 40 ); // As stored.
		} else {
			$units = self::plural( $unit );
		}
		$whole   = static function ( $value ) {
			return isset( $value ) && is_numeric( $value ) && (int) $value >= 1 ? (int) $value : 0;
		};
		$max     = $whole( isset( $row['max'] ) ? $row['max'] : null );
		$max     = $max ? min( $max, self::AMOUNT_LIMIT ) : self::AMOUNT_DEFAULT_MAX;
		$default = $whole( isset( $row['default'] ) ? $row['default'] : null );
		return array(
			'unit'    => $unit,
			'units'   => '' !== $units ? $units : $unit,
			'default' => $default ? min( $default, $max ) : 1,
			'max'     => $max,
		);
	}

	/** "pump" → "pumps", "dash" → "dashes", "tsp" stays "tsp". */
	public static function plural( $unit ) {
		$unit = (string) $unit;
		if ( '' === $unit || preg_match( '/^(tsp|tbsp|tbs|oz|fl oz|ml|cl|g|mg)\.?$/i', $unit ) ) {
			return $unit;
		}
		if ( preg_match( '/[^aeiou]y$/i', $unit ) ) {
			return substr( $unit, 0, -1 ) . 'ies';
		}
		if ( preg_match( '/(s|sh|ch|x|z)$/i', $unit ) ) {
			return $unit . 'es';
		}
		return $unit . 's';
	}

	/**
	 * A sweetener's unit as typed in the editor: "pump", or "scoop/scoopz"
	 * when the plural isn't the usual one.
	 */
	public static function unit_cell( array $row ) {
		$unit  = isset( $row['unit'] ) ? (string) $row['unit'] : '';
		$units = isset( $row['units'] ) ? (string) $row['units'] : '';
		return '' === $unit || '' === $units || self::plural( $unit ) === $units ? $unit : $unit . '/' . $units;
	}

	/**
	 * Featured drinks: ready-made combinations of a base drink, an optional
	 * syrup and an optional milk, shown as quick picks on the order form.
	 *
	 * @return array[] { label, drink, syrup, syrup_amount, milk, extras, needs_milk, group, description, active, sold_out, sort }
	 *                 syrup_amount 0 means the sweetener's default.
	 */
	public static function featured() {
		$rows = get_option( self::FEATURED_OPTION, array() );
		$rows = is_array( $rows ) ? array_values( array_filter( array_map( array( __CLASS__, 'clean_featured' ), $rows ) ) ) : array();
		usort(
			$rows,
			static function ( $a, $b ) {
				return $a['sort'] - $b['sort'];
			}
		);
		return $rows;
	}

	/**
	 * Replace the featured drinks.
	 *
	 * @param array[] $rows Rows as from featured().
	 * @return array[] The saved rows.
	 */
	public static function save_featured( array $rows ) {
		$clean = self::dedupe(
			array_values( array_filter( array_map( array( __CLASS__, 'clean_featured' ), $rows ) ) ),
			static function ( $row ) {
				return strtolower( $row['label'] );
			}
		);
		update_option( self::FEATURED_OPTION, $clean, true );
		return self::featured();
	}

	/**
	 * Empty the menu and featured drinks, keeping a copy for restore().
	 *
	 * @return array { rows: int, featured: int } How many were removed.
	 */
	public static function clear() {
		$rows     = self::all();
		$featured = self::featured();
		update_option(
			self::BACKUP_OPTION,
			array(
				'at'       => time(),
				'rows'     => $rows,
				'featured' => $featured,
			),
			false
		);
		self::save( array() );
		self::save_featured( array() );
		return array(
			'rows'     => count( $rows ),
			'featured' => count( $featured ),
		);
	}

	/**
	 * Put back the menu saved by the last clear().
	 *
	 * @return bool False when there's nothing to restore.
	 */
	public static function restore() {
		$backup = get_option( self::BACKUP_OPTION );
		if ( ! is_array( $backup ) || ! isset( $backup['rows'], $backup['featured'] ) ) {
			return false;
		}
		self::save( (array) $backup['rows'] );
		self::save_featured( (array) $backup['featured'] );
		delete_option( self::BACKUP_OPTION );
		return true;
	}

	private static function clean_featured( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$label = self::text( isset( $row['label'] ) ? $row['label'] : '' );
		$drink = self::text( isset( $row['drink'] ) ? $row['drink'] : '' );
		if ( '' === $label || '' === $drink ) {
			return null;
		}
		$description = isset( $row['description'] ) && is_scalar( $row['description'] ) ? trim( sanitize_text_field( (string) $row['description'] ) ) : '';
		$syrup       = self::text( isset( $row['syrup'] ) ? $row['syrup'] : '' );
		$amount      = isset( $row['syrup_amount'] ) && is_numeric( $row['syrup_amount'] ) ? (int) $row['syrup_amount'] : 0;
		return array(
			'label'        => $label,
			'drink'        => $drink,
			'syrup'        => $syrup,
			'syrup_amount' => '' === $syrup ? 0 : max( 0, min( self::AMOUNT_LIMIT, $amount ) ),
			'milk'         => self::text( isset( $row['milk'] ) ? $row['milk'] : '' ),
			'extras'       => array_slice( self::names( isset( $row['extras'] ) ? $row['extras'] : array() ), 0, self::MAX_EXTRAS ),
			'needs_milk'   => ! empty( $row['needs_milk'] ) && self::truthy( $row['needs_milk'], false ),
			'group'        => self::text( isset( $row['group'] ) ? $row['group'] : '', 60 ),
			'description'  => function_exists( 'mb_substr' ) ? mb_substr( $description, 0, 300 ) : substr( $description, 0, 300 ),
			'active'       => ! isset( $row['active'] ) || self::truthy( $row['active'], true ),
			'sold_out'     => isset( $row['sold_out'] ) && self::truthy( $row['sold_out'], false ),
			'sort'         => isset( $row['sort'] ) && is_numeric( $row['sort'] ) ? (int) $row['sort'] : 0,
		);
	}

	/**
	 * Lists used by the order form: active labels in order, the drinks that
	 * must be made with milk, and each drink's questions and extras.
	 *
	 * @return array {
	 *     drinks: string[], milks: string[], syrups: string[], extras: string[],
	 *     milk_required: string[],
	 *     drink_options: array<string, array{ milk: string, syrup: string, temp: string, extras: string[] }>,
	 *     syrup_amounts: array<string, array{ unit: string, units: string, default: int, max: int }>,
	 *     sold_out: array{ drink: string[], milk: string[], syrup: string[], extra: string[] }
	 * }
	 *
	 * Sold-out items stay in drinks, milks, syrups and extras (the form shows
	 * them, greyed out) and are also listed under sold_out.
	 */
	public static function lists() {
		$lists = array(
			'drinks'        => array(),
			'milks'         => array(),
			'syrups'        => array(),
			'extras'        => array(),
			'milk_required' => array(),
			'drink_options' => array(),
			'syrup_amounts' => array(), // Only sweeteners that are measured.
			'sold_out'      => array_fill_keys( self::CATEGORIES, array() ),
		);
		$rows  = self::all();
		$by_lc = array(); // Lower-case drink name → menu spelling, so extras can name drinks loosely.
		foreach ( $rows as $row ) {
			if ( ! $row['active'] ) {
				continue;
			}
			$lists[ $row['category'] . 's' ][] = $row['label'];
			if ( $row['sold_out'] ) {
				$lists['sold_out'][ $row['category'] ][] = $row['label'];
			}
			if ( 'syrup' === $row['category'] && '' !== $row['unit'] ) {
				$lists['syrup_amounts'][ $row['label'] ] = array(
					'unit'    => $row['unit'],
					'units'   => $row['units'],
					'default' => $row['default'],
					'max'     => $row['max'],
				);
			}
			if ( 'drink' === $row['category'] ) {
				$lists['drink_options'][ $row['label'] ] = array(
					'milk'   => $row['milk'],
					'syrup'  => $row['syrup'],
					'temp'   => $row['temp'],
					'extras' => array(),
				);
				$by_lc[ self::lower( $row['label'] ) ] = $row['label'];
				if ( 'required' === $row['milk'] ) {
					$lists['milk_required'][] = $row['label'];
				}
			}
		}
		foreach ( $rows as $row ) {
			if ( 'extra' !== $row['category'] || ! $row['active'] ) {
				continue;
			}
			foreach ( $row['drinks'] as $drink ) {
				$key = self::lower( $drink );
				if ( isset( $by_lc[ $key ] ) && ! in_array( $row['label'], $lists['drink_options'][ $by_lc[ $key ] ]['extras'], true ) ) {
					$lists['drink_options'][ $by_lc[ $key ] ]['extras'][] = $row['label'];
				}
			}
		}
		// A drink that must be made with milk is sold out when every milk is.
		if ( self::none_left( $lists, 'milk' ) ) {
			$lists['sold_out']['drink'] = array_values( array_unique( array_merge( $lists['sold_out']['drink'], $lists['milk_required'] ) ) );
		}
		return $lists;
	}

	/**
	 * Is this item on the menu but sold out today? A drink that needs milk
	 * counts as sold out when every milk is.
	 *
	 * @param string     $category drink, milk, syrup or extra.
	 * @param string     $label    Its name.
	 * @param array|null $lists    As from lists(), to save working it out again.
	 */
	public static function is_sold_out( $category, $label, $lists = null ) {
		$lists = is_array( $lists ) ? $lists : self::lists();
		return '' !== (string) $label && isset( $lists['sold_out'][ $category ] ) && in_array( (string) $label, $lists['sold_out'][ $category ], true );
	}

	/** Every shown item in a category is sold out (and there is at least one). */
	private static function none_left( array $lists, $category ) {
		$shown = $lists[ $category . 's' ];
		return $shown && ! array_diff( $shown, $lists['sold_out'][ $category ] );
	}

	/**
	 * What makes a featured drink sold out: the featured drink itself, or its
	 * base drink, sweetener or milk. Its extras don't count; a sold-out extra
	 * just comes off. A drink that needs milk with none set is sold out when
	 * every milk is.
	 *
	 * @param array $f     Row as from featured().
	 * @param array $lists As from lists().
	 * @return string The sold-out item's name, or '' when it can be ordered.
	 */
	public static function featured_sold_out( array $f, array $lists ) {
		if ( ! empty( $f['sold_out'] ) ) {
			return $f['label'];
		}
		foreach ( array( 'drink', 'syrup', 'milk' ) as $field ) {
			if ( self::is_sold_out( $field, $f[ $field ], $lists ) ) {
				return $f[ $field ];
			}
		}
		if ( '' === $f['milk'] && ! empty( $f['needs_milk'] ) && self::none_left( $lists, 'milk' ) ) {
			return __( 'milk', 'barista-orders' );
		}
		return '';
	}

	/**
	 * How the order form asks about one drink. A drink that isn't on the menu
	 * (or a menu with no drinks, where the drink is typed in) asks everything
	 * and offers no extras.
	 *
	 * @return array { milk, syrup, temp, extras: string[] }
	 */
	public static function drink_options( $drink, $lists = null ) {
		$lists = is_array( $lists ) ? $lists : self::lists();
		return isset( $lists['drink_options'][ $drink ] )
			? $lists['drink_options'][ $drink ]
			: array(
				'milk'   => 'optional',
				'syrup'  => 'optional',
				'temp'   => 'both',
				'extras' => array(),
			);
	}

	/** The extras offered with a drink, in menu order. */
	public static function extras_for( $drink ) {
		return self::drink_options( $drink )['extras'];
	}

	/**
	 * How a sweetener on the menu is measured, or null when it isn't (or
	 * isn't on the menu).
	 *
	 * @return array|null { unit, units, default, max }
	 */
	public static function syrup_amount_for( $syrup, $lists = null ) {
		$lists = is_array( $lists ) ? $lists : self::lists();
		$syrup = (string) $syrup;
		return '' !== $syrup && isset( $lists['syrup_amounts'][ $syrup ] ) ? $lists['syrup_amounts'][ $syrup ] : null;
	}

	/**
	 * "1 pump", "3 pumps", or '' for no amount.
	 * Mirrored by measureText() in the order form script.
	 */
	public static function measure_text( $amount, $info ) {
		$amount = (int) $amount;
		if ( $amount < 1 || ! is_array( $info ) || empty( $info['unit'] ) ) {
			return '';
		}
		return $amount . ' ' . ( 1 === $amount ? $info['unit'] : $info['units'] );
	}

	/** "3 pumps Vanilla Syrup", or just the sweetener when it has no amount. */
	public static function syrup_text( $syrup, $measure ) {
		return trim( (string) $measure . ' ' . (string) $syrup );
	}

	/**
	 * Featured drinks the order form can offer: shown, and everything they
	 * pre-fill is on the menu, shown, and offered with that drink.
	 *
	 * @return array[] Rows as from featured(), with syrup_amount worked out:
	 *                 the amount it starts at, or 0 when its sweetener isn't measured,
	 *                 and sold_out true when it or anything it's made with is sold out.
	 */
	public static function featured_for_form() {
		$lists = self::lists();
		if ( ! $lists['drinks'] ) {
			return array(); // The drink question is a text box, so there's nothing to pre-fill.
		}
		$amount = static function ( $f ) use ( $lists ) {
			$info              = self::syrup_amount_for( $f['syrup'], $lists );
			$f['syrup_amount'] = $info ? ( $f['syrup_amount'] ? min( $f['syrup_amount'], $info['max'] ) : $info['default'] ) : 0;
			// Its own Sold out tick, apart from what it's made with running out.
			$f['sold_out_itself'] = ! empty( $f['sold_out'] );
			$f['sold_out']        = '' !== self::featured_sold_out( $f, $lists );
			return $f;
		};
		return array_values(
			array_map(
				$amount,
				array_filter(
					self::featured(),
					static function ( $f ) use ( $lists ) {
						if ( ! $f['active'] || ! in_array( $f['drink'], $lists['drinks'], true ) ) {
							return false;
						}
						$options = self::drink_options( $f['drink'], $lists );
						return ( '' === $f['syrup'] || ( 'none' !== $options['syrup'] && in_array( $f['syrup'], $lists['syrups'], true ) ) )
							&& ( '' === $f['milk'] || ( 'none' !== $options['milk'] && in_array( $f['milk'], $lists['milks'], true ) ) )
							&& ! array_diff( $f['extras'], $options['extras'] );
					}
				)
			)
		);
	}

	/**
	 * Why a featured drink isn't on the order form, in words an owner can act
	 * on ("Its sweetener, Chai Syrup, is hidden."), or '' when it is shown.
	 *
	 * @param array $f Row as from featured().
	 * @return string
	 */
	public static function featured_problem( array $f ) {
		if ( empty( $f['active'] ) ) {
			return '';
		}
		$lists = self::lists();
		$known = array();
		foreach ( self::all() as $row ) {
			$known[ $row['category'] ][] = $row['label'];
		}
		$state = static function ( $value, $category, $shown ) use ( $known ) {
			if ( in_array( $value, $shown, true ) ) {
				return '';
			}
			return in_array( $value, isset( $known[ $category ] ) ? $known[ $category ] : array(), true ) ? 'hidden' : 'missing';
		};
		/* translators: 1: what kind of item (drink, sweetener, milk, extra), 2: its name. */
		$hidden = __( 'Its %1$s, %2$s, is hidden on the menu. Show it, or pick another.', 'barista-orders' );
		/* translators: 1: what kind of item, 2: its name. */
		$missing = __( 'Its %1$s, %2$s, isn\'t on the menu. Add it, or pick another.', 'barista-orders' );

		$drink = $state( $f['drink'], 'drink', $lists['drinks'] );
		if ( $drink ) {
			return sprintf( 'hidden' === $drink ? $hidden : $missing, __( 'drink', 'barista-orders' ), $f['drink'] );
		}
		$options = self::drink_options( $f['drink'], $lists );
		foreach ( array( 'syrup' => array( 'syrups', __( 'sweetener', 'barista-orders' ) ), 'milk' => array( 'milks', __( 'milk', 'barista-orders' ) ) ) as $field => $info ) {
			if ( '' === $f[ $field ] ) {
				continue;
			}
			if ( 'none' === $options[ $field ] ) {
				/* translators: 1: base drink, 2: what kind of item, 3: its name. */
				return sprintf( __( '%1$s doesn\'t offer a %2$s, so %3$s can\'t go with it. Change the drink\'s %2$s setting, or clear it here.', 'barista-orders' ), $f['drink'], $info[1], $f[ $field ] );
			}
			$problem = $state( $f[ $field ], $field, $lists[ $info[0] ] );
			if ( $problem ) {
				return sprintf( 'hidden' === $problem ? $hidden : $missing, $info[1], $f[ $field ] );
			}
		}
		$extras = array_diff( $f['extras'], $options['extras'] );
		if ( $extras ) {
			$extra = reset( $extras );
			$problem = $state( $extra, 'extra', isset( $lists['extras'] ) ? $lists['extras'] : array() );
			if ( $problem ) {
				return sprintf( 'hidden' === $problem ? $hidden : $missing, __( 'extra', 'barista-orders' ), $extra );
			}
			/* translators: 1: extra, 2: base drink. */
			return sprintf( __( 'The extra %1$s isn\'t offered with %2$s. Add %2$s to that extra\'s drinks.', 'barista-orders' ), $extra, $f['drink'] );
		}
		return '';
	}

	/**
	 * The featured drink an order line claims to be, if it really matches:
	 * same base drink and the same syrup when the featured drink has one.
	 * Its extras are optional: a Peppermint Mocha without the whipped cream
	 * is still a Peppermint Mocha (see left_out()).
	 *
	 * @param string   $label  Featured name the order line claims.
	 * @param string   $drink  Base drink.
	 * @param string   $syrup  Sweetener chosen.
	 * @return array|null Row as from featured().
	 */
	public static function match_featured( $label, $drink, $syrup ) {
		if ( '' === (string) $label ) {
			return null;
		}
		foreach ( self::featured_for_form() as $f ) {
			if ( $f['label'] === $label ) {
				return $f['drink'] === $drink
					&& ( '' === $f['syrup'] || $f['syrup'] === $syrup ) ? $f : null;
			}
		}
		return null;
	}

	/**
	 * The extras a drink's featured recipe comes with that the customer
	 * took off, so screens can say "No Whipped Cream".
	 *
	 * @param array $item Order line with featured and extras.
	 * @return string[]
	 */
	public static function left_out( array $item ) {
		$label = isset( $item['featured'] ) ? (string) $item['featured'] : '';
		if ( '' === $label ) {
			return array();
		}
		$extras = isset( $item['extras'] ) && is_array( $item['extras'] ) ? $item['extras'] : array();
		foreach ( self::featured() as $f ) {
			if ( $f['label'] === $label ) {
				return array_values( array_diff( $f['extras'], $extras ) );
			}
		}
		return array();
	}

	/**
	 * How a drink reads on screens: the featured name, plus the base drink
	 * when the name gives no hint of it. Sharing a real word (4+ letters)
	 * counts as a hint: "Vanilla Latte" for Caffè Latte, "Chai Latte" for
	 * Chai Concentrate, but "London Fog (Earl Grey Tea)".
	 * Mirrored by drinkTitle() in the order form and queue scripts.
	 */
	public static function item_title( array $item ) {
		$drink    = isset( $item['drink'] ) ? (string) $item['drink'] : '';
		$featured = isset( $item['featured'] ) ? (string) $item['featured'] : '';
		if ( '' === $featured ) {
			return $drink;
		}
		$words = static function ( $text ) {
			$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
			return array_filter(
				(array) preg_split( '/[^\p{L}\p{N}]+/u', $text ),
				static function ( $w ) {
					return ( function_exists( 'mb_strlen' ) ? mb_strlen( $w ) : strlen( $w ) ) >= 4;
				}
			);
		};
		if ( '' === $drink || array_intersect( $words( $featured ), $words( $drink ) ) ) {
			return $featured;
		}
		return $featured . ' (' . $drink . ')';
	}

	public static function counts( array $rows ) {
		$counts = array_fill_keys( self::CATEGORIES, 0 );
		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row['category'] ] ) && ( ! isset( $row['active'] ) || $row['active'] ) ) {
				++$counts[ $row['category'] ];
			}
		}
		return $counts;
	}

	/**
	 * Is a submitted value on the active menu? An empty list means the form
	 * shows a free-text box, so any text is allowed.
	 */
	public static function is_allowed( $list, $value ) {
		$lists = self::lists();
		$items = isset( $lists[ $list ] ) ? $lists[ $list ] : array();
		return ! $items || in_array( $value, $items, true );
	}

	public static function needs_milk( $drink ) {
		return 'required' === self::drink_options( $drink )['milk'];
	}

	// ── Import ───────────────────────────────────────────────

	/**
	 * Import settings: sheet link, optional API key, auto sync, column names
	 * (for the one-tab layout) and the last import's result.
	 */
	public static function source() {
		$saved = get_option( self::SOURCE_OPTION, array() );
		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'sheet_url'    => '',
				'api_key'      => '',
				'auto_sync'    => false,
				'col_category' => 'Category',
				'col_value'    => 'Value',
				'col_active'   => 'Active',
				'col_sort'     => 'Sort',
				'col_milk'     => 'Milk',
				'last_import'  => array(),
			)
		);
	}

	public static function save_source( array $source ) {
		$source = wp_parse_args( $source, self::source() );
		update_option( self::SOURCE_OPTION, $source, false );

		wp_clear_scheduled_hook( self::CRON_HOOK );
		if ( $source['auto_sync'] && $source['sheet_url'] ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/*
	 * Every import produces a "bundle":
	 *   rows     – the complete new menu (drink, milk and syrup rows)
	 *   featured – the new featured drinks, or null to leave them as they are
	 *   warnings – rows that were skipped or tabs that were missing
	 *   layout   – 'tabs' (one tab per list) or 'table' (one tab, Category column)
	 */

	/**
	 * One tab with a Category column (the original layout), using the
	 * configured column names. Headers match case-insensitively.
	 *
	 * @param array[] $table Rows of cells, first row = headers.
	 * @return array|WP_Error Bundle.
	 */
	public static function bundle_from_table( array $table ) {
		$table = array_values( array_filter( $table, 'is_array' ) );
		if ( count( $table ) < 2 ) {
			return new WP_Error( 'barista_import_empty', __( 'The file has no menu rows. The first row should be the column headers.', 'barista-orders' ) );
		}
		$source  = self::source();
		$headers = self::headers( $table[0] );
		$find    = static function ( $name ) use ( $headers ) {
			$i = array_search( strtolower( trim( $name ) ), $headers, true );
			return false === $i ? null : $i;
		};
		$col = array(
			'category' => $find( $source['col_category'] ),
			'label'    => $find( $source['col_value'] ),
			'active'   => '' !== $source['col_active'] ? $find( $source['col_active'] ) : null,
			'sort'     => '' !== $source['col_sort'] ? $find( $source['col_sort'] ) : null,
			'milk'     => '' !== $source['col_milk'] ? $find( $source['col_milk'] ) : null,
		);
		foreach ( array( 'category' => $source['col_category'], 'label' => $source['col_value'] ) as $key => $name ) {
			if ( null === $col[ $key ] ) {
				return new WP_Error(
					'barista_import_columns',
					sprintf(
						/* translators: 1: column name, 2: list of headers found */
						__( 'Column "%1$s" was not found. Headers found: %2$s. To import a workbook with Drinks, Milks, Sweeteners and Featured tabs instead, name the tabs that way.', 'barista-orders' ),
						$name,
						implode( ', ', array_filter( array_map( 'strval', $table[0] ) ) )
					)
				);
			}
		}

		$rows = array();
		foreach ( array_slice( $table, 1 ) as $n => $row ) {
			$rows[] = array(
				'category'   => self::cell( $row, $col['category'] ),
				'label'      => self::cell( $row, $col['label'] ),
				'active'     => null === $col['active'] ? true : self::cell( $row, $col['active'] ),
				'sort'       => '' !== self::cell( $row, $col['sort'] ) ? self::cell( $row, $col['sort'] ) : $n + 1,
				'needs_milk' => self::cell( $row, $col['milk'] ),
			);
		}
		$rows = array_values( array_filter( array_map( array( __CLASS__, 'clean_row' ), $rows ) ) );
		if ( ! $rows ) {
			return new WP_Error( 'barista_import_none', __( 'No rows had a recognised category (Drink, Milk or Sweetener) and a name.', 'barista-orders' ) );
		}
		return array(
			'rows'     => $rows,
			'featured' => null,
			'warnings' => array(),
			'layout'   => 'table',
		);
	}

	/**
	 * A workbook with one tab per list: Drinks, Milks, Sweeteners (or Syrups)
	 * and Featured. A missing tab leaves that part of the menu as it is.
	 *
	 * @param array $tables Tab title => rows of cells.
	 * @return array|WP_Error|null Bundle, or null when no tab has a recognised name.
	 */
	public static function bundle_from_tabs( array $tables ) {
		$tabs = array();
		foreach ( $tables as $title => $table ) {
			$kind = self::tab_kind( $title );
			if ( $kind && ! isset( $tabs[ $kind ] ) ) {
				$tabs[ $kind ] = array(
					'title' => (string) $title,
					'table' => array_values( array_filter( (array) $table, 'is_array' ) ),
				);
			}
		}
		if ( ! $tabs ) {
			return null;
		}

		$warnings = array();
		$current  = self::all();
		$rows     = array();
		$names    = array(
			'drink' => __( 'Drinks', 'barista-orders' ),
			'milk'  => __( 'Milks', 'barista-orders' ),
			'syrup' => __( 'Sweeteners', 'barista-orders' ),
			'extra' => __( 'Extras', 'barista-orders' ),
		);

		foreach ( self::CATEGORIES as $category ) {
			if ( ! isset( $tabs[ $category ] ) ) {
				$kept = 0;
				foreach ( $current as $row ) {
					if ( $row['category'] === $category ) {
						$rows[] = $row;
						++$kept;
					}
				}
				// Extras are optional: a workbook without that tab only needs a
				// mention when there are extras it's leaving in place.
				if ( 'extra' !== $category || $kept ) {
					/* translators: %s: tab name, e.g. Milks */
					$warnings[] = sprintf( __( 'No %s tab, so those items were left as they are.', 'barista-orders' ), $names[ $category ] );
				}
				continue;
			}
			$tab   = $tabs[ $category ];
			$table = $tab['table'];
			if ( ! $table ) {
				continue; // An empty tab empties that list.
			}
			$headers = self::headers( $table[0] );
			$is      = array(
				'drink' => 'drink' === $category,
				'syrup' => 'syrup' === $category,
				'extra' => 'extra' === $category,
			);
			$col     = array(
				'label'      => self::find_header( $headers, self::HEADERS['label'] ),
				'active'     => self::find_header( $headers, self::HEADERS['active'] ),
				'sort'       => self::find_header( $headers, self::HEADERS['sort'] ),
				'sold_out'   => self::find_header( $headers, self::HEADERS['sold_out'] ),
				'milk'       => $is['drink'] ? self::find_header( $headers, self::HEADERS['milk_mode'] ) : null,
				'needs_milk' => $is['drink'] ? self::find_header( $headers, self::HEADERS['needs_milk'] ) : null,
				'syrup'      => $is['drink'] ? self::find_header( $headers, self::HEADERS['syrup_mode'] ) : null,
				'temp'       => $is['drink'] ? self::find_header( $headers, self::HEADERS['temp'] ) : null,
				'unit'       => $is['syrup'] ? self::find_header( $headers, self::HEADERS['s_unit'] ) : null,
				'default'    => $is['syrup'] ? self::find_header( $headers, self::HEADERS['s_default'] ) : null,
				'max'        => $is['syrup'] ? self::find_header( $headers, self::HEADERS['s_max'] ) : null,
				'drinks'     => $is['extra'] ? self::find_header( $headers, self::HEADERS['x_drinks'] ) : null,
			);
			if ( null === $col['label'] ) {
				return self::missing_column( $tab['title'], 'Name', $table[0] );
			}
			if ( $is['extra'] && null === $col['drinks'] ) {
				return self::missing_column( $tab['title'], 'Drinks', $table[0] );
			}
			foreach ( array_slice( $table, 1 ) as $n => $cells ) {
				if ( '' === self::cell( $cells, $col['label'] ) ) {
					continue;
				}
				$active = self::cell( $cells, $col['active'] );
				$sort   = self::cell( $cells, $col['sort'] );
				$rows[] = array(
					'category'   => $category,
					'label'      => self::cell( $cells, $col['label'] ),
					'active'     => '' === $active ? true : $active,
					'sort'       => is_numeric( $sort ) ? $sort : $n + 1,
					'sold_out'   => self::cell( $cells, $col['sold_out'] ),
					'milk'       => self::cell( $cells, $col['milk'] ),
					'needs_milk' => self::cell( $cells, $col['needs_milk'] ),
					'syrup'      => self::cell( $cells, $col['syrup'] ),
					'temp'       => self::cell( $cells, $col['temp'] ),
					'unit'       => self::cell( $cells, $col['unit'] ),
					'default'    => self::cell( $cells, $col['default'] ),
					'max'        => self::cell( $cells, $col['max'] ),
					'drinks'     => self::cell( $cells, $col['drinks'] ),
				);
			}
		}
		$rows = array_values( array_filter( array_map( array( __CLASS__, 'clean_row' ), $rows ) ) );

		// Each extra names its drinks: store them with the Drinks tab's
		// spelling, and say which names didn't match a drink.
		$drinks = array();
		foreach ( $rows as $row ) {
			if ( 'drink' === $row['category'] ) {
				$drinks[ self::lower( $row['label'] ) ] = $row['label'];
			}
		}
		$featured_bases = self::featured_bases( isset( $tabs['featured'] ) ? $tabs['featured']['table'] : null );
		$drinks_tab     = isset( $tabs['drink'] ) ? $tabs['drink']['title'] : $names['drink'];
		foreach ( $rows as $i => $row ) {
			if ( 'extra' !== $row['category'] ) {
				continue;
			}
			$known = array();
			foreach ( $row['drinks'] as $drink ) {
				if ( isset( $drinks[ self::lower( $drink ) ] ) ) {
					$known[] = $drinks[ self::lower( $drink ) ];
				} elseif ( isset( $featured_bases[ self::lower( $drink ) ] ) ) {
					// An easy slip: naming a featured drink. Extras go with its base drink.
					$base       = $featured_bases[ self::lower( $drink ) ];
					$warnings[] = '' !== $base
						/* translators: 1: extra, 2: featured drink, 3: tab name, 4: its base drink */
						? sprintf( __( 'Extra "%1$s": "%2$s" is a featured drink, so it was left out. Extras go with drinks on the %3$s tab: use its base drink, "%4$s", instead.', 'barista-orders' ), $row['label'], $drink, $drinks_tab, $base )
						/* translators: 1: extra, 2: featured drink, 3: tab name */
						: sprintf( __( 'Extra "%1$s": "%2$s" is a featured drink, so it was left out. Extras go with drinks on the %3$s tab: use its base drink instead.', 'barista-orders' ), $row['label'], $drink, $drinks_tab );
				} else {
					/* translators: 1: extra, 2: drink name, 3: tab name */
					$warnings[] = sprintf( __( 'Extra "%1$s": "%2$s" isn\'t on the %3$s tab, so it was left out.', 'barista-orders' ), $row['label'], $drink, $drinks_tab );
				}
			}
			$rows[ $i ]['drinks'] = array_values( array_unique( $known ) );
			if ( ! $known && $row['active'] ) {
				/* translators: %s: extra */
				$warnings[] = sprintf( __( 'Extra "%s" isn\'t offered with any drink, so it won\'t show on the order form.', 'barista-orders' ), $row['label'] );
			}
		}

		$featured = null;
		if ( isset( $tabs['featured'] ) ) {
			// Warnings name each tab the way the workbook does ("Sweeteners", "Syrups"…).
			foreach ( $names as $category => $name ) {
				if ( isset( $tabs[ $category ] ) ) {
					$names[ $category ] = $tabs[ $category ]['title'];
				}
			}
			$result = self::featured_from_tab( $tabs['featured'], $rows, $names );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$featured = $result['featured'];
			$warnings = array_merge( $warnings, $result['warnings'] );
		} else {
			$warnings[] = __( 'No Featured tab, so featured drinks were left as they are.', 'barista-orders' );
		}

		if ( ! $rows ) {
			return new WP_Error( 'barista_import_none', __( 'The Drinks, Milks and Sweeteners tabs have no rows with a name.', 'barista-orders' ) );
		}
		return array(
			'rows'     => $rows,
			'featured' => $featured,
			'warnings' => $warnings,
			'layout'   => 'tabs',
		);
	}

	/**
	 * Read the Featured tab. Base drink, syrup and milk must name items on
	 * the menu being imported; rows that don't are skipped with a warning.
	 * Names are matched ignoring case and stored with the menu's spelling.
	 *
	 * @param array   $tab   { title, table }.
	 * @param array[] $menu  The menu rows being imported.
	 * @param array   $names Tab name for each category, for warnings.
	 * @return array|WP_Error { featured: array[], warnings: string[] }
	 */
	private static function featured_from_tab( array $tab, array $menu, array $names ) {
		$table = $tab['table'];
		if ( ! $table ) {
			return array(
				'featured' => array(),
				'warnings' => array(),
			);
		}
		$headers = self::headers( $table[0] );
		$col     = array();
		foreach ( array( 'f_label', 'f_drink', 'f_syrup', 'f_amount', 'f_milk', 'f_needsmilk', 'f_extras', 'group', 'description', 'active', 'sold_out', 'sort' ) as $key ) {
			$col[ $key ] = self::find_header( $headers, self::HEADERS[ $key ] );
		}
		if ( null === $col['f_label'] ) {
			return self::missing_column( $tab['title'], 'Name', $table[0] );
		}
		if ( null === $col['f_drink'] ) {
			return self::missing_column( $tab['title'], 'Base Drink', $table[0] );
		}

		$lookup      = array();
		$extra_goes  = array(); // Extra → the drinks it's offered with.
		$measures    = array(); // Sweetener → how it's measured.
		foreach ( $menu as $row ) {
			$lookup[ $row['category'] ][ strtolower( $row['label'] ) ] = $row['label'];
			if ( 'extra' === $row['category'] ) {
				$extra_goes[ $row['label'] ] = $row['drinks'];
			}
			if ( 'syrup' === $row['category'] ) {
				$measures[ $row['label'] ] = $row;
			}
		}
		$resolve = static function ( $category, $value ) use ( $lookup ) {
			$key = strtolower( trim( (string) $value ) );
			return isset( $lookup[ $category ][ $key ] ) ? $lookup[ $category ][ $key ] : null;
		};

		$featured = array();
		$warnings = array();
		foreach ( array_slice( $table, 1 ) as $n => $cells ) {
			$label = self::cell( $cells, $col['f_label'] );
			if ( '' === $label ) {
				continue;
			}
			$given = array(
				'drink' => self::cell( $cells, $col['f_drink'] ),
				'syrup' => self::cell( $cells, $col['f_syrup'] ),
				'milk'  => self::cell( $cells, $col['f_milk'] ),
			);
			if ( '' === $given['drink'] ) {
				/* translators: %s: featured drink name */
				$warnings[] = sprintf( __( 'Skipped featured drink "%s": it has no base drink.', 'barista-orders' ), $label );
				continue;
			}
			$resolved = array();
			$problem  = '';
			foreach ( array( 'drink', 'syrup', 'milk' ) as $category ) {
				$tab_name = $names[ $category ];
				if ( '' === $given[ $category ] ) {
					$resolved[ $category ] = '';
					continue;
				}
				$resolved[ $category ] = $resolve( $category, $given[ $category ] );
				if ( null === $resolved[ $category ] ) {
					/* translators: 1: featured drink, 2: item name, 3: tab name */
					$problem = sprintf( __( 'Skipped featured drink "%1$s": "%2$s" isn\'t on the %3$s tab.', 'barista-orders' ), $label, $given[ $category ], $tab_name );
					break;
				}
			}
			// Extras it comes with: each must be on the Extras tab and offered with its drink.
			$extras = array();
			foreach ( $problem ? array() : self::names( self::cell( $cells, $col['f_extras'] ) ) as $given_extra ) {
				$extra = $resolve( 'extra', $given_extra );
				if ( null === $extra ) {
					/* translators: 1: featured drink, 2: item name, 3: tab name */
					$problem = sprintf( __( 'Skipped featured drink "%1$s": "%2$s" isn\'t on the %3$s tab.', 'barista-orders' ), $label, $given_extra, $names['extra'] );
					break;
				}
				if ( ! in_array( $resolved['drink'], $extra_goes[ $extra ], true ) ) {
					/* translators: 1: featured drink, 2: extra, 3: base drink, 4: tab name */
					$problem = sprintf( __( 'Skipped featured drink "%1$s": "%2$s" isn\'t offered with its base drink, %3$s. On the %4$s tab, add %3$s to that extra\'s Drinks.', 'barista-orders' ), $label, $extra, $resolved['drink'], $names['extra'] );
					break;
				}
				$extras[] = $extra;
			}
			if ( $problem ) {
				$warnings[] = $problem;
				continue;
			}
			// How much sweetener it starts with. A bad amount falls back to the sweetener's default.
			$amount = self::cell( $cells, $col['f_amount'] );
			if ( '' !== $amount ) {
				$measure = '' !== $resolved['syrup'] && isset( $measures[ $resolved['syrup'] ] ) ? $measures[ $resolved['syrup'] ] : null;
				if ( ! $measure ) {
					/* translators: %s: featured drink */
					$warnings[] = sprintf( __( 'Featured drink "%s": it has a Sweetener Amount but no sweetener, so the amount was left out.', 'barista-orders' ), $label );
					$amount     = '';
				} elseif ( '' === $measure['unit'] ) {
					/* translators: 1: featured drink, 2: sweetener, 3: tab name */
					$warnings[] = sprintf( __( 'Featured drink "%1$s": "%2$s" has no Unit on the %3$s tab, so its Sweetener Amount was left out.', 'barista-orders' ), $label, $resolved['syrup'], $names['syrup'] );
					$amount     = '';
				} elseif ( ! preg_match( '/^\d+$/', $amount ) || (int) $amount < 1 || (int) $amount > $measure['max'] ) {
					/* translators: 1: featured drink, 2: amount given, 3: most allowed, 4: sweetener */
					$warnings[] = sprintf( __( 'Featured drink "%1$s": Sweetener Amount "%2$s" should be a whole number from 1 to %3$d (the Max for %4$s), so it uses the default.', 'barista-orders' ), $label, $amount, $measure['max'], $resolved['syrup'] );
					$amount     = '';
				}
			}
			$active     = self::cell( $cells, $col['active'] );
			$sort       = self::cell( $cells, $col['sort'] );
			$featured[] = array(
				'label'        => $label,
				'drink'        => $resolved['drink'],
				'syrup'        => $resolved['syrup'],
				'syrup_amount' => '' === $amount ? 0 : (int) $amount,
				'milk'         => $resolved['milk'],
				'extras'       => $extras,
				'needs_milk'   => self::cell( $cells, $col['f_needsmilk'] ),
				'group'        => self::cell( $cells, $col['group'] ),
				'description'  => self::cell( $cells, $col['description'] ),
				'active'       => '' === $active ? true : $active,
				'sold_out'     => self::cell( $cells, $col['sold_out'] ),
				'sort'         => is_numeric( $sort ) ? $sort : $n + 1,
			);
		}
		return array(
			'featured' => array_values( array_filter( array_map( array( __CLASS__, 'clean_featured' ), $featured ) ) ),
			'warnings' => $warnings,
		);
	}

	/**
	 * Featured drink names (lower case) → the base drink each is made from,
	 * read from the Featured tab being imported or, without one, the
	 * featured drinks already saved. Used to explain an extra that names a
	 * featured drink instead of a drink.
	 *
	 * @param array[]|null $table Featured tab rows, header first, or null.
	 * @return array<string, string>
	 */
	private static function featured_bases( $table ) {
		$bases = array();
		if ( null === $table ) {
			foreach ( self::featured() as $f ) {
				$bases[ self::lower( $f['label'] ) ] = $f['drink'];
			}
			return $bases;
		}
		if ( ! $table ) {
			return $bases;
		}
		$headers = self::headers( $table[0] );
		$label   = self::find_header( $headers, self::HEADERS['f_label'] );
		$drink   = self::find_header( $headers, self::HEADERS['f_drink'] );
		if ( null === $label ) {
			return $bases;
		}
		foreach ( array_slice( $table, 1 ) as $cells ) {
			$name = self::cell( $cells, $label );
			if ( '' !== $name ) {
				$bases[ self::lower( $name ) ] = self::cell( $cells, $drink );
			}
		}
		return $bases;
	}

	/**
	 * An uploaded file: an Excel workbook (.xlsx) or a CSV.
	 *
	 * @param string $path Temporary file.
	 * @param string $name The file's original name.
	 * @return array|WP_Error Bundle.
	 */
	public static function bundle_from_file( $path, $name ) {
		$head = (string) file_get_contents( $path, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( "PK\x03\x04" === $head ) {
			$tables = self::tables_from_xlsx( $path );
			if ( is_wp_error( $tables ) ) {
				return $tables;
			}
			$bundle = self::bundle_from_tabs( $tables );
			if ( null !== $bundle ) {
				return $bundle;
			}
			// No Drinks/Milks/Syrups/Featured tabs: read the first tab the original way.
			return self::bundle_from_table( $tables ? reset( $tables ) : array() );
		}
		if ( preg_match( '/\.(xlsx|xlsm|xls|numbers|ods)$/i', (string) $name ) ) {
			return new WP_Error( 'barista_import_type', __( 'That file couldn\'t be read. Save it as an Excel workbook (.xlsx) or a CSV and try again.', 'barista-orders' ) );
		}
		return self::bundle_from_csv( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * @param string $csv CSV text.
	 * @return array|WP_Error Bundle.
	 */
	public static function bundle_from_csv( $csv ) {
		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $handle, (string) $csv );     // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $handle );
		$table = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, ',', '"', '\\' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			if ( array( null ) !== $row ) {
				$table[] = $row;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return self::bundle_from_table( $table );
	}

	/**
	 * Read a linked Google Sheet.
	 *
	 * The whole workbook is read first; if it has Drinks/Milks/Syrups/Featured
	 * tabs those are imported. Otherwise the tab in the link is read the
	 * original way (one tab with a Category column).
	 *
	 * Without an API key the sheet must be shared "Anyone with the link can
	 * view"; with one, the Sheets API is used (same sharing needed).
	 *
	 * @return array|WP_Error Bundle.
	 */
	public static function bundle_from_sheet( $url, $api_key = '' ) {
		if ( ! preg_match( '#/spreadsheets/d/([a-zA-Z0-9_-]+)#', (string) $url, $m ) ) {
			return new WP_Error( 'barista_sheet_url', __( 'That doesn\'t look like a Google Sheets link. Copy it from your browser\'s address bar while the sheet is open.', 'barista-orders' ) );
		}
		$id      = $m[1];
		$gid     = preg_match( '/[#&?]gid=(\d+)/', (string) $url, $g ) ? $g[1] : '0';
		$api_key = trim( (string) $api_key );

		if ( '' !== $api_key ) {
			$key  = rawurlencode( $api_key );
			$meta = self::get_json( "https://sheets.googleapis.com/v4/spreadsheets/{$id}?fields=sheets.properties(sheetId,title)&key={$key}" );
			if ( is_wp_error( $meta ) ) {
				return $meta;
			}
			$titles = array();
			foreach ( isset( $meta['sheets'] ) ? $meta['sheets'] : array() as $sheet ) {
				$titles[ (string) $sheet['properties']['sheetId'] ] = (string) $sheet['properties']['title'];
			}
			if ( ! $titles ) {
				return new WP_Error( 'barista_sheet_tab', __( 'The sheet has no tabs to read.', 'barista-orders' ) );
			}

			$wanted = array_values(
				array_filter(
					$titles,
					static function ( $title ) {
						return '' !== self::tab_kind( $title );
					}
				)
			);
			if ( $wanted ) {
				$ranges = implode(
					'&',
					array_map(
						static function ( $title ) {
							return 'ranges=' . rawurlencode( self::a1_tab( $title ) );
						},
						$wanted
					)
				);
				$values = self::get_json( "https://sheets.googleapis.com/v4/spreadsheets/{$id}/values:batchGet?{$ranges}&key={$key}" );
				if ( is_wp_error( $values ) ) {
					return $values;
				}
				$tables = array();
				foreach ( isset( $values['valueRanges'] ) ? $values['valueRanges'] : array() as $i => $range ) {
					$tables[ $wanted[ $i ] ] = isset( $range['values'] ) ? $range['values'] : array();
				}
				return self::bundle_from_tabs( $tables );
			}

			$title  = isset( $titles[ $gid ] ) ? $titles[ $gid ] : reset( $titles );
			$values = self::get_json( "https://sheets.googleapis.com/v4/spreadsheets/{$id}/values/" . rawurlencode( self::a1_tab( $title ) ) . "?key={$key}" );
			if ( is_wp_error( $values ) ) {
				return $values;
			}
			return self::bundle_from_table( isset( $values['values'] ) ? $values['values'] : array() );
		}

		$private = new WP_Error( 'barista_sheet_private', __( 'Google didn\'t return the sheet. In Google Sheets, click Share and set General access to "Anyone with the link" (Viewer), or add an API key.', 'barista-orders' ) );

		// The whole workbook as .xlsx, to see which tabs it has.
		$response = wp_remote_get(
			"https://docs.google.com/spreadsheets/d/{$id}/export?format=xlsx",
			array(
				'timeout'             => 30,
				'limit_response_size' => self::MAX_FILE_BYTES,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || 0 !== strpos( $body, "PK\x03\x04" ) ) {
			return $private;
		}
		$tmp = wp_tempnam( 'barista-sheet.xlsx' );
		file_put_contents( $tmp, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$tables = self::tables_from_xlsx( $tmp );
		wp_delete_file( $tmp );
		if ( is_wp_error( $tables ) ) {
			return $tables;
		}
		$bundle = self::bundle_from_tabs( $tables );
		if ( null !== $bundle ) {
			return $bundle;
		}

		// No named tabs: read the linked tab as CSV (the export keeps its cell text exactly).
		$response = wp_remote_get( "https://docs.google.com/spreadsheets/d/{$id}/export?format=csv&gid={$gid}", array( 'timeout' => 20 ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || false === strpos( $type, 'csv' ) ) {
			return $private;
		}
		return self::bundle_from_csv( wp_remote_retrieve_body( $response ) );
	}

	/** A tab name as an A1 range: 'It''s a tab' */
	private static function a1_tab( $title ) {
		return "'" . str_replace( "'", "''", $title ) . "'";
	}

	private static function get_json( $url ) {
		$response = wp_remote_get( $url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$message = isset( $data['error']['message'] ) ? $data['error']['message'] : __( 'Unknown error', 'barista-orders' );
			/* translators: %s: error from Google */
			return new WP_Error( 'barista_sheet_api', sprintf( __( 'Google Sheets API: %s', 'barista-orders' ), $message ) );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Every tab of an .xlsx workbook as rows of cell text, keyed by tab name,
	 * in workbook order. TRUE/FALSE cells (and checkboxes) read as "TRUE" and
	 * "FALSE"; formulas read as their last calculated value.
	 *
	 * @param string $path File path.
	 * @return array|WP_Error Tab title => rows of cells.
	 */
	public static function tables_from_xlsx( $path ) {
		$unreadable = new WP_Error( 'barista_xlsx', __( 'That workbook couldn\'t be read. Open it in Excel or Google Sheets, save it as .xlsx, and try again.', 'barista-orders' ) );
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'barista_xlsx_zip', __( 'This server can\'t open Excel files (PHP\'s Zip extension is missing). Export each tab as CSV, or use a Google Sheet link.', 'barista-orders' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return $unreadable;
		}

		$read = static function ( $name ) use ( $zip ) {
			$stat = $zip->statName( $name );
			if ( ! $stat || $stat['size'] > self::MAX_FILE_BYTES * 8 ) {
				return null; // Missing, or suspiciously large once unpacked.
			}
			$xml = $zip->getFromName( $name );
			if ( false === $xml ) {
				return null;
			}
			$doc = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
			return false === $doc ? null : $doc;
		};
		$ns_main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
		$ns_rel  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

		$workbook = $read( 'xl/workbook.xml' );
		$rels     = $read( 'xl/_rels/workbook.xml.rels' );
		if ( ! $workbook || ! $rels ) {
			$zip->close();
			return $unreadable;
		}

		$targets = array();
		foreach ( $rels->children( 'http://schemas.openxmlformats.org/package/2006/relationships' ) as $rel ) {
			// Unprefixed attributes have to be read through attributes() once the
			// element itself was reached through a namespace.
			$attrs  = $rel->attributes();
			$target = (string) $attrs['Target'];
			// Targets are relative to xl/, or absolute from the package root.
			$targets[ (string) $attrs['Id'] ] = 0 === strpos( $target, '/' ) ? ltrim( $target, '/' ) : 'xl/' . $target;
		}

		$strings = array();
		$shared  = $read( 'xl/sharedStrings.xml' );
		if ( $shared ) {
			foreach ( $shared->children( $ns_main )->si as $si ) {
				$strings[] = self::xlsx_text( $si, $ns_main );
			}
		}

		$tables = array();
		$sheets = $workbook->children( $ns_main )->sheets;
		foreach ( $sheets ? $sheets->children( $ns_main ) : array() as $sheet ) {
			$attrs = $sheet->attributes();
			$title = (string) $attrs['name'];
			$rid   = (string) $sheet->attributes( $ns_rel )->id;
			$doc   = isset( $targets[ $rid ] ) ? $read( $targets[ $rid ] ) : null;
			if ( ! $doc ) {
				continue;
			}
			$rows = array();
			$data = $doc->children( $ns_main )->sheetData;
			foreach ( $data ? $data->children( $ns_main ) : array() as $row ) {
				$cells = array();
				$next  = 0;
				foreach ( $row->children( $ns_main ) as $c ) {
					$attrs = $c->attributes();
					$ref   = (string) $attrs['r'];
					$index = '' !== $ref ? self::column_index( $ref ) : $next;
					$next  = $index + 1;
					$type  = (string) $attrs['t'];
					$v     = isset( $c->children( $ns_main )->v ) ? (string) $c->children( $ns_main )->v : '';
					if ( 's' === $type ) {
						$value = isset( $strings[ (int) $v ] ) ? $strings[ (int) $v ] : '';
					} elseif ( 'inlineStr' === $type ) {
						$value = isset( $c->children( $ns_main )->is ) ? self::xlsx_text( $c->children( $ns_main )->is, $ns_main ) : '';
					} elseif ( 'b' === $type ) {
						$value = '1' === $v ? 'TRUE' : 'FALSE';
					} elseif ( '' === $type || 'n' === $type ) {
						// Whole numbers stored as 1.0 read as "1".
						$value = is_numeric( $v ) && (float) $v === floor( (float) $v ) && abs( (float) $v ) < 1e9 ? (string) (int) $v : $v;
					} else {
						$value = $v; // str (formula text result), e (error), d (date).
					}
					$cells[ $index ] = $value;
				}
				if ( '' !== implode( '', $cells ) ) { // Formatted but empty rows don't count.
					$filled = array_fill( 0, max( array_keys( $cells ) ) + 1, '' );
					$rows[] = array_replace( $filled, $cells );
				}
			}
			$tables[ $title ] = $rows;
		}
		$zip->close();
		return $tables;
	}

	/** Text of a shared or inline string, including rich-text runs. */
	private static function xlsx_text( SimpleXMLElement $node, $ns ) {
		$kids = $node->children( $ns );
		if ( isset( $kids->t ) ) {
			return (string) $kids->t;
		}
		$text = '';
		foreach ( $kids->r as $run ) {
			$text .= (string) $run->children( $ns )->t;
		}
		return $text;
	}

	/** "C12" → 2 */
	private static function column_index( $ref ) {
		$letters = strtoupper( preg_replace( '/[^A-Za-z]/', '', $ref ) );
		$index   = 0;
		for ( $i = 0, $n = strlen( $letters ); $i < $n; $i++ ) {
			$index = $index * 26 + ( ord( $letters[ $i ] ) - 64 );
		}
		return max( 0, $index - 1 );
	}

	/**
	 * Import from the saved sheet link and record the result.
	 *
	 * @param bool $keep_hand_set Keep sold-out ticks set by hand in WP admin (the hourly re-import).
	 * @return array|WP_Error The saved bundle.
	 */
	public static function sync_from_sheet( $keep_hand_set = false ) {
		$source = self::source();
		$bundle = self::bundle_from_sheet( $source['sheet_url'], $source['api_key'] );
		if ( is_wp_error( $bundle ) ) {
			self::record_import( 'sheet', $bundle );
			return $bundle;
		}
		if ( $keep_hand_set ) {
			// Sold-out ticks set by hand win over the sheet, for rows still on it.
			$hand = get_option( Barista_Admin::HAND_SET_OPTION, array() );
			if ( is_array( $hand ) && $hand ) {
				foreach ( (array) $bundle['rows'] as $i => $row ) {
					$k = self::category( isset( $row['category'] ) ? $row['category'] : '' ) . '|' . strtolower( self::text( isset( $row['label'] ) ? $row['label'] : '' ) );
					if ( isset( $hand[ $k ] ) ) {
						$bundle['rows'][ $i ]['sold_out'] = (bool) $hand[ $k ];
					}
				}
				if ( isset( $bundle['featured'] ) && is_array( $bundle['featured'] ) ) {
					foreach ( $bundle['featured'] as $i => $row ) {
						$k = 'featured|' . strtolower( self::text( isset( $row['label'] ) ? $row['label'] : '' ) );
						if ( isset( $hand[ $k ] ) ) {
							$bundle['featured'][ $i ]['sold_out'] = (bool) $hand[ $k ];
						}
					}
				}
			}
		}
		return self::apply( $bundle, 'sheet' );
	}

	/**
	 * Save an imported bundle and record the import.
	 *
	 * @return array The bundle as saved.
	 */
	public static function apply( array $bundle, $from ) {
		$bundle['rows'] = self::save( isset( $bundle['rows'] ) ? (array) $bundle['rows'] : array() );
		if ( isset( $bundle['featured'] ) && is_array( $bundle['featured'] ) ) {
			$bundle['featured'] = self::save_featured( $bundle['featured'] );
		}
		self::record_import( $from, $bundle );
		return $bundle;
	}

	public static function cron_sync() {
		$source = self::source();
		if ( $source['auto_sync'] && $source['sheet_url'] ) {
			self::sync_from_sheet( true ); // Automatic: keep hand-set sold-out ticks.
		}
	}

	/**
	 * @param string         $from   'sheet' or 'file'.
	 * @param array|WP_Error $bundle Result.
	 */
	public static function record_import( $from, $bundle ) {
		$source                = self::source();
		$failed                = is_wp_error( $bundle );
		$source['last_import'] = array(
			'at'       => time(),
			'from'     => $from,
			'error'    => $failed ? $bundle->get_error_message() : '',
			'counts'   => $failed ? array() : self::counts( $bundle['rows'] ),
			'featured' => $failed || ! is_array( $bundle['featured'] ) ? null : count( $bundle['featured'] ),
			'warnings' => $failed ? array() : $bundle['warnings'],
		);
		update_option( self::SOURCE_OPTION, $source, false );
	}

	// ── Helpers ──────────────────────────────────────────────

	/** Map "Drink", "drinks", "Sweetener/Syrups"… to a category key. */
	public static function category( $value ) {
		$v = strtolower( trim( (string) $value ) );
		if ( in_array( $v, self::CATEGORIES, true ) ) {
			return $v;
		}
		if ( 0 === strpos( $v, 'drink' ) || 0 === strpos( $v, 'beverage' ) ) {
			return 'drink';
		}
		if ( 0 === strpos( $v, 'milk' ) ) {
			return 'milk';
		}
		if ( 0 === strpos( $v, 'syrup' ) || 0 === strpos( $v, 'sweetener' ) || 0 === strpos( $v, 'flavo' ) ) {
			return 'syrup';
		}
		if ( 0 === strpos( $v, 'extra' ) || preg_match( '/^add[\s-]?ons?\b/', $v ) ) {
			return 'extra';
		}
		return '';
	}

	/**
	 * A drink's milk, sweetener or temperature setting from what a
	 * spreadsheet cell or form says.
	 *
	 *   milk:  Required (or Yes / TRUE / 1) · Optional (or blank) · None (or No)
	 *   syrup: Optional (or blank) · None (or No)
	 *   temp:  Hot or iced (or blank) · Hot only · Iced only
	 *
	 * FALSE and 0 read as Optional, as they did in the older Needs Milk column.
	 *
	 * @param string $kind  'milk', 'syrup' or 'temp'.
	 * @param mixed  $value Cell text or a stored value.
	 * @return string One of MILK_MODES, SYRUP_MODES or TEMPS.
	 */
	public static function mode( $kind, $value ) {
		$v    = is_scalar( $value ) ? strtolower( trim( preg_replace( '/\s+/', ' ', (string) $value ) ) ) : '';
		$none = array( 'none', 'no', 'n', 'not offered', 'never', 'n/a', 'na', '-', 'without' );
		if ( 'temp' === $kind ) {
			if ( preg_match( '/^hot( only)?$/', $v ) ) {
				return 'hot';
			}
			if ( preg_match( '/^(iced|cold)( only)?$/', $v ) ) {
				return 'iced';
			}
			return 'both';
		}
		if ( in_array( $v, $none, true ) ) {
			return 'none';
		}
		if ( 'milk' === $kind && in_array( $v, array( 'required', 'require', 'must', 'always', 'yes', 'y', 'true', '1', 'on' ), true ) ) {
			return 'required';
		}
		return 'optional';
	}

	/**
	 * A list of names from a list or a comma-separated cell: tidied, with
	 * repeats (ignoring case) dropped.
	 *
	 * @param mixed $value string[] or "Caffè Latte, Americano".
	 * @return string[]
	 */
	public static function names( $value ) {
		$parts = is_array( $value ) ? $value : ( is_scalar( $value ) ? preg_split( '/[,;\n]+/', (string) $value ) : array() );
		$names = array();
		foreach ( $parts as $part ) {
			$name = self::text( $part );
			if ( '' !== $name && ! isset( $names[ self::lower( $name ) ] ) ) {
				$names[ self::lower( $name ) ] = $name;
			}
		}
		return array_values( $names );
	}

	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text ) : strtolower( (string) $text );
	}

	/** What a workbook tab holds, from its name: drink, milk, syrup, featured or ''. */
	public static function tab_kind( $title ) {
		$t = strtolower( trim( (string) $title ) );
		if ( 0 === strpos( $t, 'featured' ) || 0 === strpos( $t, 'special' ) ) {
			return 'featured';
		}
		return self::category( $t );
	}

	/** Normalised header cells: lower case, trimmed, BOM removed. */
	private static function headers( array $row ) {
		return array_map(
			static function ( $h ) {
				return strtolower( trim( (string) $h, " \t\n\r\0\x0B\xEF\xBB\xBF" ) );
			},
			$row
		);
	}

	private static function find_header( array $headers, array $names ) {
		foreach ( $names as $name ) {
			$i = array_search( $name, $headers, true );
			if ( false !== $i ) {
				return $i;
			}
		}
		return null;
	}

	private static function missing_column( $tab, $column, array $header_row ) {
		return new WP_Error(
			'barista_import_columns',
			sprintf(
				/* translators: 1: tab name, 2: column name, 3: headers found */
				__( 'The "%1$s" tab needs a "%2$s" column. Headers found: %3$s', 'barista-orders' ),
				$tab,
				$column,
				implode( ', ', array_filter( array_map( 'strval', $header_row ) ) )
			)
		);
	}

	private static function cell( $row, $index ) {
		return null === $index || ! isset( $row[ $index ] ) || ! is_scalar( $row[ $index ] ) ? '' : trim( (string) $row[ $index ] );
	}

	/** A single-line name, sanitised and clipped. */
	private static function text( $value, $max = 200 ) {
		$value = is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/** Drop rows whose key repeats; the first one wins. */
	private static function dedupe( array $rows, callable $key ) {
		$seen = array();
		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( &$seen, $key ) {
					$k = $key( $row );
					if ( isset( $seen[ $k ] ) ) {
						return false;
					}
					$seen[ $k ] = true;
					return true;
				}
			)
		);
	}

	/**
	 * TRUE / Y / Yes / 1 / on → true; FALSE / N / No / 0 / off → false;
	 * anything else (including blank) → $default.
	 */
	private static function truthy( $value, $default ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		$v = strtolower( trim( (string) $value ) );
		if ( in_array( $v, array( 'y', 'yes', 'true', '1', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $v, array( 'n', 'no', 'false', '0', 'off' ), true ) ) {
			return false;
		}
		return $default;
	}
}
