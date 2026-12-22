<?php /** @var array $st @var array $questions @var ?array $attempt */ $q = $st['quiz']; ?>
<section class="narrow">
  <p class="muted"><a href="/experts/<?= (int) $q['expert_session_id'] ?>">Back to the session</a></p>
  <h1><?= e($q['title']) ?></h1>
  <p class="muted">Due <?= e(Lms\Time::due($st['item']['due_at'])) ?> (Addis Ababa time) · <?= (int) $q['max_attempts'] === 1 ? 'one attempt' : (int) $q['max_attempts'] . ' attempts, the best counts' ?></p>
  <?php if ($attempt): ?>
    <div class="panel good-panel"><p>Your last answers scored <strong><?= round((float) $attempt['score_pct']) ?>%</strong><?= (int) $attempt['needs_review'] ? ' so far. Written answers are still being marked.' : '.' ?></p></div>
  <?php endif; ?>
  <?php if ($st['closed'] === 'watch_first'): ?>
    <div class="panel"><p>Watch at least <?= Lms\Quizzes::WATCH_GATE ?>% of the session first. You are at <?= (int) $st['watched'] ?>%.</p><p><a class="btn" href="/experts/<?= (int) $q['expert_session_id'] ?>">Watch the session</a></p></div>
  <?php elseif ($st['closed'] === 'past_due'): ?>
    <div class="panel warn"><p>This quiz has closed. If you still have your one extension, use it on the week page to reopen it.</p><p><a class="btn ghost" href="/week/<?= (int) $st['item']['week_no'] ?>">Open Week <?= (int) $st['item']['week_no'] ?></a></p></div>
  <?php elseif ($st['closed'] === null): ?>
    <form method="post" action="/quiz/<?= (int) $q['id'] ?>" class="stack"><?= csrf_field() ?>
      <?php foreach ($questions as $n => $qq): ?>
        <fieldset>
          <legend>Question <?= $n + 1 ?></legend>
          <p><?= e($qq['prompt']) ?><?= $qq['kind'] === 'multi' ? ' <span class="muted">(choose all that apply)</span>' : '' ?></p>
          <?php if ($qq['kind'] === 'short'): ?>
            <textarea name="q[<?= (int) $qq['id'] ?>]" rows="4" maxlength="2000" aria-label="Your answer to question <?= $n + 1 ?>"></textarea>
          <?php else: foreach ($qq['options'] as $o): ?>
            <label class="check"><input type="<?= $qq['kind'] === 'single' ? 'radio' : 'checkbox' ?>" name="q[<?= (int) $qq['id'] ?>]<?= $qq['kind'] === 'multi' ? '[]' : '' ?>" value="<?= e($o['id']) ?>"> <?= e($o['text']) ?></label>
          <?php endforeach; endif; ?>
        </fieldset>
      <?php endforeach; ?>
      <button class="btn" type="submit" data-confirm="Send your answers? <?= (int) $q['max_attempts'] === 1 ? 'You have one attempt.' : '' ?>">Send my answers</button>
    </form>
  <?php endif; ?>
</section>
