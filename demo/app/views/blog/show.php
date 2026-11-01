<?php $this->layout('layout'); ?>
<article>
  <h1><?= $this->e($post['title']) ?></h1>
  <p><time datetime="<?= $this->e($post['published_at_utc']) ?>"><?= $this->e(substr((string) $post['published_at'], 0, 10)) ?></time><?php if (($post['author_name'] ?? '') !== ''): ?> by <a href="/author/<?= $this->e($post['author']) ?>"><?= $this->e($post['author_name']) ?></a><?php endif; ?></p>
  <div><?= $post['html'] ?></div>
<?php if ($post['tags'] !== []): ?>
  <p>Tags:
<?php foreach ($post['tags'] as $t): ?>
    <a href="/tag/<?= $this->e($t) ?>"><?= $this->e($t) ?></a>
<?php endforeach; ?>
  </p>
<?php endif; ?>
</article>
<section aria-labelledby="join-h">
  <h2 id="join-h">Stay in the loop</h2>
<?= $this->render('members/_form', ['source' => $path ?? '']) ?>
</section>
<?php if ($post['related'] !== []): ?>
<aside aria-label="Related posts">
  <h2>Related Posts</h2>
  <ul>
<?php foreach ($post['related'] as $r): ?>
    <li><a href="/blog/<?= $this->e($r['slug']) ?>"><?= $this->e($r['title']) ?></a></li>
<?php endforeach; ?>
  </ul>
</aside>
<?php endif; ?>
