<?php
/**
 * Pieces refunded or held back after Bill 2 was paid (Trello "Bill 2 Redesign", business-rules §7): the shop cannot send a piece the customer has paid everything for, or not yet.
 * The bill stays as it was paid (_bill2_lines, _bill2_amount, the status fields). What came after it is a record of its own; Bill2_API::ships_of() takes it off what is packed, while lines_of() still says what was billed,
 * so the Purchase Order never gives the piece to somebody else. A held piece goes the way of those the bill itself holds back (Bill2_API::holds_of()): a later round bills it, without the fees that are paid already.
 *
 *   _jn_bill2_after  item id → { refund (pieces), hold (pieces, not there in records from before it), reason (of the refund, or ""), each (baht back per piece, as it was when it was saved), user, at (ISO UTC) }. Not there = neither.
 *   each = price in Bill 1 before any discount + china, import and Extra Shipping of the paid bill per shipped piece + Extra Items. No Thai shipping; discounts and what Edit Bill adjusted are not taken off.
 *
 *   POST /wp-json/jaonaichan/v1/orders/{id}/after-refund { lines: { item id: { refund: pieces in all, 0 = undo, seen: what the page showed, reason: out|damaged|short, and both or neither of hold: pieces in all, 0 = undo, seenHold } } }   all of them or none, at once
 *       without hold (a page from before it) the held pieces stay as they are
 *     → { success, amount: what the shop owes for this order } · 400 invalid_input · 404 not_found
 *       409 transferred (less than what the customer was sent already, Refunds_API) / changed (seen or seenHold is not what it is now) / not_refundable (not paid, sent already, merged, from the page before) / over (both together are more than what is not packed yet) / hold_used (a later bill has the piece) / gift_packed / gifts_moved · 503 pack_busy · 500 save_failed
 */
defined( 'ABSPATH' ) || exit;

class Bill2_After {

    const KEY        = '_jn_bill2_after';
    const OPEN       = [ 'paid-2', 'packed', 'wait-tracking', 'pending-refund' ];   // the parcel is still in the shop, or there is none
    const UNDO_FIRST = 'ออเดอร์นี้มีการคืนเงินหรือค้างส่งหลังจ่ายบิลไทย — ทำรายการนี้ไม่ได้ ต้องยกเลิกการคืนเงินหรือค้างส่งที่หน้า Bill 2 Unit Prices ก่อน (ส่งของแล้วยกเลิกไม่ได้)';

    public static function init(): void {
        add_action( 'rest_api_init', static function () {
            register_rest_route( 'jaonaichan/v1', '/orders/(?P<id>\d+)/after-refund', [   // starts like the other order writes: Merge_Write_API::guard() takes the customer's lock for that
                'methods'             => 'POST',
                'callback'            => [ self::class, 'save' ],
                'permission_callback' => 'Auth_API::is_admin',
            ] );
        } );
    }

    // =========================================================================
    // Reading
    // =========================================================================

    public static function all( WC_Order $o ): array {
        return json_decode( (string) $o->get_meta( self::KEY, true ), true ) ?: [];
    }

    /** What the shop owes for the refunded ones. */
    public static function amount( WC_Order $o ): float {
        return self::sum( self::all( $o ) );
    }

    private static function sum( array $all ): float {
        return round( array_sum( array_map( static fn( $l ) => $l['each'] * $l['refund'], $all ) ), 2 );
    }

    /** Whether pieces of this order can be refunded or held back, or that undone. */
    public static function open( WC_Order $o ): bool {
        $is = Bill2_API::standing( $o, 0 );
        return in_array( $o->get_status(), self::OPEN, true ) && in_array( $is['state'], [ 'paid', 'packed' ], true ) && ! $is['merged'] && (string) $o->get_meta( Bill2_API::LINES, true ) !== '';
    }

    /** Item id → { refund, hold, reason, each, max = pieces that can be refunded and held back in all, together } of the items that have some or can. */
    public static function lines( WC_Order $o ): array {
        $all    = self::all( $o );
        $open   = self::open( $o );
        $packed = $open ? Extra_Bill_API::packed( $o ) : [];
        $out    = [];
        foreach ( Bill2_API::lines_of( $o ) as $id => $l ) {
            $n    = $all[ $id ]['refund'] ?? 0;
            $hold = $all[ $id ]['hold'] ?? 0;
            $max  = $open ? max( $n + $hold, $l['ship'] - $packed[ $id ] ) : $n + $hold;
            if ( $max > 0 ) $out[ $id ] = [ 'refund' => $n, 'hold' => $hold, 'reason' => $all[ $id ]['reason'] ?? '', 'each' => (float) ( $all[ $id ]['each'] ?? self::each( $o, $o->get_item( $id ), $l['ship'] ) ), 'max' => $max ];
        }
        return $out;
    }

    /** Everything that was to be sent is refunded or held back: there is nothing to pack. While something is held the order keeps its status. */
    public static function nothing_left( WC_Order $o ): bool {
        return self::all( $o ) && ! array_sum( Bill2_API::to_pack( $o ) ) && ! Bill2_Carry::to_pack( $o );
    }

