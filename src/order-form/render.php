<?php
/**
 * Front-end markup for the Barista Order Form block.
 *
 * Layout follows the familiar ordering-app pattern: one section per question,
 * a Required/Optional tag that turns into a check once answered, full-width
 * option rows with the radio on the right, and a sticky order bar.
 *
 * @package BaristaOrders
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Inner content (unused).
 * @var WP_Block $block      Block instance.
 */

defined( 'ABSPATH' ) || exit;

$options  = Barista_Menu::lists();
$featured = Barista_Menu::featured_for_form();
$paused   = ! Barista_Orders::is_accepting();
$required = wp_parse_args(
	isset( $attributes['required'] ) && is_array( $attributes['required'] ) ? $attributes['required'] : array(),
	Barista_Orders::default_required()
);
$required['arrival'] = true; // Nothing is picked to start with; a pickup time must be chosen.
$required['iced']    = true; // Hot is picked to start with, so this always has a value too.
$uid                 = wp_unique_id( 'barista-order-' );

// Labels are stored as RichText HTML (plain text with entities). Allow only inline formatting.
$label = static function ( $key, $fallback = '' ) use ( $attributes ) {
	$value = isset( $attributes[ $key ] ) && '' !== $attributes[ $key ] ? (string) $attributes[ $key ] : $fallback;
	return wp_kses( $value, array( 'strong' => array(), 'em' => array(), 'br' => array() ) );
};
$plain = static function ( $key, $fallback = '' ) use ( $attributes ) {
	$value = isset( $attributes[ $key ] ) && '' !== $attributes[ $key ] ? (string) $attributes[ $key ] : $fallback;
	return html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' );
};
// Help text under a question. Unlike labels, an empty value is kept (not
// swapped for the default), so clearing it in the block settings hides it.
$hint     = static function ( $key, $fallback ) use ( $attributes ) {
	$value = isset( $attributes[ $key ] ) ? (string) $attributes[ $key ] : $fallback;
	return trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' ) );
};
$req_attr = static function ( $field ) use ( $required ) {
	return ! empty( $required[ $field ] ) ? ' required' : '';
};

$display     = isset( $attributes['choiceDisplay'] ) ? $attributes['choiceDisplay'] : 'auto';
$placeholder = $plain( 'selectPlaceholder' );
$none_label  = $plain( 'noneLabel', 'None' );

// Sold-out items stay on the menu, greyed out with this tag, but can't be picked.
$sold_out_text = $plain( 'soldOutLabel', 'Sold out' );
$is_out        = static function ( $category, $item ) use ( $options ) {
	return Barista_Menu::is_sold_out( $category, $item, $options );
};
$sold_out_tag  = static function () use ( $sold_out_text ) {
	echo '<span class="barista-order__sold-out">' . esc_html( $sold_out_text ) . '</span>';
};

/**
 * Section heading: title plus a Required/Optional tag. The tag swaps to a
 * check (via CSS :has) once the question is answered.
 */
