<div class="column">
  <article>
    <header class="page-head">
      <h1><?= $this->e($post['title']) ?></h1>
<?= $this->render('_byline', ['p' => $post, 'urls' => $urls]) ?>
    </header>
    <div class="entry-body"><?= $post['html'] ?></div>
<?php if ($post['tags'] !== [] && $urls->showTags()): ?>
    <p class="tags"><span class="tags-label">Tags</span>
<?php foreach ($post['tags'] as $t): ?>
<?php if ($urls->tag($t) !== null): ?>
      <a class="chip" href="<?= $this->e($urls->tag($t)) ?>"><?= $this->e($t) ?></a>
<?php else: ?>
      <span class="chip"><?= $this->e($t) ?></span>
<?php endif; ?>
<?php endforeach; ?>
    </p>
<?php endif; ?>
  </article>
<?php if ($urls->members() !== null): ?>
  <section class="join" aria-labelledby="join-h">
    <h2 id="join-h">Stay in the Loop</h2>
<?= $this->render('members/_form', ['source' => $path ?? '', 'urls' => $urls]) ?>
  </section>
<?php endif; ?>
<?php if ($post['related'] !== []): ?>
  <aside class="related" aria-label="Related posts">
    <h2>Related Posts</h2>
    <ul>
<?php foreach ($post['related'] as $r): ?>
      <li><a href="<?= $this->e($urls->post($r['slug'])) ?>"><?= $this->e($r['title']) ?></a></li>
<?php endforeach; ?>
    </ul>
  </aside>
<?php endif; ?>
</div>
