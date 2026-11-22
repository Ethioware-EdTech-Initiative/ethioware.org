<?php /** @var array $seat @var array $mine @var string $faq */ ?>
<section class="narrow">
  <h1>Recommendation letter</h1>
  <p>Ask whenever you need one. The Education Lead writes each letter personally, so give us as much notice as you can.</p>
  <form method="post" action="/letters" class="stack"><?= csrf_field() ?>
    <label>What is it for? <input name="purpose" required maxlength="200" placeholder="e.g. BSc Medicine, Addis Ababa University"></label>
    <label>Addressed to <span class="muted">(optional)</span> <input name="addressee" maxlength="200" placeholder="e.g. Admissions Committee"></label>
    <label>Needed by <span class="muted">(optional)</span> <input name="needed_by" type="date"></label>
    <label>Anything we should mention <span class="muted">(optional)</span> <textarea name="notes" rows="3" maxlength="600"></textarea></label>
    <button class="btn" type="submit">Send request</button>
  </form>
  <?= $faq ?>
  <?php if ($mine): ?>
    <h2>Your requests</h2>
    <table><thead><tr><th>For</th><th>Needed by</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($mine as $m): ?><tr><td><?= e($m['purpose']) ?></td><td><?= $m['needed_by'] ? e($m['needed_by']) : '·' ?></td>
        <td><?= e($m['status']) ?><?= $m['status'] === 'declined' && $m['declined_reason'] ? ': ' . e($m['declined_reason']) : '' ?><?= $m['status'] === 'approved' ? ' · <a href="/letters/' . (int) $m['id'] . '/pdf">Download PDF</a>' : '' ?></td></tr><?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</section>
