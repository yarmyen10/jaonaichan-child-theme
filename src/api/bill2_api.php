<?php
/**
 * Bill 2 Unit Prices (Trello "Bill 2 Redesign", phase 1): the Thai bill of a pre-order round, entered per piece and worked out here, never in the page.
 * What the bigboss page "Bill 2 Unit Prices" talks to. Not here yet: hold / refund per piece, gifts and discounts, bills of ฿0 or less, changes after the bill is paid.
 *
 *   GET  /wp-json/jaonaichan/v1/bill2/round?round=<category id>                 no round = the newest round → State
 *   POST /wp-json/jaonaichan/v1/bill2/preview { round, localShipping int|null (null = the default 30), rows }     → State as if these inputs were saved; writes nothing
 *   POST /wp-json/jaonaichan/v1/bill2/draft   { round, version, localShipping, rows }  saves the inputs only: no order is touched, so the customer sees nothing → State
 *   POST /wp-json/jaonaichan/v1/bill2/publish { the same }                       saves the inputs, then issues the bills that are new and updates the unpaid ones that changed → State + { done, skipped [{id,no,reason}] }
 *   POST /wp-json/jaonaichan/v1/bill2/recall  { round, version, orderId? }       takes unpaid bills back (one order, or all) → State + { done, skipped }
 *     404 round_not_found · 400 invalid_input · 409 changed (another admin wrote since version) / missing { data.missing [{key,sku,name,price,fields}] } · 503 busy · 500 save_failed
 *   State = { rounds [{id,name}] newest first, round id|null, version int (0 = never saved), savedAt ISO UTC|null, localShipping int, rows Row[], orders Order[], unpaidBill1 int (orders of the round not counted yet) }
 *   Row   = { key "product:price in satang", sku, name, image, price, options [text] (only when the product has more than one price), qty, defaults {china,import}, china int|null, import int|null, extraItems, extraShipping }
 *   Order = { id, no, memberNo, name, state new|edited|published|verify|paid, block text|null (why publish leaves it alone), canRecall, amount, customerAmount (what the customer sees now)|null,
 *             lines [{name,option,image,qty,goods,extraItems,extraShipping,china,import}] line totals, goods, extraItems, extraShipping, china, import, localShipping, adjustment, adjustmentReason }
 *
 * Which orders: pre-order, with a product of the round, Bill 1 paid, not cancelled. Bill = Σ (china + import + extraItems + extraShipping) × qty + localShipping per order + Edit Bill's adjustment.
 * new = the customer does not see it (old drafts too, whatever they held) · edited = visible, unpaid, and the inputs give another amount · verify / paid = never touched, shown as stored.
 * Inputs: term meta on the round category, one JSON { version, savedAt, localShipping, rows: key → [china, import, extraItems, extraShipping] }. Only rows that differ from the defaults are kept, so a late order starts
 * at the defaults (10% / 20% of the price, rounded up). null = the admin emptied it, which publish refuses.
 * A bill issued here carries _bill2_unit_prices_id = "round-<id>". A visible bill with another id is from the page before this one: its amount stays and it is neither updated nor recalled here.
 */
defined( 'ABSPATH' ) || exit;

class Bill2_API {

    const INPUTS         = '_jn_bill2_inputs';
    const LOCAL_SHIPPING = 30;
    const MAX            = 999999;
    const FIELDS         = [ 'china', 'import', 'extraItems', 'extraShipping' ];
    const REQUIRED       = [ 'china' => 'ค่าส่งจีน', 'import' => 'ค่านำเข้า' ];
    const DB_VERSION     = '1.0';

