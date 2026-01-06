<?php
/**
 * DLE Middleware Sync Worker - Multi-Action Version
 */
date_default_timezone_set('Asia/Kolkata');

$db_config = [
    'host'    => 'mariadb',
    'dbname'  => getenv('MYSQL_DATABASE'),
    'user'    => getenv('MYSQL_USER'),
    'pass'    => getenv('MYSQL_PASSWORD'),
];

try {
    $pdo = new PDO("mysql:host={$db_config['host']};dbname={$db_config['dbname']};charset=utf8mb4", $db_config['user'], $db_config['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);

    // Ensure table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS licenses (
        license_key VARCHAR(100) PRIMARY KEY,
        service_id INT,
        status VARCHAR(20),
        valid_domain TEXT,
        valid_ip TEXT,
        support_updates VARCHAR(20),
        raw_xml LONGTEXT,
        last_sync DATETIME,
        local_valid_domain TEXT,
        local_valid_ip TEXT,
        local_valid_directory TEXT,
        local_status VARCHAR(50) DEFAULT 'Active'
    )");

    // Create Product Secrets Table
    $pdo->exec("CREATE TABLE IF NOT EXISTS product_secrets (
        product_id INT PRIMARY KEY,
        secret_key VARCHAR(255),
        last_updated DATETIME
    )");

} catch (Exception $e) {
    die("Worker Database Connection Failed: " . $e->getMessage());
}

function formatToXML($p) {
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
    static $secretsCache = [];
    $pid = $p['pid'] ?? $p['productid'] ?? 0;
    if ($pid && !isset($secretsCache[$pid])) {
        $sData = callWHMCS('GetProductSecret', ['pid' => $pid]);
        $secretsCache[$pid] = $sData['secret'] ?? '';
        
        // Store secret in DB for local middleware usage
        if (!empty($secretsCache[$pid])) {
            global $pdo;
            $stmt = $pdo->prepare("REPLACE INTO product_secrets (product_id, secret_key, last_updated) VALUES (?, ?, NOW())");
            $stmt->execute([$pid, $secretsCache[$pid]]);
        }
    }
    $secretKey = $secretsCache[$pid] ?? '';

    $xml .= '    <md5hash>' . md5($p['licensekey'] . ($p['assignedips'] ?? $p['validip'] ?? '') . $secretKey) . '</md5hash>' . "\n";
    $xml .= '</licensing>';
    return $xml;
}

function callWHMCS($action, $params = []) {
    $url = "https://sapphive.com/includes/api.php";
    $postData = array_merge([
        'identifier'     => getenv('IDENTIFIER'),
        'secret'     => getenv('API_SECRET'),
        'action'       => $action,
        'auth_key'     => getenv('AUTH_SECRET'),
        'responsetype' => 'json',
    ], $params);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

echo "[".date('Y-m-d H:i:s')."] Starting DLE Sync Worker...\n";

while (true) {
    $totalProcessed = 0;
    echo "[".date('Y-m-d H:i:s')."] Starting Full Sync Loop...\n";
    $syncStart = date('Y-m-d H:i:s');

    // 1. Try GetClientsProducts
    $page = 0;
    $limit = 100;
    while (true) {
        $data = callWHMCS('GetClientsProducts', ['limitstart' => $page * $limit, 'limitnum' => $limit]);
        if (!isset($data['result']) || $data['result'] !== 'success') {
            echo "[".date('Y-m-d H:i:s')."] Products API Error: " . ($data['message'] ?? 'Unknown') . "\n";
            break;
        }
        
        $totalResults = $data['totalresults'] ?? 0;
        echo "[".date('Y-m-d H:i:s')."] Products API: Found $totalResults total.\n";
        
        // DEBUG: If we have results but no products array, show the structure
        if ($totalResults > 0 && !isset($data['products']['product'])) {
            echo "[DEBUG] Products structure is unexpected: " . json_encode(array_keys($data)) . "\n";
        }

        $items = $data['products']['product'] ?? [];
        if (empty($items)) break;

        foreach ($items as $p) {
            // 1. Check standard field
            $lk = $p['licensekey'] ?? '';
            
            // 2. Check the 'domain' field (User confirmed keys are stored here)
            if (empty($lk) && !empty($p['domain'])) {
                // Filter: Only accept if it contains '+' (specific to this license format)
                // or if it's long and doesn't look like a domain.
                if (strpos($p['domain'], '+') !== false || (strlen($p['domain']) > 20 && strpos($p['domain'], '.') === false)) {
                    $lk = $p['domain'];
                }
            }

            // 3. Check custom fields as fallback
            if (empty($lk) && isset($p['customfields']['customfield'])) {
                foreach ($p['customfields']['customfield'] as $cf) {
                    if (strpos(strtolower($cf['name']), 'license') !== false || strlen($cf['value']) > 15) {
                        $lk = $cf['value'];
                        break;
                    }
                }
            }

            if (empty($lk)) continue;

            $p['licensekey'] = $lk; 
            $xml = formatToXML($p);
            $stmt = $pdo->prepare("REPLACE INTO licenses (license_key, service_id, status, valid_domain, valid_ip, support_updates, raw_xml, last_sync) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$lk, $p['id'], $p['status'], $p['domain'] ?? '', $p['assignedips'] ?? '', $p['nextduedate'] ?? '', $xml, $syncStart]);
            $totalProcessed++;
        }
        if (($page * $limit) + count($items) >= $totalResults) break;
        $page++;
    }

    // 2. Try GetClientsAddons
    $page = 0;
    while (true) {
        $data = callWHMCS('GetClientsAddons', ['limitstart' => $page * $limit, 'limitnum' => $limit]);
        if (!isset($data['result']) || $data['result'] !== 'success') {
            echo "[".date('Y-m-d H:i:s')."] Addons API Error: " . ($data['message'] ?? 'Unknown') . "\n";
            break;
        }
        $totalResults = $data['totalresults'] ?? 0;
        echo "[".date('Y-m-d H:i:s')."] Addons API: Found $totalResults total.\n";
        
        $items = $data['addons']['addon'] ?? [];
        if (empty($items)) break;

        foreach ($items as $p) {
            $lk = $p['licensekey'] ?? '';
            
            // Check the 'domain' field for Addons as well
            if (empty($lk) && !empty($p['domain'])) {
                if (strpos($p['domain'], '+') !== false || (strlen($p['domain']) > 20 && strpos($p['domain'], '.') === false)) {
                    $lk = $p['domain'];
                }
            }

            // Addons rarely have license keys directly, but let's check notes
            if (empty($lk) && !empty($p['notes']) && strlen($p['notes']) > 10) {
                // Simple heuristic: if notes is just one long string, it might be the key
                if (preg_match('/^[A-Za-z0-9\-]+$/', trim($p['notes']))) {
                    $lk = trim($p['notes']);
                }
            }

            if (empty($lk)) continue;

            $xml = formatToXML($p);
            $stmt = $pdo->prepare("REPLACE INTO licenses (license_key, service_id, status, valid_domain, valid_ip, support_updates, raw_xml, last_sync) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$lk, $p['id'], $p['status'], $p['domain'] ?? '', $p['assignedips'] ?? '', $p['nextduedate'] ?? '', $xml, $syncStart]);
            $totalProcessed++;
        }
        if (($page * $limit) + count($items) >= $totalResults) break;
        $page++;
    }

    // 3. Cleanup stale records (that weren't updated in this run)
    $stmt = $pdo->prepare("DELETE FROM licenses WHERE last_sync < ?");
    $stmt->execute([$syncStart]);
    $deleted = $stmt->rowCount();
    if ($deleted > 0) {
        echo "[".date('Y-m-d H:i:s')."] Cleaned up $deleted stale records.\n";
    }

    $actualCount = $pdo->query("SELECT COUNT(*) FROM licenses")->fetchColumn();
    echo "[".date('Y-m-d H:i:s')."] Sync Finished. Total Licenses in DB: $actualCount (Processed: $totalProcessed)\n";
    if ($totalProcessed == 0) {
        echo "[CRITICAL] 0 licenses found. Please check if API Role has 'View Clients Products/Services' and 'View Clients Addons' permissions.\n";
    }
    sleep(300);
}
