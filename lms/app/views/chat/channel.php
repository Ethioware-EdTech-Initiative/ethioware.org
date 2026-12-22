<?php /** @var array $channel @var array $channels @var array $messages @var array $pinned @var int $lastId @var string $now @var bool $staff @var ?array $replyTo @var ?array $editing @var ?int $olderBefore @var array $inbox */
$ret = '/chat/' . (int) $channel['id'];
?>
<div class="chat">
  <aside class="chat-side" aria-label="Channels">
    <?php $lastCohort = null; foreach ($channels as $c): ?>
      <?php if ($staff && $lastCohort !== $c['cohort_name']): $lastCohort = $c['cohort_name']; ?><h2 class="chat-cohort"><?= e($c['cohort_name']) ?></h2><?php endif; ?>
      <a href="/chat/<?= (int) $c['id'] ?>"<?= (int) $c['id'] === (int) $channel['id'] ? ' aria-current="page"' : '' ?>>
        <?= $c['kind'] === 'direct' ? e($c['title']) : '#' . e($c['title']) ?><?= (int) $c['unread'] > 0 ? ' <span class="badge" aria-label="' . (int) $c['unread'] . ' unread">' . (int) $c['unread'] . '</span>' : '' ?></a>
    <?php endforeach; ?>
    <?php if ($staff): ?><a href="/chat/inbox">Direct messages<?= $inbox > 0 ? ' <span class="badge">' . (int) $inbox . '</span>' : '' ?></a>
    <?php else: ?>
      <form method="post" action="/chat/direct" class="chat-dm"><?= csrf_field() ?><button class="btn ghost small" type="submit">Message the team privately</button></form>
    <?php endif; ?>
  </aside>
  <section class="chat-main" data-channel="<?= (int) $channel['id'] ?>" data-last="<?= (int) $lastId ?>" data-since="<?= e($now) ?>" data-csrf="<?= e(Lms\Auth::csrf()) ?>">
    <header>
      <h1><?= $channel['kind'] === 'direct' ? e($channel['title']) : '#' . e($channel['title']) ?></h1>
      <p class="muted"><?= e($channel['cohort_name']) ?> · <?= [
          'announcements' => 'News from the Ethioware team. Only staff post here.',
          'general' => 'Say hello and chat with your cohort.',
          'help' => 'Ask a question. The team marks answers, and good ones become Help-centre entries.',
          'track' => 'For learners of this track.',
          'staff' => 'Team only.',
          'direct' => 'Private between the learner and the Ethioware team.',
      ][$channel['kind']] ?? '' ?></p>
      <?php if ($channel['kind'] === 'help'): ?><p class="muted">Looking for an answer first? <a href="/help">Search the Help centre</a>.</p><?php endif; ?>
    </header>
    <?php if ($pinned): ?>
      <div class="pinned" aria-label="Pinned messages"><strong>Pinned</strong>
        <?php foreach ($pinned as $p): ?><div><b><?= e($p['name']) ?>:</b> <?= $p['html'] ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($olderBefore): ?><p><a href="<?= e($ret) ?>?before=<?= (int) $olderBefore ?>">Show earlier messages</a></p><?php endif; ?>
    <ol class="messages" id="messages" aria-live="polite">
      <?php foreach ($messages as $m): echo Lms\View::render('partials/chat_message', ['m' => $m, 'channel' => $channel, 'staff' => $staff, 'ret' => $ret]); endforeach; ?>
      <?php if (!$messages): ?><li class="muted empty">No messages yet. Be the first to say something.</li><?php endif; ?>
    </ol>
    <?php if ($channel['readonly']): ?>
      <p class="panel muted"><?= e($channel['readonly_reason']) ?></p>
    <?php else: ?>
      <form method="post" id="compose" class="compose" enctype="multipart/form-data" action="<?= $editing ? '/chat/messages/' . (int) $editing['id'] . '/edit' : $ret . '/send' ?>"><?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= e($ret) ?>">
        <?php if ($replyTo): ?><input type="hidden" name="reply_to" value="<?= (int) $replyTo['id'] ?>"><p class="muted">Replying to <?= e($replyTo['name']) ?> · <a href="<?= e($ret) ?>">cancel</a></p><?php endif; ?>
        <?php if ($editing): ?><p class="muted">Editing your message · <a href="<?= e($ret) ?>">cancel</a></p><?php endif; ?>
        <label>Message<textarea name="body" rows="3" maxlength="2000" data-required placeholder="Write a message. Be kind; the team can see everything here."><?= $editing ? e($editing['body']) : '' ?></textarea></label>
        <?php if (!$editing): ?><label class="attach">Attach an image or PDF <span class="muted">(up to 5 MB)</span><input type="file" name="attachment" accept="image/png,image/jpeg,image/webp,application/pdf"></label><?php endif; ?>
        <div class="row"><button class="btn" type="submit"><?= $editing ? 'Save change' : 'Send' ?></button><span class="muted" id="chat-status"></span></div>
      </form>
    <?php endif; ?>
  </section>
</div>
<script src="/assets/chat.js" defer></script>
