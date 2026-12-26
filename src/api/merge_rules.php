<?php
/**
 * Merge Bills rules (card #67, business-rules §7) — pure: plain arrays in, plain arrays out, no WordPress / WooCommerce call,
 * so e2e/merge-rules.test.php runs it with PHP CLI alone. Merge_API (merge_api.php) builds the arrays from WC orders.
 * Reason texts are the prototype's mergeBlock() / noMergeWhy(); the math is its calcMerge().
 *
 * One order = [
 *   'id'       => int,
 *   'no'       => 'ORD-008889' (Orders_List_API::order_no),
 *   'username' => customer login ('' = guest: never merged),
 *   'status'   => WooCommerce status without "wc-",
 *   'label'    => the status name admins see (Orders_List_API::GROUP_NAMES), the reason of a status that can never merge,
 *   'rts'      => bool,
 *   'round'    => pre-order round ("26") or null,
 *   'goods'    => sum of the item lines,
 *   'shipping' => shipping charged on the order (the RTS bill),
 *   'open_merge' => true = the main order of a merge that can still be undone (Merge_Write_API::unmerge_block() is null),
 *   'refund_due' => baht the customer still has to get back for the order's last merge (Merge_Write_API::refund_due()),
 *   'bills'    => Orders_List_API::money()['bills']: [ [ 'n' => 1|2, 'state' => paid|verify|pending|draft|none|cancelled|no-payment, 'amount' => float ], … ],
 * ]
 */
class Merge_Rules {

    // §7.2 (2): the real statuses that can merge — a pending-payment-2 only with a published Bill 2 (b2_draft() says no otherwise)
    const MERGEABLE = [ 'pending-payment-1', 'paid-1', 'pending-payment-2', 'paid-2' ];
    const PACKING   = [ 'packed', 'wait-tracking', 'tracked', 'wait-shipping' ];
    const VERIFY    = [ 'wait-verify-1', 'wait-verify-2' ];

    private static function bill( array $o, int $n ): ?array {
        foreach ( $o['bills'] as $b ) if ( $b['n'] === $n ) return $b;
        return null;
    }

    /** Sum of the bills in $state (paid = "จ่ายแล้ว", pending = "ค้างชำระ"). */
    public static function sum( array $o, string $state ): float {
        $s = 0.0;
        foreach ( $o['bills'] as $b ) if ( $b['state'] === $state ) $s += (float) $b['amount'];
        return round( $s, 2 );
    }

    /** §7.1: RTS · B1 = pre-order whose Bill 2 is not issued yet · B2 = Bill 2 issued (draft or published, paid or not). */
    public static function stage( array $o ): string {
        if ( $o['rts'] ) return 'RTS';
        $b2 = self::bill( $o, 2 )['state'] ?? 'none';
        return $b2 !== 'none' || in_array( $o['status'], [ 'pending-payment-2', 'wait-verify-2' ], true ) ? 'B2' : 'B1';
    }

    /** Bill 2 issued but not published — what Orders_List_API::group_of() shows as "Pending TH Invoice (Draft)" (no batch yet counts too). */
    public static function b2_draft( array $o ): bool {
        if ( $o['rts'] ) return false;
        $b2 = self::bill( $o, 2 )['state'] ?? 'none';
        return $b2 === 'draft' || ( $o['status'] === 'pending-payment-2' && $b2 === 'none' );
    }

    /** null = the order's checkbox can be ticked · else the short reason after "รวมไม่ได้ · " (§7.7). */
    public static function why_not( array $o ): ?string {
        if ( in_array( $o['status'], self::PACKING, true ) ) return 'เริ่มแพ็คแล้ว';
        if ( in_array( $o['status'], self::VERIFY, true ) ) return 'กำลังตรวจสอบสลิป';
        if ( self::b2_draft( $o ) ) return 'Bill 2 ยังเป็นร่าง';
        if ( ( self::bill( $o, 2 )['state'] ?? '' ) === 'no-payment' ) return 'Bill 2 ไม่มียอดชำระหรือต้องคืนเงิน';   // nothing to collect, and a merge would lose what the customer gets back
        if ( ! empty( $o['extras'] ) ) return 'มีบิลไทยเพิ่มเติมแล้ว';
        if ( ! empty( $o['open_merge'] ) ) return 'รวมบิลไปแล้ว (ยกเลิกการรวมก่อน)';   // its merged bill is not settled: undo and merge the whole set instead
        if ( ! in_array( $o['status'], self::MERGEABLE, true ) ) return $o['label'];   // Shipped / Completed / Cancelled / Merged …
        return empty( $o['refund_due'] ) ? null : 'รอโอนคืนลูกค้า (บันทึกโอนคืนก่อน)';   // the next merge replaces the record, and the refund with it
    }

