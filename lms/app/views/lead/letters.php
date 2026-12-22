<?php /** @var array $rows */ ?>
<section>
  <h1>Recommendation letters</h1>
  <p class="muted">Requested by learners whenever they need one. Open a request to draft the letter. The Education Lead approves it, and the learner downloads the PDF.</p>
  <table><thead><tr><th>Learner</th><th>For</th><th>Needed by</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $q): ?>
    <tr><td><?= e($q['invite_email']) ?><div class="muted"><?= e($q['track_title']) ?></div></td><td><?= e($q['purpose']) ?><?= $q['addressee'] ? '<div class="muted">to ' . e($q['addressee']) . '</div>' : '' ?></td><td><?= $q['needed_by'] ? e($q['needed_by']) : '·' ?></td><td><?= e($q['status']) ?></td><td><a class="btn small ghost" href="/lead/letters/<?= (int) $q['id'] ?>"><?= in_array($q['status'], ['requested','drafting'], true) ? 'Open' : 'View' ?></a></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="5" class="muted">No requests yet.</td></tr><?php endif; ?>
  </tbody></table>
</section>
