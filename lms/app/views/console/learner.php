<?php /** @var array $s @var array $weeks @var array $extensions @var array $help @var array $notes @var array $targets */
$id = (int) $s['id']; $can = Lms\Auth::hasAnyRole(['program_lead', 'education_lead', 'admin']); ?>
<section>
  <p class="muted"><a href="/lead/cohorts/<?= (int) $s['cohort_id'] ?>/board"><?= e($s['cohort_name']) ?></a> · <?= e($s['track_title']) ?></p>
  <h1><?= e($s['full_name'] ?: $s['invite_email']) ?> <span class="pill"><?= e($s['status']) ?></span></h1>
  <p><?= e($s['invite_email']) ?><?= $s['phone'] ? ' · ' . e($s['phone']) : '' ?></p>
  <p class="muted">Signed in: <?= $s['user_id'] ? 'yes' : 'not yet' ?> · Onboarded: <?= $s['onboarding_done_at'] ? 'yes' : 'no' ?> · Khan name: <?= e($s['ka_display_name'] ?: '–') ?> · Last seen: <?= $s['last_seen_at'] ? e(Lms\Time::dateTime($s['last_seen_at'])) : 'never' ?></p>
  <?php if ($can): ?>
    <div class="actions">
      <?php if ($s['user_id']): ?><form method="post" action="/lead/enrollments/<?= $id ?>/message"><?= csrf_field() ?><button class="btn small" type="submit">Message privately</button></form><?php endif; ?>
      <?php if (!$s['user_id'] && in_array($s['status'], ['invited', 'active'], true)): ?><form method="post" action="/lead/enrollments/<?= $id ?>/reinvite"><?= csrf_field() ?><button class="btn small" type="submit">Send invitation again</button></form><?php endif; ?>
      <?php if ($s['self_extension_used_at']): ?><form method="post" action="/lead/enrollments/<?= $id ?>/grant-extension"><?= csrf_field() ?><input type="hidden" name="return" value="/lead/enrollments/<?= $id ?>"><button class="btn ghost small" type="submit" data-confirm="Give this learner their one-tap extension again?">Give another extension</button></form><?php endif; ?>
    </div>
  <?php endif; ?>
</section>
<section class="panel"><h2>Weeks</h2>
  <?php if (!$weeks): ?><p class="muted">Nothing released yet.</p><?php else: ?><ul><?php foreach ($weeks as $w): ?><li>Week <?= (int) $w['week_no'] ?>: <?= (int) $w['done'] ?> of <?= (int) $w['total'] ?> required items done</li><?php endforeach; ?></ul><?php endif; ?>
</section>
<section class="panel"><h2>Extensions</h2>
  <?php if (!$extensions): ?><p class="muted">None.</p><?php else: ?><ul><?php foreach ($extensions as $x): ?><li><?= e(Lms\Time::day($x['created_at'])) ?> · Week <?= (int) $x['week_no'] ?> · <?= (int) $x['days_requested'] ?> days · <?= e(str_replace('_', ' ', $x['source'])) ?> · <?= e($x['status']) ?><?= $x['reason'] ? ' · ' . e($x['reason']) : '' ?></li><?php endforeach; ?></ul><?php endif; ?>
</section>
<section class="panel"><h2>Questions</h2>
  <?php if (!$help): ?><p class="muted">None.</p><?php else: ?><ul><?php foreach ($help as $h): ?><li><a href="/lead/help/<?= (int) $h['id'] ?>"><?= e(Lms\HelpDesk::TOPICS[$h['topic']] ?? $h['topic']) ?></a> · <?= e($h['status']) ?> · <?= e(Lms\Time::day($h['created_at'])) ?></li><?php endforeach; ?></ul><?php endif; ?>
</section>
<section class="panel"><h2>Team notes</h2>
  <p class="muted">Seen by staff only. Record what helps you support the learner.</p>
  <ul><?php foreach ($notes as $n): ?><li><?= e($n['body']) ?> <span class="muted">– <?= e($n['author']) ?>, <?= e(Lms\Time::day($n['created_at'])) ?></span></li><?php endforeach; ?></ul>
  <?php if ($can): ?><form method="post" action="/lead/enrollments/<?= $id ?>/note" class="row"><?= csrf_field() ?><input name="body" maxlength="1000" required aria-label="New note"><button class="btn small" type="submit">Add note</button></form><?php endif; ?>
</section>
<?php if ($can): ?>
<section class="panel"><h2>Defer or withdraw</h2>
  <?php if (in_array($s['status'], ['invited', 'active', 'withdrawn'], true) && $targets): ?>
    <form method="post" action="/lead/enrollments/<?= $id ?>/defer" class="row"><?= csrf_field() ?>
      <label>Move to <select name="cohort_id"><?php foreach ($targets as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?></select></label>
      <button class="btn small" type="submit" data-confirm="Defer this learner? A learner can defer once.">Defer</button></form>
  <?php else: ?><p class="muted">Deferral needs a later cohort for this track that has not started.</p><?php endif; ?>
  <?php if (in_array($s['status'], ['invited', 'active'], true)): ?>
    <form method="post" action="/lead/enrollments/<?= $id ?>/withdraw" class="row"><?= csrf_field() ?>
      <label>Reason <input name="reason" required maxlength="300"></label><button class="btn ghost small" type="submit" data-confirm="Withdraw this seat? Records are kept.">Withdraw</button></form>
  <?php elseif ($s['status'] === 'withdrawn'): ?>
    <form method="post" action="/lead/enrollments/<?= $id ?>/reinstate"><?= csrf_field() ?><button class="btn small" type="submit">Restore the seat</button></form>
  <?php endif; ?>
</section>
<?php endif; ?>
