<?php /** @var array $a @var array $related @var array $more @var string $image */ ?>
<nav class="crumbs"><a href="/"><?= e(t('home')) ?></a> › <a href="/articles"><?= e(t('articles')) ?></a> › <span><?= e(excerpt($a['title'], 60)) ?></span></nav>
<article class="post">
  <h1><?= e($a['title']) ?></h1>
  <p class="meta"><?= e(t('published', fmt_date($a['published_at']))) ?></p>
  <?php if (!empty($a['cover'])): ?><img class="post-cover" src="<?= e($a['cover']) ?>" alt="<?= e($a['title']) ?>" width="1200" height="675"><?php endif; ?>
  <?php if (!empty($a['excerpt'])): ?><p class="post-lead"><?= e($a['excerpt']) ?></p><?php endif; ?>
  <?php if ($fv = article_featured_video($a, $related)): $fthumb = video_thumb($fv); ?>
  <a class="post-watch" href="/video/<?= e($fv['slug']) ?>">
    <span class="pw-thumb"><?php if ($fthumb !== ''): ?><img src="<?= e($fthumb) ?>" alt="<?= e($fv['title']) ?>" width="480" height="270"><?php endif; ?>
      <span class="pw-play" aria-hidden="true"></span><?php if ((int)$fv['duration'] > 0): ?><span class="dur"><?= e(fmt_duration((int)$fv['duration'])) ?></span><?php endif; ?></span>
    <span class="pw-body"><span class="pw-cta">▶ <?= e(pin_cta_text()) ?></span>
      <span class="pw-title"><?= e($fv['title']) ?></span>
      <span class="card-meta"><?= e((string)$fv['channel_title']) ?> · <?= e(t('views', fmt_number((int)$fv['views']))) ?></span></span>
  </a>
  <?php endif; ?>
  <?php $cta = article_cta($a); ?>
  <div class="post-body"><?= md_render((string)$a['body'], in_array($cta['pos'], ['middle', 'both'], true) ? $cta['html'] : '', $cta['pos'] === 'middle') ?></div>
  <?php if (in_array($cta['pos'], ['end', 'both'], true)) echo $cta['html']; ?>
  <?= share_buttons(url('article/' . $a['slug']), $a['title'], pin_url('article', (string)$a['slug'], (string)$a['title']) ?: $image) ?>
</article>

<?php if ($related): ?>
<section class="block">
  <div class="block-head"><h2><?= e(t('related_videos')) ?></h2></div>
  <?= view('partials/grid', ['items' => $related, 'kind' => 'video']) ?>
</section>
<?php endif; ?>

<?php if ($more): ?>
<section class="block">
  <div class="block-head"><h2><?= e(t('related_articles')) ?></h2><a href="/articles"><?= e(t('view_all')) ?> →</a></div>
  <div class="article-list"><?php foreach ($more as $m): ?><?= view('partials/article_card', ['a' => $m]) ?><?php endforeach; ?></div>
</section>
<?php endif; ?>
