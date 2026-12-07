<?php
	$getpaid_processing_url = remove_query_arg( 'payment-confirm' );
?>
<div id="wpinv-payment-processing">
    <p>
        <?php
            echo wp_sprintf(
                wp_kses_post( __( 'Your payment is processing. This page will reload automatically in 10 seconds. If it does not, click <a href="%s">here</a>.', 'invoicing' ) ),
                esc_url( $getpaid_processing_url )
            );
        ?>
        <i class="fa fa-spin fa-refresh"></i>
    </p>
    <script type="text/javascript">
        setTimeout(
            function(){
                window.location.href = <?php echo wp_json_encode( esc_url_raw( $getpaid_processing_url ) ); ?>;
            },
            10000
        );
    </script>
</div>
