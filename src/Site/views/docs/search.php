<?php $this->layout('layout'); ?>
<h1>Search Docs</h1>
<form method="get" action="<?= $this->e($urls->docsSearch()) ?>" role="search">
  <label>Search <input type="search" name="q" value="<?= $this->e($q) ?>"></label>
  <button type="submit">Search</button>
</form>
<?= $this->render('_results', ['q' => $q, 'results' => $results, 'urls' => $urls]) ?>
