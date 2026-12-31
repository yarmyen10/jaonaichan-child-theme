<?php
/**
 * Extra Thai bill, "บิลไทยเพิ่มเติม (รอบ N)" (Trello "Bill 2 Redesign"): held pieces that arrived in a later round, billed on the order they were bought in.
 * Bill 1, Bill 2 and _bill2_lines of that order are never written: they may be paid. Bill2_API works the bills out, issues and recalls them; this file keeps them, takes the slips and says what is left to pack.
 *
 * Stored on the order, one meta per bill so that writing one never rewrites a paid one: _jn_thbill_101, _jn_thbill_102 … (Merge Bills keeps old slips under 11+). _jn_thbill_last = the last number used; a recalled number is not used again.
 *   { round (category id it was issued in), label ("26"), from ("25" = the round it was held in), status pending|submitted|paid|no-payment, amount, published_at (ISO UTC), paid_at, sent_at (site time) | null,
 *     lines: item id → { ship, hold (still held when it was issued: tells the customer, claims nothing), refund, reason, price of a refunded piece, china, import, extraItems, extraShipping (line totals), paid? (as in Bill2_Carry) },
 *     gifts?: gifts of earlier orders that go with it (Bill2_Gifts),
 *     base?: item id → barcodes that belong to the parcels sent before it: what comes on top of them is packed for this bill }
 *   Pieces still held of an item = Bill2_API::holds_of() − ship − refund on its extra bills. Never stored, so a recall gives them back by itself.
 *
 *   POST /wp-json/jaonaichan/v1/orders/{id}/extra-bill/{n} { action: paid | reject }   the admin looked at the slip → the GET /orders/{id} shape; 404 / 409 + message
 *   Slip: JaiPay's AJAX action with bill >= 101 ends in slip() (bill-meta.php) and never reaches JaiPay, which knows bill 1 and 2 only.
 *
 * The order status follows only once: "Bill 1 paid" (everything was held) goes to paid-2 when an extra bill with pieces is paid. An order that is already on its way keeps its status; Pack Order finds it by pack_state().
 */
defined( 'ABSPATH' ) || exit;

class Extra_Bill_API {

    const KEY   = '_jn_thbill_';
    const LAST  = '_jn_thbill_last';
    const FIRST = 101;
    const GONE  = [ 'tracked', 'wait-shipping', 'shipped', 'completed' ];   // the first parcel has left
    const RECALL_FIRST = 'ออเดอร์นี้มีบิลไทยเพิ่มเติม (ของค้างจากรอบก่อน) — ทำรายการนี้ไม่ได้ ต้องดึงบิลเพิ่มเติมกลับก่อน (บิลที่จ่ายแล้วดึงกลับไม่ได้)';
    const RECALL_CARRY = 'บิล 2 ของออเดอร์นี้มีของค้างจากรอบก่อนรวมอยู่ — ทำรายการนี้ไม่ได้ ต้องดึงบิล 2 กลับก่อน (บิลที่จ่ายแล้วดึงกลับไม่ได้)';

    public static function init(): void {
        add_action( 'rest_api_init', static function () {
            register_rest_route( 'jaonaichan/v1', '/orders/(?P<id>\d+)/extra-bill/(?P<n>\d+)', [   // starts like the other order writes: Merge_Write_API::guard() takes the customer's lock for that
                'methods'             => 'POST',
                'callback'            => [ self::class, 'review' ],
                'permission_callback' => 'Auth_API::is_admin',
                'args'                => [ 'action' => [ 'required' => true, 'type' => 'string', 'enum' => [ 'paid', 'reject' ] ] ],
            ] );
        } );
        add_action( 'woocommerce_order_status_changed', static function ( $id, $from, $to ) {
            $o = in_array( $to, self::GONE, true ) && ! in_array( $from, self::GONE, true ) ? wc_get_order( $id ) : null;
            if ( $o ) self::leave( $o );
        }, 20, 3 );
    }

