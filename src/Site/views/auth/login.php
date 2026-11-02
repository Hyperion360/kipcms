<?php /** @var \Kip\View $this */ ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <link rel="icon" href="data:,">
  <title>Log in</title>
  <style>
    :root{color-scheme:light dark}
    body{margin:0;min-height:100vh;display:grid;place-items:center;font:16px/1.6 system-ui,sans-serif;background:Canvas;color:CanvasText}
    form{width:min(24rem,calc(100vw - 32px));display:flex;flex-direction:column;gap:16px}
    label{display:flex;flex-direction:column;gap:6px;font-weight:600}
    input{font:inherit;padding:10px 12px;min-height:44px}
    button{font:inherit;min-height:44px;padding:8px 18px;cursor:pointer}
    .alert{padding:10px 14px;border-left:4px solid #9c2f1d;background:color-mix(in srgb,#9c2f1d 12%,Canvas)}
  </style>
</head>
<body>
  <main>
    <h1>Log in</h1>
    <?php if ($error !== null): ?><p class="alert" role="alert"><?= $this->e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= $this->e($urls->attempt()) ?>">
      <input type="hidden" name="_token" value="">
      <label>Email <input type="email" name="email" required autocomplete="email" value="<?= $this->e($email) ?>"></label>
      <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
      <button type="submit">Log in</button>
    </form>
  </main>
</body>
</html>
