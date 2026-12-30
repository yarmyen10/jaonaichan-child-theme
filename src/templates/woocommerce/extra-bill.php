<?php
/**
 * One extra Thai bill on thank-you.php: $order, $n = its number, $b = the bill (Extra_Bill_API). What ships carries the fees, refunded pieces only say so; pieces that are still held are told by Bill 2.
 */
defined( 'ABSPATH' ) || exit;

$sum     = static fn( string $f ) => array_sum( array_column( $b['lines'], $f ) );
$amount  = (float) $b['amount'];
$no_pay  = $b['status'] === Bill2_API::NO_PAYMENT;
$refund  = array_sum( array_map( static fn( $l ) => $l['price'] * $l['refund'], $b['lines'] ) );
$money   = static fn( string $label, float $v ) => printf( '<td data-label="%s"%s>฿%s</td>', esc_attr( $label ), $v == 0 ? ' class="jn-money-zero"' : '', number_format( $v, 2 ) );
$state   = "extras[$n]";
[ $dot, $box, $says ] = match ( $b['status'] ) {
    'paid'                => [ 'bg-emerald-500', 'bg-emerald-50 text-emerald-800', 'ชำระเงินแล้ว' ],
    Bill2_API::NO_PAYMENT => [ 'bg-emerald-500', 'bg-emerald-50 text-emerald-800', 'ไม่ต้องชำระเงิน' ],
    'submitted'           => [ 'bg-blue-400', 'bg-blue-50 text-blue-800', 'รอเจ้าหน้าที่ตรวจสอบ' ],
    default               => [ 'bg-amber-400', 'bg-amber-50 text-amber-800', 'รอการชำระเงิน (รบกวนชำระบิลภายใน 24 ชั่วโมง)' ],
};
?>
    <div x-show="activeTab === <?= $n ?>" class="jn-extra-bill" data-extra="<?= $n ?>" style="display: none;">
      <div class="flex items-center gap-2 px-4 py-2.5 <?= $box ?> text-sm rounded-lg mb-4"<?= $b['status'] === 'pending' ? " x-show=\"!$state.submitted\"" : '' ?>>
        <span class="inline-block w-2 h-2 rounded-full <?= $dot ?>"></span>
        <?= $says ?>
      </div>
      <?php if ( $b['status'] === 'pending' ) : ?>
      <div x-show="<?= $state ?>.submitted" style="display: none;" class="flex items-center gap-2 px-4 py-2.5 bg-blue-50 text-blue-800 text-sm rounded-lg mb-4">
        <span class="inline-block w-2 h-2 rounded-full bg-blue-400"></span>
        รอเจ้าหน้าที่ตรวจสอบ
      </div>
      <?php endif; ?>

      <p class="text-base font-medium text-gray-900 mb-3"><?= esc_html( Extra_Bill_API::name( $b ) ) ?></p>
      <?php if ( $b['lines'] ) : ?>
      <div class="jn-bill2-table-wrap">
        <table class="jn-bill2-table">
          <thead>
            <tr><th>สินค้า</th><th class="jn-center">จำนวน</th><th>ราคาสินค้า</th><th>Extra Items</th><th>Extra Shipping Fee</th><th>ค่าส่งจีน</th><th>ค่านำเข้า</th></tr>
          </thead>
          <tbody>
          <?php foreach ( $order->get_items() as $id => $item ) :
            $line = $b['lines'][ $id ] ?? null;
            foreach ( $line ? [ 'ship', 'refund' ] : [] as $part ) :
              if ( ! $line[ $part ] ) continue;
              $product = $item->get_product();
              $img     = $product ? wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) : '';
          ?>
            <tr<?= $part === 'refund' ? ' class="jn-line-refund"' : '' ?>>
              <td>
                <div class="flex items-center gap-2">
                  <?php if ( $img ) : ?><img src="<?= esc_url( $img ) ?>" alt="" class="w-14 h-14 shrink-0 object-cover rounded-lg border border-gray-200" /><?php endif; ?>
                  <div class="min-w-0">
                    <span class="jn-line-tag"><?= $part === 'ship' ? '🟢 จัดส่งเพิ่มเติม · จากรอบ ' . esc_html( $b['from'] ) : '🔴 ' . esc_html( Bill2_API::REASONS[ $line['reason'] ] ?? Bill2_API::REASONS['out'] ) . ' · คืนเงิน' ?></span>
                    <?php if ( $paid = Bill2_Carry::fees_paid( $line, $part ) ) : ?><span class="jn-line-tag">เก็บค่าส่งแล้ว<?= $paid < $line[ $part ] ? " ×$paid" : '' ?></span><?php endif; ?>
                    <p class="text-sm font-medium text-gray-900 !mb-0 leading-snug"><?= esc_html( $item->get_name() ) ?></p>
                    <?php foreach ( $item->get_formatted_meta_data() as $meta ) : ?>
                    <p class="text-xs text-gray-400 !mb-0"><?= esc_html( $meta->display_key ) ?>: <?= wp_strip_all_tags( $meta->display_value ) ?></p>
                    <?php endforeach; ?>
                  </div>
                </div>
              </td>
              <td class="jn-center" data-label="จำนวน">×<?= (int) $line[ $part ] ?></td>
              <?php $money( 'ราคาสินค้า', round( (float) $item->get_total() * $line[ $part ] / max( 1, $item->get_quantity() ), 2 ) ); ?>
              <?php if ( $part === 'refund' ) : ?>
              <td colspan="4" class="jn-line-note"><span>คืนเงิน <b>−฿<?= number_format( $line['price'] * $line['refund'], 2 ) ?></b></span></td>
              <?php else :
                foreach ( [ 'Extra Items' => 'extraItems', 'Extra Shipping Fee' => 'extraShipping', 'ค่าส่งจีน' => 'china', 'ค่านำเข้า' => 'import' ] as $label => $f ) $money( $label, (float) $line[ $f ] );
              endif; ?>
            </tr>
          <?php endforeach; endforeach;
            $later = false;   // such a bill always ships something
            foreach ( $b['gifts'] ?? [] as $gift ) include get_stylesheet_directory() . '/src/templates/woocommerce/gift-line.php';
          ?>
          </tbody>
        </table>
      </div>
      <?php if ( $sum( 'hold' ) ) : ?>
      <p class="text-sm text-gray-500 mt-3">🟠 ยังค้างจัดส่งอีก <?= (int) $sum( 'hold' ) ?> ชิ้น ร้านจะออกบิลให้เมื่อสินค้ามาถึงค่ะ</p>
      <?php endif; ?>
      <?php endif; ?>

      <div class="border-t border-gray-200 mt-4 pt-3 mb-6">
        <?php foreach ( [ 'Extra Items' => $sum( 'extraItems' ), 'Extra Shipping' => $sum( 'extraShipping' ), 'รวมค่าส่งจีน' => $sum( 'china' ), 'รวมค่านำเข้า' => $sum( 'import' ), 'คืนเงินค่าสินค้า' => -$refund ] as $label => $v ) : if ( $v == 0 ) continue; ?>
        <div class="jn-summary-row"><span><?= $label ?></span><span class="jn-val"><?= $v < 0 ? '−' : '' ?>฿<?= number_format( abs( $v ), 2 ) ?></span></div>
        <?php endforeach; ?>
        <div class="jn-total-bar">
          <span class="jn-label"><?= $amount < 0 ? 'ยอดที่ร้านต้องคืนให้คุณ' : 'รวมทั้งหมด' ?></span>
          <span class="jn-val">฿<?= number_format( abs( $amount ), 2 ) ?></span>
        </div>
      </div>

      <?php if ( $no_pay ) : ?>
      <div class="jn-nopay<?= $amount < 0 ? ' jn-owed' : '' ?>">
        <?php if ( $amount < 0 ) : ?>
        ร้านจะโอนคืนให้คุณ<b>฿<?= number_format( -$amount, 2 ) ?></b>
        <?= $sum( 'ship' ) ? 'สินค้าที่ส่งรอบนี้ ร้านเตรียมจัดส่งให้เลย ไม่ต้องรอเงินคืน<br>' : '' ?>แอดมินจะติดต่อเพื่อโอนเงินคืนค่ะ
        <?php else : ?>
        <b>ไม่มียอดที่ต้องชำระ</b><?= $sum( 'ship' ) ? 'ร้านกำลังเตรียมจัดส่งให้แล้วค่ะ' : '' ?>
        <?php endif; ?>
      </div>
      <?php else :
        $pay_n = $n;
        $pay   = array_map( static fn( $k ) => "$state.$k", [ 'paid' => 'paid', 'submitted' => 'submitted', 'preview' => 'preview', 'view' => 'view', 'verify' => 'verify' ] ) + [ 'pay' => "payExtra($n)" ];
        include get_stylesheet_directory() . '/src/templates/woocommerce/thai-bill-pay.php';
      endif; ?>
    </div>
