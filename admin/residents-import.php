<?php
/**
 * DocuNest - Import Residents from a file (CSV or Excel .xlsx)
 * Step 1: upload  ->  Step 2: preview (valid rows, duplicates, errors)  ->  Step 3: add the valid rows
 */
$page_title = 'Import Residents';
require_once __DIR__ . '/includes/sidebar.php';
requirePermission('residents.manage');

$db   = getDB();
$back = BASE_URL . 'admin/residents-import.php';

const IMPORT_MAX_ROWS  = 2000;
const IMPORT_MAX_BYTES = 5 * 1024 * 1024;

// Template columns, in order. Also the keys each parsed row is stored under.
$importColumns = [
    'first_name', 'middle_name', 'last_name', 'suffix', 'date_of_birth', 'place_of_birth',
    'gender', 'civil_status', 'nationality', 'religion', 'contact_number', 'email', 'address',
    'purok', 'employment_status', 'occupation', 'monthly_income', 'educational_attainment',
    'voter_status', 'is_pwd', 'is_senior', 'is_4ps', 'is_solo_parent', 'status',
];
// Other header spellings people use in their own spreadsheets (compared without spaces/punctuation)
$headerAliases = [
    'firstname' => 'first_name', 'givenname' => 'first_name', 'fname' => 'first_name',
    'middlename' => 'middle_name', 'mname' => 'middle_name', 'middleinitial' => 'middle_name', 'mi' => 'middle_name',
    'lastname' => 'last_name', 'surname' => 'last_name', 'familyname' => 'last_name', 'lname' => 'last_name',
    'suffix' => 'suffix', 'ext' => 'suffix', 'extension' => 'suffix', 'nameextension' => 'suffix',
    'dateofbirth' => 'date_of_birth', 'birthdate' => 'date_of_birth', 'birthday' => 'date_of_birth', 'dob' => 'date_of_birth',
    'placeofbirth' => 'place_of_birth', 'birthplace' => 'place_of_birth',
    'gender' => 'gender', 'sex' => 'gender',
    'civilstatus' => 'civil_status', 'maritalstatus' => 'civil_status',
    'nationality' => 'nationality', 'citizenship' => 'nationality',
    'religion' => 'religion',
    'contactnumber' => 'contact_number', 'contactno' => 'contact_number', 'mobile' => 'contact_number',
    'mobilenumber' => 'contact_number', 'phone' => 'contact_number', 'phonenumber' => 'contact_number', 'cellphone' => 'contact_number',
    'email' => 'email', 'emailaddress' => 'email',
    'address' => 'address', 'homeaddress' => 'address', 'street' => 'address',
    'purok' => 'purok', 'purokname' => 'purok', 'zone' => 'purok', 'sitio' => 'purok',
    'employmentstatus' => 'employment_status', 'employment' => 'employment_status',
    'occupation' => 'occupation', 'job' => 'occupation',
    'monthlyincome' => 'monthly_income', 'income' => 'monthly_income',
    'educationalattainment' => 'educational_attainment', 'education' => 'educational_attainment',
    'voterstatus' => 'voter_status', 'voter' => 'voter_status', 'registeredvoter' => 'voter_status',
    'ispwd' => 'is_pwd', 'pwd' => 'is_pwd',
    'issenior' => 'is_senior', 'senior' => 'is_senior', 'seniorcitizen' => 'is_senior',
    'is4ps' => 'is_4ps', '4ps' => 'is_4ps', '4psbeneficiary' => 'is_4ps',
    'issoloparent' => 'is_solo_parent', 'soloparent' => 'is_solo_parent',
    'status' => 'status',
];

// Allowed values, matching the Add Resident form
$allowed = [
    'suffix'                 => ['Jr.', 'Sr.', 'II', 'III', 'IV', 'V'],
    'gender'                 => ['Male', 'Female', 'Other'],
    'civil_status'           => ['Single', 'Married', 'Widowed', 'Separated', 'Divorced'],
    'employment_status'      => ['Employed', 'Self-employed', 'Unemployed', 'Student', 'Retired'],
    'educational_attainment' => ['No Formal Education', 'Elementary Level', 'Elementary Graduate', 'High School Level', 'High School Graduate', 'Vocational', 'College Level', 'College Graduate', 'Post Graduate'],
    'voter_status'           => ['Registered', 'Not Registered'],
    'status'                 => ['active', 'pending', 'inactive'],
];

