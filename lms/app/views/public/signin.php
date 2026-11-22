<?php /** @var string $kind @var ?array $clerk @var bool $out */ ?>
<section class="narrow center">
  <h1><?= $kind === 'staff' ? 'Staff sign in' : 'Sign in' ?></h1>
  <?php if ($clerk === null): ?>
    <p class="flash err">Sign-in is not set up on this server yet. An administrator needs to add the Clerk keys to the configuration.</p>
  <?php else: ?>
    <p><?= $kind === 'staff' ? 'Use your Ethioware staff account.' : 'Use the email address you registered with.' ?></p>
    <div id="signin-root" data-pk="<?= e($clerk['pk']) ?>" data-src="<?= e($clerk['script_url']) ?>" data-ui="<?= e($clerk['ui_url']) ?>" data-kind="<?= e($kind) ?>" data-out="<?= $out ? '1' : '0' ?>">
      <div id="clerk-mount"></div>
      <p id="signin-msg" class="muted" role="status">Loading sign-in…</p>
    </div>
    <script src="/assets/signin.js?v=2" defer></script>
  <?php endif; ?>
  <p class="muted"><a href="/help/ka-cant-sign-in">Trouble signing in?</a></p>
</section>
