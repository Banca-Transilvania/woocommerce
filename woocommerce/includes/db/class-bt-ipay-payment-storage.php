<?php

use BTransilvania\Api\Model\IPayStatuses;

/**
 *
 * @link       https://btepos.ro/module-ecommerce
 * @since      1.0.0
 *
 * @package    Bt_Ipay
 * @subpackage Bt_Ipay/includes/db
 */

/**
 *
 * @since      1.0.0
 * @package    Bt_Ipay
 * @subpackage Bt_Ipay/includes/db
 * @author     Banca Transilvania <no-reply@btepos.ro>
 */
class Bt_Ipay_Payment_Storage {


	public const STATUS_DEPOSITED           = 'DEPOSITED';
	public const STATUS_APPROVED            = 'APPROVED';
	public const STATUS_DECLINED            = 'DECLINED';
	public const STATUS_REVERSED            = 'REVERSED';
	public const STATUS_PARTIALLY_REFUNDED  = 'PARTIALLY_REFUNDED';
	public const STATUS_REFUNDED            = 'REFUNDED';
	public const STATUS_VALIDATION_FINISHED = 'VALIDATION_FINISHED';
	/**
	 * Create new database payment record
	 *
	 * @return void
	 */
	public function create(
		int $order_id,
		string $payment_engine_id
	) {
		global $wpdb;

		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->replace(
			self::table_name(),
			array(
				'order_id'          => $order_id,
				'ipay_id'           => $payment_engine_id,
				'status'            => 'CREATED',
				'created_at'        => ( new \DateTime() )->format( 'Y-m-d H:i:s' ),
			)
		);
	}

	public static function combined_status( array $payment ): string {
		$card    = empty( $payment['status'] ) ? null : $payment['status'];
		$loyalty = empty( $payment['loy_status'] ) ? null : $payment['loy_status'];
		return IPayStatuses::getCombinedStatus( $card, $loyalty ) ?? '';
	}

	/** Count only deposits. A split payment is incomplete until both authorizations are resolved. */
	public static function captured_cents( array $payment ): ?int {
		$cents = 0;
		foreach ( array( '', 'loy_' ) as $prefix ) {
			if ( 'loy_' === $prefix && empty( $payment['loy_id'] ) && empty( $payment['loy_status'] ) ) {
				continue;
			}

			$status = $payment[ $prefix . 'status' ];
			if ( self::STATUS_DEPOSITED === $status ) {
				$amount = Bt_Ipay_Formatter::to_cents( (float) $payment[ $prefix . 'amount' ] );
				if ( $amount <= 0 ) {
					return null;
				}
				$cents += $amount;
			} elseif ( ! in_array( $status, array( self::STATUS_REVERSED, self::STATUS_DECLINED ), true ) ) {
				return null;
			}
		}

		return $cents > 0 ? $cents : null;
	}

	public static function is_settled( ?string $status ): bool {
		return in_array( $status, array( self::STATUS_DEPOSITED, self::STATUS_REVERSED, self::STATUS_PARTIALLY_REFUNDED, self::STATUS_REFUNDED ), true );
	}

	public function record_if_unsettled( string $ipay_id, bool $loyalty, string $status, ?float $amount = null, ?string $loy_id = null ): void {
		$this->write_leg( $ipay_id, $loyalty, $status, $amount, $loy_id, false );
	}

	public function update_status( string $payment_engine_id, string $status ) {
		global $wpdb;

		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->update(
			self::table_name(),
			array(
				'status' => $status,
			),
			array(
				'ipay_id' => $payment_engine_id,
			),
			array(
				'%s',
			),
			array(
				'%s',
			)
		);
	}


	public function update_status_and_amount( string $payment_engine_id, string $status, float $amount ) {
		return $this->write_leg( $payment_engine_id, false, $status, $amount, null, true );
	}

	public function update_loy_status( string $payment_engine_id, string $status ) {
		global $wpdb;

		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->update(
			self::table_name(),
			array(
				'loy_status' => $status,
			),
			array(
				'ipay_id' => $payment_engine_id,
			),
			array(
				'%s',
			),
			array(
				'%s',
			)
		);
	}

	public function update_loy_status_and_amount( string $payment_engine_id, string $status, float $amount ) {
		return $this->write_leg( $payment_engine_id, true, $status, $amount, null, true );
	}

