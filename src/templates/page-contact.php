<?php
/**
 * Template Name: Jaonaichan Contact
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

.jn-contact-card {
    transition: all 0.3s ease;
}
.jn-contact-card:hover {
    transform: translateY(-5px);
    box-shadow: var(--jn-glass-shadow-hover);
}
/* cards are columns so the three bottom pills sit on one line, however long each description is */
.jn-contact-card { display: flex; flex-direction: column; align-items: center; }
.jn-contact-icon { display: flex; align-items: center; justify-content: center; width: 64px; height: 64px; margin-bottom: 20px; border-radius: 50%; }
.jn-contact-icon svg { width: 28px; height: 28px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
.jn-contact-pill { margin-top: auto; padding: 8px 20px; border-radius: 999px; background: #fce7f3; color: #D9497A; font-size: 14px; font-weight: 600; }
/* above Astra's heading and paragraph rules, which also cancel Tailwind's mx-auto */
.jn-page-wrap h1.jn-contact-title { line-height: 1.25; }
.jn-page-wrap p.jn-contact-lead { margin-left: auto; margin-right: auto; }
</style>

<div class="jn-page-wrap w-full min-h-[calc(100vh-80px)] font-sans relative z-10 breakout-desktop">

  <section class="relative overflow-hidden jn-page-top pb-16 md:pb-20">
    <div class="mx-auto max-w-5xl px-6 relative" style="z-index:1;">
      <div class="text-center mb-16">
        <span class="inline-flex items-center gap-2 text-sm font-semibold px-4 py-1.5 rounded-full mb-5" style="background:#fce7f3; color:#db2777;">
          ติดต่อเรา 💌
        </span>
        <h1 class="jn-contact-title text-4xl md:text-5xl font-bold leading-tight mb-4" style="color:#1f2937;">
          พร้อมให้บริการ<br>
          <span style="color:#D9497A;">ทาสแมวทุกคน</span>
        </h1>
        <p class="jn-contact-lead text-lg max-w-md mx-auto" style="color:#6b7280; text-align: center !important;">
          มีคำถาม ข้อสงสัย หรือต้องการคำแนะนำในการเลือกซื้อสินค้า? ทักหาเราได้เลย!
        </p>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 md:gap-8">
        
        <!-- Line OA -->
        <a href="https://line.me/R/ti/p/@jaonaichan" target="_blank" rel="noopener" class="jn-contact-card rounded-[2rem] p-8 text-center block relative overflow-hidden group jn-glass">
          <div class="absolute inset-0 bg-gradient-to-br from-[#00B900]/10 to-transparent opacity-0 group-hover:opacity-100 transition-opacity duration-300"></div>
          <div class="jn-contact-icon relative z-10" style="background:#e0f7e0; color:#00B900;" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 9.6 9.6 0 0 1-3-.5L4 21l1.4-3.7A8 8 0 0 1 3 11.5 8.7 8.7 0 0 1 12 3a8.7 8.7 0 0 1 9 8.5z"/><path d="M8 11.5h.01M12 11.5h.01M16 11.5h.01"/></svg>
          </div>
          <h3 class="text-xl font-bold mb-2 relative z-10" style="color:#1f2937;">LINE Official</h3>
          <p class="mb-5 text-sm relative z-10" style="color:#6b7280;">ทักแชทสอบถาม ปรึกษา สั่งซื้อได้ตลอด</p>
          <span class="jn-contact-pill relative z-10">@jaonaichan</span>
        </a>

        <!-- Facebook -->
        <a href="https://facebook.com/jaonaichan" target="_blank" rel="noopener" class="jn-contact-card rounded-[2rem] p-8 text-center block relative overflow-hidden group jn-glass">
          <div class="absolute inset-0 bg-gradient-to-br from-[#1877F2]/10 to-transparent opacity-0 group-hover:opacity-100 transition-opacity duration-300"></div>
          <div class="jn-contact-icon relative z-10" style="background:#e0edff; color:#1877F2;" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/></svg>
          </div>
          <h3 class="text-xl font-bold mb-2 relative z-10" style="color:#1f2937;">Facebook</h3>
          <p class="mb-5 text-sm relative z-10" style="color:#6b7280;">ติดตามโปรโมชั่นและอัพเดทใหม่ๆ</p>
          <span class="jn-contact-pill relative z-10">Jaonaichan</span>
        </a>

        <!-- Phone / Email -->
        <div class="jn-contact-card rounded-[2rem] p-8 text-center block md:col-span-2 lg:col-span-1 relative overflow-hidden jn-glass">
          <div class="jn-contact-icon relative z-10" style="background:#fce7f3; color:#D9497A;" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>
          </div>
          <h3 class="text-xl font-bold mb-2 relative z-10" style="color:#1f2937;">เบอร์ติดต่อ</h3>
          <p class="mb-5 text-sm relative z-10" style="color:#6b7280;">จันทร์ - เสาร์ (09:00 - 18:00)</p>
          <span class="jn-contact-pill relative z-10">080-XXX-XXXX</span>
        </div>

      </div>
      
      <!-- WordPress Editor Content (if any) -->
      <!-- <div class="mt-12"> -->
        <!-- <?php the_content(); ?> -->
      <!-- </div> -->

      <!-- FAQ / Note -->
      <div class="mt-16 text-center">
        <p class="text-sm" style="color:#6b7280; text-align: center !important;">
          * หากตอบกลับล่าช้า แอดมินอาจกำลังให้อาหารเจ้านายอยู่ ต้องขออภัยด้วยนะคะ 🙏
        </p>
      </div>

    </div>
  </section>
</div>

<?php get_footer(); ?>
