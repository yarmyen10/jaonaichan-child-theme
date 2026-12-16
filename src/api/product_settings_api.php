<?php
/**
 * Product settings REST API — what the bigboss "ตั้งค่าสินค้า" page (/jaonaichan/settings/products) talks to.
 * It edits the three kinds of WordPress terms the product form and the shop tabs depend on: pre-order rounds (product_cat), product tags, and shows the Ready to ship category.
 * Everything is checked here (the page only mirrors the rules). Nothing in this file ever changes a product's own data: only the terms, and for a merge the tag links of the products.
 *
 *   GET    /wp-json/jaonaichan/v1/product-settings                    → { success, data: { rounds [{id,name,count,slug,description,image}] newest number first, nextRound "…", tags [{id,name,count,system}] by name, ready {id,name}|null } }
 *   POST   /wp-json/jaonaichan/v1/product-settings/rounds             {name, description?, image?}  → { success, data: {id,name,count,slug,description,image} }   a new category (parent 0)
 *   PUT    /wp-json/jaonaichan/v1/product-settings/rounds/:id         {name, description?, image?}  → { success, data: {id,name,count,slug,description,image} }   edits a round (the slug, the parent and the products stay)
 *     slug: read only (a `slug` or `parent` in the body is ignored: the Bill 2 page and the Home page find a round by them).
 *     description: plain text (tags stripped, line breaks kept), trimmed, ≤ 500 characters; the term's own description. Key missing = untouched on PUT, empty on POST. Not a string = 422.
 *     image: attachment id of an image (upload it with POST /products/upload) or null = no picture; it is the term meta `thumbnail_id` that WooCommerce and the Home page read.
 *            Row answer: { id, url } (url = the 'thumbnail' size) or null. Key missing = untouched. Not an existing image attachment = 422.
 *     name is always required (PUT too). Every field is checked before anything is written: a 422 leaves name, description and picture as they were.
 *   PUT    /wp-json/jaonaichan/v1/product-settings/tags/:id           {name}  → { success, data: {id,name,count,system:false} }   the slug follows the new name (see rename_tag)
 *   POST   /wp-json/jaonaichan/v1/product-settings/tags/:id/merge     {into}  → { success, data: { moved, into: {id,name,count,system:false} } }   every product of :id gets "into", then :id is deleted
 *   DELETE /wp-json/jaonaichan/v1/product-settings/tags/:id           → { success }   only a tag no product (except trashed ones) uses
 *   There is no delete for a round: WooCommerce moves the products of a deleted category to its default category without a word.
 *
 * count: products in the term in any status except trash (publish, draft, pending, private, future). Not the term's own cached count, which counts published products only.
 * round: a product_cat whose NAME says พรีออเดอร์ / pre-order (the rule of jn_shop_group_term_ids('preorder')): a name without it would silently drop out of the Shop tab and the form.
 * system tag: slug starting rts or ready_to_ship = what jn_product_is_rts() reads to split the bills. Only the product type may set it, so no action here touches one.
 * Errors: 422 { code, message, data: { status, fields: { name | description | image | into: "…" } } } nothing was written · 404 round_not_found / tag_not_found · 422 system_tag / tag_in_use · 500 merge_failed / save_failed
 *         (never 401/403 for a refusal of a rule: the page signs the user out on those two)
 */
defined( 'ABSPATH' ) || exit;

class Product_Settings_API {

    const ROUND_MAX  = 100;
    const DESC_MAX   = 500;
    const ROUND_RE   = '/พรีออเดอร์|pre-?order/iu';   // the same as jn_shop_group_term_ids( 'preorder' )
    const ROUND_BASE = 'สินค้าพรีออเดอร์รอบ ';

