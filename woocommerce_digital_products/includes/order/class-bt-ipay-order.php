<?php

/**
 *
 * @link       https://btepos.ro/module-ecommerce
 * @since      1.0.0
 *
 * @package    Bt_Ipay
 * @subpackage Bt_Ipay/includes/capture
 */

use BTransilvania\Api\Config\Config;

/**
 *
 * @since      1.0.0
 * @package    Bt_Ipay
 * @subpackage Bt_Ipay/includes/capture
 * @author     Banca Transilvania <no-reply@btepos.ro>
 */
class Bt_Ipay_Order {

	private WC_Order $order;

	private Bt_Ipay_Customer $customer;

	public function __construct( WC_Order $order ) {
		$this->order    = $order;
		$this->customer = new Bt_Ipay_Customer( $order );
	}

	/**
	 * Get order id
	 *
	 * @return int
	 */
	public function get_id(): int {
		return $this->order->get_id();
	}

	/**
	 * Update order status with message
	 *
	 * @param string $status
	 * @param string $message
	 *
	 * @return bool
	 */
	public function update_status( string $status, string $message = '' ): bool {
		return $this->order->update_status( $status, $message );
	}


	public function needs_processing() {
		foreach ( $this->order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product && ! $product->is_virtual() ) {
				return true;
			}
		}

		return false;
	}


	public function paid_status(): string {
		return $this->needs_processing() ? 'processing' : 'completed';
	}

	public function get_status(): string {
		return $this->order->get_status( 'edit' );
	}

	/**
	 * Re-read the order from the database, bypassing WooCommerce's order cache.
	 */
	public function reload(): void {
		$id = $this->order->get_id();
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
		}
		$data_store = $this->order->get_data_store();
		if ( $data_store->has_callable( 'clear_cached_data' ) ) {
			$data_store->clear_cached_data( array( $id ) );
		}
		clean_post_cache( $id );
		$this->order    = new WC_Order( $id );
		$this->customer = new Bt_Ipay_Customer( $this->order );
	}

	/**
	 * The order still waits for a payment result, so the return page may act on it.
	 */
	public function awaits_payment(): bool {
		$statuses = (array) apply_filters( 'bt_ipay_payable_order_statuses', array( 'pending', 'failed' ) );
		return in_array( $this->get_status(), $statuses, true );
	}

	/**
	 * Whether a payment result may move the order from its current status to $new_status.
	 * Paid or closed orders are never reopened.
	 */
	public function can_transition_to( string $new_status ): bool {
		$allowed_from = array(
			'on-hold'    => array( 'pending', 'failed' ),
			'processing' => array( 'pending', 'failed', 'on-hold' ),
			'completed'  => array( 'pending', 'failed', 'on-hold', 'processing' ),
			'failed'     => array( 'pending' ),
			'cancelled'  => array( 'pending', 'failed', 'on-hold', 'processing' ),
			'refunded'   => array( 'on-hold', 'processing', 'completed' ),
		);
		$current = $this->get_status();
		$allowed = in_array( $current, $allowed_from[ $new_status ] ?? array(), true );

		return (bool) apply_filters( 'bt_ipay_can_update_order_status', $allowed, $current, $new_status, $this->order );
	}

	/**
	 * Move the order to $status when the transition is allowed; otherwise only add $message as a note.
	 */
	public function update_status_if_allowed( string $status, string $message ): bool {
		if ( $this->can_transition_to( $status ) ) {
			$this->update_status( $status, $message );
			return true;
		}
		$this->update_message( $message );
		return false;
	}

	/**
	 * Add order note
	 *
	 * @param string $message
	 *
	 * @return void
	 */
	public function update_message( string $message ) {
		if ( strlen( trim( $message ) ) ) {
			$this->order->add_order_note( $message );
		}
	}

	public function get_total_refunded(): float {
		return floatval( $this->order->get_total_refunded() );
	}

	/**
	 * Add page notice
	 *
	 * @param string $message
	 * @param string $type
	 *
	 * @return void
	 */
	public function add_page_notice( string $message, string $type = 'error' ) {
		if ( strlen( trim( $message ) ) ) {
			wc_add_notice( $message, $type );
		}
	}

	public function get_order_number(): string {
		return $this->order->get_order_number() . '_' . microtime( false );
	}

	public function get_total(): int {
		$total = $this->order->get_total( 'edit' );
		if ( ! is_scalar( $total ) ) {
			/* translators: %s: order total */
			throw new Bt_Ipay_Order_Exception( sprintf( esc_html__( 'Invalid order amount: %s', 'bt-ipay-payments' ), esc_attr( $total ) ) );
		}
		return Bt_Ipay_Formatter::to_cents( (float) $total );
	}

	public function get_currency(): string {
		return $this->order->get_currency();
	}

	public function get_customer(): Bt_Ipay_Customer {
		return $this->customer;
	}

	public function get_shipping_method(): string {
		return substr(
			Bt_Ipay_Formatter::format( (string) $this->order->get_shipping_method() ),
			0,
			20
		);
	}

	public function get_address( string $type ): Bt_Ipay_Address {
		return new Bt_Ipay_Address( $this->order, $type );
	}

	public function get_order(): WC_Order {
		return $this->order;
	}


	public function reconcile_capture( int $captured_cents ): void {
		if ( $captured_cents <= 0 || $captured_cents === $this->get_total() ) {
			return;
		}

		// A later callback may correct the amount after the first adjustment.
		foreach ( $this->order->get_fees() as $fee ) {
			if ( $fee->get_meta( '_bt_ipay_uncaptured' ) ) {
				$this->order->remove_item( $fee->get_id() );
				$this->order->update_taxes();
				$this->order->calculate_totals( false );
			}
		}

		$gross   = $this->get_total();
		$missing = $gross - $captured_cents;
		if ( $missing <= 0 ) {
			return;
		}

		// Allocate the gross reduction across the order's original tax rates, rounding the running total once per rate.
		$taxes     = array();
		$tax_total = 0;
		$allocated = 0;
		foreach ( $this->order->get_taxes() as $tax ) {
			$tax_total += Bt_Ipay_Formatter::to_cents( (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total() );
			$share      = (int) round( $tax_total * $missing / $gross );
			$taxes[ $tax->get_rate_id() ] = ( $allocated - $share ) / 100;
			$allocated = $share;
		}

		$net = ( $allocated - $missing ) / 100;
		$fee = new WC_Order_Item_Fee();
		$fee->set_amount( $net );
		$fee->set_total( $net );
		$fee->set_taxes( array( 'total' => $taxes ) );
		$fee->add_meta_data( '_bt_ipay_uncaptured', 1 );
		$formatted_amount = wc_price( -$missing / 100, array( 'currency' => $this->order->get_currency() ) );
		/* translators: %s fee amount */
		$fee->set_name( sprintf( __( '%s (not captured)', 'bt-ipay-payments' ), wc_clean( $formatted_amount ) ) );

		$this->order->add_item( $fee );
		$this->order->update_taxes();
		$this->order->calculate_totals( false );
	}

	public function deduct_not_captured( float $amount ) {
		$this->reconcile_capture( $this->get_total() - Bt_Ipay_Formatter::to_cents( $amount ) );
	}
}
