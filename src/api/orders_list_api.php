<?php
/**
 * Order Management list (card #66, phase 1) — filtering, sorting and paging happen here, not in the browser.
 *
 *   GET /wp-json/jaonaichan/v1/orders/list
 *     ?tab=all|unpaid|paid            (default all)
 *     &q=…                            Order no. (8889 / ORD-008889, case + dash insensitive), Member no. (JNC0034), name, phone (with or without dashes)
 *     &date_type=created|paid|cancelled   &from=YYYY-MM-DD  &to=YYYY-MM-DD      both ends inclusive, site time zone;
 *                                     paid = ANY bill was paid in the range · cancelled = cancelled orders only
 *     &sort=id|type|date|customer|status|total|progress   &dir=asc|desc          (default id desc)
 *     &page=1  &per_page=10|25|50     (clamped to 1..50)
 *     &unit_prices_id=…  &lot_id=…  &status=a,b  &rts=1       the old page's batch / lot / status / RTS filters
 *   → { data: [ format_order() row + list{…} ], pagination: { page, per_page, total, total_pages }, counts: { all, unpaid, paid } }
 *     counts = the three tabs after every filter except the tab; pagination.total = rows of the requested tab.
 *
 *   GET /wp-json/jaonaichan/v1/orders/export       same filters and sort, every page → { filename, count, csv }  (csv starts with a UTF-8 BOM)
 *
 *   POST /wp-json/jaonaichan/v1/orders/{id}/cancel | /restore   (phase 3, business-rules §5) → the GET /orders/{id} shape + warnings[]; 409 + message when not allowed
 *   GET /wp-json/jaonaichan/v1/orders/refunds      same filters → Refunds_API::get_list(); a row's list.refund and the detail's refunds[] come from there too
 *   Edit Bill (phase 4, business-rules §5A) lives in order_edit_api.php; rows and the detail carry its can_edit / edit_block_reason / edited
 *
 * GET /orders (orders_api.php) is untouched: BarcodePack, Bill2UnitPrices, the notification bell … still call it.
 * GET /orders/{id} (orders_api.php) adds detail() as `detail{}` — the drawer's bills, summary box, "ลูกค้าเห็น" line and history.
 */
class Orders_List_API {

    // Display only — no order number is stored (owner decision). The bigboss twin is src/utils/orderNo.ts.
    const ORDER_NO_PREFIX = 'ORD-';
    const ORDER_NO_DIGITS = 6;

    // The names admins see. Mirror of STATUS_DISPLAY_GROUPS / ORDER_STATUS_DETAILS in bigboss src/config/orderStatus.jaonaichan.ts
    // (the server needs them for the Status sort and the CSV; e2e/order-management-list.test.js fails when the two drift).
    const GROUP_NAMES = [
        'pending-payment'    => 'Pending Payment',
        'pending-cn-payment' => 'Pending CN Payment',
        'cn-paid'            => 'CN Paid',
        'pending-th-invoice' => 'Pending TH Invoice (Draft)',
        'pending-th-payment' => 'Pending TH Payment',
        'ready-to-ship'      => 'Ready to Ship',
        'pending-refund'     => 'Pending Refund',
        'shipped'            => 'Shipped',
        'completed'          => 'Completed',
        'cancelled'          => 'Cancelled',
        'merged'             => 'Merged',   // business-rules §2: in All only
        // statuses outside the card keep their old text
        'pending'            => 'Pending payment',
        'processing'         => 'Processing',
        'on-hold'            => 'On hold',
        'refunded'           => 'Refunded',
        'failed'             => 'Failed',
        'checkout-draft'     => 'Draft',
        'waiting-transfer'   => 'Waiting Transfer',
    ];

    // business-rules §2: Unpaid = the customer has to pay (or have a slip checked) now; Paid = nothing to pay now. Anything else (Cancelled…) is only in All.
    const TAB_UNPAID = [ 'pending-payment', 'pending-cn-payment', 'pending-th-payment', 'waiting-transfer' ];   // waiting-transfer: the old Unpaid tab had it
    const TAB_PAID   = [ 'cn-paid', 'pending-th-invoice', 'ready-to-ship', 'pending-refund', 'shipped', 'completed' ];

    // business-rules §1 (owner accepted the proposed values)
    const PROGRESS = [
        'waiting-transfer' => 5,
        'pending-payment-1' => 15, 'wait-verify-1' => 25, 'paid-1' => 40,
        'pending-payment-2' => 50, 'wait-verify-2' => 55, 'paid-2' => 60, 'pending-refund' => 80,
        'packed' => 70, 'wait-tracking' => 75, 'tracked' => 91, 'wait-shipping' => 93,
        'shipped' => 97, 'completed' => 100, 'cancelled' => 0, 'merged' => 0,
    ];

