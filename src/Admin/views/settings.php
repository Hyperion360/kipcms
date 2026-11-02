<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead"><div><h1>Settings</h1><p class="kip-lede">Site identity. Saving clears the whole page cache, because every page uses these values.</p></div></header>
<?php if ($hostSet !== []): ?><p class="kip-notice">The host app sets <?= $this->e(implode(', ', $hostSet)) ?> in its config, which wins over what you save here.</p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="kip-notice" role="status"><?= $this->e($notice) ?></p><?php endif; ?>
<?php if ($errors !== []): ?>
  <div class="kip-alert" role="alert"><strong>Nothing was saved.</strong><ul><?php foreach ($errors as $e): ?><li><?= $this->e($e) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<form class="kip-form" method="post" action="/admin/cms/settings/save">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <label class="kip-field">Site name
    <input type="text" name="name" required maxlength="120" value="<?= $this->e($in['name']) ?>">
  </label>
  <label class="kip-field">Description
    <input type="text" name="description" maxlength="300" value="<?= $this->e($in['description']) ?>">
  </label>
  <label class="kip-field">Base URL
    <input type="url" name="base_url" required value="<?= $this->e($in['base_url']) ?>">
    <span class="kip-hint">The public address, for example https://example.com. Canonical links, the sitemap and the feed are built from it.</span>
  </label>
  <label class="kip-field">Publisher type
    <select name="org_type">
      <?php foreach (['Organization', 'Person'] as $t): ?>
        <option value="<?= $this->e($t) ?>"<?= $in['org_type'] === $t ? ' selected' : '' ?>><?= $this->e($t) ?></option>
      <?php endforeach; ?>
    </select>
    <span class="kip-hint">Choose Person for a solo site.</span>
  </label>
  <label class="kip-field">Publisher name
    <input type="text" name="org_name" maxlength="120" value="<?= $this->e($in['org_name']) ?>">
    <span class="kip-hint">Leave empty to use the site name.</span>
  </label>
  <label class="kip-field">Timezone
    <select name="timezone">
      <?php foreach ($zones as $z): ?>
        <option value="<?= $this->e($z) ?>"<?= $in['timezone'] === $z ? ' selected' : '' ?>><?= $this->e($z) ?></option>
      <?php endforeach; ?>
    </select>
    <span class="kip-hint">Dates you schedule and the dates in feeds use this zone.</span>
  </label>
  <label class="kip-field">Logo address (optional)
    <input type="url" name="logo" value="<?= $this->e($in['logo']) ?>">
  </label>
  <label class="kip-field">Profile links (optional)
    <textarea name="same_as" rows="4" style="min-height:7rem"><?= $this->e($in['same_as']) ?></textarea>
    <span class="kip-hint">One full address per line, for your social profiles.</span>
  </label>
  <div class="kip-field">
    <input type="hidden" name="analytics" value="0">
    <label><input type="checkbox" name="analytics" value="1"<?= ($in['analytics'] ?? '0') === '1' ? ' checked' : '' ?>> Measure visits</label>
    <span class="kip-hint">Off by default. When on, public pages carry one small script that reports page views, scrolling and clicks you mark up to this site only. No cookies, no third parties, nothing stored about the visitor, and every page works the same without it. Switching it clears the page cache.</span>
  </div>
  <div class="kip-actions"><button class="kip-btn" type="submit">Save settings</button></div>
</form>
