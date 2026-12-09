/**
 * Front-end behaviour for the Barista Order Form block.
 *
 * Flow: build a drink → "Add to order" → Your order (basket, pickup time,
 * name) → "Place order" → confirmation. The basket survives a page refresh for
 * the rest of the browser session. Plain JS, no dependencies.
 */

const pad = ( n ) => String( n ).padStart( 2, '0' );
const timeFormat = new Intl.DateTimeFormat( undefined, { hour: 'numeric', minute: '2-digit' } );
const inMinutes = ( minutes ) => new Date( Date.now() + minutes * 60000 );
// Pickup times land on 5-minute marks, always rounded later, never earlier.
const STEP = 5;
const MAX_OFFSET = 240;
const ceil5 = ( date ) => new Date( Math.ceil( date.getTime() / ( STEP * 60000 ) ) * STEP * 60000 );
// syrup_amount comes after syrup: setting it remembers which sweetener it's for.
const DRINK_FIELDS = [ 'drink', 'featured', 'iced', 'milk', 'syrup', 'syrup_amount', 'extras', 'note' ];
const MAX_DRINKS = 12;

// What the order bar asks for while a drink is missing a required answer.
const NEEDS = {
	drink: 'Pick a drink',
	iced: 'Choose hot or iced',
	milk: 'Choose a milk',
	syrup: 'Choose a sweetener',
	note: 'Add a note',
};

const MESSAGES = {
	name: 'Add a name so we know whose order it is.',
	drink: 'Pick a drink.',
	iced: 'Choose hot or iced.',
	milk: 'Pick a milk.',
	syrup: 'Pick a sweetener.',
	note: 'Add a note.',
	arrival: 'Please pick a time.',
	tooSoon: 'Please pick a time at least %d minutes from now.',
};

/** Value of a field, whether it's a radio group, a select or a text box. */
function fieldValue( form, name ) {
	const el = form.elements[ name ];
	if ( el instanceof HTMLInputElement && el.type === 'radio' && ! el.checked ) {
		return ''; // A lone radio reports its value even when it isn't picked.
	}
	return el ? ( el.value || '' ).trim() : '';
}

/**
 * The drink's name: a featured drink's name, plus the base drink when the
 * name gives no hint of it ("London Fog (Earl Grey Tea)"). Matches
 * Barista_Menu::item_title().
 */
function drinkTitle( item ) {
	const featured = item.featured || '';
	if ( ! featured ) {
		return item.drink;
	}
	// A shared real word (4+ letters) is hint enough: "Vanilla Latte" for Caffè Latte.
	const words = ( text ) => text.toLowerCase().split( /[^\p{L}\p{N}]+/u ).filter( ( w ) => w.length >= 4 );
	const base = new Set( words( item.drink || '' ) );
	if ( ! item.drink || words( featured ).some( ( w ) => base.has( w ) ) ) {
		return featured;
	}
	return `${ featured } (${ item.drink })`;
}

/*
 * Pickup time state lives on the form:
 *   data-arrival-mode   "none" (nothing picked yet) | "asap" | "relative" (a quick pick,
 *                       nudged by − and +) | "exact"
 *   data-arrival-offset minutes from now, for "relative"
 * Relative times are worked out afresh each time, so "35 min" still means
 * 35 minutes from now when the order is placed.
 */
const arrivalMode = ( form ) => form.dataset.arrivalMode || 'none';
const arrivalOffset = ( form ) => Number( form.dataset.arrivalOffset ) || 0;
const minOffset = ( form ) => Math.max( STEP, Number( form.dataset.minLead ) || 0 );
const isAsap = ( form ) => arrivalMode( form ) === 'asap';

/** Arrival as a Date, or null when nothing is picked yet (or an exact time is left empty). */
function arrivalDate( form ) {
	const mode = arrivalMode( form );
	if ( mode === 'exact' ) {
		const custom = fieldValue( form, 'arrival_custom' );
		if ( ! /^\d{2}:\d{2}$/.test( custom ) ) {
			return null;
		}
		const [ h, m ] = custom.split( ':' ).map( Number );
		const d = new Date();
		d.setHours( h, m, 0, 0 );
		// Late in the evening, 12:15 AM means tonight, not this morning.
		if ( d.getTime() < Date.now() - 6 * 60 * 60000 ) {
			d.setDate( d.getDate() + 1 );
		}
		return d;
	}
	if ( mode === 'relative' ) {
		return ceil5( inMinutes( arrivalOffset( form ) ) );
	}
	return mode === 'asap' ? new Date() : null;
}

/** Ticked boxes in a checkbox group, in menu order. */
function checkedValues( form, name ) {
	return Array.from( form.querySelectorAll( `input[type="checkbox"][name="${ name }"]:checked` ), ( i ) => i.value );
}

/** A drink's extras, whatever shape it was saved in (older drinks have none). */
const extrasOf = ( item ) => ( Array.isArray( item?.extras ) ? item.extras.filter( ( x ) => typeof x === 'string' && x ) : [] );

/** How each measured sweetener is measured: { "Vanilla Syrup": { unit, units, default, max } }. */
const amountTables = new WeakMap();
function syrupAmounts( form ) {
	if ( ! amountTables.has( form ) ) {
		let table = {};
		try {
			table = JSON.parse( form.dataset.syrupAmounts || '{}' ) || {};
		} catch ( e ) {}
		amountTables.set( form, table );
	}
	return amountTables.get( form );
}
const amountInfo = ( form, syrup ) => ( syrup && syrupAmounts( form )[ syrup ] ) || null;
const clampAmount = ( n, info ) => Math.min( Math.max( Math.round( n ) || info.default, 1 ), info.max );

/** "1 pump", "3 pumps". Matches Barista_Menu::measure_text(). */
const measureText = ( n, info ) => ( info && n >= 1 ? `${ n } ${ n === 1 ? info.unit : info.units }` : '' );

/**
 * "3 pumps Vanilla Syrup", or just the sweetener. Drinks built on this device
 * carry syrup_measure; drinks from the order status API carry syrupMeasure.
 */
const syrupText = ( item ) =>
	item.syrup ? [ item.syrup_measure || item.syrupMeasure, item.syrup ].filter( Boolean ).join( ' ' ) : '';

/** The extras a featured drink comes with, read from its card on the form. */
function presetExtras( form, featured ) {
	if ( ! form || ! featured ) {
		return [];
	}
	const input = Array.from( form.querySelectorAll( 'input[name="featured"]' ) ).find( ( r ) => r.value === featured );
	try {
		const list = JSON.parse( input?.dataset.extras || '[]' );
		return Array.isArray( list ) ? list : [];
	} catch ( e ) {
		return [];
	}
}

/**
 * "Oat · 3 pumps Vanilla Syrup · + Shot of bourbon": what goes in the drink,
 * after its name. Extras a featured drink already comes with are left out
 * ("Spiked Mulled Cider" says the bourbon), as long as the form is given;
 * ones the customer took off say so ("No Whipped Cream").
 */
function drinkDetails( item, form ) {
	const included = presetExtras( form, item.featured );
	const chosen = extrasOf( item );
	const extras = chosen.filter( ( x ) => ! included.includes( x ) );
	const without = included.filter( ( x ) => ! chosen.includes( x ) );
	const noWord = form?.dataset.withoutWord || 'No %s';
	return [ item.milk, syrupText( item ), ...without.map( ( x ) => noWord.replace( '%s', x ) ), ...extras.map( ( x ) => `+ ${ x }` ) ]
		.filter( Boolean )
		.join( ' · ' );
}

/** "Iced Latte · Oat · Vanilla Syrup". Hot is the default, so it isn't spelled out. */
function drinkText( form, item ) {
	if ( ! item.drink ) {
		return '';
	}
	const temp =
		item.iced === 'yes' ? form.dataset.icedWord : '';
	const title = drinkTitle( item );
	return [ temp ? `${ temp } ${ title }` : title, drinkDetails( item, form ) ]
		.filter( Boolean )
		.join( ' · ' );
}

function readDrink( form ) {
	const item = {};
	DRINK_FIELDS.forEach( ( f ) => ( item[ f ] = f === 'extras' ? checkedValues( form, f ) : fieldValue( form, f ) ) );
	// A number, and only for a measured sweetener. The words go with it so
	// past orders read the same if the menu changes.
	const info = amountInfo( form, item.syrup );
	item.syrup_amount = info ? clampAmount( Number( item.syrup_amount ), info ) : 0;
	item.syrup_measure = measureText( item.syrup_amount, info );
	return item;
}

/**
 * A random ID for this browser, kept so the order limit counts per browser
 * rather than per Wi-Fi network. Not personal data; it's only used for that.
 */
const randomId = () =>
	crypto.randomUUID ? crypto.randomUUID() : Array.from( crypto.getRandomValues( new Uint8Array( 16 ) ), ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );

function deviceId() {
	try {
		let id = localStorage.getItem( 'barista-device' );
		if ( ! id || ! /^[A-Za-z0-9-]{16,64}$/.test( id ) ) {
			id = randomId();
			localStorage.setItem( 'barista-device', id );
		}
		return id;
	} catch ( e ) {
		return ''; // Storage blocked: the server falls back to a per-network limit.
	}
}

function el( tag, className, text ) {
	const node = document.createElement( tag );
	if ( className ) {
		node.className = className;
	}
	if ( text !== undefined ) {
		node.textContent = text;
	}
	return node;
}

