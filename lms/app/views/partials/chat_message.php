<?php /** @var array $m shaped message @var array $channel @var bool $staff viewer is staff @var string $ret return path */
$id = (int) $m['id'];
$act = static fn(string $name): string => '/chat/messages/' . $id . '/' . $name;
?>
<li class="msg<?= $m['mine'] ? ' mine' : '' ?><?= $m['is_staff'] ? ' team' : '' ?><?= $m['deleted'] ? ' gone' : '' ?>" id="m<?= $id ?>" data-id="<?= $id ?>">
  <div class="msg-head">
    <strong><?= e($m['name']) ?></strong><?= $m['is_staff'] ? ' <span class="pill">Ethioware team</span>' : '' ?>
    <time datetime="<?= e(str_replace(' ', 'T', $m['created_at'])) ?>Z"><?= e(Lms\Time::dateTime($m['created_at'])) ?></time>
    <?= $m['edited'] && !$m['deleted'] ? '<span class="muted">(edited)</span>' : '' ?>
    <?= $m['pinned'] ? '<span class="pill soft">pinned</span>' : '' ?>
    <?= $m['answered'] ? '<span class="pill">answered</span>' : '' ?>
  </div>
  <?php if ($m['deleted']): ?>
    <div class="msg-body muted">Message removed.</div>
  <?php else: ?>
    <?php if ($m['reply']): ?><div class="msg-reply">↩ <?= e($m['reply']['name']) ?>: <?= e($m['reply']['excerpt']) ?></div><?php endif; ?>
    <div class="msg-body"><?= $m['html'] ?></div>
    <?php if (!empty($m['file'])): $f = $m['file']; ?>
      <div class="msg-file"><a href="/chat/files/<?= e($f['id']) ?>"<?= str_starts_with($f['mime'], 'image/') ? ' target="_blank" rel="noopener"' : '' ?>>
        <?php if (str_starts_with($f['mime'], 'image/') && empty(Lms\Auth::user()['low_data_mode'])): ?><img src="/chat/files/<?= e($f['id']) ?>" alt="<?= e($f['filename']) ?>" loading="lazy"><?php else: ?><?= e($f['filename']) ?> (<?= max(1, (int) round($f['bytes'] / 1000)) ?> KB)<?php endif; ?></a></div>
    <?php endif; ?>
    <div class="msg-actions">
      <?php if (!$channel['readonly']): ?><a href="<?= e($ret) ?>?reply=<?= $id ?>#compose">Reply</a><?php endif; ?>
      <?php if ($m['can_edit'] && !$channel['readonly']): ?><a href="<?= e($ret) ?>?edit=<?= $id ?>#compose">Edit</a><?php endif; ?>
      <?php if (!$m['mine']): ?>
        <form method="post" action="<?= $act('report') ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="return" value="<?= e($ret) ?>">
          <button class="link" type="submit" data-confirm="Report this message to the Ethioware team?">Report</button></form>
      <?php endif; ?>
      <?php if ($m['can_delete'] && !$channel['readonly']): ?>
        <?php if ($staff && !$m['mine']): ?>
          <details class="inline"><summary>Remove</summary>
            <form method="post" action="<?= $act('delete') ?>" class="row"><?= csrf_field() ?><input type="hidden" name="return" value="<?= e($ret) ?>">
              <input name="reason" placeholder="Reason (kept in the audit log)" required maxlength="200"><button class="btn small" type="submit">Remove message</button></form></details>
        <?php else: ?>
          <form method="post" action="<?= $act('delete') ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="return" value="<?= e($ret) ?>">
            <button class="link" type="submit" data-confirm="Delete this message?">Delete</button></form>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($staff && !$channel['readonly']): ?>
        <form method="post" action="<?= $act($m['pinned'] ? 'unpin' : 'pin') ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="return" value="<?= e($ret) ?>">
          <button class="link" type="submit"><?= $m['pinned'] ? 'Unpin' : 'Pin' ?></button></form>
        <?php if ($channel['kind'] === 'help'): ?>
          <form method="post" action="<?= $act('answered') ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="return" value="<?= e($ret) ?>">
            <button class="link" type="submit"><?= $m['answered'] ? 'Reopen' : 'Mark answered' ?></button></form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</li>
