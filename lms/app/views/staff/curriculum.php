<?php /** @var array $versions */ ?>
<p class="muted"><a href="/staff">Administration</a></p>
<h1>Curriculum</h1>
<?php foreach ($versions as $v): ?>
  <section class="panel scroll">
    <h2>Version <?= e($v['label']) ?> <?= $v['approved_at'] ? '<span class="pill">approved</span>' : '<span class="pill soft">not approved</span>' ?></h2>
    <table><thead><tr><th>Track</th><th>Week</th><th>Required hours</th><th>Hours still estimated</th><th>Mappings to confirm</th></tr></thead><tbody>
    <?php foreach ($v['hours'] as $h): ?>
      <tr><td><?= e($h['title']) ?></td><td><?= (int) $h['week_no'] ?></td><td><?= e(hours_label((int) $h['minutes']) ?: '–') ?></td><td><?= (int) $h['estimated'] ?: '' ?></td><td><?= (int) $h['assumed'] ?: '' ?></td></tr>
    <?php endforeach; ?></tbody></table>
    <?php if (!$v['approved_at']): ?>
      <form method="post" action="/staff/curriculum/<?= (int) $v['id'] ?>/approve"><?= csrf_field() ?><button class="btn" type="submit" data-confirm="Approve this curriculum version? Cohorts can then use it.">Approve this version</button></form>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
<?php if (!$versions): ?><p class="panel">No curriculum loaded. Run <code>php cron/run.php seed</code> on the server.</p><?php endif; ?>
