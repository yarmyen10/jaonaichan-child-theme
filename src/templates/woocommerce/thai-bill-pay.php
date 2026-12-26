<?php
/**
 * QR + slip upload of one Thai bill on thank-you.php (Bill 2 and every extra Thai bill): $order, $amount, $pay_n = the bill number, $pay = the Alpine expressions that hold its state.
 */
defined( 'ABSPATH' ) || exit;
?>
            <!-- {{-- QR + Upload --}} -->
            <div class="flex flex-col gap-4">
              <!-- {{-- QR Code --}} -->
              <div class="flex flex-col items-center gap-3">
                <div class="relative w-full max-w-[240px]">
                  <?php
                      // เหมือนบิล 1 — ส่ง snapshot ของออเดอร์เข้าไป ไม่คำนวณเอง
                      $qr = [ 'mode' => 'phone', 'target' => '', 'url' => '' ];
                      if ( function_exists( 'jaipay_qr' ) ) {
                          $qr = jaipay_qr( $amount, [
                              'mode'     => $order ? (string) $order->get_meta('_qr_mode',   true) : '',
                              'target'   => $order ? (string) $order->get_meta('_qr_target', true) : '',
                              'order_id' => (string) ( $order ? $order->get_id() : '' ),
                          ] );
                      }
                      $qr_url       = $qr['url'];
                      $qr_mode_snap = $qr['mode'];
                      $qr_target    = $qr['target'];
                  ?>
                  <div class="rounded-xl overflow-hidden jn-glass">
                      <!-- Thai QR logo header -->
                      <div class="flex items-center justify-center px-4 py-3" style="background-color:#0d3b6e">
                          <img src="<?= get_stylesheet_directory_uri() . '/assets/imgs/thai-qr-logo-white.svg' ?>"
                               alt="Thai QR Payment" class="h-9 w-auto object-contain" />
                      </div>
                      <!-- QR code -->
                      <div class="p-2" style="position:relative; background:#fff">
                          <img src="<?= esc_url($qr_url) ?>" alt="QR" class="w-full object-contain" />
                          <div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none">
                              <div style="background:#fff;border-radius:6px;padding:4px;box-shadow:0 1px 3px rgba(0,0,0,.15)">
                                  <img src="<?= get_stylesheet_directory_uri() . '/assets/imgs/kbank-logo.svg' ?>" alt="KBank" style="width:20px;height:auto;display:block" />
                              </div>
                          </div>
                      </div>
                  </div>

                  <!-- Watermark ชำระแล้ว (Pinned Note) -->
                  <div
                      x-show="<?= $pay['paid'] ?>"
                      class="absolute inset-0 flex items-center justify-center z-10 bg-white/40 backdrop-blur-[3px] rounded-xl"
                  >
                      <div class="relative rotate-[4deg] bg-gradient-to-br from-yellow-50 to-amber-100 px-6 py-4 shadow-[2px_4px_16px_rgba(0,0,0,0.15)] border border-amber-200 transform hover:scale-105 transition-transform duration-300">
                          <!-- Red Push Pin -->
                          <div class="absolute -top-2 left-1/2 -translate-x-1/2 w-4 h-4 rounded-full bg-red-500 shadow-[inset_-2px_-2px_4px_rgba(0,0,0,0.3),_1px_2px_4px_rgba(0,0,0,0.4)] z-20">
                              <div class="absolute top-[2px] left-[3px] w-1.5 h-1.5 rounded-full bg-white/60"></div>
                          </div>
                          
                          <!-- Text Content -->
                          <div class="text-center mt-1 border-2 border-dashed border-emerald-500/30 p-2 rounded">
                              <p class="text-emerald-600 font-extrabold text-2xl tracking-widest drop-shadow-sm mb-0">ชำระแล้ว</p>
                              <p class="text-emerald-600/80 font-bold text-sm tracking-[0.3em] mb-0">PAID</p>
                          </div>
                      </div>
                  </div>
                </div>
                <span class="text-lg font-medium text-gray-900">
                    ฿<?= number_format($amount, 2) ?>
                </span>
                <span class="text-xs text-gray-400">
                    <?= esc_html($qr_target) ?>
                </span>
              </div>

              <!-- {{-- Upload --}} -->
              <div class="flex flex-col gap-3">

                <input type="file" class="hidden" accept="image/*" x-ref="file<?= $pay_n ?>" @change="handleFile($event, <?= $pay_n ?>)">

                <div
                  @click="(<?= $pay['preview'] ?> || <?= $pay['view'] ?>) ? openSlip(<?= $pay['preview'] ?> || <?= $pay['view'] ?>) : $refs.file<?= $pay_n ?>.click()"
                  class="relative border-[2.5px] border-dashed border-gray-300 rounded-lg overflow-hidden cursor-pointer hover:bg-gray-50 transition-colors group"
                  style="height: 140px;"
                >
                  <template x-if="!<?= $pay['preview'] ?> && !<?= $pay['view'] ?>">
                    <div class="flex flex-col items-center justify-center h-full gap-2 opacity-70 group-hover:opacity-100 transition-opacity">
                      <svg class="w-6 h-6 text-gray-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5m-13.5-9L12 3m0 0l4.5 4.5M12 3v13.5"/>
                      </svg>
                      <p class="text-sm text-gray-500 font-medium">แนบสลิปโอนเงิน</p>
                    </div>
                  </template>

                  <template x-if="<?= $pay['preview'] ?> || <?= $pay['view'] ?>">
                    <div class="relative w-full h-full">
                      <img :src="<?= $pay['preview'] ?> || <?= $pay['view'] ?>" class="w-full h-full object-cover" />
                      
                      <template x-if="!<?= $pay['preview'] ?> && <?= $pay['view'] ?>">
                        <div>
                          <!-- Badge: รอตรวจสอบ (submitted for manual review) -->
                          <div x-show="<?= $pay['submitted'] ?> && <?= $pay['verify'] ?> === false" class="absolute top-2 right-2 bg-blue-400 text-white text-xs px-2 py-1 rounded-full shadow-sm">
                            🕐 รอตรวจ
                          </div>
                          <!-- Badge: ตรวจสอบ (SlipOK rejected) -->
                          <div x-show="!<?= $pay['submitted'] ?> && <?= $pay['verify'] ?> === false" class="absolute top-2 right-2 bg-amber-400 text-white text-xs px-2 py-1 rounded-full shadow-sm">
                            ⚠︎ ตรวจสอบ
                          </div>
                          <!-- Badge: ชำระแล้ว -->
                          <div x-show="<?= $pay['verify'] ?> !== false" class="absolute top-2 right-2 bg-emerald-500 text-white text-xs px-2 py-1 rounded-full shadow-sm">
                            ✓ ชำระแล้ว
                          </div>
                        </div>
                      </template>

                      <!-- คลิกเพื่อขยาย (Hover Overlay) -->
                      <div class="absolute inset-0 flex items-center justify-center bg-black/0 group-hover:bg-black/30 transition-colors duration-300">
                        <svg class="w-8 h-8 text-white opacity-0 group-hover:opacity-100 transition-opacity duration-300 drop-shadow-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                          <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v3m0 0v3m0-3h3m-3 0H7"/>
                        </svg>
                      </div>
                    </div>
                  </template>
                </div>

                <!-- ปุ่ม -->
                <template x-if="!<?= $pay['paid'] ?> && !<?= $pay['submitted'] ?>">
                    <div class="flex flex-col gap-2">
                        <button @click="$refs.file<?= $pay_n ?>.click()"
                                class="w-full py-2.5 text-sm text-white font-medium transition-all duration-300 hover:-translate-y-0.5"
                                style="background: linear-gradient(120deg, #F26E96 0%, #FF8FAF 55%, #FFC078 100%); border: 0; box-shadow: 0 12px 26px -6px rgba(242, 110, 150, .5);">
                            <span x-text="<?= $pay['preview'] ?> ? 'เปลี่ยนรูป' : 'เลือกไฟล์'"></span>
                        </button>
                        <button
                            @click="<?= $pay['pay'] ?>"
                            :disabled="!<?= $pay['preview'] ?>"
                            :class="<?= $pay['preview'] ?> ? '!text-white hover:-translate-y-0.5' : '!bg-gray-200 !text-gray-400 cursor-not-allowed'"
                            :style="<?= $pay['preview'] ?> ? 'background: linear-gradient(120deg, #F26E96 0%, #FF8FAF 55%, #FFC078 100%); box-shadow: 0 12px 26px -6px rgba(242, 110, 150, .5);' : 'background-image: none; box-shadow: none;'"
                            class="w-full py-3 text-sm font-bold rounded-xl transition-all duration-300"
                        >
                            ยืนยันการชำระเงิน
                        </button>
                    </div>
                </template>

                <!-- รอตรวจสอบ — ดูสลิปได้ -->
                <template x-if="<?= $pay['submitted'] ?> && !<?= $pay['paid'] ?>">
                    <button @click="<?= $pay['view'] ?> && openSlip(<?= $pay['view'] ?>)"
                            class="w-full py-2 text-sm bg-blue-50 border border-blue-200 rounded-lg text-blue-700">
                        🕐 รอตรวจสอบ — ดูสลิปที่แนบ
                    </button>
                </template>

                <!-- ชำระแล้ว — ดูสลิปได้ -->
                <template x-if="<?= $pay['paid'] ?>">
                    <button @click="<?= $pay['view'] ?> && openSlip(<?= $pay['view'] ?>)"
                            class="w-full py-2 text-sm bg-emerald-50 border border-emerald-200 rounded-lg text-emerald-700">
                        🧾 ดูสลิปที่แนบ
                    </button>
                </template>

              </div>

            </div>
