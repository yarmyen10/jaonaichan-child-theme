<?php
/**
 * Template Name: Jaonaichan Home
 */

// Force Astra: no sidebar, no page title
add_filter( 'astra_get_option', function ( $val, $option ) {
	if ( in_array( $option, [ 'site-sidebar-layout', 'single-page-sidebar-layout' ], true ) ) {
		return 'no-sidebar';
	}
	return $val;
}, 10, 2 );

add_filter( 'astra_the_title_enabled', '__return_false' );
add_filter( 'astra_breadcrumb_enabled', '__return_false' );

add_action( 'wp_enqueue_scripts', function () {
	wp_enqueue_style(
		'jn-home-fonts',
		'https://fonts.googleapis.com/css2?family=Mali:wght@600;700&family=Prompt:wght@400;500;600;700&display=swap',
		[],
		null
	);
} );

get_header();

// Set up global $post so thumbnail / content helpers work
if ( have_posts() ) {
	the_post();
}

// Featured products — prefer WC "featured" flag, fallback to latest
$featured = [];
if ( function_exists( 'wc_get_products' ) ) {
	$featured = wc_get_products( [
		'status'   => 'publish',
		'limit'    => 8,
		'featured' => true, 'visibility' => 'catalog',   // "catalog" = not hidden: an Inactive product (Product Management) stays off the Home page
		'orderby'  => 'date',
		'order'    => 'DESC',
	] );
	if ( empty( $featured ) ) {
		$featured = wc_get_products( [
			'status'  => 'publish', 'visibility' => 'catalog',
			'limit'   => 8,
			'orderby' => 'date',
			'order'   => 'DESC',
		] );
	}
}

// Top-level product categories
$categories = get_terms( [
	'taxonomy'   => 'product_cat',
	'hide_empty' => true,
	'parent'     => 0,
	'exclude'    => [ get_option( 'default_product_cat' ) ],
	'number'     => 6,
	'orderby'    => 'count',
	'order'      => 'DESC',
] );
if ( is_wp_error( $categories ) ) {
	$categories = [];
}

$shop_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop' );
?>

