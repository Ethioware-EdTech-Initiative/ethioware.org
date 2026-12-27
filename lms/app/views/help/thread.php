<?php /** @var array $h @var array $replies @var bool $staff @var string $replyBy @var string $lastStaff */
$base = $staff ? '/lead/help/' . (int) $h['id'] : '/help/requests/' . (int) $h['id']; ?>
<section class="narrow">
  <p class="muted"><a href="<?= $staff ? '/lead/help' : '/help/ask' ?>">Back</a></p>
  <h1><?= e(Lms\HelpDesk::TOPICS[$h['topic']] ?? $h['topic']) ?></h1>
  <p class="muted"><?= $staff ? e($h['name'] . ' · ' . $h['email'] . ' · ') : '' ?>asked <?= e(Lms\Time::dateTime($h['created_at'])) ?> · <?= e($h['status']) ?>
    <?= $h['status'] === 'open' ? ' · reply due ' . e(Lms\Time::dateTime($replyBy)) : '' ?></p>
  <div class="panel"><?= nl2br(e($h['body'])) ?></div>
  <?php foreach ($replies as $x): ?>
    <div class="panel<?= $x['kind'] === 'staff' ? ' good-panel' : '' ?>"><p class="muted"><?= e($x['kind'] === 'staff' ? $x['name'] . ' (Ethioware team)' : $x['name']) ?> · <?= e(Lms\Time::dateTime($x['created_at'])) ?></p><?= nl2br(e($x['body'])) ?></div>
  <?php endforeach; ?>
  <?php if ($h['status'] !== 'closed'): ?>
    <form method="post" action="<?= $base ?>/reply" class="stack panel"><?= csrf_field() ?>
      <label><?= $staff ? 'Reply' : 'Add to your question' ?> <textarea name="body" rows="4" maxlength="3000" required></textarea></label>
      <button class="btn" type="submit">Send</button>
    </form>
    <form method="post" action="<?= $base ?>/close"><?= csrf_field() ?><button class="btn ghost small" type="submit"><?= $staff ? 'Close the question' : 'My question is solved' ?></button></form>
  <?php endif; ?>
  <?php if ($staff && !empty($lastStaff) && $h['faq_entry_id'] === null): ?>
    <details class="panel"><summary>Add this answer to the Help centre</summary>
      <p class="muted">Remove names and anything personal before publishing.</p>
      <form method="post" action="<?= $base ?>/faq" class="stack"><?= csrf_field() ?>
        <?= Lms\View::render('help/faq_fields', ['e' => ['bucket' => $h['topic'], 'question' => '', 'answer_md' => $lastStaff, 'placements' => '', 'is_published' => 1]]) ?>
        <button class="btn" type="submit">Publish entry</button></form>
    </details>
  <?php endif; ?>
</section>
