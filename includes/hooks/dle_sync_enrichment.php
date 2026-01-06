<?php
/**
 * DLE Enrichment Hook
 * Ported from syncinfo.php logic to eliminate verify_bridge.php
 */

use WHMCS\Database\Capsule;

add_hook('LicensingAddonVerify', 1, function($vars) {
    // 1. Identify the Service ID
    $serviceId = (int)$vars['serviceid'];
    if (!$serviceId) {
        return [];
    }

    // 2. Initialize the extra data array
    $extra = [
        'firstpaymentamount' => '0.00',
        'amount'             => '0.00',
        'regdate'            => '',
        'nextduedate'        => '',
        'paymentmethod'      => '',
        'support_updates'    => 'Expired',
    ];

    try {
        // 3. Fetch Main Product Data (tblhosting)
        $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        if ($service) {
            $extra['firstpaymentamount'] = $service->firstpaymentamount;
            $extra['regdate']            = $service->regdate;
            
            // Get Friendly Payment Method Name
            $pm = $service->paymentmethod;
            $friendly = Capsule::table('tblpaymentgateways')
                ->where('gateway', $pm)
                ->where('setting', 'FriendlyName')
                ->value('value');
            
            $extra['paymentmethod'] = $friendly ?: $pm;
            $extra['nextduedate']    = $service->nextduedate; // Default fallback
        }

        // 4. Fetch Addon Data for Support & Updates (tblhostingaddons)
        $addons = Capsule::table('tblhostingaddons')
            ->where('hostingid', $serviceId)
            ->orderBy('id', 'asc')
            ->get();

        $targetAddon = null;
        if ($addons) {
            // Find specific support/update addon
            foreach ($addons as $row) {
                $name = strtolower((string)$row->name);
                if (strpos($name, 'support') !== false || strpos($name, 'update') !== false) {
                    $targetAddon = $row;
                    break;
                }
            }
            
            // Fallback to first non-cancelled addon if specific one not found
            if (!$targetAddon) {
                foreach ($addons as $row) {
                    if (!in_array(strtolower($row->status), ['cancelled', 'terminated'])) {
                        $targetAddon = $row;
                        break;
                    }
                }
            }
        }

        // 5. Calculate Support Status and Amount from Addon
        if ($targetAddon) {
            $extra['amount'] = $targetAddon->recurring;
            
            // Use addon next due date if available
            if (!empty($targetAddon->nextduedate) && $targetAddon->nextduedate != '0000-00-00') {
                $extra['nextduedate'] = $targetAddon->nextduedate;
            }

            $addonStatus = strtolower((string)$targetAddon->status);
            $nextDueTime = strtotime($extra['nextduedate']);
            $todayTime   = strtotime(date('Y-m-d'));

            // Logic: Active status and Date is not in the past
            if ($addonStatus === 'active' && ($nextDueTime >= $todayTime || !$nextDueTime)) {
                $extra['support_updates'] = 'Active';
            }
        }

    } catch (\Exception $e) {
        // Silently fail to ensure license response still sends
    }

    // Returning this array merges these keys into the standard verify.php XML output
    return $extra;
});