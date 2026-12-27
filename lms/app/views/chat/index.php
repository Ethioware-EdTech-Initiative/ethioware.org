<?php /** @var array $channels @var int $inbox @var int $reports */ ?>
<section>
  <h1>Chat</h1>
  <div class="stats">
    <a class="stat" href="/chat/inbox"><strong><?= (int) $inbox ?></strong><span>direct messages waiting</span></a>
    <a class="stat" href="/lead/chat/reports"><strong><?= (int) $reports ?></strong><span>reported messages</span></a>
  </div>
</section>
<?php $last = null; foreach ($channels as $c): ?>
  <?php if ($last !== $c['cohort_name']): if ($last !== null) echo '</ul></section>'; $last = $c['cohort_name']; ?>
    <section class="panel"><h2><?= e($c['cohort_name']) ?> <span class="pill soft"><?= e($c['cohort_status']) ?></span></h2><ul class="plain">
  <?php endif; ?>
  <li><a href="/chat/<?= (int) $c['id'] ?>">#<?= e($c['title']) ?></a><?= (int) $c['unread'] > 0 ? ' <span class="badge">' . (int) $c['unread'] . '</span>' : '' ?></li>
<?php endforeach; if ($last !== null) echo '</ul></section>'; ?>
