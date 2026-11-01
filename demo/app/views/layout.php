<?php
/** @var \Kip\View $this */
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $this->e($title ?? 'Site') ?></title>
<?php if (($description ?? '') !== ''): ?>
  <meta name="description" content="<?= $this->e($description) ?>">
<?php endif; ?>
  <link rel="icon" href="data:,">
  <style>
    body{font:1rem/1.6 system-ui,sans-serif;margin:0;color:#1a1a1a;background:#fff}
    a{color:#0b5cad}
    .wrap{max-width:46rem;margin:0 auto;padding:0 1rem}
    header nav a{margin-right:1rem}
    header{border-bottom:1px solid #ddd;padding:1rem 0}
    footer{border-top:1px solid #ddd;margin-top:3rem;padding:1rem 0;color:#555}
    .docs{display:grid;grid-template-columns:14rem 1fr;gap:2rem}
    @media (max-width:40rem){.docs{grid-template-columns:1fr}}
    mark{background:#fff3a3}
  </style>
</head>
<body>
  <header>
    <div class="wrap">
      <nav aria-label="Primary">
        <strong><?= $this->e($site ?? '') ?></strong>
<?php foreach ($nav ?? [] as $item):
    $on = $item['href'] === '/' ? ($path ?? '') === '/' : str_starts_with((string) ($path ?? ''), $item['href']); ?>
        <a href="<?= $this->e($item['href']) ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= $this->e($item['label']) ?></a>
<?php endforeach; ?>
      </nav>
    </div>
  </header>
  <main class="wrap">
<?= $content ?>
  </main>
  <footer>
    <div class="wrap"><?= $this->e($site ?? '') ?></div>
  </footer>
</body>
</html>
