<?php

use BTransilvania\Api\Model\IPayStatuses;

/**
 *
 * @link       https://btepos.ro/module-ecommerce
 * @since      1.0.0
 *
 * @package    Bt_Ipay
 * @subpackage Bt_Ipay/includes/webhook
 */

/**
 *
 * @since      1.0.0
 * @package    Bt_Ipay
 * @subpackage Bt_Ipay/includes/webhook
 * @author     Banca Transilvania <no-reply@btepos.ro>
 */
class Bt_Ipay_Webhook_Processor {

	private \stdClass $payload;

	private Bt_Ipay_Payment_Storage $payment_storage;

	public function __construct( \stdClass $jwt ) {
		$this->payload         = $this->get_payload( $jwt );
		$this->payment_storage = new Bt_Ipay_Payment_Storage();
	}


	public function process() {

		$payment_engine_id = $this->get_payment_engine_id();
		if ( $payment_engine_id === null ) {
			throw new \Exception( 'Cannot find payment id' );
		}

		$payment_status = $this->get_payment_status();
		if ( $payment_status === null ) {
			throw new \Exception( 'Cannot find payment status' );
		}

		$payment_data = $this->get_payment_data();
		$is_loy       = false;

		if ( $payment_data === null ) {
			$payment_data = $this->get_payment_data_by_loy();
			$is_loy       = true;
		}

		if ( $payment_data === null ) {
			throw new \Exception( 'Cannot find payment in WordPress' );
		}

		$order_id = $this->get_order_id( $payment_data );
		if ( $order_id === null ) {
			throw new \Exception( 'Cannot find order' );
		}

		$order_service = new Bt_Ipay_Order( new WC_Order( $order_id ) );
		Bt_Ipay_Order_Lock::with(
			$order_id,
			fn() => $this->process_payment( $order_service, $payment_data, $is_loy, $payment_engine_id, $payment_status )
		);
	}

	private function process_payment(
		Bt_Ipay_Order $order_service,
		array $payment_data,
		bool $is_loy,
		string $payment_engine_id,
		string $payment_status
	) {
		$order_service->reload();

		$payment_id = $payment_data['ipay_id'];
		if ( $is_loy ) {
			$payment_id = $payment_data['loy_id'];
		}

		if ( $payment_status === Bt_Ipay_Payment_Storage::STATUS_REFUNDED ) {
			$is_full_refund = $this->add_refund( $payment_id, $order_service );
			if ( ! $is_full_refund ) {
				$payment_status = Bt_Ipay_Payment_Storage::STATUS_PARTIALLY_REFUNDED;
			}
		}

		$deposit = IPayStatuses::STATUS_DEPOSITED === $payment_status;
		$failed  = ( $deposit || IPayStatuses::STATUS_APPROVED === $payment_status ) && $this->has_failed();
		if ( $failed ) {
			$payment_status = IPayStatuses::STATUS_DECLINED;
			$this->payment_storage->record_if_unsettled( $payment_data['ipay_id'], $is_loy, $payment_status );
		} elseif ( $deposit ) {
			if ( ! $this->capture( $payment_data['ipay_id'], $payment_id, $is_loy ) ) {
				return;
			}
		} elseif ( $is_loy ) {
			if ( ! $this->is_stale_approval( $payment_status, $payment_data['loy_status'] ?? null ) ) {
				$this->update_loy_data( $order_service, $payment_data, $payment_status );
			}
		} elseif ( ! $this->is_stale_approval( $payment_status, $payment_data['status'] ?? null ) ) {
			$this->update_payment_status( $payment_engine_id, $payment_status );
		}

		// The admin may have captured the other leg during the payment details request.
		$current = $this->payment_storage->find_first_by_order_id( $order_service->get_id() );
		if ( ( $current['ipay_id'] ?? null ) !== $payment_data['ipay_id'] ) {
			return;
		}

		if ( ( $deposit || $failed ) && $payment_status !== $current[ $is_loy ? 'loy_status' : 'status' ] ) {
			return;
		}

		$adjust_total = ! $failed && ( $deposit || IPayStatuses::STATUS_REVERSED === $payment_status );
		$status       = Bt_Ipay_Payment_Storage::combined_status( $current );
		if ( $adjust_total && IPayStatuses::STATUS_DEPOSITED === $status ) {
			$captured_cents = Bt_Ipay_Payment_Storage::captured_cents( $current );
			if ( null !== $captured_cents ) {
				$order_service->reconcile_capture( $captured_cents );
			}
		}
		$this->update_order_status( $order_service, $status );
	}

