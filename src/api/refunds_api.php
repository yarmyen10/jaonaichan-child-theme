<?php
/**
 * "รอคืนเงิน" on the Order Management page (business-rules §8): what the shop owes its customers, the account it goes to, and the transfers an admin has made. Nothing here moves money.
 *
 * What is owed is never stored: it is read from the bills every time, per source:
 *   bill2 = a published Bill 2 below 0 · bill101 … = an extra Thai bill below 0 · after = pieces refunded after Bill 2 was paid · merge = shipping paid too much, found by a merge
 * Waiting = owed − what was transferred for that source, so more of it later on is a new item of the difference. The merge keeps its own record: Merge_Write_API::REFUND_DONE ends it.
 * An order that sends nothing and holds nothing back is "pending-refund" while it waits, and "completed" once all of it was transferred: follow().
 *
 * Stored on the order, under names that neither the wipe of a bill nor an unmerge touches:
 *   _jn_refund_account  { bank, no (encrypted), name, version (new with every save), by, at }      the number is never in a note, a log or an export
 *   _jn_refunds         [ { source, amount, cause, account (a copy, or null), by, at (site time), merge? (which merge: its record's `at`) } ]      one per transfer, never changed again
 *
 *   GET  /wp-json/jaonaichan/v1/orders/refunds          the list's q, date_type, from and to → { items: Item + { order_id, no, username, name, rts, round, link (the customer's bill page | null = nobody can log in to it) } }   ready to transfer first, then without an account, then the transferred ones, newest first
 *   Item = { key ("after:1" = the second transfer of that source), state bank|ready|done, amount, cause, account: { bank, no, name, version } | null, by, at }   also detail.refunds of GET /orders/{id}
 *   POST /wp-json/jaonaichan/v1/orders/{id}/refund-account   { bank, no, name }
 *   POST /wp-json/jaonaichan/v1/orders/{id}/refund-transfer  { key, amount, version }   all three as the page showed them, so nothing is recorded twice or for another account
 *     → the GET /orders/{id} shape · 400 bad_account / bad_amount · 404 not_found · 409 cannot_refund (nothing waits under that key) / changed / no_account / merged · 503 busy · 500 save_failed
 *   POST /wp-json/bigboss-auth/v1/my-orders/{id}/refund-account   { bank, no, name }   the customer, on the bill page (refund-box.php): the same checks and refusals → { success } only
 */
defined( 'ABSPATH' ) || exit;

class Refunds_API {

    const KEY     = '_jn_refunds';
    const ACCOUNT = '_jn_refund_account';
    const BANKS   = [ 'กสิกรไทย', 'ไทยพาณิชย์', 'กรุงเทพ', 'กรุงไทย', 'กรุงศรีอยุธยา', 'ทหารไทยธนชาต', 'ออมสิน', 'ธ.ก.ส.', 'ยูโอบี', 'พร้อมเพย์ (เบอร์โทร)' ];   // REFUND_BANKS in bigboss
    const MERGED  = 'ค่าส่งจ่ายเกินจากการรวมบิล';
    const STOP    = 'ออเดอร์นี้บันทึกโอนคืนเงินลูกค้าแล้ว ยอดนั้นมาจากบิลของออเดอร์นี้ — ทำรายการนี้ไม่ได้';

    public static function init(): void {
        add_action( 'rest_api_init', static function () {
            foreach ( [ 'refund-account' => 'save_account', 'refund-transfer' => 'transfer' ] as $path => $cb ) {
                register_rest_route( 'jaonaichan/v1', "/orders/(?P<id>\d+)/$path", [   // starts like the other order writes: Merge_Write_API::guard() takes the customer's lock for that
                    'methods'             => 'POST',
                    'callback'            => [ self::class, $cb ],
                    'permission_callback' => 'Auth_API::is_admin',
                ] );
            }
            register_rest_route( 'bigboss-auth/v1', '/my-orders/(?P<id>\d+)/refund-account', [   // guard() takes the customer's lock for that too
                'methods'             => 'POST',
                'callback'            => [ self::class, 'save_own_account' ],
                'permission_callback' => [ self::class, 'is_customer' ],
            ] );
        } );
    }

