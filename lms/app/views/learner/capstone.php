<?php /** @var array $seat @var ?array $cap @var ?array $week7 @var bool $open @var string $faq */ ?>
<section class="narrow">
  <h1>Your capstone</h1>
  <p class="muted"><?= e($seat['cohort_name']) ?> · <?= e($seat['track_title']) ?><?= $week7 ? ' · due ' . e(Lms\Time::due($week7['due_at'])) : '' ?></p>
  <?php if (!$open && !$cap): ?>
    <section class="panel"><p>The capstone opens with Week 7. Until then, there is nothing to do here.</p></section>
  <?php else: ?>
    <?php if ($cap && $cap['feedback']): ?>
      <section class="panel good-panel"><h2>Feedback from your Program Lead</h2><p><?= nl2br(e($cap['feedback'])) ?></p></section>
    <?php endif; ?>
    <?php if ($cap): ?><p class="muted">First submitted <?= e(Lms\Time::dateTime($cap['submitted_at'])) ?>. You can edit it until the cohort closes.</p><?php endif; ?>
    <?php if ($open): ?>
    <form method="post" action="/capstone" class="stack"><?= csrf_field() ?>
      <label>Title <input name="title" required maxlength="200" value="<?= e($cap['title'] ?? '') ?>"></label>
      <label>Short summary <span class="muted">(what you studied and what you found, up to 1500 characters)</span>
        <textarea name="summary" rows="6" required maxlength="1500"><?= e($cap['summary'] ?? '') ?></textarea></label>
      <label>Link to your slides <span class="muted">(Google Slides, PowerPoint online or a PDF link; anyone with the link must be able to view it)</span>
        <input name="slides_url" type="url" required maxlength="500" placeholder="https://" value="<?= e($cap['slides_url'] ?? '') ?>"></label>
      <label class="check"><input type="checkbox" name="english" value="1" required<?= $cap ? ' checked' : '' ?>> My presentation will be in English</label>
      <button class="btn" type="submit"><?= $cap ? 'Save changes' : 'Submit my capstone' ?></button>
    </form>
    <?php else: ?>
      <section class="panel"><h2><?= e($cap['title']) ?></h2><p><?= nl2br(e($cap['summary'])) ?></p><p><a href="<?= e($cap['slides_url']) ?>" rel="noopener noreferrer" target="_blank">Your slides</a></p></section>
    <?php endif; ?>
  <?php endif; ?>
  <?= $faq ?>
</section>