/** "Date of Birth" -> "dateofbirth" */
function importHeaderKey(string $h): string {
    return preg_replace('/[^a-z0-9]/', '', strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))));
}

/** Case/punctuation-insensitive pick from a list of allowed values; '' when blank, null when not allowed. */
function importPick(string $v, array $options, array $shortcuts = []): ?string {
    $k = importHeaderKey($v);
    if ($k === '') return '';
    if (isset($shortcuts[$k])) return $shortcuts[$k];
    foreach ($options as $o) if (importHeaderKey($o) === $k) return $o;
    return null;
}

/** Yes/No column -> 1/0; null when unreadable. */
function importFlag(string $v): ?int {
    $k = importHeaderKey($v);
    if (in_array($k, ['', '0', 'no', 'n', 'false', 'hindi'], true)) return 0;
    if (in_array($k, ['1', 'yes', 'y', 'true', 'oo', 'x'], true)) return 1;
    return null;
}

/** Accepts 2001-03-25, 03/25/2001, 25-Mar-2001, March 25, 2001 and Excel date serials. Returns Y-m-d or null. */
function importDate(string $v): ?string {
    $v = trim($v);
    if (preg_match('/^(18|19|20)\d\d$/', $v)) return null;            // a bare year, not an Excel serial
    if (preg_match('/^\d{4,5}(\.\d+)?$/', $v) && (float)$v > 1000) {   // Excel serial (days since 1899-12-30)
        return (new DateTime('1899-12-30'))->modify('+' . (int)$v . ' days')->format('Y-m-d');
    }
    foreach (['Y-m-d', 'm/d/Y', 'n/j/Y', 'm-d-Y', 'Y/m/d', 'd-M-Y', 'd M Y', 'M d, Y', 'F d, Y', 'F j, Y', 'M j, Y', 'm/d/y', 'n/j/y'] as $fmt) {
        $d = DateTime::createFromFormat('!' . $fmt, $v);
        if ($d && $d->format($fmt) === $v) return $d->format('Y-m-d');
    }
    return null;
}

/** Read every row of a CSV file as arrays of strings. */
function importReadCsv(string $path): array {
    $raw = file_get_contents($path);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    // Excel in some regions saves with ; or tabs instead of commas
    $first = strtok($raw, "\n");
    $delims = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
    arsort($delims);
    $delim = array_key_first($delims);

    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $raw);
    rewind($fh);
    $rows = [];
    while (($r = fgetcsv($fh, 0, $delim)) !== false) $rows[] = array_map(fn($c) => (string)$c, $r);
    fclose($fh);
    return $rows;
}

/** Read the first worksheet of an .xlsx file as arrays of strings (no library needed). */
function importReadXlsx(string $path): array {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('The Excel file could not be opened. Save it again as .xlsx or .csv.');

    $shared = [];
    if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($xml);
        foreach ($sx->si as $si) {
            $t = isset($si->t) ? (string)$si->t : '';
            foreach ($si->r as $run) $t .= (string)$run->t;   // rich-text cells
            $shared[] = $t;
        }
    }

    // First sheet listed in the workbook (not always sheet1.xml)
    $sheetPath = 'xl/worksheets/sheet1.xml';
    $wb = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($wb !== false && $rels !== false) {
        $wbx = simplexml_load_string($wb);
        $rid = (string)($wbx->sheets->sheet[0]->attributes('r', true)->id ?? '');
        foreach (simplexml_load_string($rels)->Relationship as $rel) {
            if ((string)$rel['Id'] === $rid) {
                $target = ltrim((string)$rel['Target'], '/');
                $sheetPath = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
            }
        }
    }
    $sheet = $zip->getFromName($sheetPath);
    $zip->close();
    if ($sheet === false) throw new RuntimeException('No worksheet was found in the Excel file.');

    $rows = [];
    foreach (simplexml_load_string($sheet)->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $col = 0;
            foreach (str_split(preg_replace('/\d+/', '', (string)$c['r'])) as $ch) $col = $col * 26 + (ord($ch) - 64);
            $type = (string)$c['t'];
            if ($type === 's')             $val = $shared[(int)$c->v] ?? '';
            elseif ($type === 'inlineStr') $val = (string)$c->is->t;
            else                           $val = (string)$c->v;
            $cells[$col - 1] = $val;
        }
        if (!$cells) continue;
        $line = array_fill(0, max(array_keys($cells)) + 1, '');
        foreach ($cells as $i => $v) $line[$i] = $v;
        $rows[] = $line;
    }
    return $rows;
}

