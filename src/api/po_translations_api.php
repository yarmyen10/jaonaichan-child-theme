<?php
/**
 * Purchase Order translations (Trello "Inventory > Purchase Order", phase 3): the dictionary the PO document uses to print product names, options and units in Chinese / English.
 * It is kept by hand by the admin and reused every round. Nothing is translated here (no translation service): the server only stores and hands out the words. PO documents are not stored either.
 *
 *   GET /wp-json/jaonaichan/v1/po/translations
 *     → { items: [ { th, cn, en, updatedBy ("" = a seed nobody edited), updatedAt (ISO 8601, UTC) } ] } the whole dictionary, sorted by th
 *   PUT /wp-json/jaonaichan/v1/po/translations   body [ { th, cn, en } ] or { items: [ … ] }
 *     → { saved n, items (as GET) }. An upsert by th: a new word is added, a known one gets its cn / en and the user replaced. All or nothing: the first bad row refuses the whole batch with 400
 *       (invalid_body · too_many_rows (> MAX_ROWS) · invalid_row with the row number). th is required; th / cn / en are trimmed, at most MAX_LEN characters, no control characters.
 *       An empty cn / en is allowed (it clears a translation: the document falls back to the Thai text and warns).
 *
 *   GET /wp-json/jaonaichan/v1/po/thumbs?ids=<product ids, comma separated, at most MAX_THUMBS>
 *     → { items: { "<product id>": "data:image/...;base64,..." } } the product's thumbnail (the one po_api.php gives as `image`) as a data URL. A product with no picture / not a product is left out.
 *       Why it is here: the image server sends no CORS header, so the browser may show those pictures but cannot read their bytes, and the PNG / PDF / Excel of the PO would have none.
 *       The file is found from the product's attachment record, never from anything the caller sends; read only. 400 for a bad or too long list.
 *
 * Seeds: the DEFAULT_UNITS of the old Preorder Hub app + the words of the design prototype. Inserted with INSERT IGNORE when the table is created or SEED_VERSION changes, so a word the admin edited is never
 * written over and a missing one comes back. Admin only (Auth_API::is_admin). The table is {prefix}jaonaichan_po_translation; the phase 2 tables are not touched here.
 */
defined( 'ABSPATH' ) || exit;

class PO_Translations_API {

    const DB_VERSION = '1.0';   // the table layout
    const SEED_VERSION = '1';   // bump when SEEDS changes: the new words are inserted at the next request, edited ones stay
    const MAX_ROWS = 300;
    const MAX_LEN  = 200;
    const MAX_THUMBS = 50;
    const MAX_THUMB_BYTES = 1500000;

    // th => [ cn, en ]
    const SEEDS = [
        // DEFAULT_UNITS of the old app (preorder-hub Code.gs)
        'ชิ้น' => [ '个', 'pcs' ], 'ห่อ' => [ '包', 'pack' ], 'กล่อง' => [ '盒', 'box' ], 'ขวด' => [ '瓶', 'bottle' ],
        'ถุง' => [ '袋', 'bag' ], 'แพ็ค' => [ '包', 'pack' ], 'แพค' => [ '包', 'pack' ], 'ซอง' => [ '袋', 'sachet' ],
        'กระปุก' => [ '罐', 'jar' ], 'กระป๋อง' => [ '罐', 'can' ], 'ลัง' => [ '箱', 'carton' ], 'โหล' => [ '打', 'dozen' ],
        'ชุด' => [ '套', 'set' ], 'อัน' => [ '个', 'pcs' ], 'แท่ง' => [ '根', 'stick' ], 'ม้วน' => [ '卷', 'roll' ],
        // the dictionary of the prototype purchase-order-mock.html
        'Zaag เปียกปลาไหล 55g*9' => [ 'Zaag 鳗鱼湿粮 55g*9', 'Zaag eel wet food 55g*9' ], 'กระต่ายปลาไหล' => [ '兔肉鳗鱼', 'Rabbit & eel' ],
        'พิราบปลาไหล' => [ '鸽肉鳗鱼', 'Pigeon & eel' ], 'Zaag เปียกซองบีบ 80g*6' => [ 'Zaag 挤压湿粮包 80g*6', 'Zaag squeeze pouch 80g*6' ],
        'คละรส' => [ '混合口味', 'Mixed' ], 'ปลาไหลแครนเบอร์รี่' => [ '鳗鱼蔓越莓', 'Eel cranberry' ], 'ขนมแมวเลีย' => [ '猫条', 'Cat lickable treat' ],
        'ทูน่า' => [ '金枪鱼', 'Tuna' ], 'ไก่' => [ '鸡肉', 'Chicken' ], 'บิสกิตกรอบ Palmy Days 49g' => [ 'Palmy Days 酥脆饼干 49g', 'Palmy Days crunchy biscuit 49g' ],
        'น้ำมันปลา' => [ '鱼油', 'Fish oil' ], 'ทรายเต้าหู้ 6L' => [ '豆腐猫砂 6L', 'Tofu litter 6L' ], 'ชาเขียว' => [ '绿茶', 'Green tea' ],
        'ชามอาหารแมว' => [ '猫碗', 'Cat bowl' ], 'ครีม' => [ '米色', 'Cream' ], 'ชมพู' => [ '粉色', 'Pink' ], 'ของเล่นไม้ตกแมว' => [ '逗猫棒', 'Cat teaser wand' ],
    ];