    // =========================================================================
    // Reading
    // =========================================================================

    /** number => bill, in the order they were issued. */
    public static function all( WC_Order $o ): array {
        $out = [];
        for ( $n = self::FIRST, $last = (int) $o->get_meta( self::LAST, true ); $n <= $last; $n++ ) {
            $b = json_decode( (string) $o->get_meta( self::KEY . $n, true ), true );
            if ( is_array( $b ) ) $out[ $n ] = $b;
        }
        return $out;
    }

    /**
     * Two orders hang together by held pieces that are billed: [ why, in short, why and what to do first ], null = nothing does. Such an order is not cancelled, merged, unmerged or taken back before Bill 2:
     * the other bill was made of what this one says. (Bill2_Carry: the pieces are on the bill of another order, or this bill has those of another order.)
     */
    public static function tied( WC_Order $o ): ?array {
        if ( Refunds_API::fixed( $o ) ) return [ 'บันทึกโอนคืนลูกค้าแล้ว', Refunds_API::STOP ];
        if ( Bill2_After::all( $o ) ) return [ 'มีการคืนเงินหรือค้างส่งหลังจ่ายบิลไทยแล้ว', Bill2_After::UNDO_FIRST ];
        if ( self::all( $o ) ) return [ 'มีบิลไทยเพิ่มเติมแล้ว', self::RECALL_FIRST ];
        if ( Bill2_Carry::claimed( $o ) ) return [ 'บิล 2 มีของค้างจากรอบก่อนรวมอยู่', self::RECALL_CARRY ];
        if ( Bill2_Gifts::taken( $o ) ) return [ 'บิล 2 มีของรางวัลจากรอบก่อนรวมอยู่', str_replace( 'ของค้าง', 'ของรางวัล', self::RECALL_CARRY ) ];
        $on = Bill2_Carry::on( $o );
        $no = $on ? Orders_List_API::order_no( $on->get_id() ) : '';
        $gift = $on ? null : Bill2_Gifts::on( $o );
        if ( $gift ) {   // on an extra bill of this order it did not get here
            $no = Orders_List_API::order_no( $gift[0]->get_id() ) . ( $gift[1] ? ' (บิลไทยเพิ่มเติม)' : '' );
            return [ "ของรางวัลอยู่ในบิลของ $no แล้ว", "ของรางวัลของออเดอร์นี้อยู่ในบิลของ $no แล้ว — ทำรายการนี้ไม่ได้ ต้องดึงบิลนั้นกลับก่อน (บิลที่จ่ายแล้วดึงกลับไม่ได้)" ];
        }
        return $on ? [ "ของค้างอยู่ในบิล 2 ของ $no แล้ว", "ของค้างของออเดอร์นี้อยู่ในบิล 2 ของ $no แล้ว — ทำรายการนี้ไม่ได้ ต้องดึงบิลนั้นกลับก่อน (บิลที่จ่ายแล้วดึงกลับไม่ได้)" ] : null;
    }

    public static function settled( array $b ): bool {
        return in_array( $b['status'], [ 'paid', Bill2_API::NO_PAYMENT ], true );
    }

    public static function pieces( array $b, string $part ): int {
        return (int) array_sum( array_column( $b['lines'], $part ) );
    }

    public static function name( array $b ): string {
        return "บิลไทยเพิ่มเติม (รอบ {$b['label']})";
    }

    /** The bills as Orders_List_API::money(), the drawer and the customer's list read them. */
    public static function brief( WC_Order $o ): array {
        $out = [];
        foreach ( self::all( $o ) as $n => $b ) {
            $out[] = [ 'n' => $n, 'name' => self::name( $b ), 'from' => $b['from'], 'state' => $b['status'] === 'submitted' ? 'verify' : $b['status'], 'amount' => (float) $b['amount'], 'paid_at' => $b['paid_at'], 'published_at' => $b['published_at'],
                'sent_at' => $b['sent_at'], 'ship' => self::pieces( $b, 'ship' ), 'refund' => self::pieces( $b, 'refund' ), 'recalled' => ! $b['lines'], 'gifts' => $b['gifts'] ?? [],
                'slip' => (string) $o->get_meta( "_promptpay_slip_bill$n", true ) !== '' ];
        }
        return $out;
    }

