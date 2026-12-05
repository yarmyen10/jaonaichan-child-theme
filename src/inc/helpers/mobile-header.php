<?php
/**
 * Mobile header as a floating pill: menu, search, shop name, account.
 * Printed right after Astra's hamburger, inside its wrapper (styles in style.css, search button in assets/js/menu-search.js).
 */
add_action( 'astra_header_mobile_trigger', function () {
    $user = wp_get_current_user();
    $name = $user->exists() ? preg_replace( '/^[\sเแโใไ]+/u', '', $user->display_name ) : '';   // a Thai leading vowel is not an initial
    ?>
    <button type="button" class="jn-hd-search" aria-label="<?php esc_attr_e( 'ค้นหาสินค้า', 'jaonaichan' ); ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
    </button>
    <a class="jn-hd-title" href="<?php echo esc_url( home_url( '/' ) ); ?>">JAO NAI CHAN</a>
    <?php if ( $name !== '' ) : ?>
        <a class="jn-hd-me" href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>" aria-label="<?php esc_attr_e( 'บัญชีของฉัน', 'jaonaichan' ); ?>"><?php echo esc_html( mb_strtoupper( mb_substr( $name, 0, 1 ) ) ); ?></a>
    <?php else : ?>
        <a class="jn-hd-me" href="<?php echo esc_url( home_url( $user->exists() ? '/dashboard/' : '/shop-login/' ) ); ?>" aria-label="<?php esc_attr_e( 'บัญชีของฉัน', 'jaonaichan' ); ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6"/></svg>
        </a>
    <?php endif;
}, 20 );
