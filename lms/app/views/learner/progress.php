<?php /** @var array $seat @var array $rows @var string $faqScore @var string $faqLetter @var ?array $ka @var ?array $result @var ?array $cert */
$byWeek = [];
foreach ($rows as $r) { $byWeek[(int) $r['week_no']][] = $r; }
$confirmed = $seat['certificate_name_confirmed_at'] !== null;
?>
<section>
  <h1>My progress</h1>
  <p class="muted"><?= e($seat['cohort_name']) ?> · <?= e($seat['track_title']) ?></p>
</section>
<?php if ($ka): $fmt = static fn(float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.'); ?>
  <section class="panel">
    <h2>Your Khan Academy score</h2>
    <p><strong><?= e($fmt($ka['score'])) ?>%</strong> on your assigned Khan work, which is <strong><?= e($fmt($ka['relative'])) ?>%</strong> of the top score in your track. You have finished <?= (int) $ka['completed'] ?> of <?= (int) $ka['assigned'] ?> assigned items.</p>
    <p class="muted">Updated <?= e(Lms\Time::day((string) $ka['updated_at'])) ?>. Khan scores reach the LMS once a week, so a lesson you finished today may not show yet.</p>
  </section>
<?php endif; ?>
<?php if ($result): $f2 = static fn($v): string => $v === null ? '·' : rtrim(rtrim(number_format((float) $v, 1), '0'), '.'); ?>
  <section class="panel">
    <h2><?= ($result['kind'] ?? '') === 'final' ? 'Your final result' : 'Your result so far' ?></h2>
    <p>Average <strong><?= e($f2($result['final_avg'])) ?>%</strong><?= $result['rank_no'] !== null ? ', rank <strong>' . (int) $result['rank_no'] . '</strong> of ' . (int) $result['ranked_in_track'] . ' in your track' : '' ?>. Quiz <?= e($f2($result['quiz_pct'])) ?>% · Khan <?= e($f2($result['ka_rel_pct'])) ?>% of the top score.</p>
    <p class="muted">Scores are the average of your quiz result and your Khan result. Ranks are only used to order certificates and are never shared with other learners.</p>
  </section>
<?php endif; ?>
<?php if (in_array($seat['cohort_status'], ['running', 'graduation', 'closed'], true)): ?>
  <section class="panel">
    <h2>Capstone and certificate</h2>
    <p><a class="btn ghost" href="/capstone">Your capstone</a> <?php if (Lms\Config::feature('certificates')): ?><a class="btn ghost" href="/certificate"><?= $cert ? 'Your certificate' : 'Certificate status' ?></a><?php endif; ?></p>
  </section>
<?php endif; ?>
<?php if (!$rows): ?><section class="panel"><p>Nothing to show yet. Items appear here as each week opens.</p></section><?php endif; ?>
<?php foreach ($byWeek as $w => $list): ?>
  <section class="panel">
    <h2>Week <?= $w ?></h2>
    <table>
      <thead><tr><th>Item</th><th>Type</th><th>Status</th><th>Score</th><th>Due</th></tr></thead>
      <tbody>
      <?php foreach ($list as $r): ?>
        <tr>
          <td><?= e($r['title']) ?></td>
          <td><?= e($r['tier']) ?></td>
          <td><?= e(str_replace('_', ' ', (string) $r['status'])) ?></td>
          <td><?= $r['score_pct'] !== null ? e(pct_label($r['score_pct'])) . '%' : '<span class="muted">·</span>' ?></td>
          <td><?= e(Lms\Time::due($r['due_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
<?php endforeach; ?>
<?= $faqScore ?>
<section class="panel">
  <h2>Your name on the certificate</h2>
  <?php if ($confirmed): ?>
    <p>Confirmed as <strong><?= e($seat['certificate_name']) ?></strong>. Contact us if there is a mistake.</p>
  <?php else: ?>
    <p>Your certificate will carry exactly what you type here. Check the spelling carefully.</p>
    <form method="post" action="/certificate-name" class="stack"><?= csrf_field() ?><input type="hidden" name="return" value="/progress">
      <label>Full name <input name="name" required minlength="3" maxlength="150" value="<?= e($seat['certificate_name']) ?>"></label>
      <label class="check"><input type="checkbox" name="confirm" value="1" required> The spelling is correct</label>
      <button class="btn" type="submit">Confirm my name</button>
    </form>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>Recommendation letter</h2>
  <p>Need a letter for a university or scholarship? You can ask at any time, now or years from now.</p>
  <p><a class="btn ghost" href="/letters">Request a letter</a></p>
  <?= $faqLetter ?>
</section>
