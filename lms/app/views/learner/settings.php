<?php /** @var array $u @var ?array $seat @var int $devices @var string $pushKey */ ?>
<section class="narrow">
  <h1>Settings</h1>
  <p class="muted">Signed in as <?= e($u['email']) ?><?= $u['full_name'] !== '' ? ' (' . e($u['full_name']) . ')' : '' ?></p>
  <form method="post" action="/settings" class="stack panel"><?= csrf_field() ?>
    <label>Name shown in chat <input name="display_name" maxlength="80" value="<?= e($u['display_name']) ?>" placeholder="<?= e($u['full_name']) ?>"></label>
    <label>Phone (optional, seen only by the team) <input name="phone" maxlength="40" inputmode="tel" value="<?= e($u['phone']) ?>"></label>
    <?php if ($seat): ?><label>Your name in Khan Academy <input name="ka_display_name" maxlength="150" value="<?= e($seat['ka_display_name']) ?>"></label><?php endif; ?>
    <label class="check"><input type="checkbox" name="low_data_mode" value="1"<?= (int) $u['low_data_mode'] ? ' checked' : '' ?>> Low-data mode: do not load videos or images until I ask</label>
    <label>Email summaries
      <select name="email_digest">
        <?php foreach (['daily' => 'Once a day for mentions', 'instant' => 'Email me each mention as it happens', 'off' => 'No summaries'] as $k => $label): ?>
          <option value="<?= $k ?>"<?= $u['email_digest'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select></label>
    <p class="muted">Important messages (new week, deadlines, catch-ups, announcements, certificates) are always emailed.</p>
    <button class="btn" type="submit">Save</button>
  </form>
  <?php if ($pushKey !== ''): ?>
    <div class="panel" id="push" data-key="<?= e($pushKey) ?>" data-csrf="<?= e(Lms\Auth::csrf()) ?>">
      <h2>Notifications on this device</h2>
      <p>Get a short alert on this phone or computer when something new arrives.<?= $devices ? ' On for ' . $devices . ' device(s).' : '' ?></p>
      <p><button class="btn small" type="button" id="push-on" hidden>Turn on</button> <button class="btn ghost small" type="button" id="push-off" hidden>Turn off on this device</button></p>
      <p class="muted" id="push-status">Checking this browser…</p>
    </div>
    <script src="/assets/push.js" defer></script>
  <?php endif; ?>
</section>
