<?php
declare(strict_types=1);

/** @var array<int, array<string, mixed>> $navItems */
/** @var string $navIndexPrefix '' on index.php, 'index.php' on map.php */
$navIndexPrefix = isset($navIndexPrefix) ? (string)$navIndexPrefix : '';

$navFilteredHref = static function (string $filterKey) use ($navIndexPrefix): string {
    $k = function_exists('orion_attraction_normalize_filter_key')
        ? orion_attraction_normalize_filter_key($filterKey)
        : preg_replace('/[^a-z0-9_-]/', '', strtolower($filterKey));
    if ($k === '') {
        $k = 'all';
    }
    $q = '?attr_filter=' . rawurlencode($k) . '#attractions';
    if ($navIndexPrefix === '') {
        return $q;
    }
    return $navIndexPrefix . $q;
};
?>
<nav class="site-nav" aria-label="Main navigation">
<?php foreach ($navItems as $index => $item) :
    $dd = $item['dropdown'] ?? null;
    if (is_array($dd) && count($dd) > 0) :
        $menuId = 'nav-attractions-menu-' . (int)$index;
        $btnId = 'nav-attractions-toggle-' . (int)$index;
        ?>
    <div class="nav-slot nav-dropdown" data-nav-dropdown>
        <button type="button" class="nav-dropdown-toggle nav-top-link" id="<?= htmlspecialchars($btnId, ENT_QUOTES, 'UTF-8'); ?>" aria-expanded="false" aria-haspopup="true" aria-controls="<?= htmlspecialchars($menuId, ENT_QUOTES, 'UTF-8'); ?>">
            <span class="nav-dropdown-label"><?= htmlspecialchars((string)($item['label'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="nav-dropdown-chevron" aria-hidden="true"></span>
        </button>
        <ul class="nav-dropdown-menu" id="<?= htmlspecialchars($menuId, ENT_QUOTES, 'UTF-8'); ?>" role="menu">
        <?php foreach ($dd as $row) :
            $lab = (string)($row['label'] ?? '');
            $fk = (string)($row['filter'] ?? '');
            $subHref = $navFilteredHref($fk);
            ?>
            <li role="none">
                <a class="nav-dropdown-link" role="menuitem" href="<?= htmlspecialchars($subHref, ENT_QUOTES, 'UTF-8'); ?>"><?= htmlspecialchars($lab, ENT_QUOTES, 'UTF-8'); ?></a>
            </li>
        <?php endforeach; ?>
        </ul>
    </div>
<?php else : ?>
    <div class="nav-slot">
        <a class="nav-top-link" href="<?= htmlspecialchars((string)($item['href'] ?? '#'), ENT_QUOTES, 'UTF-8'); ?>"><?= htmlspecialchars((string)($item['label'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></a>
    </div>
<?php endif; ?>
<?php endforeach; ?>
</nav>
