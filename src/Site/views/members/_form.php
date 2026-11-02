<form method="post" action="<?= $this->e($urls->members()) ?>" aria-label="Get new posts by email">
  <p><label>Email address <input type="email" name="email" required maxlength="254" autocomplete="email" value="<?= $this->e($email ?? '') ?>"></label>
  <input type="hidden" name="source" value="<?= $this->e($source ?? '') ?>">
  <button type="submit">Subscribe</button></p>
</form>
