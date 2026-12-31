<?php
/**
 * Nano (XNO) payment gateway.
 *
 * The customer pays an exact XNO amount straight to the site's own Nano
 * address. A scheduled task asks a Nano node whether that amount has
 * arrived and marks the invoice paid. The site never holds a key and never
 * sends funds.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Nano Payment Gateway class.
 */
class GetPaid_Nano_Gateway extends GetPaid_Payment_Gateway {

	/**
	 * Payment method id.
	 *
	 * @var string
	 */
	public $id = 'nano';

	/**
	 * Payment method order.
	 *
	 * @var int
	 */
	public $order = 9;

	/**
	 * Scheduled check hook.
	 */
	const CRON_HOOK = 'getpaid_nano_check_payments';

	/**
	 * Seconds a transfer may arrive before the quote or after it expires.
	 */
	const SLACK = 600;

	/**
	 * Class constructor.
	 */
	public function __construct() {
		parent::__construct();

		$this->title                = __( 'Nano (XNO)', 'invoicing' );
		$this->method_title         = __( 'Nano (XNO)', 'invoicing' );
		$this->checkout_button_text = __( 'Pay with Nano', 'invoicing' );

		add_action( 'wpinv_receipt_end', array( $this, 'thankyou_page' ) );
		add_action( 'getpaid_invoice_line_items', array( $this, 'thankyou_page' ), 40 );
		add_action( 'wpinv_email_invoice_details', array( $this, 'email_instructions' ), 10, 3 );

		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
		add_action( 'init', array( $this, 'maybe_schedule_check' ) );
		add_action( self::CRON_HOOK, array( $this, 'check_payments' ) );
	}

	/**
	 * Only offer the gateway once a valid receiving address is saved.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && '' !== $this->get_address();
	}

	/**
	 * The receiving address, or an empty string if none is valid.
	 *
	 * @return string
	 */
	public function get_address() {
		return GetPaid_Nano::normalize_address( $this->get_option( 'address', '' ) );
	}

	/**
	 * How long a quoted amount stays valid, in seconds.
	 *
	 * @return int
	 */
	public function get_quote_lifetime() {
		$minutes = absint( $this->get_option( 'quote_minutes', 60 ) );

		return max( 10, $minutes ) * MINUTE_IN_SECONDS;
	}

	/**
	 * Price of one XNO in the given currency.
	 *
	 * @param string $currency Currency code.
	 * @return float 0 if no price is known.
	 */
	public function get_rate( $currency ) {
		$currency = strtolower( $currency );

		if ( 'xno' === $currency ) {
			return 1.0;
		}

		$cache = 'getpaid_nano_rate_' . $currency;
		$rate  = get_transient( $cache );

		if ( false === $rate ) {
			$url      = apply_filters( 'getpaid_nano_rate_url', 'https://api.coingecko.com/api/v3/simple/price?ids=nano&vs_currencies=' . rawurlencode( $currency ), $currency );
			$response = wp_safe_remote_get( $url, array( 'timeout' => 15 ) );
			$body     = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			$rate     = isset( $body['nano'][ $currency ] ) ? (float) $body['nano'][ $currency ] : 0.0;

			if ( $rate > 0 ) {
				set_transient( $cache, $rate, 5 * MINUTE_IN_SECONDS );
			}
		}

		return (float) apply_filters( 'getpaid_nano_rate', (float) $rate, $currency );
	}

	/**
	 * Sends a request to the configured Nano node.
	 *
	 * @param array $request RPC request.
	 * @return array|null
	 */
	public function rpc( $request ) {
		$url      = $this->get_option( 'node_url', 'https://rainstorm.city/api' );
		$response = wp_safe_remote_post(
			esc_url_raw( $url ),
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $request ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) ? $body : null;
	}

	/**
	 * Amounts already asked for by open Nano invoices.
	 *
	 * @param int $exclude_id Invoice to leave out.
	 * @return string[]
	 */
	protected function open_quotes( $exclude_id = 0 ) {
		$quotes = array();

		foreach ( $this->open_invoice_ids() as $id ) {
			if ( (int) $id !== (int) $exclude_id ) {
				$quotes[] = (string) get_post_meta( $id, '_getpaid_nano_raw', true );
			}
		}

		return $quotes;
	}

	/**
	 * IDs of invoices waiting for a Nano payment.
	 *
	 * @return int[]
	 */
	protected function open_invoice_ids() {
		return get_posts(
			array(
				'post_type'      => 'wpi_invoice',
				'post_status'    => array( 'wpi-onhold', 'wpi-pending' ),
				'meta_key'       => '_getpaid_nano_raw', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'fields'         => 'ids',
				'posts_per_page' => 100,
				'no_found_rows'  => true,
			)
		);
	}

