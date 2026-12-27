<?php /** @var string $topic @var ?array $faq @var string $placement @var array $mine */ ?>
<section class="narrow">
  <p class="muted"><a href="/help">Help centre</a></p>
  <h1>Ask for help</h1>
  <p>Your question is private to you and the Ethioware team. We reply within two working days.</p>
  <?php if ($faq): ?><p class="panel">You were reading: <a href="/help/<?= e($faq['slug']) ?>"><?= e($faq['question']) ?></a>. Tell us what is still unclear.</p><?php endif; ?>
  <form method="post" action="/help/ask" class="stack panel"><?= csrf_field() ?>
    <input type="hidden" name="placement" value="<?= e($placement) ?>">
    <label>About <select name="topic"><?php foreach (Lms\HelpDesk::TOPICS as $k => $label): ?><option value="<?= e($k) ?>"<?= $k === $topic ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
    <label>Your question <textarea name="body" rows="6" minlength="10" maxlength="3000" required></textarea></label>
    <p class="muted">Do not type passwords or card numbers.</p>
    <button class="btn" type="submit">Send</button>
  </form>
  <?php if ($mine): ?>
    <h2>Your earlier questions</h2>
    <ul class="items panel"><?php foreach ($mine as $m): ?>
      <li><a href="/help/requests/<?= (int) $m['id'] ?>"><?= e(Lms\HelpDesk::TOPICS[$m['topic']] ?? $m['topic']) ?></a> <span class="muted"><?= e(Lms\Time::day($m['created_at'])) ?></span> <span class="pill soft"><?= e($m['status']) ?></span></li>
    <?php endforeach; ?></ul>
  <?php endif; ?>
</section>
