<?php
/**
 * Edit Bill (Order Management round 4, business-rules §5A): an admin changes a bill that is still waiting for payment.
 *
 *   GET  /wp-json/jaonaichan/v1/orders/{id}/edit-products
 *        the add-product picker: RTS = RTS products with stock left · pre-order = products of the order's round
 *        → { products: [ { product_id, name, price, stock (null = stock not managed), image } ] }
 *
 *   POST /wp-json/jaonaichan/v1/orders/{id}/edit-bill
 *        { version,                                              detail.edit.version as the drawer loaded it
 *          dry_run?,                                             true = check + describe, write nothing (the confirm dialog)
 *          items?: [ { item_id | product_id, qty, unit_price } ], the whole new list, a missing item is removed  ─┐ Bill 1 / RTS bill
 *          discount?: { type: 'baht' | 'percent', value, note? }, shipping?: number (RTS only)                ─┘ (pending-payment-1)
 *          adjustment?: { amount, reason } }                     ปรับยอดอื่นๆ: every editable bill, the only field of a Bill 2
 *        a field left out keeps its current value
 *        → dry_run: { success, bill, old_total, new_total, changes[] }
 *        → saved:   the GET /orders/{id} shape + changes[]
 *        400 { success: false, code, message }  refused input, nothing written
 *        409 { success: false, code, message }  not editable (not_editable) / changed since the drawer loaded it (stale)
 *        404 no such order
 *
 * Storage — WooCommerce-native, so the order total, e-mails, the thank-you page and the slip check all agree:
 *   Bill 1 / RTS bill: line items · a shipping line (RTS) · fee lines tagged _jn_fee_kind = discount (negative) | adjustment (±);
 *                      the order total is recalculated and _bill1_amount = order total (the slip check reads it, the QR reads the total).
 *   Bill 2:            _bill2_adjustment (±) + _bill2_adjustment_reason; _bill2_amount = Unit Prices amount (its discounts taken off) + adjustment
 *                      (Orders_API::update_order_bill adds the adjustment back when the Unit Prices page recomputes the amount).
 *   _bill_edited = '1' is the table's "✎ แก้ไขแล้ว"; an order note is the history line. The customer is not notified.
 * Stock: an edit never takes stock, it only refuses an RTS qty above what is left. When the order's stock was already taken
 * (WooCommerce "stock reduced"), the order's own qty counts as available, product stock moves by the difference and the item's
 * _reduced_stock follows, so cancel (round 3) and WooCommerce's own restock give back the right amount.
 * Main order of a merge (§5A "ออเดอร์ที่รวมบิล"): goods, discount and adjustment move the merged bill by their difference — other_fees carries what the
 * merged bill is not made of (paid bills, duplicate shipping) — and never the bills already paid; no shipping field; stock is decided per item.
 */
class Order_Edit_API {

