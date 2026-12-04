<?php
/**
 * DocuNest - Public portal counters (read-only, aggregate counts only).
 * Polled by assets/js/portal.js to keep the home-page hero numbers live.
 * Returns no personal data: just three totals already shown on the portal.
 * The totals are cached for a few seconds (portalStats()) so many visitors
 * polling at once cost the database one set of queries.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
session_write_close();                          // read-only: don't hold the visitor's session lock

header('Content-Type: application/json');
header('Cache-Control: no-store');

$out = ['residents' => null, 'households' => null, 'pendingRequests' => null, 'at' => date('c')];
try {
    $out = portalStats() + $out;
} catch (Exception $e) {
    http_response_code(503);
}
echo json_encode($out);
