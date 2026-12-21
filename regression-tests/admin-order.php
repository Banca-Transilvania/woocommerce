<?php
/**
 * Run on a disposable WooCommerce test site with the iPay tables installed.
 * wp eval-file /path/to/regression-tests/admin-order.php woocommerce --use-include --skip-plugins=bt-ipay-payments --user=admin
 * Repeat with woocommerce_digital_products. All order and payment writes run in a transaction.
 */

use BTransilvania\Api\Model\Response\DepositResponse;
use BTransilvania\Api\Model\Response\GetOrderStatusResponseModel;
use BTransilvania\Api\Model\Response\RefundResponse;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

function check_result( bool $passed, string $message ): void {
	if ( ! $passed ) {
		throw new RuntimeException( $message );
	}
}

class Test_Bank {
	public static array $operations = array();
	public static ?string $loyalty = null;
	public static int $deposited = 0;
	public static int $loyalty_deposited = 0;
	public static ?Fiber $callback = null;

	public function getOrderStatusExtended( $request ) {
		if ( Fiber::getCurrent() && Fiber::getCurrent() === self::$callback ) {
			Fiber::suspend();
		}
		$deposited = $request['orderId'] === self::$loyalty ? self::$loyalty_deposited : self::$deposited;
		$response  = new GetOrderStatusResponseModel();
		$response->setResponse(
			(object) array(
				'paymentAmountInfo'   => (object) array(
					'paymentState'    => $deposited ? 'DEPOSITED' : 'APPROVED',
					'depositedAmount' => $deposited,
				),
				'merchantOrderParams' => self::$loyalty ? array( (object) array( 'name' => 'loyaltyAmount', 'value' => 400 ) ) : array(),
				'attributes'          => self::$loyalty ? array( (object) array( 'name' => 'loyalties', 'value' => 'id:' . self::$loyalty ) ) : array(),
			)
		);
		return $response;
	}

	public function deposit( $request ) {
		self::$operations[] = array( 'capture', $request['orderId'], (int) $request['amount'] );
		if ( $request['orderId'] !== self::$loyalty ) {
			self::$deposited = (int) $request['amount'];
			self::$callback?->start();
		} else {
			self::$loyalty_deposited = (int) $request['amount'];
		}
		return new DepositResponse();
	}

	public function reverse( $request ) {
		self::$operations[] = array( 'cancel', $request['orderId'] );
		return new RefundResponse();
	}
}

class Test_Ajax_Exit extends Exception {}

function admin_request( int $order_id, string $operation, float $amount ) {
	$_POST    = array( 'order_id' => $order_id, 'amount' => $amount );
	$_REQUEST = array( '_ajax_nonce' => wp_create_nonce( 'bt_ipay_nonce' ) );
	ob_start();
	try {
		do_action( "wp_ajax_bt_ipay_$operation" );
		throw new RuntimeException( 'No AJAX response' );
	} catch ( Test_Ajax_Exit $e ) {
		return json_decode( ob_get_contents(), true, 512, JSON_THROW_ON_ERROR );
	} finally {
		ob_end_clean();
		$_POST = $_REQUEST = array();
	}
}

function bank_callback( string $payment_id, string $operation ): void {
	$payload = (object) array( 'mdOrder' => $payment_id, 'operation' => $operation, 'status' => 1 );
	( new Bt_Ipay_Webhook_Processor( (object) array( 'payload' => $payload ) ) )->process();
}

