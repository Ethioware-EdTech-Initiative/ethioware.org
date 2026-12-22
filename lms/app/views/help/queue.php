<?php /** @var array $rows */ ?>
<h1>Help inbox</h1>
<p><a href="/lead/faq">Edit Help centre entries</a></p>
<section class="panel scroll">
  <table><thead><tr><th>Question</th><th>From</th><th>Status</th><th>Reply by</th></tr></thead><tbody>
  <?php foreach ($rows as $h): ?>
    <tr<?= $h['late'] ? ' class="late"' : '' ?>><td><a href="/lead/help/<?= (int) $h['id'] ?>"><?= e(Lms\HelpDesk::TOPICS[$h['topic']] ?? $h['topic']) ?></a><br><span class="muted"><?= e(mb_strimwidth($h['body'], 0, 90, '…')) ?></span></td>
      <td><?= e($h['name']) ?></td><td><?= e($h['status']) ?></td><td><?= $h['status'] === 'open' ? e(Lms\Time::dateTime($h['reply_by'])) . ($h['late'] ? ' <strong class="bad">late</strong>' : '') : '' ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="4" class="muted">No questions yet.</td></tr><?php endif; ?>
  </tbody></table>
</section>
