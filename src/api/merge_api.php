<?php
/**
 * Merge Bills (card #67), the READ ONLY half: who can merge, what a merge would cost and what is merged now. Nothing here writes an order, a bill, stock or meta.
 * The real merge / unmerge is merge_write_api.php; it calls evaluate() below for the same checks and numbers.
 * The rules and the math are Merge_Rules (merge_rules.php, pure); this file turns WC orders into its plain arrays.
 *
 *   GET  /wp-json/jaonaichan/v1/merge/candidates?q=
 *        → { count, customers: [ { username, name, phone, orders_count, eligible_count, due, suggested: [ids], orders: [ row ] } ] }
 *          count = the tab number (customers after q) · q = username / name / phone / order no. of any of the customer's orders
 *          row = { id, no, date, status, label, rts, round, stage, bill ('Bill 1' | 'Bill 2' | null), total, outstanding, progress,
 *                  bills_paid, bills_total, eligible, reason }
 *
 *   GET  /wp-json/jaonaichan/v1/merge/history?q=      the main orders that are merged now, last merged first · q as above + the order no. of a merged-in order
 *        → { count, orders: [ { id, no, username, name, rts, round, status, label, sources: [ { id, no } ], merged_at, merged_by,
 *            collect, collect_paid   the merged bill as it is now, Edit Bill included (0 = the merge collected nothing),
 *            refund, refund_done_at  0 = no refund · null = not recorded yet } ] }
 *
 *   POST /wp-json/jaonaichan/v1/merge/preview   { order_ids: [ … ], target_id? }   (target_id left out = the default main order, §7.3)
 *        → { ok, block (null | the reason), orders: [ row + items[] ], targets: [ids], default_target, target_id, settings: { shipping_cost, free_min },
 *            + when ok: unpaid[], unpaid_sum, rts_goods, new_shipping, duplicate_shipping, collect, refund, result (collect|refund|paid),
 *              target_stage, target_status (the real status the main order would get — not applied) }
 *        400 { success: false, code, message } bad body / target not allowed · 404 an order that does not exist
 */
