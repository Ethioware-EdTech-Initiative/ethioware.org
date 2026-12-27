<?php /** @var array $imp @var array $data @var array $learners @var array $items @var array $inFile */
$open = in_array($imp['status'], ['parsed', 'needs_matching'], true);
$canApply = $open && Lms\Auth::hasAnyRole(['program_lead', 'admin']);
$name = static function (array $l): string { return (string) ($l['full_name'] ?: $l['invite_email']); };
$byId = [];
foreach ($learners as $l) { $byId[(int) $l['id']] = $l; }
$kindLabel = ['item' => 'Matched to a curriculum item', 'week' => 'Counts toward a week', 'ignored' => 'Ignored', 'ambiguous' => 'Several items fit: choose one', 'unmapped' => 'Not recognised: choose what it is'];
?>
<section>
  <p class="muted"><a href="/lead/cohorts/<?= (int) $imp['cohort_id'] ?>/khan/import">Khan imports</a></p>
  <h1>Check the Khan import</h1>
  <p><?= e($imp['cohort_name']) ?> · <?= e($imp['track_title']) ?> · <span class="pill"><?= e($imp['status']) ?></span></p>
  <?php if (!$open): ?><p class="muted">This import is closed, so it can no longer be changed.</p><?php endif; ?>
  <?php if ((int) ($data['odd_cells'] ?? 0) > 0): ?><p class="warn-text"><?= (int) $data['odd_cells'] ?> cell(s) in the file were not understood and are left out of the scores.</p><?php endif; ?>
</section>
<?php if ($canApply): ?><form method="post" action="/lead/khan-imports/<?= (int) $imp['id'] ?>/apply"><?= csrf_field() ?><?php endif; ?>
<section class="panel">
  <h2>Learners (<?= count($data['students']) ?> in the file)</h2>
  <table><thead><tr><th>Name in Khan</th><th>Percent done</th><th>Matched to</th></tr></thead><tbody>
  <?php foreach ($data['students'] as $i => $s): $m = $s['match']; ?>
    <tr><td><?= e($s['name']) ?></td><td><?= $s['percent'] === null ? '·' : e((string) $s['percent']) . '%' ?></td>
      <td>
        <?php if ($m['how'] === 'exact' && !$canApply): ?><?= e($name($byId[(int) $m['enrolment']] ?? ['full_name' => '', 'invite_email' => '?'])) ?>
        <?php elseif ($canApply): ?>
          <select name="student[<?= (int) $i ?>]" aria-label="Learner for <?= e($s['name']) ?>">
            <?php if ($m['how'] === 'exact'): ?>
              <option value="<?= (int) $m['enrolment'] ?>" selected><?= e($name($byId[(int) $m['enrolment']])) ?> (exact name)</option>
            <?php elseif ($m['how'] === 'suggested'): ?>
              <option value="<?= (int) $m['suggest'] ?>" selected><?= e($name($byId[(int) $m['suggest']])) ?> (looks like the same person: please confirm)</option>
            <?php else: ?>
              <option value="ignore" selected><?= $m['how'] === 'ambiguous' ? 'Several learners share this name: choose' : 'Nobody: skip this row' ?></option>
            <?php endif; ?>
            <option value="ignore">Skip this row</option>
            <?php foreach ($learners as $l): ?><option value="<?= (int) $l['id'] ?>"><?= e($name($l)) ?></option><?php endforeach; ?>
          </select>
        <?php else: ?><?= $m['how'] === 'suggested' ? e($name($byId[(int) $m['suggest']])) . ' (suggested)' : '·' ?><?php endif; ?>
      </td></tr>
  <?php endforeach; ?></tbody></table>
  <?php $missing = array_filter($learners, static fn($l) => !isset($inFile[(int) $l['id']])); ?>
  <?php if ($missing): ?><p class="muted">Enrolled but not matched to any row, unless you choose them above: <?= e(implode(', ', array_map($name, $missing))) ?>. If they are not in the Khan class yet, send them the class code.</p><?php endif; ?>
</section>
<section class="panel">
  <h2>Columns (<?= count($data['columns']) ?>)</h2>
  <table><thead><tr><th>Khan column</th><th>Due in Khan</th><th>What it is</th></tr></thead><tbody>
  <?php foreach ($data['columns'] as $pos => $col): $m = $col['map']; $k = $m['kind']; $needsChoice = in_array($k, ['unmapped', 'ambiguous'], true); ?>
    <tr><td><?= e($col['raw']) ?></td><td><?= $col['due'] ? e($col['due']) : '·' ?></td>
      <td><?= e($kindLabel[$k] ?? $k) ?><?= $k === 'week' ? ' ' . (int) $m['week_no'] : '' ?><?= !empty($m['remembered']) ? ' <span class="pill soft">remembered</span>' : '' ?>
        <?php if ($canApply && ($needsChoice || $k === 'week')): ?>
          <select name="column[<?= (int) $pos ?>]" aria-label="What <?= e($col['raw']) ?> is">
            <option value=""><?= $needsChoice ? 'Choose…' : 'Keep as shown' ?></option>
            <option value="ignore">Ignore this column from now on</option>
            <?php for ($w = 1; $w <= 8; $w++): ?><option value="w:<?= $w ?>">Counts toward week <?= $w ?></option><?php endfor; ?>
            <?php foreach ($items as $it): ?><option value="i:<?= (int) $it['id'] ?>">Item: W<?= (int) $it['week_no'] ?> <?= e($it['title']) ?></option><?php endforeach; ?>
          </select>
        <?php endif; ?></td></tr>
  <?php endforeach; ?></tbody></table>
  <p class="muted">Columns you leave on “Choose…” are left out of the scores this time. What you choose is remembered for the next import.</p>
</section>
<?php if ($canApply): ?>
  <div class="actions"><button class="btn" type="submit">Apply to learner progress</button></div>
</form>
<form method="post" action="/lead/khan-imports/<?= (int) $imp['id'] ?>/discard"><?= csrf_field() ?>
  <button class="btn ghost small" type="submit" data-confirm="Discard this preview? Nothing has been changed yet.">Discard</button></form>
<?php endif; ?>
