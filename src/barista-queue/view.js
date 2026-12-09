/**
 * Barista Queue: live orders, status changes, chime, keep-awake, pause switch.
 * Plain JS, no dependencies.
 */

const POLL_MS = 5000;
const REQUEST_TIMEOUT_MS = 15000;
const timeFormat = new Intl.DateTimeFormat( undefined, { hour: 'numeric', minute: '2-digit' } );

function el( tag, className, text ) {
	const node = document.createElement( tag );
	if ( className ) {
		node.className = className;
	}
	if ( text !== undefined && text !== null ) {
		node.textContent = text;
	}
	return node;
}

function init( root ) {
	if ( root.dataset.ready ) {
		return;
	}
	root.dataset.ready = '1';

	const labels = JSON.parse( root.dataset.labels || '{}' );
	// Order numbers can be turned off in Barista → Settings.
	const showCode = root.dataset.showCode !== '0';
	const api = root.dataset.endpoint;
	const headers = { Accept: 'application/json' };
	if ( root.dataset.nonce ) {
		headers[ 'X-WP-Nonce' ] = root.dataset.nonce;
	}
	if ( root.dataset.token ) {
		headers[ 'X-Barista-Token' ] = root.dataset.token;
	}

	const alertBox = root.querySelector( '.barista-queue__alert' );
	const toast = root.querySelector( '.barista-queue__toast' );
	const stateControl = root.querySelector( '[data-state-control]' );
	const soundBtn = root.querySelector( '[data-sound]' );
	const awakeBtn = root.querySelector( '[data-awake]' );
	const baseTitle = document.title;

	let orders = [];
	let known = null; // Set of order ids seen so far; null until the first load.
	let skew = 0; // Server clock minus device clock, in ms.
	let pollTimer = null;
	let pending = 0; // In-flight status changes; skip polls that would undo them.

	// Alert mode (Barista → Settings): new orders stay highlighted and the
	// sound repeats until a barista acknowledges them. 0 = off.
	const repeatMs = Math.max( 0, Number( root.dataset.alertEvery ) || 0 ) * 1000;
	const needsAck = ( o ) => repeatMs > 0 && o.status === 'new' && ! o.acknowledged;
	let repeatTimer = null;

	// Select mode: tick orders, then archive or delete them together.
	const selectBtn = root.querySelector( '[data-select-mode]' );
	const selectBar = root.querySelector( '[data-select-bar]' );
	let selecting = false;
	const selected = new Set();
	let changes = 0; // Bumped on every local change, so a poll that started earlier is discarded.

	// ── Server ───────────────────────────────────────────────

	async function send( path, body ) {
		// Give up on a request that hangs (Wi-Fi roaming, a sleepy router):
		// without this the queue would sit frozen with no warning.
		const abort = new AbortController();
		const timer = setTimeout( () => abort.abort(), REQUEST_TIMEOUT_MS );
		try {
			const res = await fetch( api + path, {
				method: body ? 'POST' : 'GET',
				headers: body ? { ...headers, 'Content-Type': 'application/json' } : headers,
				body: body ? JSON.stringify( body ) : undefined,
				credentials: 'same-origin',
				cache: 'no-store',
				signal: abort.signal,
			} );
			return { res, data: await res.json().catch( () => ( {} ) ) };
		} catch ( e ) {
			if ( e.name === 'AbortError' ) {
				throw new Error( 'That took too long. Check the connection and try again.' );
			}
			throw e;
		} finally {
			clearTimeout( timer );
		}
	}

	async function request( path, body ) {
		let { res, data } = await send( path, body );
		if ( res.status === 403 && data.code === 'rest_cookie_invalid_nonce' && headers[ 'X-WP-Nonce' ] && headers[ 'X-Barista-Token' ] ) {
			// An administrator's sign-in ran out while the queue was open. The
			// page password's token still works, so carry on with that alone.
			delete headers[ 'X-WP-Nonce' ];
			( { res, data } = await send( path, body ) );
		}
		if ( ! res.ok ) {
			const expired = res.status === 403 && data.code === 'rest_cookie_invalid_nonce';
			const err = new Error( expired ? 'Your sign-in has expired. Reload this page.' : data.message || 'Request failed' );
			err.status = res.status;
			err.reload = expired || res.status === 401;
			throw err;
		}
		return data;
	}

	function showAlert( message ) {
		alertBox.textContent = message || '';
		alertBox.hidden = ! message;
	}

	async function poll() {
		clearTimeout( pollTimer );
		if ( ! pending && ! drag ) {
			try {
				const startedAt = changes;
				const data = await request( 'queue' );
				if ( pending || drag || changes !== startedAt ) {
					// A tap happened while this poll was in flight; its data is stale.
					throw Object.assign( new Error( 'stale' ), { stale: true } );
				}
				skew = new Date( data.now ).getTime() - Date.now();
				setState( data.state || ( data.accepting ? 'open' : 'break' ) );
				const fresh = data.orders.filter( ( o ) => o.status === 'new' && known && ! known.has( o.id ) );
				known = new Set( data.orders.map( ( o ) => o.id ) );
				orders = data.orders;
				render();
				showAlert( '' );
				if ( fresh.length ) {
					chime();
					restartRepeat(); // The next repeat counts from this chime.
				}
			} catch ( e ) {
				if ( e.stale ) {
					pollTimer = setTimeout( poll, 1000 );
					return;
				}
				showAlert( e.reload ? e.message : 'Can’t reach the site. Retrying…' );
			}
		}
		if ( ! document.hidden ) {
			pollTimer = setTimeout( poll, POLL_MS );
		}
	}

	document.addEventListener( 'visibilitychange', () => {
		if ( ! document.hidden ) {
			poll();
			if ( awakeBtn.getAttribute( 'aria-pressed' ) === 'true' ) {
				lockScreen();
			}
		}
	} );

	// ── Filters & sorting (remembered on this device) ────────

	// Defaults come from Barista → Settings. A device's own choice is kept
	// until those defaults change, then the device starts from the new ones.
	const filterKey = 'barista-queue-filters';
	let defaults = { sort: 'pickup', drink: '' };
	try {
		defaults = { ...defaults, ...JSON.parse( root.dataset.defaults || '{}' ) };
	} catch ( e ) {}
	const defaultsSig = `${ defaults.sort }|${ defaults.drink }`;
	const filters = { q: '', drink: defaults.drink, sort: defaults.sort };
	try {
		const saved = JSON.parse( localStorage.getItem( filterKey ) || '{}' );
		if ( saved && saved.base === defaultsSig ) {
			filters.q = typeof saved.q === 'string' ? saved.q : '';
			filters.drink = typeof saved.drink === 'string' ? saved.drink : defaults.drink;
			filters.sort = saved.sort || defaults.sort;
		}
	} catch ( e ) {}
	const saveFilters = () => {
		try {
			localStorage.setItem( filterKey, JSON.stringify( { ...filters, base: defaultsSig } ) );
		} catch ( e ) {}
	};

	const searchInput = root.querySelector( '[data-filter-search]' );
	const sortSelect = root.querySelector( '[data-sort]' );
	const drinkBar = root.querySelector( '[data-drink-filter]' );
	const filterStatus = root.querySelector( '[data-filter-status]' );
	searchInput.value = filters.q;
	sortSelect.value = filters.sort;

	// Search stays folded to an icon so the drink chips can share its line.
	// It opens on tap and folds again when it's left empty.
	const filterRow = root.querySelector( '[data-filters]' );
	const searchToggle = root.querySelector( '[data-search-toggle]' );
	function openSearch( open, { focus = false } = {} ) {
		filterRow.classList.toggle( 'is-searching', open );
		searchToggle.setAttribute( 'aria-expanded', String( open ) );
		if ( open && focus ) {
			searchInput.focus();
		}
	}
	openSearch( !! filters.q );
	searchToggle.addEventListener( 'click', () => openSearch( true, { focus: true } ) );
	searchInput.addEventListener( 'blur', () => {
		// Wait a moment: a tap elsewhere in the row may be about to use it.
		setTimeout( () => {
			if ( ! searchInput.value.trim() && document.activeElement !== searchInput ) {
				searchInput.value = '';
				openSearch( false );
			}
		}, 150 );
	} );
	searchInput.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Escape' ) {
			e.preventDefault();
			searchInput.value = '';
			searchInput.dispatchEvent( new Event( 'input' ) );
			openSearch( false );
			searchToggle.focus();
		}
	} );

	const filtersOn = () => !! ( filters.q.trim() || filters.drink );

	function matches( order ) {
		const q = filters.q.trim().toLowerCase();
		if ( q && ! `${ order.name } ${ showCode ? order.code : '' }`.toLowerCase().includes( q ) ) {
			return false;
		}
		return ! filters.drink || order.items.some( ( i ) => i.drink === filters.drink );
	}

	const SORTS = {
		pickup: ( a, b ) => a.pickup.localeCompare( b.pickup ) || a.id - b.id,
		placed: ( a, b ) => a.createdAt.localeCompare( b.createdAt ) || a.id - b.id,
		name: ( a, b ) => ( a.name || '' ).localeCompare( b.name || '', undefined, { sensitivity: 'base' } ) || a.id - b.id,
	};

	searchInput.addEventListener( 'input', () => {
		filters.q = searchInput.value;
		saveFilters();
		render();
	} );
	sortSelect.addEventListener( 'change', () => {
		filters.sort = SORTS[ sortSelect.value ] ? sortSelect.value : 'pickup';
		saveFilters();
		render();
	} );
	root.addEventListener( 'click', ( e ) => {
		const chip = e.target.closest( '[data-drink]' );
		if ( chip ) {
			filters.drink = filters.drink === chip.dataset.drink ? '' : chip.dataset.drink;
			saveFilters();
			render();
			revealActiveChip();
		}
		if ( e.target.closest( '[data-clear-filters]' ) ) {
			filters.q = '';
			filters.drink = '';
			searchInput.value = '';
			saveFilters();
			render();
			openSearch( false );
			searchToggle.focus();
		}
	} );

	/** Scroll the sideways chip row so the selected chip is fully visible. */
	function revealActiveChip() {
		const active = drinkBar.querySelector( '[aria-pressed="true"]' );
		if ( ! active ) {
			return;
		}
		const pad = 16;
		const left = active.offsetLeft - drinkBar.offsetLeft;
		const right = left + active.offsetWidth;
		if ( left - pad < drinkBar.scrollLeft ) {
			drinkBar.scrollLeft = Math.max( 0, left - pad );
		} else if ( right + pad > drinkBar.scrollLeft + drinkBar.clientWidth ) {
			drinkBar.scrollLeft = right + pad - drinkBar.clientWidth;
		}
	}

	let chipOrder = []; // Drinks in the order their chips first appeared.

	/** Chips for each drink still to make, with how many are waiting. */
	function renderDrinkChips() {
		const counts = new Map();
		orders
			.filter( ( o ) => o.status === 'new' || o.status === 'in_progress' )
			.forEach( ( o ) =>
				o.items
					.filter( ( i ) => drinkStatus( i, o ) !== 'complete' ) // Only drinks still to make.
					.forEach( ( i ) => counts.set( i.drink, ( counts.get( i.drink ) || 0 ) + 1 ) )
			);
		if ( filters.drink && ! counts.has( filters.drink ) ) {
			counts.set( filters.drink, 0 ); // Keep the active chip visible so it can be turned off.
		}
		const total = [ ...counts.values() ].reduce( ( a, b ) => a + b, 0 );
		const chip = ( value, text, count ) => {
			const b = el( 'button', 'barista-queue__chip' );
			b.type = 'button';
			b.dataset.drink = value;
			b.setAttribute( 'aria-pressed', String( filters.drink === value ) );
			b.append( el( 'span', '', text ), el( 'span', 'barista-queue__chip-count', String( count ) ) );
			return b;
		};
		// Chips keep their place while the queue is busy, so they don't slide
		// under a finger as counts change: new drinks join at the end, and a
		// drink that's all made stays (at 0) until the queue empties.
		if ( ! total ) {
			chipOrder = [];
		}
		[ ...counts.entries() ]
			.sort( ( a, b ) => b[ 1 ] - a[ 1 ] || a[ 0 ].localeCompare( b[ 0 ] ) )
			.forEach( ( [ drink ] ) => ! chipOrder.includes( drink ) && chipOrder.push( drink ) );
		const chips = [ chip( '', labels.allDrinks, total ) ];
		chipOrder.forEach( ( drink ) => {
			const count = counts.get( drink ) || 0;
			const b = chip( drink, drink, count );
			b.classList.toggle( 'is-empty', ! count );
			chips.push( b );
		} );
		const focusedDrink = document.activeElement?.closest?.( '[data-drink]' )?.dataset.drink;
		const scrollLeft = drinkBar.scrollLeft;
		drinkBar.replaceChildren( ...chips );
		drinkBar.scrollLeft = scrollLeft; // Polling redraws shouldn't jump the row.
		drinkBar.hidden = chipOrder.length === 0;
		if ( focusedDrink !== undefined ) {
			drinkBar.querySelector( `[data-drink="${ CSS.escape( focusedDrink ) }"]` )?.focus( { preventScroll: true } );
		}
	}

	// ── Rendering ────────────────────────────────────────────

	// ASAP orders are due a few minutes after they're placed (Barista → Settings).
	const asapGraceMs = Math.max( 0, Number( root.dataset.asapGrace ) || 0 ) * 60000;
	const dueAt = ( order ) => new Date( order.pickup ).getTime() + ( order.asap ? asapGraceMs : 0 );

	function relative( ms ) {
		const mins = Math.round( ( ms - ( Date.now() + skew ) ) / 60000 );
		if ( mins === 0 ) {
			return { text: 'due now', late: false };
		}
		if ( mins > 0 ) {
			return { text: mins < 60 ? `in ${ mins } min` : `in ${ Math.floor( mins / 60 ) } h ${ mins % 60 } min`, late: false };
		}
		const late = -mins;
		return { text: late < 60 ? `${ late } min late` : `${ Math.floor( late / 60 ) } h ${ late % 60 } min late`, late: true };
	}

	function ago( iso ) {
		const mins = Math.max( 0, Math.round( ( Date.now() + skew - new Date( iso ).getTime() ) / 60000 ) );
		return mins < 1 ? 'just now' : mins < 60 ? `${ mins } min ago` : `${ Math.floor( mins / 60 ) } h ago`;
	}

	/**
	 * A featured drink's name, plus the base drink when the name gives no
	 * hint of it. Matches Barista_Menu::item_title().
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

	/** Same drink, made the same way. */
	const sameDrink = ( a, b ) =>
		a.drink === b.drink &&
		( a.featured || '' ) === ( b.featured || '' ) &&
		a.iced === b.iced &&
		a.milk === b.milk &&
		a.syrup === b.syrup &&
		( a.syrupMeasure || '' ) === ( b.syrupMeasure || '' ) &&
		( a.extras || [] ).join( '|' ) === ( b.extras || [] ).join( '|' ) &&
		a.note === b.note;

	/** A drink's own status (orders from before drinks had one use the order's). */
	const drinkStatus = ( item, order ) => item.status || ( order.status === 'cancelled' ? 'new' : order.status );

	/** Matches Barista_Orders::rollup(): done when every drink is, started when any one is. */
	function rollup( order ) {
		const all = order.items.map( ( i ) => drinkStatus( i, order ) );
		if ( all.length && all.every( ( s ) => s === 'complete' ) ) {
			return 'complete';
		}
		return all.some( ( s ) => s !== 'new' ) ? 'in_progress' : 'new';
	}

	/** Identical drinks in one order (with the same status) show once with a count ("2×"). */
	function groupItems( order, items = order.items ) {
		const groups = [];
		items.forEach( ( item ) => {
			const status = drinkStatus( item, order );
			const same = groups.find( ( g ) => g.status === status && sameDrink( g, item ) );
			if ( same ) {
				same.qty++;
				same.ids.push( item.id );
				same.positions.push( order.items.indexOf( item ) );
			} else {
				groups.push( { ...item, status, qty: 1, ids: [ item.id ], positions: [ order.items.indexOf( item ) ] } );
			}
		} );
		return groups;
	}

	/**
	 * The drinks still to make, one ticket per drink (identical drinks in one
	 * order share a ticket). Each goes in its own column.
	 */
	const tickets = ( order ) =>
		groupItems( order )
			.filter( ( g ) => g.status !== 'complete' )
			.map( ( g ) => ( { order, drink: g, status: g.status, key: `${ order.id }:${ g.ids.join( '-' ) }` } ) );

	const rendered = new Set(); // Cards already on screen, so only new ones animate in.
	// Completed orders fold down to their header; these are the ones a barista
	// has opened (to check the drinks or reopen). Kept across polls.
	const expanded = new Set();
	let suppressClick = false; // The click a drag ends with isn't a tap.
	let lastMove = { at: -Infinity, x: 0, y: 0 }; // Where and when a drink was last moved by a tap.
	const CHEVRON =
		'<svg class="barista-queue__chevron" viewBox="0 0 16 16" width="12" height="12" aria-hidden="true" focusable="false"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>';

	/** One drink: its name as the hero, then milk/syrup/extras and any note. */
	function drinkRow( item ) {
		const row = el( 'li', 'barista-queue__drink' );
		if ( filters.drink && item.drink !== filters.drink ) {
			row.classList.add( 'is-dimmed' );
		}
		const line = el( 'div', 'barista-queue__drink-line' );
		if ( item.qty > 1 ) {
			line.append( el( 'span', 'barista-queue__qty', `${ item.qty }×` ) );
		}
		// Featured drinks go by their own name; the base drink (what the
		// chips filter by) leads the line underneath.
		const base = item.featured && item.drink && item.featured !== item.drink ? item.drink : '';
		line.append( el( 'strong', 'barista-queue__drink-name', base ? item.featured : drinkTitle( item ) ) );
		if ( item.iced === 'yes' || item.iced === 'no' ) {
			line.append( el( 'span', 'barista-queue__temp barista-queue__temp--' + ( item.iced === 'yes' ? 'iced' : 'hot' ), item.iced === 'yes' ? labels.iced : labels.hot ) );
		}
		row.append( line );
		// "3 pumps Vanilla Syrup": the amount as it was ordered (none for older drinks).
		const syrup = item.syrup ? [ item.syrupMeasure, item.syrup ].filter( Boolean ).join( ' ' ) : '';
		// "No Whipped Cream": an extra its featured recipe comes with, taken off.
		const without = ( Array.isArray( item.without ) ? item.without : [] ).map( ( x ) => ( labels.without || 'No %s' ).replace( '%s', x ) );
		const mods = [ item.milk, syrup, ...without, ...( Array.isArray( item.extras ) ? item.extras : [] ).map( ( x ) => `+ ${ x }` ) ]
			.filter( Boolean )
			.join( ' · ' );
		if ( base || mods ) {
			const modsRow = el( 'div', 'barista-queue__mods' );
			if ( base ) {
				modsRow.append( el( 'span', 'barista-queue__base', base ) );
				if ( mods ) {
					modsRow.append( ' · ' );
				}
			}
			modsRow.append( mods );
			row.append( modsRow );
		}
		if ( item.note ) {
			const note = el( 'div', 'barista-queue__note', item.note );
			note.dataset.label = labels.note;
			row.append( note );
		}
		return row;
	}

	/** Who to call out on the left, when it's due on the right. */
	/** How toasts and screen readers refer to an order: name, else its number, else its first drink. */
	function who( order ) {
		return order.name || ( showCode && order.code ) || ( order.items?.[ 0 ] ? drinkTitle( order.items[ 0 ] ) : '—' );
	}

	/** Card meta line: the order number (when shown) and the rest, joined with " · ". */
	const metaLine = ( order, ...rest ) => [ showCode && order.code, ...rest ].filter( Boolean ).join( ' · ' );

	function cardHead( order, metaText, dueText ) {
		const head = el( 'div', 'barista-queue__card-head' );
		const who = el( 'div', 'barista-queue__who' );
		const meta = el( 'span', 'barista-queue__meta', metaText );
		who.append( el( 'strong', 'barista-queue__name', order.name || '—' ), meta );
		const time = el( 'div', 'barista-queue__time' );
		time.append( el( 'strong', '', order.asap ? labels.asap : timeFormat.format( new Date( order.pickup ) ) ) );
		const due = el( 'span', 'barista-queue__due', dueText );
		time.append( due );
		head.append( who, time );
		return { head, meta, due };
	}

	/**
	 * A dot per drink in the order: hollow not started, half in progress,
	 * filled ready. The drinks on this card are ringed.
	 */
	function pips( order, mine = [] ) {
		const wrap = el( 'span', 'barista-queue__pips' );
		const ready = order.items.filter( ( i ) => drinkStatus( i, order ) === 'complete' ).length;
		wrap.setAttribute( 'role', 'img' );
		wrap.setAttribute( 'aria-label', `${ ready } of ${ order.items.length } drinks ready` );
		order.items.forEach( ( item ) => {
			const pip = el( 'span', 'barista-queue__pip' );
			pip.dataset.state = drinkStatus( item, order );
			pip.classList.toggle( 'is-mine', mine.includes( item.id ) );
			wrap.append( pip );
		} );
		return wrap;
	}

	/** Shared by both kinds of card: entering animation, alert strip, select tick. */
	function decorate( li, order, key, head ) {
		if ( ! rendered.has( key ) ) {
			li.classList.add( 'is-entering' );
			rendered.add( key );
		}
		li.dataset.id = order.id;
		li.dataset.key = key;
		if ( selecting ) {
			const picked = selected.has( order.id );
			li.classList.add( 'is-selectable' );
			li.classList.toggle( 'is-selected', picked );
			const pick = el( 'input', 'barista-queue__pick' );
			pick.type = 'checkbox';
			pick.checked = picked;
			pick.dataset.pick = '';
			pick.setAttribute( 'aria-label', showCode && order.name ? `Select ${ order.name } (${ order.code })` : `Select ${ who( order ) }` );
			head.prepend( pick );
		}
	}

	/** A drink to make (Not started or In progress). */
	function drinkCard( ticket ) {
		const { order, drink, status, key } = ticket;
		const li = el( 'li', 'barista-queue__card' );
		li.dataset.status = status;
		li.dataset.items = drink.ids.join( ',' );

		const when = relative( dueAt( order ) );
		if ( when.late ) {
			li.classList.add( 'is-late' );
		}
		const total = order.items.length;
		let meta = metaLine( order, `placed ${ ago( order.createdAt ) }` );
		if ( total > 1 ) {
			const first = drink.positions[ 0 ] + 1;
			const last = drink.positions[ drink.positions.length - 1 ] + 1;
			meta = metaLine( order, `${ first === last ? `drink ${ first }` : `drinks ${ first }–${ last }` } of ${ total }` );
		}
		const { head, meta: metaEl } = cardHead( order, meta, when.text );
		if ( total > 1 ) {
			metaEl.append( pips( order, drink.ids ) );
		}
		decorate( li, order, key, head );

		// Alert mode: an unseen new order carries a "New order · Got it" strip on each of its drinks.
		if ( needsAck( order ) ) {
			li.classList.add( 'needs-ack' );
			const strip = el( 'button', 'barista-queue__ack' );
			strip.type = 'button';
			strip.dataset.ack = '';
			strip.append( el( 'span', 'barista-queue__ack-label', labels.newOrder ), el( 'span', 'barista-queue__ack-action', labels.gotIt ) );
			strip.setAttribute( 'aria-label', `${ labels.gotIt }: ${ labels.newOrder } ${ who( order ) }` );
			li.append( strip );
		}

		const drinks = el( 'ol', 'barista-queue__drinks' );
		drinks.append( drinkRow( drink ) );

		const actions = el( 'div', 'barista-queue__actions' );
		const next = { new: [ 'in_progress', labels.start ], in_progress: [ 'complete', labels.finish ] }[ status ];
		const btn = el( 'button', 'barista-queue__go', next[ 1 ] );
		btn.type = 'button';
		btn.dataset.set = next[ 0 ];
		actions.append( btn );
		// Cancelling is for the whole order, offered while nothing in it is started.
		if ( order.status === 'new' ) {
			const cancel = el( 'button', 'barista-queue__cancel', labels.cancel );
			cancel.type = 'button';
			cancel.dataset.cancel = { 1: 'Tap again to cancel', 2: 'Tap again to cancel both drinks' }[ total ] || `Tap again to cancel all ${ total } drinks`;
			actions.append( cancel );
		}
		li.append( head, drinks, actions );
		return li;
	}

	/**
	 * The pickup shelf (Complete column): one card per order, filling up as
	 * its drinks are finished. "1 of 3 ready" until every drink is done, then
	 * it reads Complete and folds to its header.
	 */
	function shelfCard( order ) {
		const li = el( 'li', 'barista-queue__card' );
		li.dataset.status = 'complete';
		const done = order.status === 'complete';
		const items = order.items;
		const readyIds = items.filter( ( i ) => drinkStatus( i, order ) === 'complete' ).map( ( i ) => i.id );
		li.dataset.items = readyIds.join( ',' );
		li.classList.toggle( 'is-partial', ! done );

		const total = items.length;
		const meta = metaLine( order, `${ total } ${ total === 1 ? 'drink' : 'drinks' }`, `placed ${ ago( order.createdAt ) }` );
		const { head, due } = cardHead( order, meta, done ? labels.complete : `${ readyIds.length } of ${ total } ready` );
		decorate( li, order, `shelf:${ order.id }`, head );

		const folded = done && ! expanded.has( order.id );
		if ( done ) {
			li.classList.toggle( 'is-collapsed', folded );
			head.dataset.toggle = '';
			head.setAttribute( 'role', 'button' );
			head.tabIndex = 0;
			head.setAttribute( 'aria-expanded', String( ! folded ) );
			due.insertAdjacentHTML( 'beforeend', CHEVRON );
		}
		li.append( head );
		if ( folded ) {
			return li;
		}

		// Every drink in the order, with the ones still being made marked.
		const drinks = el( 'ol', 'barista-queue__drinks' );
		groupItems( order ).forEach( ( g ) => {
			const row = drinkRow( g );
			if ( g.status !== 'complete' ) {
				row.classList.add( 'is-waiting' );
				row.querySelector( '.barista-queue__drink-line' ).append( el( 'span', 'barista-queue__waiting', labels[ g.status ] ) );
			}
			drinks.append( row );
		} );
		const actions = el( 'div', 'barista-queue__actions' );
		const reopen = el( 'button', 'barista-queue__go is-quiet', labels.reopen );
		reopen.type = 'button';
		reopen.dataset.reopen = '';
		actions.append( reopen );
		li.append( drinks, actions );
		return li;
	}

	/** Ticket matches the search and the drink filter. */
	const ticketMatches = ( t ) => matches( t.order ) && ( ! filters.drink || t.drink.drink === filters.drink );
	const drinkCount = ( list ) => list.reduce( ( n, t ) => n + t.drink.qty, 0 );

	// Phones show one status at a time. There, Not started and In progress
	// share one "To make" list (started drinks first, each with its Complete
	// button), so starting a drink doesn't send it to another tab.
	const phone = window.matchMedia( '(max-width: 39.99rem)' );
	function syncPhoneTabs() {
		const merged = phone.matches;
		root.classList.toggle( 'is-merged', merged );
		const newTab = root.querySelector( '[data-tab-button="new"] [data-tab-label]' );
		if ( newTab ) {
			newTab.textContent = merged ? labels.toMake || 'To make' : labels.new;
		}
		if ( merged && root.dataset.tab === 'in_progress' ) {
			root.dataset.tab = 'new';
			root.querySelectorAll( '[data-tab-button]' ).forEach( ( t ) => t.setAttribute( 'aria-selected', String( t.dataset.tabButton === 'new' ) ) );
		}
	}
	syncPhoneTabs();
	phone.addEventListener?.( 'change', () => {
		syncPhoneTabs();
		render();
	} );

	function render() {
		// Not started / In progress: drinks. Complete: orders with any drink ready.
		const all = { new: [], in_progress: [], complete: [] };
		orders.forEach( ( o ) => {
			if ( o.status === 'cancelled' ) {
				return;
			}
			tickets( o ).forEach( ( t ) => all[ t.status ]?.push( t ) );
			if ( o.items.some( ( i ) => drinkStatus( i, o ) === 'complete' ) ) {
				all.complete.push( o );
			}
		} );

		const sort = SORTS[ filters.sort ] || SORTS.pickup;
		const groups = {
			new: all.new.filter( ticketMatches ),
			in_progress: all.in_progress.filter( ticketMatches ),
			// Most recently finished first.
			complete: all.complete.filter( matches ).sort( ( a, b ) => b.updatedAt.localeCompare( a.updatedAt ) ),
		};
		// Drinks from one order stay together, in the order they were ordered.
		[ groups.new, groups.in_progress ].forEach( ( list ) => list.sort( ( a, b ) => sort( a.order, b.order ) || a.drink.positions[ 0 ] - b.drink.positions[ 0 ] ) );
		const shown = drinkCount( groups.new ) + drinkCount( groups.in_progress );
		const total = drinkCount( all.new ) + drinkCount( all.in_progress );

		const focused = document.activeElement?.closest?.( '.barista-queue__card' )?.dataset.key;

		if ( phone.matches ) {
			groups.new = [ ...groups.in_progress, ...groups.new ];
			groups.in_progress = [];
			all.new = [ ...all.in_progress, ...all.new ];
		}

		Object.keys( groups ).forEach( ( status ) => {
			const isShelf = status === 'complete';
			root.querySelector( `[data-list="${ status }"]` ).replaceChildren( ...groups[ status ].map( isShelf ? shelfCard : drinkCard ) );
			const empty = root.querySelector( `[data-empty="${ status }"]` );
			empty.hidden = groups[ status ].length > 0;
			empty.textContent = filtersOn() && all[ status ].length ? labels.noMatches : labels.empty;
			// Drinks to make in the working columns, orders on the shelf.
			const n = isShelf ? groups[ status ].length : drinkCount( groups[ status ] );
			root.querySelectorAll( `[data-count="${ status }"]` ).forEach( ( c ) => ( c.textContent = n ) );
		} );

		renderDrinkChips();
		renderSelectBar();
		filterStatus.hidden = ! filtersOn();
		filterStatus.querySelector( '[data-filter-summary]' ).textContent = `Showing ${ shown } of ${ total } drinks to make`;

		if ( focused ) {
			root.querySelector( `.barista-queue__card[data-key="${ CSS.escape( focused ) }"] :is([data-toggle], button)` )?.focus( { preventScroll: true } );
		}
		const waiting = orders.filter( ( o ) => o.status === 'new' ).length;
		document.title = waiting ? `(${ waiting }) ${ baseTitle }` : baseTitle;
		// On phones the columns are tabs, so the Not started tab pulses too.
		const unseen = orders.some( needsAck );
		root.querySelector( '[data-tab-button="new"]' )?.classList.toggle( 'needs-ack', unseen );
		if ( ! unseen ) {
			clearInterval( repeatTimer );
			repeatTimer = null;
		} else if ( ! repeatTimer ) {
			restartRepeat();
		}
	}

	// ── Status changes with undo ─────────────────────────────

	let undo = null;
	let toastTimer = null;

	/** Whole-order change (cancelling). Undo puts every drink back as it was. */
	async function setStatus( id, status, { offerUndo = true } = {} ) {
		const order = orders.find( ( o ) => o.id === id );
		if ( ! order ) {
			return;
		}
		const previous = order.status;
		const before = new Map( order.items.map( ( i ) => [ i.id, drinkStatus( i, order ) ] ) );
		changes++;
		order.status = status;
		expanded.delete( id ); // Completing folds the card; reopening starts fresh.
		if ( status !== 'new' ) {
			order.acknowledged = true; // Starting or cancelling means it's been seen.
		}
		order.updatedAt = new Date( Date.now() + skew ).toISOString();
		render();
		pending++;
		try {
			const saved = await request( `queue/${ id }`, { status } );
			changes++;
			// Look the order up again: a poll may have replaced the list meanwhile.
			Object.assign( orders.find( ( o ) => o.id === id ) || order, saved ); // Cancelled orders stay (hidden) so Undo works.
			render();
			if ( offerUndo ) {
				showToast( `${ who( order ) } → ${ labels[ status ] || status }`, () => restoreDrinks( id, before ) );
			}
		} catch ( e ) {
			changes++;
			( orders.find( ( o ) => o.id === id ) || order ).status = previous;
			render();
			showAlert( e.message );
		} finally {
			pending--;
		}
	}

	/**
	 * Move some drinks in an order on (Start, Complete, Reopen, or a drag).
	 * The order's own status follows: started once any drink is, complete
	 * once all are.
	 */
	async function setDrinks( id, ids, status, { offerUndo = true } = {} ) {
		const order = orders.find( ( o ) => o.id === id );
		if ( ! order || ! ids.length ) {
			return;
		}
		const before = new Map( order.items.map( ( i ) => [ i.id, drinkStatus( i, order ) ] ) );
		// What this screen showed when it was tapped. Another device may have
		// moved things on in the last few seconds; the server then leaves those
		// drinks (or a cancelled order) alone rather than undo that work.
		const seen = order.status;
		const was = [ ...new Set( ids.map( ( i ) => before.get( i ) ) ) ];
		const body = { items: ids, status, seen };
		if ( was.length === 1 && was[ 0 ] ) {
			body.from = was[ 0 ];
		}
		const apply = ( o, map ) => {
			o.items.forEach( ( i ) => map.has( i.id ) && ( i.status = map.get( i.id ) ) );
			o.status = rollup( o );
		};
		const changed = order.items.filter( ( i ) => ids.includes( i.id ) );
		changes++;
		apply( order, new Map( ids.map( ( i ) => [ i, status ] ) ) );
		if ( status !== 'new' ) {
			order.acknowledged = true; // Starting means it's been seen.
		}
		if ( order.status !== 'complete' ) {
			expanded.delete( id ); // Finishing folds the order; reopening starts fresh.
		}
		order.updatedAt = new Date( Date.now() + skew ).toISOString();
		render();
		pending++;
		try {
			const saved = await request( `queue/${ id }/drinks`, body );
			changes++;
			// Look the order up again: a poll may have replaced the list meanwhile.
			Object.assign( orders.find( ( o ) => o.id === id ) || order, saved );
			render();
			const moved = ( saved.items || [] ).filter( ( i ) => ids.includes( i.id ) ).every( ( i ) => i.status === status );
			if ( ! moved ) {
				// The server kept what another device had already done; the card now shows it.
				showToast( 'Already changed on another device', null );
			} else if ( offerUndo ) {
				const what = changed.length === order.items.length ? 'order' : changed.length > 1 ? `${ changed.length }× ${ drinkTitle( changed[ 0 ] ) }` : drinkTitle( changed[ 0 ] );
				const text =
					saved.status === 'complete' && status === 'complete'
						? `${ who( order ) }’s order is ready`
						: `${ who( order ) } · ${ what } → ${ labels[ status ] || status }`;
				// Undo only the drinks this tap moved: another device may have
				// moved the order's other drinks on since.
				showToast( text, () => restoreDrinks( id, new Map( ids.filter( ( i ) => before.has( i ) ).map( ( i ) => [ i, before.get( i ) ] ) ) ) );
			}
		} catch ( e ) {
			changes++;
			const current = orders.find( ( o ) => o.id === id ) || order;
			apply( current, before );
			if ( seen === 'cancelled' ) {
				current.status = seen; // A failed undo leaves the order cancelled.
			}
			render();
			if ( e.status === 409 ) {
				// Cancelled or archived on another device: say so, then fetch the queue as it is now.
				showToast( e.message, null );
				setTimeout( poll, 0 );
			} else {
				showAlert( e.message );
			}
		} finally {
			pending--;
		}
	}

	/** Undo: put each drink back to the status it had (also brings back a cancelled order). */
	async function restoreDrinks( id, before ) {
		const byStatus = {};
		before.forEach( ( status, itemId ) => ( byStatus[ status ] = [ ...( byStatus[ status ] || [] ), itemId ] ) );
		for ( const [ status, ids ] of Object.entries( byStatus ) ) {
			await setDrinks( id, ids, status, { offerUndo: false } );
		}
	}

	const cardItems = ( cardEl ) => ( cardEl.dataset.items || '' ).split( ',' ).filter( Boolean ).map( Number );

	function showToast( text, undoFn ) {
		toast.querySelector( '[data-toast-text]' ).textContent = text;
		toast.querySelector( '[data-toast-undo]' ).hidden = ! undoFn;
		toast.hidden = false;
		undo = undoFn;
		clearTimeout( toastTimer );
		toastTimer = setTimeout( () => {
			toast.hidden = true;
			undo = null;
		}, 6000 );
	}

	toast.querySelector( '[data-toast-undo]' ).addEventListener( 'click', () => {
		toast.hidden = true;
		clearTimeout( toastTimer );
		const fn = undo;
		undo = null;
		fn?.();
	} );

	root.addEventListener( 'click', ( e ) => {
		const cardEl = e.target.closest( '.barista-queue__card' );
		const id = cardEl ? Number( cardEl.dataset.id ) : 0;

		// In select mode a tap anywhere on a card (re)ticks it, and nothing else.
		if ( selecting && id ) {
			if ( selected.has( id ) ) {
				selected.delete( id );
			} else {
				selected.add( id );
			}
			render();
			root.querySelector( `.barista-queue__card[data-id="${ id }"] [data-pick]` )?.focus( { preventScroll: true } );
			return;
		}

		const go = e.target.closest( '[data-set]' );
		const reopen = e.target.closest( '[data-reopen]' );
		if ( ( go || reopen ) && id ) {
			// A tap moves the card away and the next one slides into its place,
			// so the second tap of a double tap would land on a different drink.
			const again = e.timeStamp - lastMove.at < 600 && Math.hypot( e.clientX - lastMove.x, e.clientY - lastMove.y ) < 40;
			lastMove = { at: e.timeStamp, x: e.clientX, y: e.clientY };
			if ( again ) {
				return;
			}
			// Shelf (reopen): put the finished drinks back to In progress.
			setDrinks( id, cardItems( cardEl ), go ? go.dataset.set : 'in_progress' );
		}

		if ( e.target.closest( '[data-toggle]' ) && id && ! suppressClick ) {
			toggleCard( id );
		}

		// Alert mode: the strip, or a tap anywhere else on the card that isn't a button.
		if ( id && ! suppressClick && cardEl.classList.contains( 'needs-ack' ) && ( e.target.closest( '[data-ack]' ) || ! e.target.closest( 'button, a, input, select' ) ) ) {
			acknowledge( id );
		}

		// Cancelling takes two taps: the first arms the button.
		const cancel = e.target.closest( '[data-cancel]' );
		if ( cancel && id ) {
			if ( cancel.dataset.armed ) {
				setStatus( id, 'cancelled' );
			} else {
				cancel.dataset.armed = '1';
				cancel.textContent = cancel.dataset.cancel || 'Tap again to cancel';
				setTimeout( () => {
					if ( cancel.isConnected ) {
						delete cancel.dataset.armed;
						cancel.textContent = labels.cancel;
					}
				}, 4000 );
			}
		}

		const tab = e.target.closest( '[data-tab-button]' );
		if ( tab ) {
			root.dataset.tab = tab.dataset.tabButton;
			root.querySelectorAll( '[data-tab-button]' ).forEach( ( t ) => t.setAttribute( 'aria-selected', String( t === tab ) ) );
		}
	} );

	// ── Select mode: archive or delete several orders ────────

	function setSelecting( on ) {
		selecting = on;
		selected.clear();
		root.classList.toggle( 'is-selecting', on );
		selectBtn.setAttribute( 'aria-pressed', String( on ) );
		selectBtn.querySelector( 'span' ).textContent = on ? 'Done' : 'Select';
		disarmDelete();
		render();
	}

	function renderSelectBar() {
		// Drop orders that have left the queue (another device moved them on).
		const present = new Set( orders.map( ( o ) => o.id ) );
		selected.forEach( ( id ) => ! present.has( id ) && selected.delete( id ) );
		selectBar.hidden = ! selecting;
		if ( ! selecting ) {
			return;
		}
		const n = selected.size;
		selectBar.querySelector( '[data-select-count]' ).textContent = n ? `${ n } selected` : 'Tap orders to select';
		selectBar.querySelectorAll( '[data-bulk]' ).forEach( ( b ) => ( b.disabled = ! n ) );
		const del = selectBar.querySelector( '[data-bulk="delete"]' );
		if ( del && ! del.dataset.armed ) {
			del.textContent = 'Delete';
		}
	}

	function disarmDelete() {
		const del = selectBar.querySelector( '[data-bulk="delete"]' );
		if ( del ) {
			delete del.dataset.armed;
			del.textContent = 'Delete';
		}
	}

	/** Every card currently on screen (search, drink filter and, on phones, the open tab). */
	function visibleIds() {
		const ids = Array.from( root.querySelectorAll( '.barista-queue__card' ) )
			.filter( ( c ) => c.offsetParent !== null )
			.map( ( c ) => Number( c.dataset.id ) );
		return [ ...new Set( ids ) ]; // An order's drinks are separate cards.
	}

	const plural = ( n ) => ( n === 1 ? '1 order' : `${ n } orders` );

	async function bulk( action ) {
		const ids = [ ...selected ];
		if ( ! ids.length ) {
			return;
		}
		const removed = orders.filter( ( o ) => selected.has( o.id ) );
		changes++;
		orders = orders.filter( ( o ) => ! selected.has( o.id ) );
		setSelecting( false );
		pending++;
		try {
			const data = await request( 'queue/bulk', { action, ids } );
			changes++;
			if ( action === 'archive' ) {
				showToast( `Archived ${ plural( data.count ) }`, async () => {
					try {
						await request( 'queue/bulk', { action: 'unarchive', ids } );
					} catch ( err ) {
						showAlert( err.message );
					}
					poll();
				} );
			} else {
				showToast( `Deleted ${ plural( data.count ) }`, null );
			}
		} catch ( err ) {
			changes++;
			orders = [ ...orders, ...removed ];
			render();
			showAlert( err.message );
		} finally {
			pending--;
		}
	}

	selectBtn.addEventListener( 'click', () => setSelecting( ! selecting ) );

	selectBar.addEventListener( 'click', ( e ) => {
		if ( e.target.closest( '[data-select-done]' ) ) {
			setSelecting( false );
			selectBtn.focus();
			return;
		}
		if ( e.target.closest( '[data-select-all]' ) ) {
			const ids = visibleIds();
			const all = ids.length && ids.every( ( id ) => selected.has( id ) );
			ids.forEach( ( id ) => ( all ? selected.delete( id ) : selected.add( id ) ) );
			render();
			return;
		}
		const action = e.target.closest( '[data-bulk]' );
		if ( ! action || action.disabled ) {
			return;
		}
		if ( action.dataset.bulk === 'archive' ) {
			bulk( 'archive' );
			return;
		}
		// Deleting is permanent, so it takes two taps.
		if ( action.dataset.armed ) {
			bulk( 'delete' );
		} else {
			action.dataset.armed = '1';
			action.textContent = `Delete ${ plural( selected.size ) } for good?`;
			setTimeout( () => action.isConnected && action.dataset.armed && disarmDelete(), 4000 );
		}
	} );

	window.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Escape' && selecting ) {
			setSelecting( false );
		}
	} );

	function restartRepeat() {
		clearInterval( repeatTimer );
		repeatTimer = repeatMs
			? setInterval( () => {
					if ( orders.some( needsAck ) ) {
						chime();
						navigator.vibrate?.( [ 120, 80, 120 ] );
					}
			  }, repeatMs )
			: null;
	}

	/** "Got it": stops the repeating alert for this order on every device. */
	async function acknowledge( id ) {
		const order = orders.find( ( o ) => o.id === id );
		if ( ! order || order.acknowledged ) {
			return;
		}
		changes++;
		order.acknowledged = true;
		render();
		root.querySelector( `.barista-queue__card[data-id="${ id }"] button` )?.focus( { preventScroll: true } );
		pending++;
		try {
			const saved = await request( `queue/${ id }/ack`, {} );
			changes++;
			Object.assign( orders.find( ( o ) => o.id === id ) || order, saved );
		} catch ( e ) {
			changes++;
			( orders.find( ( o ) => o.id === id ) || order ).acknowledged = false;
			render();
			showAlert( e.message );
		} finally {
			pending--;
		}
	}

	function toggleCard( id ) {
		if ( expanded.has( id ) ) {
			expanded.delete( id );
		} else {
			expanded.add( id );
		}
		render();
		root.querySelector( `.barista-queue__card[data-id="${ id }"] [data-toggle]` )?.focus( { preventScroll: true } );
	}

	root.addEventListener( 'keydown', ( e ) => {
		const toggle = e.target.closest?.( '[data-toggle]' );
		if ( toggle && ( e.key === 'Enter' || e.key === ' ' ) ) {
			e.preventDefault();
			toggleCard( Number( toggle.closest( '.barista-queue__card' ).dataset.id ) );
		}
	} );

	// ── Drag and drop between columns ────────────────────────
	//
	// Pointer events rather than HTML5 drag-and-drop, so it works the same with
	// a mouse, a finger (press and hold, then drag) and a pencil. On phones the
	// tabs are the drop targets. The Start/Complete buttons remain the
	// keyboard and screen-reader way to do the same thing.

	let drag = null; // { id, card, ghost, startX, startY, offsetX, offsetY, target }
	let press = null; // A touch press that may become a drag.
	const HOLD_MS = 280;
	const SLOP = 8;

	function dropTargetAt( x, y ) {
		const hit = document.elementFromPoint( x, y );
		const zone = hit?.closest?.( '[data-tab-button], [data-column]' );
		if ( ! zone || ! root.contains( zone ) ) {
			return null;
		}
		return zone.dataset.tabButton || zone.dataset.column;
	}

	function highlight( status ) {
		root.querySelectorAll( '[data-column], [data-tab-button]' ).forEach( ( z ) => {
			const s = z.dataset.column || z.dataset.tabButton;
			z.classList.toggle( 'is-drop-target', !! status && s === status );
		} );
	}

	function startDrag( cardEl, x, y ) {
		const rect = cardEl.getBoundingClientRect();
		const ghost = cardEl.cloneNode( true );
		ghost.classList.add( 'barista-queue__ghost' );
		ghost.classList.remove( 'is-entering' );
		ghost.style.width = rect.width + 'px';
		ghost.setAttribute( 'aria-hidden', 'true' );
		root.append( ghost );
		cardEl.classList.add( 'is-drag-source' );
		root.classList.add( 'is-dragging' );
		drag = {
			id: Number( cardEl.dataset.id ),
			items: cardItems( cardEl ),
			from: cardEl.dataset.status,
			card: cardEl,
			ghost,
			width: rect.width,
			offsetX: x - rect.left,
			offsetY: y - rect.top,
			target: null,
		};
		moveDrag( x, y );
		navigator.vibrate?.( 12 );
	}

	function moveDrag( x, y ) {
		// On phones the targets are the tabs at the top, so shrink the card
		// (anchored where it was grabbed) to keep them visible.
		const phone = window.innerWidth < 640;
		const scale = phone ? 0.55 : 1;
		// Phones: hang the card just below the finger so the tabs above stay visible.
		const left = phone ? x - ( drag.width * scale ) / 2 : x - drag.offsetX;
		const top = phone ? y + 28 : y - drag.offsetY;
		drag.ghost.style.transform = `translate(${ left }px, ${ top }px) scale(${ scale }) rotate(-1.5deg)`;
		drag.target = dropTargetAt( x, y );
		highlight( drag.target !== drag.from ? drag.target : null );

		// Scroll when dragging near the top or bottom edge: the page normally,
		// or in full screen the column under the finger.
		const edge = 70;
		let box = { top: 0, bottom: window.innerHeight };
		let scroller = window;
		if ( root.classList.contains( 'is-fullscreen' ) ) {
			scroller = [ ...root.querySelectorAll( '[data-column]' ) ].find( ( col ) => {
				const r = col.getBoundingClientRect();
				return r.width && x >= r.left && x <= r.right && y >= r.top && y <= r.bottom;
			} );
			box = scroller?.getBoundingClientRect();
		}
		if ( scroller && y < box.top + edge ) {
			scroller.scrollBy( 0, -12 );
		} else if ( scroller && y > box.bottom - edge ) {
			scroller.scrollBy( 0, 12 );
		}
	}

	function endDrag( drop ) {
		if ( ! drag ) {
			return;
		}
		const { id, items, from, card: cardEl, ghost, target } = drag;
		ghost.remove();
		cardEl.classList.remove( 'is-drag-source' );
		root.classList.remove( 'is-dragging' );
		highlight( null );
		drag = null;
		suppressClick = true;
		setTimeout( () => ( suppressClick = false ), 0 );
		if ( drop && target && target !== from ) {
			setDrinks( id, items, target ); // A shelf card moves its finished drinks.
		} else {
			render();
		}
	}

	root.addEventListener( 'pointerdown', ( e ) => {
		const cardEl = e.target.closest( '.barista-queue__card' );
		if ( ! cardEl || selecting || e.target.closest( 'button, a, input' ) || e.button > 0 || drag ) {
			return;
		}
		press = {
			card: cardEl,
			x: e.clientX,
			y: e.clientY,
			touch: e.pointerType !== 'mouse',
			pointerId: e.pointerId,
			timer: null,
		};
		if ( press.touch ) {
			// Touch: a short hold starts the drag; moving first means scrolling.
			press.timer = setTimeout( () => {
				if ( press ) {
					startDrag( press.card, press.x, press.y );
				}
			}, HOLD_MS );
		}
	} );

	window.addEventListener( 'pointermove', ( e ) => {
		if ( drag ) {
			e.preventDefault();
			moveDrag( e.clientX, e.clientY );
			return;
		}
		if ( ! press || e.pointerId !== press.pointerId ) {
			return;
		}
		const moved = Math.hypot( e.clientX - press.x, e.clientY - press.y ) > SLOP;
		if ( ! moved ) {
			return;
		}
		if ( press.touch ) {
			clearTimeout( press.timer ); // It's a scroll, not a drag.
			press = null;
		} else {
			const cardEl = press.card;
			press = null;
			startDrag( cardEl, e.clientX, e.clientY );
		}
	} );

	const release = ( drop ) => () => {
		if ( press ) {
			clearTimeout( press.timer );
			press = null;
		}
		endDrag( drop );
	};
	window.addEventListener( 'pointerup', release( true ) );
	window.addEventListener( 'pointercancel', release( false ) );
	window.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Escape' && drag ) {
			endDrag( false );
		}
	} );
	// iOS Safari only stops scrolling during a drag if touchmove is cancelled.
	document.addEventListener(
		'touchmove',
		( e ) => {
			if ( drag ) {
				e.preventDefault();
			}
		},
		{ passive: false }
	);
	// A long press would otherwise open the iOS callout / context menu.
	root.addEventListener( 'contextmenu', ( e ) => {
		if ( drag || press?.touch ) {
			e.preventDefault();
		}
	} );

	// ── Taking orders / break / closed ───────────────────────

	function setState( state ) {
		stateControl.querySelectorAll( '[data-set-state]' ).forEach( ( b ) =>
			b.setAttribute( 'aria-pressed', String( b.dataset.setState === state ) )
		);
		root.dataset.orderState = state;
		root.classList.toggle( 'is-paused', state !== 'open' );
		markExpanded();
	}

	// Phones and tablets: the control folds to a pill showing the current
	// state. Tapping it opens all three in a capsule over the bar (the space
	// it leaves is held, so nothing below jumps); picking one folds it again.
	const stateWrap = root.querySelector( '[data-state-wrap]' );
	const compactState = window.matchMedia( '(max-width: 79.99rem)' );
	const stateIsOpen = () => stateWrap.classList.contains( 'is-open' );

	function markExpanded() {
		stateControl.querySelectorAll( '[data-set-state]' ).forEach( ( b ) => {
			if ( compactState.matches && b.getAttribute( 'aria-pressed' ) === 'true' ) {
				b.setAttribute( 'aria-expanded', String( stateIsOpen() ) );
			} else {
				b.removeAttribute( 'aria-expanded' );
			}
		} );
	}

	function openStateMenu() {
		const r = stateControl.getBoundingClientRect();
		stateWrap.style.width = r.width + 'px';
		stateWrap.style.height = r.height + 'px';
		stateControl.style.setProperty( '--barista-folded-w', r.width + 'px' );
		stateWrap.classList.add( 'is-open' );
		markExpanded();
	}

	function closeStateMenu() {
		if ( ! stateIsOpen() ) {
			return;
		}
		stateWrap.classList.remove( 'is-open' );
		stateWrap.style.width = '';
		stateWrap.style.height = '';
		markExpanded();
	}

	function syncStateMode() {
		stateWrap.classList.toggle( 'is-compact', compactState.matches );
		closeStateMenu();
		markExpanded();
	}
	compactState.addEventListener?.( 'change', syncStateMode );
	syncStateMode();

	document.addEventListener( 'click', ( e ) => ! stateWrap.contains( e.target ) && closeStateMenu() );
	stateWrap.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Escape' && stateIsOpen() ) {
			closeStateMenu();
			stateControl.querySelector( '[aria-pressed="true"]' )?.focus();
		}
	} );

	stateControl.addEventListener( 'click', async ( e ) => {
		const next = e.target.closest( '[data-set-state]' )?.dataset.setState;
		const previous = root.dataset.orderState || 'open';
		if ( next && compactState.matches && ! stateIsOpen() ) {
			openStateMenu();
			return;
		}
		closeStateMenu();
		if ( ! next || next === previous ) {
			return;
		}
		setState( next );
		try {
			const data = await request( 'accepting', { state: next } );
			setState( data.state );
		} catch ( err ) {
			setState( previous );
			showAlert( err.message );
		}
	} );
	setState( stateControl.querySelector( '[aria-pressed="true"]' )?.dataset.setState || 'open' );

	// ── Chime ────────────────────────────────────────────────

	// Sound is on unless a barista has turned it off on this device. Browsers
	// only allow audio after someone taps the page, so the first tap anywhere
	// (Start, a filter, the Sound button…) unlocks it; until then the Sound
	// button asks for that tap.
	let audio = null;
	const soundLabel = soundBtn.querySelector( 'span' ).textContent;
	const soundPref = () => {
		try {
			return localStorage.getItem( 'barista-queue-sound' ) !== '0';
		} catch ( e ) {
			return true;
		}
	};
	const soundOn = () => soundBtn.getAttribute( 'aria-pressed' ) === 'true';
	const audioReady = () => !! audio && audio.state === 'running';

	const soundBanner = root.querySelector( '[data-sound-banner]' );
	function showSoundState() {
		const waiting = soundOn() && ! audioReady();
		if ( soundBanner ) {
			soundBanner.hidden = ! waiting;
		}
		soundBtn.classList.toggle( 'needs-tap', waiting );
		soundBtn.querySelector( 'span' ).textContent = waiting ? 'Tap for sound' : soundLabel;
		soundBtn.title = waiting ? 'Sound is on. Tap anywhere on the page so the browser lets it play.' : soundLabel;
	}

	function setSound( on ) {
		soundBtn.setAttribute( 'aria-pressed', String( on ) );
		try {
			localStorage.setItem( 'barista-queue-sound', on ? '1' : '0' );
		} catch ( e ) {}
		showSoundState();
	}

	// A custom sound from Barista → Settings, decoded once audio is allowed.
	// If it can't be fetched or decoded, the built-in chime plays instead.
	const customUrl = root.dataset.soundUrl || '';
	const maxSeconds = Number( root.dataset.soundMax ) || 10;
	let customBuffer = null;
	let customLoad = null;
	function loadCustom() {
		if ( ! customUrl || ! audio || customLoad ) {
			return customLoad;
		}
		customLoad = fetch( customUrl, { credentials: 'same-origin' } )
			.then( ( res ) => ( res.ok ? res.arrayBuffer() : Promise.reject( res.status ) ) )
			.then( ( data ) => audio.decodeAudioData( data ) )
			.then( ( buffer ) => ( customBuffer = buffer ) )
			.catch( () => null );
		return customLoad;
	}

	/** Start (or wake) audio. Only works inside a tap or key press. */
	async function unlockAudio() {
		try {
			// iPhone/iPad (every browser there runs on WebKit, Brave included)
			// treats Web Audio as "ambient" sound, which silent mode mutes. Ask
			// for "playback" instead, like a music app, so the chime still plays.
			// iOS 17+; elsewhere this is ignored.
			if ( navigator.audioSession && navigator.audioSession.type !== 'playback' ) {
				navigator.audioSession.type = 'playback';
			}
			audio = audio || new ( window.AudioContext || window.webkitAudioContext )();
			const resumed = audio.resume();
			// Older WebKit only fully unlocks once something has played inside
			// the tap, so play a silent blip right away (before any await).
			const blip = audio.createBufferSource();
			blip.buffer = audio.createBuffer( 1, 1, 22050 );
			blip.connect( audio.destination );
			blip.start( 0 );
			await resumed;
		} catch ( e ) {}
		showSoundState();
		if ( audioReady() ) {
			loadCustom();
		}
		return audioReady();
	}

	const UNLOCK_EVENTS = [ 'pointerup', 'touchend', 'click', 'keydown' ];
	function onFirstGesture( e ) {
		// The Sound button handles its own taps (it may be turning sound off).
		if ( ! soundOn() || e.target.closest?.( '[data-sound]' ) ) {
			return;
		}
		unlockAudio().then( ( ok ) => ok && UNLOCK_EVENTS.forEach( ( type ) => document.removeEventListener( type, onFirstGesture, true ) ) );
	}
	function waitForGesture() {
		UNLOCK_EVENTS.forEach( ( type ) => document.addEventListener( type, onFirstGesture, true ) );
	}

	// iOS pauses audio when the screen locks, the tab is hidden or another app
	// takes the speaker ("interrupted"). Often it can be woken without a tap;
	// if not, show "Tap for sound" now rather than after a missed order.
	async function rewakeAudio() {
		if ( ! audio || audioReady() ) {
			return audioReady();
		}
		try {
			await audio.resume();
		} catch ( e ) {}
		showSoundState();
		if ( ! audioReady() && soundOn() ) {
			waitForGesture();
		}
		return audioReady();
	}
	document.addEventListener( 'visibilitychange', () => ! document.hidden && rewakeAudio() );
	window.addEventListener( 'pageshow', () => rewakeAudio() );

	async function chime() {
		if ( ! soundOn() ) {
			return;
		}
		if ( ! audioReady() && ! ( await rewakeAudio() ) ) {
			// Never unlocked, or the browser suspended it and won't let it
			// restart without a tap. Ask for one.
			showSoundState();
			waitForGesture();
			return;
		}
		if ( customBuffer ) {
			const source = audio.createBufferSource();
			source.buffer = customBuffer;
			source.connect( audio.destination );
			source.start( 0, 0, Math.min( customBuffer.duration, maxSeconds ) );
			return;
		}
		const t = audio.currentTime;
		[ [ 880, 0 ], [ 1318.5, 0.16 ] ].forEach( ( [ freq, at ] ) => {
			const osc = audio.createOscillator();
			const gain = audio.createGain();
			osc.type = 'sine';
			osc.frequency.value = freq;
			gain.gain.setValueAtTime( 0.0001, t + at );
			gain.gain.exponentialRampToValueAtTime( 0.35, t + at + 0.02 );
			gain.gain.exponentialRampToValueAtTime( 0.0001, t + at + 0.45 );
			osc.connect( gain ).connect( audio.destination );
			osc.start( t + at );
			osc.stop( t + at + 0.5 );
		} );
	}

	soundBtn.addEventListener( 'click', async () => {
		// On and working → off. Off, or on but still waiting for a tap → on, and
		// play the chime so the barista hears what it sounds like.
		if ( soundOn() && audioReady() ) {
			setSound( false );
			return;
		}
		setSound( true );
		if ( await unlockAudio() ) {
			await loadCustom(); // So the preview is the real sound, not the chime.
			chime();
		}
	} );

	setSound( soundPref() );
	if ( soundOn() ) {
		waitForGesture();
	}

	// ── Keep the screen on ───────────────────────────────────

	let lock = null;
	async function lockScreen() {
		try {
			lock = await navigator.wakeLock.request( 'screen' );
			lock.addEventListener( 'release', () => {
				lock = null;
			} );
		} catch ( e ) {
			awakeBtn.setAttribute( 'aria-pressed', 'false' );
		}
	}

	if ( 'wakeLock' in navigator ) {
		awakeBtn.hidden = false;
		awakeBtn.addEventListener( 'click', async () => {
			const on = awakeBtn.getAttribute( 'aria-pressed' ) !== 'true';
			awakeBtn.setAttribute( 'aria-pressed', String( on ) );
			if ( on ) {
				await lockScreen();
			} else {
				await lock?.release();
			}
		} );
	}

	// ── Full screen ──────────────────────────────────────────

	// The queue covers the whole window and the page behind it stops
	// scrolling; each column scrolls on its own instead. Where the browser
	// allows it (Safari on iPad, desktop browsers), the browser bars are hidden
	// too. Brave and Chrome on iPad don't allow that, so there the queue still
	// fills the page under the address bar. Remembered on this device.
	const fsBtn = root.querySelector( '[data-fullscreen]' );
	const fsPref = 'barista-queue-fullscreen';
	const nativeFs = () => document.fullscreenElement || document.webkitFullscreenElement;

	// Fixed over the page, the queue needs the page's own background colour.
	function pageBackground() {
		for ( let node = root; node; node = node.parentElement ) {
			const bg = getComputedStyle( node ).backgroundColor;
			if ( bg && bg !== 'transparent' && ! /rgba\(.*,\s*0\)$/.test( bg ) ) {
				return bg;
			}
		}
		return '';
	}

	function setFullscreen( on, { native = false } = {} ) {
		fsBtn.setAttribute( 'aria-pressed', String( on ) );
		if ( on ) {
			root.style.setProperty( '--barista-page-bg', pageBackground() || 'Canvas' );
		}
		root.classList.toggle( 'is-fullscreen', on );
		document.documentElement.classList.toggle( 'barista-queue-fullscreen', on );
		try {
			localStorage.setItem( fsPref, on ? '1' : '0' );
		} catch ( e ) {}
		if ( on && native && ! nativeFs() ) {
			const ask = root.requestFullscreen || root.webkitRequestFullscreen;
			try {
				const p = ask?.call( root, { navigationUI: 'hide' } );
				p?.catch?.( () => {} );
			} catch ( e ) {}
		} else if ( ! on && nativeFs() ) {
			( document.exitFullscreen || document.webkitExitFullscreen )?.call( document )?.catch?.( () => {} );
		}
	}

	fsBtn.addEventListener( 'click', () => setFullscreen( fsBtn.getAttribute( 'aria-pressed' ) !== 'true', { native: true } ) );

	// Leaving the browser's full screen (Esc, or the iPad's close button)
	// leaves full-screen mode too.
	let wasNative = false;
	[ 'fullscreenchange', 'webkitfullscreenchange' ].forEach( ( type ) =>
		document.addEventListener( type, () => {
			if ( nativeFs() ) {
				wasNative = true;
			} else if ( wasNative ) {
				wasNative = false;
				setFullscreen( false );
			}
		} )
	);

	try {
		// Phones start in full screen (the page's header and toolbars would
		// otherwise take half the screen) until a barista turns it off.
		const pref = localStorage.getItem( fsPref );
		if ( pref === '1' || ( pref === null && phone.matches ) ) {
			// Browsers only hide their bars after a tap, so a reload comes back
			// as the in-page version.
			setFullscreen( true );
		}
	} catch ( e ) {}

	// Refresh "in 5 min" / "late" labels between polls too.
	setInterval( () => ! document.hidden && ! drag && render(), 30000 );

	poll();
}

function boot() {
	document.querySelectorAll( '.barista-queue[data-endpoint]' ).forEach( init );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', boot );
} else {
	boot();
}
