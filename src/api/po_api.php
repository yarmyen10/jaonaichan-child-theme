<?php
/**
 * Purchase Order (Trello "Inventory > Purchase Order"): what the customers really ordered, per product option, for one pre-order round or Ready to ship, and what the admin will order from the shops.
 * What the bigboss page "Purchase Order" talks to. PO documents and translations are phase 3. Products and orders are only read; what is entered here lives in two tables of its own.
 *
 *   GET /wp-json/jaonaichan/v1/po/lines?round=<category id | ready>     no round = the newest pre-order round (an "Active" round does not exist yet)
 *     → { rounds [{id,name}] newest first, ready {id,name}|null, round id|'ready'|null (the one the lines are of), lines Line[], shops [text] distinct, sorted, without "", orphans Orphan[] }
 *       404 round_not_found (not a round category / no Ready to ship category) · 400 when round is neither a number nor "ready"
 *   PATCH /wp-json/jaonaichan/v1/po/lines   { round, productId, variationId, orderQty? int 0…999999 | null, unit? text ≤ 20, was? {orderQty?, unit?} = what the admin saw before the edit }
 *     → { round, lines [the line, without qty] } · 400 invalid_order_qty / invalid_unit / nothing_to_save · 404 line_not_found · 409 confirmed (unlock first) / changed (somebody else edited it)
 *   POST  /wp-json/jaonaichan/v1/po/confirm { round, level option|product|shop, productId, variationId | productId | shop ("" = no shop), seen? { "product/variation": [orderQty, unit] } = what the admin checked }
 *   POST  /wp-json/jaonaichan/v1/po/unlock  the same without seen
 *     → { round, changed int, lines Line[] of the scope } · 404 line_not_found · 409 order_qty_missing (nothing is confirmed) / changed. What is already confirmed / unlocked is skipped.
 *       product = every option of it, shop = every line of the whole round whose shop is exactly that text. The scope is worked out here, never taken from the page.
 *   Line = { productId, variationId (0 = the product has no options), sku (the product's), name, option ("-" = no options), shop (meta _jn_shop as stored, "" = none), image (thumbnail url or ""),
 *            unit (as entered here, "" = none: products have no unit field), qty int, orderQty int|null (null = not entered, 0 = do not order), confirmed bool, confirmedAt ISO UTC|null, confirmedBy name|null,
 *            qtySnapshot int|null (qty when it was confirmed) }
 *   Orphan = { productId, variationId, sku, name, option, qty, reason draft|private|trash|hidden|variation_off|variation_deleted|option_missing }: paid for, but not in lines, so nobody would order it. Read only.
 *       A product deleted for good, or moved to another category, is not found: only the category says which round it was.
 *
 * lines: every product of the category that is published and not Inactive (catalog visibility hidden), one line per variation on sale (published); one nobody ordered has qty 0. Sorted by SKU.
 * qty (business-rules §1): pieces in orders whose Bill 1 is paid, as Order Management decides it (Orders_List_API::bill_state). Statuses in NOT_ORDERED never count, not even with the bill marked paid.
 *       Merge Bills: a merged order has no items left, they are on the main order, so every item is seen once. While the merged Bill 1 is open the main order reads "not paid", but the orders of the set that
 *       were paid before the merge stay counted: see paid_before_merge().
 *       A product sold again: pieces on a Bill 2 that another round issued, also the held ones, were ordered in that round and do not count here (Bill2_API::of_other_round()). Without a Bill 2, or with one from the old page,
 *       which does not say its round, they count. qtySnapshot is not worked out again: a line confirmed earlier keeps the number of that moment.
 *
 * Saved per round + product id + variation id (a renamed product, SKU or option keeps its numbers); sku / option_text are only what it was called at the last save. No row = nothing entered yet.
 */
defined( 'ABSPATH' ) || exit;

class PO_API {

    // cancelled / refunded / failed orders keep _bill1_status = paid
    const NOT_ORDERED = [ 'cancelled', 'refunded', 'failed', 'waiting-transfer', 'merged', 'trash', 'draft', 'auto-draft', 'checkout-draft' ];

