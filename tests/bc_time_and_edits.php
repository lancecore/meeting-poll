<?php
declare(strict_types=1);
/* BC time zone, safe poll edits, and the BC notice. Included by tests/run.php, which defines ok() and the fixtures used here. */

// ================= BC time zone (UTC-7 all year from 2026-03-08) =================
// This CLI's tz data predates the change, so these pass only through the BC rule.
$bc = BC_TZ;
$la = 'America/Los_Angeles';
ok(gmdate('H:i', (int)local_to_utc('2027-01-15 09:00', $bc)) === '16:00', 'BC winter 2027: 9:00 AM is 16:00 UTC');
ok(tz_local((int)local_to_utc('2027-01-15 09:00', $bc), $bc)->format('H:i T') === '09:00 MST', 'BC winter 2027 shows back as 9:00 MST');
ok(tz_local($epoch('2027-01-15 16:00', 'UTC'), $bc)->getOffset() === -25200, 'BC offset is UTC-7 after the change');
ok(gmdate('H:i', (int)local_to_utc('2026-01-15 09:00', $bc)) === '17:00', 'BC before the change: January 2026 9:00 AM is 17:00 UTC');
ok(tz_local($epoch('2026-01-15 17:00', 'UTC'), $bc)->format('H:i') === '09:00', 'BC before the change displays as it did');
ok(local_to_utc('2027-01-15 09:00', $la) - local_to_utc('2027-01-15 09:00', $bc) === 3600, 'Los Angeles is one hour behind BC in winter');
ok(gmdate('H:i', (int)local_to_utc('2027-01-15 09:00', $la)) === '17:00', 'Los Angeles keeps changing clocks (winter 17:00 UTC)');
ok(local_to_utc('2026-07-15 09:00', $la) === local_to_utc('2026-07-15 09:00', $bc), 'BC and Los Angeles agree in summer 2026');
$offsets = [];
for ($t = BC_FIXED_FROM; $t < $epoch('2028-01-01 00:00', 'UTC'); $t += 6 * 3600) $offsets[tz_local($t, $bc)->getOffset()] = true;
ok(array_keys($offsets) === [-25200], 'BC stays UTC-7 at every moment from the change to 2028');
ok(tz_zone_at($bc, $epoch('2026-01-15 12:00', 'UTC'))->getName() === $bc, 'moments before the change use host data');
ok(tz_local($epoch('2027-07-15 16:00', 'UTC'), $bc)->format('H:i T') === '09:00 MST', 'old host: summer 2027 is labelled MST like current tzdb, not PDT');
ok(tz_zone_at($la, $epoch('2027-01-15 12:00', 'UTC'))->getName() === $la, 'other zones convert with host data');
ok(slot_label(['kind' => 'datetime', 'start_utc' => $epoch('2027-01-15 16:00', 'UTC')], $bc) === 'Fri, Jan 15 · 9:00 AM', 'slot label (emails, grids) uses the BC rule');
$bcPollId = create_poll($uid, ['title' => 'BC export', 'organizer_tz' => $bc, 'blind' => 0], [['kind' => 'datetime', 'date' => '2027-01-15', 'time' => '09:00', 'duration' => 60]]);
$bcPoll = poll_by_id($bcPollId);
ok(str_contains(poll_results_csv($bcPoll), '2027-01-15 09:00 MST (60 min)') && poll_results_grid($bcPoll)[0][1] === 'Fri, Jan 15, 9:00 AM (60 min)', 'CSV and Word/Excel headers show the BC slot at 9:00 AM');
ok(str_contains(ics_for_slot($bcPoll, slots_for_poll($bcPollId)[0]), 'DTSTART:20270115T160000Z') && str_contains(gcal_link($bcPoll, slots_for_poll($bcPollId)[0]), '20270115T160000Z'), '.ics and Google links carry 16:00 UTC');
ok(in_array($bc, common_timezones(), true) && tz_label($bc) === 'Pacific Time, BC (no clock change)', 'picker list offers BC with its label');
ok(in_array($la, common_timezones(), true) && tz_label($la) === $la, 'Los Angeles stays in the picker');

