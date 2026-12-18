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
        'shipped'            => 'Shipped',
        'completed'          => 'Completed',
        'cancelled'          => 'Cancelled',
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
    const TAB_PAID   = [ 'cn-paid', 'pending-th-invoice', 'ready-to-ship', 'shipped', 'completed' ];

    // business-rules §1 (owner accepted the proposed values)
    const PROGRESS = [
        'waiting-transfer' => 5,
        'pending-payment-1' => 15, 'wait-verify-1' => 25, 'paid-1' => 40,
        'pending-payment-2' => 50, 'wait-verify-2' => 55, 'paid-2' => 60,
        'packed' => 70, 'wait-tracking' => 75, 'tracked' => 91, 'wait-shipping' => 93,
        'shipped' => 97, 'completed' => 100, 'cancelled' => 0,
    ];

    const READY_TO_SHIP = [ 'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping' ];
    // statuses that imply bill 1 / bill 2 is paid even when the bill meta was never written (orders moved by hand)
    const BILL1_PAID_BY_STATUS = [ 'paid-1', 'pending-payment-2', 'wait-verify-2', 'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping', 'shipped', 'completed' ];
    const BILL2_PAID_BY_STATUS = [ 'paid-2', 'packed', 'wait-tracking', 'tracked', 'wait-shipping', 'shipped', 'completed' ];

    // a pre-order round = a product category whose name says พรีออเดอร์ / pre-order (the rule of jn_shop_group_term_ids('preorder'), same as Product_Settings_API::ROUND_RE)
    const ROUND_RE = '/พรีออเดอร์|pre-?order/iu';

    const SORTS = [ 'id', 'type', 'date', 'customer', 'status', 'total', 'progress' ];

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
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
        foreach ( [ 'list' => 'get_list', 'export' => 'get_export' ] as $path => $cb ) {
            register_rest_route( 'jaonaichan/v1', "/orders/$path", [
                'methods'             => 'GET',
                'callback'            => [ self::class, $cb ],
                'permission_callback' => 'Auth_API::is_admin',
                'args'                => $args,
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

    /** 'paid' | 'verify' | 'pending' | 'draft' | 'none' | 'cancelled' for bill $n. */
    private static function bill_state( WC_Order $o, int $n, string $status, bool $rts ): string {
        $raw = (string) $o->get_meta( "_bill{$n}_status", true );
        if ( $n === 2 && $rts ) return 'none';
        if ( $raw === 'paid' ) return 'paid';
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
     * cancelled · due ฿ · verify ฿ · draft ฿ (bill 2 still a draft) · wait-bill2 (bill 2 not issued yet) · paid ฿0.
     */
    public static function money( WC_Order $o ): array {
        $status = $o->get_status();
        $rts    = $o->get_meta( '_is_rts_order', true ) === '1';
        $live   = $status !== 'cancelled';
        $bills  = [];
        foreach ( $rts ? [ 1 ] : [ 1, 2 ] as $n ) {
            $state   = self::bill_state( $o, $n, $status, $rts );
            $amount  = $n === 1 ? ( (float) $o->get_meta( '_bill1_amount', true ) ?: (float) $o->get_total() ) : (float) $o->get_meta( '_bill2_amount', true );
            $bills[] = [ 'n' => $n, 'state' => $state, 'amount' => round( $amount, 2 ), 'paid_at' => $state === 'paid' ? self::ymd( $o->get_meta( "_bill{$n}_paid_at", true ) ) : null ];
        }
        $total = $paid = $due = $verify = 0.0;
        $paid_n = 0;
        foreach ( $bills as $b ) {
            if ( in_array( $b['state'], [ 'none', 'draft' ], true ) ) continue;   // not in effect yet
            $total += $b['amount'];
            if ( $b['state'] === 'paid' ) { $paid += $b['amount']; $paid_n++; }
            elseif ( $live && $b['state'] === 'pending' ) $due += $b['amount'];
            elseif ( $live && $b['state'] === 'verify' ) $verify += $b['amount'];
        }
        $b2 = $bills[1] ?? null;
        $box = match ( true ) {   // the prototype's order of precedence
            ! $live                                   => [ 'cancelled', null ],
            $due > 0                                  => [ 'due', $due ],
            $verify > 0                               => [ 'verify', $verify ],
            $b2 !== null && $b2['state'] === 'draft'  => [ 'draft', $b2['amount'] ],
            $b2 !== null && $b2['state'] === 'none'   => [ 'wait-bill2', null ],
            default                                   => [ 'paid', 0.0 ],
        };
        return [
            'bills'       => $bills,
            'total'       => round( $total, 2 ),
            'paid'        => round( $paid, 2 ),
            'due'         => round( $due, 2 ),
            'verify'      => round( $verify, 2 ),
            'outstanding' => round( $due + $verify, 2 ),
            'bills_paid'  => $paid_n,
            'bills_total' => $rts ? 1 : 2,
            'box'         => [ 'kind' => $box[0], 'amount' => $box[1] === null ? null : round( $box[1], 2 ) ],
        ];
    }

    private static function cancelled_at( WC_Order $o ): ?string {
        if ( $o->get_status() !== 'cancelled' ) return null;
        // shortcut: no cancelled date is stored yet — date_modified is the best existing field and moves when anything later touches the order.
        // Upgrade: phase 3 writes `_cancelled_at` on cancel (read first here already).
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
        $paid_dates = array_values( array_filter( array_column( $m['bills'], 'paid_at' ) ) );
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
            'tab'       => self::tab_of( $group ),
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
    private static function round_of( WC_Order $o ): ?string {
        foreach ( $o->get_items() as $item ) {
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
            'bills'         => $m['bills'],
            'total_amount'  => $m['total'],
            'paid_amount'   => $m['paid'],
            'outstanding'   => $m['outstanding'],
            'box'           => $m['box'],
            'history'       => $history,
        ];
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
        if ( $f['from'] !== '' || $f['to'] !== '' ) {
            $dates = $f['date_type'] === 'paid' ? $r['paid_dates'] : ( $f['date_type'] === 'cancelled' ? [ $r['cancelled_at'] ] : [ $r['created'] ] );
            $ok = false;
            foreach ( $dates as $d ) {
                if ( ! $d ) continue;
                $day = substr( $d, 0, 10 );   // both ends inclusive: compare whole days
                if ( ( $f['from'] === '' || $day >= $f['from'] ) && ( $f['to'] === '' || $day <= $f['to'] ) ) { $ok = true; break; }
            }
            if ( ! $ok ) return false;
        }
        return true;
    }

    /**
     * Every order that passes the filters (not the tab), as records.
     * shortcut: loads every order id and reads each order once per request (100 at a time) — measured on Local: 358 orders = about 1 s (about 2.5 ms per order), so fine up to a few thousand orders
     * (the old page loaded them all too, in the browser). Upgrade: query HPOS tables / meta lookup for the tab + date + search.
     */
    private static function collect( array $f ): array {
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
        $ids = wc_get_orders( $args );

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
            ];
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
