<?php $this->layout('layout'); ?>
<div class="docs">
<?= $this->render('docs/_sidebar', ['sections' => $sections, 'current' => $current]) ?>
  <article>
    <h1><?= $this->e($doc['title']) ?></h1>
    <div><?= $doc['html'] ?></div>
    <nav aria-label="Docs pages">
<?php if ($near['prev'] !== null): ?>
      <a rel="prev" href="/docs/<?= $this->e($near['prev']['section']) ?>/<?= $this->e($near['prev']['slug']) ?>">Previous: <?= $this->e($near['prev']['title']) ?></a>
<?php endif; ?>
<?php if ($near['next'] !== null): ?>
      <a rel="next" href="/docs/<?= $this->e($near['next']['section']) ?>/<?= $this->e($near['next']['slug']) ?>">Next: <?= $this->e($near['next']['title']) ?></a>
<?php endif; ?>
    </nav>
  </article>
</div>
