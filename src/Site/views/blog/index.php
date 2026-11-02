<?php $this->layout('layout'); ?>
<h1><?= $this->e($heading) ?></h1>
<?php foreach ($posts as $p): ?>
<article>
  <h2><a href="<?= $this->e($urls->post($p['slug'])) ?>"><?= $this->e($p['title']) ?></a></h2>
  <p><time datetime="<?= $this->e($p['published_at_utc']) ?>"><?= $this->e(substr((string) $p['published_at'], 0, 10)) ?></time><?php if (($p['author_name'] ?? '') !== ''): ?> by <?= $urls->author((string) $p['author']) !== null ? '<a href="' . $this->e($urls->author((string) $p['author'])) . '">' . $this->e($p['author_name']) . '</a>' : $this->e($p['author_name']) ?><?php endif; ?></p>
<?php if (($p['summary'] ?? '') !== ''): ?>
  <p><?= $this->e($p['summary']) ?></p>
<?php endif; ?>
</article>
<?php endforeach; ?>
<?php if ($page > 1 || $hasNext): ?>
<nav aria-label="Pagination">
<?php if ($page > 1): ?><a rel="prev" href="<?= $this->e(\Kip\Cms\Pagination::url($base, $page - 1)) ?>">Newer Posts</a><?php endif; ?>
<?php if ($hasNext): ?><a rel="next" href="<?= $this->e(\Kip\Cms\Pagination::url($base, $page + 1)) ?>">Older Posts</a><?php endif; ?>
</nav>
<?php endif; ?>
