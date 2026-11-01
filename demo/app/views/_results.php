<?php if ($q !== ''): ?>
<?php if ($results === []): ?>
<p>No results for <?= $this->e($q) ?>.</p>
<?php else: ?>
<ol>
<?php foreach ($results as $r):
    $href = match ($r['type']) {
        'post' => '/blog/' . $r['slug'],
        'docs' => '/docs/' . $r['docs_section'] . '/' . $r['slug'],
        default => '/' . $r['slug'],
    }; ?>
  <li>
    <a href="<?= $this->e($href) ?>"><?= $this->e($r['title']) ?></a>
    <p><?= \Kip\Cms\Search::mark((string) $r['snippet']) ?></p>
  </li>
<?php endforeach; ?>
</ol>
<?php endif; ?>
<?php endif; ?>
