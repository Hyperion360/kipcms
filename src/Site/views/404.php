<div class="column">
  <header class="page-head">
    <h1>Page Not Found</h1>
  </header>
<?php
$try = [];
if ($urls->blog() !== null) {
    $try[] = '<a href="' . $this->e($urls->blog()) . '">blog</a>';
}
if ($urls->search() !== null) {
    $try[] = '<a href="' . $this->e($urls->search()) . '">search</a>';
}
?>
  <p class="empty-state">That page does not exist.<?= $try === [] ? '' : ' Try the ' . implode(' or ', $try) . '.' ?></p>
</div>