function init( root ) {
	const form = root.querySelector( '.barista-order__form' );
	if ( ! form || form.dataset.ready ) {
		return;
	}
	form.dataset.ready = '1';

	/** "Order K7Q2", or nothing when order numbers are turned off in Barista → Settings. */
	const codeLabel = ( code ) => ( code && form.dataset.showCode !== '0' ? `${ form.dataset.orderLabel } ${ code }` : '' );

	const success = root.querySelector( '.barista-order__success' );
	const panels = {
		build: form.querySelector( '[data-step-panel="build"]' ),
		checkout: form.querySelector( '[data-step-panel="checkout"]' ),
	};
	const placeButton = panels.checkout.querySelector( 'button[type="submit"]' );
	const baseTitle = document.title;
	const storageKey = 'barista-order:' + location.pathname;

	let required = {};
	try {
		required = JSON.parse( form.dataset.required || '{}' );
	} catch ( e ) {}

	// Which questions each drink asks, and the extras it offers (Barista_Menu::lists()).
	let drinkOptions = {};
	try {
		drinkOptions = JSON.parse( form.dataset.drinkOptions || '{}' ) || {};
	} catch ( e ) {}
	const DEFAULT_OPTIONS = { milk: 'optional', syrup: 'optional', temp: 'both', extras: [] };
	const optionsFor = ( drink ) => ( drink && drinkOptions[ drink ] ) || DEFAULT_OPTIONS;
	/** Does this drink ask the question? Milk and sweetener can be "none"; temperature can be one way only. */
	const asks = ( drink, field ) => {
		const o = optionsFor( drink );
		if ( field === 'milk' || field === 'syrup' ) {
			return o[ field ] !== 'none';
		}
		if ( field === 'iced' ) {
			return o.temp === 'both';
		}
		if ( field === 'extras' ) {
			return o.extras.length > 0;
		}
		return true;
	};

	let cart = [];
	try {
		cart = JSON.parse( sessionStorage.getItem( storageKey ) || '[]' );
		if ( ! Array.isArray( cart ) ) {
			cart = [];
		}
	} catch ( e ) {}

	let editIndex = null; // Index of the basket drink being edited, or null.
	let editGroup = []; // Every basket index of the line being edited ("2× Latte").

	// Questions a featured drink answered, shown folded as "Latte · Change".
	// Only picking a featured drink folds them; only Change or starting a new
	// drink unfolds them. Customising one never springs the others open, so
	// nothing jumps above the customer's finger.
	const FOLDABLE = [ 'drink', 'syrup' ];
	let folded = new Set();
	let amountFor = ''; // The sweetener the chosen amount belongs to; picking another starts it afresh.
	let lastFeatured = ''; // The featured drink picked before this tap, to tell a re-tap from a new pick.

	const saveCart = () => {
		try {
			sessionStorage.setItem( storageKey, JSON.stringify( cart ) );
		} catch ( e ) {}
	};

	// A random ID for the order being placed, kept until the café answers. If
	// the answer gets lost on the way back (flaky Wi-Fi) and Place order is
	// tapped again, the café recognises the ID and confirms the order it
	// already has instead of taking a second one.
	const requestKey = storageKey + ':request';
	let requestMemo = '';
	function requestId() {
		try {
			requestMemo = sessionStorage.getItem( requestKey ) || requestMemo || randomId();
			sessionStorage.setItem( requestKey, requestMemo );
		} catch ( e ) {
			requestMemo = requestMemo || randomId(); // Storage blocked: it still covers a second tap.
		}
		return requestMemo;
	}
	function forgetRequest() {
		requestMemo = '';
		try {
			sessionStorage.removeItem( requestKey );
		} catch ( e ) {}
	}

	// ── Errors ───────────────────────────────────────────────

	function clearErrors( scope = form ) {
		scope.querySelectorAll( '.barista-order__error' ).forEach( ( e ) => {
			e.hidden = true;
			e.textContent = '';
		} );
		scope.querySelectorAll( '[aria-invalid], [data-invalid]' ).forEach( ( e ) => {
			e.removeAttribute( 'aria-invalid' );
			e.removeAttribute( 'data-invalid' );
		} );
		const status = form.querySelector( '.barista-order__status' );
		status.hidden = true;
		status.textContent = '';
	}

	function showFieldErrors( fields ) {
		let first = null;
		Object.keys( fields ).forEach( ( name ) => {
			const wrap = form.querySelector( `[data-field="${ name }"]` );
			if ( ! wrap ) {
				return;
			}
			const error = wrap.querySelector( '.barista-order__error' );
			error.textContent = fields[ name ];
			error.hidden = false;
			wrap.setAttribute( 'data-invalid', '' );
			wrap.querySelector( '.barista-order__control' )?.setAttribute( 'aria-invalid', 'true' );
			first = first || wrap;
		} );
		if ( first ) {
			first.querySelector( 'input, select, textarea' )?.focus( { preventScroll: true } );
			first.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}
	}

	function showStatus( message ) {
		const status = form.querySelector( '.barista-order__status' );
		status.textContent = message;
		status.hidden = false;
	}

	// ── Drinks that must be made with milk ───────────────────

	function radios( name ) {
		const field = form.elements[ name ];
		if ( ! field ) {
			return [];
		}
		return field instanceof RadioNodeList ? Array.from( field ) : [ field ];
	}

	const drinkNeedsMilk = () => optionsFor( fieldValue( form, 'drink' ) ).milk === 'required';

	// ── Featured drinks ──────────────────────────────────────

	const featuredPicked = () => radios( 'featured' ).find( ( r ) => r.checked ) || null;

	/** The extras a featured drink comes with. */
	function featuredExtras( input ) {
		try {
			const list = JSON.parse( input?.dataset.extras || '[]' );
			return Array.isArray( list ) ? list : [];
		} catch ( e ) {
			return [];
		}
	}

	/** The questions a featured drink answers for the customer. */
	const foldsFor = ( input ) =>
		new Set( input ? FOLDABLE.filter( ( f ) => f === 'drink' || input.dataset[ f ] ) : [] );

	/** Fill in the drink, syrup and milk a featured drink is made with. */
	function applyFeatured( input ) {
		// Switching from one featured drink to another: take back what the
		// last one filled in that's still as it left it, so its whipped cream
		// or sweetener doesn't ride along. What the customer chose stays.
		const previous = lastFeatured && lastFeatured !== input.value ? radios( 'featured' ).find( ( r ) => r.value === lastFeatured ) : null;
		const before = { syrup: fieldValue( form, 'syrup' ), milk: fieldValue( form, 'milk' ) };
		const previousExtras = featuredExtras( previous );

		folded = foldsFor( input );
		setField( 'drink', input.dataset.drink );
		applyDrinkRules(); // Before milk, so a milk drink's "None" is already hidden and its extras show.
		[ 'syrup', 'milk' ].forEach( ( name ) => {
			if ( input.dataset[ name ] ) {
				setField( name, input.dataset[ name ] );
			} else if ( previous?.dataset[ name ] && before[ name ] === previous.dataset[ name ] ) {
				setField( name, '' );
			}
		} );
		if ( input.dataset.syrup ) {
			setField( 'syrup_amount', Number( input.dataset.syrupAmount ) || '' ); // Its own amount, even if the sweetener didn't change.
		}
		const keep = checkedValues( form, 'extras' ).filter( ( x ) => ! previousExtras.includes( x ) );
		setField( 'extras', [ ...new Set( [ ...keep, ...featuredExtras( input ) ] ) ] );
		[ 'drink', 'syrup', 'milk' ].forEach( ( name ) => {
			const wrap = form.querySelector( `[data-field="${ name }"]` );
			const error = wrap?.querySelector( '.barista-order__error' );
			if ( error && ! error.hidden && fieldValue( form, name ) ) {
				error.hidden = true;
				wrap.removeAttribute( 'data-invalid' );
			}
		} );
	}

	/**
	 * Tapping the featured drink that's already picked takes it back: it
	 * clears whatever it filled in that the customer hasn't changed since,
	 * and opens the folded questions. Iced and the note are theirs, so stay.
	 */
	function clearFeatured( input ) {
		input.checked = false;
		[ 'drink', 'syrup', 'milk' ].forEach( ( name ) => {
			const preset = input.dataset[ name ];
			if ( preset && fieldValue( form, name ) === preset ) {
				setField( name, '' );
			}
		} );
		const presetExtras = featuredExtras( input );
		setField( 'extras', checkedValues( form, 'extras' ).filter( ( x ) => ! presetExtras.includes( x ) ) );
		folded = new Set();
		renderBuild();
	}

	/**
	 * Changing the drink or syrup away from a featured drink's makes it a
	 * custom drink. Unticking one of its extras doesn't: a Peppermint Mocha
	 * without the whipped cream is still a Peppermint Mocha.
	 */
	function syncFeatured() {
		const picked = featuredPicked();
		if (
			picked &&
			( fieldValue( form, 'drink' ) !== picked.dataset.drink ||
				( picked.dataset.syrup && fieldValue( form, 'syrup' ) !== picked.dataset.syrup ) )
		) {
			picked.checked = false;
		}
	}

	/** Fold answered questions down to their value and a Change button. */
	function renderFolds() {
		FOLDABLE.forEach( ( name ) => {
			const section = form.querySelector( `[data-field="${ name }"]` );
			const chosen = section?.querySelector( '[data-chosen]' );
			if ( ! chosen ) {
				return;
			}
			const value = fieldValue( form, name );
			const fold = folded.has( name ) && !! value;
			section.toggleAttribute( 'data-collapsed', fold );
			chosen.hidden = ! fold;
			chosen.querySelector( '[data-chosen-value]' ).textContent = value;
			const change = chosen.querySelector( '[data-customize]' );
			change.setAttribute( 'aria-expanded', String( ! fold ) );
			const title = section.querySelector( '.barista-order__title' )?.textContent.trim();
			change.setAttribute( 'aria-label', title ? `${ form.dataset.changeLabel } ${ title }: ${ value }` : form.dataset.changeLabel );
		} );
	}

	/** Change: open one folded question, leaving the rest as they are. */
	function unfold( name ) {
		folded.delete( name );
		renderBuild();
		const section = form.querySelector( `[data-field="${ name }"]` );
		( section?.querySelector( 'input:checked, select' ) || section?.querySelector( 'input, select' ) )?.focus( {
			preventScroll: true,
		} );
	}

	const milkRequired = () =>
		asks( fieldValue( form, 'drink' ), 'milk' ) && ( !! required.milk || drinkNeedsMilk() || !! featuredPicked()?.dataset.needsMilk );

	/**
	 * Ask only what the chosen drink needs: Mulled Wine has no milk,
	 * sweetener or temperature question, and shows just its own extras.
	 * A question that goes away is cleared, so nothing hidden is ordered.
	 */
	function applyDrinkRules() {
		const drink = fieldValue( form, 'drink' );
		const options = optionsFor( drink );
		// Until a drink is picked there's nothing to ask about it, so the
		// form is just the menu; that drink's own questions appear after.
		const waiting = ! drink;

		[ 'milk', 'syrup' ].forEach( ( name ) => {
			const section = form.querySelector( `[data-field="${ name }"]` );
			if ( ! section ) {
				return;
			}
			const offered = asks( drink, name );
			section.hidden = waiting || ! offered;
			if ( ! offered && fieldValue( form, name ) ) {
				setField( name, '' );
			}
		} );

		const temp = form.querySelector( '[data-field="iced"]' );
		if ( temp ) {
			temp.hidden = waiting || options.temp !== 'both';
			if ( options.temp !== 'both' ) {
				setField( 'iced', options.temp === 'iced' ? 'yes' : 'no' );
			}
		}
		const note = form.querySelector( '[data-field="note"]' );
		if ( note ) {
			note.hidden = waiting;
		}

		const extras = form.querySelector( '[data-field="extras"]' );
		if ( extras ) {
			extras.querySelectorAll( '[data-extra]' ).forEach( ( row ) => {
				const offered = options.extras.includes( row.dataset.extra );
				row.hidden = ! offered;
				if ( ! offered ) {
					row.querySelector( 'input' ).checked = false;
				}
			} );
			extras.hidden = ! options.extras.length;
		}

		applyMilkRule();
	}

	/** Hide "None" and mark milk Required while a milk drink is selected. */
	function applyMilkRule() {
		const section = form.querySelector( '[data-field="milk"]' );
		if ( ! section ) {
			return;
		}
		const must = milkRequired();
		const tag = section.querySelector( '.barista-order__tag' );
		tag.classList.toggle( 'barista-order__tag--required', must );
		tag.classList.toggle( 'barista-order__tag--optional', ! must );
		tag.querySelector( '.barista-order__tag-text' ).textContent = must
			? tag.dataset.requiredText
			: tag.dataset.optionalText;

		const noneRow = section.querySelector( '.barista-order__option--none' );
		if ( noneRow ) {
			const none = noneRow.querySelector( 'input' );
			noneRow.hidden = must;
			none.disabled = must;
			if ( must && none.checked ) {
				none.checked = false;
			}
			if ( ! must && ! section.querySelector( 'input:checked' ) ) {
				none.checked = true;
			}
		}
		const blank = section.querySelector( 'select option[value=""]' );
		if ( blank ) {
			blank.disabled = must;
		}
	}

	/**
	 * The − 2 + under the sweetener: shown for measured sweeteners only.
	 * A newly picked sweetener starts at the featured drink's amount (when
	 * it's that drink's sweetener) or its own default.
	 */
	function syncAmount() {
		const field = form.elements.syrup_amount;
		const row = form.querySelector( '[data-amount]' );
		if ( ! field || ! row ) {
			return;
		}
		const syrup = fieldValue( form, 'syrup' );
		const info = amountInfo( form, syrup );
		if ( ! info ) {
			field.value = '';
			amountFor = syrup;
			row.hidden = true;
			return;
		}
		if ( syrup !== amountFor ) {
			const picked = featuredPicked();
			setField( 'syrup_amount', ( picked?.dataset.syrup === syrup && Number( picked.dataset.syrupAmount ) ) || info.default );
		}
		const n = clampAmount( Number( field.value ), info );
		field.value = String( n );
		row.hidden = false;
		row.querySelector( '[data-amount-label]' ).textContent = info.units.charAt( 0 ).toUpperCase() + info.units.slice( 1 );
		row.querySelector( '[data-amount-value]' ).replaceChildren(
			el( 'span', '', String( n ) ),
			el( 'span', 'barista-order__sr', ` ${ n === 1 ? info.unit : info.units }` )
		);
		// aria-disabled rather than disabled, so focus stays on the button at either end.
		row.querySelector( '[data-amount-step="-1"]' ).setAttribute( 'aria-disabled', String( n <= 1 ) );
		row.querySelector( '[data-amount-step="1"]' ).setAttribute( 'aria-disabled', String( n >= info.max ) );
	}

	/** − or +: one step, within the sweetener's limits. */
	function stepAmount( by ) {
		const info = amountInfo( form, fieldValue( form, 'syrup' ) );
		if ( ! info ) {
			return;
		}
		const now = clampAmount( Number( form.elements.syrup_amount.value ), info );
		setField( 'syrup_amount', clampAmount( now + by, info ) );
		renderBuild();
	}

	function setField( name, value ) {
		const field = form.elements[ name ];
		if ( ! field ) {
			return;
		}
		if ( name === 'syrup_amount' ) {
			field.value = value ? String( value ) : '';
			amountFor = fieldValue( form, 'syrup' );
			return;
		}
		// Sold-out choices are disabled: nothing fills them in, so an edited
		// or re-ordered drink asks again instead of ordering what's run out.
		if ( Array.isArray( value ) || name === 'extras' ) {
			const list = Array.isArray( value ) ? value : [];
			form.querySelectorAll( `input[type="checkbox"][name="${ name }"]` ).forEach( ( box ) => ( box.checked = ! box.disabled && list.includes( box.value ) ) );
			return;
		}
		if ( field.tagName === 'SELECT' ) {
			const option = Array.from( field.options ).find( ( o ) => o.value === ( value || '' ) );
			field.value = option && ! option.disabled ? option.value : '';
			return;
		}
		if ( field.tagName === 'TEXTAREA' || field.type === 'text' ) {
			field.value = value || '';
			return;
		}
		radios( name ).forEach( ( r ) => ( r.checked = ! r.disabled && r.value === ( value || '' ) ) );
	}

	/** Required questions this drink hasn't answered yet, in form order. */
	function missingFor( item ) {
		const missing = {};
		DRINK_FIELDS.forEach( ( key ) => {
			if ( key === 'extras' || key === 'featured' || key === 'syrup_amount' || ( item.drink && ! asks( item.drink, key ) ) ) {
				return;
			}
			const isRequired = key === 'drink' ? true : key === 'milk' ? milkRequired() : required[ key ];
			if ( isRequired && ! item[ key ] ) {
				missing[ key ] = MESSAGES[ key ] || 'Please fill this in.';
			}
		} );
		return missing;
	}

	/**
	 * After a featured pick, bring the first question it still needs (a milk,
	 * usually) into view and draw the eye to it, instead of leaving the
	 * customer to find out when "Add to order" fails.
	 */
	function guideToMissing() {
		const first = Object.keys( missingFor( readDrink( form ) ) )[ 0 ];
		const section = first && form.querySelector( `[data-field="${ first }"]` );
		if ( ! section || section.hidden ) {
			return;
		}
		section.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		section.removeAttribute( 'data-attention' );
		void section.offsetWidth; // Restart the highlight if it's already showing.
		section.setAttribute( 'data-attention', '' );
		clearTimeout( section.attentionTimer );
		section.attentionTimer = setTimeout( () => section.removeAttribute( 'data-attention' ), 2400 );
	}

	/** The drink's name alone ("Iced Vanilla Latte"), for the order bar. */
	function shortText( item ) {
		if ( ! item.drink ) {
			return '';
		}
		const title = drinkTitle( item );
		return item.iced === 'yes' ? `${ form.dataset.icedWord } ${ title }` : title;
	}

	/**
	 * A confirmation line, laid out like the cart: "2× Vanilla Latte" (and any
	 * status tag) on top, what's in it and the customer's note underneath.
	 *
	 * @param {Object}  item    The drink.
	 * @param {number}  n       How many identical drinks.
	 * @param {Element} [badge] Ready / Preparing tag beside the name.
	 */
	function successLine( item, n, badge ) {
		const li = el( 'li', 'barista-order__success-line' );
		const title = el( 'span', 'barista-order__line-title', `${ n > 1 ? `${ n }× ` : '' }${ shortText( item ) }` );
		if ( badge ) {
			title.append( badge );
		}
		li.append( title );
		const details = drinkDetails( item, form );
		if ( details ) {
			li.append( el( 'span', 'barista-order__line-note', details ) );
		}
		if ( item.note ) {
			li.append( el( 'span', 'barista-order__line-note', `“${ item.note }”` ) );
		}
		return li;
	}

	// ── Rendering ────────────────────────────────────────────

	function renderBuild() {
		syncFeatured();
		applyDrinkRules();
		syncAmount();
		renderFolds();
		lastFeatured = featuredPicked()?.value || '';

		// "Or build your own" → "Customize your drink" once a featured drink
		// starts this drink, and it stays that way while it's being tweaked.
		const divider = root.querySelector( '[data-divider]' );
		if ( divider ) {
			divider.querySelector( '[data-divider-text]' ).textContent =
				featuredPicked() || folded.size ? divider.dataset.customText : divider.dataset.buildText;
		}
		// While a required answer is missing, the bar says what's needed.
		const current = readDrink( form );
		const need = Object.keys( missingFor( current ) )[ 0 ];
		const addButton = panels.build.querySelector( '[data-action="add"]' );
		addButton.classList.toggle( 'is-incomplete', !! need );
		addButton.querySelector( '.barista-order__submit-label' ).textContent = need
			? NEEDS[ need ] || MESSAGES[ need ]
			: editIndex === null
			? form.dataset.addLabel
			: form.dataset.updateLabel;

		const text = shortText( current );
		const summary = panels.build.querySelector( '[data-summary]' );
		summary.textContent = text;
		summary.hidden = ! text;

		const viewCart = panels.build.querySelector( '[data-action="view-cart"]' );
		viewCart.hidden = cart.length === 0;
		viewCart.querySelector( '[data-cart-count]' ).textContent = cart.length;

		// Clear shows once there's a drink to clear. Not while editing a basket
		// drink: "Your order" already backs out of that, leaving it as it was.
		if ( clearButton ) {
			clearButton.hidden = ! current.drink || editIndex !== null;
			clearButton.setAttribute( 'aria-label', `${ form.dataset.clearLabel } ${ text }`.trim() );
		}
	}

	// ── Pickup time ──────────────────────────────────────────
	const nudge = form.querySelector( '[data-arrival-stepper]' );
	const exactLink = form.querySelector( '[data-arrival-exact]' );
	const exactWrap = form.querySelector( '.barista-order__later' );

	/** Stepper, exact-time link and exact-time input, to match the state. */
	function renderArrival() {
		const mode = arrivalMode( form );
		nudge.hidden = mode !== 'relative';
		exactLink.hidden = mode === 'exact'; // Already open.
		exactWrap.hidden = mode !== 'exact';
		if ( mode !== 'relative' ) {
			return;
		}
		const offset = arrivalOffset( form );
		nudge.querySelector( '[data-stepper-time]' ).textContent = timeFormat.format( arrivalDate( form ) );
		nudge.querySelector( '[data-stepper-in]' ).textContent = readyIn( offset );
		// aria-disabled, not disabled, so a button keeps focus at its limit.
		nudge.querySelector( '[data-arrival-step="-1"]' ).setAttribute( 'aria-disabled', String( offset <= minOffset( form ) ) );
		nudge.querySelector( '[data-arrival-step="1"]' ).setAttribute( 'aria-disabled', String( offset >= MAX_OFFSET ) );
	}

	function readyIn( offset ) {
		const tpl = form.dataset.readyIn || 'ready in ~%d min';
		return tpl.includes( '%d' ) ? tpl.replace( '%d', offset ) : tpl;
	}

	function setArrival( mode, offset = arrivalOffset( form ) ) {
		form.dataset.arrivalMode = mode;
		form.dataset.arrivalOffset = String( offset );
	}

	/** The quick pick matching the offset is selected; none when nudged off them. */
	function syncPresets() {
		const mode = arrivalMode( form );
		const offset = String( arrivalOffset( form ) );
		form.querySelectorAll( 'input[name="arrival_choice"]' ).forEach( ( radio ) => {
			radio.checked = mode === 'relative' ? radio.value === offset : mode === 'asap' && radio.value === '0';
		} );
	}

	function nudgeArrival( direction ) {
		const offset = Math.min( MAX_OFFSET, Math.max( minOffset( form ), arrivalOffset( form ) + direction * STEP ) );
		if ( offset === arrivalOffset( form ) ) {
			return; // At a limit.
		}
		setArrival( 'relative', offset );
		syncPresets();
		clearArrivalError();
		renderCheckout();
		// Spoken once per press, not on the 30-second refresh.
		nudge.querySelector( '[data-stepper-live]' ).textContent = `${ timeFormat.format( arrivalDate( form ) ) }, ${ readyIn( offset ) }`;
	}

	function pickExactTime() {
		const input = exactWrap.querySelector( 'input' );
		const start = arrivalMode( form ) === 'relative' ? arrivalDate( form ) : ceil5( inMinutes( 60 ) );
		input.value = pad( start.getHours() ) + ':' + pad( start.getMinutes() );
		setArrival( 'exact' );
		syncPresets();
		clearArrivalError();
		renderCheckout();
		input.focus();
	}

	function resetArrival() {
		setArrival( 'none', 0 );
		syncPresets();
		renderArrival();
		nudge.querySelector( '[data-stepper-live]' ).textContent = '';
	}

	function clearArrivalError() {
		const wrap = form.querySelector( '[data-field="arrival"]' );
		const error = wrap.querySelector( '.barista-order__error' );
		if ( ! error.hidden ) {
			error.hidden = true;
			wrap.removeAttribute( 'data-invalid' );
			wrap.querySelectorAll( '[aria-invalid]' ).forEach( ( el ) => el.removeAttribute( 'aria-invalid' ) );
		}
	}

	nudge.querySelectorAll( '[data-arrival-step]' ).forEach( ( button ) => {
		button.addEventListener( 'click', () => nudgeArrival( Number( button.dataset.arrivalStep ) ) );
	} );
	exactLink.addEventListener( 'click', pickExactTime );

	function renderCheckout() {
		form.querySelectorAll( '[data-arrival-time]' ).forEach( ( node ) => {
			node.textContent = timeFormat.format( ceil5( inMinutes( Number( node.dataset.arrivalTime ) ) ) );
		} );

		// Identical drinks share a line with a − 2 + count, so two of the
		// same is one tap rather than building it twice.
		const lines = panels.checkout.querySelector( '[data-cart-lines]' );
		const groups = [];
		cart.forEach( ( item, index ) => {
			const key = JSON.stringify( item );
			const found = groups.find( ( g ) => g.key === key );
			if ( found ) {
				found.indices.push( index );
			} else {
				groups.push( { key, item, indices: [ index ] } );
			}
		} );
		const ICON_MINUS = '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3.5 8h9" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>';
		const ICON_PLUS = '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3.5 8h9M8 3.5v9" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>';
		const ICON_BIN = '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3 4.5h10M6.5 4.5V3h3v1.5M4.5 4.5l.6 8.5h5.8l.6-8.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
		lines.replaceChildren(
			...groups.map( ( { item, indices } ) => {
				const n = indices.length;
				const text = drinkText( form, item );
				const li = el( 'li', 'barista-order__line' );
				// Name, then what's in it, then Edit, so the − 1 + has room beside them.
				const body = el( 'div', 'barista-order__line-body' );
				body.append( el( 'span', 'barista-order__line-title', shortText( item ) ) );
				const details = drinkDetails( item, form );
				if ( details ) {
					body.append( el( 'span', 'barista-order__line-note', details ) );
				}
				if ( item.note ) {
					body.append( el( 'span', 'barista-order__line-note', `“${ item.note }”` ) );
				}
				const gone = soldOutIn( item );
				if ( gone ) {
					body.append( el( 'span', 'barista-order__line-note barista-order__line-gone', `${ gone } just sold out. Edit or remove this drink.` ) );
				}
				const edit = el( 'button', 'barista-order__edit barista-order__line-edit', form.dataset.editLabel );
				edit.type = 'button';
				edit.dataset.edit = indices[ 0 ];
				edit.dataset.editGroup = indices.join( ',' );
				edit.setAttribute( 'aria-label', `${ form.dataset.editLabel } ${ text }` );

				const stepper = el( 'span', 'barista-order__stepper barista-order__qty' );
				stepper.setAttribute( 'role', 'group' );
				stepper.setAttribute( 'aria-label', `${ text }: ${ n }` );
				const less = el( 'button', 'barista-order__step-btn' );
				less.type = 'button';
				less.dataset.qty = '-1';
				less.dataset.qtyAt = indices[ n - 1 ];
				less.innerHTML = n === 1 ? ICON_BIN : ICON_MINUS;
				less.setAttribute( 'aria-label', n === 1 ? `${ form.dataset.removeLabel } ${ text }` : `One fewer ${ text }` );
				const value = el( 'output', 'barista-order__amount-value', String( n ) );
				value.setAttribute( 'aria-live', 'polite' );
				const more = el( 'button', 'barista-order__step-btn' );
				more.type = 'button';
				more.dataset.qty = '1';
				more.dataset.qtyAt = indices[ n - 1 ];
				more.innerHTML = ICON_PLUS;
				more.setAttribute( 'aria-label', `One more ${ text }` );
				more.setAttribute( 'aria-disabled', String( cart.length >= MAX_DRINKS ) );
				stepper.append( less, value, more );

				body.append( edit );
				li.append( body, stepper );
				return li;
			} )
		);

		const tag = panels.checkout.querySelector( '[data-cart-count-tag]' );
		tag.textContent = cart.length;

		const addAnother = panels.checkout.querySelector( '[data-action="add-another"]' );
		addAnother.hidden = cart.length >= MAX_DRINKS;

		renderArrival();

		const when = arrivalDate( form );
		const parts = [ cart.length === 1 ? '1 drink' : `${ cart.length } drinks` ];
		if ( isAsap( form ) ) {
			parts.push( form.dataset.asapLabel );
		} else if ( when ) {
			parts.push( timeFormat.format( when ) );
		}
		panels.checkout.querySelector( '[data-checkout-summary]' ).textContent = parts.join( ' · ' );

	}

	function go( step, focusTarget ) {
		if ( step !== form.dataset.step ) {
			showCartNotice( '' ); // "Added 2 drinks…" belongs to the moment it happened.
		}
		hideUndo();
		form.dataset.step = step;
		panels.build.hidden = step !== 'build';
		panels.checkout.hidden = step !== 'checkout';
		clearErrors();
		if ( step === 'build' ) {
			renderBuild();
		} else {
			renderCheckout();
		}
		root.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		( focusTarget || panels[ step ].querySelector( 'h3, input, button' ) )?.focus( { preventScroll: true } );
	}

	function resetDrink() {
		folded = new Set();
		amountFor = '';
		DRINK_FIELDS.forEach( ( name ) => {
			const field = form.elements[ name ];
			if ( ! field ) {
				return;
			}
			if ( field instanceof RadioNodeList || field.type === 'radio' || field.type === 'checkbox' ) {
				( field.length ? Array.from( field ) : [ field ] ).forEach( ( r ) => ( r.checked = r.defaultChecked ) );
			} else if ( field.tagName === 'SELECT' ) {
				field.selectedIndex = 0;
			} else {
				field.value = '';
			}
		} );
		applyDrinkRules();
	}

	/** Fill the questions in from a drink: one from the basket, or one just cleared. */
	function fillDrink( item ) {
		setField( 'drink', item.drink );
		applyDrinkRules(); // Before milk, so a milk drink's "None" is already hidden.
		DRINK_FIELDS.filter( ( f ) => f !== 'drink' ).forEach( ( f ) => setField( f, f === 'extras' ? extrasOf( item ) : item[ f ] ) );
	}

	// ── Clear (start this drink over) ────────────────────────
	//
	// Clear, in the order bar beside the drink's name, empties every question
	// in one tap and goes back to the top of the menu. There's no "Are you
	// sure?": the bar offers Undo for a few seconds instead, which puts the
	// drink back exactly as it was. The basket is never touched.

	const clearButton = panels.build.querySelector( '[data-action="clear"]' );
	const undoRow = panels.build.querySelector( '[data-undo]' );
	const UNDO_MS = 10000;
	let cleared = null; // The drink Undo would put back: { item, folded, scroll }.
	let clearedAt = 0;
	let undoTimer = null;

	// A second tap landing just after Clear (a double tap, or Enter held a
	// moment too long) mustn't press what slid into its place.
	const justCleared = () => Date.now() - clearedAt < 500;

	function hideUndo() {
		cleared = null;
		clearTimeout( undoTimer );
		if ( undoRow ) {
			undoRow.hidden = true;
		}
	}

	function clearDrink() {
		const item = readDrink( form );
		if ( ! item.drink || editIndex !== null || ! undoRow ) {
			return;
		}
		hideUndo();
		cleared = { item, folded: new Set( folded ), scroll: window.scrollY };
		clearedAt = Date.now();

		// Focus moves to Undo, since Clear is about to go. Handed over before
		// Clear is hidden, so a tap doesn't leave a keyboard focus ring behind.
		const tpl = form.dataset.clearedText || '%s cleared.';
		undoRow.hidden = false;
		undoRow.querySelector( '[data-undo-text]' ).textContent = tpl.replace( '%s', shortText( item ) );
		undoRow.querySelector( 'button' ).focus( { preventScroll: true } );

		resetDrink();
		clearErrors( panels.build );
		renderBuild();
		// The drink's questions just folded away, so go back to the menu.
		root.scrollIntoView( { behavior: 'smooth', block: 'start' } );

		// Undo stays while it has focus, so it isn't pulled from under a keyboard.
		const expire = () => {
			if ( undoRow.contains( document.activeElement ) ) {
				undoTimer = setTimeout( expire, UNDO_MS );
			} else {
				hideUndo();
			}
		};
		undoTimer = setTimeout( expire, UNDO_MS );
	}

	/** Put the cleared drink back as it was, folds and scroll position included. */
	function undoClear() {
		if ( ! cleared || justCleared() ) {
			return;
		}
		const { item, folded: wasFolded, scroll } = cleared;
		hideUndo();
		fillDrink( item );
		folded = wasFolded;
		renderBuild();
		window.scrollTo( { top: scroll, behavior: 'smooth' } );
		clearButton.focus( { preventScroll: true } );
	}

	// ── Paused ordering ──────────────────────────────────────

	const paused = root.querySelector( '.barista-order__paused' );

	/**
	 * Paused: the notice goes on top and the form stays where it is, greyed
	 * and inert, so customers can still see the menu and nothing they'd
	 * picked is lost. Reopening simply thaws it.
	 */
	function setPaused( on, message, label, state ) {
		if ( message ) {
			paused.querySelector( '[data-paused-message]' ).textContent = message;
		}
		if ( label ) {
			paused.querySelector( '[data-paused-label]' ).textContent = label;
		}
		if ( state ) {
			paused.dataset.state = state; // break → amber dot, closed → grey.
		}
		root.classList.toggle( 'is-paused', on );
		form.inert = on;
		// Someone looking at their confirmation doesn't need to be told; it
		// would read as if their order failed.
		paused.hidden = ! on || ! success.hidden;
	}
	// The server refused an order: freeze now, then fetch which state and its wording.
	const showPaused = ( message ) => {
		setPaused( true, message );
		checkOpen();
	};

	// "Open and taking orders" line; its wording comes from Barista → Settings.
	const openLine = form.querySelector( '[data-open-status]' );

	/**
	 * The page may be cached, so ask the server whether orders are open, on
	 * load and every few seconds after (see "Keep the status live" below).
	 * Pausing freezes the form in place (see setPaused), so it's safe to
	 * apply mid-order too.
	 */
	async function checkOpen() {
		try {
			const res = await fetch( form.dataset.statusEndpoint, { cache: 'no-store', credentials: 'same-origin' } );
			const state = await res.json();
			if ( state.openLabel && openLine ) {
				openLine.querySelector( '[data-open-label]' ).textContent = state.openLabel;
			}
			if ( state.accepting === false ) {
				setPaused( true, state.message, state.label, state.state );
			} else if ( state.accepting === true ) {
				setPaused( false );
			}
			applySoldOut( state.soldOut );
		} catch ( e ) {}
	}

	// ── Sold out, kept live ──────────────────────────────────

	// What has sold out since the page was opened arrives with the open/closed
	// check, so a form that's been open a while greys it out too, rather than
	// letting the order fail at the very end.
	const soldOutText = form.dataset.soldOutLabel || 'Sold out';
	let soldOut = null; // { drink, milk, syrup, extra, featured, featuredItself }, once the café has said.
	let soldOutSig = '';

	/** Grey out one choice, or bring it back: its row, its "Sold out" tag and the input. */
	function markSoldOut( input, out ) {
		const row = input.closest( 'label' );
		if ( input.disabled === out && ( ! row || row.classList.contains( 'is-sold-out' ) === out ) ) {
			return;
		}
		input.disabled = out;
		if ( out ) {
			input.checked = false; // Nothing that's run out stays picked.
		}
		if ( ! row ) {
			return;
		}
		row.classList.toggle( 'is-sold-out', out );
		const tag = row.querySelector( '.barista-order__sold-out' );
		if ( out && ! tag ) {
			( row.querySelector( '.barista-order__option-text, .barista-order__card-name' ) || input ).after( el( 'span', 'barista-order__sold-out', soldOutText ) );
		} else if ( ! out && tag ) {
			tag.remove();
		}
	}

	function applySoldOut( out ) {
		if ( ! out || typeof out !== 'object' ) {
			return;
		}
		const sig = JSON.stringify( out );
		if ( sig === soldOutSig ) {
			return;
		}
		soldOut = out;
		soldOutSig = sig;
		const gone = ( key ) => new Set( Array.isArray( out[ key ] ) ? out[ key ] : [] );

		[ 'drink', 'milk', 'syrup' ].forEach( ( name ) => {
			const list = gone( name );
			const field = form.elements[ name ];
			if ( field && field.tagName === 'SELECT' ) {
				Array.from( field.options )
					.filter( ( o ) => o.value )
					.forEach( ( o ) => {
						const isOut = list.has( o.value );
						if ( o.disabled === isOut ) {
							return;
						}
						if ( isOut && o.selected ) {
							field.value = '';
						}
						o.disabled = isOut;
						o.textContent = isOut ? `${ o.value } (${ soldOutText })` : o.value;
					} );
				return;
			}
			// "None" has no value, and applyMilkRule() looks after it.
			radios( name )
				.filter( ( r ) => r.type === 'radio' && r.value )
				.forEach( ( r ) => markSoldOut( r, list.has( r.value ) ) );
		} );

		const extras = gone( 'extra' );
		form.querySelectorAll( 'input[type="checkbox"][name="extras"]' ).forEach( ( box ) => markSoldOut( box, extras.has( box.value ) ) );

		const featured = gone( 'featured' );
		radios( 'featured' ).forEach( ( r ) => {
			markSoldOut( r, featured.has( r.value ) );
			// A sold-out extra comes off a featured drink; one that's back goes on again.
			try {
				const all = JSON.parse( r.dataset.allExtras || 'null' );
				if ( Array.isArray( all ) ) {
					r.dataset.extras = JSON.stringify( all.filter( ( x ) => ! extras.has( x ) ) );
				}
			} catch ( e ) {}
		} );

		if ( form.dataset.step === 'checkout' ) {
			renderCheckout();
		} else {
			renderBuild();
		}
	}

	/** The first thing in a basket drink that has sold out, or ''. Mirrors the café's own check. */
	function soldOutIn( item ) {
		if ( ! soldOut || ! item ) {
			return '';
		}
		const has = ( key, value ) => !! value && Array.isArray( soldOut[ key ] ) && soldOut[ key ].includes( value );
		if ( has( 'featuredItself', item.featured ) ) {
			return item.featured;
		}
		const field = [ 'drink', 'milk', 'syrup' ].find( ( f ) => has( f, item[ f ] ) );
		return field ? item[ field ] : extrasOf( item ).find( ( x ) => has( 'extra', x ) ) || '';
	}

	// ── Live order status on the confirmation ────────────────

	// The placed order is remembered in localStorage, so it survives a refresh
	// and closing the tab. It's forgotten 30 minutes after it's ready (or
	// cancelled), after 12 hours at most, or when "Place another order" is tapped.
	const trackKey = 'barista-track:' + location.pathname;
	const TRACK_MAX_MS = 12 * 60 * 60 * 1000;
	const DONE_KEEP_MS = 30 * 60 * 1000;
	let trackTimer = null;

	function readTracked() {
		try {
			const t = JSON.parse( localStorage.getItem( trackKey ) || 'null' );
			if ( ! t || ! t.code || ! t.token ) {
				return null;
			}
			const now = Date.now();
			if ( now - ( t.savedAt || 0 ) > TRACK_MAX_MS || ( t.doneAt && now - t.doneAt > DONE_KEEP_MS ) ) {
				localStorage.removeItem( trackKey );
				return null;
			}
			return t;
		} catch ( e ) {
			return null;
		}
	}

	function writeTracked( patch ) {
		try {
			const t = { ...( readTracked() || {} ), ...patch };
			localStorage.setItem( trackKey, JSON.stringify( t ) );
		} catch ( e ) {}
	}

	/**
	 * Received → (Accepted) → Preparing → Ready. "Accepted" appears only when
	 * new-order alerts are on, and lights up once a barista has seen the order
	 * (tapped it in the queue, or started it).
	 *
	 * @param {string} status Order status.
	 * @param {Object} [info] { accepted, acceptStep } from the server.
	 */
	function showProgress( status, info = {} ) {
		const acceptLi = success.querySelector( '[data-progress-step="accepted"]' );
		if ( acceptLi && typeof info.acceptStep === 'boolean' ) {
			acceptLi.hidden = ! info.acceptStep;
		}
		const withAccept = acceptLi && ! acceptLi.hidden;
		const order = withAccept ? [ 'new', 'accepted', 'in_progress', 'complete' ] : [ 'new', 'in_progress', 'complete' ];
		const at = order.indexOf( withAccept && status === 'new' && info.accepted ? 'accepted' : status );
		success.querySelectorAll( '[data-progress-step]:not([hidden])' ).forEach( ( li ) => {
			const i = order.indexOf( li.dataset.progressStep );
			li.dataset.state = i < at ? 'done' : i === at ? 'current' : 'todo';
			if ( i === at ) {
				li.setAttribute( 'aria-current', 'step' );
			} else {
				li.removeAttribute( 'aria-current' );
			}
		} );
		// A customer who's switched tabs sees it's ready from the tab title.
		document.title = status === 'complete' ? `${ form.dataset.readyTitle } ${ baseTitle }` : baseTitle;
		success.querySelector( '[data-progress]' ).hidden = status === 'cancelled';
		success.querySelector( '[data-cancelled]' ).hidden = status !== 'cancelled';
		success.dataset.status = status;

		// The headline follows the order: "Got it! Your order’s in." →
		// "Preparing" → "Ready!".
		const headline = success.querySelector( '[data-success-headline]' );
		if ( headline ) {
			const making = success.querySelector( '[data-progress-step="in_progress"] span' )?.textContent.trim();
			const ready = success.querySelector( '[data-progress-step="complete"] span' )?.textContent.trim();
			const text = { in_progress: making, complete: ready && `${ ready }!` }[ status ];
			if ( text ) {
				headline.textContent = text;
			} else {
				headline.innerHTML = headline.dataset.default || headline.innerHTML;
			}
		}

		// Several drinks are made one by one: say how many are ready so far.
		// The order itself stays "Preparing" until all of them are.
		const items = Array.isArray( info.items ) ? info.items : [];
		const ready = items.filter( ( i ) => i.status === 'complete' ).length;
		const readyLine = success.querySelector( '[data-drinks-ready]' );
		readyLine.hidden = ! ( status === 'in_progress' && items.length > 1 && ready > 0 );
		readyLine.textContent = `${ ready } of ${ items.length } drinks ready`;
	}

	/** The "Ready" step's wording (block settings), reused on finished drinks. */
	const readyWord = () => success.querySelector( '[data-progress-step="complete"] span' )?.textContent.trim() || 'Ready';

	/** Identical drinks (at the same stage) as one "2× Latte" line. */
	function sameLines( items ) {
		const lines = [];
		items.forEach( ( item ) => {
			const key = JSON.stringify( [ drinkText( form, item ), item.note || '', item.status || '' ] );
			const found = lines.find( ( l ) => l.key === key );
			if ( found ) {
				found.n++;
			} else {
				lines.push( { key, item, n: 1 } );
			}
		} );
		return lines;
	}

	/**
	 * The pickup ticket: the name big, the order code beside it (what the
	 * customer shows at the counter), and the pickup time under them.
	 */
	function showTicket( name, code, pickup ) {
		const ticket = success.querySelector( '[data-ticket]' );
		const shownCode = form.dataset.showCode !== '0' ? code || '' : '';
		ticket.querySelector( '[data-ticket-name]' ).textContent = name || '';
		const codeEl = ticket.querySelector( '[data-ticket-code]' );
		codeEl.textContent = shownCode;
		codeEl.hidden = ! shownCode;
		codeEl.setAttribute( 'aria-label', shownCode ? codeLabel( code ) : '' );
		ticket.hidden = ! name && ! shownCode;
		success.querySelector( '[data-success-meta]' ).textContent = pickup ? `${ form.dataset.pickupWord } ${ pickup }` : '';
	}

	/** Name · pickup time · order code, and the drinks, from the server's copy. */
	function showOrder( order ) {
		const pickup = order.asap || readTracked()?.asap ? form.dataset.asapLabel : order.pickup && timeFormat.format( new Date( order.pickup ) );
		showTicket( order.name, order.code, pickup );
		if ( Array.isArray( order.items ) ) {
			success
				.querySelector( '[data-success-lines]' )
				.replaceChildren(
					...sameLines( order.items ).map( ( { item, n } ) => {
						// Mark finished drinks while the rest of the order is still being made.
						if ( item.status === 'complete' && order.status === 'in_progress' ) {
							const li = successLine( item, n, el( 'span', 'barista-order__line-ready', readyWord() ) );
							li.classList.add( 'is-ready' );
							return li;
						}
						if ( item.status === 'in_progress' && order.items.some( ( i ) => i.status !== 'in_progress' ) ) {
							return successLine( item, n, el( 'span', 'barista-order__line-making', stepWord( 'in_progress' ) ) );
						}
						return successLine( item, n );
					} )
				);
		}
	}

	/** Stop polling and forget the order (e.g. "Place another order"). */
	function stopTracking() {
		document.title = baseTitle;
		clearTimeout( trackTimer );
		trackTimer = null;
		try {
			localStorage.removeItem( trackKey );
		} catch ( e ) {}
	}

	function track( code, token, { firstPollMs = 4000, asap = false } = {} ) {
		if ( ! code || ! token ) {
			return;
		}
		if ( ! readTracked() ) {
			writeTracked( { code, token, asap, savedAt: Date.now() } );
		}
		showProgress( 'new' );
		const poll = async () => {
			try {
				const res = await fetch(
					form.dataset.orderEndpoint + encodeURIComponent( code ) + '?token=' + encodeURIComponent( token ),
					{ cache: 'no-store', credentials: 'same-origin' }
				);
				if ( res.ok ) {
					const order = await res.json();
					showOrder( order );
					showProgress( order.status, order );
					if ( order.status === 'complete' || order.status === 'cancelled' ) {
						// Keep showing the result for a while, but stop asking.
						if ( ! readTracked()?.doneAt ) {
							writeTracked( { doneAt: Date.now() } );
						}
						clearTimeout( trackTimer );
						return;
					}
				} else if ( res.status === 404 ) {
					// The order was cleared from the system; stop asking about it,
					// and don't leave a stale "Preparing" headline behind.
					success.querySelector( '[data-progress]' ).hidden = true;
					const headline = success.querySelector( '[data-success-headline]' );
					if ( headline?.dataset.default ) {
						headline.innerHTML = headline.dataset.default;
					}
					stopTracking();
					return;
				}
			} catch ( e ) {}
			trackTimer = setTimeout( poll, document.hidden ? 30000 : 10000 );
		};
		clearTimeout( trackTimer );
		trackTimer = setTimeout( poll, firstPollMs );
	}

	// ── Past orders (kept on this device) ────────────────────
	//
	// No accounts: each browser remembers its last few orders, so a regular
	// can add a previous order to the basket in one tap. Drinks are checked
	// against today's menu first; anything no longer offered is skipped.

	const historyKey = 'barista-history:' + location.pathname;
	const HISTORY_MAX = 5;
	const historyToggle = form.querySelector( '[data-action="history"]' );
	const historyPanel = form.querySelector( '[data-history]' );

	function readHistory() {
		try {
			const list = JSON.parse( localStorage.getItem( historyKey ) || '[]' );
			return Array.isArray( list ) ? list.filter( ( o ) => o && Array.isArray( o.items ) && o.items.length ) : [];
		} catch ( e ) {
			return [];
		}
	}

	function writeHistory( list ) {
		try {
			if ( list.length ) {
				localStorage.setItem( historyKey, JSON.stringify( list.slice( 0, HISTORY_MAX ) ) );
			} else {
				localStorage.removeItem( historyKey );
			}
		} catch ( e ) {}
	}

	/**
	 * Keep the order's private token too (the same one the order being
	 * tracked keeps), so Past orders can show how an unfinished one is going.
	 */
	function rememberOrder( code, items, token = '' ) {
		const entry = { code: code || '', token: token || '', at: Date.now(), items: items.map( ( i ) => ( { ...i } ) ) };
		writeHistory( [ entry, ...readHistory().filter( ( o ) => ! code || o.code !== code ) ] );
	}

	const dayFormat = new Intl.DateTimeFormat( undefined, { weekday: 'short', month: 'short', day: 'numeric' } );
	function whenLabel( ms ) {
		const d = new Date( ms );
		const days = Math.round( ( new Date().setHours( 0, 0, 0, 0 ) - new Date( ms ).setHours( 0, 0, 0, 0 ) ) / 86400000 );
		const day = days === 0 ? 'Today' : days === 1 ? 'Yesterday' : dayFormat.format( d );
		return `${ day }, ${ timeFormat.format( d ) }`;
	}

	/** Values a menu question offers today (sold-out ones left out), or null when it's a free-text box. */
	function offered( name ) {
		const field = form.elements[ name ];
		if ( ! field ) {
			return [];
		}
		if ( field.tagName === 'SELECT' ) {
			return Array.from( field.options )
				.filter( ( o ) => ! o.disabled )
				.map( ( o ) => o.value )
				.filter( Boolean );
		}
		if ( field.tagName === 'TEXTAREA' || field.type === 'text' ) {
			return null;
		}
		return radios( name )
			.filter( ( r ) => ! r.disabled )
			.map( ( r ) => r.value )
			.filter( Boolean );
	}
	/** An extra on today's menu that's sold out. */
	const extraSoldOut = ( name ) =>
		Array.from( form.querySelectorAll( 'input[name="extras"]' ) ).some( ( box ) => box.value === name && box.disabled );
	const isOffered = ( name, value ) => ! value || offered( name ) === null || offered( name ).includes( value );

	/** A past drink as it can be ordered today, or null if it can't. */
	function revive( item ) {
		if ( ! item?.drink || ! isOffered( 'drink', item.drink ) || ! isOffered( 'milk', item.milk ) || ! isOffered( 'syrup', item.syrup ) ) {
			return null;
		}
		const options = optionsFor( item.drink );
		const extras = extrasOf( item );
		// The drink may have changed since: no milk now, hot only, an extra dropped…
		if (
			( item.milk && ! asks( item.drink, 'milk' ) ) ||
			( item.syrup && ! asks( item.drink, 'syrup' ) ) ||
			( options.temp === 'hot' && item.iced === 'yes' ) ||
			( options.temp === 'iced' && item.iced !== 'yes' && item.iced ) ||
			extras.some( ( x ) => ! options.extras.includes( x ) || extraSoldOut( x ) )
		) {
			return null;
		}
		const drink = {
			drink: item.drink,
			featured: '',
			// Older orders may not have one; Hot is the default unless the drink only comes iced.
			iced: item.iced === 'yes' || options.temp === 'iced' ? 'yes' : 'no',
			milk: item.milk || '',
			syrup: item.syrup || '',
			extras,
			note: item.note || '',
		};
		// Keep the featured name only while that featured drink still matches (its extras are optional).
		const preset = radios( 'featured' ).find( ( r ) => r.value === item.featured );
		if ( preset?.disabled ) {
			return null; // That featured drink is sold out today.
		}
		if (
			preset &&
			preset.dataset.drink === drink.drink &&
			( ! preset.dataset.syrup || preset.dataset.syrup === drink.syrup )
		) {
			drink.featured = preset.value;
		}
		// The amount it had, within today's limits; a sweetener that's now measured starts at its default.
		const info = amountInfo( form, drink.syrup );
		const presetAmount = drink.featured && preset.dataset.syrup === drink.syrup ? Number( preset.dataset.syrupAmount ) : 0;
		drink.syrup_amount = info ? clampAmount( Number( item.syrup_amount ) || presetAmount, info ) : 0;
		drink.syrup_measure = measureText( drink.syrup_amount, info );
		const milkNeeded =
			asks( drink.drink, 'milk' ) && ( required.milk || options.milk === 'required' || ( drink.featured && preset?.dataset.needsMilk ) );
		if ( milkNeeded && ! drink.milk ) {
			return null;
		}
		if ( DRINK_FIELDS.some( ( f ) => ! [ 'milk', 'featured', 'extras' ].includes( f ) && required[ f ] && asks( drink.drink, f ) && ! drink[ f ] ) ) {
			return null;
		}
		return drink;
	}

	function renderHistory() {
		const list = readHistory();
		if ( historyToggle ) {
			historyToggle.hidden = ! list.length;
		}
		if ( ! historyPanel ) {
			return;
		}
		if ( ! list.length ) {
			setHistoryOpen( false );
		}
		const addLabel = form.dataset.reorderLabel;
		const allLabel = form.dataset.reorderAllLabel;
		historyPanel.querySelector( '[data-history-list]' ).replaceChildren(
			...list.map( ( order, index ) => {
				const li = el( 'li', 'barista-order__past-order' );
				li.dataset.pastAt = order.at;

				// Header: when, the order code and its live status; "Add all" for orders of several drinks.
				const head = el( 'div', 'barista-order__past-head' );
				const meta = [ whenLabel( order.at ), codeLabel( order.code ) ];
				const info = el( 'span', 'barista-order__past-info' );
				const tag = el( 'span', 'barista-order__past-status' );
				tag.hidden = true;
				info.append( el( 'span', 'barista-order__past-meta', meta.filter( Boolean ).join( ' · ' ) ), tag );
				head.append( info );
				const available = order.items.filter( ( item ) => revive( item ) ).length;
				if ( order.items.length > 1 && available ) {
					const all = el( 'button', 'barista-order__edit barista-order__past-all', allLabel );
					all.type = 'button';
					all.dataset.reorder = index;
					all.setAttribute( 'aria-label', `${ allLabel }: ${ order.items.map( ( i ) => drinkText( form, i ) ).join( ', ' ) }` );
					head.append( all );
				}
				li.append( head );

				// One row per drink, like the menu's option rows.
				const drinks = el( 'ul', 'barista-order__past-drinks' );
				order.items.forEach( ( item, itemIndex ) => {
					const row = el( 'li', 'barista-order__past-drink' );
					const text = el( 'div', 'barista-order__past-text' );
					const title = item.iced === 'yes' ? `${ form.dataset.icedWord } ${ drinkTitle( item ) }` : drinkTitle( item );
					text.append( el( 'span', 'barista-order__past-title', title ) );
					const details = drinkDetails( item, form );
					if ( details ) {
						text.append( el( 'span', 'barista-order__past-details', details ) );
					}
					if ( item.note ) {
						text.append( el( 'span', 'barista-order__past-details', `“${ item.note }”` ) );
					}
					row.append( text );
					if ( revive( item ) ) {
						const add = el( 'button', 'barista-order__past-add', addLabel );
						add.type = 'button';
						add.dataset.reorderItem = `${ index }:${ itemIndex }`;
						add.setAttribute( 'aria-label', `${ addLabel } ${ drinkText( form, item ) }` );
						row.append( add );
					} else {
						row.classList.add( 'is-unavailable' );
						row.append( el( 'span', 'barista-order__past-unavailable', 'Not on the menu' ) );
					}
					drinks.append( row );
				} );
				li.append( drinks );
				return li;
			} )
		);
		paintPastStatuses();
		renderAgain();
	}

	// ── Live status on past orders ───────────────────────────
	//
	// While Past orders is open, unfinished orders from the last 12 hours
	// show where they're at (Received, Preparing, 1 of 3 ready…). Ready and
	// cancelled show for half an hour after they happen, then the tag goes.
	// Orders saved before tokens were kept have none and show no status.

	let pastTimer = null;

	/** A progress step's wording from the block settings. */
	const stepWord = ( step ) => success.querySelector( `[data-progress-step="${ step }"] span` )?.textContent.trim() || '';

	/** Still worth asking the server about. */
	const isLive = ( o ) => !! o.token && ! o.doneAt && Date.now() - o.at < TRACK_MAX_MS;

	/** The tag's text for a past order, or '' for none. */
	function pastStatusText( o ) {
		if ( ! o.status || Date.now() - o.at > TRACK_MAX_MS ) {
			return '';
		}
		if ( o.doneAt ) {
			if ( Date.now() - o.doneAt > DONE_KEEP_MS ) {
				return '';
			}
			return o.status === 'complete' ? readyWord() : 'Cancelled';
		}
		if ( o.status === 'in_progress' ) {
			return o.total > 1 && o.ready > 0 ? `${ o.ready } of ${ o.total } ready` : stepWord( 'in_progress' );
		}
		return o.accepted && o.acceptStep ? stepWord( 'accepted' ) || stepWord( 'new' ) : stepWord( 'new' );
	}

	/** Update the tags in place, so focus on an Add button isn't lost. */
	function paintPastStatuses() {
		if ( ! historyPanel ) {
			return;
		}
		const list = readHistory();
		historyPanel.querySelectorAll( '[data-past-at]' ).forEach( ( li ) => {
			const order = list.find( ( o ) => String( o.at ) === li.dataset.pastAt );
			const tag = li.querySelector( '.barista-order__past-status' );
			const text = order ? pastStatusText( order ) : '';
			tag.textContent = text;
			tag.hidden = ! text;
			tag.dataset.status = text ? order.status : '';
		} );
	}

	/**
	 * Ask about each live past order once, store what came back and repaint.
	 *
	 * @return {Promise<boolean>} Whether any are still worth asking about.
	 */
	async function refreshPast() {
		const live = readHistory().filter( isLive );
		if ( ! live.length ) {
			return false;
		}
		const updates = await Promise.all(
			live.map( async ( o ) => {
				try {
					const res = await fetch( form.dataset.orderEndpoint + encodeURIComponent( o.code ) + '?token=' + encodeURIComponent( o.token ), {
						cache: 'no-store',
						credentials: 'same-origin',
					} );
					if ( res.ok ) {
						const d = await res.json();
						const items = Array.isArray( d.items ) ? d.items : [];
						const done = d.status === 'complete' || d.status === 'cancelled';
						return {
							at: o.at,
							patch: {
								status: d.status,
								accepted: !! d.accepted,
								acceptStep: !! d.acceptStep,
								total: items.length,
								ready: items.filter( ( i ) => i.status === 'complete' ).length,
								// Time it was finished (server clock), so an order ready hours ago doesn't show "Ready".
								...( done ? { doneAt: Math.min( Date.now(), Date.parse( d.updatedAt ) || Date.now() ) } : {} ),
							},
						};
					}
					if ( res.status === 404 ) {
						// Cleared from the system: stop asking and drop any old tag.
						return { at: o.at, patch: { token: '', status: '' } };
					}
				} catch ( e ) {}
				return null;
			} )
		);
		// Re-read: another tab may have added an order meanwhile.
		const list = readHistory().map( ( o ) => {
			const u = updates.find( ( x ) => x && x.at === o.at );
			return u ? { ...o, ...u.patch } : o;
		} );
		writeHistory( list );
		paintPastStatuses();
		return list.some( isLive );
	}

	/** Keep the tags current while the panel is open: every 15 s, or 30 s in a background tab. */
	function watchPast() {
		clearTimeout( pastTimer );
		if ( ! historyPanel || historyPanel.hidden ) {
			return;
		}
		refreshPast().then( ( more ) => {
			if ( more && ! historyPanel.hidden ) {
				pastTimer = setTimeout( watchPast, document.hidden ? 30000 : 15000 );
			}
		} );
	}

	function setHistoryOpen( open ) {
		if ( ! historyPanel ) {
			return;
		}
		historyPanel.hidden = ! open;
		if ( open ) {
			watchPast();
		} else {
			clearTimeout( pastTimer );
		}
		historyToggle?.setAttribute( 'aria-expanded', String( open ) );
		const notice = historyPanel.querySelector( '[data-history-notice]' );
		notice.hidden = true;
		notice.textContent = '';
		if ( open ) {
			historyPanel.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			historyPanel.querySelector( 'h3' ).focus( { preventScroll: true } );
		}
	}

	function showCartNotice( text ) {
		const notice = panels.checkout.querySelector( '[data-cart-notice]' );
		notice.textContent = text;
		notice.hidden = ! text;
	}

	/**
	 * Add past drinks to the basket without leaving the panel, so customers
	 * can add more or carry on building. The button confirms briefly and the
	 * basket count in the order bar updates.
	 *
	 * @param {Array}       items  Past drinks to add.
	 * @param {HTMLElement} button The button that was tapped.
	 */
	function addPast( items, button ) {
		const notice = historyPanel.querySelector( '[data-history-notice]' );
		const ready = items.map( revive ).filter( Boolean );
		const room = Math.max( 0, MAX_DRINKS - cart.length );
		const adding = ready.slice( 0, room );
		if ( ! adding.length ) {
			notice.textContent = ready.length
				? `Your order already has ${ MAX_DRINKS } drinks, the most one order can hold.`
				: 'That drink isn’t on the menu right now.';
			notice.hidden = false;
			return;
		}
		cart.push( ...adding );
		saveCart();
		if ( form.dataset.step === 'checkout' ) {
			renderCheckout();
		} else {
			renderBuild();
		}

		const skipped = items.length - adding.length;
		notice.textContent = skipped
			? `Added ${ adding.length } of ${ items.length } drinks. ${ ready.length > adding.length ? `One order holds up to ${ MAX_DRINKS } drinks.` : 'The others aren’t on the menu right now.' }`
			: '';
		notice.hidden = ! skipped;

		// "Added ✓" for a moment, then back to Add (a second one is fine).
		const label = button.textContent;
		button.classList.add( 'is-added' );
		button.textContent = 'Added ✓';
		button.setAttribute( 'aria-live', 'polite' );
		clearTimeout( button.resetTimer );
		button.resetTimer = setTimeout( () => {
			button.classList.remove( 'is-added' );
			button.textContent = label;
		}, 1600 );
	}

	function reorderAll( index, button ) {
		const order = readHistory()[ index ];
		if ( order ) {
			addPast( order.items.filter( revive ), button );
		}
	}

	function reorderItem( key, button ) {
		const [ orderIndex, itemIndex ] = key.split( ':' ).map( Number );
		const item = readHistory()[ orderIndex ]?.items[ itemIndex ];
		if ( item ) {
			addPast( [ item ], button );
		}
	}

	// ── Name, remembered on this device ──────────────────────

	const nameKey = 'barista-name';
	function rememberName( name ) {
		try {
			if ( name ) {
				localStorage.setItem( nameKey, name );
			}
		} catch ( e ) {}
	}
	function fillName() {
		try {
			const saved = localStorage.getItem( nameKey );
			if ( saved && form.elements.name && ! form.elements.name.value ) {
				form.elements.name.value = saved;
			}
		} catch ( e ) {}
	}
	fillName();

	// ── Order again (the last order, at the top of the menu) ──

	const againRow = form.querySelector( '[data-again]' );
	function renderAgain() {
		if ( ! againRow ) {
			return;
		}
		const last = readHistory()[ 0 ];
		const seen = new Set();
		const picks = ( last?.items || [] )
			.map( ( item, i ) => ( { item, i } ) )
			.filter( ( { item } ) => {
				const key = JSON.stringify( [ item.drink, item.featured, item.iced, item.milk, item.syrup, item.syrup_amount, item.extras, item.note ] );
				if ( seen.has( key ) || ! revive( item ) ) {
					return false;
				}
				seen.add( key );
				return true;
			} )
			.slice( 0, 3 );
		againRow.hidden = ! picks.length;
		const addLabel = form.dataset.reorderLabel;
		againRow.querySelector( '[data-again-list]' ).replaceChildren(
			...picks.map( ( { item, i } ) => {
				const card = el( 'div', 'barista-order__again-card' );
				const text = el( 'div', 'barista-order__past-text' );
				const title = item.iced === 'yes' ? `${ form.dataset.icedWord } ${ drinkTitle( item ) }` : drinkTitle( item );
				text.append( el( 'span', 'barista-order__past-title', title ) );
				const details = drinkDetails( item, form );
				if ( details ) {
					text.append( el( 'span', 'barista-order__past-details', details ) );
				}
				const add = el( 'button', 'barista-order__past-add', addLabel );
				add.type = 'button';
				add.dataset.reorderItem = `0:${ i }`;
				add.setAttribute( 'aria-label', `${ addLabel } ${ drinkText( form, item ) }` );
				card.append( text, add );
				return card;
			} )
		);
	}

	// ── Actions ──────────────────────────────────────────────

	function addToCart() {
		if ( justCleared() ) {
			return;
		}
		clearErrors( panels.build );
		const item = readDrink( form );
		const missing = missingFor( item );
		if ( Object.keys( missing ).length ) {
			showFieldErrors( missing );
			return;
		}
		if ( editIndex !== null && cart[ editIndex ] ) {
			// Editing "2× Latte" changes both.
			( editGroup.length ? editGroup : [ editIndex ] ).forEach( ( i ) => cart[ i ] && ( cart[ i ] = { ...item } ) );
		} else if ( cart.length >= MAX_DRINKS ) {
			go( 'checkout' );
			return;
		} else {
			cart.push( item );
		}
		editIndex = null;
		editGroup = [];
		saveCart();
		resetDrink();
		go( 'checkout', panels.checkout.querySelector( 'h3' ) );
	}

	/** − / + on a basket line: one fewer (the last one removes the line) or one more of the same. */
	function changeQty( at, by ) {
		const item = cart[ at ];
		if ( ! item ) {
			return;
		}
		if ( by > 0 ) {
			if ( cart.length >= MAX_DRINKS ) {
				showCartNotice( `One order holds up to ${ MAX_DRINKS } drinks.` );
				return;
			}
			cart.splice( at + 1, 0, { ...item } );
		} else {
			cart.splice( at, 1 );
		}
		editIndex = null;
		editGroup = [];
		saveCart();
		if ( ! cart.length ) {
			go( 'build' );
			return;
		}
		renderCheckout();
		// Keep focus on the same line's control after the redraw.
		const key = JSON.stringify( item );
		const lineIndex = [ ...new Set( cart.map( ( i ) => JSON.stringify( i ) ) ) ].indexOf( key );
		const line = panels.checkout.querySelectorAll( '[data-cart-lines] > li' )[ lineIndex ];
		( line?.querySelector( `[data-qty="${ by > 0 ? 1 : -1 }"]` ) || panels.checkout.querySelector( 'h3' ) )?.focus();
	}

	async function placeOrder() {
		clearErrors();
		if ( ! cart.length ) {
			go( 'build' );
			return;
		}
		const when = arrivalDate( form );
		const data = {
			name: fieldValue( form, 'name' ),
			arrival: when ? pad( when.getHours() ) + ':' + pad( when.getMinutes() ) : '',
			pickupAt: when ? when.toISOString() : '',
			items: cart,
			required,
			device: deviceId(),
			request: requestId(),
			asap: isAsap( form ),
		};

		const missing = {};
		if ( required.name && ! data.name ) {
			missing.name = MESSAGES.name;
		}
		const minLead = Number( form.dataset.minLead ) || 0;
		if ( ! when ) {
			missing.arrival = MESSAGES.arrival;
		} else if ( arrivalMode( form ) === 'exact' && minLead && when.getTime() < Date.now() + ( minLead - 1 ) * 60000 ) {
			missing.arrival = MESSAGES.tooSoon.replace( '%d', minLead );
		}
		if ( Object.keys( missing ).length ) {
			showFieldErrors( missing );
			return;
		}

		placeButton.disabled = true;
		form.setAttribute( 'aria-busy', 'true' );
		// Don't leave the button dead on a request that hangs. Trying again is
		// safe: the request ID above stops it becoming a second order.
		const abort = new AbortController();
		const giveUp = setTimeout( () => abort.abort(), 20000 );

		try {
			const response = await fetch( form.dataset.endpoint, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
				credentials: 'same-origin',
				body: JSON.stringify( data ),
				signal: abort.signal,
			} );
			const body = await response.json().catch( () => ( {} ) );

			if ( response.status === 409 ) {
				showPaused( body.message );
				return;
			}
			// A 200 with no order code isn't our answer (a firewall or challenge
			// page, say): the order wasn't placed, so keep the basket.
			if ( ! response.ok || ! body.code ) {
				if ( body.data && body.data.fields ) {
					showFieldErrors( body.data.fields );
				}
				showStatus( body.message || 'Something went wrong. Please try again.' );
				if ( response.status === 400 ) {
					checkOpen(); // Something may have just sold out: mark it in the basket and on the menu.
				}
				return;
			}

			forgetRequest();
			const asap = isAsap( form );
			showTicket( data.name, body.code, asap ? form.dataset.asapLabel : when && timeFormat.format( when ) );
			rememberName( data.name );
			success
				.querySelector( '[data-success-lines]' )
				.replaceChildren( ...sameLines( cart ).map( ( { item, n } ) => successLine( item, n ) ) );

			rememberOrder( body.code, cart, body.token );
			cart = [];
			saveCart();
			renderHistory();
			form.hidden = true;
			success.hidden = false;
			track( body.code, body.token, { asap } );
			success.focus( { preventScroll: true } );
			// The form above it just disappeared, so jump rather than glide:
			// a smooth scroll can stop short and leave the ticket half off screen.
			root.scrollIntoView( { block: 'start' } );
		} catch ( e ) {
			showStatus( 'Could not reach the café. Check your connection and try again.' );
		} finally {
			clearTimeout( giveUp );
			placeButton.disabled = false;
			form.removeAttribute( 'aria-busy' );
		}
	}

	form.addEventListener( 'click', ( e ) => {
		// A radio that's already checked fires click but not change.
		if ( e.target.name === 'featured' && e.target.checked && e.target.value === lastFeatured ) {
			clearFeatured( e.target );
			return;
		}
		const step = e.target.closest( '[data-amount-step]' );
		if ( step ) {
			stepAmount( Number( step.dataset.amountStep ) );
			return;
		}
		const action = e.target.closest( '[data-action]' )?.dataset.action;
		if ( action === 'add' ) {
			addToCart();
		} else if ( action === 'clear' ) {
			clearDrink();
		} else if ( action === 'undo-clear' ) {
			undoClear();
		} else if ( action === 'view-cart' ) {
			if ( editIndex !== null ) {
				editIndex = null;
				resetDrink();
			}
			go( 'checkout' );
		} else if ( action === 'history' ) {
			const opening = historyPanel.hidden;
			if ( opening ) {
				renderHistory(); // Pick up orders placed in another tab.
			}
			setHistoryOpen( opening );
		} else if ( action === 'history-close' ) {
			setHistoryOpen( false );
			historyToggle?.focus();
		} else if ( action === 'history-clear' ) {
			writeHistory( [] );
			renderHistory();
		} else if ( action === 'customize' ) {
			unfold( e.target.closest( '[data-customize]' ).dataset.customize );
		} else if ( action === 'add-another' ) {
			editIndex = null;
			resetDrink();
			go( 'build' );
		}
		const again = e.target.closest( '[data-reorder]' );
		if ( again ) {
			reorderAll( Number( again.dataset.reorder ), again );
		}
		const againOne = e.target.closest( '[data-reorder-item]' );
		if ( againOne ) {
			reorderItem( againOne.dataset.reorderItem, againOne );
		}
		const qty = e.target.closest( '[data-qty]' );
		if ( qty ) {
			changeQty( Number( qty.dataset.qtyAt ), Number( qty.dataset.qty ) );
			return;
		}
		const edit = e.target.closest( '[data-edit]' );
		if ( edit ) {
			editIndex = Number( edit.dataset.edit );
			editGroup = ( edit.dataset.editGroup || '' ).split( ',' ).filter( Boolean ).map( Number );
			fillDrink( cart[ editIndex ] || {} );
			folded = foldsFor( featuredPicked() );
			go( 'build' );
		}
	} );

	form.addEventListener( 'change', ( e ) => {
		if ( e.target.name === 'arrival_choice' && e.target.checked ) {
			const minutes = Number( e.target.value );
			setArrival( minutes ? 'relative' : 'asap', minutes );
			nudge.querySelector( '[data-stepper-live]' ).textContent = '';
		}
		hideUndo(); // A new drink is under way; the cleared one is history.
		if ( e.target.name === 'featured' && e.target.checked ) {
			applyFeatured( e.target );
			renderBuild();
			guideToMissing();
			return;
		}
		return form.dataset.step === 'build' ? renderBuild() : renderCheckout();
	} );
	form.addEventListener( 'input', ( e ) => {
		if ( e.target.name === 'arrival_custom' ) {
			renderCheckout();
		}
		// Clear a field's error as soon as it's fixed.
		const wrap = e.target.closest( '[data-field]' );
		const error = wrap?.querySelector( '.barista-order__error' );
		if ( error && ! error.hidden && fieldValue( form, e.target.name ) ) {
			error.hidden = true;
			wrap.removeAttribute( 'data-invalid' );
			e.target.removeAttribute( 'aria-invalid' );
		}
	} );

	form.addEventListener( 'submit', ( e ) => {
		e.preventDefault();
		if ( form.dataset.step === 'checkout' ) {
			placeOrder();
		} else {
			addToCart();
		}
	} );

	success.querySelector( '.barista-order__again' ).addEventListener( 'click', () => {
		stopTracking();
		form.reset();
		fillName(); // reset() emptied the name box; put the remembered name back.
		resetArrival();
		folded = new Set();
		success.hidden = true;
		form.hidden = false;
		go( 'build' );
		checkOpen(); // Show the paused notice now if ordering stopped meanwhile.
	} );

	// Keep "Now" / "In 5 min" clock times current.
	setInterval( () => form.dataset.step === 'checkout' && ! form.hidden && renderCheckout(), 30000 );

	renderHistory();
	checkOpen();

	// Keep the status live while the page is open, so opening up (or taking a
	// break) shows on customers' screens within seconds. Phones pause timers
	// in the background and don't always say when a page is back (iOS tab or
	// app switches, the back button), so also re-check on every sign of
	// return and on the first tap after a quiet spell.
	let lastCheck = Date.now();
	const recheck = ( minGap = 2000 ) => {
		if ( document.hidden || Date.now() - lastCheck < minGap ) {
			return;
		}
		lastCheck = Date.now();
		checkOpen();
	};
	setInterval( () => recheck( 10000 ), 15000 );
	document.addEventListener( 'visibilitychange', () => recheck() );
	window.addEventListener( 'pageshow', () => recheck( 0 ) );
	window.addEventListener( 'focus', () => recheck() );
	window.addEventListener( 'online', () => recheck( 0 ) );
	// Capture phase on the document: a paused (inert) form gets no events itself.
	document.addEventListener( 'pointerdown', () => recheck( 10000 ), true );

	// An order placed earlier (refresh, or the tab was closed and reopened):
	// show it again and fetch its details and live status straight away.
	const tracked = readTracked();
	if ( tracked ) {
		form.hidden = true;
		success.hidden = false;
		showTicket( '', tracked.code, '' );
		track( tracked.code, tracked.token, { firstPollMs: 0 } );
		return;
	}

	// A basket kept from earlier in this session opens straight to checkout.
	if ( cart.length ) {
		form.dataset.step = 'checkout';
		panels.build.hidden = true;
		panels.checkout.hidden = false;
		renderCheckout();
	}
	renderBuild();
}

function boot() {
	document.querySelectorAll( '.barista-order' ).forEach( init );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', boot );
} else {
	boot();
}
