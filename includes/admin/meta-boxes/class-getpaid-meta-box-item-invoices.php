<?php
/**
 * Item Invoices
 *
 * Display the invoices linked to the item.
 *
 * @since 2.8.71
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * GetPaid_Meta_Box_Item_Invoices Class.
 */
class GetPaid_Meta_Box_Item_Invoices {

	/**
	 * Query arg used for pagination.
	 *
	 * @var string
	 */
	const PAGE_ARG = 'item_invoices_page';

	/**
	 * Output the metabox.
	 *
	 * @param WP_Post $post
	 */
	public static function output( $post ) {
		global $aui_bs5;

		$item_id  = (int) $post->ID;
		$per_page = max( 1, absint( apply_filters( 'getpaid_item_invoices_per_page', 10, $item_id ) ) );
		$paged    = isset( $_GET[ self::PAGE_ARG ] ) ? max( 1, absint( $_GET[ self::PAGE_ARG ] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$total    = self::count_invoices( $item_id );
		$pages    = (int) ceil( $total / $per_page );

		if ( $pages > 0 && $paged > $pages ) {
			$paged = $pages;
		}

		$invoice_ids = $total > 0 ? self::get_invoice_ids( $item_id, $per_page, ( $paged - 1 ) * $per_page ) : array();
		$text_start  = $aui_bs5 ? 'text-start' : 'text-left';

		$columns = apply_filters(
			'getpaid_item_invoices_columns',
			array(
				'number'       => __( 'Invoice', 'invoicing' ),
				'customer'     => __( 'Customer', 'invoicing' ),
				'invoice_date' => __( 'Created', 'invoicing' ),
				'amount'       => __( 'Amount', 'invoicing' ),
				'status'       => __( 'Status', 'invoicing' ),
			),
			$item_id
		);

		?>
		<div class="bsui getpaid-item-invoices" id="getpaid-item-invoices">
			<div class="table-responsive pt-2">
				<table class="table table-bordered table-striped table-hover mb-0">
					<thead class="<?php echo $aui_bs5 ? 'table-light' : 'thead-light'; ?>">
						<tr>
							<?php foreach ( $columns as $key => $label ) : ?>
								<th scope="col" class="<?php echo esc_attr( $text_start . ' getpaid-item-invoices-' . $key ); ?>"><?php echo esc_html( $label ); ?></th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $invoice_ids ) ) : ?>
							<tr>
								<td colspan="<?php echo count( $columns ); ?>" class="<?php echo esc_attr( $text_start ); ?> text-muted"><?php esc_html_e( 'No invoices found for this item.', 'invoicing' ); ?></td>
							</tr>
						<?php endif; ?>

						<?php
						foreach ( $invoice_ids as $invoice_id ) :
							$invoice = new WPInv_Invoice( $invoice_id );

							if ( ! $invoice->exists() ) {
								continue;
							}
							?>
							<tr>
								<?php foreach ( array_keys( $columns ) as $key ) : ?>
									<td class="<?php echo esc_attr( $text_start . ' getpaid-item-invoices-' . $key ); ?>">
										<?php self::output_column( $key, $invoice, $item_id ); ?>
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
								// translators: %d is the number of invoices.
								_n( '%d invoice', '%d invoices', $total, 'invoicing' ),
								$total
							)
						);
						?>
					</div>
					<?php self::output_pagination( $paged, $pages ); ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Outputs a column value.
	 *
	 * @param string        $column Column key.
	 * @param WPInv_Invoice $invoice Invoice object.
	 * @param int           $item_id Item ID.
	 */
	public static function output_column( $column, $invoice, $item_id ) {

		switch ( $column ) {

			case 'number':
				$edit_link       = esc_url( get_edit_post_link( $invoice->get_id() ) );
				$invoice_number  = esc_html( $invoice->get_number() );
				$invoice_details = esc_attr__( 'View Invoice Details', 'invoicing' );

				echo wp_kses_post( "<a href='$edit_link' title='$invoice_details'><strong>$invoice_number</strong></a>" );
				break;

			case 'customer':
				$customer_name = $invoice->get_user_full_name();

				if ( empty( $customer_name ) ) {
					$customer_name = $invoice->get_email();
				}

				if ( ! empty( $customer_name ) && $invoice->get_user_id() ) {
					$customer_details = esc_attr__( 'View Customer Details', 'invoicing' );
					$view_link        = esc_url( add_query_arg( 'user_id', $invoice->get_user_id(), admin_url( 'user-edit.php' ) ) );
					$customer_name    = esc_html( $customer_name );

					echo wp_kses_post( "<a href='$view_link' title='$customer_details'><span>$customer_name</span></a>" );
				} elseif ( ! empty( $customer_name ) ) {
					echo esc_html( $customer_name );
				} else {
					echo '&mdash;';
				}
				break;

			case 'invoice_date':
				$date_time = esc_attr( $invoice->get_created_date() );
				$date      = esc_html( getpaid_format_date_value( $date_time, '&mdash;', true ) );

				echo wp_kses_post( "<span title='$date_time'>$date</span>" );
				break;

			case 'amount':
				$amount          = $invoice->get_total();
				$formated_amount = wpinv_price( $amount, $invoice->get_currency() );

				if ( $invoice->is_refunded() ) {
					$refunded_amount = wpinv_price( 0, $invoice->get_currency() );
					echo wp_kses_post( "<del>$formated_amount</del>&nbsp;<ins>$refunded_amount</ins>" );
				} else {
					$discount = $invoice->get_total_discount();

					if ( ! empty( $discount ) ) {
						$new_amount = wpinv_price( $amount + $discount, $invoice->get_currency() );
						echo wp_kses_post( "<del>$new_amount</del>&nbsp;<ins>$formated_amount</ins>" );
					} else {
						echo wp_kses_post( $formated_amount );
					}
				}

				if ( $invoice->has_status( array( 'publish', 'wpi-processing', 'wpi-onhold', 'wpi-refunded', 'wpi-renewal' ) ) && ( $gateway_title = $invoice->get_gateway_title() ) ) {
					$gateway_title = $invoice->get_gateway_title();

					if ( $transaction_url = $invoice->get_transaction_url() ) {
						$gateway_title = '<a href="' . esc_url( $transaction_url ) . '" target="_blank" title="' . esc_attr__( 'Open transaction link', 'invoicing' ) . '">' . $gateway_title . '</a>';
					}

					$gateway = '<br><small class="meta bsui mt-1"><span class="fs-xs text-muted fst-normal">' . wp_sprintf( _x( 'Via %s', 'Paid via gateway', 'invoicing' ), $gateway_title ) . '</span></small>';
				} else {
					$gateway = '';
				}

				$gateway = apply_filters( 'getpaid_admin_invoices_list_table_gateway', $gateway, $invoice );

				if ( $gateway ) {
					echo wp_kses_post( $gateway ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}

				break;

			case 'status':
				echo wp_kses_post( $invoice->get_status_label_html() );

				$status_date = self::get_status_date( $invoice );

				if ( ! empty( $status_date ) ) {
					echo '<br><span class="text-muted" title="' . esc_attr( $status_date ) . '">' . esc_html( getpaid_format_date_value( $status_date, '', true ) ) . '</span>';
				}
				break;

			default:
				do_action( 'getpaid_item_invoices_column_' . $column, $invoice, $item_id );
				break;
		}
	}

	/**
	 * Returns the date of the paid, renewed or refunded status.
	 *
	 * @param WPInv_Invoice $invoice Invoice object.
	 * @return string
	 */
	public static function get_status_date( $invoice ) {
		$date = '';

		if ( $invoice->has_status( array( 'publish', 'wpi-renewal' ) ) ) {
			// Paid or renewed date.
			$date = $invoice->get_completed_date();
		} elseif ( $invoice->is_refunded() ) {
			// Refunded date. Older refunds don't have it saved, so fallback to the modified date.
			$date = get_post_meta( $invoice->get_id(), '_wpinv_refunded_date', true );

			if ( empty( $date ) ) {
				$date = $invoice->get_modified_date();
			}
		} elseif ( ! $invoice->has_status( array( 'pending', 'wpi-pending', 'draft', 'trash' ) ) ) {
			// Paid or renewed date.
			$date = $invoice->get_modified_date();
		}

		if ( empty( $date ) || '0000-00-00 00:00:00' === $date ) {
			$date = '';
		}

		return apply_filters( 'getpaid_item_invoices_status_date', $date, $invoice );
	}

	/**
	 * Outputs the pagination.
	 *
	 * @param int    $paged Current page.
	 * @param int    $pages Total pages.
	 * @param string $page_arg Optional. Query arg used for pagination.
	 * @param string $anchor Optional. Element ID to scroll to.
	 * @param string $label Optional. Pagination aria label.
	 */
	public static function output_pagination( $paged, $pages, $page_arg = '', $anchor = '', $label = '' ) {
		$page_arg = $page_arg ? $page_arg : self::PAGE_ARG;
		$anchor   = $anchor ? $anchor : 'getpaid-item-invoices';
		$label    = $label ? $label : __( 'Invoices pagination', 'invoicing' );

		$links = paginate_links(
			array(
				'base'      => esc_url_raw( add_query_arg( $page_arg, '%#%' ) ) . '#' . $anchor,
				'format'    => '',
				'current'   => $paged,
				'total'     => $pages,
				'type'      => 'array',
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
				'mid_size'  => 1,
			)
		);

		if ( empty( $links ) ) {
			return;
		}

		echo '<nav aria-label="' . esc_attr( $label ) . '"><ul class="pagination pagination-sm mb-0">';

		foreach ( $links as $link ) {
			$is_current = strpos( $link, 'current' ) !== false;
			$is_dots    = strpos( $link, 'dots' ) !== false;
			$link       = str_replace( 'page-numbers', $is_current ? 'page-link active' : 'page-link', $link );

			echo '<li class="page-item' . ( $is_current ? ' active' : '' ) . ( $is_dots ? ' disabled' : '' ) . '">' . wp_kses_post( $link ) . '</li>';
		}

		echo '</ul></nav>';
	}

	/**
	 * Returns the invoice post types to list.
	 *
	 * @param int $item_id Item ID.
	 * @return array
	 */
	public static function get_post_types( $item_id ) {
		$post_types = apply_filters( 'getpaid_item_invoices_post_types', array( 'wpi_invoice' ), $item_id );

		return array_filter( array_map( 'sanitize_key', (array) $post_types ) );
	}

	/**
	 * Builds the WHERE clause.
	 *
	 * @param int $item_id Item ID.
	 * @return string
	 */
	protected static function get_where( $item_id ) {
		global $wpdb;

		$post_types = self::get_post_types( $item_id );

		if ( empty( $post_types ) ) {
			$post_types = array( 'wpi_invoice' );
		}

		$post_types = "'" . implode( "','", array_map( 'esc_sql', $post_types ) ) . "'";

		return $wpdb->prepare( 'items.item_id = %d', $item_id ) . " AND invoices.post_type IN ( {$post_types} ) AND invoices.post_status NOT IN ( 'trash', 'auto-draft' )";
	}

	/**
	 * Counts the invoices linked to the item.
	 *
	 * @param int $item_id Item ID.
	 * @return int
	 */
	public static function count_invoices( $item_id ) {
		global $wpdb;

		$where = self::get_where( $item_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT( DISTINCT invoices.ID ) FROM {$wpdb->prefix}getpaid_invoice_items AS items INNER JOIN {$wpdb->posts} AS invoices ON invoices.ID = items.post_id WHERE {$where}" );
	}

	/**
	 * Retrieves the invoices linked to the item, latest created first.
	 *
	 * @param int $item_id Item ID.
	 * @param int $limit Limit.
	 * @param int $offset Offset.
	 * @return int[]
	 */
	public static function get_invoice_ids( $item_id, $limit = 20, $offset = 0 ) {
		global $wpdb;

		$where = self::get_where( $item_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT invoices.ID, invoices.post_date FROM {$wpdb->prefix}getpaid_invoice_items AS items INNER JOIN {$wpdb->posts} AS invoices ON invoices.ID = items.post_id WHERE {$where} ORDER BY invoices.post_date DESC, invoices.ID DESC LIMIT %d, %d", absint( $offset ), absint( $limit ) ) );

		return wp_parse_id_list( $ids );
	}
}
