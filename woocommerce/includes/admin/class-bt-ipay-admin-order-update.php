<?php

use BTransilvania\Api\Model\IPayStatuses;

/** Reconcile a completed bank operation without replaying it or relying on the original request. */
class Bt_Ipay_Admin_Order_Update {

	public const RETRY_HOOK = 'bt_ipay_retry_order_update';

	private const MAX_RETRIES = 3;

	public function __construct(
		private int $order_id,
		private string $payment_id,
		private string $expected_status,
		private int $admin_id
	) {}

	public function retry_after( \Exception $error, int $attempt = 0 ): bool {
		if ( ! ( $error instanceof Bt_Ipay_Order_Lock_Exception ) || $attempt >= self::MAX_RETRIES ) {
			return false;
		}

		++$attempt;
		try {
			return (bool) as_schedule_single_action(
				time() + MINUTE_IN_SECONDS * $attempt,
				self::RETRY_HOOK,
				array( $this->order_id, $this->payment_id, $this->expected_status, $this->admin_id, $attempt ),
				'bt-ipay'
			);
		} catch ( \Exception $e ) {
			( new Bt_Ipay_Logger() )->error( $e->getMessage() );
			return false;
		}
	}

	public static function manual_check_message( int $order_id ): string {
		return sprintf(
			/* translators: %d: order ID */
			esc_html__( 'BT iPay updated the payment. Check the status and total of order #%d manually.', 'bt-ipay-payments' ),
			$order_id
		);
	}

	public function apply( string $message = '' ): void {
		Bt_Ipay_Order_Lock::with( $this->order_id, fn() => $this->reconcile_payment( $message ) );
	}

	private function reconcile_payment( string $message ): void {
		$payment = ( new Bt_Ipay_Payment_Storage() )->find_first_by_order_id( $this->order_id );
		if ( ! $payment ) {
			throw new Bt_Ipay_Storage_Exception( 'Payment record not found.' );
		}
		if ( $payment['ipay_id'] !== $this->payment_id ) {
			return;
		}

		$status = Bt_Ipay_Payment_Storage::combined_status( $payment );
		if ( $status !== $this->expected_status ) {
			if ( ! Bt_Ipay_Payment_Storage::is_settled( $status ) ) {
				throw new Bt_Ipay_Storage_Exception( 'Payment settlement is incomplete.' );
			}
			return;
		}

		$order = new Bt_Ipay_Order( new WC_Order( $this->order_id ) );
		$order->reload();
		if ( ! in_array( $order->get_status(), array( 'on-hold', 'processing', 'completed' ), true ) ) {
			return;
		}

		if ( IPayStatuses::STATUS_DEPOSITED === $status ) {
			$captured_cents = Bt_Ipay_Payment_Storage::captured_cents( $payment );
			if ( null === $captured_cents ) {
				throw new \RuntimeException( "Incomplete capture for order $this->order_id." );
			}
			$order->reconcile_capture( $captured_cents );
			$target = $order->paid_status();
		} elseif ( IPayStatuses::STATUS_REVERSED === $status ) {
			$target = 'cancelled';
		} else {
			return;
		}

		if ( 'on-hold' === $order->get_status() ) {
			if ( ! $order->update_status( $target, $message ) ) {
				throw new Bt_Ipay_Storage_Exception( 'Could not save order status.' );
			}
		} elseif ( '' !== $message ) {
			$order->update_message( $message );
		}
	}
}
