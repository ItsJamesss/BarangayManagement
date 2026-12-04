<?php
/**
 * DocuNest - Aid / relief distribution with de-duplication
 *
 * Each claim gets a dedupe key: 'H<household id>' for one-per-household events
 * (or 'R<resident id>' when the resident has no household record) and
 * 'R<resident id>' for one-per-person events. A UNIQUE(event_id, dedupe_key)
 * index guarantees a household can't be served twice, even when several
 * stations on the LAN scan at the same moment.
 */

require_once __DIR__ . '/functions.php';

function aidModes(): array {
    return [
        'household'  => 'One per household',
        'resident'   => 'One per person',
        'attendance' => 'Attendance / check-in',
    ];
}

function aidTargets(): array {
    return [
        'all'         => 'All residents',
        'senior'      => 'Senior citizens (60+)',
        'pwd'         => 'Persons with disability',
        '4ps'         => '4Ps beneficiaries',
        'solo_parent' => 'Solo parents',
    ];
}

function aidCategories(): array {
    return ['relief' => 'Relief goods', 'cash' => 'Cash assistance', 'medical' => 'Medical / health',
            'assembly' => 'Barangay assembly', 'other' => 'Other'];
}

function getAidEvent(int $id): ?array {
    $st = getDB()->prepare("SELECT * FROM aid_events WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Purok IDs an event is limited to (empty = all). */
function aidEventPuroks(array $event): array {
    return array_values(array_filter(array_map('intval', explode(',', (string)$event['purok_ids']))));
}

/** Does one resident match the event's target group? */
function aidMatchesTarget(array $r, string $target): bool {
    return match ($target) {
        'senior'      => !empty($r['is_senior']) || (getAge($r['date_of_birth'] ?? null) >= 60),
        'pwd'         => !empty($r['is_pwd']),
        '4ps'         => !empty($r['is_4ps']),
        'solo_parent' => !empty($r['is_solo_parent']),
        default       => true,
    };
}

/** Resident + household + household members for a resident id. */
function aidResolveResident(int $residentId): ?array {
    $db = getDB();
    $st = $db->prepare("SELECT r.*, p.name AS purok_name FROM residents r LEFT JOIN puroks p ON p.id = r.purok_id WHERE r.id = ?");
    $st->execute([$residentId]);
    $r = $st->fetch();
    if (!$r) return null;

    $st = $db->prepare(
        "SELECT h.* FROM households h
         WHERE h.status = 'active' AND (h.head_resident_id = ? OR h.id IN (SELECT household_id FROM household_members WHERE resident_id = ?))
         ORDER BY h.id LIMIT 1"
    );
    $st->execute([$residentId, $residentId]);
    $hh = $st->fetch() ?: null;

    $members = [$r];
    if ($hh) {
        $st = $db->prepare(
            "SELECT DISTINCT r.* FROM residents r
             WHERE r.status = 'active' AND (r.id = ? OR r.id IN (SELECT resident_id FROM household_members WHERE household_id = ?))"
        );
        $st->execute([$hh['head_resident_id'] ?: 0, $hh['id']]);
        $members = $st->fetchAll() ?: [$r];
    }
    return ['resident' => $r, 'household' => $hh, 'members' => $members];
}

function aidDedupeKey(array $event, array $ctx): string {
    if ($event['mode'] === 'household' && $ctx['household']) return 'H' . $ctx['household']['id'];
    return 'R' . $ctx['resident']['id'];
}

/**
 * Evaluate a resident for an event.
 * Returns ['state' => ok|duplicate|ineligible|closed, 'reason' => ..., 'claim' => existing claim, ...ctx]
 */
function aidCheck(array $event, int $residentId): array {
    $ctx = aidResolveResident($residentId);
    if (!$ctx) return ['state' => 'ineligible', 'reason' => 'Resident not found.'];
    $r = $ctx['resident'];
    $ctx['dedupe_key'] = aidDedupeKey($event, $ctx);

    if ($event['status'] !== 'open') return $ctx + ['state' => 'closed', 'reason' => 'This distribution event is closed.'];
    if ($r['status'] !== 'active')   return $ctx + ['state' => 'ineligible', 'reason' => 'Resident record is ' . $r['status'] . ', not active.'];

    $puroks = aidEventPuroks($event);
    $purokId = (int)($ctx['household']['purok_id'] ?? $r['purok_id']);
    if ($puroks && !in_array($purokId, $puroks, true)) {
        return $ctx + ['state' => 'ineligible', 'reason' => 'Resident\'s purok is not covered by this distribution.'];
    }
    if ($event['target'] !== 'all') {
        $pool = $event['mode'] === 'household' ? $ctx['members'] : [$r];
        if (!array_filter($pool, fn($m) => aidMatchesTarget($m, $event['target']))) {
            $label = aidTargets()[$event['target']] ?? $event['target'];
            return $ctx + ['state' => 'ineligible', 'reason' => "Not in the target group ({$label})" . ($event['mode'] === 'household' ? ' — no household member qualifies.' : '.')];
        }
    }

    $st = getDB()->prepare(
        "SELECT c.*, r.first_name, r.last_name, u.name AS released_by_name
         FROM aid_claims c
         LEFT JOIN residents r ON r.id = c.resident_id
         LEFT JOIN users u ON u.id = c.released_by
         WHERE c.event_id = ? AND c.dedupe_key = ?"
    );
    $st->execute([$event['id'], $ctx['dedupe_key']]);
    if ($claim = $st->fetch()) {
        return $ctx + ['state' => 'duplicate', 'claim' => $claim,
            'reason' => ($event['mode'] === 'household' && $ctx['household'] ? 'This household' : 'This person')
                      . ' already received on ' . formatDateTime($claim['created_at'])
                      . ($claim['resident_id'] != $r['id'] ? ' (claimed by ' . $claim['first_name'] . ' ' . $claim['last_name'] . ')' : '') . '.'];
    }
    return $ctx + ['state' => 'ok', 'reason' => ''];
}

/** Record a release. Returns [bool success, string message]. */
function aidRelease(array $event, int $residentId, string $method, int $userId, ?string $override = null, string $station = ''): array {
    $check = aidCheck($event, $residentId);
    $db = getDB();

    if ($check['state'] === 'duplicate') {
        $db->prepare("INSERT INTO aid_duplicate_attempts (event_id, dedupe_key, resident_id, claim_id, attempted_by) VALUES (?,?,?,?,?)")
           ->execute([$event['id'], $check['dedupe_key'], $residentId, $check['claim']['id'], $userId]);
        if ($override === null) return [false, $check['reason'], $check];
        // Authorised override: record a second claim with its own key and the reason
        $check['dedupe_key'] .= '-X' . substr(bin2hex(random_bytes(3)), 0, 5);
    } elseif ($check['state'] !== 'ok') {
        return [false, $check['reason'], $check];
    }

    $purokId = $check['household']['purok_id'] ?? $check['resident']['purok_id'];
    try {
        $db->prepare("INSERT INTO aid_claims (event_id, dedupe_key, resident_id, household_id, purok_id, method, override_reason, released_by, station)
                      VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$event['id'], $check['dedupe_key'], $residentId, $check['household']['id'] ?? null,
                      $purokId ?: null, in_array($method, ['qr', 'search'], true) ? $method : 'search',
                      $override ? mb_substr($override, 0, 255) : null, $userId, mb_substr($station, 0, 60)]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {           // another station won the race
            return [false, 'Already released a moment ago at another station.', aidCheck($event, $residentId)];
        }
        throw $e;
    }
    return [true, 'Released.', $check];
}

/**
 * Residents, households and memberships, loaded once per request and shared
 * by every eligibility calculation below.
 */
function aidPopulation(): array {
    static $pop = null;
    if ($pop !== null) return $pop;
    $db = getDB();
    // Keyed while reading rather than fetchAll() + array_column(), which held two copies of every resident
    $residents = [];
    foreach ($db->query("SELECT id, purok_id, date_of_birth, is_senior, is_pwd, is_4ps, is_solo_parent FROM residents WHERE status='active'") as $r) $residents[$r['id']] = $r;
    $households = $db->query("SELECT id, purok_id, head_resident_id FROM households WHERE status='active' ORDER BY id")->fetchAll();
    $members = [];
    foreach ($db->query("SELECT household_id, resident_id FROM household_members") as $m) $members[$m['household_id']][] = (int)$m['resident_id'];
    return $pop = ['residents' => $residents, 'households' => $households, 'members' => $members];
}

/**
 * Every unit that may still claim from an event, keyed by the same dedupe key
 * aidCheck() uses: 'H<household id>' or 'R<resident id>' => purok id.
 * Mirrors aidCheck(): a resident's household is the first active household
 * (by id) they head or belong to; residents without one claim on their own.
 */
function aidEligibleUnits(array $event): array {
    $pop    = aidPopulation();
    $limit  = array_flip(aidEventPuroks($event));
    $target = $event['target'];
    $inArea = fn(int $purokId) => !$limit || isset($limit[$purokId]);

    // Household of each resident and residents of each household are the same for
    // every event, so they are worked out once per request (the GIS map checks up to 20 events)
    static $homes = null;
    if ($homes === null) {
        $homeOf = [];                                 // resident id => household row
        $hhMembers = [];                              // household id => resident rows
        foreach ($pop['households'] as $h) {
            $ids = array_unique(array_merge($pop['members'][$h['id']] ?? [], $h['head_resident_id'] ? [(int)$h['head_resident_id']] : []));
            foreach ($ids as $rid) if (isset($pop['residents'][$rid]) && !isset($homeOf[$rid])) $homeOf[$rid] = $h;
            $hhMembers[$h['id']] = array_filter(array_map(fn($i) => $pop['residents'][$i] ?? null, $ids));
        }
        $homes = [$homeOf, $hhMembers];
    }
    [$homeOf, $hhMembers] = $homes;

    $units = [];
    foreach ($pop['residents'] as $rid => $r) {
        $h = $homeOf[$rid] ?? null;
        $purokId = (int)($h['purok_id'] ?? $r['purok_id']);
        if (!$inArea($purokId)) continue;
        if ($event['mode'] === 'household' && $h) {
            $key = 'H' . $h['id'];
            if (isset($units[$key])) continue;
            if ($target !== 'all' && !array_filter($hhMembers[$h['id']], fn($m) => aidMatchesTarget($m, $target))) continue;
        } else {
            $key = 'R' . $rid;
            if (!aidMatchesTarget($r, $target)) continue;
        }
        $units[$key] = $purokId;
    }
    return $units;
}

/** Dedupe keys already claimed for an event (overrides excluded). */
function aidClaimedKeys(int $eventId): array {
    $st = getDB()->prepare("SELECT dedupe_key FROM aid_claims WHERE event_id = ? AND override_reason IS NULL");
    $st->execute([$eventId]);
    return array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
}

/** How many eligible households/residents have not received yet. */
function aidOutstanding(array $event): int {
    return count(array_diff_key(aidEligibleUnits($event), aidClaimedKeys((int)$event['id'])));
}

/**
 * Coverage per purok for an event: eligible units vs served.
 * Units are households (household mode; residents without a household count
 * on their own) or residents (other modes).
 */
function aidCoverage(array $event): array {
    $puroks  = getDB()->query("SELECT id, name, lat, lng FROM puroks ORDER BY id")->fetchAll();
    $limit   = aidEventPuroks($event);
    $units   = aidEligibleUnits($event);
    $claimed = aidClaimedKeys((int)$event['id']);

    $eligible = $served = [];                         // purok_id => count
    foreach ($units as $key => $purokId) {
        $eligible[$purokId] = ($eligible[$purokId] ?? 0) + 1;
        if (isset($claimed[$key])) $served[$purokId] = ($served[$purokId] ?? 0) + 1;
    }

    $out = [];
    foreach ($puroks as $p) {
        if ($limit && !in_array((int)$p['id'], $limit, true)) continue;
        $el = (int)($eligible[(int)$p['id']] ?? 0);
        $sv = (int)($served[(int)$p['id']] ?? 0);
        $out[] = $p + ['eligible' => $el, 'served' => $sv, 'pct' => $el > 0 ? min(100, round($sv / $el * 100)) : ($sv > 0 ? 100 : 0)];
    }
    return $out;
}
