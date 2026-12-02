<?php
// v3 header — one bar for every public page. `isStickyOnly` is still
// accepted (every secondary page passes it) but no longer changes the markup.
$currentRoute = class_exists('RouteManager') ? RouteManager::resolveRoute() : 'default';
if (in_array($currentRoute, ['index.php', 'default', ''], true)) $currentRoute = 'index';
$currentRoute = preg_replace('/\.php$/', '', (string) $currentRoute);

if (!function_exists('nav_active')) {
    function nav_active($route, $current) {
        if (($route === 'index' || $route === 'default') && ($current === 'default' || $current === 'index')) return 'on';
        return ($current === $route) ? 'on' : '';
    }
}
$navGrpOn = static fn(array $routes) => in_array($currentRoute, $routes, true) ? 'on' : '';

$navProducts = [];
try {
    if (function_exists('db_fetch_all')) {
        $navProducts = db_fetch_all("SELECT id, name, category, top_speed_kmph, hero_image, slug FROM products WHERE active = 1 AND hero_image IS NOT NULL AND hero_image != '' ORDER BY is_featured DESC, updated_at DESC LIMIT 6");
    }
} catch (Throwable $e) {}

if (empty($navProducts)) {
    $navProducts = [
        ['id' => 'striker', 'name' => 'Striker', 'slug' => 'hazra-striker', 'top_speed_kmph' => 45, 'hero_image' => 'assets/scooters/hazra_broucher_6_scooter_9.png'],
        ['id' => 'wind', 'name' => 'Wind', 'slug' => 'hazra-wind', 'top_speed_kmph' => 45, 'hero_image' => 'assets/scooters/hazra_broucher_6_scooter_12.png'],
        ['id' => 'wind-pro', 'name' => 'Wind Pro', 'slug' => 'hazra-wind-pro', 'top_speed_kmph' => 50, 'hero_image' => 'assets/scooters/hazra_broucher_6_scooter_13.png'],
        ['id' => 'soul-pro', 'name' => 'Soul Pro', 'slug' => 'hazra-soul-pro', 'top_speed_kmph' => 55, 'hero_image' => 'assets/scooters/hazra_broucher_6_scooter_14.png'],
        ['id' => 'max-e4', 'name' => 'Max E4', 'slug' => 'hazra-max-e4', 'top_speed_kmph' => 55, 'hero_image' => 'assets/scooters/hazra_broucher_6_scooter_15.png'],
        ['id' => 'spark', 'name' => 'Spark', 'slug' => 'hazra-spark', 'top_speed_kmph' => 55, 'hero_image' => 'assets/scooters/hazra_broucher_6_scooter_16.png']
    ];
}
$chev = '<i data-lucide="chevron-down"></i>';
?>
<!-- ══════════ NAV ══════════ -->
<header class="hz-nav" id="hzNav">
  <div class="hz-nav__in">
    <a class="hz-brand" href="<?= e(base_url('index')) ?>" aria-label="Hazra Electrical Bike — home">
      <img src="<?= e(base_url('assets/hazraev.png')) ?>" alt="">
      <span>Hazra<small>Electrical Bike</small></span>
    </a>

    <nav class="hz-links" id="hzLinks" aria-label="Main">
      <a href="<?= e(base_url('index')) ?>" class="<?= nav_active('index', $currentRoute) ?>">Home</a>

      <div class="hz-grp">
        <button type="button" class="<?= $navGrpOn(['products', 'product-detail']) ?>" aria-expanded="false" aria-haspopup="true">Products <?= $chev ?></button>
        <div class="hz-menu hz-menu--prod">
          <div class="hz-menu__hd">
            <span>Scooter collection</span>
            <a href="<?= e(base_url('products')) ?>">View all models</a>
          </div>
          <div class="hz-pgrid">
            <?php foreach ($navProducts as $np):
              $imgSrc = !empty($np['hero_image']) ? base_url($np['hero_image']) : base_url('assets/scutie_light.webp');
              $isHigh = ((int)($np['top_speed_kmph'] ?? 0)) >= 55;
              $productUrl = !empty($np['slug'])
                ? base_url('product-detail?slug=' . urlencode($np['slug']))
                : base_url('product-detail?id=' . urlencode($np['id']));
            ?>
              <a href="<?= e($productUrl) ?>">
                <figure><img src="<?= e($imgSrc) ?>" alt="<?= e($np['name']) ?>" loading="lazy"></figure>
                <b><?= e($np['name']) ?></b>
                <small class="<?= $isHigh ? 'hi' : '' ?>"><?= $isHigh ? 'High speed' : 'Low speed' ?></small>
              </a>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="hz-grp">
        <button type="button" class="<?= $navGrpOn(['our-story', 'career', 'gallery']) ?>" aria-expanded="false" aria-haspopup="true">About <?= $chev ?></button>
        <div class="hz-menu">
          <a href="<?= e(base_url('our-story')) ?>" class="<?= nav_active('our-story', $currentRoute) ?>">Our story</a>
          <a href="<?= e(base_url('career')) ?>" class="<?= nav_active('career', $currentRoute) ?>">Careers</a>
          <a href="<?= e(base_url('gallery')) ?>" class="<?= nav_active('gallery', $currentRoute) ?>">Gallery</a>
          <a href="<?= e(base_url('index#faq')) ?>">FAQ</a>
        </div>
      </div>

      <div class="hz-grp">
        <button type="button" class="<?= $navGrpOn(['contest', 'blog', 'blog-single', 'news', 'news-single', 'ev-future']) ?>" aria-expanded="false" aria-haspopup="true">Social <?= $chev ?></button>
        <div class="hz-menu">
          <a href="<?= e(base_url('contest')) ?>" class="<?= nav_active('contest', $currentRoute) ?>">Reels contest</a>
          <a href="<?= e(base_url('blog')) ?>" class="<?= nav_active('blog', $currentRoute) ?>">Blog</a>
          <a href="<?= e(base_url('news')) ?>" class="<?= nav_active('news', $currentRoute) ?>">News</a>
          <a href="<?= e(base_url('ev-future')) ?>" class="<?= nav_active('ev-future', $currentRoute) ?>">EV future</a>
        </div>
      </div>

      <div class="hz-grp">
        <button type="button" class="<?= $navGrpOn(['dealer-locator', 'become-a-dealer', 'dealership-enquiry']) ?>" aria-expanded="false" aria-haspopup="true">Dealers <?= $chev ?></button>
        <div class="hz-menu">
          <a href="<?= e(base_url('dealer-locator')) ?>" class="<?= nav_active('dealer-locator', $currentRoute) ?>">Locate dealers</a>
          <a href="<?= e(base_url('become-a-dealer')) ?>" class="<?= nav_active('become-a-dealer', $currentRoute) ?>">Become a dealer</a>
          <a href="<?= e(base_url('dealership-enquiry')) ?>" class="<?= nav_active('dealership-enquiry', $currentRoute) ?>">Dealership enquiry</a>
        </div>
      </div>

      <div class="hz-grp">
        <button type="button" class="<?= $navGrpOn(['warranty-free', 'warranty-paid', 'battery-use', 'app-download']) ?>" aria-expanded="false" aria-haspopup="true">Service <?= $chev ?></button>
        <div class="hz-menu">
          <a href="<?= e(base_url('warranty-free')) ?>" class="<?= nav_active('warranty-free', $currentRoute) ?>">Warranty (free)</a>
          <a href="<?= e(base_url('warranty-paid')) ?>" class="<?= nav_active('warranty-paid', $currentRoute) ?>">Warranty (paid)</a>
          <a href="<?= e(base_url('battery-use')) ?>" class="<?= nav_active('battery-use', $currentRoute) ?>">Battery care</a>
          <a href="<?= e(base_url('app-download')) ?>" class="<?= nav_active('app-download', $currentRoute) ?>">Get the app</a>
        </div>
      </div>

      <a href="<?= e(base_url('contact')) ?>" class="<?= nav_active('contact', $currentRoute) ?>">Contact</a>
    </nav>

    <div class="hz-nav__end">
      <button class="icon-btn" id="hzTheme" type="button" aria-label="Toggle theme"><i data-lucide="sun-moon"></i></button>
      <a class="hbtn hbtn--ink mag" href="<?= e(base_url('index#test-ride')) ?>">Test ride <i data-lucide="arrow-right"></i></a>
      <button class="icon-btn hz-burger" id="hzBurger" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="hzLinks"><i data-lucide="menu"></i></button>
    </div>
  </div>
</header>
