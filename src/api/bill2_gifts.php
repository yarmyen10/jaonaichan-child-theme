<?php
/**
 * Gifts (Trello "Bill 2 Redesign", business-rules §3): a name and a number of pieces, no product, no price, no stock. Entered as a Reward of type "gift" (Bill2_API), stored with the other rewards of the published Bill 2.
 * A gift goes in the parcel of its bill. When that bill ships nothing, or everything it ships was refunded or held back after it was paid (Bill2_After), it waits, and goes with the first bill of a later round that ships something for this customer: that is worked out, never stored on the order that gave it.
 * What is stored is the claim, a copy on the bill that takes it, so a recall or a cancel gives the gift back by itself. All gifts of an order move together.
 *
 *   _bill2_gifts      on the Bill 2 that took them: [ { order (the id of the order that gave it), from ("26" = its round), reason (the name), qty } ]; an extra Thai bill has the same list under `gifts`
 *   _jn_gifts_packed  keys (see to_pack()) of the gifts that are in the parcel. Not part of the bill.
 */
defined( 'ABSPATH' ) || exit;

class Bill2_Gifts {

    const KEY    = '_bill2_gifts';
    const PACKED = '_jn_gifts_packed';

    /** Given on this Bill 2. */
    public static function own( WC_Order $o ): array {
        return array_values( array_filter( Bill2_API::rewards( $o ), static fn( $r ) => $r['type'] === 'gift' ) );
    }

    /** Taken over from earlier orders, by its Bill 2 ($extra null) or by that extra bill. */
    public static function taken( WC_Order $o, ?int $extra = null ): array {
        return $extra === null ? ( json_decode( (string) $o->get_meta( self::KEY, true ), true ) ?: [] ) : ( Extra_Bill_API::all( $o )[ $extra ]['gifts'] ?? [] );
    }

    /** Whether its Bill 2 ships a piece, its own or one an earlier round held back. Not one that was refunded or held back after it was paid. */
    public static function ships( WC_Order $o ): bool {
        return array_sum( Bill2_API::ships_of( $o ) ) + array_sum( array_column( Bill2_Carry::all( $o ), 'ship' ) ) > 0;
    }

    /** Its gifts that its own Bill 2 does not send, whether another bill has them by now or not. */
    public static function waiting( WC_Order $o ): array {
        $own = in_array( (string) $o->get_meta( '_bill2_status', true ), [ '', 'draft' ], true ) ? [] : self::own( $o );
        return $own && ! self::ships( $o ) ? $own : [];
    }

    /** The orders that may have taken them: of the same customer, two guests are not one. */
    public static function takers( WC_Order $o ): array {
        return ! $o->get_customer_id() ? [ $o ] : wc_get_orders( [ 'type' => 'shop_order', 'status' => 'any', 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'customer_id' => $o->get_customer_id(),
            'meta_query' => [ 'relation' => 'OR', [ 'key' => self::KEY, 'compare' => 'EXISTS' ], [ 'key' => Extra_Bill_API::LAST, 'compare' => 'EXISTS' ] ] ] );
    }

    /** The bill that has the waiting gifts of this order: [ order, null = its Bill 2 | the number of an extra bill ], null = none. A cancelled order gives them back, unless they are in its parcel; so does a Bill 2 that ships nothing any more. */
    public static function on( WC_Order $o, int $except = 0 ): ?array {
        if ( ! self::waiting( $o ) ) return null;   // most orders end here, without a query
        foreach ( self::takers( $o ) as $t ) {
            if ( $t->get_id() === $except || ( in_array( $t->get_status(), PO_API::NOT_ORDERED, true ) && ! self::packed( $t ) ) ) continue;
            foreach ( [ null, ...array_keys( Extra_Bill_API::all( $t ) ) ] as $n ) if ( in_array( $o->get_id(), array_column( self::taken( $t, $n ), 'order' ), true ) && ( $n !== null || self::ships( $t ) || self::packed( $t ) ) ) return [ $t, $n ];
        }
        return null;
    }

    /** A cancelled order gave the gifts back: whether they are on another bill by now, or are not what they were, so that it cannot come back as it was. */
    public static function retaken( WC_Order $o ): bool {
        $by = [];
        foreach ( [ null, ...array_keys( Extra_Bill_API::all( $o ) ) ] as $n ) foreach ( self::taken( $o, $n ) as $g ) $by[ $g['order'] ][] = [ $g['reason'], $g['qty'] ];
        foreach ( $by as $id => $gifts ) {
            $from = wc_get_order( $id );
            if ( ! $from instanceof WC_Order || in_array( $from->get_status(), PO_API::NOT_ORDERED, true ) ) continue;   // nobody else can get them
            if ( self::on( $from, $o->get_id() ) || $gifts !== array_map( static fn( $g ) => [ $g['reason'], $g['qty'] ], self::waiting( $from ) ) ) return true;
        }
        return false;
    }

    /** The lines for the order drawer; later = not in the parcel of this bill. */
    public static function brief( WC_Order $o ): array {
        $later = ! self::ships( $o );
        return array_map( static fn( $g ) => [ 'reason' => $g['reason'], 'qty' => $g['qty'], 'from' => $g['from'] ?? '', 'later' => $later ], [ ...self::own( $o ), ...self::taken( $o ) ] );
    }

    /**
     * What has to be in the parcel besides the pieces: [ { key, name, qty, packed } ]. As with the pieces, once the first parcel has left only the extra bills that were not sent count.
     * The key changes with the gift: a packer who ticked what the bill said before has to look again.
     */
    public static function to_pack( WC_Order $o ): array {
        $bills = in_array( $o->get_status(), Extra_Bill_API::GONE, true ) || ! self::ships( $o ) ? [] : [ 2 => [ ...self::own( $o ), ...self::taken( $o ) ] ];
        foreach ( Extra_Bill_API::all( $o ) as $n => $b ) if ( Extra_Bill_API::settled( $b ) && ! $b['sent_at'] ) $bills[ $n ] = $b['gifts'] ?? [];
        $packed = self::packed( $o );
        $out    = [];
        foreach ( $bills as $n => $gifts ) foreach ( $gifts as $i => $g ) {
            $key   = "$n-$i-" . substr( md5( wp_json_encode( $g ) ), 0, 8 );
            $out[] = [ 'key' => $key, 'name' => $g['reason'], 'qty' => $g['qty'], 'packed' => in_array( $key, $packed, true ) ];
        }
        return $out;
    }

    /** Keys. */
    public static function packed( WC_Order $o ): array {
        return array_filter( (array) ( $o->get_meta( self::PACKED, true ) ?: [] ) );
    }
}