    /** The customer still has to pay one, or its slip is being checked. */
    public static function open( WC_Order $o ): ?array {
        foreach ( $o->get_status() === 'cancelled' ? [] : self::brief( $o ) as $b ) if ( in_array( $b['state'], [ 'pending', 'verify' ], true ) ) return $b;
        return null;
    }

    // =========================================================================
    // Packing
    // =========================================================================

    public static function packed( WC_Order $o ): array {
        return array_map( static fn( $i ) => count( (array) ( $i->get_meta( '_packed_barcodes', true ) ?: [] ) ), $o->get_items() );
    }

    private static function unsent( WC_Order $o ): array {
        return array_filter( self::all( $o ), static fn( $b ) => self::settled( $b ) && ! $b['sent_at'] && self::pieces( $b, 'ship' ) );
    }

    /**
     * Bill2_API::to_pack() of an order that has extra bills; $ship = item id => pieces Bill 2 ships. Nothing is packed before Bill 2 is settled, however early an extra bill is paid.
     * Once the first parcel has left, what was scanned counts as gone (the order may have been moved on by hand without a scan) and only the extra pieces come on top.
     */
    public static function to_pack( WC_Order $o, array $ship ): array {
        $status = $o->get_status();
        if ( ! in_array( Orders_List_API::bill_state( $o, 2, $status, false ), [ 'paid', Bill2_API::NO_PAYMENT ], true ) ) return array_map( static fn() => 0, $ship );
        if ( in_array( $status, self::GONE, true ) ) {
            $packed = self::packed( $o );
            $unsent = self::unsent( $o );
            $base   = reset( $unsent )['base'] ?? [];
            foreach ( $ship as $id => $n ) $ship[ $id ] = max( $packed[ $id ], ( $base[ $id ] ?? $packed[ $id ] ) + self::of( $unsent, $id ) );
            return $ship;
        }
        return self::with( $o, $ship, array_filter( self::all( $o ), [ self::class, 'settled' ] ) );
    }

    private static function with( WC_Order $o, array $ship, array $bills ): array {
        foreach ( $o->get_items() as $id => $item ) $ship[ $id ] = min( (int) $item->get_quantity(), $ship[ $id ] + self::of( $bills, $id ) );
        return $ship;
    }

    private static function of( array $bills, int $item ): int {
        return array_sum( array_map( static fn( $b ) => $b['lines'][ $item ]['ship'] ?? 0, $bills ) );
    }

    /** What Pack Order has to do for the extra bills: 'pack' = pieces to scan · 'track' = all scanned, no tracking number yet · null = nothing (the order status alone says where it is). */
    public static function pack_state( WC_Order $o ): ?string {
        if ( in_array( $o->get_status(), [ 'cancelled', 'merged' ], true ) || ! self::unsent( $o ) ) return null;
        $goal = Bill2_API::to_pack( $o );
        if ( ! array_sum( $goal ) ) return null;   // Bill 2 is not paid yet
        foreach ( self::packed( $o ) as $id => $n ) if ( $n < $goal[ $id ] ) return 'pack';
        $boxed = Bill2_Carry::packed( $o );
        foreach ( Bill2_Carry::to_pack( $o ) as $id => $l ) if ( count( $boxed[ $id ] ?? [] ) < $l['ship'] ) return 'pack';
        return 'track';   // its gifts are in: the last piece is not taken without them
    }

    /** Since when the oldest unsent extra bill waits: paid, or issued with nothing to pay. */
    public static function pack_since( WC_Order $o ): ?string {
        $unsent = self::unsent( $o );
        $b      = reset( $unsent );
        return $b ? ( $b['paid_at'] ?: $b['published_at'] ) : null;
    }

