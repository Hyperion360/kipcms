<?php
/** @var \Kip\View $this */
$home = isset($urls) && $urls !== null ? ($urls->home() ?? '/') : '/';
?>
<!doctype html>
<html lang="<?= $this->e($lang ?? 'en') ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $this->e($title ?? 'Site') ?></title>
<?= $head ?? '' ?>  <link rel="icon" href="data:,">
<?php if (($stylesheet ?? '') !== ''): ?>
  <link rel="stylesheet" href="<?= $this->e($stylesheet) ?>">
<?php endif; ?>
</head>
<body class="site">
  <a class="skip-link" href="#main">Skip to Content</a>
  <header class="site-head">
    <a class="brand" href="<?= $this->e($home) ?>"><?= $this->e($site ?? '') ?></a>
    <nav class="site-nav" aria-label="Primary">
<?php foreach ($nav ?? [] as $item): ?>
      <a href="<?= $this->e($item['href']) ?>"<?= $item['current'] ? ' aria-current="page"' : '' ?>><?= $this->e($item['label']) ?></a>
<?php endforeach; ?>
    </nav>
  </header>
  <main class="site-main" id="main">
<?= $content ?>
  </main>
  <footer class="site-foot">
    <p class="foot-brand"><?= $this->e($site ?? '') ?></p>
    <nav class="foot-nav" aria-label="Footer">
<?php foreach ($nav ?? [] as $item): ?>
      <a href="<?= $this->e($item['href']) ?>"><?= $this->e($item['label']) ?></a>
<?php endforeach; ?>
    </nav>
  </footer>
<?= $beacon ?? '' ?></body>
</html>
