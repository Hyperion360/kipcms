<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead">
  <div><h1>Authors</h1><p class="kip-lede">A post needs an author before it can be published.</p></div>
  <a class="kip-btn" href="/admin/cms/authors/new">New author</a>
</header>
<?php if ($notice !== ''): ?><p class="kip-notice" role="status"><?= $this->e($notice) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="kip-alert" role="alert"><?= $this->e($error) ?></p><?php endif; ?>
<?php if ($rows === []): ?>
  <p class="kip-lede">No authors yet. <a href="/admin/cms/authors/new">Create the first one.</a></p>
<?php else: ?>
<div class="kip-tablewrap">
  <table>
    <thead><tr><th scope="col">Name</th><th scope="col">Id</th><th scope="col">Posts</th><th scope="col"><span class="kip-hint">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr><td><?= $this->e($r['name']) ?></td><td><code><?= $this->e($r['id']) ?></code></td><td><?= (int) $r['posts'] ?></td><td><a href="/admin/cms/authors/edit/<?= $this->e($r['id']) ?>">Edit</a></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