    /** The logged-in customer of the order, on a page of this site: check_own_order() reads the login cookie alone, which a form on any other site would send too. */
    public static function is_customer( WP_REST_Request $req ): bool {
        if ( ! My_Orders_API::check_own_order( $req ) ) return false;
        wp_set_current_user( wc_get_order( (int) $req['id'] )->get_customer_id() );   // an admin's bb_jwt in the same browser may have made the admin the current user: the nonce and the order note are the customer's
        return (bool) wp_verify_nonce( (string) $req->get_header( 'X-WP-Nonce' ), 'wp_rest' );
    }

    // =========================================================================
    // Reading
    // =========================================================================

    private static function all( WC_Order $o ): array {
        return $o->get_meta( self::KEY, true ) ?: [];
    }

    /** Baht transferred for one source. */
    public static function sent( WC_Order $o, string $source ): float {
        return round( array_sum( array_column( array_filter( self::all( $o ), static fn( $t ) => $t['source'] === $source ), 'amount' ) ), 2 );
    }

    /** Money left the shop because of what the bills of this order say. Not for a merge: its bill is settled, and it can be merged again. */
    public static function fixed( WC_Order $o ): bool {
        return (bool) array_filter( self::all( $o ), static fn( $t ) => $t['source'] !== 'merge' );
    }

    /** source => [ baht, why ], what was transferred still in it (the merge's is 0 then). */
    private static function owed( WC_Order $o ): array {
        $why = static fn( array $lines ) => implode( ', ', array_unique( array_map( static fn( $l ) => Bill2_API::REASONS[ $l['reason'] ], array_filter( $lines, static fn( $l ) => $l['refund'] && isset( Bill2_API::REASONS[ $l['reason'] ] ) ) ) ) );
        $out = [
            'after' => [ Bill2_After::amount( $o ), $why( Bill2_After::all( $o ) ) . ' (หลังจ่ายบิลไทย)' ],
            'merge' => [ Merge_Write_API::refund_due( $o ), self::MERGED ],
        ];
        // below 0 without a refunded piece: a discount or an adjustment is more than the bill
        if ( $o->get_meta( '_bill2_status', true ) === Bill2_API::NO_PAYMENT ) $out['bill2'] = [ -(float) $o->get_meta( '_bill2_amount', true ), $why( [ ...Bill2_API::lines_of( $o ), ...Bill2_Carry::all( $o ) ] ) ?: 'ส่วนลดหรือปรับยอดมากกว่าบิล' ];
        foreach ( Extra_Bill_API::all( $o ) as $n => $b ) {
            if ( $b['status'] === Bill2_API::NO_PAYMENT ) $out[ "bill$n" ] = [ -(float) $b['amount'], $why( $b['lines'] ) . ' · ' . Extra_Bill_API::name( $b ) ];
        }
        return $out;
    }

    /** The transfer of a merge that was recorded before this file existed: only its time is known. Read past record(), which is null once the order went into another one. */
    private static function before( WC_Order $o ): ?array {
        $at = (string) $o->get_meta( Merge_Write_API::REFUND_DONE, true );
        $r  = $o->get_meta( Merge_Write_API::RECORD, true );
        if ( $at === '' || ! is_array( $r ) || in_array( $r['at'], array_column( self::all( $o ), 'merge' ), true ) ) return null;
        return [ 'source' => 'merge', 'amount' => (float) $r['refund'], 'cause' => self::MERGED, 'account' => null, 'by' => '', 'at' => $at, 'merge' => $r['at'] ];
    }

    /** The next merge of this order replaces its record and REFUND_DONE: what was transferred stays in the list. The caller saves. */
    public static function keep( WC_Order $o ): void {
        if ( $old = self::before( $o ) ) $o->update_meta_data( self::KEY, [ ...self::all( $o ), $old ] );
    }

