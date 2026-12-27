<?php /** @var array $c @var array $tracks @var array $recent */ ?>
<section>
  <p class="muted"><a href="/lead/cohorts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></p>
  <h1>Import Khan progress</h1>
  <p>Once a week, per track: in Khan Academy open the class, choose <strong>Reports → Assignments</strong>, download the CSV and upload it here. You will see a preview first; nothing changes until you press Apply.</p>
</section>
<section class="panel">
  <h2>Upload a report</h2>
  <?php if (!Lms\Auth::hasAnyRole(['program_lead', 'admin'])): ?>
    <p class="muted">Only the Program Lead can import. You can read past imports below.</p>
  <?php else: ?>
  <form method="post" action="/lead/cohorts/<?= (int) $c['id'] ?>/khan/import" enctype="multipart/form-data" class="stack"><?= csrf_field() ?>
    <label>Track
      <select name="track_id" required>
        <?php foreach ($tracks as $t): ?>
          <option value="<?= (int) $t['id'] ?>"><?= e($t['title']) ?><?= $t['last'] ? ' (last imported ' . e(Lms\Time::day($t['last'])) . ')' : ' (never imported)' ?></option>
        <?php endforeach; ?>
      </select></label>
    <label>Khan CSV file <input type="file" name="report" accept=".csv,text/csv" required></label>
    <button class="btn" type="submit">Upload and preview</button>
  </form>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>Recent imports</h2>
  <?php if (!$recent): ?><p class="muted">No imports yet.</p><?php else: ?>
  <table><thead><tr><th>Track</th><th>Uploaded</th><th>Learners matched</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($recent as $i): ?>
      <tr><td><?= e($i['track_title']) ?></td><td><?= e(Lms\Time::dateTime($i['created_at'])) ?></td>
        <td><?= (int) $i['students_matched'] ?> of <?= (int) $i['students_total'] ?></td><td><?= e($i['status']) ?></td>
        <td><a href="/lead/khan-imports/<?= (int) $i['id'] ?>">Open</a></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</section>
