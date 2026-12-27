<?php /** @var array $cohorts @var array $versions @var array $tracks */ ?>
<section>
  <h1>Cohorts</h1>
  <table>
    <thead><tr><th>Cohort</th><th>Starts</th><th>Status</th><th>Seats</th><th>Curriculum</th></tr></thead>
    <tbody>
    <?php foreach ($cohorts as $c): ?>
      <tr><td><a href="/lead/cohorts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></td><td><?= e($c['starts_on']) ?></td><td><?= e($c['status']) ?></td><td><?= (int) $c['seats'] ?></td><td><?= e($c['version_label']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$cohorts): ?><tr><td colspan="5" class="muted">No cohorts yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>
<?php if (Lms\Auth::hasAnyRole(['program_lead', 'education_lead', 'admin'])): ?>
<section class="panel">
  <h2>New cohort</h2>
  <form method="post" action="/lead/cohorts" class="stack"><?= csrf_field() ?>
    <label>Name <span class="muted">(month naming, e.g. Feb 2027 Cohort)</span> <input name="name" required maxlength="40"></label>
    <label>Starts on <span class="muted">(a Monday)</span> <input name="starts_on" type="date" required></label>
    <label>Curriculum version <select name="version_id"><?php foreach ($versions as $v): ?>
      <option value="<?= (int) $v['id'] ?>"><?= e($v['label']) ?><?= $v['approved_at'] === null ? ' (not approved yet)' : '' ?></option><?php endforeach; ?></select></label>
    <fieldset><legend>Tracks</legend>
      <?php foreach ($tracks as $t): ?><label class="check"><input type="checkbox" name="tracks[]" value="<?= e($t['slug']) ?>"> <?= e($t['title']) ?></label><?php endforeach; ?>
    </fieldset>
    <button class="btn" type="submit">Create draft cohort</button>
  </form>
</section>
<?php endif; ?>
