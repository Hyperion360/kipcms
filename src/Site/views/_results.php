<?php if ($q !== ''): ?>
<?php if ($results === []): ?>
<p class="empty-state">No results for <?= $this->e($q) ?>.</p>
<?php else: ?>
<ol class="results">
<?php foreach ($results as $r):
    $href = \Kip\Cms\Redirects::urlFor((string) $r['type'], (string) $r['slug'], (string) ($r['docs_section'] ?? ''), $urls); ?>
  <li>
    <a href="<?= $this->e($href) ?>"><?= $this->e($r['title']) ?></a>
    <p><?= \Kip\Cms\Search::mark((string) $r['snippet']) ?></p>
  </li>
<?php endforeach; ?>
</ol>
<?php endif; ?>
<?php endif; ?>
