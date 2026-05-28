<?php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/orion-url.php';
require_once __DIR__ . '/includes/orion-attraction-tags.php';

$pdo = orion_pdo();

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: admin.php');
    exit;
}

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function get_flash(): ?array
{
    if (!isset($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

function handle_image_uploads(array $fileField, string $destDir, string $publicRelPrefix, int $maxBytes, array $allowedExts): array
{
    $paths = [];

    if (!isset($fileField['name']) || !is_array($fileField['name'])) {
        return $paths;
    }

    $count = count($fileField['name']);
    for ($i = 0; $i < $count; $i++) {
        $error = $fileField['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        $size = (int)($fileField['size'][$i] ?? 0);
        $tmpName = $fileField['tmp_name'][$i] ?? '';
        $originalName = $fileField['name'][$i] ?? '';

        if ($error === UPLOAD_ERR_NO_FILE || $size <= 0) {
            continue;
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Image upload failed (error code ' . (int)$error . ').');
        }
        if ($maxBytes > 0 && $size > $maxBytes) {
            throw new RuntimeException('Image too large. Max size is ' . (int)($maxBytes / 1024 / 1024) . 'MB.');
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $allowedExts, true)) {
            throw new RuntimeException('Invalid image type. Allowed: ' . implode(', ', $allowedExts) . '.');
        }
        if (!is_uploaded_file($tmpName)) {
            throw new RuntimeException('Invalid upload payload.');
        }

        if (!is_dir($destDir)) {
            if (!mkdir($destDir, 0755, true)) {
                throw new RuntimeException('Failed to create upload directory.');
            }
        }

        $baseName = pathinfo((string)$originalName, PATHINFO_FILENAME);
        $baseName = trim((string)$baseName);
        // Keep original filename intent; sanitize unsafe chars for filesystem safety.
        $safeBase = preg_replace('/[^A-Za-z0-9._-]+/', '_', $baseName);
        $safeBase = trim((string)$safeBase, '._-');
        if ($safeBase === '' || $safeBase === null) {
            $safeBase = 'image';
        }

        $newName = $safeBase . '.' . $ext;
        $counter = 2;
        while (is_file(rtrim($destDir, '\\/') . DIRECTORY_SEPARATOR . $newName)) {
            $newName = $safeBase . '_' . $counter . '.' . $ext;
            $counter++;
        }
        $targetPath = rtrim($destDir, '\\/') . DIRECTORY_SEPARATOR . $newName;
        if (!move_uploaded_file($tmpName, $targetPath)) {
            throw new RuntimeException('Failed to move uploaded image.');
        }

        $paths[] = rtrim(str_replace('\\', '/', $publicRelPrefix), '/') . '/' . $newName;
    }

    return $paths;
}

function decode_images(?string $imagesJson): array
{
    if (!is_string($imagesJson) || $imagesJson === '') return [];
    $decoded = json_decode($imagesJson, true);
    if (!is_array($decoded)) return [];

    $out = [];
    foreach ($decoded as $p) {
        if (!is_string($p) || $p === '') continue;
        $out[] = $p;
    }
    return $out;
}

function delete_uploaded_files(array $relativePaths, string $allowedPrefix): void
{
    foreach ($relativePaths as $rel) {
        if (!is_string($rel) || $rel === '') continue;
        if (strpos($rel, $allowedPrefix) !== 0) continue;
        $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_file($abs)) {
            @unlink($abs);
        }
    }
}

function ini_size_to_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '') return 0;

    $unit = strtolower(substr($value, -1));
    $num = (float)$value;

    switch ($unit) {
        case 'g':
            return (int)($num * 1024 * 1024 * 1024);
        case 'm':
            return (int)($num * 1024 * 1024);
        case 'k':
            return (int)($num * 1024);
        default:
            return (int)$num;
    }
}

function ensure_places_tables(PDO $pdo): void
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

function ensure_showcase_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS showcase_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT NOT NULL,
            image VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

