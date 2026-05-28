<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/orion-url.php';
require_once __DIR__ . '/includes/orion-attraction-tags.php';

$navItems = [
    [
        'id' => 'attractions',
        'label' => 'Visit Orion',
        'href' => 'index.php#attractions',
        'dropdown' => orion_attraction_nav_dropdown_items(),
    ],
    ['id' => 'activities', 'label' => 'Activities', 'href' => 'index.php#activities'],
    ['id' => 'gallery', 'label' => 'Gallery', 'href' => 'index.php#gallery'],
    ['id' => 'map', 'label' => 'Map', 'href' => 'map.php'],
];

$mapCenter = ['lat' => 14.6205, 'lng' => 120.5812];
$mapZoom = 12.3;
$mapillaryBaseUrl = 'https://www.mapillary.com/app/';

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$pdo = orion_pdo();
$flash = null;
$categories = ['Restaurant', 'Beach', 'Tourist Spot', 'Hotel'];
$isLoggedIn = !empty($_SESSION['map_admin_logged_in']);

function set_flash(string $type, string $message): void
{
    $_SESSION['map_flash'] = ['type' => $type, 'message' => $message];
}

function get_flash(): ?array
{
    if (!isset($_SESSION['map_flash'])) return null;
    $f = $_SESSION['map_flash'];
    unset($_SESSION['map_flash']);
    return $f;
}

