<?php /** @var array $entries @var string $heading @var string $slot */ ?>
<aside class="faq" aria-label="<?= e($heading) ?>">
  <h2><?= e($heading) ?></h2>
  <?php foreach ($entries as $en): ?>
    <details>
      <summary><?= e($en['question']) ?></summary>
      <div class="answer"><?= $en['answer_html'] /* rendered by Md::render, already escaped */ ?></div>
      <?php if (\Lms\Auth::user()): ?>
      <form class="fb" method="post" action="/faq/<?= e($en['slug']) ?>/feedback">
        <?= csrf_field() ?>
        <input type="hidden" name="placement" value="<?= e($slot) ?>">
        <input type="hidden" name="return" value="/dashboard">
        <span>Did this help?</span>
        <button class="link" name="answered" value="1" type="submit">Yes</button>
        <button class="link" name="answered" value="0" type="submit">Not really</button>
      </form>
      <?php endif; ?>
    </details>
  <?php endforeach; ?>
  <p class="more"><a href="/help">See all questions</a></p>
</aside>
