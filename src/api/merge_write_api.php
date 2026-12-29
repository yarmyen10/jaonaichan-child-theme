<?php
/**
 * Merge Bills (card #67) — the real merge and unmerge (business-rules §7.5, §7.6) and "the refund is paid back". Rules + math: Merge_Rules; the set is read by Merge_API::evaluate().
 *
 *   POST /wp-json/jaonaichan/v1/merge   { order_ids: [ … ], target_id, expected_net? }   expected_net = collect − refund the admin saw in the preview
 *        → the GET /orders/{target_id} shape + warnings[]
 *        400 bad body / target · 404 no such order · 409 { code: blocked | changed, message } nothing written · 503 { code: busy } try again
 *   POST /wp-json/jaonaichan/v1/merge/{id}/unmerge   (id = the main order)
 *        → the GET /orders/{id} shape + warnings[] · 404 · 409 { code: cannot_unmerge, message } · 503
 *
 *   POST /wp-json/jaonaichan/v1/orders/{id}/refund-done   { amount }   (id = the main order, any status; amount = the refund due the admin saw)
 *        → the GET /orders/{id} shape; writes _merge_refund_done_at + a history line, nothing else, and the merge cannot be undone any more
 *        400 bad_amount · 404 · 409 { code: cannot_refund | changed | merged, message } nothing written · 503
 *
 * Storage:
 *   main order   _merge_record   what the merge did (apply() writes it): merged bill slot + labels, the paid bills kept as history lines, item → source order
 *                _merge_snapshot every order of the set as it was before (status, totals, bill meta, raw item rows); unmerge writes it back
 *                _bill1_* (RTS / Bill 1) or _bill2_* (Bill 2) hold the merged bill, so the customer page, QR and slip check work unchanged
 *   other orders status "merged" + _merged_into = main order id; their own bill meta and totals stay as history
 *   Items, fees (and RTS shipping lines that travel with a pre-order) move by order_id and keep their ids, so _reduced_stock and the
 *   per-item Bill 2 prices stay right. No stock is moved.
 *
 * Safety: one MySQL lock per customer (slip uploads and admin order writes of that customer wait for it too, see guard()) + one
 * database transaction; the written state is read back before COMMIT because WooCommerce only logs a failed save.
 */
class Merge_Write_API {