	private function is_stale_approval( string $payment_status, ?string $stored_status ): bool {
		return $payment_status === Bt_Ipay_Payment_Storage::STATUS_APPROVED && Bt_Ipay_Payment_Storage::is_settled( $stored_status );
	}

	private function update_loy_data( Bt_Ipay_Order $order_service, array $payment_data, string $payment_status ) {
		$order_service->update_message(
			/* translators: %s: payment status */
			sprintf( esc_html__( 'Received loy status: `%s` via callback', 'bt-ipay-payments' ), esc_attr( $payment_status ) )
		);

		if ( $payment_status === Bt_Ipay_Payment_Storage::STATUS_APPROVED ) {
			$client          = new Bt_Ipay_Sdk_Client( new Bt_Ipay_Config() );
			$payment_details = $client->payment_details( new Bt_Ipay_Sdk_Common_Payload( $payment_data['ipay_id'] ) );
			$loy_amount      = $payment_details->get_loy_amount();

			$this->payment_storage->record_if_unsettled( $payment_data['ipay_id'], true, $payment_status, $payment_details->is_successful() ? $loy_amount : null );
			return;
		}

		$this->payment_storage->update_loy_status( $payment_data['ipay_id'], $payment_status );
	}

	private function get_payload( \stdClass $jwt ) {
		if (
			property_exists( $jwt, 'payload' ) &&
			$jwt->payload instanceof \stdClass
		) {
			return $jwt->payload;
		}
		throw new \Exception( 'Cannot find jwt payload' );
	}

	private function update_order_status( Bt_Ipay_Order $order_service, string $payment_status ) {

		$new_order_status = $this->get_new_order_status( $payment_status, $order_service );
		/* translators: %s: payment status */
		$message = sprintf( esc_html__( 'Received payment status: `%s` via callback', 'bt-ipay-payments' ), esc_attr( $payment_status ) );
		if ( $new_order_status !== null ) {
			$order_service->update_status_if_allowed( $new_order_status, $message );
			return;
		}
		$order_service->update_message( $message );
	}

	private function get_new_order_status( string $payment_status, Bt_Ipay_Order $order ): ?string {
		$mapping = array(
			Bt_Ipay_Payment_Storage::STATUS_REVERSED  => 'cancelled',
			Bt_Ipay_Payment_Storage::STATUS_APPROVED  => 'on-hold',
			Bt_Ipay_Payment_Storage::STATUS_REFUNDED  => 'refunded',
			Bt_Ipay_Payment_Storage::STATUS_DECLINED  => 'failed',
		);

		if (
			in_array(
				$payment_status,
				array(
					Bt_Ipay_Payment_Storage::STATUS_DEPOSITED,
					Bt_Ipay_Payment_Storage::STATUS_APPROVED,
				)
			) &&
			$this->has_failed()
		) {
			return 'failed';
		}

		if ( Bt_Ipay_Payment_Storage::STATUS_DEPOSITED === $payment_status ) {
			return $order->paid_status();
		}
		return $mapping[ $payment_status ] ?? null;
	}

	private function capture( string $ipay_id, string $payment_id, bool $is_loy ): bool {
		$client  = new Bt_Ipay_Sdk_Client( new Bt_Ipay_Config() );
		$details = $client->payment_details( new Bt_Ipay_Sdk_Common_Payload( $payment_id ) );
		$amount  = $details->get_total_available();
		if ( ! $details->is_successful() || IPayStatuses::STATUS_DEPOSITED !== $details->get_status() || $amount <= 0 ) {
			return false;
		}

		if ( $is_loy ) {
			$this->payment_storage->update_loy_status_and_amount( $ipay_id, IPayStatuses::STATUS_DEPOSITED, $amount );
		} else {
			$this->payment_storage->update_status_and_amount( $ipay_id, IPayStatuses::STATUS_DEPOSITED, $amount );
		}
		return true;
	}

