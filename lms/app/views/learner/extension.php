<?php /** @var array $seat @var int $week @var array $mine @var bool $buttonUnused @var string $faq */ ?>
<section class="narrow">
  <p class="muted"><a href="/week/<?= (int) $week ?>">Back to Week <?= (int) $week ?></a></p>
  <h1>Ask for more time</h1>
  <?php if ($buttonUnused): ?>
    <div class="panel warn"><p>You still have your <strong>one-tap extension</strong>. It is instant and needs no explanation: use it from the week page first.</p>
      <p><a class="btn" href="/week/<?= (int) $week ?>">Go to Week <?= (int) $week ?></a></p></div>
  <?php else: ?>
    <form method="post" action="/extension/request" class="stack"><?= csrf_field() ?>
      <label>Which week? <select name="week"><?php for ($i = 1; $i <= Lms\Calendar::COHORT_WEEKS; $i++): ?><option value="<?= $i ?>"<?= $i === $week ? ' selected' : '' ?>>Week <?= $i ?></option><?php endfor; ?></select></label>
      <label>How many extra days? <input name="days" type="number" min="1" max="14" value="3" required></label>
      <label>Why do you need it? <textarea name="reason" rows="4" maxlength="600" required></textarea></label>
      <button class="btn" type="submit">Send request</button>
    </form>
  <?php endif; ?>
  <?= $faq ?>
  <?php if ($mine): ?>
    <h2>Your requests</h2>
    <table><thead><tr><th>Week</th><th>Days</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($mine as $m): ?><tr><td><?= (int) $m['week_no'] ?></td><td><?= (int) $m['days_requested'] ?></td><td><?= e($m['status']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</section>
