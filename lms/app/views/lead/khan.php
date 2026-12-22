<?php /** @var array $c @var array $tracks */ ?>
<section>
  <p class="muted"><a href="/lead/cohorts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></p>
  <h1>Khan Academy setup sheet</h1>
  <p>For each track: in Khan's Create assignment wizard, assign the items below once at the start. Learners see due dates here in the LMS; Khan's own due dates are cosmetic and optional.</p>
</section>
<?php foreach ($tracks as $t): ?>
<section class="panel">
  <h2><?= e($t['title']) ?> <?= $t['ka_setup_done_at'] ? '<span class="pill">assigned</span>' : '' ?></h2>
  <?php foreach ($t['weeks'] as $w): if (!$w['items']) continue; ?>
    <h3>Week <?= (int) $w['week_no'] ?> · <?= e($w['theme']) ?></h3>
    <table><thead><tr><th>Item</th><th>How to assign</th><th>Khan hours</th><th>Type</th></tr></thead><tbody>
    <?php foreach ($w['items'] as $it): $lessons = json_decode((string) ($it['lessons_json'] ?? ''), true); ?>
      <tr><td><a href="<?= e(ka_url((string) $it['ka_path'])) ?>" target="_blank" rel="noopener"><?= e($it['title']) ?></a><?= $it['subject'] ? '<div class="muted">' . e($it['subject']) . '</div>' : '' ?>
        <?php if (is_array($lessons) && $lessons): ?><details><summary>Lessons to tick</summary><ul><?php foreach ($lessons as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ul></details><?php endif; ?></td>
        <td><?= $it['ka_assign_mode'] === 'unit_mission' ? 'Unit mission' : 'Individual lessons' ?><?= (int) $it['mapping_assumed'] ? ' <span class="pill soft">verify</span>' : '' ?></td>
        <td><?= e(hours_label((int) $it['est_minutes'])) ?><?= $it['est_source'] === 'khan' ? '' : ' <span class="pill soft">estimate</span>' ?></td>
        <td><?= e($it['tier']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endforeach; ?>
  <?php if (!$t['ka_setup_done_at'] && Lms\Auth::hasAnyRole(['program_lead', 'admin'])): ?>
    <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/khan/<?= (int) $t['id'] ?>/done"><?= csrf_field() ?>
      <button class="btn" type="submit">I have assigned this track in Khan</button></form>
  <?php endif; ?>
</section>
<?php endforeach; ?>
