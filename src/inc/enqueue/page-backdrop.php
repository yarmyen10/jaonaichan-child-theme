<?php
/**
 * Storefront backdrop — the login page's look (cream + soft blobs + cat line art + floating sparkles),
 * pinned to the viewport so it stays put while the content scrolls over it.
 *
 * Allowlist (safe pages first): Home / About / Contact templates, shop + product categories/tags, single product.
 * Cart, checkout and thank-you get the full backdrop too (cat line art + sparkles). The .jn-backdrop-quiet variant (cream + blobs only) still exists in the CSS but nothing uses it now.
 * NOT Dashboard / Profile (standalone templates with their own dark mode: kept as they were), my-account or login.
 * Colours come from auth/shop-login.php (the designer's login package).
 */

/** Cart / checkout / thank-you (the 'Jaonaichan Cart / Checkout / Thank You' page templates, or WooCommerce's own cart/checkout pages): cream + blobs only */
function jn_backdrop_is_quiet(): bool {
    return is_page_template( [
            'src/templates/woocommerce/cart.php',
            'src/templates/woocommerce/checkout.php',
            'src/templates/woocommerce/thank-you.php',
        ] )
        || ( function_exists( 'is_woocommerce' ) && ( is_cart() || is_checkout() ) );
}

function jn_backdrop_should_show(): bool {
    if ( is_admin() || is_feed() ) {
        return false;
    }
    if ( is_page_template( [
        'src/templates/page-home.php',
        'src/templates/page-about.php',
        'src/templates/page-contact.php',
    ] ) ) {
        return true;
    }
    return jn_backdrop_is_quiet()
        || ( function_exists( 'is_woocommerce' ) && ( is_shop() || is_product_taxonomy() || is_product() ) );
}

add_filter( 'body_class', function ( array $classes ): array {
    if ( jn_backdrop_should_show() ) {
        $classes[] = 'jn-has-backdrop';
    }
    return $classes;
} );

