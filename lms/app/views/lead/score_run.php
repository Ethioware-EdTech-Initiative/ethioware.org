<?php /** @var array $run @var array $rows @var bool $canApprove */
$fmt = static fn($v): string => $v === null ? '·' : rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
?>
<section>
  <p class="muted"><a href="/lead/cohorts/<?= (int) $run['cohort_id'] ?>/scores"><?= e($run['cohort_name']) ?> · all runs</a></p>
  <h1><?= e(ucfirst($run['kind'])) ?> run #<?= (int) $run['id'] ?>
    <?= $run['approved_at'] ? '<span class="pill">approved</span>' : '' ?> <?= $run['published_at'] ? '<span class="pill">published</span>' : '' ?></h1>
  <p>Computed <?= e(Lms\Time::dateTime($run['computed_at'])) ?>. <?= $run['approved_at'] ? 'This run is approved and cannot change; compute a new run if something is wrong.' : 'Check it, then ' . ($run['kind'] === 'final' ? 'send it to the Education Lead for approval.' : 'publish it to learners.') ?></p>
  <div class="actions">
    <a class="btn ghost small" href="/lead/scores/<?= (int) $run['id'] ?>/csv">Download CSV</a>
    <?php if ($run['kind'] === 'final' && !$run['approved_at'] && $canApprove): ?>
      <form method="post" action="/lead/scores/<?= (int) $run['id'] ?>/approve"><?= csrf_field() ?><button class="btn small" type="submit" data-confirm="Approve this final run? It cannot be changed afterwards.">Approve final run</button></form>
    <?php endif; ?>
    <?php if (!$run['published_at'] && ($run['kind'] === 'interim' || $run['approved_at'])): ?>
      <form method="post" action="/lead/scores/<?= (int) $run['id'] ?>/publish"><?= csrf_field() ?><button class="btn small ghost" type="submit" data-confirm="Show each learner their own result and rank?">Publish to learners</button></form>
    <?php endif; ?>
  </div>
</section>
<section class="panel">
  <table><thead><tr><th>Rank</th><th>Learner</th><th>Track</th><th>Quiz %</th><th>Khan score</th><th>Khan % of top</th><th>Average</th><th>Extensions</th><th>Notes</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= $r['rank_no'] !== null ? (int) $r['rank_no'] : '·' ?></td><td><?= e($r['name']) ?></td><td><?= e($r['track_title']) ?></td><td><?= $fmt($r['quiz_pct']) ?></td><td><?= $fmt($r['ka_score']) ?></td><td><?= $fmt($r['ka_rel_pct']) ?></td>
      <td><strong><?= $fmt($r['final_avg']) ?></strong></td><td><?= (int) $r['extensions_count'] ?></td><td class="muted"><?= e($r['notes']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <p class="muted">Read the average in context: a learner who used extensions may have worked just as hard.</p>
</section>
