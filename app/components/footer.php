<?php
$v3Home = $v3Home ?? false;
$v3Js = $v3Js ?? [];
$showFooterBg = true;
$mapUrl = 'https://maps.app.goo.gl/c5sXVm5k3UXsruF26';
try {
    $row = db_fetch_one("SELECT setting_value FROM website_settings WHERE setting_key = 'show_footer_bg'");
    if ($row && isset($row['setting_value'])) {
        $showFooterBg = ($row['setting_value'] !== '0' && $row['setting_value'] !== false);
    }
    $mapRow = db_fetch_one("SELECT setting_value FROM website_settings WHERE setting_key = 'map_url'");
    if (!empty($mapRow['setting_value'])) {
        $mapUrl = $mapRow['setting_value'];
    }
} catch (\Throwable $e) {}
$ver = static function (string $rel): string {
    $f = defined('__BASEDIR__') ? __BASEDIR__ . '/' . $rel : '';
    return ($f && file_exists($f)) ? (string) filemtime($f) : (string) time();
};
?>
<!-- ══════════ FLOATING ACTION DOCK ══════════ -->
<aside class="hz-dock" id="floatingDock" aria-label="Quick actions">
  <a href="<?= e(base_url('index#test-ride')) ?>" data-dock="test-drive" aria-label="Book a test drive"><i data-lucide="bike"></i><span>Test drive</span></a>
  <a href="<?= e(base_url('become-a-dealer')) ?>" data-dock="dealership" aria-label="Become a dealer"><i data-lucide="store"></i><span>Dealership</span></a>
  <a href="tel:+919002921509" aria-label="Call Hazra Electrical Bike"><i data-lucide="phone"></i><span>Call us</span></a>
  <a href="https://wa.me/919002921509" target="_blank" rel="noopener noreferrer" data-wa aria-label="Chat on WhatsApp (opens in a new tab)"><i data-lucide="message-circle"></i><span>WhatsApp</span></a>
</aside>