	public function deduct_not_captured( float $total_captured, Bt_Ipay_Order $order_service ) {
		$order_service->reconcile_capture( Bt_Ipay_Formatter::to_cents( $total_captured ) );
	}

	/**
	 * Refund any missing amount, returns true if full refund
	 *
	 * @param string $payment_id
	 * @param Bt_Ipay_Order $order_service
	 *
	 * @return boolean
	 */
	private function add_refund( string $payment_id, Bt_Ipay_Order $order_service ): bool {
		$client          = new Bt_Ipay_Sdk_Client( new Bt_Ipay_Config() );
		$payment_details = $client->payment_details( new Bt_Ipay_Sdk_Common_Payload( $payment_id ) );

		$payment_total_refund = $payment_details->get_total_refunded();

		$available_amount = $payment_details->get_total_available();

		$refund_amount = $payment_total_refund - $order_service->get_total_refunded();
		if ( $refund_amount > 0 ) {
			wc_create_refund(
				array(
					'amount'   => $refund_amount,
					'order_id' => $order_service->get_id(),
				)
			);

			$order_service->update_message(
				/* translators: %s: payment amount */
				sprintf( esc_html__( 'Successfully refunded amount %s', 'bt-ipay-payments' ), wc_price( $refund_amount ) )
			);
		}

		return abs( $available_amount ) < 0.001;
	}

	private function update_payment_status( string $payment_engine_id, string $payment_status ): void {
		if ( $payment_status === Bt_Ipay_Payment_Storage::STATUS_APPROVED ) {
			$client          = new Bt_Ipay_Sdk_Client( new Bt_Ipay_Config() );
			$payment_details = $client->payment_details( new Bt_Ipay_Sdk_Common_Payload( $payment_engine_id ) );
			$amount          = $payment_details->get_amount();

			if ( $payment_details->is_successful() && $payment_details->get_loy_id() ) {
				$saved = $this->payment_storage->update_data(
					$payment_status,
					$amount,
					$payment_details->get_loy_id(),
					$payment_details->get_loy_amount(),
					$payment_engine_id
				);
				if ( false === $saved ) {
					throw new Bt_Ipay_Storage_Exception( 'Could not save the split authorization.' );
				}
				return;
			}
			$this->payment_storage->record_if_unsettled( $payment_engine_id, false, $payment_status, $payment_details->is_successful() ? $amount : null );
			return;
		}

		$this->payment_storage->update_status(
			$payment_engine_id,
			$payment_status
		);
	}

	/**
	 * Get payment id from the jwt
	 *
	 * @return string|null
	 */
	private function get_payment_engine_id(): ?string {
		if (
			property_exists( $this->payload, 'mdOrder' ) &&
			is_string( $this->payload->mdOrder )
		) {
			return $this->payload->mdOrder;
		}
		return null;
	}

	/**
	 * Payment/Authorization request has failed
	 *
	 * @return bool
	 */
	private function has_failed(): bool {
		if ( property_exists( $this->payload, 'status' ) && is_scalar( $this->payload->status ) ) {
			return (int) $this->payload->status !== 1;
		}
		return false;
	}


	/**
	 * Get payment status from the jwt
	 *
	 * @return string|null
	 */
	private function get_payment_status(): ?string {
		if (
			property_exists( $this->payload, 'operation' ) &&
			is_string( $this->payload->operation )
		) {
			return strtoupper( $this->payload->operation );
		}
		return null;
	}

	private function get_order_id( array $payment_data ): ?int {
		if ( array_key_exists( 'order_id', $payment_data ) ) {
			return (int) $payment_data['order_id'];
		}
		return null;
	}

	private function get_payment_data(): ?array {
		return $this->payment_storage->find_by_payment_engine_id( $this->get_payment_engine_id() );
	}

	private function get_payment_data_by_loy(): ?array {
		return $this->payment_storage->find_by_payment_loy_id( $this->get_payment_engine_id() );
	}
}
