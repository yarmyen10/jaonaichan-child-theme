<?php
/**
 * Purchase Order (Trello "Inventory > Purchase Order"), phase 1 = read only: what the customers really ordered, per product option, for one pre-order round or Ready to ship.
 * What the bigboss page "Purchase Order" talks to. Order QTY, confirm, PO documents and translations are later phases; nothing is written here.
 *
 *   GET /wp-json/jaonaichan/v1/po/lines?round=<category id | ready>     no round = the newest pre-order round (an "Active" round does not exist yet)
 *     → { rounds [{id,name}] newest first, ready {id,name}|null, round id|'ready'|null (the one the lines are of), lines Line[], shops [text] distinct, sorted, without "" }
 *       404 round_not_found (not a round category / no Ready to ship category) · 400 when round is neither a number nor "ready"
 *   Line = { productId, variationId (0 = the product has no options), sku (the product's), name, option ("-" = no options), shop (meta _jn_shop as stored, "" = none), image (thumbnail url or ""),
 *            unit (always "": products have no unit field), qty int }
 *
 * lines: every product of the category that is published and not Inactive (catalog visibility hidden), one line per variation on sale (published); one nobody ordered has qty 0. Sorted by SKU.
 * qty (business-rules §1): pieces in orders whose Bill 1 is paid, as Order Management decides it (Orders_List_API::bill_state). Statuses in NOT_ORDERED never count, not even with the bill marked paid.
 *       Merge Bills: a merged order has no items left, they are on the main order, so every item is seen once. While the merged Bill 1 is open the main order reads "not paid", but the orders of the set that
 *       were paid before the merge stay counted: see paid_before_merge().
 */
defined( 'ABSPATH' ) || exit;

class PO_API {

    // cancelled / refunded / failed orders keep _bill1_status = paid
    const NOT_ORDERED = [ 'cancelled', 'refunded', 'failed', 'waiting-transfer', 'merged', 'trash', 'draft', 'auto-draft', 'checkout-draft' ];

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        register_rest_route( 'jaonaichan/v1', '/po/lines', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_lines' ],
            'permission_callback' => 'Auth_API::is_admin',
            'args'                => [ 'round' => [ 'type' => 'string', 'default' => '', 'pattern' => '^(ready|[0-9]+)?$' ] ],
        ] );
    }

    public static function get_lines( WP_REST_Request $request ): array|WP_Error {
        $rounds = Products_API::rounds();
        $ready  = Products_API::ready_category();
        $round  = $request['round'] === 'ready' ? 'ready' : ( (int) $request['round'] ?: ( $rounds[0]['id'] ?? null ) );
        $cat    = $round === 'ready' ? ( $ready['id'] ?? 0 ) : $round;
        if ( $round !== null && ! in_array( $cat, array_column( $round === 'ready' ? array_filter( [ $ready ] ) : $rounds, 'id' ), true ) ) {
            return new WP_Error( 'round_not_found', 'ไม่พบรอบ / หมวดนี้', [ 'status' => 404 ] );
        }

        $lines = $cat ? self::lines( $cat ) : [];
        $shops = array_values( array_unique( array_filter( array_column( $lines, 'shop' ), 'strlen' ) ) );
        sort( $shops, SORT_STRING );
        return [ 'rounds' => $rounds, 'ready' => $ready, 'round' => $round, 'lines' => $lines, 'shops' => $shops ];
    }

    private static function lines( int $cat ): array {
        $products = array_filter(
            wc_get_products( [ 'status' => 'publish', 'product_category_id' => [ $cat ], 'limit' => -1 ] ),
            static fn( $p ) => $p->get_catalog_visibility() !== 'hidden'
        );
        usort( $products, static fn( $a, $b ) => strnatcasecmp( $a->get_sku(), $b->get_sku() ) ?: $a->get_id() <=> $b->get_id() );
        $qty = self::ordered( array_map( static fn( $p ) => $p->get_id(), $products ) );

        $lines = [];
        foreach ( $products as $p ) {
            $line = [
                'productId'   => $p->get_id(),
                'variationId' => 0,
                'sku'         => (string) $p->get_sku(),
                'name'        => wp_specialchars_decode( $p->get_name(), ENT_QUOTES ),
                'option'      => '-',
                'shop'        => (string) $p->get_meta( '_jn_shop', true, 'edit' ),
                'image'       => (string) wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' ),
                'unit'        => '',
                'qty'         => $qty[ $p->get_id() ] ?? 0,
            ];
            if ( ! $p->is_type( 'variable' ) ) { $lines[] = $line; continue; }
            foreach ( $p->get_children() as $vid ) {
                $v = wc_get_product( $vid );
                if ( ! $v || $v->get_status() !== 'publish' ) continue;   // switched off
                $option  = wp_specialchars_decode( wc_get_formatted_variation( $v, true, false ), ENT_QUOTES );
                $lines[] = [ 'variationId' => $vid, 'option' => $option === '' ? '-' : $option, 'qty' => $qty[ $vid ] ?? 0 ] + $line;
            }
        }
        return $lines;
    }

    /**
     * Pieces ordered and paid (Bill 1): variation id, or product id when the item has no variation → pieces.
     * shortcut: reads every order that has one of these products (about 2.5 ms each), fine up to a few thousand; past that keep the sums in a table of their own.
     */
    private static function ordered( array $product_ids ): array {
        global $wpdb;
        if ( ! $product_ids ) return [];
        $in  = implode( ',', array_fill( 0, count( $product_ids ), '%s' ) );   // %s: meta_value is text
        $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT i.order_id FROM {$wpdb->prefix}woocommerce_order_items i
             JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id AND m.meta_key = '_product_id' AND m.meta_value IN ($in)
             WHERE i.order_item_type = 'line_item'", $product_ids ) ) );

        $qty = [];
        foreach ( array_chunk( $ids, 100 ) as $chunk ) {
            $want = array_flip( $chunk );   // same read as Orders_List_API::collect(); type = shop_order leaves refunds out
            foreach ( wc_get_orders( [ 'post__in' => $chunk, 'type' => 'shop_order', 'status' => 'any', 'limit' => -1 ] ) as $o ) {
                $status = $o->get_status();
                if ( ! isset( $want[ $o->get_id() ] ) || in_array( $status, self::NOT_ORDERED, true ) ) continue;
                $paid = Orders_List_API::bill_state( $o, 1, $status, false ) === 'paid' ? null : self::paid_before_merge( $o );   // null = all of it
                foreach ( $o->get_items() as $item_id => $item ) {
                    $key         = $item->get_variation_id() ?: $item->get_product_id();
                    $n           = (int) $item->get_quantity();
                    $qty[ $key ] = ( $qty[ $key ] ?? 0 ) + ( $paid === null ? $n : min( $n, $paid[ $item_id ] ?? 0 ) );
                }
            }
        }
        return $qty;
    }

    /**
     * The main order of a merge whose merged Bill 1 is not paid yet: item id → pieces that were paid before the merge, [] for any other order.
     * From the merge's own snapshot of each order of the set, minus the orders whose Bill 1 went into the merged bill. (Not from _merge_record's item → source or history: a set can hold an order that was
     * a main order itself, and the items it had taken over name the first order, which has no paid bill line.) Pieces an Edit Bill added after the merge are on the open bill, hence min() in ordered().
     */
    private static function paid_before_merge( WC_Order $o ): array {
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