    /**
     * Orders of the pack queue that their status does not bring there.
     * shortcut: reads every order that ever had an extra bill, fine up to some hundreds; then keep a flag on the order.
     */
    public static function pack_queue( array $args ): array {
        $orders = wc_get_orders( [ 'type' => 'shop_order', 'limit' => -1, 'meta_query' => [ [ 'key' => self::LAST, 'compare' => 'EXISTS' ] ] ] + array_diff_key( $args, [ 'meta_key' => 1, 'meta_value' => 1 ] ) );
        return array_values( array_filter( $orders, static fn( $o ) => self::pack_state( $o ) !== null ) );
    }

    /**
     * The first parcel leaves: a tracking number was entered, or somebody moved the order on by hand. The extra bills went with it when all their pieces are scanned, or when nobody scanned anything on this order.
     * Otherwise they stay in the queue, on top of what was scanned for the others.
     */
    private static function leave( WC_Order $o ): void {
        $unsent = self::unsent( $o );
        if ( ! $unsent ) return;
        $packed = self::packed( $o );
        $others = self::with( $o, Bill2_API::ships_of( $o ), array_filter( self::all( $o ), static fn( $b ) => $b['sent_at'] ) );
        $all    = self::with( $o, $others, $unsent );
        $short  = array_filter( $packed, static fn( $n, $id ) => $n < $all[ $id ], ARRAY_FILTER_USE_BOTH );
        if ( ! $short || ! array_sum( $packed ) ) { self::sent( $o ); return; }
        $base = [];
        foreach ( $packed as $id => $n ) $base[ $id ] = min( $n, $others[ $id ] );
        foreach ( $unsent as $n => $b ) $o->update_meta_data( self::KEY . $n, self::json( [ 'base' => $base ] + $b ) );
        $o->save();
    }

    /** Everything settled has left. */
    public static function sent( WC_Order $o ): void {
        $unsent = self::unsent( $o );
        foreach ( $unsent as $n => $b ) $o->update_meta_data( self::KEY . $n, self::json( [ 'sent_at' => current_time( 'mysql' ) ] + $b ) );
        if ( $unsent ) $o->save();
    }

    /** Nothing changes or takes back this bill any more. */
    public static function frozen( WC_Order $o, int $n, array $b ): bool {
        if ( ! in_array( $b['status'], [ 'pending', Bill2_API::NO_PAYMENT ], true ) || $b['sent_at'] || (string) $o->get_meta( "_promptpay_slip_bill$n", true ) !== '' || Refunds_API::sent( $o, "bill$n" ) ) return true;
        if ( ! self::settled( $b ) ) return false;
        foreach ( Bill2_Gifts::packed( $o ) as $key ) if ( str_starts_with( $key, "$n-" ) ) return true;
        $told = Bill2_API::ships_of( $o );   // of a bill with nothing to pay: is one of its pieces packed?
        foreach ( self::packed( $o ) as $id => $packed ) if ( ( $b['lines'][ $id ]['ship'] ?? 0 ) && $packed > ( $b['base'][ $id ] ?? $told[ $id ] ) ) return true;
        return false;
    }

    // =========================================================================
    // What an order refuses when held pieces tie it to another bill — part of Merge_Write_API::guard()
    // =========================================================================

