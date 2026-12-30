<?php
defined( 'ABSPATH' ) || exit;

class Barcode_Pack_API {

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        register_rest_route( 'jaonaichan/v1', '/barcode-pack', [
            'methods'             => 'POST',
            'callback'            => [ self::class, 'handle' ],
            'permission_callback' => 'Auth_API::is_admin',
        ] );
    }

    public static function handle( WP_REST_Request $request ) {
        $body   = $request->get_json_params();
        $action = $body['action'] ?? '';

        switch ( $action ) {
            case 'get_order_items':
                return self::get_order_items( $body );
            case 'validate_barcode':
                return self::validate_barcode( $body );
            case 'confirm_pack':
                return self::confirm_pack( $body );
            case 'save_tracking':
                return self::save_tracking( $body );
            default:
                return new WP_Error( 'invalid_action', 'Invalid action.', [ 'status' => 400 ] );
        }
    }

    private static function get_order_items( array $body ) {
        $order_id = intval( $body['order_id'] ?? 0 );
        if ( ! $order_id ) {
            return new WP_Error( 'missing_order_id', 'order_id is required.', [ 'status' => 400 ] );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'order_not_found', 'Order not found.', [ 'status' => 404 ] );
        }

        // one row per product: the page counts scans by product, and a merged order can hold the same product on several lines
        $items = [];
        $pack  = Bill2_API::to_pack( $order );   // not the held and refunded pieces of a pre-order
        $rest  = Extra_Bill_API::all( $order ) || $order->get_status() === 'paid-2';   // the first parcel may be gone, or a part is packed already (a refund was undone): only what is left
        if ( $rest ) {
            foreach ( Extra_Bill_API::packed( $order ) as $item_id => $n ) $pack[ $item_id ] = max( 0, $pack[ $item_id ] - $n );
        }
        foreach ( $order->get_items() as $item_id => $item ) {
            /** @var WC_Order_Item_Product $item */
            if ( ! $pack[ $item_id ] ) continue;
            $product_id = $item->get_variation_id() ?: $item->get_product_id();
            $items[ $product_id ] ??= [
                'product_id'    => $product_id,
                'order_item_id' => $item_id,
                'name'          => $item->get_name(),
                'qty'           => 0,
            ];
            $items[ $product_id ]['qty'] += $pack[ $item_id ];
        }
        // held pieces of an earlier order go in this parcel; the order's own items do not have their SKU and picture
        $packed = $rest ? Bill2_Carry::packed( $order ) : [];
        foreach ( Bill2_Carry::to_pack( $order ) as $item_id => $line ) {
            $n = $line['ship'] - count( $packed[ $item_id ] ?? [] );
            if ( $n <= 0 ) continue;
            $product_id = $line['variation'] ?: $line['product'];
            $product    = wc_get_product( $product_id );
            $items[ $product_id ] ??= [
                'product_id'    => $product_id,
                'order_item_id' => $item_id,
                'name'          => $line['name'],
                'qty'           => 0,
                'sku'           => $product ? (string) $product->get_sku() : '',
                'image'         => $product ? ( wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) ?: null ) : null,
            ];
            $items[ $product_id ]['qty'] += $n;
            $items[ $product_id ]['held'] = ( $items[ $product_id ]['held'] ?? 0 ) + $n;   // so many of qty were ordered in an earlier round
        }

        // gifts have no barcode: the packer ticks them, see confirm_pack
        return new WP_REST_Response( [ 'items' => array_values( $items ), 'gifts' => Bill2_Gifts::to_pack( $order ) ], 200 );
    }

    private static function validate_barcode( array $body ) {
        $barcode = sanitize_text_field( $body['barcode'] ?? '' );
        if ( $barcode === '' ) {
            return new WP_Error( 'missing_barcode', 'barcode is required.', [ 'status' => 400 ] );
        }

        if ( ! class_exists( 'Barcode_Pack_DB' ) ) {
            return new WP_Error( 'plugin_missing', 'Barcode Pack plugin is not active.', [ 'status' => 503 ] );
        }

        $row = Barcode_Pack_DB::get_available( $barcode );
        if ( ! $row ) {
            return new WP_Error( 'barcode_not_found', 'Barcode not found or already packed.', [ 'status' => 404 ] );
        }

        $product = wc_get_product( $row->product_id );

        return new WP_REST_Response( [
            'product_id'   => (int) $row->product_id,
            'product_name' => $product ? $product->get_name() : '(Unknown product)',
        ], 200 );
    }

    private static function confirm_pack( array $body ) {
        $order_id = intval( $body['order_id'] ?? 0 );
        $lot_id   = intval( $body['lot_id'] ?? 0 );
        $scanned  = $body['scanned'] ?? [];
        $ticked   = $body['gifts'] ?? [];   // keys of the gifts the packer put in

        if ( ! $order_id || ! is_array( $scanned ) || ! is_array( $ticked ) ) {
            return new WP_Error( 'missing_params', 'order_id and scanned are required.', [ 'status' => 400 ] );
        }

        if ( ! class_exists( 'Barcode_Pack_DB' ) ) {
            return new WP_Error( 'plugin_missing', 'Barcode Pack plugin is not active.', [ 'status' => 503 ] );
        }

        // One confirm per order at a time: two parallel requests (double click, two tablets) would both pass the
        // quantity check below and both pack, and the later one would overwrite _packed_barcodes.
        // GET_LOCK returns '0' on timeout and NULL when the function is unavailable — in that case carry on unlocked
        // rather than block packing entirely.
        global $wpdb;
        $lock = 'jn_pack_' . $order_id;
        $got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
        if ( $got === '0' ) {
            return new WP_Error( 'pack_busy', 'Another pack request for this order is still running. Try again.', [ 'status' => 503 ] );
        }

        try {
            return self::confirm_pack_locked( $order_id, $lot_id, $scanned, $ticked );
        } finally {
            if ( $got !== null ) {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            }
        }
    }

    private static function confirm_pack_locked( int $order_id, int $lot_id, array $scanned, array $ticked ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'order_not_found', 'Order not found.', [ 'status' => 404 ] );
        }

        // Same orders the bigboss pack queue offers (BarcodePack.tsx isQueueable): paid-1 only counts for RTS orders.
        $status   = $order->get_status();
        $packable = in_array( $status, [ 'paid-2', 'packed', 'wait-tracking' ], true )
            || ( $status === 'paid-1' && $order->get_meta( '_is_rts_order', true ) === '1' )
            || Extra_Bill_API::pack_state( $order ) === 'pack';   // held pieces of an earlier round, paid later: the order keeps its status
        if ( ! $packable ) {
            return new WP_Error( 'order_not_packable', sprintf( 'Order #%d is "%s" and cannot be packed.', $order_id, $status ), [ 'status' => 409 ] );
        }

        $carry = Bill2_Carry::to_pack( $order );   // held pieces of an earlier order: its item ids, but their barcodes are kept on this order
        $boxed = Bill2_Carry::packed( $order );
        $pack  = Bill2_API::to_pack( $order ) + array_map( static fn( $l ) => $l['ship'], $carry );
        if ( ! array_sum( $pack ) ) {
            return new WP_Error( 'nothing_to_pack', sprintf( 'Order #%d has no piece to ship.', $order_id ), [ 'status' => 409 ] );
        }

        // product_id → its order lines — variation_id ?: parent_id, same as get_order_items
        $product_lines = [];
        foreach ( $order->get_items() as $item_id => $item ) {
            /** @var WC_Order_Item_Product $item */
            $product_lines[ $item->get_variation_id() ?: $item->get_product_id() ][ $item_id ] = $item;
        }
        foreach ( $carry as $item_id => $line ) $product_lines[ $line['variation'] ?: $line['product'] ][ $item_id ] = null;   // after the order's own: those are filled first

        $user_id = get_current_user_id();

        // Phase 1 — validate everything, write nothing: a refused request must not consume a single barcode.
        $plan = [];
        foreach ( $scanned as $product_id => $barcodes ) {
            $product_id = (int) $product_id;
            $lines      = $product_lines[ $product_id ] ?? [];
            if ( ! $lines ) {
                continue;
            }

            $on_line = [];
            foreach ( $lines as $id => $item ) $on_line[ $id ] = array_values( $item ? (array) ( $item->get_meta( '_packed_barcodes' ) ?: [] ) : $boxed[ $id ] ?? [] );
            $packed  = array_merge( ...array_values( $on_line ) );
            $ordered = array_sum( array_intersect_key( $pack, $lines ) );
            $fresh   = [];

            foreach ( (array) $barcodes as $barcode ) {
                $barcode = sanitize_text_field( $barcode );
                // empty, already packed on this order (a retry), or repeated in this request
                if ( $barcode === '' || in_array( $barcode, $packed, true ) || in_array( $barcode, $fresh, true ) ) continue;

                $row = Barcode_Pack_DB::get_available( $barcode );
                if ( ! $row ) {
                    return new WP_Error( 'barcode_not_found', sprintf( 'Barcode %s not found or already packed.', $barcode ), [ 'status' => 404 ] );
                }
                // pack() only checks status='available' — a barcode of another product would otherwise count for this line
                if ( (int) $row->product_id !== $product_id ) {
                    return new WP_Error( 'barcode_wrong_product', sprintf( 'Barcode %s belongs to another product.', $barcode ), [ 'status' => 422 ] );
                }
                $fresh[] = $barcode;
            }

            if ( count( $packed ) + count( $fresh ) > $ordered ) {
                return new WP_Error(
                    'pack_over_quantity',
                    sprintf( '%s: %d already packed + %d new exceeds the quantity to ship %d.', reset( $lines )?->get_name() ?? $carry[ key( $lines ) ]['name'], count( $packed ), count( $fresh ), $ordered ),
                    [ 'status' => 409 ]
                );
            }

            foreach ( $lines as $order_item_id => $item ) {   // fill the lines one after another
                $room = max( 0, $pack[ $order_item_id ] - count( $on_line[ $order_item_id ] ) );
                $plan[ $order_item_id ] = [ $item, $on_line[ $order_item_id ], array_splice( $fresh, 0, $room ) ];
            }
        }

        // the box is not closed without its gifts; a page from before them does not send any
        $gifts   = Bill2_Gifts::to_pack( $order );
        $in      = array_column( array_filter( $gifts, static fn( $g ) => $g['packed'] || in_array( $g['key'], $ticked, true ) ), 'key' );
        $missing = array_filter( $pack, static fn( $n, $id ) => $n > ( isset( $plan[ $id ] ) ? count( $plan[ $id ][1] ) + count( $plan[ $id ][2] ) : count( (array) ( isset( $carry[ $id ] ) ? $boxed[ $id ] ?? [] : ( $order->get_item( $id )->get_meta( '_packed_barcodes' ) ?: [] ) ) ) ), ARRAY_FILTER_USE_BOTH );
        if ( ! $missing && count( $in ) < count( $gifts ) ) {
            return new WP_Error( 'gifts_not_packed', 'ออเดอร์นี้มีของรางวัลที่ยังไม่ได้ติ๊กว่าใส่แล้ว กรุณาใส่ของรางวัลและติ๊กให้ครบก่อนปิดกล่อง (ถ้าไม่เห็นของรางวัล ให้รีเฟรชหน้านี้)', [ 'status' => 409 ] );
        }

        // Phase 2 — commit
        foreach ( $plan as $order_item_id => [ $item, $packed, $fresh ] ) {
            foreach ( $fresh as $barcode ) {
                if ( Barcode_Pack_DB::pack( $barcode, $order_id, $order_item_id, $user_id ) ) {
                    $packed[] = $barcode;
                }
            }

            if ( ! $item ) {
                $boxed[ $order_item_id ] = $packed;
                continue;
            }
            $item->update_meta_data( '_packed_barcodes', $packed );
            $item->save();
        }
        if ( array_diff_key( $plan, $order->get_items() ) ) {
            $order->update_meta_data( Bill2_Carry::PACKED, $boxed );
            $order->save();
        }
        if ( $in ) {   // added to the keys of a parcel that has left
            $order->update_meta_data( Bill2_Gifts::PACKED, array_values( array_unique( [ ...Bill2_Gifts::packed( $order ), ...$in ] ) ) );
            $order->save();
        }

        // Check if all items are fully packed — only advance status from packable states
        $order      = wc_get_order( $order_id );
        $all_packed = self::all_packed( $order );

        // Set lot_id before any save so both changes land in one write
        if ( $lot_id ) {
            $order->update_meta_data( '_lot_id', $lot_id );
        }

        $packable_statuses = [ 'paid-1', 'paid-2', 'packed' ];
        if ( $all_packed && in_array( $order->get_status(), $packable_statuses, true ) ) {
            $order->update_status( 'wait-tracking', 'All items packed via Barcode Pack.' );
        } elseif ( $lot_id ) {
            $order->save();
        }

        return new WP_REST_Response( [ 'success' => true ], 200 );
    }

    /** Everything that goes in the parcel is in it, the gifts too. An order with nothing to send is not packed. */
    public static function all_packed( WC_Order $order ): bool {
        $pack  = Bill2_API::to_pack( $order );
        $carry = Bill2_Carry::to_pack( $order );
        if ( ! array_sum( $pack ) && ! $carry ) return false;
        foreach ( Extra_Bill_API::packed( $order ) as $item_id => $n ) if ( $n < $pack[ $item_id ] ) return false;
        $boxed = Bill2_Carry::packed( $order );
        foreach ( $carry as $item_id => $line ) if ( count( $boxed[ $item_id ] ?? [] ) < $line['ship'] ) return false;
        foreach ( Bill2_Gifts::to_pack( $order ) as $gift ) if ( ! $gift['packed'] ) return false;
        return true;
    }

    private static function save_tracking( array $body ) {
        $order_id = intval( $body['order_id'] ?? 0 );
        $parcels  = $body['parcels'] ?? [];

        if ( ! $order_id || ! is_array( $parcels ) || empty( $parcels ) ) {
            return new WP_Error( 'missing_params', 'order_id and parcels required.', [ 'status' => 400 ] );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'order_not_found', 'Order not found.', [ 'status' => 404 ] );
        }

        $clean = [];
        foreach ( $parcels as $p ) {
            $carrier = sanitize_text_field( $p['carrier'] ?? '' );
            $number  = sanitize_text_field( $p['number']  ?? '' );
            if ( $carrier && $number ) {
                $clean[] = [ 'carrier' => $carrier, 'number' => $number ];
            }
        }

        if ( empty( $clean ) ) {
            return new WP_Error( 'no_valid_parcels', 'No valid parcels provided.', [ 'status' => 400 ] );
        }

        // one more parcel of an order that has left already: added to the numbers the customer has, and the status stays
        $extra = in_array( $order->get_status(), Extra_Bill_API::GONE, true ) ? Extra_Bill_API::pack_state( $order ) : null;
        if ( $extra === 'pack' ) {
            return new WP_Error( 'not_packed', 'ยังแพ็คของค้างไม่ครบ กรุณาสแกนให้ครบก่อน', [ 'status' => 409 ] );
        }
        if ( $extra === 'track' ) {
            $old = json_decode( (string) $order->get_meta( '_tracking_parcels', true ), true ) ?: [];
            $order->update_meta_data( '_tracking_parcels', wp_json_encode( array_values( array_unique( [ ...$old, ...$clean ], SORT_REGULAR ) ) ) );
            Extra_Bill_API::sent( $order );
            $order->add_order_note( 'เพิ่มเลขพัสดุของบิลไทยเพิ่มเติม' );
            return new WP_REST_Response( [ 'success' => true ], 200 );
        }

        $order->update_meta_data( '_tracking_parcels', wp_json_encode( $clean ) );
        $order->save();
        $order->update_status( 'tracked', 'Tracking added via Barcode Pack.' );

        return new WP_REST_Response( [ 'success' => true ], 200 );
    }
}

Barcode_Pack_API::init();