$head = static function ( $field, $label_key, $for = '' ) use ( $label, $plain, $required ) {
	$is_required = ! empty( $required[ $field ] );
	$req_text    = $plain( 'requiredTag', 'Required' );
	$opt_text    = $plain( 'optionalTag', 'Optional' );
	$open        = $for ? '<label class="barista-order__head" for="' . esc_attr( $for ) . '">' : '<legend class="barista-order__head">';
	$close       = $for ? '</label>' : '</legend>';
	echo $open; // phpcs:ignore WordPress.Security.EscapeOutput
	?>
		<span class="barista-order__title"><?php echo $label( $label_key ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
		<span class="barista-order__tag barista-order__tag--<?php echo $is_required ? 'required' : 'optional'; ?>" data-required-text="<?php echo esc_attr( $req_text ); ?>" data-optional-text="<?php echo esc_attr( $opt_text ); ?>">
			<span class="barista-order__tag-text"><?php echo esc_html( $is_required ? $req_text : $opt_text ); ?></span>
			<svg class="barista-order__tag-check" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
		</span>
	<?php
	echo $close; // phpcs:ignore WordPress.Security.EscapeOutput
};

/**
 * A question with menu choices: option rows, a dropdown for long lists, or a
 * text box when no options have been fetched yet.
 */
$change_label   = $plain( 'customizeLabel', 'Change' );

/**
 * How much of the sweetener: − 2 +, under the sweetener question. view.js
 * shows it for sweeteners with a unit (Barista → Menu) and fills in the
 * unit and limits; the hidden input is what's ordered.
 */
$amount_row = static function () use ( $options, $uid ) {
	if ( ! $options['syrup_amounts'] ) {
		return;
	}
	?>
	<div class="barista-order__amount" data-amount role="group" aria-labelledby="<?php echo esc_attr( $uid ); ?>-amount-label" hidden>
		<span class="barista-order__amount-label" id="<?php echo esc_attr( $uid ); ?>-amount-label" data-amount-label></span>
		<span class="barista-order__stepper">
			<button type="button" class="barista-order__step-btn" data-amount-step="-1" aria-label="<?php esc_attr_e( 'Less', 'barista-orders' ); ?>">
				<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3.5 8h9" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
			</button>
			<output class="barista-order__amount-value" data-amount-value aria-live="polite"></output>
			<button type="button" class="barista-order__step-btn" data-amount-step="1" aria-label="<?php esc_attr_e( 'More', 'barista-orders' ); ?>">
				<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3.5 8h9M8 3.5v9" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
			</button>
		</span>
		<input type="hidden" name="syrup_amount" value="" />
	</div>
	<?php
};

// Questions with a line of help under the heading, e.g. "Our syrups are made in house."
$choice_hints = array( 'syrup' => 'syrupHint' );

$choice_section = static function ( $field, $list, $label_key ) use ( $options, $uid, $head, $hint, $choice_hints, $req_attr, $required, $display, $placeholder, $none_label, $featured, $change_label, $amount_row, $is_out, $sold_out_tag, $sold_out_text ) {
	$id          = $uid . '-' . $field;
	$help        = isset( $choice_hints[ $field ] ) ? $hint( $choice_hints[ $field ], '' ) : '';
	$described   = ( '' !== $help ? $id . '-hint ' : '' ) . $id . '-error';
	$help_line   = static function () use ( $help, $id ) {
		if ( '' !== $help ) {
			echo '<p class="barista-order__hint" id="' . esc_attr( $id . '-hint' ) . '">' . esc_html( $help ) . '</p>';
		}
	};
	$items       = isset( $options[ $list ] ) ? array_values( (array) $options[ $list ] ) : array();
	$is_required = ! empty( $required[ $field ] );
	$as_rows     = 'buttons' === $display || ( 'auto' === $display && count( $items ) <= 8 );
	$first_open  = null; // The first item that isn't sold out carries the required attribute.
	foreach ( $items as $i => $item ) {
		if ( ! $is_out( $field, $item ) ) {
			$first_open = $i;
			break;
		}
	}
	// Featured drinks fill in the drink and syrup, so those questions can fold
	// down to "what you've got" plus a Change button.
	$collapsible = $featured && $items && in_array( $field, array( 'drink', 'syrup' ), true );
	$chosen      = static function ( $controls ) use ( $collapsible, $field, $change_label ) {
		if ( ! $collapsible ) {
			return;
		}
		?>
		<div class="barista-order__chosen" data-chosen hidden>
			<span class="barista-order__chosen-value" data-chosen-value></span>
			<button type="button" class="barista-order__edit barista-order__change" data-action="customize" data-customize="<?php echo esc_attr( $field ); ?>" aria-controls="<?php echo esc_attr( $controls ); ?>" aria-expanded="true"><?php echo esc_html( $change_label ); ?></button>
		</div>
		<?php
	};

	if ( $items && $as_rows ) :
		?>
		<fieldset class="barista-order__section" data-field="<?php echo esc_attr( $field ); ?>" aria-describedby="<?php echo esc_attr( $described ); ?>">
			<?php $head( $field, $label_key ); ?>
			<?php $help_line(); ?>
			<?php $chosen( $id . '-options' ); ?>
			<div class="barista-order__options" id="<?php echo esc_attr( $id ); ?>-options">
				<?php if ( ! $is_required ) : ?>
					<label class="barista-order__option barista-order__option--none">
						<span class="barista-order__option-text"><?php echo esc_html( $none_label ); ?></span>
						<input class="barista-order__radio" type="radio" name="<?php echo esc_attr( $field ); ?>" value="" checked />
					</label>
				<?php endif; ?>
				<?php foreach ( $items as $i => $item ) : ?>
					<?php $out = $is_out( $field, $item ); ?>
					<label class="barista-order__option<?php echo $out ? ' is-sold-out' : ''; ?>">
						<span class="barista-order__option-text"><?php echo esc_html( $item ); ?></span>
						<?php if ( $out ) { $sold_out_tag(); } ?>
						<input class="barista-order__radio" type="radio" name="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( $item ); ?>"<?php echo $out ? ' disabled' : ( $first_open === $i ? $req_attr( $field ) : '' ); // phpcs:ignore WordPress.Security.EscapeOutput ?> />
					</label>
				<?php endforeach; ?>
			</div>
			<?php if ( 'syrup' === $field ) { $amount_row(); } ?>
			<p class="barista-order__error" id="<?php echo esc_attr( $id ); ?>-error" hidden></p>
		</fieldset>
		<?php
		return;
	endif;
	?>
	<div class="barista-order__section" data-field="<?php echo esc_attr( $field ); ?>">
		<?php $head( $field, $label_key, $id ); ?>
		<?php $help_line(); ?>
		<?php $chosen( $id ); ?>
		<?php if ( $items ) : ?>
			<select class="barista-order__control" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $field ); ?>" aria-describedby="<?php echo esc_attr( $described ); ?>"<?php echo $req_attr( $field ); // phpcs:ignore WordPress.Security.EscapeOutput ?>>
				<option value=""><?php echo esc_html( $is_required ? $placeholder : ( '' !== $placeholder ? $placeholder : $none_label ) ); ?></option>
				<?php foreach ( $items as $item ) : ?>
					<?php $out = $is_out( $field, $item ); ?>
					<option value="<?php echo esc_attr( $item ); ?>"<?php echo $out ? ' disabled' : ''; ?>><?php echo esc_html( $out ? $item . ' (' . $sold_out_text . ')' : $item ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php if ( 'syrup' === $field ) { $amount_row(); } ?>
		<?php else : ?>
			<input class="barista-order__control" type="text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $field ); ?>" maxlength="200" aria-describedby="<?php echo esc_attr( $described ); ?>"<?php echo $req_attr( $field ); // phpcs:ignore WordPress.Security.EscapeOutput ?> />
		<?php endif; ?>
		<p class="barista-order__error" id="<?php echo esc_attr( $id ); ?>-error" hidden></p>
	</div>
	<?php
};

// Quick arrival choices, e.g. "5,10,15" → In 5 min, In 10 min, In 15 min.
$minutes = array_values(
	array_filter(
		array_map( 'absint', explode( ',', isset( $attributes['arrivalMinutes'] ) ? (string) $attributes['arrivalMinutes'] : '15,30,45' ) ),
		static function ( $m ) {
			return $m > 0 && $m <= 240;
		}
	)
);
$minutes = array_slice( array_unique( $minutes ), 0, 5 );
// Hide quick picks sooner than the bar's earliest pickup (Barista → Settings).
// If that leaves none, offer the earliest time itself, on a 5-minute mark.
$min_lead = (int) Barista_Admin::setting( 'min_lead' );
$minutes  = array_values(
	array_filter(
		$minutes,
		static function ( $m ) use ( $min_lead ) {
			return $m >= $min_lead;
		}
	)
);
if ( ! $minutes ) {
	$minutes = array( min( 240, max( 5, (int) ceil( $min_lead / 5 ) * 5 ) ) );
}
$in_tpl = $plain( 'arrivalInLabel', 'In %d min' );

// Admin overrides for the accent colour and corner radius. Defaults come from the theme.
$safe_color = static function ( $value ) {
	$value = trim( (string) $value );
	if ( sanitize_hex_color( $value ) ) {
		return $value;
	}
	// Theme palette references, e.g. var(--wp--preset--color--accent-1).
	return preg_match( '/^var\(--wp--preset--color--[a-z0-9-]+\)$/', $value ) ? $value : '';
};
$style = array();
if ( ! empty( $attributes['accentColor'] ) && $safe_color( $attributes['accentColor'] ) ) {
	$style[] = '--barista-accent:' . $safe_color( $attributes['accentColor'] );
}
if ( ! empty( $attributes['accentTextColor'] ) && $safe_color( $attributes['accentTextColor'] ) ) {
	$style[] = '--barista-on-accent:' . $safe_color( $attributes['accentTextColor'] );
}
if ( ! empty( $attributes['liveColor'] ) && $safe_color( $attributes['liveColor'] ) ) {
	$style[] = '--barista-live:' . $safe_color( $attributes['liveColor'] );
}
if ( isset( $attributes['radius'] ) && is_numeric( $attributes['radius'] ) ) {
	$style[] = '--barista-radius:' . min( 32, absint( $attributes['radius'] ) ) . 'px';
}
$style = implode( ';', $style );

$wrapper = get_block_wrapper_attributes(
	array_filter(
		array(
			'class' => 'barista-order' . ( $paused ? ' is-paused' : '' ),
			'style' => $style,
		)
	)
);
?>
<div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
	<?php // The "open" status line's paused state: same dot and status text, grown into a card with the message. ?>
	<?php $order_state = Barista_Orders::state(); ?>
	<div class="barista-order__paused" role="status" data-state="<?php echo esc_attr( $order_state ); ?>"<?php echo $paused ? '' : ' hidden'; ?>>
		<p class="barista-order__open barista-order__paused-status">
			<span class="barista-order__open-dot" aria-hidden="true"></span>
			<span data-paused-label><?php echo esc_html( Barista_Admin::state_label( 'open' === $order_state ? 'break' : $order_state ) ); ?></span>
		</p>
		<p class="barista-order__paused-message" data-paused-message><?php echo esc_html( Barista_Admin::paused_message( 'open' === $order_state ? 'break' : $order_state ) ); ?></p>
	</div>

	<?php // While paused the menu stays visible but frozen (inert), under the notice above. ?>
	<form class="barista-order__form" novalidate data-step="build"<?php echo $paused ? ' inert' : ''; ?>
		data-endpoint="<?php echo esc_url( rest_url( 'barista/v1/order' ) ); ?>"
		data-status-endpoint="<?php echo esc_url( rest_url( 'barista/v1/status' ) ); ?>"
		data-order-endpoint="<?php echo esc_url( rest_url( 'barista/v1/order/' ) ); ?>"
		data-required="<?php echo esc_attr( wp_json_encode( $required ) ); ?>"
		data-sold-out-label="<?php echo esc_attr( $sold_out_text ); ?>"
		data-drink-options="<?php echo esc_attr( wp_json_encode( (object) $options['drink_options'] ) ); ?>"
		data-syrup-amounts="<?php echo esc_attr( wp_json_encode( (object) $options['syrup_amounts'] ) ); ?>"
		data-iced-word="<?php echo esc_attr( $plain( 'summaryIced', 'Iced' ) ); ?>"
		<?php /* translators: %s: an extra a featured drink comes with, taken off ("No Whipped Cream"). */ ?>
		data-without-word="<?php echo esc_attr( __( 'No %s', 'barista-orders' ) ); ?>"
		data-remove-label="<?php echo esc_attr( $plain( 'removeLabel', 'Remove' ) ); ?>"
		data-order-label="<?php echo esc_attr( $plain( 'orderIdLabel', 'Order' ) ); ?>"
		data-show-code="<?php echo Barista_Admin::setting( 'show_code_customer' ) ? '1' : '0'; ?>"
		data-edit-label="<?php echo esc_attr( $plain( 'editLabel', 'Edit' ) ); ?>"
		data-add-label="<?php echo esc_attr( $plain( 'addLabel', 'Add to order' ) ); ?>"
		data-update-label="<?php echo esc_attr( $plain( 'updateLabel', 'Update drink' ) ); ?>"
		data-clear-label="<?php echo esc_attr( $plain( 'clearLabel', 'Clear' ) ); ?>"
		<?php /* translators: %s: the drink that was just cleared from the form ("Iced Vanilla Latte"). */ ?>
		data-cleared-text="<?php echo esc_attr( __( '%s cleared.', 'barista-orders' ) ); ?>"
		data-change-label="<?php echo esc_attr( $change_label ); ?>"
		data-asap-label="<?php echo esc_attr( $plain( 'arrivalNowLabel', 'ASAP' ) ); ?>"
		data-min-lead="<?php echo (int) $min_lead; ?>"
		data-ready-in="<?php echo esc_attr( $plain( 'arrivalReadyIn', 'ready in ~%d min' ) ); ?>"
		data-pickup-word="<?php echo esc_attr( $plain( 'pickupWord', 'Pickup:' ) ); ?>"
		data-reorder-label="<?php echo esc_attr( $plain( 'reorderLabel', 'Add' ) ); ?>"
		data-reorder-all-label="<?php echo esc_attr( $plain( 'reorderAllLabel', 'Add all' ) ); ?>"
		data-ready-title="<?php echo esc_attr( $plain( 'statusReady', 'Ready' ) . '!' ); ?>">

		<?php // Live "we're open" line; view.js re-checks it and turns it to paused if ordering stops. ?>
		<div class="barista-order__topline">
			<?php // Wording for all three states lives in Barista → Settings. ?>
			<p class="barista-order__open" data-open-status role="status">
				<span class="barista-order__open-dot" aria-hidden="true"></span>
				<span data-open-label><?php echo esc_html( Barista_Admin::state_label( 'open' ) ); ?></span>
			</p>
			<?php // Shown by view.js when this device has placed orders before. ?>
			<button type="button" class="barista-order__history-toggle" data-action="history" aria-expanded="false" aria-controls="<?php echo esc_attr( $uid ); ?>-history" hidden>
				<svg viewBox="0 0 16 16" width="15" height="15" aria-hidden="true" focusable="false"><path d="M2.5 8a5.5 5.5 0 1 0 1.6-3.9M2.5 2.5v2.6h2.6M8 5v3.2l2.2 1.4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
				<span><?php echo esc_html( $plain( 'pastOrdersLabel', 'Past orders' ) ); ?></span>
			</button>
		</div>

		<section class="barista-order__section barista-order__history" id="<?php echo esc_attr( $uid ); ?>-history" data-history hidden aria-labelledby="<?php echo esc_attr( $uid ); ?>-history-title">
			<div class="barista-order__head">
				<h3 class="barista-order__title" id="<?php echo esc_attr( $uid ); ?>-history-title" tabindex="-1"><?php echo esc_html( $plain( 'pastOrdersLabel', 'Past orders' ) ); ?></h3>
				<button type="button" class="barista-order__edit" data-action="history-close"><?php esc_html_e( 'Close', 'barista-orders' ); ?></button>
			</div>
			<ol class="barista-order__past" data-history-list></ol>
			<p class="barista-order__history-note">
				<span><?php esc_html_e( 'Saved on this device only.', 'barista-orders' ); ?></span>
				<button type="button" class="barista-order__edit" data-action="history-clear"><?php esc_html_e( 'Clear', 'barista-orders' ); ?></button>
			</p>
			<p class="barista-order__notice" data-history-notice role="status" hidden></p>
		</section>

		<?php // ── Step 1: build a drink ─────────────────────────── ?>
		<div class="barista-order__step" data-step-panel="build">
			<?php // Returning customers: their last order's drinks, one tap each. Filled by view.js. ?>
			<section class="barista-order__section barista-order__again-row" data-again hidden aria-labelledby="<?php echo esc_attr( $uid ); ?>-again-title">
				<div class="barista-order__head">
					<h3 class="barista-order__title" id="<?php echo esc_attr( $uid ); ?>-again-title"><?php echo esc_html( $plain( 'orderAgainLabel', 'Order again' ) ); ?></h3>
				</div>
				<div class="barista-order__again-list" data-again-list></div>
			</section>
			<?php if ( $featured ) : ?>
				<?php
				// Featured drinks, grouped under their Group heading (ungrouped first).
				$groups = array();
				foreach ( $featured as $f ) {
					$groups[ $f['group'] ][] = $f;
				}
				if ( isset( $groups[''] ) ) {
					$groups = array( '' => $groups[''] ) + $groups;
				}
				?>
				<fieldset class="barista-order__section barista-order__featured" data-field="featured">
					<legend class="barista-order__head">
						<span class="barista-order__title"><?php echo $label( 'featuredLabel', 'Featured' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					</legend>
					<?php foreach ( $groups as $group => $items ) : ?>
						<?php if ( '' !== $group && count( $groups ) > 1 ) : ?>
							<p class="barista-order__group"><?php echo esc_html( $group ); ?></p>
						<?php endif; ?>
						<div class="barista-order__cards">
							<?php foreach ( $items as $f ) : ?>
								<?php
								// A sold-out extra comes off: the drink is still made, without it.
								$card_extras = array_values(
									array_filter(
										$f['extras'],
										static function ( $extra ) use ( $is_out ) {
											return ! $is_out( 'extra', $extra );
										}
									)
								);
								?>
								<label class="barista-order__card<?php echo $f['sold_out'] ? ' is-sold-out' : ''; ?>">
									<input class="barista-order__card-input" type="radio" name="featured" value="<?php echo esc_attr( $f['label'] ); ?>"
										data-drink="<?php echo esc_attr( $f['drink'] ); ?>"
										data-syrup="<?php echo esc_attr( $f['syrup'] ); ?>"
										data-syrup-amount="<?php echo (int) $f['syrup_amount']; ?>"
										data-milk="<?php echo esc_attr( $f['milk'] ); ?>"
										data-extras="<?php echo esc_attr( wp_json_encode( $card_extras ) ); ?>"
										data-all-extras="<?php echo esc_attr( wp_json_encode( array_values( $f['extras'] ) ) ); ?>"<?php echo $f['needs_milk'] ? ' data-needs-milk="1"' : ''; ?><?php echo $f['sold_out'] ? ' disabled' : ''; ?> />
									<span class="barista-order__card-name"><?php echo esc_html( $f['label'] ); ?></span>
									<?php if ( $f['sold_out'] ) { $sold_out_tag(); } ?>
									<?php
									$card_parts = array_merge(
										array( $f['drink'], Barista_Menu::syrup_text( $f['syrup'], Barista_Menu::measure_text( $f['syrup_amount'], Barista_Menu::syrup_amount_for( $f['syrup'], $options ) ) ), $f['milk'] ),
										array_map(
											static function ( $extra ) {
												return '+ ' . $extra;
											},
											$card_extras
										)
									);
									?>
									<span class="barista-order__card-desc"><?php echo esc_html( '' !== $f['description'] ? $f['description'] : implode( ' · ', array_filter( $card_parts ) ) ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					<?php endforeach; ?>
				</fieldset>
				<?php // Once a featured drink is picked, the questions below finish that drink rather than start a new one. ?>
				<p class="barista-order__divider" data-divider data-build-text="<?php echo esc_attr( $plain( 'featuredHint', 'Or build your own' ) ); ?>" data-custom-text="<?php echo esc_attr( $plain( 'customizeHeading', 'Customize your drink' ) ); ?>"><span data-divider-text><?php echo esc_html( $plain( 'featuredHint', 'Or build your own' ) ); ?></span></p>
			<?php endif; ?>
			<?php $choice_section( 'drink', 'drinks', 'drinkLabel' ); ?>

			<fieldset class="barista-order__section" data-field="iced" aria-describedby="<?php echo esc_attr( $uid ); ?>-iced-error">
				<?php $head( 'iced', 'icedLabel' ); ?>
				<div class="barista-order__segmented">
					<label class="barista-order__segment">
						<input type="radio" name="iced" value="no" checked<?php echo $req_attr( 'iced' ); // phpcs:ignore WordPress.Security.EscapeOutput ?> />
						<span><?php echo $label( 'icedNoLabel', 'Hot' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					</label>
					<label class="barista-order__segment">
						<input type="radio" name="iced" value="yes" />
						<span><?php echo $label( 'icedYesLabel', 'Iced' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					</label>
				</div>
				<p class="barista-order__error" id="<?php echo esc_attr( $uid ); ?>-iced-error" hidden></p>
			</fieldset>

			<?php $choice_section( 'milk', 'milks', 'milkLabel' ); ?>
			<?php $choice_section( 'syrup', 'syrups', 'syrupLabel' ); ?>

			<?php if ( $options['extras'] ) : ?>
				<?php // Tick any number. Each drink shows only its own extras; view.js hides the rest (and the section, when a drink has none). ?>
				<fieldset class="barista-order__section" data-field="extras" hidden>
					<?php $head( 'extras', 'extrasLabel' ); ?>
					<div class="barista-order__options">
						<?php foreach ( $options['extras'] as $extra ) : ?>
							<?php $out = $is_out( 'extra', $extra ); ?>
							<label class="barista-order__option<?php echo $out ? ' is-sold-out' : ''; ?>" data-extra="<?php echo esc_attr( $extra ); ?>">
								<span class="barista-order__option-text"><?php echo esc_html( $extra ); ?></span>
								<?php if ( $out ) { $sold_out_tag(); } ?>
								<input class="barista-order__radio barista-order__check" type="checkbox" name="extras" value="<?php echo esc_attr( $extra ); ?>"<?php echo $out ? ' disabled' : ''; ?> />
							</label>
						<?php endforeach; ?>
					</div>
				</fieldset>
			<?php endif; ?>

			<div class="barista-order__section" data-field="note">
				<?php $head( 'note', 'noteLabel', $uid . '-note' ); ?>
				<?php
				// Help under the question: allergies and dietary needs belong here.
				$note_hint = $hint( 'noteHint', 'Let us know about any allergies or dietary needs.' );
				$note_desc = $uid . '-note-error';
				?>
				<?php if ( '' !== trim( $note_hint ) ) : ?>
					<?php $note_desc = $uid . '-note-hint ' . $note_desc; ?>
					<p class="barista-order__hint" id="<?php echo esc_attr( $uid ); ?>-note-hint"><?php echo esc_html( $note_hint ); ?></p>
				<?php endif; ?>
				<textarea class="barista-order__control" id="<?php echo esc_attr( $uid ); ?>-note" name="note" rows="2" maxlength="500" aria-describedby="<?php echo esc_attr( $note_desc ); ?>"<?php echo $req_attr( 'note' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>></textarea>
				<p class="barista-order__error" id="<?php echo esc_attr( $uid ); ?>-note-error" hidden></p>
			</div>

			<div class="barista-order__bar">
				<?php // "Vanilla Latte cleared. Undo", for a few seconds after Clear is tapped. ?>
				<div class="barista-order__undo" data-undo hidden>
					<span role="status" data-undo-text></span>
					<button type="button" class="barista-order__edit" data-action="undo-clear"><?php esc_html_e( 'Undo', 'barista-orders' ); ?></button>
				</div>
				<?php // Empties the drink being built. Shown by view.js once a drink is picked. ?>
				<button type="button" class="barista-order__clear" data-action="clear" hidden>
					<svg viewBox="0 0 16 16" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 4.5h10M6.5 4.5V3h3v1.5M4.5 4.5l.6 8.5h5.8l.6-8.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
					<span><?php echo esc_html( $plain( 'clearLabel', 'Clear' ) ); ?></span>
				</button>
				<button type="button" class="barista-order__view-cart" data-action="view-cart" hidden>
					<span><?php echo $label( 'cartTitle', 'Your order' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="barista-order__count" data-cart-count>0</span>
				</button>
				<button type="button" class="barista-order__submit" data-action="add">
					<span class="barista-order__submit-label"><?php echo $label( 'addLabel', 'Add to order' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="barista-order__summary" data-summary hidden></span>
				</button>
			</div>
		</div>

		<?php // ── Step 2: your order, pickup time, name ─────────── ?>
		<div class="barista-order__step" data-step-panel="checkout" hidden>
			<section class="barista-order__section barista-order__cart" aria-labelledby="<?php echo esc_attr( $uid ); ?>-cart-title">
				<div class="barista-order__head">
					<h3 class="barista-order__title" id="<?php echo esc_attr( $uid ); ?>-cart-title" tabindex="-1"><?php echo $label( 'cartTitle', 'Your order' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></h3>
					<span class="barista-order__tag" data-cart-count-tag></span>
				</div>
				<ul class="barista-order__lines" data-cart-lines></ul>
				<p class="barista-order__notice" data-cart-notice role="status" hidden></p>
				<button type="button" class="barista-order__add-another" data-action="add-another">
					<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M8 3v10M3 8h10" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
					<span><?php echo $label( 'addAnotherLabel', 'Add another drink' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				</button>
			</section>

			<?php $arrival_hint = $hint( 'arrivalHint', 'On your way? Pick when you’ll arrive so your drink is fresh when you get here.' ); ?>
			<fieldset class="barista-order__section" data-field="arrival" aria-describedby="<?php echo esc_attr( ( '' !== trim( $arrival_hint ) ? $uid . '-arrival-hint ' : '' ) . $uid . '-arrival-error' ); ?>">
				<?php $head( 'arrival', 'arrivalLabel' ); ?>
				<?php if ( '' !== trim( $arrival_hint ) ) : ?>
					<p class="barista-order__hint" id="<?php echo esc_attr( $uid ); ?>-arrival-hint"><?php echo esc_html( $arrival_hint ); ?></p>
				<?php endif; ?>
				<?php
				// The later choices in an even grid, so none sits alone, then ASAP
				// on its own row (no clock time: it's "whenever it's ready").
				// Nothing is picked to start with, so the customer chooses.
				$later_count = count( $minutes );
				$later_cols  = $later_count <= 4 ? $later_count : 3;
				?>
				<div class="barista-order__times">
					<div class="barista-order__later-times" style="--barista-later-cols:<?php echo (int) $later_cols; ?>">
					<?php foreach ( $minutes as $m ) : ?>
						<label class="barista-order__time">
							<input type="radio" name="arrival_choice" value="<?php echo esc_attr( $m ); ?>" />
							<span><?php echo esc_html( sprintf( false !== strpos( $in_tpl, '%d' ) ? $in_tpl : '%d', $m ) ); ?><small data-arrival-time="<?php echo esc_attr( $m ); ?>"></small></span>
						</label>
					<?php endforeach; ?>
					</div>
					<?php // A quick pick sets the time; − and + nudge it 5 minutes either way. ?>
					<div class="barista-order__nudge" data-arrival-stepper hidden>
						<button type="button" class="barista-order__step-btn barista-order__nudge-btn" data-arrival-step="-1" aria-label="<?php esc_attr_e( '5 minutes earlier', 'barista-orders' ); ?>">
							<svg viewBox="0 0 16 16" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 8h10" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
						</button>
						<div class="barista-order__nudge-time" aria-hidden="true">
							<strong data-stepper-time></strong>
							<small data-stepper-in></small>
						</div>
						<button type="button" class="barista-order__step-btn barista-order__nudge-btn" data-arrival-step="1" aria-label="<?php esc_attr_e( '5 minutes later', 'barista-orders' ); ?>">
							<svg viewBox="0 0 16 16" width="18" height="18" aria-hidden="true" focusable="false"><path d="M8 3v10M3 8h10" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
						</button>
						<p class="barista-order__sr" aria-live="polite" data-stepper-live></p>
					</div>
					<label class="barista-order__time barista-order__time--asap">
						<input type="radio" name="arrival_choice" value="0" />
						<span><?php echo esc_html( $plain( 'arrivalNowLabel', 'ASAP' ) ); ?></span>
					</label>
				</div>
				<button type="button" class="barista-order__exact-link" data-arrival-exact><?php echo esc_html( $plain( 'arrivalLaterLabel', 'Pick an exact time' ) ); ?></button>
				<div class="barista-order__later" hidden>
					<label class="barista-order__sr" for="<?php echo esc_attr( $uid ); ?>-arrival"><?php echo $label( 'arrivalLabel' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
					<input class="barista-order__control" type="time" id="<?php echo esc_attr( $uid ); ?>-arrival" name="arrival_custom" />
				</div>
				<p class="barista-order__error" id="<?php echo esc_attr( $uid ); ?>-arrival-error" hidden></p>
			</fieldset>

			<div class="barista-order__section" data-field="name">
				<?php $head( 'name', 'nameLabel', $uid . '-name' ); ?>
				<input class="barista-order__control" type="text" id="<?php echo esc_attr( $uid ); ?>-name" name="name" maxlength="100" autocomplete="given-name" autocapitalize="words" enterkeyhint="send" aria-describedby="<?php echo esc_attr( $uid ); ?>-name-error"<?php echo $req_attr( 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput ?> />
				<p class="barista-order__error" id="<?php echo esc_attr( $uid ); ?>-name-error" hidden></p>
			</div>

			<div class="barista-order__bar">
				<p class="barista-order__status" role="alert" hidden></p>
				<button type="submit" class="barista-order__submit">
					<span class="barista-order__submit-label"><?php echo $label( 'submitLabel', 'Place Order' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="barista-order__summary" data-checkout-summary></span>
				</button>
			</div>
		</div>
	</form>

	<?php // ── Step 3: confirmation ──────────────────────────────── ?>
	<div class="barista-order__success" role="status" tabindex="-1" hidden>
		<svg class="barista-order__success-icon" viewBox="0 0 24 24" width="28" height="28" aria-hidden="true" focusable="false">
			<path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" />
		</svg>
		<?php $success_message = $label( 'successMessage' ); ?>
		<p class="barista-order__success-message" data-success-headline data-default="<?php echo esc_attr( $success_message ); ?>"><?php echo $success_message; // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
		<?php // The pickup ticket: whose order and its code, big enough to show at the counter. ?>
		<p class="barista-order__ticket" data-ticket hidden>
			<span class="barista-order__ticket-name" data-ticket-name></span>
			<span class="barista-order__ticket-code" data-ticket-code hidden></span>
		</p>
		<p class="barista-order__success-meta" data-success-meta></p>
		<ol class="barista-order__progress" data-progress aria-label="<?php esc_attr_e( 'Order status', 'barista-orders' ); ?>">
			<li data-progress-step="new"><span><?php echo esc_html( $plain( 'statusReceived', 'Received' ) ); ?></span></li>
			<?php // Only with new-order alerts on: a barista has seen (acknowledged) the order. ?>
			<li data-progress-step="accepted"<?php echo Barista_Admin::setting( 'alert_repeat' ) ? '' : ' hidden'; ?>><span><?php echo esc_html( $plain( 'statusAccepted', 'Accepted' ) ); ?></span></li>
			<li data-progress-step="in_progress"><span><?php echo esc_html( $plain( 'statusMaking', 'Preparing' ) ); ?></span></li>
			<li data-progress-step="complete"><span><?php echo esc_html( $plain( 'statusReady', 'Ready' ) ); ?></span></li>
		</ol>
		<?php // Orders with several drinks: how many are ready so far (the barista finishes them one by one). ?>
		<p class="barista-order__drinks-ready" data-drinks-ready hidden></p>
		<p class="barista-order__cancelled" data-cancelled hidden><?php echo esc_html( $plain( 'statusCancelled', 'This order was cancelled. Please check with the barista.' ) ); ?></p>
		<ul class="barista-order__success-lines" data-success-lines></ul>
		<button type="button" class="barista-order__again"><?php echo $label( 'againLabel', 'Place another order' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></button>
	</div>
</div>
