<?php
// Turn off standard error display to ensure clean JSON responses
ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

// Set response headers
header('Content-Type: application/json; charset=utf-8');

// Initialize session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Verify admin permission
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('HTTP/1.1 403 Forbidden');
    echo json_encode([
        'success' => false,
        'message' => 'Access Denied. Session is invalid or has expired.'
    ]);
    exit;
}

// Include centralized mailer & database wrapper
require_once __DIR__ . '/../mailer.php';

// Verify database connection is active
if (!isset($pdo)) {
    echo json_encode([
        'success' => false,
        'message' => 'Database connection failed. Please check db.php connection details.'
    ]);
    exit;
}

// Clean JSON response helper ensuring no buffer corruption
function clean_json_output($data, $statusCode = 200) {
    if ($statusCode !== 200) {
        http_response_code($statusCode);
    }
    if (ob_get_length()) {
        ob_clean();
    }
    echo json_encode($data);
    exit;
}

// Global Clinic Settings Helper
function get_system_clinic_settings() {
    $defaults = [
        'phone_display'  => '01962 422 180',
        'phone_clean'    => '+441962422180',
        'whatsapp'       => '',
        'email'          => 'winchestertravelcenter@gmail.com',
        'address'        => 'Winchester Health Centre, Winchester, Hampshire',
        'hours_weekday'  => 'Mon–Fri: 9:30am – 5:00pm',
        'hours_sat'      => 'Saturday: 9:30am – 3:00pm',
        'hours_sun'      => 'Sunday: Closed',
        'topbar_ticker'  => 'Mon–Fri 9:30am–5pm · Sat 9:30am–3pm · Sun Closed',
        'booking_notice' => 'Appointment slots available: Monday to Saturday, 11:30 AM – 4:30 PM (30 min duration).',
        'slot_start'     => '11:30',
        'slot_end'       => '16:30'
    ];
    $jsonFile = dirname(__DIR__) . '/clinic_settings.json';
    if (file_exists($jsonFile)) {
        $raw = @file_get_contents($jsonFile);
        if ($raw) {
            $parsed = json_decode($raw, true);
            if (is_array($parsed)) {
                return array_merge($defaults, $parsed);
            }
        }
    }
    return $defaults;
}

// Blocked Dates Helper
function sync_blocked_dates_json($pdo) {
    try {
        $stmt = $pdo->query("SELECT id, blocked_date, reason, created_at FROM blocked_dates ORDER BY blocked_date ASC");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $jsonPath = dirname(__DIR__) . '/blocked_dates.json';
        @file_put_contents($jsonPath, json_encode($rows, JSON_PRETTY_PRINT));
        return $rows;
    } catch (Throwable $e) {
        error_log("[Blocked Dates Sync] Error: " . $e->getMessage());
        return [];
    }
}

