import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls, RichText, PanelColorSettings } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { decodeEntities } from '@wordpress/html-entities';
import { escapeHTML } from '@wordpress/escape-html';

import './editor.scss';

const RT = { allowedFormats: [], withoutInteractiveFormatting: true, disableLineBreaks: true };

const SAMPLE = {
	new: [
		{ time: '10:45 AM', due: 'in 8 min', name: 'Sam', meta: 'K7Q2 · 3 drinks · placed 2 min ago', drinks: [ { qty: 2, drink: 'Latte', temp: 'iced', mods: 'Oat · Vanilla Syrup', note: 'Extra shot please' }, { drink: 'Americano', temp: 'hot' } ] },
	],
	in_progress: [ { time: '10:40 AM', due: 'in 3 min', name: 'Priya', meta: 'M4TX · 1 drink · placed 6 min ago', drinks: [ { drink: 'London Fog', temp: 'hot', mods: 'Whole' } ] } ],
	complete: [ { time: '10:30 AM', due: 'Complete', name: 'Alex', meta: 'R9PD · 1 drink · placed 18 min ago', drinks: [ { drink: 'Latte', temp: 'iced', mods: '2%' } ] } ],
};

const LABELS = [
	[ 'startLabel', __( '"Start" button', 'barista-orders' ) ],
	[ 'completeLabel', __( '"Complete" button', 'barista-orders' ) ],
	[ 'reopenLabel', __( '"Reopen" button', 'barista-orders' ) ],
	[ 'cancelLabel', __( '"Cancel order" button', 'barista-orders' ) ],
	[ 'undoLabel', __( '"Undo" button', 'barista-orders' ) ],
	[ 'emptyLabel', __( 'Empty column text', 'barista-orders' ) ],
	[ 'soundLabel', __( 'Sound button', 'barista-orders' ) ],
	[ 'awakeLabel', __( 'Keep-screen-on button', 'barista-orders' ) ],
	[ 'fullscreenLabel', __( 'Full-screen button', 'barista-orders' ) ],
	[ 'icedWord', __( 'Iced tag', 'barista-orders' ) ],
	[ 'hotWord', __( 'Hot tag', 'barista-orders' ) ],
	[ 'noteLabel', __( 'Note prefix', 'barista-orders' ) ],
	[ 'searchLabel', __( 'Search placeholder', 'barista-orders' ) ],
	[ 'sortLabel', __( 'Sort label', 'barista-orders' ) ],
	[ 'sortPickupLabel', __( 'Sort: pickup time', 'barista-orders' ) ],
	[ 'sortPlacedLabel', __( 'Sort: order placed', 'barista-orders' ) ],
	[ 'sortNameLabel', __( 'Sort: name', 'barista-orders' ) ],
	[ 'allDrinksLabel', __( '"All drinks" chip', 'barista-orders' ) ],
	[ 'clearFiltersLabel', __( '"Clear filters" link', 'barista-orders' ) ],
	[ 'noMatchesLabel', __( 'No matching orders text', 'barista-orders' ) ],
];