// ── Template download ─────────────────────────────────────
if (($_GET['action'] ?? '') === 'template') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="residents-import-template.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel opens it as UTF-8 (ñ in names)
    fputcsv($out, $importColumns);
    $firstPurok = (string)$db->query("SELECT name FROM puroks ORDER BY name LIMIT 1")->fetchColumn();
    fputcsv($out, ['Juan', 'Santos', 'Dela Cruz', '', '1990-05-14', 'Cebu City', 'Male', 'Married', 'Filipino', 'Roman Catholic',
                   '09171234567', '', '123 Rizal St.', $firstPurok, 'Employed', 'Farmer', '8000', 'High School Graduate',
                   'Registered', 'No', 'No', 'No', 'No', 'active']);
    fclose($out);
    exit;
}

// ── Step 3: confirm and add ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'confirm') {
    $pending = $_SESSION['resident_import'] ?? null;
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '') || !$pending || !hash_equals($pending['token'], (string)($_POST['import_token'] ?? ''))) {
        unset($_SESSION['resident_import']);
        setFlash('error', 'This import has expired. Please upload the file again.');
        redirect($back);
    }
    unset($_SESSION['resident_import']);

    $stmt = $db->prepare(
        "INSERT INTO residents
         (resident_no, first_name, middle_name, last_name, suffix, date_of_birth, place_of_birth,
          gender, civil_status, nationality, religion, contact_number, email, address, purok_id,
          employment_status, occupation, monthly_income, educational_attainment, voter_status,
          is_pwd, is_senior, is_4ps, is_solo_parent, status, approved_by, approved_at, created_at)
         VALUES
         (:resident_no,:first_name,:middle_name,:last_name,:suffix,:dob,:pob,
          :gender,:civil,:nat,:religion,:contact,:email,:address,:purok,
          :emp,:occ,:income,:edu,:voter,:pwd,:senior,:_4ps,:solo,:status,:approver,NOW(),NOW())"
    );
    $added = 0; $skipped = 0;
    try {
        $db->beginTransaction();
        foreach ($pending['rows'] as $f) {
            // Someone may have added the same person since the preview
            if (findExistingResident($f)) { $skipped++; continue; }
            $stmt->execute([
                ':resident_no' => generateResidentNo(),
                ':first_name'  => $f['first_name'],
                ':middle_name' => $f['middle_name'] ?: null,
                ':last_name'   => $f['last_name'],
                ':suffix'      => $f['suffix'] ?: null,
                ':dob'         => $f['date_of_birth'] ?: null,
                ':pob'         => $f['place_of_birth'] ?: null,
                ':gender'      => $f['gender'],
                ':civil'       => $f['civil_status'],
                ':nat'         => $f['nationality'],
                ':religion'    => $f['religion'] ?: null,
                ':contact'     => $f['contact_number'] ?: null,
                ':email'       => $f['email'] ?: null,
                ':address'     => $f['address'],
                ':purok'       => $f['purok_id'] ?: null,
                ':emp'         => $f['employment_status'] ?: null,
                ':occ'         => $f['occupation'] ?: null,
                ':income'      => $f['monthly_income'],
                ':edu'         => $f['educational_attainment'] ?: null,
                ':voter'       => $f['voter_status'],
                ':pwd'         => $f['is_pwd'],
                ':senior'      => $f['is_senior'],
                ':_4ps'        => $f['is_4ps'],
                ':solo'        => $f['is_solo_parent'],
                ':status'      => $f['status'],
                ':approver'    => $currentUser['id'],
            ]);
            $added++;
        }
        $db->commit();
        sequenceUnlock('resident_no');
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        sequenceUnlock('resident_no');
        setFlash('error', 'Import failed, no residents were added: ' . $e->getMessage());
        redirect($back);
    }
    logAudit('CREATE', 'Residents', "Imported {$added} resident(s) from file {$pending['file']}" . ($skipped ? ", skipped {$skipped} already on record" : ''));
    setFlash('success', "{$added} resident(s) added from {$pending['file']}." . ($skipped ? " {$skipped} skipped because they were added by someone else in the meantime." : ''));
    redirect(BASE_URL . 'admin/residents.php');
}

