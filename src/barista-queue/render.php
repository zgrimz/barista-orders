<?php
/**
 * Barista Queue block: the live order queue.
 *
 * Only rendered for viewers who passed the page password (or are logged-in
 * baristas). The queue itself is drawn by view.js from GET /barista/v1/queue.
 *
 * @package BaristaOrders
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Inner content (unused).
 * @var WP_Block $block      Block instance.
 */

defined( 'ABSPATH' ) || exit;

$post = get_post();

// Queue data must never be served from a page cache.
if ( ! defined( 'DONOTCACHEPAGE' ) ) {
	define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
}

if ( ! Barista_Access::can_view_page( $post ) ) {
	if ( current_user_can( 'edit_post', $post ? $post->ID : 0 ) ) {
		echo '<div class="barista-queue__setup"><p><strong>' . esc_html__( 'Barista Queue', 'barista-orders' ) . '</strong><br />'
			. esc_html__( 'Set this page to "Password protected" (Page settings → Status & visibility) so baristas can open it with a password. Administrators can always see the queue.', 'barista-orders' )
			. '</p></div>';
	}
	return;
}

$plain = static function ( $key, $fallback ) use ( $attributes ) {
	$value = isset( $attributes[ $key ] ) && '' !== $attributes[ $key ] ? (string) $attributes[ $key ] : $fallback;
	return html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' );
};

// Order numbers can be turned off in Barista → Settings; search then covers names only.
$show_code    = (bool) Barista_Admin::setting( 'show_code_barista' );
$search_label = $plain( 'searchLabel', 'Search name or order code' );
if ( ! $show_code && 'Search name or order code' === $search_label ) {
	$search_label = __( 'Search name', 'barista-orders' );
}

$labels = array(
	'new'         => $plain( 'statusNew', 'Not started' ),
	// Phones show one working list (Not started and In progress together).
	'toMake'      => $plain( 'toMakeLabel', 'To make' ),
	'in_progress' => $plain( 'statusInProgress', 'In progress' ),
	'complete'    => $plain( 'statusComplete', 'Complete' ),
	'cancelled'   => __( 'Cancelled', 'barista-orders' ),
	'start'       => $plain( 'startLabel', 'Start' ),
	'finish'      => $plain( 'completeLabel', 'Complete' ),
	'reopen'      => $plain( 'reopenLabel', 'Reopen' ),
	'cancel'      => $plain( 'cancelLabel', 'Cancel order' ),
	'undo'        => $plain( 'undoLabel', 'Undo' ),
	'empty'       => $plain( 'emptyLabel', 'No orders here.' ),
	'iced'        => $plain( 'icedWord', 'Iced' ),
	'hot'         => $plain( 'hotWord', 'Hot' ),
	'allDrinks'   => $plain( 'allDrinksLabel', 'All drinks' ),
	'noMatches'   => $plain( 'noMatchesLabel', 'No orders match.' ),
	'note'        => $plain( 'noteLabel', 'Note' ),
	'asap'        => __( 'ASAP', 'barista-orders' ),
	'newOrder'    => __( 'New order', 'barista-orders' ),
	'gotIt'       => __( 'Got it', 'barista-orders' ),
	/* translators: %s: an extra a featured drink comes with, taken off ("No Whipped Cream"). */
	'without'     => __( 'No %s', 'barista-orders' ),
);

$style = array();
foreach ( array( 'accentColor' => '--barista-accent', 'accentTextColor' => '--barista-on-accent' ) as $attr => $var ) {
	$value = isset( $attributes[ $attr ] ) ? trim( (string) $attributes[ $attr ] ) : '';
	if ( $value && ( sanitize_hex_color( $value ) || preg_match( '/^var\(--wp--preset--color--[a-z0-9-]+\)$/', $value ) ) ) {
		$style[] = $var . ':' . $value;
	}
}

