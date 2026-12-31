<?php
/**
 * Initialize order status + two-bill meta on order creation.
 */
add_action( 'woocommerce_new_order', function ( $order_id, $order ) {
    // Snapshot QR config ตอนสร้าง order — ป้องกัน mode switch กระทบ order เก่า
    // ให้ JaiPay เป็นคนตัดสินช่องทาง เพื่อให้ค่าที่ snapshot ตรงกับ QR ที่ลูกค้าจะเห็นจริง
    // ถ้าปลั๊กอินถูกปิดอยู่ ปล่อยว่างไว้ ดีกว่าให้ checkout ล้มทั้งเส้น
    $qr = function_exists( 'jaipay_resolve' )
        ? jaipay_resolve()
        : [ 'mode' => 'phone', 'target' => '' ];
    $order->update_meta_data( '_qr_mode',   $qr['mode'] );
    $order->update_meta_data( '_qr_target', $qr['target'] );
}, 10, 2 );

add_action( 'woocommerce_new_order', function ( $order_id, $order ) {
    error_log( sprintf(
        '[bill-meta] woocommerce_new_order fired for order #%d, total=%s',
        $order_id,
        $order->get_total()
    ) );

    $order->set_status( 'pending-payment-1' );
    $order->update_meta_data( '_bill1_status', 'pending' );
    $order->update_meta_data( '_bill1_amount', (float) $order->get_total() );
    $order->update_meta_data( '_bill1_paid_at', '' );
    $order->save();

    $fresh = wc_get_order( $order_id );
    error_log( sprintf(
        '[bill-meta] after save: _bill1_status=%s, _bill1_amount=%s, _bill1_paid_at=%s',
        var_export( $fresh->get_meta( '_bill1_status' ), true ),
        var_export( $fresh->get_meta( '_bill1_amount' ), true ),
        var_export( $fresh->get_meta( '_bill1_paid_at' ), true )
    ) );
}, 10, 2 );

/**
 * When order status rolls back past the bill2 creation point, wipe all bill2 meta so
 * bill2HasMeta becomes false on the thank-you page.
 * Covers WP-admin status changes that bypass the REST API cleanup logic.
 * Safe to fire alongside the API: if status stays paid-1→paid-1 (no change), WC never fires this hook.
 */
add_action( 'woocommerce_order_status_changed', function ( $order_id, $from, $to, $order ) {
    // Statuses where bill2 batch does not yet exist
    $pre_bill2 = [ 'waiting-transfer', 'pending-payment-1', 'wait-verify-1', 'paid-1', 'pending', 'checkout-draft' ];
    // Statuses where bill2 batch has been created
    $post_bill2 = [ 'pending-payment-2', 'wait-verify-2', 'paid-2' ];

    $b2 = $order->get_meta( '_bill2_status', true );
    if ( $b2 === Bill2_API::NO_PAYMENT ) $post_bill2[] = 'paid-1'; // a bill with nothing to ship and nothing to pay is published there
    // Only act when rolling BACK from post-bill2 into pre-bill2
    if ( ! in_array( $to, $pre_bill2, true ) || ! in_array( $from, $post_bill2, true ) ) return;
    if ( ! $b2 ) return; // nothing to clean
    if ( Bill2_API::owes( $order ) ) return; // the shop owes the customer this money, or has sent it: only a recall takes the bill back
    if ( Bill2_After::all( $order ) ) return; // the money owed for refunded pieces was worked out from this bill, and the fees of the held ones are paid with it
    if ( Extra_Bill_API::all( $order ) || Bill2_Carry::on( $order ) || Bill2_Gifts::on( $order ) ) return; // the bills of a later round are made of what this one holds back
    if ( Bill2_Carry::packed( $order ) || ( Bill2_Gifts::taken( $order ) && Bill2_Gifts::packed( $order ) ) ) return; // pieces or gifts of an earlier order are in this parcel: without the bill they would be open again

    Bill2_API::wipe( $order );
    $order->save();
}, 10, 4 );

/**
 * A cancelled order takes no slip (business-rules §5). JaiPay's AJAX slip handler checks no order status and would move
 * the order to paid-N / wait-verify-N, so refuse before it runs (it is on the default priority 10).
 * Same for an order merged into another one and for a Thai or merged bill with nothing to pay; a merge of this customer's orders waits until the slip is checked.
 * Extra Thai bills (number 101 and up) are not JaiPay's: Extra_Bill_API::slip() answers them and ends the request, whatever is wrong with the number.
 */
foreach ( [ 'wp_ajax_promptpay_verify_slip', 'wp_ajax_nopriv_promptpay_verify_slip' ] as $jn_slip_hook ) {
    add_action( $jn_slip_hook, function () {
        $order = wc_get_order( intval( $_POST['order_id'] ?? 0 ) );
        if ( $order && $order->has_status( 'cancelled' ) ) {
            wp_send_json_error( [ 'message' => 'คำสั่งซื้อนี้ถูกยกเลิกแล้ว ชำระเงินไม่ได้' ], 409 );
        }
        $why = $order ? Merge_Write_API::slip_refusal( $order->get_id(), intval( $_POST['bill'] ?? 1 ) ) : null;
        if ( $why !== null ) wp_send_json_error( [ 'message' => $why ], 409 );
        $bill = $_POST['bill'] ?? '1';
        if ( ! is_string( $bill ) || intval( $bill ) >= Extra_Bill_API::FIRST ) {
            Extra_Bill_API::slip( intval( $_POST['order_id'] ?? 0 ), is_string( $bill ) && ctype_digit( $bill ) ? (int) $bill : 0 );
        }
    }, 1 );
}

/**
 * Clean up all _bill* meta when order is permanently deleted.
 */
add_action( 'woocommerce_before_delete_order', function ( $order_id ) {
    $order = wc_get_order( $order_id );
    if ( ! $order ) return;

    foreach ( $order->get_meta_data() as $meta ) {
        if ( str_starts_with( $meta->key, '_bill' ) ) {
            $order->delete_meta_data_by_mid( $meta->id );
        }
    }
    $order->save();
} );
