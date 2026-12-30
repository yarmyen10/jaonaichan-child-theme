<?php
/**
 * Held pieces of an earlier order on this order's Bill 2, a row per part: $line2 = the line as Bill2_Carry keeps it. On thank-you.php, after the order's own items.
 */
defined( 'ABSPATH' ) || exit;

$product2 = wc_get_product( $line2['variation'] ?: $line2['product'] );
$img2     = $product2 ? wp_get_attachment_image_url( $product2->get_image_id(), 'thumbnail' ) : '';
$pieces2  = $line2['ship'] + $line2['hold'] + $line2['refund'];
foreach ( [ 'ship' => 'jn-line-carry', 'hold' => 'jn-line-hold', 'refund' => 'jn-line-refund' ] as $part2 => $class2 ) :
  if ( ! $line2[ $part2 ] ) continue;
  $paid2 = Bill2_Carry::fees_paid( $line2, $part2 );
  $some2 = $paid2 && $paid2 < $line2[ $part2 ] ? " ×$paid2" : '';   // not all of them
?>
                      <tr class="<?= $class2 ?>">
                        <td>
                          <div class="flex items-center gap-2">
                            <?php if ( $img2 ) : ?><img src="<?= esc_url( $img2 ) ?>" alt="" class="w-14 h-14 shrink-0 object-cover rounded-lg border border-gray-200" /><?php endif; ?>
                            <div class="min-w-0">
                              <span class="jn-line-tag"><?= match ( $part2 ) {
                                'ship'   => '🟢 จัดส่งเพิ่มเติม · จากรอบ ' . esc_html( $line2['from'] ),
                                'hold'   => '🟠 ค้างจัดส่ง · ติดด่าน',
                                'refund' => '🔴 ' . esc_html( Bill2_API::REASONS[ $line2['reason'] ] ?? Bill2_API::REASONS['out'] ) . ' · คืนเงิน',
                              } ?></span>
                              <?php if ( $paid2 ) : ?><span class="jn-line-tag">เก็บค่าส่งแล้ว<?= $some2 ?></span><?php endif; ?>
                              <p class="text-sm font-medium text-gray-900 !mb-0 leading-snug"><?= esc_html( $line2['name'] ) ?></p>
                              <?php if ( ! in_array( $line2['option'], [ '', '-' ], true ) ) : ?><p class="text-xs text-gray-400 !mb-0"><?= esc_html( $line2['option'] ) ?></p><?php endif; ?>
                              <p class="text-xs text-gray-400 !mb-0">จากคำสั่งซื้อ <?= esc_html( Orders_List_API::order_no( $line2['order'] ) ) ?></p>
                            </div>
                          </div>
                        </td>
                        <td class="jn-center" data-label="จำนวน">×<?= (int) $line2[ $part2 ] ?></td>
                        <td data-label="ราคาสินค้า">฿<?= number_format( $line2['goods'] * $line2[ $part2 ] / $pieces2, 2 ) ?></td>
                        <?php if ( $part2 === 'hold' ) : ?>
                        <td colspan="4" class="jn-line-note"><?= $paid2 && ! $some2 ? 'ไม่เก็บค่าส่งซ้ำ' : 'ยังไม่เก็บค่าส่งและค่านำเข้า' ?></td>
                        <?php elseif ( $part2 === 'refund' ) : ?>
                        <td colspan="4" class="jn-line-note"><span>คืนเงิน <b>−฿<?= number_format( $line2['price'] * $line2['refund'], 2 ) ?></b></span></td>
                        <?php else : foreach ( [ 'Extra Items' => 'extraItems', 'Extra Shipping Fee' => 'extraShipping', 'ค่าส่งจีน' => 'china', 'ค่านำเข้า' => 'import' ] as $label2 => $f2 ) : ?>
                        <td data-label="<?= $label2 ?>"<?= $line2[ $f2 ] == 0 ? ' class="jn-money-zero"' : '' ?>>฿<?= number_format( $line2[ $f2 ], 2 ) ?></td>
                        <?php endforeach; endif; ?>
                      </tr>
<?php endforeach; ?>
