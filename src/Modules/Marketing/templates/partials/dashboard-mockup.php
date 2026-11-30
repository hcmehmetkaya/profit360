<?php
// Temsili panel görseli — tamamen HTML + satır içi SVG (dış görsel yok). Rakamlar örnektir ve böyle etiketlenir.
$days = [[62, 11], [58, 9], [71, 15], [66, 12], [80, 17], [74, 13], [88, 19], [69, 10], [77, 16], [92, 21], [84, 17], [96, 22]];
$bw = 26; $gap = 14; $h = 120; $max = 100;
?>
<figure class="mockup">
  <div class="mock-window" role="img" aria-label="Temsili PROFIT360 kârlılık paneli: net satış, katkı kârı, kâr marjı ve iade oranı kartları, günlük satış ve kâr grafiği ve sipariş bazlı kâr tablosu.">
    <div class="mock-bar" aria-hidden="true">
      <span class="dot"></span><span class="dot"></span><span class="dot"></span>
      <span class="mock-title">Kârlılık paneli · Son 30 gün · Tüm mağazalar</span>
    </div>
    <div class="mock-body" aria-hidden="true">
      <div class="mock-kpis">
        <div class="mock-kpi"><span class="k-label">Net satış (KDV hariç)</span><span class="k-value">₺482.360</span></div>
        <div class="mock-kpi"><span class="k-label">Katkı kârı</span><span class="k-value k-pos">₺96.120</span></div>
        <div class="mock-kpi"><span class="k-label">Kâr marjı</span><span class="k-value">%19,9</span></div>
        <div class="mock-kpi"><span class="k-label">İade oranı</span><span class="k-value">%4,2</span></div>
      </div>
      <div class="mock-chart">
        <div class="mock-legend"><span class="lg lg-sales"></span>Net satış <span class="lg lg-profit"></span>Katkı kârı</div>
        <svg viewBox="0 0 <?= count($days) * ($bw + $gap) ?> <?= $h + 4 ?>" preserveAspectRatio="none" focusable="false">
          <?php foreach ([0.25, 0.5, 0.75] as $g): ?>
          <line x1="0" x2="<?= count($days) * ($bw + $gap) ?>" y1="<?= $h * $g ?>" y2="<?= $h * $g ?>" stroke="#e2e8f0" stroke-width="1"/>
          <?php endforeach; ?>
          <?php foreach ($days as $i => [$s, $p]): $x = $i * ($bw + $gap) + $gap / 2; ?>
          <rect x="<?= $x ?>" y="<?= $h - $s / $max * $h ?>" width="<?= $bw ?>" height="<?= $s / $max * $h ?>" rx="3" fill="#c7d2fe"/>
          <rect x="<?= $x + 5 ?>" y="<?= $h - $p / $max * $h ?>" width="<?= $bw - 10 ?>" height="<?= $p / $max * $h ?>" rx="2" fill="#059669"/>
          <?php endforeach; ?>
          <line x1="0" x2="<?= count($days) * ($bw + $gap) ?>" y1="<?= $h ?>" y2="<?= $h ?>" stroke="#94a3b8" stroke-width="1"/>
        </svg>
      </div>
      <table class="mock-table">
        <thead><tr><th>Sipariş</th><th>Kanal</th><th class="num">Satış</th><th class="num">Kâr</th><th>Durum</th></tr></thead>
        <tbody>
          <tr><td>#10482</td><td>Pazaryeri A</td><td class="num">₺1.249</td><td class="num k-pos">₺284</td><td><span class="badge badge-ok">Kesinleşmiş</span></td></tr>
          <tr><td>#10481</td><td>Pazaryeri B</td><td class="num">₺689</td><td class="num k-warn">₺41</td><td><span class="badge badge-est">Tahmini</span></td></tr>
          <tr><td>#10479</td><td>Pazaryeri A</td><td class="num">₺349</td><td class="num k-neg">−₺37</td><td><span class="badge badge-ok">Kesinleşmiş</span></td></tr>
          <tr><td>#10476</td><td>Web mağaza</td><td class="num">₺2.180</td><td class="num">—</td><td><span class="badge badge-miss">Eksik veri</span></td></tr>
        </tbody>
      </table>
    </div>
  </div>
  <figcaption><strong>Temsili görseldir.</strong> Ekrandaki rakamlar ve sipariş bilgileri örnek amaçlıdır.</figcaption>
</figure>
