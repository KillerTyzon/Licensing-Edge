<?php

/**
 * DLE Middleware - Local-First Licensing
 */
date_default_timezone_set('Asia/Kolkata');

// --- 1. Database Configuration ---
$db_config = [
    'host'    => 'mariadb',
    'dbname'  => getenv('MYSQL_DATABASE'),
    'user'    => getenv('MYSQL_USER'),
    'pass'    => getenv('MYSQL_PASSWORD'),
];

try {
    $dsn = "mysql:host={$db_config['host']};dbname={$db_config['dbname']};charset=utf8mb4";
    $pdo = new PDO($dsn, $db_config['user'], $db_config['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Exception $e) {
    header('HTTP/1.1 500 Internal Server Error');
    die("DB Connection Failed: " . $e->getMessage());
}

// --- 2. Identify the Real Client IP ---
$realClientIp = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'];
if (strpos($realClientIp, ',') !== false) {
    $ips = explode(',', $realClientIp);
    $realClientIp = trim($ips[0]);
}

// --- 3. Helper Functions ---

function formatToXML($p)
{
    $status = ($p['status'] === 'Active') ? 'Active' : 'Invalid';
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<licensing>' . "\n";
    $xml .= '    <status>' . $status . '</status>' . "\n";
    $xml .= '    <description>' . ($p['status'] ?? 'Unknown') . '</description>' . "\n";
    $xml .= '    <registeredname>' . htmlspecialchars($p['clientname'] ?? '') . '</registeredname>' . "\n";
    $xml .= '    <companyname>' . htmlspecialchars($p['companyname'] ?? '') . '</companyname>' . "\n";
    $xml .= '    <email>' . htmlspecialchars($p['email'] ?? '') . '</email>' . "\n";
    $xml .= '    <serviceid>' . ($p['id'] ?? $p['serviceid'] ?? '') . '</serviceid>' . "\n";
    $xml .= '    <productid>' . ($p['pid'] ?? $p['productid'] ?? '') . '</productid>' . "\n";
    $xml .= '    <productname>' . htmlspecialchars($p['name'] ?? $p['productname'] ?? '') . '</productname>' . "\n";
    $xml .= '    <regdate>' . ($p['regdate'] ?? '') . '</regdate>' . "\n";
    $xml .= '    <nextduedate>' . ($p['nextduedate'] ?? '') . '</nextduedate>' . "\n";
    $xml .= '    <billingcycle>' . ($p['billingcycle'] ?? '') . '</billingcycle>' . "\n";

    // Handle potential arrays for domain and IP
    $domain = is_array($p['domain'] ?? null) ? json_encode($p['domain']) : ($p['domain'] ?? $p['validdomain'] ?? '');
    $ips = is_array($p['assignedips'] ?? null) ? implode(',', $p['assignedips']) : ($p['assignedips'] ?? $p['validip'] ?? '');

    $xml .= '    <validdomain>' . htmlspecialchars($domain) . '</validdomain>' . "\n";
    $xml .= '    <validip>' . htmlspecialchars($ips) . '</validip>' . "\n";
    $xml .= '    <validdirectory>' . ($p['validdirectory'] ?? '') . '</validdirectory>' . "\n";

    // Enrichment Fields
    $xml .= '    <firstpaymentamount>' . ($p['firstpaymentamount'] ?? '0.00') . '</firstpaymentamount>' . "\n";
    $xml .= '    <amount>' . ($p['recurringamount'] ?? $p['amount'] ?? '0.00') . '</amount>' . "\n";
    $xml .= '    <paymentmethod>' . htmlspecialchars($p['paymentmethod'] ?? '') . '</paymentmethod>' . "\n";

    // Support & Updates Logic
    $supportStatus = 'Expired';
    $nextDue = strtotime($p['nextduedate'] ?? '0000-00-00');
    if (($p['status'] ?? '') === 'Active' && ($nextDue >= time() || $nextDue <= 0)) {
        $supportStatus = 'Active';
    }
    $xml .= '    <support_updates>' . $supportStatus . '</support_updates>' . "\n";

    // Handle potential arrays from WHMCS API
    $configoptions = is_array($p['configoptions'] ?? null) ? json_encode($p['configoptions']) : ($p['configoptions'] ?? '');
    $customfields = is_array($p['customfields'] ?? null) ? json_encode($p['customfields']) : ($p['customfields'] ?? '');
    $addons = is_array($p['addons'] ?? null) ? json_encode($p['addons']) : ($p['addons'] ?? '');

    $xml .= '    <configoptions>' . htmlspecialchars($configoptions) . '</configoptions>' . "\n";
    $xml .= '    <customfields>' . htmlspecialchars($customfields) . '</customfields>' . "\n";
    $xml .= '    <addons>' . htmlspecialchars($addons) . '</addons>' . "\n";

    // Fetch Secret Key dynamically from WHMCS
    $pid = $p['pid'] ?? $p['productid'] ?? 0;
    $secretKey = '';
    if ($pid) {
        $url = "https://sapphive.com/includes/api.php";
        $postData = [
            'identifier' => getenv('IDENTIFIER'),
            'secret'     => getenv('API_SECRET'),
            'action'       => 'GetProductSecret',
            'pid'          => $pid,
            'auth_key'     => getenv('AUTH_SECRET'),
            'responsetype' => 'json',
        ];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $sResponse = curl_exec($ch);
        curl_close($ch);
        $sData = json_decode($sResponse, true);
        $secretKey = $sData['secret'] ?? '';
    }

    $xml .= '    <md5hash>' . md5($p['licensekey'] . ($p['assignedips'] ?? $p['validip'] ?? '') . $secretKey) . '</md5hash>' . "\n";
    $xml .= '</licensing>';
    return $xml;
}

function syncLicenseFromAPI($licenseKey)
{
    $url = "https://sapphive.com/includes/api.php";
    $baseParams = [
        'username'     => getenv('IDENTIFIER'),
        'password'     => getenv('API_SECRET'),
        'responsetype' => 'json',
    ];

    // Try Products first
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(array_merge($baseParams, ['action' => 'GetClientsProducts'])));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    $response = curl_exec($ch);
    $data = json_decode($response, true);
    if (isset($data['products']['product'])) {
        foreach ($data['products']['product'] as $p) {
            $checkKey = $p['licensekey'] ?? $p['domain'] ?? '';
            if ($checkKey === $licenseKey) {
                $p['licensekey'] = $checkKey; // Ensure it's set for formatToXML
                return $p;
            }
        }
    }

    // Try Addons next
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(array_merge($baseParams, ['action' => 'GetClientsAddons'])));
    $response = curl_exec($ch);
    $data = json_decode($response, true);
    if (isset($data['addons']['addon'])) {
        foreach ($data['addons']['addon'] as $p) {
            $checkKey = $p['licensekey'] ?? $p['domain'] ?? $p['notes'] ?? '';
            if ($checkKey === $licenseKey) {
                $p['licensekey'] = $checkKey;
                return $p;
            }
        }
    }

    curl_close($ch);
    return null;
}

