<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead"><div><h1>New page or docs page</h1><p class="kip-lede">Starts as a draft. A docs page needs a section and an order so it lands in the sidebar.</p></div></header>
<?php if ($errors !== []): ?>
  <div class="kip-alert" role="alert"><ul><?php foreach ($errors as $e): ?><li><?= $this->e($e) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<form class="kip-form" method="post" action="/admin/cms/content/create">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <label class="kip-field">Type
    <select name="type">
      <option value="page"<?= $in['type'] === 'page' ? ' selected' : '' ?>>Page (a standalone address like /about)</option>
      <option value="docs"<?= $in['type'] === 'docs' ? ' selected' : '' ?>>Docs page (lives in the docs sidebar)</option>
    </select>
  </label>
  <label class="kip-field">Title
    <input type="text" name="title" required maxlength="160" value="<?= $this->e($in['title']) ?>">
  </label>
  <label class="kip-field">Docs section (docs pages only)
    <input type="text" name="section" maxlength="40" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= $this->e($in['section']) ?>">
    <span class="kip-hint">Example: guide. Pages in the same section are grouped in the sidebar.</span>
  </label>
  <label class="kip-field">Docs order (docs pages only)
    <input type="number" name="order" step="1" value="<?= $this->e($in['order']) ?>">
    <span class="kip-hint">A whole number. Lower comes first.</span>
  </label>
  <div class="kip-actions"><button class="kip-btn" type="submit">Create draft</button><a class="kip-btn kip-btn-quiet" href="/admin/cms/content">Cancel</a></div>
</form>
