<?php /** @var array $c @var array $slots @var array $myVotes @var bool $pollOpen @var array $questions @var string $rsvp @var string $host @var string $faq */
$id = (int) $c['id'];
$ends = $c['starts_at'] ? Lms\Calendar::fromDb((string) $c['starts_at'])->modify('+' . (int) $c['duration_min'] . ' minutes') : null;
?>
<section>
  <p class="muted"><a href="/catchups">All catch-up sessions</a></p>
  <h1><?= e($c['title']) ?></h1>
  <p class="muted">End of Week <?= (int) $c['target_week'] ?> · <?= e($c['cohort_name']) ?><?= $c['track_title'] ? ' · ' . e($c['track_title']) . ' only' : '' ?></p>
</section>

<?php if ($c['status'] === 'cancelled'): ?>
  <section class="panel warn"><h2>This session was cancelled</h2><p>A new time will be announced in #announcements.</p></section>

<?php elseif ($c['status'] === 'planned'): ?>
  <section class="panel"><h2>Time to be announced</h2>
    <p>The team will either set a time or ask you to vote. You will be told in #announcements and by email. You can already add questions below.</p></section>

<?php elseif ($c['status'] === 'polling'): ?>
  <section class="panel"><h2>Which times work for you?</h2>
    <p>Tick yes, maybe or no for every time that is offered. <?= $pollOpen ? 'Voting closes <strong>' . e(Lms\Time::dateTime((string) $c['poll_closes_at'])) . '</strong> (Addis Ababa time). You can change your answers until then.' : '<strong>Voting has closed.</strong> The team will announce the time soon.' ?></p>
    <form method="post" action="/catchups/<?= $id ?>/vote"><?= csrf_field() ?>
      <table><thead><tr><th>Time (Addis Ababa)</th><th>Your answer</th></tr></thead><tbody>
      <?php usort($slots, static fn($a, $b) => $a['starts_at'] <=> $b['starts_at']); ?>
      <?php foreach ($slots as $s): $mine = $myVotes[$s['id']] ?? ''; ?>
        <tr><th scope="row"><?= e(Lms\Time::dateTime($s['starts_at'])) ?></th>
          <td><?php foreach (['yes' => 'Yes', 'maybe' => 'Maybe', 'no' => 'No'] as $v => $lbl): ?>
            <label class="check"><input type="radio" name="vote[<?= (int) $s['id'] ?>]" value="<?= $v ?>"<?= $mine === $v ? ' checked' : '' ?><?= $pollOpen ? '' : ' disabled' ?>> <?= $lbl ?></label>
          <?php endforeach; ?></td></tr>
      <?php endforeach; ?></tbody></table>
      <?php if ($pollOpen): ?><p><button class="btn" type="submit">Save my answers</button></p><?php endif; ?>
    </form>
  </section>

<?php elseif ($c['status'] === 'scheduled'): ?>
  <section class="panel">
    <h2><?= e(Lms\Time::dateTime((string) $c['starts_at'])) ?> to <?= e($ends->setTimezone(Lms\Calendar::eat())->format('H:i')) ?></h2>
    <p class="muted">Addis Ababa time · <?= e(Lms\Time::countdown((string) $c['starts_at'])) ?><?= $host !== '' ? ' · hosted by ' . e($host) : '' ?></p>
    <div class="actions">
      <a class="btn" href="<?= e($c['meeting_url']) ?>" target="_blank" rel="noopener noreferrer">Join the session</a>
      <a class="btn ghost" href="/catchups/<?= $id ?>/ics">Add to my calendar</a>
    </div>
    <?php if ($c['agenda_md']): ?><p><?= nl2br(e($c['agenda_md'])) ?></p><?php endif; ?>
    <form method="post" action="/catchups/<?= $id ?>/rsvp" class="row"><?= csrf_field() ?>
      <span>Will you come?</span>
      <button class="btn small<?= $rsvp === 'going' ? '' : ' ghost' ?>" name="answer" value="going" type="submit">Yes, I will be there</button>
      <button class="btn small<?= $rsvp === 'not_going' ? '' : ' ghost' ?>" name="answer" value="not_going" type="submit">I cannot come</button>
    </form>
    <p class="muted">If you cannot come, send your questions below. The recording will be posted here afterwards.</p>
  </section>

<?php elseif ($c['status'] === 'held'): ?>
  <section class="panel"><h2>This session has taken place</h2>
    <?php if ($c['recording_url']): ?><p><a class="btn" href="<?= e($c['recording_url']) ?>" target="_blank" rel="noopener noreferrer">Watch the recording</a></p><?php else: ?><p>The recording will be posted here soon.</p><?php endif; ?>
    <?php if ($c['notes_md']): ?><h3>Notes</h3><p><?= nl2br(e($c['notes_md'])) ?></p><?php endif; ?>
  </section>
<?php endif; ?>

<section class="panel" id="questions">
  <h2>Questions for the session</h2>
  <?php if (!in_array($c['status'], ['held', 'cancelled'], true)): ?>
    <form method="post" action="/catchups/<?= $id ?>/ask" class="stack"><?= csrf_field() ?>
      <label>Ask something you want covered <textarea name="question" rows="2" maxlength="600" required></textarea></label>
      <button class="btn small" type="submit">Add my question</button>
    </form>
  <?php endif; ?>
  <?php if (!$questions): ?><p class="muted">No questions yet.</p><?php endif; ?>
  <ul class="items big">
    <?php foreach ($questions as $q): ?>
      <li class="<?= (int) $q['answered'] === 1 ? 'done' : '' ?>"><span><?= e($q['body']) ?></span>
        <span class="muted"><?= e($q['author']) ?> · <?= (int) $q['upvotes'] ?> vote<?= (int) $q['upvotes'] === 1 ? '' : 's' ?><?= (int) $q['answered'] === 1 ? ' · answered' : '' ?></span>
        <?php if (!$q['mine'] && !$q['voted'] && !in_array($c['status'], ['held', 'cancelled'], true)): ?>
          <form method="post" action="/catchups/questions/<?= (int) $q['id'] ?>/upvote" class="inline"><?= csrf_field() ?><button class="link" type="submit">Me too (+1)</button></form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?= $faq ?>
