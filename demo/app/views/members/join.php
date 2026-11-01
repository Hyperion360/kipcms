<?php $this->layout('layout'); ?>
<?php if ($ok): ?>
<h1>Thanks</h1>
<p>Your address is on the list. We do not send email from this site yet, so nothing will arrive until that changes.</p>
<p><a href="/blog">Back to the blog</a></p>
<?php else: ?>
<h1>Subscribe</h1>
<p role="alert">Please enter a valid email address, like name@example.com.</p>
<?= $this->render('members/_form', ['email' => $email, 'source' => '']) ?>
<?php endif; ?>
