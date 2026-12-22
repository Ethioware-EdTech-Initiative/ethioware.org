<?php /** @var ?array $e */ ?>
<section class="narrow">
  <p class="muted"><a href="/lead/faq">All entries</a></p>
  <h1><?= $e ? 'Edit entry' : 'New entry' ?></h1>
  <form method="post" action="/lead/faq/<?= $e ? e($e['slug']) : 'new' ?>" class="stack panel"><?= csrf_field() ?>
    <?= Lms\View::render('help/faq_fields', ['e' => $e ?? []]) ?>
    <p class="muted">Words like {{week_due}}, {{graduation_date}} and {{lead_name}} are filled in for each learner. An entry edited here is no longer changed by re-seeding.</p>
    <button class="btn" type="submit">Save</button>
  </form>
</section>
