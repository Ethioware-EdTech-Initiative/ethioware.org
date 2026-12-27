<?php /** @var array $q @var array $facts @var bool $canApprove @var array $prior */
$open = in_array($q['status'], ['requested', 'drafting'], true);
?>
<section>
  <p class="muted"><a href="/lead/letters">All letter requests</a></p>
  <h1>Letter for <?= e($q['full_name']) ?> <span class="pill"><?= e($q['status']) ?></span></h1>
  <dl class="facts">
    <dt>For</dt><dd><?= e($q['purpose']) ?></dd>
    <dt>Addressed to</dt><dd><?= e($q['addressee'] ?: 'To whom it may concern') ?></dd>
    <dt>Needed by</dt><dd><?= $q['needed_by'] ? e($q['needed_by']) : '·' ?></dd>
    <?php if ($q['notes']): ?><dt>Learner's note</dt><dd><?= e($q['notes']) ?></dd><?php endif; ?>
    <dt>Programme</dt><dd><?= e($facts['track']) ?> · <?= e($facts['cohort']) ?></dd>
    <dt>Final rank</dt><dd><?= $facts['rank'] !== null ? '#' . (int) $facts['rank'] . ' of ' . (int) $facts['ranked'] . ' in the track, average ' . e(rtrim(rtrim(number_format((float) $facts['average'], 2), '0'), '.')) . '%' : 'The final results are not approved yet, so the letter will not quote a rank.' ?></dd>
    <dt>Capstone</dt><dd><?= $facts['capstone'] ? e($facts['capstone']) : '·' ?></dd>
    <dt>Graduation</dt><dd><?= $facts['attended'] ? 'attended' : 'not recorded' ?></dd>
  </dl>
</section>
<?php if ($q['status'] === 'requested'): ?>
<section class="panel"><form method="post" action="/lead/letters/<?= (int) $q['id'] ?>/start"><?= csrf_field() ?><button class="btn" type="submit">Start a draft</button></form>
  <p class="muted">The draft is built from the learner's approved facts. Add a short, personal paragraph before it goes for approval.</p></section>
<?php elseif ($open): ?>
<section class="panel">
  <form method="post" action="/lead/letters/<?= (int) $q['id'] ?>/save" class="stack"><?= csrf_field() ?>
    <label>Draft <span class="muted">(blank lines separate paragraphs; replace the bracketed prompt with your own words)</span>
      <textarea name="draft" rows="18" required maxlength="8000"><?= e($q['draft_md'] ?? '') ?></textarea></label>
    <div class="actions">
      <button class="btn" type="submit">Save draft</button>
      <?php if ($canApprove): ?><button class="btn ghost" type="submit" formaction="/lead/letters/<?= (int) $q['id'] ?>/approve" data-confirm="Approve this letter? The learner can then download it as a PDF.">Save and approve</button><?php endif; ?>
    </div>
  </form>
  <form method="post" action="/lead/letters/<?= (int) $q['id'] ?>/regenerate"><?= csrf_field() ?><button class="btn small ghost" type="submit" data-confirm="Throw away this draft and rebuild it from the latest results?">Rebuild from latest results</button></form>
  <?php if (!$canApprove): ?><p class="muted">The Education Lead approves letters. Save the draft and tell them it is ready.</p><?php endif; ?>
</section>
<?php if ($canApprove): ?>
<section class="panel"><h2>Decline</h2>
  <form method="post" action="/lead/letters/<?= (int) $q['id'] ?>/decline" class="stack"><?= csrf_field() ?>
    <label>Reason shown to the learner <input name="reason" required maxlength="300"></label>
    <button class="btn small ghost" type="submit" data-confirm="Decline this request and tell the learner?">Decline</button></form></section>
<?php endif; ?>
<?php elseif ($q['status'] === 'approved'): ?>
<section class="panel"><p>Approved <?= $q['approved_at'] ? e(Lms\Time::dateTime($q['approved_at'])) : '' ?>. The learner can download the PDF from their letters page.</p>
  <?php foreach (preg_split('/\n\s*\n/', (string) $q['draft_md']) ?: [] as $para): ?><p><?= nl2br(e(trim($para))) ?></p><?php endforeach; ?></section>
<?php else: ?>
<section class="panel"><p>Declined: <?= e($q['declined_reason']) ?></p></section>
<?php endif; ?>
<?php if ($prior): ?><section class="panel"><h2>Earlier requests by this learner</h2><ul><?php foreach ($prior as $p): ?><li><a href="/lead/letters/<?= (int) $p['id'] ?>"><?= e($p['purpose']) ?></a> · <?= e($p['status']) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
