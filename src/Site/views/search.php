<div class="column">
  <header class="page-head">
    <h1>Search</h1>
  </header>
  <form class="search-form" method="get" action="<?= $this->e($urls->search()) ?>" role="search">
    <label>Search <input type="search" name="q" value="<?= $this->e($q) ?>"></label>
    <button type="submit">Search</button>
  </form>
<?= $this->render('_results', ['q' => $q, 'results' => $results, 'urls' => $urls]) ?>
</div>
