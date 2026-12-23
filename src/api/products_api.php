<?php
/**
 * Product Management REST API (Trello "Product Management (การจัดการสินค้า) ใหม่") — what the bigboss "การจัดการสินค้า" pages talk to.
 * Spec: docs/vault/jaonaichan/Specs/2026-12-09-product-management.md        Phase 1 = the list · phase 2 = the form for Simple products · phase 3 = Variable
 *   Variable: Product also has attributes [{name, values[]}], variations [{id|null, values[] (one per attribute), price, qty, enabled}], editable bool.
 *             A save never deletes a variation (orders and barcodes use its id): one left out or switched off becomes "private" = off sale.
 *
 *   GET    /wp-json/jaonaichan/v1/products                → { success, data: Row[] }    every product that is not in the trash, newest first (search and filters run in the browser)
 *   GET    /wp-json/jaonaichan/v1/products?status=trash   → { success, data: Row[] }    only the products in the trash (same Row); any other status value is ignored
 *   DELETE /wp-json/jaonaichan/v1/products/:id            → { success }                 moves the product to the trash; never erases for good
 *   POST   /wp-json/jaonaichan/v1/products/:id/restore    → { success }                 takes it out of the trash. It always comes back as a DRAFT (on purpose, even if it was published: the admin republishes); a variable product's
 *                                                           variations come back with it. 404 product_not_found (not a product) · 422 not_in_trash. There is no permanent delete.
 *   GET    /wp-json/jaonaichan/v1/products/options        → { success, data: { rounds [{id,name}] newest first, ready {id,name}|null, tags [name] recent free tags } }   what the form offers
 *   GET    /wp-json/jaonaichan/v1/products/:id            → { success, data: Product }  one product as the form holds it
 *   POST   /wp-json/jaonaichan/v1/products                → { success, data: Product }  create (JSON body = Product input)
 *   PUT    /wp-json/jaonaichan/v1/products/:id            → { success, data: Product }  update (same body); 422 not_simple for a product the form cannot edit; 404 product_not_found
 *   GET    /wp-json/jaonaichan/v1/products/sku-check?code=&exclude=   → { success, taken }   for the check while typing; the save checks again
 *   POST   /wp-json/jaonaichan/v1/products/upload         → { success, id, url }        multipart "file" (JPG / PNG / WebP, ≤ 2MB, the content is checked) into the media library
 *
 *   Row     = { id, code (SKU), name, type 'preorder'|'ready', pet 'cat'|'dog'|'both', categories[], flavors[], sizes[], stock int|null,
 *               status 'published'|'draft', active bool, conflict null|'tag_only'|'category_only' }
 *   Product = { id, type, round (category id)|null, pet, tags[] (free tags only), code, name, shop (text ≤ 255, "" = none; meta _jn_shop, nothing reads it yet), dataType 'simple'|'variable'|'other', regularPrice, salePrice,
 *               stockManaged, stockQty, stockStatus 'instock'|'outofstock'|'onbackorder', image {id,url}|null, gallery [{id,url}], description (html for the editor), status, active, conflict, editUrl (wp-admin) }
 *   Product input (POST / PUT) = the same keys, except image = attachment id, gallery = attachment ids; id / conflict / editUrl / dataType 'simple' are ignored.
 *   stockStatus (input, Simple only, optional): 'instock' | 'outofstock', anything else → 422 on that field. It is only applied when stock is NOT counted (stockManaged false): "sold out" for a
 *       product that takes orders without a count (a pre-order that closed). When stock is counted WooCommerce derives it from the quantity and the field is ignored. Missing = the old behaviour
 *       (untouched, except that a product which stops counting goes back to in stock). 'onbackorder' (only set in wp-admin) is never sent back by the form, so it stays until someone chooses.
 *       A Variable product ignores it (each variation has its own on / off switch).
 *   POST only: copyFrom = id of the product this new one is a copy of → short description, untouched description, extra categories,
 *   information-only attributes and variation pictures come from it. The source is only read.
 *   Errors: 422 invalid_product { fields: { name: "…", … } } — nothing was written · 422 not_simple · 404 product_not_found · 500 rts_mismatch / save_failed
 *
 * type: what the BILLS do. jn_product_is_rts() (tag rts* / ready_to_ship*) decides the order split, the shipping and whether bill 2 exists, so the
 *       list shows exactly that. Not the category.
 *       WRITING it (money): ready = category "Ready to ship" + a system tag (rts); preorder = the chosen round + NO system tag. Free tags typed in the form may never be a
 *       system tag; the save fixes the system tags by the type and checks jn_product_is_rts() afterwards. Only the categories of those two groups are replaced, others stay.
 * conflict: the shop's tabs are category based, the bills are tag based. When they disagree the customer is billed one way and shown another:
 *       'tag_only'      = tagged rts but not (only) in the Ready to ship category · 'category_only' = in Ready to ship but no rts tag (billed as a pre-order)
 * stock: units in stock (variations that count their own stock are added up) · null = stock is not counted · 0 = out of stock.
 * status: 'published' = post_status publish; draft / pending / private all read as 'draft' (not on the shop for everyone).
 * active: catalog visibility is not "hidden" (the spec reuses WooCommerce's own switch instead of a new meta). The form's rules: a draft is always hidden · a first publish makes it
 *       visible · an update of a published product keeps what it was (the old "catalog" / "search" values count as active and stay) · back to draft hides it.
 */
defined( 'ABSPATH' ) || exit;

class Products_API {

