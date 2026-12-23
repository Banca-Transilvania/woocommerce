<?php

use BTransilvania\Api\Model\IPayStatuses;

/**
 *
 * @link       https://btepos.ro/module-ecommerce
 * @since      1.0.0
 *
 * @package    Bt_Ipay
 * @subpackage Bt_Ipay/includes/admin
 */

/**
 *
 * @since      1.0.0
 * @package    Bt_Ipay
 * @subpackage Bt_Ipay/includes/admin
 * @author     Banca Transilvania <no-reply@btepos.ro>
 */
class Bt_Ipay_Admin_Meta_Box {

	private Bt_Ipay_Post_Request $request;

	private Bt_Ipay_Logger $logger;

	private Bt_Ipay_Payment_Storage $storage;

	public function __construct( Bt_Ipay_Post_Request $request ) {
		$this->request = $request;
		$this->logger  = new Bt_Ipay_Logger();
		$this->storage = new Bt_Ipay_Payment_Storage();
	}
	public function add_order_meta_box( $post ) {
		if ( $post === 'shop_order' || $post === 'woocommerce_page_wc-orders' ) {
			add_meta_box(
				'bt-ipay',
				esc_html__( 'BT Ipay', 'bt-ipay-payments' ),
				array( $this, 'render_order_meta_box' ),
				$post === 'shop_order' ? 'shop_order' : wc_get_page_screen_id( 'shop-order' ),
				'normal',
				'high'
			);
		}
	}
	public function render_order_meta_box( $post ) { //phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		include_once BT_IPAY_PLUGIN_PATH . 'includes/admin/bt-ipay-order-form-template.php';
	}

	/**
	 * Ajax request that captures the payment
	 *
	 * @return void
	 */
	public function ajax_capture_payment() {
		check_ajax_referer( 'bt_ipay_nonce' );
		$this->check_permission();
		$order_id     = $this->validate_capture_request();
		$payment_data = $this->get_payment_data( $order_id );

		if ( $payment_data === null || ! array_key_exists( 'ipay_id', $payment_data ) ) {
			$this->error( esc_html__( 'No payment found for this order', 'bt-ipay-payments' ) );
		}

		try {
			$result = new Bt_Ipay_Capture_Result();
			( new Bt_Ipay_Capture_Service( $result, $this->logger ) )->capture(
				$payment_data['ipay_id'],
				(float) $this->request->get( 'amount' )
			);

			$this->update_storage_status_and_amount(
				$result,
				Bt_Ipay_Payment_Storage::STATUS_DEPOSITED,
				$payment_data['ipay_id']
			);

			if ( $result->is_partial() ) {
				$this->get_order_service( $order_id )->update_message(
					sprintf(
					/* translators: %s: captured amount */
						esc_html__( 'Partially captured amount %s', 'bt-ipay-payments' ),
						wc_price( $result->get_total() )
					)
				);
				$this->error( $result->get_error_message() );
			}

			if ( $result->has_internal_error() || $result->has_error_message() ) {
				$this->error( $result->get_error_message() );
			}

			$message = sprintf(
				/* translators: %s: captured amount */
				esc_html__( 'Successfully captured amount %s', 'bt-ipay-payments' ),
				wc_price( $this->request->get( 'amount' ) )
			);
			$this->update_order( $order_id, $payment_data['ipay_id'], IPayStatuses::STATUS_DEPOSITED, $message );
			$this->notice( $message );

		} catch ( Bt_Ipay_Storage_Exception $e ) {
			$this->report_update_failure( $order_id, $e );
		} catch ( Bt_Ipay_Capture_Exception $th ) {
			$this->error(
				sprintf(
					/* translators: %s: error message */
					esc_html__( 'Could not capture payment: %s', 'bt-ipay-payments' ),
					esc_html( $th->getMessage() )
				)
			);
		}
	}

	public function deduct_not_captured( float $total_captured ) {
		$order_service = $this->get_order_service( $this->validate_request_order_number() );
		$order_service->reconcile_capture( Bt_Ipay_Formatter::to_cents( $total_captured ) );
	}

