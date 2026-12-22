<?php /** @var array $cohorts @var int $verifications @var int $helpCount @var int $faqYes @var int $faqNo */
$pct = static fn($a, $b): string => (int) $b > 0 ? round(100 * $a / $b) . '%' : '–'; ?>
<p class="muted"><a href="/staff">Administration</a></p>
<h1>Numbers</h1>
<section class="panel scroll">
  <table><thead><tr><th>Cohort</th><th>Seats</th><th>Onboarded</th><th>Required work done</th><th>Quiz participation</th><th>Extensions</th><th>Completed</th><th>Withdrawn</th></tr></thead><tbody>
  <?php foreach ($cohorts as $c): ?>
    <tr><td><?= e($c['name']) ?> <span class="muted"><?= e($c['status']) ?></span></td><td><?= (int) $c['seats'] ?></td><td><?= $pct($c['onboarded'], $c['seats']) ?></td><td><?= $pct($c['done'], $c['items']) ?></td><td><?= $pct($c['quizzes_done'], $c['quizzes']) ?></td><td><?= (int) $c['extensions'] ?></td><td><?= (int) $c['completed'] ?></td><td><?= (int) $c['withdrawn'] ?></td></tr>
  <?php endforeach; ?></tbody></table>
</section>
<section class="panel">
  <p>Certificate checks on /verify: <strong><?= $verifications ?></strong></p>
  <p>Questions asked in the help inbox: <strong><?= $helpCount ?></strong></p>
  <p>Help answers rated useful: <strong><?= $faqYes ?></strong>, not useful: <strong><?= $faqNo ?></strong></p>
</section>
