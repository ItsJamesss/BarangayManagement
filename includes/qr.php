<?php
/**
 * DocuNest - Signed QR tokens
 *
 * Certificates and resident passes carry a QR code with a compact token:
 *     DN1.<base64url(JSON payload)>.<base64url(ECDSA P-256 signature, r||s)>
 * The signature covers the ASCII text "DN1.<payload>". Anyone with the public
 * key can verify it offline; the verify page also checks the live record status.
 *
 * The private key never leaves the barangay hall server (storage/keys, not web
 * accessible). The public key is stored in settings so it syncs to the cloud copy.
 */

require_once __DIR__ . '/functions.php';

const QR_TOKEN_PREFIX = 'DN1';

function b64urlEncode(string $bin): string {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}
function b64urlDecode(string $s): string|false {
    return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
}

/** OpenSSL on Windows needs an explicit openssl.cnf for key generation. */
function opensslConfigArgs(): array {
    $candidates = array_filter([
        getenv('OPENSSL_CONF') ?: null,
        dirname(php_ini_loaded_file() ?: '') . '/extras/openssl/openssl.cnf',
        'C:/xampp/php/extras/openssl/openssl.cnf',
        'C:/xampp/apache/conf/openssl.cnf',
    ]);
    foreach ($candidates as $c) {
        if (is_file($c)) return ['config' => $c];
    }
    return [];
}

function qrKeyDir(): string {
    return __DIR__ . '/../storage/keys/';
}

/** Create the signing key pair on first use (hall server only). */
function qrEnsureKeys(): void {
    $priv = qrKeyDir() . 'qr_signing_private.pem';
    if (is_file($priv)) return;
    if (isCloudNode()) throw new RuntimeException('Signing keys are only generated on the barangay hall server.');

    if (!is_dir(qrKeyDir())) mkdir(qrKeyDir(), 0700, true);
    $cfg = opensslConfigArgs() + ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $key = openssl_pkey_new($cfg);
    if (!$key) throw new RuntimeException('Could not create QR signing key: ' . openssl_error_string());
    openssl_pkey_export($key, $pem, null, $cfg);
    file_put_contents($priv, $pem);

    $pub = openssl_pkey_get_details($key)['key'];
    getDB()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('qr_public_key', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
           ->execute([$pub]);
}

function qrPublicKeyPem(): string {
    static $pem = null;
    if ($pem !== null) return $pem;
    $pem = getSetting('qr_public_key');
    if (!isCloudNode()) {
        // The hall server signs with its private key file, so publish the public key of that file.
        // A database restore or reinstall can leave the setting holding an older key pair's
        // public key, which would make every document fail verification.
        qrEnsureKeys();
        $own = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents(qrKeyDir() . 'qr_signing_private.pem')))['key'];
        if (trim($own) !== trim($pem)) {
            getDB()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('qr_public_key', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                   ->execute([$own]);
            $pem = $own;
        }
    }
    return $pem;
}

/** Public key as uncompressed point coordinates (hex), for the JavaScript verifier. */
function qrPublicXY(): ?array {
    $pem = qrPublicKeyPem();
    if ($pem === '') return null;
    $d = openssl_pkey_get_details(openssl_pkey_get_public($pem));
    return ['x' => bin2hex(str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT)),
            'y' => bin2hex(str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT))];
}

/** Short fingerprint printed on documents so the key can be checked by eye. */
function qrKeyFingerprint(): string {
    $xy = qrPublicXY();
    return $xy ? strtoupper(implode('-', str_split(substr(hash('sha256', $xy['x'] . $xy['y']), 0, 16), 4))) : '';
}

/* DER <-> raw (r||s) ECDSA signature conversion */
function ecdsaDerToRaw(string $der): string {
    $pos = 2;                                   // SEQUENCE tag + length (sig < 128 bytes)
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$pos + 1]);
        $int = substr($der, $pos + 2, $len);
        $int = ltrim($int, "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $out;
}
function ecdsaRawToDer(string $raw): string {
    $enc = function (string $int): string {
        $int = ltrim($int, "\0");
        if ($int === '' || ord($int[0]) & 0x80) $int = "\0" . $int;
        return "\x02" . chr(strlen($int)) . $int;
    };
    $body = $enc(substr($raw, 0, 32)) . $enc(substr($raw, 32, 32));
    return "\x30" . chr(strlen($body)) . $body;
}

/** Sign a payload and return the compact token. */
function qrSign(array $payload): string {
    qrEnsureKeys();
    $signed = QR_TOKEN_PREFIX . '.' . b64urlEncode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $key = openssl_pkey_get_private(file_get_contents(qrKeyDir() . 'qr_signing_private.pem'));
    if (!openssl_sign($signed, $der, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('QR signing failed.');
    return $signed . '.' . b64urlEncode(ecdsaDerToRaw($der));
}

/** Verify a token; returns the payload or null if the signature is invalid. */
function qrVerify(string $token): ?array {
    $parts = explode('.', trim($token));
    if (count($parts) !== 3 || $parts[0] !== QR_TOKEN_PREFIX) return null;
    $sig = b64urlDecode($parts[2]);
    $json = b64urlDecode($parts[1]);
    $pem = qrPublicKeyPem();
    if ($sig === false || strlen($sig) !== 64 || $json === false || $pem === '') return null;
    $ok = openssl_verify($parts[0] . '.' . $parts[1], ecdsaRawToDer($sig), openssl_pkey_get_public($pem), OPENSSL_ALGO_SHA256);
    if ($ok !== 1) return null;
    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
}

/** Public URL encoded in QR codes (cloud address if configured, so scanners anywhere can open it). */
function qrVerifyUrl(string $token): string {
    $base = rtrim(getSetting('public_base_url') ?: BASE_URL, '/') . '/';
    return $base . 'verify.php?t=' . $token;
}

/** Token for a certificate request row (with purok_name). */
function certificateToken(array $req): string {
    require_once __DIR__ . '/certificates.php';
    return qrSign([
        't' => 'C',
        'r' => $req['reference_no'],
        'k' => $req['cert_type'],
        'n' => certNameFirst($req),
        'd' => $req['issue_date'],
        'b' => html_entity_decode(getSetting('barangay_name', 'Barangay Mahayahay')),
    ]);
}

/** Token for a resident's QR citizen pass. */
function residentPassToken(array $r): string {
    return qrSign([
        't' => 'P',
        'r' => $r['resident_no'],
        'n' => mb_strtoupper(trim($r['first_name'] . ' ' . ($r['middle_name'] ? mb_substr($r['middle_name'], 0, 1) . '. ' : '') . $r['last_name']), 'UTF-8'),
        'p' => $r['purok_name'] ?? '',
        'h' => $r['household_no'] ?? '',
        'd' => date('Y-m-d'),
        'b' => html_entity_decode(getSetting('barangay_name', 'Barangay Mahayahay')),
    ]);
}