class Merge_API {

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        foreach ( [ 'candidates' => 'get_candidates', 'history' => 'get_history' ] as $path => $cb ) {
            register_rest_route( 'jaonaichan/v1', "/merge/$path", [
                'methods'             => 'GET',
                'callback'            => [ self::class, $cb ],
                'permission_callback' => 'Auth_API::is_admin',
                'args'                => [
                    'q'         => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
                    'date_type' => [ 'type' => 'string', 'default' => 'created', 'enum' => [ 'created', 'paid', 'cancelled' ] ],
                    'from'      => [ 'type' => 'string', 'validate_callback' => [ 'Orders_List_API', 'valid_ymd' ] ],
                    'to'        => [ 'type' => 'string', 'validate_callback' => [ 'Orders_List_API', 'valid_ymd' ] ],
                ],
            ] );
        }
        register_rest_route( 'jaonaichan/v1', '/merge/preview', [
            'methods'             => 'POST',
            'callback'            => [ self::class, 'preview' ],
            'permission_callback' => 'Auth_API::is_admin',
        ] );
    }

    /** Settings > RTS Shipping — the same options checkout (rts-order-split.php) and Edit Bill read. */
    private static function settings(): array {
        return [ 'shipping_cost' => (float) get_option( 'jn_rts_shipping_cost', '0' ), 'free_min' => (float) get_option( 'jn_rts_free_min', '0' ) ];
    }

    /** The plain array Merge_Rules reads + what the tables show. */
    private static function plain( WC_Order $o ): array {
        $status = $o->get_status();
        $rts    = $o->get_meta( '_is_rts_order', true ) === '1';
        $group  = Orders_List_API::group_of( $status, $rts, (string) $o->get_meta( '_bill2_status', true ), (string) $o->get_meta( '_bill2_unit_prices_id', true ) );
        $m      = Orders_List_API::money( $o );
        $goods  = 0.0;
        foreach ( $o->get_items() as $i ) $goods += (float) $i->get_total();
        $user = $o->get_customer_id() ? get_userdata( $o->get_customer_id() ) : null;
        return [
            'id'          => $o->get_id(),
            'no'          => Orders_List_API::order_no( $o->get_id() ),
            'username'    => $user ? (string) $user->user_login : '',
            'status'      => $status,
            'label'       => Orders_List_API::GROUP_NAMES[ $group ] ?? $group,
            'rts'         => $rts,
            'round'       => $rts ? null : Orders_List_API::round_of( $o ),
            'goods'       => round( $goods, 2 ),
            'shipping'    => round( (float) $o->get_shipping_total(), 2 ),
            'bills'       => $m['bills'],
            'tied'        => Extra_Bill_API::tied( $o )[0] ?? null,
            'open_merge'  => Merge_Write_API::record( $o ) && Merge_Write_API::unmerge_block( $o ) === null,
            'refund_due'  => Merge_Write_API::refund_due( $o ),
            'date'        => $o->get_date_created() ? $o->get_date_created()->date( 'Y-m-d H:i:s' ) : null,
            'paid_dates'  => array_values( array_filter( array_column( array_merge( $m['bills'], $m['history'] ), 'paid_at' ) ) ),   // with date / cancelled_at: what the date filter reads
            'cancelled_at' => Orders_List_API::cancelled_at( $o ),
            'total'       => $m['total'],
            'outstanding' => $m['outstanding'],
            'due'         => $m['due'],
            'progress'    => Orders_List_API::PROGRESS[ $status ] ?? 0,
            'bills_paid'  => $m['bills_paid'],
            'bills_total' => $m['bills_total'],
            'name'        => Orders_API::get_billing_name( $o ),
            'phone'       => (string) $o->get_billing_phone(),
        ];
    }

    /** A table row: drop the rules-only fields, add stage / Bill 1·2 / eligible + reason. */
    private static function row( array $p ): array {
        $stage = Merge_Rules::stage( $p );
        $why   = Merge_Rules::why_not( $p );
        $row   = array_diff_key( $p, array_flip( [ 'username', 'goods', 'shipping', 'bills', 'tied', 'open_merge', 'refund_due', 'due', 'name', 'phone', 'paid_dates', 'cancelled_at' ] ) );
        return $row + [ 'stage' => $stage, 'bill' => $p['rts'] ? null : ( $stage === 'B2' ? 'Bill 2' : 'Bill 1' ), 'eligible' => $why === null, 'reason' => $why ];
    }

    private static function fail( int $status, string $code, string $message ): WP_REST_Response {
        return new WP_REST_Response( [ 'success' => false, 'code' => $code, 'message' => $message ], $status );
    }

    /** q: the list's search rule (Orders_List_API::matches) over a customer and some order ids — dashes dropped on both sides, phone also digits only */
    private static function matches( WP_REST_Request $req, string $username, string $name, string $phone, array $ids, array $plain ): bool {
        // date_type / from / to: the list's date rule (Orders_List_API::in_range); $plain = the customer's orders, one in the range is enough
        $dated = false;
        foreach ( $plain as $p ) if ( Orders_List_API::in_range( $p + [ 'created' => $p['date'] ], (string) $req->get_param( 'date_type' ), (string) $req->get_param( 'from' ), (string) $req->get_param( 'to' ) ) ) { $dated = true; break; }
        if ( ! $dated ) return false;
        $q   = mb_strtolower( str_replace( '-', '', trim( (string) $req->get_param( 'q' ) ) ) );
        $hay = [ $username, $name, $phone, preg_replace( '/\D/', '', $phone ) ];
        foreach ( $ids as $id ) array_push( $hay, $id, Orders_List_API::order_no( $id ) );
        return $q === '' || str_contains( mb_strtolower( str_replace( '-', '', implode( ' ', $hay ) ) ), $q );
    }

    /** GET /merge/candidates */
    public static function get_candidates( WP_REST_Request $req ): WP_REST_Response {
        // a pair needs two orders that can be ticked, so only customers with 2+ such orders are read in full
        $open = wc_get_orders( [
            'type'   => 'shop_order',
            'status' => array_map( static fn( $s ) => 'wc-' . $s, Merge_Rules::MERGEABLE ),
            'limit'  => -1,
        ] );
        $per = [];
        foreach ( $open as $o ) if ( $o->get_customer_id() ) $per[ $o->get_customer_id() ] = ( $per[ $o->get_customer_id() ] ?? 0 ) + 1;

        $plain = [];
        foreach ( $per as $uid => $n ) {
            if ( $n < 2 ) continue;
            foreach ( wc_get_orders( [ 'type' => 'shop_order', 'customer_id' => $uid, 'status' => 'any', 'limit' => -1 ] ) as $o ) $plain[] = self::plain( $o );
        }

        $out = [];
        foreach ( Merge_Rules::customers( $plain ) as $c ) {
            $newest = $c['orders'][0];
            if ( ! self::matches( $req, $c['username'], $newest['name'], $newest['phone'], array_column( $c['orders'], 'id' ), $c['orders'] ) ) continue;
            $rows = array_map( [ self::class, 'row' ], $c['orders'] );
            $out[] = [
                'username'       => $c['username'],
                'name'           => $newest['name'],
                'phone'          => $newest['phone'],
                'orders_count'   => count( $rows ),
                'eligible_count' => count( array_filter( $rows, static fn( $r ) => $r['eligible'] ) ),
                'due'            => round( array_sum( array_column( $c['orders'], 'due' ) ), 2 ),
                'suggested'      => $c['suggested'],
                'orders'         => $rows,
            ];
        }
        return new WP_REST_Response( [ 'count' => count( $out ), 'customers' => $out ], 200 );
    }

    /** GET /merge/history */
    public static function get_history( WP_REST_Request $req ): WP_REST_Response {
        $main = wc_get_orders( [
            'type'     => 'shop_order',
            'status'   => array_values( array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-merged' ] ) ),
            'meta_key' => Merge_Write_API::RECORD,   // not meta_query: WooCommerce drops that one without HPOS
            'limit'    => -1,
        ] );
        $out = [];
        foreach ( $main as $o ) {
            $r = Merge_Write_API::record( $o );
            if ( ! $r ) continue;
            $p = self::plain( $o );
            if ( ! self::matches( $req, $p['username'], $p['name'], $p['phone'], [ $p['id'], ...$r['sources'] ], [ $p ] ) ) continue;
            $m    = Merge_Write_API::info( $o );
            $bill = $r['collect'] > 0 ? array_column( $p['bills'], null, 'n' )[ $r['slot'] ] : null;
            $out[] = array_intersect_key( $p, array_flip( [ 'id', 'no', 'username', 'name', 'rts', 'round', 'status', 'label' ] ) ) + [
                'sources'        => $m['sources'],
                'merged_at'      => $m['merged_at'],
                'merged_by'      => $m['merged_by'],
                'collect'        => $bill['amount'] ?? 0.0,
                'collect_paid'   => $bill && $bill['state'] === 'paid',
                'refund'         => $m['refund'],
                'refund_done_at' => $m['refund_done_at'],
            ];
        }
        usort( $out, static fn( $a, $b ) => [ $b['merged_at'], $b['id'] ] <=> [ $a['merged_at'], $a['id'] ] );
        return new WP_REST_Response( [ 'count' => count( $out ), 'orders' => $out ], 200 );
    }

    /** POST /merge/preview */
    public static function preview( WP_REST_Request $req ): WP_REST_Response {
        $b   = $req->get_json_params();
        $res = self::evaluate( is_array( $b ) ? $b : [] );
        return $res instanceof WP_REST_Response ? $res : new WP_REST_Response( $res, 200 );
    }

    /** { order_ids, target_id? } → the preview's answer (or the 400 / 404), every number from the orders as they are in the database now. */
    public static function evaluate( array $b ): array|WP_REST_Response {
        $ids = is_array( $b['order_ids'] ?? null ) ? array_values( array_unique( array_filter( array_map( 'absint', $b['order_ids'] ) ) ) ) : [];
        if ( ! $ids ) return self::fail( 400, 'bad_orders', 'order_ids ต้องเป็นรายการเลขออเดอร์' );

        $list = $rows = [];
        foreach ( $ids as $id ) {
            $o = wc_get_order( $id );
            if ( ! $o instanceof WC_Order || $o->get_type() !== 'shop_order' ) return self::fail( 404, 'not_found', 'ไม่พบ ' . Orders_List_API::order_no( $id ) );
            $p = self::plain( $o );
            $list[] = $p;
            $items = [];
            foreach ( $o->get_items() as $item_id => $i ) {
                $items[] = [
                    'item_id'    => $item_id,
                    'product_id' => $i instanceof WC_Order_Item_Product ? ( $i->get_variation_id() ?: $i->get_product_id() ) : 0,
                    'name'       => $i->get_name(),
                    'qty'        => $i->get_quantity(),
                    'total'      => round( (float) $i->get_total(), 2 ),
                ];
            }
            $rows[] = self::row( $p ) + [ 'items' => $items ];
        }

        $block   = Merge_Rules::block( $list );
        $targets = $block === null ? array_column( Merge_Rules::targets( $list ), 'id' ) : [];
        $default = $block === null ? Merge_Rules::default_target( $list ) : null;
        $target  = $default;
        if ( $block === null && isset( $b['target_id'] ) && $b['target_id'] !== null && $b['target_id'] !== '' ) {
            $target = absint( $b['target_id'] );
            if ( ! in_array( $target, $ids, true ) ) return self::fail( 400, 'bad_target', 'ออเดอร์หลักต้องเป็นหนึ่งในออเดอร์ที่เลือก' );
            if ( ! in_array( $target, $targets, true ) ) return self::fail( 400, 'bad_target', 'มี Pre-order ในชุด — ออเดอร์หลักต้องเป็น Pre-order' );
        }

        $set = self::settings();
        $res = [ 'ok' => $block === null, 'block' => $block, 'orders' => $rows, 'targets' => $targets, 'default_target' => $default, 'target_id' => $target, 'settings' => $set ];
        if ( $block === null ) $res += Merge_Rules::calc( $list, $target, $set['shipping_cost'], $set['free_min'] );
        return $res;
    }
}

Merge_API::init();
