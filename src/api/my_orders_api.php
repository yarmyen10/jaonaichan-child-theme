<?php
/**
 * My Orders REST API — customer-scoped endpoints
 *
 * GET /wp-json/bigboss-auth/v1/my-summary
 * GET /wp-json/bigboss-auth/v1/my-orders?page=1&per_page=10&status=any
 */
class My_Orders_API {

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        register_rest_route( 'bigboss-auth/v1', '/my-summary', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_summary' ],
            'permission_callback' => [ self::class, 'check_permission' ],
        ]);

        register_rest_route( 'bigboss-auth/v1', '/my-orders', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_orders' ],
            'permission_callback' => [ self::class, 'check_permission' ],
            'args'                => [
                'page'     => [ 'required' => false, 'type' => 'integer', 'default' => 1, 'minimum' => 1 ],
                'per_page' => [ 'required' => false, 'type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 50 ],
                // comma-separated list of WC order statuses for tab/bucket filtering, or 'any'
                'status'   => [ 'required' => false, 'type' => 'string', 'default' => 'any', 'sanitize_callback' => 'sanitize_text_field' ],
                // tab key from status_buckets(); wins over status — a tab is not a plain status list (pending-payment-2 splits by bill 2)
                'bucket'   => [ 'required' => false, 'type' => 'string', 'default' => 'any', 'enum' => [ 'any', 'to_pay', 'to_verify', 'to_ship', 'completed', 'cancelled' ] ],
            ],
        ]);

        // PATCH /wp-json/bigboss-auth/v1/my-orders/{id}/cancel — customer-initiated cancel
        register_rest_route( 'bigboss-auth/v1', '/my-orders/(?P<id>\d+)/cancel', [
            'methods'             => 'PATCH',
            'callback'            => [ self::class, 'cancel_order' ],
            'permission_callback' => [ self::class, 'check_own_order' ],
        ]);
    }

    public static function check_permission(): bool {
        return self::verified_customer_id() > 0;
    }

    public static function check_own_order( WP_REST_Request $request ): bool {
        $user_id = self::verified_customer_id();
        if ( $user_id <= 0 ) return false;
        $order = wc_get_order( (int) $request['id'] );
        return $order && (int) $order->get_customer_id() === $user_id;
    }

    // Customer-facing status buckets — collapses the internal pipeline (waiting-transfer,
    // pending-payment-1/2, wait-verify-1/2, paid-1/2, packed, ...) into tabs a customer
    // can actually understand, mirroring Shopee's "รอชำระ/รอจัดส่ง/สำเร็จ" grouping.
    // Tabs follow the display names: ที่ต้องชำระ = รอการชำระ…, ที่ต้องจัดส่ง (to_verify) = รอจัดส่ง + ชำระบิลจีนแล้ว, ที่ต้องได้รับ (to_ship) = จัดส่งแล้ว.
    // pending-payment-2 listed here = bill 2 published; a draft/not-started one goes to to_verify with paid-1 (bucket_of()).
    private static function status_buckets(): array {
        return [
            'to_pay'    => [ 'pending', 'waiting-transfer', 'pending-payment-1', 'wait-verify-1', 'pending-payment-2', 'wait-verify-2' ],
            'to_verify' => [ 'processing', 'paid-1', 'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping', 'pending-refund' ],
            'to_ship'  => [ 'shipped' ],
            'completed' => [ 'completed' ],
            'cancelled' => [ 'cancelled', 'refunded', 'failed' ],
        ];
    }

    // Bill 2 is visible to the customer only once published: not '' (not started) and not 'draft'.
    private static function bill2_published( WC_Order $order ): bool {
        return ! in_array( (string) $order->get_meta( '_bill2_status', true ), [ '', 'draft' ], true );
    }

    private static function bucket_of( WC_Order $order ): ?string {
        $status = $order->get_status();
        if ( Extra_Bill_API::open( $order ) ) return 'to_pay';   // even when the first parcel has arrived
        // the customer must not learn a Thai bill exists yet: looks like paid-1 until bill 2 is published
        if ( $status === 'pending-payment-2' && ! self::bill2_published( $order ) ) return 'to_verify';
        foreach ( self::status_buckets() as $key => $statuses ) {
            if ( in_array( $status, $statuses, true ) ) return $key;
        }
        return null;
    }

    // Card "Status Order > จัดการ Status": only the NAME the customer sees changes; the WC status stays as it is.
    // One color per display group; statuses the card does not rename keep their old label and color.
    public static function status_display( WC_Order $order ): array {   // public: the admin order drawer shows it as "ลูกค้าเห็น"
        $tones = [   // [ badge background, badge text, dot ] — the palette these templates already used
            'pay'       => [ '#fef3c7', '#92400e', '#f59e0b' ],
            'paid_cn'   => [ '#dbeafe', '#1e40af', '#3b82f6' ],
            'to_ship'   => [ '#ddd6fe', '#5b21b6', '#8b5cf6' ],
            'shipped'   => [ '#6ee7b7', '#064e3b', '#10b981' ],
            'completed' => [ '#dcfce7', '#166534', '#22c55e' ],
            'cancelled' => [ '#fee2e2', '#991b1b', '#ef4444' ],
            'pending'   => [ '#fef9c3', '#854d0e', '#f59e0b' ],
            'grey'      => [ '#f3f4f6', '#374151', '#9ca3af' ],
        ];
        $status = $order->get_status();
        $rts    = $order->get_meta( '_is_rts_order', true ) === '1';
        $extra  = Extra_Bill_API::open( $order );
        [ $label, $tone ] = match ( true ) {
            $extra !== null                 => [ 'รอการชำระบิลไทย', 'pay' ],
            in_array( $status, [ 'pending-payment-1', 'wait-verify-1' ], true ) => [ $rts ? 'รอการชำระเงิน' : 'รอการชำระบิลจีน', 'pay' ],
            $status === 'paid-1'            => $rts ? [ 'รอจัดส่ง', 'to_ship' ] : [ 'ชำระบิลจีนแล้ว', 'paid_cn' ],
            $status === 'pending-payment-2' => self::bill2_published( $order ) ? [ 'รอการชำระบิลไทย', 'pay' ] : [ 'ชำระบิลจีนแล้ว', 'paid_cn' ],
            $status === 'wait-verify-2'     => [ 'รอการชำระบิลไทย', 'pay' ],
            in_array( $status, [ 'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping' ], true ) => [ 'รอจัดส่ง', 'to_ship' ],
            $status === 'pending-refund'    => [ 'รอร้านคืนเงิน', 'cancelled' ],
            $status === 'shipped'           => [ 'จัดส่งแล้ว', 'shipped' ],
            $status === 'completed'         => [ 'สำเร็จ', 'completed' ],
            $status === 'cancelled'         => [ 'ยกเลิก', 'cancelled' ],
            // not renamed by the card — same label/color as before
            $status === 'pending'           => [ 'รอดำเนินการ', 'pending' ],
            $status === 'processing'        => [ 'กำลังดำเนินการ', 'paid_cn' ],
            $status === 'on-hold'           => [ 'ระงับไว้', 'grey' ],
            $status === 'refunded'          => [ 'คืนเงิน', 'grey' ],
            $status === 'failed'            => [ 'ล้มเหลว', 'cancelled' ],
            $status === 'waiting-transfer'  => [ 'รอโอนเงิน', 'pay' ],
            $status === 'merged'            => [ 'รวมกับออเดอร์อื่นแล้ว', 'grey' ],
            default                         => [ $status, 'grey' ],
        };
        return [
            'label' => $label,
            'note'  => in_array( $status, [ 'wait-verify-1', 'wait-verify-2' ], true ) || ( $extra['state'] ?? '' ) === 'verify' ? 'กำลังตรวจสอบสลิป' : $extra['name'] ?? null,
            'bg'    => $tones[ $tone ][0],
            'fg'    => $tones[ $tone ][1],
            'dot'   => $tones[ $tone ][2],
        ];
    }

    // What the customer may cancel on their own: nothing paid yet. NOT the whole "to_pay" tab — it also holds
    // pending-payment-2, i.e. bill 1 is already paid, and a paid order is never self-cancellable (card: "ชำระเงินแล้ว
    // ไม่ว่าจะบิลใดๆ ไม่อนุญาตให้กดยกเลิก"). wait-verify-1/2 (slip sent, waiting for staff) need staff review too.
    // Single source of truth: the list response carries can_cancel, the dashboard does not keep its own copy.
    private static function cancellable_statuses(): array {
        return [ 'pending', 'waiting-transfer', 'pending-payment-1' ];
    }

    /**
     * Re-derive identity from the visitor's own native WordPress login cookie only —
     * bypasses get_current_user_id()/is_user_logged_in(), which resolve through the
     * determine_current_user filter chain and can be overridden by any
     * Authorization-header-based auth mechanism (e.g. a stale admin JWT cookie on a
     * shared browser winning over the customer's own session). These customer-only
     * endpoints must never trust anything but the cookie WordPress itself issued to
     * whoever is actually sitting at this browser right now.
     */
    private static function verified_customer_id(): int {
        return (int) wp_validate_auth_cookie( '', 'logged_in' );
    }

    // =========================================================================
    // GET /my-summary
    // =========================================================================

    public static function get_summary(): WP_REST_Response {
        $user_id = self::verified_customer_id();

        $order_count = count( wc_get_orders([
            'customer' => $user_id,
            'status'   => 'any',
            'type'     => 'shop_order',
            'limit'    => -1,
            'return'   => 'ids',
        ]));

        // Count from bill-1 paid onwards; bill-1-only statuses use bill1_amount, rest use order total.
        $bill1_only_statuses = [ 'paid-1', 'pending-payment-2', 'wait-verify-2' ];
        $paid_statuses = array_merge( $bill1_only_statuses, [
            'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping', 'shipped',
            'processing', 'completed', 'pending-refund',
        ]);
        $paid_orders = wc_get_orders([
            'customer' => $user_id,
            'status'   => array_merge( $paid_statuses, [ 'pending-payment-1', 'wait-verify-1' ] ),   // these two only for a merge: earlier bills are paid, the merged one is open
            'type'     => 'shop_order',
            'limit'    => -1,
        ]);
        $total_spent = 0.0;
        foreach ( $paid_orders as $o ) {
            if ( Merge_Write_API::record( $o ) ) {
                $total_spent += Orders_List_API::money( $o )['paid'];   // several paid bills, maybe one more still open
            } elseif ( ! in_array( $o->get_status(), $paid_statuses, true ) ) {
                continue;
            } elseif ( in_array( $o->get_status(), $bill1_only_statuses, true ) ) {
                $b1 = (float) ( $o->get_meta( '_bill1_amount' ) ?: 0 );
                $total_spent += $b1 > 0 ? $b1 : (float) $o->get_total();
            } else {
                $total_spent += (float) $o->get_total();
            }
        }

        $recent = wc_get_orders([
            'customer' => $user_id,
            'status'   => 'any',
            'type'     => 'shop_order',
            'limit'    => 5,
            'orderby'  => 'date',
            'order'    => 'DESC',
        ]);

        $last_order_date = ! empty( $recent )
            ? $recent[0]->get_date_created()?->date( 'Y-m-d H:i:s' )
            : null;

        $response = new WP_REST_Response([
            'order_count'     => $order_count,
            'total_spent'     => round( $total_spent, 2 ),
            'last_order_date' => $last_order_date,
            'recent_orders'   => array_values( array_map(
                [ self::class, 'format_order_brief' ],
                $recent
            )),
        ], 200);

        $response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
        $response->header( 'Pragma', 'no-cache' );

        return $response;
    }

    // =========================================================================
    // GET /my-orders
    // =========================================================================

    public static function get_orders( WP_REST_Request $request ): WP_REST_Response {
        $user_id  = self::verified_customer_id();
        $page     = (int) $request->get_param( 'page' );
        $per_page = (int) $request->get_param( 'per_page' );
        $status   = $request->get_param( 'status' );
        $status   = $status === 'any' ? null : array_map( 'trim', explode( ',', $status ) );
        $bucket   = $request->get_param( 'bucket' );

        // All of the customer's orders once: the tab badges count them all, and a tab can't be a WC status query
        // (pending-payment-2 belongs to to_pay or to_verify depending on bill 2), so filter + paginate here.
        // shortcut: loads every order of ONE customer, fine at today's order counts; move to a meta query if one customer reaches thousands.
        $all_orders = wc_get_orders([
            'customer' => $user_id,
            'status'   => 'any',
            'type'     => 'shop_order',
            'limit'    => -1,
            'orderby'  => 'date',
            'order'    => 'DESC',
        ]);
        // Hard filter — กัน order ของคนอื่นไม่ว่า WC query จะ behave ยังไง
        $all_orders = array_values( array_filter( $all_orders, fn( $o ) => (int) $o->get_customer_id() === $user_id ) );

        $bucket_counts = array_fill_keys( array_keys( self::status_buckets() ), 0 );
        foreach ( $all_orders as $o ) {
            $key = self::bucket_of( $o );
            if ( $key ) $bucket_counts[ $key ]++;
        }

        $matching = array_values( array_filter( $all_orders, fn( $o ) => $bucket !== 'any'
            ? self::bucket_of( $o ) === $bucket
            : ( $status === null || in_array( $o->get_status(), $status, true ) ) ) );
        $total    = count( $matching );
        $orders   = array_slice( $matching, ( $page - 1 ) * $per_page, $per_page );

        $response = new WP_REST_Response([
            'data'          => array_values( array_map(
                [ self::class, 'format_order_brief' ],
                $orders
            )),
            'bucket_counts' => $bucket_counts,
            'pagination'    => [
                'page'        => $page,
                'per_page'    => $per_page,
                'total'       => $total,
                'total_pages' => (int) ceil( $total / $per_page ),
            ],
        ], 200);

        // ห้าม caching plugin เก็บ response นี้ — ข้อมูล user-specific
        $response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
        $response->header( 'Pragma', 'no-cache' );

        return $response;
    }

    // =========================================================================
    // PATCH /my-orders/{id}/cancel
    // =========================================================================

    public static function cancel_order( WP_REST_Request $request ): WP_REST_Response {
        $order = wc_get_order( (int) $request['id'] );

        if ( ! in_array( $order->get_status(), self::cancellable_statuses(), true ) ) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'ไม่สามารถยกเลิกคำสั่งซื้อนี้ได้แล้ว',
            ], 400);
        }

        $order->update_status( 'cancelled', 'ลูกค้ายกเลิกคำสั่งซื้อ' );

        return new WP_REST_Response( [ 'success' => true ], 200 );
    }

    // =========================================================================
    // Format helper — customer-facing (no other customers' data)
    // =========================================================================

    private static function format_order_brief( WC_Order $order ): array {
        $items = Merge_Write_API::items_of( $order );
        $names = array_values( array_map( fn( $i ) => $i->get_name(), $items ) );
        $more  = max( 0, count( $names ) - 3 );

        $status = $order->get_status();
        // main order of a merge whose merged bill is settled: no single bill stands for it, 0 makes the pages show the order total
        $merge  = Merge_Write_API::record( $order );
        $whole  = $merge && $order->get_meta( "_bill{$merge['slot']}_status", true ) === 'paid';
        $extra  = in_array( $status, [ 'pending-payment-2', 'wait-verify-2' ], true ) ? null : Extra_Bill_API::open( $order );   // Bill 2 comes first while it is open itself

        return [
            'id'             => $order->get_id(),
            'number'         => $order->get_order_number(),
            'status'         => $status,
            'status_display' => self::status_display( $order ),   // what the customer sees: label, note, colors
            'can_cancel'     => in_array( $status, self::cancellable_statuses(), true ) && ! $merge,
            'total'          => (float) $order->get_total(),
            'currency'       => $order->get_currency(),
            'date'           => $order->get_date_created()?->date( 'Y-m-d H:i:s' ),
            'item_count'     => count( $items ),
            'product_names'  => array_slice( $names, 0, 3 ),
            'more_items'     => $more,
            'payment_method' => $order->get_payment_method_title(),
            'view_url'       => $order->get_view_order_url(),
            'is_rts'         => $order->get_meta( '_is_rts_order', true ) === '1',
            'bill1'          => [
                'amount' => $whole ? 0.0 : (float) ( $order->get_meta( '_bill1_amount' ) ?: 0 ),
            ],
            'extra_due'      => $extra['amount'] ?? null,   // the extra Thai bill is what there is to pay now
            // Bill 2 not published → 0 and no status, so the list can't leak an unpublished price or that a Thai bill is coming
            'bill2'          => [
                'amount' => ! $whole && self::bill2_published( $order ) ? (float) ( $order->get_meta( '_bill2_amount' ) ?: 0 ) : 0.0,
                'no_payment' => $order->get_meta( '_bill2_status', true ) === Bill2_API::NO_PAYMENT,   // 0 or less is this bill's amount, not "no amount"
            ],
        ];
    }
}

My_Orders_API::init();
