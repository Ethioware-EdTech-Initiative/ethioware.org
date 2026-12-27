<?php /** @var array $seat @var int $week @var ?array $theme @var ?array $cw @var array $items @var array $overdue @var array $totals @var ?array $catchup @var bool $started @var array $pinned @var int $chatUnread
 * @var string $faqHeader @var string $faqWeek @var string $faqOverdue @var string $faqProgress @var bool $canSelf */
$core = array_values(array_filter($items, static fn($i) => $i['tier'] === 'core'));
$total = (int) ($totals['total'] ?? 0); $done = (int) ($totals['done'] ?? 0);
$pct = $total > 0 ? (int) round(100 * $done / $total) : 0;
?>
<section>
  <p class="muted"><?= e($seat['cohort_name']) ?> · <?= e($seat['track_title']) ?></p>
  <h1>Hello<?= !empty(Lms\Auth::user()['full_name']) ? ', ' . e(explode(' ', (string) Lms\Auth::user()['full_name'])[0]) : '' ?></h1>
</section>
<?php if (!Lms\Config::feature('chat')) { $pinned = []; $chatUnread = 0; }
if (!Lms\Config::feature('catchups')) { $catchup = null; }
if ($pinned || $chatUnread > 0): ?>
  <section class="panel">
    <?php foreach ($pinned as $p): ?><p><strong>📌 <?= e($p['name']) ?>:</strong> <?= $p['html'] ?></p><?php endforeach; ?>
    <?php if ($chatUnread > 0): ?><p><a href="/chat"><?= (int) $chatUnread ?> unread chat message<?= $chatUnread === 1 ? '' : 's' ?></a></p><?php endif; ?>
  </section>
<?php endif; ?>
<?php if (!$started): ?>
  <section class="panel">
    <h2>Your cohort starts on <?= e(Lms\Time::day($seat['starts_on'] . ' 00:00:00')) ?></h2>
    <p>Week 1 opens that Monday at midnight. Until then, there is nothing you need to do.</p>
  </section>
<?php else: ?>
  <?php if ($overdue): ?>
    <section class="panel warn" role="alert">
      <h2>You have <?= count($overdue) ?> overdue item<?= count($overdue) === 1 ? '' : 's' ?></h2>
      <p>Oldest: <strong><?= e($overdue[0]['title']) ?></strong> (Week <?= (int) $overdue[0]['week_no'] ?>), due <?= e(Lms\Time::due($overdue[0]['due_at'])) ?>. Finish it when you can; Week 6 is a catch-up week.</p>
      <p><a class="btn small" href="/week/<?= (int) $overdue[0]['week_no'] ?>">Open Week <?= (int) $overdue[0]['week_no'] ?></a></p>
      <?= $faqOverdue ?>
    </section>
  <?php endif; ?>
  <section class="panel">
    <h2>Week <?= (int) $week ?><?= $theme ? ' · ' . e($theme['theme']) : '' ?></h2>
    <?php if ($cw): ?><p>Due <strong><?= e(Lms\Time::due($cw['due_at'])) ?></strong> (<?= e(Lms\Time::countdown($cw['due_at'])) ?>).</p><?php endif; ?>
    <?php if ($core): ?>
      <ul class="items">
        <?php foreach ($core as $it): ?>
          <li class="<?= ($it['status'] ?? '') === 'completed' ? 'done' : '' ?>">
            <span class="tick" aria-hidden="true"><?= ($it['status'] ?? '') === 'completed' ? '✓' : '○' ?></span>
            <?php if ($it['kind'] === 'expert_video'): ?><a href="/experts/<?= (int) $it['expert_session_id'] ?>"><?= e($it['title']) ?></a><?php elseif ($it['kind'] === 'quiz'): ?><a href="/quiz/<?= (int) $it['quiz_id'] ?>"><?= e($it['title']) ?></a><?php else: ?><?= e($it['title']) ?><?php endif; ?> <span class="muted"><?= e(hours_label((int) $it['est_minutes'])) ?></span>
            <?php if (ka_url((string) $it['ka_path']) !== ''): ?> <a class="small" href="<?= e(ka_url((string) $it['ka_path'])) ?>" target="_blank" rel="noopener">Open in Khan Academy</a><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php elseif ($theme && $theme['is_catch_up']): ?>
      <p>This is your catch-up week. Finish anything unfinished; there is no new required work.</p>
    <?php endif; ?>
    <div class="actions">
      <a class="btn" href="/week/<?= (int) $week ?>">Open this week</a>
      <?php if ($canSelf): ?>
        <form class="inline" method="post" action="/extension/self"><?= csrf_field() ?><input type="hidden" name="week" value="<?= (int) $week ?>"><input type="hidden" name="return" value="/dashboard">
          <button class="btn ghost" type="submit" data-confirm="Use your one extension for Week <?= (int) $week ?>?">Give me more time</button></form>
      <?php endif; ?>
    </div>
    <?= $faqWeek ?>
  </section>
  <section class="panel">
    <h2>Your progress</h2>
    <progress max="100" value="<?= $pct ?>" aria-label="<?= $pct ?> percent of required items finished"><?= $pct ?>%</progress>
    <p><?= $done ?> of <?= $total ?> required items finished so far. <a href="/progress">See everything</a></p>
    <?= $faqProgress ?>
  </section>
<?php endif; ?>
<?php if ($catchup): ?>
  <section class="panel">
    <h2>Next catch-up session</h2>
    <p><a href="/catchups/<?= (int) $catchup['id'] ?>"><?= e($catchup['title']) ?></a> · for Week <?= (int) $catchup['target_week'] ?>.
      <?= $catchup['status'] === 'scheduled' && $catchup['starts_at'] ? '<strong>' . e(Lms\Time::dateTime($catchup['starts_at'])) . '</strong> (Addis Ababa time)' : ($catchup['status'] === 'polling' ? '<strong>Vote for a time.</strong>' : 'The date will be announced here.') ?></p>
  </section>
<?php endif; ?>
<?= $faqHeader ?>
