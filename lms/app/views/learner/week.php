<?php /** @var array $seat @var int $n @var ?array $cw @var ?array $theme @var bool $released @var array $items @var bool $canSelf
 * @var string $faqHeader @var string $faqKa @var string $faqMore @var string $faqCapstone @var ?string $kaAt */
$core = array_filter($items, static fn($i) => $i['tier'] === 'core');
$stretch = array_filter($items, static fn($i) => $i['tier'] === 'stretch');
?>
<section>
  <p class="muted"><a href="/dashboard">Dashboard</a> · <?= e($seat['track_title']) ?></p>
  <h1>Week <?= (int) $n ?><?= $theme ? ' · ' . e($theme['theme']) : '' ?></h1>
  <nav class="weeknav" aria-label="Weeks">
    <?php for ($i = 1; $i <= Lms\Calendar::COHORT_WEEKS; $i++): ?><a href="/week/<?= $i ?>"<?= $i === $n ? ' aria-current="page"' : '' ?>><?= $i ?></a><?php endfor; ?>
  </nav>
</section>
<?php if (!$released): ?>
  <section class="panel"><p>This week opens on <strong><?= $cw ? e(Lms\Time::day($cw['opens_at'])) : 'a date to be announced' ?></strong> at midnight (Addis Ababa time).</p></section>
<?php else: ?>
  <?= $faqHeader ?>
  <p><a href="/week/<?= (int) $n ?>/pdf">Download this week as a PDF</a> to read offline.</p>
  <section class="panel">
    <?php if ($core): ?>
      <h2>Required</h2>
      <ul class="items big">
        <?php foreach ($core as $it): ?>
          <li class="<?= ($it['status'] ?? '') === 'completed' ? 'done' : '' ?>">
            <div><span class="tick" aria-hidden="true"><?= ($it['status'] ?? '') === 'completed' ? '✓' : '○' ?></span> <strong><?= e($it['title']) ?></strong>
              <?php if ($it['subject']): ?><span class="muted"> · <?= e($it['subject']) ?></span><?php endif; ?></div>
            <div class="muted">
              <?= e(hours_label((int) $it['est_minutes'])) ?>
              <?= $it['due_at'] ? ' · due ' . e(Lms\Time::due($it['due_at'])) : '' ?>
              <?= ($it['status'] ?? '') === 'completed' ? ' · finished' . ($it['score_pct'] !== null ? ' (' . e(pct_label($it['score_pct'])) . '%)' : '') : '' ?>
            </div>
            <?php if ($it['kind'] === 'expert_video'): ?>
              <div><a class="btn small" href="/experts/<?= (int) $it['expert_session_id'] ?>">Watch the session</a></div>
            <?php elseif ($it['kind'] === 'quiz'): ?>
              <div><a class="btn small" href="/quiz/<?= (int) $it['quiz_id'] ?>">Open the quiz</a></div>
            <?php elseif ($it['kind'] === 'capstone'): ?>
              <div><a class="btn small" href="/capstone">Open the capstone page</a></div>
            <?php endif; ?>
            <?php if (ka_url((string) $it['ka_path']) !== ''): ?>
              <div><a class="btn small" href="<?= e(ka_url((string) $it['ka_path'])) ?>" target="_blank" rel="noopener">Open in Khan Academy</a>
              <?php $lessons = json_decode((string) ($it['lessons_json'] ?? ''), true); if (is_array($lessons) && $lessons): ?>
                <details class="inline"><summary>Lessons to complete</summary><ul><?php foreach ($lessons as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ul></details>
              <?php endif; ?></div>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <p><?= $theme && $theme['is_catch_up'] ? 'This is a catch-up week: nothing new is required.' : 'Nothing is required this week.' ?></p>
    <?php endif; ?>
    <?php if ($stretch): ?>
      <h2>Optional stretch</h2>
      <p class="muted">Never scored, never blocks anything. Do it if you have time and curiosity.</p>
      <ul class="items">
        <?php foreach ($stretch as $it): ?>
          <li><?= e($it['title']) ?> <span class="muted"><?= e(hours_label((int) $it['est_minutes'])) ?></span>
            <?php if (ka_url((string) $it['ka_path']) !== ''): ?> <a class="small" href="<?= e(ka_url((string) $it['ka_path'])) ?>" target="_blank" rel="noopener">Open</a><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <section class="panel">
    <h2>Need more time?</h2>
    <?php if ($canSelf): ?>
      <p>Every learner has <strong>one</strong> automatic extension. Tap it and your Week <?= (int) $n ?> deadline moves, with no message to us.</p>
      <form method="post" action="/extension/self"><?= csrf_field() ?><input type="hidden" name="week" value="<?= (int) $n ?>"><input type="hidden" name="return" value="/week/<?= (int) $n ?>">
        <button class="btn" type="submit" data-confirm="Use your one extension for Week <?= (int) $n ?>?">Give me more time</button></form>
    <?php elseif ($seat['self_extension_used_at'] !== null): ?>
      <p>You used your one-tap extension on <?= e(Lms\Time::day($seat['self_extension_used_at'])) ?>. If you need more time, you can still ask.</p>
      <p><a class="btn ghost" href="/extension/request?week=<?= (int) $n ?>">Ask for more time</a></p>
    <?php else: ?>
      <p>The one-tap button is not available for this week. You can ask the Program Lead instead.</p>
      <p><a class="btn ghost" href="/extension/request?week=<?= (int) $n ?>">Ask for more time</a></p>
    <?php endif; ?>
    <?= $faqMore ?>
  </section>
  <p class="muted"><?= $kaAt ? 'Khan progress last updated ' . e(Lms\Time::day($kaAt)) . '.' : 'Khan progress has not been updated yet.' ?></p>
  <?= $faqKa ?>
  <?= $faqCapstone ?>
<?php endif; ?>