// --- Booking generation in BC across the old November and March change dates ---
$bcU = create_user('bcbook@test.org', random_token(12), 'BC', 'organizer');
$steps = function (array $slots): array {
    $d = [];
    for ($i = 1; $i < count($slots); $i++) $d[$slots[$i]['start_utc'] - $slots[$i - 1]['start_utc']] = true;
    return array_keys($d);
};
$fullDay = [];
foreach ([0, 1, 2, 3, 4, 5, 6] as $w) $fullDay[$w] = [['00:00', '23:59']];
foreach (['2026-11-01', '2027-03-14'] as $oldChange) {
    $bcFull = $gpage(['user_id' => $bcU, 'tz' => $bc, 'duration_min' => 60, 'availability' => json_encode($fullDay), 'horizon_days' => 3]);
    $gen = booking_open_slots($bcFull, $epoch($oldChange . ' 00:00', 'UTC') - 86400);
    $onDay = array_values(array_filter($gen, function ($s) use ($bc, $oldChange) { return tz_local($s['start_utc'], $bc)->format('Y-m-d') === $oldChange; }));
    ok(count($onDay) === 23 && $steps($onDay) === [3600], "BC hourly slots on $oldChange: no gap, no repeated hour");
    ok($mono($gen, 60), "BC slots around $oldChange have strictly increasing UTC starts");
}
$bcNine = $gpage(['user_id' => $bcU, 'tz' => $bc, 'duration_min' => 60, 'availability' => json_encode($allDays), 'horizon_days' => 200]);
$nineStarts = array_map(function ($s) { return gmdate('H:i', $s['start_utc']); }, array_filter(booking_open_slots($bcNine, $epoch('2026-10-01 00:00', 'UTC')), function ($s) use ($bc) {
    return tz_local($s['start_utc'], $bc)->format('H:i') === '09:00';
}));
ok(count($nineStarts) > 150 && array_unique($nineStarts) === [array_values($nineStarts)[0]] && reset($nineStarts) === '16:00', 'BC 9:00 AM is 16:00 UTC every day, October 2026 through April 2027');

// --- DoD: a BC page stores a January 2027 9:00 AM slot at 16:00 UTC; Los Angeles at 17:00 ---
$dodId = create_booking_page($bcU, ['title' => 'BC page', 'description' => '', 'location' => '', 'duration_min' => 60, 'tz' => $bc,
    'availability' => [5 => [['09:00', '10:00']]], 'horizon_days' => 30, 'min_notice_hours' => 0, 'buffer_min' => 0]);
$dodNow = $epoch('2027-01-10 00:00', 'UTC');
$dodSlots = booking_open_slots(booking_page_by_id($dodId), $dodNow);
ok(count($dodSlots) && gmdate('Y-m-d H:i', $dodSlots[0]['start_utc']) === '2027-01-15 16:00', 'BC page: Friday Jan 15, 2027 9:00 AM slot is 16:00 UTC');
$dodDays = booking_group_by_day($dodSlots, $bc);
ok(isset($dodDays['2027-01-15']) && tz_local($dodSlots[0]['start_utc'], $bc)->format('g:i A') === '9:00 AM', 'BC page groups and labels the slot as 9:00 AM');
ok(booking_today(['tz' => $bc], $epoch('2027-01-15 07:30', 'UTC')) === '2027-01-15', 'BC "today" uses UTC-7 in winter (00:30, not the day before)');
db()->prepare('UPDATE booking_pages SET tz = ? WHERE id = ?')->execute([$la, $dodId]);
$laSlots = booking_open_slots(booking_page_by_id($dodId), $dodNow);
ok(count($laSlots) && gmdate('Y-m-d H:i', $laSlots[0]['start_utc']) === '2027-01-15 17:00', 'same page on Los Angeles time: 17:00 UTC');

