<?php /** Newer and older links for a paged listing. @var int $page @var bool $hasNext @var string $base */ ?>
<?php if ($page > 1 || $hasNext): ?>
<nav class="pager" aria-label="Pagination">
<?php if ($page > 1): ?><a rel="prev" href="<?= $this->e(\Kip\Cms\Pagination::url($base, $page - 1)) ?>">Newer Posts</a><?php endif; ?>
<?php if ($hasNext): ?><a rel="next" href="<?= $this->e(\Kip\Cms\Pagination::url($base, $page + 1)) ?>">Older Posts</a><?php endif; ?>
</nav>
<?php endif; ?>
