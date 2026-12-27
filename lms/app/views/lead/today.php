<?php /** @var array $tasks @var array $counts @var string $now @var array $roles */ ?>
<section>
  <h1>Today</h1>
  <div class="stats">
    <a class="stat" href="/lead/extensions"><strong><?= (int) $counts['extensions'] ?></strong><span>extension requests waiting</span></a>
    <?php if (Lms\Auth::hasAnyRole(['operations', 'education_lead', 'admin'])): ?><a class="stat" href="/lead/payments"><strong><?= (int) $counts['payments'] ?></strong><span>payments to verify</span></a><?php endif; ?>
    <?php if (isset($counts['dms']) && Lms\Config::feature('chat')): ?>
      <a class="stat" href="/chat/inbox"><strong><?= (int) $counts['dms'] ?></strong><span>direct messages waiting</span></a>
      <a class="stat" href="/lead/chat/reports"><strong><?= (int) $counts['reports'] ?></strong><span>reported chat messages</span></a>
    <?php endif; ?>
    <?php if (Lms\Auth::hasAnyRole(['program_lead', 'education_lead', 'admin'])): ?><a class="stat" href="/lead/letters"><strong><?= (int) $counts['letters'] ?></strong><span>letter requests</span></a><?php endif; ?>
  </div>
</section>
<section class="panel">
  <h2>Your tasks</h2>
  <?php if (!$tasks): ?><p>Nothing waiting. Tasks appear here by themselves as the cohort moves through its weeks.</p><?php endif; ?>
  <ul class="tasks">
    <?php foreach ($tasks as $t): $late = $t['due_at'] !== null && $t['due_at'] < $now; ?>
      <li class="<?= $late ? 'late' : '' ?>">
        <div>
          <?php if ($t['url']): ?><a href="<?= e($t['url']) ?>"><?= e($t['title']) ?></a><?php else: ?><?= e($t['title']) ?><?php endif; ?>
          <div class="muted"><?= e($t['cohort_name'] ?? 'All cohorts') ?><?= $t['due_at'] ? ' · due ' . e(Lms\Time::due($t['due_at'])) : '' ?><?= $late ? ' · overdue' : '' ?></div>
        </div>
        <form method="post" action="/lead/tasks/<?= (int) $t['id'] ?>/done"><?= csrf_field() ?><button class="btn small ghost" type="submit">Done</button></form>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
