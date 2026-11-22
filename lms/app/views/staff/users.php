<?php /** @var array $users */ ?>
<p class="muted"><a href="/staff">Administration</a></p>
<h1>Staff and roles</h1>
<p>A colleague appears here after signing in once at /staff/signin. Roles take effect at once.</p>
<?php foreach ($users as $u): ?>
  <form method="post" action="/staff/users/<?= (int) $u['id'] ?>" class="panel stack"><?= csrf_field() ?>
    <p><strong><?= e($u['full_name'] ?: $u['email']) ?></strong> <span class="muted"><?= e($u['email']) ?></span></p>
    <fieldset><legend>Roles</legend><?php foreach (Lms\AdminController::ROLES as $k => $label): ?><label class="check"><input type="checkbox" name="roles[]" value="<?= $k ?>"<?= in_array($k, $u['roles'], true) ? ' checked' : '' ?>> <?= e($label) ?></label><?php endforeach; ?></fieldset>
    <button class="btn small" type="submit">Save roles</button>
  </form>
<?php endforeach; ?>
