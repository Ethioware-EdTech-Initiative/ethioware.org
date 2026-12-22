<?php /** @var array $rows */ ?>
<p class="muted"><a href="/staff">Administration</a></p>
<h1>Audit log</h1>
<section class="panel scroll">
  <table><thead><tr><th>When</th><th>Who</th><th>Action</th><th>On</th><th>Detail</th></tr></thead><tbody>
  <?php foreach ($rows as $a): ?>
    <tr><td><?= e(Lms\Time::dateTime($a['created_at'])) ?></td><td><?= e($a['actor'] ?? 'system') ?></td><td><?= e($a['action']) ?></td><td><?= e($a['entity'] . ' ' . $a['entity_id']) ?></td><td class="muted"><?= e($a['detail_json'] ?? '') ?></td></tr>
  <?php endforeach; ?></tbody></table>
  <?php if (count($rows) === 100): ?><p><a href="/staff/audit?before=<?= (int) end($rows)['id'] ?>">Older entries</a></p><?php endif; ?>
</section>
