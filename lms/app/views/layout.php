<?php /** @var string $content @var string $title @var string $active @var ?array $user @var string $csrf @var array $flash */
$isStaff = $user && !empty($user['roles']);
$chatUnread = 0;
$canChat = false;
$noteUnread = 0;
$banner = '';
$on = static fn(string $m): bool => Lms\Config::feature($m);
try { // the layout also frames error pages, so a database problem must not break it
    $banner = Lms\Settings::get('status_banner');
    if ($user) {
        $canChat = Lms\Chat::isStaff((int) $user['id']) || empty($user['roles']);
        $chatUnread = $canChat && $on('chat') ? Lms\Chat::unreadTotal((int) $user['id']) : 0;
        $noteUnread = (int) Lms\Db::val('SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND read_at IS NULL', [$user['id']]);
    }
} catch (\Throwable $e) {
    error_log('lms layout: ' . $e->getMessage());
}
$link = static fn(string $href, string $label, string $key): string => '<a href="' . $href . '"' . ($active === $key ? ' aria-current="page"' : '') . '>' . $label . '</a>';
$chatLink = '<a href="/chat"' . ($active === 'chat' ? ' aria-current="page"' : '') . '>Chat <span class="badge" data-chat-badge' . ($chatUnread > 0 ? '' : ' hidden') . '>' . ($chatUnread > 0 ? $chatUnread : '') . '</span></a>';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · Ethioware Learning</title>
<meta name="theme-color" content="#104793">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="icon" href="/assets/icon-192.png">
<link rel="stylesheet" href="/assets/app.css?v=3">
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<header class="top">
  <div class="wrap bar">
    <a class="brand" href="/">Ethioware <span>Learning</span></a>
    <nav aria-label="Main">
      <?php if ($isStaff): ?>
        <?= $link('/lead', 'Today', 'today') ?>
        <?= $link('/lead/cohorts', 'Cohorts', 'cohorts') ?>
        <?= $link('/lead/help', 'Inbox', 'helpdesk') ?>
        <?= $link('/lead/extensions', 'Extensions', 'extensions') ?>
        <?= Lms\Auth::hasAnyRole(['operations', 'education_lead', 'admin']) ? $link('/lead/payments', 'Payments', 'payments') : '' ?>
        <?php if (Lms\Auth::hasAnyRole(['program_lead', 'education_lead', 'admin'])): ?>
          <?= $link('/lead/letters', 'Letters', 'letters') ?>
          <?= $on('certificates') ? $link('/lead/certificates', 'Certificates', 'certificates') : '' ?>
        <?php endif; ?>
        <?php if ($canChat): ?>
          <?= $link('/lead/experts', 'Experts', 'experts') ?>
          <?= $on('catchups') ? $link('/lead/catchups', 'Catch-ups', 'catchups') : '' ?>
          <?= $on('chat') ? $chatLink : '' ?>
        <?php endif; ?>
        <?= $link('/staff', 'Admin', 'staff') ?>
      <?php elseif ($user): ?>
        <?= $link('/dashboard', 'Dashboard', 'dashboard') ?>
        <?= $link('/progress', 'My progress', 'progress') ?>
        <?= $link('/khan', 'Khan', 'khan') ?>
        <?= $link('/experts', 'Experts', 'experts') ?>
        <?= $on('catchups') ? $link('/catchups', 'Catch-ups', 'catchups') : '' ?>
        <?= $on('chat') ? $chatLink : '' ?>
        <?= $link('/graduation', 'Graduation', 'graduation') ?>
      <?php else: ?>
        <a href="/">Courses</a>
      <?php endif; ?>
      <?= $link('/help', 'Help', 'help') ?>
    </nav>
    <div class="who">
      <?php if ($user): ?>
        <a href="/notifications"<?= $active === 'notifications' ? ' aria-current="page"' : '' ?>>Alerts<?= $noteUnread > 0 ? ' <span class="badge">' . $noteUnread . '</span>' : '' ?></a>
        <a href="/settings"<?= $active === 'settings' ? ' aria-current="page"' : '' ?>>Settings</a>
        <form method="post" action="/logout"><?= csrf_field() ?><button class="link" type="submit">Sign out</button></form>
      <?php else: ?>
        <a class="btn small" href="/signin">Sign in</a>
      <?php endif; ?>
    </div>
  </div>
</header>
<?php if ($banner !== ''): ?><div class="banner" role="status"><div class="wrap"><?= e($banner) ?></div></div><?php endif; ?>
<main id="main" class="wrap">
  <?php foreach ($flash as $f): ?>
    <div class="flash <?= $f['type'] === 'error' ? 'err' : 'ok' ?>" role="<?= $f['type'] === 'error' ? 'alert' : 'status' ?>"><?= e($f['text']) ?></div>
  <?php endforeach; ?>
  <?= $content ?>
</main>
<footer class="foot">
  <div class="wrap foot-main">
    <div class="foot-identity">
      <a class="foot-brand" href="https://ethioware.org/">
        <img src="/assets/footer-logo.png" width="64" height="64" loading="lazy" alt="">
        Ethioware
      </a>
      <nav class="foot-social" aria-label="Ethioware social media">
        <a href="https://www.linkedin.com/company/ethioware">LinkedIn</a>
        <a href="https://facebook.com/ethiowareEI">Facebook</a>
        <a href="https://instagram.com/ethioware_">Instagram</a>
        <a href="https://twitter.com/ethioware">X</a>
        <a href="https://youtube.com/@ethioware">YouTube</a>
        <a href="https://t.me/ethioware">Telegram</a>
      </nav>
    </div>
    <nav class="foot-links" aria-label="Footer">
      <ul>
        <li><a href="/">Courses</a></li>
        <li><a href="/help">Help centre</a></li>
        <li><a href="https://ethioware.org/privacy">Privacy</a></li>
      </ul>
      <ul>
        <li><a href="https://ethioware.org/#about">About us</a></li>
        <li><a href="https://ethioware.org/#mission">Mission</a></li>
        <li><a href="https://ethioware.org/#approach">Approach</a></li>
      </ul>
      <ul>
        <li><a href="https://ethioware.org/#articles">Publications</a></li>
        <li><a href="https://www.youtube.com/@ethioware">Interviews</a></li>
      </ul>
      <ul>
        <li><a href="https://ethioware.org/#contact">Contact us</a></li>
        <li><a href="mailto:info@ethioware.org">Send us a message</a></li>
      </ul>
    </nav>
  </div>
  <p class="foot-copy">© <?= gmdate('Y') ?> Ethioware EdTech Initiative. All rights reserved.</p>
</footer>
<?php if ($user && !$isStaff && $on('assistant') && $active !== 'chat'): // the chat page has its own message box there ?>
<div id="assistant" data-csrf="<?= e($csrf) ?>" data-ai="<?= Lms\Assistant::usesAi() ? '1' : '' ?>"></div>
<script src="/assets/assistant.js" defer></script>
<?php endif; ?>
<script src="/assets/app.js" defer></script>
</body>
</html>