    public static function init(): void {
        add_action( 'init',          [ self::class, 'maybe_create_table' ] );
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    private static function table(): string {
        return $GLOBALS['wpdb']->prefix . 'jaonaichan_bill2_log';
    }

    public static function maybe_create_table(): void {
        if ( get_option( 'jaonaichan_bill2_db_version' ) === self::DB_VERSION ) return;

        // order_id 0 = the inputs of the round. InnoDB: a log row goes with its write. Times are UTC.
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( 'CREATE TABLE ' . self::table() . ' (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            round_id bigint(20) unsigned NOT NULL,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            action varchar(10) NOT NULL,
            old_json longtext NOT NULL,
            new_json longtext NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY round_order (round_id,order_id)
        ) ENGINE=InnoDB ' . $GLOBALS['wpdb']->get_charset_collate() . ';' );
        update_option( 'jaonaichan_bill2_db_version', self::DB_VERSION );
    }

    public static function register_routes(): void {
        $id = [ 'type' => 'integer', 'minimum' => 0 ];
        register_rest_route( 'jaonaichan/v1', '/bill2/round', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_round' ],
            'permission_callback' => 'Auth_API::is_admin',
            'args'                => [ 'round' => $id + [ 'default' => 0 ] ],
        ] );
        // localShipping and rows are checked in inputs_of(), with a message for the admin
        foreach ( [ 'preview' => [], 'draft' => [ 'version' => $id + [ 'required' => true ] ], 'publish' => [ 'version' => $id + [ 'required' => true ] ], 'recall' => [ 'version' => $id + [ 'required' => true ], 'orderId' => $id + [ 'default' => 0 ] ] ] as $action => $args ) {
            register_rest_route( 'jaonaichan/v1', "/bill2/$action", [
                'methods'             => 'POST',
                'callback'            => [ self::class, $action ],
                'permission_callback' => 'Auth_API::is_admin',
                'args'                => [ 'round' => $id + [ 'required' => true ] ] + $args,
            ] );
        }
    }

    private static function refuse( int $status, string $code, string $message, array $data = [] ): WP_Error {
        return new WP_Error( $code, $message, [ 'status' => $status ] + $data );
    }

    // =========================================================================
    // Routes
    // =========================================================================

    public static function get_round( WP_REST_Request $r ): array|WP_Error {
        $rounds = Products_API::rounds();
        $cat    = $r['round'] ?: ( $rounds[0]['id'] ?? 0 );
        if ( ! $cat ) return self::state( 0, self::stored( 0 ) );
        return self::exists( $cat ) ?? self::state( $cat, self::stored( $cat ) );
    }

    public static function preview( WP_REST_Request $r ): array|WP_Error {
        if ( $no = self::exists( $r['round'] ) ) return $no;
        $inputs = self::inputs_of( $r, self::stored( $r['round'] ) );
        return is_wp_error( $inputs ) ? $inputs : self::state( $r['round'], $inputs );
    }

    public static function draft( WP_REST_Request $r ): array|WP_Error {
        return self::locked( $r, static function ( int $cat, array $old ) use ( $r ) {
            $new = self::inputs_of( $r, $old );
            if ( is_wp_error( $new ) ) return $new;
            $ok = self::transaction( static fn() => self::write_inputs( $cat, $old, $new, 'save' ) );
            return $ok ? self::state( $cat, self::stored( $cat ) ) : self::failed();
        } );
    }