$wrapper = get_block_wrapper_attributes(
	array_filter(
		array(
			'class' => 'barista-queue',
			'style' => implode( ';', $style ),
		)
	)
);
$token   = Barista_Access::token_for( $post );
$nonce   = Barista_Access::user_can() ? wp_create_nonce( 'wp_rest' ) : '';
$columns = array( 'new', 'in_progress', 'complete' );
?>
<div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput ?>
	data-endpoint="<?php echo esc_url( rest_url( 'barista/v1/' ) ); ?>"
	data-token="<?php echo esc_attr( $token ); ?>"
	data-nonce="<?php echo esc_attr( $nonce ); ?>"
	data-labels="<?php echo esc_attr( wp_json_encode( $labels ) ); ?>"
	data-defaults="<?php echo esc_attr( wp_json_encode( Barista_Admin::queue_defaults() ) ); ?>"
	<?php $alert = Barista_Admin::alert_sound(); ?>
	data-sound-url="<?php echo esc_url( $alert ? $alert['url'] : '' ); ?>"
	data-sound-max="<?php echo (int) Barista_Admin::ALERT_MAX_SECONDS; ?>"
	data-asap-grace="<?php echo (int) Barista_Admin::setting( 'asap_grace' ); ?>"
	data-can-delete="<?php echo Barista_Admin::setting( 'barista_delete' ) ? '1' : '0'; ?>"
	data-show-code="<?php echo $show_code ? '1' : '0'; ?>"
	data-alert-every="<?php echo Barista_Admin::setting( 'alert_repeat' ) ? (int) Barista_Admin::setting( 'alert_every' ) : 0; ?>"
	data-tab="new">

	<div class="barista-queue__bar">
		<?php
		// Taking orders / on a break / closed. Customers' wording is in Barista → Settings.
		// On phones and tablets it folds to the current state; tapping opens all three.
		?>
		<div class="barista-queue__state-wrap" data-state-wrap>
		<div class="barista-queue__state" role="group" aria-label="<?php esc_attr_e( 'Ordering', 'barista-orders' ); ?>" data-state-control>
			<?php
			$state_short = array(
				'open'   => __( 'Open', 'barista-orders' ),
				'break'  => __( 'Break', 'barista-orders' ),
				'closed' => __( 'Closed', 'barista-orders' ),
			);
			$state_now   = Barista_Orders::state();
			?>
			<?php foreach ( $state_short as $value => $short ) : ?>
				<button type="button" data-set-state="<?php echo esc_attr( $value ); ?>" aria-pressed="<?php echo $state_now === $value ? 'true' : 'false'; ?>" title="<?php echo esc_attr( Barista_Admin::state_names()[ $value ] ); ?>">
					<span class="barista-queue__state-dot" aria-hidden="true"></span>
					<?php echo esc_html( $short ); ?>
					<svg class="barista-queue__state-chevron" viewBox="0 0 12 8" width="10" height="7" aria-hidden="true" focusable="false"><path d="M1 1.5l5 5 5-5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>
				</button>
			<?php endforeach; ?>
		</div>
		</div>
		<div class="barista-queue__tools">
			<?php // Select mode: tick orders, then archive or delete them from the bar at the bottom. ?>
			<button type="button" class="barista-queue__tool" aria-pressed="false" data-select-mode>
				<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><rect x="3" y="3" width="14" height="14" rx="3.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M6.75 10.25l2.25 2.25 4.25-4.75" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
				<span><?php esc_html_e( 'Select', 'barista-orders' ); ?></span>
			</button>
			<button type="button" class="barista-queue__tool" aria-pressed="false" data-sound title="<?php echo esc_attr( $plain( 'soundLabel', 'Sound' ) ); ?>">
				<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 8v4h3l4 3.5v-11L6 8H3z" fill="currentColor"/><path d="M13 7a4 4 0 010 6M15 5a7 7 0 010 10" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" data-sound-waves/></svg>
				<span><?php echo esc_html( $plain( 'soundLabel', 'Sound' ) ); ?></span>
			</button>
			<button type="button" class="barista-queue__tool" aria-pressed="false" data-awake hidden title="<?php echo esc_attr( $plain( 'awakeLabel', 'Keep screen on' ) ); ?>">
				<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><rect x="5" y="2" width="10" height="16" rx="2" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M8.5 15h3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
				<span><?php echo esc_html( $plain( 'awakeLabel', 'Keep screen on' ) ); ?></span>
			</button>
			<?php // Full screen: the queue fills the screen and the page itself no longer scrolls. ?>
			<button type="button" class="barista-queue__tool" aria-pressed="false" data-fullscreen title="<?php echo esc_attr( $plain( 'fullscreenLabel', 'Full screen' ) ); ?>">
				<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false">
					<path data-fs-enter d="M3.5 7.5v-4h4M12.5 3.5h4v4M16.5 12.5v4h-4M7.5 16.5h-4v-4" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>
					<path data-fs-exit d="M7.5 3.5v4h-4M16.5 7.5h-4v-4M12.5 16.5v-4h4M3.5 12.5h4v4" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>
				</svg>
				<span><?php echo esc_html( $plain( 'fullscreenLabel', 'Full screen' ) ); ?></span>
			</button>
		</div>
	</div>

	<?php // One line: search (folded to an icon until tapped), drink chips, sort. ?>
	<div class="barista-queue__filters" data-filters>
		<button type="button" class="barista-queue__search-toggle" data-search-toggle aria-expanded="false" aria-controls="bq-search" title="<?php echo esc_attr( $search_label ); ?>">
			<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><circle cx="9" cy="9" r="5.5" fill="none" stroke="currentColor" stroke-width="1.75"/><path d="M13.2 13.2L17 17" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
			<span class="barista-queue__sr"><?php echo esc_html( $search_label ); ?></span>
		</button>
		<label class="barista-queue__search">
			<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><circle cx="9" cy="9" r="5.5" fill="none" stroke="currentColor" stroke-width="1.75"/><path d="M13.2 13.2L17 17" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
			<span class="barista-queue__sr"><?php echo esc_html( $search_label ); ?></span>
			<input type="search" id="bq-search" data-filter-search autocomplete="off" enterkeyhint="search" placeholder="<?php echo esc_attr( $search_label ); ?>" />
		</label>
		<div class="barista-queue__chips" role="group" aria-label="<?php esc_attr_e( 'Filter by drink', 'barista-orders' ); ?>" data-drink-filter hidden></div>
		<label class="barista-queue__sort">
			<span><?php echo esc_html( $plain( 'sortLabel', 'Sort' ) ); ?></span>
			<select data-sort>
				<option value="pickup"><?php echo esc_html( $plain( 'sortPickupLabel', 'Pickup time' ) ); ?></option>
				<option value="placed"><?php echo esc_html( $plain( 'sortPlacedLabel', 'Order placed' ) ); ?></option>
				<option value="name"><?php echo esc_html( $plain( 'sortNameLabel', 'Name' ) ); ?></option>
			</select>
		</label>
	</div>
	<p class="barista-queue__filter-status" data-filter-status hidden>
		<span data-filter-summary></span>
		<button type="button" data-clear-filters><?php echo esc_html( $plain( 'clearFiltersLabel', 'Clear filters' ) ); ?></button>
	</p>

	<p class="barista-queue__alert" role="alert" hidden></p>

	<?php // Shown while sound is on but the browser is still waiting for a tap to allow it. ?>
	<button type="button" class="barista-queue__soundbar" data-sound-banner hidden>
		<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 8v4h3l4 3.5v-11L6 8H3z" fill="currentColor"/><path d="M13.5 8l4 4M17.5 8l-4 4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
		<span><?php echo esc_html( $plain( 'soundOffBanner', 'New-order sound is off until you tap. Tap here to turn it on.' ) ); ?></span>
	</button>

	<div class="barista-queue__tabs" role="tablist" aria-label="<?php esc_attr_e( 'Order status', 'barista-orders' ); ?>">
		<?php foreach ( $columns as $i => $status ) : ?>
			<button type="button" role="tab" class="barista-queue__tab" id="<?php echo esc_attr( 'bq-tab-' . $status ); ?>" aria-controls="<?php echo esc_attr( 'bq-col-' . $status ); ?>" aria-selected="<?php echo 0 === $i ? 'true' : 'false'; ?>" data-tab-button="<?php echo esc_attr( $status ); ?>">
				<span data-tab-label><?php echo esc_html( $labels[ $status ] ); ?></span> <span class="barista-queue__count" data-count="<?php echo esc_attr( $status ); ?>">0</span>
			</button>
		<?php endforeach; ?>
	</div>

	<div class="barista-queue__columns">
		<?php foreach ( $columns as $status ) : ?>
			<section class="barista-queue__column" id="<?php echo esc_attr( 'bq-col-' . $status ); ?>" data-column="<?php echo esc_attr( $status ); ?>" aria-labelledby="<?php echo esc_attr( 'bq-head-' . $status ); ?>">
				<h2 class="barista-queue__heading" id="<?php echo esc_attr( 'bq-head-' . $status ); ?>">
					<?php echo esc_html( $labels[ $status ] ); ?> <span class="barista-queue__count" data-count="<?php echo esc_attr( $status ); ?>">0</span>
				</h2>
				<ol class="barista-queue__list" data-list="<?php echo esc_attr( $status ); ?>" aria-live="<?php echo 'new' === $status ? 'polite' : 'off'; ?>"></ol>
				<p class="barista-queue__empty" data-empty="<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $labels['empty'] ); ?></p>
			</section>
		<?php endforeach; ?>
	</div>

	<div class="barista-queue__selectbar" data-select-bar role="region" aria-label="<?php esc_attr_e( 'Selected orders', 'barista-orders' ); ?>" hidden>
		<span class="barista-queue__selectbar-count" data-select-count role="status"></span>
		<button type="button" class="barista-queue__selectbar-link" data-select-all><?php esc_html_e( 'Select all', 'barista-orders' ); ?></button>
		<span class="barista-queue__selectbar-actions">
			<button type="button" data-bulk="archive" disabled><?php esc_html_e( 'Archive', 'barista-orders' ); ?></button>
			<?php if ( Barista_Admin::setting( 'barista_delete' ) ) : ?>
				<button type="button" class="is-danger" data-bulk="delete" disabled><?php esc_html_e( 'Delete', 'barista-orders' ); ?></button>
			<?php endif; ?>
			<button type="button" class="is-quiet" data-select-done><?php esc_html_e( 'Done', 'barista-orders' ); ?></button>
		</span>
	</div>

	<div class="barista-queue__toast" role="status" hidden>
		<span data-toast-text></span>
		<button type="button" data-toast-undo><?php echo esc_html( $labels['undo'] ); ?></button>
	</div>
</div>
