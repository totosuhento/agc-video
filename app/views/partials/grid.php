<?php
/** @var array $items  @var string $kind ('video'|'series') */
// Iklan "Di tengah daftar video": SATU kali per halaman (kode native seperti Adsterra memakai id container unik,
// jadi kode yang sama dua kali di satu halaman hanya tampil sekali). Muncul setelah video ke-8, atau di akhir daftar pendek.
$adAt = min(8, count($items));
?>
<div class="grid">
<?php foreach ($items as $i => $item): ?>
  <?= view('partials/' . ($kind === 'series' ? 'series_card' : 'video_card'), $kind === 'series' ? ['s' => $item] : ['v' => $item]) ?>
  <?php if ($i + 1 === $adAt && count($items) >= 4 && cfg('ads.in_list') && ($slotHtml = ad_once('in_list')) !== ''): ?>
    <div class="grid-ad"><?= $slotHtml ?></div>
  <?php endif; ?>
<?php endforeach; ?>
</div>