// ================= Safe poll edits =================
$voteCount = function (int $pollId): int {
    $s = db()->prepare('SELECT COUNT(*) FROM responses r JOIN participants p ON p.id = r.participant_id WHERE p.poll_id = ?');
    $s->execute([$pollId]);
    return (int)$s->fetchColumn();
};
$tor = 'America/Toronto';
$mkEdit = function () use ($uid, $tor): array {
    $id = create_poll($uid, ['title' => 'Edit me', 'organizer_tz' => $tor, 'blind' => 0], [
        ['kind' => 'datetime', 'date' => '2026-07-15', 'time' => '10:00', 'duration' => 60],
        ['kind' => 'datetime', 'date' => '2027-01-15', 'time' => '10:00', 'duration' => 60],
        ['kind' => 'date', 'date' => '2026-08-01'],
        ['kind' => 'datetime', 'date' => '2026-07-20', 'time' => '01:00', 'duration' => 30],
    ]);
    $ids = array_map('intval', array_column(slots_for_poll($id), 'id'));
    $all = array_fill_keys($ids, 'yes');
    save_response(poll_by_id($id), 'Ann', '', $all, '4.4.4.1', null);
    save_response(poll_by_id($id), 'Ben', '', $all, '4.4.4.2', null);
    set_final_slot($id, $ids[0]);
    return [$id, $ids];
};
$editData = function (string $tz, array $over = []): array {
    return array_merge(['title' => 'Edit me', 'description' => '', 'location' => '', 'organizer_tz' => $tz, 'blind' => 0, 'show_individual' => 0, 'deadline_utc' => null], $over);
};

// Title-only edit through the Edit form's own rows: nothing dropped, no confirmation.
[$peId, $peIds] = $mkEdit();
$peRows = slots_as_display($peId, $tor);
ok(plan_drop_sig(plan_slot_edit($peId, $tor, $peRows)) === '', 'title-only edit needs no confirmation');
update_poll($peId, $editData($tor, ['title' => 'Renamed']), $peRows);
ok(array_map('intval', array_column(slots_for_poll($peId), 'id')) === $peIds, 'unchanged slots keep their ids');
ok($voteCount($peId) === 8 && (int)poll_by_id($peId)['final_slot_id'] === $peIds[0], 'unchanged slots keep every vote and the final time');

// Reordering alone drops nothing.
update_poll($peId, $editData($tor), array_reverse($peRows));
ok(array_map('intval', array_column(slots_for_poll($peId), 'id')) === array_reverse($peIds), 'reorder keeps every slot, in the new order');
ok($voteCount($peId) === 8, 'reorder drops no votes');

// Retime one voted slot: confirmation lists it with its votes; saving drops only those.
$rt = slots_as_display($peId, $tor); // reversed order now: [01:00 Jul 20, all-day, Jan 15, Jul 15]
$rt[2]['time'] = '11:00';
$rtPlan = plan_slot_edit($peId, $tor, $rt);
ok(plan_drop_sig($rtPlan) !== '' && array_map('intval', array_column($rtPlan['drop'], 'id')) === [$peIds[1]], 'retimed slot is the only one dropped');
ok($rtPlan['votes'] === [$peIds[1] => 2] && !$rtPlan['clears_final'], 'confirmation counts its two votes and keeps the final time');
update_poll($peId, $editData($tor), $rt);
ok($voteCount($peId) === 6 && count(slots_for_poll($peId)) === 4, 'only the retimed slot lost its votes; a fresh slot replaces it');
$newSlot = null;
foreach (slots_for_poll($peId) as $s) if (!in_array((int)$s['id'], $peIds, true)) $newSlot = $s;
ok($newSlot && tally($peId)['counts'][(int)$newSlot['id']] === ['yes' => 0, 'maybe' => 0, 'no' => 0], 'the new slot starts with no votes');

