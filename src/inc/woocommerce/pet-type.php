<?php
/**
 * Pet type per product (Trello "Product > เพิ่มการแสดง Icon หมา / แมว / หมาและแมว").
 *
 * Meta `_jn_pet_type`: 'cat' | 'dog' | 'both'. No value means 'cat': the round button on every product card
 * (Home and Shop) was always the cat, so products nobody has set yet look exactly as before.
 * The cards draw the icon in CSS from the class `jn-pet-dog` / `jn-pet-both` (cat is the default look, no class).
 */

const JN_PET_TYPES = [
    'cat'  => 'แมว',
    'dog'  => 'หมา',
    'both' => 'หมาและแมว',
];

function jn_pet_type( $product_id ): string {
    $v = get_post_meta( (int) $product_id, '_jn_pet_type', true );
    return isset( JN_PET_TYPES[ $v ] ) ? $v : 'cat';
}

/** Extra card class: '' for the default cat, else `jn-pet-dog` / `jn-pet-both`. */
function jn_pet_class( $product_id ): string {
    $t = jn_pet_type( $product_id );
    return $t === 'cat' ? '' : 'jn-pet-' . $t;
}

// Shop loops: Woo prints these classes on the card's <li class="product …">. Home adds the class itself (page-home.php).
add_filter( 'woocommerce_post_class', function ( $classes, $product ) {
    $c = jn_pet_class( $product->get_id() );
    if ( $c ) $classes[] = $c;
    return $classes;
}, 10, 2 );

// The field in the product edit page (General tab); later the Product Management page in bigboss can write the same meta.
add_action( 'woocommerce_product_options_general_product_data', function () {
    global $post;
    woocommerce_wp_select( [
        'id'          => '_jn_pet_type',
        'label'       => __( 'ประเภทสัตว์เลี้ยง', 'jaonaichan' ),
        'description' => __( 'ไอคอนบนปุ่มกลมของการ์ดสินค้า (หน้า Home และ Shop)', 'jaonaichan' ),
        'desc_tip'    => true,
        'value'       => jn_pet_type( $post->ID ),
        'options'     => JN_PET_TYPES,
    ] );
} );

add_action( 'woocommerce_process_product_meta', function ( $product_id ) {
    // Woo has checked the nonce and the capability before it fires this action.
    $v = isset( $_POST['_jn_pet_type'] ) ? sanitize_key( wp_unslash( $_POST['_jn_pet_type'] ) ) : 'cat';
    update_post_meta( $product_id, '_jn_pet_type', isset( JN_PET_TYPES[ $v ] ) ? $v : 'cat' );
} );