<!-- ══════════ FOOTER ══════════ -->
<footer class="hz-foot <?= $showFooterBg ? '' : 'hz-foot--plain' ?>" id="contact">
  <div class="hz-wrap">
    <div class="hz-foot__grid">
      <div>
        <a class="hz-brand" href="<?= e(base_url('index')) ?>"><img src="<?= e(base_url('assets/hazraev.png')) ?>" alt="">
          <span>Hazra<small>Electrical Bike</small></span></a>
        <p class="hz-foot__tag">Premium electric scooters designed for smarter, cleaner and more affordable mobility.</p>
        <ul class="hz-foot__contact">
          <li><i data-lucide="phone"></i><span><a href="tel:+919002921509">+91 90029 21509</a> · <a href="tel:+919242752316">+91 92427 52316</a></span></li>
          <li><i data-lucide="mail"></i><a href="mailto:info@hazraev.com">info@hazraev.com</a></li>
          <li><i data-lucide="map-pin"></i><a href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer">Ghordourchati More, Below LIC Division Office, Bardhaman, West Bengal 713103</a></li>
        </ul>
      </div>
      <div>
        <h4>Electric scooters</h4>
        <ul>
          <li><a href="<?= e(base_url('products')) ?>">Hazra lineup</a></li>
          <li><a href="<?= e(base_url('products')) ?>">Dynamo lineup</a></li>
          <li><a href="<?= e(base_url('products')) ?>">Black Panther</a></li>
          <li><a href="<?= e(base_url('products')) ?>">Oleant lineup</a></li>
          <li><a href="<?= e(base_url('products')) ?>">Compare models</a></li>
          <li><a href="<?= e(base_url('index#test-ride')) ?>">Book test ride</a></li>
        </ul>
      </div>
      <div>
        <h4>Company</h4>
        <ul>
          <li><a href="<?= e(base_url('our-story')) ?>">Our story</a></li>
          <li><a href="<?= e(base_url('gallery')) ?>">Gallery</a></li>
          <li><a href="<?= e(base_url('blog')) ?>">Blog</a></li>
          <li><a href="<?= e(base_url('news')) ?>">News</a></li>
          <li><a href="<?= e(base_url('ev-future')) ?>">EV future</a></li>
          <li><a href="<?= e(base_url('contest')) ?>">Reels contest</a></li>
          <li><a href="<?= e(base_url('career')) ?>">Careers</a></li>
        </ul>
      </div>
      <div>
        <h4>Support</h4>
        <ul>
          <li><a href="<?= e(base_url('index#faq')) ?>">FAQs</a></li>
          <li><a href="<?= e(base_url('contact')) ?>">Contact us</a></li>
          <li><a href="<?= e(base_url('dealer-locator')) ?>">Find a dealer</a></li>
          <li><a href="<?= e(base_url('become-a-dealer')) ?>">Become a dealer</a></li>
          <li><a href="<?= e(base_url('dealership-enquiry')) ?>">Register complaint</a></li>
          <li><a href="<?= e(base_url('warranty-free')) ?>">Warranty registration</a></li>
          <li><a href="<?= e(base_url('warranty-paid')) ?>">Paid warranty</a></li>
          <li><a href="<?= e(base_url('battery-use')) ?>">Battery care</a></li>
          <li><a href="<?= e(base_url('app-download')) ?>">Download app</a></li>
        </ul>
      </div>
    </div>

    <div class="hz-foot__row">
      <h4>Follow us</h4>
      <div class="hz-foot__social">
        <a href="https://www.instagram.com/hazraelectrical/" target="_blank" rel="noopener noreferrer"><span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="20" x="2" y="2" rx="5" ry="5"/><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"/><line x1="17.5" x2="17.51" y1="6.5" y2="6.5"/></svg></span>Instagram <i data-lucide="arrow-up-right" class="hz-ext"></i></a>
        <a href="https://www.facebook.com/hazraelectricalbike/" target="_blank" rel="noopener noreferrer"><span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/></svg></span>Facebook <i data-lucide="arrow-up-right" class="hz-ext"></i></a>
        <a href="https://wa.me/919002921509" target="_blank" rel="noopener noreferrer"><span><i data-lucide="message-circle"></i></span>WhatsApp <i data-lucide="arrow-up-right" class="hz-ext"></i></a>
        <a href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer"><span><i data-lucide="map-pin"></i></span>Google Maps <i data-lucide="arrow-up-right" class="hz-ext"></i></a>
      </div>
    </div>

    <div class="hz-foot__art">
      <?php if ($showFooterBg): ?>
      <img class="lt" src="<?= e(base_url('assets/footer-lightbg.webp')) ?>" alt="" loading="lazy">
      <img class="dk" src="<?= e(base_url('assets/footer-darkbg.webp')) ?>" alt="" loading="lazy">
      <?php endif; ?>
      <div class="hz-mark" id="hzMark" aria-hidden="true">HAZRA·EV</div>
    </div>

    <div class="hz-foot__base">
      <span>&copy; <?= date('Y') ?> Hazra Electrical Bike. Specs, finance options and availability vary by city and dealer.</span>
      <nav aria-label="Legal">
        <a href="<?= e(base_url('privacy-policy')) ?>">Privacy</a>
        <a href="<?= e(base_url('terms-and-conditions')) ?>">Terms</a>
        <a href="<?= e(base_url('privacy-policy#cookies')) ?>">Cookies</a>
        <a href="<?= e(base_url('warranty-free')) ?>">Warranty policy</a>
      </nav>
      <span>Follow Elegant ⚡</span>
    </div>
  </div>
</footer>

<?php if (!$v3Home): ?>
<?php $jsVer = defined('__BASEDIR__') && file_exists(__BASEDIR__ . '/assets/js/script.js') ? filemtime(__BASEDIR__ . '/assets/js/script.js') : time(); ?>
<script src="<?= e(base_url('assets/js/script.js')) ?>?v=<?= $jsVer ?>"></script>
<?php endif; ?>
<script src="<?= e(base_url('assets/js/v3/site.js')) ?>?v=<?= $ver('assets/js/v3/site.js') ?>"></script>
<?php if (!$v3Home): ?>
<script src="<?= e(base_url('assets/js/v3/pages.js')) ?>?v=<?= $ver('assets/js/v3/pages.js') ?>"></script>
<?php endif; ?>
<?php foreach ($v3Js as $js): ?>
<script src="<?= e((str_starts_with($js, 'http') ? $js : base_url($js) . '?v=' . $ver($js))) ?>"></script>
<?php endforeach; ?>
<script>
  if (window.lucide && typeof window.lucide.createIcons === 'function') {
    window.lucide.createIcons();
  }
</script>
</body>
</html>
