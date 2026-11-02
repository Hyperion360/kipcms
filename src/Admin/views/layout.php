<?php /** @var \Kip\View $this */
$nav = $nav ?? '';
$link = static fn(string $key, string $href, string $label) => '<a class="kip-nav-link" href="' . $href . '"' . ($nav === $key ? ' aria-current="page"' : '') . '>' . $label . '</a>';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <link rel="icon" href="data:,">
  <title><?= $this->e($title) ?> | KipCMS admin</title>
  <style>
:root{color-scheme:light dark;
  --kip-bg:#f8f7f3;--kip-panel:#fff;--kip-side:#f1efe8;--kip-line:#e4e2da;--kip-line-soft:#eeece6;
  --kip-text:#1c2320;--kip-body:#4b544e;--kip-faint:#5f6962;
  --kip-accent:#1f4f42;--kip-accent-hover:#2a6a58;--kip-accent-soft:#e3ece6;--kip-btn:#1f4f42;--kip-btn-text:#fff;
  --kip-danger:#9c2f1d;--kip-danger-soft:#f6e6e1;--kip-warn-bg:#f7ecd4;--kip-warn-text:#7a4d00;
  --kip-wash:#e7e5dc;--kip-input-line:#cfccc2;--kip-chip-bg:#efede6;
  --kip-serif:ui-serif,'Iowan Old Style',Charter,Georgia,serif;--kip-mono:ui-monospace,'SF Mono',Menlo,monospace}
