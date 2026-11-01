<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead">
  <div><h1>History</h1><p class="kip-lede"><?= $this->e($title_value) ?>. Each row is the text this file had before a save replaced it. The newest 25 are kept.</p></div>
  <a class="kip-btn kip-btn-quiet" href="<?= $this->e($target->url('edit')) ?>">Back to the editor</a>
</header>
<?php if ($error !== ''): ?><p class="kip-alert" role="alert"><?= $this->e($error) ?></p><?php endif; ?>
<?php if ($revisions === []): ?>
  <p class="kip-lede">No earlier versions yet. The first save after this one will add one.</p>
<?php else: ?>
<div class="kip-tablewrap">
  <table>
    <thead><tr><th scope="col">Saved</th><th scope="col">By</th><th scope="col">Why</th><th scope="col">Fingerprint</th><th scope="col"><span class="kip-hint">Restore</span></th></tr></thead>
    <tbody>
    <?php foreach ($revisions as $r): ?>
      <tr>
        <td><?= $this->e($r['saved_at']) ?></td>
        <td><?= $this->e($r['saved_by'] !== '' ? $r['saved_by'] : '-') ?></td>
        <td><?= $this->e($r['reason']) ?></td>
        <td><code><?= $this->e(substr($r['hash'], 0, 10)) ?></code></td>
        <td>
          <form method="post" action="<?= $this->e($target->url('restore')) ?>">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <input type="hidden" name="revision" value="<?= (int) $r['id'] ?>">
            <button class="kip-btn kip-btn-quiet" type="submit">Restore this version</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
