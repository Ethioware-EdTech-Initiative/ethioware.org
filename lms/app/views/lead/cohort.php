<?php /** @var array $c @var array $weeks @var array $roster @var array $payments @var array $tracks @var array $catchups @var array $clusters @var array $ka */
$next = ['draft' => 'enrolling', 'enrolling' => 'running', 'running' => 'graduation', 'graduation' => 'closed'][$c['status']] ?? null;
?>
<section>
  <p class="muted"><a href="/lead/cohorts">All cohorts</a></p>
  <h1><?= e($c['name']) ?> <span class="pill"><?= e($c['status']) ?></span></h1>
  <p>Starts <?= e(Lms\Time::day($c['starts_on'] . ' 00:00:00')) ?> · curriculum <?= e($c['version_label']) ?><?= $c['version_approved_at'] === null ? ' <strong class="bad">(not approved: the cohort cannot open yet)</strong>' : '' ?></p>
  <div class="actions">
    <a class="btn ghost small" href="/lead/cohorts/<?= (int) $c['id'] ?>/board">Progress board</a>
    <?php if (Lms\Auth::hasAnyRole(['program_lead', 'education_lead', 'admin'])): ?>
      <a class="btn ghost small" href="/lead/cohorts/<?= (int) $c['id'] ?>/nudges">Nudge inactive</a>
      <a class="btn ghost small" href="/lead/cohorts/<?= (int) $c['id'] ?>/settings">Settings</a>
    <?php endif; ?>
    <a class="btn ghost small" href="/lead/cohorts/<?= (int) $c['id'] ?>/khan">Khan setup sheet</a>
    <a class="btn ghost small" href="/lead/cohorts/<?= (int) $c['id'] ?>/khan/import">Import Khan progress</a>
    <a class="btn ghost small" href="/lead/cohorts/<?= (int) $c['id'] ?>/graduation">Graduation</a>
    <a class="btn ghost small" href="/lead/cohorts/<?= (int) $c['id'] ?>/scores">Scores</a>
    <a class="btn ghost small" href="/lead/certificates?cohort=<?= (int) $c['id'] ?>">Certificates</a>
    <?php if ($next && Lms\Auth::hasAnyRole(['program_lead', 'education_lead', 'admin'])): ?>
      <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/status"><?= csrf_field() ?><input type="hidden" name="status" value="<?= e($next) ?>">
        <button class="btn small" type="submit" data-confirm="Move this cohort to “<?= e($next) ?>”? It cannot go back.">Move to <?= e($next) ?></button></form>
    <?php endif; ?>
  </div>
</section>
<?php if ($clusters): ?>
  <section class="panel warn"><h2>Several learners needed more time</h2>
    <ul><?php foreach ($clusters as $cl): ?><li>Week <?= (int) $cl['week_no'] ?>: <?= (int) $cl['learners'] ?> learners. Consider the cohort-wide extension below, or lighter work.</li><?php endforeach; ?></ul></section>
<?php endif; ?>
<section class="panel">
  <h2>Calendar</h2>
  <table><thead><tr><th>Week</th><th>Opens</th><th>Due</th><th>Released</th></tr></thead><tbody>
  <?php foreach ($weeks as $w): ?>
    <tr><td><?= (int) $w['week_no'] ?></td><td><?= e(Lms\Time::day($w['opens_at'])) ?></td><td><?= e(Lms\Time::due($w['due_at'])) ?></td><td><?= $w['released_at'] ? 'yes' : '·' ?></td></tr>
  <?php endforeach; ?></tbody></table>
  <?php if ($catchups): ?><h3>Catch-up sessions</h3><ul><?php foreach ($catchups as $k): ?><li><a href="/lead/catchups/<?= (int) $k['id'] ?>"><?= e($k['title']) ?></a> · end of Week <?= (int) $k['target_week'] ?> · <?= e($k['status']) ?><?= $k['starts_at'] ? ' · ' . e(Lms\Time::dateTime($k['starts_at'])) : '' ?></li><?php endforeach; ?></ul><?php endif; ?>
