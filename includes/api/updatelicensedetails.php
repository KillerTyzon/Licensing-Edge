<?php
/**
 * Custom WHMCS API Action: UpdateLicenseDetails
 * Place this file in: /your_whmcs_root/includes/api/updatelicensedetails.php
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

// Security Check
$authKey = $_POST['auth_key'] ?? $_REQUEST['auth_key'] ?? '';
$expectedKey = "75a152ad1572d411f7787483a034f25708c1d71ebc40e6e202ebfdbcb4e6cb9c"; 

if ($authKey !== $expectedKey) {
    $apiresults = [
        "result" => "error", 
        "message" => "Authentication Failed",
        "debug_received" => substr($authKey, 0, 5) . "..."
    ];
    return;
}

$serviceId = (int)$_POST['service_id'];
$domain = $_POST['domain'] ?? '';
$ip = $_POST['ip'] ?? '';
$dir = $_POST['dir'] ?? '';

if (!$serviceId) {
    $apiresults = ["result" => "error", "message" => "Service ID is required"];
    return;
}

try {
    $type = 'product';
    $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
    if (!$service) {
        $service = Capsule::table('tblhostingaddons')->where('id', $serviceId)->first();
        $type = 'addon';
    }

    if (!$service) {
        $apiresults = ["result" => "error", "message" => "Service/Addon ID not found"];
        return;
    }

    if ($type === 'product') {
        // FIX: Do NOT update 'domain' column as it holds the License Key in this setup
        Capsule::table('tblhosting')->where('id', $serviceId)->update([
            'domainstatus' => 'Active'
        ]);
    } else {
        Capsule::table('tblhostingaddons')->where('id', $serviceId)->update([
            'status' => 'Active'
        ]);
    }

    if (Capsule::schema()->hasTable('mod_licensing')) {
        $query = Capsule::table('mod_licensing');
        if ($type === 'product') {
            $query->where('serviceid', $serviceId);
        } else {
            $query->where('addonid', $serviceId);
        }

        if ($query->first()) {
            $query->update([
                'validdomain'    => $domain,
                'validip'        => $ip,
                'validdirectory' => $dir,
                'status'         => 'Active'
            ]);
        }
    }

    $apiresults = [
        "result" => "success",
        "message" => "License details updated for " . $type . " ID " . $serviceId
    ];
} catch (\Exception $e) {
    $apiresults = ["result" => "error", "message" => $e->getMessage()];
}