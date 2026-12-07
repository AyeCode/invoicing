<?php
/**
 * Main Subscriptions class.
 *
 */

defined( 'ABSPATH' ) || exit;
/**
 * Main Subscriptions class.
 *
 */
class WPInv_Subscriptions {

    /**
	 * Class constructor.
	 */
    public function __construct() {

        // Fire gateway specific hooks when a subscription changes.
        add_action( 'getpaid_subscription_status_changed', array( $this, 'process_subscription_status_change' ), 10, 3 );

        // De-activate a subscription whenever the invoice changes payment statuses.
        add_action( 'getpaid_invoice_status_changed', array( $this, 'maybe_deactivate_invoice_subscription' ), 20, 1 );

        // A refunded renewal gives back the period it paid for, once its subscription is no longer renewing.
        add_action( 'getpaid_invoice_status_changed', array( $this, 'maybe_take_back_refunded_renewal' ), 30, 3 );
        add_action( 'getpaid_subscription_status_changed', array( $this, 'maybe_take_back_ended_subscription_renewal' ), 20, 3 );

        // Handles subscription cancelations.
        add_action( 'getpaid_authenticated_action_subscription_cancel', array( $this, 'user_cancel_single_subscription' ) );

        // Create a subscription whenever an invoice is created, (and update it when it is updated).
        add_action( 'wpinv_invoice_metabox_saved', array( $this, 'maybe_update_invoice_subscription' ), 5 );
        add_action( 'getpaid_checkout_invoice_updated', array( $this, 'maybe_update_invoice_subscription' ), 5 );

        // Handles admin subscription update actions.
        add_action( 'getpaid_authenticated_admin_action_update_single_subscription', array( $this, 'admin_update_single_subscription' ) );
        add_action( 'getpaid_authenticated_admin_action_subscription_manual_renew', array( $this, 'admin_renew_single_subscription' ) );
        add_action( 'getpaid_authenticated_admin_action_subscription_manual_delete', array( $this, 'admin_delete_single_subscription' ) );

        // Filter invoice item row actions.
        add_action( 'getpaid-invoice-page-line-item-actions', array( $this, 'filter_invoice_line_item_actions' ), 10, 3 );
    }

    /**
     * Returns an invoice's subscription.
     *
     * @param WPInv_Invoice $invoice
     * @return WPInv_Subscription|bool
     */
    public function get_invoice_subscription( $invoice ) {
        $subscription_id = $invoice->get_subscription_id();

        // Fallback to the parent invoice if the child invoice has no subscription id.
        if ( empty( $subscription_id ) && $invoice->is_renewal() ) {
            $subscription_id = $invoice->get_parent_payment()->get_subscription_id();
        }

        // Fetch the subscription.
        $subscription = new WPInv_Subscription( $subscription_id );

        // Return subscription or use a fallback for backwards compatibility.
        return $subscription->exists() ? $subscription : wpinv_get_invoice_subscription( $invoice );
    }

    /**
     * Returns the appropriate subscription status based on the invoice status.
     *
     * @param string $invoice_status
     * @return string
     */
    protected function get_subscription_status_from_invoice_status( $invoice_status ) {
        $status_mapping = array(
            'draft'            => 'pending',
            'wpi-failed'       => 'failing',
            'wpi-processing'   => 'pending',
            'wpi-onhold'       => 'pending',
            'publish'          => 'active',
            'wpi-renewal'      => 'active',
            'wpi-cancelled'    => 'cancelled',
            'wpi-pending'      => 'pending',
            'wpi-refunded'     => 'cancelled'
        );

        return isset( $status_mapping[ $invoice_status ] ) ? $status_mapping[ $invoice_status ] : 'pending';
    }

