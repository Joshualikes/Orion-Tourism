<?php
declare(strict_types=1);

/**
 * Visit Orion categories: same list drives public nav dropdown, filters, and admin tag field.
 * Labels are stored in the database so admins can rename them site-wide.
 */

/** @return array<int, array{tag: string, slug: string}> */
function orion_attraction_tag_catalog_defaults(): array
{
    return [
        ['tag' => 'Resort', 'slug' => 'resort'],
        ['tag' => 'Gas Stations', 'slug' => 'historical'],
        ['tag' => 'School', 'slug' => 'school'],
        ['tag' => 'Landmarks', 'slug' => 'landmarks'],
        ['tag' => 'Where to Eat', 'slug' => 'wheretoeat'],
        ['tag' => 'Where to Stay', 'slug' => 'wheretostay'],
        ['tag' => 'Bike, Jog, Walk', 'slug' => 'bikejogwalk'],
        ['tag' => 'Convenience Store/Groceries/Department Store', 'slug' => 'conveniencestoregroceriesdepartmentstore'],
    ];
}

/** Legacy stored tags and URL filter keys that map to a catalog slug. */
function orion_attraction_tag_aliases_for_slug(string $slug): array
{
    $slug = strtolower(trim($slug));
    $map = [
        'resort' => ['Beach'],
        'historical' => ['Historical', 'Gas Stations'],
        'school' => ['Adventure'],
        'adventure' => ['Adventure', 'School'],
    ];
    return $map[$slug] ?? [];
}

function orion_attraction_normalize_filter_key(string $key): string
{
    $k = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($key)));
    if ($k === 'adventure') {
        return 'school';
    }
    return $k;
}