    public static function refusal( WC_Order $o, string $route, WP_REST_Request $req, string $set ): ?string {
        // pieces were refunded or held back because Bill 2 is paid: nothing opens it again, JaiPay's slip routes with it
        if ( ( (int) ( $req['bill_number'] ?? $req['bill'] ?? 0 ) === 2 || in_array( $set, [ 'pending-payment-2', 'wait-verify-2' ], true ) ) && Bill2_After::all( $o ) ) return Bill2_After::UNDO_FIRST;
        if ( str_starts_with( $route, '/jaonaichan/' ) || str_starts_with( $route, '/bigboss-auth/' ) ) {
            // what the shop owes is read from the bills: the order cannot go, and Bill 2 only by a recall
            if ( $req->get_method() === 'DELETE' && Refunds_API::items( $o ) ) return 'ออเดอร์นี้มียอดคืนเงินลูกค้า (รอโอนหรือโอนแล้ว) — ลบไม่ได้';
            if ( ( str_ends_with( $route, '/items' ) || ( in_array( $set, [ 'waiting-transfer', 'pending-payment-1', 'wait-verify-1', 'paid-1', 'pending', 'checkout-draft' ], true ) && $o->get_status() !== 'cancelled' ) ) && Bill2_API::owes( $o ) && ! Refunds_API::fixed( $o ) ) return 'บิล 2 ของออเดอร์นี้มียอดรอโอนคืนลูกค้า — ถอยสถานะหรือแก้รายการสินค้าไม่ได้ ต้องดึงบิลกลับที่หน้า Bill 2 Unit Prices ก่อน';
            $back = in_array( $o->get_status(), PO_API::NOT_ORDERED, true ) && ( str_ends_with( $route, '/restore' ) || ( $set !== '' && ! in_array( $set, PO_API::NOT_ORDERED, true ) ) );
            if ( $back && ( Bill2_Carry::retaken( $o ) || Bill2_Gifts::retaken( $o ) ) ) return 'ของค้างหรือของรางวัลจากรอบก่อนในบิล 2 ของออเดอร์นี้ไปอยู่ในบิลอื่นแล้ว — นำออเดอร์กลับมาไม่ได้ ต้องดึงบิลนั้นกลับก่อน (บิลที่จ่ายแล้วดึงกลับไม่ได้)';
            $stop = str_ends_with( $route, '/cancel' ) || str_ends_with( $route, '/items' )
                || ( $req->get_method() === 'DELETE' )
                || in_array( $set, [ 'cancelled', 'refunded', 'failed', 'waiting-transfer', 'pending-payment-1', 'wait-verify-1', 'paid-1', 'pending', 'on-hold', 'checkout-draft' ], true )   // before Bill 2: its lines say what the extra bills are made of
                || ( isset( $req['bill_number'] ) && ( isset( $req['amount'] ) || isset( $req['unit_prices'] ) || isset( $req['unit_prices_id'] ) || $req['status'] === 'draft' ) );
            return $stop ? self::tied( $o )[1] ?? null : null;
        }
        // JaiPay's own routes would write _bill101_* or delete a slip that review() has to settle
        return (int) ( $req['bill'] ?? 0 ) >= self::FIRST ? 'บิลไทยเพิ่มเติมตรวจสลิปได้จากหน้ารายละเอียดออเดอร์เท่านั้น' : null;
    }

    // =========================================================================
    // Writing — always under the customer's lock
    // =========================================================================

    private static function json( array $b ): string {
        return wp_json_encode( $b, JSON_UNESCAPED_UNICODE );
    }

    public static function next( WC_Order $o ): int {
        return max( self::FIRST - 1, (int) $o->get_meta( self::LAST, true ) ) + 1;
    }

    /** null = take it away. WC_Order::save() logs an error instead of throwing it, so the order is read again before the bill counts as written. */
    public static function put( WC_Order $o, int $n, ?array $b ): WC_Order {
        if ( $b && self::settled( $b ) && ! isset( $b['base'] ) && in_array( $o->get_status(), self::GONE, true ) ) $b['base'] = self::packed( $o );
        if ( $b ) $o->update_meta_data( self::KEY . $n, self::json( $b ) );
        else $o->delete_meta_data( self::KEY . $n );
        if ( $n >= self::next( $o ) ) $o->update_meta_data( self::LAST, $n );
        $o->save();
        Merge_Write_API::forget( [ $o->get_id() ] );
        $o = wc_get_order( $o->get_id() );
        if ( (string) $o->get_meta( self::KEY . $n, true ) !== ( $b ? self::json( $b ) : '' ) ) throw new RuntimeException( "extra bill $n: order {$o->get_id()} was not saved" );
        return $o;
    }

