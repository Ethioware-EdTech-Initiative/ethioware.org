<?php /** @var array $e */ ?>
<section class="narrow">
  <p class="muted"><a href="/help">Help centre</a></p>
  <h1><?= e($e['question']) ?></h1>
  <div class="answer"><?= $e['answer_html'] ?></div>
</section>
