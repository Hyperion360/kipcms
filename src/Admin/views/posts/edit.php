<?php /** @var \Kip\View $this */ $this->layout('layout');
$meta = $doc->meta;
$publishedAt = is_string($meta['published_at'] ?? null) ? $meta['published_at'] : '';
?>
<header class="kip-pagehead">
  <div>
    <h1>Edit <?= $type === 'docs' ? 'docs page' : $this->e($type) ?></h1>
    <p class="kip-lede">
      <span class="kip-chip kip-chip-<?= $this->e($status) ?>"><?= $this->e($status) ?></span>
      <?php if ($publishedAt !== ''): ?> <?= $status === 'scheduled' ? 'Goes live' : 'Published' ?> <?= $this->e($publishedAt) ?>.<?php endif; ?>
      <?php if ($status === 'published' && $live !== ''): ?> <a href="<?= $this->e($live) ?>" target="_blank" rel="noopener">View live</a><?php endif; ?>
    </p>
  </div>
  <span class="kip-actions">
    <a class="kip-btn kip-btn-quiet" href="<?= $this->e($target->url('history')) ?>">History</a>
    <a class="kip-btn kip-btn-quiet" href="<?= $target->listNav() === 'posts' ? '/admin/cms/posts' : '/admin/cms/content' ?>">Back to the list</a>
  </span>
</header>
<?php if ($notice !== ''): ?><p class="kip-notice" role="status"><?= $this->e($notice) ?></p><?php endif; ?>
<?php if ($report !== null && !$report->isEmpty()): ?>
  <div class="kip-alert" role="alert">
    <strong><?= (int) $report->total() ?> <?= $report->total() === 1 ? 'problem' : 'problems' ?> to fix first. Nothing was saved.</strong>
    <ul>
      <?php foreach ($report->shown() as $v): ?>
        <li><strong><?= $this->e($v->field) ?>:</strong> <?= $this->e($v->message) ?><?php if ($v->hint !== null): ?> <span class="kip-hint">Hint: <?= $this->e($v->hint) ?></span><?php endif; ?> <code><?= $this->e($v->code) ?></code></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($report->hidden() > 0): ?><p>And <?= (int) $report->hidden() ?> more.</p><?php endif; ?>
  </div>
<?php endif; ?>
<form class="kip-form" method="post" action="<?= $this->e($target->url('save')) ?>">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <input type="hidden" name="file_hash" value="<?= $this->e($fileHash) ?>">
  <input type="hidden" name="original_title" value="<?= $this->e($originalTitle) ?>">
  <label class="kip-field">Title
    <input type="text" name="title" maxlength="400" value="<?= $this->e($meta['title'] ?? '') ?>">
  </label>
  <label class="kip-field">Slug
    <input type="text" name="slug" value="<?= $this->e($slug) ?>">
    <span class="kip-hint">The address: <?= $this->e($live !== '' ? $live : '/blog/your-slug') ?>. It follows the title until you edit it by hand.</span>
  </label>
  <label class="kip-field">Summary
    <input type="text" name="summary" value="<?= $this->e($meta['summary'] ?? '') ?>">
    <span class="kip-hint">Up to 160 characters. Becomes the meta description.</span>
  </label>
  <?php if ($type === 'docs'): ?>
  <label class="kip-field">Docs section
    <input type="text" name="docs_section" value="<?= $this->e($docsSection) ?>">
    <span class="kip-hint">Groups the page in the docs sidebar. Example: guide</span>
  </label>
  <label class="kip-field">Docs order
    <input type="text" inputmode="numeric" name="docs_order" value="<?= $this->e($docsOrder) ?>">
    <span class="kip-hint">A whole number. Lower comes first.</span>
  </label>
  <?php endif; ?>
  <label class="kip-field">Author
    <select name="author">
      <option value="">No author</option>
      <?php $known = false; foreach ($authors as $a): $known = $known || $a['id'] === $author; ?>
        <option value="<?= $this->e($a['id']) ?>"<?= $a['id'] === $author ? ' selected' : '' ?>><?= $this->e($a['name']) ?> (<?= $this->e($a['id']) ?>)</option>
      <?php endforeach; ?>
      <?php if ($author !== '' && !$known): ?><option value="<?= $this->e($author) ?>" selected><?= $this->e($author) ?> (not in the authors list)</option><?php endif; ?>
    </select>
    <?php if ($authors === []): ?><span class="kip-hint">No authors yet. <a href="/admin/cms/authors/new">Create one</a> before you publish.</span><?php endif; ?>
  </label>
  <label class="kip-field">Tags
    <input type="text" name="tags" value="<?= $this->e($tags) ?>">
    <span class="kip-hint">Comma separated. Spaces become hyphens.</span>
  </label>
  <label class="kip-field">Body (markdown)
    <textarea name="body" rows="20">
<?= $this->e($doc->body) ?></textarea>
  </label>
  <?php if ($status !== 'published'): ?>
  <label class="kip-field">Schedule for
    <input type="datetime-local" name="scheduled_for" value="<?= $this->e($scheduledFor) ?>">
    <span class="kip-hint">Site time (<?= $this->e($timezone) ?>). Pick a future time and press Schedule: it stays hidden until then and goes live on its own.</span>
  </label>
  <?php endif; ?>
  <div class="kip-actions">
    <button class="kip-btn kip-btn-quiet" type="submit"><?= $status === 'draft' ? 'Save draft' : 'Save changes' ?></button>
    <?php if ($status !== 'published'): ?>
      <button class="kip-btn kip-btn-quiet" type="submit" formaction="<?= $this->e($target->url('schedule')) ?>">Schedule</button>
      <button class="kip-btn" type="submit" formaction="<?= $this->e($target->url('publish')) ?>">Publish now</button>
    <?php endif; ?>
  </div>
</form>
<?php if ($status !== 'draft'): ?>
<form class="kip-form" method="post" action="<?= $this->e($target->url('unpublish')) ?>">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <p class="kip-hint">Take it off the site and turn it back into a draft. Nothing is deleted.</p>
  <div class="kip-actions"><button class="kip-btn kip-btn-quiet" type="submit">Unpublish to draft</button></div>
</form>
<?php endif; ?>
