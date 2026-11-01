<?php /** @var \Kip\View $this */ $this->layout('layout');
$show = ['title', 'slug', 'summary', 'author', 'status', 'updated_at'];
$flat = static fn(mixed $v): string => is_array($v) ? implode(', ', array_map('strval', $v)) : (string) $v;
?>
<header class="kip-pagehead"><div><h1>This post changed while you were editing</h1><p class="kip-lede">Someone, or something outside the editor, saved a newer version. Nothing of yours was written yet.</p></div></header>
<div class="kip-alert" role="alert">Review both versions below. You can keep the newer one, or save yours over it. Either way the replaced version stays in history.</div>
<div class="kip-tablewrap">
  <table>
    <thead><tr><th scope="col">Field</th><th scope="col">On disk now</th><th scope="col">Your version</th></tr></thead>
    <tbody>
    <?php foreach ($show as $k): ?>
      <tr><th scope="row"><?= $this->e($k) ?></th><td><?= $this->e($flat($theirs->meta[$k] ?? '')) ?></td><td><?= $this->e($flat($mine->meta[$k] ?? '')) ?></td></tr>
    <?php endforeach; ?>
      <tr><th scope="row">body</th><td><pre><?= $this->e($theirs->body) ?></pre></td><td><pre><?= $this->e($mine->body) ?></pre></td></tr>
    </tbody>
  </table>
</div>
<form class="kip-form" method="post" action="<?= $this->e($target->url('overwrite')) ?>">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <input type="hidden" name="file_hash" value="<?= $this->e($theirHash) ?>">
  <input type="hidden" name="original_title" value="<?= $this->e($originalTitle) ?>">
  <input type="hidden" name="intent" value="<?= $this->e($intent) ?>">
  <input type="hidden" name="title" value="<?= $this->e($mine->meta['title'] ?? '') ?>">
  <input type="hidden" name="slug" value="<?= $this->e($mine->meta['slug'] ?? '') ?>">
  <input type="hidden" name="summary" value="<?= $this->e($mine->meta['summary'] ?? '') ?>">
  <input type="hidden" name="author" value="<?= $this->e($mine->meta['author'] ?? '') ?>">
  <input type="hidden" name="tags" value="<?= $this->e($flat($mine->meta['tags'] ?? '')) ?>">
  <input type="hidden" name="docs_section" value="<?= $this->e($flat($mine->meta['docs']['section'] ?? '')) ?>">
  <input type="hidden" name="docs_order" value="<?= $this->e($flat($mine->meta['docs']['order'] ?? '')) ?>">
  <input type="hidden" name="scheduled_for" value="<?= $this->e($scheduledFor) ?>">
  <input type="hidden" name="body" value="<?= $this->e($mine->body) ?>">
  <div class="kip-actions">
    <button class="kip-btn" type="submit">Save my version over it</button>
    <a class="kip-btn kip-btn-quiet" href="<?= $this->e($target->url('edit')) ?>">Discard mine, reload the newer one</a>
  </div>
</form>
