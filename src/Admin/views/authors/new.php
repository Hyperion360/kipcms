<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead"><div><h1>New author</h1><p class="kip-lede">Saved as a small file in content/authors. You can add more detail there later.</p></div></header>
<?php if ($errors !== []): ?>
  <div class="kip-alert" role="alert"><ul><?php foreach ($errors as $e): ?><li><?= $this->e($e) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<form class="kip-form" method="post" action="/admin/cms/authors/create">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <label class="kip-field">Id
    <input type="text" name="id" required maxlength="40" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= $this->e($in['id']) ?>">
    <span class="kip-hint">Used in the file name and in post frontmatter. Example: jane-doe</span>
  </label>
  <label class="kip-field">Name
    <input type="text" name="name" required maxlength="80" value="<?= $this->e($in['name']) ?>">
  </label>
  <label class="kip-field">Bio (optional)
    <input type="text" name="bio" value="<?= $this->e($in['bio']) ?>">
  </label>
  <label class="kip-field">Website (optional)
    <input type="url" name="url" value="<?= $this->e($in['url']) ?>">
  </label>
  <div class="kip-actions"><button class="kip-btn" type="submit">Create author</button><a class="kip-btn kip-btn-quiet" href="/admin/cms/authors">Cancel</a></div>
</form>
