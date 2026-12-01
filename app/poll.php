<?php
declare(strict_types=1);

function poll_by_id(int $id): ?array {
    $s = db()->prepare('SELECT * FROM polls WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function poll_by_token(string $token): ?array {
    $s = db()->prepare('SELECT * FROM polls WHERE public_token = ?');
    $s->execute([$token]);
    return $s->fetch() ?: null;
}

function polls_for_user(int $userId): array {
    $s = db()->prepare('SELECT * FROM polls WHERE user_id = ? ORDER BY created_at DESC');
    $s->execute([$userId]);
    return $s->fetchAll();
}

function slots_for_poll(int $pollId): array {
    $s = db()->prepare('SELECT * FROM slots WHERE poll_id = ? ORDER BY sort, COALESCE(start_utc, 0), COALESCE(date, "")');
    $s->execute([$pollId]);
    return $s->fetchAll();
}

function slot_by_id(int $id): ?array {
    $s = db()->prepare('SELECT * FROM slots WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/** Hidden form value recording what a timed field showed: zone, date, time, and moment. */
function edit_stamp(int $epoch, string $tz): string {
    return $tz . '|' . tz_local($epoch, $tz)->format('Y-m-d|H:i') . '|' . $epoch;
}

/** The stamped moment when the typed date and time still match the stamp, else null. */
function stamp_moment(string $stamp, string $date, string $time): ?int {
    $p = explode('|', $stamp);
    if (count($p) !== 4 || !ctype_digit($p[3]) || $p[1] !== $date || $p[2] !== $time) return null;
    try {
        // Trust only a moment that really shows as that date and time in that zone.
        return edit_stamp((int)$p[3], $p[0]) === $stamp ? (int)$p[3] : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * One form row as a storable slot, or null when the row is unusable.
 * Row: ['kind'=>'datetime'|'date', 'date'=>'Y-m-d', 'time'=>'H:i', 'duration'=>int, 'was'=>stamp].
 * A timed row whose date and time still match its stamp keeps the stamped moment, so changing
 * the poll's zone relabels it instead of moving it. Other times are read in $tz.
 */
function slot_from_row(array $row, string $tz): ?array {
    $date = trim((string)($row['date'] ?? ''));
    if ($date === '') return null;
    if (($row['kind'] ?? 'datetime') === 'date') {
        // Readers (exports, ICS) format this value raw, so only a real Y-m-d may be stored.
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) return null;
        return ['kind' => 'date', 'start_utc' => null, 'date' => $date, 'duration_min' => null];
    }
    $time = trim((string)($row['time'] ?? ''));
    if ($time === '') return null;
    $epoch = stamp_moment((string)($row['was'] ?? ''), $date, $time) ?? local_to_utc("$date $time", $tz);
    if ($epoch === null) return null;
    $dur = (int)($row['duration'] ?? 60);
    return ['kind' => 'datetime', 'start_utc' => $epoch, 'date' => null, 'duration_min' => $dur > 0 ? $dur : 60];
}

/** Insert slots for a new poll from raw input rows (see slot_from_row). */
function replace_slots(int $pollId, string $tz, array $rows): void {
    $db = db();
    $db->prepare('DELETE FROM slots WHERE poll_id = ?')->execute([$pollId]);
    $ins = $db->prepare('INSERT INTO slots(poll_id, kind, start_utc, date, duration_min, sort) VALUES(?,?,?,?,?,?)');
    $sort = 0;
    foreach ($rows as $row) {
        $s = slot_from_row($row, $tz);
        if ($s) $ins->execute([$pollId, $s['kind'], $s['start_utc'], $s['date'], $s['duration_min'], $sort++]);
    }
}

/** What makes two slots the same: real start and duration, or the all-day date. */
function slot_key(array $s): string {
    return $s['kind'] === 'date' ? 'd' . $s['date'] : 't' . (int)$s['start_utc'] . '/' . (int)$s['duration_min'];
}

/**
 * Match edited rows against the poll's stored slots. A row keeps a stored slot (its id, votes,
 * and finalized status) when their keys match; each stored slot is kept at most once. A row that
 * repeats a key already listed adds nothing. Unmatched stored slots are dropped.
 * Returns keep [id => sort], add [slot + sort], drop [stored slot], votes [dropped id => count],
 * and clears_final.
 */
function plan_slot_edit(int $pollId, string $tz, array $rows): array {
    $stored = [];
    foreach (slots_for_poll($pollId) as $s) $stored[slot_key($s)][] = $s;
    $keep = $add = $listed = [];
    $sort = 0;
    foreach ($rows as $row) {
        $s = slot_from_row($row, $tz);
        if (!$s) continue;
        $k = slot_key($s);
        if (!empty($stored[$k])) {
            $keep[(int)array_shift($stored[$k])['id']] = $sort++;
        } elseif (!isset($listed[$k])) {
            $add[] = $s + ['sort' => $sort++];
        }
        $listed[$k] = true;
    }
    $counts = tally($pollId)['counts'];
    $drop = $votes = $choices = [];
    foreach ($stored as $left) {
        foreach ($left as $s) {
            $c = $counts[(int)$s['id']];
            $drop[] = $s;
            $votes[(int)$s['id']] = $c['yes'] + $c['maybe'] + $c['no'];
            $choices[(int)$s['id']] = $c;
        }
    }
    $final = (int)(poll_by_id($pollId)['final_slot_id'] ?? 0);
    return ['keep' => $keep, 'add' => $add, 'drop' => $drop, 'votes' => $votes, 'choices' => $choices,
            'clears_final' => $final > 0 && isset($votes[$final])];
}

/** Fingerprint of what an edit would lose; '' when it drops no vote and keeps the final time.
 *  Includes each answer, so a vote changed after the organizer confirmed asks again. */
function plan_drop_sig(array $plan): string {
    if (!array_sum($plan['votes']) && !$plan['clears_final']) return '';
    return sha1((string)json_encode([$plan['choices'], $plan['clears_final']]));
}

function apply_slot_edit(int $pollId, array $plan): void {
    $db = db();
    $sort = $db->prepare('UPDATE slots SET sort = ? WHERE id = ?');
    foreach ($plan['keep'] as $id => $n) $sort->execute([$n, $id]);
    $ins = $db->prepare('INSERT INTO slots(poll_id, kind, start_utc, date, duration_min, sort) VALUES(?,?,?,?,?,?)');
    foreach ($plan['add'] as $s) $ins->execute([$pollId, $s['kind'], $s['start_utc'], $s['date'], $s['duration_min'], $s['sort']]);
    $delVotes = $db->prepare('DELETE FROM responses WHERE slot_id = ?');
    $delSlot = $db->prepare('DELETE FROM slots WHERE id = ?');
    foreach ($plan['drop'] as $s) {
        $delVotes->execute([(int)$s['id']]);
        $delSlot->execute([(int)$s['id']]);
    }
}

function create_poll(int $userId, array $data, array $slotRows): int {
    $db = db();
    $now = time();
    $st = $db->prepare('INSERT INTO polls(user_id, public_token, title, description, location, organizer_tz, blind, show_individual, deadline_utc, closed, created_at, updated_at)
                        VALUES(?,?,?,?,?,?,?,?,?,0,?,?)');
    $st->execute([
        $userId,
        random_token(9),
        $data['title'],
        $data['description'] ?? '',
        $data['location'] ?? '',
        $data['organizer_tz'],
        !empty($data['blind']) ? 1 : 0,
        !empty($data['show_individual']) ? 1 : 0,
        $data['deadline_utc'] ?? null,
        $now, $now,
    ]);
    $id = (int)$db->lastInsertId();
    replace_slots($id, $data['organizer_tz'], $slotRows);
    return $id;
}

function update_poll(int $pollId, array $data, array $slotRows): void {
    $db = db();
    $st = $db->prepare('UPDATE polls SET title=?, description=?, location=?, organizer_tz=?, blind=?, show_individual=?, deadline_utc=?, updated_at=? WHERE id=?');
    $st->execute([
        $data['title'], $data['description'] ?? '', $data['location'] ?? '',
        $data['organizer_tz'], !empty($data['blind']) ? 1 : 0, !empty($data['show_individual']) ? 1 : 0, $data['deadline_utc'] ?? null,
        time(), $pollId,
    ]);
    apply_slot_edit($pollId, plan_slot_edit($pollId, $data['organizer_tz'], $slotRows));
    // A finalized slot that no longer exists is cleared.
    $final = (int)(poll_by_id($pollId)['final_slot_id'] ?? 0);
    if ($final && !slot_by_id($final)) {
        $db->prepare('UPDATE polls SET final_slot_id = NULL WHERE id = ?')->execute([$pollId]);
    }
}

function duplicate_poll(int $pollId, int $userId): ?int {
    $poll = poll_by_id($pollId);
    if (!$poll) return null;
    $rows = [];
    foreach (slots_for_poll($pollId) as $s) {
        if ($s['kind'] === 'date') {
            $rows[] = ['kind' => 'date', 'date' => $s['date']];
        } else {
            $dt = tz_local((int)$s['start_utc'], $poll['organizer_tz']);
            $rows[] =['kind' => 'datetime', 'date' => $dt->format('Y-m-d'), 'time' => $dt->format('H:i'), 'duration' => $s['duration_min']];
        }
    }
    return create_poll($userId, [
        'title' => $poll['title'] . ' (copy)',
        'description' => $poll['description'],
        'location' => $poll['location'],
        'organizer_tz' => $poll['organizer_tz'],
        'blind' => $poll['blind'],
        'show_individual' => $poll['show_individual'],
        'deadline_utc' => null,
    ], $rows);
}

function delete_poll(int $pollId): void {
    $db = db();
    $db->prepare('DELETE FROM responses WHERE participant_id IN (SELECT id FROM participants WHERE poll_id = ?)')->execute([$pollId]);
    foreach (['participants', 'slots', 'activity', 'invites', 'polls'] as $t) {
        $col = $t === 'polls' ? 'id' : 'poll_id';
        $db->prepare("DELETE FROM $t WHERE $col = ?")->execute([$pollId]);
    }
}

function set_poll_closed(int $pollId, bool $closed): void {
    db()->prepare('UPDATE polls SET closed = ?, updated_at = ? WHERE id = ?')->execute([$closed ? 1 : 0, time(), $pollId]);
}

function set_final_slot(int $pollId, ?int $slotId): void {
    db()->prepare('UPDATE polls SET final_slot_id = ?, updated_at = ? WHERE id = ?')->execute([$slotId, time(), $pollId]);
}

/** True if the poll no longer accepts responses (manual close OR deadline elapsed). */
function poll_is_closed(array $poll): bool {
    if (!empty($poll['closed'])) return true;
    if (!empty($poll['deadline_utc']) && time() > (int)$poll['deadline_utc']) return true;
    return false;
}

function response_count(int $pollId): int {
    $s = db()->prepare('SELECT COUNT(*) FROM participants WHERE poll_id = ?');
    $s->execute([$pollId]);
    return (int)$s->fetchColumn();
}

function participants_for_poll(int $pollId): array {
    $s = db()->prepare('SELECT * FROM participants WHERE poll_id = ? ORDER BY created_at');
    $s->execute([$pollId]);
    return $s->fetchAll();
}

function participant_by_token(int $pollId, string $token): ?array {
    if ($token === '') return null;
    $s = db()->prepare('SELECT * FROM participants WHERE poll_id = ? AND edit_token = ?');
    $s->execute([$pollId, $token]);
    return $s->fetch() ?: null;
}

/** One participant's saved choices as [slot_id => choice]; used to pre-fill a returning editor's form. */
function responses_for_participant(int $participantId): array {
    $s = db()->prepare('SELECT slot_id, choice FROM responses WHERE participant_id = ?');
    $s->execute([$participantId]);
    $map = [];
    foreach ($s as $r) $map[(int)$r['slot_id']] = $r['choice'];
    return $map;
}

/** choices: [slot_id => 'yes'|'maybe'|'no']. Returns the participant's edit token. */
function save_response(array $poll, string $name, string $comment, array $choices, string $ip, ?string $editToken): string {
    $db = db();
    $now = time();
    $existing = $editToken ? participant_by_token((int)$poll['id'], $editToken) : null;

    if ($existing) {
        $pid = (int)$existing['id'];
        $token = $existing['edit_token'];
        $db->prepare('UPDATE participants SET name=?, comment=?, updated_at=? WHERE id=?')
           ->execute([$name, $comment, $now, $pid]);
        $db->prepare('DELETE FROM responses WHERE participant_id=?')->execute([$pid]);
        $verb = 'updated their response';
    } else {
        $token = random_token(16);
        $db->prepare('INSERT INTO participants(poll_id, name, comment, edit_token, ip, created_at, updated_at) VALUES(?,?,?,?,?,?,?)')
           ->execute([(int)$poll['id'], $name, $comment, $token, $ip, $now, $now]);
        $pid = (int)$db->lastInsertId();
        $verb = 'responded';
    }

    $valid = ['yes' => 1, 'maybe' => 1, 'no' => 1];
    $ins = $db->prepare('INSERT INTO responses(participant_id, slot_id, choice) VALUES(?,?,?)');
    foreach (slots_for_poll((int)$poll['id']) as $slot) {
        $choice = $choices[(int)$slot['id']] ?? 'no';
        if (!isset($valid[$choice])) $choice = 'no';
        $ins->execute([$pid, (int)$slot['id'], $choice]);
    }
    activity_add((int)$poll['id'], $name . ' ' . $verb);
    return $token;
}

function activity_add(int $pollId, string $message): void {
    db()->prepare('INSERT INTO activity(poll_id, message, created_at) VALUES(?,?,?)')->execute([$pollId, $message, time()]);
}

function activity_for(int $pollId, int $limit = 20): array {
    $s = db()->prepare('SELECT * FROM activity WHERE poll_id = ? ORDER BY created_at DESC, id DESC LIMIT ?');
    $s->bindValue(1, $pollId, PDO::PARAM_INT);
    $s->bindValue(2, $limit, PDO::PARAM_INT);
    $s->execute();
    return $s->fetchAll();
}

/**
 * Per-slot tally and ranking.
 * Returns ['counts'=>[slot_id=>['yes'=>,'maybe'=>,'no'=>]], 'best'=>[slot_id,...], 'total'=>int]
 * Best slot = most Yes, ties broken by most Maybe. Maybe is always ranked below Yes.
 */
function tally(int $pollId): array {
    $slots = slots_for_poll($pollId);
    $counts = [];
    foreach ($slots as $s) $counts[(int)$s['id']] = ['yes' => 0, 'maybe' => 0, 'no' => 0];

    $rows = db()->prepare('SELECT r.slot_id, r.choice FROM responses r
                           JOIN participants p ON p.id = r.participant_id WHERE p.poll_id = ?');
    $rows->execute([$pollId]);
    foreach ($rows as $r) {
        $sid = (int)$r['slot_id'];
        if (isset($counts[$sid][$r['choice']])) $counts[$sid][$r['choice']]++;
    }

    $best = [];
    $bestKey = [-1, -1];
    foreach ($slots as $s) {
        $c = $counts[(int)$s['id']];
        $key = [$c['yes'], $c['maybe']];
        if ($c['yes'] === 0 && $c['maybe'] === 0) continue; // never highlight an empty slot
        if ($key > $bestKey) { $bestKey = $key; $best = [(int)$s['id']]; }
        elseif ($key === $bestKey) { $best[] = (int)$s['id']; }
    }

    return ['counts' => $counts, 'best' => $best, 'total' => response_count($pollId)];
}

/**
 * An all-day slot's stored date, or null when it is not a real Y-m-d.
 * replace_slots() rejects those on write, but rows saved before that guard can
 * still hold junk and every reader formats this value directly — so each one
 * goes through here rather than calling DateTime, which throws on bad input.
 */
function slot_date_dt(array $slot): ?DateTime {
    $raw = (string)($slot['date'] ?? '');
    $d = DateTime::createFromFormat('!Y-m-d', $raw);
    return ($d && $d->format('Y-m-d') === $raw) ? $d : null;
}

/** Server-side fallback label in the organizer's timezone; JS re-renders in the viewer's zone. */
function slot_label(array $slot, string $tz): string {
    if ($slot['kind'] === 'date') {
        $d = slot_date_dt($slot) ?? new DateTime('today');
        return $d->format('D, M j') . ' · all day';
    }
    return tz_local((int)$slot['start_utc'], $tz)->format('D, M j · g:i A');
}

function client_ip(): string {
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** Simple per-IP rate limit: max $max writes per $windowSecs. Returns true if allowed.
 *  Default tuned so a legit burst of responders behind one office NAT isn't blocked,
 *  while still stopping automated floods. */
function rate_ok(string $ip, int $max = 30, int $windowSecs = 60): bool {
    $db = db();
    $cut = time() - $windowSecs;
    $db->prepare('DELETE FROM rate WHERE ts < ?')->execute([$cut]);
    $n = $db->prepare('SELECT COUNT(*) FROM rate WHERE ip = ? AND ts >= ?');
    $n->execute([$ip, $cut]);
    if ((int)$n->fetchColumn() >= $max) return false;
    $db->prepare('INSERT INTO rate(ip, ts) VALUES(?, ?)')->execute([$ip, time()]);
    return true;
}
