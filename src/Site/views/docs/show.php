<div class="docs-layout">
<?= $this->render('docs/_sidebar', ['sections' => $sections, 'current' => $current, 'urls' => $urls]) ?>
  <article class="docs-content">
    <header class="page-head">
      <h1><?= $this->e($doc['title']) ?></h1>
    </header>
<?php if ($toc !== []): ?>
    <nav class="toc" aria-label="On this page">
      <ul>
<?php foreach ($toc as $t): ?>
        <li<?= $t['level'] > 2 ? ' class="toc-sub"' : '' ?>><a href="#<?= $this->e($t['id']) ?>"><?= $this->e($t['text']) ?></a></li>
<?php endforeach; ?>
      </ul>
    </nav>
<?php endif; ?>
    <div class="entry-body"><?= $doc['html'] ?></div>
    <nav class="pager" aria-label="Docs pages">
<?php if ($near['prev'] !== null): ?>
      <a rel="prev" href="<?= $this->e($near['prev']['href']) ?>">Previous: <?= $this->e($near['prev']['label']) ?></a>
<?php endif; ?>
<?php if ($near['next'] !== null): ?>
      <a rel="next" href="<?= $this->e($near['next']['href']) ?>">Next: <?= $this->e($near['next']['label']) ?></a>
<?php endif; ?>
    </nav>
  </article>
</div>
