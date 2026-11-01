<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead"><div><h1><?= $editing ? 'Edit author' : 'New author' ?></h1><p class="kip-lede">Saved as a small file in content/authors. You can add more detail there later.</p></div></header>
<?php if ($errors !== []): ?>
  <div class="kip-alert" role="alert"><ul><?php foreach ($errors as $e): ?><li><?= $this->e($e) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<form class="kip-form" method="post" action="<?= $editing ? '/admin/cms/authors/update/' . $this->e($in['id']) : '/admin/cms/authors/create' ?>">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <?php if ($editing): ?>
    <input type="hidden" name="file_hash" value="<?= $this->e($fileHash) ?>">
    <p><strong>Id:</strong> <code><?= $this->e($in['id']) ?></code> <span class="kip-hint">The id is the file name and cannot change.</span></p>
  <?php else: ?>
  <label class="kip-field">Id
    <input type="text" name="id" required maxlength="40" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= $this->e($in['id']) ?>">
    <span class="kip-hint">Used in the file name and in post frontmatter. Example: jane-doe</span>
  </label>
  <?php endif; ?>
  <label class="kip-field">Name
    <input type="text" name="name" required maxlength="80" value="<?= $this->e($in['name']) ?>">
  </label>
  <label class="kip-field">Bio (optional)
    <input type="text" name="bio" value="<?= $this->e($in['bio']) ?>">
  </label>
  <label class="kip-field">Website (optional)
    <input type="url" name="url" value="<?= $this->e($in['url']) ?>">
  </label>
  <div class="kip-actions"><button class="kip-btn" type="submit"><?= $editing ? 'Save author' : 'Create author' ?></button><a class="kip-btn kip-btn-quiet" href="/admin/cms/authors">Cancel</a></div>
</form>
<?php if ($editing): ?>
<form class="kip-form" method="post" action="/admin/cms/authors/delete/<?= $this->e($in['id']) ?>">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <p class="kip-hint">Delete this author. Refused while any post or page still names them. The file is kept in history.</p>
  <div class="kip-actions"><button class="kip-btn kip-btn-danger" type="submit">Delete author</button></div>
</form>
<?php endif; ?>