</section>
<section class="panel">
  <h2>Roster (<?= count($roster) ?>)</h2>
  <table><thead><tr><th>Learner</th><th>Track</th><th>Status</th><th>Onboarded</th><th>Overdue</th><th>Khan score</th><th>Extension</th><th></th></tr></thead><tbody>
  <?php foreach ($roster as $r): ?>
    <tr><td><a href="/lead/enrollments/<?= (int) $r['id'] ?>"><?= e($r['full_name'] ?: $r['invite_email']) ?></a></td><td><?= e($r['track_title']) ?></td><td><?= e($r['status']) ?></td>
      <td><?= $r['onboarding_done_at'] ? 'yes' : '·' ?></td><td><?= (int) $r['overdue'] > 0 ? '<strong>' . (int) $r['overdue'] . '</strong>' : '0' ?></td>
      <td><?php $k = $ka[(int) $r['id']] ?? null; ?><?= $k ? e(rtrim(rtrim(number_format($k['score'], 1), '0'), '.')) . '% <span class="muted">(' . e(rtrim(rtrim(number_format($k['relative'], 1), '0'), '.')) . '% of top)</span>' : '·' ?></td>
      <td><?= $r['self_extension_used_at'] ? 'used' : 'unused' ?></td>
      <td><?php if ($r['self_extension_used_at'] && Lms\Auth::hasAnyRole(['program_lead', 'education_lead', 'admin'])): ?>
        <form method="post" action="/lead/enrollments/<?= (int) $r['id'] ?>/grant-extension"><?= csrf_field() ?><input type="hidden" name="return" value="/lead/cohorts/<?= (int) $c['id'] ?>">
          <button class="link" type="submit" data-confirm="Give this learner their one-tap extension again?">Give another</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$roster): ?><tr><td colspan="8" class="muted">No seats yet. Enrol learners below once their payment is verified.</td></tr><?php endif; ?>
  </tbody></table>
</section>
<?php if (Lms\Auth::hasAnyRole(['program_lead', 'operations', 'admin'])): ?>
<section class="panel">
  <h2>Enrol a learner</h2>
  <p class="muted">Only verified payments are listed. No payment, no seat.</p>
  <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/enrol" class="stack"><?= csrf_field() ?>
    <label>Verified payment <select name="payment_id" required><?php foreach ($payments as $p): ?>
      <option value="<?= (int) $p['id'] ?>"><?= e($p['learner_name']) ?> · <?= e($p['learner_email']) ?> · <?= e($p['track_slugs']) ?></option><?php endforeach; ?></select></label>
    <label>Track <select name="track"><?php foreach ($tracks as $t): ?><option value="<?= e($t['slug']) ?>"><?= e($t['title']) ?></option><?php endforeach; ?></select></label>
    <button class="btn" type="submit">Create seat and send invitation</button>
  </form>
</section>
<?php endif; ?>
<?php if (Lms\Auth::hasAnyRole(['program_lead', 'education_lead', 'admin'])): ?>
<section class="panel">
  <h2>Cohort-wide extension</h2>
  <p class="muted">Moves the due date for everyone who has not finished that week. It never shortens a deadline.</p>
  <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/cohort-extension" class="stack"><?= csrf_field() ?>
    <label>Week <select name="week"><?php for ($i = 1; $i <= Lms\Calendar::CURRICULUM_WEEKS; $i++): ?><option><?= $i ?></option><?php endfor; ?></select></label>
    <label>Track <select name="track_id"><option value="0">All tracks</option><?php foreach ($tracks as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['title']) ?></option><?php endforeach; ?></select></label>
    <label>New due date <span class="muted">(23:59 Addis Ababa time)</span> <input type="date" name="new_due_date" required></label>
    <label>Reason <input name="reason" maxlength="300"></label>
    <button class="btn" type="submit" data-confirm="Apply this extension to the whole cohort?">Apply to cohort</button>
  </form>
</section>
<?php endif; ?>