function ensure_tables(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS places (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT NOT NULL,
            category VARCHAR(100) NOT NULL,
            latitude DECIMAL(10, 7) NOT NULL,
            longitude DECIMAL(10, 7) NOT NULL,
            image VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS place_reviews (
            id INT AUTO_INCREMENT PRIMARY KEY,
            place_id INT NOT NULL,
            reviewer_name VARCHAR(120) NOT NULL,
            rating TINYINT NOT NULL,
            review_text TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_place_reviews_place
                FOREIGN KEY (place_id) REFERENCES places(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function csrf_ok(): bool
{
    $posted = $_POST['csrf'] ?? '';
    return isset($_SESSION['csrf']) && is_string($posted) && hash_equals((string)$_SESSION['csrf'], $posted);
}

function handle_single_image_upload(string $fieldName, string $destDir, string $publicPrefix): ?string
{
    if (!isset($_FILES[$fieldName])) return null;
    $file = $_FILES[$fieldName];
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Image upload failed.');
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    $originalName = (string)($file['name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Invalid upload payload.');
    }

    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    if ($ext === '' || !in_array($ext, $allowed, true)) {
        throw new RuntimeException('Invalid image type.');
    }

    if (!is_dir($destDir) && !mkdir($destDir, 0755, true)) {
        throw new RuntimeException('Failed to create upload folder.');
    }

    $baseName = pathinfo((string)$originalName, PATHINFO_FILENAME);
    $baseName = trim((string)$baseName);
    $safeBase = preg_replace('/[^A-Za-z0-9._-]+/', '_', $baseName);
    $safeBase = trim((string)$safeBase, '._-');
    if ($safeBase === '' || $safeBase === null) {
        $safeBase = 'image';
    }

    $name = $safeBase . '.' . $ext;
    $counter = 2;
    while (is_file(rtrim($destDir, '\\/') . DIRECTORY_SEPARATOR . $name)) {
        $name = $safeBase . '_' . $counter . '.' . $ext;
        $counter++;
    }
    $target = rtrim($destDir, '\\/') . DIRECTORY_SEPARATOR . $name;
    if (!move_uploaded_file($tmpName, $target)) {
        throw new RuntimeException('Failed to save image.');
    }
    return rtrim(str_replace('\\', '/', $publicPrefix), '/') . '/' . $name;
}

if ($pdo) {
    try {
        ensure_tables($pdo);
    } catch (Throwable $e) {
        $flash = ['type' => 'error', 'message' => 'Failed creating map tables: ' . $e->getMessage()];
    }
}

if (isset($_GET['api'])) {
    if (!$pdo) {
        json_response(['ok' => false, 'message' => 'Database connection failed.'], 500);
    }

    try {
        ensure_tables($pdo);
        $api = (string)$_GET['api'];
        if ($api === 'places') {
            $stmt = $pdo->query(
                "SELECT p.id, p.name, p.description, p.category, p.latitude, p.longitude, p.image,
                        COALESCE(AVG(pr.rating), 0) AS avg_rating,
                        COUNT(pr.id) AS review_count
                 FROM places p
                 LEFT JOIN place_reviews pr ON pr.place_id = p.id
                 GROUP BY p.id
                 ORDER BY p.created_at DESC"
            );
            $places = $stmt->fetchAll();
            foreach ($places as &$p) {
                $p['latitude'] = (float)$p['latitude'];
                $p['longitude'] = (float)$p['longitude'];
                $p['avg_rating'] = round((float)$p['avg_rating'], 1);
                $p['review_count'] = (int)$p['review_count'];
            }
            unset($p);
            json_response(['ok' => true, 'places' => $places]);
        }

        if ($api === 'reviews' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $placeId = (int)($_POST['place_id'] ?? 0);
            $name = trim((string)($_POST['reviewer_name'] ?? 'Guest'));
            $rating = (int)($_POST['rating'] ?? 0);
            $reviewText = trim((string)($_POST['review_text'] ?? ''));
            if ($placeId <= 0 || $rating < 1 || $rating > 5) {
                json_response(['ok' => false, 'message' => 'Invalid review payload.'], 400);
            }
            if ($name === '') $name = 'Guest';

            $stmt = $pdo->prepare(
                'INSERT INTO place_reviews (place_id, reviewer_name, rating, review_text)
                 VALUES (:place_id, :reviewer_name, :rating, :review_text)'
            );
            $stmt->execute([
                'place_id' => $placeId,
                'reviewer_name' => mb_substr($name, 0, 120),
                'rating' => $rating,
                'review_text' => $reviewText === '' ? null : mb_substr($reviewText, 0, 1000),
            ]);
            json_response(['ok' => true, 'message' => 'Review submitted.']);
        }

        json_response(['ok' => false, 'message' => 'Unknown API endpoint.'], 404);
    } catch (Throwable $e) {
        json_response(['ok' => false, 'message' => $e->getMessage()], 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = (string)$_POST['action'];

    if ($action === 'logout') {
        unset($_SESSION['map_admin_logged_in'], $_SESSION['map_admin_user']);
        set_flash('success', 'Logged out.');
        header('Location: map.php#admin');
        exit;
    }

    if (!csrf_ok()) {
        set_flash('error', 'Security check failed. Please reload and try again.');
        header('Location: map.php#admin');
        exit;
    }

    if (!$pdo) {
        set_flash('error', 'Database connection failed.');
        header('Location: map.php#admin');
        exit;
    }

    try {
        ensure_tables($pdo);

        if ($action === 'login') {
            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            if ($username === '' || $password === '') {
                throw new RuntimeException('Username and password are required.');
            }

            $stmt = $pdo->prepare('SELECT id, username FROM admin_users WHERE username = :u AND password_sha256 = :p LIMIT 1');
            $stmt->execute(['u' => $username, 'p' => hash('sha256', $password)]);
            $admin = $stmt->fetch();
            if (!$admin) {
                throw new RuntimeException('Invalid credentials.');
            }
            $_SESSION['map_admin_logged_in'] = true;
            $_SESSION['map_admin_user'] = (string)$admin['username'];
            set_flash('success', 'Welcome, ' . (string)$admin['username'] . '!');
            header('Location: map.php#admin');
            exit;
        }

        if (empty($_SESSION['map_admin_logged_in'])) {
            throw new RuntimeException('Please login first.');
        }

        if ($action === 'add_place') {
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $category = trim((string)($_POST['category'] ?? ''));
            $latitude = (float)($_POST['latitude'] ?? 0);
            $longitude = (float)($_POST['longitude'] ?? 0);
            if ($name === '' || $description === '' || $category === '') {
                throw new RuntimeException('Please fill in all required fields.');
            }
            $image = handle_single_image_upload('image', __DIR__ . '/assets/images/places', 'assets/images/places');
            $stmt = $pdo->prepare(
                'INSERT INTO places (name, description, category, latitude, longitude, image)
                 VALUES (:name, :description, :category, :latitude, :longitude, :image)'
            );
            $stmt->execute([
                'name' => $name,
                'description' => $description,
                'category' => $category,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'image' => $image,
            ]);
            set_flash('success', 'Place added.');
            header('Location: map.php#admin');
            exit;
        }

        if ($action === 'update_place') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid place id.');
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $category = trim((string)($_POST['category'] ?? ''));
            $latitude = (float)($_POST['latitude'] ?? 0);
            $longitude = (float)($_POST['longitude'] ?? 0);
            if ($name === '' || $description === '' || $category === '') {
                throw new RuntimeException('Please fill in all required fields.');
            }
            $image = handle_single_image_upload('image', __DIR__ . '/assets/images/places', 'assets/images/places');
            if ($image !== null) {
                $stmt = $pdo->prepare(
                    'UPDATE places
                     SET name=:name, description=:description, category=:category, latitude=:latitude, longitude=:longitude, image=:image
                     WHERE id=:id'
                );
                $stmt->execute([
                    'name' => $name,
                    'description' => $description,
                    'category' => $category,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'image' => $image,
                    'id' => $id,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE places
                     SET name=:name, description=:description, category=:category, latitude=:latitude, longitude=:longitude
                     WHERE id=:id'
                );
                $stmt->execute([
                    'name' => $name,
                    'description' => $description,
                    'category' => $category,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'id' => $id,
                ]);
            }
            set_flash('success', 'Place updated.');
            header('Location: map.php#admin');
            exit;
        }

        if ($action === 'delete_place') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid place id.');
            $stmt = $pdo->prepare('DELETE FROM places WHERE id = :id');
            $stmt->execute(['id' => $id]);
            set_flash('success', 'Place deleted.');
            header('Location: map.php#admin');
            exit;
        }

        throw new RuntimeException('Unknown action.');
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
        header('Location: map.php#admin');
        exit;
    }
}

$flash = $flash ?: get_flash();
$placesForAdmin = [];
$editingId = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$editingPlace = null;
if ($pdo) {
    try {
        ensure_tables($pdo);
        $placesForAdmin = $pdo->query('SELECT * FROM places ORDER BY id DESC LIMIT 50')->fetchAll();
        if ($editingId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM places WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $editingId]);
            $editingPlace = $stmt->fetch() ?: null;
        }
    } catch (Throwable $e) {
        if ($flash === null) {
            $flash = ['type' => 'error', 'message' => $e->getMessage()];
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Orion, Bataan Interactive Map</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(orion_asset_url('assets/css/style.css'), ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(orion_asset_url('assets/vendor/leaflet/leaflet.css'), ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(orion_asset_url('assets/css/map.css'), ENT_QUOTES, 'UTF-8'); ?>">
</head>
<body>
    <header class="topbar">
        <div class="container nav-wrap">
            <a class="brand" href="index.php#home">Orion Tourism</a>
            <?php
            $navIndexPrefix = 'index.php';
            require __DIR__ . '/includes/site-nav.php';
            ?>
        </div>
    </header>

    <main class="map-page">
        <section class="map-main">
            <div class="map-shell">
                <div id="map-canvas" class="map-canvas" aria-label="Map focused on Orion, Bataan"></div>
                <aside class="map-sidebar">
                    <h1>Interactive Orion Map</h1>
                    <p>Search and explore restaurants, beaches, tourist spots, and hotels in Orion, Bataan.</p>

                    <div class="map-search">
                        <input id="placeSearch" type="text" placeholder="Search place name or description...">
                    </div>

                    <div class="map-filters">
                        <button class="filter-btn active" data-category="all" type="button">All</button>
                        <button class="filter-btn" data-category="Restaurant" type="button">Restaurants</button>
                        <button class="filter-btn" data-category="Beach" type="button">Beaches</button>
                        <button class="filter-btn" data-category="Tourist Spot" type="button">Tourist Spots</button>
                        <button class="filter-btn" data-category="Hotel" type="button">Hotels</button>
                    </div>

                    <div class="map-tools">
                        <button id="toggle3dBtn" type="button">Toggle 3D View</button>
                        <button id="nearbyBtn" type="button">Nearby Places (5km)</button>
                    </div>
                    <p id="geoStatus" class="geo-status"></p>

                    <div id="placeList" class="place-list"></div>
                </aside>
            </div>
        </section>

    </main>

    <script>
        window.__ORION_MAP_CONFIG__ = {
            center: <?= json_encode($mapCenter); ?>,
            zoom: <?= json_encode($mapZoom); ?>,
            streetViewBaseUrl: <?= json_encode($mapillaryBaseUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
        };
    </script>
    <script src="<?= htmlspecialchars(orion_asset_url('assets/vendor/leaflet/leaflet.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <script src="<?= htmlspecialchars(orion_asset_url('assets/js/nav.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <script src="<?= htmlspecialchars(orion_asset_url('assets/js/map.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
</body>
</html>

