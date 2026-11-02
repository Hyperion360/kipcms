<?php $this->layout('layout'); ?>
<section>
  <h1><?= $this->e($author['name']) ?></h1>
<?php if (($author['bio'] ?? '') !== ''): ?>
  <p><?= $this->e($author['bio']) ?></p>
<?php endif; ?>
</section>
<?php foreach ($author['posts'] as $p): ?>
<article>
  <h2><a href="<?= $this->e($urls->post($p['slug'])) ?>"><?= $this->e($p['title']) ?></a></h2>
<?php if (($p['summary'] ?? '') !== ''): ?>
  <p><?= $this->e($p['summary']) ?></p>
<?php endif; ?>
</article>
<?php endforeach; ?>
<?php if ($page > 1 || $author['hasNext']): ?>
<nav aria-label="Pagination">
<?php if ($page > 1): ?><a rel="prev" href="<?= $this->e(\Kip\Cms\Pagination::url($base, $page - 1)) ?>">Newer Posts</a><?php endif; ?>
<?php if ($author['hasNext']): ?><a rel="next" href="<?= $this->e(\Kip\Cms\Pagination::url($base, $page + 1)) ?>">Older Posts</a><?php endif; ?>
</nav>
<?php endif; ?>
