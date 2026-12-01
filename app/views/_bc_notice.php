<?php /** @var ?array $bcNotice @var string $back */
if (empty($bcNotice)) return; ?>
<section class="card stack" aria-labelledby="bc-notice-h">
  <h2 id="bc-notice-h">BC now has its own time zone</h2>
  <p>British Columbia stopped changing its clocks in 2026. The items below use Los Angeles time, which still changes its clocks,
    so from November to March they show times one hour off for BC. If an item is meant for BC, open it and pick
    <strong><?= e(tz_label(BC_TZ)) ?></strong>.</p>
  <ul class="activity">
    <?php foreach ($bcNotice['polls'] as $p): ?>
      <li><span>Poll: <?= e($p['title']) ?></span><a href="<?= url('/polls/' . $p['id'] . '/edit') ?>">Edit</a></li>
    <?php endforeach; ?>
    <?php foreach ($bcNotice['pages'] as $p): ?>
      <li><span>Booking page: <?= e($p['title']) ?></span><a href="<?= url('/booking/' . $p['id'] . '/edit') ?>">Edit</a></li>
    <?php endforeach; ?>
    <?php if ($bcNotice['setting']): ?>
      <li><span>Default time zone for new polls and booking pages</span><a href="<?= url('/settings') ?>">Settings</a></li>
    <?php endif; ?>
  </ul>
  <form method="post" action="<?= url('/notice/bc/dismiss') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="back" value="<?= e($back) ?>">
    <button type="submit" class="btn btn-ghost btn-sm">Dismiss</button>
  </form>
</section>
