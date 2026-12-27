<?php /** @var array $seat @var array $sessions @var string $faq */ ?>
<section>
  <p class="muted"><a href="/dashboard">Dashboard</a> · <?= e($seat['track_title']) ?></p>
  <h1>Expert sessions</h1>
</section>
<?php if (!$sessions): ?>
  <section class="panel"><p>No sessions have been released to you yet. They appear here with the week they belong to.</p></section>
<?php else: ?>
  <ul class="items big panel">
    <?php foreach ($sessions as $s): ?>
      <li>
        <div><strong><a href="/experts/<?= (int) $s['id'] ?>"><?= e($s['title']) ?></a></strong> <span class="pill soft">Week <?= (int) $s['week_no'] ?></span></div>
        <div class="muted"><?= e($s['expert_name']) ?><?= $s['expert_role'] ? ', ' . e($s['expert_role']) : '' ?>
          <?= (int) $s['duration_sec'] ? ' · ' . (int) ceil($s['duration_sec'] / 60) . ' min' : '' ?>
          <?= (int) $s['approx_mb_360p'] ? ' · about ' . (int) $s['approx_mb_360p'] . ' MB at 360p' : '' ?></div>
        <div class="muted">Watched <?= (int) $s['watch_pct'] ?>%<?php if ($s['quiz_id']): ?> · <a href="/quiz/<?= (int) $s['quiz_id'] ?>">Quiz</a><?php endif; ?></div>
      </li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>
<?= $faq ?>
