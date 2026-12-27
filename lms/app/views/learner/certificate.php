<?php /** @var array $seat @var ?array $cert @var string[] $why @var string $faq */ ?>
<section class="narrow">
  <h1>My certificate</h1>
  <?php if ($cert): ?>
    <p>Congratulations, <?= e($cert['name_on_certificate']) ?>. Your certificate of completion for <?= e($cert['track_title']) ?> was issued on <?= e(Lms\Time::day($cert['issued_on'] . ' 00:00:00')) ?>.</p>
    <p><img class="cert-img" src="/certificate/file/webp" alt="Your certificate of completion, code <?= e($cert['code']) ?>" width="1000" height="707"></p>
    <p class="actions">
      <a class="btn" href="/certificate/file/pdf">Download PDF</a>
      <a class="btn ghost" href="/certificate/file/webp">Download image</a>
    </p>
    <section class="panel">
      <h2>Share it</h2>
      <p>Anyone can check your certificate at <a href="/verify/<?= e($cert['code']) ?>">ethioware.org/<?= e($cert['code']) ?></a>. Your name, programme, training dates and issue date are shown there, and nothing else. The QR code on the certificate opens the same page.</p>
    </section>
  <?php else: ?>
    <section class="panel">
      <p>Your certificate is created after graduation, once the Education Lead has approved the final results. You will get a notification and an email when it is ready.</p>
      <?php if ($why): ?><p>Right now, something is missing:</p><ul><?php foreach ($why as $w): ?><li><?= e($w) ?></li><?php endforeach; ?></ul>
        <p class="muted">If you think this is a mistake, <a href="/chat">message the team</a> and we will look at it.</p><?php endif; ?>
    </section>
  <?php endif; ?>
  <?= $faq ?>
</section>