    const NAME_MAX    = 200;
    const SKU_MAX     = 100;
    const SHOP_MAX    = 255;
    const TAGS_MAX    = 30;
    const TAG_MAX     = 60;
    const GALLERY_MAX = 6;
    const MAX_BYTES   = 2 * 1024 * 1024;
    const ATTRS_MAX   = 5;
    const VARS_MAX    = 100;

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        $admin = 'Auth_API::is_admin';
        register_rest_route( 'jaonaichan/v1', '/products', [
            [ 'methods' => 'GET',  'callback' => [ self::class, 'get_products' ],   'permission_callback' => $admin ],
            [ 'methods' => 'POST', 'callback' => [ self::class, 'create_product' ], 'permission_callback' => $admin ],
        ] );
        register_rest_route( 'jaonaichan/v1', '/products/(?P<id>\d+)', [
            [ 'methods' => 'GET',    'callback' => [ self::class, 'get_product' ],    'permission_callback' => $admin ],
            [ 'methods' => 'PUT',    'callback' => [ self::class, 'update_product' ], 'permission_callback' => $admin ],
            [ 'methods' => 'DELETE', 'callback' => [ self::class, 'trash_product' ],  'permission_callback' => $admin ],
        ] );
        register_rest_route( 'jaonaichan/v1', '/products/(?P<id>\d+)/restore', [ 'methods' => 'POST', 'callback' => [ self::class, 'restore_product' ], 'permission_callback' => $admin ] );
        register_rest_route( 'jaonaichan/v1', '/products/options',   [ 'methods' => 'GET',  'callback' => [ self::class, 'get_options' ],  'permission_callback' => $admin ] );
        register_rest_route( 'jaonaichan/v1', '/products/sku-check', [ 'methods' => 'GET',  'callback' => [ self::class, 'sku_check' ],    'permission_callback' => $admin ] );
        register_rest_route( 'jaonaichan/v1', '/products/upload',    [ 'methods' => 'POST', 'callback' => [ self::class, 'upload_image' ], 'permission_callback' => $admin ] );
    }

    // ---- phase 1: the list ---------------------------------------------------------------------------------------------------------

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
            'thumb'      => wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' ) ?: null,
            'status'     => $p->get_status() === 'publish' ? 'published' : 'draft',
            'active'     => $p->get_catalog_visibility() !== 'hidden',
            'conflict'   => $conflict,
        ];
    }

    // ponytail: every product in one response, filtered in the browser (like the mock) — add paging here when the shop passes a few hundred products
    public static function get_products( WP_REST_Request $request ): array {
        $args = [ 'limit' => -1, 'orderby' => 'date', 'order' => 'DESC' ];
        if ( $request->get_param( 'status' ) === 'trash' ) $args['status'] = 'trash';   // without it WooCommerce lists every status except the trash
        $out = [];
        foreach ( wc_get_products( $args ) as $p ) $out[] = self::row( $p );
        return [ 'success' => true, 'data' => $out ];
    }

    /** A product that exists and is not in the trash (a page, a variation or a missing id is null). */
    private static function load( int $id ): ?WC_Product {
        $p = get_post_type( $id ) === 'product' ? wc_get_product( $id ) : null;
        return $p && $p->get_status() !== 'trash' ? $p : null;
    }

    private static function fail( string $code, string $message, array $fields = [], int $status = 422 ): WP_Error {
        return new WP_Error( $code, $message, [ 'status' => $status ] + ( $fields ? [ 'fields' => $fields ] : [] ) );
    }

    public static function trash_product( WP_REST_Request $request ): array|WP_Error {
        $p = self::load( (int) $request['id'] );
        if ( ! $p ) return self::fail( 'product_not_found', 'ไม่พบสินค้านี้', [], 404 );
        $p->delete( false );   // false = the trash (wp_trash_post), not erased
        return [ 'success' => true ];
    }

    public static function restore_product( WP_REST_Request $request ): array|WP_Error {
        $id = (int) $request['id'];
        $p  = get_post_type( $id ) === 'product' ? wc_get_product( $id ) : null;
        if ( ! $p ) return self::fail( 'product_not_found', 'ไม่พบสินค้านี้', [], 404 );
        if ( $p->get_status() !== 'trash' ) return self::fail( 'not_in_trash', 'สินค้านี้ไม่ได้อยู่ในถังขยะ' );
        // WordPress ≥ 5.6 restores as a draft, but WooCommerce overrides that (priority 10) to "the status it had": a published product would go straight back on sale. Ours wins (20); its variations keep their own.
        $draft = fn( $status, $post_id ) => (int) $post_id === $id ? 'draft' : $status;
        add_filter( 'wp_untrash_post_status', $draft, 20, 2 );
        $ok = wp_untrash_post( $id );
        remove_filter( 'wp_untrash_post_status', $draft, 20 );
        if ( ! $ok ) return self::fail( 'restore_failed', 'กู้คืนไม่สำเร็จ กรุณาลองใหม่', [], 500 );
        if ( wc_get_product( $id )->is_type( 'variable' ) ) WC_Product_Variable::sync( $id );   // the price range and in / out of stock follow the variations that came back, as after a save
        wc_delete_product_transients( $id );
        return [ 'success' => true ];
    }

    // ---- phase 2: what the form offers ---------------------------------------------------------------------------------------------

    private static function term_row( WP_Term $t ): array {
        return [ 'id' => (int) $t->term_id, 'name' => wp_specialchars_decode( $t->name, ENT_QUOTES ) ];
    }

    /** Pre-order rounds, newest first: the same categories the shop tab uses (name says พรีออเดอร์ / pre-order); the last number in the name is the round. */
    private static function rounds(): array {
        $out = [];
        foreach ( jn_shop_group_term_ids( 'preorder' ) as $tid ) {
            $t = get_term( $tid, 'product_cat' );
            if ( $t instanceof WP_Term ) $out[] = self::term_row( $t );
        }
        $n = function ( string $s ): int { preg_match_all( '/\d+/', $s, $m ); return $m[0] ? (int) end( $m[0] ) : 0; };
        usort( $out, fn( $a, $b ) => [ $n( $b['name'] ), $a['name'] ] <=> [ $n( $a['name'] ), $b['name'] ] );
        return $out;
    }

    private static function ready_category(): ?array {
        $best = null;
        foreach ( jn_shop_group_term_ids( 'ready' ) as $tid ) {
            $t = get_term( $tid, 'product_cat' );
            if ( $t instanceof WP_Term && ( $best === null || $t->slug === 'ready-to-ship' ) ) $best = $t;
        }
        return $best ? self::term_row( $best ) : null;
    }

    /** The slugs jn_product_is_rts() reads. Only the type switch may add or remove them, so no form field may carry one. */
    private static function is_system_slug( string $slug ): bool {
        return str_starts_with( $slug, 'rts' ) || str_starts_with( $slug, 'ready_to_ship' );
    }

    public static function get_options(): array {
        $terms = get_terms( [ 'taxonomy' => 'product_tag', 'hide_empty' => false, 'orderby' => 'term_id', 'order' => 'DESC', 'number' => 60 ] );
        $tags  = [];
        foreach ( is_wp_error( $terms ) ? [] : $terms as $t ) if ( ! self::is_system_slug( $t->slug ) ) $tags[] = wp_specialchars_decode( $t->name, ENT_QUOTES );
        return [ 'success' => true, 'data' => [ 'rounds' => self::rounds(), 'ready' => self::ready_category(), 'tags' => array_slice( $tags, 0, 20 ) ] ];
    }

    public static function sku_check( WP_REST_Request $request ): array {
        $sku = trim( sanitize_text_field( (string) $request->get_param( 'code' ) ) );
        return [ 'success' => true, 'taken' => $sku !== '' && ! wc_product_has_unique_sku( (int) $request->get_param( 'exclude' ), $sku ) ];
    }

    // ---- phase 2: one product for the form -----------------------------------------------------------------------------------------

    private static function is_image( int $id ): bool {
        return $id > 0 && get_post_type( $id ) === 'attachment' && wp_attachment_is_image( $id );
    }

    private static function image( int $id ): ?array {
        return self::is_image( $id ) ? [ 'id' => $id, 'url' => (string) wp_get_attachment_url( $id ) ] : null;
    }

    /**
     * The description is what the editor shows AND what a save writes, through one narrow allowlist (no script, no event handlers, no other styles than color / font-size;
     * `ul` / `li` stay because real descriptions use them). A save that sends back exactly what the editor was given does not rewrite the stored text (see save()).
     */
    private static function clean_html( string $html ): string {
        static $allowed = [
            'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 'p' => [], 'br' => [], 'ul' => [], 'ol' => [], 'li' => [],
            'span' => [ 'style' => true ], 'a' => [ 'href' => true, 'target' => true, 'rel' => true ],
        ];
        $only = fn() => [ 'color', 'font-size' ];
        add_filter( 'safe_style_css', $only, 99 );
        $out = wp_kses( $html, $allowed );
        remove_filter( 'safe_style_css', $only, 99 );
        return trim( $out );   // no rel="noopener" added: wp_targeted_link_rel() is deprecated since WP 6.7 and browsers treat target=_blank as noopener
    }

    /** Old descriptions break lines with plain newlines (no <p>), so they go through wpautop or every paragraph would merge into one block. */
    private static function editor_html( WC_Product $p ): string {
        return self::clean_html( wpautop( (string) $p->get_description( 'edit' ) ) );
    }

    // ---- phase 3: Variable products ------------------------------------------------------------------------------------------------
    // Orders, barcodes and import counts hang on the VARIATION ID: a save never deletes a variation and never makes a new one where one already fits.

    /** The attributes that make the variations (attributes that are only information are never touched). */
    private static function variation_attributes( WC_Product $p ): array {
        return array_values( array_filter( $p->get_attributes(), fn( $a ) => $a instanceof WC_Product_Attribute && $a->get_variation() ) );
    }

    /**
     * The values stored on the variation itself [attribute slug => value]. Not get_attributes(): that hides the ones the product no longer has,
     * so after an attribute is taken out "ทูน่า + เล็ก" would pass for "ทูน่า" and be written over.
     */
    private static function stored_values( int $variation_id ): array {
        $out = [];
        foreach ( (array) get_post_meta( $variation_id ) as $key => $val ) if ( str_starts_with( $key, 'attribute_' ) ) $out[ substr( $key, 10 ) ] = (string) $val[0];
        return $out;
    }

    /** One variation's values in the order of the attributes, or null when it does not fit them (a value or a whole attribute that was taken out, or "Any …"). */
    private static function combo_of( WC_Product $v, array $attrs ): ?array {
        $have = self::stored_values( $v->get_id() );
        if ( count( $have ) !== count( $attrs ) ) return null;
        $out  = [];
        foreach ( $attrs as $a ) {
            $val = (string) ( $have[ sanitize_title( $a->get_name() ) ] ?? '' );
            if ( ! in_array( $val, array_map( 'strval', $a->get_options() ), true ) ) return null;
            $out[] = $val;
        }
        return $out;
    }

    /** Simple, or Variable with typed-in attributes and one exact combination per variation on sale. The rest (pa_* attributes, "Any …", doubles) stays in wp-admin. */
    private static function form_can_edit( WC_Product $p ): bool {
        if ( $p->is_type( 'simple' ) ) return true;
        if ( ! $p->is_type( 'variable' ) ) return false;
        $attrs = self::variation_attributes( $p );
        foreach ( $attrs as $a ) if ( $a->is_taxonomy() ) return false;
        $seen = [];
        foreach ( $p->get_children() as $vid ) {
            $v = wc_get_product( $vid );
            if ( ! $v || $v->get_status() !== 'publish' ) continue;
            $combo = self::combo_of( $v, $attrs );
            if ( $combo === null || isset( $seen[ implode( "\n", $combo ) ] ) ) return false;
            $seen[ implode( "\n", $combo ) ] = true;
        }
        return true;
    }

    /** The rows of the form: every variation that fits the attributes, switched-off ones too. */
    private static function variation_rows( WC_Product $p ): array {
        $attrs = self::variation_attributes( $p );
        $rows  = [];
        foreach ( $p->get_children() as $vid ) {
            $v     = wc_get_product( $vid );
            $combo = $v ? self::combo_of( $v, $attrs ) : null;
            if ( $combo === null ) continue;
            $key = implode( "\n", $combo );
            if ( isset( $rows[ $key ] ) && $v->get_status() !== 'publish' ) continue;   // a switched-off twin never hides the one on sale
            $managed      = $v->get_manage_stock() === true;
            $rows[ $key ] = [
                'id'      => $v->get_id(),
                'values'  => $combo,
                'price'   => (string) $v->get_regular_price( 'edit' ),
                'qty'     => $managed && $v->get_stock_quantity( 'edit' ) !== null ? (string) (int) $v->get_stock_quantity( 'edit' ) : '',
                'enabled' => $v->get_status() === 'publish',
            ];
        }
        return array_values( $rows );
    }

    private static function counts_stock( WC_Product $p ): bool {
        if ( ! $p->is_type( 'variable' ) ) return $p->get_manage_stock() === true;
        foreach ( $p->get_children() as $vid ) {
            $v = wc_get_product( $vid );
            if ( $v && $v->get_manage_stock() === true ) return true;
        }
        return false;
    }

    /** attributes [{name, values[]}] + variations [{id|null, values[], price, qty, enabled}] → [ attributes, rows, field => message ]. */
    private static function read_variations( array $b, ?WC_Product $existing ): array {
        $text  = fn( $x ): string => trim( sanitize_text_field( is_scalar( $x ) ? (string) $x : '' ) );
        $e     = [];
        $attrs = [];
        $names = [];
        $raw   = is_array( $b['attributes'] ?? null ) ? array_values( $b['attributes'] ) : [];
        foreach ( $raw as $a ) {
            $a      = is_array( $a ) ? $a : [];
            $name   = $text( $a['name'] ?? '' );
            $values = array_values( array_unique( array_filter( array_map( $text, is_array( $a['values'] ?? null ) ? $a['values'] : [] ), 'strlen' ) ) );
            if ( $name === '' && ! $values ) continue;   // an empty card the user added and left
            $key = sanitize_title( $name );
            if ( $key === '' || ! $values ) $e['attributes'] = 'Attribute ต้องมีชื่อ และมีค่าอย่างน้อย 1 ค่า';
            elseif ( isset( $names[ $key ] ) ) $e['attributes'] = 'ชื่อ Attribute ซ้ำกัน';
            // WooCommerce splits typed values on | and decodes entities when it reads them back, so a value with either would no longer match its variation
            elseif ( preg_match( '/[|<>]|&#?\w+;/', $name . "\n" . implode( "\n", $values ) ) ) $e['attributes'] = 'ห้ามใช้เครื่องหมาย | < > ในชื่อหรือค่า';
            elseif ( mb_strlen( $name ) > self::TAG_MAX || array_filter( $values, fn( $v ) => mb_strlen( $v ) > self::TAG_MAX ) ) $e['attributes'] = 'ชื่อหรือค่ายาวเกิน ' . self::TAG_MAX . ' ตัวอักษร';
            $names[ $key ] = true;
            $attrs[]       = [ 'name' => $name, 'values' => $values ];
        }
        if ( count( $attrs ) > self::ATTRS_MAX ) $e['attributes'] = 'มี Attribute ได้สูงสุด ' . self::ATTRS_MAX . ' รายการ';

        $rows = $combos = $ids = [];
        $mine = $existing ? array_map( 'intval', $existing->get_children() ) : [];
        $raw  = is_array( $b['variations'] ?? null ) ? array_values( $b['variations'] ) : [];
        if ( count( $raw ) > self::VARS_MAX ) { $e['variations'] = 'มีตัวเลือกได้สูงสุด ' . self::VARS_MAX . ' รายการ'; $raw = []; }
        foreach ( $raw as $r ) {
            $r      = is_array( $r ) ? $r : [];
            $id     = (int) ( $r['id'] ?? 0 );
            $values = array_map( $text, is_array( $r['values'] ?? null ) ? array_values( $r['values'] ) : [] );
            $price  = $text( $r['price'] ?? '' );
            $qty    = $text( $r['qty'] ?? '' );
            $fits   = count( $values ) === count( $attrs ) && $attrs;
            foreach ( $attrs as $i => $a ) $fits = $fits && in_array( $values[ $i ] ?? '', $a['values'], true );
            $key = implode( "\n", $values );
            if ( ! $fits ) $e['variations'] = 'มีตัวเลือกที่ไม่ตรงกับ Attribute กด Generate ใหม่';
            elseif ( isset( $combos[ $key ] ) ) $e['variations'] = 'มีตัวเลือกซ้ำกัน: ' . implode( ' · ', $values );
            elseif ( $id && ( ! in_array( $id, $mine, true ) || isset( $ids[ $id ] ) ) ) $e['variations'] = 'ตัวเลือกบางรายการไม่ใช่ของสินค้านี้ โหลดหน้าใหม่แล้วลองอีกครั้ง';
            elseif ( $price !== '' && ! preg_match( '/^\d{1,8}(\.\d{1,4})?$/', $price ) ) $e['variations'] = 'ราคาต้องเป็นตัวเลข ไม่ติดลบ (ไม่ใส่คอมมา)';
            elseif ( $qty !== '' && ! preg_match( '/^\d{1,9}$/', $qty ) ) $e['variations'] = 'จำนวนสต๊อกต้องเป็นเลขจำนวนเต็ม ไม่ติดลบ';
            $combos[ $key ] = true;
            if ( $id ) $ids[ $id ] = true;
            $rows[] = [ 'id' => $id, 'values' => $values, 'price' => $price, 'qty' => $qty, 'enabled' => rest_sanitize_boolean( $r['enabled'] ?? true ) ];
        }
        return [ $attrs, $rows, $e ];
    }

    /** The parent's attribute objects from the form, plus whatever information-only attributes it had. */
    private static function set_attributes( WC_Product $p, array $attrs ): void {
        $old = [];
        $keep = [];
        foreach ( $p->get_attributes() as $a ) {
            if ( ! $a instanceof WC_Product_Attribute ) continue;
            if ( $a->get_variation() ) $old[ sanitize_title( $a->get_name() ) ] = $a;
            else $keep[] = $a;
        }
        $new = [];
        $allowed = [];
        foreach ( $attrs as $i => $a ) {
            $key  = sanitize_title( $a['name'] );
            $attr = new WC_Product_Attribute();
            $attr->set_name( $a['name'] );
            $attr->set_options( $a['values'] );
            $attr->set_position( $i );
            $attr->set_visible( isset( $old[ $key ] ) ? $old[ $key ]->get_visible() : true );
            $attr->set_variation( true );
            $new[]            = $attr;
            $allowed[ $key ] = $a['values'];
        }
        $keep = array_filter( $keep, fn( $a ) => ! isset( $allowed[ sanitize_title( $a->get_name() ) ] ) );   // same name typed as a variation attribute: the typed one wins
        $p->set_attributes( array_merge( $new, $keep ) );
        $p->set_default_attributes( array_filter( $p->get_default_attributes(), fn( $v, $k ) => in_array( $v, $allowed[ $k ] ?? [], true ), ARRAY_FILTER_USE_BOTH ) );
    }

    /** Price, count and on / off per row. SKU, sale price, picture and text of a variation are not in the form and stay as they are. */
    private static function write_variations( int $parent_id, array $attrs, array $rows, bool $managed, bool $ready ): void {
        $children = array_map( 'intval', wc_get_product( $parent_id )->get_children() );
        $claimed  = array_filter( array_column( $rows, 'id' ) );
        $pool     = [];   // variations no row names by id
        foreach ( array_diff( $children, $claimed ) as $vid ) $pool[ $vid ] = self::stored_values( $vid );
        $keys = array_map( fn( $a ) => sanitize_title( $a['name'] ), $attrs );
        $kept = [];
        foreach ( $rows as $i => $row ) {
            $combo = array_combine( $keys, $row['values'] );
            $vid   = $row['id'];
            if ( ! $vid ) {   // a value that was taken out and put back gets its old variation again
                foreach ( $pool as $candidate => $have ) {
                    if ( count( $have ) === count( $combo ) && ! array_diff_assoc( $combo, $have ) ) { $vid = $candidate; unset( $pool[ $candidate ] ); break; }   // not ==: "1" and "1.0" are different sizes
                }
            }
            $v = $vid ? wc_get_product( $vid ) : new WC_Product_Variation();
            $v->set_parent_id( $parent_id );
            $v->set_attributes( $combo );
            $v->set_menu_order( $i );
            $v->set_status( $row['enabled'] ? 'publish' : 'private' );
            $v->set_regular_price( $row['price'] );
            if ( $managed && ( $row['qty'] !== '' || $ready ) ) {   // a pre-order row with no count is not counted
                $v->set_manage_stock( true );
                $v->set_stock_quantity( $row['qty'] === '' ? '' : (int) $row['qty'] );
            } elseif ( $v->get_manage_stock() === true ) {
                $v->set_manage_stock( false );
                $v->set_stock_status( 'instock' );
            }
            $kept[] = $v->save();
        }
        foreach ( array_diff( $children, $kept ) as $vid ) {   // taken out of the form = off sale, never deleted
            $v = wc_get_product( $vid );
            if ( $v && $v->get_status() === 'publish' ) { $v->set_status( 'private' ); $v->save(); }
        }
        WC_Product_Variable::sync( $parent_id );   // the parent's price range and in / out of stock
        wc_delete_product_transients( $parent_id );
    }

    /** The form does not show a variation's picture: a copy takes it from the source's variation with the same values. */
    private static function copy_variation_images( WC_Product $source, int $copy_id ): void {
        $key = function ( int $vid ): string { $v = self::stored_values( $vid ); ksort( $v ); return (string) wp_json_encode( $v ); };
        $pictures = [];
        foreach ( $source->get_children() as $vid ) {
            $v     = wc_get_product( $vid );
            $image = $v ? (int) $v->get_image_id( 'edit' ) : 0;
            if ( $image && ( $v->get_status() === 'publish' || ! isset( $pictures[ $key( $vid ) ] ) ) ) $pictures[ $key( $vid ) ] = $image;
        }
        if ( ! $pictures ) return;
        foreach ( wc_get_product( $copy_id )->get_children() as $vid ) {
            $image = $pictures[ $key( $vid ) ] ?? 0;
            $v     = $image ? wc_get_product( $vid ) : null;
            if ( $v ) { $v->set_image_id( $image ); $v->save(); }
        }
    }

    private static function detail( WC_Product $p ): array {
        $id    = $p->get_id();
        $row   = self::row( $p );
        $variable = $p->is_type( 'variable' );
        $cats  = $p->get_category_ids();
        $round = 0;
        foreach ( self::rounds() as $r ) if ( in_array( $r['id'], $cats, true ) ) { $round = $r['id']; break; }   // newest first
        $tags = [];
        foreach ( wp_get_post_terms( $id, 'product_tag' ) as $t ) if ( ! self::is_system_slug( $t->slug ) ) $tags[] = wp_specialchars_decode( $t->name, ENT_QUOTES );
        $managed = self::counts_stock( $p );
        return [
            'id'           => $id,
            'type'         => $row['type'],
            'round'        => $round ?: null,
            'pet'          => $row['pet'],
            'tags'         => $tags,
            'code'         => $row['code'],
            'name'         => $row['name'],
            'shop'         => (string) $p->get_meta( '_jn_shop', true, 'edit' ),
            'dataType'     => $p->is_type( 'simple' ) ? 'simple' : ( $p->is_type( 'variable' ) ? 'variable' : 'other' ),
            'regularPrice' => (string) $p->get_regular_price( 'edit' ),
            'salePrice'    => (string) $p->get_sale_price( 'edit' ),
            'stockManaged' => $managed,
            'stockQty'     => ! $variable && $managed && $p->get_stock_quantity( 'edit' ) !== null ? (string) (int) $p->get_stock_quantity( 'edit' ) : '',
            'stockStatus'  => $p->get_stock_status( 'edit' ),
            'editable'     => self::form_can_edit( $p ),
            'attributes'   => $variable ? array_map( fn( $a ) => [ 'name' => $a->get_name(), 'values' => array_values( array_map( 'strval', $a->get_options() ) ) ], self::variation_attributes( $p ) ) : [],
            'variations'   => $variable ? self::variation_rows( $p ) : [],
            'image'        => self::image( (int) $p->get_image_id( 'edit' ) ),
            'gallery'      => array_values( array_filter( array_map( fn( $i ) => self::image( (int) $i ), $p->get_gallery_image_ids( 'edit' ) ) ) ),
            'description'  => self::editor_html( $p ),
            'status'       => $row['status'],
            'active'       => $row['active'],
            'conflict'     => $row['conflict'],
            'editUrl'      => (string) get_edit_post_link( $id, 'raw' ),
        ];
    }

    public static function get_product( WP_REST_Request $request ): array|WP_Error {
        $p = self::load( (int) $request['id'] );
        return $p ? [ 'success' => true, 'data' => self::detail( $p ) ] : self::fail( 'product_not_found', 'ไม่พบสินค้านี้', [], 404 );
    }

    // ---- phase 2 + 3: save (create / update) ---------------------------------------------------------------------------------------

    /** The tag WordPress would pick for this name (slug first, then name — the same lookup wp_set_object_terms makes), or null. */
    private static function find_tag( string $name ): ?WP_Term {
        $hit = term_exists( $name, 'product_tag' );
        $t   = $hit ? get_term( (int) ( is_array( $hit ) ? $hit['term_id'] : $hit ), 'product_tag' ) : null;
        return $t instanceof WP_Term ? $t : null;
    }

    private static function tag_id( string $name ): int {
        $t = self::find_tag( $name );
        if ( $t ) return (int) $t->term_id;
        $n = wp_insert_term( $name, 'product_tag' );
        if ( is_wp_error( $n ) ) throw new RuntimeException( $n->get_error_message() );
        return (int) $n['term_id'];
    }

    /** Checks the whole body first; returns [ clean values, field => message ]. Nothing is written until the second is empty. */
    private static function read_input( array $b, ?WC_Product $existing, bool $variable ): array {
        $e = []; $c = [];
        $str  = fn( string $k ): string => trim( sanitize_text_field( is_scalar( $b[ $k ] ?? null ) ? (string) $b[ $k ] : '' ) );
        $bool = fn( string $k ): bool => rest_sanitize_boolean( $b[ $k ] ?? false );

        $c['name'] = $str( 'name' );
        if ( $c['name'] === '' ) $e['name'] = 'กรอกชื่อสินค้า';
        elseif ( mb_strlen( $c['name'] ) > self::NAME_MAX ) $e['name'] = 'ชื่อสินค้ายาวเกิน ' . self::NAME_MAX . ' ตัวอักษร';

        // the shop (supplier) name or link as typed: only the ends are trimmed (sanitize_text_field would eat %20 in a link); a later purchase order matches it by exact name
        $c['shop'] = array_key_exists( 'shop', $b ) ? trim( is_string( $b['shop'] ) ? $b['shop'] : '' ) : null;   // null = not sent (an older client): the stored value stays
        if ( $c['shop'] !== null && mb_strlen( $c['shop'] ) > self::SHOP_MAX ) $e['shop'] = 'ร้านค้ายาวเกิน ' . self::SHOP_MAX . ' ตัวอักษร';

        $c['code'] = $str( 'code' );
        if ( mb_strlen( $c['code'] ) > self::SKU_MAX ) $e['code'] = 'รหัสสินค้ายาวเกิน ' . self::SKU_MAX . ' ตัวอักษร';
        elseif ( $c['code'] !== '' && ! wc_product_has_unique_sku( $existing ? $existing->get_id() : 0, $c['code'] ) ) $e['code'] = 'รหัสสินค้านี้มีอยู่แล้ว';

        $c['type']  = $str( 'type' );
        $c['round'] = (int) ( $b['round'] ?? 0 );
        if ( $c['type'] === 'ready' ) {
            if ( ! self::ready_category() ) $e['type'] = 'ยังไม่มีหมวด Ready to ship ใน WooCommerce (สร้างใน wp-admin ก่อน)';
        } elseif ( $c['type'] === 'preorder' ) {
            if ( ! in_array( $c['round'], array_column( self::rounds(), 'id' ), true ) ) $e['round'] = 'เลือกรอบพรีออเดอร์';   // WooCommerce would otherwise drop it into its default category
        } else {
            $e['type'] = 'เลือกประเภทสินค้า';
        }

        $c['pet'] = $str( 'pet' );
        if ( ! isset( JN_PET_TYPES[ $c['pet'] ] ) ) $e['pet'] = 'เลือกสัตว์เลี้ยง';

        $c['tags'] = [];
        $raw = $b['tags'] ?? [];
        if ( ! is_array( $raw ) || count( $raw ) > self::TAGS_MAX ) {
            $e['tags'] = 'แท็กไม่ถูกต้อง (สูงสุด ' . self::TAGS_MAX . ' แท็ก)';
        } else {
            foreach ( $raw as $t ) {
                $name = trim( sanitize_text_field( is_scalar( $t ) ? (string) $t : '' ) );
                if ( $name === '' ) continue;
                if ( mb_strlen( $name ) > self::TAG_MAX ) { $e['tags'] = 'ชื่อแท็กยาวเกิน ' . self::TAG_MAX . ' ตัวอักษร'; break; }
                $found = self::find_tag( $name );   // the tag that name would attach (an existing tag can have a different slug than its name suggests)
                if ( self::is_system_slug( $found ? $found->slug : sanitize_title( $name ) ) ) { $e['tags'] = 'แท็ก "' . $name . '" เป็นของระบบ (คุมการแยกบิล) ตั้งผ่านช่องประเภทสินค้าเท่านั้น'; break; }
                $c['tags'][ mb_strtolower( $name ) ] ??= $name;   // once per name, whatever the case: the first spelling wins
            }
        }
        $c['tags'] = array_values( $c['tags'] );

        foreach ( [ 'regularPrice', 'salePrice' ] as $k ) {
            $c[ $k ] = $variable ? '' : $str( $k );   // a Variable product has its prices on the variations
            if ( $c[ $k ] !== '' && ! preg_match( '/^\d{1,8}(\.\d{1,4})?$/', $c[ $k ] ) ) $e[ $k ] = 'ราคาต้องเป็นตัวเลข ไม่ติดลบ (ไม่ใส่คอมมา)';
        }
        // WooCommerce quietly throws a sale price away when it is not lower than the regular price: say so instead
        if ( $c['salePrice'] !== '' && ! isset( $e['salePrice'] ) && ! isset( $e['regularPrice'] ) && (float) $c['salePrice'] >= (float) $c['regularPrice'] ) $e['salePrice'] = 'ราคาลดต้องน้อยกว่าราคาปกติ (กรอกราคาปกติก่อน)';

        $c['managed'] = $bool( 'stockManaged' );
        $c['qty']     = $variable ? '' : $str( 'stockQty' );
        if ( $c['managed'] && $c['qty'] !== '' && ! preg_match( '/^\d{1,9}$/', $c['qty'] ) ) $e['stockQty'] = 'จำนวนสต๊อกต้องเป็นเลขจำนวนเต็ม ไม่ติดลบ';
        $c['stockStatus'] = null;   // null = not sent: the old behaviour
        if ( ! $variable && isset( $b['stockStatus'] ) ) {
            if ( in_array( $b['stockStatus'], [ 'instock', 'outofstock' ], true ) ) $c['stockStatus'] = $b['stockStatus'];
            else $e['stockStatus'] = 'สถานะสต๊อกต้องเป็น มีสินค้า หรือ สินค้าหมด';
        }
        if ( $variable ) {
            [ $c['attributes'], $c['variations'], $more ] = self::read_variations( $b, $existing );
            $e += $more;
        }

        $c['image'] = (int) ( $b['image'] ?? 0 );
        if ( $c['image'] && ! self::is_image( $c['image'] ) ) $e['image'] = 'ไม่พบรูปสินค้าหลักนี้ในคลังสื่อ';
        $g = $b['gallery'] ?? [];
        $c['gallery'] = is_array( $g ) ? array_values( array_unique( array_map( 'intval', $g ) ) ) : [];
        if ( ! is_array( $g ) || count( $c['gallery'] ) > self::GALLERY_MAX ) $e['gallery'] = 'รูปเพิ่มเติมได้สูงสุด ' . self::GALLERY_MAX . ' รูป';
        elseif ( array_filter( $c['gallery'], fn( $i ) => ! self::is_image( $i ) ) ) $e['gallery'] = 'มีรูปเพิ่มเติมที่ไม่พบในคลังสื่อ';

        $c['description'] = is_string( $b['description'] ?? '' ) ? (string) ( $b['description'] ?? '' ) : '';

        $c['status'] = $str( 'status' );
        if ( ! in_array( $c['status'], [ 'draft', 'published' ], true ) ) $e['status'] = 'เลือกสถานะ';
        $c['active'] = array_key_exists( 'active', $b ) ? $bool( 'active' ) : null;
        if ( $c['status'] === 'published' && $variable ) {
            if ( ! $c['attributes'] ) $e['attributes'] ??= 'กรุณาเพิ่ม Attribute อย่างน้อย 1 รายการพร้อม Value';
            $on = array_filter( $c['variations'], fn( $v ) => $v['enabled'] && $v['price'] !== '' );
            if ( ! $on ) $e['variations'] ??= 'กรุณา Generate หรือเพิ่ม Variation อย่างน้อย 1 รายการพร้อมราคา';
            elseif ( $c['managed'] && $c['type'] === 'ready' && array_filter( $on, fn( $v ) => $v['qty'] === '' ) ) $e['variations'] ??= 'กรอกจำนวนสต๊อกของตัวเลือกที่เปิดขายให้ครบ';
        } elseif ( $c['status'] === 'published' ) {   // a draft only needs the name
            if ( $c['regularPrice'] === '' ) $e['regularPrice'] ??= 'กรอกราคาปกติก่อนเผยแพร่';
            if ( $c['managed'] && $c['type'] === 'ready' && $c['qty'] === '' ) $e['stockQty'] ??= 'กรอกจำนวนสต๊อกก่อนเผยแพร่';
        }
        return [ $c, $e ];
    }

    public static function create_product( WP_REST_Request $request ): array|WP_Error {
        return self::save( null, $request );
    }

    public static function update_product( WP_REST_Request $request ): array|WP_Error {
        $p = self::load( (int) $request['id'] );
        return $p ? self::save( $p, $request ) : self::fail( 'product_not_found', 'ไม่พบสินค้านี้', [], 404 );
    }

    private static function save( ?WC_Product $existing, WP_REST_Request $request ): array|WP_Error {
        $b = $request->get_json_params();
        if ( ! is_array( $b ) ) return self::fail( 'invalid_body', 'ข้อมูลที่ส่งมาไม่ถูกต้อง' );
        $kind = $b['dataType'] ?? 'simple';
        if ( ! in_array( $kind, [ 'simple', 'variable' ], true ) || ( $existing && ! self::form_can_edit( $existing ) ) ) {
            return self::fail( 'not_simple', 'สินค้านี้แก้ในหน้านี้ไม่ได้ ให้แก้ใน wp-admin' );
        }
        if ( $existing && ! $existing->is_type( $kind ) ) return self::fail( 'invalid_product', 'เปลี่ยนรูปแบบสินค้า (Simple / Variable) ที่สร้างแล้วไม่ได้', [ 'dataType' => 'เปลี่ยนรูปแบบสินค้าที่สร้างแล้วไม่ได้' ] );
        $variable = $kind === 'variable';
        [ $c, $errors ] = self::read_input( $b, $existing, $variable );
        if ( $errors ) return self::fail( 'invalid_product', 'กรอกข้อมูลไม่ครบหรือไม่ถูกต้อง', $errors );

        // "duplicate": copyFrom names the product a NEW one is a copy of; what the form does not show comes from there
        $source = $existing ? null : self::load( (int) ( $b['copyFrom'] ?? 0 ) );
        $from   = $existing ?? $source;

        try {
            $ready = $c['type'] === 'ready';

            // categories: the type owns the round / Ready-to-ship categories; any other category the product has stays
            $groups = array_merge( jn_shop_group_term_ids( 'preorder' ), jn_shop_group_term_ids( 'ready' ) );
            $cats   = array_diff( $from ? $from->get_category_ids( 'edit' ) : [], $groups );
            $cats[] = $ready ? self::ready_category()['id'] : $c['round'];

            // tags: the free ones as typed; the system ones (rts…) follow the type — ready keeps the ones it has (or gets rts), pre-order has none
            $tags = [];
            if ( $ready ) {
                foreach ( $existing ? wp_get_post_terms( $existing->get_id(), 'product_tag' ) : [] as $t ) if ( self::is_system_slug( $t->slug ) ) $tags[] = (int) $t->term_id;
                $tags = $tags ?: [ self::tag_id( 'rts' ) ];
            }
            foreach ( $c['tags'] as $name ) $tags[] = self::tag_id( $name );

            // active: see the header
            $was_published = $existing && $existing->get_status() === 'publish';
            $was           = $existing ? $existing->get_catalog_visibility( 'edit' ) : 'visible';
            if ( $c['status'] === 'draft' )       $visibility = 'hidden';
            elseif ( ! $was_published )           $visibility = 'visible';
            elseif ( $c['active'] === null )      $visibility = $was;
            else                                  $visibility = $c['active'] ? ( $was === 'hidden' ? 'visible' : $was ) : 'hidden';

            $was_counting = $existing && $existing->get_manage_stock() === true;
            $p = $existing ?? ( $variable ? new WC_Product_Variable() : new WC_Product_Simple() );
            if ( $source ) {   // shortcut: weight, size and shipping class are not copied (no product of the shop has them), add them here when one does
                $p->set_short_description( $source->get_short_description( 'edit' ) );
                $p->set_description( $source->get_description( 'edit' ) );
                $p->set_attributes( array_filter( $source->get_attributes( 'edit' ), fn( $a ) => $a instanceof WC_Product_Attribute && ! $a->get_variation() ) );
            }
            $p->set_name( $c['name'] );
            $p->set_sku( $c['code'] );
            if ( $variable ) {
                self::set_attributes( $p, $c['attributes'] );   // price and stock live on the variations; a stock count on the parent itself is left alone
            } else {
                $p->set_regular_price( $c['regularPrice'] );
                $p->set_sale_price( $c['salePrice'] );
                $count = $c['managed'] && ( $c['qty'] !== '' || $ready );   // a pre-order may leave the count blank: then it is not counted (a blank count would read as 0 = sold out)
                $p->set_manage_stock( $count );
                if ( $count ) $p->set_stock_quantity( $c['qty'] === '' ? '' : (int) $c['qty'] );   // WooCommerce sets in stock / out of stock from this
                elseif ( $c['stockStatus'] !== null ) $p->set_stock_status( $c['stockStatus'] );   // not counted: the admin's own "in stock" / "sold out"
                elseif ( $was_counting ) $p->set_stock_status( 'instock' );   // an old client that sends no status: an "out of stock" that came from the count must not stay
            }
            $later = $variable && ! $existing;   // a new Variable product stays a draft until its variations exist
            $p->set_status( $c['status'] === 'published' && ! $later ? 'publish' : 'draft' );
            $p->set_catalog_visibility( $later ? 'hidden' : $visibility );
            $p->set_image_id( $c['image'] );
            $p->set_gallery_image_ids( $c['gallery'] );
            if ( $c['description'] !== ( $from ? self::editor_html( $from ) : '' ) ) $p->set_description( self::clean_html( $c['description'] ) );   // untouched text stays as stored
            $p->set_category_ids( array_values( array_unique( $cats ) ) );
            $p->set_tag_ids( array_values( array_unique( $tags ) ) );
            $p->update_meta_data( '_jn_pet_type', $c['pet'] );
            if ( $c['shop'] === '' ) $p->delete_meta_data( '_jn_shop' ); elseif ( $c['shop'] !== null ) $p->update_meta_data( '_jn_shop', $c['shop'] );   // blank = no meta row, so an old product never gets an empty one
            $id = $p->save();
            if ( $variable ) {
                self::write_variations( $id, $c['attributes'], $c['variations'], $c['managed'], $ready );
                if ( $source ) self::copy_variation_images( $source, $id );
                $p = wc_get_product( $id );   // sync() changed it
                if ( $later && $c['status'] === 'published' ) { $p->set_status( 'publish' ); $p->set_catalog_visibility( $visibility ); $p->save(); }
            }
        } catch ( WC_Data_Exception $ex ) {
            return self::fail( 'invalid_product', $ex->getMessage(), $ex->getErrorCode() === 'product_invalid_sku' ? [ 'code' => 'รหัสสินค้านี้มีอยู่แล้ว' ] : [] );
        } catch ( Throwable $ex ) {
            return self::fail( 'save_failed', 'บันทึกไม่สำเร็จ: ' . $ex->getMessage(), [], 500 );
        }

        // the bills read the tag: whatever happened above, saying "ready" must mean the bills treat it as ready (and the other way round); if not, nobody may buy it until someone looks
        if ( jn_product_is_rts( $id ) !== $ready ) {
            $p->set_status( 'draft' ); $p->set_catalog_visibility( 'hidden' ); $p->save();
            return self::fail( 'rts_mismatch', 'ประเภทสินค้ากับแท็กในระบบไม่ตรงกัน บิลอาจคิดผิด จึงเปลี่ยนสินค้าเป็นฉบับร่างและซ่อนไว้ก่อน — เปิดตรวจใน wp-admin', [], 500 );
        }
        return [ 'success' => true, 'data' => self::detail( wc_get_product( $id ) ) ];
    }

    // ---- phase 2: images -----------------------------------------------------------------------------------------------------------

    // same checks as Banners_API::upload_image (the banner card is in review, so this is a copy and not a shared helper); product images are not marked
    public static function upload_image( WP_REST_Request $request ): array|WP_Error {
        $file = $request->get_file_params()['file'] ?? null;
        if ( ! is_array( $file ) || ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK ) return self::fail( 'upload_missing', 'ไม่พบไฟล์ที่อัปโหลด' );
        if ( (int) $file['size'] > self::MAX_BYTES ) return self::fail( 'upload_too_big', 'ขนาดไฟล์เกิน 2MB' );

        $info = @getimagesize( $file['tmp_name'] );   // the real content, not the name the browser sent
        if ( ! $info || ! in_array( $info[2], [ IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP ], true ) ) return self::fail( 'upload_type', 'รองรับเฉพาะไฟล์ JPG / PNG / WebP' );

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        $mimes = [ 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ];
        $id = media_handle_sideload( [ 'name' => sanitize_file_name( (string) $file['name'] ), 'tmp_name' => $file['tmp_name'] ], 0, null, [ 'test_form' => false, 'mimes' => $mimes ] );
        if ( is_wp_error( $id ) ) return self::fail( 'upload_failed', 'อัปโหลดไม่สำเร็จ: ' . $id->get_error_message() );
        return [ 'success' => true, 'id' => (int) $id, 'url' => (string) wp_get_attachment_url( $id ) ];
    }
}

Products_API::init();
