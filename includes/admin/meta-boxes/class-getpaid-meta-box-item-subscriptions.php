<?php
/**
 * Item Subscriptions
 *
 * Display the subscriptions linked to the recurring item.
 *
 * @since 2.8.71
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * GetPaid_Meta_Box_Item_Subscriptions Class.
 */
class GetPaid_Meta_Box_Item_Subscriptions {

	/**
	 * Query arg used for pagination.
	 *
	 * @var string
	 */
	const PAGE_ARG = 'item_subscriptions_page';

	/**
	 * Output the metabox.
	 *
	 * @param WP_Post $post
	 */
	public static function output( $post ) {
		global $aui_bs5;

		$item_id          = (int) $post->ID;
		$per_page         = max( 1, absint( apply_filters( 'getpaid_item_subscriptions_per_page', 10, $item_id ) ) );
		$paged            = isset( $_GET[ self::PAGE_ARG ] ) ? max( 1, absint( $_GET[ self::PAGE_ARG ] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subscription_ids = self::get_subscription_ids( $item_id );
		$total            = count( $subscription_ids );
		$pages            = (int) ceil( $total / $per_page );

		if ( $pages > 0 && $paged > $pages ) {
			$paged = $pages;
		}

		$subscription_ids = array_slice( $subscription_ids, ( $paged - 1 ) * $per_page, $per_page );
		$text_start       = $aui_bs5 ? 'text-start' : 'text-left';

		$columns = apply_filters(
			'getpaid_item_subscriptions_columns',
			array(
				'subscription' => __( 'Subscription', 'invoicing' ),
				'customer'     => __( 'Customer', 'invoicing' ),
				'amount'       => __( 'Amount', 'invoicing' ),
				'start_date'   => __( 'Start Date', 'invoicing' ),
				'renewal_date' => __( 'Next Payment', 'invoicing' ),
				'renewals'     => __( 'Payments', 'invoicing' ),
				'status'       => __( 'Status', 'invoicing' ),
			),
			$item_id
		);

		?>
		<div class="bsui getpaid-item-subscriptions" id="getpaid-item-subscriptions">
			<div class="table-responsive pt-2">
				<table class="table table-bordered table-striped table-hover mb-0">
					<thead class="<?php echo $aui_bs5 ? 'table-light' : 'thead-light'; ?>">
						<tr>
							<?php foreach ( $columns as $key => $label ) : ?>
								<th scope="col" class="<?php echo esc_attr( $text_start . ' getpaid-item-subscriptions-' . $key ); ?>"><?php echo esc_html( $label ); ?></th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $subscription_ids ) ) : ?>
							<tr>
								<td colspan="<?php echo count( $columns ); ?>" class="<?php echo esc_attr( $text_start ); ?> text-muted"><?php esc_html_e( 'No subscriptions found for this item.', 'invoicing' ); ?></td>
							</tr>
						<?php endif; ?>

						<?php
						foreach ( $subscription_ids as $subscription_id ) :
							$subscription = getpaid_get_subscription( $subscription_id );

							if ( empty( $subscription ) ) {
								continue;
							}
							?>
							<tr>
								<?php foreach ( array_keys( $columns ) as $key ) : ?>
									<td class="<?php echo esc_attr( $text_start . ' getpaid-item-subscriptions-' . $key ); ?>">
										<?php self::output_column( $key, $subscription, $item_id ); ?>
									</td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<?php if ( $pages > 1 ) : ?>
				<div class="d-flex flex-wrap align-items-center justify-content-between mt-2">
					<div class="text-muted">
						<?php
						echo esc_html(
							wp_sprintf(
								// translators: %d is the number of subscriptions.
								_n( '%d subscription', '%d subscriptions', $total, 'invoicing' ),
								$total
							)
						);
						?>
					</div>
					<?php GetPaid_Meta_Box_Item_Invoices::output_pagination( $paged, $pages, self::PAGE_ARG, 'getpaid-item-subscriptions', __( 'Subscriptions pagination', 'invoicing' ) ); ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Outputs a column value.
	 *
	 * @param string             $column Column key.
	 * @param WPInv_Subscription $subscription Subscription object.
	 * @param int                $item_id Item ID.
	 */
	public static function output_column( $column, $subscription, $item_id ) {

		switch ( $column ) {

			case 'subscription':
				$view_link = esc_url( add_query_arg( 'id', $subscription->get_id(), admin_url( 'admin.php?page=wpinv-subscriptions' ) ) );
				$title     = esc_attr__( 'View Subscription', 'invoicing' );

				echo wp_kses_post( "<a href='$view_link' title='$title'><strong>#" . absint( $subscription->get_id() ) . '</strong></a>' );

				// Parent invoice.
				$invoice = $subscription->get_parent_invoice();

				if ( $invoice->exists() ) {
					$edit_link = esc_url( get_edit_post_link( $invoice->get_id() ) );
					$title     = esc_attr__( 'View Invoice Details', 'invoicing' );

					echo '<br>' . wp_kses_post( "<a href='$edit_link' title='$title' class='text-muted'>" . esc_html( $invoice->get_number() ) . '</a>' );
				}
				break;

			case 'customer':
				$user = get_userdata( $subscription->get_customer_id() );

				if ( $user ) {
					$customer_name = ! empty( $user->display_name ) ? $user->display_name : $user->user_email;
					$view_link     = esc_url( add_query_arg( 'user_id', $user->ID, admin_url( 'user-edit.php' ) ) );
					$title         = esc_attr__( 'View Customer Details', 'invoicing' );

					echo wp_kses_post( "<a href='$view_link' title='$title'><span>" . esc_html( $customer_name ) . '</span></a>' );
				} else {
					esc_html_e( '(Missing User)', 'invoicing' );
				}
				break;

			case 'amount':
				echo wp_kses_post( getpaid_get_formatted_subscription_amount( $subscription ) );
				break;

			case 'start_date':
				$date_time = esc_attr( $subscription->get_date_created() );
				$date      = esc_html( getpaid_format_date_value( $date_time ) );

				echo wp_kses_post( "<span title='$date_time'>$date</span>" );

				$gateway = $subscription->get_parent_invoice()->get_gateway_title();

				if ( ! empty( $gateway ) ) {
					echo '<br><span class="text-muted">' . wp_kses_post( wp_sprintf( __( 'Via %s', 'invoicing' ), esc_html( $gateway ) ) ) . '</span>';
				}
				break;

			case 'renewal_date':
				if ( $subscription->has_status( 'active trialling' ) ) {
					echo esc_html( getpaid_format_date_value( $subscription->get_expiration() ) );
				} else {
					echo '&mdash;';
				}
				break;

			case 'renewals':
				$max_bills = $subscription->get_bill_times();

				echo esc_html( $subscription->get_times_billed() ) . ' / ' . ( empty( $max_bills ) ? '&infin;' : esc_html( $max_bills ) );
				break;

			case 'status':
				echo wp_kses_post( $subscription->get_status_label_html() );

				$status_date = self::get_status_date( $subscription );

				if ( ! empty( $status_date['date'] ) ) {
					echo '<br><span class="text-muted" title="' . esc_attr( $status_date['date'] ) . '">' . esc_html( wp_sprintf( $status_date['label'], getpaid_format_date_value( $status_date['date'] ) ) ) . '</span>';
				}
				break;

			default:
				do_action( 'getpaid_item_subscriptions_column_' . $column, $subscription, $item_id );
				break;
		}
	}

	/**
	 * Returns the date to show under the subscription status.
	 *
	 * Subscription doesn't save the date of status change, so it shows the relevant saved date.
	 *
	 * @param WPInv_Subscription $subscription Subscription object.
	 * @return array Array of label & date.
	 */
	public static function get_status_date( $subscription ) {
		$label = '';
		$date  = '';

		switch ( $subscription->get_status() ) {
			case 'cancelled':
				// End of the paid period.
				$date  = $subscription->get_expiration();
				$label = strtotime( $date ) > current_time( 'timestamp' ) ? _x( 'Ends: %s', 'Cancelled subscription end date', 'invoicing' ) : _x( 'Ended: %s', 'Cancelled subscription end date', 'invoicing' );
				break;

			case 'expired':
				$date  = $subscription->get_expiration();
				$label = _x( 'Expired: %s', 'Subscription expired date', 'invoicing' );
				break;

			case 'completed':
				// Date of the last payment.
				$date  = self::get_last_payment_date( $subscription );
				$label = _x( 'Completed: %s', 'Subscription completed date', 'invoicing' );
				break;

			case 'failing':
				// Due date of the failed payment.
				$date  = $subscription->get_expiration();
				$label = _x( 'Payment due: %s', 'Failing subscription payment due date', 'invoicing' );
				break;

			case 'trialling':
				$date  = $subscription->get_expiration();
				$label = _x( 'Trial ends: %s', 'Subscription trial end date', 'invoicing' );
				break;
		}

		if ( empty( $date ) || '0000-00-00 00:00:00' === $date ) {
			$date = '';
		}

		return apply_filters( 'getpaid_item_subscriptions_status_date', compact( 'label', 'date' ), $subscription );
	}

	/**
	 * Returns the date of the last payment of the subscription.
	 *
	 * @param WPInv_Subscription $subscription Subscription object.
	 * @return string
	 */
	public static function get_last_payment_date( $subscription ) {
		$date     = '';
		$payments = $subscription->get_child_payments();

		foreach ( (array) $payments as $payment ) {
			$payment = new WPInv_Invoice( $payment );

			// Renewal of another subscription in the same invoice.
			if ( ! $payment->exists() || ( $payment->get_subscription_id() && (int) $payment->get_subscription_id() !== (int) $subscription->get_id() ) ) {
				continue;
			}

			$completed = $payment->get_completed_date();

			if ( ! empty( $completed ) && $completed > $date ) {
				$date = $completed;
			}
		}

		// No renewals, use the parent invoice paid date.
		if ( empty( $date ) ) {
			$date = $subscription->get_parent_invoice()->get_completed_date();
		}

		return $date;
	}

	/**
	 * Retrieves the subscriptions linked to the item, latest created first.
	 *
	 * A subscription can contain multiple items with the same billing period, so
	 * subscriptions are matched by the subscription item and by the subscription group items.
	 *
	 * @param int $item_id Item ID.
	 * @return int[]
	 */
	public static function get_subscription_ids( $item_id ) {
		global $wpdb;

		$item_id = absint( $item_id );

		if ( empty( $item_id ) ) {
			return array();
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT subscriptions.id, subscriptions.product_id, subscriptions.parent_payment_id, subscriptions.created
				FROM {$wpdb->prefix}wpinv_subscriptions AS subscriptions
				LEFT JOIN {$wpdb->prefix}getpaid_invoice_items AS items ON items.post_id = subscriptions.parent_payment_id AND items.item_id = %d
				WHERE subscriptions.product_id = %d OR items.item_id = %d
				ORDER BY subscriptions.created DESC, subscriptions.id DESC",
				$item_id,
				$item_id,
				$item_id
			)
		);

		$subscription_ids = array();

		foreach ( (array) $results as $row ) {
			if ( (int) $row->product_id === $item_id ) {
				$subscription_ids[] = (int) $row->id;
				continue;
			}

			// Parent invoice contains the item: make sure the item belongs to this subscription.
			$subscription_group = getpaid_get_invoice_subscription_group( (int) $row->parent_payment_id, (int) $row->id );

			if ( ! empty( $subscription_group['items'] ) && array_key_exists( $item_id, $subscription_group['items'] ) ) {
				$subscription_ids[] = (int) $row->id;
			}
		}

		return apply_filters( 'getpaid_item_subscription_ids', array_values( array_unique( $subscription_ids ) ), $item_id );
	}
}