	/**
	 * Process Payment.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 * @param array $submission_data Posted checkout fields.
	 * @param GetPaid_Payment_Form_Submission $submission Checkout submission.
	 * @return void
	 */
	public function process_payment( $invoice, $submission_data, $submission ) {

		if ( ! $invoice->needs_payment() ) {
			$invoice->mark_paid();
			$invoice->save();
			wpinv_send_to_success_page( array( 'invoice_key' => $invoice->get_key() ) );
		}

		$address = $this->get_address();
		$rate    = $this->get_rate( $invoice->get_currency() );

		if ( '' === $address || $rate <= 0 ) {
			wpinv_set_error( 'nano_unavailable', __( 'Nano payments are not available for this currency right now. Please try again or choose another payment method.', 'invoicing' ) );
			wpinv_send_back_to_checkout( $invoice );
		}

		// Pick a tag so that no other open invoice asks for the same amount.
		$taken = $this->open_quotes( $invoice->get_id() );
		$micro = 0;

		for ( $try = 0; $try < 50; $try++ ) {
			$micro = GetPaid_Nano::quote_micro( $invoice->get_total(), $rate, wp_rand( 1, 999 ) );

			if ( ! in_array( GetPaid_Nano::micro_to_raw( $micro ), $taken, true ) ) {
				break;
			}

			$micro = 0;
		}

		if ( $micro <= 0 ) {
			wpinv_set_error( 'nano_unavailable', __( 'Could not prepare a Nano payment. Please try again.', 'invoicing' ) );
			wpinv_send_back_to_checkout( $invoice );
		}

		$now = time();
		update_post_meta( $invoice->get_id(), '_getpaid_nano_raw', GetPaid_Nano::micro_to_raw( $micro ) );
		update_post_meta( $invoice->get_id(), '_getpaid_nano_xno', GetPaid_Nano::micro_to_xno( $micro ) );
		update_post_meta( $invoice->get_id(), '_getpaid_nano_address', $address );
		update_post_meta( $invoice->get_id(), '_getpaid_nano_quoted_at', $now );
		update_post_meta( $invoice->get_id(), '_getpaid_nano_expires', $now + $this->get_quote_lifetime() );

		$invoice->set_status( 'wpi-onhold' );
		$invoice->add_note(
			wp_sprintf(
				/* translators: 1: XNO amount, 2: address */
				__( 'Waiting for %1$s XNO to %2$s.', 'invoicing' ),
				GetPaid_Nano::micro_to_xno( $micro ),
				$address
			),
			false,
			false,
			true
		);
		$invoice->save();

		wpinv_send_to_success_page( array( 'invoice_key' => $invoice->get_key() ) );
	}

	/**
	 * Checks one invoice against the chain and marks it paid when its transfer is confirmed.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 * @return bool True if the invoice was marked paid.
	 */
	public function check_invoice( $invoice ) {
		$id  = $invoice->get_id();
		$raw = (string) get_post_meta( $id, '_getpaid_nano_raw', true );

		if ( $this->id !== $invoice->get_gateway() || '' === $raw || ! $invoice->needs_payment() ) {
			return false;
		}

		$quoted  = (int) get_post_meta( $id, '_getpaid_nano_quoted_at', true );
		$expires = (int) get_post_meta( $id, '_getpaid_nano_expires', true );
		$address = (string) get_post_meta( $id, '_getpaid_nano_address', true );

		if ( time() > $expires + self::SLACK ) {
			delete_post_meta( $id, '_getpaid_nano_raw' );
			$invoice->add_note( __( 'The Nano payment quote expired without a matching transfer.', 'invoicing' ), false, false, true );
			return false;
		}

		$found = GetPaid_Nano::find_payment(
			array( $this, 'rpc' ),
			$address,
			$raw,
			$quoted - self::SLACK,
			$expires + self::SLACK,
			$this->credited_hashes()
		);

		if ( empty( $found['hash'] ) ) {
			return false;
		}

		// Claim the block first, so a second check cannot credit it again.
		if ( ! add_post_meta( $id, '_getpaid_nano_block', $found['hash'], true ) ) {
			return false;
		}

		delete_post_meta( $id, '_getpaid_nano_raw' );
		/* translators: %s: Nano block hash */
		$invoice->mark_paid( $found['hash'], wp_sprintf( __( 'Nano block %s', 'invoicing' ), $found['hash'] ) );

		return true;
	}

