<?php /** @var array $s @var array $questions @var int $attempts @var array $placements @var array $versions @var array $tracks */ ?>
<p class="muted"><a href="/lead/experts">All sessions</a></p>
<h1><?= e($s['title']) ?></h1>
<section class="panel">
  <h2>Where it appears</h2>
  <ul class="items">
    <?php foreach ($placements as $p): ?>
      <li><?= e($p['track_title']) ?> · Week <?= (int) $p['week_no'] ?> <span class="muted">(curriculum <?= e($p['label']) ?>)</span>
        <form class="inline" method="post" action="/lead/experts/<?= (int) $s['id'] ?>/unplace"><?= csrf_field() ?>
          <input type="hidden" name="version_id" value="<?= (int) $p['version_id'] ?>"><input type="hidden" name="track_id" value="<?= (int) $p['track_id'] ?>"><input type="hidden" name="week" value="<?= (int) $p['week_no'] ?>">
          <button class="link" type="submit" data-confirm="Remove it from this week?">Remove</button></form></li>
    <?php endforeach; ?>
    <?php if (!$placements): ?><li class="muted">Not in any week yet, so learners cannot see it.</li><?php endif; ?>
  </ul>
  <form method="post" action="/lead/experts/<?= (int) $s['id'] ?>/place" class="stack"><?= csrf_field() ?>
    <label>Curriculum <select name="version_id"><?php foreach ($versions as $v): ?><option value="<?= (int) $v['id'] ?>"><?= e($v['label']) ?></option><?php endforeach; ?></select></label>
    <fieldset><legend>Tracks</legend><?php foreach ($tracks as $t): ?><label class="check"><input type="checkbox" name="tracks[]" value="<?= (int) $t['id'] ?>"> <?= e($t['title']) ?></label><?php endforeach; ?></fieldset>
    <label>Week <select name="week"><?php for ($i = 1; $i < Lms\Calendar::CURRICULUM_WEEKS; $i++): ?><option><?= $i ?></option><?php endfor; ?></select></label>
    <button class="btn" type="submit">Place in week</button>
  </form>
</section>
<section class="panel">
  <h2>Quiz (<?= count($questions) ?> question<?= count($questions) === 1 ? '' : 's' ?>)</h2>
  <ol><?php foreach ($questions as $q): ?><li><?= e($q['prompt']) ?> <span class="muted">(<?= e($q['kind']) ?><?= $q['kind'] !== 'short' ? ', answer ' . e(implode(' ', json_decode((string) $q['answer_json'], true) ?: [])) : '' ?>)</span></li><?php endforeach; ?></ol>
  <?php if ($attempts > 0): ?>
    <p class="muted"><?= $attempts ?> answer sheet(s) received, so the questions are now fixed.</p>
  <?php else: ?>
    <p class="muted">Upload a CSV with the header <code>question,type,a,b,c,d,answer,points</code>. Type is single, multi or short. This replaces the current questions.</p>
    <form method="post" action="/lead/experts/<?= (int) $s['id'] ?>/quiz" enctype="multipart/form-data" class="stack"><?= csrf_field() ?>
      <label>CSV file <input type="file" name="questions" accept=".csv,text/csv"></label>
      <label>…or paste the rows <textarea name="csv" rows="5"></textarea></label>
      <label>Attempts allowed <input class="num" type="number" name="max_attempts" min="1" max="5" value="1"></label>
      <button class="btn" type="submit">Save quiz</button>
    </form>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>Details</h2>
  <form method="post" action="/lead/experts/<?= (int) $s['id'] ?>" class="stack"><?= csrf_field() ?><?= Lms\View::render('experts/fields', ['s' => $s]) ?><button class="btn" type="submit">Save details</button></form>
</section>