    const RECORD      = '_merge_record';
    const SNAPSHOT    = '_merge_snapshot';
    const INTO        = '_merged_into';
    const REFUND_DONE = '_merge_refund_done_at';   // refund_done() writes it; it ends the chance to unmerge
    const MANAGED     = '/^(_bill|_merge|_promptpay_slip_bill|_custom_invoice_items$)/';   // the order meta a merge, or an edit after it, changes
    const MAIN_FIRST  = 'ออเดอร์นี้เป็นออเดอร์หลักของการรวมบิล — ต้องยกเลิกการรวมก่อน';

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
        add_filter( 'rest_dispatch_request', [ self::class, 'guard' ], 10, 3 );
        // the items and the money of a merged order are counted on its main order
        add_filter( 'woocommerce_analytics_excluded_order_statuses', static fn( $s ) => array_merge( (array) $s, [ 'merged' ] ) );
    }

    public static function register_routes(): void {
        register_rest_route( 'jaonaichan/v1', '/merge', [
            'methods'             => 'POST',
            'callback'            => [ self::class, 'merge' ],
            'permission_callback' => 'Auth_API::is_admin',
        ] );
        register_rest_route( 'jaonaichan/v1', '/merge/(?P<id>\d+)/unmerge', [
            'methods'             => 'POST',
            'callback'            => [ self::class, 'unmerge' ],
            'permission_callback' => 'Auth_API::is_admin',
        ] );
        register_rest_route( 'jaonaichan/v1', '/orders/(?P<id>\d+)/refund-done', [   // starts like the other order writes: guard() looks for that
            'methods'             => 'POST',
            'callback'            => [ self::class, 'refund_done' ],
            'permission_callback' => 'Auth_API::is_admin',
        ] );
    }

    // =========================================================================
    // Read side — used by the list, the drawer, Edit Bill and the customer pages
    // =========================================================================

    /** The merge this order is the main order of, or null. */
    public static function record( WC_Order $o ): ?array {
        $r = $o->get_meta( self::RECORD, true );
        return is_array( $r ) && $o->get_status() !== 'merged' ? $r : null;
    }

    /** The main order a merged order went into, or 0. */
    public static function into( WC_Order $o ): int {
        return $o->get_status() === 'merged' ? (int) $o->get_meta( self::INTO, true ) : 0;
    }

    /** The order's items; a merged order has none left, so the ones it gave to the main order. */
    public static function items_of( WC_Order $o ): array {
        $main = $o;
        while ( $into = self::into( $main ) ) {
            $main = wc_get_order( $into );
            if ( ! $main instanceof WC_Order ) return [];
        }
        if ( $main === $o ) return $o->get_items();
        $from = self::record( $main )['items'] ?? [];
        return array_filter( $main->get_items(), static fn( $id ) => ( $from[ $id ] ?? 0 ) === $o->get_id(), ARRAY_FILTER_USE_KEY );
    }

    /** Which order an item of a main order came from ("+ จาก ORD-…"); both null for its own items. */
    public static function item_source( WC_Order $o, int $item_id ): array {
        $id = self::record( $o )['items'][ $item_id ] ?? null;
        return [ 'from_order_id' => $id, 'from_order_no' => $id ? Orders_List_API::order_no( $id ) : null ];
    }

    /** §7.6: null = the merge can be undone · else why not. */
    public static function unmerge_block( WC_Order $o ): ?string {
        $r = self::record( $o );
        if ( ! $r ) return 'ออเดอร์นี้ไม่ใช่ออเดอร์หลักของการรวมบิล';
        if ( $tied = Extra_Bill_API::tied( $o ) ) return $tied[0];
        if ( (string) $o->get_meta( self::REFUND_DONE, true ) !== '' ) return 'บันทึกโอนคืนแล้ว';
        $status = $o->get_status();
        if ( $r['collect'] > 0 ) {
            $bill = (string) $o->get_meta( "_bill{$r['slot']}_status", true );
            if ( $bill === 'submitted' || in_array( $status, Merge_Rules::VERIFY, true ) ) return 'ลูกค้าส่งสลิปบิลรวมแล้ว — ตรวจสลิปให้เสร็จก่อน';
            if ( $bill === 'paid' ) return 'ลูกค้าจ่ายบิลรวมแล้ว';
        }
        if ( in_array( $status, Merge_Rules::PACKING, true ) ) return 'เริ่มแพ็คแล้ว';
        foreach ( $o->get_items() as $i ) if ( $i->get_meta( '_packed_barcodes', true ) ) return 'เริ่มแพ็คแล้ว';   // partly packed keeps the status; the snapshot would lose these barcodes
        if ( Bill2_Gifts::packed( $o ) ) return 'เริ่มแพ็คแล้ว';
        if ( $r['stage'] === 'B1' && (string) $o->get_meta( '_bill2_status', true ) !== '' ) return 'ออก Bill 2 แล้ว';
        return $status === $r['status'] ? null : 'สถานะออเดอร์เปลี่ยนไปหลังรวมบิลแล้ว';
    }

    /** What the customer still has to get back for this merge; 0 = nothing, or recorded as paid back. */
    public static function refund_due( WC_Order $o ): float {
        return (string) $o->get_meta( self::REFUND_DONE, true ) === '' ? (float) ( self::record( $o )['refund'] ?? 0 ) : 0.0;
    }

    /** merge{} of the drawer and the table: what the refund badges and the unmerge button need. */
    public static function info( WC_Order $o ): ?array {
        $r = self::record( $o );
        if ( ! $r ) return null;
        $why = self::unmerge_block( $o );
        return [
            'group_size'     => count( $r['sources'] ) + 1,
            'sources'        => array_map( static fn( $id ) => [ 'id' => $id, 'no' => Orders_List_API::order_no( $id ) ], $r['sources'] ),
            'merged_at'      => $r['at'],
            'merged_by'      => $r['by'],
            'unpaid_sum'     => $r['unpaid_sum'],
            'duplicate_shipping' => $r['duplicate_shipping'],
            'collect'        => $r['collect'],
            'refund'         => $r['refund'],
            'refund_due'     => self::refund_due( $o ),
            'refund_done_at' => (string) $o->get_meta( self::REFUND_DONE, true ) ?: null,
            'can_unmerge'    => $why === null,
            'unmerge_block_reason' => $why,
        ];
    }

    public static function into_info( WC_Order $o ): ?array {
        $id = self::into( $o );
        return $id ? [ 'id' => $id, 'no' => Orders_List_API::order_no( $id ) ] : null;
    }

    /** The merged bill's note "฿45 − หักค่าส่ง RTS ฿30" (Bill 2 only, as the prototype). */
    public static function bill_note( WC_Order $o, int $n ): string {
        $r = self::record( $o );
        if ( ! $r || ! $r['new_bill'] || $n !== $r['slot'] || $n !== 2 || $r['duplicate_shipping'] <= 0 ) return '';
        return $r['offset'] > 0 ? 'หักจากค่าส่ง RTS ที่จ่ายแล้ว' : Order_Edit_API::baht( $r['unpaid_sum'] ) . ' − หักค่าส่ง RTS ' . Order_Edit_API::baht( $r['duplicate_shipping'] );
    }

    /**
     * Every bill line with its label (§7.5), $bills = Orders_List_API::money()['bills']. state adds 'offset' ("หักแล้ว · ไม่ต้องจ่ายเพิ่ม", not money paid)
     * to the states of money(). slip = where JaiPay keeps the slip: GET /slip/{order_id}/{bill}.
     */
    public static function lines( WC_Order $o, array $bills ): array {
        $r    = self::record( $o );
        $id   = $o->get_id();
        $name = $o->get_meta( '_is_rts_order', true ) === '1' ? [ 1 => 'Bill 1' ] : [ 1 => 'Bill 1 · ค่าสินค้า', 2 => 'Bill 2 · ค่าส่ง+นำเข้า' ];
        $own  = [];
        foreach ( $bills as $b ) {
            $offset = $r && $b['n'] === $r['slot'] ? $r['offset'] : 0.0;
            $own[ $b['n'] ] = [
                'label'    => $r['labels'][ $b['n'] ] ?? $name[ $b['n'] ],
                'n'        => $b['n'],
                'state'    => $offset > 0 ? 'offset' : $b['state'],
                'amount'   => $offset > 0 ? $offset : $b['amount'],
                'paid_at'  => $b['paid_at'],
                'note'     => Order_Edit_API::bill_note( $o, $b['n'] ),
                'order_id' => $id,
                'slip'     => self::slip_ref( $o, $b['n'] ),
            ];
        }
        if ( ! $r ) return array_values( $own );
        // the prototype's order: the main order's paid bills, the other orders' paid bills, the merged bill, a Bill 2 not issued yet
        $before = array_filter( $own, static fn( $l ) => $r['new_bill'] ? $l['n'] < $r['slot'] : $l['n'] <= $r['slot'] );
        $mine   = array_filter( $r['history'], static fn( $l ) => $l['order_id'] === $id );
        return array_values( array_merge( $mine, $before, array_diff_key( $r['history'], $mine ), array_diff_key( $own, $before ) ) );
    }

    private static function slip_ref( WC_Order $o, int $n ): ?array {
        return (string) $o->get_meta( "_promptpay_slip_bill$n", true ) !== '' ? [ 'order_id' => $o->get_id(), 'bill' => $n ] : null;
    }

    // =========================================================================
    // Guard — what a merged order and the main order of a merge refuse
    // =========================================================================

    /** One MySQL lock per customer, until the request ends or release(). '1' = ours · '0' = somebody else holds it · null = the database has no locks. Bill2_API takes it per order too. */
    public static function hold( int $customer, int $wait ): ?string {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $customer ), $wait ) );
    }

    public static function release( int $customer ): void {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $customer ) ) );
    }

    private static function lock_name( int $customer ): string {
        return 'jn_merge_' . substr( md5( DB_NAME ), 0, 8 ) . '_' . $customer;   // GET_LOCK names are server-wide
    }

    /** Every REST write on ONE order (admin, customer cancel, pack, JaiPay), after its permission check and before its callback. */
    public static function guard( $result, $req, $route ) {
        if ( $result !== null || $req->get_method() === 'GET' ) return $result;
        if ( ! preg_match( '#^/(?:jaonaichan/v1/(?:orders/\(\?P<id>|barcode-pack|bill2-batch/)|bigboss-auth/v1/my-orders/\(\?P<id>|(?:jaipay|promptpay)/v1/(?:verify-slip|slip/|re-verify/))#', $route ) ) return $result;

        if ( isset( $req['batch_id'] ) ) {   // deleting a Bill 2 batch wipes the Bill 2 of every order in it
            foreach ( wc_get_orders( [ 'limit' => -1, 'meta_key' => '_bill2_unit_prices_id', 'meta_value' => sanitize_text_field( $req['batch_id'] ) ] ) as $o ) {
                if ( self::into( $o ) || ( self::record( $o )['slot'] ?? 0 ) === 2 ) return self::refuse( 'รอบบิลนี้มีออเดอร์ที่รวมบิลอยู่ (' . Orders_List_API::order_no( $o->get_id() ) . ') — ต้องยกเลิกการรวมก่อน' );
            }
            return $result;
        }
        $id = absint( $req['id'] ?? $req['order_id'] ?? 0 );   // the same lookup as the callbacks, so the body cannot point them at another order
        $o  = $id ? wc_get_order( $id ) : null;
        if ( ! $o instanceof WC_Order ) return $result;
        // an order must not be written from values read before a merge that is running now: wait for it, then look at the order again
        if ( $o->get_customer_id() ) {
            if ( self::hold( $o->get_customer_id(), 10 ) === '0' ) return self::busy();
            self::forget( [ $id ] );
            $o = wc_get_order( $id );
        }
        $why = self::refusal( $o, $route, $req );
        return $why === null ? $result : self::refuse( $why );
    }

    private static function refusal( WC_Order $o, string $route, WP_REST_Request $req ): ?string {
        $set = str_ends_with( $route, '/status' ) ? str_replace( 'wc-', '', (string) $req['status'] ) : '';
        if ( $into = self::into( $o ) ) {
            return str_ends_with( $route, '/note' ) ? null : 'ออเดอร์นี้ถูกรวมเข้ากับ ' . Orders_List_API::order_no( $into ) . ' แล้ว — ทำรายการที่ออเดอร์หลัก';
        }
        if ( $set === 'merged' ) return 'ตั้งสถานะ Merged เองไม่ได้ — ใช้หน้ารวมบิล';
        // a Thai bill of 0 or less takes no slip and no payment status, from nobody
        if ( (int) ( $req['bill_number'] ?? $req['bill'] ?? 0 ) === 2 && self::nothing_to_pay( $o ) ) return 'บิลไทยนี้ไม่มียอดต้องชำระ';
        $why = Extra_Bill_API::refusal( $o, $route, $req, $set );
        if ( $why !== null ) return $why;
        $r = self::record( $o );
        if ( ! $r ) return null;
        if ( str_ends_with( $route, '/cancel' ) || str_ends_with( $route, '/items' ) || $set === 'cancelled' ) return self::MAIN_FIRST;
        if ( $req->get_method() === 'DELETE' && str_starts_with( $route, '/jaonaichan/' ) ) return self::MAIN_FIRST;
        // going back before Bill 2 wipes every _bill2_* (bill-meta.php), the merged bill with it
        if ( $r['slot'] === 2 && in_array( $set, [ 'waiting-transfer', 'pending-payment-1', 'wait-verify-1', 'paid-1', 'pending', 'checkout-draft' ], true ) ) return self::MAIN_FIRST;
        // the Bill 2 Unit Prices page would write the main order's own Bill 2 over the merged bill
        if ( isset( $req['bill_number'] ) && (int) $req['bill_number'] === $r['slot'] && ( isset( $req['amount'] ) || isset( $req['unit_prices'] ) || isset( $req['unit_prices_id'] ) || $req['status'] === 'draft' ) ) {
            return 'ยอดบิลรวมแก้ได้ที่ Edit Bill เท่านั้น';
        }
        return null;
    }

    /** Bill 2 is issued and is 0 or less. */
    private static function nothing_to_pay( WC_Order $o ): bool {
        $amount = (string) $o->get_meta( '_bill2_amount', true );
        return $amount !== '' && (float) $amount <= 0 && ! in_array( (string) $o->get_meta( '_bill2_status', true ), [ '', 'draft' ], true );
    }

    /** JaiPay's AJAX slip upload (bill-meta.php, before it runs): null = go on, the customer's merges wait until this request ends · else the refusal. */
    public static function slip_refusal( int $order_id, int $bill ): ?string {
        $o = wc_get_order( $order_id );
        if ( ! $o instanceof WC_Order ) return null;
        if ( $o->get_customer_id() ) {
            if ( self::hold( $o->get_customer_id(), 35 ) === '0' ) return 'ระบบกำลังทำรายการอื่นของคุณอยู่ กรุณาลองใหม่อีกครั้ง';   // 35 s: longer than one slip check (SlipOK 30 s)
            self::forget( [ $order_id ] );
            $o = wc_get_order( $order_id );
        }
        if ( $into = self::into( $o ) ) return 'คำสั่งซื้อนี้ถูกรวมเข้ากับ ' . Orders_List_API::order_no( $into ) . ' แล้ว กรุณาชำระที่คำสั่งซื้อนั้น';
        // JaiPay reads "amount 0" as "use the order total"
        if ( ( $bill < Extra_Bill_API::FIRST && self::record( $o ) && (float) $o->get_meta( "_bill{$bill}_amount", true ) <= 0 ) || ( $bill === 2 && self::nothing_to_pay( $o ) ) ) return 'บิลนี้ไม่ต้องชำระเพิ่ม';
        return null;
    }

    private static function fail( int $status, string $code, string $message ): WP_REST_Response {
        return new WP_REST_Response( [ 'success' => false, 'code' => $code, 'message' => $message ], $status );
    }

    private static function refuse( string $message ): WP_REST_Response {
        return self::fail( 409, 'merged', $message );
    }

    private static function busy(): WP_REST_Response {
        return self::fail( 503, 'busy', 'มีรายการอื่นของลูกค้าคนนี้กำลังทำอยู่ (เช่น กำลังตรวจสลิป) กรุณาลองใหม่อีกครั้ง' );
    }

    // =========================================================================
    // Endpoints
    // =========================================================================

    /** POST /merge */
    public static function merge( WP_REST_Request $req ): WP_REST_Response {
        $b = $req->get_json_params();
        $b = is_array( $b ) ? $b : [];
        if ( empty( $b['target_id'] ) ) return self::fail( 400, 'bad_target', 'ระบุออเดอร์หลัก (target_id)' );
        if ( isset( $b['expected_net'] ) && ! is_numeric( $b['expected_net'] ) ) return self::fail( 400, 'bad_expected_net', 'expected_net ต้องเป็นตัวเลข' );

        $check = static function () use ( $b ) {   // an answer to send back, or the set that can be merged now
            $set = Merge_API::evaluate( $b );
            if ( $set instanceof WP_REST_Response ) return $set;
            return $set['ok'] ? $set : self::fail( 409, 'blocked', $set['block'] );
        };
        $set = $check();
        if ( $set instanceof WP_REST_Response ) return $set;
        $ids = array_column( $set['orders'], 'id' );

        return self::locked( wc_get_order( $set['target_id'] )->get_customer_id(), $ids, static function () use ( $check, $b ) {
            $set = $check();   // again, now that nobody else can change these orders
            if ( $set instanceof WP_REST_Response ) return $set;
            $net = round( $set['collect'] - $set['refund'], 2 );
            if ( isset( $b['expected_net'] ) && round( (float) $b['expected_net'], 2 ) !== $net ) {
                return self::fail( 409, 'changed', 'ยอดเปลี่ยนไปจากที่แสดง (ตอนนี้' . self::net_words( $set['collect'], $set['refund'] ) . ') — ตรวจยอดแล้วยืนยันอีกครั้ง' );
            }
            self::apply( $set );
            return Orders_List_API::order_response( $set['target_id'] );
        } );
    }

    /** POST /merge/{id}/unmerge */
    public static function unmerge( WP_REST_Request $req ): WP_REST_Response {
        $id = absint( $req['id'] );
        $o  = wc_get_order( $id );
        if ( ! $o instanceof WC_Order ) return self::fail( 404, 'not_found', 'ไม่พบ Order' );
        $cannot = static fn( string $why ) => self::fail( 409, 'cannot_unmerge', "ยกเลิกการรวมไม่ได้: $why" );
        if ( ( $why = self::unmerge_block( $o ) ) !== null ) return $cannot( $why );
        $ids = array_keys( (array) $o->get_meta( self::SNAPSHOT, true ) );

        return self::locked( $o->get_customer_id(), $ids, static function () use ( $id, $cannot ) {
            $o = wc_get_order( $id );
            if ( ( $why = self::unmerge_block( $o ) ) !== null ) return $cannot( $why );
            self::undo( $o );
            return Orders_List_API::order_response( $id );
        } );
    }

    /** POST /orders/{id}/refund-done — the admin has paid the refund back by hand; this only records it. */
    public static function refund_done( WP_REST_Request $req ): WP_REST_Response {
        $id = absint( $req['id'] );
        $o  = wc_get_order( $id );
        if ( ! $o instanceof WC_Order ) return self::fail( 404, 'not_found', 'ไม่พบ Order' );
        $amount = $req['amount'];
        if ( ! is_numeric( $amount ) ) return self::fail( 400, 'bad_amount', 'amount ต้องเป็นตัวเลข' );

        return self::locked( $o->get_customer_id(), [ $id ], static function () use ( $id, $amount ) {   // reads the order again: another admin may have just recorded or unmerged it
            $o   = wc_get_order( $id );
            $due = self::refund_due( $o );
            if ( $due <= 0 ) {
                return self::fail( 409, 'cannot_refund', 'บันทึกโอนคืนไม่ได้: ' . ( (string) $o->get_meta( self::REFUND_DONE, true ) !== '' ? 'บันทึกโอนคืนแล้ว' : 'ออเดอร์นี้ไม่มียอดรอโอนคืน' ) );
            }
            $baht = Order_Edit_API::baht( $due );
            if ( round( (float) $amount, 2 ) !== round( $due, 2 ) ) return self::fail( 409, 'changed', "ยอดเปลี่ยนไปจากที่แสดง (ตอนนี้โอนคืน $baht) — ตรวจยอดแล้วยืนยันอีกครั้ง" );
            $o->update_meta_data( self::REFUND_DONE, current_time( 'mysql' ) );
            self::move_to( $o, $o->get_status(), "โอนคืนลูกค้า $baht · โดย " . wp_get_current_user()->user_login );
            self::forget( [ $id ] );
            $o = wc_get_order( $id );
            if ( (string) $o->get_meta( self::REFUND_DONE, true ) === '' ) throw new RuntimeException( 'the refund is not recorded' );   // WooCommerce logs a failed save and goes on
            return Orders_List_API::order_response( $id );
        } );
    }

    private static function net_words( float $collect, float $refund ): string {
        return $collect > 0 ? 'เก็บเพิ่ม ' . Order_Edit_API::baht( $collect ) : ( $refund > 0 ? 'โอนคืน ' . Order_Edit_API::baht( $refund ) : 'ชำระครบ' );
    }

    // =========================================================================
    // All or nothing
    // =========================================================================

    /** Runs $do alone for the customer and in one transaction: a 200 is committed, anything else (an exception too) leaves no trace. */
    private static function locked( int $customer, array $ids, callable $do ): WP_REST_Response {
        global $wpdb;
        if ( self::hold( $customer, 5 ) !== '1' ) return self::busy();   // no lock = no merge
        $finished = false;
        // a fatal error ends the request here: MySQL rolls back by itself, a persistent object cache would keep the half-written orders
        register_shutdown_function( static function () use ( &$finished ) { if ( ! $finished ) wp_cache_flush(); } );
        $retries = $wpdb->reconnect_retries;
        try {
            $orders = Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders();
            $tables = [ $orders, Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_order_meta(), $wpdb->prefix . 'wc_order_operational_data', $wpdb->prefix . 'woocommerce_order_items', $wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->postmeta, $wpdb->comments, $wpdb->commentmeta ];
            $in = static fn( array $v, string $f ) => implode( ',', array_fill( 0, count( $v ), $f ) );
            $bad = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE <> "InnoDB" AND TABLE_NAME IN (' . $in( $tables, '%s' ) . ')', $tables ) );
            if ( $bad !== '0' ) return self::fail( 503, 'no_transactions', 'ฐานข้อมูลไม่รองรับการย้อนกลับ (InnoDB) จึงไม่รวมบิลให้' );

            $wpdb->reconnect_retries = 0;   // a new connection would go on outside the transaction
            // autocommit off instead of START TRANSACTION: after a deadlock MySQL has rolled back already, and what follows must not commit by itself
            $wpdb->query( 'SET autocommit = 0' );
            $wpdb->get_results( $wpdb->prepare( "SELECT id FROM $orders WHERE id IN (" . $in( $ids, '%d' ) . ') ORDER BY id FOR UPDATE', $ids ) );
            self::forget( $ids );
            $res = $do();
            if ( $res->get_status() === 200 ) {
                if ( $wpdb->query( 'COMMIT' ) === false ) throw new RuntimeException( 'COMMIT failed' );
            } else {
                $wpdb->query( 'ROLLBACK' );
            }
            self::forget( $ids );   // again: another request may have cached the old rows before the COMMIT
        } catch ( Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );
            wp_cache_flush();
            error_log( '[merge-bills] rolled back, orders ' . implode( ',', $ids ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
            $res = self::fail( 500, 'merge_failed', 'ทำรายการไม่สำเร็จ ไม่มีอะไรเปลี่ยนแปลง — ลองใหม่อีกครั้ง' );
        } finally {
            $wpdb->query( 'SET autocommit = 1' );
            $wpdb->reconnect_retries = $retries;
            $finished = true;
            self::release( $customer );
        }
        return $res;
    }

    /** Drop what WordPress / WooCommerce cached of these orders and of their items. */
    public static function forget( array $ids ): void {
        $store = WC_Data_Store::load( 'order' );
        if ( $store->has_callable( 'clear_cached_data' ) ) $store->clear_cached_data( $ids );
        foreach ( $ids as $id ) {
            clean_post_cache( $id );
            wp_cache_delete( "order-items-$id", 'orders' );
            wc_get_container()->get( Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );   // its keys are prefixed: wp_cache_delete( $id, 'orders' ) misses them
            foreach ( self::item_rows( [ $id ] )['items'] as $i ) {
                wp_cache_delete( 'item-' . $i['order_item_id'], 'order-items' );
                wp_cache_delete( $i['order_item_id'], 'order_item_meta' );
            }
        }
    }

    private static function sql( string $sql ): void {
        global $wpdb;
        if ( $wpdb->query( $sql ) === false ) throw new RuntimeException( 'SQL failed: ' . $wpdb->last_error );
    }

    private static function id_list( array $ids ): string {
        return implode( ',', array_map( 'intval', $ids ) ) ?: '0';
    }

    /** The raw rows of every item (products, fees, shipping …) of these orders and their meta. */
    private static function item_rows( array $order_ids ): array {
        global $wpdb;
        $items = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id IN (" . self::id_list( $order_ids ) . ') ORDER BY order_item_id', ARRAY_A );
        $meta  = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id IN (" . self::id_list( array_column( $items, 'order_item_id' ) ) . ') ORDER BY meta_id', ARRAY_A );
        return [ 'items' => $items, 'meta' => $meta ];
    }

    /** Everything of one order that a merge, or an edit after it, can change. */
    private static function snapshot( WC_Order $o ): array {
        $meta = [];
        foreach ( $o->get_meta_data() as $m ) if ( preg_match( self::MANAGED, $m->key ) ) $meta[] = [ $m->key, $m->value ];
        usort( $meta, static fn( $a, $b ) => $a[0] <=> $b[0] );
        return [
            'status'  => $o->get_status(),
            'totals'  => [ 'discount_total' => $o->get_discount_total(), 'discount_tax' => $o->get_discount_tax(), 'shipping_total' => $o->get_shipping_total(), 'total' => $o->get_total() ],
            'meta'    => $meta,
            'reduced' => (bool) $o->get_data_store()->get_stock_reduced( $o->get_id() ),
            'rows'    => self::item_rows( [ $o->get_id() ] ),
        ];
    }

    /** Status + history note. The status change goes through WooCommerce, so its hooks run as for any other change. */
    private static function move_to( WC_Order $o, string $status, string $note ): void {
        if ( $o->get_status() === $status ) {
            $o->save();
            $o->add_order_note( $note, false, true );
        } else {
            $o->set_status( $status, $note, true );
            $o->save();
        }
    }

    private static function set_reduced( int $id, bool $reduced ): void {
        $store = wc_get_order( $id )->get_data_store();
        if ( (bool) $store->get_stock_reduced( $id ) !== $reduced ) $store->set_stock_reduced( $id, $reduced );
    }

    // =========================================================================
    // Merge (§7.5)
    // =========================================================================

    /** $set = Merge_API::evaluate() of a set that can merge. Throws when the result is not exactly what it should be. */
    private static function apply( array $set ): void {
        global $wpdb;
        $main_id = $set['target_id'];
        $ids     = array_column( $set['orders'], 'id' );
        sort( $ids );
        $sources = array_values( array_diff( $ids, [ $main_id ] ) );
        $by      = wp_get_current_user()->user_login;
        $orders  = [];
        foreach ( $ids as $id ) $orders[ $id ] = wc_get_order( $id );
        $snapshot = array_map( [ self::class, 'snapshot' ], $orders );
        $count    = array_sum( array_map( static fn( $o ) => count( $o->get_items() ), $orders ) );
        $lines    = array_map( static fn( $o ) => self::lines( $o, Orders_List_API::money( $o )['bills'] ), $orders );
        $main     = $orders[ $main_id ];
        $old      = self::record( $main ) ?? [ 'history' => [], 'labels' => [], 'items' => [], 'fees' => [], 'offset' => 0.0 ];   // set = merged before, and that bill is settled

        // ---- bills: the merged bill takes the main order's slot, every paid bill that has no slot of its own there becomes a history line
        $slot    = $set['target_stage'] === 'B2' ? 2 : 1;
        $collect = $set['collect'];
        $history = $old['history'];
        $in_slot = null;
        foreach ( $lines[ $main_id ] as $l ) if ( $l['order_id'] === $main_id && $l['n'] === $slot ) $in_slot = $l;   // the last one: history lines of an older merge come first
        $new_bill  = $collect > 0 || ! in_array( $in_slot['state'], [ 'paid', 'offset' ], true );
        $slip_to   = 0;
        if ( $new_bill && $in_slot['state'] === 'paid' ) {
            if ( $in_slot['slip'] ) {   // its slip leaves the slot too: the next upload would replace it
                for ( $slip_to = 11; (string) $main->get_meta( "_promptpay_slip_bill$slip_to", true ) !== ''; ) $slip_to++;
                $in_slot['slip'] = [ 'order_id' => $main_id, 'bill' => $slip_to ];
            }
            $history[] = $in_slot;
        }
        $items = $old['items'];
        $fees  = array_merge( $old['fees'], array_keys( $main->get_fees() ) );
        foreach ( $sources as $id ) {
            $no = Orders_List_API::order_no( $id );
            foreach ( $lines[ $id ] as $l ) {
                if ( $l['state'] !== 'paid' ) continue;
                if ( ! str_contains( $l['label'], '(ORD-' ) ) $l['label'] .= " ($no)";
                $history[] = $l;
            }
            $from = self::record( $orders[ $id ] )['items'] ?? [];
            foreach ( $orders[ $id ]->get_items() as $iid => $i ) $items[ $iid ] = $from[ $iid ] ?? $id;
            $fees = array_merge( $fees, array_keys( $orders[ $id ]->get_fees() ) );
        }
        $labels = $old['labels'];
        if ( $new_bill && ( $collect > 0 || $slot === 1 ) ) $labels[ $slot ] = [ 'RTS' => 'Bill รวม', 'B1' => 'Bill 1 รวม · ค่าสินค้า', 'B2' => 'Bill 2 รวม · ค่าส่ง+นำเข้า' ][ $set['target_stage'] ];

        // ---- items and fees move (+ the paid RTS shipping when it goes with a pre-order, so the main order's total stays the sum of its Bill 1 bills)
        $types = $slot === 2 ? "'line_item','fee','shipping'" : "'line_item','fee'";
        self::sql( "UPDATE {$wpdb->prefix}woocommerce_order_items SET order_id = $main_id WHERE order_id IN (" . self::id_list( $sources ) . ") AND order_item_type IN ($types)" );
        self::forget( $ids );

        // ---- main order
        $main = wc_get_order( $main_id );
        if ( $set['target_stage'] === 'RTS' ) Order_Edit_API::set_shipping( $main, $set['new_shipping'] );
        if ( $slip_to ) {
            $main->update_meta_data( "_promptpay_slip_bill$slip_to", $main->get_meta( "_promptpay_slip_bill$slot", true ) );
            $main->delete_meta_data( "_promptpay_slip_bill$slot" );
        }
        if ( $new_bill ) {
            $main->update_meta_data( "_bill{$slot}_status", $collect > 0 ? 'pending' : 'paid' );
            $main->update_meta_data( "_bill{$slot}_amount", $collect );
            $main->update_meta_data( "_bill{$slot}_paid_at", '' );
            if ( $slot === 2 ) {
                $main->delete_meta_data( Order_Edit_API::B2_ADJ );   // already inside the merged amount
                $main->delete_meta_data( Order_Edit_API::B2_REASON );
                $main->delete_meta_data( Bill2_API::REWARDS );
                // an empty batch id reads as "Bill 2 not issued"
                foreach ( $sources as $id ) {
                    if ( (string) $main->get_meta( '_bill2_unit_prices_id', true ) === '' ) $main->update_meta_data( '_bill2_unit_prices_id', $orders[ $id ]->get_meta( '_bill2_unit_prices_id', true ) );
                }
            }
        }
        // the items came along, so what their Bill 2 says about the pieces does too (without it a held or refunded piece would be packed)
        $told = array_reduce( $orders, static fn( $all, $o ) => $all + ( json_decode( (string) $o->get_meta( Bill2_API::LINES, true ), true ) ?: [] ), [] );
        if ( $told ) $main->update_meta_data( Bill2_API::LINES, wp_json_encode( $told ) );
        // and so do their gifts, also on a merged bill, where the other rewards are part of the amount already
        $gifts = array_merge( ...array_values( array_map( [ Bill2_Gifts::class, 'own' ], $orders ) ) );
        if ( $gifts ) $main->update_meta_data( Bill2_API::REWARDS, wp_json_encode( [ ...array_filter( Bill2_API::rewards( $main ), static fn( $r ) => $r['type'] !== 'gift' ), ...$gifts ], JSON_UNESCAPED_UNICODE ) );
        $main->update_meta_data( self::RECORD, [
            'sources'            => $sources,
            'stage'              => $set['target_stage'],
            'slot'               => $slot,
            'status'             => $set['target_status'],
            'new_bill'           => $new_bill,
            'unpaid'             => $set['unpaid'],
            'unpaid_sum'         => $set['unpaid_sum'],
            'duplicate_shipping' => $set['duplicate_shipping'],
            'collect'            => $collect,
            'refund'             => $set['refund'],
            'offset'             => $new_bill ? ( $collect > 0 ? 0.0 : $set['unpaid_sum'] ) : $old['offset'],
            'labels'             => $labels,
            'history'            => $history,
            'items'              => $items,   // item id → the order it came from
            'fees'               => $fees,    // fee lines that are part of older bills, not of the merged one (Edit Bill leaves them alone)
            'at'                 => current_time( 'mysql' ),
            'by'                 => $by,
        ] );
        $main->delete_meta_data( self::REFUND_DONE );
        $main->update_meta_data( self::SNAPSHOT, $snapshot );
        $main->calculate_totals( false );
        $total = $main->get_total();
        self::move_to( $main, $set['target_status'], 'รวมบิลจาก ' . implode( ', ', array_map( [ 'Orders_List_API', 'order_no' ], $sources ) ) . ' · ' . self::net_words( $collect, $set['refund'] ) . " · โดย $by" );

        // "stock taken" on the order only when every item's stock was: WooCommerce then takes the missing ones once (each item has its own _reduced_stock)
        $managed = array_filter( $main->get_items(), static fn( $i ) => ( $p = $i->get_product() ) && $p->managing_stock() );
        $open    = array_filter( $managed, static fn( $i ) => ! $i->get_meta( '_reduced_stock', true ) );
        self::set_reduced( $main_id, $managed ? ! $open : $snapshot[ $main_id ]['reduced'] );

        // ---- the other orders
        foreach ( $sources as $id ) {
            $o = wc_get_order( $id );
            $o->update_meta_data( self::INTO, $main_id );
            self::move_to( $o, 'merged', 'Merged into ' . Orders_List_API::order_no( $main_id ) . " โดย $by" );
        }

        // ---- read it back: WooCommerce logs a failed save and goes on
        self::forget( $ids );
        $main = wc_get_order( $main_id );
        $rec  = self::record( $main );
        $ok   = $main->get_status() === $set['target_status'] && $rec && count( (array) $main->get_meta( self::SNAPSHOT, true ) ) === count( $ids ) && (float) $main->get_total() === (float) $total
            && ( ! $new_bill || ( (float) $main->get_meta( "_bill{$slot}_amount", true ) === $collect && $main->get_meta( "_bill{$slot}_status", true ) === ( $collect > 0 ? 'pending' : 'paid' ) ) );
        $ok = $ok && count( $main->get_items() ) === $count;
        foreach ( $sources as $id ) {
            $o  = wc_get_order( $id );
            $ok = $ok && self::into( $o ) === $main_id && ! $o->get_items();
        }
        if ( ! $ok ) throw new RuntimeException( 'the merged orders are not as written' );
    }

    // =========================================================================
    // Unmerge (§7.6)
    // =========================================================================

    private static function undo( WC_Order $main ): void {
        global $wpdb;
        $main_id = $main->get_id();
        $snaps   = (array) $main->get_meta( self::SNAPSHOT, true );
        $sources = self::record( $main )['sources'];
        $ids     = array_keys( $snaps );
        $table   = $wpdb->prefix . 'woocommerce_order_item';

        // stock an Edit Bill moved after the merge goes back; the merge itself moved none
        $diff = self::taken( self::item_rows( $ids ) );
        foreach ( $snaps as $s ) foreach ( self::taken( $s['rows'] ) as $pid => $n ) $diff[ $pid ] = ( $diff[ $pid ] ?? 0 ) - $n;
        foreach ( $diff as $pid => $n ) {
            $p = $n ? wc_get_product( $pid ) : null;
            if ( $p && $p->managing_stock() ) wc_update_product_stock( $p, abs( $n ), $n > 0 ? 'increase' : 'decrease' );
        }

        $by = wp_get_current_user()->user_login;
        foreach ( $snaps as $id => $s ) {
            $o = wc_get_order( $id );
            foreach ( $o->get_meta_data() as $m ) if ( preg_match( self::MANAGED, $m->key ) ) $o->delete_meta_data_by_mid( $m->id );
            foreach ( $s['meta'] as [ $key, $value ] ) $o->add_meta_data( $key, $value );
            $o->set_props( $s['totals'] );
            self::move_to( $o, $s['status'], $id === $main_id
                ? 'ยกเลิกการรวมบิล (' . implode( ', ', array_map( [ 'Orders_List_API', 'order_no' ], $sources ) ) . ") · โดย $by"
                : 'แยกออกจาก ' . Orders_List_API::order_no( $main_id ) . " · โดย $by" );
            self::set_reduced( $id, $s['reduced'] );
        }

        // the items exactly as they were, with their ids; last, because saving an order rewrites the rows of the items it has loaded
        self::forget( $ids );
        $now = self::item_rows( $ids );
        self::sql( "DELETE FROM {$table}meta WHERE order_item_id IN (" . self::id_list( array_column( $now['items'], 'order_item_id' ) ) . ')' );
        self::sql( "DELETE FROM {$table}s WHERE order_id IN (" . self::id_list( $ids ) . ')' );
        foreach ( $snaps as $s ) {
            foreach ( $s['rows']['items'] as $row ) if ( ! $wpdb->insert( "{$table}s", $row ) ) throw new RuntimeException( 'item not restored: ' . $wpdb->last_error );
            foreach ( $s['rows']['meta'] as $row ) if ( ! $wpdb->insert( "{$table}meta", $row ) ) throw new RuntimeException( 'item meta not restored: ' . $wpdb->last_error );
        }
        self::forget( $ids );
        foreach ( $snaps as $id => $s ) {
            if ( self::snapshot( wc_get_order( $id ) ) !== $s ) throw new RuntimeException( "order $id is not as before the merge" );
        }
    }

    /** product (variation) id → stock its item lines have taken. */
    private static function taken( array $rows ): array {
        $by = $out = [];
        foreach ( $rows['meta'] as $m ) $by[ $m['order_item_id'] ][ $m['meta_key'] ] = $m['meta_value'];
        foreach ( $by as $i ) {
            $pid = (int) ( $i['_variation_id'] ?? 0 ) ?: (int) ( $i['_product_id'] ?? 0 );
            if ( $pid && ! empty( $i['_reduced_stock'] ) ) $out[ $pid ] = ( $out[ $pid ] ?? 0 ) + (int) $i['_reduced_stock'];
        }
        return $out;
    }
}

Merge_Write_API::init();