// Duration-only change and removal are changes; removing the final slot clears it.
[$dcId, $dcIds] = $mkEdit();
$dc = slots_as_display($dcId, $tor);
$dc[3]['duration'] = 60; // 30 -> 60 min
$dcPlan = plan_slot_edit($dcId, $tor, $dc);
ok(array_map('intval', array_column($dcPlan['drop'], 'id')) === [$dcIds[3]] && plan_drop_sig($dcPlan) !== '', 'duration-only change is a changed slot that needs confirmation');
unset($dc[0], $dc[2]); // remove the final slot and the all-day slot
$rmPlan = plan_slot_edit($dcId, $tor, array_values($dc));
ok($rmPlan['clears_final'] && count($rmPlan['drop']) === 3, 'removing the final slot is flagged for the confirmation step');
update_poll($dcId, $editData($tor), array_values($dc));
ok(poll_by_id($dcId)['final_slot_id'] === null, 'confirmed save clears the removed final time');
ok($voteCount($dcId) === 2 && count(slots_for_poll($dcId)) === 2, 'only removed and changed slots lose votes');

// Signature changes when a new vote lands on a slot being dropped (racing save asks again).
[$rcId, $rcIds] = $mkEdit();
$rc = slots_as_display($rcId, $tor);
unset($rc[1]);
$sigBefore = plan_drop_sig(plan_slot_edit($rcId, $tor, array_values($rc)));
save_response(poll_by_id($rcId), 'Cal', '', [$rcIds[1] => 'maybe'], '4.4.4.3', null);
ok($sigBefore !== '' && plan_drop_sig(plan_slot_edit($rcId, $tor, array_values($rc))) !== $sigBefore, 'a new vote on a dropped slot invalidates the earlier confirmation');
$sigNow = plan_drop_sig(plan_slot_edit($rcId, $tor, array_values($rc)));
$annTok = (string)db()->query("SELECT edit_token FROM participants WHERE poll_id = $rcId AND name = 'Ann'")->fetchColumn();
save_response(poll_by_id($rcId), 'Ann', '', [$rcIds[0] => 'yes', $rcIds[1] => 'no', $rcIds[2] => 'yes', $rcIds[3] => 'yes'], '4.4.4.1', $annTok);
ok(plan_drop_sig(plan_slot_edit($rcId, $tor, array_values($rc))) !== $sigNow, 'a changed answer on a dropped slot also asks again');
$rc2 = slots_as_display($rcId, $tor);
$rc2[0]['time'] = '09:00';
update_poll($rcId, $editData($tor), $rc2); // a racing edit retimes another slot
ok(plan_drop_sig(plan_slot_edit($rcId, $tor, array_values($rc))) !== $sigBefore, 'a racing edit is checked against the slots stored at save time');

// Retime onto another stored slot's moment: one slot kept with its votes, no duplicate.
[$dpId, $dpIds] = $mkEdit();
$dp = slots_as_display($dpId, $tor);
$dp[1]['date'] = '2026-07-15'; // Jan 15 -> same moment as slot 0
$dpPlan = plan_slot_edit($dpId, $tor, $dp);
update_poll($dpId, $editData($tor), $dp);
$dpSlots = array_map('intval', array_column(slots_for_poll($dpId), 'id'));
ok($dpPlan['add'] === [] && $dpSlots === [$dpIds[0], $dpIds[2], $dpIds[3]], 'two rows on one moment keep one slot and add no duplicate');
ok($voteCount($dpId) === 6, 'the kept slot keeps its votes');

// Time zone change Toronto -> BC keeps every moment and vote; labels move.
[$tzId, $tzIds] = $mkEdit();
$tzStarts = array_column(slots_for_poll($tzId), 'start_utc');
$tzRows = slots_as_display($tzId, $tor);
ok(plan_drop_sig(plan_slot_edit($tzId, $bc, $tzRows)) === '', 'zone change alone needs no confirmation');
update_poll($tzId, $editData($bc), $tzRows);
ok(array_column(slots_for_poll($tzId), 'start_utc') === $tzStarts && $voteCount($tzId) === 8, 'zone change keeps every UTC start and every vote');
ok((int)poll_by_id($tzId)['final_slot_id'] === $tzIds[0], 'zone change keeps the final time');
$tzShown = slots_as_display($tzId, $bc);
ok($tzShown[0]['time'] === '07:00' && $tzShown[1]['time'] === '08:00', 'Toronto 10:00 AM shows as 7:00 AM in July 2026 and 8:00 AM in January 2027');
ok($tzShown[3]['date'] === '2026-07-19' && $tzShown[3]['time'] === '22:00', 'a slot crossing midnight gets the new date label');
ok($tzShown[2]['kind'] === 'date' && $tzShown[2]['date'] === '2026-08-01', 'all-day slot keeps its date');