// Sends the patient an email reflecting the new status of their booking
function send_status_update_email($email, $first_name, $service, $preferred_date, $status) {
    $from = defined('FROM_EMAIL') ? FROM_EMAIL : 'info@winchestertravelcentre.co.uk';
    $portalUrl = defined('PATIENT_PORTAL_URL') ? PATIENT_PORTAL_URL : 'https://my.scripter.digital/appointment/organization/91?location_id=92';
    $settings = get_system_clinic_settings();
    $clinicPhone = htmlspecialchars($settings['phone_display'] ?? '01962 422 180');
    $clinicPhoneClean = htmlspecialchars($settings['phone_clean'] ?? '+441962422180');

    $statusCopy = [
        'Confirmed' => [
            'subject' => 'Your Appointment is Confirmed - Winchester Travel Centre',
            'heading' => 'Your Appointment is Confirmed! ✅',
            'color'   => '#0d9488',
            'message' => 'Great news — your appointment has been confirmed. We look forward to seeing you.',
        ],
        'Completed' => [
            'subject' => 'Appointment Completed - Winchester Travel Centre',
            'heading' => 'Thank You for Visiting Us',
            'color'   => '#0d9488',
            'message' => 'Your appointment has now been marked as completed. Thank you for choosing Winchester Travel Centre.',
        ],
        'Cancelled' => [
            'subject' => 'Appointment Cancelled - Winchester Travel Centre',
            'heading' => 'Your Appointment Has Been Cancelled',
            'color'   => '#dc2626',
            'message' => 'Your appointment request has been cancelled. If this is unexpected or you would like to rebook, please get in touch.',
        ],
    ];

    if (!isset($statusCopy[$status])) {
        return;
    }
    $copy = $statusCopy[$status];

    $safe_service = htmlspecialchars($service);
    $safe_date = $preferred_date ? htmlspecialchars($preferred_date) : 'To be arranged';
    $safe_name = htmlspecialchars($first_name);

    $preVisitSection = '';
    if ($status === 'Confirmed') {
        $preVisitSection = "
                            <div style='margin-top: 25px; margin-bottom: 25px; padding: 24px; background: #f0fdfa; border: 2px solid #0d9488; border-radius: 12px; text-align: center;'>
                                <div style='display: inline-block; background-color: #0d9488; color: #ffffff; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.8px; padding: 4px 14px; border-radius: 20px; margin-bottom: 12px;'>
                                    Action Required Before Your Visit 📋
                                </div>
                                <h3 style='margin: 0 0 10px 0; color: #0f766e; font-size: 18px; font-weight: 700;'>
                                    Complete Your Pre-Visit Details Online
                                </h3>
                                <p style='margin: 0 0 18px 0; font-size: 14px; line-height: 1.6; color: #334155;'>
                                    Before visiting the clinic, please fill in your details on our patient portal using the link below so our clinical team can prepare for your visit:
                                </p>
                                <a href='{$portalUrl}' target='_blank' style='background-color: #0d9488; color: #ffffff; text-decoration: none; padding: 14px 28px; font-size: 15px; font-weight: 700; border-radius: 8px; display: inline-block; box-shadow: 0 4px 6px -1px rgba(13, 148, 136, 0.25);'>
                                    Complete Pre-Visit Form &rarr;
                                </a>
                                <p style='margin: 14px 0 0 0; font-size: 12px; color: #64748b; word-break: break-all;'>
                                    Or visit: <a href='{$portalUrl}' style='color: #0d9488;'>{$portalUrl}</a>
                                </p>
                                <div style='margin-top: 16px; padding-top: 14px; border-top: 1px dashed #99f6e4; font-size: 13px; line-height: 1.5; color: #334155; text-align: left;'>
                                    📞 <strong>Can't complete this online or have questions?</strong><br>
                                    If you are unable to fill out the form online or have any trouble, please call our clinic directly on <a href='tel:{$clinicPhoneClean}' style='color: #0f766e; font-weight: 700; text-decoration: none;'>{$clinicPhone}</a>. Our friendly staff will be delighted to assist you over the phone or help you in person when you arrive.
                                </div>
                            </div>";
    }

    $body = "
<!DOCTYPE html>
<html>
<head>
    <meta charset='utf-8'>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
    <title>{$copy['subject']}</title>
</head>
<body style=\"margin: 0; padding: 0; background-color: #f1f5f9; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #334155;\">
    <table border='0' cellpadding='0' cellspacing='0' width='100%' style='background-color: #f1f5f9; padding: 20px 0;'>
        <tr>
            <td align='center'>
                <table border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1), 0 2px 4px -1px rgba(0,0,0,0.06);'>
                    <tr>
                        <td style='background: {$copy['color']}; padding: 30px; text-align: center;'>
                            <h1 style='color: #ffffff; margin: 0; font-size: 24px; font-weight: 600; letter-spacing: 0.5px;'>Winchester Travel Centre</h1>
                            <p style='color: #ffffff; opacity: .85; margin: 5px 0 0 0; font-size: 14px; font-weight: 500;'>{$copy['heading']}</p>
                        </td>
                    </tr>
                    <tr>
                        <td style='padding: 40px 30px;'>
                            <h2 style='color: {$copy['color']}; margin-top: 0; font-size: 20px;'>Hello {$safe_name},</h2>
                            <p style='font-size: 16px; line-height: 1.6; color: #475569;'>{$copy['message']}</p>

                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='border-collapse: collapse; margin: 25px 0;'>
                                <tr>
                                    <td style='padding: 10px 0; border-bottom: 1px solid #f1f5f9; color: #64748b; font-weight: 600; width: 40%; font-size: 14px;'>Service</td>
                                    <td style='padding: 10px 0; border-bottom: 1px solid #f1f5f9; color: #1e293b; font-weight: 600; font-size: 14px;'>{$safe_service}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 10px 0; border-bottom: 1px solid #f1f5f9; color: #64748b; font-weight: 600; font-size: 14px;'>Appointment Date</td>
                                    <td style='padding: 10px 0; border-bottom: 1px solid #f1f5f9; color: #1e293b; font-size: 14px;'>{$safe_date}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 10px 0; color: #64748b; font-weight: 600; font-size: 14px;'>Status</td>
                                    <td style='padding: 10px 0; color: {$copy['color']}; font-weight: 700; font-size: 14px;'>{$status}</td>
                                </tr>
                            </table>

                            {$preVisitSection}

                            <p style='font-size: 14px; line-height: 1.6; color: #64748b; background-color: #f8fafc; padding: 15px; border-radius: 8px; border-left: 4px solid {$copy['color']}; margin-top: 25px;'>
                                <strong>Questions or need to make changes?</strong> Contact us at <strong>{$clinicPhone}</strong> or reply directly to this email.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style='background-color: #f8fafc; padding: 25px; text-align: center; border-top: 1px solid #f1f5f9;'>
                            <p style='margin: 0; font-size: 12px; color: #94a3b8; line-height: 1.5;'>
                                Winchester Travel Centre &bull; Travel Clinic &amp; Health Services<br>
                                Winchester, Hampshire
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>";

    $res = send_system_mail($email, $copy['subject'], $body);
    if (!$res['success']) {
        error_log("[Status Update Mail] Failed sending status email to {$email}: " . ($res['error'] ?? 'Unknown error'));
    }
}

