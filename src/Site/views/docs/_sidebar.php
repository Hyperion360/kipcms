<nav aria-label="Docs">
<?php foreach ($sections as $s):
    $open = ($current ?? null) === null || $current[0] === $s['section']; ?>
  <details<?= $open ? ' open' : '' ?>>
    <summary><?= $this->e($s['label']) ?></summary>
    <ul>
<?php foreach ($s['pages'] as $p):
    $here = ($current ?? null) === [$p['section'], $p['slug']]; ?>
      <li><a href="/docs/<?= $this->e($p['section']) ?>/<?= $this->e($p['slug']) ?>"<?= $here ? ' aria-current="page"' : '' ?>><?= $this->e($p['title']) ?></a></li>
<?php endforeach; ?>
    </ul>
  </details>
<?php endforeach; ?>
</nav>
