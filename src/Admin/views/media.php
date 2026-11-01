<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead">
  <div><h1>Media</h1><p class="kip-lede">Images and PDFs for posts and pages. Every file needs alt text: it is what search engines and screen readers see.</p></div>
</header>
<?php if ($notice !== ''): ?><p class="kip-notice" role="status"><?= $this->e($notice) ?></p><?php endif; ?>
<?php if ($errors !== []): ?>
  <div class="kip-alert" role="alert"><ul><?php foreach ($errors as $e): ?><li><?= $this->e($e) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<form class="kip-form" method="post" action="/admin/cms/media/upload" enctype="multipart/form-data">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <label class="kip-field">File
    <input type="file" name="file" required accept=".<?= $this->e(implode(',.', $extensions)) ?>">
    <span class="kip-hint">Allowed: <?= $this->e(implode(', ', $extensions)) ?>. The file's contents are checked, not just its name.</span>
  </label>
  <label class="kip-field">Alt text
    <input type="text" name="alt" required maxlength="300">
    <span class="kip-hint">Describe what the image shows, in a short sentence.</span>
  </label>
  <div class="kip-actions"><button class="kip-btn" type="submit">Upload</button></div>
</form>
<?php if ($rows === []): ?>
  <p class="kip-lede">Nothing uploaded yet.</p>
<?php else: ?>
<p class="kip-lede"><?= (int) $total ?> <?= $total === 1 ? 'file' : 'files' ?>. Use the path as <code>og_image</code> in a post's frontmatter.</p>
<div class="kip-tablewrap">
  <table>
    <thead><tr><th scope="col">File</th><th scope="col">Alt text</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><code><?= $this->e($r['path']) ?></code><br><span class="kip-hint"><?= $this->e($r['mime']) ?>, <?= $r['width'] !== null ? (int) $r['width'] . ' x ' . (int) $r['height'] . ', ' : '' ?><?= $this->e(number_format((int) $r['bytes'] / 1024, 1)) ?> KB</span></td>
        <td>
          <form method="post" action="/admin/cms/media/alt">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <input type="hidden" name="path" value="<?= $this->e($r['path']) ?>">
            <label class="kip-field"><span class="kip-hint">Alt text for <?= $this->e(basename($r['path'])) ?></span>
              <input type="text" name="alt" required maxlength="300" value="<?= $this->e($r['alt']) ?>"></label>
            <button class="kip-btn kip-btn-quiet" type="submit">Save alt text</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