/** Prints the backdrop <style>. Also called by the standalone dashboard templates (they do not run wp_head). */
function jn_backdrop_css(): void {
    ?>
<style id="jn-backdrop-css">
/* Astra's content wrappers (and the boxed shop/product containers) must not paint over the backdrop.
   :not(li): on a product page Astra also puts .ast-article-single on the related-product cards, which have their own glass background */
.jn-has-backdrop #page, .jn-has-backdrop #content, .jn-has-backdrop .site-content, .jn-has-backdrop .ast-container,
.jn-has-backdrop .ast-woocommerce-container, .jn-has-backdrop .ast-article-single:not(li), .jn-has-backdrop .entry-content { background: transparent !important; }
/* Same glass header as Home/About/Contact (src/input.css, which only applies when Astra's transparent header is on for the page; shop + product pages don't get it, so they showed Astra's own pink→lilac header bar) */
.jn-has-backdrop:not(.ast-theme-transparent-header) .ast-primary-header-bar,
.jn-has-backdrop:not(.ast-theme-transparent-header) .ast-below-header-bar,
.jn-has-backdrop:not(.ast-theme-transparent-header) .ast-above-header-bar,
.jn-has-backdrop:not(.ast-theme-transparent-header) .main-header-bar {
  background-color: rgba(255, 255, 255, 0.45) !important; background-image: none !important;
  backdrop-filter: blur(24px) !important; -webkit-backdrop-filter: blur(24px) !important;
  border-bottom: 1px solid rgba(255, 255, 255, 0.6) !important; box-shadow: 0 8px 32px 0 rgba(31, 38, 135, 0.05) !important;
}
.jn-has-backdrop:not(.ast-theme-transparent-header) .site-header,
.jn-has-backdrop:not(.ast-theme-transparent-header) .ast-builder-grid-row,
.jn-has-backdrop:not(.ast-theme-transparent-header) .site-primary-header-wrap { background-color: transparent !important; background-image: none !important; }
.jn-backdrop-quiet .jn-bg-cat, .jn-backdrop-quiet .jn-bg-deco { display: none; }
.jn-backdrop { position: fixed; inset: 0; z-index: -1; overflow: hidden; pointer-events: none; background: #FDF5EC; }
.jn-bg-blob { position: absolute; border-radius: 50%; filter: blur(70px); }
.jn-bg-b1 { width: min(520px, 90vw); aspect-ratio: 1; top: -140px; left: -120px; background: radial-gradient(circle, #FFE79A 0%, transparent 65%); opacity: .85; }
.jn-bg-b2 { width: min(560px, 90vw); aspect-ratio: 1; bottom: -180px; right: -160px; background: radial-gradient(circle, #FFCFDA 0%, transparent 65%); opacity: .8; }
.jn-bg-b3 { width: min(380px, 70vw); aspect-ratio: 1; top: 10%; right: 10%; background: radial-gradient(circle, #FFF3C9 0%, transparent 70%); opacity: .9; }
.jn-bg-b4 { width: min(340px, 70vw); aspect-ratio: 1; bottom: 10%; left: 8%; background: radial-gradient(circle, #FFE1D0 0%, transparent 70%); opacity: .8; }
/* Cat line art fills the viewport; xMax keeps the cat itself in view on a phone. Softened (.22) because text and cards sit over it all the way down. */
.jn-bg-cat { position: absolute; inset: 0; width: 100%; height: 100%; opacity: .22; }
.jn-bg-cat path { fill: none; stroke: #B89B87; stroke-width: 2.4; stroke-linecap: round; stroke-linejoin: round; opacity: .78; }
.jn-bg-cat path.thin { stroke-width: 1.6; opacity: .6; }
.jn-bg-deco { position: absolute; animation: jn-bob 4s ease-in-out infinite; animation-delay: var(--dl, 0s); }
.jn-d1 { top: 12%; left: 12%; }
.jn-d2 { top: 20%; right: 14%; --dl: 1.2s; }
.jn-d3 { bottom: 18%; left: 10%; --dl: .6s; }
.jn-d4 { bottom: 22%; right: 12%; --dl: 1.8s; }
.jn-d5 { top: 40%; left: 6%; --dl: 2.4s; }
.jn-d6 { top: 45%; right: 5%; --dl: .3s; }
@media (max-width: 767px) { .jn-d5, .jn-d6 { display: none; } }
@keyframes jn-bob { 0%, 100% { transform: translateY(0) rotate(0); } 50% { transform: translateY(-10px) rotate(8deg); } }
@media (prefers-reduced-motion: reduce) { .jn-bg-deco { animation: none; } }
</style>
    <?php
}
add_action( 'wp_head', function () {
    if ( jn_backdrop_should_show() ) jn_backdrop_css();
} );

/** Prints the backdrop markup. $class / $attrs come from our own templates only (never user input). */
function jn_backdrop_markup( string $class = '', string $attrs = '' ): void {
    ?>
<div class="jn-backdrop <?= esc_attr( $class ) ?>" <?= $attrs ?> aria-hidden="true">
    <div class="jn-bg-blob jn-bg-b1"></div>
    <div class="jn-bg-blob jn-bg-b2"></div>
    <div class="jn-bg-blob jn-bg-b3"></div>
    <div class="jn-bg-blob jn-bg-b4"></div>
    <svg class="jn-bg-cat" viewBox="0 0 1600 900" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="xMaxYMid slice">
      <path d="M 0 620 C 100 620, 200 620, 320 620 C 380 620, 430 618, 470 610"/>
      <path d="M 470 610 C 465 585, 452 555, 460 528 C 468 500, 490 480, 518 478 C 545 478, 565 495, 568 520 C 570 540, 555 555, 535 555 C 520 555, 510 545, 512 532 C 514 522, 525 518, 532 525 C 538 532, 532 545, 522 542 C 518 540, 518 535, 522 532 C 528 545, 545 548, 555 538 C 568 525, 566 505, 550 495 C 532 486, 510 490, 500 508 C 494 522, 500 540, 512 552 C 528 572, 555 590, 585 600 C 640 618, 720 618, 800 610 C 880 602, 960 588, 1030 570 C 1080 558, 1120 545, 1145 528 C 1160 518, 1165 505, 1160 490 C 1155 475, 1155 460, 1160 445 L 1155 405 L 1180 445 L 1210 400 L 1230 448 C 1250 462, 1265 480, 1275 500 C 1285 520, 1288 540, 1282 558 C 1275 578, 1258 590, 1235 596 C 1210 602, 1180 604, 1150 606"/>
      <path d="M 1150 606 C 1120 612, 1080 616, 1040 618 C 960 622, 860 622, 780 622 C 700 622, 620 620, 550 618"/>
      <path d="M 1200 618 C 1300 620, 1400 620, 1500 620 C 1550 620, 1600 620, 1700 620"/>
      <path class="thin" d="M 1170 478 q 8 5 16 -1"/>
      <path class="thin" d="M 1220 500 q 3 4 -2 6"/>
      <path class="thin" d="M 1245 505 q 20 -3 42 -8" opacity=".45"/>
      <path class="thin" d="M 1245 512 q 20 2 42 2" opacity=".45"/>
      <path class="thin" d="M 1130 618 q -4 -14 -14 -18 q -12 -3 -18 6 q -4 8 2 14" opacity=".55"/>
    </svg>
    <svg class="jn-bg-deco jn-d1" width="20" height="20" viewBox="0 0 24 24" fill="#FFD866"><path d="M12 2l1.6 6.6L20 10l-6.4 1.4L12 18l-1.6-6.6L4 10l6.4-1.4z"/></svg>
    <svg class="jn-bg-deco jn-d2" width="22" height="22" viewBox="0 0 24 24" fill="#FFB0C4"><path d="M12 21s-7-4.35-7-10a4 4 0 0 1 7-2.65A4 4 0 0 1 19 11c0 5.65-7 10-7 10z"/></svg>
    <svg class="jn-bg-deco jn-d3" width="26" height="26" viewBox="0 0 32 32">
      <g fill="#FFE79A"><circle cx="16" cy="7" r="4"/><circle cx="16" cy="25" r="4"/><circle cx="7" cy="16" r="4"/><circle cx="25" cy="16" r="4"/></g>
      <circle cx="16" cy="16" r="3" fill="#FFB0C4"/>
    </svg>
    <svg class="jn-bg-deco jn-d4" width="16" height="16" viewBox="0 0 24 24" fill="#F26E96"><path d="M12 2l1.6 6.6L20 10l-6.4 1.4L12 18l-1.6-6.6L4 10l6.4-1.4z"/></svg>
    <svg class="jn-bg-deco jn-d5" width="14" height="14" viewBox="0 0 24 24" fill="#FFD866"><path d="M12 2l1.6 6.6L20 10l-6.4 1.4L12 18l-1.6-6.6L4 10l6.4-1.4z"/></svg>
    <svg class="jn-bg-deco jn-d6" width="18" height="18" viewBox="0 0 24 24" fill="#FFB0C4"><path d="M12 21s-7-4.35-7-10a4 4 0 0 1 7-2.65A4 4 0 0 1 19 11c0 5.65-7 10-7 10z"/></svg>
</div>
    <?php
}
add_action( 'wp_body_open', function () {
    if ( jn_backdrop_should_show() ) jn_backdrop_markup();
} );
