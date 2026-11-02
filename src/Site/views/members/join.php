<div class="column">
<?php if ($ok): ?>
  <header class="page-head">
    <h1>Thanks</h1>
  </header>
  <p class="notice">Your address is on the list. We do not send email from this site yet, so nothing will arrive until that changes.</p>
<?php if (($urls->blog() ?? $urls->home()) !== null): ?>
  <p><a href="<?= $this->e($urls->blog() ?? $urls->home()) ?>">Back to the <?= $urls->blog() !== null ? 'blog' : 'site' ?></a></p>
<?php endif; ?>
<?php elseif (!empty($full)): ?>
  <header class="page-head">
    <h1>Subscribe</h1>
  </header>
  <p class="notice notice-error" role="alert">Signups are paused for today because the daily limit has been reached. Please try again tomorrow.</p>
<?php else: ?>
  <header class="page-head">
    <h1>Subscribe</h1>
  </header>
  <p class="notice notice-error" role="alert">Please enter a valid email address, like name@example.com.</p>
<?= $this->render('members/_form', ['email' => $email, 'source' => '', 'urls' => $urls]) ?>
<?php endif; ?>
</div>