    const READY_TO_SHIP = [ 'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping' ];
    // statuses that imply bill 1 / bill 2 is paid even when the bill meta was never written (orders moved by hand)
    const BILL1_PAID_BY_STATUS = [ 'paid-1', 'pending-payment-2', 'wait-verify-2', 'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping', 'pending-refund', 'shipped', 'completed' ];
    const BILL2_PAID_BY_STATUS = [ 'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping', 'pending-refund', 'shipped', 'completed' ];

    // a pre-order round = a product category whose name says พรีออเดอร์ / pre-order (the rule of jn_shop_group_term_ids('preorder'), same as Product_Settings_API::ROUND_RE)
    const ROUND_RE = '/พรีออเดอร์|pre-?order/iu';

    const SORTS = [ 'id', 'type', 'date', 'customer', 'status', 'total', 'progress' ];

    // business-rules §5: a bill can be cancelled until packing starts
    const CANCELLABLE = [ 'pending-payment-1', 'pending-payment-2', 'wait-verify-1', 'wait-verify-2', 'paid-1', 'paid-2', 'pending-refund' ];
    // what cancel saves for restore; cleared whenever the order leaves Cancelled (restore, WP admin, the old status PATCH)
    const CANCEL_META = [ '_status_before_cancel', '_cancelled_at', '_cancel_restocked' ];

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
        add_action( 'woocommerce_order_status_changed', static function ( $id, $from, $to, $order ) {
            if ( $from !== 'cancelled' ) return;
            foreach ( self::CANCEL_META as $k ) $order->delete_meta_data( $k );
            $order->save();
        }, 10, 4 );
    }

    public static function register_routes(): void {
        $args = [
            'tab'            => [ 'type' => 'string', 'default' => 'all', 'enum' => [ 'all', 'unpaid', 'paid' ] ],
            'q'              => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
            'date_type'      => [ 'type' => 'string', 'default' => 'created', 'enum' => [ 'created', 'paid', 'cancelled' ] ],
            'from'           => [ 'type' => 'string', 'validate_callback' => [ self::class, 'valid_ymd' ] ],
            'to'             => [ 'type' => 'string', 'validate_callback' => [ self::class, 'valid_ymd' ] ],
            'sort'           => [ 'type' => 'string', 'default' => 'id', 'enum' => self::SORTS ],
            'dir'            => [ 'type' => 'string', 'default' => 'desc', 'enum' => [ 'asc', 'desc' ] ],
            'page'           => [ 'type' => 'integer', 'default' => 1 ],
            'per_page'       => [ 'type' => 'integer', 'default' => 10 ],
            'unit_prices_id' => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
            'lot_id'         => [ 'type' => 'integer' ],
            'status'         => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
            'rts'            => [ 'type' => 'boolean', 'default' => false ],
        ];
        foreach ( [ 'list' => [ self::class, 'get_list' ], 'export' => [ self::class, 'get_export' ], 'refunds' => [ 'Refunds_API', 'get_list' ] ] as $path => $cb ) {
            register_rest_route( 'jaonaichan/v1', "/orders/$path", [
                'methods'             => 'GET',
                'callback'            => $cb,
                'permission_callback' => 'Auth_API::is_admin',
                'args'                => $args,
            ] );
        }
        foreach ( [ 'cancel' => 'cancel_order', 'restore' => 'restore_order' ] as $path => $cb ) {
            register_rest_route( 'jaonaichan/v1', '/orders/(?P<id>\d+)/' . $path, [
                'methods'             => 'POST',
                'callback'            => [ self::class, $cb ],
                'permission_callback' => 'Auth_API::is_admin',
            ] );
        }
    }

    public static function valid_ymd( $v ): bool {
        return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
    }

    public static function order_no( int $id ): string {
        return self::ORDER_NO_PREFIX . str_pad( (string) $id, self::ORDER_NO_DIGITS, '0', STR_PAD_LEFT );
    }

    // =========================================================================
    // Display group / tab / progress — the PHP twin of groupOf() in orderStatus.jaonaichan.ts
    // =========================================================================

    public static function group_of( string $status, bool $rts, string $b2_status, string $b2_prices_id ): string {
        if ( $status === 'pending-payment-1' || $status === 'wait-verify-1' ) return $rts ? 'pending-payment' : 'pending-cn-payment';
        if ( $status === 'paid-1' ) return $rts ? 'ready-to-ship' : 'cn-paid';
        if ( $status === 'wait-verify-2' ) return 'pending-th-payment';
        if ( $status === 'pending-payment-2' ) {
            // bill 2 not started ('' / no batch) or still a draft = the customer owes nothing yet
            return ( $b2_prices_id === '' || in_array( $b2_status, [ '', 'draft' ], true ) ) ? 'pending-th-invoice' : 'pending-th-payment';
        }
        if ( in_array( $status, self::READY_TO_SHIP, true ) ) return 'ready-to-ship';
        return $status;
    }

    public static function tab_of( string $group ): ?string {
        if ( in_array( $group, self::TAB_UNPAID, true ) ) return 'unpaid';
        if ( in_array( $group, self::TAB_PAID, true ) ) return 'paid';
        return null;
    }

    private static function group_name( string $group ): string {
        return self::GROUP_NAMES[ $group ] ?? $group;
    }

    /** 'paid' | 'verify' | 'pending' | 'draft' | 'none' | 'cancelled' | 'no-payment' (a Thai bill of 0 or less: published, nothing was or will be received) for bill $n. PO_API counts ordered pieces with it. */
    public static function bill_state( WC_Order $o, int $n, string $status, bool $rts ): string {
        $raw = (string) $o->get_meta( "_bill{$n}_status", true );
        if ( $n === 2 && $rts ) return 'none';
        if ( $raw === 'paid' ) return 'paid';
        if ( $n === 2 && $raw === Bill2_API::NO_PAYMENT ) return $raw;   // before the status: in the pack queue it is not paid money
        if ( in_array( $status, $n === 1 ? self::BILL1_PAID_BY_STATUS : self::BILL2_PAID_BY_STATUS, true ) ) return 'paid';
        if ( $raw === 'submitted' ) return 'verify';
        if ( $raw === 'cancelled' ) return 'cancelled';
        if ( $n === 2 ) {
            if ( $raw === 'draft' ) return 'draft';
            if ( $raw === '' || (string) $o->get_meta( '_bill2_unit_prices_id', true ) === '' ) return 'none';
        }
        return 'pending';
    }

    // =========================================================================
    // Money — ONE place for the list row, the CSV and the detail drawer (GET /orders/{id})
    // =========================================================================

    /**
     * Bill by bill + the sums. Total = the bills in effect: a pre-order bill 2 that was never issued, or is still a draft
     * (the customer cannot see it yet), is not in it. due = waiting for the customer to pay, verify = slip sent, waiting for staff;
     * outstanding (the list's "ค้าง") = due + verify. box = the one coloured line of the detail drawer (business-rules §4):
     * cancelled · due ฿ · verify ฿ · draft ฿ (bill 2 still a draft) · wait-bill2 (bill 2 not issued yet) · refund ฿ (the Thai bill is below 0: the shop owes it) · paid ฿0.
     * A "no-payment" bill is settled but in no sum: what the shop owes is not income below zero. What it has transferred (Refunds_API) it does not owe any more.
     * Merge Bills: the main order's bills[] stay Bill 1 / Bill 2 (one of them is the merged bill); the paid bills kept beside them are in the sums and in
     * history[]. A merged order has no bill in effect any more: total, paid and due are 0 (its money is on the main order), bills[] is only its history.
     * extras[] = the extra Thai bills (Extra_Bill_API), in every sum; bills[] stays Bill 1 / Bill 2.
     */
    public static function money( WC_Order $o ): array {
        $status = $o->get_status();
        $rts    = $o->get_meta( '_is_rts_order', true ) === '1';
        $live   = ! in_array( $status, [ 'cancelled', 'merged' ], true );
        $merge  = Merge_Write_API::record( $o );
        $bills  = [];
        foreach ( $rts ? [ 1 ] : [ 1, 2 ] as $n ) {
            $state   = self::bill_state( $o, $n, $status, $rts );
            $amount  = (float) $o->get_meta( "_bill{$n}_amount", true ) ?: ( $n === 1 && ! $merge ? (float) $o->get_total() : 0.0 );   // a merged bill of 0 is 0
            $bills[] = [ 'n' => $n, 'state' => $state, 'amount' => round( $amount, 2 ), 'paid_at' => $state === 'paid' ? self::ymd( $o->get_meta( "_bill{$n}_paid_at", true ) ) : null ];
        }
        $extras = Extra_Bill_API::brief( $o );
        $total = $paid = $due = $verify = $owed = 0.0;
        $paid_n = 0;
        foreach ( [ ...$bills, ...$extras ] as $b ) {
            if ( in_array( $b['state'], [ 'none', 'draft' ], true ) ) continue;   // not in effect yet
            if ( $b['state'] === Bill2_API::NO_PAYMENT ) { $paid_n++; $owed += max( 0, -$b['amount'] - Refunds_API::sent( $o, "bill{$b['n']}" ) ); continue; }
            $total += $b['amount'];
            if ( $b['state'] === 'paid' ) { $paid += $b['amount']; $paid_n++; }
            elseif ( $live && $b['state'] === 'pending' ) $due += $b['amount'];
            elseif ( $live && $b['state'] === 'verify' ) $verify += $b['amount'];
        }
        if ( $status === 'merged' ) $total = $paid = 0.0;
        $history = $merge['history'] ?? [];
        foreach ( $history as $h ) { $total += $h['amount']; $paid += $h['amount']; $paid_n++; }
        $b2 = $bills[1] ?? null;
        $box = match ( true ) {   // the prototype's order of precedence
            $status === 'cancelled'                   => [ 'cancelled', null ],
            $status === 'merged'                      => [ 'paid', 0.0 ],
            $due > 0                                  => [ 'due', $due ],
            $verify > 0                               => [ 'verify', $verify ],
            $b2 !== null && $b2['state'] === 'draft'  => [ 'draft', $b2['amount'] ],
            $b2 !== null && $b2['state'] === 'none'   => [ 'wait-bill2', null ],
            $owed > 0                                 => [ 'refund', $owed ],
            default                                   => [ 'paid', 0.0 ],
        };
        return [
            'bills'       => $bills,
            'extras'      => $extras,
            'history'     => $history,
            'total'       => round( $total, 2 ),
            'paid'        => round( $paid, 2 ),
            'due'         => round( $due, 2 ),
            'verify'      => round( $verify, 2 ),
            'outstanding' => round( $due + $verify, 2 ),
            'bills_paid'  => $paid_n,
            'bills_total' => count( $bills ) + count( $extras ) + count( $history ),
            'box'         => [ 'kind' => $box[0], 'amount' => $box[1] === null ? null : round( $box[1], 2 ) ],
        ];
    }

    public static function cancelled_at( WC_Order $o ): ?string {
        if ( $o->get_status() !== 'cancelled' ) return null;
        // shortcut: only the admin cancel (cancel_order) stores `_cancelled_at`; orders cancelled before it, by the customer or in WP admin fall back to
        // date_modified, which moves when anything later touches the order. Upgrade: write `_cancelled_at` on woocommerce_order_status_cancelled.
        return self::ymd( $o->get_meta( '_cancelled_at', true ) ) ?: self::ymd( $o->get_date_modified() );
    }

    // =========================================================================
    // Record = the few fields filtering / sorting / the page row need
    // =========================================================================

    private static function ymd( $dt ): ?string {
        $s = is_object( $dt ) ? $dt->date( 'Y-m-d H:i:s' ) : (string) $dt;
        return preg_match( '/^\d{4}-\d{2}-\d{2}/', $s ) ? substr( $s, 0, 19 ) : null;
    }

    private static function record( WC_Order $o, array $users ): array {
        $id     = $o->get_id();
        $status = $o->get_status();
        $rts    = $o->get_meta( '_is_rts_order', true ) === '1';
        $b2raw  = (string) $o->get_meta( '_bill2_status', true );
        $b2id   = (string) $o->get_meta( '_bill2_unit_prices_id', true );
        $group  = self::group_of( $status, $rts, $b2raw, $b2id );

        $m = self::money( $o );
        $paid_dates = array_values( array_filter( array_column( array_merge( $m['bills'], $m['extras'], $m['history'] ), 'paid_at' ) ) );
        rsort( $paid_dates );

        $uid  = $o->get_customer_id();
        $user = $uid ? ( $users[ $uid ] ?? null ) : null;

        return [
            'id'        => $id,
            'created'   => self::ymd( $o->get_date_created() ),
            'status'    => $status,
            'rts'       => $rts,
            'b2_status' => $b2raw,
            'group'     => $group,
            'tab'       => Extra_Bill_API::open( $o ) ? 'unpaid' : self::tab_of( $group ),   // sent long ago, and an extra Thai bill is still open
            'progress'  => self::PROGRESS[ $status ] ?? 0,
            'username'  => $user ? (string) $user->user_login : '',
            'name'      => Orders_API::get_billing_name( $o ),
            'phone'     => (string) $o->get_billing_phone(),
            'total'     => $m['total'],
            'paid'      => $m['paid'],
            'outstanding' => $m['outstanding'],
            'bills_paid'  => $m['bills_paid'],
            'bills_total' => $m['bills_total'],
            'paid_dates'  => $paid_dates,
            'paid_at'     => $paid_dates[0] ?? null,
            'cancelled_at' => self::cancelled_at( $o ),
            'round'     => null,   // filled lazily (sort=type, the page rows, the CSV): it walks the items
        ];
    }

    /** The pre-order round shown as "Pre-order #26": the trailing number of the product's round category ("สินค้าพรีออเดอร์รอบ 26"). */
    public static function round_of( WC_Order $o ): ?string {
        $items = Merge_Write_API::items_of( $o );
        $own   = array_diff_key( $items, Merge_Write_API::record( $o )['items'] ?? [] );   // RTS goods merged into a pre-order may sit in an older round
        foreach ( $own ?: $items as $item ) {
            if ( ! $item instanceof WC_Order_Item_Product || ! $item->get_product_id() ) continue;
            $names = wp_get_post_terms( $item->get_product_id(), 'product_cat', [ 'fields' => 'names' ] );
            if ( is_wp_error( $names ) ) continue;
            foreach ( $names as $n ) {
                if ( ! preg_match( self::ROUND_RE, $n ) ) continue;
                return preg_match( '/(\d+)\s*$/u', $n, $m ) ? $m[1] : $n;
            }
        }
        return null;
    }

    private static function type_label( array $r ): string {
        if ( $r['rts'] ) return 'RTS';
        return $r['round'] !== null ? 'Pre-order #' . $r['round'] : 'Pre-order';
    }

    // =========================================================================
    // Detail drawer (business-rules §4, §8) — added to GET /orders/{id} by Orders_API::get_order_detail()
    // =========================================================================

    public static function detail( WC_Order $o ): array {
        $rts    = $o->get_meta( '_is_rts_order', true ) === '1';
        $status = $o->get_status();
        $m      = self::money( $o );

        // what the customer's own order page shows (My_Orders_API is the one source of those names)
        $seen = My_Orders_API::status_display( $o );
        $customer_sees = $seen['label'] . ( $seen['note'] ? ' · ' . $seen['note'] : '' );
        if ( ! $rts && $m['bills'][1]['state'] === 'draft' ) $customer_sees .= ' (บิลไทยยังไม่แสดง กดดูไม่ได้)';

        // §8 timeline = the WooCommerce order notes (newest first, the prototype's order) + the order's creation as the oldest line
        $history = [];
        foreach ( wc_get_order_notes( [ 'order_id' => $o->get_id() ] ) as $n ) {
            $history[] = [
                'id'   => (int) $n->id,
                'date' => self::ymd( $n->date_created ),
                'by'   => $n->added_by === 'system' ? 'ระบบ' : (string) $n->added_by,
                'text' => trim( wp_strip_all_tags( (string) $n->content ) ),
                'customer_note' => (bool) $n->customer_note,
            ];
        }
        $user = $o->get_customer_id() ? get_userdata( $o->get_customer_id() ) : null;
        $history[] = [ 'id' => 0, 'date' => self::ymd( $o->get_date_created() ), 'by' => $user ? (string) $user->user_login : 'ระบบ', 'text' => 'สร้างออเดอร์', 'customer_note' => false ];

        return [
            'group'         => self::group_of( $status, $rts, (string) $o->get_meta( '_bill2_status', true ), (string) $o->get_meta( '_bill2_unit_prices_id', true ) ),
            'progress'      => self::PROGRESS[ $status ] ?? 0,
            'round'         => $rts ? null : self::round_of( $o ),
            'cancelled_at'  => self::cancelled_at( $o ),
            'customer_sees' => $customer_sees,
            'bills'         => array_map( static fn( $b ) => $b + [ 'note' => Order_Edit_API::bill_note( $o, $b['n'] ) ], $m['bills'] ),   // + "ส่วนลด ฿26 (10%)" / "ปรับยอด −฿5 · …"
            'bill_lines'    => Merge_Write_API::lines( $o, $m['bills'] ),   // every bill with its label, the ones a merge brought along too
            'extras'        => $m['extras'],
            'total_amount'  => $m['total'],
            'paid_amount'   => $m['paid'],
            'outstanding'   => $m['outstanding'],
            'box'           => $m['box'],
            'merge'         => Merge_Write_API::info( $o ),        // main order of a merge, else null
            'merged_into'   => Merge_Write_API::into_info( $o ),   // merged into another order, else null
            'refunds'       => Refunds_API::items( $o ),           // with the customer's account number: this answer is for admins only
            'history'       => $history,
            'can_cancel'    => self::can_cancel( $o ),
            'cancel_block_reason' => Merge_Write_API::record( $o ) ? Merge_Write_API::MAIN_FIRST : ( in_array( $status, self::CANCELLABLE, true ) ? Extra_Bill_API::tied( $o )[1] ?? null : null ),
            'can_restore'   => self::can_restore( $o ),
            'status_before_cancel' => self::status_before_cancel( $o ),
        ] + self::edit_flags( $o ) + [ 'edit' => Order_Edit_API::state( $o ) ];
    }

    /** Edit Bill (business-rules §5A, Order_Edit_API): can_edit / edit_block_reason for the ✎ buttons, edited for the "✎ แก้ไขแล้ว" badge */
    private static function edit_flags( WC_Order $o ): array {
        [ $mode, $why ] = Order_Edit_API::mode( $o );
        return [ 'can_edit' => $mode !== null, 'edit_block_reason' => $why, 'edited' => Order_Edit_API::edited( $o ) ];
    }

    private static function status_before_cancel( WC_Order $o ): ?string {
        return self::can_restore( $o ) ? (string) $o->get_meta( '_status_before_cancel', true ) : null;
    }

    // =========================================================================
    // Cancel / restore a bill (business-rules §5) — the server decides; the drawer and the table only show what can_cancel / can_restore allow
    // =========================================================================

    public static function can_cancel( WC_Order $o ): bool {
        return in_array( $o->get_status(), self::CANCELLABLE, true ) && ! Merge_Write_API::record( $o ) && ! Extra_Bill_API::tied( $o );   // §5: the main order of a merge is unmerged first
    }

    /** Only a bill cancelled here can come back: orders cancelled earlier, by the customer or in WP admin have no saved status. */
    public static function can_restore( WC_Order $o ): bool {
        return $o->get_status() === 'cancelled' && in_array( (string) $o->get_meta( '_status_before_cancel', true ), self::CANCELLABLE, true );
    }

    private static function admin_order( WP_REST_Request $req ): WC_Order|WP_REST_Response {
        $o = wc_get_order( absint( $req['id'] ) );
        return $o instanceof WC_Order ? $o : new WP_REST_Response( [ 'success' => false, 'message' => 'ไม่พบ Order' ], 404 );
    }

    public static function order_response( int $id, array $warnings = [] ): WP_REST_Response {
        $o = wc_get_order( $id );
        return new WP_REST_Response( Orders_API::format_order( $o, true ) + [ 'detail' => self::detail( $o ), 'warnings' => $warnings ], 200 );
    }

    /** POST /orders/{id}/cancel */
    public static function cancel_order( WP_REST_Request $req ): WP_REST_Response {
        $o = self::admin_order( $req );
        if ( $o instanceof WP_REST_Response ) return $o;
        if ( ! self::can_cancel( $o ) ) {
            $msg = $o->get_status() === 'cancelled' ? 'บิลนี้ถูกยกเลิกไปแล้ว' : 'ยกเลิกบิลไม่ได้: ยกเลิกได้เฉพาะบิลที่ยังไม่เริ่มแพ็ค (รอชำระ / รอตรวจสลิป / ชำระแล้ว)';
            return new WP_REST_Response( [ 'success' => false, 'message' => $msg ], 409 );
        }
        $id = $o->get_id();
        $o->update_meta_data( '_status_before_cancel', $o->get_status() );
        $o->update_meta_data( '_cancelled_at', current_time( 'mysql' ) );
        // WooCommerce gives the stock back on Cancelled (wc_maybe_increase_stock_levels) only when it was taken; restore takes it again only then
        if ( $o->get_data_store()->get_stock_reduced( $id ) ) $o->update_meta_data( '_cancel_restocked', '1' );
        else $o->delete_meta_data( '_cancel_restocked' );
        $o->update_status( 'cancelled', 'ยกเลิกบิล โดย ' . wp_get_current_user()->user_login, true );
        return self::order_response( $id );
    }

    /** POST /orders/{id}/restore → the order + warnings[] { name, needed, available } for items that went short of stock (restored anyway). */
    public static function restore_order( WP_REST_Request $req ): WP_REST_Response {
        $o = self::admin_order( $req );
        if ( $o instanceof WP_REST_Response ) return $o;
        if ( ! self::can_restore( $o ) ) {
            $msg = $o->get_status() !== 'cancelled' ? 'กู้คืนได้เฉพาะบิลที่ถูกยกเลิก' : 'กู้คืนไม่ได้: บิลนี้ไม่ได้ยกเลิกจากหน้าจัดการออเดอร์ จึงไม่มีสถานะก่อนยกเลิก';
            return new WP_REST_Response( [ 'success' => false, 'message' => $msg ], 409 );
        }
        $id      = $o->get_id();
        $to      = (string) $o->get_meta( '_status_before_cancel', true );
        $restock = $o->get_meta( '_cancel_restocked', true ) === '1';
        foreach ( self::CANCEL_META as $k ) $o->delete_meta_data( $k );
        $o->update_status( $to, 'กู้คืนบิล โดย ' . wp_get_current_user()->user_login, true );

        $warnings = [];
        if ( $restock ) {
            foreach ( $o->get_items() as $item ) {   // the same items wc_reduce_stock_levels() is about to take
                $p = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
                if ( ! $p || ! $p->managing_stock() || $item->get_meta( '_reduced_stock', true ) ) continue;
                $need = wc_stock_amount( $item->get_quantity() );
                $have = wc_stock_amount( $p->get_stock_quantity() );
                if ( $have < $need ) $warnings[] = [ 'name' => $p->get_name(), 'needed' => $need, 'available' => $have ];
            }
            wc_maybe_reduce_stock_levels( $id );   // no-op when the order is already marked "stock reduced"
        }
        if ( $to === 'pending-refund' ) Refunds_API::follow( $id, $to, true );   // the refund may have been transferred while it was cancelled
        return self::order_response( $id, $warnings );
    }

    // =========================================================================
    // Filters
    // =========================================================================

    private static function filters( WP_REST_Request $req ): array {
        $q = mb_strtolower( str_replace( '-', '', trim( (string) $req->get_param( 'q' ) ) ) );
        $statuses = array_values( array_filter( array_map( static fn( $s ) => str_replace( 'wc-', '', trim( $s ) ), explode( ',', (string) $req->get_param( 'status' ) ) ) ) );
        return [
            'tab'      => (string) $req->get_param( 'tab' ),
            'q'        => $q,
            'date_type' => (string) $req->get_param( 'date_type' ),
            'from'     => (string) $req->get_param( 'from' ),
            'to'       => (string) $req->get_param( 'to' ),
            'sort'     => (string) $req->get_param( 'sort' ),
            'dir'      => $req->get_param( 'dir' ) === 'asc' ? 'asc' : 'desc',
            'unit_prices_id' => (string) $req->get_param( 'unit_prices_id' ),
            'lot_id'   => (int) $req->get_param( 'lot_id' ),
            'statuses' => $statuses,
            'rts'      => (bool) $req->get_param( 'rts' ),
        ];
    }

    private static function matches( array $r, array $f ): bool {
        if ( $f['rts'] && ! $r['rts'] ) return false;
        if ( $f['statuses'] && ! in_array( $r['status'], $f['statuses'], true ) && ! in_array( $r['group'], $f['statuses'], true ) ) return false;
        if ( $f['q'] !== '' ) {
            // member no. / name / phone / order id / ORD-… — dashes are dropped on both sides, phone also without spaces
            $hay = mb_strtolower( str_replace( '-', '', implode( ' ', [ $r['id'], self::order_no( $r['id'] ), $r['username'], $r['name'], $r['phone'], preg_replace( '/\D/', '', $r['phone'] ) ] ) ) );
            if ( ! str_contains( $hay, $f['q'] ) ) return false;
        }
        return self::in_range( $r, $f['date_type'], $f['from'], $f['to'] );
    }

    /** The list's date filter on one record ( created · paid_dates · cancelled_at ): true when no range is given. Merge_API uses it for the Merge Bills tab. */
    public static function in_range( array $r, string $type, string $from, string $to ): bool {
        if ( $from === '' && $to === '' ) return true;
        $dates = $type === 'paid' ? $r['paid_dates'] : ( $type === 'cancelled' ? [ $r['cancelled_at'] ] : [ $r['created'] ] );
        foreach ( $dates as $d ) {
            if ( ! $d ) continue;
            $day = substr( $d, 0, 10 );   // both ends inclusive: compare whole days
            if ( ( $from === '' || $day >= $from ) && ( $to === '' || $day <= $to ) ) return true;
        }
        return false;
    }

    /**
     * Every order that passes the filters (not the tab), as records; $ids = only these ones.
     * shortcut: loads every order id and reads each order once per request (100 at a time) — measured on Local: 358 orders = about 1 s (about 2.5 ms per order), so fine up to a few thousand orders
     * (the old page loaded them all too, in the browser). Upgrade: query HPOS tables / meta lookup for the tab + date + search.
     */
    private static function collect( array $f, ?array $ids = null ): array {
        $args = [ 'type' => 'shop_order', 'status' => 'any', 'limit' => -1, 'return' => 'ids', 'orderby' => 'ID', 'order' => 'DESC' ];
        $meta = [];
        if ( $f['unit_prices_id'] !== '' ) $meta[] = [ 'key' => '_bill2_unit_prices_id', 'value' => $f['unit_prices_id'] ];
        if ( $f['lot_id'] > 0 ) $meta[] = [ 'key' => '_lot_id', 'value' => $f['lot_id'] ];
        if ( $meta ) $args['meta_query'] = $meta;
        if ( $f['date_type'] === 'created' && ( $f['from'] !== '' || $f['to'] !== '' ) ) {   // narrow in SQL; matches() re-checks the same days
            $tz   = wp_timezone();
            $from = $f['from'] !== '' ? ( new DateTimeImmutable( $f['from'] . ' 00:00:00', $tz ) )->getTimestamp() : 1;   // 0 reads as "no bound" to WooCommerce's range parser
            $to   = $f['to'] !== '' ? ( new DateTimeImmutable( $f['to'] . ' 23:59:59', $tz ) )->getTimestamp() : 4102444800;   // 2100-01-01
            $args['date_created'] = "$from...$to";
        }
        $ids ??= wc_get_orders( $args );

        $records = [];
        foreach ( array_chunk( $ids, 100 ) as $chunk ) {
            // post__in is the id filter HPOS understands ('include' is silently ignored there and returns EVERY order); the isset below keeps a store that ignores it from duplicating rows
            $want   = array_flip( $chunk );
            $orders = array_filter( wc_get_orders( [ 'post__in' => $chunk, 'type' => 'shop_order', 'status' => 'any', 'limit' => -1 ] ), static fn( $o ) => isset( $want[ $o->get_id() ] ) );
            $uids   = array_unique( array_filter( array_map( static fn( $o ) => $o->get_customer_id(), $orders ) ) );
            if ( $uids ) cache_users( $uids );   // one query for the whole chunk
            $users = [];
            foreach ( $uids as $uid ) $users[ $uid ] = get_userdata( $uid );
            foreach ( $orders as $o ) {
                $r = self::record( $o, $users );
                if ( $f['sort'] === 'type' && ! $r['rts'] ) $r['round'] = self::round_of( $o );
                if ( self::matches( $r, $f ) ) $records[] = $r;
            }
        }
        return $records;
    }

    /** The records of these orders that pass the request's search and dates. */
    public static function records( WP_REST_Request $req, array $ids ): array {
        return self::collect( self::filters( $req ), $ids );
    }

    private static function sort_records( array &$rows, string $sort, string $dir ): void {
        $key = static function ( array $r ) use ( $sort ) {
            switch ( $sort ) {
                case 'type':     return [ $r['rts'] ? 0 : 1, (int) ( $r['round'] ?? 0 ) ];
                case 'date':     return [ $r['created'] ];
                case 'customer': return [ mb_strtolower( $r['username'] ) ];
                case 'status':   return [ mb_strtolower( self::group_name( $r['group'] ) ) ];
                case 'total':    return [ $r['total'] ];
                case 'progress': return [ $r['progress'] ];
                default:         return [ $r['id'] ];
            }
        };
        $sign = $dir === 'asc' ? 1 : -1;
        usort( $rows, static function ( $a, $b ) use ( $key, $sign ) {
            $c = $key( $a ) <=> $key( $b );
            return $c !== 0 ? $c * $sign : $b['id'] <=> $a['id'];   // stable: newest first inside equal keys
        } );
    }

    /** Records of the requested tab, sorted + the three tab counts. */
    private static function run( array $f ): array {
        $records = self::collect( $f );
        $counts  = [ 'all' => count( $records ), 'unpaid' => 0, 'paid' => 0 ];
        foreach ( $records as $r ) if ( $r['tab'] ) $counts[ $r['tab'] ]++;
        $rows = $f['tab'] === 'all' ? $records : array_values( array_filter( $records, static fn( $r ) => $r['tab'] === $f['tab'] ) );
        self::sort_records( $rows, $f['sort'], $f['dir'] );
        return [ $rows, $counts ];
    }

    // =========================================================================
    // Endpoints
    // =========================================================================

    public static function get_list( WP_REST_Request $req ): WP_REST_Response {
        $f        = self::filters( $req );
        $page     = max( 1, (int) $req->get_param( 'page' ) );
        $per_page = min( 50, max( 1, (int) $req->get_param( 'per_page' ) ) );
        [ $rows, $counts ] = self::run( $f );

        $total = count( $rows );
        $data  = [];
        foreach ( array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ) as $r ) {
            $o = wc_get_order( $r['id'] );
            if ( ! $o ) continue;
            $r['round'] = $r['rts'] ? null : self::round_of( $o );
            $row = Orders_API::format_order( $o );
            $row['list'] = [
                'group'        => $r['group'],
                'tab'          => $r['tab'],
                'progress'     => $r['progress'],
                'round'        => $r['round'],
                'total_amount' => $r['total'],
                'paid_amount'  => $r['paid'],
                'outstanding'  => $r['outstanding'],
                'bills_paid'   => $r['bills_paid'],
                'bills_total'  => $r['bills_total'],
                'bill2_status' => $r['b2_status'],   // raw meta ('' = bill 2 not started); format_order() shows 'pending' for ''
                'paid_at'      => $r['paid_at'],
                'cancelled_at' => $r['cancelled_at'],
                'can_restore'  => self::can_restore( $o ),   // the table's "↺ กู้คืน" link
                'status_before_cancel' => self::status_before_cancel( $o ),
                'merge'        => Merge_Write_API::info( $o ),
                'merged_into'  => Merge_Write_API::into_info( $o ),
                'refund'       => Refunds_API::brief( $o ),
            ] + self::edit_flags( $o );
            $data[] = $row;
        }

        return new WP_REST_Response( [
            'data'       => $data,
            'pagination' => [ 'page' => $page, 'per_page' => $per_page, 'total' => $total, 'total_pages' => (int) ceil( $total / $per_page ) ],
            'counts'     => $counts,
        ], 200 );
    }

    public static function get_export( WP_REST_Request $req ): WP_REST_Response {
        [ $rows ] = self::run( self::filters( $req ) );

        $dmy = static fn( ?string $d, bool $time = true ) => $d ? date( $time ? 'd/m/Y H:i' : 'd/m/Y', strtotime( $d ) ) : '';
        $csv_text = static function ( string $v ): string {   // a name must not run as a spreadsheet formula
            return $v !== '' && strpos( '=+-@', $v[0] ) !== false ? "'" . $v : $v;
        };
        $lines = [ [ 'Order no.', 'Date', 'Customer', 'Name', 'Type', 'Status', 'Total', 'Paid', 'Outstanding', 'Paid date', 'Cancelled date' ] ];
        foreach ( $rows as $r ) {
            if ( ! $r['rts'] ) {
                $o = wc_get_order( $r['id'] );
                $r['round'] = $o ? self::round_of( $o ) : null;
            }
            $lines[] = [
                self::order_no( $r['id'] ), $dmy( $r['created'] ), $csv_text( $r['username'] ), $csv_text( $r['name'] ), self::type_label( $r ),
                self::group_name( $r['group'] ), $r['total'], $r['paid'], $r['outstanding'], $dmy( $r['paid_at'] ), $dmy( $r['cancelled_at'] ),
            ];
        }
        $csv = "\u{FEFF}" . implode( "\r\n", array_map( static function ( $cells ) {
            return implode( ',', array_map( static fn( $c ) => '"' . str_replace( '"', '""', (string) $c ) . '"', $cells ) );
        }, $lines ) );

        return new WP_REST_Response( [ 'filename' => 'orders-' . wp_date( 'Ymd-His' ) . '.csv', 'count' => count( $rows ), 'csv' => $csv ], 200 );
    }
}

Orders_List_API::init();