    /**
     * Deactivates the invoice subscription(s) whenever an invoice status changes.
     *
     * @param WPInv_Invoice $invoice
     */
    public function maybe_deactivate_invoice_subscription( $invoice ) {
        if ( ! empty( $invoice ) && $invoice->is_renewal() && $invoice->has_status( 'pending', 'wpi-pending', 'trash', 'future', 'draft', 'auto-draft' ) ) {
            return;
        }

        // A refund does not stop the subscription at the gateway, so it does not cancel it here either. Cancelling is a
        // separate choice: the "Cancel subscription" option when refunding, or the gateway's own cancellation notice.
        if ( ! empty( $invoice ) && $invoice->has_status( 'wpi-refunded' ) && ! apply_filters( 'getpaid_cancel_subscription_on_refund', false, $invoice ) ) {
            return;
        }

        // While the first invoice is held for a charge mismatch, its renewals do not change the subscription: it stays
        // Pending until the admin marks the first invoice paid (getpaid_start_held_invoice_subscriptions()). Deliberately
        // also for failed, refunded or cancelled renewals: the subscription grants nothing while Pending anyway.
        if ( ! empty( $invoice ) && ! $invoice->is_parent() && getpaid_is_charge_mismatch_held( wpinv_get_invoice( $invoice->get_parent_id() ) ) ) {
            return;
        }

        $subscriptions = getpaid_get_invoice_subscriptions( $invoice );

        if ( empty( $subscriptions ) ) {
            return;
        }

        if ( ! is_array( $subscriptions ) ) {
            $subscriptions = array( $subscriptions );
        }

        $new_status = $this->get_subscription_status_from_invoice_status( $invoice->get_status() );

        foreach ( $subscriptions as $subscription ) {
            $status = $new_status;

            // Paying the first invoice of a free trial subscription starts the trial, not the paid period.
            if ( 'active' === $status && $invoice->is_parent() && $subscription->has_trial_period() && $subscription->has_status( 'pending trialling' ) ) {
                $status = 'trialling';
            }

            if ( ! $subscription->has_status( $status . ' expired completed' ) ) {
                $subscription->set_status( $status );
                $subscription->save();
            }
        }
    }

    /**
     * The invoice meta that marks a refunded renewal whose period was taken back from its subscription.
     */
    const PERIOD_TAKEN_BACK = '_getpaid_renewal_period_taken_back';

    /**
     * A renewal invoice was refunded, or a refunded one was paid again.
     *
     * @since 2.8.68
     * @param WPInv_Invoice $invoice
     * @param string        $from
     * @param string        $to
     */
    public function maybe_take_back_refunded_renewal( $invoice, $from, $to ) {
        $subscription = empty( $invoice ) || $invoice->is_parent() ? false : $this->get_invoice_subscription( $invoice );

        if ( empty( $subscription ) || ! $subscription->exists() ) {
            return;
        }

        if ( 'wpi-refunded' === $to ) {
            $this->take_back_refunded_renewal_periods( $subscription );
        } elseif ( $invoice->is_paid() && get_post_meta( $invoice->get_id(), self::PERIOD_TAKEN_BACK, true ) ) {
            // Paid again (the refund was undone): the subscription gets the period back.
            delete_post_meta( $invoice->get_id(), self::PERIOD_TAKEN_BACK );
            $this->move_subscription_date( $subscription, '+', 1, $invoice->get_number() );
        }
    }

    /**
     * A subscription stopped renewing (cancelled, expired, completed): its last renewals may have been refunded before.
     *
     * @since 2.8.68
     * @param WPInv_Subscription $subscription
     * @param string             $from
     * @param string             $to
     */
    public function maybe_take_back_ended_subscription_renewal( $subscription, $from, $to ) {
        if ( in_array( $to, array( 'cancelled', 'expired', 'completed' ), true ) ) {
            $this->take_back_refunded_renewal_periods( $subscription );
        }
    }

