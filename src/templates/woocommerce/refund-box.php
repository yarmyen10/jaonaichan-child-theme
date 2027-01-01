<?php
/**
 * What the shop pays back to the customer, on thank-you.php: $order. What waits, with the form for the account it goes to, and what was transferred.
 * Styles and script are in here, so the box works on any page of the customer. Refunds_API::for_customer() has only the last 4 digits of the account number; the form never shows more.
 */
defined( 'ABSPATH' ) || exit;

$rf_all = Refunds_API::for_customer( $order );
if ( ! $rf_all ) return;
$rf_done = array_filter( $rf_all, static fn( $i ) => $i['done'] );
$rf_due  = array_diff_key( $rf_all, $rf_done );
$rf_to   = $rf_due[0]['account'] ?? null;   // one account for all that waits
$rf_form = $rf_due && $order->get_customer_id() && $order->get_customer_id() === get_current_user_id();   // not for an admin who looks at the page
$rf_baht = static fn( array $items ) => '฿' . number_format( array_sum( array_column( $items, 'amount' ) ), 2 );
$rf_into = static fn( ?array $a ) => $a ? esc_html( $a['bank'] . ( $a['last4'] === '' ? '' : ' •••' . $a['last4'] ) ) : '';
?>
<style>
  /* sizes and colours of the prototype (.cbox .rfbox .rfform .rferr .cta .whynot) */
  .jn-refund { margin-bottom: 32px; padding: 20px 16px; border: 1px solid rgba(255,255,255,.85); border-radius: 28px; background: rgba(255,255,255,.9); box-shadow: 0 20px 50px rgba(150,110,100,.08); color: #4A3B47; scroll-margin-top: 16px; }
  .jn-refund, .jn-refund * { box-sizing: border-box; }   /* the theme's "inherit" does not get past <details> */
  .jn-refund h2 { margin: 0 0 16px; font-size: clamp(21px,2.6vw,25px); font-weight: 700; line-height: 1.35; color: inherit; }
  .jn-rf-box { padding: 20px 24px; margin-bottom: 18px; border: 2px solid #F2A9BA; border-radius: 22px; background: #FFF0F3; color: #8A2344; text-align: center; font-size: 17px; overflow-wrap: anywhere; }
  .jn-rf-box > b { display: block; font-size: 32px; line-height: 1.35; }
  .jn-rf-box ul { list-style: none; margin: 4px 0 0; padding: 0; font-size: 16px; }
  .jn-rf-box.ok { border-color: #A9D6B1; background: #D9EEDB; color: #24512F; }
  .jn-rf-box.ok > b { font-size: 24px; }
  .jn-rf-form { display: grid; gap: 14px; margin: 0; }
  .jn-rf-form label { font-size: 17px; font-weight: 600; }
  .jn-rf-form input, .jn-rf-form select { display: block; width: 100%; height: 54px; margin-top: 6px; padding: 0 14px; border: 2px solid #E9D3DC; border-radius: 16px; background-color: #fff; color: inherit; font: inherit; font-weight: 500; }
  .jn-rf-form input:focus, .jn-rf-form select:focus { outline: 3px solid #F9C6D6; border-color: #D9809D; }
  .jn-rf-err { min-height: 26px; margin: 6px 0; font-size: 16.5px; font-weight: 600; color: #A3243C; }
  .jn-rf-form button { width: 100%; min-height: 62px; padding: 0 22px; border: 0; border-radius: 999px; background: linear-gradient(100deg,#F7B4C9,#FBCBB4 60%,#FBDD92); color: #4A3B47; font: inherit; font-size: 20px; font-weight: 700; cursor: pointer; }
  .jn-rf-form button:hover { background: linear-gradient(100deg,#F3A3BD,#F8BC9F 60%,#F8D27A); color: #4A3B47; }
  .jn-rf-form button:focus-visible, .jn-refund summary:focus-visible { outline: 3px solid #8A2344; outline-offset: 2px; }
  .jn-rf-form button:disabled { background: #F1EAEE; color: #7A6672; cursor: not-allowed; }
  .jn-refund summary { padding: 8px 0; margin-bottom: 8px; font-size: 17px; font-weight: 600; line-height: 24px; cursor: pointer; }
  .jn-rf-note { margin: 10px 0 0; font-size: 16px; color: #7A6672; text-align: center; }
  .jn-rf-note + .jn-rf-box { margin-top: 18px; }
  @media (min-width: 768px) { /* md */
    .jn-refund { padding: clamp(18px,3vw,32px); }
    .jn-rf-form { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .jn-rf-form > :not(label) { grid-column: 1 / -1; }
  }
</style>
<section id="jn-refund" class="jn-refund" aria-labelledby="jn-refund-title">
  <h2 id="jn-refund-title">💸 <?= $rf_form && ! $rf_to ? 'แจ้งบัญชีรับเงินคืน' : 'เงินคืนของคุณ' ?></h2>
  <?php if ( $rf_due ) : ?>
  <div class="jn-rf-box">
    ร้านจะโอนคืนให้คุณ<b><?= $rf_baht( $rf_due ) ?></b>
    <ul>
      <?php foreach ( $rf_due as $i ) : ?>
      <li><?= esc_html( $i['cause'] ) ?><?= count( $rf_due ) > 1 ? ' · ' . $rf_baht( [ $i ] ) : '' ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php if ( $rf_to ) : ?>
  <div class="jn-rf-box ok"><b>แจ้งบัญชีรับเงินคืนแล้วค่ะ</b>ร้านจะโอนคืนเข้า <?= $rf_into( $rf_to ) ?> · <?= esc_html( $rf_to['name'] ) ?></div>
  <?php endif; ?>
  <?php if ( $rf_form ) : ?>
  <?= $rf_to ? '<details><summary>แก้ไขบัญชี</summary>' : '' ?>
  <form class="jn-rf-form" novalidate data-url="<?= esc_url( rest_url( 'bigboss-auth/v1/my-orders/' . $order->get_id() . '/refund-account' ) ) ?>" data-nonce="<?= esc_attr( wp_create_nonce( 'wp_rest' ) ) ?>">
    <label>ธนาคาร
      <select name="bank" aria-describedby="jn-rf-err">
        <option value="">เลือกธนาคาร</option>
        <?php foreach ( Refunds_API::BANKS as $rf_bank ) : ?>
        <option<?= selected( $rf_to['bank'] ?? '', $rf_bank, false ) ?>><?= esc_html( $rf_bank ) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>เลขบัญชี<input name="no" type="text" inputmode="numeric" autocomplete="off" maxlength="18" aria-describedby="jn-rf-err"<?= $rf_to ? ' placeholder="กรอกใหม่ทั้งหมด"' : '' ?>></label>
    <label>ชื่อบัญชี<input name="name" type="text" autocomplete="name" maxlength="80" aria-describedby="jn-rf-err" value="<?= esc_attr( $rf_to['name'] ?? '' ) ?>"></label>
    <p id="jn-rf-err" class="jn-rf-err" role="alert"></p>
    <button type="submit"><?= $rf_to ? 'บันทึกบัญชีใหม่' : 'แจ้งบัญชีรับเงินคืน' ?></button>
  </form>
  <?= $rf_to ? '</details>' : '' ?>
  <?php endif; ?>
  <p class="jn-rf-note">แอดมินจะโอนคืนและส่งสลิปให้ทาง LINE ค่ะ</p>
  <?php endif; ?>
  <?php if ( $rf_done ) : ?>
  <div class="jn-rf-box ok">
    ร้านโอนคืนแล้ว<b><?= $rf_baht( $rf_done ) ?></b>
    <ul>
      <?php foreach ( $rf_done as $i ) : ?>
      <li><?= esc_html( implode( ' · ', array_filter( [ mysql2date( 'd/m/Y', $i['at'] ), count( $rf_done ) > 1 ? $rf_baht( [ $i ] ) : '', $i['cause'] ] ) ) ) ?><?= $i['account'] ? '<br>เข้า ' . $rf_into( $i['account'] ) : '' ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>
</section>
<?php if ( $rf_form ) : ?>
<script>
document.querySelector('.jn-rf-form').addEventListener('submit', async e => {
  e.preventDefault();
  const form = e.target, { bank, no, name } = form.elements, button = form.querySelector('button'), say = document.getElementById('jn-rf-err');
  const digits = no.value.replace(/[\s-]/g, '');
  const [bad, why] = !bank.value ? [bank, 'เลือกธนาคารก่อนนะคะ'] : !/^[0-9]{10,15}$/.test(digits) ? [no, 'เลขบัญชีต้องมี 10–15 หลัก'] : !name.value.trim() ? [name, 'ใส่ชื่อบัญชีด้วยนะคะ'] : [];
  for (const field of [bank, no, name]) field.setAttribute('aria-invalid', field === bad);
  say.textContent = why ?? '';
  if (bad) return bad.focus();
  button.disabled = true;
  try {
    const res = await fetch(form.dataset.url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': form.dataset.nonce }, body: JSON.stringify({ bank: bank.value, no: digits, name: name.value.trim() }) });
    if (res.ok) { form.reset(); location.reload(); return; }
    say.textContent = res.status === 401 || res.status === 403 ? 'หน้านี้เปิดไว้นานเกินไป กรุณารีเฟรชหน้านี้แล้วลองใหม่ค่ะ' : (await res.json()).message;
  } catch {
    say.textContent = 'ส่งไม่สำเร็จ กรุณารีเฟรชหน้านี้แล้วตรวจอีกครั้งค่ะ';
  }
  button.disabled = false;
});
</script>
<?php endif; ?>
