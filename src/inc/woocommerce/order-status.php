<?php
/**
 * Custom Order Status
 */

// 🧾 กลุ่มสถานะ “การชำระเงิน” / 📦 กลุ่มสถานะ “แพ็คสินค้า”
function jaonaichan_get_custom_order_statuses() {
    return array(
        'wc-waiting-transfer'       => __( 'รอโอนเงิน', 'jaonaichan' ),
        'wc-pending-payment-1'      => __( 'รอชำระบิลที่ 1', 'jaonaichan' ),
        'wc-pending-payment-2'      => __( 'รอชำระบิลที่ 2', 'jaonaichan' ),
        'wc-wait-verify-1' => __( 'รอตรวจสอบการชำระ (ครั้งที่ 1)', 'jaonaichan' ),
        'wc-wait-verify-2' => __( 'รอตรวจสอบการชำระ (ครั้งที่ 2)', 'jaonaichan' ),
        'wc-paid-1'                 => __( 'ชำระแล้ว (ครั้งที่ 1)', 'jaonaichan' ),
        'wc-paid-2'                 => __( 'ชำระแล้ว (ครั้งที่ 2)', 'jaonaichan' ),
        'wc-pending-refund'         => __( 'รอร้านคืนเงิน', 'jaonaichan' ),   // set by Refunds_API::follow(); before "packed": nothing of it was sent
        'wc-packed'                 => __( 'แพ็คแล้ว', 'jaonaichan' ),
        'wc-wait-tracking'          => __( 'รอการติดตาม', 'jaonaichan' ),
        'wc-tracked'                => __( 'ติดตามแล้ว', 'jaonaichan' ),
        'wc-wait-shipping'          => __( 'รอการจัดส่ง', 'jaonaichan' ),
        'wc-shipped'                => __( 'จัดส่งแล้ว', 'jaonaichan' ),
        'wc-merged'                 => __( 'Merged', 'jaonaichan' ),   // its items and paid bills are on another order (merge_write_api.php)
    );
}

// สถานะ >= "packed" (แพ็คแล้ว, รอติดตาม, ติดตามแล้ว, รอจัดส่ง, จัดส่งแล้ว, merged, completed)
// ลูกค้าแก้ไขข้อมูลการจัดส่งเองไม่ได้อีก — พัสดุแพ็คแล้วเปลี่ยนที่อยู่จะกระทบงานแพ็ค/จัดส่งจริง
function jn_is_past_packed( WC_Order $order ): bool {
    $pipeline = array_map(
        fn( $slug ) => str_replace( 'wc-', '', $slug ),
        array_keys( jaonaichan_get_custom_order_statuses() )
    );
    $pipeline[] = 'completed';

    $packed_index  = array_search( 'packed', $pipeline, true );
    $current_index = array_search( $order->get_status(), $pipeline, true );

    return $current_index !== false && $current_index >= $packed_index;
}

function jaonaichan_get_custom_order_status_args( $label ) {
    $count_template = $label . ' <span class="count">(%s)</span>';
    return array(
        'label'                     => $label,
        'public'                    => true,
        'exclude_from_search'       => false,
        'show_in_admin_all_list'    => true,
        'show_in_admin_status_list' => true,
        'label_count'               => _n_noop( $count_template, $count_template ),
    );
}

// ✅ เปลี่ยน priority เป็น 5 → รันหลัง textdomain โหลด (priority 1)
function register_custom_order_status() {
    foreach ( jaonaichan_get_custom_order_statuses() as $slug => $label ) {
        register_post_status( $slug, jaonaichan_get_custom_order_status_args( $label ) );
    }
}
add_action( 'init', 'register_custom_order_status', 5 );

function add_custom_status_to_dropdown( $order_statuses ) {
    return array_merge( $order_statuses, jaonaichan_get_custom_order_statuses() );
}

// HPOS: WooCommerce registers shop_order post statuses through this filter
// when High-Performance Order Storage is enabled, bypassing register_post_status().
function jaonaichan_register_hpos_order_statuses( $statuses ) {
    foreach ( jaonaichan_get_custom_order_statuses() as $slug => $label ) {
        $statuses[ $slug ] = jaonaichan_get_custom_order_status_args( $label );
    }
    return $statuses;
}

add_filter( 'wc_order_statuses', 'add_custom_status_to_dropdown' );
add_filter( 'woocommerce_register_shop_order_post_statuses', 'jaonaichan_register_hpos_order_statuses' );


// ใส่สีพื้นหลังให้ badge ของสถานะที่กำหนดเองในหน้า admin
add_action( 'admin_head', 'jaonaichan_custom_status_badge_colors' );
function jaonaichan_custom_status_badge_colors() {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( $screen && ! in_array( $screen->id, array( 'edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders', 'woocommerce_page_wc-orders--shop_order' ), true ) ) {
        return;
    }
    ?>
    <style>
        /* รอโอนเงิน */
        .order-status.status-waiting-transfer,
        mark.status-waiting-transfer { background: #f8dda7; color: #94660c; }

        /* รอชำระบิลที่ 1 / 2 */
        .order-status.status-pending-payment-1,
        mark.status-pending-payment-1 { background: #fdf1d8; color: #94660c; }
        .order-status.status-pending-payment-2,
        mark.status-pending-payment-2 { background: #f8dda7; color: #94660c; }

        /* รอตรวจสอบการชำระ ครั้งที่ 1 / 2 */
        .order-status.status-wait-verify-1,
        mark.status-wait-verify-1 { background: #fdf1d8; color: #94660c; }
        .order-status.status-wait-verify-2,
        mark.status-wait-verify-2 { background: #f8dda7; color: #94660c; }

        /* ชำระแล้ว ครั้งที่ 1 / 2 */
        .order-status.status-paid-1,
        mark.status-paid-1 { background: #d4e7ff; color: #1c4a86; }
        .order-status.status-paid-2,
        mark.status-paid-2 { background: #a9cdff; color: #1c4a86; }

        /* รอร้านคืนเงิน */
        .order-status.status-pending-refund,
        mark.status-pending-refund { background: #fee2e2; color: #991b1b; }

        /* แพ็คแล้ว */
        .order-status.status-packed,
        mark.status-packed { background: #d1fae5; color: #065f46; }

        /* รอการติดตาม / ติดตามแล้ว / รอการจัดส่ง */
        .order-status.status-wait-tracking,
        mark.status-wait-tracking { background: #fef9c3; color: #854d0e; }
        .order-status.status-tracked,
        mark.status-tracked { background: #bfdbfe; color: #1e40af; }
        .order-status.status-wait-shipping,
        mark.status-wait-shipping { background: #ddd6fe; color: #5b21b6; }

        /* จัดส่งแล้ว */
        .order-status.status-shipped,
        mark.status-shipped { background: #6ee7b7; color: #064e3b; }

        .order-status.status-merged,
        mark.status-merged { background: #f3f4f6; color: #374151; }

        /* { background: #c8e6c9; color: #2e7d32; } */
        /* { background: #81c784; color: #1b5e20; } */
    </style>
    <?php
}