    /** Every item of the order, whatever its status: what waits, then what was transferred, newest first. With the full account number: for admins only. */
    public static function items( WC_Order $o ): array {
        $n = $due = $done = [];
        foreach ( array_filter( [ ...self::all( $o ), self::before( $o ) ] ) as $t ) {
            $i = $n[ $t['source'] ] = ( $n[ $t['source'] ] ?? -1 ) + 1;
            $done[] = [ 'key' => "{$t['source']}:$i", 'state' => 'done', 'amount' => $t['amount'], 'cause' => $t['cause'], 'account' => self::shown( $t['account'] ), 'by' => $t['by'], 'at' => $t['at'] ];
        }
        $account = self::shown( $o->get_meta( self::ACCOUNT, true ) ?: null );
        if ( $account && $account['no'] === null ) $account = null;   // cannot be read any more: ask for it again
        foreach ( self::owed( $o ) as $source => [ $amount, $cause ] ) {
            $left = round( $amount - ( $source === 'merge' ? 0 : self::sent( $o, $source ) ), 2 );
            if ( $left > 0 ) $due[] = [ 'key' => $source . ':' . ( ( $n[ $source ] ?? -1 ) + 1 ), 'state' => $account ? 'ready' : 'bank', 'amount' => $left, 'cause' => $cause, 'account' => $account, 'by' => '', 'at' => null ];
        }
        return [ ...$due, ...array_reverse( $done ) ];
    }

    /** items() as the customer may read them: the last 4 digits of the number, and not who recorded it. */
    public static function for_customer( WC_Order $o ): array {
        return array_map( static fn( $i ) => [
            'done' => $i['state'] === 'done', 'amount' => $i['amount'], 'cause' => $i['cause'], 'at' => $i['at'],
            'account' => $i['account'] ? [ 'bank' => $i['account']['bank'], 'last4' => substr( (string) $i['account']['no'], -4 ), 'name' => $i['account']['name'] ] : null,
        ], self::items( $o ) );
    }

    private static function waiting( WC_Order $o ): array {
        return array_filter( self::items( $o ), static fn( $i ) => $i['state'] !== 'done' );
    }

    /** The chip in the order list: what waits in all, and whether there is an account for it. No account in it. */
    public static function brief( WC_Order $o ): ?array {
        $due = self::waiting( $o );
        return $due ? [ 'amount' => round( array_sum( array_column( $due, 'amount' ) ), 2 ), 'state' => reset( $due )['state'] ] : null;
    }

    /**
     * GET /orders/refunds
     * shortcut: reads every order that ever had such a bill, fine up to some thousands; then keep a flag on the order.
     */
    public static function get_list( WP_REST_Request $req ): WP_REST_Response {
        $ids = [];
        foreach ( [ [ 'meta_key' => '_bill2_status', 'meta_value' => Bill2_API::NO_PAYMENT ], [ 'meta_key' => Extra_Bill_API::LAST ], [ 'meta_key' => Bill2_After::KEY ], [ 'meta_key' => Merge_Write_API::RECORD ], [ 'meta_key' => self::KEY ] ] as $has ) {
            $ids = [ ...$ids, ...wc_get_orders( [ 'type' => 'shop_order', 'status' => 'any', 'limit' => -1, 'return' => 'ids' ] + $has ) ];
        }
        $rows = [];
        foreach ( Orders_List_API::records( $req, array_values( array_unique( $ids ) ) ) as $r ) {
            $o     = wc_get_order( $r['id'] );
            $items = self::items( $o );
            $order = $items ? [ 'order_id' => $r['id'], 'no' => Orders_List_API::order_no( $r['id'] ), 'username' => $r['username'], 'name' => $r['name'], 'rts' => $r['rts'], 'round' => $r['rts'] ? null : Orders_List_API::round_of( $o ), 'link' => $o->get_customer_id() ? home_url( '/thank-you-slave/?wcf-order=' . $r['id'] ) : null ] : [];
            foreach ( $items as $i ) $rows[] = $order + $i;
        }
        $rank = [ 'ready' => 2, 'bank' => 1, 'done' => 0 ];
        usort( $rows, static fn( $a, $b ) => [ $rank[ $b['state'] ], $b['at'], $b['order_id'] ] <=> [ $rank[ $a['state'] ], $a['at'], $a['order_id'] ] );
        return new WP_REST_Response( [ 'items' => $rows ], 200 );
    }

