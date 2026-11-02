<div class="docs-layout">
<?= $this->render('docs/_sidebar', ['sections' => $sections, 'urls' => $urls]) ?>
  <section class="docs-content">
    <header class="page-head">
      <h1>Documentation</h1>
    </header>
    <p>Pick a page from the menu, or <a href="<?= $this->e($urls->docsSearch()) ?>">search the docs</a>.</p>
  </section>
</div>
