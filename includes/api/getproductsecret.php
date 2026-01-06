<?php
/**
 * Custom WHMCS API Action: GetProductSecret
 * Place this file in: /your_whmcs_root/includes/api/getproductsecret.php
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

$pid = (int)$_POST['pid'];
$secret = '75a152ad1572d411f7787483a034f25708c1d71ebc40e6e202ebfdbcb4e6cb9c';

// Security Check: Validate the Auth Key from Middleware
if (($_POST['auth_key'] ?? '') !== $secret) {
    $apiresults = ["result" => "error", "message" => "Authentication Failed"];
    return;
}

if (!$pid) {
    $apiresults = ["result" => "error", "message" => "Product ID is required"];
    return;
}

try {
    // Fetch the secret key from the product configuration
    // In the standard Licensing Addon, this is usually stored in tblproducts.configoption1
    // or a similar field depending on your module setup.
    $product = Capsule::table('tblproducts')
        ->where('id', $pid)
        ->first();

    if ($product) {
        // Intelligent Secret Detection
        // Scan configoption1 through configoption10 for a long string (likely the secret)
        $secret = '';
        for ($i = 1; $i <= 10; $i++) {
            $val = $product->{'configoption' . $i};
            // Secrets are usually long hashes (MD5=32, SHA256=64)
            if (strlen($val) >= 20) {
                $secret = $val;
                break;
            }
        }

        // Fallback: If no long string found, default to configoption1 (legacy behavior)
        if (empty($secret)) {
            $secret = $product->configoption1;
        }
        
        $apiresults = [
            "result" => "success",
            "pid" => $pid,
            "secret" => $secret
        ];
    } else {
        $apiresults = ["result" => "error", "message" => "Product not found"];
    }
} catch (\Exception $e) {
    $apiresults = ["result" => "error", "message" => $e->getMessage()];
}