    /** The money is in. $note goes to the order's history. */
    private static function pay( WC_Order $o, int $n, array $b, string $note ): void {
        $o = self::put( $o, $n, [ 'status' => 'paid', 'paid_at' => current_time( 'mysql' ) ] + $b );
        if ( self::pieces( $b, 'ship' ) && $o->get_status() === 'paid-1' ) $o->update_status( 'paid-2', $note );   // everything was held until now
        else $o->add_order_note( $note );
    }

    // =========================================================================
    // Slip
    // =========================================================================

    /** Ends the request, whatever $n is. The checks are JaiPay's own (class-ajax.php, ajax-guard.php), which this request does not reach; the caller holds the customer's lock. */
    public static function slip( int $order_id, int $n ): void {
        check_ajax_referer( 'promptpay_upload_slip', 'nonce' );
        $no = static fn( string $message, int $status = 200 ) => wp_send_json_error( [ 'message' => $message ], $status );
        $o  = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $o instanceof WC_Order ) $no( 'ไม่พบคำสั่งซื้อ', 403 );
        $user = get_current_user_id();
        if ( ! ( $user > 0 && (int) $o->get_customer_id() === $user ) && ! current_user_can( 'manage_options' ) ) $no( 'ไม่มีสิทธิ์ส่งสลิปของคำสั่งซื้อนี้', 403 );
        $b = self::all( $o )[ $n ] ?? null;
        if ( ! $b ) $no( 'ไม่พบบิลนี้ ร้านอาจดึงบิลกลับไปแก้ไข กรุณารีเฟรชหน้านี้', 403 );
        if ( ! in_array( $b['status'], [ 'pending', 'submitted' ], true ) || $b['amount'] <= 0 ) $no( 'บิลนี้ไม่ได้อยู่ในสถานะรอชำระ', 403 );
        if ( empty( $_FILES['slip']['tmp_name'] ) || ! is_string( $_FILES['slip']['tmp_name'] ) ) $no( 'ไม่พบไฟล์สลิป' );
        if ( ! class_exists( 'JaiPay_Slip_Verify' ) ) $no( 'ระบบรับสลิปปิดอยู่ชั่วคราว กรุณาติดต่อแอดมิน', 503 );

        $file = $_FILES['slip']['tmp_name'];
        $mock = defined( 'WP_DEBUG' ) && WP_DEBUG && isset( $_POST['mock_result'] ) ? filter_var( $_POST['mock_result'], FILTER_VALIDATE_BOOLEAN ) : null;
        $hash = '';
        if ( $mock === null ) {
            if ( JaiPay_Slip_Verify::is_rate_limited( $order_id ) ) $no( 'อัปโหลดสลิปบ่อยเกินไป กรุณารอสักครู่' );
            $hash = md5_file( $file ) ?: '';
            if ( $hash && JaiPay_Slip_Verify::is_duplicate_slip( $hash ) ) $no( 'สลิปนี้ถูกใช้ไปแล้ว' );
        }

        $result = ( new JaiPay_Slip_Verify() )->verify( $file, (float) $b['amount'], $mock, $order_id, $n );
        $kept   = JaiPay_Slip_Verify::save_slip_file( $file, $order_id, $n );   // in every case, so that the admin can look at it
        if ( ! $kept && ! $result['success'] ) $no( 'บันทึกรูปสลิปไม่สำเร็จ กรุณาส่งใหม่อีกครั้ง', 500 );
        if ( $result['success'] && $hash ) JaiPay_Slip_Verify::mark_slip_used( $hash );