// ── Step 2: read the uploaded file and check each row ─────
$preview = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'upload') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Security token invalid.');
        redirect($back);
    }
    $file = $_FILES['import_file'] ?? null;
    $ext  = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        setFlash('error', 'Please choose a file to upload.');
        redirect($back);
    }
    if (!in_array($ext, ['csv', 'xlsx'], true)) {
        setFlash('error', 'Only .csv and .xlsx files can be imported. For an old .xls file, open it in Excel and save it as .xlsx.');
        redirect($back);
    }
    if ($file['size'] > IMPORT_MAX_BYTES) {
        setFlash('error', 'The file is larger than 5 MB.');
        redirect($back);
    }

    try {
        $sheet = $ext === 'xlsx' ? importReadXlsx($file['tmp_name']) : importReadCsv($file['tmp_name']);
    } catch (Exception $e) {
        setFlash('error', $e->getMessage());
        redirect($back);
    }

    // Header row: map each column to a field
    $header = array_shift($sheet) ?? [];
    $colMap = [];
    foreach ($header as $i => $h) {
        $k = importHeaderKey($h);
        if (isset($headerAliases[$k]) && !in_array($headerAliases[$k], $colMap, true)) $colMap[$i] = $headerAliases[$k];
    }
    $missing = array_diff(['first_name', 'last_name'], $colMap);
    if ($missing) {
        setFlash('error', 'The first row of the file must be the column headings, including first_name and last_name. Download the template to see the expected columns.');
        redirect($back);
    }

    $purokIds = [];
    foreach ($db->query("SELECT id, name FROM puroks")->fetchAll() as $p) $purokIds[importHeaderKey($p['name'])] = (int)$p['id'];

    $valid = []; $duplicates = []; $errors = []; $seen = [];
    $rowNo = 1;
    foreach ($sheet as $line) {
        $rowNo++;
        $raw = array_fill_keys($importColumns, '');
        foreach ($colMap as $i => $field) $raw[$field] = trim((string)($line[$i] ?? ''));
        if (implode('', $raw) === '') continue;   // blank line
        if (count($valid) + count($duplicates) + count($errors) >= IMPORT_MAX_ROWS) {
            setFlash('error', 'The file has more than ' . IMPORT_MAX_ROWS . ' residents. Split it into smaller files.');
            redirect($back);
        }

        $problems = [];
        $name = trim($raw['first_name'] . ' ' . $raw['last_name']);
        if ($raw['first_name'] === '') $problems[] = 'First name is missing';
        if ($raw['last_name'] === '')  $problems[] = 'Last name is missing';
        if ($raw['address'] === '')    $problems[] = 'Address is missing';

        $dob = '';
        if ($raw['date_of_birth'] !== '') {
            $dob = importDate($raw['date_of_birth']);
            if ($dob === null)               $problems[] = "Birth date \"{$raw['date_of_birth']}\" is not a date (use YYYY-MM-DD)";
            elseif ($dob > date('Y-m-d'))    $problems[] = 'Birth date is in the future';
        }

        $gender = importPick($raw['gender'], $allowed['gender'], ['m' => 'Male', 'f' => 'Female', 'lalaki' => 'Male', 'babae' => 'Female']);
        if ($gender === '')       $problems[] = 'Gender is missing';
        elseif ($gender === null) $problems[] = "Gender \"{$raw['gender']}\" should be Male, Female or Other";

        $civil = importPick($raw['civil_status'], $allowed['civil_status'], ['s' => 'Single', 'm' => 'Married', 'w' => 'Widowed']);
        if ($civil === '')       $problems[] = 'Civil status is missing';
        elseif ($civil === null) $problems[] = "Civil status \"{$raw['civil_status']}\" should be one of: " . implode(', ', $allowed['civil_status']);

        $picked = [];
        foreach (['suffix', 'employment_status', 'educational_attainment', 'voter_status', 'status'] as $field) {
            $shortcuts = $field === 'voter_status' ? ['yes' => 'Registered', 'y' => 'Registered', 'no' => 'Not Registered', 'n' => 'Not Registered']
                       : ($field === 'suffix' ? ['jr' => 'Jr.', 'sr' => 'Sr.', '2nd' => 'II', '3rd' => 'III'] : []);
            $picked[$field] = importPick($raw[$field], $allowed[$field], $shortcuts);
            if ($picked[$field] === null) $problems[] = ucfirst(str_replace('_', ' ', $field)) . " \"{$raw[$field]}\" should be one of: " . implode(', ', $allowed[$field]);
        }

        $flags = [];
        foreach (['is_pwd' => 'PWD', 'is_senior' => 'Senior', 'is_4ps' => '4Ps', 'is_solo_parent' => 'Solo parent'] as $field => $label) {
            $flags[$field] = importFlag($raw[$field]);
            if ($flags[$field] === null) $problems[] = "{$label} \"{$raw[$field]}\" should be Yes or No";
        }

        $purokId = 0;
        if ($raw['purok'] !== '') {
            $purokId = $purokIds[importHeaderKey($raw['purok'])] ?? 0;
            if (!$purokId) $problems[] = "Purok \"{$raw['purok']}\" does not exist (add it under Puroks first)";
        }

        $income = str_replace([',', '₱', 'PHP', ' '], '', $raw['monthly_income']);
        if ($income !== '' && (!is_numeric($income) || $income < 0)) $problems[] = "Monthly income \"{$raw['monthly_income']}\" is not a number";

        if ($raw['email'] !== '' && !filter_var($raw['email'], FILTER_VALIDATE_EMAIL)) $problems[] = "Email \"{$raw['email']}\" is not valid";

        if ($problems) {
            $errors[] = ['row' => $rowNo, 'name' => $name, 'problems' => $problems];
            continue;
        }

        $fields = [
            'first_name'             => sanitize($raw['first_name']),
            'middle_name'            => sanitize($raw['middle_name']),
            'last_name'              => sanitize($raw['last_name']),
            'suffix'                 => $picked['suffix'],
            'date_of_birth'          => $dob,
            'place_of_birth'         => sanitize($raw['place_of_birth']),
            'gender'                 => $gender,
            'civil_status'           => $civil,
            'nationality'            => sanitize($raw['nationality'] ?: 'Filipino'),
            'religion'               => sanitize($raw['religion']),
            'contact_number'         => sanitize($raw['contact_number']),
            'email'                  => sanitize($raw['email']),
            'address'                => sanitize($raw['address']),
            'purok_id'               => $purokId,
            'purok_name'             => $raw['purok'],
            'employment_status'      => $picked['employment_status'],
            'occupation'             => sanitize($raw['occupation']),
            'monthly_income'         => (float)($income ?: 0),
            'educational_attainment' => $picked['educational_attainment'],
            'voter_status'           => $picked['voter_status'] ?: 'Not Registered',
            'status'                 => $picked['status'] ?: 'active',
        ] + $flags;

        // Same person twice in the file, or already on record
        $key = residentMatchKey($fields['first_name']) . '|' . residentMatchKey($fields['last_name']) . '|' . residentMatchKey($fields['suffix']) . '|' . $dob;
        if ($dob !== '' && isset($seen[$key])) {
            $duplicates[] = ['row' => $rowNo, 'name' => $name, 'reason' => "Same person as row {$seen[$key]} of this file"];
            continue;
        }
        if ($dup = findExistingResident($fields)) {
            $duplicates[] = ['row' => $rowNo, 'name' => $name, 'reason' => 'Already on record' . ($dup['resident_no'] ? " as {$dup['resident_no']}" : '') . " ({$dup['status']})"];
            continue;
        }
        if ($dob !== '') $seen[$key] = $rowNo;
        $valid[] = ['row' => $rowNo] + $fields;
    }

    $token = bin2hex(random_bytes(16));
    $_SESSION['resident_import'] = ['token' => $token, 'file' => basename($file['name']), 'rows' => $valid];
    $preview = ['file' => basename($file['name']), 'token' => $token, 'valid' => $valid, 'duplicates' => $duplicates, 'errors' => $errors];
}
?>

