<?php $this->layout('layout'); ?>
<div class="docs">
<?= $this->render('docs/_sidebar', ['sections' => $sections]) ?>
  <section>
    <h1>Documentation</h1>
    <p>Pick a page from the menu, or <a href="/docs/search">search the docs</a>.</p>
  </section>
</div>
