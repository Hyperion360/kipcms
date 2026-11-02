<div class="column">
  <header class="page-head">
    <h1><?= $this->e($heading) ?></h1>
  </header>
<?php if ($posts === []): ?>
  <p class="empty-state">No posts yet.</p>
<?php endif; ?>
<?php foreach ($posts as $p): ?>
  <article class="post-item">
    <h2><a href="<?= $this->e($urls->post($p['slug'])) ?>"><?= $this->e($p['title']) ?></a></h2>
<?= $this->render('_byline', ['p' => $p, 'urls' => $urls]) ?>
<?php if (($p['summary'] ?? '') !== ''): ?>
    <p class="summary"><?= $this->e($p['summary']) ?></p>
<?php endif; ?>
  </article>
<?php endforeach; ?>
<?= $this->render('_pager', ['page' => $page, 'hasNext' => $hasNext, 'base' => $base]) ?>
</div>