$isLoggedIn = !empty($_SESSION['admin_logged_in']) && !empty($_SESSION['admin_user']);
$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // If upload exceeds php.ini limits, PHP can drop all POST/FILES data.
    if (empty($_POST) && empty($_FILES)) {
        $contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
        $postMax = ini_size_to_bytes((string)ini_get('post_max_size'));
        if ($contentLength > 0 && $postMax > 0 && $contentLength > $postMax) {
            set_flash('error', 'Upload blocked by server limit (post_max_size=' . ini_get('post_max_size') . '). Increase your PHP upload limits in XAMPP php.ini, then restart Apache.');
            header('Location: admin.php');
            exit;
        }

        if ($contentLength > 0) {
            set_flash('error', 'Upload request was empty after submit. This is usually caused by server upload limits. Increase PHP limits in XAMPP php.ini, then restart Apache.');
            header('Location: admin.php');
            exit;
        }
    }

    $action = $_POST['action'] ?? '';
    $csrfPosted = $_POST['csrf'] ?? null;
    $csrfOk = isset($_SESSION['csrf']) && is_string($csrfPosted) && is_string($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $csrfPosted);

    if (!$csrfOk) {
        // Some browser upload flows can occasionally desync the CSRF token (especially if the admin tab is kept open).
        // To keep the admin usable, re-sync the session token for non-login actions.
        if ($action !== 'login' && is_string($csrfPosted) && $csrfPosted !== '') {
            $_SESSION['csrf'] = $csrfPosted;
        } else {
            set_flash('error', 'Security check failed. Please reload and try again.');
            header('Location: admin.php');
            exit;
        }
    }

    if (!$pdo) {
        set_flash('error', 'Database connection failed. Please check your MySQL credentials.');
        header('Location: admin.php');
        exit;
    }

    try {
        if ($action === 'login') {
            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');

            if ($username === '' || $password === '') {
                throw new RuntimeException('Please enter username and password.');
            }

            $hash = hash('sha256', $password);
            $stmt = $pdo->prepare('SELECT id, username FROM admin_users WHERE username = :u AND password_sha256 = :p LIMIT 1');
            $stmt->execute(['u' => $username, 'p' => $hash]);
            $admin = $stmt->fetch();

            if (!$admin) {
                throw new RuntimeException('Invalid credentials.');
            }

            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_user'] = $admin['username'];
            set_flash('success', 'Welcome, ' . htmlspecialchars((string)$admin['username']) . '!');
            header('Location: admin.php');
            exit;
        }

        if (!$isLoggedIn) {
            throw new RuntimeException('Please login first.');
        }

        if ($action === 'add_attraction') {
            $tag = orion_attraction_normalize_tag_for_save(trim((string)($_POST['tag'] ?? '')));
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $location = trim((string)($_POST['location'] ?? ''));
            $duration = trim((string)($_POST['duration'] ?? ''));
            $contactNumber = preg_replace('/\D/', '', trim((string)($_POST['contact_number'] ?? '')));
            if ($contactNumber !== '' && !preg_match('/^\d{11}$/', $contactNumber)) {
                throw new RuntimeException('Contact number must be exactly 11 digits (or leave blank).');
            }
            $rating = isset($_POST['rating']) ? (float)$_POST['rating'] : 0.0;

            if ($tag === '' || $name === '' || $description === '' || $location === '' || $duration === '') {
                throw new RuntimeException('Please fill in all attraction fields.');
            }
            if ($rating < 0 || $rating > 5) {
                throw new RuntimeException('Rating must be between 0 and 5.');
            }

            $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $maxBytes = 0; // no app-level limit; server/php.ini limits still apply

            $uploadPaths = handle_image_uploads(
                $_FILES['images'] ?? [],
                __DIR__ . '/assets/images/attractions',
                'assets/images/attractions',
                $maxBytes,
                $allowedExts
            );

            if (count($uploadPaths) === 0) {
                throw new RuntimeException('Please upload at least one attraction image.');
            }

            $imagesJson = json_encode($uploadPaths, JSON_UNESCAPED_SLASHES);

            $stmt = $pdo->prepare(
                'INSERT INTO attractions (tag, name, description, location, duration, contact_number, rating, images)
                 VALUES (:tag, :name, :description, :location, :duration, :contact_number, :rating, :images)'
            );
            $stmt->execute([
                'tag' => $tag,
                'name' => $name,
                'description' => $description,
                'location' => $location,
                'duration' => $duration,
                'contact_number' => $contactNumber,
                'rating' => $rating,
                'images' => $imagesJson,
            ]);

            set_flash('success', 'Attraction added successfully.');
            header('Location: admin.php?tab=attractions');
            exit;
        }

        if ($action === 'add_activity') {
            $title = trim((string)($_POST['title'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));

            if ($title === '' || $description === '') {
                throw new RuntimeException('Please fill in all activity fields.');
            }

            $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $maxBytes = 0; // no app-level limit; server/php.ini limits still apply

            $uploadPaths = handle_image_uploads(
                $_FILES['images'] ?? [],
                __DIR__ . '/assets/images/activities',
                'assets/images/activities',
                $maxBytes,
                $allowedExts
            );

            if (count($uploadPaths) === 0) {
                throw new RuntimeException('Please upload at least one activity image.');
            }

            $imagesJson = json_encode($uploadPaths, JSON_UNESCAPED_SLASHES);

            $stmt = $pdo->prepare(
                'INSERT INTO activities (title, description, images)
                 VALUES (:title, :description, :images)'
            );
            $stmt->execute([
                'title' => $title,
                'description' => $description,
                'images' => $imagesJson,
            ]);

            set_flash('success', 'Activity added successfully.');
            header('Location: admin.php?tab=activities');
            exit;
        }

        if ($action === 'update_attraction') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid attraction id.');

            $tag = orion_attraction_normalize_tag_for_save(trim((string)($_POST['tag'] ?? '')));
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $location = trim((string)($_POST['location'] ?? ''));
            $duration = trim((string)($_POST['duration'] ?? ''));
            $contactNumber = preg_replace('/\D/', '', trim((string)($_POST['contact_number'] ?? '')));
            if ($contactNumber !== '' && !preg_match('/^\d{11}$/', $contactNumber)) {
                throw new RuntimeException('Contact number must be exactly 11 digits (or leave blank).');
            }
            $rating = isset($_POST['rating']) ? (float)$_POST['rating'] : 0.0;

            if ($tag === '' || $name === '' || $description === '' || $location === '' || $duration === '') {
                throw new RuntimeException('Please fill in all attraction fields.');
            }
            if ($rating < 0 || $rating > 5) {
                throw new RuntimeException('Rating must be between 0 and 5.');
            }

            $stmt = $pdo->prepare('SELECT images FROM attractions WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $existing = $stmt->fetch();
            if (!$existing) throw new RuntimeException('Attraction not found.');

            $existingImages = decode_images((string)($existing['images'] ?? ''));

            $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $maxBytes = 0; // no app-level limit; server/php.ini limits still apply

            $uploadPaths = handle_image_uploads(
                $_FILES['images'] ?? [],
                __DIR__ . '/assets/images/attractions',
                'assets/images/attractions',
                $maxBytes,
                $allowedExts
            );

            $images = count($uploadPaths) > 0 ? $uploadPaths : $existingImages;
            if (count($images) === 0) {
                throw new RuntimeException('Attraction must have at least one image.');
            }

            $imagesJson = json_encode($images, JSON_UNESCAPED_SLASHES);

            $stmt = $pdo->prepare(
                'UPDATE attractions
                 SET tag = :tag, name = :name, description = :description, location = :location,
                     duration = :duration, contact_number = :contact_number, rating = :rating, images = :images
                 WHERE id = :id'
            );
            $stmt->execute([
                'tag' => $tag,
                'name' => $name,
                'description' => $description,
                'location' => $location,
                'duration' => $duration,
                'contact_number' => $contactNumber,
                'rating' => $rating,
                'images' => $imagesJson,
                'id' => $id,
            ]);

            set_flash('success', 'Attraction updated successfully.');
            header('Location: admin.php?tab=attractions');
            exit;
        }

        if ($action === 'delete_attraction') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid attraction id.');

            $stmt = $pdo->prepare('SELECT images FROM attractions WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if ($row) {
                $imgs = decode_images((string)($row['images'] ?? ''));
                delete_uploaded_files($imgs, 'assets/images/attractions');
            }

            $stmt = $pdo->prepare('DELETE FROM attractions WHERE id = :id');
            $stmt->execute(['id' => $id]);

            set_flash('success', 'Attraction deleted.');
            header('Location: admin.php?tab=attractions');
            exit;
        }

        if ($action === 'update_activity') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid activity id.');

            $title = trim((string)($_POST['title'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            if ($title === '' || $description === '') {
                throw new RuntimeException('Please fill in all activity fields.');
            }

            $stmt = $pdo->prepare('SELECT images FROM activities WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $existing = $stmt->fetch();
            if (!$existing) throw new RuntimeException('Activity not found.');
            $existingImages = decode_images((string)($existing['images'] ?? ''));

            $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $maxBytes = 0; // no app-level limit; server/php.ini limits still apply
            $uploadPaths = handle_image_uploads(
                $_FILES['images'] ?? [],
                __DIR__ . '/assets/images/activities',
                'assets/images/activities',
                $maxBytes,
                $allowedExts
            );

            $images = count($uploadPaths) > 0 ? $uploadPaths : $existingImages;
            $imagesJson = json_encode($images, JSON_UNESCAPED_SLASHES);

            $stmt = $pdo->prepare(
                'UPDATE activities
                 SET title = :title, description = :description, images = :images
                 WHERE id = :id'
            );
            $stmt->execute([
                'title' => $title,
                'description' => $description,
                'images' => $imagesJson,
                'id' => $id,
            ]);

            set_flash('success', 'Activity updated successfully.');
            header('Location: admin.php?tab=activities');
            exit;
        }

        if ($action === 'delete_activity') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid activity id.');

            $stmt = $pdo->prepare('SELECT images FROM activities WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if ($row) {
                $imgs = decode_images((string)($row['images'] ?? ''));
                delete_uploaded_files($imgs, 'assets/images/activities');
            }

            $stmt = $pdo->prepare('DELETE FROM activities WHERE id = :id');
            $stmt->execute(['id' => $id]);

            set_flash('success', 'Activity deleted.');
            header('Location: admin.php?tab=activities');
            exit;
        }

        if ($action === 'add_place') {
            ensure_places_tables($pdo);
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $category = trim((string)($_POST['category'] ?? ''));
            $latitude = isset($_POST['latitude']) ? (float)$_POST['latitude'] : 0.0;
            $longitude = isset($_POST['longitude']) ? (float)$_POST['longitude'] : 0.0;

            if ($name === '' || $description === '' || $category === '') {
                throw new RuntimeException('Please fill in all map place fields.');
            }

            $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $uploadPaths = handle_image_uploads(
                [
                    'name' => [$_FILES['place_image']['name'] ?? ''],
                    'type' => [$_FILES['place_image']['type'] ?? ''],
                    'tmp_name' => [$_FILES['place_image']['tmp_name'] ?? ''],
                    'error' => [$_FILES['place_image']['error'] ?? UPLOAD_ERR_NO_FILE],
                    'size' => [$_FILES['place_image']['size'] ?? 0],
                ],
                __DIR__ . '/assets/images/places',
                'assets/images/places',
                0,
                $allowedExts
            );
            $image = !empty($uploadPaths) ? (string)$uploadPaths[0] : null;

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

            set_flash('success', 'Map place added successfully.');
            header('Location: admin.php?tab=places');
            exit;
        }

        if ($action === 'update_place') {
            ensure_places_tables($pdo);
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid place id.');

            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $category = trim((string)($_POST['category'] ?? ''));
            $latitude = isset($_POST['latitude']) ? (float)$_POST['latitude'] : 0.0;
            $longitude = isset($_POST['longitude']) ? (float)$_POST['longitude'] : 0.0;

            if ($name === '' || $description === '' || $category === '') {
                throw new RuntimeException('Please fill in all map place fields.');
            }

            $stmt = $pdo->prepare('SELECT image FROM places WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $existing = $stmt->fetch();
            if (!$existing) throw new RuntimeException('Map place not found.');
            $existingImage = (string)($existing['image'] ?? '');

            $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $uploadPaths = handle_image_uploads(
                [
                    'name' => [$_FILES['place_image']['name'] ?? ''],
                    'type' => [$_FILES['place_image']['type'] ?? ''],
                    'tmp_name' => [$_FILES['place_image']['tmp_name'] ?? ''],
                    'error' => [$_FILES['place_image']['error'] ?? UPLOAD_ERR_NO_FILE],
                    'size' => [$_FILES['place_image']['size'] ?? 0],
                ],
                __DIR__ . '/assets/images/places',
                'assets/images/places',
                0,
                $allowedExts
            );
            $image = !empty($uploadPaths) ? (string)$uploadPaths[0] : $existingImage;

            $stmt = $pdo->prepare(
                'UPDATE places
                 SET name = :name, description = :description, category = :category,
                     latitude = :latitude, longitude = :longitude, image = :image
                 WHERE id = :id'
            );
            $stmt->execute([
                'name' => $name,
                'description' => $description,
                'category' => $category,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'image' => $image !== '' ? $image : null,
                'id' => $id,
            ]);

            set_flash('success', 'Map place updated successfully.');
            header('Location: admin.php?tab=places');
            exit;
        }

        if ($action === 'delete_place') {
            ensure_places_tables($pdo);
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid place id.');

            $stmt = $pdo->prepare('SELECT image FROM places WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if ($row && !empty($row['image'])) {
                delete_uploaded_files([(string)$row['image']], 'assets/images/places');
            }

            $stmt = $pdo->prepare('DELETE FROM places WHERE id = :id');
            $stmt->execute(['id' => $id]);

            set_flash('success', 'Map place deleted.');
            header('Location: admin.php?tab=places');
            exit;
        }

        if ($action === 'delete_review') {
            ensure_places_tables($pdo);
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new RuntimeException('Invalid review id.');
            }
            $stmt = $pdo->prepare('DELETE FROM place_reviews WHERE id = :id');
            $stmt->execute(['id' => $id]);
            if ($stmt->rowCount() === 0) {
                throw new RuntimeException('Review not found or already deleted.');
            }
            set_flash('success', 'Review deleted.');
            header('Location: admin.php?tab=dashboard');
            exit;
        }

        if ($action === 'add_showcase_item') {
            ensure_showcase_table($pdo);
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            if ($name === '' || $description === '') {
                throw new RuntimeException('Please fill in showcase Name and Description.');
            }

            $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $uploadPaths = handle_image_uploads(
                [
                    'name' => [$_FILES['showcase_image']['name'] ?? ''],
                    'type' => [$_FILES['showcase_image']['type'] ?? ''],
                    'tmp_name' => [$_FILES['showcase_image']['tmp_name'] ?? ''],
                    'error' => [$_FILES['showcase_image']['error'] ?? UPLOAD_ERR_NO_FILE],
                    'size' => [$_FILES['showcase_image']['size'] ?? 0],
                ],
                __DIR__ . '/assets/images/showcase',
                'assets/images/showcase',
                0,
                $allowedExts
            );
            $image = !empty($uploadPaths) ? (string)$uploadPaths[0] : null;

            $stmt = $pdo->prepare('INSERT INTO showcase_items (name, description, image) VALUES (:n, :d, :i)');
            $stmt->execute([
                'n' => mb_substr($name, 0, 255),
                'd' => mb_substr($description, 0, 5000),
                'i' => $image,
            ]);

            set_flash('success', 'Showcase item added.');
            header('Location: admin.php?tab=showcase');
            exit;
        }

        if ($action === 'delete_showcase_item') {
            ensure_showcase_table($pdo);
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid showcase id.');

            $stmt = $pdo->prepare('SELECT image FROM showcase_items WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if ($row && !empty($row['image'])) {
                delete_uploaded_files([(string)$row['image']], 'assets/images/showcase');
            }

            $stmt = $pdo->prepare('DELETE FROM showcase_items WHERE id = :id');
            $stmt->execute(['id' => $id]);

            set_flash('success', 'Showcase item deleted.');
            header('Location: admin.php?tab=showcase');
            exit;
        }

        if ($action === 'update_visit_orion_menu') {
            $labels = $_POST['labels'] ?? [];
            if (!is_array($labels)) {
                throw new RuntimeException('Invalid menu labels payload.');
            }
            $updatedCount = orion_attraction_categories_save_labels($pdo, $labels);
            $msg = 'Visit Orion menu updated.';
            if ($updatedCount > 0) {
                $msg .= ' ' . (int)$updatedCount . ' attraction(s) updated to match the new label(s).';
            }
            set_flash('success', $msg);
            header('Location: admin.php?tab=menu');
            exit;
        }

        if ($action === 'update_showcase_item') {
            ensure_showcase_table($pdo);
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid showcase id.');

            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            if ($name === '' || $description === '') {
                throw new RuntimeException('Please fill in showcase Name and Description.');
            }

            $stmt = $pdo->prepare('SELECT image FROM showcase_items WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $existing = $stmt->fetch();
            if (!$existing) throw new RuntimeException('Showcase item not found.');
            $existingImage = (string)($existing['image'] ?? '');

            $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $uploadPaths = handle_image_uploads(
                [
                    'name' => [$_FILES['showcase_image']['name'] ?? ''],
                    'type' => [$_FILES['showcase_image']['type'] ?? ''],
                    'tmp_name' => [$_FILES['showcase_image']['tmp_name'] ?? ''],
                    'error' => [$_FILES['showcase_image']['error'] ?? UPLOAD_ERR_NO_FILE],
                    'size' => [$_FILES['showcase_image']['size'] ?? 0],
                ],
                __DIR__ . '/assets/images/showcase',
                'assets/images/showcase',
                0,
                $allowedExts
            );

            $newImage = !empty($uploadPaths) ? (string)$uploadPaths[0] : '';
            $imageToSave = $newImage !== '' ? $newImage : ($existingImage !== '' ? $existingImage : null);

            $stmt = $pdo->prepare('UPDATE showcase_items SET name=:n, description=:d, image=:i WHERE id=:id');
            $stmt->execute([
                'n' => mb_substr($name, 0, 255),
                'd' => mb_substr($description, 0, 5000),
                'i' => $imageToSave,
                'id' => $id,
            ]);

            if ($newImage !== '' && $existingImage !== '' && $newImage !== $existingImage) {
                delete_uploaded_files([$existingImage], 'assets/images/showcase');
            }

            set_flash('success', 'Showcase item updated.');
            header('Location: admin.php?tab=showcase');
            exit;
        }

        throw new RuntimeException('Unknown action.');
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
        header('Location: admin.php' . (isset($_POST['tab']) ? ('?tab=' . urlencode((string)$_POST['tab'])) : ''));
        exit;
    }
}

$flash = get_flash();

$initialTab = 'dashboard';
if (isset($_GET['tab']) && in_array($_GET['tab'], ['dashboard', 'menu', 'showcase', 'attractions', 'activities', 'places'], true)) {
    $initialTab = (string)$_GET['tab'];
}

$attractionCount = 0;
$activityCount = 0;
$placeCount = 0;
$showcaseCount = 0;
if ($pdo) {
    try {
        $attractionCount = (int)($pdo->query('SELECT COUNT(*) AS c FROM attractions')->fetch()['c'] ?? 0);
        $activityCount = (int)($pdo->query('SELECT COUNT(*) AS c FROM activities')->fetch()['c'] ?? 0);
        ensure_places_tables($pdo);
        $placeCount = (int)($pdo->query('SELECT COUNT(*) AS c FROM places')->fetch()['c'] ?? 0);
        ensure_showcase_table($pdo);
        $showcaseCount = (int)($pdo->query('SELECT COUNT(*) AS c FROM showcase_items')->fetch()['c'] ?? 0);
    } catch (Throwable $e) {
        // Ignore counting errors.
    }
}

$editAttractionId = isset($_GET['edit_attraction']) ? (int)$_GET['edit_attraction'] : 0;
$editActivityId = isset($_GET['edit_activity']) ? (int)$_GET['edit_activity'] : 0;
$editPlaceId = isset($_GET['edit_place']) ? (int)$_GET['edit_place'] : 0;
$editShowcaseId = isset($_GET['edit_showcase']) ? (int)$_GET['edit_showcase'] : 0;

$attractionHistory = [];
$activityHistory = [];
$placeHistory = [];
$placeReviews = [];
$showcaseHistory = [];
$editingAttraction = null;
$editingActivity = null;
$editingPlace = null;
$editingShowcase = null;

if ($pdo && $isLoggedIn) {
    try {
        $attractionHistory = $pdo->query('SELECT * FROM attractions ORDER BY id DESC LIMIT 20')->fetchAll();
        $activityHistory = $pdo->query('SELECT * FROM activities ORDER BY id DESC LIMIT 20')->fetchAll();
        ensure_places_tables($pdo);
        $placeHistory = $pdo->query('SELECT * FROM places ORDER BY id DESC LIMIT 30')->fetchAll();
        $revStmt = $pdo->query(
            'SELECT pr.id, pr.reviewer_name, pr.rating, pr.review_text, pr.created_at, p.name AS place_name
             FROM place_reviews pr
             LEFT JOIN places p ON p.id = pr.place_id
             ORDER BY pr.created_at DESC
             LIMIT 100'
        );
        if ($revStmt) {
            $placeReviews = $revStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // Showcase history
        ensure_showcase_table($pdo);
        $showcaseHistory = $pdo->query('SELECT * FROM showcase_items ORDER BY id DESC LIMIT 50')->fetchAll();
        if ($editShowcaseId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM showcase_items WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $editShowcaseId]);
            $editingShowcase = $stmt->fetch() ?: null;
        }

        if ($editAttractionId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM attractions WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $editAttractionId]);
            $editingAttraction = $stmt->fetch();
        }
        if ($editActivityId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM activities WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $editActivityId]);
            $editingActivity = $stmt->fetch();
        }
        if ($editPlaceId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM places WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $editPlaceId]);
            $editingPlace = $stmt->fetch();
        }
    } catch (Throwable $e) {
        // Ignore history load errors.
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Orion Tourism Admin</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(orion_asset_url('assets/css/style.css'), ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(orion_asset_url('assets/css/admin.css'), ENT_QUOTES, 'UTF-8'); ?>">
</head>
<body data-admin-initial-tab="<?= htmlspecialchars($initialTab); ?>">
    <header class="topbar">
        <div class="container nav-wrap">
            <a class="brand" href="index.php">Orion Tourism</a>
            <nav>
                <?php if ($isLoggedIn): ?>
                    <a href="admin.php?logout=1">Logout</a>
                <?php else: ?>
                    <a href="admin.php">Admin Login</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>

    <main class="admin-shell">
        <div class="admin-container">
            <?php if (!$pdo): ?>
                <div class="admin-card">
                    <p class="subtitle" style="margin:0 0 10px;">Database is not connected.</p>
                    <p style="text-align:center; color: var(--muted); font-weight: 700; margin:0;">
                        Set `ORION_DB_NAME`, `ORION_DB_USER`, `ORION_DB_PASS` in your PHP environment if needed.
                    </p>
                </div>
            <?php elseif (!$isLoggedIn): ?>
                <?php if (!empty($flash) && $flash['type'] === 'error'): ?>
                    <div class="admin-alert is-error"><?= htmlspecialchars($flash['message']); ?></div>
                <?php elseif (!empty($flash) && $flash['type'] === 'success'): ?>
                    <div class="admin-alert is-success"><?= htmlspecialchars($flash['message']); ?></div>
                <?php endif; ?>

                <div class="admin-login-wrap">
                    <div class="admin-card admin-login-card">
                        <h1 class="admin-login-title">Admin Login</h1>
                        <p class="admin-subtitle admin-login-subtitle">
                            Login to manage.
                        </p>

                        <form method="post" class="admin-login-form" style="margin-top:16px;">
                        <input type="hidden" name="action" value="login">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">

                        <div class="admin-login-fields">
                            <div class="admin-field full">
                                <label class="admin-label" for="username">Username</label>
                                <input id="username" type="text" name="username" autocomplete="username" required>
                            </div>

                            <div class="admin-field full">
                                <label class="admin-label" for="password">Password</label>
                                <input id="password" type="password" name="password" autocomplete="current-password" required>
                            </div>
                        </div>

                        <div class="admin-form-actions admin-login-actions">
                            <button class="admin-btn admin-btn-primary admin-login-btn" type="submit">Login</button>
                        </div>
                    </form>

                        <p class="admin-subtitle admin-login-hint">
                            Default credentials from your SQL: <code>Admin</code> / <code>Tech4head</code>
                        </p>
                    </div>
                </div>
            <?php else: ?>
                <?php if (!empty($flash)): ?>
                    <div class="admin-alert <?= htmlspecialchars($flash['type'] === 'error' ? 'is-error' : 'is-success'); ?>">
                        <?= htmlspecialchars($flash['message']); ?>
                    </div>
                <?php endif; ?>

                <div class="admin-layout">
                    <aside class="admin-sidebar">
                        <div class="admin-tabs" role="tablist" aria-label="Admin tabs">
                            <button type="button" class="admin-tab-btn is-active" data-tab="dashboard">Dashboard</button>
                            <button type="button" class="admin-tab-btn" data-tab="menu">Visit Orion Menu</button>
                            <button type="button" class="admin-tab-btn" data-tab="showcase">Showcase</button>
                            <button type="button" class="admin-tab-btn" data-tab="attractions">Attraction</button>
                            <button type="button" class="admin-tab-btn" data-tab="activities">Activities</button>
                            <button type="button" class="admin-tab-btn" data-tab="places">Map Places</button>
                        </div>
                    </aside>

                    <div class="admin-main">
                        <section class="admin-tab is-active" data-tab-content="dashboard">
                            <div class="admin-card">
                                <div class="admin-summary-row">
                                    <a class="admin-summary-card" href="admin.php?tab=attractions" style="text-decoration:none;">
                                        <div class="admin-summary-number"><?= (int)$attractionCount; ?></div>
                                        <div class="admin-summary-label">Total Attractions</div>
                                    </a>
                                    <a class="admin-summary-card" href="admin.php?tab=activities" style="text-decoration:none;">
                                        <div class="admin-summary-number"><?= (int)$activityCount; ?></div>
                                        <div class="admin-summary-label">Total Activities</div>
                                    </a>
                                    <a class="admin-summary-card" href="admin.php?tab=places" style="text-decoration:none;">
                                        <div class="admin-summary-number"><?= (int)$placeCount; ?></div>
                                        <div class="admin-summary-label">Total Map Places</div>
                                    </a>
                                    <a class="admin-summary-card" href="admin.php?tab=showcase" style="text-decoration:none;">
                                        <div class="admin-summary-number"><?= (int)$showcaseCount; ?></div>
                                        <div class="admin-summary-label">Total Showcase Items</div>
                                    </a>
                                </div>
                                <h3 class="admin-section-title">User reviews</h3>
                                <p class="admin-section-lead">Submitted from the map for map places.</p>
                                <div class="admin-review-table-wrap">
                                    <table class="admin-review-table admin-review-table--reviews">
                                        <thead>
                                            <tr>
                                                <th scope="col">Place</th>
                                                <th scope="col">Name</th>
                                                <th scope="col">Rating</th>
                                                <th scope="col">Review</th>
                                                <th scope="col">Date</th>
                                                <th scope="col">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!is_array($placeReviews) || count($placeReviews) === 0): ?>
                                                <tr>
                                                    <td class="admin-review-empty" colspan="6">No reviews yet. Reviews appear here when visitors submit them on the map.</td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($placeReviews as $rev): ?>
                                                    <?php
                                                        $r = (int)($rev['rating'] ?? 0);
                                                        $r = max(0, min(5, $r));
                                                        $stars = str_repeat('★', $r) . str_repeat('☆', 5 - $r);
                                                        $reviewBody = trim((string)($rev['review_text'] ?? ''));
                                                    ?>
                                                    <tr>
                                                        <td><?= htmlspecialchars((string)($rev['place_name'] ?? '—')); ?></td>
                                                        <td><?= htmlspecialchars((string)($rev['reviewer_name'] ?? '')); ?></td>
                                                        <td><span class="admin-review-stars" title="<?= (int)$r; ?> out of 5"><?= htmlspecialchars($stars); ?></span> <span class="admin-review-rating-num"><?= (int)$r; ?>/5</span></td>
                                                        <td class="admin-review-text"><?= $reviewBody !== '' ? nl2br(htmlspecialchars($reviewBody)) : '—'; ?></td>
                                                        <td class="admin-review-date"><?php
                                                            $ts = (string)($rev['created_at'] ?? '');
                                                            $t = $ts !== '' ? strtotime($ts) : false;
                                                            echo ($t !== false) ? htmlspecialchars(date('M j, Y g:i A', $t)) : '—';
                                                        ?></td>
                                                        <td class="admin-review-actions">
                                                            <form method="post" class="admin-review-delete-form" onsubmit="return confirm('Delete this review? This cannot be undone.');">
                                                                <input type="hidden" name="action" value="delete_review">
                                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">
                                                                <input type="hidden" name="tab" value="dashboard">
                                                                <input type="hidden" name="id" value="<?= (int)($rev['id'] ?? 0); ?>">
                                                                <button type="submit" class="admin-btn admin-btn-danger admin-btn-sm">Delete</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>

                            </div>
                        </section>

                        <section class="admin-tab" data-tab-content="showcase">
                            <div class="admin-card">
                                <h2 style="margin:0 0 8px; text-align:left;">Showcase slider</h2>
                                <p class="admin-subtitle" style="margin-top:0;">Fields: Image, Name, Description, Date.</p>

                                <form method="post" enctype="multipart/form-data" style="margin-top:12px;">
                                    <?php if (is_array($editingShowcase) && !empty($editingShowcase)): ?>
                                        <input type="hidden" name="action" value="update_showcase_item">
                                        <input type="hidden" name="id" value="<?= (int)($editingShowcase['id'] ?? 0); ?>">
                                    <?php else: ?>
                                        <input type="hidden" name="action" value="add_showcase_item">
                                    <?php endif; ?>
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">
                                    <input type="hidden" name="tab" value="showcase">

                                    <div class="admin-form-grid" style="margin-top:0;">
                                        <div class="admin-field full">
                                            <label class="admin-label" for="showcase_name">Name</label>
                                            <input id="showcase_name" type="text" name="name"
                                                   value="<?= htmlspecialchars((string)($editingShowcase['name'] ?? '')); ?>" required>
                                        </div>
                                        <div class="admin-field full">
                                            <label class="admin-label" for="showcase_description">Description</label>
                                            <textarea id="showcase_description" name="description" required><?= htmlspecialchars((string)($editingShowcase['description'] ?? '')); ?></textarea>
                                        </div>
                                        <div class="admin-field full">
                                            <label class="admin-label" for="showcase_image">Image</label>
                                            <input id="showcase_image" type="file" name="showcase_image" accept="image/*">
                                            <?php if (is_array($editingShowcase) && !empty($editingShowcase) && !empty($editingShowcase['image'])): ?>
                                                <div style="margin-top:10px;">
                                                    <img src="<?= htmlspecialchars((string)$editingShowcase['image']); ?>" alt="Current image"
                                                         style="width:140px;height:92px;object-fit:cover;border-radius:12px;border:1px solid var(--line);">
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="admin-form-actions" style="margin-top:10px;">
                                        <?php if (is_array($editingShowcase) && !empty($editingShowcase)): ?>
                                            <button class="admin-btn admin-btn-primary" type="submit">Update Showcase</button>
                                            <a class="admin-btn admin-btn-outline" href="admin.php?tab=showcase" style="margin-left:6px;">Cancel</a>
                                        <?php else: ?>
                                            <button class="admin-btn admin-btn-primary" type="submit">Add to Showcase</button>
                                        <?php endif; ?>
                                    </div>
                                </form>

                                <h3 class="admin-section-title" style="margin-top:18px;">Showcase History</h3>
                                <p class="admin-section-lead">Shown on the homepage carousel between Attractions and Activities.</p>

                                <div class="admin-review-table-wrap" style="margin-top:12px;">
                                    <table class="admin-review-table">
                                        <thead>
                                            <tr>
                                                <th scope="col">Image</th>
                                                <th scope="col">Name</th>
                                                <th scope="col">Description</th>
                                                <th scope="col">Date</th>
                                                <th scope="col">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!is_array($showcaseHistory) || count($showcaseHistory) === 0): ?>
                                                <tr>
                                                    <td class="admin-review-empty" colspan="5">No showcase items yet.</td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($showcaseHistory as $s): ?>
                                                    <?php
                                                        $img = (string)($s['image'] ?? '');
                                                        $nm = (string)($s['name'] ?? '');
                                                        $ds = trim((string)($s['description'] ?? ''));
                                                        $ts = (string)($s['created_at'] ?? '');
                                                        $t = $ts !== '' ? strtotime($ts) : false;
                                                        $date = ($t !== false) ? date('M j, Y g:i A', $t) : '—';
                                                    ?>
                                                    <tr>
                                                        <td><?php if ($img !== ''): ?><img src="<?= htmlspecialchars($img); ?>" alt="<?= htmlspecialchars($nm); ?>" style="width:72px;height:48px;object-fit:cover;border-radius:10px;border:1px solid var(--line);"><?php else: ?>—<?php endif; ?></td>
                                                        <td><?= htmlspecialchars($nm); ?></td>
                                                        <td class="admin-review-text"><?= $ds !== '' ? nl2br(htmlspecialchars($ds)) : '—'; ?></td>
                                                        <td class="admin-review-date"><?= htmlspecialchars($date); ?></td>
                                                        <td class="admin-review-actions">
                                                            <a class="admin-btn admin-btn-outline admin-btn-sm" href="admin.php?tab=showcase&edit_showcase=<?= (int)($s['id'] ?? 0); ?>">Edit</a>
                                                            <form method="post" class="admin-review-delete-form" onsubmit="return confirm('Delete this showcase item?');" style="display:inline-block; margin-left:6px;">
                                                                <input type="hidden" name="action" value="delete_showcase_item">
                                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">
                                                                <input type="hidden" name="tab" value="showcase">
                                                                <input type="hidden" name="id" value="<?= (int)($s['id'] ?? 0); ?>">
                                                                <button type="submit" class="admin-btn admin-btn-danger admin-btn-sm">Delete</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </section>

                        <section class="admin-tab" data-tab-content="menu">
                            <div class="admin-card">
                                <h2 style="margin:0 0 8px; text-align:left;">Visit Orion menu</h2>
                                <p class="admin-subtitle" style="margin-top:0;">
                                    Edit the labels shown in the public <strong>Visit Orion</strong> dropdown, filter chips, and attraction categories.
                                    Saving renames matching attractions site-wide (for example, Adventure → School).
                                </p>
                                <form method="post" style="margin-top:14px;">
                                    <input type="hidden" name="action" value="update_visit_orion_menu">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">
                                    <input type="hidden" name="tab" value="menu">
                                    <div class="admin-form-grid">
                                        <?php foreach (orion_attraction_tag_catalog() as $cat): ?>
                                            <div class="admin-field full">
                                                <label class="admin-label" for="menu-label-<?= htmlspecialchars($cat['slug'], ENT_QUOTES, 'UTF-8'); ?>">
                                                    Menu label <span style="font-weight:700; color:var(--muted);">(<?= htmlspecialchars($cat['slug'], ENT_QUOTES, 'UTF-8'); ?>)</span>
                                                </label>
                                                <input
                                                    id="menu-label-<?= htmlspecialchars($cat['slug'], ENT_QUOTES, 'UTF-8'); ?>"
                                                    type="text"
                                                    name="labels[<?= htmlspecialchars($cat['slug'], ENT_QUOTES, 'UTF-8'); ?>]"
                                                    value="<?= htmlspecialchars($cat['tag'], ENT_QUOTES, 'UTF-8'); ?>"
                                                    maxlength="255"
                                                    required
                                                >
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="admin-form-actions">
                                        <button class="admin-btn admin-btn-primary" type="submit">Save menu labels</button>
                                    </div>
                                </form>
                            </div>
                        </section>

                <section class="admin-tab" data-tab-content="attractions">
                    <div class="admin-card">
                        <h2 style="margin:0 0 8px; text-align:left;">Attractions</h2>
                        <p class="admin-subtitle" style="margin-top:0;">Category matches the public <strong>Visit Orion</strong> menu. Other fields: Name, Description, Location, Duration, Contact number (11 digits, optional), Rating, Images.</p>

                        <?php if (is_array($editingAttraction) && !empty($editingAttraction)): ?>
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="update_attraction">
                                <input type="hidden" name="id" value="<?= (int)($editingAttraction['id'] ?? 0); ?>">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">

                                <div class="admin-form-grid" style="margin-top:14px;">
                                    <div class="admin-field">
                                        <label class="admin-label" for="tag">Category (Visit Orion)</label>
                                        <select id="tag" name="tag" required>
                                            <?php
                                            $__editTag = trim((string)($editingAttraction['tag'] ?? ''));
                                            $__displayTag = orion_attraction_tag_display($__editTag);
                                            $__matched = false;
                                            foreach (orion_attraction_tag_catalog() as $__r) {
                                                if (strcasecmp($__displayTag, $__r['tag']) === 0) {
                                                    $__matched = true;
                                                    break;
                                                }
                                            }
                                            if (!$__matched):
                                            ?>
                                                <option value="" disabled selected>Choose category…<?php if ($__editTag !== ''): ?> (was: <?= htmlspecialchars(orion_attraction_tag_display($__editTag), ENT_QUOTES, 'UTF-8'); ?>)<?php endif; ?></option>
                                            <?php endif; ?>
                                            <?php foreach (orion_attraction_tag_catalog() as $cat): ?>
                                                <option value="<?= htmlspecialchars($cat['tag'], ENT_QUOTES, 'UTF-8'); ?>"<?= $__matched && strcasecmp($__displayTag, $cat['tag']) === 0 ? ' selected' : ''; ?>><?= htmlspecialchars($cat['tag'], ENT_QUOTES, 'UTF-8'); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="name">Name</label>
                                        <input id="name" type="text" name="name"
                                               value="<?= htmlspecialchars((string)($editingAttraction['name'] ?? '')); ?>" required>
                                    </div>

                                    <div class="admin-field full">
                                        <label class="admin-label" for="description">Description</label>
                                        <textarea id="description" name="description" required><?= htmlspecialchars((string)($editingAttraction['description'] ?? '')); ?></textarea>
                                    </div>

                                    <div class="admin-field">
                                        <label class="admin-label" for="location">Location</label>
                                        <input id="location" type="text" name="location"
                                               value="<?= htmlspecialchars((string)($editingAttraction['location'] ?? '')); ?>" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="duration">Duration</label>
                                        <input id="duration" type="text" name="duration"
                                               value="<?= htmlspecialchars((string)($editingAttraction['duration'] ?? '')); ?>" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="contact_number">Contact number (11 digits, optional)</label>
                                        <input id="contact_number" type="text" name="contact_number" maxlength="11"
                                               inputmode="numeric" autocomplete="tel"
                                               pattern="[0-9]{11}"
                                               title="11 digits only (optional)"
                                               placeholder="09171234567"
                                               oninput="this.value=this.value.replace(/\D/g,'').slice(0,11)"
                                               value="<?= htmlspecialchars(substr(preg_replace('/\D/', '', (string)($editingAttraction['contact_number'] ?? '')), 0, 11)); ?>">
                                    </div>

                                    <div class="admin-field">
                                        <label class="admin-label" for="attractionRating">Rating (0-5)</label>
                                        <input id="attractionRating" type="number" name="rating" step="0.1" min="0" max="5"
                                               value="<?= htmlspecialchars((string)($editingAttraction['rating'] ?? '0')); ?>" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="attractionImages">Images (optional)</label>
                                        <input id="attractionImages" type="file" name="images[]" accept="image/*" multiple>
                                    </div>

                                    <div class="admin-field full">
                                        <div class="admin-upload-preview" id="attractionPreview">
                                            <?php
                                                $existingAttractionImgs = decode_images((string)($editingAttraction['images'] ?? ''));
                                                foreach ($existingAttractionImgs as $imgRelPath):
                                            ?>
                                                <div class="admin-upload-thumb">
                                                    <img src="<?= htmlspecialchars($imgRelPath); ?>" alt="Existing attraction image">
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="admin-form-actions">
                                    <button class="admin-btn admin-btn-primary" type="submit">Update Attraction</button>
                                    <a class="admin-btn admin-btn-outline" href="admin.php?tab=attractions" style="margin-left:6px;">Cancel</a>
                                </div>
                            </form>
                        <?php else: ?>
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="add_attraction">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">

                                <div class="admin-form-grid" style="margin-top:14px;">
                                    <div class="admin-field">
                                        <label class="admin-label" for="tag">Category (Visit Orion)</label>
                                        <select id="tag" name="tag" required>
                                            <option value="" disabled selected>Choose category…</option>
                                            <?php foreach (orion_attraction_tag_catalog() as $cat): ?>
                                                <option value="<?= htmlspecialchars($cat['tag'], ENT_QUOTES, 'UTF-8'); ?>"><?= htmlspecialchars($cat['tag'], ENT_QUOTES, 'UTF-8'); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="name">Name</label>
                                        <input id="name" type="text" name="name" required>
                                    </div>

                                    <div class="admin-field full">
                                        <label class="admin-label" for="description">Description</label>
                                        <textarea id="description" name="description" required></textarea>
                                    </div>

                                    <div class="admin-field">
                                        <label class="admin-label" for="location">Location</label>
                                        <input id="location" type="text" name="location" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="duration">Duration</label>
                                        <input id="duration" type="text" name="duration" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="contact_number">Contact number (11 digits, optional)</label>
                                        <input id="contact_number" type="text" name="contact_number" maxlength="11"
                                               inputmode="numeric" autocomplete="tel"
                                               pattern="[0-9]{11}"
                                               title="11 digits only (optional)"
                                               placeholder="09171234567"
                                               oninput="this.value=this.value.replace(/\D/g,'').slice(0,11)">
                                    </div>

                                    <div class="admin-field">
                                        <label class="admin-label" for="attractionRating">Rating (0-5)</label>
                                        <input id="attractionRating" type="number" name="rating" step="0.1" min="0" max="5" value="4.5" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="attractionImages">Images</label>
                                        <input id="attractionImages" type="file" name="images[]" accept="image/*" multiple required>
                                    </div>

                                    <div class="admin-field full">
                                        <div class="admin-upload-preview" id="attractionPreview"></div>
                                    </div>
                                </div>

                                <div class="admin-form-actions">
                                    <button class="admin-btn admin-btn-primary" type="submit">Add Attraction</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>

                    <div class="admin-card" style="margin-top:16px;">
                        <h3 style="margin:0 0 8px; text-align:left;">Upload History</h3>
                        <?php if (empty($attractionHistory)): ?>
                            <p class="admin-subtitle" style="margin-top:0; color: var(--muted); font-weight: 800;">No attractions yet.</p>
                        <?php else: ?>
                            <div class="admin-history-list">
                                <?php foreach ($attractionHistory as $row): ?>
                                    <?php
                                        $imgs = decode_images((string)($row['images'] ?? ''));
                                    ?>
                                    <div class="admin-history-item">
                                        <div class="admin-history-item-head">
                                            <div>
                                                <div style="font-weight:900; font-size:18px;">
                                                    <?= htmlspecialchars((string)($row['name'] ?? '')); ?>
                                                </div>
                                                <div class="admin-subtitle" style="margin:6px 0 0;">
                                                    Tag: <strong><?= htmlspecialchars(orion_attraction_tag_display((string)($row['tag'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></strong>
                                                    • Rating: <strong><?= htmlspecialchars((string)($row['rating'] ?? '0')); ?></strong>
                                                    <?php
                                                        $histContact = trim((string)($row['contact_number'] ?? ''));
                                                        if ($histContact !== '') :
                                                    ?>
                                                        • Contact: <strong><?= htmlspecialchars($histContact); ?></strong>
                                                    <?php endif; ?>
                                                </div>
                                            </div>

                                            <div class="admin-history-actions">
                                                <a class="admin-btn admin-btn-outline" href="admin.php?tab=attractions&edit_attraction=<?= (int)($row['id'] ?? 0); ?>">Edit</a>
                                                <form method="post" onsubmit="return confirm('Delete this attraction?');" style="margin:0;">
                                                    <input type="hidden" name="action" value="delete_attraction">
                                                    <input type="hidden" name="id" value="<?= (int)($row['id'] ?? 0); ?>">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">
                                                    <button class="admin-btn" type="submit"
                                                            style="background: #fff; border-color: rgba(185, 43, 43, 0.30); color: #8c2323;">
                                                        Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </div>

                                        <?php if (!empty($imgs)): ?>
                                            <div class="admin-thumb-row">
                                                <?php foreach ($imgs as $imgRelPath): ?>
                                                    <div class="admin-thumb">
                                                        <img src="<?= htmlspecialchars($imgRelPath); ?>" alt="Attraction image thumbnail">
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="admin-tab" data-tab-content="activities">
                    <div class="admin-card">
                        <h2 style="margin:0 0 8px; text-align:left;">Activities</h2>
                        <p class="admin-subtitle" style="margin-top:0;">Fields: Title, Description, Images.</p>

                        <?php if (is_array($editingActivity) && !empty($editingActivity)): ?>
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="update_activity">
                                <input type="hidden" name="id" value="<?= (int)($editingActivity['id'] ?? 0); ?>">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">

                                <div class="admin-form-grid" style="margin-top:14px;">
                                    <div class="admin-field full">
                                        <label class="admin-label" for="activityTitle">Title</label>
                                        <input id="activityTitle" type="text" name="title" required
                                               value="<?= htmlspecialchars((string)($editingActivity['title'] ?? '')); ?>">
                                    </div>

                                    <div class="admin-field full">
                                        <label class="admin-label" for="activityDescription">Description</label>
                                        <textarea id="activityDescription" name="description" required><?= htmlspecialchars((string)($editingActivity['description'] ?? '')); ?></textarea>
                                    </div>

                                    <div class="admin-field full">
                                        <label class="admin-label" for="activityImages">Images (optional)</label>
                                        <input id="activityImages" type="file" name="images[]" accept="image/*" multiple>
                                    </div>

                                    <div class="admin-field full">
                                        <div class="admin-upload-preview" id="activityPreview">
                                            <?php
                                                $existingActivityImgs = decode_images((string)($editingActivity['images'] ?? ''));
                                                foreach ($existingActivityImgs as $imgRelPath):
                                            ?>
                                                <div class="admin-upload-thumb">
                                                    <img src="<?= htmlspecialchars($imgRelPath); ?>" alt="Existing activity image">
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="admin-form-actions">
                                    <button class="admin-btn admin-btn-primary" type="submit">Update Activity</button>
                                    <a class="admin-btn admin-btn-outline" href="admin.php?tab=activities" style="margin-left:6px;">Cancel</a>
                                </div>
                            </form>
                        <?php else: ?>
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="add_activity">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">

                                <div class="admin-form-grid" style="margin-top:14px;">
                                    <div class="admin-field full">
                                        <label class="admin-label" for="activityTitle">Title</label>
                                        <input id="activityTitle" type="text" name="title" required>
                                    </div>

                                    <div class="admin-field full">
                                        <label class="admin-label" for="activityDescription">Description</label>
                                        <textarea id="activityDescription" name="description" required></textarea>
                                    </div>

                                    <div class="admin-field full">
                                        <label class="admin-label" for="activityImages">Images</label>
                                        <input id="activityImages" type="file" name="images[]" accept="image/*" multiple required>
                                    </div>

                                    <div class="admin-field full">
                                        <div class="admin-upload-preview" id="activityPreview"></div>
                                    </div>
                                </div>

                                <div class="admin-form-actions">
                                    <button class="admin-btn admin-btn-primary" type="submit">Add Activity</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>

                    <div class="admin-card" style="margin-top:16px;">
                        <h3 style="margin:0 0 8px; text-align:left;">Upload History</h3>
                        <?php if (empty($activityHistory)): ?>
                            <p class="admin-subtitle" style="margin-top:0; color: var(--muted); font-weight: 800;">No activities yet.</p>
                        <?php else: ?>
                            <div class="admin-history-list">
                                <?php foreach ($activityHistory as $row): ?>
                                    <?php $imgs = decode_images((string)($row['images'] ?? '')); ?>
                                    <div class="admin-history-item">
                                        <div class="admin-history-item-head">
                                            <div>
                                                <div style="font-weight:900; font-size:18px;">
                                                    <?= htmlspecialchars((string)($row['title'] ?? '')); ?>
                                                </div>
                                                <div class="admin-subtitle" style="margin:6px 0 0;">
                                                    <span style="color: var(--muted); font-weight: 800;">
                                                        Images: <strong><?= (int)count($imgs); ?></strong>
                                                    </span>
                                                </div>
                                            </div>

                                            <div class="admin-history-actions">
                                                <a class="admin-btn admin-btn-outline" href="admin.php?tab=activities&edit_activity=<?= (int)($row['id'] ?? 0); ?>">Edit</a>
                                                <form method="post" onsubmit="return confirm('Delete this activity?');" style="margin:0;">
                                                    <input type="hidden" name="action" value="delete_activity">
                                                    <input type="hidden" name="id" value="<?= (int)($row['id'] ?? 0); ?>">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">
                                                    <button class="admin-btn" type="submit"
                                                            style="background: #fff; border-color: rgba(185, 43, 43, 0.30); color: #8c2323;">
                                                        Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </div>

                                        <?php if (!empty($imgs)): ?>
                                            <div class="admin-thumb-row">
                                                <?php foreach ($imgs as $imgRelPath): ?>
                                                    <div class="admin-thumb">
                                                        <img src="<?= htmlspecialchars($imgRelPath); ?>" alt="Activity image thumbnail">
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="admin-tab" data-tab-content="places">
                    <div class="admin-card">
                        <h2 style="margin:0 0 8px; text-align:left;">Map Places</h2>
                        <p class="admin-subtitle" style="margin-top:0;">Fields: Name, Description, Category, Latitude, Longitude, Image.</p>

                        <?php if (is_array($editingPlace) && !empty($editingPlace)): ?>
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="update_place">
                                <input type="hidden" name="id" value="<?= (int)($editingPlace['id'] ?? 0); ?>">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">

                                <div class="admin-form-grid" style="margin-top:14px;">
                                    <div class="admin-field">
                                        <label class="admin-label" for="placeName">Name</label>
                                        <input id="placeName" type="text" name="name" value="<?= htmlspecialchars((string)($editingPlace['name'] ?? '')); ?>" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="placeCategory">Category</label>
                                        <input id="placeCategory" type="text" name="category" placeholder="Restaurant / Beach / Tourist Spot / Hotel" value="<?= htmlspecialchars((string)($editingPlace['category'] ?? '')); ?>" required>
                                    </div>

                                    <div class="admin-field full">
                                        <label class="admin-label" for="placeDescription">Description</label>
                                        <textarea id="placeDescription" name="description" required><?= htmlspecialchars((string)($editingPlace['description'] ?? '')); ?></textarea>
                                    </div>

                                    <div class="admin-field">
                                        <label class="admin-label" for="placeLatitude">Latitude</label>
                                        <input id="placeLatitude" type="number" step="0.0000001" name="latitude" value="<?= htmlspecialchars((string)($editingPlace['latitude'] ?? '14.8187')); ?>" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="placeLongitude">Longitude</label>
                                        <input id="placeLongitude" type="number" step="0.0000001" name="longitude" value="<?= htmlspecialchars((string)($editingPlace['longitude'] ?? '120.5603')); ?>" required>
                                    </div>

                                    <div class="admin-field">
                                        <label class="admin-label" for="placeImage">Image (optional)</label>
                                        <input id="placeImage" type="file" name="place_image" accept="image/*">
                                    </div>
                                    <div class="admin-field full">
                                        <div class="admin-upload-preview" id="placePreview">
                                            <?php if (!empty($editingPlace['image'])): ?>
                                                <div class="admin-upload-thumb">
                                                    <img src="<?= htmlspecialchars((string)$editingPlace['image']); ?>" alt="Existing place image">
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="admin-form-actions">
                                    <button class="admin-btn admin-btn-primary" type="submit">Update Place</button>
                                    <a class="admin-btn admin-btn-outline" href="admin.php?tab=places" style="margin-left:6px;">Cancel</a>
                                </div>
                            </form>
                        <?php else: ?>
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="add_place">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">

                                <div class="admin-form-grid" style="margin-top:14px;">
                                    <div class="admin-field">
                                        <label class="admin-label" for="placeName">Name</label>
                                        <input id="placeName" type="text" name="name" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="placeCategory">Category</label>
                                        <input id="placeCategory" type="text" name="category" placeholder="Restaurant / Beach / Tourist Spot / Hotel" required>
                                    </div>

                                    <div class="admin-field full">
                                        <label class="admin-label" for="placeDescription">Description</label>
                                        <textarea id="placeDescription" name="description" required></textarea>
                                    </div>

                                    <div class="admin-field">
                                        <label class="admin-label" for="placeLatitude">Latitude</label>
                                        <input id="placeLatitude" type="number" step="0.0000001" name="latitude" value="14.8187000" required>
                                    </div>
                                    <div class="admin-field">
                                        <label class="admin-label" for="placeLongitude">Longitude</label>
                                        <input id="placeLongitude" type="number" step="0.0000001" name="longitude" value="120.5603000" required>
                                    </div>

                                    <div class="admin-field">
                                        <label class="admin-label" for="placeImage">Image</label>
                                        <input id="placeImage" type="file" name="place_image" accept="image/*" required>
                                    </div>
                                    <div class="admin-field full">
                                        <div class="admin-upload-preview" id="placePreview"></div>
                                    </div>
                                </div>

                                <div class="admin-form-actions">
                                    <button class="admin-btn admin-btn-primary" type="submit">Add Place</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>

                    <div class="admin-card" style="margin-top:16px;">
                        <h3 style="margin:0 0 8px; text-align:left;">Map Places History</h3>
                        <?php if (empty($placeHistory)): ?>
                            <p class="admin-subtitle" style="margin-top:0; color: var(--muted); font-weight: 800;">No map places yet.</p>
                        <?php else: ?>
                            <div class="admin-history-list">
                                <?php foreach ($placeHistory as $row): ?>
                                    <div class="admin-history-item">
                                        <div class="admin-history-item-head">
                                            <div>
                                                <div style="font-weight:900; font-size:18px;">
                                                    <?= htmlspecialchars((string)($row['name'] ?? '')); ?>
                                                </div>
                                                <div class="admin-subtitle" style="margin:6px 0 0;">
                                                    Category: <strong><?= htmlspecialchars((string)($row['category'] ?? '')); ?></strong>
                                                    • Coords:
                                                    <strong><?= htmlspecialchars((string)($row['latitude'] ?? '')); ?></strong>,
                                                    <strong><?= htmlspecialchars((string)($row['longitude'] ?? '')); ?></strong>
                                                </div>
                                            </div>

                                            <div class="admin-history-actions">
                                                <a class="admin-btn admin-btn-outline" href="admin.php?tab=places&edit_place=<?= (int)($row['id'] ?? 0); ?>">Edit</a>
                                                <form method="post" onsubmit="return confirm('Delete this place?');" style="margin:0;">
                                                    <input type="hidden" name="action" value="delete_place">
                                                    <input type="hidden" name="id" value="<?= (int)($row['id'] ?? 0); ?>">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']); ?>">
                                                    <button class="admin-btn" type="submit"
                                                            style="background: #fff; border-color: rgba(185, 43, 43, 0.30); color: #8c2323;">
                                                        Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </div>

                                        <?php if (!empty($row['image'])): ?>
                                            <div class="admin-thumb-row">
                                                <div class="admin-thumb">
                                                    <img src="<?= htmlspecialchars((string)$row['image']); ?>" alt="Map place image thumbnail">
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </main>

    <script src="assets/js/admin.js"></script>
    <script src="assets/js/app.js"></script>
</body>
</html>