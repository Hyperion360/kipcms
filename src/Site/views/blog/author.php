<div class="column">
  <header class="page-head">
    <h1><?= $this->e($author['name']) ?></h1>
<?php if (($author['bio'] ?? '') !== ''): ?>
    <p class="summary"><?= $this->e($author['bio']) ?></p>
<?php endif; ?>
  </header>
<?php foreach ($author['posts'] as $p): ?>
  <article class="post-item">
    <h2><a href="<?= $this->e($urls->post($p['slug'])) ?>"><?= $this->e($p['title']) ?></a></h2>
<?php if (($p['summary'] ?? '') !== ''): ?>
    <p class="summary"><?= $this->e($p['summary']) ?></p>
<?php endif; ?>
  </article>
<?php endforeach; ?>
<?= $this->render('_pager', ['page' => $page, 'hasNext' => $author['hasNext'], 'base' => $base]) ?>
</div>
