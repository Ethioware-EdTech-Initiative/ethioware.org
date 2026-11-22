<?php /** @var array $seat @var array $c @var array $order @var string $faq */ ?>
<section>
  <h1>Graduation</h1>
  <p class="muted"><?= e($seat['cohort_name']) ?></p>
</section>
<section class="panel">
  <?php if ($c['graduation_at']): ?>
    <p><strong><?= e(Lms\Time::dateTime($c['graduation_at'])) ?></strong> (Addis Ababa time)</p>
  <?php else: ?><p>The date is in Week 8. Your Program Lead will announce the exact time.</p><?php endif; ?>
  <?php if ($c['graduation_url'] !== ''): ?><p><a class="btn" href="<?= e($c['graduation_url']) ?>" rel="noopener noreferrer" target="_blank">Join the graduation</a></p><?php endif; ?>
  <?php if ($c['graduation_recording_url'] !== ''): ?><p><a href="<?= e($c['graduation_recording_url']) ?>" rel="noopener noreferrer" target="_blank">Watch the recording</a></p><?php endif; ?>
  <h2>To complete the programme</h2>
  <ul>
    <li>Submit your capstone and present it in English. <a href="/capstone">Open the capstone page</a></li>
    <li>Attend the graduation. Attendance is required for a certificate.</li>
    <li>Check the spelling of the name for your certificate on <a href="/progress">My progress</a>.</li>
  </ul>
</section>
<section class="panel">
  <h2>Running order</h2>
  <?php if (!$order): ?><p class="muted">It appears as capstones are submitted.</p><?php else: ?>
    <ol><?php foreach ($order as $o): ?><li><strong><?= e($o['name']) ?></strong> <span class="muted">(<?= e($o['track']) ?>)</span><br><?= e($o['title']) ?></li><?php endforeach; ?></ol>
  <?php endif; ?>
</section>
<?= $faq ?>