function test_order( bool $split = false, bool $virtual = false, bool $taxable = false ): array {
	$order   = wc_create_order();
	$product = new WC_Product_Simple();
	$product->set_name( 'Test' );
	$product->set_virtual( $virtual );
	$product->set_price( $taxable ? 8.33 : 10 );
	$product->set_tax_status( $taxable ? 'taxable' : 'none' );
	$product->save();
	$order->add_product( $product );
	$order->set_shipping_country( 'RO' );
	$order->set_billing_country( 'RO' );
	$order->calculate_totals( $taxable );
	$order->update_status( 'on-hold' );

	Test_Bank::$operations        = array();
	Test_Bank::$deposited         = 0;
	Test_Bank::$loyalty_deposited = 0;
	Test_Bank::$loyalty           = $split ? wp_generate_uuid4() : null;
	$card                         = wp_generate_uuid4();
	$storage                      = new Bt_Ipay_Payment_Storage();
	$storage->create( $order->get_id(), $card );
	$storage->update_data( 'APPROVED', $split ? 6 : 10, Test_Bank::$loyalty, $split ? 4 : 0, $card );
	return array( $order->get_id(), $card, Test_Bank::$loyalty );
}

function while_locked( int $id, callable $action ) {
	global $wpdb;
	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$name  = $wpdb->prefix . 'bt_ipay_order_' . $id;
	check_result( '1' === (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ), 'Cannot hold test lock' );
	$no_wait = fn( $sql ) => str_starts_with( $sql, 'SELECT GET_LOCK(' ) ? preg_replace( '/, [0-9]+\)$/', ', 0)', $sql ) : $sql;
	add_filter( 'query', $no_wait );
	try {
		return $action();
	} finally {
		remove_filter( 'query', $no_wait );
		$other->close();
	}
}

function queued_capture( array &$jobs, float $amount = 6 ): array {
	list( $id, $card ) = test_order();
	$response = while_locked( $id, fn() => admin_request( $id, 'capture', $amount ) );
	check_result( 'error' === $response['type'] && 1 === count( $jobs ), 'Expected one queued capture update' );
	return array( $id, $card, array_shift( $jobs ) );
}

global $wpdb;
$tree = $args[0] ?? '';
check_result( in_array( $tree, array( 'woocommerce', 'woocommerce_digital_products' ), true ), 'Choose a plugin tree' );
check_result( ! class_exists( 'Bt_Ipay' ) && class_alias( Test_Bank::class, 'BTransilvania\Api\IPayClient' ), 'Skip the installed iPay plugin' );
require dirname( __DIR__ ) . "/$tree/bt-ipay-payments.php";

add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'woocommerce_logger_log_message', '__return_null' );
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', fn() => fn() => throw new Test_Ajax_Exit() );
$jobs = array();
add_action(
	'action_scheduler_stored_action',
	function ( $id ) use ( &$jobs ) {
		$action = ActionScheduler::store()->fetch_action( $id );
		if ( str_starts_with( $action->get_hook(), 'bt_ipay_' ) ) {
			$jobs[] = $action;
		}
	}
);

