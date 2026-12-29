<?php
/**
 * A gift on a Thai bill: $gift = { reason (its name), qty, order? (the earlier order that gave it) }, $later = this bill ships nothing, so it waits. On thank-you.php and extra-bill.php.
 */
defined( 'ABSPATH' ) || exit;
?>
                      <tr class="jn-line-gift">
                        <td>
                          <span class="jn-line-tag">🟣 ผู้โชคดีสุ่มรางวัล</span>
                          <p class="text-sm font-medium text-gray-900 !mb-0 leading-snug"><?= esc_html( $gift['reason'] ) ?></p>
                          <?php if ( isset( $gift['order'] ) ) : ?><p class="text-xs text-gray-400 !mb-0">จากคำสั่งซื้อ <?= esc_html( Orders_List_API::order_no( $gift['order'] ) ) ?></p><?php endif; ?>
                        </td>
                        <td class="jn-center" data-label="จำนวน">×<?= (int) $gift['qty'] ?></td>
                        <td data-label="ราคาสินค้า" class="jn-money-zero">–</td>
                        <td colspan="4" class="jn-line-note"><?= $later ? 'ฟรี · ส่งพร้อมของรอบหน้า' : 'ฟรี' ?></td>
                      </tr>
