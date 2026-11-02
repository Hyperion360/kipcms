<?php $this->layout('layout'); ?>
<h1>Search Docs</h1>
<form method="get" action="/docs/search" role="search">
  <label>Search <input type="search" name="q" value="<?= $this->e($q) ?>"></label>
  <button type="submit">Search</button>
</form>
<?= $this->render('_results', ['q' => $q, 'results' => $results]) ?>