/**
 * Sends the patient an email notifying them that their appointment has been rescheduled.
 */
function send_reschedule_email($email, $first_name, $service, $old_date, $new_date, $reschedule_reason = null) {
    $subject = 'Your Appointment Has Been Rescheduled - Winchester Travel Centre';
    $from = defined('FROM_EMAIL') ? FROM_EMAIL : 'info@winchestertravelcentre.co.uk';
    $portalUrl = defined('PATIENT_PORTAL_URL') ? PATIENT_PORTAL_URL : 'https://my.scripter.digital/appointment/organization/91?location_id=92';
    $settings = get_system_clinic_settings();
    $clinicPhone = htmlspecialchars($settings['phone_display'] ?? '01962 422 180');
    $clinicPhoneClean = htmlspecialchars($settings['phone_clean'] ?? '+441962422180');

    $safe_name = htmlspecialchars($first_name);
    $safe_service = htmlspecialchars($service);

    // Format human-readable dates (e.g. Wednesday, 24 September 2026 at 2:30 PM)
    $formatted_old_date = 'Not previously scheduled';
    if (!empty($old_date)) {
        $oldTime = strtotime($old_date);
        $formatted_old_date = $oldTime ? date('l, j F Y \a\t g:i A', $oldTime) : htmlspecialchars($old_date);
    }

    $formatted_new_date = 'To be arranged';
    if (!empty($new_date)) {
        $newTime = strtotime($new_date);
        $formatted_new_date = $newTime ? date('l, j F Y \a\t g:i A', $newTime) : htmlspecialchars($new_date);
    }

    $reasonSection = '';
    if (!empty($reschedule_reason)) {
        $safe_reason = nl2br(htmlspecialchars($reschedule_reason));
        $reasonSection = "
            <div style='margin: 22px 0; padding: 16px 20px; background-color: #f8fafc; border-left: 4px solid #0d9488; border-radius: 6px;'>
                <p style='margin: 0 0 6px 0; font-size: 12px; font-weight: 700; color: #0f766e; text-transform: uppercase; letter-spacing: 0.6px;'>Message From Our Clinic Team</p>
                <p style='margin: 0; font-size: 14px; color: #334155; line-height: 1.6;'>{$safe_reason}</p>
            </div>
        ";
    }

    $body = "
<!DOCTYPE html>
<html>
<head>
    <meta charset='utf-8'>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
    <title>{$subject}</title>
</head>
<body style=\"margin: 0; padding: 0; background-color: #f1f5f9; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #334155;\">
    <table border='0' cellpadding='0' cellspacing='0' width='100%' style='background-color: #f1f5f9; padding: 20px 0;'>
        <tr>
            <td align='center'>
                <table border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1), 0 2px 4px -1px rgba(0,0,0,0.06);'>
                    <!-- Header -->
                    <tr>
                        <td style='background: linear-gradient(135deg, #0f766e 0%, #0d9488 100%); padding: 30px; text-align: center;'>
                            <h1 style='color: #ffffff; margin: 0; font-size: 24px; font-weight: 600; letter-spacing: 0.5px;'>Winchester Travel Centre</h1>
                            <p style='color: #ccfbf1; margin: 6px 0 0 0; font-size: 15px; font-weight: 500;'>Appointment Rescheduled 🗓️</p>
                        </td>
                    </tr>
                    
                    <!-- Content Body -->
                    <tr>
                        <td style='padding: 35px 30px;'>
                            <h2 style='color: #0f766e; margin-top: 0; font-size: 20px;'>Hello {$safe_name},</h2>
                            <p style='font-size: 15px; line-height: 1.6; color: #475569; margin-bottom: 22px;'>
                                Please note that your appointment date and time has been updated. Below are the revised details for your upcoming visit:
                            </p>

                            <!-- Highlighted Reschedule Box -->
                            <div style='background: #f0fdfa; border: 2px solid #0d9488; border-radius: 10px; padding: 20px; margin-bottom: 22px;'>
                                <table border='0' cellpadding='0' cellspacing='0' width='100%' style='border-collapse: collapse;'>
                                    <tr>
                                        <td style='padding: 6px 0; color: #64748b; font-size: 13px; font-weight: 600; width: 35%;'>Service:</td>
                                        <td style='padding: 6px 0; color: #0f766e; font-size: 15px; font-weight: 700;'>{$safe_service}</td>
                                    </tr>
                                    <tr>
                                        <td style='padding: 8px 0; color: #94a3b8; font-size: 13px; font-weight: 600;'>Previous Slot:</td>
                                        <td style='padding: 8px 0; color: #94a3b8; font-size: 14px; text-decoration: line-through;'>{$formatted_old_date}</td>
                                    </tr>
                                    <tr>
                                        <td style='padding: 10px 0; color: #0f766e; font-size: 14px; font-weight: 700; border-top: 1px dashed #99f6e4;'>NEW Date &amp; Time:</td>
                                        <td style='padding: 10px 0; color: #0d9488; font-size: 16px; font-weight: 800; border-top: 1px dashed #99f6e4;'>
                                            ✨ {$formatted_new_date}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style='padding: 6px 0; color: #64748b; font-size: 13px; font-weight: 600;'>Location:</td>
                                        <td style='padding: 6px 0; color: #1e293b; font-size: 14px;'>Winchester Travel Centre, Hampshire</td>
                                    </tr>
                                </table>
                            </div>

                            {$reasonSection}

                            <!-- Pre-Visit Notice -->
                            <div style='background-color: #fafbfc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 18px; margin-bottom: 22px;'>
                                <h4 style='margin: 0 0 6px 0; color: #1e293b; font-size: 14px;'>📋 Complete Your Pre-Visit Details Online</h4>
                                <p style='margin: 0 0 12px 0; font-size: 13px; line-height: 1.5; color: #64748b;'>
                                    Before visiting our clinic, please ensure your details are submitted on our patient portal so our clinical team can prepare for your visit:
                                </p>
                                <a href='{$portalUrl}' target='_blank' style='background-color: #0d9488; color: #ffffff; text-decoration: none; padding: 10px 22px; font-size: 13px; font-weight: 700; border-radius: 6px; display: inline-block;'>
                                    Complete Pre-Visit Form &rarr;
                                </a>
                            </div>

                            <!-- Change slot notice -->
                            <p style='font-size: 14px; line-height: 1.6; color: #64748b; background-color: #f8fafc; padding: 15px; border-radius: 8px; border-left: 4px solid #0d9488; margin-top: 20px;'>
                                <strong>Does this new time not work for you?</strong><br>
                                If you need to adjust this slot or have any questions, please call our clinic directly at <a href='tel:{$clinicPhoneClean}' style='color: #0f766e; font-weight: 700; text-decoration: none;'>{$clinicPhone}</a> or simply reply to this email.
                            </p>
                        </td>
                    </tr>
                    
                    <!-- Footer -->
                    <tr>
                        <td style='background-color: #f8fafc; padding: 25px; text-align: center; border-top: 1px solid #f1f5f9;'>
                            <p style='margin: 0; font-size: 12px; color: #94a3b8; line-height: 1.5;'>
                                Winchester Travel Centre &bull; Travel Clinic &amp; Health Services<br>
                                Winchester, Hampshire
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>";

    $res = send_system_mail($email, $subject, $body);
    if (!$res['success']) {
        error_log("[Reschedule Mail] Failed sending reschedule email to {$email}: " . ($res['error'] ?? 'Unknown error'));
        return false;
    }
    return true;
}

