<?php
/**
 * The one test-ride form, used on the home page and on every product page.
 * Submits to POST /api/v1/website/leads (type test_drive); the handler lives
 * in assets/js/v3/site.js under [data-ride-form].
 *
 * Optional data:
 *   product  array{id,name}  — product page: lead is tied to this model
 *   color    array{id,name}  — currently selected colour (kept in sync by product-detail.js)
 *   kicker, title, note      — plain text (escaped here); title may contain "\n"
 *   offer    bool            — show the season-offer pill (home only)
 */
$product = $product ?? null;
$color   = $color ?? null;
$kicker  = $kicker ?? 'Book a test ride';
$title   = $title ?? null;
$note    = $note ?? 'Fifteen minutes on the seat answers more than any spec sheet.';
$offer   = $offer ?? false;
?>
<section class="hz-ride" id="test-ride">
  <div class="hz-ride__in">
    <div class="hz-ride__box">
      <div class="hz-ride__copy">
        <div class="kicker hz-ride__kicker"><b>●</b> <?= e($kicker) ?></div>
        <?php if ($title !== null): ?>
          <h2><?= nl2br(e($title)) ?></h2>
        <?php else: ?>
          <h2>Check out the offers <span class="it">you need.</span></h2>
        <?php endif; ?>
        <p class="hz-ride__note"><?= e($note) ?></p>
        <?php if ($product): ?>
          <p class="hz-ride__pill" data-ride-color-label><b>Model</b> <?= e($product['name']) ?><?= $color ? ' · ' . e($color['name']) : '' ?></p>
        <?php elseif ($offer): ?>
          <p class="hz-ride__pill"><b>Season offer</b> Free first service &middot; on&#8209;road support</p>
        <?php endif; ?>
      </div>

      <form class="hz-ride__form" data-ride-form action="<?= e(base_url('api/v1/website/leads')) ?>" method="post" novalidate>
        <?php if ($product): ?>
          <input type="hidden" name="product_id" value="<?= e($product['id']) ?>">
          <input type="hidden" name="model" value="<?= e($product['name']) ?>">
          <input type="hidden" name="color_id" value="<?= e($color['id'] ?? '') ?>">
          <input type="hidden" name="color_name" value="<?= e($color['name'] ?? '') ?>">
        <?php endif; ?>
        <label class="hz-ride__fld"><span>Full name</span><input type="text" name="name" autocomplete="name" placeholder="Your name" required maxlength="120"></label>
        <label class="hz-ride__fld"><span>Mobile number</span><input type="tel" name="phone" inputmode="tel" autocomplete="tel" placeholder="10&#8209;digit number" required pattern="\+?[0-9\s\-]{10,18}" maxlength="18"></label>
        <label class="hz-ride__fld"><span>City / State</span><input type="text" name="city" autocomplete="address-level2" placeholder="Where you ride" required maxlength="120"></label>
        <label class="hz-ride__cb"><input type="checkbox" name="whatsapp_consent" value="1"> I agree to receive updates about this enquiry on WhatsApp.</label>
        <button class="hbtn hbtn--ink" type="submit"><span>Book my test ride</span> <i data-lucide="arrow-right"></i></button>
        <small>By submitting, you agree to be contacted by Hazra EV or an authorised partner.</small>
        <p class="hz-ride__msg" data-ride-msg role="status" aria-live="polite"></p>
      </form>
    </div>
  </div>
</section>