    /** What the customer paid for one piece. Only _bill2_unit_prices is stored per piece, the others are of all shipped ones. */
    private static function each( WC_Order $o, WC_Order_Item_Product $item, int $ship ): float {
        $paid = static fn( string $key ) => (float) ( json_decode( (string) $o->get_meta( $key, true ), true )[ $item->get_id() ] ?? 0 );
        return round( Bill2_API::satang( $item ) / 100 + ( $paid( '_bill2_china_shipping' ) + $paid( '_bill2_import_fee' ) + $paid( '_bill2_extra_shipping' ) ) / $ship + $paid( '_bill2_unit_prices' ), 2 );
    }

    // =========================================================================
    // Writing
    // =========================================================================

    private static function no( int $status, string $code, string $message ): WP_REST_Response {
        return new WP_REST_Response( [ 'success' => false, 'code' => $code, 'message' => $message ], $status );
    }

    public static function save( WP_REST_Request $r ): WP_REST_Response {
        global $wpdb;
        $id    = (int) $r->get_url_params()['id'];
        $lines = $r['lines'];
        $whole = static fn( $n ) => is_int( $n ) && $n >= 0 && $n <= Bill2_API::MAX;
        $bad   = ! is_array( $lines ) || ! $lines;
        foreach ( $bad ? [] : $lines as $item => $l ) {
            $bad = $bad || ! is_int( $item ) || ! is_array( $l ) || ! $whole( $l['refund'] ?? null ) || ! $whole( $l['seen'] ?? null ) || ( ( isset( $l['hold'] ) || isset( $l['seenHold'] ) ) && ( ! $whole( $l['hold'] ?? null ) || ! $whole( $l['seenHold'] ?? null ) ) ) || ( $l['refund'] && ! ( is_string( $l['reason'] ?? null ) && isset( Bill2_API::REASONS[ $l['reason'] ] ) ) );
        }
        if ( $bad ) return self::no( 400, 'invalid_input', 'จำนวนที่คืนเงินหรือค้างส่งต้องเป็นจำนวนเต็ม และการคืนเงินต้องเลือกเหตุผล' );
        if ( ! wc_get_order( $id ) instanceof WC_Order ) return self::no( 404, 'not_found', 'ไม่พบออเดอร์นี้' );

        $lock = "jn_pack_$id";   // Barcode_Pack_API::confirm_pack(): a piece is packed, refunded or held back, only one of them
        $got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
        if ( $got === '0' ) return self::no( 503, 'pack_busy', 'ออเดอร์นี้กำลังถูกแพ็คอยู่ กรุณาลองใหม่' );
        try {
            return self::save_locked( $id, $lines );
        } finally {
            Merge_Write_API::forget( [ $id ] );   // the cache may hold what a ROLLBACK took back
            if ( $got !== null ) $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    private static function save_locked( int $id, array $lines ): WP_REST_Response {
        Merge_Write_API::forget( [ $id ] );
        $o = wc_get_order( $id );
        if ( ! self::open( $o ) ) return self::no( 409, 'not_refundable', 'ออเดอร์นี้คืนเงินหรือตั้งค้างส่งหลังจ่ายบิลไทยไม่ได้ (ยังไม่จ่าย ส่งของแล้ว เป็นบิลรวม หรือเป็นบิลจากหน้าเดิม)' );
        $now  = self::lines( $o );
        $told = Bill2_API::lines_of( $o );
        $old  = $new = self::all( $o );
        $said = [ 'refund' => [], 'hold' => [] ];
        foreach ( $lines as $item => $l ) {
            $is = $now[ $item ] ?? [ 'refund' => 0, 'hold' => 0, 'reason' => '', 'max' => 0 ];
            $l += [ 'hold' => $is['hold'], 'seenHold' => $is['hold'] ];
            if ( ! isset( $told[ $item ] ) || $l['seen'] !== $is['refund'] || $l['seenHold'] !== $is['hold'] ) return self::no( 409, 'changed', 'จำนวนที่คืนเงินหรือค้างส่งของออเดอร์นี้เปลี่ยนไปแล้ว ยังไม่ได้บันทึก กรุณาตรวจค่าล่าสุดแล้วลองใหม่' );
            if ( $l['refund'] + $l['hold'] > $is['max'] ) return self::no( 409, 'over', "คืนเงินและค้างส่งรวมกันได้ไม่เกิน {$is['max']} ชิ้น (ชิ้นที่แพ็คแล้วทำไม่ได้)" );
            if ( $l['hold'] < $is['hold'] && $l['hold'] < Bill2_Carry::fees_used( $o, $item ) ) return self::no( 409, 'hold_used', 'ชิ้นที่ค้างส่งอยู่ในบิลของรอบถัดไปแล้ว ยกเลิกหรือลดจำนวนไม่ได้ ต้องดึงบิลนั้นกลับก่อน (บิลที่จ่ายแล้วดึงกลับไม่ได้)' );
            $refund = $l['refund'] !== $is['refund'] || ( $l['refund'] && $l['reason'] !== $is['reason'] );
            if ( ! $refund && $l['hold'] === $is['hold'] ) continue;
            unset( $new[ $item ] );
            if ( $l['refund'] + $l['hold'] ) $new[ $item ] = [ 'refund' => $l['refund'], 'hold' => $l['hold'], 'reason' => $l['refund'] ? $l['reason'] : '', 'each' => $is['each'], 'user' => get_current_user_id(), 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ];
            $name = $o->get_item( $item )->get_name();
            if ( $l['hold'] !== $is['hold'] ) $said['hold'][] = $l['hold'] ? "$name × {$l['hold']}" : "$name ยกเลิกการค้างส่ง";
            if ( $refund ) $said['refund'][] = $l['refund'] ? "$name × {$l['refund']} " . Order_Edit_API::baht( $l['refund'] * $is['each'] ) . ' (' . Bill2_API::REASONS[ $l['reason'] ] . ')' : "$name ยกเลิกการคืนเงิน";
        }
        $said = array_filter( $said );
        if ( ! $said ) return new WP_REST_Response( [ 'success' => true, 'amount' => self::amount( $o ) ], 200 );

        $sent = Refunds_API::sent( $o, 'after' );
        if ( self::sum( $new ) < $sent ) return self::no( 409, 'transferred', 'โอนคืนลูกค้าไปแล้ว ' . Order_Edit_API::baht( $sent ) . ' — ลดยอดคืนเงินให้ต่ำกว่านี้ไม่ได้' );

        $shipped = Bill2_Gifts::ships( $o );
        $moved   = ! $shipped && ( Bill2_Gifts::on( $o ) || Bill2_Gifts::retaken( $o ) );
        $packed  = Barcode_Pack_API::all_packed( $o );
        $json    = $new ? wp_json_encode( $new ) : '';
        if ( $new ) $o->update_meta_data( self::KEY, $json ); else $o->delete_meta_data( self::KEY );
        // the gifts of a bill that ships nothing go with the customer's next one, so they must not be in this box, nor in two
        if ( $moved && Bill2_Gifts::ships( $o ) ) return self::no( 409, 'gifts_moved', 'ของรางวัลของออเดอร์นี้ไปอยู่ในบิลถัดไปแล้ว ยกเลิกการคืนเงินหรือค้างส่งไม่ได้ ต้องดึงบิลนั้นกลับก่อน (บิลที่จ่ายแล้วดึงกลับไม่ได้)' );
        if ( $shipped && ! Bill2_Gifts::ships( $o ) && array_filter( Bill2_Gifts::packed( $o ), static fn( $key ) => str_starts_with( $key, '2-' ) ) ) return self::no( 409, 'gift_packed', 'ของรางวัลของออเดอร์นี้แพ็คแล้ว คืนเงินหรือค้างส่งทุกชิ้นไม่ได้' );

        $ok = Bill2_API::transaction( static function () use ( $o, $id, $old, $new, $json, $said, $packed ) {
            $o->save();
            foreach ( $said as $kind => $items ) $o->add_order_note( [ 'refund' => 'คืนเงิน', 'hold' => 'ค้างส่ง' ][ $kind ] . 'หลังจ่ายบิลไทย: ' . implode( ' · ', $items ), 0, true );
            Merge_Write_API::forget( [ $id ] );
            $o    = wc_get_order( $id );
            $done = Barcode_Pack_API::all_packed( $o );
            $to   = match ( true ) {
                $done && ! $packed && $o->get_status() !== 'wait-tracking' => 'wait-tracking',   // the last piece that was missing in the box is not coming
                $packed && ! $done && $o->get_status() !== 'paid-2'        => 'paid-2',          // undone: a piece has to be scanned again
                default                                                    => $o->get_status(),
            };
            if ( $to !== $o->get_status() ) $o->update_status( $to, $done ? 'แพ็คครบแล้ว ชิ้นที่เหลือคืนเงินหรือค้างส่ง' : 'ยกเลิกการคืนเงินหรือค้างส่ง มีของต้องแพ็คเพิ่ม', true );
            Merge_Write_API::forget( [ $id ] );   // save() logs an error instead of throwing it: read it again before it counts as written
            $o = wc_get_order( $id );
            if ( (string) $o->get_meta( self::KEY, true ) !== $json || $o->get_status() !== $to ) throw new RuntimeException( "bill 2: what was refunded or held back of order $id was not saved" );
            Refunds_API::follow( $id, $to );
            Bill2_API::log( Bill2_API::round_id( $o ), $id, array_key_first( $said ), $old, $new );
        } );
        if ( ! $ok ) return self::no( 500, 'save_failed', 'บันทึกไม่สำเร็จ ไม่มีอะไรเปลี่ยนแปลง กรุณาลองใหม่' );
        Merge_Write_API::forget( [ $id ] );
        return new WP_REST_Response( [ 'success' => true, 'amount' => self::amount( wc_get_order( $id ) ) ], 200 );
    }
}

Bill2_After::init();
