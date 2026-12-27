<?php /** @var array $c @var array $hosts @var int $hostId @var array $suggestions @var array $tally @var array $questions @var array $learners @var array $attendance @var array $windows @var bool $canHost */
$id = (int) $c['id'];
$local = static fn(string $utc): string => Lms\Time::eat($utc)->format('Y-m-d\TH:i');
$hostName = static function (array $h): string { return (string) ($h['full_name'] ?: $h['email']); };
$status = $c['status'];
$hostSelect = static function () use ($hosts, $hostId, $hostName): string {
    $o = '';
    foreach ($hosts as $h) { $o .= '<option value="' . (int) $h['id'] . '"' . ((int) $h['id'] === $hostId ? ' selected' : '') . '>' . e($hostName($h)) . '</option>'; }
    return '<label>Host (Education Lead)<select name="host_id" required>' . $o . '</select></label>';
};
?>
<section>
  <p class="muted"><a href="/lead/catchups">All sessions</a> · <a href="/lead/cohorts/<?= (int) $c['cohort_id'] ?>"><?= e($c['cohort_name']) ?></a></p>
  <h1><?= e($c['title']) ?> <span class="pill"><?= e($status) ?></span></h1>
  <p class="muted">End of Week <?= (int) $c['target_week'] ?> · <?= $c['track_title'] ? e($c['track_title']) . ' only' : 'whole cohort' ?> · <?= count($learners) ?> learner<?= count($learners) === 1 ? '' : 's' ?> invited</p>
  <?php if ($c['starts_at']): ?><p><strong><?= e(Lms\Time::dateTime($c['starts_at'])) ?></strong> (Addis Ababa) · <?= (int) $c['duration_min'] ?> min · <a href="<?= e($c['meeting_url']) ?>" target="_blank" rel="noopener noreferrer">meeting link</a> · <a href="/catchups/<?= $id ?>/ics">calendar file</a></p><?php endif; ?>
</section>

<?php if (!$hosts): ?>
  <section class="panel warn"><p>No one has the Education Lead role yet, so a host cannot be chosen. Run <code>php cron/run.php grant-role EMAIL education_lead</code>.</p></section>
<?php endif; ?>

<?php if (in_array($status, ['planned', 'polling'], true) && $hosts): ?>
  <section class="panel">
    <h2>Let learners vote on a time</h2>
    <?php if (!$windows): ?><p class="warn-text">The Education Lead has not set any availability yet. <a href="/lead/availability">Open availability</a>.</p><?php endif; ?>
    <p>Offer 3 to 5 times inside the Education Lead's availability. Voting stays open for <?= Lms\Catchups::POLL_HOURS ?> hours.</p>
    <form method="post" action="/lead/catchups/<?= $id ?>/poll" class="stack"><?= csrf_field() ?>
      <?= $hostSelect() ?>
      <?php for ($i = 0; $i < 5; $i++): $sug = $suggestions[$i] ?? null; ?>
        <label>Time <?= $i + 1 ?> (Addis Ababa) <input type="datetime-local" name="slot[<?= $i ?>]" value="<?= $sug ? e($local(Lms\Calendar::toDb($sug))) : '' ?>"></label>
      <?php endfor; ?>
      <button class="btn" type="submit"><?= $status === 'polling' ? 'Replace the poll' : 'Open the poll' ?></button>
    </form>
  </section>
  <?php if ($status === 'polling'): ?>
    <section class="panel">
      <h2>Votes so far</h2>
      <p class="muted">Voting <?= $c['poll_closes_at'] && $c['poll_closes_at'] > Lms\Db::now() ? 'closes ' . e(Lms\Time::dateTime($c['poll_closes_at'])) : 'has closed' ?>. Best time first.</p>
      <table><thead><tr><th>Time</th><th>Yes</th><th>Maybe</th><th>No</th><th>No reply</th><th>By track (can come)</th><th></th></tr></thead><tbody>
      <?php foreach ($tally as $t): ?>
        <tr><td><?= e(Lms\Time::dateTime($t['starts_at'])) ?></td><td><?= (int) $t['yes'] ?></td><td><?= (int) $t['maybe'] ?></td><td><?= (int) $t['no'] ?></td><td><?= (int) $t['no_reply'] ?></td>
          <td><?php foreach ($t['tracks'] as $tr): ?><div><?= e($tr['title']) ?>: <?= (int) $tr['yes'] ?> yes<?= $tr['maybe'] ? ' + ' . (int) $tr['maybe'] . ' maybe' : '' ?> of <?= (int) $tr['total'] ?></div><?php endforeach; ?></td>
          <td><form method="post" action="/lead/catchups/<?= $id ?>/schedule" class="stack"><?= csrf_field() ?>
            <input type="hidden" name="starts_at" value="<?= e($local($t['starts_at'])) ?>"><input type="hidden" name="host_id" value="<?= (int) $hostId ?>">
            <input name="meeting_url" type="url" value="<?= e(Lms\Settings::get('meeting_link')) ?>" placeholder="https://meet.google.com/…" required aria-label="Meeting link">
            <button class="btn small" type="submit">Use this time</button></form></td></tr>
      <?php endforeach; ?></tbody></table>
    </section>
  <?php endif; ?>
