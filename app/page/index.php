<?php
$navProducts = [];
try {
    if (function_exists('db_fetch_all')) {
        $navProducts = db_fetch_all("SELECT id, name, category, top_speed_kmph, hero_image, slug FROM products WHERE active = 1 AND hero_image IS NOT NULL AND hero_image != '' ORDER BY is_featured DESC, updated_at DESC LIMIT 6");
    }
} catch (Throwable $e) {}

// Featured products (is_featured = 1)
$featuredProducts = [];
try {
    if (function_exists('db_fetch_all')) {
        $featuredProducts = db_fetch_all("
            SELECT id, name, model_code, slug, hero_image, range_km, top_speed_kmph, 
                   rating, warranty_years, battery_capacity, motor_power, 
                   category, is_featured, featured_order
            FROM products 
            WHERE active = 1 AND is_featured = 1 
            ORDER BY featured_order ASC, updated_at DESC 
            LIMIT 6
        ");
    }
} catch (Throwable $e) {}

// Latest 6 products for Collection section
$collectionProducts = [];
try {
    if (function_exists('db_fetch_all')) {
        $collectionProducts = db_fetch_all("
            SELECT id, name, slug, hero_image, range_km, top_speed_kmph, 
                   rating, warranty_years, battery_capacity, motor_power, 
                   category
            FROM products 
            WHERE active = 1 
            ORDER BY updated_at DESC 
            LIMIT 6
        ");
    }
} catch (Throwable $e) {}

// Fetch colors for all products in both sections
$allProductIds = array_filter(array_unique(array_merge(
    array_column($featuredProducts, 'id'),
    array_column($collectionProducts, 'id')
)));

$productColorsMap = [];
if (!empty($allProductIds) && function_exists('db_fetch_all')) {
    try {
        $cph = implode(',', array_fill(0, count($allProductIds), '?'));
        $colorRows = db_fetch_all("
            SELECT product_id, name, argb, position 
            FROM product_colors 
            WHERE product_id IN ($cph) 
            ORDER BY position ASC, name ASC
        ", array_values($allProductIds));
        foreach ($colorRows as $cr) {
            $productColorsMap[$cr['product_id']][] = $cr;
        }
    } catch (Throwable $e) {}
}

// ── view helpers (presentation only — no queries) ─────────────────────
if (!function_exists('hz_product_url')) {
    function hz_product_url($p) {
        return !empty($p['slug'])
            ? base_url('product-detail?slug=' . urlencode($p['slug']))
            : base_url('product-detail?id=' . urlencode($p['id'] ?? ''));
    }
}
if (!function_exists('hz_hex')) {
    function hz_hex($argb) { return sprintf('#%06x', ((int)$argb) & 0xFFFFFF); }
}

if (!function_exists('renderHomeProductCard')) {
    function renderHomeProductCard($p, $productColorsMap) {
        $pId = $p['id'] ?? '';
        $colors = $productColorsMap[$pId] ?? [];
        $primaryColorHex = !empty($colors[0]['argb']) ? hz_hex($colors[0]['argb']) : 'var(--violet)';

        $imgSrc = !empty($p['hero_image']) ? $p['hero_image'] : 'assets/scooters/hazra_broucher_6_scooter_9.png';
        $productUrl = hz_product_url($p);

        $warrantyYears = !empty($p['warranty_years']) && (int)$p['warranty_years'] > 0 ? (int)$p['warranty_years'] : null;
        $rating = !empty($p['rating']) && (float)$p['rating'] > 0 ? number_format((float)$p['rating'], 1) : null;

        $hasRange = !empty($p['range_km']) && (int)$p['range_km'] > 0;
        $hasSpeed = !empty($p['top_speed_kmph']) && (int)$p['top_speed_kmph'] > 0;
        $isHigh = $hasSpeed && (((int)$p['top_speed_kmph']) >= 50);

        $hasBattery = !empty($p['battery_capacity']) && trim($p['battery_capacity']) !== '';
        $hasMotor = !empty($p['motor_power']) && trim($p['motor_power']) !== '';
        ?>
        <article class="pcard" style="--c:<?= e($primaryColorHex) ?>" data-cursor="View">
          <div class="pcard__media">
            <img src="<?= e(base_url($imgSrc)) ?>" alt="<?= e($p['name']) ?>" loading="lazy">
            <?php if ($warrantyYears || $hasSpeed): ?>
              <div class="cut cut--tl"><span class="tag"><?php if ($warrantyYears): ?><i data-lucide="shield-check"></i><?= $warrantyYears ?> <?= $warrantyYears === 1 ? 'yr' : 'yrs' ?> warranty<?php else: ?><?= $isHigh ? 'High speed' : 'Low speed' ?><?php endif; ?></span></div>
            <?php endif; ?>
            <?php if ($rating): ?>
              <div class="cut cut--tr" style="--r:18px"><span class="rate"><i data-lucide="star"></i><?= e($rating) ?></span></div>
            <?php endif; ?>
          </div>
          <h3><?= e($p['name']) ?></h3>
          <div class="pcard__specs">
            <div><?= $hasRange ? (int)$p['range_km'] : '—' ?><small>km range</small></div>
            <div><?= $hasSpeed ? (int)$p['top_speed_kmph'] : '—' ?><small>km/h · <?= $isHigh ? 'high' : 'low' ?> speed</small></div>
            <div><?= $hasBattery ? e(trim($p['battery_capacity'])) : '—' ?><small>battery</small></div>
          </div>
          <div class="pcard__row">
            <div class="pcard__price"><?= $hasMotor ? e(trim($p['motor_power'])) : e(ucfirst((string)($p['category'] ?? 'Electric'))) ?><small><?= $hasMotor ? 'motor power' : 'category' ?></small></div>
            <?php if (!empty($colors)): ?>
              <div class="sw" role="group" aria-label="Available colours">
                <?php foreach ($colors as $cIdx => $c): ?>
                  <button type="button" class="<?= $cIdx === 0 ? 'on' : '' ?>" style="--c:<?= e(hz_hex($c['argb'])) ?>" aria-label="<?= e($c['name'] ?? 'Colour') ?>" title="<?= e($c['name'] ?? 'Colour') ?>"></button>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
          <div class="pcard__foot"><a class="hbtn hbtn--ink" style="padding:14px 20px" href="#test-ride">Test ride <i data-lucide="bike"></i></a></div>
          <div class="cut cut--br" style="--r:20px"><a class="rbtn" href="<?= e($productUrl) ?>" aria-label="Explore <?= e($p['name']) ?>"><i data-lucide="arrow-up-right"></i></a></div>
        </article>
        <?php
    }
}

$bandNames = array_values(array_unique(array_filter(array_map(
    fn($p) => trim((string)($p['name'] ?? '')),
    array_merge($featuredProducts, $collectionProducts, $navProducts)
))));
if (empty($bandNames)) $bandNames = ['Hazra Electrical Bike', 'Follow Elegant'];
$heroPick = $featuredProducts[0] ?? ($collectionProducts[0] ?? null);

App::render('head', [
    'pageTitle' => 'Hazra Electrical Bike — Follow Elegant',
    'pageDescription' => 'Hazra Electrical Bike — electric scooters built for everyday Indian riding. Book a test drive or find a dealership near you.',
    'v3Home' => true,
    'v3Css' => ['assets/css/v3/home.css'],
]);
?>
<script>document.documentElement.classList.add('intro-on')</script>

<!-- ══════════ INTRO MOTION GRAPHIC (once per session, click to skip) ══════════ -->
<div class="intro" id="intro" aria-hidden="true">
  <div class="intro__cols"><i style="--k:0"></i><i style="--k:1"></i><i style="--k:2"></i><i style="--k:3"></i><i style="--k:4"></i></div>
  <div class="intro__lines" id="streaks"></div>
  <div class="intro__core">
    <svg class="intro__ring" viewBox="0 0 170 170">
      <defs><linearGradient id="ig" x1="0" x2="1"><stop offset="0" stop-color="#7b2ff7"/><stop offset=".5" stop-color="#f0532b"/><stop offset="1" stop-color="#f7941d"/></linearGradient></defs>
      <circle class="trk" cx="85" cy="85" r="70"/>
      <circle class="bar" id="introBar" cx="85" cy="85" r="70"/>
      <path class="intro__bolt" d="M92 40 L62 92 H84 L76 130 L110 74 H88 Z"/>
    </svg>
    <div class="intro__word" id="introWord">HAZRA</div>
    <div class="intro__meta"><span>CHARGING</span><b id="introPct">000</b><span>%</span></div>
  </div>
  <span class="intro__tl">HAZRA ELECTRICAL BIKE · FOLLOW ELEGANT</span>
  <span class="intro__skip">CLICK TO SKIP →</span>
</div>
<div class="bfloat" id="bfloat" aria-hidden="true"><img alt="" id="bfloatImg" src="<?= e(base_url('assets/scutie_light.webp')) ?>"></div>

<?php App::render('header'); ?>

<main id="main">

<!-- ══════════ HERO ══════════ -->
<section class="hero">
  <div class="hero__stage">
    <div class="hero__img" id="heroImg">
      <img class="light" src="<?= e(base_url('assets/scutie_light.webp')) ?>" alt="Hazra Electrical Bike in daylight">
      <img class="dark" src="<?= e(base_url('assets/dark_scutie.webp')) ?>" alt="Hazra Electrical Bike at night" aria-hidden="true">
      <?php if ($heroPick): ?>
        <div class="cut cut--tl"><a class="tag tag--flame" href="<?= e(hz_product_url($heroPick)) ?>"><i data-lucide="sparkles"></i>Featured · <?= e($heroPick['name']) ?></a></div>
      <?php else: ?>
        <div class="cut cut--tl"><a class="tag tag--flame" href="<?= e(base_url('products')) ?>"><i data-lucide="sparkles"></i>The collection</a></div>
      <?php endif; ?>

      <div class="hero__ov">
        <div>
          <div class="kicker" style="--d:.6s"><b>●</b> Hazra Electrical Bike</div>
          <h1 class="hero__title">
            <span class="split" data-split>Feel true</span><br>
            <span class="split" data-split>comfort.</span> <span class="split it" data-split>elegant</span>
          </h1>
        </div>
        <div class="hero__side">
          <p style="--d:.85s">Hazra Electrical Bike is an environmentally friendly choice with a motor that is efficient in energy consumption.</p>
          <div style="display:flex;gap:10px;flex-wrap:wrap;--d:1s">
            <a class="hbtn hbtn--flame mag" href="#test-ride">Book a test ride <i data-lucide="arrow-right"></i></a>
            <a class="hbtn hbtn--line mag" href="#collection">See models</a>
          </div>
          <div class="hero__facts" style="--d:1.15s">
            <div><b>200 KM</b><small>Top range</small></div>
            <div><b>4–5 H</b><small>Charging time</small></div>
            <div><b>400+</b><small>Dealers pan India</small></div>
          </div>
        </div>
      </div>

      <div class="cut cut--br" style="--r:28px">
        <a class="hero__orbitwrap" href="#collection" aria-label="Scroll to models">
          <svg class="hero__orbit" viewBox="0 0 96 96" aria-hidden="true">
            <defs><path id="circ" d="M48,48 m-38,0 a38,38 0 1,1 76,0 a38,38 0 1,1 -76,0"/></defs>
            <text><textPath href="#circ">Hazra • Electrical • Follow elegant •</textPath></text>
          </svg>
          <span class="rbtn" style="width:50px;height:50px"><i data-lucide="arrow-down"></i></span>
        </a>
      </div>
    </div>
  </div>
</section>

<div class="band" aria-hidden="true"><div class="band__skew" id="bandSkew"><div class="band__track" id="band">
  <?php foreach ($bandNames as $bn): ?><span><?= e($bn) ?></span><?php endforeach; ?>
</div></div></div>

<!-- ══════════ PERFORMANCE (odometer) ══════════ -->
<section class="stats" id="performance">
  <div class="wrap">
    <div class="stats__grid">
      <div class="stat"><div class="odo" data-odo="200"><sub>KM</sub></div><h3>Top range</h3><p>Distance built for long city commutes and daily riding.</p></div>
      <div class="stat"><div class="odo" data-odo="4–5"><sub>HOURS</sub></div><h3>Charging time</h3><p>Quick recharge that fits between two ordinary errands.</p></div>
      <div class="stat"><div class="odo" data-odo="400"><sub>+</sub></div><h3>Dealers pan India</h3><p>Dealer&#8209;backed ownership confidence for daily Indian riding.</p></div>
      <div class="stat"><div class="odo" data-odo="5"><sub>YRS</sub></div><h3>Warranty</h3><p>Up to five years, backed by durable engineering and after&#8209;sales support.</p></div>
    </div>
  </div>
</section>


<!-- ══════════ ABOUT — manifesto ══════════ -->
<section class="mani" id="about">
  <div class="wrap mani__grid">
    <div>
      <div class="kicker scr"><b>01</b> About Hazra Electrical Bike</div>
      <figure class="mani__media" data-anim="iris">
        <img src="<?= e(base_url('assets/storm.webp')) ?>" alt="Hazra Electrical Bike on the road" loading="lazy">
        <div class="cut cut--bl"><a class="tag" href="#reel">▶ Scroll the reel</a></div>
      </figure>
    </div>
    <div>
      <p class="mani__text" id="mani">Hazra Electrical Bike started as one frame, one battery and a stubborn idea — that an electric scooter should feel like something you *want* to ride, not something you settle for.</p>
      <p class="mani__sub" data-anim="up">Every model shares the same spine: a swappable pack, a torque map written for stop&#8209;start traffic, and a body pressed in one piece so there is nothing to rattle loose. We build them a few hundred at a time, we service what we sell, and we publish the range figures we actually measured.</p>
      <ul class="mani__facts" data-anim="up">
        <li><b>12</b><span>Years on the road</span></li>
        <li><b>48+</b><span>Service points</span></li>
        <li><b>26k</b><span>Riders delivered</span></li>
        <li><b>130 km</b><span>Best-case range</span></li>
      </ul>
      <a class="hbtn hbtn--ink mag" href="#collection" style="margin-top:30px">See the collection <i data-lucide="arrow-right"></i></a>
    </div>
  </div>
</section>

<!-- ══════════ REEL — the video only rolls while you scroll ══════════ -->
<section class="reel" id="reel" aria-label="Hazra in motion">
  <div class="reel__pin">
    <div class="reel__frame">
      <video id="reelVid" src="<?= e(base_url('assets/about.mp4')) ?>" poster="<?= e(base_url('assets/scutie_light.webp')) ?>" muted playsinline preload="auto"></video>
      <div class="reel__shade"></div>
      <div class="reel__top">
        <div class="kicker"><b>▶</b> Hazra in motion</div>
        <span class="reel__state" aria-live="polite"><i></i><span class="on">Rolling</span><span class="off">Paused · keep scrolling</span><span class="reel__tc" id="reelTc">00:00</span></span>
      </div>
      <div class="reel__panels">
        <article class="rpanel on">
          <div class="rpanel__n">01 / 04 · Silent start</div>
          <h3>Twist and <span class="it">glide.</span></h3>
          <p>No kick, no choke, no clatter at the signal. A torque map written for stop-start Indian traffic pulls you off the line the moment you ask.</p>
        </article>
        <article class="rpanel">
          <div class="rpanel__n">02 / 04 · Range</div>
          <h3>200 km on <span class="it">one</span> charge.</h3>
          <p>The range we actually measured on real city roads — not a lab number. Most riders charge twice a week.</p>
          <div class="rpanel__stat"><div><b>200 KM</b><small>Top range</small></div><div><b>4–5 H</b><small>Wall-socket charge</small></div></div>
        </article>
        <article class="rpanel">
          <div class="rpanel__n">03 / 04 · Built tight</div>
          <h3>Nothing <span class="it">rattles</span> loose.</h3>
          <p>One-piece pressed body, hydraulic suspension front and rear, LED projector headlamp and the same swappable pack under every highway-speed model.</p>
        </article>
        <article class="rpanel">
          <div class="rpanel__n">04 / 04 · Near you</div>
          <h3>Ride it <span class="it">today.</span></h3>
          <p>400+ dealers across India, up to five years of after-sales cover, and service from the people who sold it to you.</p>
          <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:22px"><a class="hbtn hbtn--flame mag" href="#test-ride">Book a test ride <i data-lucide="arrow-right"></i></a></div>
        </article>
      </div>
      <nav class="reel__rail" aria-label="Reel chapters">
        <button type="button" class="on" data-reel="0">Start</button><button type="button" data-reel="1">Range</button><button type="button" data-reel="2">Build</button><button type="button" data-reel="3">Ride</button>
      </nav>
      <div class="reel__hint">Scroll to play ↓</div>
      <div class="reel__bar"><i></i></div>
    </div>
  </div>
</section>

<!-- ══════════ COLLECTION — pinned horizontal track ══════════ -->
<section class="coll" id="collection">
  <div class="coll__pin">
    <div class="wrap head" style="margin:0">
      <div>
        <div class="kicker scr"><b>02</b> The collection</div>
        <h2 class="h2" style="margin-top:14px">Where the range <span class="it grad">meets</span> the road.</h2>
      </div>
      <div style="display:flex;align-items:center;gap:20px;flex-wrap:wrap">
        <?php if (!empty($collectionProducts)): ?>
          <span style="font:600 12px var(--mono)" id="collCount">01 / <?= str_pad((string)count($collectionProducts), 2, '0', STR_PAD_LEFT) ?></span>
          <div class="prog" id="collProg"><i></i></div>
        <?php endif; ?>
        <a class="hbtn hbtn--line mag" href="<?= e(base_url('products')) ?>">View complete collection <i data-lucide="arrow-up-right"></i></a>
      </div>
    </div>
    <div class="coll__track" id="collTrack">
      <?php if (!empty($collectionProducts)): ?>
        <?php foreach ($collectionProducts as $p): ?>
          <?php renderHomeProductCard($p, $productColorsMap); ?>
        <?php endforeach; ?>
      <?php else: ?>
        <p class="coll__empty">No products currently available.</p>
      <?php endif; ?>
    </div>
    <?php if (!empty($collectionProducts)): ?>
      <p class="wrap coll__foot">Specifications and features vary by configuration and location.</p>
    <?php endif; ?>
  </div>
</section>

<?php
$highlights = [
    ['100% electric', 'No petrol, no oil changes, no exhaust. Just a motor that is silent at the lights and strong off them.', '0', 'LITRES / YR', '#15110e', '#f3efe7', 'dark_scutie', '60% 60%'],
    ['Long range', 'Up to 200 km on a single charge — measured on real city roads, with the headlamp on and a pillion aboard.', '200', 'KM', '#f0532b', '#fff', 'scutie_light', '70% 70%'],
    ['Low running cost', 'About 24 paise a kilometre on a home tariff. Your monthly fuel bill turns into a rounding error.', '₹0.24', '/ KM', '#7b2ff7', '#fff', 'scutie_light', '35% 70%'],
    ['Fast charging', 'Li‑ion packs fill in 4–5 hours from an ordinary wall socket. Plug in at dinner, ride at breakfast.', '4–5', 'HOURS', '#e9e3d7', '#15110e', 'dark_scutie', '85% 70%'],
    ['Dealer support', '400+ dealers with trained technicians, diagnostics and genuine parts on the shelf.', '400+', 'DEALERS', '#12a5e0', '#fff', 'storm', '50% 50%'],
];
$roads = [
    ['Durability', 'Body pressed in one piece', 'A single-shell body on a tubular steel frame, with no panel seams to rattle loose on broken tarmac.', '165', 'mm ground clearance', ['Steel frame', 'Rust-proofed', 'One-piece body']],
    ['Ride', 'Suspension that eats potholes', 'Hydraulic telescopic forks up front and twin shocks at the rear, tuned on the roads our riders actually use.', '2×', 'hydraulic, front + rear', ['Telescopic fork', 'Twin rear shocks', '12″ wheels']],
    ['Weather', 'Sealed for the monsoon', 'Motor, controller and pack are sealed against spray and standing water up to the hub, and heat-tested through a 45° summer.', 'IP67', 'pack + motor rating', ['Water-wading', 'Heat-tested', 'Sealed connectors']],
];
// Finder quiz picks from the live collection (no prices in the DB query, so
// "lowest price" falls back to the shortest-range model).
$finderModels = array_map(fn($p) => [
    'n' => (string)($p['name'] ?? ''),
    'img' => base_url(!empty($p['hero_image']) ? $p['hero_image'] : 'assets/scooters/hazra_broucher_6_scooter_9.png'),
    'url' => hz_product_url($p),
    'rng' => (int)($p['range_km'] ?? 0),
    'spd' => (int)($p['top_speed_kmph'] ?? 0),
    'r' => (float)($p['rating'] ?? 0),
], $collectionProducts);
?>
<!-- ══════════ HIGHLIGHTS — stacking cards ══════════ -->
<section class="hl" id="highlights">
  <div class="wrap">
    <div class="head">
      <div><div class="kicker scr"><b>03</b> Get the highlights</div>
      <h2 class="h2" style="margin-top:14px" data-anim="rise">Five reasons, <span class="it" style="color:var(--violet)">stacked.</span></h2></div>
      <p class="lead" data-anim="up">Keep scrolling. Each card settles on the one before it, the way a good commute settles into routine.</p>
    </div>
    <div class="stack" id="stack">
      <?php foreach ($highlights as $i => [$t, $d, $big, $u, $bg, $fg, $img, $pos]): ?>
        <article class="scard" style="--i:<?= $i ?>;--sbg:<?= $bg ?>;--sfg:<?= $fg ?>">
          <div class="scard__txt"><div><h3><?= e($t) ?></h3><p style="margin-top:16px"><?= e($d) ?></p></div>
            <div class="scard__big"><?= e($big) ?><small><?= e($u) ?></small></div></div>
          <div class="scard__img"><img src="<?= e(base_url("assets/$img.webp")) ?>" alt="" loading="lazy" style="object-position:<?= $pos ?>">
            <div class="cut cut--tl"><span class="scard__no">0<?= $i + 1 ?></span></div></div>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php if (!empty($finderModels)): ?>
<!-- ══════════ FINDER QUIZ ══════════ -->
<section class="find" id="finder">
  <div class="wrap">
    <div class="find__box" data-anim="scale">
      <div class="cut cut--tr"><span class="tag tag--ink"><i data-lucide="timer"></i>30 seconds</span></div>
      <div>
        <div class="kicker scr"><b>04</b> Find my scooter</div>
        <h2 class="h2" style="margin-top:14px;font-size:clamp(44px,5.5vw,84px)">Three questions. <span class="it" style="color:var(--flame)">One match.</span></h2>
        <p style="color:var(--ink-2);margin-top:16px;max-width:360px">Tell us how you ride and we'll point you to the model that fits — no sales call needed.</p>
        <div class="find__steps" id="fsteps"><i></i><i></i><i></i><i></i></div>
      </div>
      <div class="find__stage" id="fstage"></div>
    </div>
  </div>
  <script type="application/json" id="finderData"><?= json_encode($finderModels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
</section>
<?php endif; ?>

<!-- ══════════ BUILT FOR INDIAN ROADS — sticky image, scrolling text ══════════ -->
<section class="roads" id="roads">
  <div class="wrap">
    <div class="head">
      <div><div class="kicker scr"><b>05</b> Built for Indian roads</div>
      <h2 class="h2" style="margin-top:14px" data-anim="rise">Potholes, <span class="it" style="color:var(--flame)">monsoon,</span> 45°.</h2></div>
      <p class="lead" data-anim="up">We don't test on a track. We test on the roads you'll ride on: broken tarmac, flooded underpasses and a June afternoon.</p>
    </div>
    <div class="roads__grid">
      <div class="roads__sticky">
        <div class="roads__frame" id="roadsFrame">
          <img src="<?= e(base_url('assets/scutie_light.webp')) ?>" alt="Hazra scooter body and frame" style="object-position:60% 70%">
          <img src="<?= e(base_url('assets/dark_scutie.webp')) ?>" alt="Hazra scooter suspension" style="object-position:30% 70%" loading="lazy">
          <img src="<?= e(base_url('assets/storm.webp')) ?>" alt="Hazra scooter in wet weather" style="object-position:50% 50%" loading="lazy">
          <div class="cut cut--tl"><span class="tag" id="roadsTag">01 / 03</span></div>
          <div class="roads__read" id="roadsRead"></div>
        </div>
      </div>
      <div class="roads__steps" id="roadsSteps">
        <?php foreach ($roads as $i => [$k, $t, $d, $v, $u, $tags]): ?>
          <article class="rstep" data-k="<?= e($k) ?>" data-v="<?= e($v) ?>" data-u="<?= e($u) ?>"><span class="rstep__n">0<?= $i + 1 ?></span>
            <div class="kicker"><b>●</b> <?= e($k) ?></div><h3><?= e($t) ?></h3><p><?= e($d) ?></p>
            <ul><?php foreach ($tags as $tg): ?><li class="tag"><?= e($tg) ?></li><?php endforeach; ?></ul></article>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</section>

<!-- ══════════ UP CLOSE — hotspots ══════════ -->
<section class="close" id="upclose">
  <div class="wrap">
    <div class="head">
      <div><div class="kicker scr"><b>06</b> Up close</div>
      <h2 class="h2" style="margin-top:14px" data-anim="clip">The parts you <span class="it grad">feel.</span></h2></div>
      <p class="lead" data-anim="up">Tap a hotspot — or just watch, it walks itself through.</p>
    </div>
    <div class="close__grid">
      <div class="close__img" id="cimg" data-anim="iris" data-cursor="Tap">
        <img src="<?= e(base_url('assets/scutie_light.webp')) ?>" alt="Hazra scooter detail view">
      </div>
      <div class="close__panel" data-anim="right">
        <div class="close__body" id="cbody"></div>
        <div class="close__nav" id="cnav"></div>
      </div>
    </div>
  </div>
</section>

<!-- ══════════ DARK BLOCK ══════════ -->
<div class="dark">
<section class="calc" id="savings">
  <div class="wrap">
    <div class="kicker scr"><b>07</b> Running-cost calculator</div>
    <h2 class="h2" style="margin-top:14px" data-anim="clip">What petrol is <span class="it" style="color:var(--orange)">really</span> costing you.</h2>
    <div class="calc__grid">
      <div data-anim="left">
        <label for="km">Daily ride <output id="oKm">40 km</output></label>
        <input class="range" id="km" type="range" min="5" max="150" value="40">
        <label for="pet">Petrol price <output id="oPet">₹105 / L</output></label>
        <input class="range" id="pet" type="range" min="90" max="120" value="105">
        <label for="unit">Electricity tariff <output id="oUnit">₹8 / unit</output></label>
        <input class="range" id="unit" type="range" min="4" max="14" value="8">
        <label for="yrs">Years of riding <output id="oYr">4 years</output></label>
        <input class="range" id="yrs" type="range" min="1" max="10" value="4">
        <div class="bars">
          <div><span>Petrol</span><i style="--bc:#f3efe7;--w:100%"></i><span id="tP">₹0</span></div>
          <div><span>Hazra EV</span><i style="--bc:var(--flame);--w:10%" id="bE"></i><span id="tE">₹0</span></div>
        </div>
        <p class="calc__note">Monthly running cost at 30 riding days. Assumes a petrol scooter at 45 km/L and an EV using ~3 units per 100 km. Estimate only.</p>
      </div>
      <div class="calc__out" data-anim="scale">
        <div class="calc__cell calc__cell--big"><span>What you keep in <em id="yrTxt" style="font-style:normal">4 years</em></span><b id="sYears">₹0</b></div>
        <div class="calc__cell"><span>Per month</span><b id="sMonth">₹0</b></div>
        <div class="calc__cell"><span>Cost per km</span><b id="sKm">₹0</b></div>
        <div class="calc__cell"><span>CO₂ avoided / yr</span><b id="sCo2">0 kg</b></div>
        <div class="calc__cell"><span>Trees' worth</span><b id="sTree">0</b></div>
      </div>
    </div>
  </div>
</section>

<section class="batt">
  <div class="wrap">
    <div class="kicker scr"><b>08</b> Choose your battery</div>
    <h2 class="h2" style="margin-top:14px" data-anim="blur">Graphene or <span class="it grad">lithium?</span></h2>
    <div class="batt__grid">
      <div class="flip" tabindex="0" role="button" aria-label="Lead-graphene details" data-anim="left" data-cursor="Flip">
        <div class="flip__f">
          <div class="cell-ico"><i style="--k:0;--c:var(--orange)"></i><i style="--k:1;--c:var(--orange)"></i><i style="--k:2;--c:var(--orange)"></i><i style="--k:3;--c:var(--orange)"></i></div>
          <div><h3>Lead<br>Graphene</h3><p style="opacity:.7;margin:10px 0 18px">The value pick. Lower upfront price, tough in heat, easy to replace.</p><span class="flip__cta"><i data-lucide="rotate-3d"></i> Tap to compare</span></div>
        </div>
        <div class="flip__b">
          <h3 style="font-size:36px">Graphene</h3>
          <ul><li>Typical pack <b>60V / 32AH</b></li><li>Charge time <b>6–8 h</b></li><li>Cycle life <b>~600</b></li><li>Weight <b>Heavier</b></li><li>Best for <b>Value</b></li></ul>
          <span class="flip__cta"><i data-lucide="rotate-ccw"></i> Tap to flip back</span>
        </div>
      </div>
      <div class="flip" tabindex="0" role="button" aria-label="Lithium-ion details" data-anim="right" data-cursor="Flip">
        <div class="flip__f">
          <div class="cell-ico"><i style="--k:0;--c:var(--blue)"></i><i style="--k:1;--c:var(--blue)"></i><i style="--k:2;--c:var(--blue)"></i><i style="--k:3;--c:var(--blue)"></i></div>
          <div><h3>Lithium<br>Ion</h3><p style="opacity:.7;margin:10px 0 18px">The range pick. Lighter, faster to charge, lasts years longer.</p><span class="flip__cta"><i data-lucide="rotate-3d"></i> Tap to compare</span></div>
        </div>
        <div class="flip__b">
          <h3 style="font-size:36px">Li‑ion</h3>
          <ul><li>Typical pack <b>72V / 45AH</b></li><li>Charge time <b>4–5 h</b></li><li>Cycle life <b>~1,500+</b></li><li>Weight <b>Lighter</b></li><li>Best for <b>Range</b></li></ul>
          <span class="flip__cta"><i data-lucide="rotate-ccw"></i> Tap to flip back</span>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ══════════ HOLD THE PACK — drag-to-rotate 3D battery (pure CSS 3D) ══════════ -->
<section class="pack" id="pack">
  <div class="wrap">
    <div class="kicker scr"><b>09</b> Hold the pack</div>
    <div class="pack__grid">
      <div>
        <h2 class="h2" style="margin:14px 0 18px" data-anim="blur">Turn it <span class="it" style="color:var(--orange)">over.</span></h2>
        <p style="opacity:.7;margin-bottom:26px;max-width:440px">The same swappable lithium pack sits under every highway-speed Hazra. Grab it, spin it, look for the seams. There aren't many.</p>
        <div class="pack__read" id="packRead" aria-live="polite"></div>
        <div class="pack__specs">
          <div><b>72<small>V</small></b><span>Nominal</span></div>
          <div><b>45<small>AH</small></b><span>Capacity</span></div>
          <div><b>3.24<small>KWH</small></b><span>Energy</span></div>
          <div><b>1,500<small>+</small></b><span>Charge cycles</span></div>
        </div>
      </div>
      <div class="pack__stage" id="packStage" tabindex="0" role="img" aria-label="3D battery pack. Drag, or use the arrow keys, to rotate." data-cursor="Drag">
        <div class="box" id="box">
          <div class="face f-front"><div class="fhead"><b>HAZRA</b><small>LI‑ION · SWAPPABLE</small></div><div class="fbig">72<small>V</small></div><div><div class="fstripe"></div><div class="frow2" style="margin-top:12px"><span>45 AH</span><span>3.24 KWH</span></div></div></div>
          <div class="face f-back"><div class="fhead"><b>SPEC PLATE</b><small>SN HZ‑72‑0045‑2611</small></div><ul class="plate"><li>Nominal<b>72 V</b></li><li>Capacity<b>45 Ah</b></li><li>Charge<b>84 V · 8 A</b></li><li>Rating<b>IP67</b></li></ul><div class="barcode"></div></div>
          <div class="face f-right fins"><span class="vlab">COOLING FINS</span></div>
          <div class="face f-left"><span class="vlab">BMS · 20S</span><div class="leds"><i style="--k:0"></i><i style="--k:1"></i><i style="--k:2"></i><i style="--k:3"></i></div></div>
          <div class="face f-top"><div class="handle"></div><div class="pins"><i></i><i></i><i></i></div></div>
          <div class="face f-bot">IP67 · SEALED</div>
        </div>
        <span class="pack__hint" id="packHint"><i data-lucide="hand"></i> Drag to rotate</span>
      </div>
    </div>
  </div>
</section>

<!-- ══════════ SMART FEATURES — live instrument cluster ══════════ -->
<section class="smart" id="smart">
  <div class="wrap">
    <div class="kicker scr"><b>10</b> Smart features</div>
    <h2 class="h2" style="margin-top:14px" data-anim="clip">A dash that <span class="it grad">talks back.</span></h2>
    <div class="smart__grid">
      <div id="sfeats" role="tablist" aria-label="Smart features"></div>
      <div class="dash" data-anim="tilt"><div class="dash__body"><div class="dash__screen" id="dash">
        <div class="dash__top"><span id="dClock">09:41</span><span class="dash__icons"><span class="dash__ico" id="dBt"><i data-lucide="bluetooth"></i></span><span class="dash__ico" id="dLock"><i data-lucide="lock"></i></span><span class="dash__ico" id="dApp"><i data-lucide="smartphone"></i></span><span>87%</span></span></div>
        <div class="dash__mid">
          <div class="dash__msg" id="dMsg"></div>
          <svg class="dash__arc" viewBox="0 0 200 115" aria-hidden="true"><path class="trk" d="M20,105 A80,80 0 0 1 180,105"/><path class="val" id="dArc" d="M20,105 A80,80 0 0 1 180,105"/></svg>
          <div class="dash__read"><b id="dSpd">0</b><small>KM/H</small></div>
        </div>
        <div class="dash__bot"><span>ODO <b>03,812</b></span><span class="dash__mode" id="dMode"><i>ECO</i><i>CITY</i><i>SPORT</i></span><span>RANGE <b id="dRng">142</b></span></div>
      </div></div></div>
    </div>
  </div>
</section>
</div>

<?php
$numFeatured = count($featuredProducts);
if ($numFeatured > 0):
$countWords = [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight'];
$wayWord = $countWords[$numFeatured] ?? $numFeatured;
$maxRange = max(array_map(fn($fp) => (int)($fp['range_km'] ?? 0), $featuredProducts)) ?: 1;
$featCats = array_values(array_unique(array_filter(array_map(fn($fp) => ucfirst(trim((string)($fp['category'] ?? ''))), $featuredProducts))));
?>
<!-- ══════════ FEATURE WINDOW — spec ledger ══════════ -->
<section class="lineup" id="features">
  <div class="wrap">
    <div class="head" style="margin-bottom:0">
      <div><div class="kicker scr"><b>11</b> The feature window</div>
      <h2 class="h2" style="margin-top:14px" data-anim="rise">One frame, <span class="it" style="color:var(--violet)"><?= e($wayWord) ?> ways to ride.</span></h2></div>
      <?php if (count($featCats) > 1): ?>
        <div class="chips" id="lchips" role="group" aria-label="Filter by category">
          <button class="chip on" type="button" data-c="All">All</button>
          <?php foreach ($featCats as $fc): ?><button class="chip" type="button" data-c="<?= e($fc) ?>"><?= e($fc) ?></button><?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <div class="lrows" id="lrows">
      <div class="lhead"><span>#</span><span>Model</span><span>Built for</span><span>Range</span><span>Top</span><span>Battery</span><span>Finish</span><span></span></div>
      <?php foreach ($featuredProducts as $idx => $fp):
        $colors = $productColorsMap[$fp['id']] ?? [];
        $colorHex = !empty($colors[0]['argb']) ? hz_hex($colors[0]['argb']) : 'var(--violet)';
        $colorName = !empty($colors[0]['name']) ? $colors[0]['name'] : 'Signature';
        $imgSrc = !empty($fp['hero_image']) ? $fp['hero_image'] : 'assets/scooters/hazra_broucher_6_scooter_9.png';
        $rk = (int)($fp['range_km'] ?? 0);
        $sp = (int)($fp['top_speed_kmph'] ?? 0);
        $cat = ucfirst(trim((string)($fp['category'] ?? '')));
      ?>
        <a class="lrow" href="<?= e(hz_product_url($fp)) ?>" style="--c:<?= e($colorHex) ?>" data-c="<?= e($cat) ?>" data-img="<?= e(base_url($imgSrc)) ?>">
          <span class="lrow__n"><?= str_pad((string)($idx + 1), 2, '0', STR_PAD_LEFT) ?></span>
          <span class="lrow__name"><i></i><?= e($fp['name']) ?></span>
          <span class="lrow__cat"><?php if ($cat !== ''): ?><span><?= e($cat) ?></span><?php endif; ?><?php if (!empty($fp['model_code'])): ?><span><?= e($fp['model_code']) ?></span><?php endif; ?></span>
          <span class="lbar"><i style="--w:<?= $rk > 0 ? round($rk / $maxRange * 100) : 0 ?>%;--d:<?= $idx * .08 ?>s"></i><?= $rk > 0 ? $rk . ' km' : '—' ?></span>
          <span class="lrow__v"><?= $sp > 0 ? $sp : '—' ?><small>km/h</small></span>
          <span class="lrow__v"><?= !empty($fp['battery_capacity']) ? e(trim($fp['battery_capacity'])) : '—' ?><small>battery</small></span>
          <span class="lrow__v"><?= e($colorName) ?><small><?= count($colors) ?> colour<?= count($colors) === 1 ? '' : 's' ?></small></span>
          <span class="arr"><i data-lucide="arrow-up-right"></i></span>
        </a>
      <?php endforeach; ?>
    </div>
    <p class="sample-note">Hover a row to preview · specifications vary by configuration and location</p>
  </div>
</section>
<?php endif; ?>

<!-- ══════════ WHY — standard on every Hazra ══════════ -->
<section class="std" id="standard">
  <div class="wrap">
    <div class="head">
      <div><div class="kicker scr"><b>12</b> Why Hazra Electrical Bike</div>
      <h2 class="h2" style="margin-top:14px" data-anim="clip">Premium where <span class="it grad">it matters most.</span></h2></div>
      <div class="std__side" data-anim="up">
        <p class="lead">Clean design, stable range, quiet power and service confidence &mdash; tuned for everyday Indian riding, not for a spec sheet.</p>
        <a class="hbtn hbtn--ink mag" href="#test-ride">Start with a test ride <i data-lucide="bike"></i></a>
      </div>
    </div>
    <div class="std__grid" id="stdGrid">
      <?php
      $whyItems = [
          ['wind', 'Smooth control', 'Quiet riding tuned for city traffic and everyday control.'],
          ['battery-charging', 'Range confidence', 'Li&#8209;ion and lead&#8209;graphene packs, both charged from a wall socket.'],
          ['shield-check', 'Built tough', 'Durable frame, confident braking, dealer&#8209;backed service readiness.'],
          ['armchair', 'Daily comfort', 'Comfortable ergonomics and simple controls across the model family.'],
          ['map-pin', 'Dealer network', 'City&#8209;wise test rides and a dealership structure that keeps growing.'],
          ['sparkles', 'Premium finish', 'Projector LED, hydraulic suspension, modern city&#8209;ready detailing.'],
      ];
      foreach ($whyItems as $i => [$ic, $t, $d]): ?>
        <div class="stile" style="--d:<?= $i * .1 ?>s"><span class="stile__n">0<?= $i + 1 ?></span><span class="stile__ico"><i data-lucide="<?= $ic ?>"></i></span><h3><?= $t ?></h3><p><?= $d ?></p></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<div class="band band--rev" aria-hidden="true"><div class="band__skew"><div class="band__track" id="band2">
  <span>Easy charging</span><span>Dealer network</span><span>Warranty support</span><span>Test ride</span><span>Everyday range</span><span>Quiet power</span>
</div></div></div>

<?php
$cmpCols = ['Hazra', 'Typical EV', 'Petrol scooter'];
$cmpRows = [
    ['Running cost / km', '₹0.24', '₹0.30', '₹2.30'],
    ['Warranty', 'Up to 5 yrs', '3 yrs', '2 yrs'],
    ['Battery choice', 'Li‑ion or graphene', 'Li‑ion only', '—'],
    ['Charges from a wall socket', 1, 1, 0],
    ['Licence‑free model', 1, 0, 0],
    ['Service network', '400+ dealers', 'Metro‑first', 'Everywhere'],
    ['Silent at the lights', 1, 1, 0],
    ['Tailpipe emissions', 'Zero', 'Zero', '~2.3 kg CO₂ / L'],
];
$cmpCell = function ($v, $r, $c, $cls = '') {
    $d = ($r - 1) * .07 + ($c - 1) * .05;
    $inner = $v === 1 ? '<span class="ok">✓</span>Yes' : ($v === 0 ? '<span class="no">✕</span>No' : e((string)$v));
    return '<div class="cmp__c ' . $cls . ($c === 2 ? ' us' : '') . '" style="grid-row:' . $r . ';grid-column:' . $c . ';--d:' . $d . 's">' . $inner . '</div>';
};
// SAMPLE reviews — replace with the live Google Places feed before launch.
$reviews = [
    ['Rohit S.', 'Ghaziabad', 5, 'Three months, 3,800 km. Office and back on one charge with range to spare. Service at the dealer was quick too.', '2 weeks ago'],
    ['Priya M.', 'Lucknow', 5, 'So quiet I hear birds on my morning ride. My petrol bill went from ₹2,500 to basically nothing.', '1 month ago'],
    ['Arjun K.', 'Jaipur', 4, 'Good value. Graphene battery is heavy but has been totally reliable through a 45° summer.', '3 weeks ago'],
    ['Sneha D.', 'Kolkata', 5, 'Test ride was booked in 10 minutes and the dealer explained everything about charging. Very happy.', '5 days ago'],
    ['Imran A.', 'Delhi', 5, 'Fit and finish feel premium. Projector headlamp is brilliant on unlit roads.', '1 week ago'],
    ['Kavita R.', 'Patna', 4, 'Perfect for my daughter for college. No licence needed and easy to handle.', '2 months ago'],
    ['Vikram P.', 'Indore', 5, 'Hydraulic suspension handles our potholes better than my old petrol scooter.', '1 month ago'],
    ['Ananya B.', 'Bhopal', 5, 'Got the violet colour. Everyone asks about it at the parking!', '4 days ago'],
];
$avc = ['#7b2ff7', '#f0532b', '#12a5e0', '#a41fbf', '#f7941d', '#3a1a6b'];
$rcard = fn($r) => '<article class="rcard"><div class="rcard__top"><span class="av" style="--c:' . $avc[mb_strlen($r[0]) % 6] . '">' . e(mb_substr($r[0], 0, 1)) . '</span><div><b>' . e($r[0]) . '</b><small>' . e($r[1]) . '</small></div><span class="stars">' . str_repeat('★', $r[2]) . str_repeat('☆', 5 - $r[2]) . '</span></div><p>“' . e($r[3]) . '”</p><div class="rcard__meta"><span>Sample review</span><span>' . e($r[4]) . '</span></div></article>';
$rrow = fn($a) => implode('', array_map($rcard, $a));
// PLACEHOLDER certifications — owner to confirm before launch.
$seals = [
    ['ARAI', 'type approved', 'Homologated · tested · road legal · ', 'ARAI type approval', 'Every highway-speed model is tested and certified before it reaches a showroom.', -6],
    ['ISO', '9001 : 2015', 'Quality managed · audited plant · ', 'ISO-certified assembly', 'Audited processes on the assembly line, from frame weld to final check.', 5],
    ['5 YR', 'warranty', 'Motor · controller · battery · ', 'Up to five years of cover', 'Free warranty on the big three components, with paid extensions.', -3],
    ['26K+', 'riders', 'Eighteen states · and counting · ', 'Riders, not renders', 'Twenty-six thousand scooters delivered, and still on the road.', 7],
];
?>
<!-- ══════════ WHY CHOOSE HAZRA — comparison ══════════ -->
<section class="why" id="compare">
  <div class="wrap">
    <div class="head">
      <div><div class="kicker scr"><b>13</b> Why choose Hazra</div>
      <h2 class="h2" style="margin-top:14px" data-anim="left">Side by <span class="it" style="color:var(--flame)">side.</span></h2></div>
      <p class="lead" data-anim="up">How a Hazra compares with a typical electric scooter and a petrol one.</p>
    </div>
    <div class="cmpwrap"><div class="cmp" id="cmp"><div class="cmp__hl" style="grid-row:1 / span <?= count($cmpRows) + 1 ?>"></div><?php
      foreach (array_merge([''], $cmpCols) as $c => $h) echo $cmpCell($h, 1, $c + 1, 'h');
      foreach ($cmpRows as $r => $row) foreach ($row as $c => $v) echo $cmpCell($v, $r + 2, $c + 1, $c ? '' : 'k');
    ?></div></div>
    <p class="sample-note">Indicative figures. Running cost assumes a home electricity tariff.</p>
  </div>
</section>

<!-- ══════════ RATING + REVIEWS (SAMPLE content — wire to Google Places) ══════════ -->
<section class="rev" id="reviews">
  <div class="wrap rev__head">
    <div>
      <div class="kicker scr"><b>14</b> What riders say</div>
      <h2 class="h2" style="margin-top:14px" data-anim="up">Rated by riders, <span class="it" style="color:var(--flame)">not ads.</span></h2>
      <p class="sample-note">Sample data · connect Google Places for live reviews</p>
    </div>
    <div class="gscore" id="gscore" data-anim="scale">
      <div class="gscore__big">
        <b>4.8</b>
        <span class="gstars" style="--pct:96%">★★★★★</span>
        <small>1,284 reviews</small>
      </div>
      <div class="gbars">
        <div>5<i style="--w:84%;--d:.1s"></i>84%</div>
        <div>4<i style="--w:10%;--d:.2s"></i>10%</div>
        <div>3<i style="--w:3%;--d:.3s"></i>3%</div>
        <div>2<i style="--w:1%;--d:.4s"></i>1%</div>
        <div>1<i style="--w:2%;--d:.5s"></i>2%</div>
      </div>
      <div class="gscore__foot">
        <span class="glogo"><svg width="20" height="20" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9 3.6l6.7-6.7C35.6 2.4 30.2 0 24 0 14.6 0 6.6 5.4 2.6 13.2l7.8 6C12.3 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.1 24.6c0-1.6-.1-3.1-.4-4.6H24v9h12.4c-.5 2.9-2.2 5.3-4.6 7l7.4 5.7c4.3-4 6.9-9.9 6.9-17.1z"/><path fill="#FBBC05" d="M10.4 28.8a14.5 14.5 0 0 1 0-9.6l-7.8-6A24 24 0 0 0 0 24c0 3.9.9 7.5 2.6 10.8l7.8-6z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.4-5.7c-2.1 1.4-4.8 2.3-8.5 2.3-6.3 0-11.7-4.1-13.6-9.7l-7.8 6C6.6 42.6 14.6 48 24 48z"/></svg>Google Reviews</span>
        <a class="hbtn hbtn--ink mag" href="https://www.google.com/search?q=Hazra+Electrical+Bike+Bardhaman" target="_blank" rel="noopener noreferrer" style="padding:12px 18px">Write a review <i data-lucide="pen-line"></i></a>
      </div>
    </div>
  </div>
  <div class="rmarq" id="rmarq" data-cursor="Pause">
    <div class="rrow"><?= str_repeat($rrow(array_slice($reviews, 0, 4)), 2) ?></div>
    <div class="rrow rrow--rev"><?= str_repeat($rrow(array_slice($reviews, 4)), 2) ?></div>
  </div>
</section>

<!-- ══════════ PROOF OVER PROMISES — stamped seals (PLACEHOLDER, confirm before launch) ══════════ -->
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
  <filter id="ink"><feTurbulence type="fractalNoise" baseFrequency=".85" numOctaves="2" result="n"/><feDisplacementMap in="SourceGraphic" in2="n" scale="3"/></filter>
  <defs><path id="sealp" d="M100,100 m-80,0 a80,80 0 1,1 160,0 a80,80 0 1,1 -160,0"/></defs>
</svg>
<section class="proof" id="proof">
  <div class="wrap">
    <div class="head">
      <div><div class="kicker scr"><b>15</b> Proof over promises</div>
      <h2 class="h2" style="margin-top:14px" data-anim="blur">Stamped, <span class="it" style="color:var(--flame)">not claimed.</span></h2></div>
      <p class="lead" data-anim="up">The certificates, the warranty and the number of riders still on the road.</p>
    </div>
    <div class="proof__row" id="proofRow">
      <?php foreach ($seals as $i => [$c, $s, $ring, $h, $p, $rot]): ?>
        <div class="seal">
          <div class="seal__disc" style="--d:<?= $i * .35 ?>s;--r:<?= $rot ?>deg">
            <svg class="seal__ring" viewBox="0 0 200 200" aria-hidden="true"><circle cx="100" cy="100" r="97" stroke-width="3"/><circle cx="100" cy="100" r="64" stroke-width="1.5"/>
              <text><textPath href="#sealp" textLength="498" lengthAdjust="spacing"><?= e($ring) ?></textPath></text></svg>
            <div class="seal__core"><?= e($c) ?><small><?= e($s) ?></small></div></div>
          <h3><?= e($h) ?></h3><p><?= e($p) ?></p></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ══════════ JOURNEY ══════════ -->
<section class="jour">
  <div class="wrap">
    <div class="head">
      <div><div class="kicker scr"><b>16</b> From showroom to street</div>
      <h2 class="h2" style="margin-top:14px" data-anim="clip">Four steps to <span class="it grad">your keys.</span></h2></div>
    </div>
    <div class="jour__wrap" id="jour">
      <svg class="jour__svg" preserveAspectRatio="none" viewBox="0 0 1000 400" aria-hidden="true"><path id="jpath" vector-effect="non-scaling-stroke" d="M60,80 C200,80 220,320 380,320 S560,80 640,80 S820,320 960,320"/></svg>
      <div class="jour__steps">
        <div class="step" data-anim="tilt" style="--d:0s"><span class="step__n">01</span><span class="step__ico"><i data-lucide="calendar-check"></i></span><h3>Book a test ride</h3><p>Pick a model and a dealer. We call back within a working day.</p></div>
        <div class="step" data-anim="tilt" style="--d:.12s"><span class="step__n">02</span><span class="step__ico"><i data-lucide="bike"></i></span><h3>Ride it your way</h3><p>Your route, your traffic. Bring the person who'll ride pillion.</p></div>
        <div class="step" data-anim="tilt" style="--d:.24s"><span class="step__n">03</span><span class="step__ico"><i data-lucide="file-check-2"></i></span><h3>Finance &amp; paperwork</h3><p>EMI options, registration and insurance handled at the dealership.</p></div>
        <div class="step" data-anim="tilt" style="--d:.36s"><span class="step__n">04</span><span class="step__ico"><i data-lucide="shield-check"></i></span><h3>Register warranty</h3><p>Activate free or extended cover in the app and you're set.</p></div>
      </div>
    </div>
  </div>
</section>

<!-- ══════════ QUICK ACTIONS ══════════ -->
<section class="qa">
  <div class="wrap">
    <div class="qa__grid">
      <a class="qtile" href="#test-ride" style="--qc:var(--flame)" data-anim="up" data-cursor="Go"><span class="qtile__ico"><i data-lucide="bike"></i></span><div><small>Free · 20 min</small><h3>Book test ride</h3></div></a>
      <a class="qtile" href="<?= e(base_url('products')) ?>" style="--qc:var(--violet);--d:.06s" data-anim="up" data-cursor="Go"><span class="qtile__ico"><i data-lucide="git-compare-arrows"></i></span><div><small>Side by side</small><h3>Compare models</h3></div></a>
      <a class="qtile" href="<?= e(base_url('warranty-free')) ?>" style="--qc:var(--blue);--d:.12s" data-anim="up" data-cursor="Go"><span class="qtile__ico"><i data-lucide="shield-check"></i></span><div><small>Takes 2 min</small><h3>Register warranty</h3></div></a>
      <a class="qtile" href="<?= e(base_url('contact')) ?>" style="--qc:var(--magenta);--d:.18s" data-anim="up" data-cursor="Go"><span class="qtile__ico"><i data-lucide="headset"></i></span><div><small>Mon–Sat</small><h3>Get support</h3></div></a>
      <a class="qtile" href="<?= e(base_url('become-a-dealer')) ?>" style="--qc:var(--orange);--d:.24s" data-anim="up" data-cursor="Go"><span class="qtile__ico"><i data-lucide="store"></i></span><div><small>Grow with us</small><h3>Become a dealer</h3></div></a>
    </div>
  </div>
</section>

<!-- ══════════ NEWSROOM ══════════ -->
<section class="news" id="news">
  <div class="wrap">
    <div class="fillt" data-fill>Newsroom</div>
    <div class="head" style="margin-top:26px">
      <div>
        <div class="kicker scr"><b>17</b> Newsroom</div>
        <h2 class="news__title" data-anim="up">Smart battery technology. Confident performance. <span class="it">Designed for everyday India.</span></h2>
      </div>
      <a class="hbtn hbtn--line mag" href="<?= e(base_url('blog')) ?>">All newsroom stories <i data-lucide="arrow-right"></i></a>
    </div>
    <div class="bento" id="bento">
      <?php
      $bento = [
          ['hazra_broucher_6_scooter_14.png', '38% 62%', 'var(--violet)', 'battery-charging', 'Battery', 'Range confidence', 'Battery support built for daily Indian roads.', 'Battery pack detail', 'rise'],
          ['hazra_broucher_6_scooter_16.png', '72% 34%', 'var(--blue)', 'zap', 'Control', 'Smooth control', 'Quiet, predictable riding for daily city traffic.', 'Cockpit and controls', 'clip'],
          ['hazra_broucher_6_scooter_12.png', '24% 78%', 'var(--magenta)', 'map-pin', 'Network', 'Dealer support', 'Built around service reach, diagnostics and local ownership confidence.', 'Dealer handover', 'up'],
          ['hazra_broucher_6_scooter_9.png', '84% 66%', 'var(--flame)', 'shield-check', 'Warranty', 'Ride protection', 'Durable engineering, dependable warranty, safer everyday mobility.', 'Suspension and warranty seal', 'up'],
      ];
      foreach ($bento as $i => [$img, $pos, $tint, $ic, $tag, $t, $d, $alt, $anim]): ?>
        <article class="ncard" style="--pos:<?= $pos ?>;--tint:<?= $tint ?>;--d:<?= $i * .08 ?>s" data-anim="<?= $anim ?>">
          <div class="ncard__img"><img src="<?= e(base_url('assets/scooters/' . $img)) ?>" alt="<?= e($alt) ?>" loading="lazy" data-par></div>
          <div class="cut cut--tl"><span class="tag"><i data-lucide="<?= $ic ?>"></i><?= e($tag) ?></span></div>
          <h3><?= e($t) ?></h3><p><?= e($d) ?></p>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ══════════ INSIGHTS — journal ══════════ -->
<?php
$homeBlogs = [];
try {
    $homeBlogs = db_fetch_all(
        "SELECT * FROM posts WHERE type = 'blog' AND status = 'published' ORDER BY is_featured DESC, published_at DESC LIMIT 3"
    );
} catch (Throwable $e) {}
$defaultImages = [
    'assets/scooters/hazra_broucher_6_scooter_16.png',
    'assets/scooters/hazra_broucher_6_scooter_13.png',
    'assets/scooters/hazra_broucher_6_scooter_15.png'
];
$journal = [];
if (!empty($homeBlogs)) {
    foreach ($homeBlogs as $i => $hb) {
        $journal[] = [
            'href' => base_url("blog/{$hb['slug']}"),
            'img' => !empty($hb['cover_image']) ? img_url($hb['cover_image']) : base_url($defaultImages[$i % 3]),
            'fallback' => base_url($defaultImages[$i % 3]),
            'cat' => ucwords(str_replace(['-', '_'], ' ', (string)($hb['category'] ?? 'EV Trends'))),
            'title' => $hb['title'],
            'excerpt' => $hb['excerpt'] ?? '',
            'date' => !empty($hb['published_at']) ? date('M d, Y', strtotime($hb['published_at'])) : '',
        ];
    }
} else {
    $journal = [
        ['href' => base_url('blog/battery-care-101'), 'img' => base_url($defaultImages[0]), 'fallback' => base_url($defaultImages[0]), 'cat' => 'EV Trends', 'title' => 'The Future of Urban Mobility Is Electric, Local, and Connected', 'excerpt' => 'Indian cities are moving to lighter, smarter two‑wheelers — and the shift is happening street by street, not in a press release.', 'date' => ''],
        ['href' => base_url('blog/city-riding-secrets'), 'img' => base_url($defaultImages[1]), 'fallback' => base_url($defaultImages[1]), 'cat' => 'Ownership', 'title' => 'Battery Care Guide for Everyday EV Scooter Riders', 'excerpt' => 'Six routines that add years to a pack — charge windows, storage heat, and the one habit most riders get wrong.', 'date' => ''],
        ['href' => base_url('blog/the-bardhaman-story'), 'img' => base_url($defaultImages[2]), 'fallback' => base_url($defaultImages[2]), 'cat' => 'Dealership', 'title' => 'Why EV Dealerships Are a High‑Growth Local Business', 'excerpt' => 'Demand signals, service revenue and local trust — what actually makes a two‑wheeler EV counter work.', 'date' => ''],
    ];
}
$jCats = array_values(array_unique(array_column($journal, 'cat')));
?>
<section class="blog" id="insights">
  <div class="wrap">
    <div class="fillt" data-fill>Journal</div>
    <div class="head" style="margin-top:26px;margin-bottom:0">
      <div>
        <div class="kicker scr"><b>18</b> Insights</div>
        <h2 class="news__title" data-anim="up">Insights shaping the future of <span class="it">electric mobility.</span></h2>
      </div>
      <?php if (count($jCats) > 1): ?>
        <div class="chips" id="chips"><button class="chip on" type="button" data-c="All">All</button><?php foreach ($jCats as $jc): ?><button class="chip" type="button" data-c="<?= e($jc) ?>"><?= e($jc) ?></button><?php endforeach; ?></div>
      <?php endif; ?>
    </div>
    <ul class="blist" id="blist">
      <?php foreach ($journal as $j): ?>
        <li class="brow" data-c="<?= e($j['cat']) ?>" data-img="<?= e($j['img']) ?>">
          <img class="thumb" src="<?= e($j['img']) ?>" alt="" loading="lazy" onerror="this.onerror=null;this.src='<?= e($j['fallback']) ?>';">
          <time><?= e($j['date'] ?: 'Journal') ?></time><span class="cat"><?= e($j['cat']) ?></span>
          <a href="<?= e($j['href']) ?>"><h3><?= e($j['title']) ?></h3><?php if ($j['excerpt'] !== ''): ?><p class="brow__d"><?= e($j['excerpt']) ?></p><?php endif; ?></a>
          <span class="rt">Read</span>
          <a class="arr" href="<?= e($j['href']) ?>" aria-label="Read: <?= e($j['title']) ?>"><i data-lucide="arrow-up-right"></i></a>
        </li>
      <?php endforeach; ?>
    </ul>
    <div style="margin-top:34px"><a class="hbtn hbtn--ink mag" href="<?= e(base_url('blog')) ?>">View blog <i data-lucide="arrow-right"></i></a></div>
  </div>
</section>

<!-- ══════════ FAQ ══════════ -->
<section class="faq" id="faq">
  <div class="wrap faq__grid">
    <div>
      <div class="kicker scr"><b>19</b> FAQ</div>
      <h2 class="h2" style="margin-top:14px" data-anim="left">Asked <span class="it">often.</span></h2>
      <p class="faq__lead" data-anim="up">Quick answers on scooters, ownership, charging and dealership support.</p>
      <a class="hbtn hbtn--line mag" href="<?= e(base_url('contact')) ?>" style="margin-top:24px">View all questions <i data-lucide="arrow-up-right"></i></a>
    </div>
    <div id="faqList">
      <?php
      $faqs = [
          ['Which scooter suits daily city commuting?', 'CHALO SMART PRO is the steady city pick. The right model still comes down to four things: daily distance, where you charge, rider load, and how much comfort you want on a broken road.'],
          ['How much do I save against a petrol scooter?', 'It moves with fuel price, distance, maintenance and riding style. Most daily commuters land between &#8377;1,400 and &#8377;2,600 a month; the savings calculator gives you a monthly and an annual figure from your own numbers.'],
          ['Can I charge at home?', 'Yes. Every model is designed for everyday charging off a normal household socket with the approved charger. A full charge takes 4&ndash;5 hours, which is an overnight, not a plan.'],
          ['How do I book a test ride?', 'Use any Book Test Ride button on this page. The team connects you to the closest Hazra EV touchpoint, usually the same day.'],
          ['Can I become a dealer?', 'Yes. Submit the dealer enquiry with your city, state and business details. Applications are reviewed against existing network coverage in your area.'],
          ['Where do I see all the models?', 'The collection above compares range, charging time, warranty and price across the line, and every model page carries a brochure download.'],
          ['Is EMI or finance available?', 'Finance partners support flexible ownership across most cities. Approval and terms follow the partner&#039;s own process &mdash; your dealer runs it with you at the counter.'],
      ];
      foreach ($faqs as $i => [$q, $a]): ?>
        <div class="faq__item" data-anim="up" style="--d:<?= $i * .06 ?>s"><button class="faq__q" type="button" aria-expanded="<?= $i === 0 ? 'true' : 'false' ?>"><span><?= $q ?></span><i></i></button><div class="faq__a"><div><p><?= $a ?></p></div></div></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ══════════ BOOK A TEST RIDE ══════════ -->
<section class="cta" id="test-ride">
  <div class="wrap">
    <div class="cta__box" data-anim="iris">
      <div>
        <div class="kicker" style="color:#ffffffcc;margin-bottom:18px"><b style="color:#fff">20</b> Book a test ride</div>
        <h2>Check out the offers <span class="it">you need.</span></h2>
        <p class="cta__note">Fifteen minutes on the seat answers more than any spec sheet.</p>
        <p class="cta__offer"><b>Season offer</b> Free first service &middot; on&#8209;road support</p>
      </div>
      <form class="form" id="rideForm" novalidate>
        <label class="fld"><span>Full name</span><input type="text" name="name" autocomplete="name" placeholder="Your name" required></label>
        <label class="fld"><span>Mobile number</span><input type="tel" name="phone" inputmode="numeric" autocomplete="tel" pattern="[0-9]{10}" placeholder="10&#8209;digit number" required></label>
        <label class="fld"><span>City</span><input type="text" name="city" autocomplete="address-level2" placeholder="Where you ride" required></label>
        <label class="cb"><input type="checkbox" name="whatsapp_consent" value="1"> I agree to receive updates about this enquiry on WhatsApp.</label>
        <button class="hbtn hbtn--ink" type="submit"><span>Submit lead</span> <i data-lucide="arrow-right"></i></button>
        <small>By submitting, you agree to be contacted by Hazra EV or an authorised partner.</small>
        <p class="form__ok" id="rideOk" role="status" aria-live="polite"></p>
      </form>
    </div>
  </div>
</section>

<!-- ══════════ FINAL CTA — scroll-scrubbed zoom ══════════ -->
<section class="fin" id="final">
  <div class="fin__pin">
    <div class="fin__img"><img src="<?= e(base_url('assets/test_drive.webp')) ?>" alt="" loading="lazy"></div>
    <div class="fin__txt wrap">
      <div class="kicker"><b>●</b> Hazra Electrical Bike</div>
      <h2 class="fin__h"><span class="ln"><span>Follow</span></span><span class="ln"><span><span class="it">elegant.</span></span></span></h2>
      <div class="fin__cta">
        <a class="hbtn hbtn--flame mag" href="#test-ride">Book a test ride <i data-lucide="arrow-right"></i></a>
        <a class="hbtn fin__line mag" href="<?= e(base_url('dealer-locator')) ?>">Find a dealer</a>
      </div>
    </div>
  </div>
</section>

</main>

<?php App::render('footer', [
    'v3Home' => true,
    'v3Js' => ['https://unpkg.com/lenis@1.1.13/dist/lenis.min.js', 'assets/js/v3/home.js'],
]); ?>