<style>
/* Break out of Astra's content container for true full-width sections */
.jn-home-wrap {
	margin-left:  calc(50% - 50vw);
	margin-right: calc(50% - 50vw);
	width: 100vw;
	max-width: 100vw;
	overflow-x: hidden;
}
/* Remove default page padding Astra adds */
.ast-article-single, .entry-content { padding: 0 !important; margin: 0 !important; }
/* WooCommerce price colour override inside our cards */
.jn-product-card .price { color: #D9497A !important; font-weight: 700; }
.jn-product-card ins { text-decoration: none; }
/* Cat "add to cart" button: 32px in px (Astra shrinks rem below 922px, so w-8 was 29px on a phone) + a 40px touch area */
.jn-cat-btn { position: relative; width: 32px; height: 32px; font-size: 0; background: #fce7f3; }
.jn-cat-btn:hover { background: linear-gradient(120deg, #F26E96 0%, #FF8FAF 55%, #FFC078 100%); }   /* same gradient as the login button */
/* 🐱, drawn here so it can change: 😸 while the card is hovered or holds keyboard focus (the button's name is its aria-label) */
.jn-cat-btn::before { content: "\1F431"; font-size: 18px; line-height: 1; }
.jn-product-card:hover .jn-cat-btn::before,
.jn-product-card:focus-within .jn-cat-btn::before { content: "\1F638"; }
.jn-cat-btn::after { content: ""; position: absolute; inset: -4px; }
/* pet type (_jn_pet_type): a dog or dog-and-cat product gets its own face; the cat above is the default */
.jn-product-card.jn-pet-dog .jn-cat-btn::before { content: "\1F436"; }
.jn-product-card.jn-pet-dog:hover .jn-cat-btn::before,
.jn-product-card.jn-pet-dog:focus-within .jn-cat-btn::before { content: "\1F415"; }
.jn-product-card.jn-pet-both .jn-cat-btn::before { content: "\1F431\1F436"; font-size: 14px; }
.jn-product-card.jn-pet-both:hover .jn-cat-btn::before,
.jn-product-card.jn-pet-both:focus-within .jn-cat-btn::before { content: "\1F638\1F436"; }
/* Integrated image card (trial): the photo melts into the card instead of sitting in a square box above the text.
   .jn-pc-photo fades out at its foot into the glass card · .jn-pc-info overlaps the foot with a faint white veil so title and price stay readable. */
/* Liquid glass: see-through sheen over the blurred page backdrop, a bright inner rim instead of a border (these beat the Tailwind classes on the <article>) */
.jn-product-card { position: relative; border-color: transparent; background: var(--jn-glass-bg); box-shadow: var(--jn-glass-shadow); }
.jn-product-card:hover { box-shadow: var(--jn-glass-shadow-hover); }
.jn-pc-photo { -webkit-mask-image: linear-gradient(#000 55%, transparent); mask-image: linear-gradient(#000 55%, transparent); }
.jn-pc-info { --o: 48px; --t: 32px; position: relative; margin: calc(var(--o) * -1) 0 -4px; padding: var(--t) 16px 20px; background: linear-gradient(rgba(255,255,255,0), rgba(255,255,255,.28) var(--t), rgba(255,255,255,.06)); pointer-events: none; }
.jn-pc-info a { pointer-events: auto; }   /* the blank veil lets a tap through to the picture link underneath */
@media (min-width: 768px) { .jn-pc-info { --o: 72px; --t: 48px; } }
/* Category chips: a quiet row of glass chips (round avatar · name · count) right under the hero, replacing the big 4:3 photo cards.
   Phone: one chip per row, stretched, so a name never wraps oddly or gets clipped · from 768px: content-sized chips, centred, wrapping onto a new row. */
.jn-cats-sec { padding: 0 0 16px; }
.jn-cats-head { margin-bottom: 24px; }
.jn-home-wrap h2.jn-cats-title { font-size: 24px; line-height: 1.3; }   /* above Astra's .entry-content h2 */
.jn-home-wrap .jn-cats { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px; margin: 0; padding: 0; list-style: none; }
.jn-home-wrap .jn-cats > li { display: flex; flex: 1 1 auto; max-width: 100%; margin: 0; padding: 0; }
.jn-home-wrap a.jn-cat { flex: 1; display: flex; align-items: center; gap: 8px; min-width: 0; padding: 8px 16px 8px 8px; border: 1px solid transparent; border-radius: 24px; background: var(--jn-glass-bg); -webkit-backdrop-filter: var(--jn-glass-filter); backdrop-filter: var(--jn-glass-filter); box-shadow: var(--jn-glass-shadow); text-decoration: none; transition: transform .2s ease-out, box-shadow .2s ease-out, border-color .2s ease-out; }
.jn-home-wrap a.jn-cat:hover, .jn-home-wrap a.jn-cat:focus { transform: translateY(-2px); border-color: #fbcfe8; box-shadow: var(--jn-glass-shadow-hover); }
.jn-home-wrap a.jn-cat:active { transform: translateY(1px); }
.jn-cat-av { flex: none; display: flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 50%; overflow: hidden; font-size: 20px; line-height: 1; }
.jn-cat-av img { width: 100%; height: 100%; object-fit: cover; }
/* the pastel behind the cat (or a category picture), cycling through six */
.jn-cats > li:nth-child(6n+1) .jn-cat-av { background: linear-gradient(135deg,#fce7f3,#fbcfe8); }
.jn-cats > li:nth-child(6n+2) .jn-cat-av { background: linear-gradient(135deg,#fef3c7,#fde68a); }
.jn-cats > li:nth-child(6n+3) .jn-cat-av { background: linear-gradient(135deg,#e0f2fe,#bae6fd); }
.jn-cats > li:nth-child(6n+4) .jn-cat-av { background: linear-gradient(135deg,#dcfce7,#bbf7d0); }
.jn-cats > li:nth-child(6n+5) .jn-cat-av { background: linear-gradient(135deg,#ede9fe,#ddd6fe); }
.jn-cats > li:nth-child(6n+6) .jn-cat-av { background: linear-gradient(135deg,#fff1f2,#fecdd3); }
.jn-cat-text { min-width: 0; }
.jn-cat-name { display: block; font-size: 14px; font-weight: 600; line-height: 1.3; color: #374151; text-wrap: balance; }
.jn-cat-n { display: block; margin-top: 2px; font-size: 12px; line-height: 1.4; color: #6b7280; }
.jn-home-wrap .jn-nowrap { white-space: nowrap; }   /* พรีออเดอร์ has no Thai dictionary entry: the browser cuts it mid-word on a phone (same rule as the Shop tabs) */
@media (min-width: 768px) {
  .jn-home-wrap .jn-cats { gap: 12px; }
  .jn-home-wrap .jn-cats > li { flex: 0 1 auto; }
  .jn-cat-av { width: 48px; height: 48px; font-size: 24px; }
  .jn-cat-name { font-size: 16px; }
  .jn-cat-n { font-size: 14px; }
}
@media (prefers-reduced-motion: reduce) {
  .jn-home-wrap a.jn-cat { transition: none; }
  .jn-home-wrap a.jn-cat:hover, .jn-home-wrap a.jn-cat:focus { transform: none; }
}
/* Blob float animations */
@keyframes jn-home-blob-drift-1 {
  0%, 100% { transform: translate(-50%, -50%) scale(1); }
  50%      { transform: translate(calc(-50% + 16px), calc(-50% - 12px)) scale(1.08); }
}
@keyframes jn-home-blob-drift-2 {
  0%, 100% { transform: translate(50%, 50%) scale(1); }
  50%      { transform: translate(calc(50% - 14px), calc(50% + 10px)) scale(1.1); }
}
.jn-home-blob-1 { animation: jn-home-blob-drift-1 7s ease-in-out infinite; will-change: transform; }
.jn-home-blob-2 { animation: jn-home-blob-drift-2 9s ease-in-out infinite; animation-delay: 2s; will-change: transform; }
/* Cat wiggle animation */
@keyframes jn-wiggle {
  0%, 100% { transform: rotate(0deg); }
  25%       { transform: rotate(-12deg); }
  75%       { transform: rotate(12deg); }
}
.jn-cat-wiggle {
  display: inline-block;
  transform-origin: bottom center;
  animation: jn-wiggle 2.8s ease-in-out infinite;
}
/* Badge text slider — 3 messages + duplicate of first for seamless loop */
@keyframes jn-badge-slide {
  0%,  23% { transform: translateY(0); }
  25%, 48% { transform: translateY(-25%); }
  50%, 73% { transform: translateY(-50%); }
  75%, 98% { transform: translateY(-75%); }
  100%     { transform: translateY(0); }
}
.jn-badge-track {
  display: flex;
  flex-direction: column;
  animation: jn-badge-slide 9s ease-in-out infinite;
}
.jn-badge-item {
  height: 1.35rem;
  line-height: 1.35rem;
  white-space: nowrap;
}
.jn-home-wrap { font-family: 'Prompt', sans-serif; }
.jn-home-wrap h1,
.jn-home-wrap h2 { font-family: 'Mali', sans-serif; }
/* Hero emoji icons, larger than the words beside them. The stats row has a fixed 32px top line so the three labels stay level. */
.jn-ico { display: inline-block; font-size: 1.4em; line-height: 1; vertical-align: -.1em; }
.jn-stat-top { height: 32px; line-height: 32px; }
.jn-stat-ico { height: 32px; font-size: 32px; line-height: 32px; }
/* Claymorphism buttons */
/* Button colours = the login page's .login-btn (auth/shop-login.php): pink → pink → peach gradient, white label, soft pink shadow, lift + light sweep on hover. */
.jn-btn-clay {
  position: relative; overflow: hidden;
  background: linear-gradient(120deg, #F26E96 0%, #FF8FAF 55%, #FFC078 100%);
  color: #fff;
  letter-spacing: .5px;
  box-shadow: 0 12px 26px -6px rgba(242, 110, 150, .5);
  transition: transform .25s ease, box-shadow .25s ease;
}
.jn-btn-clay::before {
  content: ''; position: absolute; inset: 0;
  background: linear-gradient(120deg, transparent 30%, rgba(255,255,255,.35) 50%, transparent 70%);
  transform: translateX(-100%); transition: transform .6s ease;
}
.jn-btn-clay:hover { transform: translateY(-2px); box-shadow: 0 16px 32px -6px rgba(242, 110, 150, .6); }
.jn-btn-clay:hover::before { transform: translateX(100%); }
.jn-btn-clay:active { transform: translateY(0); }
@media (prefers-reduced-motion: reduce) { .jn-btn-clay::before { transition: none; } }
.jn-btn-outline {
  background: #fff;
  color: #D9497A;
  border: 2px solid #fbcfe8;
  box-shadow:
    inset 0 1px 0 rgba(255,255,255,.6),
    0 6px 14px -4px rgba(236,72,153,.18),
    0 2px 6px rgba(236,72,153,.12);
  transition: transform .2s cubic-bezier(.34,1.56,.64,1), box-shadow .2s ease-out, background-color .2s ease, color .2s ease, border-color .2s ease;
}
.jn-btn-outline:hover {
  background: linear-gradient(120deg, #F26E96 0%, #FF8FAF 55%, #FFC078 100%) border-box;   /* border-box: the gradient runs under the 2px border too */
  color: #fff;
  border-color: transparent;
  transform: translateY(-2px);
  box-shadow: 0 16px 32px -6px rgba(242, 110, 150, .6);
}
.jn-btn-outline:active {
  transform: translateY(1px);
  box-shadow: inset 0 2px 6px rgba(219,39,119,.35);
}
/* Astra paints every a:hover / a:focus #ea559d: pink text on the pink clay button (1.38:1 on hover, 1.06:1 on focus). Pin the labels. */
.jn-btn-clay:hover,
.jn-btn-clay:focus,
.jn-btn-clay:active { color: #fff; }
.jn-btn-outline:focus:not(:hover) { color: #D9497A; }
/* Keyboard focus: the shop's lilac ring instead of Astra's thin dotted line */
.jn-home-wrap a:focus-visible { outline: 3px solid #a379e0; outline-offset: 2px; }
/* Hero mascot glow backdrop */
.jn-hero-art-wrap::before {
  content: "";
  position: absolute;
  top: 50%; left: 50%;
  transform: translate(-50%, -50%);
  width: 140%;
  aspect-ratio: 1;
  border-radius: 9999px;
  background: radial-gradient(circle, #fce7f3 0%, #fbcfe8 35%, transparent 70%);
  opacity: .6;
  z-index: -1;
  pointer-events: none;
}
/* Entrance stagger */
@keyframes jn-rise-in {
  from { opacity: 0; transform: translateY(14px); }
  to   { opacity: 1; transform: translateY(0); }
}
.jn-rise-in { animation: jn-rise-in .5s ease-out both; }
.jn-delay-1 { animation-delay: .05s; }
.jn-delay-2 { animation-delay: .1s;  }
.jn-delay-3 { animation-delay: .15s; }
.jn-delay-4 { animation-delay: .2s;  }
.jn-delay-5 { animation-delay: .25s; }
.jn-delay-6 { animation-delay: .3s;  }
.jn-delay-7 { animation-delay: .35s; }
@media (prefers-reduced-motion: reduce) {
  .jn-home-blob-1,
  .jn-home-blob-2,
  .jn-cat-wiggle,
  .jn-rise-in,
  .jn-badge-track {
    animation: none;
  }
}
</style>

<div class="jn-home-wrap w-full min-h-[calc(100vh-80px)] font-sans relative z-10 breakout-desktop">


	<!-- ═══════════════════════════════════════════
	     1. HERO
	══════════════════════════════════════════════ -->
	<section class="relative overflow-hidden">

		<div class="jn-home-top mx-auto max-w-6xl px-6 pt-[180px] pb-16 md:pt-[220px] md:pb-28 lg:pt-[280px] relative" style="z-index:1;">
			<div class="flex flex-col md:flex-row items-center gap-10 md:gap-16">

				<!-- ── Text ── -->
				<div class="flex-1 text-center md:text-left">
					<span class="jn-rise-in jn-delay-1 inline-flex items-center gap-2 text-sm font-semibold px-4 py-1.5 rounded-full mb-5"
					      style="background:#fce7f3; color:#db2777;">
						<span class="jn-ico">🐾</span> ร้านอาหารแมวแสนรัก
					</span>

					<h1 class="jn-rise-in jn-delay-2 text-4xl md:text-6xl font-bold leading-tight mb-5" style="color:#1f2937;">
						ของดีสำหรับ<br>
						<span style="color:#D9497A;">เจ้านายขนฟู</span>
					</h1>

					<p class="jn-rise-in jn-delay-3 text-lg mb-8 max-w-md mx-auto md:mx-0" style="color:#9ca3af;">
						อาหารและขนมคุณภาพดี คัดสรรมาเพื่อแมวที่คุณรัก&nbsp;ส่งตรงถึงบ้าน
					</p>

					<div class="jn-rise-in jn-delay-4 flex flex-wrap gap-3 justify-center md:justify-start">
						<a href="<?php echo esc_url( $shop_url ); ?>"
						   class="jn-btn-clay inline-flex items-center gap-2 font-semibold px-7 py-3 rounded-full">
							ช้อปเลย <span class="jn-ico">🛒</span>
						</a>
						<a href="#jn-categories"
						   class="jn-btn-outline inline-flex items-center gap-2 font-semibold px-7 py-3 rounded-full">
							ดูหมวดหมู่
						</a>
					</div>

					<!-- Stats -->
					<div class="jn-rise-in jn-delay-5 flex gap-6 mt-10 justify-center md:justify-start" style="color:#6b7280;">
						<div class="text-center">
							<div class="jn-stat-top text-2xl font-bold" style="color:#1f2937;">100%</div>
							<div class="text-xs mt-0.5">คุณภาพดี</div>
						</div>
						<div class="w-px" style="background:#e5e7eb;"></div>
						<div class="text-center">
							<div class="jn-stat-ico">🚚</div>
							<div class="text-xs mt-0.5">ส่งทั่วไทย</div>
						</div>
						<div class="w-px" style="background:#e5e7eb;"></div>
						<div class="text-center">
							<div class="jn-stat-ico">❤️</div>
							<div class="text-xs mt-0.5">แมวปลื้ม</div>
						</div>
					</div>
				</div>

				<!-- ── Hero image ── -->
				<div class="flex-1 flex justify-center">
					<div class="relative jn-hero-art-wrap jn-rise-in jn-delay-3">
						<?php if ( has_post_thumbnail() ) : ?>
							<div class="w-64 h-64 md:w-80 md:h-80 rounded-full overflow-hidden"
							     style="box-shadow: 0 25px 60px rgba(236,72,153,.28);">
								<?php the_post_thumbnail( 'large', [ 'class' => 'w-full h-full object-cover', 'alt' => get_the_title() ] ); ?>
							</div>
						<?php else : ?>
							<img src="<?php echo esc_url( get_stylesheet_directory_uri() . '/assets/imgs/cat-hero.gif' ); ?>"
							     alt="แมวน้อย"
							     class="w-52 md:w-64 drop-shadow-2xl jn-cat-wiggle">
						<?php endif; ?>

						<!-- Floating badges -->
						<div class="jn-rise-in jn-delay-6 absolute -top-5 -left-12 flex items-center jn-glass rounded-2xl px-4 py-3">
							<div style="overflow:hidden; height:1.35rem;">
								<div class="jn-badge-track">
									<span class="text-sm font-semibold jn-badge-item" style="color:#374151; height:1.35rem; line-height:1.35rem;"><span class="jn-ico">⭐</span> คัดสรรคุณภาพ</span>
									<span class="text-sm font-semibold jn-badge-item" style="color:#374151; height:1.35rem; line-height:1.35rem;"><span class="jn-ico">🐾</span> ปลอดภัย 100%</span>
									<span class="text-sm font-semibold jn-badge-item" style="color:#374151; height:1.35rem; line-height:1.35rem;"><span class="jn-ico">🚀</span> ส่งเร็ว 1-2 วัน</span>
									<span class="text-sm font-semibold jn-badge-item" style="color:#374151; height:1.35rem; line-height:1.35rem;"><span class="jn-ico">⭐</span> คัดสรรคุณภาพ</span>
								</div>
							</div>
						</div>
						<div class="jn-rise-in jn-delay-7 absolute -bottom-5 -right-12 rounded-2xl px-4 py-3"
						     style="background:linear-gradient(135deg, rgba(236,72,153,.88), rgba(236,72,153,.74) 38%, rgba(236,72,153,.72) 62%, rgba(236,72,153,.84)); -webkit-backdrop-filter:var(--jn-glass-filter); backdrop-filter:var(--jn-glass-filter); box-shadow:inset 1px 1px 1px rgba(255,255,255,.75), inset -1px -1px 1px rgba(255,255,255,.4), inset 0 0 14px rgba(255,255,255,.18), 0 4px 20px rgba(236,72,153,.45);">
							<span class="text-sm font-semibold text-white"><span class="jn-ico">🚚</span> ส่งฟรีทั่วไทย</span>
						</div>
					</div>
				</div>

			</div>
		</div>
	</section>

	<!-- ═══════════════════════════════════════════
	     2. CATEGORIES — compact chips, right under the hero
	══════════════════════════════════════════════ -->
	<?php if ( ! empty( $categories ) ) : ?>
	<section id="jn-categories" class="jn-cats-sec">
		<div class="mx-auto max-w-6xl px-6">

			<div class="jn-rise-in jn-delay-1 text-center jn-cats-head">
				<span class="text-sm font-semibold tracking-widest uppercase" style="color:#D9497A;">หมวดหมู่สินค้า</span>
				<h2 class="jn-cats-title text-3xl font-bold mt-2" style="color:#1f2937;">เลือกช้อปตามใจแมว 🐾</h2>
			</div>

			<nav aria-label="<?php echo esc_attr__( 'หมวดหมู่สินค้า', 'jaonaichan' ); ?>">
				<ul class="jn-cats">
					<?php foreach ( $categories as $i => $cat ) :
						$cat_url = get_term_link( $cat );
						if ( is_wp_error( $cat_url ) ) {
							continue;
						}
						$thumb_id = (int) get_term_meta( $cat->term_id, 'thumbnail_id', true );
						// The browser has no Thai dictionary entry for พรีออเดอร์ and cuts it mid-word on a phone: keep that word whole
						$cat_name = str_replace( 'พรีออเดอร์', '<span class="jn-nowrap">พรีออเดอร์</span>', esc_html( $cat->name ) );
					?>
					<li class="jn-rise-in jn-delay-<?php echo esc_attr( min( $i + 1, 7 ) ); ?>">
						<a class="jn-cat" href="<?php echo esc_url( $cat_url ); ?>">
							<span class="jn-cat-av" aria-hidden="true"><?php
								// the category's picture when it has one (150px square is plenty for a 48px circle), else the cat on a pastel
								echo $thumb_id ? wp_get_attachment_image( $thumb_id, 'thumbnail', false, [ 'alt' => '' ] ) : '🐱';
							?></span>
							<span class="jn-cat-text">
								<span class="jn-cat-name"><?php echo $cat_name; ?></span>
								<span class="jn-cat-n"><?php echo esc_html( number_format( $cat->count ) ); ?> สินค้า</span>
							</span>
						</a>
					</li>
					<?php endforeach; ?>
				</ul>
			</nav>
		</div>
	</section>
	<?php endif; ?>

	<!-- ═══════════════════════════════════════════
	     3. FEATURED PRODUCTS
	══════════════════════════════════════════════ -->
	<?php if ( ! empty( $featured ) ) : ?>
	<section class="py-16">
		<div class="mx-auto max-w-6xl px-6">

			<div class="jn-rise-in jn-delay-1 text-center mb-10">
				<span class="text-sm font-semibold tracking-widest uppercase" style="color:#D9497A;">สินค้าแนะนำ</span>
				<h2 class="text-3xl font-bold mt-2" style="color:#1f2937;">เมนูโปรดของเจ้านาย 🐟</h2>
				<p class="mt-2" style="color:#9ca3af;">คัดมาเฉพาะของที่แมวชอบและดีต่อสุขภาพ</p>
			</div>

			<div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4 md:gap-5">
				<?php foreach ( $featured as $i => $product ) :
					$img_id  = $product->get_image_id();
					$img_src = $img_id
						? wp_get_attachment_image_url( $img_id, 'woocommerce_thumbnail' )
						: wc_placeholder_img_src( 'woocommerce_thumbnail' );
					$on_sale = $product->is_on_sale();
					$rise_delay_class = 'jn-delay-' . min( $i + 1, 7 );
					// The cat button's name says what it does: add to the cart, pick options, or just open the product
					if ( $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock() ) {
						$cat_label = sprintf( __( 'เพิ่ม %s ลงตะกร้า', 'jaonaichan' ), $product->get_name() );
					} elseif ( $product->is_type( 'variable' ) ) {
						$cat_label = sprintf( __( 'เลือกแบบ %s', 'jaonaichan' ), $product->get_name() );
					} else {
						$cat_label = sprintf( __( 'ดู %s', 'jaonaichan' ), $product->get_name() );
					}
				?>
				<article class="jn-rise-in <?php echo esc_attr( $rise_delay_class ); ?> <?php echo esc_attr( jn_pet_class( $product->get_id() ) ); ?> jn-product-card group rounded-[1.5rem] overflow-hidden border transition-all duration-300">
					<!-- Image: a shortcut for mouse and touch; keyboard and screen readers use the title link below -->
					<a href="<?php echo esc_url( $product->get_permalink() ); ?>" class="block" tabindex="-1" aria-hidden="true">
						<div class="jn-pc-photo relative overflow-hidden aspect-square" style="background:#fdf2f8;">
							<img src="<?php echo esc_url( $img_src ); ?>"
							     alt="<?php echo esc_attr( $product->get_name() ); ?>"
							     class="w-full h-full object-cover transition-transform duration-300 group-hover:scale-105"
							     loading="lazy">
							<?php if ( $on_sale ) : ?>
							<span class="absolute top-2 left-2 text-white text-xs font-bold px-2 py-0.5 rounded-lg"
							      style="background:#ec4899;">SALE</span>
							<?php endif; ?>
						</div>
					</a>

					<!-- Info -->
					<div class="jn-pc-info">
						<a href="<?php echo esc_url( $product->get_permalink() ); ?>" class="block">
							<h3 class="text-sm font-semibold leading-snug line-clamp-2 mb-2 transition-colors duration-200"
							    style="color:#374151;"
							    onmouseover="this.style.color='#D9497A'" onmouseout="this.style.color='#374151'">
								<?php echo esc_html( $product->get_name() ); ?>
							</h3>
						</a>
						<div class="flex items-center justify-between gap-2">
							<div class="text-sm font-semibold" style="color:#fb5fab;">
								<?php echo $product->get_price_html(); ?>
							</div>
							<a href="<?php echo esc_url( $product->add_to_cart_url() ); ?>"
							   data-quantity="1"
							   data-product_id="<?php echo esc_attr( $product->get_id() ); ?>"
							   data-product_sku="<?php echo esc_attr( $product->get_sku() ); ?>"
							   class="jn-cat-btn add_to_cart_button ajax_add_to_cart flex-shrink-0 rounded-full flex items-center justify-center transition-all duration-200"
							   aria-label="<?php echo esc_attr( $cat_label ); ?>"
							   rel="nofollow"></a>
						</div>
					</div>
				</article>
				<?php endforeach; ?>
			</div>

			<div class="text-center mt-10">
				<a href="<?php echo esc_url( $shop_url ); ?>"
				   class="jn-btn-outline inline-flex items-center gap-2 font-semibold px-8 py-3 rounded-full">
					ดูสินค้าทั้งหมด →
				</a>
			</div>
		</div>
	</section>
	<?php endif; ?>


	

</div><!-- .jn-home-wrap -->

<?php get_footer(); ?>