    public static function init(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        $admin = 'Auth_API::is_admin';
        $ns    = 'jaonaichan/v1';
        register_rest_route( $ns, '/product-settings', [ 'methods' => 'GET', 'callback' => [ self::class, 'get_settings' ], 'permission_callback' => $admin ] );
        register_rest_route( $ns, '/product-settings/rounds', [ 'methods' => 'POST', 'callback' => [ self::class, 'create_round' ], 'permission_callback' => $admin ] );
        register_rest_route( $ns, '/product-settings/rounds/(?P<id>\d+)', [ 'methods' => 'PUT', 'callback' => [ self::class, 'rename_round' ], 'permission_callback' => $admin ] );
        register_rest_route( $ns, '/product-settings/tags/(?P<id>\d+)', [
            [ 'methods' => 'PUT',    'callback' => [ self::class, 'rename_tag' ], 'permission_callback' => $admin ],
            [ 'methods' => 'DELETE', 'callback' => [ self::class, 'delete_tag' ], 'permission_callback' => $admin ],
        ] );
        register_rest_route( $ns, '/product-settings/tags/(?P<id>\d+)/merge', [ 'methods' => 'POST', 'callback' => [ self::class, 'merge_tag' ], 'permission_callback' => $admin ] );
    }

    // ---- small helpers -------------------------------------------------------------------------------------------------------------

    private static function fail( string $code, string $message, array $fields = [], int $status = 422 ): WP_Error {
        return new WP_Error( $code, $message, [ 'status' => $status ] + ( $fields ? [ 'fields' => $fields ] : [] ) );
    }

