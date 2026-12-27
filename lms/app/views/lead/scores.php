<?php /** @var array $c @var array $runs @var array $seats */ ?>
<section>
  <p class="muted"><a href="/lead/cohorts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></p>
  <h1>Scores</h1>
  <p>Final score = (quiz % + Khan % of the top scorer) ÷ 2, ranked inside each track. Import the latest Khan CSV first, enter quiz results, then compute a run.</p>
  <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/scores/compute" class="actions"><?= csrf_field() ?>
    <button class="btn" name="kind" value="interim" type="submit">Compute interim run</button>
    <button class="btn ghost" name="kind" value="final" type="submit" data-confirm="Compute the final run from the latest Khan import and the quiz results below?">Compute final run</button>
  </form>
</section>
<section class="panel">
  <h2>Runs</h2>
  <table><thead><tr><th>#</th><th>Kind</th><th>Computed</th><th>Learners</th><th>State</th></tr></thead><tbody>
  <?php foreach ($runs as $r): ?>
    <tr><td><a href="/lead/scores/<?= (int) $r['id'] ?>"><?= (int) $r['id'] ?></a></td><td><?= e($r['kind']) ?></td><td><?= e(Lms\Time::dateTime($r['computed_at'])) ?></td><td><?= (int) $r['rows_count'] ?></td>
      <td><?= $r['approved_at'] ? '<span class="pill">approved</span> ' : '' ?><?= $r['published_at'] ? '<span class="pill">published</span>' : ($r['approved_at'] ? '' : 'draft') ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$runs): ?><tr><td colspan="5" class="muted">No runs yet.</td></tr><?php endif; ?>
  </tbody></table>
</section>
<section class="panel">
  <h2>Quiz results</h2>
  <p class="muted">Quizzes are still marked in Google Forms. Paste each learner's quiz percentage here, or import a CSV with the columns <code>email</code> and <code>quiz %</code> (optionally <code>quiz score</code>).</p>
  <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/scores/quiz-import" enctype="multipart/form-data" class="actions"><?= csrf_field() ?>
    <input type="file" name="file" accept=".csv,text/csv" required><button class="btn ghost small" type="submit">Import CSV</button>
  </form>
  <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/scores/quiz"><?= csrf_field() ?>
  <table><thead><tr><th>Learner</th><th>Track</th><th>Quiz %</th></tr></thead><tbody>
  <?php foreach ($seats as $s): ?>
    <tr><td><?= e($s['name']) ?></td><td><?= e($s['track_title']) ?></td>
      <td><input class="num" name="pct[<?= (int) $s['id'] ?>]" inputmode="decimal" value="<?= $s['quiz_pct'] !== null ? e(pct_label($s['quiz_pct'])) : '' ?>" aria-label="Quiz percent for <?= e($s['name']) ?>"></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <p><button class="btn" type="submit">Save quiz results</button></p>
  </form>
</section>
