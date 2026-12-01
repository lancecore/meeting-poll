<?php
declare(strict_types=1);

/* Notice for organizers whose items still use Los Angeles time now that BC has its own zone. */

/** What the BC notice lists for $u, or null when it should not show. */
function bc_notice(array $u): ?array {
    if (!empty($u['bc_notice_dismissed'])) return null;
    $la = 'America/Los_Angeles';
    $polls = db()->prepare('SELECT id, title FROM polls WHERE user_id = ? AND organizer_tz = ? ORDER BY created_at DESC');
    $polls->execute([(int)$u['id'], $la]);
    $pages = db()->prepare('SELECT id, title FROM booking_pages WHERE user_id = ? AND tz = ? ORDER BY created_at DESC');
    $pages->execute([(int)$u['id'], $la]);
    $notice = [
        'polls' => $polls->fetchAll(),
        'pages' => $pages->fetchAll(),
        'setting' => ($u['role'] ?? '') === 'admin' && setting('default_tz') === $la,
    ];
    return ($notice['polls'] || $notice['pages'] || $notice['setting']) ? $notice : null;
}

function bc_notice_dismiss(): void {
    $u = require_login();
    csrf_check();
    db()->prepare('UPDATE users SET bc_notice_dismissed = 1 WHERE id = ?')->execute([(int)$u['id']]);
    redirect(param('back') === '/booking' ? '/booking' : '/dashboard');
}