@media (prefers-color-scheme:dark){:root{
  --kip-bg:#141816;--kip-panel:#1b201d;--kip-side:#101311;--kip-line:#2a312d;--kip-line-soft:#232a26;
  --kip-text:#e6ebe7;--kip-body:#b4bdb7;--kip-faint:#939d96;
  --kip-accent:#8fc9b0;--kip-accent-hover:#a5d6c2;--kip-accent-soft:#1d3a31;--kip-btn:#2f6b5a;
  --kip-danger:#f08a74;--kip-danger-soft:#3a211b;--kip-warn-bg:#3a2e14;--kip-warn-text:#e8c270;
  --kip-wash:#232a26;--kip-input-line:#3a433e;--kip-chip-bg:#242b27}}
*{box-sizing:border-box}
html,body{margin:0}
body{background:var(--kip-bg);color:var(--kip-text);font:16px/1.6 system-ui,-apple-system,'Segoe UI',sans-serif}
@media (min-width:800px){body{display:flex;min-height:100vh}}
a{color:var(--kip-accent);text-decoration:none}a:hover{color:var(--kip-accent-hover)}
:focus-visible{outline:2px solid var(--kip-accent);outline-offset:2px}
code{font-family:var(--kip-mono);font-size:.92em}
.kip-side{background:var(--kip-side);border-bottom:1px solid var(--kip-line);padding:12px 16px;display:flex;flex-direction:column;gap:12px}
@media (min-width:800px){.kip-side{width:240px;flex:none;border-bottom:0;border-right:1px solid var(--kip-line);padding:28px 16px;position:sticky;top:0;height:100vh}}
.kip-brand{font-family:var(--kip-serif);font-style:italic;font-size:26px;color:var(--kip-text)}
.kip-nav{display:flex;flex-direction:column}
.kip-nav-link{display:flex;align-items:center;min-height:44px;padding:8px 10px;color:var(--kip-text)}
.kip-nav-link:hover{background:var(--kip-wash);color:var(--kip-text)}
.kip-nav-link[aria-current="page"]{background:var(--kip-panel);color:var(--kip-accent);font-weight:600}
.kip-who{margin-top:auto;font-size:13px;color:var(--kip-faint);border-top:1px solid var(--kip-line);padding-top:12px;display:flex;flex-direction:column;gap:8px}
.kip-main{flex:1;min-width:0;padding:24px 16px;display:flex;flex-direction:column;gap:24px}
@media (min-width:800px){.kip-main{padding:48px 56px;gap:32px}}
h1{margin:0;font-family:var(--kip-serif);font-weight:400;font-size:34px;line-height:1.15}
h2{margin:0;font-size:18px}
p{margin:0}
.kip-lede{color:var(--kip-body);max-width:40rem}
.kip-pagehead{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap}
.kip-btn{display:inline-flex;align-items:center;min-height:44px;padding:8px 18px;background:var(--kip-btn);color:var(--kip-btn-text);border:0;font:inherit;font-size:15px;font-weight:500;cursor:pointer}
.kip-btn:hover{background:var(--kip-accent-hover);color:var(--kip-btn-text)}
.kip-btn-quiet{background:transparent;color:var(--kip-accent);border:1px solid var(--kip-input-line)}
.kip-btn-quiet:hover{background:var(--kip-accent-soft);color:var(--kip-accent)}
.kip-btn-danger{background:var(--kip-danger);color:#fff}
.kip-cards{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:16px}
.kip-card{background:var(--kip-panel);border:1px solid var(--kip-line);padding:20px;display:flex;flex-direction:column;gap:8px}
.kip-card-count{font-family:var(--kip-serif);font-size:32px}
.kip-tablewrap{background:var(--kip-panel);border:1px solid var(--kip-line);overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:15px}
th{text-align:left;padding:12px;font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:var(--kip-faint);border-bottom:1px solid var(--kip-line)}
td{padding:12px;border-bottom:1px solid var(--kip-line-soft);vertical-align:top}
tbody tr:last-child td{border-bottom:0}
.kip-chip{display:inline-block;padding:2px 10px;background:var(--kip-chip-bg);color:var(--kip-body);font-size:13px;font-weight:600}
.kip-chip-published{background:var(--kip-accent-soft);color:var(--kip-accent)}
.kip-chip-scheduled{background:var(--kip-warn-bg);color:var(--kip-warn-text)}
.kip-filters{display:flex;gap:8px;flex-wrap:wrap}
.kip-filters a{display:inline-flex;align-items:center;min-height:44px;padding:6px 14px;border:1px solid var(--kip-line);background:var(--kip-panel);color:var(--kip-text)}
.kip-filters a[aria-current="page"]{border-color:var(--kip-accent);color:var(--kip-accent);font-weight:600}
.kip-pager{display:flex;justify-content:space-between;gap:12px;align-items:center;color:var(--kip-faint);font-size:14px}
.kip-form{background:var(--kip-panel);border:1px solid var(--kip-line);padding:24px;display:flex;flex-direction:column;gap:20px;max-width:46rem}
.kip-field{display:flex;flex-direction:column;gap:6px;font-weight:600;font-size:14px}
.kip-field input,.kip-field select,.kip-field textarea{font:inherit;font-weight:400;padding:10px 12px;border:1px solid var(--kip-input-line);background:var(--kip-bg);color:var(--kip-text);min-height:44px;width:100%}
.kip-field textarea{min-height:18rem;font-family:var(--kip-mono);font-size:14px;line-height:1.5}
.kip-hint{font-weight:400;font-size:13px;color:var(--kip-faint)}
.kip-actions{display:flex;gap:12px;flex-wrap:wrap}
.kip-alert{padding:14px 18px;background:var(--kip-danger-soft);color:var(--kip-danger);border-left:4px solid var(--kip-danger)}
.kip-alert ul{margin:8px 0 0;padding-left:20px}
.kip-alert li{margin:6px 0}
.kip-notice{padding:14px 18px;background:var(--kip-accent-soft);color:var(--kip-accent)}
.kip-diff{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px}
.kip-diff pre{margin:0;background:var(--kip-panel);border:1px solid var(--kip-line);padding:12px;overflow:auto;font:13px/1.5 var(--kip-mono);white-space:pre-wrap;word-break:break-word}
  </style>
</head>
<body>
  <nav class="kip-side" aria-label="Admin">
    <a class="kip-brand" href="/admin/cms">Kip</a>
    <div class="kip-nav">
      <?= $link('dashboard', '/admin/cms', 'Dashboard') ?>
      <?= $link('posts', '/admin/cms/posts', 'Posts') ?>
      <?= $link('content', '/admin/cms/content', 'Pages and docs') ?>
      <?= $link('media', '/admin/cms/media', 'Media') ?>
      <?= $link('authors', '/admin/cms/authors', 'Authors') ?>
      <?= $link('performance', '/admin/cms/performance', 'Performance') ?>
      <?= $link('members', '/admin/cms/members', 'Members') ?>
      <?= $link('settings', '/admin/cms/settings', 'Settings') ?>
      <a class="kip-nav-link" href="<?= $this->e($siteHome) ?>" target="_blank" rel="noopener">View site</a>
    </div>
    <div class="kip-who">
      <span>Signed in as <strong><?= $this->e($who) ?></strong></span>
<?php if ($logoutUrl !== ''): ?>
      <form method="post" action="<?= $this->e($logoutUrl) ?>">
        <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
        <button class="kip-btn kip-btn-quiet" type="submit">Log out</button>
      </form>
<?php endif; ?>
    </div>
  </nav>
  <main class="kip-main" id="main">
    <?= $content ?>
  </main>
</body>
</html>