    public static function publish( WP_REST_Request $r ): array|WP_Error {
        return self::locked( $r, static function ( int $cat, array $old ) use ( $r ) {
            $new = self::inputs_of( $r, $old );
            if ( is_wp_error( $new ) ) return $new;
            $state   = self::state( $cat, $new );
            $missing = [];
            foreach ( $state['rows'] as $row ) {
                $fields = array_values( array_filter( array_keys( self::REQUIRED ), static fn( $f ) => $row[ $f ] === null ) );
                if ( $fields ) $missing[] = array_intersect_key( $row, [ 'key' => 1, 'sku' => 1, 'name' => 1, 'price' => 1 ] ) + [ 'fields' => $fields ];
            }
            if ( $missing ) return self::refuse( 409, 'missing', 'ยังระบุค่าส่งจีนหรือค่านำเข้าไม่ครบ จึงยังไม่ได้เผยแพร่ ถ้าไม่มีให้ใส่ 0', [ 'missing' => $missing ] );

            // the inputs first: when an order below fails, they are what "publish the rest" goes on with
            if ( ! self::transaction( static fn() => self::write_inputs( $cat, $old, $new, 'publish' ) ) ) return self::failed();
            $ids = array_column( array_filter( $state['orders'], static fn( $o ) => in_array( $o['state'], [ 'new', 'edited' ], true ) ), 'id' );
            return self::each_order( $cat, $new, $ids, static function ( WC_Order $o, array $bill ) use ( $cat ) {
                if ( ! in_array( $bill['state'], [ 'new', 'edited' ], true ) ) return 'บิลนี้เปลี่ยนไประหว่างเผยแพร่ (เช่น ลูกค้าเพิ่งส่งสลิป)';
                if ( $bill['block'] ) return $bill['block'];
                self::issue( $o, $bill, $cat );
                return null;
            } );
        } );
    }

    public static function recall( WP_REST_Request $r ): array|WP_Error {
        return self::locked( $r, static function ( int $cat, array $inputs ) use ( $r ) {
            $orders = array_filter( self::state( $cat, $inputs )['orders'], static fn( $o ) => $r['orderId'] ? $o['id'] === $r['orderId'] : $o['canRecall'] );
            if ( ! $orders ) return self::refuse( 409, 'nothing_to_recall', 'ไม่มีบิลที่ดึงกลับได้' );
            if ( ! self::transaction( static fn() => self::write_inputs( $cat, $inputs, $inputs, 'recall' ) ) ) return self::failed();   // a new version: the other admin's page is out of date now
            return self::each_order( $cat, $inputs, array_column( $orders, 'id' ), static function ( WC_Order $o, array $bill ) use ( $cat ) {
                if ( ! $bill['canRecall'] ) return $bill['block'] ?? 'ลูกค้าจ่ายหรือส่งสลิปแล้ว ดึงกลับไม่ได้';
                self::take_back( $o, $cat );
                return null;
            } );
        } );
    }

    private static function exists( int $cat ): ?WP_Error {
        return in_array( $cat, array_column( Products_API::rounds(), 'id' ), true ) ? null : self::refuse( 404, 'round_not_found', 'ไม่พบรอบพรีออเดอร์นี้' );
    }

    private static function failed(): WP_Error {
        return self::refuse( 500, 'save_failed', 'บันทึกไม่สำเร็จ ไม่มีอะไรเปลี่ยนแปลง กรุณาลองใหม่' );
    }

    // =========================================================================
    // Inputs of a round
    // =========================================================================

    private static function stored( int $cat ): array {
        $in = $cat ? json_decode( (string) get_term_meta( $cat, self::INPUTS, true ), true ) : null;
        return ( is_array( $in ) ? $in : [] ) + [ 'version' => 0, 'savedAt' => null, 'localShipping' => self::LOCAL_SHIPPING, 'rows' => [] ];
    }

    /** What the page sent, on top of what is stored: a row it did not send (its orders were cancelled meanwhile) keeps its values. */
    private static function inputs_of( WP_REST_Request $r, array $in ): array|WP_Error {
        $whole = static fn( $v ) => is_int( $v ) && $v >= 0 && $v <= self::MAX;
        $bad   = self::refuse( 400, 'invalid_input', 'ค่าที่กรอกต้องเป็นจำนวนเต็ม 0 – ' . number_format( self::MAX ) );
        $rows  = $r['rows'];
        $local = $r['localShipping'] ?? self::LOCAL_SHIPPING;   // left empty = the default (business-rules §2)
        if ( ! $whole( $local ) || ! is_array( $rows ) || count( $rows ) > 5000 ) return $bad;
        $in['localShipping'] = $local;
        foreach ( $rows as $key => $row ) {
            if ( ! preg_match( '/^[1-9]\d{0,18}:(\d{1,12})$/D', (string) $key, $m ) || ! is_array( $row ) ) return $bad;
            $cells = array_map( static fn( $f ) => $row[ $f ] ?? null, self::FIELDS );
            foreach ( $cells as $i => $v ) if ( ! $whole( $v ) && ! ( $v === null && $i < 2 ) ) return $bad;   // only the required two can be left open
            if ( $cells === self::defaults( (int) $m[1] ) ) unset( $in['rows'][ $key ] ); else $in['rows'][ $key ] = $cells;
        }
        return $in;
    }

