<?php
/**
 * Nano (XNO) payment gateway.
 *
 */

defined( 'ABSPATH' ) || exit;

/**
 * Nano (XNO) Payment Gateway class.
 *
 * Payments go straight to the site's own Nano account and are read back from a Nano node: the
 * plugin never holds a key and never sends funds. Nano transfers carry no memo, so every invoice
 * is quoted its own exact amount: the total in XNO rounded up to whole millionths, plus a tag of
 * 1..999999 x 10^18 raw that no other recent Nano quote uses. The invoice is marked paid when a
 * confirmed send of exactly that amount to the site's account appears after the quote was made.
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
	 * Block explorer link for the transaction id (the paying block's hash).
	 *
	 * @var string
	 */
	public $view_transaction_url = 'https://nanolooker.com/block/%s';

	/**
	 * Invoice meta that holds the quotes made for an invoice.
	 */
	const QUOTES_META = '_getpaid_nano_quotes';

	/**
	 * WP-Cron hook that checks pending Nano invoices.
	 */
	const CRON_HOOK = 'getpaid_nano_check_payments';

	/**
	 * Quotes are honoured, and their tags kept out of reuse, for this long.
	 */
	const QUOTE_LIFETIME = WEEK_IN_SECONDS;

	/**
	 * Seconds a node's clock may differ from ours.
	 */
	const CLOCK_SKEW = 120;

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
		add_action( self::CRON_HOOK, array( $this, 'check_pending_invoices' ) );
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
		add_action( 'init', array( $this, 'schedule_checks' ) );
	}

	/**
	 * Quotes the invoice in XNO and sends the customer to the page with the payment details.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 * @param array $submission_data Posted checkout fields.
	 * @param GetPaid_Payment_Form_Submission $submission Checkout submission.
	 * @return array
	 */
	public function process_payment( $invoice, $submission_data, $submission ) {

		if ( ! $invoice->needs_payment() ) {
			$invoice->mark_paid();
			wpinv_send_to_success_page( array( 'invoice_key' => $invoice->get_key() ) );
		}

		$quote = $this->new_quote( $invoice );

		if ( is_wp_error( $quote ) ) {
			wpinv_set_error( 'nano_error', $quote->get_error_message() );
			wpinv_send_back_to_checkout( $invoice );
		}

		$invoice->save();

		wpinv_send_to_success_page( array( 'invoice_key' => $invoice->get_key() ) );
	}

	/**
	 * Adds a quote to the invoice.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 * @return array|WP_Error The quote.
	 */
	public function new_quote( $invoice ) {
		$address = $this->get_address();

		if ( is_wp_error( $address ) ) {
			return $address;
		}

		$xno = $this->get_xno_amount( (float) $invoice->get_total(), $invoice->get_currency() );

		if ( is_wp_error( $xno ) ) {
			return $xno;
		}

		$tag = $this->free_tag();

		if ( null === $tag ) {
			return new WP_Error( 'nano_busy', __( 'Too many Nano payments are open right now. Please try again later.', 'invoicing' ) );
		}

		$quote = array(
			'address' => $address,
			'raw'     => self::quote_raw( $xno, $tag ),
			'created' => time(),
		);

		$quotes   = $this->get_quotes( $invoice );
		$quotes[] = $quote;
		update_post_meta( $invoice->get_id(), self::QUOTES_META, $quotes );

		return $quote;
	}

	/**
	 * The quotes made for an invoice, newest last.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 * @return array
	 */
	public function get_quotes( $invoice ) {
		$quotes = get_post_meta( $invoice->get_id(), self::QUOTES_META, true );
		return is_array( $quotes ) ? array_values( $quotes ) : array();
	}

	/**
	 * Converts an amount to XNO.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Its currency code.
	 * @return float|WP_Error
	 */
	public function get_xno_amount( $amount, $currency ) {
		$currency = strtolower( $currency );

		if ( 'xno' === $currency ) {
			return $amount;
		}

		$rate = $this->get_rate( $currency );

		if ( empty( $rate ) || $rate <= 0 ) {
			return new WP_Error( 'nano_rate', __( 'The Nano exchange rate is not available right now. Please try again later.', 'invoicing' ) );
		}

		return $amount * $rate;
	}

	/**
	 * XNO per one unit of a currency, from the fawazahmed0 currency-api feed (cached for 10 minutes).
	 *
	 * @param string $currency Lower case currency code.
	 * @return float|null
	 */
	public function get_rate( $currency ) {
		$cache = get_transient( 'getpaid_nano_rate_' . $currency );

		if ( false !== $cache ) {
			return (float) $cache;
		}

		$urls = array(
			"https://latest.currency-api.pages.dev/v1/currencies/$currency.min.json",
			"https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/$currency.min.json",
		);

		foreach ( apply_filters( 'getpaid_nano_rate_urls', $urls, $currency ) as $url ) {
			$response = wp_remote_get( $url, array( 'timeout' => 10 ) );

			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				continue;
			}

			$data = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( ! empty( $data[ $currency ]['xno'] ) && is_numeric( $data[ $currency ]['xno'] ) ) {
				$rate = (float) $data[ $currency ]['xno'];
				set_transient( 'getpaid_nano_rate_' . $currency, $rate, 10 * MINUTE_IN_SECONDS );
				return $rate;
			}
		}

		return null;
	}

	/**
	 * The site's Nano address, once the node has confirmed its checksum (cached for a day).
	 *
	 * @return string|WP_Error
	 */
	public function get_address() {
		$address = self::normalize_address( (string) $this->get_option( 'address' ) );

		if ( null === $address ) {
			return new WP_Error( 'nano_address', __( 'Nano payments are not set up yet.', 'invoicing' ) );
		}

		if ( get_transient( 'getpaid_nano_valid_' . $address ) ) {
			return $address;
		}

		$result = $this->rpc( 'validate_account_number', array( 'account' => $address ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! isset( $result['valid'] ) || '1' !== (string) $result['valid'] ) {
			return new WP_Error( 'nano_address', __( 'The Nano address in the payment settings is not valid.', 'invoicing' ) );
		}

		set_transient( 'getpaid_nano_valid_' . $address, 1, DAY_IN_SECONDS );

		return $address;
	}

	/**
	 * Calls the Nano node RPC.
	 *
	 * @param string $action RPC action.
	 * @param array  $params Parameters.
	 * @return array|WP_Error
	 */
	public function rpc( $action, $params ) {
		$url = esc_url_raw( (string) $this->get_option( 'rpc_url', 'https://rainstorm.city/api' ) );

		if ( empty( $url ) ) {
			return new WP_Error( 'nano_rpc', __( 'No Nano node is set up.', 'invoicing' ) );
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array_merge( array( 'action' => $action ), $params ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 'account_history' === $action && is_array( $data ) && isset( $data['error'] ) && 'Account not found' === $data['error'] ) {
			return array( 'history' => array() ); // Not opened yet: its first payments are still receivable.
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $data ) || isset( $data['error'] ) ) {
			return new WP_Error( 'nano_rpc', sprintf( 'Nano node: %s', isset( $data['error'] ) ? $data['error'] : wp_remote_retrieve_response_code( $response ) ) );
		}

		return $data;
	}

	/**
	 * A tag no Nano quote of the last week uses, so open amounts never collide.
	 *
	 * @return int|null
	 */
	protected function free_tag() {
		global $wpdb;

		$used = array();
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.meta_value FROM $wpdb->postmeta pm INNER JOIN $wpdb->posts p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_date_gmt >= %s",
				self::QUOTES_META,
				gmdate( 'Y-m-d H:i:s', time() - self::QUOTE_LIFETIME - DAY_IN_SECONDS )
			)
		);

		foreach ( $rows as $row ) {
			foreach ( (array) maybe_unserialize( $row ) as $quote ) {
				if ( is_array( $quote ) && isset( $quote['raw'] ) ) {
					$used[ self::tag_of( $quote['raw'] ) ] = true;
				}
			}
		}

		for ( $i = 0; $i < 20; $i++ ) {
			$tag = wp_rand( 1, 999999 );
			if ( ! isset( $used[ $tag ] ) ) {
				return $tag;
			}
		}

		for ( $tag = 1; $tag <= 999999; $tag++ ) {
			if ( ! isset( $used[ $tag ] ) ) {
				return $tag;
			}
		}

		return null;
	}

	/**
	 * Looks for the payment of an invoice and marks it paid when found. Safe to call repeatedly.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 * @return bool Whether the invoice was marked paid.
	 */
	public function check_invoice( $invoice ) {

		if ( 'nano' !== $invoice->get_gateway() || ! $invoice->needs_payment() ) {
			return false;
		}

		foreach ( array_reverse( $this->get_quotes( $invoice ) ) as $quote ) {

			if ( empty( $quote['raw'] ) || empty( $quote['address'] ) || time() - (int) $quote['created'] > self::QUOTE_LIFETIME ) {
				continue;
			}

			$hash = self::find_payment( $quote['address'], (string) $quote['raw'], (int) $quote['created'] - self::CLOCK_SKEW, array( $this, 'rpc' ) );

			if ( is_wp_error( $hash ) ) {
				wpinv_error_log( $hash->get_error_message(), 'Nano' );
				return false;
			}

			if ( $hash ) {
				$invoice->mark_paid( $hash, sprintf( '%s XNO', self::raw_to_xno( (string) $quote['raw'] ) ) );
				return true;
			}
		}

		return false;
	}

	/**
	 * WP-Cron: checks the unpaid Nano invoices quoted in the last week.
	 */
	public function check_pending_invoices() {
		$ids = get_posts(
			array(
				'post_type'      => array_keys( getpaid_get_invoice_post_types() ),
				'post_status'    => array( 'wpi-pending', 'wpi-onhold' ),
				'meta_key'       => self::QUOTES_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'date_query'     => array(
            array(
            'after'  => gmdate( 'Y-m-d H:i:s', time() - self::QUOTE_LIFETIME - DAY_IN_SECONDS ),
            'column' => 'post_date_gmt',
            ),
            ),
				'posts_per_page' => 50,
				'fields'         => 'ids',
			)
		);

		foreach ( $ids as $id ) {
			$this->check_invoice( wpinv_get_invoice( $id ) );
		}
	}

	/**
	 * Adds a fifteen minute schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function cron_schedules( $schedules ) {
		$schedules['getpaid_nano_fifteen_minutes'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every fifteen minutes', 'invoicing' ),
		);
		return $schedules;
	}

	/**
	 * Schedules the payment checks while the gateway is active.
	 */
	public function schedule_checks() {
		$next = wp_next_scheduled( self::CRON_HOOK );

		if ( $this->enabled && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'getpaid_nano_fifteen_minutes', self::CRON_HOOK );
		} elseif ( ! $this->enabled && $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Shows the payment details on the receipt page, after checking the node once (at most every 15 seconds).
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 */
	public function thankyou_page( $invoice ) {

		if ( 'nano' !== $invoice->get_gateway() || ! $invoice->needs_payment() ) {
			return;
		}

		if ( ! get_transient( 'getpaid_nano_checked_' . $invoice->get_id() ) ) {
			set_transient( 'getpaid_nano_checked_' . $invoice->get_id(), 1, 15 );

			if ( $this->check_invoice( $invoice ) ) {
				echo '<div class="mt-4 mb-2 alert alert-success getpaid-nano-details">' . esc_html__( 'Your Nano payment has arrived. Thank you!', 'invoicing' ) . '</div>';
				return;
			}
		}

		$quotes = $this->get_quotes( $invoice );
		$quote  = end( $quotes );

		// A quote older than the validity period is replaced with one at today's rate.
		$valid_for = max( 5, (int) $this->get_option( 'quote_minutes', 60 ) ) * MINUTE_IN_SECONDS;
		if ( empty( $quote ) || time() - (int) $quote['created'] > $valid_for ) {
			$quote = $this->new_quote( $invoice );
		}

		if ( is_wp_error( $quote ) ) {
			echo '<div class="mt-4 mb-2 alert alert-warning getpaid-nano-details">' . esc_html( $quote->get_error_message() ) . '</div>';
			return;
		}

		$this->payment_details( $quote, (int) $quote['created'] + $valid_for );
	}

	/**
	 * Adds the payment details to the invoice email.
	 *
	 * @param WPInv_Invoice $invoice Invoice.
	 * @param string $email_type Email type.
	 * @param bool $sent_to_admin Sent to admin.
	 */
	public function email_instructions( $invoice, $email_type, $sent_to_admin ) {

		if ( $sent_to_admin || 'nano' !== $invoice->get_gateway() || ! $invoice->needs_payment() ) {
			return;
		}

		echo '<div class="wpi-email-row getpaid-nano-details">';
		printf(
			/* translators: %s: invoice link */
			esc_html__( 'Open your invoice to see the exact Nano amount to send: %s', 'invoicing' ),
			'<a href="' . esc_url( $invoice->get_view_url() ) . '">' . esc_html( $invoice->get_number() ) . '</a>'
		);
		echo '</div>';
	}

	/**
	 * Prints the amount, the address and a wallet link.
	 *
	 * @param array $quote   Quote.
	 * @param int   $expires When the quote stops being shown.
	 */
	protected function payment_details( $quote, $expires ) {
		$xno = self::raw_to_xno( (string) $quote['raw'] );
		$uri = 'nano:' . $quote['address'] . '?amount=' . $quote['raw'];

		?>
		<div class="mt-4 mb-2 getpaid-nano-details">
			<h2 class="h3"><?php esc_html_e( 'Pay with Nano (XNO)', 'invoicing' ); ?></h2>
			<p><?php esc_html_e( 'Send exactly this amount in one transfer. The amount identifies your invoice. The payment is confirmed in seconds; reload this page to see it.', 'invoicing' ); ?></p>
			<table class="table table-bordered table-sm">
				<tr>
					<th><?php esc_html_e( 'Amount', 'invoicing' ); ?></th>
					<td><code class="getpaid-nano-amount"><?php echo esc_html( $xno ); ?></code> XNO</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Address', 'invoicing' ); ?></th>
					<td><code class="getpaid-nano-address text-break"><?php echo esc_html( $quote['address'] ); ?></code></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Valid until', 'invoicing' ); ?></th>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires ) ); ?></td>
				</tr>
			</table>
			<a class="btn btn-primary" href="<?php echo esc_attr( $uri ); ?>"><?php esc_html_e( 'Open in Nano wallet', 'invoicing' ); ?></a>
			<a class="btn btn-secondary" href=""><?php esc_html_e( 'I have paid, check again', 'invoicing' ); ?></a>
		</div>
		<?php
	}

	/**
	 * Filters the gateway settings.
	 *
	 * @param array $admin_settings
	 */
	public function admin_settings( $admin_settings ) {
		$admin_settings['nano_desc']['std']    = __( 'Pay with Nano (XNO). The exact amount and address are shown after checkout.', 'invoicing' );
		$admin_settings['nano_active']['desc'] = __( 'Enable Nano (XNO) payments', 'invoicing' );

		$admin_settings['nano_address'] = array(
			'type' => 'text',
			'id'   => 'nano_address',
			'name' => __( 'Nano Address', 'invoicing' ),
			'desc' => __( 'Your own nano_ account. Payments go straight to it; this site never holds a key.', 'invoicing' ),
		);

		$admin_settings['nano_rpc_url'] = array(
			'type' => 'text',
			'id'   => 'nano_rpc_url',
			'name' => __( 'Nano Node RPC URL', 'invoicing' ),
			'desc' => __( 'Used only to read payments. Your own node, or a public RPC.', 'invoicing' ),
			'std'  => 'https://rainstorm.city/api',
		);

		$admin_settings['nano_quote_minutes'] = array(
			'type' => 'number',
			'id'   => 'nano_quote_minutes',
			'name' => __( 'Quote Validity (minutes)', 'invoicing' ),
			'desc' => __( 'After this the receipt page shows a new amount at the current rate. Payments of an earlier amount are still accepted for a week.', 'invoicing' ),
			'std'  => 60,
		);

		return $admin_settings;
	}

	/**
	 * The hash of a confirmed send of exactly $raw to $address made at or after $not_before, or null.
	 *
	 * @param string   $address    Receiving account.
	 * @param string   $raw        Amount in raw.
	 * @param int      $not_before Unix time.
	 * @param callable $rpc        function( $action, $params ) returning an array or WP_Error.
	 * @return string|null|WP_Error
	 */
	public static function find_payment( $address, $raw, $not_before, $rpc ) {
		$candidates = array();

		$receivable = call_user_func(
            $rpc,
            'receivable',
            array(
				'account'   => $address,
				'threshold' => $raw,
				'source'    => 'true',
				'count'     => '200',
            )
        );
		if ( is_wp_error( $receivable ) ) {
			return $receivable;
		}
		if ( ! empty( $receivable['blocks'] ) && is_array( $receivable['blocks'] ) ) {
			foreach ( $receivable['blocks'] as $hash => $info ) {
				if ( is_array( $info ) && isset( $info['amount'] ) && $info['amount'] === $raw ) {
					$candidates[] = (string) $hash;
				}
			}
		}

		$history = call_user_func(
            $rpc,
            'account_history',
            array(
				'account' => $address,
				'count'   => '200',
				'raw'     => 'true',
            )
        );
		if ( is_wp_error( $history ) ) {
			return $history;
		}
		if ( ! empty( $history['history'] ) && is_array( $history['history'] ) ) {
			foreach ( $history['history'] as $entry ) {
				$type = isset( $entry['subtype'] ) ? $entry['subtype'] : ( isset( $entry['type'] ) ? $entry['type'] : '' );
				if ( in_array( $type, array( 'receive', 'open' ), true ) && isset( $entry['amount'], $entry['link'] ) && $entry['amount'] === $raw ) {
					$candidates[] = (string) $entry['link']; // The send block this receive pocketed.
				}
			}
		}

		$candidates = array_values( array_unique( array_map( 'strtoupper', preg_grep( '/^[0-9A-Fa-f]{64}$/', $candidates ) ) ) );
		if ( empty( $candidates ) ) {
			return null;
		}

		$info = call_user_func(
            $rpc,
            'blocks_info',
            array(
				'hashes'            => $candidates,
				'json_block'        => 'true',
				'include_not_found' => 'true',
            )
        );
		if ( is_wp_error( $info ) ) {
			return $info;
		}

		foreach ( $candidates as $hash ) {
			if ( empty( $info['blocks'][ $hash ] ) || ! is_array( $info['blocks'][ $hash ] ) ) {
				continue;
			}

			$block = $info['blocks'][ $hash ];
			$to    = isset( $block['contents']['link_as_account'] ) ? self::normalize_address( $block['contents']['link_as_account'] ) : null;

			if ( isset( $block['confirmed'], $block['subtype'], $block['amount'], $block['local_timestamp'] )
				&& 'true' === $block['confirmed']
				&& 'send' === $block['subtype']
				&& $block['amount'] === $raw
				&& $to === $address
				&& (int) $block['local_timestamp'] >= $not_before ) {
				return $hash;
			}
		}

		return null;
	}

	/**
	 * $xno rounded up to whole millionths, plus the tag in the 10^18 raw place (1 XNO = 10^30 raw).
	 *
	 * @param float $xno Amount in XNO.
	 * @param int   $tag 1..999999.
	 * @return string Raw amount.
	 */
	public static function quote_raw( $xno, $tag ) {
		$micro = max( 1, (int) ceil( round( $xno * 1000000, 6 ) ) );
		return ( $micro * 1000000 + (int) $tag ) . str_repeat( '0', 18 );
	}

	/**
	 * The tag of a quoted raw amount.
	 *
	 * @param string $raw Raw amount.
	 * @return int
	 */
	public static function tag_of( $raw ) {
		return (int) substr( str_pad( (string) $raw, 24, '0', STR_PAD_LEFT ), -24, 6 );
	}

	/**
	 * Formats a raw amount in XNO.
	 *
	 * @param string $raw Raw amount.
	 * @return string
	 */
	public static function raw_to_xno( $raw ) {
		$raw      = str_pad( ltrim( (string) $raw, '0' ), 31, '0', STR_PAD_LEFT );
		$whole    = substr( $raw, 0, -30 );
		$fraction = rtrim( substr( $raw, -30 ), '0' );
		return '' === $fraction ? $whole : "$whole.$fraction";
	}

	/**
	 * The address with the nano_ prefix when it is well formed, otherwise null. The checksum is the node's to judge.
	 *
	 * @param string $address Address.
	 * @return string|null
	 */
	public static function normalize_address( $address ) {
		if ( ! preg_match( '/^(?:nano|xrb)_([13][13456789abcdefghijkmnopqrstuwxyz]{59})$/', trim( (string) $address ), $matches ) ) {
			return null;
		}
		return 'nano_' . $matches[1];
	}
}
