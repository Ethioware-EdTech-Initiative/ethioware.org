<?php /** @var array $seat @var string $faqHow @var string $faqKa @var string $faqAck */ ?>
<section class="narrow">
  <h1>Welcome to <?= e($seat['cohort_name']) ?></h1>
  <p class="lead">Two quick steps and you are ready for Week 1.</p>
  <?= $faqHow ?>
  <?php /* The help blocks below contain their own small forms, and HTML forms cannot be nested: so this form stays
           empty and the fields join it with form="onboard". */ ?>
  <form id="onboard" method="post" action="/onboarding">
    <?= csrf_field() ?>
    <input type="hidden" name="return" value="/onboarding">
  </form>
  <div class="stack">
    <fieldset>
      <legend>1. Join your Khan Academy class</legend>
      <?php if ($seat['track_slug']): $code = Lms\Cohorts::kaClassCode((int) $seat['cohort_id'], (int) $seat['track_id']); ?>
        <?php if ($code !== ''): ?><p><a class="btn small" href="https://www.khanacademy.org/join/<?= e($code) ?>" target="_blank" rel="noopener">Join the <?= e($seat['track_title']) ?> class</a></p>
        <?php else: ?><p class="muted">The class link will be in your welcome email.</p><?php endif; ?>
      <?php endif; ?>
      <label>Your name exactly as it shows in Khan Academy
        <input form="onboard" name="ka_display_name" required maxlength="150" value="<?= e($seat['ka_display_name'] ?: $seat['certificate_name']) ?>"></label>
      <label>Email you use to sign in to Khan Academy <span class="muted">(if different)</span>
        <input form="onboard" name="ka_login_email" type="email" maxlength="190" value="<?= e($seat['ka_login_email']) ?>"></label>
      <label class="check"><input form="onboard" type="checkbox" name="ka_joined" value="1" required> I have joined the class on Khan Academy</label>
      <?= $faqKa ?>
    </fieldset>
    <fieldset>
      <legend>2. The programme rules</legend>
      <label class="check"><input form="onboard" type="checkbox" name="ack" value="1" required> I understand that attending graduation is mandatory and that the programme is run in English.</label>
      <?= $faqAck ?>
    </fieldset>
    <p><button class="btn" form="onboard" type="submit">Start learning</button></p>
  </div>
</section>