    /** §7.2 for a set: null = can merge · else the one reason shown next to the disabled merge button (the prototype's order of checks). */
    public static function block( array $list ): ?string {
        if ( count( $list ) < 2 ) return 'เลือกอย่างน้อย 2 ออเดอร์';
        $users = array_column( $list, 'username' );
        if ( count( array_unique( $users ) ) > 1 || in_array( '', $users, true ) ) return 'รวมได้เฉพาะ Username เดียวกัน';
        foreach ( $list as $o ) if ( in_array( $o['status'], self::VERIFY, true ) ) return "{$o['no']} กำลังตรวจสอบสลิป — ตรวจให้เสร็จก่อน";
        foreach ( $list as $o ) if ( self::b2_draft( $o ) ) return "{$o['no']} Bill 2 ยังเป็นร่าง — เผยแพร่ที่ Bill 2 Unit Prices ก่อนจึงรวมได้";
        foreach ( $list as $o ) if ( ( $why = self::why_not( $o ) ) !== null ) return "{$o['no']} $why — รวมไม่ได้";

        $stages = array_map( [ self::class, 'stage' ], $list );
        $has = static fn( string $s ) => in_array( $s, $stages, true );
        if ( $has( 'B1' ) && $has( 'B2' ) ) return 'Pre-order Bill 1 กับ Bill 2 รวมกันไม่ได้';
        if ( $has( 'B1' ) && $has( 'RTS' ) ) return 'Pre-order Bill 1 รวมกับ RTS ไม่ได้ (รวมได้เฉพาะ Bill 2 + RTS)';
        if ( $has( 'B2' ) && $has( 'RTS' ) ) {
            foreach ( $list as $o ) {
                if ( $o['rts'] && ( self::bill( $o, 1 )['state'] ?? '' ) !== 'paid' ) return "RTS {$o['no']} ยังไม่ชำระ — รวมกับ Pre-order Bill 2 ได้เฉพาะ RTS ที่ชำระแล้ว";
            }
        }
        $rounds = [];
        foreach ( $list as $o ) if ( ! $o['rts'] ) $rounds[] = $o['round'];
        // an unknown round (no round category on the items) never counts as "the same round"
        if ( count( $rounds ) > 1 && ( count( array_unique( $rounds ) ) > 1 || in_array( null, $rounds, true ) ) ) return 'Pre-order ต้องเป็นรอบเดียวกัน';
        return null;
    }

    /** §7.3: a set with a pre-order ships with the pre-order, so only pre-orders can be the main order. */
    public static function targets( array $list ): array {
        $pre = array_values( array_filter( $list, static fn( $o ) => ! $o['rts'] ) );
        return $pre ?: array_values( $list );
    }

    /** §7.3: the oldest order that has a paid bill, else the oldest (lowest id = oldest). */
    public static function default_target( array $list ): int {
        $c = self::targets( $list );
        usort( $c, static fn( $a, $b ) => $a['id'] <=> $b['id'] );
        foreach ( $c as $o ) if ( self::sum( $o, 'paid' ) > 0 ) return $o['id'];
        return $c[0]['id'];
    }

