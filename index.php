<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/orion-url.php';
require_once __DIR__ . '/includes/orion-attraction-tags.php';
require_once __DIR__ . '/Contact.php';

$navItems = [
    [
        'id' => 'attractions',
        'label' => 'Visit Orion',
        'href' => '#attractions',
        'dropdown' => orion_attraction_nav_dropdown_items(),
    ],
    ['id' => 'activities', 'label' => 'Activities', 'href' => '#activities'],
    ['id' => 'gallery', 'label' => 'Gallery', 'href' => '#gallery'],
    ['id' => 'map', 'label' => 'Map', 'href' => 'map.php'],
];

$attractions = [];
$activities = [];
$showcaseItems = [];

$pdo = orion_pdo();
if ($pdo) {
    try {
        $attractionRows = $pdo->query('SELECT tag, name, description, location, duration, contact_number, rating, images FROM attractions ORDER BY id DESC')->fetchAll();
        if ($attractionRows && count($attractionRows) > 0) {
            $mappedAttractions = [];
            foreach ($attractionRows as $row) {
                $imagesJson = $row['images'] ?? null;
                $decoded = is_string($imagesJson) ? json_decode($imagesJson, true) : null;
                $images = [];
                if (is_array($decoded) && !empty($decoded)) {
                    foreach ($decoded as $p) {
                        if (!is_string($p) || $p === '') continue;
                        $images[] = $p;
                    }
                }
                if (empty($images)) {
                    $images = [''];
                }
                $firstImage = (string)($images[0] ?? '');

                $ratingRaw = $row['rating'] ?? 0;
                $ratingFloat = is_numeric($ratingRaw) ? (float)$ratingRaw : 0.0;
                $ratingStr = rtrim(rtrim(number_format($ratingFloat, 1, '.', ''), '0'), '.');
                $rawTag = trim((string)($row['tag'] ?? ''));

                $mappedAttractions[] = [
                    'tag' => $rawTag,
                    'tagDisplay' => orion_attraction_tag_display($rawTag),
                    'filterKey' => orion_attraction_tag_slug($rawTag),
                    'name' => (string)($row['name'] ?? ''),
                    'desc' => (string)($row['description'] ?? ''),
                    'location' => (string)($row['location'] ?? ''),
                    'duration' => (string)($row['duration'] ?? ''),
                    'contact' => trim((string)($row['contact_number'] ?? '')),
                    'rating' => $ratingStr,
                    'images' => $images,
                    'image' => $firstImage,
                ];
            }
            $attractions = $mappedAttractions;
        }

        $activityRows = $pdo->query('SELECT title, description, images FROM activities ORDER BY id DESC')->fetchAll();
        if ($activityRows && count($activityRows) > 0) {
            $mappedActivities = [];
            foreach ($activityRows as $row) {
                $imagesJson = $row['images'] ?? null;
                $decoded = is_string($imagesJson) ? json_decode($imagesJson, true) : null;
                $images = [];
                if (is_array($decoded) && !empty($decoded)) {
                    foreach ($decoded as $p) {
                        if (!is_string($p) || $p === '') continue;
                        $images[] = $p;
                    }
                }

                $mappedActivities[] = [
                    'title' => (string)($row['title'] ?? ''),
                    'desc' => (string)($row['description'] ?? ''),
                    'icon' => '',
                    'images' => $images,
                ];
            }
            $activities = $mappedActivities;
        }

        // Showcase items (optional table)
        try {
            $showRows = $pdo->query('SELECT id, name, description, image, created_at FROM showcase_items ORDER BY id DESC LIMIT 30')->fetchAll();
            if (is_array($showRows) && count($showRows) > 0) {
                $mapped = [];
                foreach ($showRows as $row) {
                    $mapped[] = [
                        'name' => (string)($row['name'] ?? ''),
                        'description' => (string)($row['description'] ?? ''),
                        'image' => (string)($row['image'] ?? ''),
                        'created_at' => (string)($row['created_at'] ?? ''),
                    ];
                }
                $showcaseItems = $mapped;
            }
        } catch (Throwable $e) {
            // Ignore if table doesn't exist yet.
        }
    } catch (Throwable $e) {
        // If DB tables don't exist yet, keep arrays empty.
    }
}