        // The check took seconds. The lock keeps recall away from it, but not where the database has no locks: look again, and never lose a payment.
        Merge_Write_API::forget( [ $order_id ] );
        $o    = wc_get_order( $order_id );
        $now  = self::all( $o )[ $n ] ?? null;
        $same = $now === $b;
        $name = self::name( $b );
        try {
            if ( $same && $result['success'] ) {
                self::pay( $o, $n, $b, trim( "ตรวจสอบสลิป{$name}ผ่าน " . ( $result['note'] ?? '' ) ) );
                wp_send_json_success( [ 'verify' => true, 'message' => $result['message'], 'redirect' => wc_get_endpoint_url( 'order-received', $order_id, wc_get_checkout_url() ) ] );
            }
            if ( ! $now || ! self::settled( $now ) ) {
                self::put( $o, $n, [ 'status' => 'submitted' ] + ( $now ?? [ 'lines' => [], 'gifts' => [] ] + $b ) );   // taken back meanwhile: kept without its pieces and gifts (they may be on another bill by now), for the admin to decide about the money
            }
            wc_get_order( $order_id )->add_order_note( "รอเจ้าหน้าที่ตรวจสอบสลิป$name (" . trim( ( $same ? '' : 'บิลถูกแก้ไขหรือดึงกลับระหว่างตรวจสลิป ยอดตอนส่ง ' . Order_Edit_API::baht( (float) $b['amount'] ) . ' · ' ) . $result['message'] . ' ' . ( $result['provider'] ?? '' ) ) . ')' );
        } catch ( RuntimeException $e ) {
            error_log( $e->getMessage() );
            $no( 'บันทึกผลไม่สำเร็จ ร้านได้รับรูปสลิปแล้ว กรุณาติดต่อแอดมิน', 500 );
        }
        if ( ! empty( $result['manual'] ) || $result['success'] ) wp_send_json_success( [ 'verify' => false, 'message' => 'รอเจ้าหน้าที่ตรวจสอบสลิป' ] );
        wp_send_json_error( [ 'verify' => false, 'message' => $result['message'] ] );
    }

    /** POST /orders/{id}/extra-bill/{n} */
    public static function review( WP_REST_Request $r ): WP_REST_Response {
        $id = (int) $r->get_url_params()['id'];
        $n  = (int) $r->get_url_params()['n'];
        $no = static fn( int $status, string $message ) => new WP_REST_Response( [ 'success' => false, 'message' => $message ], $status );
        $o  = wc_get_order( $id );
        $b  = $o instanceof WC_Order ? self::all( $o )[ $n ] ?? null : null;
        if ( ! $b ) return $no( 404, 'ไม่พบบิลนี้ (อาจถูกดึงกลับไปแล้ว)' );
        $by = ' · โดย ' . wp_get_current_user()->user_login;
        try {
            if ( $r['action'] === 'paid' ) {
                if ( ! in_array( $b['status'], [ 'pending', 'submitted' ], true ) ) return $no( 409, 'บิลนี้ชำระแล้วหรือไม่มียอดต้องชำระ' );
                self::pay( $o, $n, $b, 'ยืนยันรับเงิน' . self::name( $b ) . ' ' . Order_Edit_API::baht( (float) $b['amount'] ) . $by );
            } else {
                if ( $b['status'] !== 'submitted' ) return $no( 409, 'บิลนี้ไม่มีสลิปรอตรวจสอบ' );
                $file = (string) $o->get_meta( "_promptpay_slip_bill$n", true );
                $o->delete_meta_data( "_promptpay_slip_bill$n" );
                $o = self::put( $o, $n, $b['lines'] ? [ 'status' => 'pending' ] + $b : null );   // no lines = the bill itself was taken back while the slip was checked
                if ( $file !== '' ) wp_delete_file( wp_upload_dir()['basedir'] . '/' . $file );
                $o->add_order_note( 'สลิป' . self::name( $b ) . 'ไม่ผ่าน ให้ลูกค้าส่งใหม่' . $by );
            }
        } catch ( RuntimeException $e ) {
            error_log( $e->getMessage() );
            return $no( 500, 'บันทึกไม่สำเร็จ กรุณาลองใหม่' );
        }
        Merge_Write_API::forget( [ $id ] );
        return Orders_List_API::order_response( $id );
    }
}

Extra_Bill_API::init();
