<?php /** @var \Kip\View $this */ $this->layout('layout');
$url = static fn(string $status, int $page): string => '/admin/cms/posts?' . http_build_query(array_filter(['status' => $status, 'page' => $page > 1 ? $page : null]));
?>
<header class="kip-pagehead">
  <div>
    <h1>Posts</h1>
    <p class="kip-lede">Every post file in the index. Drafts come first.</p>
  </div>
  <a class="kip-btn" href="/admin/cms/posts/new">New post</a>
</header>
<?php if ($notice !== ''): ?><p class="kip-notice" role="status"><?= $this->e($notice) ?></p><?php endif; ?>
<nav class="kip-filters" aria-label="Filter by status">
  <a href="/admin/cms/posts"<?= $status === '' ? ' aria-current="page"' : '' ?>>All (<?= (int) array_sum($counts) ?>)</a>
  <?php foreach ($counts as $name => $n): ?>
    <a href="<?= $this->e($url($name, 1)) ?>"<?= $status === $name ? ' aria-current="page"' : '' ?>><?= $this->e(ucfirst($name)) ?> (<?= (int) $n ?>)</a>
  <?php endforeach; ?>
</nav>
<?php if ($scheduled !== []): ?>
<section aria-labelledby="scheduled-h">
  <h2 id="scheduled-h">Scheduled</h2>
  <div class="kip-tablewrap">
    <table>
      <thead><tr><th scope="col">Title</th><th scope="col">Goes live</th></tr></thead>
      <tbody>
      <?php foreach ($scheduled as $r):
          $ok = preg_match('~^posts/([a-z0-9]+(?:[-_][a-z0-9]+)*)\.md$~D', (string) $r['path'], $m) === 1; ?>
        <tr>
          <td><?php if ($ok): ?><a href="/admin/cms/posts/edit/<?= $this->e($m[1]) ?>"><?= $this->e($r['title'] !== '' ? $r['title'] : '(untitled)') ?></a><?php else: ?><?= $this->e($r['title']) ?><?php endif; ?></td>
          <td><span class="kip-chip kip-chip-scheduled">Due <?= $this->e($r['published_at']) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>
<?php if ($rows === []): ?>
  <p class="kip-lede">No posts here yet. <a href="/admin/cms/posts/new">Write the first one.</a></p>
<?php else: ?>
<div class="kip-tablewrap">
  <table>
    <thead><tr><th scope="col">Title</th><th scope="col">Status</th><th scope="col">Author</th><th scope="col">Published</th><th scope="col">Updated</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $editable = preg_match('~^posts/([a-z0-9]+(?:[-_][a-z0-9]+)*)\.md$~D', (string) $r['path'], $m) === 1; ?>
      <tr>
        <td><?php if ($editable): ?><a href="/admin/cms/posts/edit/<?= $this->e($m[1]) ?>"><?= $this->e($r['title'] !== '' ? $r['title'] : '(untitled)') ?></a><?php else: ?><?= $this->e($r['title']) ?> <span class="kip-hint">(rename the file to edit it here)</span><?php endif; ?></td>
        <td><span class="kip-chip kip-chip-<?= $this->e($r['status']) ?>"><?= $this->e($r['status']) ?></span></td>
        <td><?= $this->e($r['author'] !== '' ? $r['author'] : '-') ?></td>
        <td><?= $this->e($r['published_at'] !== '' ? $r['published_at'] : '-') ?></td>
        <td><?= $this->e($r['updated_at'] !== '' ? $r['updated_at'] : '-') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<nav class="kip-pager" aria-label="Pages">
  <span>Page <?= (int) $page ?></span>
  <span>
    <?php if ($page > 1): ?><a href="<?= $this->e($url($status, $page - 1)) ?>" rel="prev">Newer</a><?php endif; ?>
    <?php if ($hasNext): ?><a href="<?= $this->e($url($status, $page + 1)) ?>" rel="next">Older</a><?php endif; ?>
  </span>
</nav>
