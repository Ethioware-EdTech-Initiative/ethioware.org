<?php /** @var array $rows @var array $tracks @var bool $canVerify */ ?>
<section>
  <h1>Payments</h1>
  <p class="muted">Hard rule: a seat can only be created from a verified payment.</p>
  <table><thead><tr><th>Learner</th><th>Tracks</th><th>Amount</th><th>Reference</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $p): ?>
    <tr><td><?= e($p['learner_name']) ?><div class="muted"><?= e($p['learner_email']) ?></div><?php if (!empty($p['notes'])): ?><div class="bad"><?= e($p['notes']) ?></div><?php endif; ?>
      <?php if (!empty($p['payer_name'])): ?><div class="muted">Paid by <?= e($p['payer_name']) ?></div><?php endif; ?></td><td><?= e($p['track_slugs']) ?></td>
      <td><?= $p['amount'] !== null ? e($p['amount'] . ' ' . $p['currency']) : '·' ?></td><td><?= e($p['transaction_ref']) ?></td><td><?= e($p['status']) ?></td>
      <td><?php if ($canVerify && in_array($p['status'], ['submitted', 'unmatched'], true)): ?>
        <?php if ($p['learner_email'] !== '' && $p['track_slugs'] !== ''): ?>
        <form method="post" action="/lead/payments/<?= (int) $p['id'] ?>/verify"><?= csrf_field() ?><button class="btn small" type="submit" data-confirm="Confirm you have checked this payment in the bank or payment records?">Verify</button></form><?php endif; ?>
        <details><summary>Correct</summary>
          <form method="post" action="/lead/payments/<?= (int) $p['id'] ?>/edit" class="stack"><?= csrf_field() ?>
            <label>Name <input name="name" required maxlength="150" value="<?= e($p['learner_name']) ?>"></label>
            <label>Email <input name="email" type="email" required maxlength="190" value="<?= e($p['learner_email']) ?>"></label>
            <fieldset><legend>Tracks</legend><?php $has = explode(',', (string) $p['track_slugs']); foreach ($tracks as $t): ?><label class="check"><input type="checkbox" name="tracks[]" value="<?= e($t['slug']) ?>"<?= in_array($t['slug'], $has, true) ? ' checked' : '' ?>> <?= e($t['title']) ?></label><?php endforeach; ?></fieldset>
            <label>Amount (USD) <input name="amount" inputmode="decimal" value="<?= e($p['amount'] ?? '') ?>"></label>
            <label>Discount % <input class="num" type="number" min="0" max="100" name="discount" value="<?= e($p['discount_pct'] ?? '') ?>"></label>
            <label>Notes <input name="notes" maxlength="500" value="<?= e($p['notes'] ?? '') ?>"></label>
            <button class="btn small" type="submit">Save</button></form></details><?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="muted">No payments recorded.</td></tr><?php endif; ?>
  </tbody></table>
</section>
<?php if (Lms\Auth::hasAnyRole(['operations', 'admin'])): ?>
<section class="panel">
  <h2>Import the payment form</h2>
  <p class="muted">In the form's response sheet choose File, Download, Comma-separated values, then upload it here. Rows already imported are skipped.</p>
  <form method="post" action="/lead/payments/import" enctype="multipart/form-data" class="row"><?= csrf_field() ?><input type="file" name="sheet" accept=".csv,text/csv" required aria-label="Payment form CSV"><button class="btn small" type="submit">Import</button></form>
</section>
<section class="panel">
  <h2>Record a payment</h2>
  <form method="post" action="/lead/payments" class="stack"><?= csrf_field() ?>
    <label>Learner name <input name="name" required maxlength="150"></label>
    <label>Learner email <input name="email" type="email" required maxlength="190"></label>
    <fieldset><legend>Paid for</legend><?php foreach ($tracks as $t): ?><label class="check"><input type="checkbox" name="tracks[]" value="<?= e($t['slug']) ?>"> <?= e($t['title']) ?></label><?php endforeach; ?></fieldset>
    <label>Amount (USD) <input name="amount" inputmode="decimal"></label>
    <label>Transaction reference <input name="transaction_ref" maxlength="120"></label>
    <button class="btn" type="submit">Record payment</button>
  </form>
</section>
<?php endif; ?>
