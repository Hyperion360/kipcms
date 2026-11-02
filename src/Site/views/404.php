<?php $this->layout('layout'); ?>
<h1>Page Not Found</h1>
<?php
$try = [];
if ($urls->blog() !== null) {
    $try[] = '<a href="' . $this->e($urls->blog()) . '">blog</a>';
}
if ($urls->search() !== null) {
    $try[] = '<a href="' . $this->e($urls->search()) . '">search</a>';
}
?>
<p>That page does not exist.<?= $try === [] ? '' : ' Try the ' . implode(' or ', $try) . '.' ?></p>