    const EDITED    = '_bill_edited';
    const FEE_KIND  = '_jn_fee_kind';
    const B2_ADJ    = '_bill2_adjustment';
    const B2_REASON = '_bill2_adjustment_reason';
    const MAX_QTY   = 9999;
    const TEXT_MAX  = 100;

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        register_rest_route( 'jaonaichan/v1', '/orders/(?P<id>\d+)/edit-products', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_products' ],
            'permission_callback' => 'Auth_API::is_admin',
        ] );
        register_rest_route( 'jaonaichan/v1', '/orders/(?P<id>\d+)/edit-bill', [
            'methods'             => 'POST',
            'callback'            => [ self::class, 'edit_bill' ],
            'permission_callback' => 'Auth_API::is_admin',
        ] );
    }

    // =========================================================================
    // Who can edit what (business-rules §5A "แก้ได้เมื่อ")
    // =========================================================================

    /** [ 'items' | 'bill2' | null, the reason it cannot be edited | null ] */
    public static function mode( WC_Order $o ): array {
        $st = $o->get_status();
        $b1 = (string) $o->get_meta( '_bill1_status', true );
        $b2 = (string) $o->get_meta( '_bill2_status', true );
        $slip = 'ลูกค้าส่งสลิปแล้ว';
        if ( $st === 'pending-payment-1' ) return in_array( $b1, [ 'submitted', 'paid' ], true ) ? [ null, $slip ] : [ 'items', null ];
        if ( $st === 'pending-payment-2' ) {
            if ( Extra_Bill_API::all( $o ) || Bill2_Carry::on( $o ) || Bill2_Gifts::on( $o ) ) return [ null, Extra_Bill_API::tied( $o )[0] ];   // with pieces of an earlier order on it, it can be: the adjustment is on top of the lines
            if ( (string) $o->get_meta( '_bill2_unit_prices_id', true ) === '' || in_array( $b2, [ '', 'draft' ], true ) ) return [ null, 'Bill 2 ยังเป็นร่าง — แก้ที่ Bill 2 Unit Prices' ];
            return $b2 === 'pending' ? [ 'bill2', null ] : [ null, $slip ];
        }
        if ( in_array( $st, [ 'wait-verify-1', 'wait-verify-2' ], true ) ) return [ null, $slip ];
        if ( $st === 'cancelled' ) return [ null, 'บิลถูกยกเลิกแล้ว' ];
        if ( $st === 'merged' ) return [ null, 'ถูกรวมเข้าออเดอร์อื่นแล้ว' ];
        return [ null, 'แก้ได้เฉพาะบิลที่รอชำระ' ];
    }

    public static function edited( WC_Order $o ): bool {
        return $o->get_meta( self::EDITED, true ) === '1';
    }

    /** Changes whenever anything an edit reads changes: the drawer sends it back, a mismatch is a 409. */
    public static function version( WC_Order $o ): string {
        $parts = [ $o->get_status(), $o->get_total() ];
        foreach ( [ '_bill1_amount', '_bill1_status', '_bill2_amount', '_bill2_status', '_bill2_unit_prices_id', self::B2_ADJ, self::B2_REASON ] as $k ) $parts[] = (string) $o->get_meta( $k, true );
        foreach ( $o->get_items( [ 'line_item', 'fee', 'shipping' ] ) as $id => $i ) {
            $parts[] = [ $id, $i->get_name(), $i->get_quantity(), $i->get_total(), $i instanceof WC_Order_Item_Product ? $i->get_variation_id() ?: $i->get_product_id() : 0 ];
        }
        return substr( md5( wp_json_encode( $parts ) ), 0, 16 );
    }

    // =========================================================================
    // Current state — GET /orders/{id} detail.edit (what the drawer's edit mode starts from)
    // =========================================================================

    /** [ discount fee | null, adjustment fee | null, sum of any other fee ] */
    private static function fees( WC_Order $o ): array {
        $disc = $adj = null;
        $other = 0.0;
        $merge = Merge_Write_API::record( $o );
        foreach ( $o->get_fees() as $id => $f ) {
            $kind = $merge && in_array( $id, $merge['fees'], true ) ? '' : $f->get_meta( self::FEE_KIND, true );   // a discount from before the merge belongs to its old bill
            if ( $kind === 'discount' && ! $disc ) $disc = $f;
            elseif ( $kind === 'adjustment' && ! $adj ) $adj = $f;
            else $other += (float) $f->get_total();
        }
        if ( $merge ) {
            $goods = 0.0;
            foreach ( $o->get_items() as $i ) $goods += (float) $i->get_total();
            $other = self::bill1_total( $o ) - $goods - ( $disc ? (float) $disc->get_total() : 0.0 ) - ( $adj ? (float) $adj->get_total() : 0.0 );
        }
        return [ $disc, $adj, round( $other, 2 ) ];
    }

    private static function discount_of( ?WC_Order_Item_Fee $f ): array {
        if ( ! $f ) return [ 'type' => 'baht', 'value' => 0.0, 'note' => '', 'amount' => 0.0 ];
        $amount = round( - (float) $f->get_total(), 2 );
        $type   = $f->get_meta( '_jn_discount_type', true ) === 'percent' ? 'percent' : 'baht';
        return [ 'type' => $type, 'value' => $type === 'percent' ? (float) $f->get_meta( '_jn_discount_value', true ) : $amount, 'note' => (string) $f->get_meta( '_jn_note', true ), 'amount' => $amount ];
    }

    private static function adjustment_of( ?WC_Order_Item_Fee $f ): array {
        return $f ? [ 'amount' => round( (float) $f->get_total(), 2 ), 'reason' => (string) $f->get_meta( '_jn_reason', true ) ] : [ 'amount' => 0.0, 'reason' => '' ];
    }

    private static function bill1_total( WC_Order $o ): float {
        return round( (float) $o->get_meta( '_bill1_amount', true ) ?: ( Merge_Write_API::record( $o ) ? 0.0 : (float) $o->get_total() ), 2 );   // = Orders_List_API::money()
    }

    private static function rts( WC_Order $o ): bool {
        return $o->get_meta( '_is_rts_order', true ) === '1';
    }

    public static function state( WC_Order $o ): array {
        [ $mode, $why ] = self::mode( $o );
        $s = [ 'mode' => $mode, 'version' => self::version( $o ), 'bill' => $mode === 'bill2' ? 'Bill 2' : 'Bill 1' ];
        if ( $mode === 'bill2' ) {
            $adj = round( (float) $o->get_meta( self::B2_ADJ, true ), 2 );
            $amt = round( (float) $o->get_meta( '_bill2_amount', true ), 2 );
            return $s + [ 'total' => $amt, 'bill2_base' => round( $amt - $adj, 2 ), 'adjustment' => [ 'amount' => $adj, 'reason' => (string) $o->get_meta( self::B2_REASON, true ) ] ];
        }
        if ( $mode !== 'items' ) return $s;
        [ $disc, $adj, $other ] = self::fees( $o );
        $rts = self::rts( $o ) && ! Merge_Write_API::record( $o );   // a merged bill has no shipping field
        $reduced = [];
        foreach ( $o->get_items() as $id => $i ) $reduced[ $id ] = (int) $i->get_meta( '_reduced_stock', true );
        $goods = 0.0;
        foreach ( $o->get_items() as $i ) $goods += (float) $i->get_total();
        $s += [
            'total'         => self::bill1_total( $o ),
            'goods'         => round( $goods, 2 ),
            'discount'      => self::discount_of( $disc ),
            'shipping'      => $rts ? round( (float) $o->get_shipping_total(), 2 ) : null,   // pre-order Bill 1 and merged bills have no shipping field
            'adjustment'    => self::adjustment_of( $adj ),
            'other_fees'    => $other,
            'stock_reduced' => (bool) $o->get_data_store()->get_stock_reduced( $o->get_id() ),
            'reduced'       => (object) $reduced,   // item id → qty already taken from stock
            'rts_shipping'  => $rts ? [ 'cost' => (float) get_option( 'jn_rts_shipping_cost', '0' ), 'free_min' => (float) get_option( 'jn_rts_free_min', '0' ) ] : null,
        ];
        return $s;
    }

    /** The bill's small note in the drawer: "ส่วนลด ฿26 (10%)", "ปรับยอด −฿5 · เหตุผล". */
    public static function bill_note( WC_Order $o, int $n ): string {
        $parts = array_filter( [ Merge_Write_API::bill_note( $o, $n ) ] );
        if ( $n === 1 ) {
            [ $disc, $adj ] = self::fees( $o );
            $d = self::discount_of( $disc );
            if ( $d['amount'] > 0 ) $parts[] = self::discount_label( $d );
            $a = self::adjustment_of( $adj );
            if ( $a['amount'] != 0 ) $parts[] = self::adjustment_label( $a );
        } else {
            foreach ( Bill2_API::rewards( $o ) as $r ) $parts[] = match ( $r['type'] ) {
                'discount' => self::discount_label( [ 'type' => 'baht', 'value' => $r['amount'], 'note' => $r['reason'], 'amount' => $r['amount'] ] ),
                'gift'     => "ของรางวัล {$r['reason']} × {$r['qty']}",
                default    => 'ฟรีค่าส่งไทย',
            };
            $a = [ 'amount' => (float) $o->get_meta( self::B2_ADJ, true ), 'reason' => (string) $o->get_meta( self::B2_REASON, true ) ];
            if ( $a['amount'] != 0 ) $parts[] = self::adjustment_label( $a );
        }
        return implode( ' · ', $parts );
    }

    // =========================================================================
    // Words
    // =========================================================================

    public static function baht( float $n, bool $sign = false ): string {
        $n = round( $n, 2 );
        $s = '฿' . number_format( abs( $n ), floor( abs( $n ) ) == abs( $n ) ? 0 : 2 );
        if ( $n < 0 ) return '−' . $s;
        return $sign ? '+' . $s : $s;
    }

    private static function num( float $n ): string {
        return rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' );   // 7.5 → "7.5", 10 → "10"
    }

    private static function discount_label( array $d ): string {
        if ( $d['amount'] <= 0 ) return 'ไม่มีส่วนลด';
        return 'ส่วนลด ' . self::baht( $d['amount'] ) . ( $d['type'] === 'percent' ? ' (' . self::num( $d['value'] ) . '%)' : '' ) . ( $d['note'] !== '' ? ' · ' . $d['note'] : '' );
    }

    private static function adjustment_label( array $a ): string {
        if ( $a['amount'] == 0 ) return 'ไม่มีปรับยอด';
        return 'ปรับยอด ' . self::baht( $a['amount'], true ) . ( $a['reason'] !== '' ? ' · ' . $a['reason'] : '' );
    }

    // =========================================================================
    // Products that may be added (business-rules §5A "เพิ่มสินค้า")
    // =========================================================================

    /** RTS: RTS products with stock left (or stock not managed and in stock) · pre-order: the products of the order's round. Variations, not variable parents. */
    private static function catalogue( WC_Order $o ): array {
        static $cache = [];
        if ( isset( $cache[ $o->get_id() ] ) ) return $cache[ $o->get_id() ];
        $rts  = self::rts( $o );
        // private = hidden from the shop, still sold by admins
        $args = [ 'status' => [ 'publish', 'private' ], 'limit' => -1, 'type' => [ 'simple', 'variable' ], 'orderby' => 'title', 'order' => 'ASC' ];
        if ( $rts ) {
            $slugs = [];
            foreach ( get_terms( [ 'taxonomy' => 'product_tag', 'hide_empty' => false, 'fields' => 'id=>slug' ] ) as $slug ) {
                if ( str_starts_with( $slug, 'rts' ) || str_starts_with( $slug, 'ready_to_ship' ) ) $slugs[] = $slug;   // = jn_product_is_rts()
            }
            $args['tag'] = $slugs;
        } else {
            $args['category'] = self::round_slugs( $o );
        }
        $out = [];
        if ( ! empty( $args['tag'] ) || ! empty( $args['category'] ) ) {
            foreach ( wc_get_products( $args ) as $p ) {
                $list = $p->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $p->get_children() ) ) : [ $p ];
                foreach ( $list as $v ) {
                    if ( $v->get_price() === '' || ( $v->is_type( 'variation' ) && $v->get_status() !== 'publish' ) ) continue;   // no price / a disabled variation
                    if ( $rts && ( $v->managing_stock() ? (int) $v->get_stock_quantity() <= 0 : ! $v->is_in_stock() ) ) continue;
                    $out[ $v->get_id() ] = $v;
                }
            }
        }
        return $cache[ $o->get_id() ] = $out;
    }

    /** Slugs of the round categories ("สินค้าพรีออเดอร์รอบ 26") of the order's items — the rule of Orders_List_API::round_of(). */
    private static function round_slugs( WC_Order $o ): array {
        $slugs = [];
        foreach ( $o->get_items() as $item ) {
            $pid = $item instanceof WC_Order_Item_Product ? $item->get_product_id() : 0;
            if ( ! $pid ) continue;
            $terms = wp_get_post_terms( $pid, 'product_cat' );
            if ( is_wp_error( $terms ) ) continue;
            foreach ( $terms as $t ) if ( preg_match( Orders_List_API::ROUND_RE, $t->name ) ) $slugs[ $t->slug ] = true;
        }
        return array_keys( $slugs );
    }

    /** GET /orders/{id}/edit-products */
    public static function get_products( WP_REST_Request $req ): WP_REST_Response {
        $o = wc_get_order( absint( $req['id'] ) );
        if ( ! $o instanceof WC_Order ) return self::fail( 404, 'not_found', 'ไม่พบ Order' );
        if ( self::mode( $o )[0] !== 'items' ) return self::fail( 409, 'not_editable', 'ออเดอร์นี้เพิ่มสินค้าไม่ได้' );
        $products = [];
        foreach ( self::catalogue( $o ) as $p ) {
            $products[] = [
                'product_id' => $p->get_id(),
                'name'       => $p->get_name(),
                'price'      => (float) $p->get_price(),
                'stock'      => $p->managing_stock() ? (int) $p->get_stock_quantity() : null,
                'image'      => wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' ) ?: null,
            ];
        }
        return new WP_REST_Response( [ 'products' => $products ], 200 );
    }

    // =========================================================================
    // POST /orders/{id}/edit-bill
    // =========================================================================

    private static function fail( int $status, string $code, string $message ): WP_REST_Response {
        return new WP_REST_Response( [ 'success' => false, 'code' => $code, 'message' => $message ], $status );
    }

    /** A number from the JSON body, or null. */
    private static function number( $v ): ?float {
        if ( is_bool( $v ) || ! is_numeric( $v ) ) return null;
        $f = (float) $v;
        return is_finite( $f ) ? $f : null;
    }

    private static function text( $v ): string {
        return mb_substr( trim( sanitize_text_field( is_string( $v ) ? $v : '' ) ), 0, self::TEXT_MAX );
    }

    /** ปรับยอดอื่นๆ: [ amount, reason ] or a refusal. A field left out keeps $cur. */
    private static function check_adjustment( array $b, array $cur ): array|WP_REST_Response {
        if ( ! array_key_exists( 'adjustment', $b ) ) return [ $cur['amount'], $cur['reason'] ];
        $a = is_array( $b['adjustment'] ) ? $b['adjustment'] : [];
        $amount = self::number( $a['amount'] ?? 0 );
        if ( $amount === null ) return self::fail( 400, 'bad_adjustment', 'ปรับยอดต้องเป็นตัวเลข' );
        $amount = round( $amount, 2 );
        $reason = self::text( $a['reason'] ?? '' );
        if ( $amount != 0 && $reason === '' ) return self::fail( 400, 'adjustment_reason', 'ใส่เหตุผลของการปรับยอด' );
        return [ $amount, $amount == 0 ? '' : $reason ];
    }

    /** Everything checked and computed, nothing written. */
    private static function plan_items( WC_Order $o, array $b ): array|WP_REST_Response {
        $rts     = self::rts( $o );
        $merge   = Merge_Write_API::record( $o );
        $reduced = (bool) $o->get_data_store()->get_stock_reduced( $o->get_id() );
        $cur     = $o->get_items();
        $unit    = static fn( WC_Order_Item $i ) => $i->get_quantity() > 0 ? round( (float) $i->get_total() / $i->get_quantity(), 2 ) : 0.0;

        $rows = $b['items'] ?? null;
        if ( ! array_key_exists( 'items', $b ) ) {
            $rows = [];
            foreach ( $cur as $id => $i ) $rows[] = [ 'item_id' => $id, 'qty' => $i->get_quantity(), 'unit_price' => $unit( $i ) ];
        }
        if ( ! is_array( $rows ) || ! $rows ) return self::fail( 400, 'no_items', 'ต้องมีสินค้าอย่างน้อย 1 รายการ' );

        $lines = $seen_items = $seen_products = [];
        foreach ( $rows as $r ) {
            if ( ! is_array( $r ) ) return self::fail( 400, 'bad_item', 'รายการสินค้าไม่ถูกต้อง' );
            $qty = self::number( $r['qty'] ?? null );
            if ( $qty === null || $qty < 1 || floor( $qty ) != $qty ) return self::fail( 400, 'bad_qty', 'จำนวนต้องเป็นจำนวนเต็มอย่างน้อย 1' );
            if ( $qty > self::MAX_QTY ) return self::fail( 400, 'bad_qty', 'จำนวนมากเกินไป' );
            $qty   = (int) $qty;
            $price = self::number( $r['unit_price'] ?? null );
            if ( $price === null ) return self::fail( 400, 'bad_price', 'ราคาต้องเป็นตัวเลข' );
            if ( $price < 0 ) return self::fail( 400, 'bad_price', 'ราคาต้องไม่ติดลบ' );
            $price = round( $price, 2 );

            if ( ! empty( $r['item_id'] ) ) {
                $iid = (int) $r['item_id'];
                if ( ! isset( $cur[ $iid ] ) ) return self::fail( 400, 'bad_item', 'ไม่พบรายการสินค้านี้ในออเดอร์' );
                if ( isset( $seen_items[ $iid ] ) ) return self::fail( 400, 'duplicate', 'รายการสินค้าซ้ำ' );
                $seen_items[ $iid ] = true;
                $it   = $cur[ $iid ];
                $p    = $it->get_product() ?: null;
                $line = [ 'item' => $it, 'name' => $it->get_name(), 'orig_qty' => $it->get_quantity(), 'orig_price' => $unit( $it ), 'taken' => (int) $it->get_meta( '_reduced_stock', true ) ];
            } else {
                $p = wc_get_product( absint( $r['product_id'] ?? 0 ) );
                if ( ! $p || ! isset( self::catalogue( $o )[ $p->get_id() ] ) ) {
                    return self::fail( 400, 'bad_product', $rts ? 'เพิ่มได้เฉพาะสินค้า RTS ที่ยังมีสต็อก' : 'เพิ่มได้เฉพาะสินค้าของรอบเดียวกับออเดอร์' );
                }
                $line = [ 'item' => null, 'name' => $p->get_name(), 'orig_qty' => 0, 'orig_price' => null, 'taken' => 0 ];
            }
            $pid = $p ? $p->get_id() : 0;
            $key = $pid . '/' . ( $line['item'] ? $merge['items'][ $line['item']->get_id() ] ?? '' : '' );   // merged: the same product may come from each order
            if ( $pid && isset( $seen_products[ $key ] ) ) return self::fail( 400, 'duplicate', $line['name'] . ' ซ้ำ — รวมจำนวนไว้แถวเดียว' );
            if ( $pid ) $seen_products[ $key ] = true;
            // merged: some items had their stock taken before the merge, some not, whatever the order says
            $line['moves'] = $reduced || ( $merge && $line['taken'] > 0 );
            $lines[] = $line + [ 'product' => $p, 'qty' => $qty, 'price' => $price ];
        }
        foreach ( $rts ? $lines : [] as $l ) {
            // RTS stock: refuse only a qty that goes up past what is left; this order's own qty counts when its stock was already taken
            if ( ! $l['product'] || ! $l['product']->managing_stock() || $l['qty'] <= $l['orig_qty'] ) continue;
            $same = array_filter( $lines, static fn( $x ) => $x['product'] && $x['product']->get_id() === $l['product']->get_id() );   // one line, more only after a merge
            $left = (int) $l['product']->get_stock_quantity();
            foreach ( $same as $x ) if ( $x['moves'] ) $left += $x['taken'];
            $max = max( array_sum( array_column( $same, 'orig_qty' ) ), $left ) - ( array_sum( array_column( $same, 'qty' ) ) - $l['qty'] );
            if ( $l['qty'] > $max ) return self::fail( 400, 'over_stock', $l['name'] . ' เกินสต็อก (ใส่ได้สูงสุด ' . max( 0, $max ) . ')' );
        }

        $goods = 0.0;
        foreach ( $lines as $l ) $goods += round( $l['qty'] * $l['price'], 2 );
        $goods = round( $goods, 2 );

        [ $disc_fee, $adj_fee, $other ] = self::fees( $o );
        $d0 = self::discount_of( $disc_fee );
        $d  = $d0;
        if ( array_key_exists( 'discount', $b ) ) {
            $in = is_array( $b['discount'] ) ? $b['discount'] : [];
            $type = $in['type'] ?? 'baht';
            if ( ! in_array( $type, [ 'baht', 'percent' ], true ) ) return self::fail( 400, 'bad_discount', 'ประเภทส่วนลดไม่ถูกต้อง' );
            $value = self::number( $in['value'] ?? 0 );
            if ( $value === null ) return self::fail( 400, 'bad_discount', 'ส่วนลดต้องเป็นตัวเลข' );
            $d = [ 'type' => $type, 'value' => round( $value, 2 ), 'note' => self::text( $in['note'] ?? '' ) ];
        }
        if ( $d['value'] < 0 ) return self::fail( 400, 'bad_discount', 'ส่วนลดต้องไม่ติดลบ' );
        if ( $d['type'] === 'percent' && $d['value'] > 100 ) return self::fail( 400, 'bad_discount', 'ส่วนลดเกิน 100% ไม่ได้' );
        $d['amount'] = $d['type'] === 'percent' ? (float) round( $goods * $d['value'] / 100 ) : $d['value'];   // % → whole baht, from the goods only
        if ( $d['amount'] > $goods ) return self::fail( 400, 'bad_discount', 'ส่วนลดมากกว่าค่าสินค้าไม่ได้' );
        if ( $d['amount'] == 0 ) $d = [ 'type' => 'baht', 'value' => 0.0, 'note' => '', 'amount' => 0.0 ];

        $ship0 = round( (float) $o->get_shipping_total(), 2 );
        $ship  = $ship0;
        if ( array_key_exists( 'shipping', $b ) && $b['shipping'] !== null ) {
            $ship = self::number( $b['shipping'] );
            if ( $ship === null ) return self::fail( 400, 'bad_shipping', 'ค่าส่งต้องเป็นตัวเลข' );
            $ship = round( $ship, 2 );
            if ( $merge && $ship != $ship0 ) return self::fail( 400, 'bad_shipping', 'บิลรวมไม่มีค่าส่งให้แก้ — ใช้ "ปรับยอดอื่นๆ"' );
            if ( ! $rts && $ship != $ship0 ) return self::fail( 400, 'bad_shipping', 'บิล Pre-order ไม่มีค่าส่งให้แก้' );
            if ( $ship < 0 ) return self::fail( 400, 'bad_shipping', 'ค่าส่งต้องไม่ติดลบ' );
        }

        $a0 = self::adjustment_of( $adj_fee );
        $a  = self::check_adjustment( $b, $a0 );
        if ( $a instanceof WP_REST_Response ) return $a;
        [ $adj, $reason ] = $a;

        $new = round( $goods - $d['amount'] + ( $merge ? 0.0 : $ship ) + $adj + $other, 2 );
        if ( $new < 0 ) return self::fail( 400, 'negative_total', $merge ? 'ยอดบิลที่รอชำระติดลบไม่ได้ (ลดได้ไม่เกินยอดค้าง ' . self::baht( self::bill1_total( $o ) ) . ')' : 'ยอดบิลติดลบไม่ได้' );

        // what changed, one line each — the confirm dialog and the history note
        $ch = [];
        foreach ( $lines as $l ) {
            if ( ! $l['item'] ) { $ch[] = "เพิ่ม {$l['name']} ×{$l['qty']}"; continue; }
            if ( $l['qty'] !== $l['orig_qty'] ) $ch[] = "{$l['name']} จำนวน {$l['orig_qty']}→{$l['qty']}";
            if ( $l['price'] != $l['orig_price'] ) $ch[] = "{$l['name']} ราคา " . self::baht( $l['orig_price'] ) . '→' . self::baht( $l['price'] );
        }
        foreach ( $cur as $id => $i ) if ( ! isset( $seen_items[ $id ] ) ) $ch[] = 'ลบ ' . $i->get_name();
        if ( $ship != $ship0 ) $ch[] = 'ค่าส่ง ' . self::baht( $ship0 ) . '→' . self::baht( $ship );
        if ( [ $d['type'], $d['value'], $d['note'], $d['amount'] ] != [ $d0['type'], $d0['value'], $d0['note'], $d0['amount'] ] && ( $d['amount'] > 0 || $d0['amount'] > 0 ) ) $ch[] = self::discount_label( $d );
        if ( $adj != $a0['amount'] || ( $adj != 0 && $reason !== $a0['reason'] ) ) $ch[] = self::adjustment_label( [ 'amount' => $adj, 'reason' => $reason ] );

        return [
            'lines' => $lines, 'removed' => array_diff_key( $cur, $seen_items ), 'discount' => $d, 'disc_fee' => $disc_fee, 'shipping' => $ship, 'ship_changed' => $ship != $ship0,
            'adjustment' => $adj, 'reason' => $reason, 'adj_fee' => $adj_fee, 'reduced' => $reduced, 'merge' => $merge,
            'old' => self::bill1_total( $o ), 'new' => $new, 'changes' => $ch,
        ];
    }

    private static function plan_bill2( WC_Order $o, array $b ): array|WP_REST_Response {
        foreach ( [ 'items', 'discount', 'shipping' ] as $k ) {
            if ( array_key_exists( $k, $b ) ) return self::fail( 400, 'bill2_items', 'Bill 2 แก้ได้เฉพาะ "ปรับยอดอื่นๆ" — ยอดหลักแก้ที่ Bill 2 Unit Prices' );
        }
        $a0  = [ 'amount' => round( (float) $o->get_meta( self::B2_ADJ, true ), 2 ), 'reason' => (string) $o->get_meta( self::B2_REASON, true ) ];
        $old = round( (float) $o->get_meta( '_bill2_amount', true ), 2 );
        $a   = self::check_adjustment( $b, $a0 );
        if ( $a instanceof WP_REST_Response ) return $a;
        [ $adj, $reason ] = $a;
        $new = round( $old - $a0['amount'] + $adj, 2 );
        if ( $new < 0 ) return self::fail( 400, 'negative_total', 'ยอด Bill 2 ติดลบไม่ได้' );
        $ch = ( $adj != $a0['amount'] || ( $adj != 0 && $reason !== $a0['reason'] ) ) ? [ self::adjustment_label( [ 'amount' => $adj, 'reason' => $reason ] ) ] : [];
        return [ 'adjustment' => $adj, 'reason' => $reason, 'old' => $old, 'new' => $new, 'changes' => $ch ];
    }

    /** Fee line of $kind: updated, added or removed (amount 0). */
    private static function put_fee( WC_Order $o, ?WC_Order_Item_Fee $fee, string $kind, float $total, string $name, array $meta ): void {
        if ( $total == 0 ) { if ( $fee ) $o->remove_item( $fee->get_id() ); return; }
        if ( ! $fee ) {
            $fee = new WC_Order_Item_Fee();
            $fee->add_meta_data( self::FEE_KIND, $kind, true );
            $o->add_item( $fee );
        }
        $fee->set_name( $name );
        $fee->set_tax_status( 'none' );
        $fee->set_amount( $total );
        $fee->set_total( $total );
        foreach ( $meta as $k => $v ) $fee->update_meta_data( $k, $v );
    }

    private static function apply_items( WC_Order $o, array $plan ): void {
        $reduced = $plan['reduced'];
        // stock follows only an order whose stock was already taken; product + the item's _reduced_stock move together
        $move = static function ( WC_Product $p, int $diff ): void {
            if ( $diff !== 0 && $p->managing_stock() ) wc_update_product_stock( $p, abs( $diff ), $diff > 0 ? 'decrease' : 'increase' );
        };
        foreach ( $plan['removed'] as $id => $i ) {
            $taken = (int) $i->get_meta( '_reduced_stock', true );
            if ( ( $reduced || $plan['merge'] ) && $taken > 0 && ( $p = $i->get_product() ) ) $move( $p, -$taken );
            $o->remove_item( $id );
        }
        foreach ( $plan['lines'] as $l ) {
            $line_total = round( $l['qty'] * $l['price'], 2 );
            if ( $l['item'] ) {
                $it = $l['item'];
                if ( $l['qty'] === $l['orig_qty'] && $l['price'] == $l['orig_price'] ) continue;   // untouched rows keep their subtotal
                $it->set_quantity( $l['qty'] );
                $it->set_subtotal( $line_total );
                $it->set_total( $line_total );
                if ( $l['moves'] && $l['product'] && $l['product']->managing_stock() && $l['qty'] !== $l['orig_qty'] ) {
                    $move( $l['product'], $l['qty'] - $l['taken'] );
                    $it->update_meta_data( '_reduced_stock', $l['qty'] );
                }
                $it->save();
            } else {
                $id = $o->add_product( $l['product'], $l['qty'], [ 'subtotal' => $line_total, 'total' => $line_total ] );
                if ( $reduced && $l['product']->managing_stock() ) {
                    $move( $l['product'], $l['qty'] );
                    $it = $o->get_item( $id );
                    $it->update_meta_data( '_reduced_stock', $l['qty'] );
                    $it->save();
                }
            }
        }

        $d = $plan['discount'];
        self::put_fee( $o, $plan['disc_fee'], 'discount', - $d['amount'], 'ส่วนลด' . ( $d['type'] === 'percent' ? ' ' . self::num( $d['value'] ) . '%' : '' ) . ( $d['note'] !== '' ? ' · ' . $d['note'] : '' ),
            [ '_jn_discount_type' => $d['type'], '_jn_discount_value' => $d['value'], '_jn_note' => $d['note'] ] );
        self::put_fee( $o, $plan['adj_fee'], 'adjustment', $plan['adjustment'], 'ปรับยอด · ' . $plan['reason'], [ '_jn_reason' => $plan['reason'] ] );

        if ( $plan['ship_changed'] ) self::set_shipping( $o, $plan['shipping'] );

        $o->calculate_totals( false );   // saves the order and its items
        $o->update_meta_data( '_bill1_amount', $plan['merge'] ? $plan['new'] : (float) $o->get_total() );   // merged: the order total holds the paid bills too
        $o->save();
    }

    /** One shipping line with this total (also used by a merge); the caller recalculates and saves the order. */
    public static function set_shipping( WC_Order $o, float $total ): void {
        $ships = array_values( $o->get_items( 'shipping' ) );
        foreach ( array_slice( $ships, 1 ) as $extra ) $o->remove_item( $extra->get_id() );
        if ( $ships ) {
            $ships[0]->set_total( $total );
        } elseif ( $total > 0 ) {
            $s   = new WC_Order_Item_Shipping();
            $set = class_exists( 'RTS_Shipping_Settings_API' ) ? RTS_Shipping_Settings_API::get_settings() : [];
            $s->set_method_title( ( $set['method_title'] ?? '' ) ?: 'RTS Shipping' );
            $s->set_method_id( 'flat_rate' );
            $s->set_total( $total );
            $o->add_item( $s );
        }
    }

    private static function apply_bill2( WC_Order $o, array $plan ): void {
        if ( $plan['adjustment'] == 0 ) {
            $o->delete_meta_data( self::B2_ADJ );
            $o->delete_meta_data( self::B2_REASON );
        } else {
            $o->update_meta_data( self::B2_ADJ, $plan['adjustment'] );
            $o->update_meta_data( self::B2_REASON, $plan['reason'] );
        }
        $o->update_meta_data( '_bill2_amount', $plan['new'] );
        $o->save();
        // Down to 0: nobody can pay that, so it goes on to the pack queue as a bill published at 0 does. (A merged bill of 0 has its own "หักแล้ว"; with nothing to ship it waits for the next publish.)
        if ( $plan['new'] <= 0 && ! Merge_Write_API::record( $o ) && array_sum( Bill2_API::to_pack( $o ) ) + array_sum( array_column( Bill2_Carry::all( $o ), 'ship' ) ) ) {
            $o->update_meta_data( '_bill2_status', Bill2_API::NO_PAYMENT );
            $o->update_status( 'paid-2', 'Bill 2 ปรับยอดเป็น ฿0 ไม่ต้องชำระ', true );
        }
    }

    /** POST /orders/{id}/edit-bill */
    public static function edit_bill( WP_REST_Request $req ): WP_REST_Response {
        $o = wc_get_order( absint( $req['id'] ) );
        if ( ! $o instanceof WC_Order ) return self::fail( 404, 'not_found', 'ไม่พบ Order' );
        [ $mode, $why ] = self::mode( $o );
        if ( ! $mode ) return self::fail( 409, 'not_editable', 'แก้ไขบิลไม่ได้: ' . $why );
        $b = $req->get_json_params();
        $b = is_array( $b ) ? $b : [];
        if ( (string) ( $b['version'] ?? '' ) !== self::version( $o ) ) {
            return self::fail( 409, 'stale', 'ออเดอร์นี้เปลี่ยนไปหลังจากเปิดหน้านี้ กรุณาโหลดใหม่แล้วแก้อีกครั้ง' );
        }
        // shortcut: two saves landing in the same instant can both pass the version check; fine for a few admins, add a lock if that changes
        $plan = $mode === 'bill2' ? self::plan_bill2( $o, $b ) : self::plan_items( $o, $b );
        if ( $plan instanceof WP_REST_Response ) return $plan;
        if ( ! $plan['changes'] ) return self::fail( 400, 'no_change', 'ไม่มีอะไรเปลี่ยน' );
        $label = Merge_Write_API::record( $o )['labels'][ $mode === 'bill2' ? 2 : 1 ] ?? ( $mode === 'bill2' ? 'Bill 2' : 'Bill 1' );
        if ( ! empty( $b['dry_run'] ) ) {
            return new WP_REST_Response( [ 'success' => true, 'bill' => $label, 'old_total' => $plan['old'], 'new_total' => $plan['new'], 'changes' => $plan['changes'] ], 200 );
        }

        if ( $mode === 'bill2' ) self::apply_bill2( $o, $plan );
        else self::apply_items( $o, $plan );

        $o = wc_get_order( $o->get_id() );
        $o->update_meta_data( self::EDITED, '1' );
        $o->save();
        $o->add_order_note( sprintf( 'แก้ไขบิล %s: ยอดทั้งหมด %s (เดิม %s) · %s · โดย %s', $label, self::baht( $plan['new'] ), self::baht( $plan['old'] ), implode( ' · ', $plan['changes'] ), wp_get_current_user()->user_login ), false, true );
        $o = wc_get_order( $o->get_id() );
        return new WP_REST_Response( Orders_API::format_order( $o, true ) + [ 'detail' => Orders_List_API::detail( $o ), 'changes' => $plan['changes'] ], 200 );
    }
}

Order_Edit_API::init();
