<?php
/**
 * DocuNest - Aid distribution station API (JSON)
 *   GET  ?do=lookup&q=...|&token=...        find residents (by name, resident no., household no., or QR pass)
 *   GET  ?do=check&event=ID&resident=ID     eligibility + duplicate status
 *   POST do=release (event, resident, method, override_reason, csrf_token)
 *   GET  ?do=recent&event=ID                live feed + counters (polled by every station)
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/aid.php';
require_once __DIR__ . '/../includes/qr.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isLoggedIn()) out(['error' => 'Session expired. Please sign in again.'], 401);
if (!can('aid.distribute')) out(['error' => 'Your role cannot release aid.'], 403);
$_SESSION['last_activity'] = time();
session_write_close();                          // stations poll every 4s: don't block the user's other requests

$db = getDB();
$do = $_REQUEST['do'] ?? '';

function residentCard(array $r): array {
    $tags = [];
    if (!empty($r['is_senior']) || getAge($r['date_of_birth'] ?? null) >= 60) $tags[] = 'Senior';
    if (!empty($r['is_pwd']))         $tags[] = 'PWD';
    if (!empty($r['is_4ps']))         $tags[] = '4Ps';
    if (!empty($r['is_solo_parent'])) $tags[] = 'Solo parent';
    return [
        'id'   => (int)$r['id'],
        'no'   => $r['resident_no'],
        'name' => trim($r['first_name'] . ' ' . ($r['middle_name'] ? mb_substr($r['middle_name'], 0, 1) . '. ' : '') . $r['last_name']),
        'age'  => getAge($r['date_of_birth'] ?? null),
        'purok'=> $r['purok_name'] ?? null,
        'tags' => $tags,
    ];
}

switch ($do) {
    case 'lookup':
        $token = trim($_GET['token'] ?? '');
        if ($token !== '') {
            $payload = qrVerify($token);
            if (!$payload || ($payload['t'] ?? '') !== 'P') out(['error' => 'Invalid or forged QR pass.', 'forged' => true], 422);
            $st = $db->prepare("SELECT r.*, p.name purok_name FROM residents r LEFT JOIN puroks p ON p.id=r.purok_id WHERE r.resident_no = ?");
            $st->execute([$payload['r']]);
            $rows = $st->fetchAll();
            if (!$rows) out(['error' => 'The pass is genuine but the resident is no longer in the records.'], 404);
            out(['results' => array_map('residentCard', $rows), 'via' => 'qr']);
        }
        $q = trim($_GET['q'] ?? '');
        if (mb_strlen($q) < 2) out(['results' => []]);
        $like = '%' . $q . '%';
        $st = $db->prepare(
            "SELECT DISTINCT r.*, p.name purok_name FROM residents r
             LEFT JOIN puroks p ON p.id = r.purok_id
             LEFT JOIN household_members hm ON hm.resident_id = r.id
             LEFT JOIN households h ON h.id = hm.household_id OR h.head_resident_id = r.id
             WHERE r.status = 'active' AND (r.resident_no = ? OR h.household_no = ?
                   OR CONCAT(r.first_name, ' ', r.last_name) LIKE ? OR CONCAT(r.last_name, ', ', r.first_name) LIKE ?)
             ORDER BY r.last_name, r.first_name LIMIT 12"
        );
        $st->execute([$q, $q, $like, $like]);
        out(['results' => array_map('residentCard', $st->fetchAll()), 'via' => 'search']);

    case 'check':
        $event = getAidEvent((int)($_GET['event'] ?? 0));
        if (!$event) out(['error' => 'Event not found.'], 404);
        $c = aidCheck($event, (int)($_GET['resident'] ?? 0));
        if (empty($c['resident'])) out(['state' => 'ineligible', 'reason' => $c['reason']]);
        out([
            'state'     => $c['state'],
            'reason'    => $c['reason'],
            'resident'  => residentCard($c['resident'] + ['purok_name' => $c['resident']['purok_name']]),
            'household' => $c['household'] ? ['no' => $c['household']['household_no'], 'address' => $c['household']['address']] : null,
            'members'   => array_map(fn($m) => residentCard($m + ['purok_name' => null]), $c['members']),
            'claim'     => !empty($c['claim']) ? ['at' => formatDateTime($c['claim']['created_at']), 'by' => $c['claim']['released_by_name'],
                                                  'claimant' => trim($c['claim']['first_name'] . ' ' . $c['claim']['last_name']), 'station' => $c['claim']['station']] : null,
            'can_override' => can('aid.override'),
        ]);

    case 'release':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) out(['error' => 'Security token invalid. Reload the page.'], 403);
        if (isCloudNode()) out(['error' => 'The cloud copy is read-only. Release aid from the barangay hall server.'], 409);
        $event = getAidEvent((int)($_POST['event'] ?? 0));
        if (!$event) out(['error' => 'Event not found.'], 404);
        $override = trim($_POST['override_reason'] ?? '');
        if ($override !== '' && !can('aid.override')) out(['error' => 'Only the Punong Barangay or Secretary can override a duplicate.'], 403);
        $rid = (int)($_POST['resident'] ?? 0);
        [$ok, $msg, $c] = aidRelease($event, $rid, $_POST['method'] ?? 'search', (int)$_SESSION['user_id'], $override !== '' ? $override : null,
                                     $_SESSION['user_name'] . ' @ ' . ($_SERVER['REMOTE_ADDR'] ?? ''));
        $who = !empty($c['resident']) ? $c['resident']['first_name'] . ' ' . $c['resident']['last_name'] . ' (' . $c['resident']['resident_no'] . ')' : "resident #{$rid}";
        if ($ok) {
            logAudit($override !== '' ? 'AID_OVERRIDE' : 'AID_RELEASE', 'Aid Distribution', "{$event['name']}: released to {$who}" . ($override !== '' ? " — override: {$override}" : ''), (int)$event['id']);
        } elseif (($c['state'] ?? '') === 'duplicate') {
            logAudit('AID_DUPLICATE', 'Aid Distribution', "{$event['name']}: blocked duplicate claim by {$who}", (int)$event['id']);
        }
        out(['ok' => $ok, 'message' => $msg, 'state' => $ok ? 'released' : ($c['state'] ?? 'error')]);

    case 'recent':
        $eid = (int)($_GET['event'] ?? 0);
        $st = $db->prepare(
            "SELECT c.created_at, c.method, c.override_reason, r.first_name, r.last_name, p.name purok, h.household_no, u.name staff
             FROM aid_claims c LEFT JOIN residents r ON r.id=c.resident_id LEFT JOIN puroks p ON p.id=c.purok_id
             LEFT JOIN households h ON h.id=c.household_id LEFT JOIN users u ON u.id=c.released_by
             WHERE c.event_id = ? ORDER BY c.id DESC LIMIT 12"
        );
        $st->execute([$eid]);
        $recent = array_map(fn($x) => [
            'time' => date('g:i:s A', strtotime($x['created_at'])), 'name' => trim($x['first_name'] . ' ' . $x['last_name']),
            'purok' => $x['purok'], 'hh' => $x['household_no'], 'staff' => $x['staff'], 'method' => $x['method'], 'override' => (bool)$x['override_reason'],
        ], $st->fetchAll());
        $served = (int)$db->query("SELECT COUNT(*) FROM aid_claims WHERE event_id = " . $eid)->fetchColumn();
        $dups   = (int)$db->query("SELECT COUNT(*) FROM aid_duplicate_attempts WHERE event_id = " . $eid)->fetchColumn();
        out(['recent' => $recent, 'served' => $served, 'duplicates' => $dups]);

    default:
        out(['error' => 'Unknown action.'], 400);
}