/* Build unique tag filters from DB/demo attractions */
$chipTags = [];
$seen = [];
foreach ($attractions as $spot) {
    $key = (string)($spot['filterKey'] ?? '');
    if ($key === '' || isset($seen[$key])) {
        continue;
    }
    $seen[$key] = true;
    $chipTags[] = ['key' => $key, 'label' => (string)($spot['tagDisplay'] ?? $spot['tag'] ?? '')];
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Discover Orion, Bataan | Tourist Guide</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(orion_asset_url('assets/css/style.css'), ENT_QUOTES, 'UTF-8'); ?>">
</head>
<body>
    <header class="topbar">
        <div class="container nav-wrap">
            <a class="brand" href="#home">Orion Tourism</a>
            <?php
            $navIndexPrefix = '';
            require __DIR__ . '/includes/site-nav.php';
            ?>
        </div>
    </header>

    <section class="hero" id="home">
        <div class="hero-content">
            <p class="label">Welcome to Paradise</p>
            <h1>Discover the Beauty of Orion, Bataan</h1>
            <p class="subtitle">Experience breathtaking beaches, lush mountains, and rich history in one of the Philippines' most treasured destinations.</p>
            <div class="btn-row">
                <a class="btn btn-primary" href="#attractions">Explore Attractions</a>
                <a class="btn btn-outline" href="map.php">Map</a>
            </div>
        </div>
    </section>

    <section id="attractions">
        <div class="container">
            <p class="label">Must-Visit Destinations</p>
            <h2>Top Tourist Attractions</h2>
            <p class="subtitle">From pristine beaches to historic landmarks, explore the diverse beauty that Orion has to offer every visitor.</p>
            <div class="chips">
                <button class="chip active" type="button" data-filter="all">All</button>
                <?php foreach ($chipTags as $chipTag): ?>
                    <button class="chip" type="button" data-filter="<?= htmlspecialchars($chipTag['key']); ?>">
                        <?= htmlspecialchars($chipTag['label']); ?>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="attraction-grid">
                <?php if (count($attractions) === 0): ?>
                    <article class="card">
                        <h3>Input data</h3>
                        <p>No attractions found in database.</p>
                    </article>
                <?php endif; ?>
                <?php foreach ($attractions as $spot): ?>
                    <article class="card attraction" data-category="<?= htmlspecialchars((string)($spot['filterKey'] ?? strtolower(trim((string)($spot['tag'] ?? ''))))); ?>">
                        <?php
                            $images = [];
                            if (isset($spot['images']) && is_array($spot['images']) && count($spot['images']) > 0) {
                                $images = $spot['images'];
                            } else {
                                $fallback = (string)($spot['image'] ?? 'assets/images/img1.png');
                                $images = $fallback !== '' ? [$fallback] : ['assets/images/img1.png'];
                            }
                        ?>
                        <div class="attraction-carousel" data-carousel>
                            <div class="carousel-viewport">
                                <div class="carousel-slides">
                                    <?php foreach ($images as $imgRel): ?>
                                        <div class="carousel-slide">
                                            <img src="<?= htmlspecialchars($imgRel !== '' ? $imgRel : 'assets/images/img1.png'); ?>"
                                                 alt="<?= htmlspecialchars((string)($spot['name'] ?? 'Attraction')); ?>">
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php if (count($images) > 1): ?>
                                <button type="button" class="carousel-btn prev" aria-label="Previous image">‹</button>
                                <button type="button" class="carousel-btn next" aria-label="Next image">›</button>
                            <?php endif; ?>
                        </div>
                        <span class="spot-tag"><?= htmlspecialchars((string)($spot['tagDisplay'] ?? $spot['tag'])); ?></span>
                        <span class="spot-rating">★ <?= htmlspecialchars($spot['rating']); ?></span>
                        <h3><?= htmlspecialchars($spot['name']); ?></h3>
                        <p><?= htmlspecialchars($spot['desc']); ?></p>
                        <div class="meta">
                            <span><?= htmlspecialchars($spot['location']); ?></span>
                            <span><?= htmlspecialchars($spot['duration']); ?></span>
                        </div>
                        <?php
                            $contactDisplay = preg_replace('/\D/', '', (string)($spot['contact'] ?? ''));
                            if (strlen($contactDisplay) === 11) {
                        ?>
                        <div class="attraction-contact">
                            <span class="attraction-contact-label">Contact</span>
                            <span class="attraction-contact-value"><?= htmlspecialchars($contactDisplay, ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                        <?php } ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section id="showcase" class="showcase-section">
        <div class="container">
            <p class="label">Featured</p>
            <h2>Explore All History of Orion</h2>
            <p class="subtitle">A brief showcase of history of Orion Bataan</p>

            <div class="showcase-shell" data-showcase>
                <button class="showcase-arrow prev" type="button" aria-label="Previous">‹</button>
                <div class="showcase-viewport">
                    <div class="showcase-track">
                        <?php if (count($showcaseItems) === 0): ?>
                            <article class="showcase-card">
                                <div class="showcase-img-wrap">
                                    <img src="assets/images/img1.png" alt="Input data required">
                                </div>
                                <h3 class="showcase-title">Input data</h3>
                                <p class="showcase-desc">No showcase items found in database.</p>
                                <button class="showcase-btn" type="button" disabled>View More</button>
                            </article>
                        <?php endif; ?>
                        <?php foreach ($showcaseItems as $s): ?>
                            <?php
                                $sName = (string)($s['name'] ?? '');
                                $sDesc = (string)($s['description'] ?? '');
                                $sImg = (string)($s['image'] ?? 'assets/images/img1.png');
                                $sDescHtml = nl2br(htmlspecialchars($sDesc, ENT_QUOTES, 'UTF-8'));
                            ?>
                            <article class="showcase-card"
                                     tabindex="0"
                                     role="button"
                                     data-showcase-title="<?= htmlspecialchars($sName); ?>"
                                     data-showcase-desc="<?= htmlspecialchars($sDesc); ?>"
                                     data-showcase-desc-html="<?= htmlspecialchars($sDescHtml, ENT_QUOTES, 'UTF-8'); ?>"
                                     data-showcase-img="<?= htmlspecialchars($sImg); ?>">
                                <div class="showcase-img-wrap">
                                    <img src="<?= htmlspecialchars($sImg); ?>" alt="<?= htmlspecialchars($sName); ?>">
                                </div>
                                <h3 class="showcase-title"><?= htmlspecialchars($sName); ?></h3>
                                <p class="showcase-desc"><?= htmlspecialchars($sDesc); ?></p>
                                <button class="showcase-btn" type="button">View More</button>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </div>
                <button class="showcase-arrow next" type="button" aria-label="Next">›</button>
            </div>
            <div class="showcase-dots" data-showcase-dots aria-label="Showcase pagination"></div>
        </div>
    </section>

    <section id="activities">
        <div class="container">
            <p class="label">Things to Do</p>
            <h2>Exciting Activities Await</h2>
            <p class="subtitle">From thrilling adventures to peaceful retreats, Orion offers experiences for every type of traveler.</p>
            <div class="cards3">
                <?php if (count($activities) === 0): ?>
                    <article class="card activity-card">
                        <h3>Input data</h3>
                        <p>No activities found in database.</p>
                    </article>
                <?php endif; ?>
                <?php foreach ($activities as $item): ?>
                    <article class="card activity-card">
                        <?php
                            $activityImages = [];
                            if (isset($item['images']) && is_array($item['images']) && count($item['images']) > 0) {
                                $activityImages = $item['images'];
                            }
                        ?>
                        <?php if (!empty($activityImages)): ?>
                            <div class="activity-carousel" data-carousel>
                                <div class="carousel-viewport">
                                    <div class="carousel-slides">
                                        <?php foreach ($activityImages as $imgRel): ?>
                                            <div class="carousel-slide">
                                                <img src="<?= htmlspecialchars($imgRel); ?>" alt="<?= htmlspecialchars((string)($item['title'] ?? 'Activity')); ?>">
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <?php if (count($activityImages) > 1): ?>
                                    <button type="button" class="carousel-btn prev" aria-label="Previous image">‹</button>
                                    <button type="button" class="carousel-btn next" aria-label="Next image">›</button>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="icon"><?= htmlspecialchars(!empty($item['icon']) ? $item['icon'] : 'ACT'); ?></div>
                        <?php endif; ?>
                        <h3><?= htmlspecialchars($item['title']); ?></h3>
                        <p><?= htmlspecialchars($item['desc']); ?></p>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section id="gallery">
        <div class="container">
            <p class="label">Visual Journey</p>
            <h2>Photo Gallery</h2>
            <p class="subtitle">Capture the essence of Orion through stunning photographs from our beautiful destinations.</p>
            <div class="gallery-grid">
                <img src="assets/images/img5.png" class="gallery-main" alt="Orion scenic main gallery photo">
                <div class="gallery-side">
                    <img src="assets/images/img2.png" alt="Pristine beach with crystal clear waters">
                    <img src="assets/images/img3.png" alt="Breathtaking mountain landscapes">
                    <img src="assets/images/img1.png" alt="Secret waterfalls in the jungle">
                    <img src="assets/images/img4.png" alt="Historic World War II memorial">
                    <img src="assets/images/img6.png" alt="Magical sunset views over Manila Bay">
                </div>
            </div>
        </div>
    </section>

    <section id="vision-mission-objectives" class="vmo-section">
        <div class="container">
            <p class="label">Municipality Direction</p>
            <h2>Vision, Mission and Objectives</h2>
            <p class="subtitle">Guiding statements of the Municipality of Orion, Bataan.</p>

            <div class="vmo-grid">
                <article class="vmo-card">
                    <span class="vmo-badge">VS</span>
                    <h3>Vision</h3>
                    <p>The Municipality previously adapted the slogan SULONG UDYONG! The slogan stands for "Sumusulong, Umuusbong, Lumalagong Orion Ngayon na UDYONG!" The Filipino slogan captures the vision statement in English.</p>
                    <p>"A resilient municipality of empowered citizenry living in a vibrant economy sustained by a responsive and transparent leadership"</p>
                </article>

                <article class="vmo-card">
                    <span class="vmo-badge">MS</span>
                    <h3>Mission</h3>
                    <p>Providing quality Services and equal opportunities towards a sustainable economy.</p>
                </article>

                <article class="vmo-card">
                    <span class="vmo-badge">OB</span>
                    <h3>Objectives</h3>
                    <p>The Vision Statement for Municipality of Orion Serve as a description of the future state of the municipality as desired by its people, which is both realistic and achievable. The Vision Statement of the previous CLUP of Orion for 2005 to 2035 is:</p>
                    <p>We, the people of ORION, envision our municipality as a clean and green Agro-Industrial Center and the Development Gateway of Bataan, where God-loving and empowered citizens dwell in a well-planned, reliable, attractive and environment-friendly community, with a productive and self-reliant economy, guided by an empowered and development-oriented local government.</p>
                </article>
            </div>
        </div>
    </section>

    <section>
        <div class="container">
            <div class="cta-panel">
                <div>
                    <h3>Ready to Experience Orion?</h3>
                    <div class="btn-row btn-row-left">
                        <button type="button" class="btn btn-outline" id="contact-us-btn" data-contact-open>Contact Us</button>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <footer class="footer">
        <div class="container">
            <div class="footer-grid">
                <div>
                    <h4>Orion Tourism</h4>
                    <p>Your gateway to discovering the natural beauty and rich heritage of Orion, Bataan, Philippines.</p>
                </div>
                <div>
                    <h4>Quick Links</h4>
                    <?php foreach ($navItems as $item): ?>
                        <a href="<?= htmlspecialchars($item['href']); ?>"><?= htmlspecialchars($item['label']); ?></a>
                    <?php endforeach; ?>
                </div>
                <div>
                    <h4>Popular Spots</h4>
                    <p>Orion Beach Resort</p>
                    <p>Mount Samat Shrine</p>
                    <p>Tarak Ridge</p>
                    <p>Hidden Waterfalls</p>
                    <p>Manila Bay Sunset</p>
                </div>
                <div>
                    <h4>Contact Us</h4>
                    <p>Municipal Tourism Office, Orion, Bataan, Philippines 2102</p>
                    <p>+63 (47) 123-4567</p>
                    <p>tourism@orion.gov.ph</p>
                </div>
            </div>
            <div class="copyright">
                © <?= date('Y'); ?> Orion Tourism Office. All rights reserved.
                <a href="#">Privacy Policy</a>
                <a href="#">Terms of Service</a>
            </div>
        </div>
    </footer>

    <?php orion_render_contact_modal(); ?>

    <script src="<?= htmlspecialchars(orion_asset_url('assets/js/nav.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <script src="<?= htmlspecialchars(orion_asset_url('assets/js/app.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
</body>
</html>