    /**
     * Takes back the periods that refunded renewals paid for: the subscription's date goes back one period for each of
     * its latest renewals that is refunded, so whatever follows that date (a license, a membership) ends when the
     * customer last paid up to.
     *
     * Only for a subscription that is no longer renewing. A refund does not stop a subscription (see
     * maybe_deactivate_invoice_subscription()), so one that is still running keeps its date: the gateway will charge it
     * again on that date. Each renewal is taken back once. A renewal paid after the subscription had lapsed moved the date from the day it was
     * paid, so taking a period back leaves the customer the lapsed gap: deliberate, it errs in their favour.
     *
     * @since 2.8.68
     * @param WPInv_Subscription $subscription
     * @return bool Whether any period was taken back.
     */
    public function take_back_refunded_renewal_periods( $subscription ) {
        global $wpdb;

        if ( empty( $subscription ) || ! $subscription->exists() || $subscription->has_status( 'active trialling failing pending' ) ) {
            return false;
        }

        // Its renewals that were paid at some point, latest first. As in getpaid_count_subscription_invoices(), a renewal
        // held because the amount charged did not match was paid, and moved the date.
        $renewals = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_status FROM $wpdb->posts WHERE post_parent = %d AND post_type = 'wpi_invoice' AND ( post_status IN ( 'publish', 'wpi-processing', 'wpi-renewal', 'wpi-refunded' ) OR ( post_status = 'wpi-onhold' AND ID IN ( SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_getpaid_charge_mismatch' ) ) ) ORDER BY post_date DESC, ID DESC",
                $subscription->get_parent_payment_id()
            )
        );
        $own      = array();
        $refunded = array();

        // Leave out another subscription's renewals (one order can hold several subscriptions).
        foreach ( $renewals as $renewal ) {
            $renewal_subscription = (int) get_post_meta( $renewal->ID, '_wpinv_subscription_id', true );

            if ( ! $renewal_subscription || $renewal_subscription === (int) $subscription->get_id() ) {
                $own[] = $renewal;
            }
        }

        // Payments made in all: those that count now, plus the renewals refunded since.
        $bill_times = (int) $subscription->get_bill_times();
        $payments   = $subscription->get_times_billed() + count( wp_list_filter( $own, array( 'post_status' => 'wpi-refunded' ) ) );

        foreach ( $own as $i => $renewal ) {
            // The latest renewal that is still paid: everything before it stands.
            if ( 'wpi-refunded' !== $renewal->post_status ) {
                break;
            }

            // The payment that completed a fixed number of payments never moved the date (renew() completes instead).
            if ( $bill_times > 0 && $payments - $i >= $bill_times ) {
                continue;
            }

            $invoice = wpinv_get_invoice( $renewal->ID );

            // Not taken back already, was paid, and the subscription date is still past the renewal's own.
            if ( $invoice && ! get_post_meta( $renewal->ID, self::PERIOD_TAKEN_BACK, true ) && (int) strtotime( (string) $invoice->get_date_completed() ) > 0 && strtotime( (string) $subscription->get_expiration() ) > strtotime( $invoice->get_date_created() ) ) {
                $refunded[ $renewal->ID ] = $invoice->get_number();
            }
        }

        if ( empty( $refunded ) || ! $this->move_subscription_date( $subscription, '-', count( $refunded ), implode( ', ', $refunded ) ) ) {
            return false;
        }

        foreach ( array_keys( $refunded ) as $invoice_id ) {
            update_post_meta( $invoice_id, self::PERIOD_TAKEN_BACK, 1 );
        }

        return true;
    }

    /**
     * Moves a subscription's date back (a refunded renewal) or forward again (the refund undone) by whole periods,
     * and notes it on the first invoice.
     *
     * @since 2.8.68
     * @param WPInv_Subscription $subscription
     * @param string             $direction '-' or '+'.
     * @param int                $periods   How many periods.
     * @param string             $invoices  The renewal invoice number(s), for the note.
     * @return bool Whether the date moved.
     */
    protected function move_subscription_date( $subscription, $direction, $periods, $invoices ) {
        $old    = $subscription->get_expiration();
        $period = $subscription->get_period();
        $count  = max( 1, (int) $subscription->get_frequency() ) * $periods;
        $new    = empty( $period ) ? false : strtotime( "$direction $count $period", (int) strtotime( (string) $old ) );

        if ( empty( $old ) || '0000-00-00 00:00:00' === $old || empty( $new ) ) {
            return false;
        }

        $new = date( 'Y-m-d H:i:s', $new );

        $subscription->set_expiration( $new );
        $subscription->save();

        $subscription->get_parent_payment()->add_note(
            sprintf(
                /* translators: 1: renewal invoice number(s), 2: old date, 3: new date */
                '-' === $direction ? __( 'Renewal %1$s refunded: the subscription date moved back from %2$s to %3$s.', 'invoicing' ) : __( 'Renewal %1$s paid again: the subscription date moved on from %2$s to %3$s.', 'invoicing' ),
                $invoices,
                getpaid_format_date( $old ),
                getpaid_format_date( $new )
            ),
            false,
            false,
            true
        );

        /**
         * Fires after a subscription's date is moved because a renewal was refunded, or its refund undone.
         *
         * @since 2.8.68
         * @param WPInv_Subscription $subscription The subscription, with its new date.
         * @param string             $old          The date before.
         * @param string             $new          The date now.
         */
        do_action( 'getpaid_subscription_renewal_date_moved', $subscription, $old, $new );

        return true;
    }

    /**
	 * Processes subscription status changes.
     *
     * @param WPInv_Subscription $subscription
     * @param string $from
     * @param string $to
	 */
    public function process_subscription_status_change( $subscription, $from, $to ) {

        $gateway = $subscription->get_gateway();

        if ( ! empty( $gateway ) ) {
            $gateway = sanitize_key( $gateway );
            $from    = sanitize_key( $from );
            $to      = sanitize_key( $to );
            do_action( "getpaid_{$gateway}_subscription_$to", $subscription, $from );
        }

    }

    /**
     * Get pretty subscription frequency
     *
     * @param $period
     * @param int $frequency_count The frequency of the period.
     * @deprecated
     * @return mixed|string|void
     */
    public static function wpinv_get_pretty_subscription_frequency( $period, $frequency_count = 1 ) {
        return getpaid_get_subscription_period_label( $period, $frequency_count );
    }

	/**
	 * Handles cancellation requests for a subscription
	 *
	 * @access      public
	 * @since       1.0.0
	 * @return      void
	 */
	public function user_cancel_single_subscription( $data ) {
		// Ensure there is a subscription to cancel.
		if ( empty( $data['subscription'] ) ) {
			return;
		}

		$subscription = new WPInv_Subscription( (int) $data['subscription'] );

		if ( ! $subscription->exists() || $subscription->get_customer_id() != get_current_user_id() ) {
			// Ensure that it exists and that it belongs to the current user.
			$notice = 'perm_cancel_subscription';
		} else if ( ! $subscription->can_cancel() ) {
			// Can it be cancelled.
			$notice = 'cannot_cancel_subscription';
		} else {
			// Cancel it.
			$subscription->get_parent_payment()->add_note( wp_sprintf( __( 'User has initiated a subscription cancellation #%d.', 'invoicing' ), $subscription->get_id() ), false, false, true );

			$subscription->cancel();
			$notice = 'cancelled_subscription';
		}

		$redirect = array(
			'getpaid-action' => false,
			'getpaid-nonce'  => false,
			'wpinv-notice'   => $notice,
		);

		wp_safe_redirect( add_query_arg( $redirect ) );
		exit;
	}

    /**
     * Creates a subscription(s) for an invoice.
     *
     * @access      public
     * @param       WPInv_Invoice $invoice
     * @since       1.0.0
     */
    public function maybe_create_invoice_subscription( $invoice ) {
        global $getpaid_subscriptions_skip_invoice_update;

        // Abort if it is not recurring.
        if ( ! $invoice->is_type( 'invoice' ) || $invoice->is_free() || ! $invoice->is_recurring() || $invoice->is_renewal() ) {
            return;
        }

        // Either group the subscriptions or only process a single suscription.
        if ( getpaid_should_group_subscriptions( $invoice ) ) {

            $subscription_groups = array();
            $is_first            = true;

            foreach ( getpaid_calculate_subscription_totals( $invoice ) as $group_key => $totals ) {
                $subscription_groups[ $group_key ] = $this->create_invoice_subscription_group( $totals, $invoice, 0, $is_first );

                if ( $is_first ) {
                    $getpaid_subscriptions_skip_invoice_update = true;
                    $invoice->set_subscription_id( $subscription_groups[ $group_key ]['subscription_id'] );
                    $invoice->save();
                    $getpaid_subscriptions_skip_invoice_update = false;
                }

                $is_first                          = false;
            }

            // Cache subscription groups.
            update_post_meta( $invoice->get_id(), 'getpaid_subscription_groups', $subscription_groups );
            return true;

        }

        $subscription = new WPInv_Subscription();
        return $this->update_invoice_subscription( $subscription, $invoice );

    }

    /**
     * Saves a new invoice subscription group.
     *
     * @access      public
     * @param       array $totals
     * @param       WPInv_Invoice $invoice
     * @param       int $subscription_id Current subscription id of the group.
     * @param       bool $is_first Whether or not this is the first subscription group for the invoice. In which case we'll add totals of non-recurring items.
     *
     * @since       2.3.0
     */
    public function create_invoice_subscription_group( $totals, $invoice, $subscription_id = 0, $is_first = false ) {

        $subscription  = new WPInv_Subscription( (int) $subscription_id );
        $initial_amt   = $totals['initial_total'];
        $recurring_amt = $totals['recurring_total'];
        $fees          = array();

        // Maybe add recurring fees.
        if ( $is_first ) {

            foreach ( $invoice->get_fees() as $i => $fee ) {
                if ( ! empty( $fee['recurring_fee'] ) ) {
                    $initial_amt   += wpinv_sanitize_amount( $fee['initial_fee'] );
                    $recurring_amt += wpinv_sanitize_amount( $fee['recurring_fee'] );
                    $fees[ $i ]       = $fee;
                }
            }
        }

        $subscription->set_customer_id( $invoice->get_user_id() );
        $subscription->set_parent_invoice_id( $invoice->get_id() );
        $subscription->set_initial_amount( $initial_amt );
        $subscription->set_recurring_amount( $recurring_amt );
        $subscription->set_date_created( current_time( 'mysql' ) );
        $subscription->set_status( $invoice->is_paid() ? 'active' : 'pending' );
        $subscription->set_product_id( $totals['item_id'] );
        $subscription->set_period( $totals['period'] );
        $subscription->set_frequency( $totals['interval'] );
        $subscription->set_bill_times( $totals['recurring_limit'] );
        $subscription->set_next_renewal_date( $totals['renews_on'] );

        // Trial periods. The subscription stays pending until the invoice is paid, then activate() starts the trial.
        if ( ! empty( $totals['trialling'] ) ) {
            $subscription->set_trial_period( $totals['trialling'] );

            if ( $invoice->is_paid() ) {
                $subscription->set_status( 'trialling' );
            }

        // If initial amount is free, treat it as a free trial even if the subscription item does not have a free trial.
        } elseif ( empty( $initial_amt ) ) {
            $subscription->set_trial_period( $totals['interval'] . ' ' . $totals['period'] );

            if ( $invoice->is_paid() ) {
                $subscription->set_status( 'trialling' );
            }
        } else {
            $subscription->set_trial_period( '' );
        }

        $subscription->save();

        $totals['subscription_id'] = $subscription->get_id();
        $totals['fees']            = $fees;

        return $totals;
    }

    /**
     * Moves an invoice's subscriptions to the invoice's customer, e.g. after an admin changes the customer of a paid invoice.
     *
     * @access      public
     * @param       WPInv_Subscription|WPInv_Subscription[] $subscriptions
     * @param       WPInv_Invoice $invoice
     * @since       2.8.64
     */
    public function maybe_update_subscriptions_customer( $subscriptions, $invoice ) {

        $customer_id = (int) $invoice->get_user_id();

        if ( empty( $customer_id ) ) {
            return;
        }

        if ( ! is_array( $subscriptions ) ) {
            $subscriptions = array( $subscriptions );
        }

        // The customer record of the new user, for the renewal invoices.
        $customer = getpaid_get_customer_by_user_id( $customer_id );

        foreach ( $subscriptions as $subscription ) {
            if ( ! $subscription->exists() || (int) $subscription->get_customer_id() === $customer_id ) {
                continue;
            }

            $old_customer_id = (int) $subscription->get_customer_id();

            $subscription->set_customer_id( $customer_id );
            $subscription->save();

            // Renewal invoices of the previous customer go with it, so the payment history stays with the subscription.
            foreach ( $subscription->get_child_payments( false ) as $post ) {
                $renewal = new WPInv_Invoice( $post->ID );

                if ( ! $renewal->exists() || (int) $renewal->get_user_id() !== $old_customer_id ) {
                    continue;
                }

                $renewal->set_author( $customer_id );
                if ( ! empty( $customer ) ) {
                    $renewal->set_customer_id( $customer->get_id() );
                }
                $renewal->save();

                /**
                 * Fires after a renewal invoice moved to its subscription's new customer.
                 *
                 * @param WPInv_Invoice $renewal         The renewal invoice.
                 * @param int           $old_customer_id The previous user id.
                 * @param int           $customer_id     The new user id.
                 */
                do_action( 'getpaid_invoice_user_changed', $renewal, $old_customer_id, $customer_id );
            }
        }

    }

    /**
     * (Maybe) Updates a subscription for an invoice.
     *
     * @access      public
     * @param       WPInv_Invoice $invoice
     * @since       1.0.19
     */
    public function maybe_update_invoice_subscription( $invoice ) {
        global $getpaid_subscriptions_skip_invoice_update;

        if ( ! $invoice instanceof WPInv_Invoice ) {
            return;
        }

        // Avoid infinite loops.
        if ( ! empty( $getpaid_subscriptions_skip_invoice_update ) ) {
            return;
        }

        // Do not process renewals.
        if ( $invoice->is_renewal() ) {
            return;
        }

        // Delete existing subscriptions if available and the invoice is not recurring.
        if ( ! $invoice->is_recurring() ) {
            $this->delete_invoice_subscriptions( $invoice );
            return;
        }

        // Fetch existing subscriptions.
        $subscriptions = getpaid_get_invoice_subscriptions( $invoice );

        // Create new ones if no existing subscriptions.
        if ( empty( $subscriptions ) ) {
            return $this->maybe_create_invoice_subscription( $invoice );
        }

        // Keep the subscriptions with the invoice's customer, even when the invoice is paid.
        $this->maybe_update_subscriptions_customer( $subscriptions, $invoice );

        // Abort if an invoice is paid and already has a subscription.
        if ( $invoice->is_paid() || $invoice->is_refunded() ) {
            return;
        }

        $is_grouped   = is_array( $subscriptions );
        $should_group = getpaid_should_group_subscriptions( $invoice );

        // Ensure that the subscriptions are only grouped if there are more than 1 recurring items.
        if ( $is_grouped != $should_group ) {
            $this->delete_invoice_subscriptions( $invoice );
            delete_post_meta( $invoice->get_id(), 'getpaid_subscription_groups' );
            return $this->maybe_create_invoice_subscription( $invoice );
        }

        // If there is only one recurring item...
        if ( ! $is_grouped ) {
            return $this->update_invoice_subscription( $subscriptions, $invoice );
        }

        // Process subscription groups.
        $current_groups      = getpaid_get_invoice_subscription_groups( $invoice->get_id() );
        $subscription_groups = array();
        $is_first            = true;

        // Create new subscription groups.
        foreach ( getpaid_calculate_subscription_totals( $invoice ) as $group_key => $totals ) {
            $subscription_id                   = isset( $current_groups[ $group_key ] ) ? $current_groups[ $group_key ]['subscription_id'] : 0;
            $subscription_groups[ $group_key ] = $this->create_invoice_subscription_group( $totals, $invoice, $subscription_id, $is_first );

            if ( $is_first && $invoice->get_subscription_id() !== $subscription_groups[ $group_key ]['subscription_id'] ) {
                $getpaid_subscriptions_skip_invoice_update = true;
                $invoice->set_subscription_id( $subscription_groups[ $group_key ]['subscription_id'] );
                $invoice->save();
                $getpaid_subscriptions_skip_invoice_update = false;
            }

            $is_first                          = false;
        }

        // Delete non-existent subscription groups.
        foreach ( $current_groups as $group_key => $data ) {
            if ( ! isset( $subscription_groups[ $group_key ] ) ) {
                $subscription = new WPInv_Subscription( (int) $data['subscription_id'] );

                if ( $subscription->exists() ) {
                    $subscription->delete( true );
                }
}
        }

        // Cache subscription groups.
        update_post_meta( $invoice->get_id(), 'getpaid_subscription_groups', $subscription_groups );
        return true;

    }

    /**
     * Deletes invoice subscription(s).
     *
     * @param WPInv_Invoice $invoice
     */
    public function delete_invoice_subscriptions( $invoice ) {

        $subscriptions = getpaid_get_invoice_subscriptions( $invoice );

        if ( empty( $subscriptions ) ) {
            return;
        }

        if ( ! is_array( $subscriptions ) ) {
            $subscriptions = array( $subscriptions );
        }

        foreach ( $subscriptions as $subscription ) {
            $subscription->delete( true );
        }

    }

    /**
     * Updates a subscription for an invoice.
     *
     * @access      public
     * @param       WPInv_Subscription $subscription
     * @param       WPInv_Invoice $invoice
     * @since       1.0.19
     */
    public function update_invoice_subscription( $subscription, $invoice ) {

        // Delete the subscription if an invoice is free or nolonger recurring.
        if ( ! $invoice->is_type( 'invoice' ) || $invoice->is_free() || ! $invoice->is_recurring() ) {
            return $subscription->delete();
        }

        $subscription->set_customer_id( $invoice->get_user_id() );
        $subscription->set_parent_invoice_id( $invoice->get_id() );
        $subscription->set_initial_amount( $invoice->get_initial_total() );
        $subscription->set_recurring_amount( $invoice->get_recurring_total() );
        $subscription->set_date_created( current_time( 'mysql' ) );
        $subscription->set_status( $invoice->is_paid() ? 'active' : 'pending' );

        // Get the recurring item and abort if it does not exist.
        $subscription_item = $invoice->get_recurring( true );
        if ( ! $subscription_item->get_id() ) {
            $invoice->set_subscription_id( 0 );
            $invoice->save();
            return $subscription->delete();
        }

        $subscription->set_product_id( $subscription_item->get_id() );
        $subscription->set_period( $subscription_item->get_recurring_period( true ) );
        $subscription->set_frequency( $subscription_item->get_recurring_interval() );
        $subscription->set_bill_times( $subscription_item->get_recurring_limit() );

        // Calculate the next renewal date.
        $period       = $subscription_item->get_recurring_period( true );
        $interval     = $subscription_item->get_recurring_interval();

        $is_trial = false;

        // If the subscription item has a trial period...
        if ( $subscription_item->has_free_trial() ) {
            $period   = $subscription_item->get_trial_period( true );
            $interval = $subscription_item->get_trial_interval();
            $subscription->set_trial_period( $interval . ' ' . $period );
            $is_trial = true;
        }

        // If initial amount is free, treat it as a free trial even if the subscription item does not have a free trial.
        if ( $invoice->has_free_trial() ) {
            $subscription->set_trial_period( $interval . ' ' . $period );
            $is_trial = true;
        }

        // The trial only starts once the invoice is paid (see WPInv_Subscription::activate()), so an abandoned checkout stays pending.
        if ( ! $is_trial ) {
            $subscription->set_trial_period( '' );
        } elseif ( $invoice->is_paid() ) {
            $subscription->set_status( 'trialling' );
        }

        // Calculate the next renewal date.
        $expiration = date( 'Y-m-d H:i:s', strtotime( "+$interval $period", strtotime( $subscription->get_date_created() ) ) );

        $subscription->set_next_renewal_date( $expiration );
        $subscription->save();
        $invoice->set_subscription_id( $subscription->get_id() );
        return $subscription->get_id();

    }

    /**
     * Fired when an admin updates a subscription via the single subscription single page.
     *
     * @param       array $data
     * @since       1.0.19
     */
    public function admin_update_single_subscription( $args ) {

        // Ensure the subscription exists and that a status has been given.
        if ( empty( $args['subscription_id'] ) ) {
            return;
        }

        // Retrieve the subscriptions.
        $subscription = new WPInv_Subscription( $args['subscription_id'] );

        if ( $subscription->get_id() ) {

            $subscription->set_props(
                array(
                    'status'       => isset( $args['subscription_status'] ) ? $args['subscription_status'] : null,
                    'profile_id'   => isset( $args['wpinv_subscription_profile_id'] ) ? $args['wpinv_subscription_profile_id'] : null,
                    'date_created' => ! empty( $args['wpinv_subscription_date_created'] ) ? $args['wpinv_subscription_date_created'] : null,
                    'expiration'   => ! empty( $args['wpinv_subscription_expiration'] ) ? $args['wpinv_subscription_expiration'] : null,
                    'bill_times'   => ! empty( $args['wpinv_subscription_max_bill_times'] ) ? $args['wpinv_subscription_max_bill_times'] : null,
                )
            );

            $changes = $subscription->get_changes();

            $subscription->save();
            getpaid_admin()->show_info( __( 'Subscription updated', 'invoicing' ) );

            do_action( 'getpaid_admin_updated_subscription', $subscription, $args, $changes );
        }

    }

    /**
     * Fired when an admin manually renews a subscription.
     *
     * @param       array $data
     * @since       1.0.19
     */
    public function admin_renew_single_subscription( $args ) {

        // Ensure the subscription exists and that a status has been given.
        if ( empty( $args['id'] ) ) {
            return;
        }

        // Retrieve the subscriptions.
        $subscription = new WPInv_Subscription( $args['id'] );

        if ( $subscription->get_id() ) {

            do_action( 'getpaid_admin_renew_subscription', $subscription );

            $args = array( 'transaction_id' => $subscription->get_parent_invoice()->generate_key( 'renewal_' ) );

            if ( ! $subscription->add_payment( $args ) ) {
                getpaid_admin()->show_error( __( 'We are unable to renew this subscription as the parent invoice does not exist.', 'invoicing' ) );
            } else {
                $subscription->renew();
                getpaid_admin()->show_info( __( 'This subscription has been renewed and extended.', 'invoicing' ) );
            }

            wp_safe_redirect(
                add_query_arg(
                    array(
                        'getpaid-admin-action' => false,
                        'getpaid-nonce'        => false,
                    )
                )
            );
            exit;

        }

    }

    /**
     * Fired when an admin manually deletes a subscription.
     *
     * @param       array $data
     * @since       1.0.19
     */
    public function admin_delete_single_subscription( $args ) {

        // Ensure the subscription exists and that a status has been given.
        if ( empty( $args['id'] ) ) {
            return;
        }

        // Retrieve the subscriptions.
        $subscription = new WPInv_Subscription( $args['id'] );

        if ( $subscription->delete() ) {
            getpaid_admin()->show_info( __( 'This subscription has been deleted.', 'invoicing' ) );
        } else {
            getpaid_admin()->show_error( __( 'We are unable to delete this subscription. Please try again.', 'invoicing' ) );
        }

        $redirected = wp_safe_redirect(
            add_query_arg(
                array(
                    'getpaid-admin-action' => false,
                    'getpaid-nonce'        => false,
                    'id'                   => false,
                )
            )
        );

        if ( $redirected ) {
            exit;
        }

    }

    /**
     * Filters the invoice line items actions.
     *
     * @param array actions
     * @param WPInv_Item $item
     * @param WPInv_Invoice $invoice
     */
    public function filter_invoice_line_item_actions( $actions, $item, $invoice ) {

        // Abort if this invoice uses subscription groups.
        $subscriptions = getpaid_get_invoice_subscriptions( $invoice );
        if ( ! $invoice->is_recurring() || ! is_object( $subscriptions ) ) {
            return $actions;
        }

        // Fetch item subscription.
        $args  = array(
            'invoice_in'  => $invoice->is_parent() ? $invoice->get_id() : $invoice->get_parent_id(),
            'product_in'  => $item->get_id(),
            'number'      => 1,
            'count_total' => false,
            'fields'      => 'id',
        );

        $subscription = new GetPaid_Subscriptions_Query( $args );
        $subscription = $subscription->get_results();

        // In case we found a match...
        if ( ! empty( $subscription ) ) {
            $url                     = esc_url( add_query_arg( 'subscription', (int) $subscription[0], get_permalink( (int) wpinv_get_option( 'invoice_subscription_page' ) ) ) );
            $actions['subscription'] = "<a href='$url' class='text-decoration-none'>" . __( 'Manage Subscription', 'invoicing' ) . '</a>';
        }

        return $actions;

    }

}
