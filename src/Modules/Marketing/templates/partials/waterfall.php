<?php
// Temsili sipariş kâr şelalesi (KDV hariç). Metinler HTML (duyarlı), çubuklar satır başına küçük SVG (CSP uyumlu, stil özniteliği yok).
$rows = [
    ['Satış tutarı (KDV hariç)', 1000, 'total'],
    ['Pazaryeri komisyonu', -180, 'cost'],
    ['Kargo', -65, 'cost'],
    ['Hizmet bedeli', -12, 'cost'],
    ['Ürün maliyeti (sipariş tarihindeki)', -420, 'cost'],
    ['Ambalaj', -15, 'cost'],
    ['Reklam payı', -48, 'cost'],
    ['Katkı kârı', 260, 'result'],
];
$run = 0;
$fmt = fn(int $v) => ($v < 0 ? '−' : '') . '₺' . number_format(abs($v), 0, ',', '.');
?>
<figure class="waterfall">
  <table class="wf-table">
    <caption class="sr-only">Temsili bir siparişin kâr dökümü (KDV hariç, TL)</caption>
    <tbody>
    <?php foreach ($rows as [$label, $v, $kind]):
        if ($kind === 'cost') { $x0 = $run + $v; $w = -$v; $run += $v; }
        else { $x0 = 0; $w = $v; if ($kind === 'total') $run = $v; }
    ?>
      <tr class="wf-<?= $kind ?>">
        <th scope="row"><?= htmlspecialchars($label, ENT_QUOTES) ?></th>
        <td class="wf-bar" aria-hidden="true"><svg viewBox="0 0 1000 10" preserveAspectRatio="none" focusable="false"><rect x="<?= $x0 ?>" y="0" width="<?= max(4, $w) ?>" height="10" rx="1.5"/></svg></td>
        <td class="wf-val"><?= $fmt($v) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <figcaption><strong>Temsili görseldir.</strong> Tutarlar örnektir; gerçek hesapta her kalem pazaryeri finans hareketinden ya da sizin tanımladığınız kurallardan gelir ve kaynağı hesap izinde gösterilir.</figcaption>
</figure>
