<?php /** @var array $values */ ?>
<section class="narrow">
  <p class="muted"><a href="/staff">Administration</a></p>
  <h1>Settings</h1>
  <form method="post" action="/staff/settings" class="stack panel"><?= csrf_field() ?>
    <?php foreach (Lms\Settings::KEYS as $k => $def): ?>
      <label><?= e($def['label']) ?> <input name="<?= e($k) ?>" maxlength="<?= (int) $def['max'] ?>" value="<?= e($values[$k]) ?>"<?= $def['url'] ? ' type="url"' : '' ?>></label>
    <?php endforeach; ?>
    <button class="btn" type="submit">Save</button>
  </form>
</section>