// --- 4. Handle Reissue/Clear Cache Hook ---
if (isset($_POST['action']) && $_POST['action'] === 'clear_cache') {
    // DEBUG LOGGING
    $logFile = 'reissue_debug.log';
    $recAuth = $_SERVER['HTTP_X_DLE_AUTH'] ?? 'MISSING';
    $envAuth = getenv('AUTH_SECRET');
    $licId = $_POST['license_id'] ?? 'NULL';
    
    $logEntry = date('Y-m-d H:i:s') . " | ID: $licId | AuthReceived: " . substr($recAuth, 0, 5) . "... | AuthMatch: " . ($recAuth === $envAuth ? 'YES' : 'NO') . "\n";
    file_put_contents($logFile, $logEntry, FILE_APPEND);

    if ($recAuth !== $envAuth) {
        file_put_contents($logFile, "ERROR: Auth Failed\n", FILE_APPEND);
        die("403 Forbidden");
    }

    $licenseId = $_POST['license_id'] ?? '';
    if ($licenseId) {
        // Reset local validation fields on reissue
        $stmt = $pdo->prepare("UPDATE licenses SET local_valid_domain = NULL, local_valid_ip = NULL, local_valid_directory = NULL, local_status = 'Reissued' WHERE service_id = ?");
        $stmt->execute([$licenseId]);
        
        // Log rows affected
        file_put_contents($logFile, "SUCCESS: Rows updated: " . $stmt->rowCount() . "\n", FILE_APPEND);
    }
    die("SUCCESS: Cache Clear Received");
}

