<?php /** @var array $rows */ ?>
<section class="narrow">
  <h1>Notifications</h1>
  <p><a href="/settings">Email and notification settings</a></p>
  <?php if (!$rows): ?><p class="panel">Nothing yet.</p><?php else: ?>
    <ul class="items panel">
      <?php foreach ($rows as $n): ?>
        <li<?= $n['read_at'] === null ? ' class="unread"' : '' ?>>
          <strong><?php if ($n['url'] !== '' && str_starts_with($n['url'], '/')): ?><a href="<?= e($n['url']) ?>"><?= e($n['title']) ?></a><?php else: ?><?= e($n['title']) ?><?php endif; ?></strong>
          <?= $n['read_at'] === null ? ' <span class="pill">new</span>' : '' ?>
          <div><?= nl2br(e($n['body'])) ?></div>
          <div class="muted"><?= e(Lms\Time::dateTime($n['created_at'])) ?></div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