    // =========================================================================
    // The account number
    // =========================================================================

    /** shortcut: the key comes from the salts in wp-config.php; new salts make the saved numbers unreadable (asked for again), so give it a constant of its own before they are changed. */
    private static function key(): string {
        return hash_hmac( 'sha256', self::ACCOUNT, wp_salt( 'auth' ), true );
    }

    private static function seal( string $no ): string {
        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        return base64_encode( $nonce . sodium_crypto_secretbox( $no, $nonce, self::key() ) );
    }

    private static function open( string $sealed ): ?string {
        $raw = (string) base64_decode( $sealed, true );
        if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) return null;
        $no = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
        return $no === false ? null : $no;
    }

    private static function shown( ?array $a ): ?array {
        return $a ? [ 'bank' => $a['bank'], 'no' => self::open( $a['no'] ), 'name' => $a['name'], 'version' => $a['version'] ] : null;
    }

    // =========================================================================
    // Writing
    // =========================================================================

    private static function no( int $status, string $code, string $message ): WP_REST_Response {
        return new WP_REST_Response( [ 'success' => false, 'code' => $code, 'message' => $message ], $status );
    }

    /** $do( the order as it is now ) → a refusal, or null = written. The customer's lock is guard()'s; the other one is what Bill2_After, and Bill2_API for a guest, change the amounts under. */
    private static function alone( WP_REST_Request $req, callable $do ): WP_REST_Response {
        global $wpdb;
        $id = absint( $req['id'] );   // as guard() reads it
        if ( ! wc_get_order( $id ) instanceof WC_Order ) return self::no( 404, 'not_found', 'ไม่พบ Order' );
        $lock = "jn_pack_$id";
        if ( $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) !== '1' ) return self::no( 503, 'busy', 'มีรายการอื่นของออเดอร์นี้กำลังทำอยู่ กรุณาลองใหม่อีกครั้ง' );
        try {
            Merge_Write_API::forget( [ $id ] );
            $refused = null;
            $ok = Bill2_API::transaction( static function () use ( $id, $do, &$refused ) { $refused = $do( wc_get_order( $id ) ); } );
            Merge_Write_API::forget( [ $id ] );   // the cache may hold what a ROLLBACK took back
            if ( ! $ok ) return self::no( 500, 'save_failed', 'บันทึกไม่สำเร็จ ไม่มีอะไรเปลี่ยนแปลง กรุณาลองใหม่' );
            return $refused ?? Orders_List_API::order_response( $id );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    /** WC_Order::save() logs an error instead of throwing it: read the order again before it counts as written. */
    private static function save( WC_Order $o, string $key, array $value, string $note ): void {
        $o->update_meta_data( $key, $value );
        $o->save();
        $o->add_order_note( $note . ' · โดย ' . wp_get_current_user()->user_login, 0, true );
        Merge_Write_API::forget( [ $o->get_id() ] );
        if ( wc_get_order( $o->get_id() )->get_meta( $key, true ) != $value ) throw new RuntimeException( "refunds: $key of order {$o->get_id()} was not saved" );
    }

    /** POST /orders/{id}/refund-account */
    public static function save_account( WP_REST_Request $req ): WP_REST_Response {
        $text = static fn( string $k ) => is_string( $req[ $k ] ) ? trim( sanitize_text_field( $req[ $k ] ) ) : '';
        $bank = $text( 'bank' );
        $no   = preg_replace( '/[\s-]+/', '', $text( 'no' ) );
        $name = $text( 'name' );
        if ( ! in_array( $bank, self::BANKS, true ) || ! preg_match( '/^[0-9]{10,15}$/D', $no ) || $name === '' || mb_strlen( $name ) > 80 ) return self::no( 400, 'bad_account', 'เลือกธนาคาร กรอกเลขบัญชี 10-15 หลัก และชื่อบัญชี' );

        return self::alone( $req, static function ( WC_Order $o ) use ( $bank, $no, $name ) {
            if ( ! self::waiting( $o ) ) return self::no( 409, 'cannot_refund', 'ออเดอร์นี้ไม่มียอดรอโอนคืนแล้ว' );
            $new = [ 'bank' => $bank, 'no' => self::seal( $no ), 'name' => $name, 'version' => bin2hex( random_bytes( 8 ) ), 'by' => wp_get_current_user()->user_login, 'at' => current_time( 'mysql' ) ];
            self::save( $o, self::ACCOUNT, $new, ( $o->get_meta( self::ACCOUNT, true ) ? 'แก้ไข' : 'บันทึก' ) . 'บัญชีรับเงินคืน' );
            return null;
        } );
    }

    /** POST /my-orders/{id}/refund-account. What save_account() answers is the admin's view of the order, with the whole number: it goes no further than here. */
    public static function save_own_account( WP_REST_Request $req ): WP_REST_Response {
        $res = self::save_account( $req );
        return $res->get_status() === 200 ? new WP_REST_Response( [ 'success' => true ], 200 ) : $res;
    }

    /** POST /orders/{id}/refund-transfer */
    public static function transfer( WP_REST_Request $req ): WP_REST_Response {
        [ $key, $amount, $version ] = [ $req['key'], $req['amount'], $req['version'] ];
        if ( ! is_string( $key ) || ! is_numeric( $amount ) ) return self::no( 400, 'bad_amount', 'ต้องระบุรายการและยอดที่โอนคืน' );

        return self::alone( $req, static function ( WC_Order $o ) use ( $key, $amount, $version ) {
            $due = array_column( self::waiting( $o ), null, 'key' )[ $key ] ?? null;
            if ( ! $due ) return self::no( 409, 'cannot_refund', 'รายการนี้บันทึกโอนคืนแล้ว หรือไม่มียอดรอโอนคืน' );
            if ( round( (float) $amount, 2 ) !== $due['amount'] ) return self::no( 409, 'changed', 'ยอดเปลี่ยนไปจากที่แสดง (ตอนนี้โอนคืน ' . Order_Edit_API::baht( $due['amount'] ) . ') — ตรวจยอดแล้วยืนยันอีกครั้ง' );
            if ( ! $due['account'] ) return self::no( 409, 'no_account', 'ยังไม่มีบัญชีรับเงินคืนของลูกค้า' );
            if ( $version !== $due['account']['version'] ) return self::no( 409, 'changed', 'บัญชีรับเงินคืนเปลี่ยนไปจากที่แสดง — ตรวจบัญชีแล้วยืนยันอีกครั้ง' );
            self::record( $o, strtok( $key, ':' ), $due['amount'] );
            return null;
        } );
    }

    /** One transfer, with the account as it is now. The caller has checked the amount, and holds the customer's lock and a transaction. */
    public static function record( WC_Order $o, string $source, float $amount ): void {
        $at  = current_time( 'mysql' );
        $new = [ 'source' => $source, 'amount' => $amount, 'cause' => self::owed( $o )[ $source ][1], 'account' => $o->get_meta( self::ACCOUNT, true ) ?: null, 'by' => wp_get_current_user()->user_login, 'at' => $at ];
        if ( $source === 'merge' ) {
            $new['merge'] = Merge_Write_API::record( $o )['at'];
            $o->update_meta_data( Merge_Write_API::REFUND_DONE, $at );
        }
        self::save( $o, self::KEY, [ ...self::all( $o ), $new ], 'โอนคืนลูกค้า ' . Order_Edit_API::baht( $amount ) );
        if ( $source === 'merge' && wc_get_order( $o->get_id() )->get_meta( Merge_Write_API::REFUND_DONE, true ) !== $at ) throw new RuntimeException( "refunds: the merge refund of order {$o->get_id()} was not saved" );
        self::follow( $o->get_id(), $o->get_status(), true );
    }

    /**
     * The order status after its bills or refunds changed, once Bill 2 is settled: nothing to send and nothing held back any more → "pending-refund" while a refund waits, "completed" when the last one was transferred ($sent: nothing else ends an order).
     * Otherwise out of "pending-refund" again. What a merge owes is shipping, not pieces, so alone it moves nothing. Nothing owed at all: the status stays.
     * $is = the status the caller has written. Call it under the caller's lock and in its transaction; it throws when something was not saved. → the status now
     */
    public static function follow( int $id, string $is, bool $sent = false ): string {
        Merge_Write_API::forget( [ $id ] );
        $o = wc_get_order( $id );
        if ( $o->get_status() !== $is ) throw new RuntimeException( "refunds: order $id is not \"$is\"" );
        if ( ! in_array( $is, [ 'paid-1', ...Bill2_After::OPEN ], true ) || (string) $o->get_meta( Bill2_API::LINES, true ) === '' || ! in_array( Orders_List_API::bill_state( $o, 2, $is, false ), [ 'paid', Bill2_API::NO_PAYMENT ], true ) ) return $is;

        $keys = array_column( self::waiting( $o ), 'key' );
        $more = array_sum( Bill2_API::to_pack( $o ) ) || Bill2_Carry::to_pack( $o ) || self::holding( $o );
        $to   = match ( true ) {
            ! $more && ( $is === 'pending-refund' ? $keys : array_filter( $keys, static fn( $k ) => ! str_starts_with( $k, 'merge:' ) ) ) => 'pending-refund',
            ! $more && $sent && ! $keys && self::fixed( $o ) => 'completed',
            $is !== 'pending-refund'                         => $is,
            // where publishing Bill 2 had put it
            $o->get_meta( '_bill2_status', true ) === Bill2_API::NO_PAYMENT && ! array_sum( array_column( [ ...Bill2_API::lines_of( $o ), ...Bill2_Carry::all( $o ) ], 'ship' ) ) => 'paid-1',
            default                                          => 'paid-2',
        };
        if ( $to === $is ) return $is;

        // nothing was sent: no "your order is complete" mail (a queued one neither), and no stock to take
        $off = $to !== 'completed' ? [] : array_filter( [ [ 'WC_Emails', 'send_transactional_email' ], [ 'WC_Emails', 'queue_transactional_email' ], 'wc_maybe_reduce_stock_levels' ], static fn( $cb ) => remove_action( 'woocommerce_order_status_completed', $cb ) );
        try {
            $o->update_status( $to, [ 'pending-refund' => 'ไม่มีของส่งและไม่มีของค้าง รอโอนคืนลูกค้า', 'completed' => 'ไม่มีของส่งและไม่มีของค้าง คืนเงินครบแล้ว' ][ $to ] ?? 'ไม่ได้รอโอนคืนลูกค้าอย่างเดียวแล้ว', true );
        } finally {
            foreach ( $off as $cb ) add_action( 'woocommerce_order_status_completed', $cb, 10, 10 );
        }
        Merge_Write_API::forget( [ $id ] );
        if ( wc_get_order( $id )->get_status() !== $to ) throw new RuntimeException( "refunds: order $id did not go to \"$to\"" );
        return $to;
    }

    /** Pieces that are held back and on no settled bill yet: they can still be sent, or refunded. */
    private static function holding( WC_Order $o ): bool {
        $holds = array_filter( Bill2_API::holds_of( $o ) );
        if ( ! $holds ) return false;   // most orders end here, without a query
        $carriers = array_filter( $o->get_customer_id() ? Bill2_Carry::carriers( $o->get_customer_id() ) : [], static fn( $t ) => in_array( Orders_List_API::bill_state( $t, 2, $t->get_status(), false ), [ 'paid', Bill2_API::NO_PAYMENT ], true ) );
        $bills    = [ ...array_column( array_filter( Extra_Bill_API::all( $o ), [ 'Extra_Bill_API', 'settled' ] ), 'lines' ), ...array_map( [ 'Bill2_Carry', 'all' ], $carriers ) ];
        foreach ( array_keys( $holds ) as $item ) if ( Bill2_Carry::left( $o, $item, $bills )[0] > 0 ) return true;
        return false;
    }
}

Refunds_API::init();
