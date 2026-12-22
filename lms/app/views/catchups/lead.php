<?php /** @var array $rows @var array $cohorts @var array $tracks */
$label = ['planned' => 'needs a time', 'polling' => 'poll open', 'scheduled' => 'scheduled', 'held' => 'held', 'cancelled' => 'cancelled'];
?>
<section>
  <h1>Catch-up sessions</h1>
  <p>Every two weeks, planned automatically for the end of Weeks 2, 4 and 6. Pick a time that fits the Education Lead's <a href="/lead/availability">availability</a>, or let learners vote.</p>
</section>
<section class="panel">
  <?php if (!$rows): ?><p class="muted">No sessions yet. They appear when a cohort is created.</p><?php else: ?>
  <table><thead><tr><th>Cohort</th><th>Session</th><th>Week</th><th>Status</th><th>When</th><th>Questions</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $k): ?>
      <tr><td><?= e($k['cohort_name']) ?></td><td><?= e($k['title']) ?><?= $k['track_title'] ? '<div class="muted">' . e($k['track_title']) . ' only</div>' : '' ?></td>
        <td><?= (int) $k['target_week'] ?></td><td><span class="pill<?= in_array($k['status'], ['held', 'cancelled'], true) ? ' soft' : '' ?>"><?= e($label[$k['status']] ?? $k['status']) ?></span></td>
        <td><?= $k['starts_at'] ? e(Lms\Time::dateTime($k['starts_at'])) : '·' ?></td><td><?= (int) $k['questions'] ?></td>
        <td><a class="btn small ghost" href="/lead/catchups/<?= (int) $k['id'] ?>">Open</a></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>Add an extra session</h2>
  <form method="post" action="/lead/catchups" class="stack"><?= csrf_field() ?>
    <label>Cohort <select name="cohort_id" required><?php foreach ($cohorts as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></label>
    <label>Title <input name="title" required maxlength="160" placeholder="e.g. Week 8 graduation prep"></label>
    <label>For the end of week <input type="number" name="target_week" min="1" max="8" value="7" required></label>
    <label>Only for one track (optional) <select name="track_id"><option value="0">Whole cohort</option><?php foreach ($tracks as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['title']) ?></option><?php endforeach; ?></select></label>
    <button class="btn" type="submit">Add session</button>
  </form>
</section>
