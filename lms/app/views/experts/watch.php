<?php /** @var array $s @var array $item @var bool $lowData */ ?>
<section>
  <p class="muted"><a href="/experts">Expert sessions</a> · <a href="/week/<?= (int) $item['week_no'] ?>">Week <?= (int) $item['week_no'] ?></a></p>
  <h1><?= e($s['title']) ?></h1>
  <p class="muted"><?= e($s['expert_name']) ?><?= $s['expert_role'] ? ', ' . e($s['expert_role']) : '' ?></p>
</section>
<section class="panel">
  <?php if ($s['youtube_id'] === ''): ?>
    <p>The recording is not online yet. It will appear here.</p>
  <?php elseif ($lowData): ?>
    <p>Low-data mode is on, so the video has not loaded<?= (int) $s['approx_mb_360p'] ? ' (about ' . (int) $s['approx_mb_360p'] . ' MB at 360p)' : '' ?>.</p>
    <p><a class="btn" href="/experts/<?= (int) $s['id'] ?>?play=1">Load the video</a></p>
  <?php else: ?>
    <div class="video" id="player-box" data-video="<?= e($s['youtube_id']) ?>" data-session="<?= (int) $s['id'] ?>" data-watched="<?= (int) $item['watch_pct'] ?>" data-csrf="<?= e(Lms\Auth::csrf()) ?>"><div id="player"></div></div>
    <script src="/assets/video.js" defer></script>
  <?php endif; ?>
  <p><span id="watch-status">Watched <?= (int) $item['watch_pct'] ?>%.</span> The quiz opens at <?= Lms\Quizzes::WATCH_GATE ?>%.</p>
  <?php if ($s['quiz_id']): ?><p><a class="btn ghost" href="/quiz/<?= (int) $s['quiz_id'] ?>">Go to the quiz</a></p><?php endif; ?>
</section>
<?php if (!empty($s['resources_md'])): ?>
  <section class="panel"><h2>Resources the expert recommends</h2><?= Lms\Md::render((string) $s['resources_md']) ?></section>
<?php endif; ?>