	/**
	 * Ajax request that cancels the payment
	 *
	 * @return void
	 */
	public function ajax_cancel_payment() {
		check_ajax_referer( 'bt_ipay_nonce' );
		$this->check_permission();
		$order_id     = $this->validate_request_order_number();
		$payment_data = $this->get_payment_data( $order_id );

		if ( $payment_data === null || ! array_key_exists( 'ipay_id', $payment_data ) ) {
			$this->error( esc_html__( 'No payment found for this order', 'bt-ipay-payments' ) );
		}

		try {
			$result = new Bt_Ipay_Cancel_Result();
			( new Bt_Ipay_Cancel_Service( $result, $this->logger ) )->cancel(
				$payment_data['ipay_id']
			);

			$this->update_storage_status(
				$result,
				Bt_Ipay_Payment_Storage::STATUS_REVERSED,
				$payment_data['ipay_id']
			);

			if ( $result->is_partial() ) {
				$this->get_order_service( $order_id )->update_message(
					sprintf(
						/* translators: %s: error message */
						esc_html__( 'Successfully cancel authorization %s', 'bt-ipay-payments' ),
						esc_html( $payment_data['loy_id'] )
					)
				);
				$this->error( $result->get_error_message() );
			}

			if ( $result->has_internal_error() || $result->has_error_message() ) {
				$this->error( $result->get_error_message() );
			}

			$message = esc_html__( 'Successfully cancel authorization/s', 'bt-ipay-payments' );

			$this->update_order( $order_id, $payment_data['ipay_id'], IPayStatuses::STATUS_REVERSED, $message );
			$this->notice( $message );
		} catch ( Bt_Ipay_Storage_Exception $e ) {
			$this->report_update_failure( $order_id, $e );
		} catch ( Bt_Ipay_Cancel_Exception $th ) {
			$this->error(
				sprintf(
					/* translators: %s: error message */
					esc_html__( 'Could not capture payment: %s', 'bt-ipay-payments' ),
					esc_html( $th->getMessage() )
				)
			);
		}
	}

	private function check_permission() {
		$current_user = wp_get_current_user();
		if ( ! in_array( 'administrator', $current_user->roles ) ) {
			$this->error( esc_html__( 'Only admin user can execute this action', 'bt-ipay-payments' ) );
		}
	}

	private function validate_capture_request(): int {
		$order_id = $this->validate_request_order_number();

		$amount = $this->request->get( 'amount' );
		if ( ! is_scalar( $amount ) || ! preg_match( '/^(?:\d+|\d*\.\d{1,2})$/D', (string) $amount ) || (float) $amount <= 0 ) {
			$this->error( esc_html__( 'Invalid form: A valid capture amount is required', 'bt-ipay-payments' ) );
		}
		return $order_id;
	}

	private function validate_request_order_number(): int {
		$order_id = $this->request->get( 'order_id' );
		if ( ! is_scalar( $order_id ) ) {
			$this->error( esc_html__( 'Invalid form: Order ID is required', 'bt-ipay-payments' ) );
		}
		return (int) $order_id;
	}

	/**
	 * Exit with error message
	 *
	 * @param string $message
	 *
	 * @return void
	 */
	private function error( string $message ) {
		$this->notice( $message, 'error' );
	}

	private function notice( string $message, string $type = 'success' ) {
		$response = array(
			'type'    => $type,
			'message' => $message,
		);
		set_transient(
			Bt_Ipay_Admin::get_admin_notice_key(),
			$response
		);
		wp_send_json( $response );
	}

	private function report_update_failure( int $order_id, \Exception $e ): void {
		$this->logger->error( "Could not update order $order_id. No retry scheduled. " . $e->getMessage() );
		$message = Bt_Ipay_Admin_Order_Update::manual_check_message( $order_id );
		if ( ! Bt_Ipay_Admin::queue_order_warning( get_current_user_id(), $order_id ) ) {
			$this->error( $message );
		}
		wp_send_json( array( 'type' => 'error', 'message' => $message ) );
	}

	private function update_order( int $order_id, string $payment_id, string $expected, string $message ): void {
		$update = new Bt_Ipay_Admin_Order_Update( $order_id, $payment_id, $expected, get_current_user_id() );
		try {
			$update->apply( $message );
		} catch ( \Exception $e ) {
			if ( $update->retry_after( $e ) ) {
				$this->error( esc_html__( 'BT iPay updated the payment. WooCommerce will retry the order update automatically.', 'bt-ipay-payments' ) );
			}
			$this->report_update_failure( $order_id, $e );
		}
	}

