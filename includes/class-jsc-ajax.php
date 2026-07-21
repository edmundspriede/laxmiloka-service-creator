<?php
/**
 * Admin-ajax endpoints for Jet Service Creator.
 *
 * Actions:
 *  - jsc_get_specialities : returns all terms of the Speciality taxonomy.
 *  - jsc_create_service   : creates the WooCommerce product (JetAppointments service).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JSC_Ajax {

	public function __construct() {
		add_action( 'wp_ajax_jsc_get_specialities', array( $this, 'get_specialities' ) );
		add_action( 'wp_ajax_jsc_create_service', array( $this, 'create_service' ) );
	}

	/**
	 * Taxonomy used on page 2. Filterable in case your Speciality taxonomy
	 * is registered under a different slug (e.g. by JetEngine).
	 */
	private function taxonomy() {
		return apply_filters( 'jsc/speciality_taxonomy', 'speciality' );
	}

	private function check_request() {
		check_ajax_referer( 'jsc_nonce', 'nonce' );

		if ( ! current_user_can( apply_filters( 'jsc/required_capability', 'publish_products' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'jet-service-creator' ) ), 403 );
		}
	}

	/**
	 * AJAX: list all Speciality terms.
	 */
	public function get_specialities() {
		$this->check_request();

		$taxonomy = $this->taxonomy();

		if ( ! taxonomy_exists( $taxonomy ) ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s taxonomy slug */
						__( 'Taxonomy "%s" is not registered. Use the jsc/speciality_taxonomy filter to point to the correct one.', 'jet-service-creator' ),
						$taxonomy
					),
				)
			);
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);

		if ( is_wp_error( $terms ) ) {
			wp_send_json_error( array( 'message' => $terms->get_error_message() ) );
		}

		$items = array();
		foreach ( $terms as $term ) {
			$items[] = array(
				'id'   => (int) $term->term_id,
				'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
			);
		}

		wp_send_json_success( array( 'terms' => $items ) );
	}

	/**
	 * AJAX: create the appointment product.
	 */
	public function create_service() {
		$this->check_request();

		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is not active.', 'jet-service-creator' ) ) );
		}

		$payload = isset( $_POST['payload'] ) ? json_decode( wp_unslash( $_POST['payload'] ), true ) : null;

		if ( ! is_array( $payload ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid payload.', 'jet-service-creator' ) ) );
		}

		// ---- Sanitize ------------------------------------------------------.
		$name       = sanitize_text_field( $payload['name'] ?? '' );
		$slug       = sanitize_title( $payload['slug'] ?? '' );
		$short_desc = sanitize_textarea_field( $payload['shortDesc'] ?? '' );
		$long_desc  = wp_kses_post( $payload['longDesc'] ?? '' );
		$price      = wc_format_decimal( $payload['price'] ?? 0 );
		$duration   = absint( $payload['duration'] ?? 3600 );      // seconds.
		$range      = absint( $payload['bookingRange'] ?? 30 );    // days.

		// ---- Mandatory fields (same jsc/required_fields list as the markup) --.
		$required = apply_filters( 'jsc/required_fields', array( 'name', 'price' ) );

		$field_values = array(
			'name'      => $name,
			'slug'      => $slug,
			'shortDesc' => $short_desc,
			'longDesc'  => $long_desc,
			'price'     => $price,
		);
		$field_labels = array(
			'name'      => __( 'Service name', 'jet-service-creator' ),
			'slug'      => __( 'Slug', 'jet-service-creator' ),
			'shortDesc' => __( 'Short description', 'jet-service-creator' ),
			'longDesc'  => __( 'Long description', 'jet-service-creator' ),
			'price'     => __( 'Price', 'jet-service-creator' ),
		);

		foreach ( $required as $field ) {
			if ( isset( $field_values[ $field ] ) && '' === trim( (string) $field_values[ $field ] ) ) {
				wp_send_json_error(
					array(
						'message' => sprintf(
							/* translators: %s field label */
							__( '%s is required.', 'jet-service-creator' ),
							$field_labels[ $field ] ?? $field
						),
					)
				);
			}
		}

		if ( '' !== $price && (float) $price < 0 ) {
			wp_send_json_error( array( 'message' => __( 'A valid price is required.', 'jet-service-creator' ) ) );
		}

		$specialities = array_map( 'absint', (array) ( $payload['specialities'] ?? array() ) );

		$weekdays      = array_keys( JSC_Plugin::$weekdays );
		$working_hours = array();
		$days_summary  = array();

		foreach ( $weekdays as $day ) {
			$row  = isset( $payload['days'][ $day ] ) && is_array( $payload['days'][ $day ] ) ? $payload['days'][ $day ] : array();
			$on   = ! empty( $row['enabled'] );
			$from = $this->sanitize_time( $row['from'] ?? '' );
			$to   = $this->sanitize_time( $row['to'] ?? '' );

			$working_hours[ $day ] = ( $on && $from && $to )
				? array( array( 'from' => $from, 'to' => $to ) )
				: array();

			if ( $on && $from && $to ) {
				$days_summary[ $day ] = array( 'from' => $from, 'to' => $to );
			}
		}

		$days_off_in = array_filter( array_map( array( $this, 'sanitize_date' ), (array) ( $payload['daysOff'] ?? array() ) ) );

		if ( empty( array_filter( $working_hours ) ) ) {
			wp_send_json_error( array( 'message' => __( 'At least one working day with valid hours is required.', 'jet-service-creator' ) ) );
		}

		// ---- Create the WooCommerce product -------------------------------.
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		if ( $slug ) {
			$product->set_slug( $slug );
		}
		$product->set_short_description( $short_desc );
		$product->set_description( $long_desc );
		$product->set_regular_price( $price );
		$product->set_price( $price );
		$product->set_virtual( true );           // Appointments are not shipped.
		$product->set_sold_individually( true );
		$product->set_status( apply_filters( 'jsc/product_status', 'publish' ) );

		$product_id = $product->save();

		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => __( 'Could not create the product.', 'jet-service-creator' ) ) );
		}

		// ---- Category "Appointment" ---------------------------------------.
		$cat_name = apply_filters( 'jsc/product_category', 'Appointment' );
		$term     = term_exists( $cat_name, 'product_cat' );
		if ( ! $term ) {
			$term = wp_insert_term( $cat_name, 'product_cat' );
		}
		if ( ! is_wp_error( $term ) ) {
			wp_set_object_terms( $product_id, (int) $term['term_id'], 'product_cat', true );
		}

		// ---- Speciality terms ----------------------------------------------.
		$taxonomy = $this->taxonomy();
		if ( $specialities && taxonomy_exists( $taxonomy ) ) {
			wp_set_object_terms( $product_id, $specialities, $taxonomy );
		}

		// ---- Link the service to the provider (Astrologer) ------------------.
		$this->link_service_to_provider( $product_id );

		// ---- JetAppointments service meta -----------------------------------.
		/*
		 * JetAppointments (WooCommerce mode) reads per-service schedule settings
		 * from the `jet_apb_post_meta` post meta of the product. The exact keys
		 * can vary slightly between plugin versions — create one service from the
		 * JetAppointments UI, inspect its `jet_apb_post_meta` in wp_postmeta and,
		 * if needed, adjust the structure via the `jsc/jet_apb_post_meta` filter.
		 */
		$days_off_meta = array();
		foreach ( $days_off_in as $date ) {
			$ts = strtotime( $date . ' 00:00:00' );
			if ( ! $ts ) {
				continue;
			}
			$key                   = gmdate( 'm/d/Y', $ts );
			$days_off_meta[ $key ] = array(
				'name'           => __( 'Day off', 'jet-service-creator' ),
				'type'           => 'default',
				'date'           => $key,
				'start'          => $key,
				'end'            => $key,
				'startTimeStamp' => $ts,
				'endTimeStamp'   => $ts,
			);
		}

		$jet_meta = apply_filters(
			'jsc/jet_apb_post_meta',
			array(
				'custom_schedule' => array(
					'use_custom_schedule' => true,
					'default_slot'        => $duration,       // slot duration, seconds.
					'booking_period'      => $range,          // how many days ahead are bookable.
					'working_hours'       => $working_hours,  // monday => [ [ from, to ] ], ...
					'days_off'            => $days_off_meta,
				),
			),
			$payload,
			$product_id
		);

		update_post_meta( $product_id, 'jet_apb_post_meta', $jet_meta );

		do_action( 'jsc/service_created', $product_id, $payload );

		wp_send_json_success(
			array(
				'id'   => $product_id,
				'link' => get_permalink( $product_id ),
				'edit' => get_edit_post_link( $product_id, 'raw' ),
			)
		);
	}

	/**
	 * JetEngine relation ID linking the current user (parent) to their
	 * provider Astrologer post(s) (children). Same relation the listing plugin
	 * reads (default 120). Filterable to match your JetEngine setup.
	 */
	private function provider_relation_id() {
		return (int) apply_filters( 'jsc/provider_relation_id', 120 );
	}

	/**
	 * JetEngine relation ID linking a provider Astrologer (parent) to the
	 * services they offer (child products). Default 121. Filterable.
	 */
	private function service_provider_relation_id() {
		return (int) apply_filters( 'jsc/service_provider_relation_id', 121 );
	}

	/**
	 * Resolve the current user's provider (Astrologer) post IDs — the children
	 * of the provider relation where the user is the parent. Mirrors the
	 * resolution used by Laxmiloka Service Listing so a new service is attached
	 * to the same Astrologer the listing reads from.
	 *
	 * @param int $user_id
	 * @return int[]
	 */
	private function get_provider_ids( $user_id ) {
		$user_id = absint( $user_id );
		$rel_id  = $this->provider_relation_id();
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
	 * Attach the freshly created service (product) to the current user's
	 * provider Astrologer(s) via the JetEngine relation — the Astrologer is the
	 * parent, the service product is the child. Uses the relations API so the
	 * per-relation table, rel_id column, single parent/child rules and cache are
	 * all handled correctly.
	 *
	 * @param int $product_id
	 */
	private function link_service_to_provider( $product_id ) {
		$product_id   = absint( $product_id );
		$rel_id       = $this->service_provider_relation_id();
		$provider_ids = $this->get_provider_ids( get_current_user_id() );

		if ( ! $product_id || ! $rel_id || empty( $provider_ids ) ) {
			return;
		}

		if ( ! function_exists( 'jet_engine' ) || ! isset( jet_engine()->relations ) ) {
			return;
		}

		$relation = jet_engine()->relations->get_active_relations( $rel_id );

		if ( ! $relation || ! method_exists( $relation, 'update' ) ) {
			return;
		}

		foreach ( $provider_ids as $provider_id ) {
			// Astrologer (parent) → Service product (child).
			$relation->update( $provider_id, $product_id );
		}

		do_action( 'jsc/service_linked_to_provider', $product_id, $provider_ids, $rel_id );
	}

	/**
	 * HH:MM (24h) or empty string.
	 */
	private function sanitize_time( $value ) {
		$value = trim( (string) $value );
		return preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ? $value : '';
	}

	/**
	 * YYYY-MM-DD or empty string.
	 */
	private function sanitize_date( $value ) {
		$value = trim( (string) $value );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
	}
}
