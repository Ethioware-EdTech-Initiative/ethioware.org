<?php /** @var array $c @var array $rows @var string $filter @var int $track @var array $tracks */ ?>
<section>
  <p class="muted"><a href="/lead/cohorts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></p>
  <h1>Progress board</h1>
  <form method="get" action="/lead/cohorts/<?= (int) $c['id'] ?>/board" class="row">
    <label>Track <select name="track"><option value="0">All</option><?php foreach ($tracks as $t): ?><option value="<?= (int) $t['id'] ?>"<?= (int) $t['id'] === $track ? ' selected' : '' ?>><?= e($t['title']) ?></option><?php endforeach; ?></select></label>
    <label>Show <select name="filter"><?php foreach (Lms\Board::FILTERS as $k => $label): ?><option value="<?= $k ?>"<?= $k === $filter ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
    <button class="btn small" type="submit">Apply</button>
  </form>
  <p class="muted">Each cell is required items done / total. V: video watched, Q: quiz answered. Red means overdue.</p>
</section>
<section class="panel scroll">
  <table class="board"><thead><tr><th>Learner</th><?php for ($w = 1; $w <= Lms\Calendar::CURRICULUM_WEEKS; $w++): ?><th>W<?= $w ?></th><?php endfor; ?><th>Last seen</th></tr></thead><tbody>
  <?php foreach ($rows as $s): ?>
    <tr><th scope="row"><a href="/lead/enrollments/<?= (int) $s['id'] ?>"><?= e($s['name']) ?></a><br><span class="muted"><?= e($s['track_title']) ?></span></th>
      <?php for ($w = 1; $w <= Lms\Calendar::CURRICULUM_WEEKS; $w++): $x = $s['weeks'][$w] ?? null; ?>
        <?php if (!$x): ?><td class="muted">·</td><?php else: ?>
          <td class="<?= $x['late'] ? 'cell-late' : ($x['done'] === $x['total'] ? 'cell-done' : 'cell-open') ?>"><?= (int) $x['done'] ?>/<?= (int) $x['total'] ?>
            <?php if ($x['video'] !== null): ?><br>V <?= $x['video'] ? '✓' : '–' ?><?php endif; ?><?php if ($x['quiz'] !== null): ?> Q <?= $x['quiz'] ? '✓' : '–' ?><?php endif; ?></td>
        <?php endif; ?>
      <?php endfor; ?>
      <td><?= $s['last_day'] ? e($s['last_day']) : 'never' ?><?= $s['quiet'] ? ' <span class="pill soft">quiet</span>' : '' ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="<?= Lms\Calendar::CURRICULUM_WEEKS + 2 ?>" class="muted">Nobody matches.</td></tr><?php endif; ?>
  </tbody></table>
</section>
