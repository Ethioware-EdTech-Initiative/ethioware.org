<?php /** @var array $seat @var array $rows @var string $faq */
$label = ['planned' => 'Date to be announced', 'polling' => 'Vote for a time', 'scheduled' => 'Scheduled', 'held' => 'Finished', 'cancelled' => 'Cancelled'];
?>
<section>
  <h1>Catch-up sessions</h1>
  <p>Every two weeks the Education Lead runs a live catch-up for your cohort. Bring questions, and catch up on anything you missed. <?= e($seat['cohort_name']) ?></p>
</section>
<section class="panel">
  <?php if (!$rows): ?><p>No sessions are planned yet.</p><?php endif; ?>
  <ul class="items big">
    <?php foreach ($rows as $k): ?>
      <li><a href="/catchups/<?= (int) $k['id'] ?>"><strong><?= e($k['title']) ?></strong></a>
        <span class="muted">End of Week <?= (int) $k['target_week'] ?><?= $k['track_title'] ? ' · ' . e($k['track_title']) . ' only' : '' ?></span>
        <span><?= $k['status'] === 'scheduled' && $k['starts_at'] ? '<strong>' . e(Lms\Time::dateTime($k['starts_at'])) . '</strong> (Addis Ababa time)' : '<span class="pill">' . e($label[$k['status']] ?? $k['status']) . '</span>' ?></span></li>
    <?php endforeach; ?>
  </ul>
</section>
<?= $faq ?>
