<?php
/**
 * Bill 2 Unit Prices (Trello "Bill 2 Redesign"): the Thai bill of a pre-order round, entered per piece and worked out here, never in the page.
 * What the bigboss page "Bill 2 Unit Prices" talks to. Pieces refunded or held back after the bill is paid: Bill2_After.
 *
 *   GET  /wp-json/jaonaichan/v1/bill2/round?round=<category id>                 no round = the newest round → State
 *   POST /wp-json/jaonaichan/v1/bill2/preview { round, localShipping int|null (null = the default 30), rows, lines { order item id: {ship, hold, refund, reason out|damaged|short} = what the admin split by hand, or null = no longer by hand },
 *                                                rewards { order id: Reward[] = all of them for that order, [] = none }, optional: an order left out keeps what is saved }
 *                                                                                → State as if these inputs were saved; writes nothing
 *   POST /wp-json/jaonaichan/v1/bill2/draft   { round, version, localShipping, rows, lines, rewards }  saves the inputs only: no order is touched, so the customer sees nothing → State
 *   POST /wp-json/jaonaichan/v1/bill2/publish { the same }                       saves the inputs, then issues the bills that are new and updates the unpaid ones that changed → State + { done, skipped [{id,no,reason}] }
 *   POST /wp-json/jaonaichan/v1/bill2/recall  { round, version, orderId?, extra? }  takes unpaid bills back (one, or all; extra = the number of an extra bill of that order) → State + { done, skipped }
 *     404 round_not_found · 400 invalid_input · 409 changed (another admin wrote since version) / missing { data.missing [{key,sku,name,price,fields}] } / outdated (a page from before `lines`) /
 *     quantity_changed (a split does not add up to the pieces of the order any more) / reward_locked (rewards of an order whose bill can no longer change) · 503 busy · 500 save_failed
 *   State = { rounds [{id,name}] newest first, round id|null, version int (0 = never saved), savedAt ISO UTC|null, localShipping int, rows Row[], carryRows Row[], orders Order[], unpaidBill1 int (orders of the round not counted yet) }
 *   Row   = { key "product:price in satang", sku, name, image, price, options [text] (only when the product has more than one price), qty = ship + hold + refund, defaults {china,import}, china int|null, import int|null,
 *             extraItems, extraShipping, po [{option, got, short (paid for but not bought), over (not bought and not refunded either)}] confirmed Purchase Order lines that are short }
 *   Order = { id, no, memberNo, name, paidAt ISO UTC (Bill 1), state new|edited|published|verify|paid|packed (nothing to pay, and packing has begun), block text|null (why publish leaves it alone), canRecall, locked,
 *             amount (below 0 = the shop owes it), customerAmount (what the customer sees now)|null, lines [{itemId, key (its row), name, option, image, qty, ship, hold, refund, reason, refundAmount, edited, stale, goods,
 *             extraItems, extraShipping, china, import, after {refund, hold, reason, each, max}|null (Bill2_After: pieces refunded or held back after it was paid; not in the numbers before it)}] line totals, goods, extraItems, extraShipping, china, import, refundAmount, localShipping, adjustment, adjustmentReason,
 *             canRefund (its pieces can still be refunded or held back, or that undone), afterAmount (what the shop owes for them), returned (what of both, amount below 0 and afterAmount, was transferred to the customer already),
 *             rewards Reward[], discount (their sum), canReward (they can still change; never on an extra bill),
 *             gifts [{order (the id of the one that gave it), from ("" = this bill, else the round of the earlier order), reason (its name), qty, later (this bill ships nothing: it goes with a later round)}] }
 *   Reward = { type discount|freeShipping|gift, amount whole baht (0 for the others), reason text the customer reads, qty (only of a gift, whose reason is its name) }. A gift changes no amount and pays no parcel: see Bill2_Gifts. freeShipping: localShipping and the Extra Shipping of every line of that bill are 0, held pieces of earlier rounds with it.
 *   Held pieces of earlier rounds: carryRows = Row with a key "cproduct:price" and from [round it was held in]. Their lines have that key and from, no, paidAt (Bill 1) of the order they were bought in, and locked when nothing here changes them any more.
 *             Such a line also has paid, each (each only while it can change) when some of its pieces were held back after their bill was paid: how many (what ships first, then what is refunded, then what is held) and what the customer paid for one, fees included. They have no fees here,
 *             and a refund of one gives back each.
 *             They are on the bill of the customer's order in this round, or on one more Order per bill of their own, after the others: extra = its number, 0 = not issued yet (null = the order's own Bill 2),
 *             from, state also waiting (nothing arrived: no bill), id / no = the order they were bought in. rows and lines are sent and stored together with the others.
 *
 * Which orders: pre-order, with a product of the round, Bill 1 paid, not cancelled.
 * Bill = Σ (china + import + extraItems + extraShipping) × pieces shipped + localShipping per order when a piece of its own ships (held ones of earlier rounds do not count) − price × pieces refunded − discounts + Edit Bill's adjustment.
 *   above 0: the customer pays · 0 or less: _bill2_status "no-payment" and never a payment; with pieces to ship the order goes to paid-2, the pack queue, without any it stays paid-1, or goes to pending-refund when nothing is held either and the shop owes money (Refunds_API::follow()).
 * new = the customer does not see it (old drafts too, whatever they held) · edited = visible, unpaid, and the inputs give another bill · verify / paid / packed = never touched, shown as stored.
 * Every piece is shipped, held or refunded: see allocate(). What the admin set by hand is stored with the inputs, what comes from the Purchase Order is worked out every time. Publish writes the result on the order
 * (_bill2_lines, read with lines_of()); the customer's page and Pack Order know only that. A visible bill without it (from before) ships everything, whatever the Purchase Order says.
 * Held pieces stay held until the admin says in a later round that they arrived (ship) or never will (refund). They are then on the Bill 2 of the customer's order in that round while it can change (Bill2_Carry, see bearer()), or else on an extra bill
 * of the order they were bought in (Extra_Bill_API). Either way that order's Bill 2 is never written again and frozen here from then on; the Purchase Order of the later round has nothing to do with these pieces.
 * Inputs: term meta on the round category, one JSON { version, savedAt, localShipping, rows: key → [china, import, extraItems, extraShipping], lines: item id → [ship, hold, refund, reason], rewards: order id → Reward[] }. Only rows that differ from the defaults are kept, so a late order starts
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
    const REASONS        = [ 'out' => 'สินค้าหมด', 'damaged' => 'สินค้าเสียหาย', 'short' => 'ร้านส่งไม่ครบ' ];   // why pieces are refunded; the customer reads it
    const NO_PAYMENT     = 'no-payment';   // _bill2_status of a published bill of 0 or less: visible, and no money was received
    const LINES          = '_bill2_lines';
    const REWARDS        = '_bill2_rewards';   // the discounts, free shipping and gifts of the published bill, read with rewards()
    const REWARDS_MAX    = 20;                 // per order
    const REASON_MAX     = 60;
    const GIFT_MAX       = 80;                 // letters of its name
    const ISSUABLE       = [ 'paid-1', 'pending-payment-2' ];   // where an order gets its first Bill 2
    const NO_PRODUCT     = 'มีสินค้าที่ไม่มีในระบบ (เพิ่มเองหรือถูกลบ)';
    // everything a bill leaves on an order
    const KEYS           = [ '_bill2_status', '_bill2_amount', '_bill2_paid_at', '_bill2_published_at', self::LINES, '_bill2_unit_prices', '_bill2_unit_prices_id', '_bill2_china_shipping', '_bill2_import_fee', '_bill2_extra_shipping',
        '_bill2_local_shipping', '_bill2_adjustment', '_bill2_adjustment_reason', self::REWARDS, Bill2_Carry::KEY, Bill2_Gifts::KEY ];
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
        foreach ( [ 'preview' => [], 'draft' => [ 'version' => $id + [ 'required' => true ] ], 'publish' => [ 'version' => $id + [ 'required' => true ] ], 'recall' => [ 'version' => $id + [ 'required' => true ], 'orderId' => $id + [ 'default' => 0 ], 'extra' => $id + [ 'default' => 0 ] ] ] as $action => $args ) {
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
        return ( $cat ? self::exists( $cat ) : null ) ?? self::state( self::load( $cat ), self::stored( $cat ) );
    }

    public static function preview( WP_REST_Request $r ): array|WP_Error {
        if ( $no = self::exists( $r['round'] ) ) return $no;
        $inputs = self::inputs_of( $r, self::stored( $r['round'] ) );
        return is_wp_error( $inputs ) ? $inputs : self::state( self::load( $r['round'] ), $inputs );
    }

    /** The inputs of a write. The page from before `lines` does not know that pieces are held or refunded, so it may not save or publish; its preview is let through, or it would only say "failed". */
    private static function checked( WP_REST_Request $r, array $old, array $round ): array|WP_Error {
        if ( ! is_array( $r['lines'] ) ) return self::refuse( 409, 'outdated', 'หน้านี้เป็นเวอร์ชันเก่า ยังไม่ได้บันทึก กรุณารีเฟรชหน้าแล้วลองใหม่' );
        $new = self::inputs_of( $r, $old );
        if ( is_wp_error( $new ) ) return $new;
        $lines = [];   // only of orders whose bill can still change: one that was paid meanwhile is left alone, as with the prices
        foreach ( $round['orders'] as $o ) {
            if ( self::standing( $o, $round['cat'] )['frozen'] ) continue;
            foreach ( array_intersect_key( $o->get_items(), $r['lines'] ) as $id => $item ) {
                unset( $old['lines'][ $id ] );
                if ( $r['lines'][ $id ] === null ) continue;
                $lines[ $id ] = $new['lines'][ $id ];
                if ( array_sum( array_slice( $lines[ $id ], 0, 3 ) ) !== (int) $item->get_quantity() ) return self::refuse( 409, 'quantity_changed', 'จำนวน ส่ง + ค้าง + คืนเงิน ไม่ตรงกับที่สั่งใน ' . Orders_List_API::order_no( $o->get_id() ) . ' ยังไม่ได้บันทึก กรุณาโหลดค่าล่าสุดแล้วแยกรายคนใหม่' );
            }
        }
        foreach ( $round['held'] as $o ) {
            foreach ( array_intersect_key( self::open_pieces( $o, $round, $new, self::bearer( $o, $round ) ), $r['lines'] ) as $id => $l ) {
                unset( $old['lines'][ $id ] );
                if ( $r['lines'][ $id ] === null ) continue;
                $lines[ $id ] = $new['lines'][ $id ];
                if ( array_sum( array_slice( $lines[ $id ], 0, 3 ) ) !== $l['ship'] + $l['hold'] + $l['refund'] ) return self::refuse( 409, 'quantity_changed', 'จำนวนที่ยังค้างใน ' . Orders_List_API::order_no( $o->get_id() ) . ' เปลี่ยนไปแล้ว ยังไม่ได้บันทึก กรุณาโหลดค่าล่าสุดแล้วแยกรายคนใหม่' );
            }
        }
        foreach ( array_keys( $r['rewards'] ?? [] ) as $id ) {
            if ( ( $new['rewards'][ $id ] ?? [] ) === ( $old['rewards'][ $id ] ?? [] ) ) continue;
            $o = current( array_filter( $round['orders'], static fn( $o ) => $o->get_id() === $id ) );
            if ( ! $o || ! self::can_change( $o, $round ) ) return self::refuse( 409, 'reward_locked', 'บิลของ ' . Orders_List_API::order_no( $id ) . ' เปลี่ยนไม่ได้แล้ว (เช่น จ่ายแล้ว ส่งสลิปแล้ว แพ็คแล้ว หรือรวมบิล) จึงแก้ของรางวัล / ส่วนลดของออเดอร์นี้ไม่ได้ ยังไม่ได้บันทึก กรุณาตรวจรายการแล้วลองใหม่' );
        }
        return [ 'lines' => $lines + $old['lines'] ] + $new;
    }

    public static function draft( WP_REST_Request $r ): array|WP_Error {
        return self::locked( $r, static function ( int $cat, array $old ) use ( $r ) {
            $round = self::load( $cat );
            $new   = self::checked( $r, $old, $round );
            if ( is_wp_error( $new ) ) return $new;
            $ok = self::transaction( static fn() => self::write_inputs( $cat, $old, $new, 'save' ) );
            return $ok ? self::state( $round, self::stored( $cat ) ) : self::failed();
        } );
    }

    public static function publish( WP_REST_Request $r ): array|WP_Error {
        return self::locked( $r, static function ( int $cat, array $old ) use ( $r ) {
            $round = self::load( $cat );
            $new   = self::checked( $r, $old, $round );
            if ( is_wp_error( $new ) ) return $new;
            $state   = self::state( $round, $new );
            $missing = [];
            foreach ( [ ...$state['rows'], ...$state['carryRows'] ] as $row ) {
                if ( ! ( $row['due'] ?? $row['ship'] ) ) continue;   // nothing to pay fees on
                $fields = array_values( array_filter( array_keys( self::REQUIRED ), static fn( $f ) => $row[ $f ] === null ) );
                if ( $fields ) $missing[] = array_intersect_key( $row, [ 'key' => 1, 'sku' => 1, 'name' => 1, 'price' => 1 ] ) + [ 'fields' => $fields ];
            }
            if ( $missing ) return self::refuse( 409, 'missing', 'ยังระบุค่าส่งจีนหรือค่านำเข้าไม่ครบ จึงยังไม่ได้เผยแพร่ ถ้าไม่มีให้ใส่ 0', [ 'missing' => $missing ] );

            // the inputs first: when an order below fails, they are what "publish the rest" goes on with
            if ( ! self::transaction( static fn() => self::write_inputs( $cat, $old, $new, 'publish' ) ) ) return self::failed();
            $due = array_filter( $state['orders'], static fn( $o ) => in_array( $o['state'], [ 'new', 'edited' ], true ) );
            return self::each_order( $round, $new, $due, static function ( WC_Order $o, ?array $bill ) use ( $cat ) {
                if ( ! $bill || ! in_array( $bill['state'], [ 'new', 'edited' ], true ) ) return 'บิลนี้เปลี่ยนไประหว่างเผยแพร่ (เช่น ลูกค้าเพิ่งส่งสลิป)';
                if ( $bill['block'] ) return $bill['block'];
                if ( $bill['extra'] === null ) self::issue( $o, $bill, $cat );
                else self::issue_extra( $o, $bill, $cat );
                return null;
            } );
        } );
    }

    public static function recall( WP_REST_Request $r ): array|WP_Error {
        return self::locked( $r, static function ( int $cat, array $inputs ) use ( $r ) {
            $round  = self::load( $cat );
            $orders = array_filter( self::state( $round, $inputs )['orders'], static fn( $o ) => $r['orderId'] ? $o['id'] === $r['orderId'] && (int) $o['extra'] === $r['extra'] : $o['canRecall'] );
            if ( ! $orders ) return self::refuse( 409, 'nothing_to_recall', 'ไม่มีบิลที่ดึงกลับได้' );
            if ( ! self::transaction( static fn() => self::write_inputs( $cat, $inputs, $inputs, 'recall' ) ) ) return self::failed();   // a new version: the other admin's page is out of date now
            return self::each_order( $round, $inputs, $orders, static function ( WC_Order $o, ?array $bill ) use ( $cat ) {
                if ( ! $bill || ! $bill['canRecall'] ) return ( $bill['state'] ?? '' ) === 'packed' ? ( Refunds_API::sent( $o, 'bill' . ( $bill['extra'] ?? 2 ) ) ? 'บันทึกโอนคืนลูกค้าแล้ว ดึงกลับไม่ได้' : 'แพ็คแล้ว ดึงกลับไม่ได้' ) : $bill['block'] ?? 'ลูกค้าจ่ายหรือส่งสลิปแล้ว ดึงกลับไม่ได้';
                if ( $bill['extra'] === null ) self::take_back( $o, $cat );
                else self::put_extra( $o, $bill['extra'], null, $cat, 'recall' );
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
        return ( is_array( $in ) ? $in : [] ) + [ 'version' => 0, 'savedAt' => null, 'localShipping' => self::LOCAL_SHIPPING, 'rows' => [], 'lines' => [], 'rewards' => [] ];
    }

    /** What the page sent, on top of what is stored: a row or line it did not send (its orders were cancelled meanwhile, or nobody touched it) keeps its values. */
    private static function inputs_of( WP_REST_Request $r, array $in ): array|WP_Error {
        $whole = static fn( $v ) => is_int( $v ) && $v >= 0 && $v <= self::MAX;
        $bad   = self::refuse( 400, 'invalid_input', 'ค่าที่กรอกต้องเป็นจำนวนเต็ม 0 – ' . number_format( self::MAX ) );
        $rows  = $r['rows'];
        $local = $r['localShipping'] ?? self::LOCAL_SHIPPING;   // left empty = the default (business-rules §2)
        if ( ! $whole( $local ) || ! is_array( $rows ) || count( $rows ) > 5000 ) return $bad;
        $in['localShipping'] = $local;
        foreach ( $rows as $key => $row ) {
            if ( ! preg_match( '/^c?[1-9]\d{0,18}:(\d{1,12})$/D', (string) $key, $m ) || ! is_array( $row ) ) return $bad;   // c = pieces held in an earlier round
            $cells = array_map( static fn( $f ) => $row[ $f ] ?? null, self::FIELDS );
            foreach ( $cells as $i => $v ) if ( ! $whole( $v ) && ! ( $v === null && $i < 2 ) ) return $bad;   // only the required two can be left open
            if ( $cells === self::defaults( (int) $m[1] ) ) unset( $in['rows'][ $key ] ); else $in['rows'][ $key ] = $cells;
        }
        $lines = $r['lines'] ?? [];
        if ( ! is_array( $lines ) || count( $lines ) > 5000 ) return $bad;
        foreach ( $lines as $id => $line ) {
            if ( ! is_int( $id ) || $id < 1 || ! ( $line === null || is_array( $line ) ) ) return $bad;
            if ( $line === null ) {
                unset( $in['lines'][ $id ] );
                continue;
            }
            $split  = array_map( static fn( $f ) => $line[ $f ] ?? null, [ 'ship', 'hold', 'refund' ] );
            $reason = $line['reason'] ?? '' ?: 'out';
            if ( array_filter( $split, $whole ) !== $split || ! is_string( $reason ) || ! isset( self::REASONS[ $reason ] ) ) return $bad;
            $in['lines'][ $id ] = [ ...$split, $split[2] ? $reason : '' ];
        }
        $all = $r['rewards'] ?? [];   // not sent = a page from before them: everything stays
        if ( ! is_array( $all ) || count( $all ) > 5000 ) return $bad;
        foreach ( $all as $id => $sent ) {
            $rewards = is_int( $id ) && $id > 0 ? self::rewards_in( $sent ) : null;
            if ( $rewards === null ) return self::refuse( 400, 'invalid_input', 'ของรางวัลต้องมีชื่อไม่เกิน ' . self::GIFT_MAX . ' ตัวอักษรและจำนวนอย่างน้อย 1 ส่วนลดต้องเป็นจำนวนเต็ม 1 – ' . number_format( self::MAX ) . ' บาท เหตุผลไม่เกิน ' . self::REASON_MAX . ' ตัวอักษร และไม่เกิน ' . self::REWARDS_MAX . ' รายการต่อออเดอร์' );
            $o = wc_get_order( $id );
            $in['rewards'] = array_diff_key( $in['rewards'], array_flip( $o ? self::merged_from( $o ) : [ $id ] ) );
            if ( $rewards ) $in['rewards'][ $id ] = $rewards;
        }
        return $in;
    }

    /** Reward[] as it is stored, null = not a valid list. */
    private static function rewards_in( $sent ): ?array {
        if ( ! is_array( $sent ) || ! array_is_list( $sent ) || count( $sent ) > self::REWARDS_MAX ) return null;
        $out = [];
        foreach ( $sent as $one ) {
            $type = is_array( $one ) ? $one['type'] ?? '' : '';
            if ( $type === 'freeShipping' ) {
                $out[] = [ 'type' => $type, 'amount' => 0, 'reason' => '' ];
                continue;
            }
            $gift   = $type === 'gift';
            $n      = $one[ $gift ? 'qty' : 'amount' ] ?? null;
            $reason = $one['reason'] ?? '';
            if ( ! ( $gift || $type === 'discount' ) || ! is_int( $n ) || $n < 1 || $n > self::MAX || ! is_string( $reason ) ) return null;
            $reason = trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', $reason ) );
            if ( mb_strlen( $reason ) > ( $gift ? self::GIFT_MAX : self::REASON_MAX ) || ( $gift && $reason === '' ) ) return null;
            $out[] = $gift ? [ 'type' => $type, 'amount' => 0, 'reason' => $reason, 'qty' => $n ] : [ 'type' => $type, 'amount' => $n, 'reason' => $reason ];
        }
        return self::one_free( $out );
    }

    /** Free shipping counts once, however often it is there. */
    private static function one_free( array $rewards ): array {
        $free = false;
        return array_values( array_filter( $rewards, static function ( $r ) use ( &$free ) {
            if ( $r['type'] !== 'freeShipping' ) return true;
            return ! $free && $free = true;
        } ) );
    }

    /** The order, and the ones that were merged into it before Bill 2: what was entered for them goes with their items. */
    private static function merged_from( WC_Order $o ): array {
        return array_values( array_unique( [ $o->get_id(), ...array_values( Merge_Write_API::record( $o )['items'] ?? [] ) ] ) );
    }

    /** What is entered for the bill of this order. */
    private static function rewards_entered( WC_Order $o, array $inputs ): array {
        return self::one_free( array_merge( ...array_map( static fn( $id ) => $inputs['rewards'][ $id ] ?? [], self::merged_from( $o ) ) ) );
    }

    /** What the published bill has. */
    public static function rewards( WC_Order $o ): array {
        return json_decode( (string) $o->get_meta( self::REWARDS, true ), true ) ?: [];
    }

    public static function has_free_shipping( array $rewards ): bool {
        return in_array( 'freeShipping', array_column( $rewards, 'type' ), true );
    }

    /** [ china 10%, import 20%, 0, 0 ] of a price in satang, rounded up to whole baht; whole numbers only, 0.1 × 48 is not 4.8 for a computer. */
    private static function defaults( int $satang ): array {
        return [ intdiv( $satang * 10 + 9999, 10000 ), intdiv( $satang * 20 + 9999, 10000 ), 0, 0 ];
    }

    private static function write_inputs( int $cat, array $old, array $new, string $action ): void {
        $new['version'] = $old['version'] + 1;
        $new['savedAt'] = gmdate( 'Y-m-d\TH:i:s\Z' );
        if ( ! update_term_meta( $cat, self::INPUTS, wp_slash( wp_json_encode( $new ) ) ) ) throw new RuntimeException( "bill 2: could not save the inputs of round $cat" );
        self::log( $cat, 0, $action, $old, $new );
    }

    public static function log( int $cat, int $order, string $action, array $old, array $new ): void {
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

    /** The round as it is in the shop: products, orders in scope, open = the ones whose Bill 1 is not paid, supply = what the confirmed Purchase Order got. */
    private static function load( int $cat ): array {
        $products = $cat ? PO_API::products( $cat ) : [];
        $round    = [ 'cat' => $cat, 'products' => $products, 'elsewhere' => self::elsewhere( $cat, $products ), 'supply' => $cat ? PO_API::supply( $cat ) : [], 'orders' => [], 'open' => [] ];
        foreach ( PO_API::orders_with( array_keys( $products ) ) as $o ) {
            if ( self::in_scope( $o ) ) $round['orders'][] = $o;
            elseif ( ! self::rts( $o ) ) $round['open'][] = $o;
        }
        return $round + [ 'held' => $cat ? self::held( $cat ) : [], 'givers' => $cat ? self::givers( $cat ) : [], 'carriers' => $cat ? Bill2_Carry::carriers() : [] ];
    }

    /** The round with everything of this order's customer as it is now, not as load() found it. Only under the customer's lock: two rounds can be open at a time, and both could bill the same held piece. */
    private static function fresh( array $round, int $id, int $customer ): array {
        $mine = static fn( $o ) => $customer ? $o->get_customer_id() === $customer : $o->get_id() === $id;   // two guests are not one customer
        $all  = array_merge( $round['orders'], $round['held'], $round['givers'], $round['carriers'], $customer ? Bill2_Carry::carriers( $customer ) : [], ...array_map( [ Bill2_Gifts::class, 'takers' ], array_filter( $round['givers'], $mine ) ) );
        Merge_Write_API::forget( [ $id, ...array_map( static fn( $o ) => $o->get_id(), array_filter( $all, $mine ) ) ] );
        $round['givers'] = array_filter( $round['givers'], $mine );   // given() asks per giver, and this runs per bill
        foreach ( [ 'orders', 'held', 'givers' ] as $list ) {
            $now = array_map( static fn( $o ) => $mine( $o ) ? wc_get_order( $o->get_id() ) : $o, $round[ $list ] );
            $round[ $list ] = array_values( array_filter( $now, static fn( $o ) => $o && ( ! $mine( $o ) || self::in_scope( $o ) ) ) );
        }
        $round['carriers'] = [ ...array_filter( $round['carriers'], static fn( $o ) => ! $mine( $o ) ), ...( $customer ? Bill2_Carry::carriers( $customer ) : [] ) ];
        return $round;
    }

    /** The orders of earlier rounds that hold pieces back, on their published Bill 2 or since it was paid, oldest first; whether some are still open is worked out in open_pieces(). */
    private static function held( int $cat ): array {
        $some = static fn( string $key ) => [ 'key' => $key, 'value' => '"hold":[1-9]', 'compare' => 'REGEXP' ];
        return self::earlier( $cat, [ 'relation' => 'OR', $some( self::LINES ), $some( Bill2_After::KEY ) ] );
    }

    /** The orders of earlier rounds whose published Bill 2 has a gift it does not send, oldest first; which bill gets it is worked out in given(). */
    private static function givers( int $cat ): array {
        return array_values( array_filter( self::earlier( $cat, [ [ 'key' => self::REWARDS, 'value' => '"type":"gift"', 'compare' => 'REGEXP' ] ] ), [ Bill2_Gifts::class, 'waiting' ] ) );
    }

    private static function earlier( int $cat, array $meta ): array {
        $rounds = array_column( Products_API::rounds(), 'id' );
        $later  = array_slice( $rounds, 0, array_search( $cat, $rounds, true ) + 1 );   // newest first: this round and the ones after it
        $orders = wc_get_orders( [ 'type' => 'shop_order', 'status' => 'any', 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'meta_query' => $meta ] );
        return array_values( array_filter( $orders, static fn( $o ) => self::in_scope( $o ) && ! in_array( self::round_id( $o ), $later, true ) ) );
    }

    /** The round that issued its Bill 2, 0 = none did or it is a bill from before (its id is a time stamp). */
    public static function round_id( WC_Order $o ): int {
        return preg_match( '/^round-(\d+)$/', (string) $o->get_meta( '_bill2_unit_prices_id', true ), $m ) ? (int) $m[1] : 0;
    }

    /**
     * Whether its Bill 2 was issued by another round: the product was sold again, and these pieces, also the held ones, came or come with the Purchase Order of that round and not of this one. A bill that was taken back does not count.
     * PO_API counts with it too, so that both pages mean the same orders.
     * shortcut: a bill from before does not say its round and counts as this one's; a merged bill counts as the round of its main order. Keep the round per item when that is not enough.
     */
    public static function of_other_round( WC_Order $o, int $cat ): bool {
        return ! in_array( self::round_id( $o ), [ 0, $cat ], true ) && self::standing( $o, $cat )['frozen'];
    }

    /** "26" of "สินค้าพรีออเดอร์รอบ 26". */
    private static function round_label( int $cat ): string {
        $name = (string) ( array_column( Products_API::rounds(), 'name', 'id' )[ $cat ] ?? '' );
        return preg_match( '/(\d+)\s*$/u', $name, $m ) ? $m[1] : ( $name ?: '-' );
    }

    /** The whole answer for these inputs. */
    private static function state( array $round, array $inputs ): array {
        $products = $round['products'];
        $splits   = self::allocate( $round, $inputs );
        $round['gifts'] = self::given( $round, $inputs, $splits );
        $rows     = $orders = $prices = $pieces = $options = [];
        foreach ( $round['orders'] as $o ) {
            $orders[] = array_diff_key( self::bill( $o, $round, $inputs, $splits ), [ 'carry' => 1 ] );
            $other    = self::of_other_round( $o, $round['cat'] );
            foreach ( $o->get_items() as $id => $item ) {
                $p = $products[ $item->get_product_id() ] ?? null;
                if ( ! $p ) continue;
                $satang = self::satang( $item );
                $key    = "{$p->get_id()}:$satang";
                $rows[ $key ] ??= [
                    'key' => $key, 'sku' => (string) $p->get_sku(), 'name' => wp_specialchars_decode( $p->get_name(), ENT_QUOTES ), 'image' => self::image( $p ),
                    'price' => $satang / 100, 'options' => [], 'qty' => 0, 'ship' => 0, 'hold' => 0, 'refund' => 0, 'defaults' => array_slice( array_combine( self::FIELDS, self::defaults( $satang ) ), 0, 2 ),
                ] + array_combine( self::FIELDS, $inputs['rows'][ $key ] ?? self::defaults( $satang ) );
                $option = PO_API::option_key( $item );
                $rows[ $key ]['qty'] += (int) $item->get_quantity();
                foreach ( [ 'ship', 'hold', 'refund' ] as $f ) $rows[ $key ][ $f ] += $splits[ $id ][ $f ];
                $after = ( Bill2_After::all( $o )[ $id ] ?? [] ) + [ 'refund' => 0, 'hold' => 0 ];   // moves in the counts of the page only; allocate() keeps the piece with this order
                $rows[ $key ]['ship']   -= $after['refund'] + $after['hold'];
                $rows[ $key ]['refund'] += $after['refund'];
                $rows[ $key ]['hold']   += $after['hold'];
                $rows[ $key ]['options'][ self::option( $item ) ] = 1;
                $prices[ $p->get_id() ][ $satang ] = 1;
                if ( $other ) continue;   // not in what the Purchase Order of this round was for
                $options[ $key ][ $option ] = self::option( $item );
                $pieces[ $option ]['qty']  = ( $pieces[ $option ]['qty'] ?? 0 ) + (int) $item->get_quantity();
                $pieces[ $option ]['kept'] = ( $pieces[ $option ]['kept'] ?? 0 ) + $splits[ $id ]['ship'] + $splits[ $id ]['hold'] - $after['refund'];
            }
        }
        $place = array_flip( array_keys( $products ) );   // by SKU, as PO_API::products()
        uksort( $rows, static fn( $a, $b ) => [ $place[ (int) $a ], (int) explode( ':', $a )[1] ] <=> [ $place[ (int) $b ], (int) explode( ':', $b )[1] ] );
        foreach ( $rows as $key => $row ) {
            unset( $row['options'][''] );
            $rows[ $key ]['options'] = count( $prices[ (int) $key ] ) > 1 ? array_map( 'strval', array_keys( $row['options'] ) ) : [];
            $rows[ $key ]['po']      = [];
            foreach ( $options[ $key ] ?? [] as $option => $name ) {
                $got = $round['supply'][ $option ] ?? null;
                if ( $got === null || $got >= $pieces[ $option ]['qty'] ) continue;
                $rows[ $key ]['po'][] = [ 'option' => $name === '-' ? '' : $name, 'got' => $got, 'short' => $pieces[ $option ]['qty'] - $got, 'over' => max( 0, $pieces[ $option ]['kept'] - $got ) ];
            }
        }
        usort( $orders, static fn( $a, $b ) => $a['id'] <=> $b['id'] );
        $extras = array_merge( ...array_map( static fn( $o ) => self::extras( $o, $round, $inputs ), $round['held'] ) );
        $orders = [ ...$orders, ...$extras ];
        return [
            'rounds' => Products_API::rounds(), 'round' => $round['cat'] ?: null, 'version' => $inputs['version'], 'savedAt' => $inputs['savedAt'], 'localShipping' => $inputs['localShipping'],
            'rows' => array_values( $rows ), 'carryRows' => self::carry_rows( $orders, $inputs ), 'orders' => $orders, 'unpaidBill1' => count( $round['open'] ),
        ];
    }

    /** Pieces held in earlier rounds are entered like the products of the round, in rows of their own. */
    private static function carry_rows( array $bills, array $inputs ): array {
        $rows = [];
        foreach ( $bills as $bill ) foreach ( $bill['lines'] as $l ) {
            if ( ! isset( $l['from'] ) ) continue;
            $satang = (int) explode( ':', $l['key'] )[1];
            $rows[ $l['key'] ] ??= [
                'key' => $l['key'], 'sku' => $l['sku'], 'name' => $l['name'], 'image' => $l['image'], 'price' => $satang / 100, 'options' => [], 'qty' => 0, 'ship' => 0, 'hold' => 0, 'refund' => 0, 'due' => 0,
                'defaults' => array_slice( array_combine( self::FIELDS, self::defaults( $satang ) ), 0, 2 ), 'po' => [], 'from' => [],
            ] + array_combine( self::FIELDS, $inputs['rows'][ $l['key'] ] ?? self::defaults( $satang ) );
            foreach ( [ 'qty', 'ship', 'hold', 'refund' ] as $f ) $rows[ $l['key'] ][ $f ] += $l[ $f ];
            $rows[ $l['key'] ]['due'] += $l['ship'] - Bill2_Carry::fees_paid( $l, 'ship' );   // shipped pieces that pay the fees
            foreach ( [ 'options' => $l['option'], 'from' => $l['from'] ] as $f => $v ) if ( ! in_array( $v, [ '', '-', ...$rows[ $l['key'] ][ $f ] ], true ) ) $rows[ $l['key'] ][ $f ][] = $v;
        }
        usort( $rows, static fn( $a, $b ) => [ $a['sku'], $a['name'], $a['price'] ] <=> [ $b['sku'], $b['name'], $b['price'] ] );
        return $rows;
    }

    /**
     * Which bill of this round the open pieces of an earlier order go on: the extra bill this round issued for them while that can change (its number) · else the customer's own Bill 2 of this round, the one that carries some of them already
     * or else the oldest that can change · null = none of them, they get an extra bill.
     */
    private static function bearer( WC_Order $o, array $round ): int|WC_Order|null {
        foreach ( Extra_Bill_API::all( $o ) as $n => $b ) if ( $b['round'] === $round['cat'] && $b['lines'] && ! Extra_Bill_API::frozen( $o, $n, $b ) ) return $n;
        if ( ! $o->get_customer_id() ) return null;
        $can = array_filter( $round['orders'], static fn( $t ) => $t->get_customer_id() === $o->get_customer_id() && $t->get_id() !== $o->get_id() && self::can_change( $t, $round ) );
        usort( $can, static fn( $a, $b ) => [ ! array_intersect_key( Bill2_Carry::claimed( $a ), $o->get_items() ), $a->get_id() ] <=> [ ! array_intersect_key( Bill2_Carry::claimed( $b ), $o->get_items() ), $b->get_id() ] );
        return $can[0] ?? null;
    }

    /**
     * Which bill of this round takes the gifts that wait on earlier orders: "order id" (its Bill 2) or "order id:number" (an extra bill, 0 = not issued yet) => the gifts as Bill2_Gifts keeps them.
     * Only a bill that ships something and can still change: the one that has them already, else the customer's oldest order, else an extra bill. One that has them and ships nothing any more gives them back when it is published; only then can another take them.
     */
    private static function given( array $round, array $inputs, array $splits ): array {
        $out = [];
        foreach ( $round['givers'] as $g ) {
            $mine = static fn( $o ) => $g->get_customer_id() ? $o->get_customer_id() === $g->get_customer_id() : $o->get_id() === $g->get_id();
            $can  = [];
            foreach ( array_filter( $round['orders'], $mine ) as $t ) {
                if ( $t->get_id() === $g->get_id() || ! self::can_change( $t, $round ) ) continue;
                if ( array_sum( array_column( [ ...array_intersect_key( $splits, $t->get_items() ), ...self::carry_of( $t, $round, $inputs, false ) ], 'ship' ) ) ) $can[ $t->get_id() ] = 1;
            }
            ksort( $can );
            foreach ( array_filter( $round['held'], $mine ) as $h ) {
                $n = self::bearer( $h, $round );
                if ( ! $n instanceof WC_Order && array_sum( array_column( self::open_pieces( $h, $round, $inputs, $n ), 'ship' ) ) ) $can[ $h->get_id() . ':' . (int) $n ] = 1;
            }
            $on = Bill2_Gifts::on( $g );
            $to = $on ? $on[0]->get_id() . ( $on[1] === null ? '' : ":$on[1]" ) : array_key_first( $can );
            if ( ! isset( $can[ $to ?? '' ] ) ) continue;
            foreach ( Bill2_Gifts::own( $g ) as $r ) $out[ $to ][] = [ 'order' => $g->get_id(), 'from' => self::round_label( self::round_id( $g ) ), 'reason' => $r['reason'], 'qty' => $r['qty'] ];
        }
        return $out;
    }

    /** The pieces this order holds back since an earlier round (holds_of()) and no other bill has: item id => what this round does with them and what it costs. A piece is on one bill only, whatever round issued it; $bearer = the bill they are on or go on. */
    private static function open_pieces( WC_Order $o, array $round, array $inputs, int|WC_Order|null $bearer ): array {
        $taken = array_column( array_diff_key( Extra_Bill_API::all( $o ), is_int( $bearer ) ? [ $bearer => 1 ] : [] ), 'lines' );
        foreach ( $round['carriers'] as $t ) if ( ! $bearer instanceof WC_Order || $t->get_id() !== $bearer->get_id() ) $taken[] = Bill2_Carry::all( $t );
        $here = $bearer instanceof WC_Order ? Bill2_Carry::all( $bearer ) : ( Extra_Bill_API::all( $o )[ $bearer ]['lines'] ?? [] );
        $lines = [];
        foreach ( $o->get_items() as $id => $item ) {
            [ $left, $paid ] = Bill2_Carry::left( $o, $id, $taken );
            if ( $left <= 0 ) continue;   // also when this round sells the product again: the order is then among the round's own too, but locked, its Bill 2 is another round's
            $hand = $inputs['lines'][ $id ] ?? null;
            if ( $hand && $hand[0] + $hand[1] + $hand[2] !== $left ) {   // another bill took some since, or gave some back: what is on this one stays, nobody has said anything about the others
                $ship   = min( $left, $here[ $id ]['ship'] ?? 0 );
                $refund = min( $left - $ship, $here[ $id ]['refund'] ?? 0 );
                $hand   = [ $ship, $left - $ship - $refund, $refund, $refund ? $here[ $id ]['reason'] : '' ];
            }
            [ $ship, $hold, $refund, $reason ] = $hand ?? [ 0, $left, 0, '' ];
            $satang = self::satang( $item );
            $each   = array_combine( self::FIELDS, $inputs['rows'][ 'c' . $item->get_product_id() . ":$satang" ] ?? self::defaults( $satang ) );
            $line   = [ 'ship' => $ship, 'hold' => $hold, 'refund' => $refund, 'reason' => $reason, 'price' => $refund ? $satang / 100 : 0 ] + ( $paid > 0 ? [ 'paid' => $paid ] : [] );   // no field without: the bills from before it are still the same
            $due    = $ship - Bill2_Carry::fees_paid( $line, 'ship' );
            $back   = Bill2_Carry::fees_paid( $line, 'refund' );
            if ( $back ) $line['price'] = round( ( $refund - $back ) * $satang / 100 + $back * Bill2_After::all( $o )[ $id ]['each'], 2 ) / $refund;   // everything that reads a line multiplies price by refund
            $lines[ $id ] = $line + array_map( static fn( $v ) => (int) $v * $due, $each );
        }
        return $lines;
    }

    /** What Bill2_Carry keeps of the item itself; goods is of $qty pieces. */
    private static function describe( WC_Order $o, WC_Order_Item_Product $item, int $qty ): array {
        return [
            'order' => $o->get_id(), 'from' => self::round_label( self::round_id( $o ) ), 'product' => $item->get_product_id(), 'variation' => $item->get_variation_id(), 'satang' => self::satang( $item ), 'name' => wp_specialchars_decode( $item->get_name(), ENT_QUOTES ),
            'option' => self::option( $item ), 'goods' => round( (float) $item->get_total() * $qty / max( 1, $item->get_quantity() ), 2 ),
            'each' => Bill2_After::all( $o )[ $item->get_id() ]['each'] ?? 0,   // for the page, not stored
        ];
    }

    /** The lines of earlier orders on the Bill 2 of this one: as stored, and while it can change, with the open pieces that go on it as they are entered now. locked = no longer up to this page. */
    private static function carry_of( WC_Order $t, array $round, array $inputs, bool $frozen ): array {
        $lines = array_map( static fn( $l ) => [ 'locked' => true ] + $l, $frozen ? Bill2_Carry::all( $t ) : Bill2_Carry::claimed( $t ) );
        foreach ( $frozen || ! $t->get_customer_id() ? [] : $round['held'] as $o ) {
            if ( $o->get_customer_id() !== $t->get_customer_id() ) continue;
            $to = self::bearer( $o, $round );
            if ( ! $to instanceof WC_Order || $to->get_id() !== $t->get_id() ) continue;
            $lines = array_diff_key( $lines, $o->get_items() );
            foreach ( self::open_pieces( $o, $round, $inputs, $to ) as $id => $l ) $lines[ $id ] = [ 'locked' => false, 'paidAt' => self::paid_at( $o ) ] + $l + self::describe( $o, $o->get_item( $id ), $l['ship'] + $l['hold'] + $l['refund'] );
        }
        ksort( $lines );
        return $lines;
    }

    /** A line of held pieces, stored shape → the page's. What a locked one leaves open is counted on the bill that can still change. */
    private static function carry_line( int $id, array $l, bool $locked ): array {
        $qty = $l['ship'] + $l['hold'] + $l['refund'];
        $on  = $locked ? $qty - $l['hold'] : $qty;
        $paid = min( $l['paid'] ?? 0, $on );
        $p   = wc_get_product( $l['variation'] ?: $l['product'] );
        return [
            'itemId' => $id, 'key' => "c{$l['product']}:{$l['satang']}", 'from' => $l['from'], 'no' => Orders_List_API::order_no( $l['order'] ), 'locked' => $locked, 'sku' => $p ? (string) ( wc_get_product( $l['product'] ) ?: $p )->get_sku() : '', 'name' => $l['name'], 'option' => $l['option'],
            'image' => $p ? self::image( $p ) : '', 'qty' => $on, 'goods' => round( $l['goods'] * $on / max( 1, $qty ), 2 ), 'refundAmount' => round( $l['price'] * $l['refund'], 2 ), 'edited' => ! $locked && $l['hold'] !== $qty, 'stale' => false, 'hold' => $locked ? 0 : $l['hold'],
        ] + ( isset( $l['paidAt'] ) ? [ 'paidAt' => gmdate( 'Y-m-d\TH:i:s\Z', $l['paidAt'] ) ] : [] ) + ( $paid ? [ 'paid' => $paid ] + ( $locked ? [] : [ 'each' => $l['each'] ] ) : [] ) + array_intersect_key( $l, array_flip( [ 'ship', 'refund', 'reason', ...self::FIELDS ] ) );
    }

    /**
     * The extra bills of this round for the pieces an earlier Bill 2 of this order holds back: the ones that nothing changes any more, as stored, then the pieces that are still open: held (nothing entered), on a bill to issue, or on one that can still change.
     * The open ones are not here when they go on the customer's own bill of the round.
     */
    private static function extras( WC_Order $o, array $round, array $inputs ): array {
        $all    = Extra_Bill_API::all( $o );
        $bearer = self::bearer( $o, $round );
        $mine   = is_int( $bearer ) ? $bearer : null;   // the bill of this round that can still change
        $out    = [];
        foreach ( $all as $n => $b ) {
            if ( $b['round'] === $round['cat'] && $b['lines'] && $n !== $mine ) $out[] = self::extra( $o, $n, $b, match ( $b['status'] ) { 'paid' => 'paid', self::NO_PAYMENT => 'packed', default => 'verify' } );
        }
        $lines = $bearer instanceof WC_Order ? [] : self::open_pieces( $o, $round, $inputs, $bearer );
        if ( ! $lines ) return $out;

        $sum    = static fn( string $f ) => array_sum( array_column( $lines, $f ) );
        $amount = round( $sum( 'china' ) + $sum( 'import' ) + $sum( 'extraItems' ) + $sum( 'extraShipping' ) - array_sum( array_map( static fn( $l ) => $l['price'] * $l['refund'], $lines ) ), 2 ) + 0;
        $gifts  = $round['gifts'][ $o->get_id() . ':' . (int) $mine ] ?? [];
        $new    = [ 'lines' => $lines, 'amount' => $amount, 'gifts' => $gifts ];
        $state  = match ( true ) {
            $mine !== null                         => $all[ $mine ]['lines'] == $lines && abs( $all[ $mine ]['amount'] - $amount ) < 0.005 && $gifts === ( $all[ $mine ]['gifts'] ?? [] ) ? 'published' : 'edited',
            $sum( 'ship' ) + $sum( 'refund' ) > 0 => 'new',
            default                                => 'waiting',
        };
        $out[] = self::extra( $o, $mine ?? 0, $new, $state, $mine === null ? null : $all[ $mine ]['amount'] );
        return $out;
    }

    /** One of them in the shape of bill(). */
    private static function extra( WC_Order $o, int $n, array $b, string $state, ?float $told = null ): array {
        $locked = ! in_array( $state, [ 'new', 'edited', 'published', 'waiting' ], true );
        $block  = null;
        $lines  = [];
        foreach ( $b['lines'] as $id => $l ) {
            $item = $o->get_item( $id );
            if ( ! $item || ! $item->get_product() ) $block = self::NO_PRODUCT;   // the customer page cannot show such a line
            if ( $item && $l['ship'] + $l['refund'] + ( $locked ? 0 : $l['hold'] ) ) $lines[] = self::carry_line( $id, $l + self::describe( $o, $item, $l['ship'] + $l['hold'] + $l['refund'] ), $locked );
        }
        $sum = static fn( string $f ) => round( array_sum( array_column( $lines, $f ) ), 2 );
        return [
            'id' => $o->get_id(), 'extra' => $n, 'from' => self::round_label( self::round_id( $o ) ), 'no' => Orders_List_API::order_no( $o->get_id() ), 'memberNo' => $o->get_customer_id(), 'name' => Orders_API::get_billing_name( $o ), 'paidAt' => gmdate( 'Y-m-d\TH:i:s\Z', self::paid_at( $o ) ),
            'state' => $state, 'block' => $block, 'canRecall' => in_array( $state, [ 'published', 'edited' ], true ), 'locked' => $locked, 'returned' => Refunds_API::sent( $o, "bill$n" ), 'amount' => (float) $b['amount'], 'customerAmount' => $locked ? (float) $b['amount'] : $told, 'lines' => $lines,
            'goods' => $sum( 'goods' ), 'extraItems' => $sum( 'extraItems' ), 'extraShipping' => $sum( 'extraShipping' ), 'china' => $sum( 'china' ), 'import' => $sum( 'import' ), 'refundAmount' => $sum( 'refundAmount' ),
            'localShipping' => 0, 'adjustment' => 0, 'adjustmentReason' => '', 'rewards' => [], 'discount' => 0, 'canReward' => false, 'gifts' => array_map( static fn( $g ) => $g + [ 'later' => false ], $b['gifts'] ?? [] ),
        ];
    }

    /** Can the Bill 2 of an order of the round be issued or issued again: held pieces must not wait on a bill that never comes. */
    private static function can_change( WC_Order $o, array $round, ?array $is = null ): bool {
        $is ??= self::standing( $o, $round['cat'] );
        return ! $is['frozen'] && ! $is['merged'] && ( $is['visible'] || in_array( $is['status'], self::ISSUABLE, true ) ) && ! array_filter( $o->get_items(), static fn( $i ) => self::misfit( $i, $round ) !== null );
    }

    /** Why this item keeps its order from getting a bill here, null = it does not. */
    private static function misfit( WC_Order_Item_Product $item, array $round ): ?string {
        $pid = $item->get_product_id();
        if ( ! $item->get_product() ) return self::NO_PRODUCT;   // the customer page cannot show such a line
        if ( isset( $round['products'][ $pid ] ) && ! isset( $round['elsewhere'][ $pid ] ) ) return null;
        return array_intersect( wc_get_product_term_ids( $pid, 'product_cat' ), array_column( Products_API::rounds(), 'id' ) ) ? 'มีสินค้ามากกว่า 1 รอบในออเดอร์เดียว' : 'มีสินค้าที่ไม่อยู่ในรอบพรีออเดอร์';
    }

    /**
     * Item id => { ship, hold, refund, reason, edited, stale } for every item of the round's orders. When a confirmed Purchase Order got fewer pieces of an option than the customers paid for, somebody gets a refund:
     *   1. what cannot move takes its pieces first: bills of this round that are paid, sent a slip, packed or from before, and what the admin set by hand (even beyond what there is, that is their call); those of another round take none;
     *   2. then published bills keep at most what the customer was told: they can lose pieces when the Purchase Order gets smaller, they never win any by themselves, also not when a split by hand is taken off (the refund may be on its way);
     *   3. then the rest in the order Bill 1 was paid. Whoever paid last is refunded first.
     * stale = the quantity was edited after the admin set it by hand: worked out as if it was not, and not issued until somebody looks at it.
     */
    private static function allocate( array $round, array $inputs ): array {
        $left = $round['supply'];
        $out  = $queue = [];
        foreach ( $round['orders'] as $o ) {
            $is   = self::standing( $o, $round['cat'] );
            $told = $is['visible'] || $is['frozen'] ? self::lines_of( $o ) : [];
            $other = self::of_other_round( $o, $round['cat'] );
            foreach ( $o->get_items() as $id => $item ) {
                $qty  = (int) $item->get_quantity();
                $hand = $is['frozen'] ? null : $inputs['lines'][ $id ] ?? null;
                $hand = $hand ? array_combine( [ 'ship', 'hold', 'refund', 'reason' ], $hand ) : null;
                $fits = $hand && $hand['ship'] + $hand['hold'] + $hand['refund'] === $qty;
                $out[ $id ] = [ 'ship' => $qty, 'hold' => 0, 'refund' => 0, 'reason' => '', 'edited' => $fits, 'stale' => $hand && ! $fits ];
                if ( $fits ) $out[ $id ] = $hand + $out[ $id ];
                elseif ( $is['frozen'] ) $out[ $id ] = array_diff_key( $told[ $id ], [ 'price' => 1 ] ) + $out[ $id ];
                if ( $other ) continue;
                $key = PO_API::option_key( $item );
                $left[ $key ] ??= PHP_INT_MAX;   // no confirmed Purchase Order: enough for everybody
                if ( $fits || $is['frozen'] || $is['before'] ) $left[ $key ] -= $out[ $id ]['ship'] + $out[ $id ]['hold'];
                else $queue[] = [ $is['visible'] ? 0 : 1, self::paid_at( $o ), $o->get_id(), $id, $key, $qty, $told[ $id ] ?? null ];
            }
        }
        foreach ( $round['open'] as $o ) {   // an open merged Bill 1: some of its pieces were paid for before the merge and are in the Purchase Order
            $paid = PO_API::paid_before_merge( $o );
            foreach ( $o->get_items() as $id => $item ) if ( $n = min( (int) $item->get_quantity(), $paid[ $id ] ?? 0 ) ) $queue[] = [ 1, self::paid_at( $o ), $o->get_id(), 0, PO_API::option_key( $item ), $n, null ];
        }
        usort( $queue, static fn( $a, $b ) => array_slice( $a, 0, 4 ) <=> array_slice( $b, 0, 4 ) );
        foreach ( $queue as [ , , , $id, $key, $qty, $told ] ) {
            $left[ $key ] ??= PHP_INT_MAX;
            if ( $told && $told['ship'] + $told['hold'] + $told['refund'] !== $qty ) $told = null;   // the quantity was edited: the bill says nothing about it
            $got           = min( $told ? $told['ship'] + $told['hold'] : $qty, max( 0, $left[ $key ] ) );
            $left[ $key ] -= $got;
            if ( ! $id ) continue;
            $hold       = min( $told['hold'] ?? 0, $got );
            $out[ $id ] = [ 'ship' => $got - $hold, 'hold' => $hold, 'refund' => $qty - $got, 'reason' => $got < $qty ? ( $told['reason'] ?? '' ?: 'out' ) : '' ] + $out[ $id ];
        }
        return $out;
    }

    /** When Bill 1 was paid. _bill1_paid_at is ISO UTC (slip checked by JaiPay), site time (an admin) or empty (older orders: when they were made). */
    private static function paid_at( WC_Order $o ): int {
        $raw = (string) $o->get_meta( '_bill1_paid_at', true );
        try {
            $t = preg_match( '/^\d{4}-\d\d-\d\d/', $raw ) ? ( new DateTimeImmutable( $raw, wp_timezone() ) )->getTimestamp() : 0;   // a zone in the text wins over wp_timezone()
        } catch ( Exception $e ) {
            $t = 0;
        }
        return $t > 0 ? $t : (int) $o->get_date_created()?->getTimestamp();
    }

    /** What the published bill says of every item: { ship, hold, refund, reason, price of a refunded piece }. A bill from before, or none: everything ships. */
    public static function lines_of( WC_Order $o ): array {
        $told = json_decode( (string) $o->get_meta( self::LINES, true ), true ) ?: [];
        $out  = [];
        foreach ( $o->get_items() as $id => $item ) $out[ $id ] = ( $told[ $id ] ?? [] ) + [ 'ship' => (int) $item->get_quantity(), 'hold' => 0, 'refund' => 0, 'reason' => '', 'price' => 0 ];
        return $out;
    }

    /** What the published bill gives back for pieces that do not come, those of earlier orders with it. */
    public static function refund_of( WC_Order $o ): float {
        return round( array_sum( array_map( static fn( $l ) => $l['price'] * $l['refund'], [ ...self::lines_of( $o ), ...Bill2_Carry::all( $o ) ] ) ), 2 );
    }

    /** Its published bill is below 0. */
    public static function owes( WC_Order $o ): bool {
        return $o->get_meta( '_bill2_status', true ) === self::NO_PAYMENT && (float) $o->get_meta( '_bill2_amount', true ) < 0;
    }

    /** Pieces that are held back, item id => pieces: by its published bill, and since it was paid. Which of them are on another bill by now: Bill2_Carry::left(). */
    public static function holds_of( WC_Order $o ): array {
        $after = Bill2_After::all( $o );
        $out   = [];
        foreach ( self::lines_of( $o ) as $id => $l ) $out[ $id ] = $l['hold'] + ( $after[ $id ]['hold'] ?? 0 );
        return $out;
    }

    /** Pieces its Bill 2 sends: item id => what it was issued with, less what was refunded or held back after it was paid. */
    public static function ships_of( WC_Order $o ): array {
        $after = Bill2_After::all( $o );
        $out   = [];
        foreach ( self::lines_of( $o ) as $id => $l ) $out[ $id ] = max( 0, $l['ship'] - ( $after[ $id ]['refund'] ?? 0 ) - ( $after[ $id ]['hold'] ?? 0 ) );
        return $out;
    }

    /** Pieces of each item that go in the parcel: item id => pieces. Pack Order's list, scan check, confirm and "is it all packed" ask only this. */
    public static function to_pack( WC_Order $o ): array {
        $ships = self::ships_of( $o );
        $out   = [];
        foreach ( $o->get_items() as $id => $item ) $out[ $id ] = min( $ships[ $id ], (int) $item->get_quantity() );
        return Extra_Bill_API::all( $o ) ? Extra_Bill_API::to_pack( $o, $out ) : $out;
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
    public static function satang( WC_Order_Item_Product $item ): int {
        return $item->get_quantity() ? (int) round( (float) $item->get_subtotal() * 100 / $item->get_quantity() ) : 0;
    }

    private static function image( WC_Product $p ): string {
        return (string) wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' );
    }

    private static function option( WC_Order_Item_Product $item ): string {
        $p = $item->get_product();
        return $p instanceof WC_Product_Variation ? PO_API::option( $p ) : '';
    }

    /** Where the bill of an order stands. frozen = nothing here changes it · before = it can change, but it was issued without _bill2_lines, so it ships everything until the admin says otherwise. */
    public static function standing( WC_Order $o, int $cat ): array {
        $status  = $o->get_status();
        $raw     = (string) $o->get_meta( '_bill2_status', true );
        $none    = $raw === self::NO_PAYMENT;
        $visible = ! in_array( $raw, [ '', 'draft' ], true );   // as thank-you.php and my_orders_api.php
        $merged  = ( Merge_Write_API::record( $o )['slot'] ?? 0 ) === 2;
        $packing = Bill2_Carry::packed( $o ) || Bill2_Gifts::packed( $o ) || array_filter( $o->get_items(), static fn( $i ) => $i->get_meta( '_packed_barcodes', true ) );   // partly packed keeps the status
        $open    = $none ? in_array( $status, [ 'paid-1', 'pending-payment-2', 'paid-2', 'pending-refund' ], true ) && ! $packing && ! Bill2_After::all( $o ) && ! Refunds_API::sent( $o, 'bill2' ) : $raw === 'pending' && $status === 'pending-payment-2';
        $state   = match ( true ) {
            $none && ! $open                                                                                                      => 'packed',
            Orders_List_API::bill_state( $o, 2, $status, false ) === 'paid'                                                       => 'paid',
            $raw === 'submitted' || $status === 'wait-verify-2' || (string) $o->get_meta( '_promptpay_slip_bill2', true ) !== '' => 'verify',
            $visible                                                                                                              => 'published',
            default                                                                                                               => 'new',
        };
        $carried = $state === 'published' && ( Extra_Bill_API::all( $o ) || Bill2_Carry::on( $o ) || Bill2_Gifts::on( $o ) );   // its held pieces or gifts are on another bill already; asked only where it matters, on() is a query per order
        $ours    = $open && ! $merged && ! $carried && $o->get_meta( '_bill2_unit_prices_id', true ) === "round-$cat";
        $frozen = in_array( $state, [ 'paid', 'verify', 'packed' ], true ) || ( $visible && ! $ours );
        return [ 'status' => $status, 'raw' => $raw, 'visible' => $visible, 'merged' => $merged, 'carried' => $carried, 'ours' => $ours, 'state' => $state, 'frozen' => $frozen, 'before' => $visible && (string) $o->get_meta( self::LINES, true ) === '' ];
    }

    /** [ order status, _bill2_status ] of a published bill, before Refunds_API::follow(). */
    private static function target( float $amount, bool $ships ): array {
        return $amount > 0 ? [ 'pending-payment-2', 'pending' ] : [ $ships ? 'paid-2' : 'paid-1', self::NO_PAYMENT ];
    }

    /** One order: what its bill is with these inputs, or what it was issued as when it can no longer change. $splits = allocate() */
    private static function bill( WC_Order $o, array $round, array $inputs, array $splits ): array {
        $products = $round['products'];
        [ 'status' => $status, 'visible' => $visible, 'merged' => $merged, 'ours' => $ours, 'state' => $state, 'frozen' => $frozen ] = $is = self::standing( $o, $round['cat'] );
        $issued = round( (float) $o->get_meta( '_bill2_amount', true ), 2 );
        $told   = self::lines_of( $o );
        $rewards = $frozen ? self::rewards( $o ) : self::rewards_entered( $o, $inputs );
        $free   = self::has_free_shipping( $rewards );
        $taken  = $frozen ? Bill2_Gifts::taken( $o ) : $round['gifts'][ $o->get_id() ] ?? [];
        $moved  = ! $frozen && ( $rewards !== self::rewards( $o ) || $taken !== Bill2_Gifts::taken( $o ) );

        $block = null;
        $lines = [];
        $after = $frozen ? Bill2_After::lines( $o ) : [];
        $was   = static fn( string $key ) => (array) json_decode( (string) $o->get_meta( $key, true ), true );
        $kept  = $frozen ? [ 'china' => $was( '_bill2_china_shipping' ), 'import' => $was( '_bill2_import_fee' ), 'extraItems' => $was( '_bill2_unit_prices' ), 'extraShipping' => $was( '_bill2_extra_shipping' ) ] : [];
        foreach ( $o->get_items() as $id => $item ) {
            $pid  = $item->get_product_id();
            $p    = $item->get_product();
            $qty  = (int) $item->get_quantity();
            $satang = self::satang( $item );
            $split  = $splits[ $id ] ?? [ 'ship' => $qty, 'hold' => 0, 'refund' => 0, 'reason' => '', 'edited' => false, 'stale' => true ];   // no split = the item came after they were worked out
            if ( $split['ship'] + $split['hold'] + $split['refund'] !== $qty ) $split['stale'] = true;
            $line = [
                'itemId' => $id, 'key' => isset( $products[ $pid ] ) ? "$pid:$satang" : null, 'name' => wp_specialchars_decode( $item->get_name(), ENT_QUOTES ), 'option' => self::option( $item ), 'image' => $p ? self::image( $p ) : '',
                'qty' => $qty, 'goods' => round( (float) $item->get_total(), 2 ), 'after' => $after[ $id ] ?? null,
            ] + ( $frozen ? array_diff_key( $told[ $id ], [ 'price' => 1 ] ) + [ 'edited' => false, 'stale' => false ] : $split );
            $line['refundAmount'] = round( $line['refund'] * ( $frozen ? $told[ $id ]['price'] : $satang / 100 ), 2 );
            if ( $frozen ) {
                foreach ( self::FIELDS as $f ) $line[ $f ] = round( (float) ( $kept[ $f ][ $id ] ?? 0 ) * ( $f === 'extraItems' ? $line['ship'] : 1 ), 2 );   // Extra Items is the only one stored per piece
            } else {
                foreach ( [ 'ship', 'hold', 'refund', 'reason' ] as $f ) $moved = $moved || $told[ $id ][ $f ] !== $line[ $f ];
                $each = isset( $products[ $pid ] ) ? $inputs['rows'][ "$pid:$satang" ] ?? self::defaults( $satang ) : [ 0, 0, 0, 0 ];
                foreach ( self::FIELDS as $i => $f ) $line[ $f ] = $free && $f === 'extraShipping' ? 0 : (int) $each[ $i ] * $line['ship'];
                if ( $line['stale'] ) $block ??= 'จำนวนสินค้าเปลี่ยนหลังจากแยกรายคนแล้ว กรุณาแยกรายคนใหม่';
                $block ??= self::misfit( $item, $round );
            }
            $lines[] = $line;
        }
        $goods = round( array_sum( array_column( $lines, 'goods' ) ), 2 );
        $own   = array_sum( array_column( $lines, 'ship' ) ) > 0;   // only a piece of its own pays the parcel (business-rules §4)
        $carry = self::carry_of( $o, $round, $inputs, $frozen );
        // shortcut: a locked line has no price to go back to when the free shipping is taken off again; read it from the row when that ever matters
        if ( $free && ! $frozen ) $carry = array_map( static fn( $l ) => [ 'extraShipping' => 0 ] + $l, $carry );
        $keep  = array_map( static fn( $l ) => array_intersect_key( $l, array_flip( Bill2_Carry::FIELDS ) ), $carry );
        if ( ! $frozen && $keep != Bill2_Carry::all( $o ) ) $moved = true;
        foreach ( $carry as $id => $l ) {
            if ( ! $frozen && $l['ship'] && ! wc_get_product( $l['variation'] ?: $l['product'] ) ) $block ??= self::NO_PRODUCT;   // nobody could pack it
            if ( ! $l['locked'] || $l['ship'] + $l['refund'] ) $lines[] = self::carry_line( $id, $l, $l['locked'] );
        }

        $sum    = static fn( string $f ) => round( array_sum( array_column( $lines, $f ) ), 2 );
        $parts  = [ 'goods' => $goods, 'extraItems' => $sum( 'extraItems' ), 'extraShipping' => $sum( 'extraShipping' ), 'china' => $sum( 'china' ), 'import' => $sum( 'import' ) ];
        $parts += [ 'refundAmount' => $sum( 'refundAmount' ) ];
        $ships  = $sum( 'ship' ) > 0;
        $local  = $frozen ? round( (float) $o->get_meta( '_bill2_local_shipping', true ), 2 ) : ( $own && ! $free ? $inputs['localShipping'] : 0 );
        $adjust = round( (float) $o->get_meta( '_bill2_adjustment', true ), 2 );   // Edit Bill's; the amount includes it
        $discount = array_sum( array_column( $rewards, 'amount' ) );
        $amount = $frozen ? $issued : round( $parts['extraItems'] + $parts['extraShipping'] + $parts['china'] + $parts['import'] + $local - $parts['refundAmount'] - $discount + $adjust, 2 ) + 0;   // + 0: never "-0"
        if ( ! $frozen && $visible && ( $moved || round( $amount * 100 ) !== round( $issued * 100 ) || self::target( $amount, $ships ) !== [ $status === 'pending-refund' ? 'paid-1' : $status, $is['raw'] ] ) ) $state = 'edited';
        if ( $merged && ! in_array( $state, [ 'paid', 'verify', 'packed' ], true ) ) $block = 'เป็นบิลรวม แก้ได้ที่ Edit Bill เท่านั้น';
        elseif ( $state === 'published' && ! $ours )               $block = match ( true ) {
            (bool) $is['carried']                     => 'ของค้างหรือของรางวัลของบิลนี้อยู่ในบิลของรอบถัดไปแล้ว ต้องดึงบิลนั้นกลับก่อน',
            self::of_other_round( $o, $round['cat'] ) => 'เป็นบิลของรอบ ' . self::round_label( self::round_id( $o ) ) . ' แก้หรือดึงกลับที่รอบนี้ไม่ได้',
            default                                   => 'ออกบิลจากหน้าเดิม ยอดคงเดิม',
        };
        elseif ( $state === 'new' && ! in_array( $status, self::ISSUABLE, true ) ) $block = 'สถานะออเดอร์นี้ออกบิลไม่ได้';

        $gifts = [ ...array_map( static fn( $r ) => [ 'order' => $o->get_id(), 'from' => '', 'reason' => $r['reason'], 'qty' => $r['qty'] ], array_values( array_filter( $rewards, static fn( $r ) => $r['type'] === 'gift' ) ) ), ...$taken ];
        return [
            'id' => $o->get_id(), 'extra' => null, 'no' => Orders_List_API::order_no( $o->get_id() ), 'memberNo' => $o->get_customer_id(), 'name' => Orders_API::get_billing_name( $o ), 'paidAt' => gmdate( 'Y-m-d\TH:i:s\Z', self::paid_at( $o ) ),
            'state' => $state, 'block' => $block, 'canRecall' => $ours && in_array( $state, [ 'published', 'edited' ], true ), 'locked' => $frozen, 'canRefund' => $frozen && Bill2_After::open( $o ), 'afterAmount' => Bill2_After::amount( $o ), 'returned' => Refunds_API::sent( $o, 'bill2' ) + Refunds_API::sent( $o, 'after' ), 'amount' => $amount, 'customerAmount' => $visible ? $issued : null, 'lines' => $lines,
        ] + $parts + [ 'localShipping' => $local, 'adjustment' => $adjust, 'adjustmentReason' => (string) $o->get_meta( '_bill2_adjustment_reason', true ),
            'rewards' => $rewards, 'discount' => $discount, 'canReward' => self::can_change( $o, $round, $is ), 'gifts' => array_map( static fn( $g ) => $g + [ 'later' => $frozen ? ! Bill2_Gifts::ships( $o ) : ! $ships ], $gifts ), 'carry' => $keep ];   // carry = what issue() stores of the earlier orders' lines
    }

    // =========================================================================
    // Writing orders — only from each_order()
    // =========================================================================

    /** The keys and shapes thank-you.php, my-orders, Edit Bill and Merge Bills read: by order item, line totals, except _bill2_unit_prices (Extra Items) which is per shipped piece. */
    private static function issue( WC_Order $o, array $bill, int $cat ): void {
        $old = self::snapshot( $o );
        [ $status, $raw ] = self::target( $bill['amount'], array_sum( array_column( $bill['lines'], 'ship' ) ) > 0 );
        $bill['lines'] = array_filter( $bill['lines'], static fn( $l ) => ! isset( $l['from'] ) );   // the maps below are of the order's own items
        $by    = static fn( string $f ) => wp_json_encode( array_column( $bill['lines'], $f, 'itemId' ) );
        $carry = $bill['carry'] ? wp_json_encode( $bill['carry'], JSON_UNESCAPED_UNICODE ) : '';
        $rewards = $bill['rewards'] ? wp_json_encode( $bill['rewards'], JSON_UNESCAPED_UNICODE ) : '';
        $taken = self::taken_of( $bill );
        $gifts = $taken ? wp_json_encode( $taken, JSON_UNESCAPED_UNICODE ) : '';
        if ( $status === 'paid-1' && $o->get_status() !== 'paid-1' ) {   // the hook in bill-meta.php takes most bills off an order that goes back here, so write it afterwards
            self::wipe( $o );
            $o->update_status( 'paid-1', 'เผยแพร่บิล 2 ไม่มีของส่งรอบนี้', true );
            Merge_Write_API::forget( [ $o->get_id() ] );
            $o = wc_get_order( $o->get_id() );
            foreach ( [ '_bill2_adjustment', '_bill2_adjustment_reason' ] as $key ) if ( $old[ $key ] !== '' ) $o->update_meta_data( $key, $old[ $key ] );
        }
        $lines = [];
        foreach ( $bill['lines'] as $l ) $lines[ $l['itemId'] ] = [ 'ship' => $l['ship'], 'hold' => $l['hold'], 'refund' => $l['refund'], 'reason' => $l['reason'], 'price' => $l['refund'] ? $l['refundAmount'] / $l['refund'] : 0 ];
        // a bill from before that still ships everything stays one: the Purchase Order may not touch it later on either
        $before = $bill['customerAmount'] !== null && $old[ self::LINES ] === '' && ! array_filter( $bill['lines'], static fn( $l ) => $l['ship'] !== $l['qty'] );
        if ( ! $before ) $o->update_meta_data( self::LINES, wp_json_encode( $lines ) );
        if ( $carry !== '' ) $o->update_meta_data( Bill2_Carry::KEY, $carry ); else $o->delete_meta_data( Bill2_Carry::KEY );
        if ( $rewards !== '' ) $o->update_meta_data( self::REWARDS, $rewards ); else $o->delete_meta_data( self::REWARDS );
        if ( $gifts !== '' ) $o->update_meta_data( Bill2_Gifts::KEY, $gifts ); else $o->delete_meta_data( Bill2_Gifts::KEY );
        $o->update_meta_data( '_bill2_published_at', $bill['customerAmount'] !== null && $old['_bill2_published_at'] !== '' ? $old['_bill2_published_at'] : gmdate( 'Y-m-d\TH:i:s\Z' ) );   // since when the customer sees it: a change keeps the time, a recall starts over
        $o->update_meta_data( '_bill2_unit_prices', wp_json_encode( array_combine( array_column( $bill['lines'], 'itemId' ), array_map( static fn( $l ) => $l['ship'] ? intdiv( $l['extraItems'], $l['ship'] ) : 0, $bill['lines'] ) ) ) );
        $o->update_meta_data( '_bill2_china_shipping', $by( 'china' ) );
        $o->update_meta_data( '_bill2_import_fee', $by( 'import' ) );
        $o->update_meta_data( '_bill2_extra_shipping', $by( 'extraShipping' ) );
        $o->update_meta_data( '_bill2_local_shipping', $bill['localShipping'] );
        $o->update_meta_data( '_bill2_amount', $bill['amount'] );
        $o->update_meta_data( '_bill2_unit_prices_id', "round-$cat" );
        $o->update_meta_data( '_bill2_paid_at', '' );
        $o->update_meta_data( '_bill2_status', $raw );
        if ( $o->get_status() !== $status ) $o->set_status( $status, 'เผยแพร่บิล 2', true );
        $o->save();
        self::verify( $o, 'publish', $cat, $old, [ 'status' => Refunds_API::follow( $o->get_id(), $status ), '_bill2_status' => $raw, '_bill2_amount' => (string) $bill['amount'], self::LINES => $before ? '' : wp_json_encode( $lines ), Bill2_Carry::KEY => $carry, Bill2_Gifts::KEY => $gifts, self::REWARDS => $rewards, '_bill2_adjustment' => $old['_bill2_adjustment'] ] );
    }

    /** The gifts of earlier orders on a bill, as Bill2_Gifts keeps them. */
    private static function taken_of( array $bill ): array {
        return array_values( array_map( static fn( $g ) => array_diff_key( $g, [ 'later' => 1 ] ), array_filter( $bill['gifts'], static fn( $g ) => $g['from'] !== '' ) ) );
    }

    /** A bill with nothing left on it (the pieces are held again) is taken back. */
    private static function issue_extra( WC_Order $o, array $bill, int $cat ): void {
        $old = Extra_Bill_API::all( $o )[ $bill['extra'] ] ?? null;
        $ids = array_column( $bill['lines'], 'itemId' );
        $keep = array_flip( [ 'ship', 'hold', 'refund', 'reason', 'china', 'import', 'extraItems', 'extraShipping', 'paid' ] );
        $lines = array_combine( $ids, array_map( static fn( $l ) => [ 'price' => $l['refund'] ? $l['refundAmount'] / $l['refund'] : 0 ] + array_intersect_key( $l, $keep ), $bill['lines'] ) );
        $any = array_sum( array_column( $lines, 'ship' ) ) + array_sum( array_column( $lines, 'refund' ) );
        self::put_extra( $o, $bill['extra'] ?: Extra_Bill_API::next( $o ), ! $any ? null : [
            'round' => $cat, 'label' => self::round_label( $cat ), 'from' => $bill['from'], 'status' => $bill['amount'] > 0 ? 'pending' : self::NO_PAYMENT, 'amount' => $bill['amount'],
            'published_at' => $old['published_at'] ?? gmdate( 'Y-m-d\TH:i:s\Z' ), 'paid_at' => null, 'sent_at' => null, 'lines' => $lines,
        ] + ( ( $gifts = self::taken_of( $bill ) ) ? [ 'gifts' => $gifts ] : [] ), $cat, $any ? 'publish' : 'recall' );
    }

    private static function put_extra( WC_Order $o, int $n, ?array $new, int $cat, string $action ): void {
        $old = Extra_Bill_API::all( $o )[ $n ] ?? null;
        $o   = Extra_Bill_API::put( $o, $n, $new );
        $o->add_order_note( $new ? 'เผยแพร่' . Extra_Bill_API::name( $new ) . ' ' . Order_Edit_API::baht( $new['amount'] ) : 'ดึง' . Extra_Bill_API::name( $old ) . 'กลับเป็นร่าง', 0, true );
        self::log( $cat, $o->get_id(), $action, [ $n => $old ], [ $n => $new ] );
        Refunds_API::follow( $o->get_id(), $o->get_status() );
    }

    /** Everything a bill left on the order. The caller saves. */
    public static function wipe( WC_Order $o ): void {
        foreach ( self::KEYS as $key ) $o->delete_meta_data( $key );
    }

    /** Back to "Bill 1 paid" without the bill (the status hook in bill-meta.php keeps one below 0). What Edit Bill adjusted is not on this page, so it has to survive for the next publish. */
    private static function take_back( WC_Order $o, int $cat ): void {
        $old  = self::snapshot( $o );
        $keep = array_filter( [ '_bill2_adjustment' => $o->get_meta( '_bill2_adjustment', true ), '_bill2_adjustment_reason' => $o->get_meta( '_bill2_adjustment_reason', true ) ], static fn( $v ) => (string) $v !== '' );
        self::wipe( $o );
        if ( $o->get_status() === 'paid-1' ) {   // nothing to ship
            $o->save();
            $o->add_order_note( 'ดึงบิล 2 กลับเป็นร่าง', 0, true );
        } else {
            $o->update_status( 'paid-1', 'ดึงบิล 2 กลับเป็นร่าง', true );
        }
        Merge_Write_API::forget( [ $o->get_id() ] );
        $o = wc_get_order( $o->get_id() );
        foreach ( $keep as $key => $v ) $o->update_meta_data( $key, $v );
        $o->save();
        self::verify( $o, 'recall', $cat, $old, [ 'status' => 'paid-1', '_bill2_status' => '', '_bill2_amount' => '', Bill2_Carry::KEY => '', Bill2_Gifts::KEY => '', self::REWARDS => '' ] + $keep );
    }

    private static function snapshot( WC_Order $o ): array {
        $out = [ 'status' => $o->get_status() ];
        foreach ( self::KEYS as $key ) $out[ $key ] = (string) $o->get_meta( $key, true );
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
     * Who gets the pieces is worked out once for all of them: after every order again, the ones published first would push the others back.
     */
    private static function each_order( array $round, array $inputs, array $bills, callable $do ): array {
        global $wpdb;
        wc_set_time_limit( 0 );
        $splits  = self::allocate( $round, $inputs );
        $done    = 0;
        $skipped = [];
        foreach ( $bills as [ 'id' => $id, 'extra' => $extra ] ) {
            $customer = wc_get_order( $id )->get_customer_id();
            $why      = 'กำลังตรวจสลิปหรือมีรายการอื่นของลูกค้าคนนี้ทำอยู่ ลองใหม่อีกครั้ง';
            // a guest has no lock of a customer: the one Bill2_After::save() holds, or a hold could be undone while its pieces are being billed
            if ( ( $customer ? Merge_Write_API::hold( $customer, 2 ) : $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', "jn_pack_$id" ) ) ) !== '0' ) {
                $why = 'บันทึกไม่สำเร็จ ลองใหม่อีกครั้ง';
                self::transaction( static function () use ( $id, $extra, $customer, $round, $inputs, $splits, $do, &$why ) {
                    $now = self::fresh( $round, $id, $customer );   // the customer may have paid meanwhile, or another round took the held pieces
                    $now['gifts'] = self::given( $now, $inputs, $splits );
                    $o   = wc_get_order( $id );
                    if ( ! $o || ! self::in_scope( $o ) ) $why = 'ออเดอร์นี้เปลี่ยนสถานะไปแล้ว';
                    elseif ( $extra === null ) $why = $do( $o, self::bill( $o, $now, $inputs, $splits ) );
                    else $why = $do( $o, array_column( self::extras( $o, $now, $inputs ), null, 'extra' )[ $extra ] ?? null );
                } ) || $why = 'บันทึกไม่สำเร็จ ลองใหม่อีกครั้ง';
                Merge_Write_API::forget( [ $id ] );   // the cache may hold what a ROLLBACK took back
                if ( $customer ) Merge_Write_API::release( $customer ); else $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', "jn_pack_$id" ) );
            }
            if ( $why === null ) $done++; else $skipped[] = [ 'id' => $id, 'extra' => $extra, 'no' => Orders_List_API::order_no( $id ), 'reason' => $why ];
        }
        return [ 'done' => $done, 'skipped' => $skipped ] + self::state( self::load( $round['cat'] ), self::stored( $round['cat'] ) );
    }

    /** true = committed · false = something threw: nothing is left behind and the reason is in the error log. */
    public static function transaction( callable $do ): bool {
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
