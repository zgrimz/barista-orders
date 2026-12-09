import { __, sprintf } from '@wordpress/i18n';
import {
	useSettings,
	useBlockProps,
	InspectorControls,
	RichText,
	PanelColorSettings,
} from '@wordpress/block-editor';
import {
	PanelBody,
	TextControl,
	TextareaControl,
	ToggleControl,
	SelectControl,
	RangeControl,
	Spinner,
	ExternalLink,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { decodeEntities } from '@wordpress/html-entities';
import { escapeHTML } from '@wordpress/escape-html';
import apiFetch from '@wordpress/api-fetch';

import './editor.scss';

/** "2 pumps Vanilla Syrup" for a featured drink's card, as on the live form. */
const syrupText = ( f, amounts ) => {
	const info = f.syrup && amounts ? amounts[ f.syrup ] : null;
	const n = Number( f.syrupAmount ) || 0;
	return info && n ? `${ n } ${ n === 1 ? info.unit : info.units } ${ f.syrup }` : f.syrup;
};

const DRINK_LABELS = [
	[ 'pastOrdersLabel', __( '"Past orders" button and heading', 'barista-orders' ) ],
	[ 'reorderLabel', __( 'Past orders: "Add" button on each drink', 'barista-orders' ) ],
	[ 'reorderAllLabel', __( 'Past orders: "Add all" link', 'barista-orders' ) ],
	[ 'featuredLabel', __( 'Featured drinks heading', 'barista-orders' ) ],
	[ 'featuredHint', __( 'Featured drinks: divider before the full menu', 'barista-orders' ) ],
	[ 'customizeHeading', __( 'Featured drinks: divider once one is picked', 'barista-orders' ) ],
	[ 'customizeLabel', __( 'Featured drinks: "Change" button on a filled-in choice', 'barista-orders' ) ],
	[ 'drinkLabel', __( 'Drink', 'barista-orders' ) ],
	[ 'icedLabel', __( 'Temperature', 'barista-orders' ) ],
	[ 'icedNoLabel', __( 'Temperature: hot button', 'barista-orders' ) ],
	[ 'icedYesLabel', __( 'Temperature: iced button', 'barista-orders' ) ],
	[ 'milkLabel', __( 'Milk', 'barista-orders' ) ],
	[ 'syrupLabel', __( 'Sweetener', 'barista-orders' ) ],
	[ 'syrupHint', __( 'Sweetener: help text (leave empty to hide)', 'barista-orders' ) ],
	[ 'extrasLabel', __( 'Extras', 'barista-orders' ) ],
	[ 'noneLabel', __( '"None" option (milk, sweetener)', 'barista-orders' ) ],
	[ 'soldOutLabel', __( '"Sold out" tag on items that can\'t be picked today', 'barista-orders' ) ],
	[ 'noteLabel', __( 'Note for a drink', 'barista-orders' ) ],
	[ 'noteHint', __( 'Note for a drink: help text (leave empty to hide)', 'barista-orders' ) ],
	[ 'addLabel', __( '"Add to order" button', 'barista-orders' ) ],
	[ 'updateLabel', __( '"Update drink" button (when editing)', 'barista-orders' ) ],
	[ 'clearLabel', __( '"Clear" button (empties the drink being built)', 'barista-orders' ) ],
];

const ORDER_LABELS = [
	[ 'cartTitle', __( '"Your order" heading', 'barista-orders' ) ],
	[ 'addAnotherLabel', __( '"Add another drink" button', 'barista-orders' ) ],
	[ 'editLabel', __( '"Edit" button', 'barista-orders' ) ],
	[ 'removeLabel', __( '"Remove" (read by screen readers)', 'barista-orders' ) ],
	[ 'arrivalLabel', __( 'Pickup time question', 'barista-orders' ) ],
	[ 'nameLabel', __( 'Name', 'barista-orders' ) ],
	[ 'submitLabel', __( '"Place order" button', 'barista-orders' ) ],
	[ 'requiredTag', __( '"Required" tag', 'barista-orders' ) ],
	[ 'optionalTag', __( '"Optional" tag', 'barista-orders' ) ],
];

const REQUIRED = [
	[ 'drink', __( 'Drink', 'barista-orders' ) ],
	[ 'milk', __( 'Milk', 'barista-orders' ) ],
	[ 'syrup', __( 'Sweetener', 'barista-orders' ) ],
	[ 'note', __( 'Note for a drink', 'barista-orders' ) ],
	[ 'name', __( 'Name', 'barista-orders' ) ],
];

const RT = { allowedFormats: [], withoutInteractiveFormatting: true, disableLineBreaks: true };

/** Section heading with an inline-editable title and the Required/Optional tag. */
function Head( { value, onChange, isRequired, requiredTag, optionalTag } ) {
	return (
		<div className="barista-order__head">
			<RichText
				{ ...RT }
				tagName="span"
				className="barista-order__title"
				value={ value }
				onChange={ onChange }
				placeholder={ __( 'Label…', 'barista-orders' ) }
				aria-label={ __( 'Section title', 'barista-orders' ) }
			/>
			<span className={ 'barista-order__tag barista-order__tag--' + ( isRequired ? 'required' : 'optional' ) }>
				<span className="barista-order__tag-text">{ isRequired ? requiredTag : optionalTag }</span>
			</span>
		</div>
	);
}

/** Static preview of option rows, a dropdown, or a text box. */
function ChoicePreview( { items, display, showNone, noneLabel, placeholder } ) {
	if ( ! items || ! items.length ) {
		return (
			<input
				className="barista-order__control"
				type="text"
				disabled
				placeholder={ __( 'No options fetched yet: shows as a text box', 'barista-orders' ) }
			/>
		);
	}
	const asRows = display === 'buttons' || ( display === 'auto' && items.length <= 8 );
	if ( ! asRows ) {
		return (
			<select className="barista-order__control" disabled>
				<option>{ showNone ? placeholder || noneLabel : placeholder }</option>
			</select>
		);
	}
	const list = showNone ? [ noneLabel, ...items ] : items;
	return (
		<div className="barista-order__options">
			{ list.map( ( item, i ) => (
				<div
					key={ item + i }
					className={ 'barista-order__option' + ( showNone && i === 0 ? ' barista-order__option--none is-checked' : '' ) }
				>
					<span className="barista-order__option-text">{ item }</span>
					<span className="barista-order__radio" aria-hidden="true" />
				</div>
			) ) }
		</div>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const { required = {}, choiceDisplay, accentColor, accentTextColor, liveColor, radius, arrivalMinutes } = attributes;

	// Theme colours are stored as var(--wp--preset--color--slug), so the dot
	// follows the theme if that colour changes; custom colours as picked.
	const [ customPalette = [], themePalette = [], defaultPalette = [] ] = useSettings(
		'color.palette.custom',
		'color.palette.theme',
		'color.palette.default'
	);
	const palette = [ ...customPalette, ...themePalette, ...defaultPalette ];
	const toPreset = ( value ) => {
		const match = value && palette.find( ( c ) => c.color?.toLowerCase() === value.toLowerCase() );
		return match ? `var(--wp--preset--color--${ match.slug })` : value;
	};
	const fromPreset = ( value ) => {
		const slug = /^var\(--wp--preset--color--([a-z0-9-]+)\)$/.exec( value || '' )?.[ 1 ];
		return slug ? palette.find( ( c ) => c.slug === slug )?.color || value : value;
	};

	const style = {};
	if ( accentColor ) {
		style[ '--barista-accent' ] = accentColor;
	}
	if ( accentTextColor ) {
		style[ '--barista-on-accent' ] = accentTextColor;
	}
	if ( liveColor ) {
		style[ '--barista-live' ] = liveColor;
	}
	if ( typeof radius === 'number' ) {
		style[ '--barista-radius' ] = radius + 'px';
	}
	const blockProps = useBlockProps( { className: 'barista-order', style } );

	const [ options, setOptions ] = useState( null );
	const canManage = useSelect( ( select ) => select( coreStore ).canUser( 'update', 'settings' ), [] );

	useEffect( () => {
		apiFetch( { path: '/barista/v1/menu' } )
			.then( setOptions )
			.catch( () => setOptions( { drinks: [], milks: [], syrups: [], extras: [], milkRequired: [], featured: [] } ) );
	}, [] );

	const set = ( key ) => ( value ) => setAttributes( { [ key ]: value } );
	const setPlain = ( key ) => ( value ) => setAttributes( { [ key ]: escapeHTML( value ) } );
	const plain = ( key, fallback = '' ) => decodeEntities( attributes[ key ] || '' ) || fallback;
	const setRequired = ( key ) => ( value ) => setAttributes( { required: { ...required, [ key ]: value } } );

	const opts = { drinks: [], milks: [], syrups: [], extras: [], featured: [], ...( options || {} ) };
	const featured = opts.featured || [];
	const noneLabel = plain( 'noneLabel', 'None' );
	const placeholder = plain( 'selectPlaceholder' );
	const tags = { requiredTag: plain( 'requiredTag', 'Required' ), optionalTag: plain( 'optionalTag', 'Optional' ) };
	const minutes = ( arrivalMinutes || '' )
		.split( ',' )
		.map( ( m ) => parseInt( m, 10 ) )
		.filter( ( m ) => m > 0 && m <= 240 )
		.slice( 0, 5 );
	const inTpl = plain( 'arrivalInLabel', 'In %d min' );
	const sample = [ ( plain( 'summaryIced', 'Iced' ) + ' ' + ( opts.drinks[ 0 ] || 'Latte' ) ), opts.milks[ 1 ] || 'Oat' ].join( ' · ' );

	const labelControl = ( [ key, label ] ) => (
		<TextControl
			key={ key }
			label={ label }
			value={ plain( key ) }
			onChange={ setPlain( key ) }
			__nextHasNoMarginBottom
			__next40pxDefaultSize
		/>
	);

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Menu options', 'barista-orders' ) }>
					{ options === null ? (
						<Spinner />
					) : (
						<>
							<p>
								{ sprintf(
									/* translators: 1: drinks, 2: milks, 3: sweeteners, 4: extras, 5: featured drinks */
									__( '%1$d drinks, %2$d milks, %3$d sweeteners, %4$d extras and %5$d featured drinks on the menu.', 'barista-orders' ),
									options.drinks.length,
									options.milks.length,
									options.syrups.length,
									( options.extras || [] ).length,
									( options.featured || [] ).length
								) }
							</p>
							{ canManage && options.menuUrl && (
								<p>
									<ExternalLink href={ options.menuUrl }>{ __( 'Edit menu', 'barista-orders' ) }</ExternalLink>
								</p>
							) }
						</>
					) }
					<SelectControl
						label={ __( 'Show choices as', 'barista-orders' ) }
						value={ choiceDisplay }
						options={ [
							{ value: 'auto', label: __( 'List (dropdown for 9+ options)', 'barista-orders' ) },
							{ value: 'buttons', label: __( 'Always a list', 'barista-orders' ) },
							{ value: 'dropdown', label: __( 'Always dropdowns', 'barista-orders' ) },
						] }
						onChange={ set( 'choiceDisplay' ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				</PanelBody>

				<PanelBody title={ __( 'Drink labels', 'barista-orders' ) } initialOpen={ false }>
					<p className="components-base-control__help">
						{ __( 'You can also click any title on the form to edit it.', 'barista-orders' ) }
					</p>
					{ DRINK_LABELS.map( labelControl ) }
					<TextControl
						label={ __( 'Dropdown placeholder', 'barista-orders' ) }
						help={ __( 'Only used when choices show as dropdowns.', 'barista-orders' ) }
						value={ placeholder }
						onChange={ setPlain( 'selectPlaceholder' ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				</PanelBody>

				<PanelBody title={ __( 'Order & pickup labels', 'barista-orders' ) } initialOpen={ false }>
					{ ORDER_LABELS.map( labelControl ) }
				</PanelBody>

				<PanelBody title={ __( 'Pickup time', 'barista-orders' ) } initialOpen={ false }>
					<TextControl
						label={ __( 'Quick choices (minutes)', 'barista-orders' ) }
						help={ __( 'Comma-separated, up to 5. Example: 15,30,45', 'barista-orders' ) }
						value={ arrivalMinutes }
						onChange={ set( 'arrivalMinutes' ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextControl
						label={ __( 'Help text under the question', 'barista-orders' ) }
						help={ __( 'Leave empty to hide it.', 'barista-orders' ) }
						value={ plain( 'arrivalHint' ) }
						onChange={ setPlain( 'arrivalHint' ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					{ labelControl( [ 'arrivalNowLabel', __( '"As soon as possible" button', 'barista-orders' ) ] ) }
					<TextControl
						label={ __( 'Minutes button', 'barista-orders' ) }
						help={ __( '%d is replaced by the number of minutes.', 'barista-orders' ) }
						value={ plain( 'arrivalInLabel' ) }
						onChange={ setPlain( 'arrivalInLabel' ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextControl
						label={ __( 'Time nudge line', 'barista-orders' ) }
						help={ __( 'Under the time when − and + are showing. %d is replaced by the number of minutes. The earliest pickup time is in Barista → Settings.', 'barista-orders' ) }
						value={ plain( 'arrivalReadyIn' ) }
						onChange={ setPlain( 'arrivalReadyIn' ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					{ labelControl( [ 'arrivalLaterLabel', __( '"Pick an exact time" link', 'barista-orders' ) ] ) }
				</PanelBody>

				<PanelBody title={ __( 'Summary & confirmation', 'barista-orders' ) } initialOpen={ false }>
					{ labelControl( [ 'statusReceived', __( 'Status: received', 'barista-orders' ) ] ) }
					{ labelControl( [ 'statusAccepted', __( 'Status: accepted (shown when new order alerts are on)', 'barista-orders' ) ] ) }
					{ labelControl( [ 'statusMaking', __( 'Status: preparing', 'barista-orders' ) ] ) }
					{ labelControl( [ 'statusReady', __( 'Status: ready', 'barista-orders' ) ] ) }
					{ labelControl( [ 'statusCancelled', __( 'Status: cancelled message', 'barista-orders' ) ] ) }
					{ labelControl( [ 'summaryIced', __( 'Word for iced drinks, e.g. "Iced Latte"', 'barista-orders' ) ] ) }
					<TextareaControl
						label={ __( 'Success message', 'barista-orders' ) }
						value={ plain( 'successMessage' ) }
						onChange={ setPlain( 'successMessage' ) }
						__nextHasNoMarginBottom
					/>
					{ labelControl( [ 'orderIdLabel', __( 'Order number prefix, e.g. "Order K7Q2"', 'barista-orders' ) ] ) }
					{ labelControl( [ 'againLabel', __( '"Order again" button', 'barista-orders' ) ] ) }
				</PanelBody>

				<PanelBody title={ __( 'Required fields', 'barista-orders' ) } initialOpen={ false }>
					<p className="components-base-control__help">
						{ __( 'Optional milk and sweetener get a "None" option. Temperature (Hot to start with) and pickup time always have a value. Drinks whose menu settings leave out milk, sweetener or temperature skip those questions, even when required here. Extras are always optional.', 'barista-orders' ) }
					</p>
					{ REQUIRED.map( ( [ key, label ] ) => (
						<ToggleControl
							key={ key }
							label={ label }
							checked={ !! required[ key ] }
							onChange={ setRequired( key ) }
							__nextHasNoMarginBottom
						/>
					) ) }
				</PanelBody>
			</InspectorControls>

			<InspectorControls group="styles">
				<PanelColorSettings
					title={ __( 'Accent', 'barista-orders' ) }
					initialOpen
					// Allow any colour, even when the theme turns off custom colours.
					disableCustomColors={ false }
					colorSettings={ [
						{ value: accentColor, onChange: set( 'accentColor' ), label: __( 'Selected & buttons', 'barista-orders' ) },
						{ value: accentTextColor, onChange: set( 'accentTextColor' ), label: __( 'Text on accent', 'barista-orders' ) },
					] }
				>
					<p className="components-base-control__help">
						{ __( 'Leave empty to match your theme\'s buttons.', 'barista-orders' ) }
					</p>
				</PanelColorSettings>
				<PanelColorSettings
					title={ __( '"Open" status', 'barista-orders' ) }
					initialOpen={ false }
					disableCustomColors={ false }
					colorSettings={ [
						{
							value: fromPreset( liveColor ),
							onChange: ( value ) => setAttributes( { liveColor: toPreset( value ) } ),
							label: __( '"Open" dot', 'barista-orders' ),
						},
					] }
				>
					<p className="components-base-control__help">
						{ __( 'The pulsing dot beside "Open and taking orders". Leave empty for green. It turns grey when ordering is paused.', 'barista-orders' ) }
					</p>
				</PanelColorSettings>
				<PanelBody title={ __( 'Shape', 'barista-orders' ) }>
					<RangeControl
						label={ __( 'Corner radius', 'barista-orders' ) }
						value={ radius }
						onChange={ set( 'radius' ) }
						min={ 0 }
						max={ 32 }
						allowReset
						resetFallbackValue={ undefined }
						help={ __( 'Leave empty to match your theme\'s buttons.', 'barista-orders' ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				</PanelBody>
			</InspectorControls>

			<div { ...blockProps }>
				<div className="barista-order__form">
					<p className="barista-order__open">
						<span className="barista-order__open-dot" aria-hidden="true" />
						<span title={ __( 'Edit this, and the break and closed messages, in Barista → Settings.', 'barista-orders' ) }>
							{ opts.openLabel || __( 'Open and taking orders', 'barista-orders' ) }
						</span>
					</p>
					<div className="barista-order__step">
						{ featured.length > 0 && (
							<div className="barista-order__section barista-order__featured">
								<div className="barista-order__head">
									<RichText
										{ ...RT }
										tagName="span"
										className="barista-order__title"
										value={ attributes.featuredLabel }
										onChange={ set( 'featuredLabel' ) }
										aria-label={ __( 'Featured drinks heading', 'barista-orders' ) }
									/>
								</div>
								<div className="barista-order__cards">
									{ featured.map( ( f ) => (
										<div className="barista-order__card" key={ f.label }>
											<span className="barista-order__card-input" aria-hidden="true" />
											<span className="barista-order__card-name">{ f.label }</span>
											<span className="barista-order__card-desc">
												{ f.description || [ f.drink, syrupText( f, opts.syrupAmounts ), f.milk, ...( f.extras || [] ).map( ( x ) => `+ ${ x }` ) ].filter( Boolean ).join( ' · ' ) }
											</span>
										</div>
									) ) }
								</div>
							</div>
						) }
						{ featured.length > 0 && (
							<p className="barista-order__divider">
								<RichText
									{ ...RT }
									tagName="span"
									value={ attributes.featuredHint }
									onChange={ set( 'featuredHint' ) }
									aria-label={ __( 'Divider before the full menu', 'barista-orders' ) }
								/>
							</p>
						) }
						<div className="barista-order__section">
							<Head value={ attributes.drinkLabel } onChange={ set( 'drinkLabel' ) } isRequired={ required.drink } { ...tags } />
							<ChoicePreview items={ opts.drinks } display={ choiceDisplay } showNone={ ! required.drink } noneLabel={ noneLabel } placeholder={ placeholder } />
						</div>

						<div className="barista-order__section">
							<Head value={ attributes.icedLabel } onChange={ set( 'icedLabel' ) } isRequired { ...tags } />
							<div className="barista-order__segmented">
								<div className="barista-order__segment is-checked">
									<RichText { ...RT } tagName="span" value={ attributes.icedNoLabel } onChange={ set( 'icedNoLabel' ) } aria-label={ __( 'Hot button label', 'barista-orders' ) } />
								</div>
								<div className="barista-order__segment">
									<RichText { ...RT } tagName="span" value={ attributes.icedYesLabel } onChange={ set( 'icedYesLabel' ) } aria-label={ __( 'Iced button label', 'barista-orders' ) } />
								</div>
							</div>
						</div>

						<div className="barista-order__section">
							<Head value={ attributes.milkLabel } onChange={ set( 'milkLabel' ) } isRequired={ required.milk } { ...tags } />
							<ChoicePreview items={ opts.milks } display={ choiceDisplay } showNone={ ! required.milk } noneLabel={ noneLabel } placeholder={ placeholder } />
						</div>

						<div className="barista-order__section">
							<Head value={ attributes.syrupLabel } onChange={ set( 'syrupLabel' ) } isRequired={ required.syrup } { ...tags } />
							<RichText
								{ ...RT }
								tagName="p"
								className="barista-order__hint"
								value={ attributes.syrupHint }
								onChange={ set( 'syrupHint' ) }
								placeholder={ __( 'Help text (optional)', 'barista-orders' ) }
								aria-label={ __( 'Sweetener help text', 'barista-orders' ) }
							/>
							<ChoicePreview items={ opts.syrups } display={ choiceDisplay } showNone={ ! required.syrup } noneLabel={ noneLabel } placeholder={ placeholder } />
						</div>

						{ opts.extras.length > 0 && (
							<div className="barista-order__section">
								<Head value={ attributes.extrasLabel } onChange={ set( 'extrasLabel' ) } isRequired={ false } { ...tags } />
								<p className="components-base-control__help">
									{ __( 'Only shows for drinks that offer extras, with just that drink\'s extras.', 'barista-orders' ) }
								</p>
								<ChoicePreview items={ opts.extras } display="buttons" showNone={ false } noneLabel={ noneLabel } placeholder={ placeholder } />
							</div>
						) }

						<div className="barista-order__section">
							<Head value={ attributes.noteLabel } onChange={ set( 'noteLabel' ) } isRequired={ required.note } { ...tags } />
							<RichText
								{ ...RT }
								tagName="p"
								className="barista-order__hint"
								value={ attributes.noteHint }
								onChange={ set( 'noteHint' ) }
								placeholder={ __( 'Help text (optional)', 'barista-orders' ) }
								aria-label={ __( 'Note help text', 'barista-orders' ) }
							/>
							<textarea className="barista-order__control" rows={ 2 } disabled />
						</div>

						<div className="barista-order__bar barista-order__bar--preview">
							<div className="barista-order__submit">
								<RichText { ...RT } tagName="span" className="barista-order__submit-label" value={ attributes.addLabel } onChange={ set( 'addLabel' ) } aria-label={ __( 'Add to order button label', 'barista-orders' ) } />
								<span className="barista-order__summary">{ sample }</span>
							</div>
						</div>
					</div>

					<p className="barista-order__editor-divider">
						{ __( 'After a drink is added, customers see their order:', 'barista-orders' ) }
					</p>

					<div className="barista-order__step">
						<div className="barista-order__section barista-order__cart">
							<div className="barista-order__head">
								<RichText { ...RT } tagName="span" className="barista-order__title" value={ attributes.cartTitle } onChange={ set( 'cartTitle' ) } aria-label={ __( 'Your order heading', 'barista-orders' ) } />
								<span className="barista-order__tag">1</span>
							</div>
							<ul className="barista-order__lines">
								<li className="barista-order__line">
									<div className="barista-order__line-body">
										<span className="barista-order__line-title">{ sample }</span>
									</div>
									<RichText { ...RT } tagName="span" className="barista-order__edit" value={ attributes.editLabel } onChange={ set( 'editLabel' ) } aria-label={ __( 'Edit button label', 'barista-orders' ) } />
									<span className="barista-order__remove" aria-hidden="true">
										<svg viewBox="0 0 16 16" width="16" height="16"><path d="M4 4l8 8M12 4l-8 8" fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" /></svg>
									</span>
								</li>
							</ul>
							<div className="barista-order__add-another">
								<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M8 3v10M3 8h10" fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" /></svg>
								<RichText { ...RT } tagName="span" value={ attributes.addAnotherLabel } onChange={ set( 'addAnotherLabel' ) } aria-label={ __( 'Add another drink label', 'barista-orders' ) } />
							</div>
						</div>

						<div className="barista-order__section">
							<Head value={ attributes.arrivalLabel } onChange={ set( 'arrivalLabel' ) } isRequired { ...tags } />
							<RichText
								{ ...RT }
								tagName="p"
								className="barista-order__hint"
								value={ attributes.arrivalHint }
								onChange={ set( 'arrivalHint' ) }
								placeholder={ __( 'Help text (optional)', 'barista-orders' ) }
								aria-label={ __( 'Pickup time help text', 'barista-orders' ) }
							/>
							{ /* As customers first see it: nothing picked. − and + appear under the times once one is chosen. */ }
							<div className="barista-order__times">
								<div className="barista-order__later-times" style={ { '--barista-later-cols': minutes.length <= 4 ? minutes.length : 3 } }>
									{ minutes.map( ( m ) => ( inTpl.includes( '%d' ) ? inTpl.replace( '%d', m ) : String( m ) ) ).map( ( text, i ) => (
										<div className="barista-order__time" key={ text + i }>
											<span>{ text }</span>
										</div>
									) ) }
								</div>
								<div className="barista-order__time barista-order__time--asap">
									<span>{ plain( 'arrivalNowLabel', 'ASAP' ) }</span>
								</div>
							</div>
							<span className="barista-order__exact-link">{ plain( 'arrivalLaterLabel', 'Pick an exact time' ) }</span>
						</div>

						<div className="barista-order__section">
							<Head value={ attributes.nameLabel } onChange={ set( 'nameLabel' ) } isRequired={ required.name } { ...tags } />
							<input className="barista-order__control" type="text" disabled />
						</div>

						<div className="barista-order__bar barista-order__bar--preview">
							<div className="barista-order__submit">
								<RichText { ...RT } tagName="span" className="barista-order__submit-label" value={ attributes.submitLabel } onChange={ set( 'submitLabel' ) } aria-label={ __( 'Place order button label', 'barista-orders' ) } />
								<span className="barista-order__summary">{ __( '1 drink', 'barista-orders' ) }</span>
							</div>
						</div>
					</div>
				</div>
			</div>
		</>
	);
}