    /** [ china 10%, import 20%, 0, 0 ] of a price in satang, rounded up to whole baht; whole numbers only, 0.1 × 48 is not 4.8 for a computer. */
    private static function defaults( int $satang ): array {
        return [ intdiv( $satang * 10 + 9999, 10000 ), intdiv( $satang * 20 + 9999, 10000 ), 0, 0 ];
    }

    private static function write_inputs( int $cat, array $old, array $new, string $action ): void {
        $new['version'] = $old['version'] + 1;
        $new['savedAt'] = gmdate( 'Y-m-d\TH:i:s\Z' );
        if ( ! update_term_meta( $cat, self::INPUTS, wp_json_encode( $new ) ) ) throw new RuntimeException( "bill 2: could not save the inputs of round $cat" );
        self::log( $cat, 0, $action, $old, $new );
    }

    private static function log( int $cat, int $order, string $action, array $old, array $new ): void {
        global $wpdb;
        $ok = $wpdb->insert( self::table(), [
            'round_id' => $cat, 'order_id' => $order, 'action' => $action, 'user_id' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ),
            'old_json' => wp_json_encode( $old, JSON_UNESCAPED_UNICODE ), 'new_json' => wp_json_encode( $new, JSON_UNESCAPED_UNICODE ),
        ] );
        if ( ! $ok ) throw new RuntimeException( "bill 2: could not write the log: $wpdb->last_error" );
    }

    // =========================================================================
    // Reading and working out
    // =========================================================================

    /** The whole answer for these inputs. */
    private static function state( int $cat, array $inputs ): array {
        $products = $cat ? PO_API::products( $cat ) : [];
        $elsewhere = self::elsewhere( $cat, $products );
        $rows = $orders = $prices = [];
        $unpaid = 0;
        foreach ( PO_API::orders_with( array_keys( $products ) ) as $o ) {
            if ( ! self::in_scope( $o ) ) {
                if ( ! self::rts( $o ) ) $unpaid++;
                continue;
            }
            $orders[] = self::bill( $o, $cat, $inputs, $products, $elsewhere );
            foreach ( $o->get_items() as $item ) {
                $p = $products[ $item->get_product_id() ] ?? null;
                if ( ! $p ) continue;
                $satang = self::satang( $item );
                $key    = "{$p->get_id()}:$satang";
                $rows[ $key ] ??= [
                    'key' => $key, 'sku' => (string) $p->get_sku(), 'name' => wp_specialchars_decode( $p->get_name(), ENT_QUOTES ), 'image' => self::image( $p ),
                    'price' => $satang / 100, 'options' => [], 'qty' => 0, 'defaults' => array_slice( array_combine( self::FIELDS, self::defaults( $satang ) ), 0, 2 ),
                ] + array_combine( self::FIELDS, $inputs['rows'][ $key ] ?? self::defaults( $satang ) );
                $rows[ $key ]['qty'] += (int) $item->get_quantity();
                $rows[ $key ]['options'][ self::option( $item ) ] = 1;
                $prices[ $p->get_id() ][ $satang ] = 1;
            }
        }
        $place = array_flip( array_keys( $products ) );   // by SKU, as PO_API::products()
        uksort( $rows, static fn( $a, $b ) => [ $place[ (int) $a ], (int) explode( ':', $a )[1] ] <=> [ $place[ (int) $b ], (int) explode( ':', $b )[1] ] );
        foreach ( $rows as $key => $row ) {
            unset( $row['options'][''] );
            $rows[ $key ]['options'] = count( $prices[ (int) $key ] ) > 1 ? array_map( 'strval', array_keys( $row['options'] ) ) : [];
        }
        usort( $orders, static fn( $a, $b ) => $a['id'] <=> $b['id'] );
        return [
            'rounds' => Products_API::rounds(), 'round' => $cat ?: null, 'version' => $inputs['version'], 'savedAt' => $inputs['savedAt'], 'localShipping' => $inputs['localShipping'],
            'rows' => array_values( $rows ), 'orders' => $orders, 'unpaidBill1' => $unpaid,
        ];
    }

    private static function rts( WC_Order $o ): bool {
        return $o->get_meta( '_is_rts_order', true ) === '1';
    }

    private static function in_scope( WC_Order $o ): bool {
        return ! self::rts( $o ) && ! in_array( $o->get_status(), PO_API::NOT_ORDERED, true ) && Orders_List_API::bill_state( $o, 1, $o->get_status(), false ) === 'paid';
    }

    /** Product ids that are in another round as well. */
    private static function elsewhere( int $cat, array $products ): array {
        $rounds = array_diff( array_column( Products_API::rounds(), 'id' ), [ $cat ] );
        return array_filter( array_map( static fn( $p ) => (bool) array_intersect( $p->get_category_ids(), $rounds ), $products ) );
    }

    /** The price of one piece in Bill 1, in satang so that it can be a key: what was ordered, before any discount. */
    private static function satang( WC_Order_Item_Product $item ): int {
        return $item->get_quantity() ? (int) round( (float) $item->get_subtotal() * 100 / $item->get_quantity() ) : 0;
    }

    private static function image( WC_Product $p ): string {
        return (string) wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' );
    }

    private static function option( WC_Order_Item_Product $item ): string {
        $p = $item->get_product();
        return $p instanceof WC_Product_Variation ? PO_API::option( $p ) : '';
    }

    /** One order: what its bill is with these inputs, or what it was issued as when it can no longer change. */
    private static function bill( WC_Order $o, int $cat, array $inputs, array $products, array $elsewhere ): array {
        $status  = $o->get_status();
        $raw     = (string) $o->get_meta( '_bill2_status', true );
        $visible = ! in_array( $raw, [ '', 'draft' ], true );   // as thank-you.php and my_orders_api.php
        $merged  = ( Merge_Write_API::record( $o )['slot'] ?? 0 ) === 2;
        $issued  = round( (float) $o->get_meta( '_bill2_amount', true ), 2 );
        $ours    = $visible && ! $merged && $raw === 'pending' && $status === 'pending-payment-2' && $o->get_meta( '_bill2_unit_prices_id', true ) === "round-$cat";
        $state   = match ( true ) {
            Orders_List_API::bill_state( $o, 2, $status, false ) === 'paid'                                                       => 'paid',
            $raw === 'submitted' || $status === 'wait-verify-2' || (string) $o->get_meta( '_promptpay_slip_bill2', true ) !== '' => 'verify',
            $visible                                                                                                              => 'published',
            default                                                                                                               => 'new',
        };
        $frozen = in_array( $state, [ 'paid', 'verify' ], true ) || ( $visible && ! $ours );

        $block = null;
        $lines = [];
        $was   = static fn( string $key ) => (array) json_decode( (string) $o->get_meta( $key, true ), true );
        $kept  = $frozen ? [ 'china' => $was( '_bill2_china_shipping' ), 'import' => $was( '_bill2_import_fee' ), 'extraItems' => $was( '_bill2_unit_prices' ), 'extraShipping' => $was( '_bill2_extra_shipping' ) ] : [];
        foreach ( $o->get_items() as $id => $item ) {
            $pid  = $item->get_product_id();
            $p    = $item->get_product();
            $qty  = (int) $item->get_quantity();
            $line = [ 'itemId' => $id, 'name' => wp_specialchars_decode( $item->get_name(), ENT_QUOTES ), 'option' => self::option( $item ), 'image' => $p ? self::image( $p ) : '', 'qty' => $qty, 'goods' => round( (float) $item->get_total(), 2 ) ];
            if ( $frozen ) {
                foreach ( self::FIELDS as $f ) $line[ $f ] = round( (float) ( $kept[ $f ][ $id ] ?? 0 ) * ( $f === 'extraItems' ? $qty : 1 ), 2 );   // Extra Items is the only one stored per piece
            } else {
                $satang = self::satang( $item );
                $each   = isset( $products[ $pid ] ) ? $inputs['rows'][ "$pid:$satang" ] ?? self::defaults( $satang ) : [ 0, 0, 0, 0 ];
                foreach ( self::FIELDS as $i => $f ) $line[ $f ] = (int) $each[ $i ] * $qty;
                if ( ! $p ) $block ??= 'มีสินค้าที่ไม่มีในระบบ (เพิ่มเองหรือถูกลบ)';   // the customer page cannot show such a line
                elseif ( ! isset( $products[ $pid ] ) || isset( $elsewhere[ $pid ] ) ) $block ??= array_intersect( wc_get_product_term_ids( $pid, 'product_cat' ), array_column( Products_API::rounds(), 'id' ) ) ? 'มีสินค้ามากกว่า 1 รอบในออเดอร์เดียว' : 'มีสินค้าที่ไม่อยู่ในรอบพรีออเดอร์';
            }
            $lines[] = $line;
        }

        $sum    = static fn( string $f ) => round( array_sum( array_column( $lines, $f ) ), 2 );
        $parts  = [ 'goods' => $sum( 'goods' ), 'extraItems' => $sum( 'extraItems' ), 'extraShipping' => $sum( 'extraShipping' ), 'china' => $sum( 'china' ), 'import' => $sum( 'import' ) ];
        $local  = $frozen ? round( (float) $o->get_meta( '_bill2_local_shipping', true ), 2 ) : $inputs['localShipping'];
        $adjust = round( (float) $o->get_meta( '_bill2_adjustment', true ), 2 );   // Edit Bill's; the amount includes it, never below 0, as update_order_bill()
        $amount = $frozen ? $issued : max( 0, round( $parts['extraItems'] + $parts['extraShipping'] + $parts['china'] + $parts['import'] + $local + $adjust, 2 ) );
        if ( ! $frozen ) {
            if ( $visible && round( $amount * 100 ) !== round( $issued * 100 ) ) $state = 'edited';
            if ( $amount <= 0 ) $block ??= 'ยอดบิลเป็น 0 บาท';
        }
        if ( $merged && $state !== 'paid' && $state !== 'verify' ) $block = 'เป็นบิลรวม แก้ได้ที่ Edit Bill เท่านั้น';
        elseif ( $state === 'published' && ! $ours )               $block = 'ออกบิลจากหน้าเดิม ยอดคงเดิม';
        elseif ( $state === 'new' && ! in_array( $status, [ 'paid-1', 'pending-payment-2' ], true ) ) $block = 'สถานะออเดอร์นี้ออกบิลไม่ได้';

        return [
            'id' => $o->get_id(), 'no' => Orders_List_API::order_no( $o->get_id() ), 'memberNo' => $o->get_customer_id(), 'name' => Orders_API::get_billing_name( $o ),
            'state' => $state, 'block' => $block, 'canRecall' => $ours && in_array( $state, [ 'published', 'edited' ], true ), 'amount' => $amount, 'customerAmount' => $visible ? $issued : null, 'lines' => $lines,
        ] + $parts + [ 'localShipping' => $local, 'adjustment' => $adjust, 'adjustmentReason' => (string) $o->get_meta( '_bill2_adjustment_reason', true ) ];
    }

    // =========================================================================
    // Writing orders — only from each_order()
    // =========================================================================

    /** The keys and shapes thank-you.php, my-orders, Edit Bill and Merge Bills read: by order item, line totals, except _bill2_unit_prices (Extra Items) which is per piece. */
    private static function issue( WC_Order $o, array $bill, int $cat ): void {
        $old = self::snapshot( $o );
        $by  = static fn( string $f ) => wp_json_encode( array_column( $bill['lines'], $f, 'itemId' ) );
        $o->update_meta_data( '_bill2_unit_prices', wp_json_encode( array_combine( array_column( $bill['lines'], 'itemId' ), array_map( static fn( $l ) => $l['qty'] ? intdiv( $l['extraItems'], $l['qty'] ) : 0, $bill['lines'] ) ) ) );
        $o->update_meta_data( '_bill2_china_shipping', $by( 'china' ) );
        $o->update_meta_data( '_bill2_import_fee', $by( 'import' ) );
        $o->update_meta_data( '_bill2_extra_shipping', $by( 'extraShipping' ) );
        $o->update_meta_data( '_bill2_local_shipping', $bill['localShipping'] );
        $o->update_meta_data( '_bill2_amount', $bill['amount'] );
        $o->update_meta_data( '_bill2_unit_prices_id', "round-$cat" );
        $o->update_meta_data( '_bill2_paid_at', '' );
        $o->update_meta_data( '_bill2_status', 'pending' );
        if ( $o->get_status() !== 'pending-payment-2' ) $o->set_status( 'pending-payment-2', 'เผยแพร่บิล 2', true );
        $o->save();
        self::verify( $o, 'publish', $cat, $old, [ 'status' => 'pending-payment-2', '_bill2_status' => 'pending', '_bill2_amount' => (string) $bill['amount'] ] );
    }

    /** Back to "Bill 1 paid": the status hook in bill-meta.php removes the bill. What Edit Bill adjusted is not on this page, so it has to survive for the next publish. */
    private static function take_back( WC_Order $o, int $cat ): void {
        $old  = self::snapshot( $o );
        $keep = array_filter( [ '_bill2_adjustment' => $o->get_meta( '_bill2_adjustment', true ), '_bill2_adjustment_reason' => $o->get_meta( '_bill2_adjustment_reason', true ) ], static fn( $v ) => (string) $v !== '' );
        $o->update_status( 'paid-1', 'ดึงบิล 2 กลับเป็นร่าง', true );
        Merge_Write_API::forget( [ $o->get_id() ] );
        $o = wc_get_order( $o->get_id() );
        foreach ( $keep as $key => $v ) $o->update_meta_data( $key, $v );
        $o->save();
        self::verify( $o, 'recall', $cat, $old, [ 'status' => 'paid-1', '_bill2_status' => '', '_bill2_amount' => '' ] + $keep );
    }

    private static function snapshot( WC_Order $o ): array {
        $out = [ 'status' => $o->get_status() ];
        foreach ( [ '_bill2_status', '_bill2_amount', '_bill2_local_shipping', '_bill2_unit_prices', '_bill2_china_shipping', '_bill2_import_fee', '_bill2_extra_shipping', '_bill2_unit_prices_id', '_bill2_adjustment', '_bill2_adjustment_reason' ] as $key ) $out[ $key ] = (string) $o->get_meta( $key, true );
        return $out;
    }

    /** WC_Order::save() logs an error instead of throwing it, so read the order again before it counts as written. */
    private static function verify( WC_Order $o, string $action, int $cat, array $old, array $want ): void {
        Merge_Write_API::forget( [ $o->get_id() ] );
        $new = self::snapshot( wc_get_order( $o->get_id() ) );
        foreach ( $want as $key => $v ) if ( $new[ $key ] !== (string) $v ) throw new RuntimeException( "bill 2: order {$o->get_id()} was not saved ($action, $key)" );
        self::log( $cat, $o->get_id(), $action, $old, $new );
    }

    /**
     * Each order alone, committed by itself: one that fails or is busy is listed and the rest goes on; publishing again picks it up.
     * Under the customer's lock (the one slip uploads, Edit Bill and Merge Bills take) and from the order as it is now, not as the page showed it.
     */
    private static function each_order( int $cat, array $inputs, array $ids, callable $do ): array {
        wc_set_time_limit( 0 );
        $products  = PO_API::products( $cat );
        $elsewhere = self::elsewhere( $cat, $products );
        $done      = 0;
        $skipped   = [];
        foreach ( $ids as $id ) {
            $customer = wc_get_order( $id )->get_customer_id();
            $why      = 'กำลังตรวจสลิปหรือมีรายการอื่นของลูกค้าคนนี้ทำอยู่ ลองใหม่อีกครั้ง';
            if ( ! $customer || Merge_Write_API::hold( $customer, 2 ) !== '0' ) {
                $why = 'บันทึกไม่สำเร็จ ลองใหม่อีกครั้ง';
                self::transaction( static function () use ( $id, $cat, $inputs, $products, $elsewhere, $do, &$why ) {
                    Merge_Write_API::forget( [ $id ] );
                    $o   = wc_get_order( $id );
                    $why = $o && self::in_scope( $o ) ? $do( $o, self::bill( $o, $cat, $inputs, $products, $elsewhere ) ) : 'ออเดอร์นี้เปลี่ยนสถานะไปแล้ว';
                } ) || $why = 'บันทึกไม่สำเร็จ ลองใหม่อีกครั้ง';
                Merge_Write_API::forget( [ $id ] );   // the cache may hold what a ROLLBACK took back
                if ( $customer ) Merge_Write_API::release( $customer );
            }
            if ( $why === null ) $done++; else $skipped[] = [ 'id' => $id, 'no' => Orders_List_API::order_no( $id ), 'reason' => $why ];
        }
        return [ 'done' => $done, 'skipped' => $skipped ] + self::state( $cat, self::stored( $cat ) );
    }

    /** true = committed · false = something threw: nothing is left behind and the reason is in the error log. */
    private static function transaction( callable $do ): bool {
        global $wpdb;
        $retries = $wpdb->reconnect_retries;
        try {
            $wpdb->reconnect_retries = 0;   // a new connection would go on outside the transaction
            $wpdb->query( 'SET autocommit = 0' );
            $do();
            if ( $wpdb->query( 'COMMIT' ) === false ) throw new RuntimeException( 'bill 2: COMMIT failed' );
            return true;
        } catch ( Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( $e->getMessage() );
            return false;
        } finally {
            $wpdb->query( 'SET autocommit = 1' );
            $wpdb->reconnect_retries = $retries;
        }
    }

    /** One write per round at a time, and only from a page that loaded the inputs as they are now. $do( round id, stored inputs ). */
    private static function locked( WP_REST_Request $r, callable $do ): array|WP_Error {
        global $wpdb;
        $cat = $r['round'];
        if ( $no = self::exists( $cat ) ) return $no;
        $lock = 'jn_bill2_' . substr( md5( DB_NAME ), 0, 8 ) . "_$cat";   // GET_LOCK names are server-wide
        if ( $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) !== '1' ) return self::refuse( 503, 'busy', 'มีแอดมินคนอื่นกำลังบันทึกรอบนี้อยู่ กรุณาลองใหม่' );
        try {
            wp_cache_delete( $cat, 'term_meta' );   // read before the lock, maybe
            $inputs = self::stored( $cat );
            if ( $inputs['version'] !== $r['version'] ) return self::refuse( 409, 'changed', 'มีแอดมินคนอื่นบันทึกรอบนี้ไปแล้ว ค่าของคุณยังไม่ถูกบันทึก กรุณาโหลดค่าล่าสุดก่อน' );
            return $do( $cat, $inputs );
        } finally {
            wp_cache_delete( $cat, 'term_meta' );   // it may hold what a ROLLBACK took back
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }
}

Bill2_API::init();
