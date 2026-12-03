<?php
/**
 * Template Name: Jaonaichan About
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

get_header();

// Set up global $post so content helpers work
if ( have_posts() ) {
	the_post();
}
?>

<style>
/* Break out of Astra's content container for true full-width sections */
.jn-page-wrap {
	margin-left:  calc(50% - 50vw);
	margin-right: calc(50% - 50vw);
	width: 100vw;
	max-width: 100vw;
	overflow-x: hidden;
}
/* Remove default page padding Astra adds */
.ast-article-single, .entry-content { padding: 0 !important; margin: 0 !important; }
</style>

<style>
/* About: title, story card, three promise cards, then a way to the shop. Mobile first, px on a 4px scale (Astra shrinks rem on small screens). */
.jn-about { max-width: 1152px; margin: 0 auto; padding-left: 16px; padding-right: 16px; padding-bottom: 48px; text-align: center; }
.jn-about p, .jn-about h2, .jn-about ul { margin: 0; }
.jn-about-story { max-width: 720px; margin: 0 auto; padding: 24px; border-radius: 24px; text-align: left; }
.jn-about-story p { color: #4b5563; font-size: 16px; line-height: 1.8; }
.jn-about-story p + p { margin-top: 16px; }
.jn-about h2.jn-about-h2 { margin: 48px 0 24px; color: #1f2937; font-size: 24px; font-weight: 700; line-height: 1.3; }
.jn-about ul.jn-about-promises { display: grid; gap: 16px; padding: 0; list-style: none; }
.jn-about-promises li { display: flex; align-items: flex-start; gap: 16px; margin: 0; padding: 20px; border-radius: 24px; color: #4b5563; font-size: 16px; line-height: 1.6; text-align: left; }
.jn-about-check { flex: none; display: flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 50%; background: #ec4899; color: #fff; font-weight: 700; }
.jn-about a.jn-about-cta { display: inline-flex; align-items: center; justify-content: center; min-height: 48px; margin-top: 32px; padding: 0 32px; border-radius: 999px; background: linear-gradient(120deg, #F26E96 0%, #FF8FAF 55%, #FFC078 100%); box-shadow: 0 12px 26px -6px rgba(242, 110, 150, .5); color: #fff; font-weight: 600; text-decoration: none; transition: transform .25s ease, box-shadow .25s ease; }   /* login button's look */
.jn-about a.jn-about-cta:hover { transform: translateY(-2px); box-shadow: 0 16px 32px -6px rgba(242, 110, 150, .6); color: #fff; }
.jn-about a.jn-about-cta:focus-visible { outline: 3px solid #a379e0; outline-offset: 2px; }
@media (min-width: 768px) {
  .jn-about { padding-left: 48px; padding-right: 48px; }
  .jn-about-story { padding: 40px; }
  .jn-about-story p { font-size: 18px; }
  .jn-about ul.jn-about-promises { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 24px; }
  .jn-about-promises li { flex-direction: column; align-items: center; padding: 32px 24px; text-align: center; }
}
@media (prefers-reduced-motion: reduce) { .jn-about a.jn-about-cta { transition: none; } .jn-about a.jn-about-cta:hover { transform: none; } }
</style>

<div class="jn-page-wrap w-full min-h-[calc(100vh-80px)] font-sans relative z-10 breakout-desktop">

  <section class="relative overflow-hidden jn-page-top">
    <div class="jn-about relative" style="z-index:1;">
      <span class="inline-flex items-center gap-2 text-sm font-semibold px-4 py-1.5 rounded-full mb-4" style="background:#fce7f3; color:#db2777;">
        เกี่ยวกับเรา 🐈
      </span>
      <h1 class="text-4xl md:text-5xl font-bold leading-tight mb-8" style="color:#1f2937;">
        เรื่องราวของ <span style="color:#D9497A;">Jaonaichan</span>
      </h1>

      <div class="jn-about-story jn-glass">
        <p>
          จุดเริ่มต้นของเรามาจากความรักที่มีต่อน้องแมว เราเชื่อว่า <strong>"เจ้านาย"</strong> ทุกตัวสมควรได้รับสิ่งที่ดีที่สุด ไม่ว่าจะเป็นอาหารที่คัดสรรมาอย่างดี ของเล่นที่ปลอดภัย หรือของใช้ที่ตอบโจทย์พฤติกรรมตามธรรมชาติของพวกเขา
        </p>
        <p>
          <strong>Jaonaichan (เจ้านายฉัน)</strong> ถือกำเนิดขึ้นด้วยความตั้งใจที่จะเป็นแหล่งรวมสินค้าคุณภาพที่ทาสแมวสามารถไว้วางใจได้ เราทดลองและเลือกสรรสินค้าทุกชิ้นด้วยตัวเอง เพื่อให้แน่ใจว่าสินค้าทุกชิ้นจะสร้างความสุขและสุขภาพที่ดีให้กับเจ้านายของคุณ
        </p>
      </div>

      <h2 class="jn-about-h2">คำมั่นสัญญาของเรา ❤️</h2>
      <ul class="jn-about-promises">
        <li class="jn-glass"><span class="jn-about-check" aria-hidden="true">✓</span><span>คัดสรรเฉพาะสินค้าคุณภาพ ปลอดภัยต่อสุขภาพแมว 100%</span></li>
        <li class="jn-glass"><span class="jn-about-check" aria-hidden="true">✓</span><span>บริการด้วยใจ ใส่ใจทุกรายละเอียดของลูกค้าเหมือนเป็นครอบครัวเดียวกัน</span></li>
        <li class="jn-glass"><span class="jn-about-check" aria-hidden="true">✓</span><span>จัดส่งรวดเร็ว ทันใจ เพื่อให้เจ้านายของคุณไม่ต้องรอนาน</span></li>
      </ul>

      <a class="jn-about-cta" href="<?php echo esc_url( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' ) ); ?>">ไปเลือกสินค้า</a>

      <!-- WordPress Editor Content (if any) -->
      <!-- <div class="mt-10 text-left"> -->
        <!-- <?php the_content(); ?> -->
      <!-- </div> -->

    </div>
  </section>
</div>

<?php get_footer(); ?>
