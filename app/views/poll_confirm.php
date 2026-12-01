<?php
/** @var array $poll @var array $plan @var string $sig */
// Both forms resend the organizer's typed edit, so either choice works without JavaScript.
$carry = '';
foreach ($_POST as $k => $v) {
    if (in_array($k, ['_csrf', 'confirm_sig', 'cancel'], true)) continue;
    foreach ((array)$v as $item) {
        if (!is_string($item)) continue;
        $carry .= '<input type="hidden" name="' . e(is_array($v) ? $k . '[]' : $k) . '" value="' . e($item) . '">';
    }
}
$final = (int)($poll['final_slot_id'] ?? 0);
$action = url('/polls/' . $poll['id'] . '/edit');
?>
<div class="page-head"><h1>Remove votes?</h1></div>

<div class="card stack">
  <p>You changed or removed times that people already voted on. Saving removes the votes on these times. Times you left alone keep their votes.</p>
  <ul class="activity">
    <?php foreach ($plan['drop'] as $s): $n = $plan['votes'][(int)$s['id']];
      if (!$n && (int)$s['id'] !== $final) continue; ?>
      <li>
        <span><?= e(slot_label($s, $poll['organizer_tz'])) ?><?= (int)$s['id'] === $final ? ' (final time)' : '' ?></span>
        <span class="muted"><?= $n ?> vote<?= $n === 1 ? '' : 's' ?></span>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php if ($plan['clears_final']): ?>
    <p><strong>The final time you picked is on this list, so it will be cleared.</strong></p>
  <?php endif; ?>
  <div class="form-actions">
    <form method="post" action="<?= e($action) ?>" class="inline">
      <?= csrf_field() ?><?= $carry ?>
      <input type="hidden" name="confirm_sig" value="<?= e($sig) ?>">
      <button type="submit" class="btn btn-danger">Save and remove votes</button>
    </form>
    <form method="post" action="<?= e($action) ?>" class="inline">
      <?= csrf_field() ?><?= $carry ?>
      <input type="hidden" name="cancel" value="1">
      <button type="submit" class="btn btn-ghost">Go back to editing</button>
    </form>
  </div>
</div>