$wpdb->query( 'START TRANSACTION' );
try {
	$transitions = array();
	add_action(
		'woocommerce_order_status_changed',
		function ( $id, $from, $to ) use ( &$transitions ) {
			if ( 'on-hold' === $from ) {
				$transitions[ $id ][] = $to;
			}
		},
		10,
		3
	);

	list( $id, $card ) = test_order();
	Test_Bank::$callback = new Fiber(
		function () use ( $card ) {
			Test_Bank::$callback  = null;
			Test_Bank::$deposited = 800;
			bank_callback( $card, 'DEPOSITED' );
		}
	);
	admin_request( $id, 'capture', 6 );
	check_result( 8.0 === (float) ( new WC_Order( $id ) )->get_total(), 'Admin overwrote a callback received during capture' );

	list( $id, $card, $job ) = queued_capture( $jobs );
	( new Bt_Ipay_Payment_Storage() )->update_data( 'DEPOSITED', 10, null, 0, $card );
	$job->execute();
	check_result( 6.0 === (float) ( new WC_Order( $id ) )->get_total(), 'Return page replaced the captured amount with the authorization' );

	list( $id, $card, $job ) = queued_capture( $jobs );
	Test_Bank::$deposited = 800;
	bank_callback( $card, 'DEPOSITED' );
	$job->execute();
	$job->execute();
	$updated = new WC_Order( $id );
	check_result( 8.0 === (float) $updated->get_total() && 1 === count( $updated->get_fees() ), 'Retry used the outdated 6 RON capture' );

	list( $id, $card, $loyalty ) = test_order( true );
	while_locked( $id, fn() => admin_request( $id, 'capture', 2 ) );
	bank_callback( $loyalty, 'DEPOSITED' );
	bank_callback( $card, 'REVERSED' );
	array_shift( $jobs )->execute();
	check_result( 2.0 === (float) ( new WC_Order( $id ) )->get_total(), 'Loyalty authorization replaced a smaller deposit' );

	list( $id, $card, $job ) = queued_capture( $jobs );
	$job->execute();
	Test_Bank::$deposited = 800;
	bank_callback( $card, 'DEPOSITED' );
	$updated = new WC_Order( $id );
	check_result( 8.0 === (float) $updated->get_total() && 1 === count( $updated->get_fees() ), 'Later callback did not replace the first adjustment' );
	Test_Bank::$deposited = 1000;
	bank_callback( $card, 'DEPOSITED' );
	check_result( 10.0 === (float) ( new WC_Order( $id ) )->get_total(), 'Full capture left an adjustment' );

	foreach ( array( true, false ) as $loyalty_first ) {
		list( $id, $card, $loyalty ) = test_order( true, true );
		$response = while_locked( $id, fn() => admin_request( $id, 'capture', 4 ) );
		check_result( 'error' === $response['type'] && 1 === count( $jobs ), 'Expected one queued update and a lock error' );
		$callbacks = array( array( $loyalty, 'DEPOSITED' ), array( $card, 'REVERSED' ) );
		foreach ( $loyalty_first ? $callbacks : array_reverse( $callbacks ) as $callback ) {
			bank_callback( ...$callback );
		}
		$job = array_shift( $jobs );
		$job->execute();
		$job->execute();

		$updated = new WC_Order( $id );
		$target  = 'woocommerce' === $tree ? 'processing' : 'completed';
		check_result( array( $target ) === $transitions[ $id ], 'Expected one status change' );
		check_result( 4.0 === (float) $updated->get_total(), 'Expected 4 RON after recovery, got ' . $updated->get_total() );
		check_result( 1 === count( $updated->get_fees() ), 'Duplicate deduction' );
		check_result( array( array( 'capture', $loyalty, 400 ), array( 'cancel', $card ) ) === Test_Bank::$operations, 'Bank operation repeated' );
	}

	foreach ( array( 'capture' => 'processing', 'cancel' => 'cancelled' ) as $operation => $target ) {
		list( $id, $card ) = test_order();
		while_locked( $id, fn() => admin_request( $id, $operation, 9.99 ) );
		$job = array_shift( $jobs );
		while_locked( $id, fn() => $job->execute() );
		check_result( 'on-hold' === ( new WC_Order( $id ) )->get_status(), 'Changed order without lock' );
		check_result( 1 === count( $jobs ), 'Expected another retry after contention' );
		$retry = array_shift( $jobs );
		$retry->execute();
		$retry->execute();
		$expected_total = 'capture' === $operation ? 9.99 : 10.0;
		check_result( $expected_total === (float) ( new WC_Order( $id ) )->get_total(), 'Wrong total after retry' );
		check_result( array( $target ) === $transitions[ $id ], 'Wrong transition after retry' );
		check_result( 1 === count( Test_Bank::$operations ), 'Bank operation repeated on retry' );

		list( $id, $card ) = test_order();
		$response = admin_request( $id, $operation, 10 );
		bank_callback( $card, 'capture' === $operation ? 'DEPOSITED' : 'REVERSED' );
		check_result( 'success' === $response['type'] && empty( $jobs ), 'Uncontested admin action failed' );
		check_result( array( $target ) === $transitions[ $id ], 'Duplicate status change after admin action' );
	}

	// Pause the callback after its order read, then let it finish as the admin waits for the lock.
	foreach ( array( false, true ) as $split ) {
		list( $id, $card )   = test_order( $split );
		Test_Bank::$callback = new Fiber( fn() => bank_callback( $card, 'DEPOSITED' ) );
		$finish_callback     = function ( $sql ) {
			if ( str_starts_with( $sql, 'SELECT GET_LOCK(' ) && Test_Bank::$callback->isSuspended() ) {
				Test_Bank::$callback->resume();
			}
			return $sql;
		};
		add_filter( 'query', $finish_callback );
		$response = admin_request( $id, 'capture', 10 );
		remove_filter( 'query', $finish_callback );
		check_result( Test_Bank::$callback->isTerminated() && 'success' === $response['type'], 'Admin did not wait for callback' );
		check_result( array( 'processing' ) === $transitions[ $id ], 'Repeated on-hold to processing transition' );
		Test_Bank::$callback = null;
		check_result( 10.0 === (float) ( new WC_Order( $id ) )->get_total(), 'Concurrent card callback deducted captured loyalty' );
	}

	foreach ( array( true, false ) as $card_first ) {
		list( $id, $card, $loyalty ) = test_order( true );
		Test_Bank::$deposited         = 300;
		Test_Bank::$loyalty_deposited = 400;
		bank_callback( $card_first ? $card : $loyalty, 'DEPOSITED' );
		check_result( 10.0 === (float) ( new WC_Order( $id ) )->get_total(), 'Deducted before both legs settled' );
		bank_callback( $card_first ? $loyalty : $card, 'DEPOSITED' );
		$updated = new WC_Order( $id );
		check_result( 7.0 === (float) $updated->get_total() && 1 === count( $updated->get_fees() ), 'Wrong split total' );
	}

	list( $id, $card, $job ) = queued_capture( $jobs );
	( new Bt_Ipay_Payment_Storage() )->update_status( $card, 'REFUNDED' );
	$job->execute();
	$updated = new WC_Order( $id );
	check_result( 'on-hold' === $updated->get_status() && 10.0 === (float) $updated->get_total(), 'Stale retry changed a refunded payment' );

	list( $id, $card, $job ) = queued_capture( $jobs );
	$storage = new Bt_Ipay_Payment_Storage();
	$new_id  = wp_generate_uuid4();
	$storage->create( $id, $new_id );
	$storage->update_data( 'APPROVED', 10, null, 0, $new_id );
	$wpdb->update( $wpdb->prefix . 'bt_ipay_payments', array( 'created_at' => '2025-01-01 00:00:00' ), array( 'order_id' => $id ) );
	check_result( $new_id === $storage->find_first_by_order_id( $id )['ipay_id'], 'Same-second lookup picked the older payment' );
	check_result( $new_id === $storage->all_by_order_id( $id )[0]['ipay_id'], 'Payment history is out of order' );
	$job->execute();
	check_result( 'on-hold' === ( new WC_Order( $id ) )->get_status(), 'Stale retry changed a replacement payment' );

	list( $id, $card, $loyalty ) = test_order( true );
	while_locked( $id, fn() => admin_request( $id, 'cancel', 0 ) );
	bank_callback( $card, 'APPROVED' );
	bank_callback( $loyalty, 'APPROVED' );
	array_shift( $jobs )->execute();
	$payment = $storage->find_first_by_order_id( $id );
	check_result( 'REVERSED' === $payment['status'] && 'REVERSED' === $payment['loy_status'], 'Late approval undid cancellation' );
	check_result( 'cancelled' === ( new WC_Order( $id ) )->get_status(), 'Late approval blocked cancellation recovery' );

	list( $id, $card ) = test_order();
	while_locked( $id, fn() => admin_request( $id, 'cancel', 0 ) );
	$storage->update_data( 'APPROVED', 10, null, 0, $card );
	array_shift( $jobs )->execute();
	check_result( 'cancelled' === ( new WC_Order( $id ) )->get_status(), 'Late return page approval undid cancellation' );

	list( $id, $card ) = test_order();
	Test_Bank::$callback = new Fiber( fn() => bank_callback( $card, 'APPROVED' ) );
	Test_Bank::$callback->start();
	check_result( Test_Bank::$callback->isSuspended(), 'Expected an in-flight approval' );
	// The callback already holds the real lock on this connection. Simulate a separate admin connection timing out.
	$timeout = fn( $sql ) => str_starts_with( $sql, 'SELECT GET_LOCK(' ) ? 'SELECT 0' : $sql;
	add_filter( 'query', $timeout );
	admin_request( $id, 'cancel', 0 );
	remove_filter( 'query', $timeout );
	Test_Bank::$callback->resume();
	Test_Bank::$callback = null;
	array_shift( $jobs )->execute();
	check_result( 'cancelled' === ( new WC_Order( $id ) )->get_status(), 'In-flight approval undid cancellation' );

	list( $id, $card, $job ) = queued_capture( $jobs );
	$admin_id = get_current_user_id();
	delete_transient( Bt_Ipay_Admin::get_admin_notice_key() );
	wp_set_current_user( 0 );
	add_filter( 'pre_as_schedule_single_action', '__return_zero' );
	try {
		while_locked( $id, fn() => $job->execute() );
		throw new RuntimeException( 'Rescheduling failure should fail the action' );
	} catch ( Bt_Ipay_Order_Lock_Exception $e ) {
		check_result( empty( $jobs ), 'Unexpected retry after scheduling failed' );
	} finally {
		remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
		wp_set_current_user( $admin_id );
	}
	$warning = get_transient( Bt_Ipay_Admin::get_admin_notice_key() );
	check_result( 'error' === ( $warning['type'] ?? null ) && str_contains( $warning['message'], (string) $id ), 'No rescheduling warning for the original administrator' );

	list( $id ) = test_order();
	while_locked( $id, fn() => admin_request( $id, 'cancel', 0 ) );
	try {
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$job = array_shift( $jobs );
			while_locked( $id, fn() => $job->execute() );
		}
		throw new RuntimeException( 'Exhausted lock retries must fail visibly' );
	} catch ( Bt_Ipay_Order_Lock_Exception $e ) {
		check_result( 3 === $attempt && empty( $jobs ), 'Unexpected retry count' );
	}

	list( $id ) = test_order();
	add_filter( 'pre_as_schedule_single_action', '__return_zero' );
	$response = while_locked( $id, fn() => admin_request( $id, 'capture', 6 ) );
	remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
	check_result( 'error' === $response['type'] && empty( $jobs ) && str_contains( $response['message'], 'manually' ), 'Missing queue failure warning' );

	add_filter( 'pre_option_woocommerce_calc_taxes', fn() => 'yes' );
	add_filter( 'pre_option_woocommerce_prices_include_tax', fn() => 'no' );
	add_filter( 'woocommerce_find_rates', fn() => array( 99876 => array( 'rate' => '20.0000', 'label' => 'Test', 'shipping' => 'no', 'compound' => 'no' ) ) );
	list( $id, $card, $loyalty ) = test_order( true, true, true );
	check_result( 10.0 === (float) ( new WC_Order( $id ) )->get_total(), 'Expected 10 RON including VAT' );
	while_locked( $id, fn() => admin_request( $id, 'capture', 4 ) );
	$job = array_shift( $jobs );
	$job->execute();
	bank_callback( $loyalty, 'DEPOSITED' );
	bank_callback( $card, 'REVERSED' );
	$job->execute();
	$updated = new WC_Order( $id );
	check_result( 4.0 === (float) $updated->get_total(), 'Taxable capture total was ' . $updated->get_total() );
	check_result( 0.67 === (float) $updated->get_total_tax() && 1 === count( $updated->get_fees() ), 'Wrong VAT or duplicate fee' );

	WP_CLI::success( "$tree admin order regressions" );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
