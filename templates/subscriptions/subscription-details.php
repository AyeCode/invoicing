<?php

/**
 * Template that prints a single subscription's details
 *
 * This template can be overridden by copying it to yourtheme/invoicing/subscriptions/subscription-details.php.
 *
 * @version 2.8.71
 *
 * @var WPInv_Subscription $subscription
 * @var WPInv_Subscriptions_Widget $widget
 */

defined( 'ABSPATH' ) || exit;

global $aui_bs5;

do_action( 'getpaid_single_subscription_before_notices', $subscription );

// Display errors and notices.
wpinv_print_errors();

$subscription_groups = getpaid_get_invoice_subscription_groups( $subscription->get_parent_invoice_id() );
$subscription_group  = getpaid_get_invoice_subscription_group( $subscription->get_parent_invoice_id(), $subscription->get_id() );

do_action( 'getpaid_before_single_subscription', $subscription, $subscription_groups );

?>
<h2 class="mb-1 h4"><?php esc_html_e( 'Subscription Details', 'invoicing' ); ?></h2>
<table class="table table-bordered">
	<tbody>
		<?php foreach ( $widget->get_single_subscription_columns( $subscription ) as $key => $label ) : ?>
			<tr class="getpaid-subscription-meta-<?php echo esc_attr( $key ); ?>">
				<th class="font-weight-bold" style="width: 35%">
					<?php echo esc_html( $label ); ?>
				</th>
				<td style="width: 65%">
					<?php
						switch ( $key ) {

						case 'status':
							echo esc_html( $subscription->get_status_label() );
							break;

						case 'start_date':
							echo esc_html( getpaid_format_date_value( $subscription->get_date_created() ) );
							break;

						case 'expiry_date':
							echo esc_html( getpaid_format_date_value( $subscription->get_next_renewal_date() ) );
							break;

						case 'initial_amount':
							echo wp_kses_post( wpinv_price( $subscription->get_initial_amount(), $subscription->get_parent_payment()->get_currency() ) );

							if ( $subscription->has_trial_period() ) {

								echo "<small class='text-muted'>&nbsp;";
								printf(
									esc_html_x( '( %1$s trial )', 'Subscription trial period. (e.g.: 1 month trial)', 'invoicing' ),
									esc_html( $subscription->get_trial_period() )
								);
								echo '</small>';

							}

							break;

						case 'recurring_amount':
							$frequency = getpaid_get_subscription_period_label( $subscription->get_period(), $subscription->get_frequency(), '' );
							$amount    = wpinv_price( $subscription->get_recurring_amount(), $subscription->get_parent_payment()->get_currency() );
							echo wp_kses_post( strtolower( "<strong style='font-weight: 500;'>$amount</strong> / <span class='getpaid-item-recurring-period'>$frequency</span>" ) );
							break;

						case 'item':
							if ( empty( $subscription_group ) ) {
								echo wp_kses_post( WPInv_Subscriptions_List_Table::generate_item_markup( $subscription->get_product_id() ) );
							} else {
								$markup = array_map( array( 'WPInv_Subscriptions_List_Table', 'generate_item_markup' ), array_keys( $subscription_group['items'] ) );
								echo wp_kses_post( implode( ' | ', $markup ) );
							}

							break;

						case 'payments':
							$max_activations = (int) $subscription->get_bill_times();
							echo ( (int) $subscription->get_times_billed() ) . ' / ' . ( empty( $max_activations ) ? '&infin;' : (int) $max_activations );

							break;

						}
						do_action( "getpaid_render_single_subscription_column_$key", $subscription );
					?>
				</td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>
<?php if ( ! empty( $subscription_group ) ) : ?>
	<h2 class='mt-5 mb-1 h4'><?php esc_html_e( 'Subscription Items', 'invoicing' ); ?></h2>
	<?php getpaid_admin_subscription_item_details_metabox( $subscription ); ?>
<?php endif; ?>

<h2 class='mt-5 mb-1 h4'><?php esc_html_e( 'Related Invoices', 'invoicing' ); ?></h2>

<?php ob_start();getpaid_admin_subscription_invoice_details_metabox( $subscription ); $invoice_details = ob_get_clean(); echo wp_kses_post( $invoice_details ); ?>

<?php do_action( 'getpaid_after_single_subscription_related_invoices', $subscription, $subscription_groups ); ?>

<?php if ( 1 < count( $subscription_groups ) ) : ?>
	<h2 class='mt-5 mb-1 h4'><?php esc_html_e( 'Related Subscriptions', 'invoicing' ); ?></h2>
	<?php getpaid_admin_subscription_related_subscriptions_metabox( $subscription ); ?>
<?php endif; ?>

<div class="form-text mt-2">
	<?php
		if ( $subscription->can_cancel() ) {
			$cancel_button = sprintf(
				'<a href="%s" class="btn btn-danger btn-sm" onclick="return confirm(\'%s\')">%s</a>',
				esc_url( $subscription->get_cancel_url() ),
				esc_attr__( 'Are you sure you want to cancel this subscription?', 'invoicing' ),
				esc_html__( 'Cancel Subscription', 'invoicing' )
			);

			/**
			 * Filters the Cancel Subscription button on the customer's subscription page. Unlike the
			 * wpinv_subscription_cancel_url and wpinv_subscription_can_cancel filters, it changes the button itself
			 * (label, classes, the confirm prompt) without changing whether or how the subscription can be cancelled,
			 * e.g. to send customers through a cancellation flow first. Return '' to hide it. Only called when the
			 * subscription can be cancelled.
			 *
			 * @since 2.8.65
			 * @param string             $cancel_button The button HTML.
			 * @param WPInv_Subscription $subscription  The subscription.
			 */
			$cancel_button = apply_filters( 'getpaid_subscription_cancel_button', $cancel_button, $subscription );
			if ( '' !== (string) $cancel_button ) {
				echo $cancel_button . '&nbsp;&nbsp;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts; filters return HTML.
			}
		}
		do_action( 'getpaid-single-subscription-page-actions', $subscription );
	?>
	<a href="<?php echo esc_url( getpaid_get_tab_url( 'gp-subscriptions', get_permalink( (int) wpinv_get_option( 'invoice_subscription_page' ) ) ) ); ?>" class="btn btn-secondary btn-sm"><?php esc_html_e( 'Back to Subscriptions', 'invoicing' ); ?></a>
</div>
