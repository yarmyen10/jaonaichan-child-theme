<?php
/**
 * Enqueue styles
 */
function child_enqueue_styles() {
    wp_enqueue_style('jao-nai-chan-theme-css', get_stylesheet_directory_uri() . '/style.css', array('astra-theme-css'), filemtime( get_stylesheet_directory() . '/style.css' ), 'all');
    wp_enqueue_style(
        'tailwind',
        get_stylesheet_directory_uri() . '/assets/css/tailwind.css',
        ['astra-theme-css'],
        filemtime( get_stylesheet_directory() . '/assets/css/tailwind.css' )
    );
    // header + floating cart in the mock's look (loaded after the plugin's own css so its variables / rules can be overridden)
    wp_enqueue_style(
        'jn-cart-buttons',
        get_stylesheet_directory_uri() . '/assets/css/cart-buttons.css',
        ['astra-theme-css'],
        filemtime( get_stylesheet_directory() . '/assets/css/cart-buttons.css' )
    );
    // shop name in the mobile header (style.css .jn-hd-title)
    wp_enqueue_style('jn-header-font', 'https://fonts.googleapis.com/css2?family=Fredoka:wght@600&display=swap', [], null);
    wp_enqueue_script('alpinejs','https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js', [], '3.14.1', false);
}
add_action('wp_enqueue_scripts', 'child_enqueue_styles', 15);

// mobile search suggestions (assets/js/menu-search.js, styles in style.css)
add_action('wp_enqueue_scripts', function () {
    if ( ! function_exists('WC') ) return;

    wp_enqueue_script(
        'jn-menu-search',
        get_stylesheet_directory_uri() . '/assets/js/menu-search.js',
        [],
        filemtime( get_stylesheet_directory() . '/assets/js/menu-search.js' ),
        true
    );
    wp_localize_script('jn-menu-search', 'jnMenuSearch', [
        'api'         => rest_url('wc/store/v1/products'),
        'categories'  => rest_url('wc/store/v1/products/categories'),
        'placeholder' => wc_placeholder_img_src('woocommerce_thumbnail'),
        'suggest'     => __('คำแนะนำ', 'jaonaichan'),
        'none'        => __('ไม่พบสินค้า', 'jaonaichan'),
        'error'       => __('ค้นหาไม่สำเร็จ ลองอีกครั้ง', 'jaonaichan'),
        'close'       => __('ปิดเมนู', 'jaonaichan'),
    ]);
}, 20);

function add_defer_to_alpine($tag, $handle) {
    if ($handle === 'alpinejs') {
        return str_replace('<script', '<script defer', $tag);
    }
    return $tag;
}
add_filter('script_loader_tag', 'add_defer_to_alpine', 10, 2);

/**
 * โหลด Scripts & Styles
 */
// function theme_enqueue_assets() {
//     // CSS
//     wp_enqueue_style(
//         'theme-style',
//         get_template_directory_uri() . '/assets/css/main.css',
//         [],
//         '1.0.0'
//     );

//     // JS + ส่งค่าไป Alpine.js
//     wp_enqueue_script(
//         'theme-script',
//         get_template_directory_uri() . '/assets/js/main.js',
//         [],
//         '1.0.0',
//         true
//     );

//     wp_localize_script( 'theme-script', 'myData', [
//         'ajaxUrl' => admin_url( 'admin-ajax.php' ),
//         'nonce'   => wp_create_nonce( 'my-nonce' ),
//     ]);
// }
// add_action( 'wp_enqueue_scripts', 'theme_enqueue_assets' );