// Support parsing both form variables and JSON bodies
$contentType = $_SERVER["CONTENT_TYPE"] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?? [];
} else {
    $data = $_POST;
}

$action = trim($data['action'] ?? '');

// Validation
if (empty($action)) {
    echo json_encode([
        'success' => false,
        'message' => 'Missing action parameter.'
    ]);
    exit;
}

try {
    // ══════════════════════════════════════════════════════════════
    // ACTION: BLOCK / UNBLOCK WHOLE DAY BOOKINGS
    // ══════════════════════════════════════════════════════════════
    if ($action === 'block_day') {
        $blockDate = trim($data['date'] ?? '');
        $reason = trim($data['reason'] ?? 'Clinic Closed / Day Blocked');
        if (empty($blockDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $blockDate)) {
            clean_json_output(['success' => false, 'message' => 'Valid date (YYYY-MM-DD) is required.']);
        }
        $stmt = $pdo->prepare("INSERT INTO blocked_dates (blocked_date, reason) VALUES (?, ?) ON DUPLICATE KEY UPDATE reason = VALUES(reason)");
        $stmt->execute([$blockDate, $reason]);
        $allBlocked = sync_blocked_dates_json($pdo);
        $formattedDate = date('l, j F Y', strtotime($blockDate));
        clean_json_output([
            'success' => true,
            'message' => "Successfully blocked {$formattedDate}. Customer bookings on this date are now closed.",
            'blocked_date' => $blockDate,
            'reason' => $reason,
            'blocked_dates' => $allBlocked
        ]);
    }
    elseif ($action === 'unblock_day') {
        $blockDate = trim($data['date'] ?? '');
        if (empty($blockDate)) {
            clean_json_output(['success' => false, 'message' => 'Date to unblock is required.']);
        }
        $stmt = $pdo->prepare("DELETE FROM blocked_dates WHERE blocked_date = ?");
        $stmt->execute([$blockDate]);
        $allBlocked = sync_blocked_dates_json($pdo);
        $formattedDate = date('l, j F Y', strtotime($blockDate));
        clean_json_output([
            'success' => true,
            'message' => "Successfully unblocked {$formattedDate}. Customer bookings are now open.",
            'blocked_date' => $blockDate,
            'blocked_dates' => $allBlocked
        ]);
    }
    elseif ($action === 'get_blocked_dates') {
        $stmt = $pdo->query("SELECT id, blocked_date, reason, created_at FROM blocked_dates ORDER BY blocked_date ASC");
        $allBlocked = $stmt->fetchAll(PDO::FETCH_ASSOC);
        clean_json_output([
            'success' => true,
            'blocked_dates' => $allBlocked
        ]);
    }
    elseif ($action === 'save_push_subscription') {
        $endpoint = trim($data['endpoint'] ?? '');
        $p256dh = trim($data['keys']['p256dh'] ?? '');
        $auth = trim($data['keys']['auth'] ?? '');
        $deviceLabel = trim($data['device_label'] ?? 'Staff Phone');

        if (!empty($endpoint) && !empty($p256dh) && !empty($auth)) {
            $checkStmt = $pdo->prepare("SELECT id FROM admin_push_subscriptions WHERE p256dh = ? LIMIT 1");
            $checkStmt->execute([$p256dh]);
            if (!$checkStmt->fetch()) {
                $ins = $pdo->prepare("INSERT INTO admin_push_subscriptions (endpoint, p256dh, auth, device_label) VALUES (?, ?, ?, ?)");
                $ins->execute([$endpoint, $p256dh, $auth, $deviceLabel]);
            }
            clean_json_output(['success' => true, 'message' => 'Push notifications registered successfully.']);
        } else {
            clean_json_output(['success' => false, 'message' => 'Invalid push subscription details.']);
        }
    }
    elseif ($action === 'poll_updates') {
        $lastId = intval($data['last_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT id, first_name, last_name, service, preferred_date, status, created_at FROM bookings WHERE id > ? ORDER BY id DESC LIMIT 10");
        $stmt->execute([$lastId]);
        $newBookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $counts = [
            'total' => $pdo->query("SELECT COUNT(*) FROM bookings")->fetchColumn(),
            'pending' => $pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'Pending'")->fetchColumn(),
            'confirmed' => $pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'Confirmed'")->fetchColumn(),
        ];

        clean_json_output([
            'success' => true,
            'new_count' => count($newBookings),
            'new_bookings' => $newBookings,
            'counts' => $counts
        ]);
    }

    // ══════════════════════════════════════════════════════════════
    // ACTION: SAVE CLINIC SETTINGS (PHONE, HOURS, TIMINGS)
    // ══════════════════════════════════════════════════════════════
    elseif ($action === 'save_clinic_settings') {
        $settingsData = isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : [];
        if (empty($settingsData)) {
            echo json_encode(['success' => false, 'message' => 'No settings data provided.']);
            exit;
        }

        $allowedKeys = [
            'phone_display', 'phone_clean', 'whatsapp', 'email', 'address',
            'hours_weekday', 'hours_sat', 'hours_sun', 'topbar_ticker',
            'booking_notice', 'slot_start', 'slot_end'
        ];

        // Ensure table exists
        $pdo->exec("CREATE TABLE IF NOT EXISTS clinic_settings (
            setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $current = get_system_clinic_settings();
        $stmt = $pdo->prepare("INSERT INTO clinic_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

        foreach ($allowedKeys as $k) {
            if (isset($settingsData[$k])) {
                $val = trim((string)$settingsData[$k]);
                $stmt->execute([$k, $val]);
                $current[$k] = $val;
            }
        }

        // Auto clean phone if phone_clean was not supplied or phone_display changed
        if (empty($current['phone_clean']) && !empty($current['phone_display'])) {
            $digits = preg_replace('/[^\d+]/', '', $current['phone_display']);
            if (strpos($digits, '0') === 0) {
                $digits = '+44' . substr($digits, 1);
            }
            $current['phone_clean'] = $digits;
            $stmt->execute(['phone_clean', $digits]);
        }

        // Write to clinic_settings.json for instant static delivery
        $jsonFile = dirname(__DIR__) . '/clinic_settings.json';
        @file_put_contents($jsonFile, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        echo json_encode([
            'success' => true,
            'message' => 'Practice settings and website timings updated successfully!',
            'settings' => $current
        ]);
        exit;
    }

    if ($action === 'get_clinic_settings') {
        echo json_encode([
            'success' => true,
            'settings' => get_system_clinic_settings()
        ]);
        exit;
    }

    // ══════════════════════════════════════════════════════════════
    // ACTION: CHANGE PASSWORD
    // ══════════════════════════════════════════════════════════════
    if ($action === 'change_password') {
        $old_pass = $data['old_password'] ?? '';
        $new_pass = $data['new_password'] ?? '';
        $username = $_SESSION['admin_username'];

        if (empty($old_pass) || empty($new_pass)) {
            echo json_encode(['success' => false, 'message' => 'Both current and new passwords are required.']);
            exit;
        }

        // Fetch current password hash from database
        $stmt = $pdo->prepare("SELECT * FROM admin_users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user && password_verify($old_pass, $user['password_hash'])) {
            // Hash and update the new password
            $new_hash = password_hash($new_pass, PASSWORD_DEFAULT);
            $updateStmt = $pdo->prepare("UPDATE admin_users SET password_hash = ? WHERE username = ?");
            $updateStmt->execute([$new_hash, $username]);
            
            echo json_encode(['success' => true, 'message' => 'Password updated successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Incorrect current password.']);
        }
        exit;
    }

    // ══════════════════════════════════════════════════════════════
    // ACTION: CREATE BOOKING (DIRECT APPOINTMENT FROM ADMIN)
    // ══════════════════════════════════════════════════════════════
    if ($action === 'create_booking') {
        $first_name = trim($data['first_name'] ?? '');
        $last_name = isset($data['last_name']) && !empty(trim($data['last_name'])) ? trim($data['last_name']) : null;
        $phone = trim($data['phone'] ?? '');
        $email = isset($data['email']) && !empty(trim($data['email'])) ? trim($data['email']) : null;
        $dob = isset($data['dob']) && !empty(trim($data['dob'])) ? trim($data['dob']) : null;
        $service = trim($data['service'] ?? 'General Consultation');
        $preferred_date = isset($data['preferred_date']) && !empty(trim($data['preferred_date'])) ? trim($data['preferred_date']) : null;
        $notes = isset($data['notes']) && !empty(trim($data['notes'])) ? trim($data['notes']) : null;
        $admin_notes = isset($data['admin_notes']) && !empty(trim($data['admin_notes'])) ? trim($data['admin_notes']) : null;
        $status = in_array($data['status'] ?? '', ['Pending', 'Confirmed', 'Completed', 'Cancelled']) ? $data['status'] : 'Confirmed';

        if (empty($first_name)) {
            echo json_encode(['success' => false, 'message' => 'Patient first name or full name is required.']);
            exit;
        }
        if (empty($phone)) {
            echo json_encode(['success' => false, 'message' => 'Patient phone number is required.']);
            exit;
        }

        // Sanitize and normalize date of birth (support DD/MM/YYYY, DD-MM-YYYY, or YYYY-MM-DD)
        if ($dob) {
            $dob = trim($dob);
            if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $dob, $m)) {
                $dob = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            }
        }

        // Sanitize and normalize preferred date & time
        if ($preferred_date) {
            $preferred_date = trim($preferred_date);
            if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})[\sT]+(\d{1,2}:\d{2}(?::\d{2})?)$/', $preferred_date, $m)) {
                $preferred_date = sprintf('%04d-%02d-%02d %s', $m[3], $m[2], $m[1], $m[4]);
            } else {
                $preferred_date = str_replace('T', ' ', $preferred_date);
            }
            if (strlen($preferred_date) === 10) {
                $preferred_date .= ' 11:30:00';
            } elseif (strlen($preferred_date) === 16) {
                $preferred_date .= ':00';
            }
        }

        $forceSlot = !empty($data['force_slot']);
        if ($preferred_date && !$forceSlot) {
            $conflictStmt = $pdo->prepare("
                SELECT id, first_name, last_name, service 
                FROM bookings 
                WHERE preferred_date = ? 
                  AND status != 'Cancelled' 
                LIMIT 1
            ");
            $conflictStmt->execute([$preferred_date]);
            if ($existing = $conflictStmt->fetch()) {
                $exName = trim($existing['first_name'] . ' ' . ($existing['last_name'] ?? ''));
                $slotFormatted = date('g:i A, D j M Y', strtotime($preferred_date));
                echo json_encode([
                    'success' => false,
                    'has_conflict' => true,
                    'message' => "Slot Conflict: An appointment is already booked for {$exName} at {$slotFormatted}. Please choose another time or confirm override."
                ]);
                exit;
            }
        }

        $stmt = $pdo->prepare("
            INSERT INTO bookings (first_name, last_name, phone, email, dob, service, preferred_date, notes, admin_notes, status) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $result = $stmt->execute([
            $first_name,
            $last_name,
            $phone,
            $email,
            $dob,
            $service,
            $preferred_date,
            $notes,
            $admin_notes,
            $status
        ]);

        if ($result) {
            $newId = $pdo->lastInsertId();
            if (!empty($email) && $status === 'Confirmed') {
                try {
                    send_status_update_email($email, $first_name, $service, $preferred_date, $status);
                } catch (Throwable $mailEx) {
                    error_log("[Create Booking] Email sending warning: " . $mailEx->getMessage());
                }
            }
            echo json_encode([
                'success' => true,
                'message' => 'Appointment created successfully.',
                'id' => $newId
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to create appointment in database.']);
        }
        exit;
    }

    $id = intval($data['id'] ?? ($data['booking_id'] ?? 0));
    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid or missing booking ID.']);
        exit;
    }

    // ══════════════════════════════════════════════════════════════
    // ACTION: UPDATE BOOKING SERVICE
    // ══════════════════════════════════════════════════════════════
    if ($action === 'update_service') {
        $service = trim($data['service'] ?? '');
        if (empty($service)) {
            echo json_encode([
                'success' => false,
                'message' => 'Please select a valid healthcare service.'
            ]);
            exit;
        }

        // Verify booking exists
        $checkStmt = $pdo->prepare("SELECT id, service, first_name, last_name FROM bookings WHERE id = ?");
        $checkStmt->execute([$id]);
        $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            echo json_encode([
                'success' => false,
                'message' => 'Booking record not found.'
            ]);
            exit;
        }

        $stmt = $pdo->prepare("UPDATE bookings SET service = ? WHERE id = ?");
        $result = $stmt->execute([$service, $id]);

        if ($result) {
            echo json_encode([
                'success' => true,
                'message' => 'Service updated successfully.',
                'booking_id' => $id,
                'new_service' => $service
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Failed to update service in database.'
            ]);
        }
        exit;
    }

    // ══════════════════════════════════════════════════════════════
    // ACTION: UPDATE PATIENT EMAIL ADDRESS
    // ══════════════════════════════════════════════════════════════
    elseif ($action === 'update_email') {
        $email = trim((string)($data['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            clean_json_output([
                'success' => false,
                'message' => 'Please enter a valid patient email address (e.g. patient@example.com).'
            ]);
        }

        // Verify booking exists
        $checkStmt = $pdo->prepare("SELECT id FROM bookings WHERE id = ?");
        $checkStmt->execute([$id]);
        if (!$checkStmt->fetch(PDO::FETCH_ASSOC)) {
            clean_json_output([
                'success' => false,
                'message' => 'Booking record not found.'
            ]);
        }

        $stmt = $pdo->prepare("UPDATE bookings SET email = :email WHERE id = :id");
        $result = $stmt->execute([':email' => $email, ':id' => $id]);

        if ($result) {
            clean_json_output([
                'success' => true,
                'message' => 'Patient email updated.',
                'booking_id' => $id,
                'email' => $email
            ]);
        } else {
            clean_json_output([
                'success' => false,
                'message' => 'Failed to update patient email in database.'
            ]);
        }
    }
    // ══════════════════════════════════════════════════════════════
    // ACTION: DELETE BOOKING
    // ══════════════════════════════════════════════════════════════
    elseif ($action === 'delete') {
        $stmt = $pdo->prepare("DELETE FROM bookings WHERE id = ?");
        $result = $stmt->execute([$id]);
        
        if ($result) {
            echo json_encode([
                'success' => true,
                'message' => 'Booking request deleted successfully.'
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Failed to delete record.'
            ]);
        }
    } 
    // ══════════════════════════════════════════════════════════════
    // ACTION: SAVE ADMIN/STAFF INTERNAL NOTES
    // ══════════════════════════════════════════════════════════════
    elseif ($action === 'save_notes') {
        $admin_notes = isset($data['admin_notes']) ? trim($data['admin_notes']) : '';
        
        $stmt = $pdo->prepare("UPDATE bookings SET admin_notes = ? WHERE id = ?");
        $result = $stmt->execute([$admin_notes, $id]);
        
        if ($result) {
            echo json_encode([
                'success' => true,
                'message' => 'Internal staff notes saved successfully.'
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Failed to save staff notes.'
            ]);
        }
    } 
    // ══════════════════════════════════════════════════════════════
    // ACTION: RESCHEDULE BOOKING
    // ══════════════════════════════════════════════════════════════
    elseif ($action === 'reschedule') {
        $preferred_date = trim($data['preferred_date'] ?? '');
        $reschedule_reason = isset($data['reschedule_reason']) ? trim($data['reschedule_reason']) : null;
        $notify_customer = isset($data['notify_customer'])
            ? filter_var($data['notify_customer'], FILTER_VALIDATE_BOOLEAN)
            : (isset($data['send_email']) ? filter_var($data['send_email'], FILTER_VALIDATE_BOOLEAN) : true);
        $provided_email = isset($data['email']) ? trim((string)$data['email']) : '';

        if ($provided_email !== '' && !filter_var($provided_email, FILTER_VALIDATE_EMAIL)) {
            clean_json_output(['success' => false, 'message' => 'Please enter a valid patient email address (e.g. patient@example.com).']);
        }

        if (empty($preferred_date)) {
            echo json_encode(['success' => false, 'message' => 'A new appointment date and time is required.']);
            exit;
        }

        // Convert datetime-local format (YYYY-MM-DDTHH:MM) to MySQL DATETIME (YYYY-MM-DD HH:MM:SS)
        $preferred_date = str_replace('T', ' ', $preferred_date);
        if (strlen($preferred_date) === 10) {
            $preferred_date .= ' 11:30:00';
        } elseif (strlen($preferred_date) === 16) {
            $preferred_date .= ':00';
        }

        $forceSlot = !empty($data['force_slot']);
        if ($preferred_date && !$forceSlot) {
            $conflictStmt = $pdo->prepare("
                SELECT id, first_name, last_name, service 
                FROM bookings 
                WHERE preferred_date = ? 
                  AND id != ? 
                  AND status != 'Cancelled' 
                LIMIT 1
            ");
            $conflictStmt->execute([$preferred_date, $id]);
            if ($existing = $conflictStmt->fetch()) {
                $exName = trim($existing['first_name'] . ' ' . ($existing['last_name'] ?? ''));
                $slotFormatted = date('g:i A, D j M Y', strtotime($preferred_date));
                echo json_encode([
                    'success' => false,
                    'has_conflict' => true,
                    'message' => "Slot Conflict: This slot ({$slotFormatted}) is already booked for {$exName}. Please choose another time or confirm override."
                ]);
                exit;
            }
        }

        // Lookup current booking details
        $lookupStmt = $pdo->prepare("SELECT first_name, last_name, phone, email, service, preferred_date, admin_notes, status FROM bookings WHERE id = ?");
        $lookupStmt->execute([$id]);
        $booking = $lookupStmt->fetch();

        if (!$booking) {
            echo json_encode(['success' => false, 'message' => 'Appointment record not found.']);
            exit;
        }

        $old_date = $booking['preferred_date'];
        
        // Log an audit trail entry in admin_notes
        $timestamp = date('d M Y H:i');
        $oldDateStr = $old_date ? date('d M Y H:i', strtotime($old_date)) : 'Flexible';
        $newDateStr = date('d M Y H:i', strtotime($preferred_date));
        $auditEntry = "[Rescheduled on {$timestamp}: {$oldDateStr} ➔ {$newDateStr}" . ($reschedule_reason ? " | Note: {$reschedule_reason}" : "") . "]";
        
        $currentNotes = trim($booking['admin_notes'] ?? '');
        $updated_admin_notes = empty($currentNotes) ? $auditEntry : $currentNotes . "\n" . $auditEntry;

        // Optionally update status if specified or keep existing
        $newStatus = isset($data['status']) && in_array($data['status'], ['Pending', 'Confirmed', 'Completed', 'Cancelled'])
            ? $data['status']
            : ($booking['status'] === 'Pending' ? 'Confirmed' : $booking['status']);

        if ($provided_email !== '') {
            $emailUpdateStmt = $pdo->prepare("UPDATE bookings SET email = :email WHERE id = :id");
            $emailUpdateStmt->execute([':email' => $provided_email, ':id' => $id]);
            $booking['email'] = $provided_email;
        }

        $updateStmt = $pdo->prepare("UPDATE bookings SET preferred_date = ?, admin_notes = ?, status = ? WHERE id = ?");
        $result = $updateStmt->execute([$preferred_date, $updated_admin_notes, $newStatus, $id]);

        if ($result) {
            $mailSent = false;
            $mailNotice = '';
            if ($notify_customer) {
                if (!empty($booking['email'])) {
                    $mailSent = send_reschedule_email($booking['email'], $booking['first_name'], $booking['service'], $old_date, $preferred_date, $reschedule_reason);
                    $mailNotice = $mailSent ? ' and customer notified via email.' : ' (email notification could not be delivered).';
                } else {
                    $mailNotice = ' (customer has no email on file).';
                }
            } else {
                $mailNotice = ' (customer email notification was skipped).';
            }

            clean_json_output([
                'success' => true,
                'message' => 'Appointment rescheduled to ' . $newDateStr . $mailNotice,
                'preferred_date' => $preferred_date,
                'admin_notes' => $updated_admin_notes,
                'status' => $newStatus,
                'email' => $booking['email'] ?? '',
                'mail_sent' => $mailSent
            ]);
        } else {
            clean_json_output(['success' => false, 'message' => 'Failed to update appointment record in database.']);
        }
    }
    // ══════════════════════════════════════════════════════════════
    // ACTIONS: STATUS TRANSITIONS (Confirm, Complete, Cancel)
    // ══════════════════════════════════════════════════════════════
    else {
        $status = 'Pending';
        if ($action === 'confirm') {
            $status = 'Confirmed';
        } elseif ($action === 'complete') {
            $status = 'Completed';
        } elseif ($action === 'cancel') {
            $status = 'Cancelled';
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Unknown action parameter provided.'
            ]);
            exit;
        }

        // Fetch the booking's contact details before updating so we can notify the patient
        $lookupStmt = $pdo->prepare("SELECT first_name, last_name, email, service, preferred_date FROM bookings WHERE id = ?");
        $lookupStmt->execute([$id]);
        $booking = $lookupStmt->fetch();

        $stmt = $pdo->prepare("UPDATE bookings SET status = ? WHERE id = ?");
        $result = $stmt->execute([$status, $id]);

        if ($result) {
            if ($booking && !empty($booking['email'])) {
                send_status_update_email($booking['email'], $booking['first_name'], $booking['service'], $booking['preferred_date'], $status);
            }

            echo json_encode([
                'success' => true,
                'message' => 'Booking status updated successfully to ' . $status . '.',
                'status' => $status
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Failed to update record state.'
            ]);
        }
    }
} catch (PDOException $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Database error occurred: ' . $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log("[admin/update_booking.php] Uncaught error: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Server error occurred: ' . $e->getMessage()
    ]);
}