    const ANY_STATUS = [ 'publish', 'private', 'draft', 'pending', 'future', 'trash' ];   // 'any' leaves the trash out
    const MAX_QTY    = 999999;
    const DB_VERSION = '1.0';

    public static function init(): void {
        add_action( 'init',          [ self::class, 'maybe_create_table' ] );
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    private static function table( string $name ): string {
        return $GLOBALS['wpdb']->prefix . "jaonaichan_po_$name";
    }

    public static function maybe_create_table(): void {
        if ( get_option( 'jaonaichan_po_db_version' ) === self::DB_VERSION ) return;

        // InnoDB: a confirm is all or nothing. Times are UTC.
        $end = 'ENGINE=InnoDB ' . $GLOBALS['wpdb']->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( 'CREATE TABLE ' . self::table( 'line' ) . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            round_key varchar(20) NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            sku text NULL,
            option_text text NULL,
            unit varchar(20) NOT NULL DEFAULT '',
            order_qty int(10) unsigned NULL,
            qty_snapshot int(10) unsigned NULL,
            shop text NULL,
            confirmed tinyint(1) NOT NULL DEFAULT 0,
            confirmed_by bigint(20) unsigned NULL,
            confirmed_at datetime NULL,
            updated_by bigint(20) unsigned NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY line (round_key,product_id,variation_id)
        ) $end;" );
        dbDelta( 'CREATE TABLE ' . self::table( 'log' ) . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            po_line_id bigint(20) unsigned NOT NULL,
            action varchar(10) NOT NULL,
            level varchar(10) NOT NULL,
            old_json text NOT NULL,
            new_json text NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY po_line_id (po_line_id)
        ) $end;" );
        update_option( 'jaonaichan_po_db_version', self::DB_VERSION );
    }

    public static function register_routes(): void {
        register_rest_route( 'jaonaichan/v1', '/po/lines', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_lines' ],
            'permission_callback' => 'Auth_API::is_admin',
            'args'                => [ 'round' => [ 'type' => 'string', 'default' => '', 'pattern' => '^(ready|[0-9]+)?$' ] ],
        ] );

        // a write names its round (GET gives a number or "ready"); orderQty and unit are checked in save_line(), with a message for the admin
        $round = [ 'type' => [ 'integer', 'string' ], 'required' => true, 'pattern' => '^(ready|[0-9]+)$' ];
        $id    = [ 'type' => 'integer', 'minimum' => 0, 'default' => 0 ];
        register_rest_route( 'jaonaichan/v1', '/po/lines', [
            'methods'             => 'PATCH',
            'callback'            => [ self::class, 'save_line' ],
            'permission_callback' => 'Auth_API::is_admin',
            'args'                => [ 'round' => $round, 'productId' => $id, 'variationId' => $id, 'was' => [ 'type' => 'object' ] ],
        ] );
        foreach ( [ 'confirm', 'unlock' ] as $action ) {
            register_rest_route( 'jaonaichan/v1', "/po/$action", [
                'methods'             => 'POST',
                'callback'            => static fn( WP_REST_Request $r ) => self::set_confirmed( $r, $action ),
                'permission_callback' => 'Auth_API::is_admin',
                'args'                => [
                    'round' => $round, 'level' => [ 'type' => 'string', 'required' => true, 'enum' => [ 'option', 'product', 'shop' ] ],
                    'productId' => $id, 'variationId' => $id, 'shop' => [ 'type' => 'string' ], 'seen' => [ 'type' => 'object' ],
                ],
            ] );
        }
    }

    private static function refuse( int $status, string $code, string $message ): WP_Error {
        return new WP_Error( $code, $message, [ 'status' => $status ] );
    }

    /** The category id of a round ("ready" or an id), 0 = there is no such round. */
    private static function category( string $round, array $rounds, ?array $ready ): int {
        if ( $round === 'ready' ) return $ready['id'] ?? 0;
        return in_array( (int) $round, array_column( $rounds, 'id' ), true ) ? (int) $round : 0;
    }

