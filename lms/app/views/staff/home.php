<?php /** @var array $mail @var string $mailMode @var ?string $lastRun @var array $errors */ ?>
<h1>Administration</h1>
<section class="panel">
  <ul class="items">
    <?php $has = static fn(string ...$roles): bool => Lms\Auth::hasAnyRole($roles); ?>
    <?php if ($has('admin')): ?><li><a href="/staff/users">Staff and roles</a></li><?php endif; ?>
    <?php if ($has('program_lead', 'education_lead', 'admin')): ?><li><a href="/staff/curriculum">Curriculum approval</a></li><?php endif; ?>
    <?php if ($has('education_lead', 'admin') && Lms\Config::feature('certificates')): ?><li><a href="/staff/certificates/templates">Certificate wording, artwork and older certificates</a></li><?php endif; ?>
    <?php if ($has('program_lead', 'education_lead', 'admin')): ?><li><a href="/staff/settings">Settings and notice banner</a></li><?php endif; ?>
    <li><a href="/staff/analytics">Numbers</a></li>
    <?php if ($has('education_lead', 'admin')): ?><li><a href="/staff/audit">Audit log</a></li><?php endif; ?>
    <li><a href="/lead/faq">Help centre entries</a></li>
  </ul>
</section>
<section class="panel<?= $mailMode === 'off' || $mail['failed'] || !$lastRun || strtotime($lastRun . ' UTC') < time() - 900 ? ' warn' : '' ?>">
  <h2>Health</h2>
  <p>Email: <?= $mailMode === 'off' ? '<strong class="bad">not configured</strong>' : e($mailMode) ?> · waiting <?= (int) $mail['waiting'] ?> · failed <?= (int) $mail['failed'] ?></p>
  <p>Scheduled jobs last ran: <?= $lastRun ? e(Lms\Time::dateTime($lastRun)) : '<strong class="bad">never (set up the cron job)</strong>' ?></p>
  <?php if ($errors): ?><ul><?php foreach ($errors as $x): ?><li class="bad"><?= e($x['job'] . ': ' . $x['result']) ?></li><?php endforeach; ?></ul><?php endif; ?>
</section>
