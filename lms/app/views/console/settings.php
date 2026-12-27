<?php /** @var array $c @var array $tracks */
$grad = $c['graduation_at'] ? Lms\Time::eat($c['graduation_at']) : null;
$note = (string) (json_decode((string) ($c['rec_letter_guidance_json'] ?? ''), true)['note'] ?? ''); ?>
<section class="narrow">
  <p class="muted"><a href="/lead/cohorts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></p>
  <h1>Cohort settings</h1>
  <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/settings" class="stack"><?= csrf_field() ?>
    <fieldset><legend>Khan Academy classes (one per track)</legend>
      <p class="muted">Code: what learners type to join. Id: the part after /teacher/class/ in your class's address.</p>
      <?php foreach ($tracks as $t): ?>
        <p><strong><?= e($t['title']) ?></strong></p>
        <label>Class code <input name="ka_code[<?= (int) $t['id'] ?>]" maxlength="20" value="<?= e($t['ka_class_code']) ?>" placeholder="<?= e($t['default_code']) ?>"></label>
        <label>Class id <input name="ka_id[<?= (int) $t['id'] ?>]" maxlength="20" value="<?= e($t['ka_class_id']) ?>"></label>
        <label>Assign units <select name="ka_strategy[<?= (int) $t['id'] ?>]"><option value="all_at_start">All at the start</option><option value="weekly"<?= $t['ka_assign_strategy'] === 'weekly' ? ' selected' : '' ?>>Week by week</option></select></label>
      <?php endforeach; ?>
    </fieldset>
    <fieldset><legend>Graduation (Addis Ababa time)</legend>
      <label>Date <input type="date" name="graduation_date" value="<?= $grad ? e($grad->format('Y-m-d')) : '' ?>"></label>
      <label>Time <input type="time" name="graduation_time" value="<?= $grad ? e($grad->format('H:i')) : '14:00' ?>"></label>
      <label>Meeting link <input type="url" name="graduation_url" value="<?= e($c['graduation_url']) ?>"></label>
      <label>Recording link (after the event) <input type="url" name="graduation_recording_url" value="<?= e($c['graduation_recording_url']) ?>"></label>
      <label class="check"><input type="checkbox" name="announce" value="1"> Announce the date to the cohort now</label>
    </fieldset>
    <fieldset><legend>One-tap extension</legend>
      <label class="check"><input type="checkbox" name="self_extension_enabled" value="1"<?= (int) $c['self_extension_enabled'] ? ' checked' : '' ?>> Learners can use it once</label>
      <label>Days added <input class="num" type="number" min="1" max="14" name="self_extension_days" value="<?= (int) $c['self_extension_days'] ?>"></label>
      <label>From week <input class="num" type="number" min="1" max="6" name="self_extension_first_week" value="<?= (int) $c['self_extension_first_week'] ?>"></label>
      <label>To week <input class="num" type="number" min="1" max="6" name="self_extension_last_week" value="<?= (int) $c['self_extension_last_week'] ?>"></label>
    </fieldset>
    <label>Recommendation letters: optional guidance shown to learners <input name="rec_letter_note" maxlength="400" value="<?= e($note) ?>"></label>
    <button class="btn" type="submit">Save settings</button>
  </form>
</section>
