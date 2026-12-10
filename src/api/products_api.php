<?php
/**
 * Product Management REST API, phase 1 = the list (Trello "Product Management (การจัดการสินค้า) ใหม่") — what the bigboss "การจัดการสินค้า" page talks to.
 * Spec: docs/vault/jaonaichan/Specs/2026-12-09-product-management.md
 *
 *   GET    /wp-json/jaonaichan/v1/products       → { success, data: Product[] }   every product that is not in the trash, newest first (search and filters run in the browser)
 *   DELETE /wp-json/jaonaichan/v1/products/:id   → { success }                     moves the product to the trash (wp-admin → Products → Trash brings it back); never erases for good
 *
 *   Product = { id, code (SKU), name, type 'preorder'|'ready', pet 'cat'|'dog'|'both', categories[], flavors[], sizes[], stock int|null,
 *               status 'published'|'draft', active bool, conflict null|'tag_only'|'category_only' }
 *
 * type: what the BILLS do. jn_product_is_rts() (tag rts* / ready_to_ship*) decides the order split, the shipping and whether bill 2 exists, so the
 *       list shows exactly that. Not the category.
 * conflict: the shop's tabs are category based, the bills are tag based. When they disagree the customer is billed one way and shown another:
 *       'tag_only'      = tagged rts but not (only) in the Ready to ship category · 'category_only' = in Ready to ship but no rts tag (billed as a pre-order)
 * stock: units in stock (variations that count their own stock are added up) · null = stock is not counted · 0 = out of stock.
 * status: 'published' = post_status publish; draft / pending / private all read as 'draft' (not on the shop for everyone).
 * active: catalog visibility is not "hidden" (the spec reuses WooCommerce's own switch instead of a new meta).
 */
defined( 'ABSPATH' ) || exit;

class Products_API {

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        register_rest_route( 'jaonaichan/v1', '/products', [
            'methods' => 'GET', 'callback' => [ self::class, 'get_products' ], 'permission_callback' => 'Auth_API::is_admin',
        ] );
        register_rest_route( 'jaonaichan/v1', '/products/(?P<id>\d+)', [
            'methods' => 'DELETE', 'callback' => [ self::class, 'trash_product' ], 'permission_callback' => 'Auth_API::is_admin',
        ] );
    }

    /** Values of the first attribute whose label matches $pattern (global attributes by term name, custom ones by their typed values). */
    private static function attribute_values( WC_Product $p, string $pattern ): array {
        foreach ( $p->get_attributes() as $a ) {
            if ( ! $a instanceof WC_Product_Attribute ) continue;
            $label = $a->is_taxonomy() ? wc_attribute_label( $a->get_name() ) : $a->get_name();
            if ( ! preg_match( $pattern, $label ) ) continue;
            $vals = $a->is_taxonomy() ? wc_get_product_terms( $p->get_id(), $a->get_name(), [ 'fields' => 'names' ] ) : $a->get_options();
            return array_values( array_map( 'strval', (array) $vals ) );
        }
        return [];
    }

    // ponytail: a variable product with some variations counting stock and some not shows only the counted ones — fine until someone mixes them
    private static function stock( WC_Product $p ): ?int {
        $n = null;
        if ( $p->is_type( 'variable' ) ) {
            foreach ( $p->get_children() as $vid ) {
                $v = wc_get_product( $vid );
                if ( $v && $v->get_manage_stock() === true ) $n = ( $n ?? 0 ) + max( 0, (int) $v->get_stock_quantity() );
            }
        }
        if ( $n === null && $p->get_manage_stock() === true ) $n = max( 0, (int) $p->get_stock_quantity() );
        if ( $n === null && $p->get_stock_status() === 'outofstock' ) $n = 0;
        return $n;
    }

    private static function row( WC_Product $p ): array {
        $id    = $p->get_id();
        $cats  = wp_get_post_terms( $id, 'product_cat' );
        $cats  = is_wp_error( $cats ) ? [] : $cats;
        $cat_ids = array_map( fn( $t ) => (int) $t->term_id, $cats );

        $is_rts   = jn_product_is_rts( $id );
        $in_ready = (bool) array_intersect( $cat_ids, jn_shop_group_term_ids( 'ready' ) );
        $in_pre   = (bool) array_intersect( $cat_ids, jn_shop_group_term_ids( 'preorder' ) );
        $conflict = $is_rts ? ( ! $in_ready || $in_pre ? 'tag_only' : null ) : ( $in_ready ? 'category_only' : null );

        return [
            'id'         => $id,
            'code'       => (string) $p->get_sku(),
            'name'       => wp_specialchars_decode( $p->get_name(), ENT_QUOTES ),
            'type'       => $is_rts ? 'ready' : 'preorder',
            'pet'        => jn_pet_type( $id ),
            'categories' => array_values( array_map( fn( $t ) => wp_specialchars_decode( $t->name, ENT_QUOTES ), $cats ) ),
            'flavors'    => self::attribute_values( $p, '/รสชาติ|flavou?r/iu' ),
            'sizes'      => self::attribute_values( $p, '/ขนาด|ปริมาณ|size/iu' ),
            'stock'      => self::stock( $p ),
            'status'     => $p->get_status() === 'publish' ? 'published' : 'draft',
            'active'     => $p->get_catalog_visibility() !== 'hidden',
            'conflict'   => $conflict,
        ];
    }

    // ponytail: every product in one response, filtered in the browser (like the mock) — add paging here when the shop passes a few hundred products
    public static function get_products(): array {
        $out = [];
        foreach ( wc_get_products( [ 'limit' => -1, 'orderby' => 'date', 'order' => 'DESC' ] ) as $p ) $out[] = self::row( $p );
        return [ 'success' => true, 'data' => $out ];
    }

    public static function trash_product( WP_REST_Request $request ): array|WP_Error {
        $id = (int) $request['id'];
        $p  = get_post_type( $id ) === 'product' ? wc_get_product( $id ) : null;
        if ( ! $p || $p->get_status() === 'trash' ) return new WP_Error( 'product_not_found', 'ไม่พบสินค้านี้', [ 'status' => 404 ] );
        $p->delete( false );   // false = the trash (wp_trash_post), not erased
        return [ 'success' => true ];
    }
}

Products_API::init();
