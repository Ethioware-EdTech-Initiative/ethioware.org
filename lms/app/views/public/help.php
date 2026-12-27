<?php /** @var array $groups @var string $q */
$labels = ['deadlines' => 'Deadlines and extensions', 'khan_academy' => 'Khan Academy', 'assessment' => 'Scores and assessment', 'capstone_graduation' => 'Capstone and graduation', 'access' => 'Access and sign-in', 'learning' => 'Learning well'];
?>
<section class="narrow">
  <h1>Help centre</h1>
  <form class="search" method="get" action="/help" role="search">
    <label class="sr" for="q">Search the help centre</label>
    <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Search, for example: deadline, certificate, Khan">
    <button class="btn" type="submit">Search</button>
  </form>
  <?php if (!$groups): ?><p>No answers matched. Try fewer words, or <a href="/help/ask">ask the team</a>.</p><?php endif; ?>
  <p><a class="btn ghost small" href="/help/ask">Ask the team a question</a></p>
  <?php foreach ($groups as $bucket => $entries): ?>
    <h2><?= e($labels[$bucket] ?? $bucket) ?></h2>
    <?php foreach ($entries as $en): ?>
      <details>
        <summary><?= e($en['question']) ?></summary>
        <div class="answer"><?= $en['answer_html'] ?></div>
        <p class="more"><a href="/help/<?= e($en['slug']) ?>">Link to this answer</a></p>
      </details>
    <?php endforeach; ?>
  <?php endforeach; ?>
</section>
