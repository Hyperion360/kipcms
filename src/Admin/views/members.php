<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead">
  <div><h1>Members</h1><p class="kip-lede">Email addresses captured by the signup form. Nothing is sent to them from here.</p></div>
  <a class="kip-btn" href="/admin/cms/members/export">Download CSV</a>
</header>
<?php if ($rows === []): ?>
  <p class="kip-lede">No one has signed up yet.</p>
<?php else: ?>
<p class="kip-lede"><?= (int) $total ?> <?= $total === 1 ? 'member' : 'members' ?><?= $total > $shown ? ', newest ' . (int) $shown . ' shown. The CSV has everyone.' : '.' ?></p>
<div class="kip-tablewrap">
  <table>
    <thead><tr><th scope="col">Email</th><th scope="col">Source</th><th scope="col">Signed up</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr><td><?= $this->e($r['email']) ?></td><td><?= $this->e($r['source'] !== '' ? $r['source'] : '-') ?></td><td><?= $this->e($r['created_at']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