function ensure_attraction_categories_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS attraction_categories (
            slug VARCHAR(80) NOT NULL PRIMARY KEY,
            label VARCHAR(255) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function orion_attraction_categories_ensure_seeded(PDO $pdo): void
{
    ensure_attraction_categories_table($pdo);

    $order = 0;
    foreach (orion_attraction_tag_catalog_defaults() as $row) {
        $stmt = $pdo->prepare(
            'INSERT INTO attraction_categories (slug, label, sort_order)
             VALUES (:slug, :label, :sort_order)
             ON DUPLICATE KEY UPDATE slug = slug'
        );
        $stmt->execute([
            'slug' => $row['slug'],
            'label' => $row['tag'],
            'sort_order' => $order,
        ]);
        $order++;
    }

    // One-time style migration: rename legacy Adventure category on existing attractions.
    try {
        $pdo->exec("UPDATE attractions SET tag = 'School' WHERE tag = 'Adventure'");
        $pdo->prepare(
            "UPDATE attraction_categories SET label = 'School' WHERE slug IN ('school', 'adventure')"
        )->execute();
        $pdo->exec("DELETE FROM attraction_categories WHERE slug = 'adventure'");
    } catch (Throwable $e) {
        // Ignore if attractions table missing.
    }
}

/** @return array<int, array{tag: string, slug: string}> */
function orion_attraction_tag_catalog_from_db(PDO $pdo): array
{
    orion_attraction_categories_ensure_seeded($pdo);

    $rows = $pdo->query(
        'SELECT slug, label FROM attraction_categories ORDER BY sort_order ASC, slug ASC'
    )->fetchAll();

    $bySlug = [];
    foreach ($rows as $row) {
        $slug = strtolower(trim((string)($row['slug'] ?? '')));
        if ($slug === '' || $slug === 'adventure') {
            continue;
        }
        $label = trim((string)($row['label'] ?? ''));
        if ($label === '') {
            continue;
        }
        $bySlug[$slug] = ['tag' => $label, 'slug' => $slug];
    }

    $catalog = [];
    foreach (orion_attraction_tag_catalog_defaults() as $default) {
        $slug = $default['slug'];
        if (isset($bySlug[$slug])) {
            $catalog[] = $bySlug[$slug];
        } else {
            $catalog[] = $default;
        }
    }

    return $catalog;
}

/** @return array<int, array{tag: string, slug: string}> */
function orion_attraction_tag_catalog(): array
{
    $pdo = function_exists('orion_pdo') ? orion_pdo() : null;
    if ($pdo instanceof PDO) {
        try {
            return orion_attraction_tag_catalog_from_db($pdo);
        } catch (Throwable $e) {
            // Fall back to defaults when DB is unavailable.
        }
    }
    return orion_attraction_tag_catalog_defaults();
}

/**
 * Rename a Visit Orion menu label and update all attractions using the old label.
 *
 * @return int Number of attraction rows updated
 */
function orion_attraction_apply_category_label_change(PDO $pdo, string $slug, string $oldLabel, string $newLabel): int
{
    $slug = strtolower(trim($slug));
    $oldLabel = trim($oldLabel);
    $newLabel = trim($newLabel);
    if ($slug === '' || $newLabel === '') {
        return 0;
    }

    $tagsToReplace = [$oldLabel];
    foreach (orion_attraction_tag_aliases_for_slug($slug) as $alias) {
        $tagsToReplace[] = $alias;
    }
    if ($slug === 'school') {
        $tagsToReplace[] = 'Adventure';
    }

    $tagsToReplace = array_values(array_unique(array_filter(array_map('trim', $tagsToReplace))));
    $updated = 0;
    $stmt = $pdo->prepare('UPDATE attractions SET tag = :new WHERE tag = :old');
    foreach ($tagsToReplace as $old) {
        if ($old === '' || strcasecmp($old, $newLabel) === 0) {
            continue;
        }
        $stmt->execute(['new' => $newLabel, 'old' => $old]);
        $updated += $stmt->rowCount();
    }

    return $updated;
}

/**
 * @param array<string, string> $labelsBySlug slug => label from admin form
 * @return int Total attraction rows updated across all changed labels
 */
function orion_attraction_categories_save_labels(PDO $pdo, array $labelsBySlug): int
{
    orion_attraction_categories_ensure_seeded($pdo);

    $current = [];
    $stmt = $pdo->query('SELECT slug, label FROM attraction_categories');
    foreach ($stmt->fetchAll() as $row) {
        $slug = strtolower(trim((string)($row['slug'] ?? '')));
        if ($slug === '' || $slug === 'adventure') {
            continue;
        }
        $current[$slug] = trim((string)($row['label'] ?? ''));
    }

    $totalUpdated = 0;
    $order = 0;
    $upsert = $pdo->prepare(
        'INSERT INTO attraction_categories (slug, label, sort_order)
         VALUES (:slug, :label, :sort_order)
         ON DUPLICATE KEY UPDATE label = :label2, sort_order = :sort_order2'
    );

    foreach (orion_attraction_tag_catalog_defaults() as $default) {
        $slug = $default['slug'];
        $newLabel = trim((string)($labelsBySlug[$slug] ?? ''));
        if ($newLabel === '') {
            throw new RuntimeException('Every Visit Orion menu label must be filled in.');
        }
        if (mb_strlen($newLabel) > 255) {
            throw new RuntimeException('Menu labels must be 255 characters or fewer.');
        }

        $oldLabel = $current[$slug] ?? $default['tag'];
        if (strcasecmp($oldLabel, $newLabel) !== 0) {
            $totalUpdated += orion_attraction_apply_category_label_change($pdo, $slug, $oldLabel, $newLabel);
        }

        $upsert->execute([
            'slug' => $slug,
            'label' => $newLabel,
            'sort_order' => $order,
            'label2' => $newLabel,
            'sort_order2' => $order,
        ]);
        $order++;
    }

    return $totalUpdated;
}

/** @return array<int, string> */
function orion_attraction_allowed_tags(): array
{
    $tags = [];
    foreach (orion_attraction_tag_catalog() as $row) {
        $tags[] = $row['tag'];
    }
    return $tags;
}

/** @return array<int, array{label: string, filter: string}> */
function orion_attraction_nav_dropdown_items(): array
{
    $out = [];
    foreach (orion_attraction_tag_catalog() as $row) {
        $out[] = ['label' => $row['tag'], 'filter' => $row['slug']];
    }
    return $out;
}

function orion_attraction_tag_display(string $tag): string
{
    $t = trim($tag);
    if (strcasecmp($t, 'Beach') === 0) {
        return 'Resort';
    }
    if (strcasecmp($t, 'Historical') === 0) {
        return 'Gas Stations';
    }
    if (strcasecmp($t, 'Adventure') === 0) {
        return 'School';
    }
    foreach (orion_attraction_tag_catalog() as $row) {
        if (strcasecmp($t, $row['tag']) === 0) {
            return $row['tag'];
        }
    }
    foreach (orion_attraction_tag_catalog() as $row) {
        foreach (orion_attraction_tag_aliases_for_slug($row['slug']) as $alias) {
            if (strcasecmp($t, $alias) === 0) {
                return $row['tag'];
            }
        }
    }
    return $t;
}

function orion_attraction_tag_slug(string $tag): string
{
    $t = trim($tag);
    if (strcasecmp($t, 'Beach') === 0) {
        return 'resort';
    }
    if (strcasecmp($t, 'Historical') === 0 || strcasecmp($t, 'Gas Stations') === 0) {
        return 'historical';
    }
    if (strcasecmp($t, 'Adventure') === 0) {
        return 'school';
    }
    foreach (orion_attraction_tag_catalog() as $row) {
        if (strcasecmp($t, $row['tag']) === 0) {
            return $row['slug'];
        }
    }
    foreach (orion_attraction_tag_catalog() as $row) {
        foreach (orion_attraction_tag_aliases_for_slug($row['slug']) as $alias) {
            if (strcasecmp($t, $alias) === 0) {
                return $row['slug'];
            }
        }
    }
    return preg_replace('/[^a-z0-9_-]/', '', strtolower($t));
}

function orion_attraction_normalize_tag_for_save(string $tag): string
{
    $t = trim($tag);
    if ($t === '') {
        throw new RuntimeException('Please choose an attraction category.');
    }
    if (strcasecmp($t, 'Beach') === 0) {
        $t = 'Resort';
    } elseif (strcasecmp($t, 'Historical') === 0) {
        $t = 'Gas Stations';
    } elseif (strcasecmp($t, 'Adventure') === 0) {
        $t = 'School';
    }
    foreach (orion_attraction_tag_catalog() as $row) {
        if (strcasecmp($t, $row['tag']) === 0) {
            return $row['tag'];
        }
    }
    foreach (orion_attraction_tag_catalog() as $row) {
        foreach (orion_attraction_tag_aliases_for_slug($row['slug']) as $alias) {
            if (strcasecmp($t, $alias) === 0) {
                return $row['tag'];
            }
        }
    }
    throw new RuntimeException('Invalid attraction category. Choose a value from the Category list.');
}