// Zone change plus a retime: typed times are read in the new zone.
[$zrId, $zrIds] = $mkEdit();
$zr = slots_as_display($zrId, $tor);
$zr[0]['time'] = '07:00'; // edited: read as 7:00 AM BC, the same moment as 10:00 Toronto
$zr[1]['time'] = '09:00'; // edited: 9:00 AM BC is 16:00 UTC
update_poll($zrId, $editData($bc), $zr);
$zrSlots = slots_for_poll($zrId);
ok((int)$zrSlots[0]['id'] === $zrIds[0] && $voteCount($zrId) === 6, 'a retyped time matching its stored moment in the new zone keeps its votes');
ok(gmdate('Y-m-d H:i', (int)$zrSlots[1]['start_utc']) === '2027-01-15 16:00', 'a retimed slot is read in the new zone');

// A tampered stamp is ignored; the typed time is read in the poll's zone.
$tamper = ['kind' => 'datetime', 'date' => '2027-01-15', 'time' => '09:00', 'duration' => 60, 'was' => $bc . '|2027-01-15|09:00|0'];
ok(slot_from_row($tamper, $bc)['start_utc'] === local_to_utc('2027-01-15 09:00', $bc), 'a stamp whose moment does not match its label is ignored');

// Deadline keeps its moment across a zone change; a retyped deadline is read in the new zone.
$dlEpoch = (int)local_to_utc('2027-01-20 17:00', $tor);
$dlShown = tz_local($dlEpoch, $tor);
$_POST = ['title' => 'D', 'organizer_tz' => $bc, 'deadline_date' => $dlShown->format('Y-m-d'), 'deadline_time' => $dlShown->format('H:i'), 'deadline_was' => edit_stamp($dlEpoch, $tor)];
ok(collect_poll_data()['deadline_utc'] === $dlEpoch, 'zone change keeps the deadline moment');
$_POST['deadline_time'] = '16:00';
ok(collect_poll_data()['deadline_utc'] === local_to_utc('2027-01-20 16:00', $bc), 'a retyped deadline is read in the new zone');
$_POST = [];

// A save whose rows all fail to parse counts as removing every slot.
ok(validate_poll($editData($tor), [['kind' => 'datetime', 'date' => '2027-01-15', 'time' => '', 'duration' => 60, 'was' => '']]) === 'Add at least one time slot.', 'rows with no usable time are refused like an empty poll');
ok(validate_poll($editData($tor), slots_as_display($tzId, $bc)) === null, 'a poll with usable rows passes validation');

// A stored length the duration menu lacks still round-trips through the Edit form.
$odId = create_poll($uid, ['title' => 'Odd length', 'organizer_tz' => $tor, 'blind' => 0], [['kind' => 'datetime', 'date' => '2027-01-15', 'time' => '10:00', 'duration' => 45]]);
$renderForm = function (array $poll, array $slotRows): string { ob_start(); include APP_DIR . '/views/poll_form.php'; return (string)ob_get_clean(); };
$odRows = slots_as_display($odId, $tor);
ok(strpos($renderForm(poll_by_id($odId), $odRows), '<option value="45" selected>') !== false, 'a 45-minute slot shows as selected on the Edit form');
ok(plan_drop_sig(plan_slot_edit($odId, $tor, $odRows)) === '', 'so a title-only edit keeps it');

// Other fields change nothing about votes.
[$ofId, $ofIds] = $mkEdit();
update_poll($ofId, $editData($tor, ['title' => 'New', 'description' => 'd', 'location' => 'l', 'blind' => 1, 'show_individual' => 1, 'deadline_utc' => time() + 86400]), slots_as_display($ofId, $tor));
ok($voteCount($ofId) === 8 && (int)poll_by_id($ofId)['final_slot_id'] === $ofIds[0], 'title, description, location, visibility, and deadline edits keep votes');

