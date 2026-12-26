<?php
/**
 * Held pieces of an earlier order on the Bill 2 of the customer's order in a later round (Trello "Bill 2 Redesign", business-rules §3): paid with that bill and sent in its parcel, no order is made and the earlier one is never written.
 * Bill2_API works the lines out and writes them with the rest of the bill, so a recall takes them off again. Without such an order the pieces get a bill of their own: Extra_Bill_API.
 *
 * On the order that carries them:
 *   _bill2_carry      item id in the earlier order → { order (its id), from ("25" = the round it was held in), product, variation, satang, name, option, goods (what Bill 1 took for these pieces),
 *                     ship, hold (has not arrived yet: tells the customer, claims nothing), refund, reason, price of a refunded piece, china, import, extraItems, extraShipping (line totals) }
 *   _jn_carry_packed  the same item id → barcodes in the parcel. Not part of the bill, so packing never writes _bill2_carry.
 */
defined( 'ABSPATH' ) || exit;

class Bill2_Carry {

    const KEY    = '_bill2_carry';
    const PACKED = '_jn_carry_packed';
    const FIELDS = [ 'order', 'from', 'product', 'variation', 'satang', 'name', 'option', 'goods', 'ship', 'hold', 'refund', 'reason', 'price', 'china', 'import', 'extraItems', 'extraShipping' ];

    /** The lines this order carries. */
    public static function all( WC_Order $o ): array {
        return json_decode( (string) $o->get_meta( self::KEY, true ), true ) ?: [];
    }

    /** The lines for the order drawer: what is stored, the item id and the number of the earlier order. */
    public static function brief( WC_Order $o ): array {
        $out = [];
        foreach ( self::all( $o ) as $id => $l ) $out[] = [ 'item_id' => $id, 'no' => Orders_List_API::order_no( $l['order'] ) ] + $l;
        return $out;
    }

    /** Those with pieces that are shipped or refunded here, and so on no other bill. */
    public static function claimed( WC_Order $o ): array {
        return array_filter( self::all( $o ), static fn( $l ) => $l['ship'] + $l['refund'] > 0 );
    }

    /**
     * The orders that carry something, of everybody or of one customer. A cancelled one gives the pieces back.
     * shortcut: reads every order that ever carried pieces, fine up to some hundreds; then ask only for the customers of the round.
     */
    public static function carriers( ?int $customer = null ): array {
        $orders = wc_get_orders( [ 'type' => 'shop_order', 'status' => 'any', 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'meta_query' => [ [ 'key' => self::KEY, 'compare' => 'EXISTS' ] ] ] + ( $customer ? [ 'customer_id' => $customer ] : [] ) );
        return array_values( array_filter( $orders, static fn( $o ) => ! in_array( $o->get_status(), PO_API::NOT_ORDERED, true ) ) );
    }

    /** The order whose bill has held pieces of this one, null = none. */
    public static function on( WC_Order $o ): ?WC_Order {
        if ( ! $o->get_customer_id() || ! array_sum( array_column( Bill2_API::lines_of( $o ), 'hold' ) ) ) return null;   // most orders end here, without a query
        foreach ( self::carriers( $o->get_customer_id() ) as $t ) if ( array_intersect_key( self::claimed( $t ), $o->get_items() ) ) return $t;
        return null;
    }

    /** A cancelled order gave its pieces back: whether another bill has some of them by now, so that it cannot come back as it was. */
    public static function retaken( WC_Order $o ): bool {
        $others = array_filter( $o->get_customer_id() ? self::carriers( $o->get_customer_id() ) : [], static fn( $t ) => $t->get_id() !== $o->get_id() );
        foreach ( self::claimed( $o ) as $id => $l ) {
            $from  = wc_get_order( $l['order'] );
            $bills = [ self::all( $o ), ...array_map( [ self::class, 'all' ], $others ), ...( $from ? array_column( Extra_Bill_API::all( $from ), 'lines' ) : [] ) ];
            $on    = array_sum( array_map( static fn( $b ) => ( $b[ $id ]['ship'] ?? 0 ) + ( $b[ $id ]['refund'] ?? 0 ), $bills ) );
            if ( $on > ( $from ? Bill2_API::lines_of( $from )[ $id ]['hold'] ?? 0 : 0 ) ) return true;
        }
        return false;
    }

    /** Those that go in this order's parcel. Once it has left, what was not scanned went with it (the order was moved on by hand), like the order's own pieces. They are on the order's own Bill 2, so what lets that be packed lets these. */
    public static function to_pack( WC_Order $o ): array {
        return in_array( $o->get_status(), Extra_Bill_API::GONE, true ) ? [] : array_filter( self::all( $o ), static fn( $l ) => $l['ship'] > 0 );
    }

    /** Item id => barcodes. */
    public static function packed( WC_Order $o ): array {
        return array_filter( (array) ( $o->get_meta( self::PACKED, true ) ?: [] ) );
    }
}
