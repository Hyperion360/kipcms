<?php $this->layout('layout'); ?>
<div class="docs">
<?= $this->render('docs/_sidebar', ['sections' => $sections, 'urls' => $urls]) ?>
  <section>
    <h1>Documentation</h1>
    <p>Pick a page from the menu, or <a href="<?= $this->e($urls->docsSearch()) ?>">search the docs</a>.</p>
  </section>
</div>
