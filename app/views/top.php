<?php
/** @var string $title @var array $items @var array $fresh @var string $updated @var string $cite */
$row = function (array $v, int $rank): string {
    $thumb = video_thumb($v);
    return '<li class="top-item"><span class="top-rank">' . $rank . '</span>'
        . '<a class="top-thumb" href="/video/' . e($v['slug']) . '">'
        . ($thumb !== '' ? '<img src="' . e($thumb) . '" alt="' . e($v['title']) . '" loading="lazy" width="240" height="135">' : '<span class="thumb-ph" aria-hidden="true">▶</span>')
        . ((int)$v['duration'] > 0 ? '<span class="dur">' . e(fmt_duration((int)$v['duration'])) . '</span>' : '') . '</a>'
        . '<div class="top-body"><a class="top-title" href="/video/' . e($v['slug']) . '">' . e($v['title']) . '</a>'
        . '<span class="card-meta">' . e((string)$v['channel_title']) . ' · ' . e(t('views', fmt_number((int)$v['views'])))
        . ($v['published_at'] ? ' · ' . e(fmt_date((string)$v['published_at'])) : '') . '</span></div></li>';
};
?>
<article class="top-page">
  <h1 class="page-h"><?= e($title) ?></h1>
  <p class="top-intro"><?= e(t('top_intro', cfg('site.name'))) ?></p>
  <p class="muted top-updated"><?= e(t('top_updated', fmt_date($updated))) ?></p>

  <ol class="top-list">
    <?php foreach ($items as $i => $v): ?>
      <?= $row($v, $i + 1) ?>
      <?php if ($i === 9 && count($items) > 12 && ($slotHtml = ad_once('in_list')) !== ''): ?><li class="top-ad"><?= $slotHtml ?></li><?php endif; ?>
    <?php endforeach; ?>
  </ol>

  <?php if ($fresh): ?>
  <section class="block">
    <div class="block-head"><h2><?= e(t('top_new')) ?></h2></div>
    <ol class="top-list top-list-sm">
      <?php foreach ($fresh as $i => $v): ?><?= $row($v, $i + 1) ?><?php endforeach; ?>
    </ol>
  </section>
  <?php endif; ?>

  <aside class="top-cite">
    <h2><?= e(t('top_cite')) ?></h2>
    <p class="muted"><?= e(t('top_cite_help')) ?></p>
    <code class="top-code"><?= e($cite) ?></code>
    <button type="button" class="share-btn" data-copy="<?= e($cite) ?>" data-done="<?= e(t('link_copied')) ?>"><?= e(t('top_copy')) ?></button>
  </aside>

  <?= share_buttons(url('top'), $title, (string)($items[0]['thumb'] ?? '')) ?>
</article>