    public static function init(): void {
        add_action( 'init',          [ self::class, 'maybe_create_table' ] );
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'jaonaichan_po_translation';
    }

    public static function maybe_create_table(): void {
        $want = self::DB_VERSION . '/' . self::SEED_VERSION;
        if ( get_option( 'jaonaichan_po_translation_db_version' ) === $want ) return;

        global $wpdb;
        $table           = self::table();
        $charset_collate = $wpdb->get_charset_collate();

        // th is compared byte for byte (utf8mb4_bin): the document looks a word up by its exact text, and the default collations would also fold case and some Thai marks
        $sql = "CREATE TABLE {$table} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            th varchar(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            cn varchar(200) NOT NULL DEFAULT '',
            en varchar(200) NOT NULL DEFAULT '',
            updated_by varchar(60) NOT NULL DEFAULT '',
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY th (th)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        $now = current_time( 'mysql', true );
        foreach ( self::SEEDS as $th => [ $cn, $en ] ) {
            $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (th, cn, en, updated_by, updated_at) VALUES (%s, %s, %s, '', %s)", $th, $cn, $en, $now ) );
        }

        update_option( 'jaonaichan_po_translation_db_version', $want );
    }

    public static function register_routes(): void {
        register_rest_route( 'jaonaichan/v1', '/po/translations', [
            [
                'methods'             => 'GET',
                'callback'            => [ self::class, 'get_items' ],
                'permission_callback' => 'Auth_API::is_admin',
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ self::class, 'put_items' ],
                'permission_callback' => 'Auth_API::is_admin',
            ],
        ] );