export default function Edit( { attributes, setAttributes } ) {
	const { accentColor, accentTextColor } = attributes;
	const style = {};
	if ( accentColor ) {
		style[ '--barista-accent' ] = accentColor;
	}
	if ( accentTextColor ) {
		style[ '--barista-on-accent' ] = accentTextColor;
	}
	const blockProps = useBlockProps( { className: 'barista-queue', style } );

	const hasPassword = useSelect( ( select ) => !! select( editorStore ).getEditedPostAttribute( 'password' ), [] );

	const set = ( key ) => ( value ) => setAttributes( { [ key ]: value } );
	const plain = ( key ) => decodeEntities( attributes[ key ] || '' );
	const setPlain = ( key ) => ( value ) => setAttributes( { [ key ]: escapeHTML( value ) } );

	const columns = [
		[ 'new', 'statusNew', attributes.startLabel ],
		[ 'in_progress', 'statusInProgress', attributes.completeLabel ],
		[ 'complete', 'statusComplete', attributes.reopenLabel ],
	];

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Access', 'barista-orders' ) }>
					<p>
						{ hasPassword
							? __( 'This page is password protected. Share the password with your baristas.', 'barista-orders' )
							: __( 'Set this page to "Password protected" (Status & visibility) so baristas can open it with a password. Administrators can always see the queue.', 'barista-orders' ) }
					</p>
				</PanelBody>
				<PanelBody title={ __( 'Labels', 'barista-orders' ) } initialOpen={ false }>
					<p className="components-base-control__help">
						{ __( 'Click a column title on the preview to rename it.', 'barista-orders' ) }
					</p>
					{ LABELS.map( ( [ key, label ] ) => (
						<TextControl
							key={ key }
							label={ label }
							value={ plain( key ) }
							onChange={ setPlain( key ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
					) ) }
				</PanelBody>
			</InspectorControls>

			<InspectorControls group="styles">
				<PanelColorSettings
					title={ __( 'Accent', 'barista-orders' ) }
					initialOpen
					colorSettings={ [
						{ value: accentColor, onChange: set( 'accentColor' ), label: __( 'Buttons & highlights', 'barista-orders' ) },
						{ value: accentTextColor, onChange: set( 'accentTextColor' ), label: __( 'Text on accent', 'barista-orders' ) },
					] }
				>
					<p className="components-base-control__help">
						{ __( 'Leave empty to match your theme\'s buttons.', 'barista-orders' ) }
					</p>
				</PanelColorSettings>
			</InspectorControls>

			<div { ...blockProps }>
				{ ! hasPassword && (
					<p className="barista-queue__notice">
						{ __( 'Preview with sample orders. Set this page to "Password protected" before sharing it.', 'barista-orders' ) }
					</p>
				) }

				<div className="barista-queue__bar">
					<span className="barista-queue__state" role="presentation">
						{ [ [ 'open', __( 'Open', 'barista-orders' ) ], [ 'break', __( 'Break', 'barista-orders' ) ], [ 'closed', __( 'Closed', 'barista-orders' ) ] ].map( ( [ value, text ] ) => (
							<span key={ value } className="barista-queue__state-option" data-set-state={ value } aria-pressed={ value === 'open' ? 'true' : 'false' }>
								<span className="barista-queue__state-dot" aria-hidden="true" />
								{ text }
							</span>
						) ) }
					</span>
					<div className="barista-queue__tools">
						<span className="barista-queue__tool">{ plain( 'soundLabel' ) || 'Sound' }</span>
						<span className="barista-queue__tool">{ plain( 'awakeLabel' ) || 'Keep screen on' }</span>
						<span className="barista-queue__tool">{ plain( 'fullscreenLabel' ) || 'Full screen' }</span>
					</div>
				</div>

				<div className="barista-queue__filters">
					<span className="barista-queue__search-toggle" title={ plain( 'searchLabel' ) || 'Search name or order code' }>
						<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true"><circle cx="9" cy="9" r="5.5" fill="none" stroke="currentColor" strokeWidth="1.75" /><path d="M13.2 13.2L17 17" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" /></svg>
					</span>
					<div className="barista-queue__chips">
						{ [ [ plain( 'allDrinksLabel' ) || 'All drinks', 4, true ], [ 'Latte', 2 ], [ 'Americano', 1 ], [ 'London Fog', 1 ] ].map( ( [ text, n, on ] ) => (
							<span className="barista-queue__chip" aria-pressed={ on ? 'true' : 'false' } key={ text }>
								<span>{ text }</span>
								<span className="barista-queue__chip-count">{ n }</span>
							</span>
						) ) }
					</div>
					<div className="barista-queue__sort">
						<span>{ plain( 'sortLabel' ) || 'Sort' }</span>
						<select disabled><option>{ plain( 'sortPickupLabel' ) || 'Pickup time' }</option></select>
					</div>
				</div>

				<div className="barista-queue__columns">
					{ columns.map( ( [ status, labelKey, action ] ) => (
						<section className="barista-queue__column" key={ status }>
							<h2 className="barista-queue__heading">
								<RichText { ...RT } tagName="span" value={ attributes[ labelKey ] } onChange={ set( labelKey ) } aria-label={ __( 'Column title', 'barista-orders' ) } />
								<span className="barista-queue__count">{ SAMPLE[ status ].length }</span>
							</h2>
							<ol className="barista-queue__list">
								{ SAMPLE[ status ].map( ( order ) => (
									<li className="barista-queue__card" data-status={ status } key={ order.name }>
										<div className="barista-queue__card-head">
											<div className="barista-queue__who">
												<strong className="barista-queue__name">{ order.name }</strong>
												<span className="barista-queue__meta">{ order.meta }</span>
											</div>
											<div className="barista-queue__time">
												<strong>{ order.time }</strong>
												<span className="barista-queue__due">{ status === 'complete' ? decodeEntities( attributes.statusComplete || 'Complete' ) : order.due }</span>
											</div>
										</div>
										<ol className="barista-queue__drinks">
											{ order.drinks.map( ( d ) => (
												<li className="barista-queue__drink" key={ d.drink }>
													<div className="barista-queue__drink-line">
														{ d.qty > 1 && <span className="barista-queue__qty">{ d.qty }×</span> }
														<strong className="barista-queue__drink-name">{ d.drink }</strong>
														<span className={ 'barista-queue__temp barista-queue__temp--' + d.temp }>
															{ d.temp === 'iced' ? plain( 'icedWord' ) || 'Iced' : plain( 'hotWord' ) || 'Hot' }
														</span>
													</div>
													{ d.mods && <div className="barista-queue__mods">{ d.mods }</div> }
													{ d.note && <div className="barista-queue__note" data-label={ plain( 'noteLabel' ) || 'Note' }>{ d.note }</div> }
												</li>
											) ) }
										</ol>
										<div className="barista-queue__actions">
											<span className={ 'barista-queue__go' + ( status === 'complete' ? ' is-quiet' : '' ) }>{ decodeEntities( action || '' ) }</span>
										</div>
									</li>
								) ) }
							</ol>
						</section>
					) ) }
				</div>
			</div>
		</>
	);
}
