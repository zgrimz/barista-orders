/**
 * Barista → Menu: add, remove and reorder rows in the menu and featured
 * drinks tables. Plain JS.
 */
( function () {
	/**
	 * Show the Options that fit the row's category (menu table only): milk,
	 * sweetener and temperature for a drink, the drinks it goes with for an
	 * extra, nothing for a milk or sweetener.
	 */
	function syncRow( row ) {
		const category = row.querySelector( '[data-category]' );
		if ( ! category ) {
			return;
		}
		row.querySelectorAll( '[data-opts]' ).forEach( ( group ) => {
			group.hidden = group.dataset.opts !== category.value;
		} );
	}

	function setup( form ) {
		const body = form.querySelector( '[data-menu-rows]' );
		const template = document.getElementById( form.dataset.template );
		if ( ! body || ! template ) {
			return;
		}
		let counter = body.children.length;

		form.addEventListener( 'change', ( e ) => {
			if ( e.target.matches( '[data-category]' ) ) {
				syncRow( e.target.closest( 'tr' ) );
			}
		} );

		form.addEventListener( 'click', ( e ) => {
			const add = e.target.closest( '[data-add-row]' );
			const remove = e.target.closest( '[data-remove]' );
			const move = e.target.closest( '[data-move]' );

			if ( add ) {
				const html = template.innerHTML.replace( /__i__/g, 'n' + counter++ );
				body.insertAdjacentHTML( 'beforeend', html );
				const row = body.lastElementChild;
				// New menu rows default to the same category as the row above.
				const prev = row.previousElementSibling;
				const category = row.querySelector( '[data-category]' );
				if ( prev && category ) {
					category.value = prev.querySelector( '[data-category]' ).value;
					syncRow( row );
				}
				row.querySelector( 'input[type="text"]' ).focus();
			}

			if ( remove ) {
				const row = remove.closest( 'tr' );
				const next = row.nextElementSibling || row.previousElementSibling;
				row.remove();
				next?.querySelector( 'input[type="text"]' )?.focus();
			}

			if ( move ) {
				const row = move.closest( 'tr' );
				if ( move.dataset.move === '-1' && row.previousElementSibling ) {
					row.previousElementSibling.before( row );
				} else if ( move.dataset.move === '1' && row.nextElementSibling ) {
					row.nextElementSibling.after( row );
				}
				move.focus();
			}
		} );

		// Drag to reorder.
		let dragging = null;
		body.addEventListener( 'dragstart', ( e ) => {
			const row = e.target.closest( 'tr' );
			if ( ! row || e.target.matches( 'input, select, button' ) ) {
				return;
			}
			dragging = row;
			row.classList.add( 'is-dragging' );
			e.dataTransfer.effectAllowed = 'move';
		} );
		body.addEventListener( 'dragover', ( e ) => {
			if ( ! dragging ) {
				return;
			}
			e.preventDefault();
			const over = e.target.closest( 'tr' );
			if ( over && over !== dragging && over.parentNode === body ) {
				const rect = over.getBoundingClientRect();
				if ( e.clientY < rect.top + rect.height / 2 ) {
					over.before( dragging );
				} else {
					over.after( dragging );
				}
			}
		} );
		body.addEventListener( 'dragend', () => {
			dragging?.classList.remove( 'is-dragging' );
			dragging = null;
		} );
	}

	document.querySelectorAll( 'form[data-menu-editor]' ).forEach( setup );
} )();
