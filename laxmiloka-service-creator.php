<?php
/**
 * Plugin Name:       Laxmiloka Service Creator
 * Description:       Multi-step frontend form (Interactivity API) that creates JetAppointments services as WooCommerce products via admin-ajax.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Ed
 * Text Domain:       laxmiloka-service-creator
 *
 * Usage: place the [jet_service_creator] shortcode on any page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'JSC_VERSION', '1.0.0' );
define( 'JSC_FILE', __FILE__ );
define( 'JSC_PATH', plugin_dir_path( __FILE__ ) );
define( 'JSC_URL', plugin_dir_url( __FILE__ ) );

require_once JSC_PATH . 'includes/class-jsc-ajax.php';

final class JSC_Plugin {

	const STORE = 'jet-service-creator';

	/**
	 * Weekdays in JetAppointments order.
	 */
	public static $weekdays = array(
		'monday'    => 'Monday',
		'tuesday'   => 'Tuesday',
		'wednesday' => 'Wednesday',
		'thursday'  => 'Thursday',
		'friday'    => 'Friday',
		'saturday'  => 'Saturday',
		'sunday'    => 'Sunday',
	);

	public function __construct() {
		add_action( 'init', array( $this, 'register_assets' ) );
		add_shortcode( 'laxmiloka_service_creator', array( $this, 'render_shortcode' ) );

		new JSC_Ajax();
	}

	/**
	 * Register the script module (Interactivity API) and the stylesheet.
	 */
	public function register_assets() {
		wp_register_script_module(
			'jsc-frontend',
			JSC_URL . 'assets/js/frontend.js',
			// lpn-popups: shared Laxmiloka Popup Notifications store, declared so
			// it is guaranteed to load before this module raises popups.
			array( '@wordpress/interactivity', 'lpn-popups' ),
			JSC_VERSION
		);

		wp_register_style(
			'jsc-frontend',
			JSC_URL . 'assets/css/frontend.css',
			array(),
			JSC_VERSION
		);
	}

	/**
	 * JetEngine relation ID linking the current user (parent) to their
	 * provider Astrologer post(s) (children). Same relation the listing plugin
	 * reads (default 120). Filterable to match your JetEngine setup.
	 */
	public static function provider_relation_id() {
		return (int) apply_filters( 'jsc/provider_relation_id', 120 );
	}

	/**
	 * Resolve the current user's provider (Astrologer) post IDs — the children
	 * of the provider relation where the user is the parent. Mirrors the
	 * resolution used by Laxmiloka Service Listing.
	 *
	 * @param int $user_id
	 * @return int[]
	 */
	public static function get_provider_ids( $user_id ) {
		$user_id = absint( $user_id );
		$rel_id  = self::provider_relation_id();
		$ids     = array();

		if ( ! $user_id ) {
			return $ids;
		}

		// Preferred path: JetEngine relations API.
		if ( function_exists( 'jet_engine' ) && isset( jet_engine()->relations ) ) {
			$relation = jet_engine()->relations->get_active_relations( $rel_id );
			if ( $relation && method_exists( $relation, 'get_children' ) ) {
				// User is the parent; Astrologers are the children.
				$children = $relation->get_children( $user_id, 'ids' );
				$ids      = array_filter( array_map( 'absint', (array) $children ) );
			}
		}

		// Fallback: read the relation table directly (wp_jet_rel_{id}).
		if ( empty( $ids ) ) {
			global $wpdb;
			$table = $wpdb->prefix . 'jet_rel_' . $rel_id; // $rel_id is an int.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				$rows = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT child_object_id FROM `{$table}` WHERE parent_object_id = %d",
						$user_id
					)
				);
				$ids = array_filter( array_map( 'absint', (array) $rows ) );
			}
		}

		$ids = array_values( array_unique( $ids ) );

		return apply_filters( 'jsc/provider_ids', $ids, $user_id, $rel_id );
	}

	/**
	 * Shortcode renderer.
	 */
	public function render_shortcode() {

		if ( ! current_user_can( apply_filters( 'jsc/required_capability', 'publish_products' ) ) ) {
			return '<p class="jsc-no-access">' . esc_html__( 'You do not have permission to create services.', 'jet-service-creator' ) . '</p>';
		}

		// The user must be linked to a provider (Astrologer) — a child of the
		// provider relation (120) where the user is the parent. No provider,
		// no form.
		if ( empty( self::get_provider_ids( get_current_user_id() ) ) ) {
			return '<p class="jsc-not-provider">' . esc_html__( 'user is not registered as provider', 'jet-service-creator' ) . '</p>';
		}

		wp_enqueue_script_module( 'jsc-frontend' );
		wp_enqueue_style( 'jsc-frontend' );

		// Initial day rows: enabled Mon–Fri, 09:00–17:00.
		$days = array();
		foreach ( self::$weekdays as $key => $label ) {
			$days[ $key ] = array(
				'label'   => $label,
				'enabled' => ! in_array( $key, array( 'saturday', 'sunday' ), true ),
				'from'    => '09:00',
				'to'      => '17:00',
			);
		}

		// Global state consumed by assets/js/frontend.js.
		wp_interactivity_state(
			self::STORE,
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'jsc_nonce' ),
				'page'        => 1,
				'ready'       => false,
				'fading'      => false, // True while a page swap is fading out.
				'loading'     => false,
				'error'       => '',
				'created'     => false,
				'createdLink' => '/account/manage-services',
				'slugTouched' => false,
				'available'   => array(), // Speciality terms not yet picked (loaded via admin-ajax).
				'selected'    => array(), // Speciality terms picked.
				'specsLoaded' => false,
				'search'      => '',
				'newDayOff'   => '',
				'minDayOff'   => current_time( 'Y-m-d' ), // Days off must be today or later.
				'timeFormat'  => '12', // '12' = am/pm, '24' = 24-hour.
				'form'        => array(
					'name'         => '',
					'slug'         => '',
					'shortDesc'    => '',
					'longDesc'     => '',
					'price'        => '',
					'duration'     => 3600,  // seconds
					'bookingRange' => 30,    // days
					'days'         => $days,
					'daysOff'      => array(),
				),
			)
		);

		ob_start();
		$this->form_markup();
		$html = ob_get_clean();

		// Process directives so server-rendered values/classes match the state.
		return wp_interactivity_process_directives( $html );
	}

	/**
	 * The 5-page form markup. All behaviour lives in assets/js/frontend.js.
	 */
	private function form_markup() {
		/*
		 * Mandatory fields. Add 'slug', 'shortDesc' or 'longDesc' via the
		 * filter to make them required too — both the HTML `required`
		 * attribute and the server-side check follow this list.
		 */
		$required = apply_filters( 'jsc/required_fields', array( 'name', 'price', 'shortDesc' , 'longDesc' ) );

		$req_class = function ( $field ) use ( $required ) {
			return in_array( $field, $required, true ) ? ' jsc-field--required' : '';
		};
		$req_attr = function ( $field ) use ( $required ) {
			echo in_array( $field, $required, true ) ? ' required aria-required="true"' : '';
		};

		$steps = array(
			1 => __( 'Basic info', 'jet-service-creator' ),
			2 => __( 'Speciality', 'jet-service-creator' ),
			3 => __( 'Pricing', 'jet-service-creator' ),
			4 => __( 'Schedule', 'jet-service-creator' ),
			5 => __( 'Review', 'jet-service-creator' ),
		);
		?>
		<?php $this->skeleton_css(); ?>
		<div class="jsc-form"
			data-wp-interactive="<?php echo esc_attr( self::STORE ); ?>"
			data-wp-class--is-ready="state.ready"
			data-wp-init="callbacks.init">

			<noscript>
				<p class="jsc-no-access"><?php esc_html_e( 'This form requires JavaScript.', 'jet-service-creator' ); ?></p>
			</noscript>

			<!-- Skeleton: hidden by frontend.css once .is-ready is set by JS -->
			<div class="jsc-skeleton" aria-hidden="true">
				<div class="jsc-skeleton__steps">
					<span></span>
				</div>
				<div class="jsc-skeleton__bar"></div>
				<div class="jsc-skeleton__card">
					<span class="jsc-skeleton__line jsc-skeleton__line--title"></span>
					<span class="jsc-skeleton__line jsc-skeleton__line--label"></span>
					<span class="jsc-skeleton__line jsc-skeleton__line--input"></span>
					<span class="jsc-skeleton__line jsc-skeleton__line--label"></span>
					<span class="jsc-skeleton__line jsc-skeleton__line--input"></span>
					<span class="jsc-skeleton__line jsc-skeleton__line--label"></span>
					<span class="jsc-skeleton__line jsc-skeleton__line--area"></span>
				</div>
				<div class="jsc-skeleton__nav">
					<span></span><span></span>
				</div>
			</div>

			<div class="jsc-ui">

			<!-- Success panel -->
			<div class="jsc-success" data-wp-bind--hidden="!state.created">
				<h3><?php esc_html_e( 'Service created', 'jet-service-creator' ); ?></h3>
				<p><?php esc_html_e( 'The appointment product has been added.', 'jet-service-creator' ); ?></p>
				<p class="jsc-success__links">
					<a class="jsc-btn jsc-btn--primary" data-wp-bind--href="state.createdLink" target="_blank" rel="noopener"><?php esc_html_e( 'Manage Services', 'jet-service-creator' ); ?></a>
					
					<button type="button" class="jsc-btn" data-wp-on--click="actions.reset"><?php esc_html_e( 'Create another', 'jet-service-creator' ); ?></button>
				</p>
			</div>

			<div class="jsc-wizard" data-wp-bind--hidden="state.created"
				data-wp-class--is-fading="state.fading">

				<!-- Step header -->
				<ol class="jsc-steps">
					<?php foreach ( $steps as $n => $label ) : ?>
						<li class="jsc-steps__item"
							data-wp-class--is-active="state.isPage<?php echo (int) $n; ?>"
							data-wp-class--is-done="state.isDone<?php echo (int) $n; ?>">
							<span class="jsc-steps__num"><?php echo (int) $n; ?></span>
							<span class="jsc-steps__label"><?php echo esc_html( $label ); ?></span>
						</li>
					<?php endforeach; ?>
				</ol>
				<div class="jsc-progress"><span class="jsc-progress__bar" data-wp-style--width="state.progress"></span></div>

				<!-- Error -->
				<p class="jsc-error" data-wp-bind--hidden="!state.error" data-wp-text="state.error"></p>

				<!-- ============ PAGE 1: Basic information ============ -->
				<section class="jsc-page" data-page="1" data-wp-bind--hidden="!state.isPage1">
					<h3 class="jsc-page__title"><?php esc_html_e( 'Basic information', 'jet-service-creator' ); ?></h3>

					<label class="jsc-field<?php echo esc_attr( $req_class( 'name' ) ); ?>">
						<span class="jsc-field__label"><?php esc_html_e( 'Service name', 'jet-service-creator' ); ?></span>
						<input type="text" data-field="name"<?php $req_attr( 'name' ); ?>
							data-wp-bind--value="state.form.name"
							data-wp-on--input="actions.updateField"
							placeholder="<?php esc_attr_e( 'e.g. Basic consultation', 'jet-service-creator' ); ?>">
					</label>

					<label class="jsc-field<?php echo esc_attr( $req_class( 'slug' ) ); ?>">
						<span class="jsc-field__label"><?php esc_html_e( 'Slug', 'jet-service-creator' ); ?></span>
						<input type="text" data-field="slug"<?php $req_attr( 'slug' ); ?>
							data-wp-bind--value="state.form.slug"
							data-wp-on--input="actions.updateSlug"
							placeholder="chart-reading-consultation">
						<span class="jsc-field__hint"><?php esc_html_e( 'Auto-generated from the name, edit to override.', 'jet-service-creator' ); ?></span>
					</label>

					<label class="jsc-field<?php echo esc_attr( $req_class( 'shortDesc' ) ); ?>">
						<span class="jsc-field__label"><?php esc_html_e( 'Short description', 'jet-service-creator' ); ?></span>
						<textarea rows="2" data-field="shortDesc"<?php $req_attr( 'shortDesc' ); ?>
							data-wp-bind--value="state.form.shortDesc"
							data-wp-on--input="actions.updateField"
						    	placeholder="..."
						    >
						</textarea>
					</label>

					<label class="jsc-field<?php echo esc_attr( $req_class( 'longDesc' ) ); ?>">
						<span class="jsc-field__label"><?php esc_html_e( 'Long description', 'jet-service-creator' ); ?></span>
						<textarea rows="5" data-field="longDesc"<?php $req_attr( 'longDesc' ); ?>
							data-wp-bind--value="state.form.longDesc"
							data-wp-on--input="actions.updateField"
								placeholder="..."
							>
						    
						</textarea>
					</label>
				</section>

				<!-- ============ PAGE 2: Speciality (dual list) ============ -->
				<section class="jsc-page" data-page="2" data-wp-bind--hidden="!state.isPage2">
					<h3 class="jsc-page__title"><?php esc_html_e( 'Speciality', 'jet-service-creator' ); ?></h3>
					<p class="jsc-field__hint"><?php esc_html_e( 'Click a term to move it between the lists.', 'jet-service-creator' ); ?></p>

					<div class="jsc-search">
						<input type="search"
							placeholder="<?php esc_attr_e( 'Search specialities…', 'jet-service-creator' ); ?>"
							data-wp-bind--value="state.search"
							data-wp-on--input="actions.updateSearch">
						<button type="button" class="jsc-search__clear"
							data-wp-bind--hidden="!state.search"
							data-wp-on--click="actions.clearSearch"
							aria-label="<?php esc_attr_e( 'Clear search', 'jet-service-creator' ); ?>">&times;</button>
					</div>

					<div class="jsc-duallist">
						<div class="jsc-duallist__col">
							<h4><?php esc_html_e( 'Available', 'jet-service-creator' ); ?> <span class="jsc-duallist__count" data-wp-text="state.availableCount"></span></h4>
							<ul class="jsc-list">
								<template data-wp-each--term="state.filteredAvailable">
									<li class="jsc-list__item" data-wp-on--click="actions.selectTerm">
										<span data-wp-text="context.term.name"></span>
										<span class="jsc-list__arrow">&rarr;</span>
									</li>
								</template>
							</ul>
							<p class="jsc-list__empty" data-wp-bind--hidden="!state.availableEmpty" data-wp-text="state.availableEmptyText"></p>
						</div>

						<div class="jsc-duallist__col">
							<h4><?php esc_html_e( 'Selected', 'jet-service-creator' ); ?> <span class="jsc-duallist__count" data-wp-text="state.selectedCount"></span></h4>
							<ul class="jsc-list jsc-list--selected">
								<template data-wp-each--term="state.selected">
									<li class="jsc-list__item" data-wp-on--click="actions.deselectTerm">
										<span class="jsc-list__arrow">&larr;</span>
										<span data-wp-text="context.term.name"></span>
									</li>
								</template>
							</ul>
							<p class="jsc-list__empty" data-wp-bind--hidden="!state.selectedEmpty"><?php esc_html_e( 'Nothing selected yet.', 'jet-service-creator' ); ?></p>
						</div>
					</div>
				</section>

				<!-- ============ PAGE 3: Pricing ============ -->
				<section class="jsc-page" data-page="3" data-wp-bind--hidden="!state.isPage3">
					<h3 class="jsc-page__title"><?php esc_html_e( 'Pricing', 'jet-service-creator' ); ?></h3>

					<label class="jsc-field jsc-field--narrow<?php echo esc_attr( $req_class( 'price' ) ); ?>">
						<span class="jsc-field__label"><?php esc_html_e( 'Price', 'jet-service-creator' ); ?> (<?php echo esc_html( function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol() ) : '' ); ?>)</span>
						<input type="number" min="0" step="0.01" data-field="price"<?php $req_attr( 'price' ); ?>
							data-wp-bind--value="state.form.price"
							data-wp-on--input="actions.updateField"
							placeholder="0.00">
						<span class="jsc-field__hint"><?php esc_html_e( 'Set price for your service or product', 'jet-service-creator' ); ?></span>
					</label>
				</section>

				<!-- ============ PAGE 4: Schedule ============ -->
				<section class="jsc-page" data-page="4" data-wp-bind--hidden="!state.isPage4">
					<h3 class="jsc-page__title"><?php esc_html_e( 'Schedule', 'jet-service-creator' ); ?></h3>

					<div class="jsc-row">
						<label class="jsc-field jsc-field--narrow">
							<span class="jsc-field__label"><?php esc_html_e( 'Duration', 'jet-service-creator' ); ?></span>
							<select data-field="duration"
								data-wp-bind--value="state.form.duration"
								data-wp-on--change="actions.updateField">
								<?php
								foreach ( array( 15, 30, 45, 60, 90, 120, 180, 240 ) as $minutes ) {
									printf( '<option value="%d">%s</option>', $minutes * 60, esc_html( $minutes . ' min' ) );
								}
								?>
							</select>
						</label>

						<label class="jsc-field jsc-field--narrow">
							<span class="jsc-field__label"><?php esc_html_e( 'Booking range (days ahead)', 'jet-service-creator' ); ?></span>
							<input type="number" min="1" max="365" data-field="bookingRange"
								data-wp-bind--value="state.form.bookingRange"
								data-wp-on--input="actions.updateField">
						</label>

						<label class="jsc-field jsc-field--narrow">
							<span class="jsc-field__label"><?php esc_html_e( 'Time format', 'jet-service-creator' ); ?></span>
							<div class="jsc-timeformat jsc-field__label" role="group" aria-label="<?php esc_attr_e( 'Time format', 'jet-service-creator' ); ?>">
								<button type="button" class="jsc-timeformat__btn" data-format="12"
									data-wp-class--is-active="state.is12h"
									data-wp-on--click="actions.setTimeFormat"><?php esc_html_e( '12 hrs', 'jet-service-creator' ); ?></button>
								<button type="button" class="jsc-timeformat__btn" data-format="24"
									data-wp-class--is-active="state.is24h"
									data-wp-on--click="actions.setTimeFormat"><?php esc_html_e( '24 hrs', 'jet-service-creator' ); ?></button>
							</div>
						</label>
					</div>

					<h4 class="jsc-subtitle"><?php esc_html_e( 'Working days & hours', 'jet-service-creator' ); ?></h4>
					<div class="jsc-days">
						<?php foreach ( self::$weekdays as $key => $label ) : ?>
							<div class="jsc-day" data-wp-class--is-off="!state.form.days.<?php echo esc_attr( $key ); ?>.enabled">
								<label class="jsc-day__toggle">
									<input type="checkbox" data-day="<?php echo esc_attr( $key ); ?>"
										data-wp-bind--checked="state.form.days.<?php echo esc_attr( $key ); ?>.enabled"
										data-wp-on--change="actions.toggleDay">
									<span><?php echo esc_html( $label ); ?></span>
								</label>
								<select class="jsc-time" data-day="<?php echo esc_attr( $key ); ?>" data-bound="from"
									data-wp-bind--value="state.form.days.<?php echo esc_attr( $key ); ?>.from"
									data-wp-bind--disabled="!state.form.days.<?php echo esc_attr( $key ); ?>.enabled"
									data-wp-watch="callbacks.syncTime"
									data-wp-on--change="actions.updateDayTime">
									<template data-wp-each--slot="state.timeSlots" data-wp-each-key="context.slot.value">
										<option data-wp-bind--value="context.slot.value" data-wp-text="context.slot.label"></option>
									</template>
								</select>
								<span class="jsc-day__sep">&ndash;</span>
								<select class="jsc-time" data-day="<?php echo esc_attr( $key ); ?>" data-bound="to"
									data-wp-bind--value="state.form.days.<?php echo esc_attr( $key ); ?>.to"
									data-wp-bind--disabled="!state.form.days.<?php echo esc_attr( $key ); ?>.enabled"
									data-wp-watch="callbacks.syncTime"
									data-wp-on--change="actions.updateDayTime">
									<template data-wp-each--slot="state.timeSlots" data-wp-each-key="context.slot.value">
										<option data-wp-bind--value="context.slot.value" data-wp-text="context.slot.label"></option>
									</template>
								</select>
							</div>
						<?php endforeach; ?>
					</div>

					<h4 class="jsc-subtitle"><?php esc_html_e( 'Days off', 'jet-service-creator' ); ?></h4>
					<div class="jsc-daysoff">
						<div class="jsc-daysoff__add">
							<input type="date"
								data-wp-bind--min="state.minDayOff"
								data-wp-bind--value="state.newDayOff"
								data-wp-on--input="actions.updateNewDayOff">
							<button type="button" class="jsc-btn jsc-btn-adddayoff" data-wp-on--click="actions.addDayOff"><?php esc_html_e( 'Add day off', 'jet-service-creator' ); ?></button>
						</div>
						<ul class="jsc-daysoff__list">
							<template data-wp-each--dayoff="state.form.daysOff">
								<li>
									<span data-wp-text="context.dayoff"></span>
									<button type="button" class="jsc-daysoff__remove" data-wp-on--click="actions.removeDayOff" aria-label="<?php esc_attr_e( 'Remove', 'jet-service-creator' ); ?>">&times;</button>
								</li>
							</template>
						</ul>
					</div>
				</section>

				<!-- ============ PAGE 5: Review ============ -->
				<section class="jsc-page" data-page="5" data-wp-bind--hidden="!state.isPage5">
					<h3 class="jsc-page__title"><?php esc_html_e( 'Review', 'jet-service-creator' ); ?></h3>

					<dl class="jsc-review">
						<dt><?php esc_html_e( 'Service name', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.form.name"></dd>

						<dt><?php esc_html_e( 'Slug', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.form.slug"></dd>

						<dt><?php esc_html_e( 'Short description', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.reviewShortDesc"></dd>

						<dt><?php esc_html_e( 'Long description', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.reviewLongDesc"></dd>

						<dt><?php esc_html_e( 'Speciality', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.reviewSpecialities"></dd>

						<dt><?php esc_html_e( 'Price', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.reviewPrice"></dd>

						<dt><?php esc_html_e( 'Duration', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.reviewDuration"></dd>

						<dt><?php esc_html_e( 'Booking range', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.reviewBookingRange"></dd>

						<dt><?php esc_html_e( 'Working days', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.reviewDays"></dd>

						<dt><?php esc_html_e( 'Days off', 'jet-service-creator' ); ?></dt>
						<dd data-wp-text="state.reviewDaysOff"></dd>
					</dl>
				</section>

				<!-- Footer nav -->
				<div class="jsc-nav">
					<button type="button" class="jsc-btn jsc-btn-back" data-wp-on--click="actions.prev" data-wp-bind--hidden="state.isPage1"><?php esc_html_e( 'Back', 'jet-service-creator' ); ?></button>
					<button type="button" class="jsc-btn jsc-btn--primary" data-wp-on--click="actions.next" data-wp-bind--hidden="state.isPage5"><?php esc_html_e( 'Next', 'jet-service-creator' ); ?></button>
					<button type="button" class="jsc-btn jsc-btn--primary" data-wp-on--click="actions.submit" data-wp-bind--hidden="!state.isPage5" data-wp-bind--disabled="state.loading">
						<span data-wp-bind--hidden="state.loading"><?php esc_html_e( 'Create service', 'jet-service-creator' ); ?></span>
						<span data-wp-bind--hidden="!state.loading"><?php esc_html_e( 'Creating…', 'jet-service-creator' ); ?></span>
					</button>
				</div>
			</div>

			</div><!-- /.jsc-ui -->
		</div>
		<?php
	}

	/**
	 * Minimal self-contained skeleton styles, printed inline so the
	 * placeholder renders correctly even before frontend.css arrives.
	 * Printed once per page.
	 */
	private function skeleton_css() {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		?>
		<style id="jsc-skeleton-css">
			.jsc-form [hidden]{display:none!important}
			.jsc-ui{display:none}
			.jsc-skeleton{--jsc-sk:#e7eee7}
			.jsc-skeleton__steps{display:flex;gap:4px;margin-bottom:8px}
			.jsc-skeleton__steps span{flex:1;height:38px;border-radius:8px;background:var(--jsc-sk)}
			.jsc-skeleton__bar{height:4px;border-radius:2px;background:var(--jsc-sk);margin-bottom:24px}
			.jsc-skeleton__card{border:1px solid var(--jsc-sk);border-radius:8px;padding:24px}
			.jsc-skeleton__line{display:block;border-radius:6px;background:var(--jsc-sk)}
			.jsc-skeleton__line--title{height:22px;width:40%;margin-bottom:20px}
			.jsc-skeleton__line--label{height:12px;width:25%;margin-bottom:8px}
			.jsc-skeleton__line--input{height:38px;margin-bottom:18px}
			.jsc-skeleton__line--area{height:96px}
			.jsc-skeleton__nav{display:flex;justify-content:space-between;margin-top:16px}
			.jsc-skeleton__nav span{width:96px;height:40px;border-radius:6px;background:var(--jsc-sk)}
			.jsc-skeleton__steps span,
			.jsc-skeleton__bar,
			.jsc-skeleton__line,
			.jsc-skeleton__nav span{
				background-image:linear-gradient(90deg,var(--jsc-sk) 0%,#f4f6f8 40%,var(--jsc-sk) 80%);
				background-size:200% 100%;
				animation:jsc-shimmer 3s ease-in-out infinite;
			}
			@keyframes jsc-shimmer{from{background-position:200% 0}to{background-position:-200% 0}}
			@media (prefers-reduced-motion:reduce){
				.jsc-skeleton__steps span,.jsc-skeleton__bar,.jsc-skeleton__line,.jsc-skeleton__nav span{animation:none}
			}
		</style>
		<?php
	}
}

new JSC_Plugin();