<div class="page-head">
  <div>
    <h1 class="page-title">Import Residents</h1>
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb mb-0">
        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/residents.php">Residents</a></li>
        <li class="breadcrumb-item active">Import</li>
      </ol>
    </nav>
  </div>
  <a href="<?= BASE_URL ?>admin/residents.php" class="btn btn-outline-secondary btn-sm">
    <i class="fas fa-arrow-left me-1"></i>Back to List
  </a>
</div>

<?php if (!$preview): ?>
<div class="row g-4">
  <div class="col-lg-6">
    <div class="card">
      <div class="card-header"><i class="fas fa-file-arrow-up me-2 text-primary"></i>Upload a file</div>
      <div class="card-body">
        <form method="POST" enctype="multipart/form-data" data-loading>
          <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_action" value="upload">
          <label class="form-label" for="import_file">Resident list (.xlsx or .csv, up to 5 MB)</label>
          <input type="file" name="import_file" id="import_file" class="form-control mb-3" accept=".csv,.xlsx" required>
          <button type="submit" class="btn btn-primary"><i class="fas fa-magnifying-glass me-2"></i>Check file</button>
          <p class="text-muted small mt-3 mb-0">Nothing is saved yet. You will see which rows will be added, which are already on record, and which have problems before you confirm.</p>
        </form>
      </div>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="card">
      <div class="card-header"><i class="fas fa-circle-info me-2 text-primary"></i>How to prepare the file</div>
      <div class="card-body small">
        <ol class="ps-3 mb-3">
          <li>Download the template and open it in Excel or Google Sheets.</li>
          <li>Keep the first row as the column headings. Put one resident on each row below it.</li>
          <li>Save it as <strong>.xlsx</strong> or <strong>.csv</strong> and upload it here.</li>
        </ol>
        <a href="<?= BASE_URL ?>admin/residents-import.php?action=template" class="btn btn-outline-success btn-sm mb-3" data-no-spa download>
          <i class="fas fa-file-csv me-1"></i>Download template
        </a>
        <ul class="ps-3 mb-0 text-muted">
          <li>Required: <strong>first_name, last_name, gender, civil_status, address</strong>. Every other column can be left blank or left out.</li>
          <li>Dates: <code>YYYY-MM-DD</code> (e.g. 1990-05-14) or a normal Excel date.</li>
          <li>Purok must match a purok name already in the system.</li>
          <li>PWD, Senior, 4Ps, Solo parent: <em>Yes</em> or <em>No</em>.</li>
          <li>Status defaults to <em>active</em>. Resident numbers are assigned automatically.</li>
          <li>People already on record (same name and birth date) are skipped, never duplicated.</li>
        </ul>
      </div>
    </div>
  </div>
