<?php
/**
 * Record the bill meta after JaiPay has checked a slip.
 *
 * JaiPay already set the order status (paid-N / wait-verify-N) before firing this,
 * so we only write _billN_* meta here — no update_status, which would also re-trigger
 * the bill2 cleanup in bill-meta.php. _bill2_amount stays as the admin set it.
 */
add_action( 'jaipay_slip_result', function ( $order_id, $bill, $result ) {
    $bill = (int) $bill;
    if ( ! in_array( $bill, [ 1, 2 ], true ) ) return;

    // Fresh copy: JaiPay saved the new status on its own order object.
    $order = wc_get_order( (int) $order_id );
    if ( ! $order ) return;

    if ( ! empty( $result['success'] ) ) {
        $order->update_meta_data( "_bill{$bill}_status", 'paid' );
        $order->update_meta_data( "_bill{$bill}_paid_at", gmdate( 'Y-m-d\TH:i:s.000\Z' ) );
    } elseif ( ! empty( $result['manual'] ) ) {
        $order->update_meta_data( "_bill{$bill}_status", 'submitted' );
    } else {
        return;
    }
    $order->save();
}, 10, 3 );
