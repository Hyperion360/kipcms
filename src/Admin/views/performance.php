<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<?php
$sign = static fn(int $n): string => ($n > 0 ? '+' : '') . $n;
?>
<header class="kip-pagehead">
  <div><h1>Content performance</h1><p class="kip-lede">Search clicks over the latest 28 days against the 28 before, for published pages. Data comes from the nightly Search Console import.</p></div>
</header>

<?php if ($status['error'] !== null): ?>
  <p class="kip-alert" role="alert"><strong>The last import failed</strong> (<?= $this->e($status['error']['at']) ?>, for <?= $this->e($status['error']['date']) ?>): <?= $this->e($status['error']['message']) ?></p>
<?php endif; ?>
<?php if ($status['watermark'] === null): ?>
  <p class="kip-lede">No Search Console data has been imported yet. Run <code>php bin/kip cms:gsc:fetch</code> once credentials are set up (see demo/README.md).</p>
<?php else: ?>
  <p class="kip-lede">Newest snapshot: <?= $this->e($status['watermark']) ?><?= $status['behind_days'] ? ', ' . (int) $status['behind_days'] . ' day' . ($status['behind_days'] === 1 ? '' : 's') . ' behind' : '' ?>.</p>
<?php endif; ?>

<form method="get" action="/admin/cms/performance" class="kip-filters">
  <?php foreach (['method' => ['Created by', $options['methods']], 'series' => ['Series', $options['series']], 'tag' => ['Tag', $options['tags']]] as $name => [$label, $values]): ?>
    <label><?= $this->e($label) ?>
      <select name="<?= $this->e($name) ?>">
        <option value="">Any</option>
        <?php foreach ($values as $v): ?>
          <option value="<?= $this->e($v) ?>"<?= $filters[$name] === $v ? ' selected' : '' ?>><?= $this->e($v) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  <?php endforeach; ?>
  <button class="kip-btn" type="submit">Filter</button>
</form>

<?php foreach (['movers' => ['Movers', 'No pages gained clicks in this window.', $movers], 'decliners' => ['Decliners', 'No pages lost clicks in this window.', $decliners]] as [$heading, $empty, $rows]): ?>
  <h2><?= $this->e($heading) ?></h2>
  <?php if ($rows === []): ?>
    <p class="kip-lede"><?= $this->e($empty) ?></p>
  <?php else: ?>
  <div class="kip-tablewrap">
    <table>
      <thead><tr><th scope="col">Page</th><th scope="col">Created by</th><th scope="col">Series</th><th scope="col">Clicks now</th><th scope="col">Clicks before</th><th scope="col">Change</th><th scope="col">Avg position</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><a href="<?= $this->e($r['url']) ?>"><?= $this->e($r['title']) ?></a><br><small><?= $this->e($r['url']) ?></small></td>
          <td><?= $this->e((string) ($r['method'] ?? '') !== '' ? $r['method'] : '-') ?></td>
          <td><?= $this->e((string) ($r['series'] ?? '') !== '' ? $r['series'] : '-') ?></td>
          <td><?= (int) $r['clicks_now'] ?></td>
          <td><?= (int) $r['clicks_before'] ?></td>
          <td><?= $this->e($sign((int) $r['delta'])) ?></td>
          <td><?= $r['position'] === null ? '-' : $this->e(number_format((float) $r['position'], 1)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
<?php endforeach; ?>

<h2>Search term targets</h2>
<?php if ($targets === []): ?>
  <p class="kip-lede">No page lists a <code>search_term_targets</code> entry yet, or no query data is stored. Query numbers are site-wide, so each row shows how the whole site does for the term, not what that page earned.</p>
<?php else: ?>
  <p class="kip-lede">Each term is the query a page is written to win, with the site's numbers for it over the same window. Search Console query data is site-wide, so a term shared by two pages shows the same numbers on both.</p>
  <div class="kip-tablewrap">
    <table>
      <thead><tr><th scope="col">Page</th><th scope="col">Target term</th><th scope="col">Clicks</th><th scope="col">Impressions</th><th scope="col">Avg position</th></tr></thead>
      <tbody>
      <?php foreach ($targets as $t): ?>
        <tr>
          <td><a href="<?= $this->e($t['url']) ?>"><?= $this->e($t['title']) ?></a></td>
          <td><?= $this->e($t['term']) ?><?= $t['seen'] ? '' : ' (never reported)' ?></td>
          <td><?= (int) $t['clicks'] ?></td>
          <td><?= (int) $t['impressions'] ?></td>
          <td><?= $t['position'] === null ? '-' : $this->e(number_format((float) $t['position'], 1)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<h2>When a page keeps losing</h2>
<p class="kip-lede">A page that keeps declining and has no reason to exist is a kill signal. Remove or merge it, then point its old address at the best replacement so readers and search engines follow: <code>php bin/kip cms:redirect /old-address /new-address --reason=kill-signal</code>. Redirects are permanent (301) by default and the page cache is cleared for you.</p>