// --- 5. Client License Check ---
$licenseKey = $_POST['licensekey'] ?? '';
if (empty($licenseKey)) die("Invalid Request: Missing License Key");

// Capture incoming validation data
$checkDomain = $_POST['domain'] ?? '';
$checkIp = $_POST['ip'] ?? '';
$checkDir = $_POST['dir'] ?? '';

$stmt = $pdo->prepare("SELECT * FROM licenses WHERE license_key = ?");
$stmt->execute([$licenseKey]);
$cached = $stmt->fetch();

if ($cached) {
    // Logic for Reissued/New Licenses
    if ($cached['local_status'] === 'Reissued' || empty($cached['local_valid_domain'])) {
        // First check after reissue: Capture and Lock these details
        $stmt = $pdo->prepare("UPDATE licenses SET local_valid_domain = ?, local_valid_ip = ?, local_valid_directory = ?, local_status = 'Active' WHERE license_key = ?");
        $stmt->execute([$checkDomain, $checkIp, $checkDir, $licenseKey]);

        // Update local cache to reflect new active status immediately
        $cached['local_valid_domain'] = $checkDomain;
        $cached['local_valid_ip'] = $checkIp;
        $cached['local_valid_directory'] = $checkDir;
        $cached['local_status'] = 'Active';

        // Send these captured details back to WHMCS to update the remote license
        $url = "https://sapphive.com/includes/api.php";
        $postData = [
            'username'     => getenv('IDENTIFIER'),
            'password'     => getenv('API_SECRET'),
            'action'       => 'UpdateLicenseDetails',
            'service_id'   => $cached['service_id'],
            'domain'       => $checkDomain,
            'ip'           => $checkIp,
            'dir'          => $checkDir,
            'auth_key'     => getenv('AUTH_SECRET'),
            'responsetype' => 'json',
        ];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $updateResponse = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        // Store debug info to inject into XML later
        $debugInfo = "Action: " . $postData['action'] . " | Response: " . ($updateResponse ?: "EMPTY") . " | Curl: " . ($curlError ?: "None");
    } else {
        $debugInfo = "No Update Triggered (Status: {$cached['local_status']}, Domain: {$cached['local_valid_domain']})";
    }

    // Validate against stored local details
    $validDomain = $cached['local_valid_domain'];
    $validIp = $cached['local_valid_ip'];
    $validDir = $cached['local_valid_directory'];

    // Simple validation logic (can be expanded)
    $isValid = true;
    if ($validDomain && $checkDomain && strpos($checkDomain, $validDomain) === false) $isValid = false;
    if ($validIp && $checkIp && strpos($checkIp, $validIp) === false) $isValid = false;
    if ($validDir && $checkDir && strpos($checkDir, $validDir) === false) $isValid = false;

    if (!$isValid) {
        header('Content-Type: text/xml');
        echo '<?xml version="1.0" encoding="UTF-8"?><licensing><status>Invalid</status><description>Domain/IP Mismatch</description></licensing>';
        exit;
    }

    $xml = $cached['raw_xml'];

    // Recalculate MD5 Hash dynamically based on current request
    // We need the secret key for this product to generate a valid hash for the client's IP
    $pid = 0;
    if (preg_match('/<productid>(.*?)<\/productid>/', $xml, $matches)) {
        $pid = (int)$matches[1];
    }

    $secretKey = '';
    if ($pid) {
        // Try to fetch from local DB first
        $stmt = $pdo->prepare("SELECT secret_key FROM product_secrets WHERE product_id = ?");
        $stmt->execute([$pid]);
        $secretRow = $stmt->fetch();
        
        if ($secretRow) {
            $secretKey = $secretRow['secret_key'];
        } else {
            // Fallback to API if not found locally (should be rare if sync is running)
            $url = "https://sapphive.com/includes/api.php";
            $postData = [
                'identifier'     => getenv('IDENTIFIER'),
                'secret'     => getenv('API_SECRET'),
                'action'       => 'GetProductSecret',
                'pid'          => $pid,
                'auth_key'     => getenv('AUTH_SECRET'),
                'responsetype' => 'json',
            ];
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            $sResponse = curl_exec($ch);
            curl_close($ch);
            $sData = json_decode($sResponse, true);
            $secretKey = $sData['secret'] ?? '';
        }
    }

    // Calculate MD5 Hash
    // Standard WHMCS Licensing uses check_token if present
    $checkToken = $_POST['check_token'] ?? '';
    if (!empty($checkToken)) {
        // FIX: Order must be Secret . Token to match client script
        $newHash = md5($secretKey . $checkToken);
    } else {
        // Fallback for older clients or direct checks
        // CRITICAL FIX: Use $checkIp (from POST) instead of $realClientIp (from Connection)
        // This ensures the hash matches what the client expects, especially behind Docker/NAT.
        $newHash = md5($licenseKey . $checkIp . $secretKey);
    }

    // Replace the cached hash with the dynamic one
    $xml = preg_replace('/<md5hash>.*?<\/md5hash>/', '<md5hash>' . $newHash . '</md5hash>', $xml);

    // Inject Local Validation Data into XML Response
    $xml = preg_replace('/<validdomain>.*?<\/validdomain>/', '<validdomain>' . htmlspecialchars($cached['local_valid_domain'] ?? '') . '</validdomain>', $xml);
    $xml = preg_replace('/<validip>.*?<\/validip>/', '<validip>' . htmlspecialchars($cached['local_valid_ip'] ?? '') . '</validip>', $xml);
    $xml = preg_replace('/<validdirectory>.*?<\/validdirectory>/', '<validdirectory>' . htmlspecialchars($cached['local_valid_directory'] ?? '') . '</validdirectory>', $xml);

    // Inject Debug Info
    if (isset($debugInfo)) {
        $xml .= "\n<!-- DEBUG: " . htmlspecialchars($debugInfo) . " -->";
    }
    $xml .= "\n<!-- HASH DEBUG: Secret: " . substr($secretKey, 0, 5) . "... | CheckToken: " . $checkToken . " | HashOrder: Secret.Token -->";
    
    // Extended Hash Debugging
    $debugHash = "Secret: " . substr($secretKey, 0, 5) . "... | CheckToken: " . ($checkToken ? "YES" : "NO") . " | IP: $checkIp | Hash: $newHash";
    $xml .= "\n<!-- HASH DEBUG: " . htmlspecialchars($debugHash) . " -->";

    header('Content-Type: text/xml');
    echo $xml;
    exit;
} else {
    $p = syncLicenseFromAPI($licenseKey);
    if ($p) {
        $xml = formatToXML($p);
        $stmt = $pdo->prepare("REPLACE INTO licenses (license_key, service_id, status, valid_domain, valid_ip, support_updates, raw_xml, last_sync, local_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active')");
        $stmt->execute([
            $p['licensekey'],
            $p['id'] ?? $p['serviceid'] ?? '',
            $p['status'],
            $p['domain'] ?? $p['validdomain'] ?? '',
            $p['assignedips'] ?? $p['validip'] ?? '',
            $p['nextduedate'] ?? '',
            $xml,
            date('Y-m-d H:i:s')
        ]);

        // Recalculate MD5 Hash dynamically for the response
        $secretKey = getenv('LICENSE_SECRET') ?: '';
        
        // Try to fetch secret from DB if available (for new syncs)
        $pid = $p['pid'] ?? $p['productid'] ?? 0;
        if ($pid) {
            $stmt = $pdo->prepare("SELECT secret_key FROM product_secrets WHERE product_id = ?");
            $stmt->execute([$pid]);
            $secretRow = $stmt->fetch();
            if ($secretRow) $secretKey = $secretRow['secret_key'];
        }

        $checkToken = $_POST['check_token'] ?? '';
        if (!empty($checkToken)) {
            $newHash = md5($checkToken . $secretKey);
        } else {
            // CRITICAL FIX: Use $checkIp (from POST) instead of $realClientIp
            $newHash = md5($licenseKey . $checkIp . $secretKey);
        }
        
        $xml = preg_replace('/<md5hash>.*?<\/md5hash>/', '<md5hash>' . $newHash . '</md5hash>', $xml);

        header('Content-Type: text/xml');
        echo $xml;
        exit;
    }
    header('Content-Type: text/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?><licensing><status>Invalid</status><description>License not found in WHMCS</description></licensing>';
}
