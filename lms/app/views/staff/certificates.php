<?php /** @var array $art @var array $fonts @var array $templates */ ?>
<p class="muted"><a href="/staff">Administration</a></p>
<h1>Certificates</h1>
<section class="panel">
  <h2>Artwork</h2>
  <p class="muted">A certificate drawn with a missing image is marked SAMPLE and cannot be issued.</p>
  <?php foreach ($art as $name => $have): ?>
    <form method="post" action="/staff/certificates/assets" enctype="multipart/form-data" class="row"><?= csrf_field() ?>
      <input type="hidden" name="slot" value="<?= e($name) ?>">
      <label><?= e($name) ?> <?= $have ? '<span class="pill">uploaded</span>' : '<span class="pill soft">missing</span>' ?> <input type="file" name="file" required accept="image/png,image/jpeg,image/webp"></label>
      <button class="btn small" type="submit">Upload</button></form>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>Fonts (optional)</h2>
  <p class="muted">Without these, close substitutes are used.</p>
  <?php foreach ($fonts as $name => $have): ?>
    <form method="post" action="/staff/certificates/assets" enctype="multipart/form-data" class="row"><?= csrf_field() ?>
      <input type="hidden" name="slot" value="font:<?= e($name) ?>">
      <label><?= e($name) ?> <?= $have ? '<span class="pill">uploaded</span>' : '' ?> <input type="file" name="file" required accept=".ttf,.otf"></label>
      <button class="btn small" type="submit">Upload</button></form>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>Wording</h2>
  <?php foreach ($templates as $t): ?>
    <details><summary><?= e($t['title']) ?> · version <?= e($t['version']) ?> <?= (int) $t['is_active'] ? '(in use)' : '(not approved)' ?></summary>
      <p><?= nl2br(e($t['body_en'])) ?></p><p lang="fr"><?= nl2br(e($t['body_fr'])) ?></p>
      <?php if (!(int) $t['is_active']): ?><form method="post" action="/staff/certificates/templates/<?= (int) $t['id'] ?>/approve"><?= csrf_field() ?><button class="btn small" type="submit" data-confirm="Approve this wording for certificates?">Approve wording</button></form><?php endif; ?>
    </details>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>Certificates issued before the LMS</h2>
  <p class="muted">CSV with the columns code, name, start, end (YYYY-MM-DD). They then show on /verify and can be revoked. Do not upload this file anywhere else.</p>
  <form method="post" action="/staff/certificates/legacy" enctype="multipart/form-data" class="row"><?= csrf_field() ?><input type="file" name="file" accept=".csv,text/csv" required aria-label="CSV of older certificates"><button class="btn small" type="submit">Load</button></form>
</section>
