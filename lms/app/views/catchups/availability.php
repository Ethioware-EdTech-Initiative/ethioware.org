<?php /** @var array $rows @var int $me @var bool $canEdit */
$days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
?>
<section>
  <p class="muted"><a href="/lead/catchups">Catch-up sessions</a></p>
  <h1>Education Lead availability</h1>
  <p>Catch-up times can only be offered inside these windows. All times are Addis Ababa time. Weekly windows repeat; a one-date window adds an extra time; a block removes a time (a trip, an exam).</p>
</section>
<?php foreach ($rows as $row): ?>
  <section class="panel">
    <h2><?= e($row['host']['full_name'] ?: $row['host']['email']) ?></h2>
    <?php if (!$row['windows']): ?><p class="muted">Nothing set yet, so no times can be offered.</p><?php endif; ?>
    <ul class="items">
      <?php foreach ($row['windows'] as $w): ?>
        <li><?= (int) $w['is_blocked'] === 1 ? '<span class="pill soft">avoid</span> ' : '' ?>
          <?= $w['weekday'] !== null ? 'Every ' . e($days[(int) $w['weekday']]) : e(Lms\Time::day($w['on_date'] . ' 12:00:00')) ?>,
          <?= e(substr((string) $w['start_time'], 0, 5)) ?> to <?= e(substr((string) $w['end_time'], 0, 5)) ?>
          <?php if ($canEdit && ((int) $row['host']['id'] === $me || Lms\Auth::hasAnyRole(['admin']))): ?>
            <form method="post" action="/lead/availability/<?= (int) $w['id'] ?>/delete" class="inline"><?= csrf_field() ?><button class="link" type="submit" data-confirm="Remove this window?">Remove</button></form>
          <?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($canEdit && (int) $row['host']['id'] === $me): ?>
      <form method="post" action="/lead/availability" class="stack"><?= csrf_field() ?>
        <label>Type <select name="kind"><option value="weekly">Every week</option><option value="once">One extra date</option><option value="block">A time to avoid</option></select></label>
        <label>Weekday (weekly only) <select name="weekday"><?php foreach ($days as $n => $d): ?><option value="<?= $n ?>"<?= $n === 6 ? ' selected' : '' ?>><?= $d ?></option><?php endforeach; ?></select></label>
        <label>Date (for a date or a time to avoid) <input type="date" name="date"></label>
        <div class="row"><label>From <input type="time" name="start" value="14:00" required></label><label>To <input type="time" name="end" value="18:00" required></label></div>
        <button class="btn" type="submit">Add</button>
      </form>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
<?php if (!$rows): ?><section class="panel"><p class="muted">No one has the Education Lead role yet.</p></section><?php endif; ?>
