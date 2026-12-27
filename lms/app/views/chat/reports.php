<?php /** @var array $rows */ ?>
<section>
  <h1>Reported messages</h1>
  <p>Anyone in a cohort can report a message. Look at it in context, then remove it, mute the author, or dismiss the report.</p>
  <?php if (!$rows): ?><p class="muted">Nothing reported. 🎉</p><?php endif; ?>
  <?php foreach ($rows as $r): ?>
    <div class="panel">
      <p class="muted"><?= e($r['cohort_name']) ?> · #<?= e($r['channel_title']) ?> · <?= e(Lms\Time::dateTime($r['created_at'])) ?> · <?= (int) $r['reports'] ?> report<?= (int) $r['reports'] === 1 ? '' : 's' ?><?= $r['sample_reason'] ? ' · “' . e($r['sample_reason']) . '”' : '' ?></p>
      <p><strong><?= e($r['author']) ?>:</strong></p>
      <blockquote><?= $r['deleted_at'] ? '<span class="muted">Already removed.</span>' : Lms\Chat::render((string) $r['body']) ?></blockquote>
      <div class="actions">
        <a class="btn small ghost" href="/chat/<?= (int) $r['channel_id'] ?>#m<?= (int) $r['id'] ?>">See in context</a>
        <form method="post" action="/lead/chat/reports/<?= (int) $r['id'] ?>/resolve"><?= csrf_field() ?><button class="btn small ghost" type="submit">Dismiss report</button></form>
        <form method="post" action="/lead/chat/mute" class="row"><?= csrf_field() ?><input type="hidden" name="user_id" value="<?= (int) $r['user_id'] ?>"><input type="hidden" name="cohort_id" value="<?= (int) $r['cohort_id'] ?>">
          <select name="hours" aria-label="Mute for"><option value="24">Mute 24 hours</option><option value="168">Mute 7 days</option></select>
          <button class="btn small" type="submit" data-confirm="Mute this learner in the group channels? They can still message the team.">Mute</button></form>
        <?php if (!$r['deleted_at']): ?>
        <details class="inline"><summary>Remove message</summary>
          <form method="post" action="/chat/messages/<?= (int) $r['id'] ?>/delete" class="row"><?= csrf_field() ?><input type="hidden" name="return" value="/lead/chat/reports">
            <input name="reason" placeholder="Reason" required maxlength="200"><button class="btn small" type="submit">Remove</button></form></details>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
</section>
