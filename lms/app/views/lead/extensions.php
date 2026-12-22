<?php /** @var array $pending @var array $recent */ ?>
<section>
  <h1>Extensions</h1>
  <p class="muted">Every learner already has one automatic extension. These are requests for more, after they used it.</p>
</section>
<section class="panel">
  <h2>Waiting for you (<?= count($pending) ?>)</h2>
  <?php if (!$pending): ?><p>Nothing waiting.</p><?php endif; ?>
  <?php foreach ($pending as $r): ?>
    <article class="req">
      <p><strong><?= e($r['invite_email']) ?></strong> · <?= e($r['track_title']) ?> · <?= e($r['cohort_name']) ?><br>
        Week <?= (int) $r['week_no'] ?>, asks for <?= (int) $r['days_requested'] ?> day<?= (int) $r['days_requested'] === 1 ? '' : 's' ?>. Used the one-tap button: <?= $r['self_extension_used_at'] ? 'yes' : 'no' ?>.</p>
      <blockquote><?= e($r['reason']) ?></blockquote>
      <form method="post" action="/lead/extensions/<?= (int) $r['id'] ?>/decide" class="row"><?= csrf_field() ?>
        <label>Days <input name="days" type="number" min="1" max="14" value="<?= (int) $r['days_requested'] ?>"></label>
        <button class="btn small" name="decision" value="approve" type="submit">Approve</button>
        <button class="btn small ghost" name="decision" value="decline" type="submit">Decline</button>
      </form>
    </article>
  <?php endforeach; ?>
</section>
<?php if ($recent): ?>
<section class="panel">
  <h2>Recently decided</h2>
  <table><thead><tr><th>Learner</th><th>Cohort</th><th>Week</th><th>Days</th><th>Outcome</th></tr></thead><tbody>
  <?php foreach ($recent as $r): ?><tr><td><?= e($r['invite_email']) ?></td><td><?= e($r['cohort_name']) ?></td><td><?= (int) $r['week_no'] ?></td><td><?= (int) $r['days_requested'] ?></td><td><?= e($r['status']) ?><?= $r['source'] === 'self_service' ? ' (one-tap)' : '' ?></td></tr><?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>