// ================= BC notice banner =================
$bnU = create_user('banner@test.org', random_token(12), 'Banner', 'organizer');
$bnOther = create_user('banner2@test.org', random_token(12), 'Other', 'organizer');
ok(bc_notice(db_user($bnU)) === null, 'organizer with no Los Angeles items sees no banner');
$bnPoll = create_poll($bnU, ['title' => 'LA poll', 'organizer_tz' => $la, 'blind' => 0], [['kind' => 'date', 'date' => '2027-01-01']]);
$bnPage = create_booking_page($bnU, ['title' => 'LA page', 'description' => '', 'location' => '', 'duration_min' => 30, 'tz' => $la,
    'availability' => $allDays, 'horizon_days' => 10, 'min_notice_hours' => 0, 'buffer_min' => 0]);
create_poll($bnOther, ['title' => 'Not mine', 'organizer_tz' => $la, 'blind' => 0], [['kind' => 'date', 'date' => '2027-01-01']]);
$bn = bc_notice(db_user($bnU));
ok($bn && array_map('intval', array_column($bn['polls'], 'id')) === [$bnPoll], 'banner lists the organizer\'s Los Angeles poll');
ok($bn && array_map('intval', array_column($bn['pages'], 'id')) === [$bnPage] && $bn['setting'] === false, 'banner lists their Los Angeles booking page, not the install default');
ok(!in_array('Not mine', array_column($bn['polls'], 'title'), true), 'banner lists only the signed-in organizer\'s own items');
ob_start(); $bcNotice = $bn; $back = '/dashboard'; include APP_DIR . '/views/_bc_notice.php'; $bnHtml = ob_get_clean();
ok(strpos($bnHtml, '/polls/' . $bnPoll . '/edit') !== false && strpos($bnHtml, '/booking/' . $bnPage . '/edit') !== false, 'banner links each item to its Edit form');
ok(strpos($bnHtml, '/notice/bc/dismiss') !== false && strpos($bnHtml, 'name="_csrf"') !== false, 'banner dismiss is a CSRF-protected form (works without JavaScript)');
$bnAdmin = create_user('banneradmin@test.org', random_token(12), 'Adm', 'admin');
set_setting('default_tz', $la);
ok(bc_notice(db_user($bnAdmin))['setting'] === true, 'admin sees the banner for a Los Angeles install default');
ok(bc_notice(db_user($bnOther)) !== null && bc_notice(db_user($bnOther))['setting'] === false, 'a non-admin is not shown the install default');
set_setting('default_tz', 'UTC');
db()->prepare('UPDATE users SET bc_notice_dismissed = 1 WHERE id = ?')->execute([$bnU]);
ok(bc_notice(db_user($bnU)) === null, 'dismissed banner stays gone (stored on the user, survives sign-out)');
ok(poll_by_id($bnPoll)['organizer_tz'] === $la && booking_page_by_id($bnPage)['tz'] === $la, 'dismissing leaves the items on Los Angeles time');
db()->prepare('UPDATE polls SET organizer_tz = ? WHERE user_id = ?')->execute([$bc, $bnOther]);
ok(bc_notice(db_user($bnOther)) === null, 'banner stops once the organizer has no affected items');

// Upgrade changes no stored time zone.
$tzSnap = function (): string {
    return json_encode([db()->query('SELECT id, organizer_tz FROM polls ORDER BY id')->fetchAll(),
        db()->query('SELECT id, tz FROM booking_pages ORDER BY id')->fetchAll(), setting('default_tz')]);
};
$snapBefore = $tzSnap();
migrate(db());
ok($tzSnap() === $snapBefore, 'running the upgrade changes no stored time zone');
$userCols = [];
foreach (db()->query('PRAGMA table_info(users)') as $c) $userCols[$c['name']] = true;
ok(isset($userCols['bc_notice_dismissed']), 'users gain the bc_notice_dismissed column');