	/** A callback can correct an earlier deposit, but cannot undo a refund or reversal. */
	private function write_leg( string $ipay_id, bool $loyalty, string $status, ?float $amount, ?string $loy_id, bool $allow_correction ): int {
		global $wpdb;

		$payment = $this->find_by_payment_engine_id( $ipay_id );
		if ( ! $payment ) {
			throw new Bt_Ipay_Storage_Exception( 'Payment record not found.' );
		}

		$column  = $loyalty ? 'loy_status' : 'status';
		$current = $payment[ $column ];
		$correct = $allow_correction && self::STATUS_DEPOSITED === $status && self::STATUS_DEPOSITED === $current;
		if ( self::is_settled( $current ) && ! $correct ) {
			return 0;
		}

		$data = array( $column => $status );
		if ( $loyalty && $loy_id && empty( $payment['loy_id'] ) ) {
			$data['loy_id'] = $loy_id;
		}
		if ( $amount > 0 ) {
			$data[ $loyalty ? 'loy_amount' : 'amount' ] = $amount;
		}

		// Compare the observed status so a concurrent settlement wins.
		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update( self::table_name(), $data, array( 'ipay_id' => $ipay_id, $column => $current ) );
		if ( false === $result ) {
			throw new Bt_Ipay_Storage_Exception( 'Could not update payment storage.' );
		}
		return $result;
	}

	/**
	 * Store the return page response without overwriting settled amounts.
	 *
	 * @return int|false
	 */
	public function update_data(
		string $status,
		float $amount,
		?string $loy_id,
		float $loy_amount,
		string $payment_engine_id
	) {
		global $wpdb;

		$where = array( 'ipay_id' => $payment_engine_id );
		$data  = array(
			'status'     => $status,
			'amount'     => $amount,
			'loy_id'     => $loy_id,
			'loy_amount' => $loy_amount,
			'loy_status' => $loy_id === null ? '' : ( $status === self::STATUS_REVERSED ? self::STATUS_DECLINED : $status ),
		);

		// The return page may supply missing loyalty details after a callback settled the card.
		if ( self::STATUS_APPROVED === $status || self::STATUS_DEPOSITED === $status ) {
			$current = $this->find_by_payment_engine_id( $payment_engine_id );
			if ( ! $current ) {
				return 0;
			}
			$where['status']     = $current['status'];
			$where['loy_status'] = $current['loy_status'];
			if ( self::is_settled( $current['status'] ) || ( self::STATUS_DEPOSITED === $status && $amount <= 0 ) ) {
				unset( $data['status'], $data['amount'] );
			}
			if ( ! empty( $current['loy_id'] ) || null === $loy_id ) {
				unset( $data['loy_id'] );
			}
			// The card response reports the loyalty authorization, not the loyalty deposit.
			if ( self::STATUS_DEPOSITED === $status || self::is_settled( $current['loy_status'] ) || null === $loy_id ) {
				unset( $data['loy_status'], $data['loy_amount'] );
			}
		}

		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $data ? $wpdb->update( self::table_name(), $data, $where ) : 0;
	}

	/**
	 * Find data by payment engine id
	 *
	 * @param string $payment_engine_id
	 *
	 * @return array|null
	 */
	public function find_by_payment_engine_id( string $payment_engine_id ): ?array {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}bt_ipay_payments WHERE `ipay_id` = %s ORDER BY created_at DESC, id DESC LIMIT 1",
			array( $payment_engine_id )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results( $sql, ARRAY_A );
		if ( count( $results ) ) {
			return $results[0];
		}

		return null;
	}

	/**
	 * Find data by loy engine id
	 *
	 * @param string $loy_id
	 *
	 * @return array|null
	 */
	public function find_by_payment_loy_id( string $loy_id ): ?array {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}bt_ipay_payments WHERE `loy_id` = %s ORDER BY created_at DESC, id DESC LIMIT 1",
			array( $loy_id )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results( $sql, ARRAY_A );
		if ( count( $results ) ) {
			return $results[0];
		}

		return null;
	}


	/**
	 * Find latest by order id
	 *
	 * @param int $order_id
	 *
	 * @return array|null
	 */
	public function find_first_by_order_id( int $order_id ) {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}bt_ipay_payments WHERE `order_id` = %s ORDER BY created_at DESC, id DESC LIMIT 1",
			array( $order_id )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results( $sql, ARRAY_A );
		if ( count( $results ) ) {
			return $results[0];
		}

		return null;
	}

	/**
	 * Find latest by order id
	 *
	 * @param int $order_id
	 *
	 * @return array|null
	 */
	public function all_by_order_id( int $order_id ) {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}bt_ipay_payments WHERE `order_id` = %s ORDER BY created_at DESC, id DESC",
			array( $order_id )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results( $sql, ARRAY_A );
	}



	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'bt_ipay_payments';
	}
}
