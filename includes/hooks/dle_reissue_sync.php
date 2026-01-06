<?php
/**
 * DLE Reissue Sync Hook
 */

use WHMCS\Database\Capsule;

add_hook('LicensingAddonReissue', 1, function($vars) {
    file_put_contents(__DIR__ . '/dle_reissue_debug.log', date('Y-m-d H:i:s') . " | Hook Triggered for License ID: " . ($vars['licenseid'] ?? 'Unknown') . "\n", FILE_APPEND);
    $licenseId = (int)$vars['licenseid'];
    
    // Fetch the actual Service ID or Addon ID from mod_licensing
    // The middleware uses 'service_id' column which maps to tblhosting.id (products) or tblhostingaddons.id (addons)
    try {
        $licenseData = Capsule::table('mod_licensing')->where('id', $licenseId)->first();
    } catch (\Exception $e) {
        // Fail silently or log if needed
        return;
    }
    
    if (!$licenseData) {
        return;
    }
    
    // If it's an addon license, use addonid. Otherwise use serviceid.
    $targetId = ($licenseData->addonid > 0) ? $licenseData->addonid : $licenseData->serviceid;

    $dleUrl = "https://licensing.sapphive.com/index.php";
    $secret = '75a152ad1572d411f7787483a034f25708c1d71ebc40e6e202ebfdbcb4e6cb9c';

    $ch = curl_init($dleUrl);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, [
        'action'     => 'clear_cache',
        'license_id' => $targetId
    ]);
    
    // CORRECT PLACEMENT: Set the header here
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'X-DLE-AUTH: ' . $secret
    ]);
    
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    // Log to local file
    $logMsg = date('Y-m-d H:i:s') . " | DLE Reissue Sync: TargetID: $targetId | Code: $httpCode | Err: $curlErr | Resp: $response\n";
    file_put_contents(__DIR__ . '/dle_reissue_debug.log', $logMsg, FILE_APPEND);
});