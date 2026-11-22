<?php /** @var array $rows */ ?>
<section>
  <p class="muted"><a href="/chat">Channels</a></p>
  <h1>Direct messages</h1>
  <p>Private conversations between learners and the team. Learners who wrote last are listed first as “waiting”.</p>
  <?php if (!$rows): ?><p class="muted">No direct messages yet.</p><?php else: ?>
  <table><thead><tr><th>Learner</th><th>Cohort</th><th>Last message</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?>
      <tr><td><a href="/chat/<?= (int) $r['id'] ?>"><?= e(preg_replace('/^DM: /', '', (string) $r['title'])) ?></a><?= (int) $r['unread'] > 0 ? ' <span class="badge">' . (int) $r['unread'] . '</span>' : '' ?></td>
        <td><?= e($r['cohort_name']) ?></td>
        <td><?= $r['waiting'] ? '<span class="pill">waiting for a reply</span> ' : '' ?><?= e(mb_strimwidth((string) $r['last_body'], 0, 90, '…')) ?><div class="muted"><?= e(Lms\Time::dateTime((string) $r['last_at'])) ?></div></td>
        <td><a class="btn small ghost" href="/chat/<?= (int) $r['id'] ?>">Open</a></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</section>