        register_rest_route( 'jaonaichan/v1', '/po/thumbs', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_thumbs' ],
            'permission_callback' => 'Auth_API::is_admin',
            'args'                => [ 'ids' => [ 'type' => 'string', 'required' => true, 'pattern' => '^[0-9]+(,[0-9]+)*$' ] ],
        ] );
    }

    private static function all(): array {
        global $wpdb;
        $table = self::table();
        $rows  = $wpdb->get_results( "SELECT th, cn, en, updated_by, updated_at FROM {$table} ORDER BY th ASC" );
        return array_map( static fn( $r ) => [
            'th'        => $r->th,
            'cn'        => $r->cn,
            'en'        => $r->en,
            'updatedBy' => $r->updated_by,
            'updatedAt' => str_replace( ' ', 'T', $r->updated_at ) . 'Z',
        ], $rows ?: [] );
    }

    public static function get_items(): array {
        return [ 'items' => self::all() ];
    }

    public static function get_thumbs( WP_REST_Request $request ) {
        $ids = array_values( array_unique( array_map( 'intval', explode( ',', $request['ids'] ) ) ) );
        if ( count( $ids ) > self::MAX_THUMBS ) {
            return new WP_Error( 'too_many_ids', 'ขอรูปได้ครั้งละไม่เกิน ' . self::MAX_THUMBS . ' สินค้า', [ 'status' => 400 ] );
        }
        $base = wp_get_upload_dir()['basedir'];
        $out  = [];
        foreach ( $ids as $id ) {
            $p   = wc_get_product( $id );
            $att = $p && ! $p->is_type( 'variation' ) ? $p->get_image_id() : 0;
            if ( ! $att ) continue;
            $size = image_get_intermediate_size( $att, 'thumbnail' );
            $file = $size ? $base . '/' . ltrim( $size['path'], '/' ) : get_attached_file( $att );
            if ( ! $file || ! is_file( $file ) || filesize( $file ) > self::MAX_THUMB_BYTES ) continue;
            $mime = wp_check_filetype( $file )['type'];
            if ( ! $mime || strpos( $mime, 'image/' ) !== 0 ) continue;
            $out[ (string) $id ] = 'data:' . $mime . ';base64,' . base64_encode( file_get_contents( $file ) );
        }
        return [ 'items' => (object) $out ];
    }

    /** a trimmed string of at most MAX_LEN characters without control characters, or null */
    private static function clean( $v, bool $required ): ?string {
        if ( $v === null && ! $required ) return '';
        if ( ! is_string( $v ) ) return null;
        $v = trim( $v );
        if ( ( $required && $v === '' ) || mb_strlen( $v ) > self::MAX_LEN || preg_match( '/[\x00-\x1F\x7F]/', $v ) ) return null;
        return $v;
    }

    public static function put_items( WP_REST_Request $request ) {
        global $wpdb;
        $body = $request->get_json_params();
        $rows = is_array( $body ) && isset( $body['items'] ) ? $body['items'] : $body;
        if ( ! is_array( $rows ) || ! $rows || array_keys( $rows ) !== range( 0, count( $rows ) - 1 ) ) {
            return new WP_Error( 'invalid_body', 'ส่งรายการคำแปลเป็น array [{th, cn, en}]', [ 'status' => 400 ] );
        }
        if ( count( $rows ) > self::MAX_ROWS ) {
            return new WP_Error( 'too_many_rows', 'ส่งได้ครั้งละไม่เกิน ' . self::MAX_ROWS . ' คำ', [ 'status' => 400 ] );
        }

        $clean = [];   // keyed by th: the last of a repeated word wins
        foreach ( $rows as $i => $row ) {
            $th = is_array( $row ) ? self::clean( $row['th'] ?? null, true ) : null;
            $cn = is_array( $row ) ? self::clean( $row['cn'] ?? null, false ) : null;
            $en = is_array( $row ) ? self::clean( $row['en'] ?? null, false ) : null;
            if ( $th === null || $cn === null || $en === null ) {
                return new WP_Error( 'invalid_row', 'รายการที่ ' . ( $i + 1 ) . ' ไม่ถูกต้อง: th ต้องมีและทุกช่องยาวไม่เกิน ' . self::MAX_LEN . ' ตัวอักษร', [ 'status' => 400 ] );
            }
            $clean[ $th ] = [ $cn, $en ];
        }

        $table = self::table();
        $by    = wp_get_current_user()->user_login;
        $now   = current_time( 'mysql', true );
        $marks = [];
        $args  = [];
        foreach ( $clean as $th => [ $cn, $en ] ) {
            $marks[] = '(%s, %s, %s, %s, %s)';
            array_push( $args, (string) $th, $cn, $en, $by, $now );   // array keys that look like numbers become ints
        }
        $ok = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (th, cn, en, updated_by, updated_at) VALUES " . implode( ', ', $marks ) .
            ' ON DUPLICATE KEY UPDATE cn = VALUES(cn), en = VALUES(en), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            $args
        ) );
        if ( $ok === false ) {
            return new WP_Error( 'db_error', 'บันทึกคำแปลไม่สำเร็จ', [ 'status' => 500 ] );
        }

        return [ 'saved' => count( $clean ), 'items' => self::all() ];
    }
}

PO_Translations_API::init();
