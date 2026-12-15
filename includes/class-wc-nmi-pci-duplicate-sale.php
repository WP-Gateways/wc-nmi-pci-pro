<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recovers a sale that NMI refused as a duplicate of an earlier one.
 *
 * NMI refuses a second sale with the same card, amount and order ID (HTTP 400, E_DUPLICATE "Duplicate order"). That
 * happens when a sale timed out on our side but went through at NMI, and the customer (or WooCommerce Subscriptions)
 * tries again: the customer has been charged, but the order isn't paid. v5 can't search payments, so the order ID is
 * looked up in the Classic Query API (query.php), which takes the same private key. One approved sale (or auth) for
 * the order from the last two days, with the same amount and currency, not voided or refunded and not already
 * recorded on another order, is returned as a v5 transaction, so the gateway
 * completes the order as if it had just been charged. Otherwise the customer is told the payment may already have
 * gone through, and the merchant is asked to check NMI.
 *
 * A charge that ends without a clear answer (a timeout, a server error, an unreadable reply, a processor
 * communication error or an unconfirmed duplicate) may have gone through too, but a later charge for the order (the
 * customer paying the failed order hours later, or with another card) can fall outside NMI's duplicate window and
 * be charged again. So every charge flags the order (_nmi_unconfirmed_charge) before it is
 * sent, which also covers a request cut off before its reply. A clear refusal clears the flag; a payment clears it
 * when the order is saved with the charge. Before charging a flagged order, its order number is looked up: an
 * earlier sale that matches exactly, and is the only one still standing, is used; no standing sale lets the charge
 * go ahead; anything else (another amount or type, or a lookup that can't tell) stops the charge. Sales for
 * another customer's email (another store on the same NMI account) are ignored. When the lookup can't run (when NMI's
 * Query API refuses the key) the order stays flagged: once the merchant has checked NMI, an order action clears it.
 */
class WC_NMI_PCI_Duplicate_Sale {

	/**
	 * The order meta that flags an order whose charge got no clear answer: when, the billing emails and order IDs its
	 * charges were sent with (an earlier sale is matched by them), whether the eraser removed those emails, and how many
	 * charges were sent while it was flagged.
	 */
	const FLAG_KEYS = array( '_nmi_unconfirmed_charge', '_nmi_unconfirmed_charge_email', '_nmi_unconfirmed_charge_order_id', '_nmi_unconfirmed_charge_erased', '_nmi_unconfirmed_charge_attempts' );

	/**
	 * How long an order's charge lock is held at most: the lookups and the charge time out after 45 seconds each. A
	 * lock older than this was left by a request cut off before its answer.
	 */
	const LOCK_SECONDS = 300;

	/**
	 * The charge locks this request holds: lock name => the value it wrote, so it only ever releases its own lock
	 * (not one another request took over after LOCK_SECONDS).
	 *
	 * @var array
	 */
	protected static $held = array();

	/**
	 * Locks of paid orders, released when the request ends: the caller saves the charge ID after recover().
	 *
	 * @var array
	 */
	protected static $release_at_end = array();

	/**
	 * Hooks the order action that clears the flag.
	 */
	public static function init() {
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_order_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_wc_nmi_allow_charge', array( __CLASS__, 'allow_charge' ) );
		add_action( 'woocommerce_order_actions_end', array( __CLASS__, 'render_attempts_field' ) );
	}

	/**
	 * Puts the attempts the merchant sees into the order page, so the action can tell if another was made since.
	 *
	 * @param int $order_id
	 */
	public static function render_attempts_field( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && $order->get_meta( '_nmi_unconfirmed_charge' ) ) {
			printf( '<input type="hidden" name="wc_nmi_charge_attempts" value="%s" />', esc_attr( self::flag_revision( $order ) ) );
		}
	}

	/**
	 * When the order was flagged and how many charges were sent since: it changes with every attempt, and doesn't come
	 * back once the flag is cleared and set again.
	 *
	 * @param WC_Order $order
	 * @return string
	 */
	protected static function flag_revision( $order ) {
		return (int) $order->get_meta( '_nmi_unconfirmed_charge' ) . ':' . (int) $order->get_meta( '_nmi_unconfirmed_charge_attempts' );
	}

	/**
	 * Offers the action on a flagged order.
	 *
	 * @param array         $actions
	 * @param WC_Order|null $order   Passed since WooCommerce 5.8.
	 * @return array
	 */
	public static function add_order_action( $actions, $order = null ) {
		if ( null === $order ) {
			$order = $GLOBALS['theorder'] ?? null;
		}
		if ( is_object( $order ) && is_callable( array( $order, 'get_meta' ) ) && $order->get_meta( '_nmi_unconfirmed_charge' ) ) {
			$actions['wc_nmi_allow_charge'] = __( 'Allow NMI to charge this order again', 'wc-nmi' );
		}
		return $actions;
	}

	/**
	 * Clears the flag, so the next payment for the order is charged without looking up the earlier attempt.
	 *
	 * @param WC_Order $order
	 */
	public static function allow_charge( $order ) {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! $order->get_meta( '_nmi_unconfirmed_charge' ) ) {
			return;
		}
		// The flag is also set while a charge is on its way to NMI: clearing it then would let another charge through.
		if ( ! self::lock( $order ) ) {
			$order->add_order_note( __( 'A payment for this order is being processed right now, so NMI was not allowed to charge it again. Check the order again in a few minutes.', 'wc-nmi' ), 0, true );
			return;
		}
		// The merchant checked NMI for the attempts the order page showed: one made since (and maybe paid) wasn't checked.
		$seen = isset( $_POST['wc_nmi_charge_attempts'] ) ? preg_replace( '/[^0-9:]/', '', (string) $_POST['wc_nmi_charge_attempts'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- checked by the order save; digits and a colon only.
		if ( $seen !== self::flag_revision( self::reload( $order ) ) ) {
			self::unlock( $order );
			$order->add_order_note( __( 'NMI was not allowed to charge this order again: there was another payment attempt for it since the order page was opened. Check the order number in NMI again, then reload the order before choosing the action.', 'wc-nmi' ), 0, true );
			return;
		}
		foreach ( self::FLAG_KEYS as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->add_order_note( __( 'NMI is allowed to charge this order again. Its next payment is charged without checking the earlier attempt that got no clear answer.', 'wc-nmi' ), 0, true );
		$order->save();
		self::unlock( $order );
	}

	/**
	 * The order note line pointing the merchant to the order action.
	 *
	 * @return string
	 */
	protected static function allow_charge_hint() {
		return __( 'If no payment went through, choose "Allow NMI to charge this order again" in the order actions.', 'wc-nmi' );
	}

	/**
	 * The sale's response, or the earlier approved sale when NMI refused it as a duplicate.
	 *
	 * @param WC_Gateway_NMI $gateway    The gateway that made the request.
	 * @param array|WP_Error $response   nmi_request() result.
	 * @param WC_Order       $order
	 * @param string         $trans_type sale or auth.
	 * @param array          $request    The request's arguments.
	 * @return array|WP_Error
	 */
	public static function recover( $gateway, $response, $order, $trans_type, $request ) {
		if ( self::is_duplicate( $response ) ) {
			$response = self::recover_duplicate( $gateway, $response, $order, $trans_type, $request );
		}

		self::remember_outcome( $order, $response, $request );

		return $response;
	}

	/**
	 * Before charging an order whose earlier charge had no clear answer, look that charge up.
	 *
	 * @param WC_Gateway_NMI $gateway
	 * @param WC_Order       $order
	 * @param string         $trans_type sale or auth.
	 * @param array          $request    The arguments of the charge about to be sent.
	 * @return array|WP_Error|null The earlier approved sale, an error when the lookup can't tell (don't charge), or
	 *                             null to go ahead with the charge.
	 */
	public static function check_earlier_attempt( $gateway, $order, $trans_type, $request ) {
		// Held until the charge has its answer: another request's charge for the order (a reload) may not have reached
		// NMI yet, so a lookup couldn't tell.
		if ( ! self::lock( $order ) ) {
			$gateway->log( sprintf( 'Info: order %s has a charge still waiting for NMI; not charging again.', $order->get_order_number() ) );

			return new WP_Error( 'charge_in_progress', __( 'A payment for this order is still being processed. Please wait a few minutes, then check your order before trying again.', 'wc-nmi' ) );
		}

		// The order was loaded before the lock was taken: another request may have paid or flagged it since.
		$current = self::reload( $order );
		if ( $current !== $order ) {
			if ( ( $current->is_paid() && ! $order->is_paid() ) || (string) $current->get_transaction_id() !== (string) $order->get_transaction_id() ) {
				self::unlock( $order );
				$gateway->log( sprintf( 'Info: order %s was paid by another request; not charging again.', $order->get_order_number() ) );

				return new WP_Error( 'paid_elsewhere', __( 'This order has already been paid. Please check your order before trying again.', 'wc-nmi' ) );
			}
			// The flag as saved now, with the emails and order IDs of attempts other requests made since.
			foreach ( self::FLAG_KEYS as $key ) {
				$value = $current->get_meta( $key );
				if ( '' === $value || array() === $value ) {
					$order->delete_meta_data( $key );
				} else {
					$order->update_meta_data( $key, $value );
				}
			}
		}

		if ( ! $flagged = (int) $order->get_meta( '_nmi_unconfirmed_charge' ) ) {
			// Saved before the sale is sent, so a request cut off before its reply leaves the order flagged.
			self::flag( $order, $request );
			$order->save();
			return null;
		}

		$order_ids    = self::attempt_order_ids( $order, $request );
		$order_number = implode( ', ', $order_ids );
		// The eraser removed the emails an earlier sale is matched by: only the merchant can tell now.
		$transactions = $order->get_meta( '_nmi_unconfirmed_charge_erased' )
			? new WP_Error( 'query_error', 'The billing emails of the earlier attempt were erased.' )
			: self::query_all( $gateway, $order_ids, min( $flagged - DAY_IN_SECONDS, time() - 2 * DAY_IN_SECONDS ) );
		$standing     = array();
		$matches      = array();

		if ( ! is_wp_error( $transactions ) ) {
			foreach ( $transactions as $transaction ) {
				if ( ! self::is_standing( $transaction, $order, $order_ids ) ) {
					continue;
				}
				$standing[] = $transaction;
				if ( $action = self::get_approved_action( $gateway, $transaction, $order, $order_ids, $trans_type, $request ) ) {
					$matches[] = array( $transaction, $action );
				}
			}
		}

		// No earlier sale went through: charge. The order stays flagged until it's paid, now with this attempt's email
		// and order ID too.
		if ( ! is_wp_error( $transactions ) && ! $standing ) {
			$saved = (array) $order->get_meta( '_nmi_unconfirmed_charge_email' );
			$email = self::get_sent_email( $order, $request );
			if ( '' !== $email && ! in_array( strtolower( trim( $email ) ), array_map( 'strtolower', array_map( 'trim', $saved ) ), true ) ) {
				$order->update_meta_data( '_nmi_unconfirmed_charge_email', array_merge( $saved, array( $email ) ) );
			}
			$order->update_meta_data( '_nmi_unconfirmed_charge_order_id', self::attempt_order_ids( $order, $request ) );
			$order->update_meta_data( '_nmi_unconfirmed_charge_attempts', (int) $order->get_meta( '_nmi_unconfirmed_charge_attempts' ) + 1 );
			$order->save();
			return null;
		}

		// The lookup failed, or a sale is standing that isn't exactly this charge (another amount or type, or
		// more than one): the customer may already have paid, so don't charge.
		if ( 1 !== count( $standing ) || 1 !== count( $matches ) ) {
			$order->add_order_note( sprintf( __( 'An earlier payment attempt for order number %s got no clear answer from NMI, and it could not be checked now, so the customer was not charged again. Check this order number in NMI.', 'wc-nmi' ), $order_number ) . ' ' . self::allow_charge_hint() );
			$gateway->log( sprintf( 'Info: order %s has an unconfirmed earlier charge that could not be checked; not charging.', $order_number ) );

			self::unlock( $order );

			return new WP_Error( 'unconfirmed_charge', __( 'This payment may already have gone through. Please check with the store before trying again.', 'wc-nmi' ) );
		}

		list( $transaction, $action ) = $matches[0];
		$order->add_order_note( sprintf( __( 'An earlier payment attempt for this order got no clear answer from NMI. It was approved (Charge ID: %s), so it is used for this order instead of charging again.', 'wc-nmi' ), (string) $transaction->transaction_id ) );
		$gateway->log( sprintf( 'Info: order %1$s had an unconfirmed earlier charge; using the approved payment %2$s.', $order_number, (string) $transaction->transaction_id ) );

		$response = self::to_v5_transaction( $transaction, $action );
		self::remember_outcome( $order, $response, $request );

		return $response;
	}

	/**
	 * Whether NMI answered a charge without taking money: a decline, a gateway rejection or a transaction it
	 * couldn't process (response codes 300, 410, 411, 440, 441, 460, 461), or a rejected request (HTTP 4xx). A
	 * timeout, a server error, an unreadable reply, a processor communication error (420, 421), a duplicate at the
	 * processor (430), any other processor error or an unconfirmed duplicate may hide a charge that went through.
	 *
	 * @param WP_Error $error
	 * @return bool
	 */
	public static function charge_was_refused( $error ) {
		$code = $error->get_error_code();

		if ( 'decline_response' === $code ) {
			return true;
		}
		if ( 'error_response' === $code ) {
			$data = $error->get_error_data();
			// The catch-all 300 also reports an identical earlier sale ("Duplicate transaction"), which went through.
			if ( is_array( $data ) && false !== stripos( (string) ( $data['response_text'] ?? '' ), 'duplicate' ) ) {
				return false;
			}
			return in_array( (int) ( is_array( $data ) ? ( $data['response_code'] ?? 0 ) : 0 ), array( 300, 410, 411, 440, 441, 460, 461 ), true );
		}

		// A rejected request, but not a timeout (408) or a conflict (409), which may follow processing.
		return is_int( $code ) && $code >= 400 && $code < 500 && ! in_array( $code, array( 408, 409 ), true );
	}

	/**
	 * Keeps the order flagged when its charge got no clear answer. A clear refusal clears the flag at once; a payment
	 * clears it without saving, so the flag goes when the caller saves the order with the charge ID.
	 *
	 * @param WC_Order       $order
	 * @param array|WP_Error $response
	 * @param array          $request  The charge's arguments.
	 */
	protected static function remember_outcome( $order, $response, $request ) {
		if ( is_wp_error( $response ) ? self::charge_was_refused( $response ) : self::is_payment( $response ) ) {
			foreach ( self::FLAG_KEYS as $key ) {
				$order->delete_meta_data( $key );
			}
			if ( ! is_wp_error( $response ) ) {
				// Held until the request ends, by when the caller has saved the charge ID: until then the order still
				// looks unpaid to another request.
				self::$release_at_end[] = self::lock_name( $order );
				add_action( 'shutdown', array( __CLASS__, 'release_held' ) );
				return;
			}
		} elseif ( ! $order->get_meta( '_nmi_unconfirmed_charge' ) ) {
			self::flag( $order, $request );
		}
		$order->save();

		// Saved: another charge for the order can now be looked up.
		self::unlock( $order );
	}

	/**
	 * Flags the order, keeping the billing email and order ID the charge was sent with: an earlier sale is matched by
	 * them, and a later edit of the order (or a filter changing them) mustn't hide that sale.
	 *
	 * @param WC_Order $order
	 * @param array    $request The charge's arguments.
	 */
	protected static function flag( $order, $request ) {
		$order->update_meta_data( '_nmi_unconfirmed_charge', time() );
		$order->update_meta_data( '_nmi_unconfirmed_charge_email', array( self::get_sent_email( $order, $request ) ) );
		$order->update_meta_data( '_nmi_unconfirmed_charge_order_id', array( self::get_nmi_order_id( $order, $request ) ) );
		$order->update_meta_data( '_nmi_unconfirmed_charge_attempts', 1 );
	}

	/**
	 * Takes the order's charge lock, so only one request at a time looks an order up and charges it. A row inserted
	 * with INSERT IGNORE on the options table's unique name is atomic. A lock older than LOCK_SECONDS is taken over.
	 *
	 * @param WC_Order $order
	 * @return bool Whether the lock was taken.
	 */
	protected static function lock( $order ) {
		global $wpdb;
		$name = self::lock_name( $order );

		for ( $try = 0; $try < 2; $try++ ) {
			// The time it was taken, and a value of this request's own.
			$value = time() . ':' . bin2hex( random_bytes( 8 ) );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
			if ( 1 === (int) $wpdb->rows_affected ) {
				self::$held[ $name ] = $value;
				return true;
			}

			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null !== $held && (int) $held > time() - self::LOCK_SECONDS ) {
				return false;
			}
			// Left by a request cut off before its answer (or just released): take it over, unless another request
			// already has.
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name, 'option_value' => (string) $held ) );
		}
		return false;
	}

	/**
	 * Releases the order's charge lock.
	 *
	 * @param WC_Order $order
	 */
	protected static function unlock( $order ) {
		self::release( self::lock_name( $order ) );
	}

	/**
	 * Releases a lock this request holds, and only if it still holds it.
	 *
	 * @param string $name
	 */
	protected static function release( $name ) {
		global $wpdb;
		if ( isset( self::$held[ $name ] ) ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name, 'option_value' => self::$held[ $name ] ) );
			unset( self::$held[ $name ] );
		}
	}

	/**
	 * Releases the locks of the orders this request paid. Hooked to shutdown.
	 */
	public static function release_held() {
		foreach ( self::$release_at_end as $name ) {
			self::release( $name );
		}
		self::$release_at_end = array();
	}

	/**
	 * Whether a charge wasn't sent because another request is charging the order, or has paid it. That request's
	 * charge decides the order, so it isn't failed.
	 *
	 * @param mixed $response
	 * @return bool
	 */
	public static function is_other_request( $response ) {
		return is_wp_error( $response ) && in_array( $response->get_error_code(), array( 'charge_in_progress', 'paid_elsewhere' ), true );
	}

	/**
	 * The order as saved now, not as the caller loaded it.
	 *
	 * @param WC_Order $order
	 * @return WC_Order
	 */
	protected static function reload( $order ) {
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $order->get_id() );
		}
		if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order->get_id() );
		}
		$current = wc_get_order( $order->get_id() );

		return $current ? $current : $order;
	}

	/**
	 * @param WC_Order $order
	 * @return string
	 */
	protected static function lock_name( $order ) {
		return 'wc_nmi_charge_lock_' . $order->get_id();
	}

	/**
	 * The billing email the charge is sent to NMI with.
	 *
	 * @param WC_Order $order
	 * @param array    $request The charge's arguments.
	 * @return string
	 */
	protected static function get_sent_email( $order, $request ) {
		return (string) ( $request['billing_address']['email'] ?? $order->get_billing_email() );
	}

	/**
	 * The order IDs this order's charges were sent with since it was flagged, and this charge's.
	 *
	 * @param WC_Order $order
	 * @param array    $request The charge's arguments.
	 * @return string[]
	 */
	protected static function attempt_order_ids( $order, $request ) {
		$saved = (array) $order->get_meta( '_nmi_unconfirmed_charge_order_id' );
		// Flagged before the order IDs were kept (4.0.0): those charges were sent with the order number.
		if ( ! array_filter( $saved, 'strlen' ) ) {
			$saved[] = $order->get_order_number();
		}
		$ids = array_merge( $saved, array( self::get_nmi_order_id( $order, $request ) ) );

		return array_values( array_unique( array_filter( array_map( 'strval', $ids ), 'strlen' ) ) );
	}

	/**
	 * The transactions for any of the order IDs, from the Query API.
	 *
	 * @param string[] $order_ids
	 * @param int      $since     Earliest time to look up.
	 * @return SimpleXMLElement[]|WP_Error
	 */
	protected static function query_all( $gateway, $order_ids, $since ) {
		$transactions = array();
		foreach ( $order_ids as $order_id ) {
			$found = self::query( $gateway, $order_id, $since );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			$transactions = array_merge( $transactions, $found );
		}
		return $transactions;
	}

	/**
	 * The billing emails this order's charges were sent with since it was flagged, and its current one, lowercased.
	 *
	 * @param WC_Order $order
	 * @return string[]
	 */
	protected static function attempt_emails( $order ) {
		$emails = array_merge( (array) $order->get_meta( '_nmi_unconfirmed_charge_email' ), array( (string) $order->get_billing_email() ) );

		return array_values( array_unique( array_filter( array_map( function ( $email ) {
			return strtolower( trim( (string) $email ) );
		}, $emails ) ) ) );
	}

	/**
	 * Whether a reply is an approved transaction the gateway can record.
	 *
	 * @param mixed $response
	 * @return bool
	 */
	protected static function is_payment( $response ) {
		return is_array( $response ) && 'transaction' === ( $response['object'] ?? '' ) && ! empty( $response['id'] ) && 1 === (int) ( $response['response'] ?? 0 );
	}

	/**
	 * Whether a Query API transaction is a sale (or auth) for this order still standing: approved, not voided or
	 * refused back, not already recorded on another order, and not another customer's.
	 *
	 * @param SimpleXMLElement $transaction
	 * @param WC_Order         $order
	 * @param string[]         $order_ids    The order IDs its charges were sent with.
	 * @return bool
	 */
	protected static function is_standing( $transaction, $order, $order_ids ) {
		if ( ! in_array( (string) $transaction->order_id, $order_ids, true ) ) {
			return false;
		}

		// Another store on the same NMI account can use the same order number: a sale for another email isn't ours.
		// Any email one of the order's charges was sent with counts, not only the one on the order now.
		$email  = strtolower( trim( (string) $transaction->email ) );
		$emails = self::attempt_emails( $order );
		if ( '' !== $email && $emails && ! in_array( $email, $emails, true ) ) {
			return false;
		}

		// A sale that already paid another order isn't this order's.
		if ( wc_get_orders( array( 'transaction_id' => (string) $transaction->transaction_id, 'exclude' => array( $order->get_id() ), 'type' => 'shop_order', 'limit' => 1, 'return' => 'ids' ) ) ) {
			return false;
		}

		$approved = 0.0;
		$refunded = 0.0;
		foreach ( $transaction->action as $action ) {
			if ( '1' !== (string) $action->success ) {
				continue;
			}
			$type = (string) $action->action_type;

			// The money went back to the customer.
			if ( 'void' === $type ) {
				return false;
			}
			if ( 'refund' === $type ) {
				$refunded += (float) $action->amount;
			}
			if ( in_array( $type, array( 'sale', 'auth' ), true ) ) {
				$approved = max( $approved, (float) $action->amount );
			}
		}

		// A partly refunded sale still holds some of the customer's money.
		return $approved > 0 && self::money( $refunded ) < self::money( $approved );
	}

	/**
	 * The earlier approved sale for a sale NMI refused as a duplicate, or an error asking the customer to check.
	 *
	 * @return array|WP_Error
	 */
	protected static function recover_duplicate( $gateway, $response, $order, $trans_type, $request ) {
		$order_number = self::get_nmi_order_id( $order, $request );
		$matches      = self::find_approved( $gateway, $order, $trans_type, $request, time() - 2 * DAY_IN_SECONDS );

		if ( is_wp_error( $matches ) ) {
			$gateway->log( sprintf( 'Error: NMI refused order %s as a duplicate, and the Query API lookup failed: %s', $order_number, $matches->get_error_message() ) );
			$matches = array();
		}

		// More than one approved sale for the order can't be told apart: leave it to the merchant.
		if ( 1 !== count( $matches ) ) {
			$order->add_order_note( sprintf( __( 'NMI refused this payment as a duplicate of an earlier one for order number %s, and no single approved payment matching it was found. Check this order number in NMI before charging the customer again.', 'wc-nmi' ), $order_number ) . ' ' . self::allow_charge_hint() );
			$gateway->log( sprintf( 'Info: NMI refused order %1$s as a duplicate; %2$d matching approved payment(s) found.', $order_number, count( $matches ) ) );

			return new WP_Error( 'duplicate_order', __( 'This payment may already have gone through. Please check with the store before trying again.', 'wc-nmi' ), $response->get_error_data() );
		}

		list( $transaction, $action ) = $matches[0];
		$order->add_order_note( sprintf( __( 'NMI refused this payment as a duplicate of an earlier one for this order. The earlier payment (Charge ID: %s) was approved, so it is used for this order.', 'wc-nmi' ), (string) $transaction->transaction_id ) );
		$gateway->log( sprintf( 'Info: NMI refused order %1$s as a duplicate; using the approved payment %2$s.', $order_number, (string) $transaction->transaction_id ) );

		return self::to_v5_transaction( $transaction, $action );
	}

	/**
	 * The order's approved sales matching the request, from the Query API.
	 *
	 * @param int $since Earliest time to look up.
	 * @return array[]|WP_Error Pairs of [ transaction, action ].
	 */
	protected static function find_approved( $gateway, $order, $trans_type, $request, $since ) {
		$order_number = self::get_nmi_order_id( $order, $request );
		$transactions = self::query( $gateway, $order_number, $since );

		if ( is_wp_error( $transactions ) ) {
			return $transactions;
		}

		$matches = array();
		foreach ( $transactions as $transaction ) {
			if ( $action = self::get_approved_action( $gateway, $transaction, $order, array( $order_number ), $trans_type, $request ) ) {
				$matches[] = array( $transaction, $action );
			}
		}
		return $matches;
	}

	/**
	 * The order ID the charge is sent to NMI with: the order number, unless a wc_nmi_v5_request_args filter changed it.
	 *
	 * @param WC_Order $order
	 * @param array    $request The charge's arguments.
	 * @return string
	 */
	protected static function get_nmi_order_id( $order, $request ) {
		return (string) ( $request['order_details']['id'] ?? $order->get_order_number() );
	}

	/**
	 * Whether NMI refused the request as a duplicate order.
	 *
	 * @param array|WP_Error $response
	 * @return bool
	 */
	public static function is_duplicate( $response ) {
		if ( ! is_wp_error( $response ) ) {
			return false;
		}
		$data = $response->get_error_data();
		return is_array( $data ) && 'E_DUPLICATE' === ( $data['error_code'] ?? $data['errorCode'] ?? '' );
	}

	/**
	 * The order's transactions from the Query API.
	 *
	 * @param WC_Gateway_NMI $gateway
	 * @param string         $order_number
	 * @param int            $since        Earliest time to look up.
	 * @return SimpleXMLElement[]|WP_Error
	 */
	protected static function query( $gateway, $order_number, $since ) {
		$response = wp_remote_request( self::get_query_url( $gateway ), array(
			'method'  => 'POST',
			'timeout' => 45,
			'body'    => array(
				'security_key' => $gateway->private_key,
				'order_id'     => $order_number,
				// Another store on the same NMI account, or a reset order number, can have an older sale with this
				// order ID. The caller's window has a day to spare for NMI's time zone.
				'start_date'   => gmdate( 'YmdHis', $since ),
			),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = trim( (string) wp_remote_retrieve_body( $response ) );

		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return new WP_Error( 'query_error', 'The Query API reply can\'t be read: the PHP SimpleXML extension is missing.' );
		}

		// Errors such as a bad key come back as HTTP 200 with a plain-text message instead of XML.
		$previous = libxml_use_internal_errors( true );
		$xml      = 0 === strpos( $body, '<' ) ? simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET ) : false;
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( false === $xml || 'nm_response' !== $xml->getName() ) {
			return new WP_Error( 'query_error', substr( trim( strip_tags( $body ) ), 0, 200 ) );
		}

		$transactions = array();
		foreach ( $xml->transaction as $transaction ) {
			$transactions[] = $transaction;
		}
		return $transactions;
	}

	/**
	 * The Query API URL on the host the gateway sends payments to.
	 *
	 * @param WC_Gateway_NMI $gateway
	 * @return string
	 */
	protected static function get_query_url( $gateway ) {
		$payments_url = $gateway->testmode ? $gateway::NMI_REQUEST_URL_SANDBOX : $gateway::NMI_REQUEST_URL_LIVE;

		return apply_filters( 'wc_nmi_query_url', preg_replace( '#v5/payments/?$#', 'query.php', $payments_url ), $gateway );
	}

	/**
	 * The transaction's approved action matching the request, or null.
	 *
	 * @param SimpleXMLElement $transaction
	 * @param WC_Order         $order
	 * @param string[]         $order_ids
	 * @param string           $trans_type
	 * @param array            $request    The request's arguments.
	 * @return SimpleXMLElement|null
	 */
	protected static function get_approved_action( $gateway, $transaction, $order, $order_ids, $trans_type, $request ) {
		if ( ! self::is_standing( $transaction, $order, $order_ids ) || strtoupper( (string) $transaction->currency ) !== strtoupper( $order->get_currency() ) ) {
			return null;
		}

		// Only a card sale: an eCheck payment for the order number (another plugin or store) isn't this card payment.
		if ( 'cc' !== (string) $transaction->transaction_type ) {
			return null;
		}

		// A sale without an email can't be told from another store's on the same NMI account: it stops the charge, but
		// isn't used to pay this order (the order's own charges carry its email).
		if ( '' === trim( (string) $transaction->email ) && self::attempt_emails( $order ) ) {
			return null;
		}

		$approved = null;
		foreach ( $transaction->action as $action ) {
			if ( '1' !== (string) $action->success ) {
				continue;
			}
			// Partly refunded: it can't pay this order in full.
			if ( 'refund' === (string) $action->action_type ) {
				return null;
			}
			if ( (string) $action->action_type === $trans_type && self::money( $action->amount ) === self::money( $request['amount'] ?? 0 ) ) {
				$approved = $action;
			}
		}

		return $approved;
	}

	/**
	 * A Query API transaction as the v5 transaction body the gateway reads.
	 *
	 * @param SimpleXMLElement $transaction
	 * @param SimpleXMLElement $action
	 * @return array
	 */
	protected static function to_v5_transaction( $transaction, $action ) {
		$payment_details = array_filter( array(
			'card_number'   => (string) $transaction->cc_number,
			'card_exp'      => (string) $transaction->cc_exp,
			'card_type'     => (string) $transaction->cc_type,
			'card_bin'      => (string) $transaction->cc_bin,
			'check_account' => (string) $transaction->check_account,
			'sec_code'      => (string) $transaction->sec_code,
		), 'strlen' );

		return array_filter( array(
			'object'            => 'transaction',
			'id'                => (string) $transaction->transaction_id,
			'type'              => (string) $transaction->transaction_type,
			'amount'            => (string) $action->amount,
			'currency'          => (string) $transaction->currency,
			'auth_code'         => (string) $transaction->authorization_code,
			'avs_response'      => (string) $transaction->avs_response,
			'cvv_response'      => (string) $transaction->csc_response,
			'customer_vault_id' => (string) $transaction->customerid,
			'response'          => '1',
			'response_text'     => (string) $action->response_text,
			'response_code'     => (string) $action->response_code,
			'payment_details'   => $payment_details,
		), function ( $value ) {
			return is_array( $value ) || '' !== $value;
		} ) + array(
			// Read by the gateway's order notes, so always present.
			'auth_code'    => '',
			'avs_response' => '',
			'cvv_response' => '',
		);
	}

	/**
	 * An amount with two decimals, for comparing.
	 *
	 * @param mixed $amount
	 * @return string
	 */
	protected static function money( $amount ) {
		return number_format( (float) (string) $amount, 2, '.', '' );
	}
}