    public static function get_lines( WP_REST_Request $request ): array|WP_Error {
        $rounds = Products_API::rounds();
        $ready  = Products_API::ready_category();
        $round  = $request['round'] === '' ? ( $rounds[0]['id'] ?? null ) : $request['round'];
        $cat    = $round === null ? 0 : self::category( (string) $round, $rounds, $ready );
        if ( $round !== null && ! $cat ) return self::refuse( 404, 'round_not_found', 'ไม่พบรอบ / หมวดนี้' );
        if ( $round !== null && $round !== 'ready' ) $round = $cat;

        $products = $cat ? self::products( $cat ) : [];
        $sold     = self::ordered( array_keys( $products ), $cat );
        $lines    = self::lines( self::on_sale( $products ), $sold );
        $orphans  = self::orphans( $products, array_diff_key( $sold, $lines ) );
        $lines    = array_values( self::with_saved( $lines, self::saved( (string) $round ) ) );
        $shops    = array_values( array_unique( array_filter( array_column( $lines, 'shop' ), 'strlen' ) ) );
        sort( $shops, SORT_STRING );
        return [ 'rounds' => $rounds, 'ready' => $ready, 'round' => $round, 'lines' => $lines, 'shops' => $shops, 'orphans' => $orphans ];
    }

    // =========================================================================
    // Order QTY, unit, confirm, unlock
    // =========================================================================

    public static function save_line( WP_REST_Request $r ): array|WP_Error {
        $set = [];
        if ( $r->has_param( 'orderQty' ) ) {
            $n = $r['orderQty'];
            if ( $n !== null && ( ! is_int( $n ) || $n < 0 || $n > self::MAX_QTY ) ) return self::refuse( 400, 'invalid_order_qty', 'Order QTY ต้องเป็นจำนวนเต็ม 0 – ' . number_format( self::MAX_QTY ) );
            $set['order_qty'] = $n;
        }
        if ( $r->has_param( 'unit' ) ) {
            $unit = is_string( $r['unit'] ) ? trim( $r['unit'] ) : null;
            if ( $unit === null || mb_strlen( $unit ) > 20 ) return self::refuse( 400, 'invalid_unit', 'Unit ต้องไม่เกิน 20 ตัวอักษร' );
            $set['unit'] = $unit;
        }
        if ( ! $set ) return self::refuse( 400, 'nothing_to_save', 'ไม่มีค่าที่จะบันทึก' );
        $scope = self::scope( $r, 'option', false );
        if ( is_wp_error( $scope ) ) return $scope;

        [ $round, $lines ] = $scope;
        return self::locked( $round, static function () use ( $r, $round, $lines, $set ) {
            $rows = self::saved( $round );
            $key  = array_key_first( $lines );
            $old  = self::state( $rows[ $key ] ?? null );
            if ( $old['confirmed'] ) return self::refuse( 409, 'confirmed', 'รายการนี้ยืนยันแล้ว กด "แก้ไข" เพื่อปลดล็อกก่อน' );
            foreach ( [ 'orderQty', 'unit' ] as $field ) if ( array_key_exists( $field, $r['was'] ?? [] ) && $r['was'][ $field ] !== $old[ $field ] ) return self::changed();
            $new = self::state( $set + ( $rows[ $key ] ?? [] ) );
            if ( $new !== $old ) self::write( $round, $lines[ $key ], $rows[ $key ] ?? null, $set, 'edit', 'option' );
            unset( $lines[ $key ]['qty'] );   // not counted here: it reads every order of the product
            return self::answer( $round, $lines );
        } );
    }

