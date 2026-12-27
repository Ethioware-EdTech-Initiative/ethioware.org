<?php /** @var ?array $c @var string $code */ ?>
<section class="narrow verify">
<?php if ($c === null): ?>
  <h1>We could not find that certificate</h1>
  <p>No issued Ethioware certificate matches <code><?= e($code) ?></code>. Check the code for typing mistakes: it starts with letters and is followed by digits. If you believe this is an error, write to <a href="mailto:info@ethioware.org">info@ethioware.org</a> with the code.</p>
<?php elseif ($c['status'] === 'revoked'): ?>
  <h1 class="bad">This certificate has been withdrawn</h1>
  <p>Certificate <code><?= e($c['code']) ?></code> was issued by Ethioware EdTech Initiative and later withdrawn. It should not be relied on.</p>
<?php else: ?>
  <h1 class="good">Certificate verified</h1>
  <p>Ethioware EdTech Initiative issued this certificate.</p>
  <dl class="facts">
    <dt>Certificate code</dt><dd><code><?= e($c['code']) ?></code></dd>
    <dt>Awarded to</dt><dd><?= e($c['name_on_certificate']) ?></dd>
    <dt>Programme</dt><dd><?= e($c['track_title']) ?> pre-training</dd>
    <dt>Training period</dt><dd><?= e(Lms\Time::day($c['training_start'] . ' 00:00:00')) ?> to <?= e(Lms\Time::day($c['training_end'] . ' 00:00:00')) ?></dd>
    <dt>Issued on</dt><dd><?= e(Lms\Time::day($c['issued_on'] . ' 00:00:00')) ?></dd>
  </dl>
  <p><img class="cert-img" src="/verify/<?= e($c['code']) ?>/image" alt="The certificate with code <?= e($c['code']) ?>" width="1000" height="707"></p>
  <?php if (!empty($c['pdf_sha256'])): ?>
  <section class="panel" id="pdfcheck" data-sha="<?= e($c['pdf_sha256']) ?>">
    <h2>Check a PDF you were sent</h2>
    <p>Choose the PDF file you received. Your browser compares it with the original; the file never leaves your device.</p>
    <input type="file" id="pdffile" accept="application/pdf,.pdf" aria-label="PDF file to check">
    <p id="pdfresult" role="status" aria-live="polite"></p>
  </section>
  <script src="/assets/verify.js" defer></script>
  <?php endif; ?>
<?php endif; ?>
</section>