	/**
	 * Send block hashes already credited to an invoice.
	 *
	 * @return string[]
	 */
	protected function credited_hashes() {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = %s", '_getpaid_nano_block' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Checks every open Nano invoice.
	 */
	public function check_payments() {
		foreach ( $this->open_invoice_ids() as $id ) {
			$invoice = wpinv_get_invoice( $id );

			if ( $invoice ) {
				$this->check_invoice( $invoice );
			}
		}
	}

	/**
	 * Adds a five-minute schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function cron_schedules( $schedules ) {
		$schedules['getpaid_nano_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes', 'invoicing' ),
		);

		return $schedules;
	}

	/**
	 * Schedules the payment check while the gateway is active.
	 */
	public function maybe_schedule_check() {
		$scheduled = wp_next_scheduled( self::CRON_HOOK );

		if ( $this->is_available() && ! $scheduled ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'getpaid_nano_five_minutes', self::CRON_HOOK );
		} elseif ( ! $this->is_available() && $scheduled ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Shows the payment details on the receipt page, checking the chain first.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 */
	public function thankyou_page( $invoice ) {

		if ( $this->id !== $invoice->get_gateway() || ! $invoice->needs_payment() ) {
			return;
		}

		// Check at most every 20 seconds per invoice when the page is reloaded.
		$throttle = 'getpaid_nano_checked_' . $invoice->get_id();
		if ( false === get_transient( $throttle ) ) {
			set_transient( $throttle, 1, 20 );

			if ( $this->check_invoice( $invoice ) ) {
				echo '<div class="mt-4 mb-2 alert alert-success getpaid-nano-details">' . esc_html__( 'Your Nano payment has been received. Thank you!', 'invoicing' ) . '</div>';
				return;
			}
		}

		echo '<div class="mt-4 mb-2 getpaid-nano-details">';
		$this->payment_details( $invoice );
		echo '<p>' . esc_html__( 'This page shows the payment as received a few seconds after the transfer is confirmed. Reload it after paying.', 'invoicing' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Adds the payment details to the customer's invoice email.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 * @param string     $email_type Email format: plain text or HTML.
	 * @param bool     $sent_to_admin Sent to admin.
	 */
	public function email_instructions( $invoice, $email_type, $sent_to_admin ) {

		if ( ! $sent_to_admin && $this->id === $invoice->get_gateway() && $invoice->needs_payment() ) {
			echo '<div class="wpi-email-row getpaid-nano-details">';
			$this->payment_details( $invoice );
			echo '</div>';
		}
	}

	/**
	 * Prints the address, exact amount and payment link.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 */
	protected function payment_details( $invoice ) {
		$id      = $invoice->get_id();
		$raw     = (string) get_post_meta( $id, '_getpaid_nano_raw', true );
		$xno     = (string) get_post_meta( $id, '_getpaid_nano_xno', true );
		$address = (string) get_post_meta( $id, '_getpaid_nano_address', true );
		$expires = (int) get_post_meta( $id, '_getpaid_nano_expires', true );

		if ( '' === $raw || '' === $address ) {
			echo '<p>' . esc_html__( 'This Nano payment request has expired. Please pay the invoice again to get a new one.', 'invoicing' ) . '</p>';
			return;
		}

		$uri = GetPaid_Nano::payment_uri( $address, $raw );

		echo '<h3 class="getpaid-nano-title">' . esc_html__( 'Pay with Nano (XNO)', 'invoicing' ) . '</h3>';
		echo '<table class="table table-bordered getpaid-nano-details">';
		echo '<tr><th class="font-weight-bold">' . esc_html__( 'Exact amount', 'invoicing' ) . '</th><td class="w-75"><code>' . esc_html( $xno ) . ' XNO</code></td></tr>';
		echo '<tr><th class="font-weight-bold">' . esc_html__( 'Address', 'invoicing' ) . '</th><td class="w-75"><code style="word-break:break-all">' . esc_html( $address ) . '</code></td></tr>';
		echo '<tr><th class="font-weight-bold">' . esc_html__( 'Pay before', 'invoicing' ) . '</th><td class="w-75">' . esc_html( wp_date( getpaid_date_format() . ' ' . getpaid_time_format(), $expires ) ) . '</td></tr>';
		echo '</table>';
		echo '<p><a class="btn btn-primary getpaid-nano-pay" href="' . esc_attr( $uri ) . '">' . esc_html__( 'Open in your Nano wallet', 'invoicing' ) . '</a></p>';
		echo '<p class="text-muted">' . esc_html__( 'Send exactly this amount: the last digits identify your invoice.', 'invoicing' ) . '</p>';
	}

	/**
	 * Filters the gateway settings.
	 *
	 * @param array $admin_settings
	 */
	public function admin_settings( $admin_settings ) {
		$admin_settings['nano_desc']['std']    = __( 'Pay with Nano (XNO) from any Nano wallet. Fee-free and confirmed in seconds.', 'invoicing' );
		$admin_settings['nano_active']['desc'] = __( 'Enable Nano (XNO) payments', 'invoicing' );

		$admin_settings['nano_address'] = array(
			'type' => 'text',
			'id'   => 'nano_address',
			'name' => __( 'Receiving address', 'invoicing' ),
			'desc' => __( 'Your own Nano address (nano_...). Payments go straight to it; this site never holds a key.', 'invoicing' ),
		);

		$admin_settings['nano_node_url'] = array(
			'type' => 'text',
			'id'   => 'nano_node_url',
			'name' => __( 'Node RPC URL', 'invoicing' ),
			'desc' => __( 'A Nano node used to read the chain. Your own node, or a public one.', 'invoicing' ),
			'std'  => 'https://rainstorm.city/api',
		);

		$admin_settings['nano_quote_minutes'] = array(
			'type' => 'number',
			'id'   => 'nano_quote_minutes',
			'name' => __( 'Quote valid for (minutes)', 'invoicing' ),
			'desc' => __( 'How long the quoted XNO amount stays valid.', 'invoicing' ),
			'std'  => 60,
			'min'  => 10,
			'step' => 1,
		);

		return $admin_settings;
	}
}