    public static function set_confirmed( WP_REST_Request $r, string $action ): array|WP_Error {
        $on    = $action === 'confirm';
        $level = $r['level'];
        $scope = self::scope( $r, $level, true );
        if ( is_wp_error( $scope ) ) return $scope;

        [ $round, $lines ] = $scope;
        return self::locked( $round, static function () use ( $r, $round, $lines, $on, $level, $action ) {
            $rows = self::saved( $round );
            $todo = array_filter( $lines, static fn( $key ) => self::state( $rows[ $key ] ?? null )['confirmed'] !== $on, ARRAY_FILTER_USE_KEY );
            if ( $on ) {
                $empty = count( array_filter( array_keys( $todo ), static fn( $key ) => ! isset( $rows[ $key ]['order_qty'] ) ) );
                if ( $empty ) return self::refuse( 409, 'order_qty_missing', "ยังไม่ได้กรอก Order QTY $empty ตัวเลือก จึงยังไม่ได้ยืนยันรายการใด" );
                if ( $r['seen'] !== null ) foreach ( $todo as $key => $_ ) if ( ( $r['seen'][ $key ] ?? null ) !== [ (int) $rows[ $key ]['order_qty'], $rows[ $key ]['unit'] ] ) return self::changed();
            }
            foreach ( $todo as $key => $line ) {
                $set = $on
                    ? [ 'confirmed' => 1, 'confirmed_by' => get_current_user_id(), 'confirmed_at' => current_time( 'mysql', true ), 'qty_snapshot' => $line['qty'], 'shop' => $line['shop'] ]
                    : [ 'confirmed' => 0, 'confirmed_by' => null, 'confirmed_at' => null, 'qty_snapshot' => null, 'shop' => null ];
                self::write( $round, $line, $rows[ $key ], $set, $action, $level );
            }
            return self::answer( $round, $lines, count( $todo ) );
        } );
    }

    private static function changed(): WP_Error {
        return self::refuse( 409, 'changed', 'มีแอดมินคนอื่นแก้รายการนี้ไปแล้ว กรุณาตรวจค่าล่าสุดอีกครั้ง' );
    }

    private static function answer( string $round, array $lines, int $changed = 1 ): array {
        return [ 'round' => $round === 'ready' ? 'ready' : (int) $round, 'changed' => $changed, 'lines' => array_values( self::with_saved( $lines, self::saved( $round ) ) ) ];
    }

    /**
     * [ round key, "product/variation" => Line ] of what a write points at, from the same list as GET: what left the list can be neither edited, confirmed nor unlocked.
     * $count = with qty (reads the orders).
     */
    private static function scope( WP_REST_Request $r, string $level, bool $count ): array|WP_Error {
        $round = (string) $r['round'];
        $cat   = self::category( $round, Products_API::rounds(), Products_API::ready_category() );
        if ( ! $cat ) return self::refuse( 404, 'round_not_found', 'ไม่พบรอบ / หมวดนี้' );
        if ( $level === 'shop' ? $r['shop'] === null : ! $r['productId'] ) return self::refuse( 400, 'scope_missing', 'ไม่ได้ระบุสินค้าหรือร้าน' );

        $products = self::on_sale( self::products( $cat, $level === 'shop' ? 0 : $r['productId'] ) );
        if ( $level === 'shop' ) $products = array_filter( $products, static fn( $p ) => self::shop( $p ) === $r['shop'] );
        $lines = self::lines( $products, $count ? self::ordered( array_keys( $products ), $cat ) : [] );
        if ( $level === 'option' ) $lines = array_intersect_key( $lines, [ "{$r['productId']}/{$r['variationId']}" => 1 ] );
        if ( ! $lines ) return self::refuse( 404, 'line_not_found', 'ไม่พบรายการนี้ในรอบ / หมวดที่เลือก' );
        return [ $round === 'ready' ? 'ready' : (string) $cat, $lines ];
    }

