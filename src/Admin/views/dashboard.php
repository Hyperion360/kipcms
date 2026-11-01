<?php /** @var \Kip\View $this */ $this->layout('layout'); ?>
<header class="kip-pagehead">
  <div>
    <h1>Dashboard</h1>
    <p class="kip-lede">Write and publish posts. Everything you save lands in a plain markdown file first.</p>
  </div>
</header>
<ul class="kip-cards">
  <li class="kip-card"><span>Posts</span><a href="/admin/cms/posts">Open the posts list</a></li>
  <li class="kip-card"><span>Authors</span><a href="/admin/cms/authors">Open the authors list</a></li>
</ul>