	public function retry_order_update( int $order_id, string $payment_id, string $expected, int $admin_id, int $attempt ): void {
		$update = new Bt_Ipay_Admin_Order_Update( $order_id, $payment_id, $expected, $admin_id );
		try {
			$update->apply();
		} catch ( \Exception $e ) {
			if ( $update->retry_after( $e, $attempt ) ) {
				return;
			}

			$this->logger->error( "Could not update order $order_id after $attempt retries. " . $e->getMessage() );
			Bt_Ipay_Admin::queue_order_warning( $admin_id, $order_id );
			throw $e;
		}
	}

	/**
	 * Get sdk client
	 *
	 * @return Bt_Ipay_Sdk_Client
	 */
	private function get_client(): Bt_Ipay_Sdk_Client {
		return new Bt_Ipay_Sdk_Client( new Bt_Ipay_Config() );
	}

	/**
	 * Get order service, read fresh from the database
	 *
	 * @return Bt_Ipay_Order
	 */
	private function get_order_service( int $order_id ): Bt_Ipay_Order {
		$order_service = new Bt_Ipay_Order(
			new WC_Order( $order_id )
		);
		$order_service->reload();
		return $order_service;
	}

	/**
	 * Get latest payment data for order
	 *
	 * @param integer $order_id
	 *
	 * @return array|null
	 */
	private function get_payment_data( int $order_id ) {
		return $this->storage->find_first_by_order_id( $order_id );
	}

	/**
	 * Get all payment request for this order
	 *
	 * @param integer $order_id
	 *
	 * @return array
	 */
	protected function get_all_payments( int $order_id ): array {
		return $this->storage->all_by_order_id( $order_id );
	}

	/**
	 * Update status with amount
	 *
	 * @param Bt_Ipay_Capture_Result $result
	 * @param string $status
	 * @param string $payment_engine_id
	 *
	 * @return void
	 */
	protected function update_storage_status_and_amount(
		Bt_Ipay_Capture_Result $result,
		string $status,
		string $payment_engine_id
	) {
		if ( $result->has_payment() ) {
			$this->storage->record_if_unsettled( $payment_engine_id, false, $status, $result->get_pay_amount() );
		}

		if ( $result->is_payment_cancelled() ) {
			$this->storage->record_if_unsettled( $payment_engine_id, false, Bt_Ipay_Payment_Storage::STATUS_REVERSED );
		}

		$loy_amount = $result->get_deposited_loy_amount();
		if ( $loy_amount > 0 ) {
			$this->storage->record_if_unsettled( $payment_engine_id, true, $status, $loy_amount, $result->get_loy_id() );
		}
	}

	/**
	 * Update status of the payments
	 *
	 * @param Bt_Ipay_Action_Result $result
	 * @param string $status
	 * @param string $payment_engine_id
	 *
	 * @return void
	 */
	protected function update_storage_status(
		Bt_Ipay_Action_Result $result,
		string $status,
		string $payment_engine_id
	) {
		if ( $result->has_payment() ) {
			$this->storage->record_if_unsettled( $payment_engine_id, false, $status );
		}

		if ( $result->has_loy() ) {
			$this->storage->record_if_unsettled( $payment_engine_id, true, $status );
		}
	}

	protected function can_show_form( ?array $payment_data ) {
		if ( ! is_array( $payment_data ) || ! array_key_exists( 'status', $payment_data ) ) {
			return false;
		}
		return $payment_data['status'] === Bt_Ipay_Payment_Storage::STATUS_APPROVED;
	}

	protected function get_approved_amount( ?array $payment_data ): float {
		$total = 0.0;
		if ( isset( $payment_data['amount'] ) ) {
			$total += floatval( $payment_data['amount'] );
		}

		if (
			isset( $payment_data['loy_amount'], $payment_data['loy_status'] ) &&
			$payment_data['loy_status'] === Bt_Ipay_Payment_Storage::STATUS_APPROVED
		) {
			$total += floatval( $payment_data['loy_amount'] );
		}

		return $total;
	}
}