    /** What was entered for a round: "product/variation" => table row. */
    private static function saved( string $round ): array {
        global $wpdb;
        $out = [];
        foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'line' ) . ' WHERE round_key = %s', $round ), ARRAY_A ) ?: [] as $row ) $out[ "{$row['product_id']}/{$row['variation_id']}" ] = $row;
        return $out;
    }

    /** "product/variation" => pieces a confirmed line of the round got from the shop (Bill2_API: fewer than the customers paid for = somebody gets a refund). Not entered or not confirmed = no entry. */
    public static function supply( int $cat ): array {
        $sure = array_filter( array_map( [ self::class, 'state' ], self::saved( (string) $cat ) ), static fn( $s ) => $s['confirmed'] && $s['orderQty'] !== null );
        return array_map( static fn( $s ) => $s['orderQty'], $sure );
    }

    /** What the admin entered, typed; it is also what the log keeps. */
    private static function state( ?array $row ): array {
        return [
            'orderQty'    => isset( $row['order_qty'] ) ? (int) $row['order_qty'] : null,
            'unit'        => $row['unit'] ?? '',
            'confirmed'   => (bool) ( $row['confirmed'] ?? false ),
            'qtySnapshot' => isset( $row['qty_snapshot'] ) ? (int) $row['qty_snapshot'] : null,
            'shop'        => $row['shop'] ?? null,
        ];
    }

    private static function with_saved( array $lines, array $rows ): array {
        foreach ( $lines as $key => $line ) {
            $row   = $rows[ $key ] ?? null;
            $state = self::state( $row );
            unset( $state['shop'] );   // the line shows the product's shop of today
            $by            = $state['confirmed'] ? get_userdata( (int) $row['confirmed_by'] ) : false;
            $lines[ $key ] = array_merge( $line, $state, [ 'confirmedAt' => $state['confirmed'] ? str_replace( ' ', 'T', $row['confirmed_at'] ) . 'Z' : null, 'confirmedBy' => $by ? $by->display_name : null ] );
        }
        return $lines;
    }

    /** One line and its log row; only inside locked(), which undoes both when something fails. */
    private static function write( string $round, array $line, ?array $row, array $set, string $action, string $level ): void {
        global $wpdb;
        $user = get_current_user_id();
        $at   = current_time( 'mysql', true );
        $data = $set + [ 'sku' => $line['sku'], 'option_text' => $line['option'], 'updated_by' => $user, 'updated_at' => $at ];
        $ok   = $row
            ? $wpdb->update( self::table( 'line' ), $data, [ 'id' => $row['id'] ] )
            : $wpdb->insert( self::table( 'line' ), $data + [ 'round_key' => $round, 'product_id' => $line['productId'], 'variation_id' => $line['variationId'] ] );
        $ok = $ok !== false && $wpdb->insert( self::table( 'log' ), [
            'po_line_id' => $row['id'] ?? $wpdb->insert_id, 'action' => $action, 'level' => $level, 'user_id' => $user, 'created_at' => $at,
            'old_json'   => wp_json_encode( self::state( $row ), JSON_UNESCAPED_UNICODE ), 'new_json' => wp_json_encode( self::state( $set + ( $row ?? [] ) ), JSON_UNESCAPED_UNICODE ),
        ] );
        if ( ! $ok ) throw new RuntimeException( "purchase order: could not write {$line['productId']}/{$line['variationId']}: $wpdb->last_error" );
    }

    /** One write per round at a time, in one transaction: a WP_Error or an exception from $do leaves nothing behind. As Merge_Write_API::locked(). */
    private static function locked( string $round, callable $do ): array|WP_Error {
        global $wpdb;
        $lock = 'jn_po_' . substr( md5( DB_NAME ), 0, 8 ) . "_$round";   // GET_LOCK names are server-wide
        if ( $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) !== '1' ) return self::refuse( 503, 'busy', 'มีแอดมินคนอื่นกำลังบันทึกอยู่ กรุณาลองใหม่' );
        $retries = $wpdb->reconnect_retries;
        try {
            $wpdb->reconnect_retries = 0;   // a new connection would go on outside the transaction
            $wpdb->query( 'SET autocommit = 0' );
            $res = $do();
            if ( is_wp_error( $res ) ) $wpdb->query( 'ROLLBACK' );
            elseif ( $wpdb->query( 'COMMIT' ) === false ) throw new RuntimeException( 'purchase order: COMMIT failed' );
        } catch ( Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( $e->getMessage() );
            $res = self::refuse( 500, 'save_failed', 'บันทึกไม่สำเร็จ ไม่มีอะไรเปลี่ยนแปลง กรุณาลองใหม่' );
        } finally {
            $wpdb->query( 'SET autocommit = 1' );
            $wpdb->reconnect_retries = $retries;
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
        return $res;
    }

    // =========================================================================
    // The list
    // =========================================================================

    /** Product id => product: everything that carries the category, on sale or not, by SKU. $only = just this one. */
    public static function products( int $cat, int $only = 0 ): array {
        $products = wc_get_products( [ 'status' => self::ANY_STATUS, 'product_category_id' => [ $cat ], 'limit' => -1 ] + ( $only ? [ 'include' => [ $only ] ] : [] ) );
        usort( $products, static fn( $a, $b ) => strnatcasecmp( $a->get_sku(), $b->get_sku() ) ?: $a->get_id() <=> $b->get_id() );
        return array_combine( array_map( static fn( $p ) => $p->get_id(), $products ), $products );
    }

    private static function on_sale( array $products ): array {
        return array_filter( $products, static fn( $p ) => $p->get_status() === 'publish' && $p->get_catalog_visibility() !== 'hidden' );
    }

    private static function shop( WC_Product $p ): string {
        return (string) $p->get_meta( '_jn_shop', true, 'edit' );
    }

    public static function option( WC_Product $variation ): string {
        $text = wp_specialchars_decode( wc_get_formatted_variation( $variation, true, false ), ENT_QUOTES );
        return $text === '' ? '-' : $text;
    }

    /** "product/variation" => Line, still without what was entered. $sold = ordered(). */
    private static function lines( array $products, array $sold ): array {
        $lines = [];
        foreach ( $products as $id => $p ) {
            $line = [
                'productId'   => $id,
                'variationId' => 0,
                'sku'         => (string) $p->get_sku(),
                'name'        => wp_specialchars_decode( $p->get_name(), ENT_QUOTES ),
                'option'      => '-',
                'shop'        => self::shop( $p ),
                'image'       => (string) wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' ),
                'unit'        => '',
                'qty'         => $sold[ "$id/0" ]['qty'] ?? 0,
            ];
            if ( ! $p->is_type( 'variable' ) ) { $lines[ "$id/0" ] = $line; continue; }
            foreach ( $p->get_children() as $vid ) {
                $v = wc_get_product( $vid );
                if ( ! $v || $v->get_status() !== 'publish' ) continue;   // switched off
                $lines[ "$id/$vid" ] = [ 'variationId' => $vid, 'option' => self::option( $v ), 'qty' => $sold[ "$id/$vid" ]['qty'] ?? 0 ] + $line;
            }
        }
        return $lines;
    }

    /** What is paid for but not in the lines. $sold = the part of ordered() that has no line. */
    private static function orphans( array $products, array $sold ): array {
        $out = [];
        foreach ( $sold as $key => $s ) {
            if ( ! $s['qty'] ) continue;
            [ $id, $vid ] = array_map( 'intval', explode( '/', $key ) );
            $p      = $products[ $id ];
            $v      = $vid ? wc_get_product( $vid ) : false;
            $status = $p->get_status();
            $out[]  = [
                'productId'   => $id,
                'variationId' => $vid,
                'sku'         => (string) $p->get_sku(),
                'name'        => wp_specialchars_decode( $p->get_name(), ENT_QUOTES ),
                'option'      => $v ? self::option( $v ) : ( $vid ? $s['name'] : '-' ),   // a deleted option: as the order calls it
                'qty'         => $s['qty'],
                'reason'      => match ( true ) {
                    in_array( $status, [ 'trash', 'private' ], true ) => $status,
                    $status !== 'publish'                             => 'draft',
                    $p->get_catalog_visibility() === 'hidden'         => 'hidden',
                    (bool) $v                                         => 'variation_off',
                    (bool) $vid                                       => 'variation_deleted',
                    default                                           => 'option_missing',   // bought when the product had no options yet
                },
            ];
        }
        usort( $out, static fn( $a, $b ) => strnatcasecmp( $a['sku'], $b['sku'] ) ?: [ $a['productId'], $a['variationId'] ] <=> [ $b['productId'], $b['variationId'] ] );
        return $out;
    }

    /**
     * Every order that has one of these products and is not in NOT_ORDERED, paid or not. Bill2_API reads its round with it too.
     * shortcut: reads all of them (about 2.5 ms each), fine up to a few thousand; past that keep the sums in a table of their own.
     */
    public static function orders_with( array $product_ids ): Generator {
        global $wpdb;
        if ( ! $product_ids ) return;
        $in  = implode( ',', array_fill( 0, count( $product_ids ), '%s' ) );   // %s: meta_value is text
        $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT i.order_id FROM {$wpdb->prefix}woocommerce_order_items i
             JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id AND m.meta_key = '_product_id' AND m.meta_value IN ($in)
             WHERE i.order_item_type = 'line_item'", $product_ids ) ) );

        foreach ( array_chunk( $ids, 100 ) as $chunk ) {
            $want = array_flip( $chunk );   // same read as Orders_List_API::collect(); type = shop_order leaves refunds out
            foreach ( wc_get_orders( [ 'post__in' => $chunk, 'type' => 'shop_order', 'status' => 'any', 'limit' => -1 ] ) as $o ) {
                if ( isset( $want[ $o->get_id() ] ) && ! in_array( $o->get_status(), self::NOT_ORDERED, true ) ) yield $o;
            }
        }
    }

    /** "product/variation" of an order item. */
    public static function option_key( WC_Order_Item_Product $item ): string {
        return $item->get_product_id() . '/' . ( $item->get_variation_id() ?: (int) wc_get_order_item_meta( $item->get_id(), '_variation_id' ) );   // the item object says 0 for a deleted option
    }

    /** Pieces ordered and paid (Bill 1) of these products that the round $cat has to order: "product/variation" (variation 0 = none) → { qty, name (of the first order item) }. */
    private static function ordered( array $product_ids, int $cat ): array {
        $sold = [];
        foreach ( self::orders_with( $product_ids ) as $o ) {
            $paid = Orders_List_API::bill_state( $o, 1, $o->get_status(), false ) === 'paid' ? null : self::paid_before_merge( $o );   // null = all of it
            $other = Bill2_API::of_other_round( $o, $cat );
            foreach ( $o->get_items() as $item_id => $item ) {
                if ( ! in_array( $item->get_product_id(), $product_ids, true ) ) continue;   // the order's other products
                if ( $other && ! self::from_rts( $o, $item_id ) ) continue;
                $key = self::option_key( $item );
                $n   = (int) $item->get_quantity();
                $sold[ $key ] ??= [ 'qty' => 0, 'name' => wp_specialchars_decode( $item->get_name(), ENT_QUOTES ) ];
                $sold[ $key ]['qty'] += $paid === null ? $n : min( $n, $paid[ $item_id ] ?? 0 );
            }
        }
        return $sold;
    }

    /** Ready to ship goods that were merged into a pre-order: the round of its Bill 2 says nothing about them. */
    private static function from_rts( WC_Order $o, int $item_id ): bool {
        $from = wc_get_order( Merge_Write_API::record( $o )['items'][ $item_id ] ?? 0 );
        return $from && $from->get_meta( '_is_rts_order', true ) === '1';
    }

    /**
     * The main order of a merge whose merged Bill 1 is not paid yet: item id → pieces that were paid before the merge, [] for any other order.
     * From the merge's own snapshot of each order of the set, minus the orders whose Bill 1 went into the merged bill. (Not from _merge_record's item → source or history: a set can hold an order that was
     * a main order itself, and the items it had taken over name the first order, which has no paid bill line.) Pieces an Edit Bill added after the merge are on the open bill, hence min() in ordered().
     */
    public static function paid_before_merge( WC_Order $o ): array {
        $record = Merge_Write_API::record( $o );
        if ( ! $record ) return [];
        $owed = array_column( array_filter( $record['unpaid'], static fn( $u ) => $u['bill'] === 1 ), 'order_id' );
        $paid = [];
        foreach ( $o->get_meta( Merge_Write_API::SNAPSHOT, true ) ?: [] as $id => $before ) {
            if ( in_array( $id, $owed, true ) ) continue;
            foreach ( $before['rows']['meta'] as $m ) if ( $m['meta_key'] === '_qty' ) $paid[ (int) $m['order_item_id'] ] = (int) $m['meta_value'];
        }
        return $paid;
    }
}

PO_API::init();
