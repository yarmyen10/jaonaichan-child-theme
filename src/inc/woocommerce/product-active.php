<?php
/**
 * "Inactive" product (Product Management form, Active switch off) = WooCommerce catalog visibility "hidden".
 * WooCommerce already keeps a hidden product out of the shop, the categories, the search and the related / up-sell lists; the direct link still opens,
 * so it must not be addable to the cart. Nothing else is touched: orders and bills that already hold the product are not affected.
 * Spec: docs/vault/jaonaichan/Specs/2026-12-09-product-management.md (decision 4)
 */
defined( 'ABSPATH' ) || exit;

// $product_id is the parent for a variation, which is where the visibility lives
add_filter( 'woocommerce_add_to_cart_validation', function ( $passed, $product_id ) {
    $product = wc_get_product( (int) $product_id );
    if ( ! $product || $product->get_catalog_visibility() !== 'hidden' ) return $passed;
    if ( WC()->session ) wc_add_notice( __( 'สินค้านี้ปิดการแสดงผลอยู่ จึงสั่งซื้อไม่ได้', 'jaonaichan' ), 'error' );   // no session outside a shop request (cron, CLI): still refuse
    return false;
}, 10, 2 );

// WooCommerce treats a user who can edit the product (admin) as able to buy it; this also hides the button and drops an already-carted item at cart check.
add_filter( 'woocommerce_is_purchasable', function ( $purchasable, $product ) {
    $parent_id = $product->get_parent_id();
    $visibility = $parent_id ? ( wc_get_product( $parent_id ) ? wc_get_product( $parent_id )->get_catalog_visibility() : '' ) : $product->get_catalog_visibility();
    return $visibility === 'hidden' ? false : $purchasable;
}, 10, 2 );