</div>

<?php else: ?>
<?php $nValid = count($preview['valid']); $nDup = count($preview['duplicates']); $nErr = count($preview['errors']); ?>
<div class="card mb-3">
  <div class="card-body d-flex flex-wrap align-items-center gap-3">
    <div class="me-auto">
      <div class="fw-semibold"><i class="fas fa-file me-1 text-muted"></i><?= htmlspecialchars($preview['file']) ?></div>
      <div class="small text-muted mt-1">
        <span class="status-chip is-ok"><i class="fas fa-check" aria-hidden="true"></i><?= $nValid ?> ready to add</span>
        <span class="status-chip is-warn ms-1"><i class="fas fa-clone" aria-hidden="true"></i><?= $nDup ?> already on record</span>
        <span class="status-chip <?= $nErr ? 'is-bad' : 'is-ok' ?> ms-1"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><?= $nErr ?> with problems</span>
      </div>
    </div>
    <a href="<?= $back ?>" class="btn btn-outline-secondary btn-sm">Upload a different file</a>
    <?php if ($nValid): ?>
    <form method="POST" data-loading>
      <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
      <input type="hidden" name="form_action" value="confirm">
      <input type="hidden" name="import_token" value="<?= $preview['token'] ?>">
      <button class="btn btn-primary btn-sm" data-confirm="Add <?= $nValid ?> resident(s) to the records?<?= $nErr || $nDup ? ' Rows with problems and people already on record will be skipped.' : '' ?>">
        <i class="fas fa-user-plus me-1"></i>Add <?= $nValid ?> resident<?= $nValid === 1 ? '' : 's' ?>
      </button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php if ($nErr): ?>
