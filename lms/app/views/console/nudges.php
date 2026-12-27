<?php /** @var array $c @var array $rows */ ?>
<section class="narrow">
  <p class="muted"><a href="/lead/cohorts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></p>
  <h1>Nudge inactive learners</h1>
  <p>No visit and nothing completed since Monday. People who have signed in get a private chat message (also emailed); people who have not get their invitation again.</p>
  <?php if (!$rows): ?><p class="panel good-panel">Everyone has been active this week.</p><?php else: ?>
    <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/nudges" class="stack panel"><?= csrf_field() ?>
      <fieldset><legend>Send to</legend>
        <?php foreach ($rows as $s): ?>
          <label class="check"><input type="checkbox" name="enrolments[]" value="<?= (int) $s['id'] ?>" checked> <?= e($s['name']) ?> <span class="muted">· <?= e($s['track_title']) ?> · <?= $s['user_id'] === null ? 'never signed in' : 'quiet ' . (int) $s['days_quiet'] . ' day(s)' ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <label>Message <textarea name="message" rows="5" maxlength="1500"><?= e(Lms\Engagement::NUDGE_TEXT) ?></textarea></label>
      <p class="muted">{name} and {link} are filled in for each learner.</p>
      <button class="btn" type="submit" data-confirm="Send the nudge now?">Send nudge</button>
    </form>
  <?php endif; ?>
</section>
