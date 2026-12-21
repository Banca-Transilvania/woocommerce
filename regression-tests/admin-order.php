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
	public static ?Fiber $callback = null;

	public function getOrderStatusExtended( $request ) {
		if ( Fiber::getCurrent() && Fiber::getCurrent() === self::$callback ) {
			Fiber::suspend();
		}
		$response = new GetOrderStatusResponseModel();
		$response->setResponse(
			(object) array(
				'paymentAmountInfo'   => (object) array(
					'paymentState'    => self::$deposited ? 'DEPOSITED' : 'APPROVED',
					'depositedAmount' => self::$deposited,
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
		}
		self::$callback?->start();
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

function test_order( bool $split = false, bool $virtual = false ): array {
	$order   = wc_create_order();
	$product = new WC_Product_Simple();
	$product->set_name( 'Test' );
	$product->set_virtual( $virtual );
	$product->set_price( 10 );
	$product->set_tax_status( 'none' );
	$product->save();
	$order->add_product( $product );
	$order->calculate_totals( false );
	$order->update_status( 'on-hold' );

	Test_Bank::$operations = array();
	Test_Bank::$deposited  = 0;
	Test_Bank::$loyalty    = $split ? wp_generate_uuid4() : null;
	$card                  = wp_generate_uuid4();
	$storage               = new Bt_Ipay_Payment_Storage();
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
	list( $id, $card )   = test_order();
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

	list( $id, $card ) = test_order();
	while_locked( $id, fn() => admin_request( $id, 'capture', 6 ) );
	( new Bt_Ipay_Payment_Storage() )->update_status( $card, 'REFUNDED' );
	array_shift( $jobs )->execute();
	$updated = new WC_Order( $id );
	check_result( 'on-hold' === $updated->get_status() && 10.0 === (float) $updated->get_total(), 'Stale retry changed a refunded payment' );

	list( $id, $card ) = test_order();
	while_locked( $id, fn() => admin_request( $id, 'capture', 6 ) );
	$wpdb->update( $wpdb->prefix . 'bt_ipay_payments', array( 'ipay_id' => wp_generate_uuid4() ), array( 'ipay_id' => $card ) );
	array_shift( $jobs )->execute();
	check_result( 'on-hold' === ( new WC_Order( $id ) )->get_status(), 'Stale retry changed a replacement payment' );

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

	WP_CLI::success( "$tree admin order regressions" );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