<div class="card mb-3">
  <div class="card-header"><i class="fas fa-triangle-exclamation me-2 text-danger"></i>Rows with problems (will be skipped)</div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-sm mb-0 align-middle">
        <thead class="table-light"><tr><th>Row</th><th>Name</th><th>What to fix</th></tr></thead>
        <tbody>
          <?php foreach ($preview['errors'] as $e): ?>
          <tr>
            <td class="tabular"><?= $e['row'] ?></td>
            <td class="fw-semibold"><?= htmlspecialchars($e['name'] ?: '(no name)') ?></td>
            <td class="small"><?= htmlspecialchars(implode('; ', $e['problems'])) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <div class="card-footer small text-muted">Fix these rows in your file and upload it again; people already added will be skipped automatically.</div>
</div>
<?php endif; ?>

<?php if ($nDup): ?>
<div class="card mb-3">
  <div class="card-header"><i class="fas fa-clone me-2 text-warning"></i>Already on record (will be skipped)</div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-sm mb-0 align-middle">
        <thead class="table-light"><tr><th>Row</th><th>Name</th><th>Reason</th></tr></thead>
        <tbody>
          <?php foreach ($preview['duplicates'] as $d): ?>
          <tr>
            <td class="tabular"><?= $d['row'] ?></td>
            <td class="fw-semibold"><?= htmlspecialchars($d['name']) ?></td>
            <td class="small"><?= htmlspecialchars($d['reason']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($nValid): ?>
<div class="card">
  <div class="card-header"><i class="fas fa-check me-2 text-success"></i>Ready to add</div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-sm table-hover mb-0 align-middle">
        <thead class="table-light">
          <tr><th>Row</th><th>Full Name</th><th>Birth Date</th><th>Gender</th><th>Civil Status</th><th>Address</th><th>Purok</th><th>Status</th></tr>
        </thead>
        <tbody>
          <?php foreach ($preview['valid'] as $r): /* fields are already sanitize()d, as in the Add form */ ?>
          <tr>
            <td class="tabular"><?= $r['row'] ?></td>
            <td class="fw-semibold"><?= $r['first_name'] . ' ' . ($r['middle_name'] ? $r['middle_name'] . ' ' : '') . $r['last_name'] . ($r['suffix'] ? ' ' . $r['suffix'] : '') ?></td>
            <td class="text-nowrap"><?= $r['date_of_birth'] ? formatDate($r['date_of_birth']) : '<span class="text-muted">-</span>' ?></td>
            <td><?= $r['gender'] ?></td>
            <td><?= $r['civil_status'] ?></td>
            <td><?= $r['address'] ?></td>
            <td class="text-nowrap"><?= htmlspecialchars($r['purok_name'] ?: '-') ?></td>
            <td><span class="badge badge-status-<?= $r['status'] ?>"><?= ucfirst($r['status']) ?></span></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
