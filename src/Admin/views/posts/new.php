<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead"><div><h1>New post</h1><p class="kip-lede">Start with a title. It becomes a draft you can edit and publish later.</p></div></header>
<?php if ($error !== null): ?><p class="kip-alert" role="alert"><?= $this->e($error) ?></p><?php endif; ?>
<form class="kip-form" method="post" action="/admin/cms/posts/create">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <label class="kip-field">Title
    <input type="text" name="title" required maxlength="160" value="<?= $this->e($title_value) ?>">
  </label>
  <div class="kip-actions"><button class="kip-btn" type="submit">Create draft</button><a class="kip-btn kip-btn-quiet" href="/admin/cms/posts">Cancel</a></div>
</form>
