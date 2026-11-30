<?php
/** @var array $integrations config/integrations.php @var array|null $only durum filtresi @var bool|null $compact */
$labels = [
    'active' => ['Aktif', 'st-active'],
    'beta' => ['Beta — bağlantı altyapısı hazır, canlı mağaza doğrulaması sürüyor', 'st-beta'],
    'available' => ['Kullanılabilir', 'st-active'],
    'soon' => ['Yakında', 'st-soon'],
];
$list = isset($only) ? array_values(array_filter($integrations, fn($i) => in_array($i['status'], $only, true))) : $integrations;
$compact = $compact ?? false;
?>
<ul class="integration-grid<?= $compact ? ' is-compact' : '' ?>">
  <?php foreach ($list as $i): [$label, $cls] = $labels[$i['status']] ?? $labels['soon']; ?>
  <li class="integration-card <?= $cls ?>" data-integration="<?= htmlspecialchars($i['key'], ENT_QUOTES) ?>" data-status="<?= htmlspecialchars($i['status'], ENT_QUOTES) ?>">
    <span class="int-name"><?= htmlspecialchars($i['name'], ENT_QUOTES) ?></span>
    <span class="int-status"><?= htmlspecialchars($label, ENT_QUOTES) ?></span>
    <?php if (!$compact && !empty($i['note']) && $i['status'] !== 'beta'): ?><span class="int-note"><?= htmlspecialchars($i['note'], ENT_QUOTES) ?></span><?php endif; ?>
  </li>
  <?php endforeach; ?>
</ul>
