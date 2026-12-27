<?php /** @var array $c @var array $rows @var bool $canApprove */ ?>
<section>
  <p class="muted"><a href="/lead/cohorts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></p>
  <h1>Graduation</h1>
  <p>Mark who attended, and read the capstones. Learners who miss a requirement are held back from certificates until the Education Lead decides.</p>
  <p class="actions"><a class="btn ghost small" href="/lead/cohorts/<?= (int) $c['id'] ?>/scores">Scores</a> <a class="btn ghost small" href="/lead/certificates?cohort=<?= (int) $c['id'] ?>">Certificates</a></p>
</section>
<section class="panel">
  <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/graduation"><?= csrf_field() ?>
  <table><thead><tr><th>Learner</th><th>Track</th><th>Capstone</th><th>Name on certificate</th><th>Attended</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td><?= e($r['full_name'] ?: $r['invite_email']) ?></td>
      <td><?= e($r['track_title']) ?></td>
      <td><?php if ($r['capstone_title']): ?><strong><?= e($r['capstone_title']) ?></strong> <a href="<?= e($r['slides_url']) ?>" rel="noopener noreferrer" target="_blank">slides</a><?= $r['feedback'] ? ' <span class="pill">feedback sent</span>' : '' ?><?php else: ?><span class="bad">not submitted</span><?php endif; ?></td>
      <td><?= e($r['certificate_name'] ?: '·') ?> <?= $r['certificate_name_confirmed_at'] ? '' : '<span class="muted">(not confirmed)</span>' ?></td>
      <td><input type="hidden" name="seen[<?= (int) $r['id'] ?>]" value="1"><label class="check"><input type="checkbox" name="present[<?= (int) $r['id'] ?>]" value="1"<?= (int) $r['graduation_attended'] === 1 ? ' checked' : '' ?>> present</label></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="5" class="muted">No active learners.</td></tr><?php endif; ?>
  </tbody></table>
  <p><button class="btn" type="submit">Save attendance</button></p>
  </form>
</section>
<?php foreach ($rows as $r): if (!$r['capstone_title']) { continue; } ?>
  <section class="panel">
    <h2><?= e($r['full_name'] ?: $r['invite_email']) ?>: <?= e($r['capstone_title']) ?></h2>
    <form method="post" action="/lead/capstones/<?= (int) $r['id'] ?>/review" class="stack"><?= csrf_field() ?>
      <label>Feedback for the learner <textarea name="feedback" rows="3" required maxlength="1500"><?= e($r['feedback'] ?? '') ?></textarea></label>
      <button class="btn small" type="submit">Send feedback</button>
    </form>
  </section>
<?php endforeach; ?>
