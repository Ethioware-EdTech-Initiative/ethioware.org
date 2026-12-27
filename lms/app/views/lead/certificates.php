<?php /** @var array $cohorts @var ?array $c @var bool $canApprove @var ?array $finalRun @var ?array $el @var ?array $certs @var ?array $missing @var ?array $dates @var ?int $pending */
$counts = ['draft' => 0, 'approved' => 0, 'issued' => 0, 'revoked' => 0];
foreach (($certs ?? []) as $x) { $counts[$x['status']] = ($counts[$x['status']] ?? 0) + 1; }
?>
<section>
  <h1>Certificates</h1>
  <form method="get" action="/lead/certificates" class="actions">
    <label>Cohort <select name="cohort"><?php foreach ($cohorts as $o): ?><option value="<?= (int) $o['id'] ?>"<?= $c && (int) $c['id'] === (int) $o['id'] ? ' selected' : '' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></label>
    <button class="btn ghost small" type="submit">Show</button>
  </form>
</section>
<?php if ($c === null): ?>
  <section class="panel"><p>Certificates are prepared once a cohort reaches graduation.</p></section>
<?php else: $cid = (int) $c['id']; ?>
<section class="panel">
  <h2><?= e($c['name']) ?></h2>
  <p>Training: <?= e(Lms\Time::day($dates['start'] . ' 00:00:00')) ?> to <?= e(Lms\Time::day($dates['end'] . ' 00:00:00')) ?>.
     Final scores: <?= $finalRun ? '<strong class="good">approved</strong> (run #' . (int) $finalRun['id'] . ')' : '<strong class="bad">not approved yet</strong>: <a href="/lead/cohorts/' . $cid . '/scores">open scores</a>' ?>.
     Drafts <?= (int) $counts['draft'] ?> · approved <?= (int) $counts['approved'] ?> · issued <?= (int) $counts['issued'] ?><?= $counts['revoked'] ? ' · withdrawn ' . (int) $counts['revoked'] : '' ?>.</p>
  <?php if ($missing): ?>
    <p class="bad">Artwork missing, so drafts show placeholders and nothing can be approved: <?= e(implode(', ', $missing)) ?>. The Education Lead uploads them under <a href="/staff/certificates/templates">Admin, Certificates</a>.</p>
  <?php endif; ?>
  <div class="actions">
    <form method="post" action="/lead/certificates/prepare"><?= csrf_field() ?><input type="hidden" name="cohort" value="<?= $cid ?>"><button class="btn" type="submit">Prepare drafts</button></form>
    <?php if ((int) $pending > 0): ?><form method="post" action="/lead/certificates/render"><?= csrf_field() ?><input type="hidden" name="cohort" value="<?= $cid ?>"><button class="btn ghost" type="submit">Draw <?= (int) $pending ?> waiting</button></form><?php endif; ?>
    <?php if ($canApprove && $counts['draft'] > 0): ?>
      <form method="post" action="/lead/certificates/approve"><?= csrf_field() ?><input type="hidden" name="cohort" value="<?= $cid ?>"><button class="btn" type="submit" data-confirm="Approve every draft below? Final codes are assigned by rank and the certificates are issued to learners.">Approve all drafts</button></form>
    <?php elseif (!$canApprove): ?><span class="muted">Only the Education Lead approves.</span><?php endif; ?>
  </div>
</section>
<?php if ($el['blocked']): ?>
<section class="panel">
  <h2>Held back (<?= count($el['blocked']) ?>)</h2>
  <table><thead><tr><th>Learner</th><th>Track</th><th>Why</th><th></th></tr></thead><tbody>
  <?php foreach ($el['blocked'] as $b): ?>
    <tr><td><?= e($b['full_name']) ?></td><td><?= e($b['track_title']) ?></td><td><?= e(implode('; ', $b['reasons'])) ?></td>
      <td><?php if ($canApprove): ?><form method="post" action="/lead/certificates/exception" class="inline"><?= csrf_field() ?><input type="hidden" name="cohort" value="<?= $cid ?>"><input type="hidden" name="enrollment" value="<?= (int) $b['id'] ?>">
        <input name="reason" required maxlength="300" placeholder="Reason for the exception" aria-label="Reason for the exception"><button class="btn small ghost" type="submit">Allow</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>
<section class="panel">
  <h2>Certificates (<?= count($certs) ?>)</h2>
  <?php if (!$certs): ?><p class="muted">None yet. Prepare drafts once attendance, capstones and the final run are in.</p><?php endif; ?>
  <div class="cert-grid">
  <?php foreach ($certs as $x): ?>
    <figure class="cert-card">
      <a href="/lead/certificates/<?= e($x['code']) ?>/image" target="_blank" rel="noopener"><img loading="lazy" src="/lead/certificates/<?= e($x['code']) ?>/image" alt="Certificate <?= e($x['code']) ?> for <?= e($x['name_on_certificate']) ?>" width="400" height="283"></a>
      <figcaption>
        <strong><?= e($x['name_on_certificate']) ?></strong><br><code><?= e($x['code']) ?></code> · <span class="pill"><?= e($x['status']) ?></span>
        <?= (int) $x['used_placeholders'] ? '<br><span class="bad">placeholder artwork</span>' : '' ?>
        <?= $x['render_warnings'] ? '<br><span class="bad">' . e($x['render_warnings']) . '</span>' : '' ?>
        <?= $x['generated_at'] === null ? '<br><span class="muted">waiting to be drawn</span>' : '' ?>
        <?= !$x['certificate_name_confirmed_at'] ? '<br><span class="muted">name not confirmed by learner</span>' : '' ?>
        <?php if ($x['status'] === 'issued'): ?><br><span class="muted">checked <?= (int) $x['verify_count'] ?>×</span><?php endif; ?>
        <?php if ($x['status'] !== 'revoked'): ?>
        <form method="post" action="/lead/certificates/<?= e($x['code']) ?>/rename" class="inline"><?= csrf_field() ?><input type="hidden" name="cohort" value="<?= $cid ?>">
          <input name="name" required maxlength="120" value="<?= e($x['name_on_certificate']) ?>" aria-label="Name on <?= e($x['code']) ?>"><button class="btn small ghost" type="submit">Fix name</button></form>
        <?php endif; ?>
        <?php if ($canApprove && $x['status'] === 'issued'): ?>
        <form method="post" action="/lead/certificates/<?= e($x['code']) ?>/revoke" class="inline"><?= csrf_field() ?><input type="hidden" name="cohort" value="<?= $cid ?>">
          <input name="reason" required maxlength="300" placeholder="Reason to withdraw" aria-label="Reason to withdraw <?= e($x['code']) ?>"><button class="btn small ghost" type="submit" data-confirm="Withdraw this certificate? The verification page will say so.">Withdraw</button></form>
        <?php endif; ?>
      </figcaption>
    </figure>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