<?php endif; ?>

<?php if (in_array($status, ['planned', 'polling', 'scheduled'], true) && $hosts): ?>
  <section class="panel">
    <h2><?= $status === 'scheduled' ? 'Move to another time' : 'Or set the time yourself' ?></h2>
    <?php if ($suggestions && $status !== 'scheduled'): ?><p class="muted">Times the Education Lead can do: <?= e(implode(' · ', array_map(static fn($t) => Lms\Time::eat(Lms\Calendar::toDb($t))->format('D j M H:i'), $suggestions))) ?></p><?php endif; ?>
    <form method="post" action="/lead/catchups/<?= $id ?>/schedule" class="stack"><?= csrf_field() ?>
      <?= $hostSelect() ?>
      <label>Start (Addis Ababa time) <input type="datetime-local" name="starts_at" value="<?= $c['starts_at'] ? e($local($c['starts_at'])) : (isset($suggestions[0]) ? e($local(Lms\Calendar::toDb($suggestions[0]))) : '') ?>" required></label>
      <label>Length in minutes <input type="number" name="duration" min="15" max="240" step="5" value="<?= (int) $c['duration_min'] ?>"></label>
      <label>Meeting link (Google Meet) <input type="url" name="meeting_url" value="<?= e($c['meeting_url'] ?: Lms\Settings::get('meeting_link')) ?>" placeholder="https://meet.google.com/…" required></label>
      <label>What will be covered (optional) <textarea name="agenda" rows="2" maxlength="2000"><?= e((string) ($c['agenda_md'] ?? '')) ?></textarea></label>
      <label class="check"><input type="checkbox" name="outside" value="1"> The Education Lead has agreed to a time outside their availability</label>
      <button class="btn" type="submit"><?= $status === 'scheduled' ? 'Move the session and tell everyone' : 'Schedule and tell everyone' ?></button>
    </form>
  </section>
<?php endif; ?>

<?php if ($status === 'scheduled' || $status === 'held'): ?>
  <section class="panel">
    <h2>Attendance, recording and notes</h2>
    <?php if ($status === 'scheduled' && $c['starts_at'] > Lms\Db::now()): ?><p class="muted">Available once the session has started.</p><?php else: ?>
    <form method="post" action="/lead/catchups/<?= $id ?>/finish" class="stack"><?= csrf_field() ?>
      <table><thead><tr><th>Learner</th><th>RSVP</th><th>Came</th></tr></thead><tbody>
      <?php foreach ($learners as $l): $a = $attendance[(int) $l['enrolment_id']] ?? null; ?>
        <tr><td><?= e($l['full_name'] ?: $l['invite_email']) ?></td><td><?= e(['going' => 'going', 'not_going' => 'not coming'][$a['rsvp'] ?? ''] ?? '·') ?></td>
          <td><input type="checkbox" name="attended[<?= (int) $l['enrolment_id'] ?>]" value="1" aria-label="Came: <?= e($l['full_name'] ?: $l['invite_email']) ?>"<?= $a && (int) $a['attended'] === 1 ? ' checked' : '' ?>></td></tr>
      <?php endforeach; ?></tbody></table>
      <label>Recording link <input type="url" name="recording_url" value="<?= e($c['recording_url']) ?>" placeholder="https://…"></label>
      <label>Notes for learners <textarea name="notes" rows="4" maxlength="4000"><?= e((string) ($c['notes_md'] ?? '')) ?></textarea></label>
      <button class="btn" type="submit"><?= $status === 'held' ? 'Save changes' : 'Mark as held' ?></button>
    </form>
    <?php endif; ?>
  </section>
<?php endif; ?>

<section class="panel">
  <h2>Agenda: questions from learners (<?= count($questions) ?>)</h2>
  <?php if (!$questions): ?><p class="muted">No questions yet.</p><?php endif; ?>
  <ul class="items big">
    <?php foreach ($questions as $q): ?>
      <li class="<?= (int) $q['answered'] === 1 ? 'done' : '' ?>"><span><?= e($q['body']) ?></span>
        <span class="muted"><?= e($q['author']) ?> · <?= (int) $q['upvotes'] ?> upvote<?= (int) $q['upvotes'] === 1 ? '' : 's' ?></span>
        <form method="post" action="/lead/catchups/questions/<?= (int) $q['id'] ?>/answered" class="inline"><?= csrf_field() ?><input type="hidden" name="return" value="/lead/catchups/<?= $id ?>">
          <button class="link" type="submit"><?= (int) $q['answered'] === 1 ? 'Reopen' : 'Mark answered' ?></button></form></li>
    <?php endforeach; ?>
  </ul>
</section>

<?php if (in_array($status, ['planned', 'polling', 'scheduled'], true)): ?>
  <section class="panel">
    <h2>Cancel this session</h2>
    <form method="post" action="/lead/catchups/<?= $id ?>/cancel" class="row"><?= csrf_field() ?>
      <input name="reason" placeholder="Reason (shown to learners)" maxlength="200">
      <button class="btn small ghost" type="submit" data-confirm="Cancel this session and tell the cohort?">Cancel session</button></form>
  </section>
<?php endif; ?>
