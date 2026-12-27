<?php /** @var array $sessions @var array $review */ ?>
<h1>Expert sessions and quizzes</h1>
<?php if ($review): ?>
<section class="panel warn">
  <h2>Written answers to mark (<?= count($review) ?>)</h2>
  <?php foreach ($review as $a): ?>
    <div class="req">
      <p><strong><?= e($a['invite_email']) ?></strong> · <?= e($a['title']) ?></p>
      <?php foreach ($a['written'] as $w): ?><p class="muted"><?= e($w['prompt']) ?></p><blockquote><?= nl2br(e($w['answer'] !== '' ? $w['answer'] : '(left blank)')) ?></blockquote><?php endforeach; ?>
      <form method="post" action="/lead/quiz-attempts/<?= (int) $a['id'] ?>/grade" class="row"><?= csrf_field() ?>
        <label>Points out of <?= e(rtrim(rtrim(number_format((float) $a['max_points'], 2), '0'), '.')) ?> <input class="num" type="number" step="0.5" min="0" max="<?= e((string) (float) $a['max_points']) ?>" name="points" required></label>
        <button class="btn small" type="submit">Save mark</button></form>
    </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<section class="panel">
  <h2>Sessions</h2>
  <table><thead><tr><th>Session</th><th>Expert</th><th>Video</th><th>Questions</th><th>Placed</th></tr></thead><tbody>
  <?php foreach ($sessions as $s): ?>
    <tr><td><a href="/lead/experts/<?= (int) $s['id'] ?>"><?= e($s['title']) ?></a></td><td><?= e($s['expert_name']) ?></td>
      <td><?= $s['youtube_id'] !== '' ? 'yes' : '<strong class="bad">missing</strong>' ?></td><td><?= (int) $s['questions'] ?></td><td><?= (int) $s['placements'] ?> week(s)</td></tr>
  <?php endforeach; ?>
  <?php if (!$sessions): ?><tr><td colspan="5" class="muted">No sessions yet.</td></tr><?php endif; ?>
  </tbody></table>
</section>
<section class="panel">
  <h2>Add a session</h2>
  <form method="post" action="/lead/experts" class="stack"><?= csrf_field() ?><?= Lms\View::render('experts/fields', ['s' => []]) ?><button class="btn" type="submit">Add session</button></form>
</section>