    /**
     * §7.4 + the real status the main order would get (§7.5) — computed only, nothing is applied. Call after block() said null,
     * with $target_id one of targets(). $ship_cost / $free_min = Settings > RTS Shipping (free_min ≤ 0 = no free shipping, as at checkout).
     */
    public static function calc( array $list, int $target_id, float $ship_cost, float $free_min ): array {
        $unpaid = [];
        $sum = $charged = $goods = 0.0;
        $t = null;
        foreach ( $list as $o ) {
            foreach ( $o['bills'] as $b ) {
                if ( $b['state'] !== 'pending' ) continue;
                $unpaid[] = [ 'order_id' => $o['id'], 'no' => $o['no'], 'bill' => $b['n'], 'amount' => round( (float) $b['amount'], 2 ) ];
                $sum += (float) $b['amount'];
            }
            if ( $o['rts'] ) { $charged += (float) $o['shipping']; $goods += (float) $o['goods']; }
            if ( $o['id'] === $target_id ) $t = $o;
        }
        $stage = self::stage( $t );
        $new_ship = null;
        if ( $stage === 'RTS' ) {   // RTS only: the shipping already charged on every RTS bill (paid or not) − the shipping of the merged parcel
            $new_ship = $free_min > 0 && round( $goods, 2 ) >= $free_min ? 0.0 : $ship_cost;
            $dup = $charged - $new_ship;
        } else {
            $dup = $charged;   // B2 + RTS: the paid RTS goods travel with the pre-order · B1 + B1 / B2 + B2: no RTS, 0
        }
        $net = round( $sum - $dup, 2 );
        $collect = $net > 0 ? $net : 0.0;
        $refund  = $net < 0 ? -$net : 0.0;
        $result  = $net > 0 ? 'collect' : ( $net < 0 ? 'refund' : 'paid' );   // paid = "ชำระครบแล้ว"
        $status  = $stage === 'B2' ? ( $net > 0 ? 'pending-payment-2' : 'paid-2' ) : ( $net > 0 ? 'pending-payment-1' : 'paid-1' );
        return [
            'unpaid'             => $unpaid,
            'unpaid_sum'         => round( $sum, 2 ),
            'rts_goods'          => round( $goods, 2 ),
            'new_shipping'       => $new_ship,
            'duplicate_shipping' => round( $dup, 2 ),
            'collect'            => $collect,
            'refund'             => $refund,
            'result'             => $result,
            'target_stage'       => $stage,
            'target_status'      => $status,
        ];
    }

    /** At least one pair of the orders can merge (a customer shows in the Merge Bills tab only then). */
    public static function has_pair( array $orders ): bool {
        $ok = array_values( array_filter( $orders, static fn( $o ) => self::why_not( $o ) === null ) );
        for ( $i = 0; $i < count( $ok ); $i++ ) {
            for ( $j = $i + 1; $j < count( $ok ); $j++ ) if ( self::block( [ $ok[ $i ], $ok[ $j ] ] ) === null ) return true;
        }
        return false;
    }

    /** §7.7 the pre-ticked set of one customer: the oldest order with a paid bill + every order with an unpaid bill that still merges with the set. */
    public static function suggest( array $orders ): array {
        usort( $orders, static fn( $a, $b ) => $a['id'] <=> $b['id'] );
        foreach ( $orders as $p ) {
            if ( self::sum( $p, 'paid' ) <= 0 || self::why_not( $p ) !== null ) continue;
            $set = [ $p ];
            foreach ( $orders as $x ) {
                if ( $x['id'] !== $p['id'] && self::sum( $x, 'pending' ) > 0 && self::block( array_merge( $set, [ $x ] ) ) === null ) $set[] = $x;
            }
            if ( count( $set ) > 1 ) return array_column( $set, 'id' );
        }
        return [];
    }

    /**
     * The Merge Bills tab: customers (by username) that have a mergeable pair, the customer with the newest order first;
     * each with every order of theirs except merged ones (newest first, ineligible ones too — they show disabled) and the suggested set.
     */
    public static function customers( array $orders ): array {
        $by = [];
        foreach ( $orders as $o ) {
            if ( $o['username'] === '' || $o['status'] === 'merged' ) continue;
            $by[ $o['username'] ][] = $o;
        }
        $out = [];
        foreach ( $by as $username => $os ) {
            if ( ! self::has_pair( $os ) ) continue;
            usort( $os, static fn( $a, $b ) => $b['id'] <=> $a['id'] );
            $out[] = [ 'username' => (string) $username, 'orders' => $os, 'suggested' => self::suggest( $os ) ];
        }
        usort( $out, static fn( $a, $b ) => $b['orders'][0]['id'] <=> $a['orders'][0]['id'] );
        return $out;
    }
}