    private static function text( $v ): string {
        return trim( sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ) );
    }

    private static function plain( WP_Term $t ): string {
        return wp_specialchars_decode( $t->name, ENT_QUOTES );
    }

    private static function is_system_slug( string $slug ): bool {   // the same as Products_API::is_system_slug (private there) and jn_product_is_rts()
        return str_starts_with( $slug, 'rts' ) || str_starts_with( $slug, 'ready_to_ship' );
    }

    private static function is_round( WP_Term $t ): bool {
        return (bool) preg_match( self::ROUND_RE, $t->name );
    }

    /** The JSON body as an array, or a WP_Error. */
    private static function body( WP_REST_Request $request ): array|WP_Error {
        $b = $request->get_json_params();
        return is_array( $b ) ? $b : self::fail( 'invalid_body', 'ข้อมูลที่ส่งมาไม่ถูกต้อง' );
    }

    /** term_id => products in it, any status except trash (the term's cached count only has the published ones). Variations are not products here. */
    private static function counts( string $taxonomy ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT tt.term_id AS id, COUNT(DISTINCT p.ID) AS n
               FROM {$wpdb->term_taxonomy} tt
               JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
               JOIN {$wpdb->posts} p ON p.ID = tr.object_id
              WHERE tt.taxonomy = %s AND p.post_type = 'product' AND p.post_status NOT IN ('trash', 'auto-draft')
              GROUP BY tt.term_id",
            $taxonomy
        ) );
        $out = [];
        foreach ( $rows as $r ) $out[ (int) $r->id ] = (int) $r->n;
        return $out;
    }

    /** Fresh terms (jn_shop_group_term_ids keeps its answer for the rest of the request, so a round made a moment ago would be missing). */
    private static function terms( string $taxonomy ): array {
        $t = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false ] );
        return is_wp_error( $t ) ? [] : $t;
    }

    /** The round's picture (term meta thumbnail_id, what WooCommerce and the Home page read) as { id, url of the thumbnail size }, or null (none, or the file is gone). */
    private static function round_image( WP_Term $t ): ?array {
        $id = (int) get_term_meta( $t->term_id, 'thumbnail_id', true );
        if ( $id <= 0 || get_post_type( $id ) !== 'attachment' || ! wp_attachment_is_image( $id ) ) return null;
        return [ 'id' => $id, 'url' => (string) ( wp_get_attachment_image_url( $id, 'thumbnail' ) ?: wp_get_attachment_url( $id ) ) ];
    }

    private static function round_row( WP_Term $t, array $counts ): array {
        return [
            'id' => (int) $t->term_id, 'name' => self::plain( $t ), 'count' => $counts[ (int) $t->term_id ] ?? 0,
            'slug' => $t->slug, 'description' => wp_specialchars_decode( $t->description, ENT_QUOTES ), 'image' => self::round_image( $t ),
        ];
    }

    private static function tag_row( WP_Term $t, array $counts ): array {
        return [ 'id' => (int) $t->term_id, 'name' => self::plain( $t ), 'count' => $counts[ (int) $t->term_id ] ?? 0, 'system' => self::is_system_slug( $t->slug ) ];
    }

    private static function find( int $id, string $taxonomy ): ?WP_Term {
        $t = get_term( $id, $taxonomy );
        return $t instanceof WP_Term ? $t : null;
    }

    private static function round_number( string $name ): int {
        preg_match_all( '/\d+/', $name, $m );
        return $m[0] ? (int) end( $m[0] ) : 0;
    }

    /** Rounds as the product form lists them: the last number in the name, biggest first (same sort as Products_API::rounds()). */
    private static function rounds(): array {
        $counts = self::counts( 'product_cat' );
        $out    = [];
        foreach ( self::terms( 'product_cat' ) as $t ) if ( self::is_round( $t ) ) $out[] = self::round_row( $t, $counts );
        usort( $out, fn( $a, $b ) => [ self::round_number( $b['name'] ), $a['name'] ] <=> [ self::round_number( $a['name'] ), $b['name'] ] );
        return $out;
    }

    /** Is a product_cat already called this (any category, any parent; upper / lower case do not count)? $except = the term being renamed. */
    private static function category_name_taken( string $name, int $except = 0 ): bool {
        $want = mb_strtolower( $name );
        foreach ( self::terms( 'product_cat' ) as $t ) {
            if ( (int) $t->term_id !== $except && mb_strtolower( self::plain( $t ) ) === $want ) return true;
        }
        return false;
    }

    /** "…รอบ 21" → "…รอบ 22" from the round with the highest number at the END of its name; no such round → "สินค้าพรีออเดอร์รอบ 1". Never a name that is taken. */
    private static function next_round( array $rounds ): string {
        $best = null;
        foreach ( $rounds as $r ) {
            if ( preg_match( '/^(.*?)(\d{1,9})$/us', $r['name'], $m ) && ( $best === null || (int) $m[2] > $best[1] ) ) $best = [ $m[1], (int) $m[2] ];
        }
        [ $prefix, $n ] = $best ?? [ self::ROUND_BASE, 0 ];
        if ( mb_strlen( $prefix ) + 9 > self::ROUND_MAX ) [ $prefix, $n ] = [ self::ROUND_BASE, 0 ];
        do { $name = $prefix . ++$n; } while ( self::category_name_taken( $name ) );
        return $name;
    }

    /** The Ready to ship category the product form and the shop use: slug ready-to-ship first, else the first one whose name says so (Products_API::ready_category()). */
    private static function ready(): ?array {
        $best = null;
        foreach ( self::terms( 'product_cat' ) as $t ) {
            $is_ready = $t->slug === 'ready-to-ship' || stripos( $t->name, 'ready to ship' ) !== false;
            if ( $is_ready && ( $best === null || $t->slug === 'ready-to-ship' ) ) $best = $t;
        }
        return $best ? [ 'id' => (int) $best->term_id, 'name' => self::plain( $best ) ] : null;
    }

    // ---- read ----------------------------------------------------------------------------------------------------------------------

    public static function get_settings(): array {
        $rounds = self::rounds();
        $counts = self::counts( 'product_tag' );
        $tags   = array_map( fn( $t ) => self::tag_row( $t, $counts ), self::terms( 'product_tag' ) );
        return [ 'success' => true, 'data' => [ 'rounds' => $rounds, 'nextRound' => self::next_round( $rounds ), 'tags' => $tags, 'ready' => self::ready() ] ];
    }

    // ---- rounds --------------------------------------------------------------------------------------------------------------------

    /** The name of a round, checked. Returns [ name, message|null ]. */
    private static function check_round_name( array $b, int $except = 0 ): array {
        $name = self::text( $b['name'] ?? '' );
        if ( $name === '' )                           return [ $name, 'กรอกชื่อรอบ' ];
        if ( mb_strlen( $name ) > self::ROUND_MAX )   return [ $name, 'ชื่อรอบยาวเกิน ' . self::ROUND_MAX . ' ตัวอักษร' ];
        if ( ! preg_match( self::ROUND_RE, $name ) )  return [ $name, 'ชื่อรอบต้องมีคำว่า "พรีออเดอร์" หรือ "pre-order" ถ้าไม่มี รอบนี้จะไม่ขึ้นในแท็บพรีออเดอร์ของหน้า Shop และในช่องเลือกรอบของฟอร์มสินค้า' ];
        if ( self::category_name_taken( $name, $except ) ) return [ $name, 'มีหมวดสินค้าชื่อนี้อยู่แล้ว' ];
        return [ $name, null ];
    }

    /**
     * Everything a round body may carry, checked and nothing written. Returns [ name, description|null (key missing = untouched), image: false (key missing) | null (remove) | attachment id, fields ].
     * fields = the message per refused key (name | description | image); empty = all good.
     */
    private static function check_round( array $b, int $except = 0 ): array {
        [ $name, $error ] = self::check_round_name( $b, $except );
        $fields = $error ? [ 'name' => $error ] : [];

        $desc = null;
        if ( array_key_exists( 'description', $b ) ) {
            if ( ! is_string( $b['description'] ) ) {
                $fields['description'] = 'คำอธิบายต้องเป็นข้อความ';
            } else {
                $desc = trim( sanitize_textarea_field( str_replace( "\r\n", "\n", $b['description'] ) ) );   // tags stripped, line breaks kept
                if ( mb_strlen( $desc ) > self::DESC_MAX ) $fields['description'] = 'คำอธิบายยาวเกิน ' . self::DESC_MAX . ' ตัวอักษร';
            }
        }

        $image = false;
        if ( array_key_exists( 'image', $b ) ) {
            $v  = $b['image'];
            $id = is_int( $v ) ? $v : ( is_string( $v ) && ctype_digit( $v ) ? (int) $v : 0 );
            if ( $v === null )                                                                            $image = null;
            elseif ( $id > 0 && get_post_type( $id ) === 'attachment' && wp_attachment_is_image( $id ) ) $image = $id;
            else                                                                                          $fields['image'] = 'ไม่พบรูปนี้ ต้องเป็นรหัสรูปภาพที่อัปโหลดไว้แล้ว';
        }
        return [ $name, $desc, $image, $fields ];
    }

    /** The picture of a round: an attachment id sets it, null takes it away, false leaves it. */
    private static function set_round_image( int $term_id, int|false|null $image ): void {
        if ( $image === false ) return;
        $image === null ? delete_term_meta( $term_id, 'thumbnail_id' ) : update_term_meta( $term_id, 'thumbnail_id', $image );
    }

    public static function create_round( WP_REST_Request $request ): array|WP_Error {
        $b = self::body( $request );
        if ( is_wp_error( $b ) ) return $b;
        [ $name, $desc, $image, $fields ] = self::check_round( $b );
        if ( $fields ) return self::fail( 'invalid_round', reset( $fields ), $fields );
        $made = wp_insert_term( $name, 'product_cat', [ 'parent' => 0, 'description' => wp_slash( $desc ?? '' ) ] );   // slashed: wp_insert_term unslashes
        if ( is_wp_error( $made ) ) {
            return $made->get_error_code() === 'term_exists'
                ? self::fail( 'invalid_round', 'มีหมวดสินค้าชื่อนี้อยู่แล้ว', [ 'name' => 'มีหมวดสินค้าชื่อนี้อยู่แล้ว' ] )
                : self::fail( 'save_failed', 'บันทึกไม่สำเร็จ: ' . $made->get_error_message(), [], 500 );
        }
        self::set_round_image( (int) $made['term_id'], $image );
        return [ 'success' => true, 'data' => self::round_row( self::find( (int) $made['term_id'], 'product_cat' ), [] ) ];
    }

    public static function rename_round( WP_REST_Request $request ): array|WP_Error {
        $t = self::find( (int) $request['id'], 'product_cat' );
        if ( ! $t || ! self::is_round( $t ) ) return self::fail( 'round_not_found', 'ไม่พบรอบพรีออเดอร์นี้', [], 404 );   // a category that is not a round is not ours to rename
        $b = self::body( $request );
        if ( is_wp_error( $b ) ) return $b;
        [ $name, $desc, $image, $fields ] = self::check_round( $b, (int) $t->term_id );
        if ( $fields ) return self::fail( 'invalid_round', reset( $fields ), $fields );   // nothing is written before every key has passed
        $args = [];   // no slug, no parent: the category keeps its address and its place
        if ( $name !== self::plain( $t ) ) $args['name'] = $name;
        if ( $desc !== null && $desc !== wp_specialchars_decode( $t->description, ENT_QUOTES ) ) $args['description'] = wp_slash( $desc );   // slashed: wp_update_term unslashes
        if ( $args ) {
            $done = wp_update_term( $t->term_id, 'product_cat', $args );
            if ( is_wp_error( $done ) ) return self::fail( 'save_failed', 'บันทึกไม่สำเร็จ: ' . $done->get_error_message(), [], 500 );
        }
        self::set_round_image( (int) $t->term_id, $image );
        return [ 'success' => true, 'data' => self::round_row( self::find( (int) $t->term_id, 'product_cat' ), self::counts( 'product_cat' ) ) ];
    }

    // ---- tags ----------------------------------------------------------------------------------------------------------------------

    /** A tag the actions may touch: 404 for an id that is no product tag, 422 for a system tag. */
    private static function free_tag( int $id ): WP_Term|WP_Error {
        $t = self::find( $id, 'product_tag' );
        if ( ! $t ) return self::fail( 'tag_not_found', 'ไม่พบแท็กนี้', [], 404 );
        if ( self::is_system_slug( $t->slug ) ) return self::fail( 'system_tag', 'แท็กนี้เป็นของระบบ (ใช้คุมการแยกบิล) แก้ไขไม่ได้ ตั้งผ่านประเภทสินค้าในฟอร์มสินค้า' );
        return $t;
    }

    /** The other tag a typed name would reach: the product form attaches by slug first, then by name (term_exists), so both count. */
    private static function other_tag_named( string $name, int $except ): ?WP_Term {
        $want = mb_strtolower( $name );
        $slug = sanitize_title( $name );
        foreach ( self::terms( 'product_tag' ) as $t ) {
            if ( (int) $t->term_id === $except ) continue;
            if ( mb_strtolower( self::plain( $t ) ) === $want || ( $slug !== '' && $t->slug === $slug ) ) return $t;
        }
        return null;
    }

    public static function rename_tag( WP_REST_Request $request ): array|WP_Error {
        $t = self::free_tag( (int) $request['id'] );
        if ( is_wp_error( $t ) ) return $t;
        $b = self::body( $request );
        if ( is_wp_error( $b ) ) return $b;
        $name  = self::text( $b['name'] ?? '' );
        $slug  = sanitize_title( $name );
        $other = $name === '' ? null : self::other_tag_named( $name, (int) $t->term_id );
        $error = match ( true ) {
            $name === ''                                 => 'กรอกชื่อแท็ก',
            mb_strlen( $name ) > Products_API::TAG_MAX   => 'ชื่อแท็กยาวเกิน ' . Products_API::TAG_MAX . ' ตัวอักษร',
            self::is_system_slug( $slug )                => 'ชื่อนี้ขึ้นต้นด้วย rts หรือ ready_to_ship ซึ่งเป็นแท็กของระบบ (ใช้คุมการแยกบิล) ตั้งเป็นชื่อแท็กไม่ได้',
            $other !== null                              => 'มีแท็ก "' . self::plain( $other ) . '" อยู่แล้ว ถ้าต้องการรวมแท็กให้ใช้ปุ่ม "รวมแท็ก" แทน',
            default                                      => null,
        };
        if ( $error ) return self::fail( 'invalid_tag', $error, [ 'name' => $error ] );
        if ( $name !== self::plain( $t ) ) {
            // The slug follows the name: the product form finds a tag by slug before name, so an old slug "a" on a tag now named "b" would make "a" typed in the form attach "b".
            $args = [ 'name' => $name ] + ( $slug !== '' ? [ 'slug' => $slug ] : [] );
            $done = wp_update_term( $t->term_id, 'product_tag', $args );
            if ( is_wp_error( $done ) ) return self::fail( 'save_failed', 'บันทึกไม่สำเร็จ: ' . $done->get_error_message(), [], 500 );
        }
        $fresh = self::find( (int) $t->term_id, 'product_tag' );
        if ( self::is_system_slug( $fresh->slug ) ) {   // cannot happen (checked above); if WordPress ever made one, put the old slug back rather than leave a free tag the bills would read
            wp_update_term( $t->term_id, 'product_tag', [ 'slug' => $t->slug ] );
            return self::fail( 'save_failed', 'บันทึกไม่สำเร็จ', [], 500 );
        }
        return [ 'success' => true, 'data' => self::tag_row( $fresh, self::counts( 'product_tag' ) ) ];
    }

    public static function merge_tag( WP_REST_Request $request ): array|WP_Error {
        $src = self::free_tag( (int) $request['id'] );
        if ( is_wp_error( $src ) ) return $src;
        $b = self::body( $request );
        if ( is_wp_error( $b ) ) return $b;
        $into_id = (int) ( is_scalar( $b['into'] ?? null ) ? $b['into'] : 0 );
        $dst     = $into_id > 0 ? self::find( $into_id, 'product_tag' ) : null;
        $error   = match ( true ) {
            $dst === null                                          => 'เลือกแท็กปลายทางที่จะรวมเข้าไป',
            (int) $dst->term_id === (int) $src->term_id            => 'เลือกแท็กปลายทางที่ไม่ใช่แท็กเดียวกัน',
            self::is_system_slug( $dst->slug )                     => 'รวมเข้าแท็กของระบบไม่ได้ (ใช้คุมการแยกบิล)',
            default                                                => null,
        };
        if ( $error ) return self::fail( 'invalid_merge', $error, [ 'into' => $error ] );

        // Every link first, the source after: a failure in the middle leaves the source in place and doing it again finishes the job (a product that has both is simply skipped).
        $moved = 0;
        foreach ( get_objects_in_term( (int) $src->term_id, 'product_tag' ) as $object_id ) {
            $done = wp_set_object_terms( (int) $object_id, [ (int) $dst->term_id ], 'product_tag', true );   // append: the product's other tags and everything else stay
            if ( is_wp_error( $done ) ) return self::fail( 'merge_failed', 'รวมแท็กไม่สำเร็จ: ' . $done->get_error_message() . ' (แท็กเดิมยังอยู่ ลองใหม่ได้)', [], 500 );
            $moved++;
        }
        $gone = wp_delete_term( (int) $src->term_id, 'product_tag' );
        if ( $gone !== true ) return self::fail( 'merge_failed', 'ลบแท็กเดิมไม่สำเร็จ สินค้าได้แท็กปลายทางแล้ว ลองรวมอีกครั้งได้', [], 500 );
        return [ 'success' => true, 'data' => [ 'moved' => $moved, 'into' => self::tag_row( self::find( (int) $dst->term_id, 'product_tag' ), self::counts( 'product_tag' ) ) ] ];
    }

    public static function delete_tag( WP_REST_Request $request ): array|WP_Error {
        $t = self::free_tag( (int) $request['id'] );
        if ( is_wp_error( $t ) ) return $t;
        $n = self::counts( 'product_tag' )[ (int) $t->term_id ] ?? 0;
        if ( $n > 0 ) return self::fail( 'tag_in_use', 'ลบไม่ได้ ยังมีสินค้า ' . $n . ' รายการใช้แท็กนี้อยู่ (นับทั้งฉบับร่าง รอตรวจ และส่วนตัว) ใช้ "รวมแท็ก" แทน' );
        if ( wp_delete_term( (int) $t->term_id, 'product_tag' ) !== true ) return self::fail( 'save_failed', 'ลบไม่สำเร็จ', [], 500 );   // products in the trash lose the tag with it
        return [ 'success' => true ];
    }
}

Product_Settings_API::init();
