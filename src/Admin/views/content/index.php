<?php /** @var \Kip\View $this */ $this->layout('layout');
$url = static fn(string $type, int $page): string => '/admin/cms/content?' . http_build_query(array_filter(['type' => $type, 'page' => $page > 1 ? $page : null]));
?>
<header class="kip-pagehead">
  <div><h1>Pages and docs</h1><p class="kip-lede">Standalone pages and documentation pages. Posts have their own list.</p></div>
  <a class="kip-btn" href="/admin/cms/content/new">New page or docs page</a>
</header>
<nav class="kip-filters" aria-label="Filter by type">
  <a href="/admin/cms/content"<?= $type === '' ? ' aria-current="page"' : '' ?>>All</a>
  <a href="<?= $this->e($url('page', 1)) ?>"<?= $type === 'page' ? ' aria-current="page"' : '' ?>>Pages</a>
  <a href="<?= $this->e($url('docs', 1)) ?>"<?= $type === 'docs' ? ' aria-current="page"' : '' ?>>Docs</a>
</nav>
<?php if ($rows === []): ?>
  <p class="kip-lede">Nothing here yet. <a href="/admin/cms/content/new">Create the first one.</a></p>
<?php else: ?>
<div class="kip-tablewrap">
  <table>
    <thead><tr><th scope="col">Title</th><th scope="col">Type</th><th scope="col">Section</th><th scope="col">Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $ok = preg_match('~^(?:pages|docs/([a-z0-9]+(?:-[a-z0-9]+)*))/([a-z0-9]+(?:[-_][a-z0-9]+)*)\.md$~D', (string) $r['path'], $m) === 1 && ($m[1] ?? '') !== 'pages';
        $dir = ($m[1] ?? '') !== '' ? $m[1] : 'pages'; ?>
      <tr>
        <td><?php if ($ok): ?><a href="/admin/cms/content/edit/<?= $this->e($dir) ?>/<?= $this->e($m[2]) ?>"><?= $this->e($r['title'] !== '' ? $r['title'] : '(untitled)') ?></a><?php else: ?><?= $this->e($r['title']) ?> <span class="kip-hint">(rename the file to edit it here)</span><?php endif; ?></td>
        <td><?= $this->e($r['type']) ?></td>
        <td><?= $this->e($r['docs_section'] !== '' ? $r['docs_section'] : '-') ?></td>
        <td><span class="kip-chip kip-chip-<?= $this->e($r['status']) ?>"><?= $this->e($r['status']) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<nav class="kip-pager" aria-label="Pages">
  <span>Page <?= (int) $page ?></span>
  <span>
    <?php if ($page > 1): ?><a href="<?= $this->e($url($type, $page - 1)) ?>" rel="prev">Previous</a><?php endif; ?>
    <?php if ($hasNext): ?><a href="<?= $this->e($url($type, $page + 1)) ?>" rel="next">Next</a><?php endif; ?>
  </span>
</nav>
