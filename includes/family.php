<?php
/**
 * DocuNest - "My Family": a parent in a household manages family members who
 * cannot use their own account.
 *
 * Who can manage: the household head, and members recorded as Father, Mother or Spouse.
 * Who can be managed (same household, active record):
 *   - children under 18, automatically;
 *   - adults (e.g. seniors) only after barangay staff record their consent
 *     (residents.family_managed = 1), as the Data Privacy Act requires.
 * A child who turns 18 drops off the list until staff record consent.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/aid.php';

const FAMILY_MANAGER_ROLES = ['Father', 'Mother', 'Spouse'];
const FAMILY_ADULT_AGE     = 18;

function familyAge(?string $dob): ?int {
    if (empty($dob)) return null;
    try { return (new DateTime($dob))->diff(new DateTime('today'))->y; } catch (Exception $e) { return null; }
}

/**
 * Household, whether $managerRid may manage family, and every other active member with
 * 'role', 'age', 'manageable' (bool) and 'reason' (why not, when not manageable).
 */
function familyContext(int $managerRid): array {
    $out = ['household' => null, 'is_manager' => false, 'members' => []];
    if ($managerRid <= 0) return $out;
    $ctx = aidResolveResident($managerRid);
    if (!$ctx || !$ctx['household']) return $out;

    $hh = $ctx['household'];
    $st = getDB()->prepare("SELECT resident_id, relationship FROM household_members WHERE household_id = ?");
    $st->execute([$hh['id']]);
    $rel = $st->fetchAll(PDO::FETCH_KEY_PAIR);

    $purokNames = getDB()->query("SELECT id, name FROM puroks")->fetchAll(PDO::FETCH_KEY_PAIR);

    $headId = (int)$hh['head_resident_id'];
    $out['household']  = $hh;
    $out['is_manager'] = $managerRid === $headId || in_array($rel[$managerRid] ?? '', FAMILY_MANAGER_ROLES, true);

    foreach ($ctx['members'] as $m) {
        $id = (int)$m['id'];
        if ($id === $managerRid) continue;
        $age = familyAge($m['date_of_birth'] ?? null);
        $m['role'] = $id === $headId ? 'Head of household' : ($rel[$id] ?? 'Member');
        $m['purok_name']   = $purokNames[$m['purok_id']] ?? null;   // used by the Citizen Pass QR
        $m['household_no'] = $hh['household_no'];
        $m['age']  = $age;
        if (!empty($m['family_managed'])) {
            $m['manageable'] = true;  $m['reason'] = null;
        } elseif ($age !== null && $age < FAMILY_ADULT_AGE) {
            $m['manageable'] = true;  $m['reason'] = null;
        } elseif ($age === null) {
            $m['manageable'] = false; $m['reason'] = 'No birth date on record. Ask the barangay hall to update it.';
        } else {
            $m['manageable'] = false; $m['reason'] = 'Adult family member. They can sign up for their own account, or give consent at the barangay hall so you can help them here.';
        }
        $out['members'][] = $m;
    }
    usort($out['members'], fn($a, $b) => [$b['manageable'], $a['last_name'], $a['first_name']] <=> [$a['manageable'], $b['last_name'], $b['first_name']]);
    return $out;
}

/** The manageable family member with this id (with purok_name), or null if not allowed. */
function familyManagedMember(int $managerRid, int $targetRid): ?array {
    $ctx = familyContext($managerRid);
    if (!$ctx['is_manager']) return null;
    foreach ($ctx['members'] as $m) {
        if ((int)$m['id'] === $targetRid && $m['manageable']) return $m;
    }
    return null;
}
