<?php
$origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
header("Access-Control-Allow-Origin: " . ($origin ?: '*'));
header("Access-Control-Allow-Credentials: true");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// 1. Odoo CRM Config
$remote_url = "https://tank-sierra-cable-specify.trycloudflare.com";
$db         = "odoo_crm";
$username   = "kngpltech@gmail.com";
$api_key    = "Admin123@";

// 2. Storage, Email & OTP Secret Config
$local_file = __DIR__ . "/shreemgtm_leads.json";
$notify_to  = "connect@shreemgtm.co.in";
$from_mail  = "connect@shreemgtm.co.in";
$otp_secret = "ShreemGTM_OTP_Secret_2026_#987";

function get_local_leads($file) {
    if (!file_exists($file)) return [];
    $data = json_decode(@file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

function save_local_leads($file, $leads) {
    @file_put_contents($file, json_encode(array_values($leads), JSON_PRETTY_PRINT), LOCK_EX);
}

function find_duplicate_lead($leads, $email, $phone) {
    foreach ($leads as $existing) {
        $ex_email = strtolower(trim($existing['email_from'] ?? ''));
        $ex_phone = preg_replace('/\s+/', '', trim($existing['phone'] ?? ''));

        if (!empty($email) && $ex_email === $email) {
            return "Duplicate Blocked: Email (" . $email . ") already exists (ID #" . $existing['id'] . ").";
        }
        if (!empty($phone) && $ex_phone === $phone) {
            return "Duplicate Blocked: Phone (" . $phone . ") already exists (ID #" . $existing['id'] . ").";
        }
    }
    return null;
}

function make_otp_token($email, $otp, $expires_at, $secret) {
    $data = $email . "|" . $otp . "|" . $expires_at;
    $sig  = hash_hmac('sha256', $data, $secret);
    return base64_encode($expires_at . "|" . $sig);
}

function verify_otp_token($token, $email, $otp, $secret) {
    if (empty($token) || empty($email) || empty($otp)) return false;
    $decoded = base64_decode($token, true);
    if ($decoded === false || strpos($decoded, '|') === false) return false;

    list($expires_at, $sig) = explode('|', $decoded, 2);
    if (time() > (int)$expires_at) return false;

    $expected_sig = hash_hmac('sha256', $email . "|" . $otp . "|" . $expires_at, $secret);
    return hash_equals($expected_sig, $sig);
}

function remote_jsonrpc($url, $service, $method, $args) {
    if (empty($url)) return null;

    $payload = json_encode([
        "jsonrpc" => "2.0",
        "method"  => "call",
        "params"  => [
            "service" => $service,
            "method"  => $method,
            "args"    => $args
        ],
        "id" => rand(1, 999999)
    ]);

    $ch = curl_init(rtrim($url, "/") . "/jsonrpc");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => [
            "Content-Type: application/json",
            "ngrok-skip-browser-warning: true"
        ]
    ]);

    $response = curl_exec($ch);
    $err      = curl_error($ch);
    curl_close($ch);

    if ($response === false || !empty($err)) {
        return ["error" => $err];
    }

    return json_decode($response, true);
}

function send_user_otp_email($user_email, $otp, $from_mail, $purpose = "Sign Up") {
    $subject = "ShreemGTM " . $purpose . " Verification Code: " . $otp;
    $body    = "Your verification code for ShreemGTM " . $purpose . " is:\n\n"
             . "Verification Code (OTP): " . $otp . "\n"
             . "This code is valid for 10 minutes.\n";

    $headers = "From: ShreemGTM <" . $from_mail . ">\r\n"
             . "Reply-To: " . $from_mail . "\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n";

    return @mail($user_email, $subject, $body, $headers);
}

$raw   = file_get_contents("php://input");
$input = json_decode($raw, true);
if (!is_array($input) || empty($input)) {
    $input = $_POST ?: [];
}

$action = $_GET['action'] ?? ($input['action'] ?? ($_SERVER['REQUEST_METHOD'] === 'GET' ? 'fetch' : 'create'));

if ($action === 'fetch') {
    echo json_encode([
        "status" => "success",
        "leads"  => get_local_leads($local_file)
    ]);
    exit;
}

$lead_email     = isset($input['email']) ? strtolower(trim($input['email'])) : '';
$raw_phone      = trim($input['full_phone'] ?? ($input['phone'] ?? ''));
$lead_phone     = $raw_phone !== '' ? preg_replace('/\s+/', '', $raw_phone) : '';
$contact_name   = trim($input['contact_name'] ?? ($input['name'] ?? ''));
$company        = isset($input['company']) && trim($input['company']) !== '' ? trim($input['company']) : 'ShreemGTM Visitor';
$service        = isset($input['service']) && trim($input['service']) !== '' ? trim($input['service']) : 'Website Inquiry';
$preferred_slot = trim($input['preferred_slot'] ?? '');
$source         = trim($input['source'] ?? 'Website');
$raw_notes      = trim($input['notes'] ?? ($input['message'] ?? ''));
$user_password  = (string)($input['password'] ?? '');

if (empty($lead_email) && empty($lead_phone)) {
    echo json_encode(["status" => "error", "success" => false, "message" => "Email ID or Phone Number is required."]);
    exit;
}

// Step 1: Send / Resend OTP (Stateless Token)
if ($action === 'send_signup_otp') {
    if (empty($lead_email)) {
        echo json_encode([
            "status"  => "error",
            "success" => false,
            "message" => "Email ID is required to send verification code."
        ]);
        exit;
    }

    $local_leads = get_local_leads($local_file);
    $dup_msg = find_duplicate_lead($local_leads, $lead_email, $lead_phone);
    if ($dup_msg !== null) {
        echo json_encode([
            "status"  => "duplicate",
            "success" => false,
            "message" => $dup_msg
        ]);
        exit;
    }

    $otp        = (string)random_int(100000, 999999);
    $expires_at = time() + 600;
    $otp_token  = make_otp_token($lead_email, $otp, $expires_at, $otp_secret);
    $sent_user  = send_user_otp_email($lead_email, $otp, $from_mail, "Sign Up");

    echo json_encode([
        "status"    => $sent_user ? "otp_sent" : "error",
        "success"   => (bool)$sent_user,
        "otp_token" => $sent_user ? $otp_token : "",
        "message"   => $sent_user
            ? "Verification code sent to " . $lead_email . "."
            : "Failed to send verification code to " . $lead_email . "."
    ]);
    exit;
}

// Step 2: Verify OTP (Stateless Token)
if ($action === 'verify_signup_otp') {
    $submitted_otp = preg_replace('/\D/', '', (string)($input['otp'] ?? ''));
    $otp_token     = trim((string)($input['otp_token'] ?? ''));

    if (!verify_otp_token($otp_token, $lead_email, $submitted_otp, $otp_secret)) {
        echo json_encode([
            "status"  => "error",
            "success" => false,
            "message" => "Invalid or expired verification code. Please check the latest code sent to your email."
        ]);
        exit;
    }
}

// Step 3: Duplicate Check
$local_leads = get_local_leads($local_file);
$dup_msg = find_duplicate_lead($local_leads, $lead_email, $lead_phone);
if ($dup_msg !== null) {
    echo json_encode([
        "status"  => "duplicate",
        "success" => false,
        "message" => $dup_msg
    ]);
    exit;
}

$notes_parts = [];
if ($source !== '') $notes_parts[] = "Source: " . $source;
if ($preferred_slot !== '') $notes_parts[] = "Preferred Slot: " . $preferred_slot;
if ($raw_notes !== '') $notes_parts[] = "Message: " . $raw_notes;
$notes = implode(" | ", $notes_parts);

$ip_address = trim($input['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? 'Unavailable'));
$page_url   = trim($input['page_url'] ?? ($input['page'] ?? 'https://shreemgtm.co.in/contact.html'));
$lead_name  = !empty($contact_name) ? $contact_name : ("Lead: " . ($lead_email ?: $lead_phone));

$lead_id      = time();
$odoo_synced  = false;
$odoo_error   = null;
$user_created = false;
$odoo_user_id = null;
$user_error   = null;

$odoo_description = "Service: " . $service
                  . ($source !== '' ? "\nSource: " . $source : "")
                  . ($preferred_slot !== '' ? "\nPreferred Slot: " . $preferred_slot : "")
                  . ($raw_notes !== '' ? "\nMessage: " . $raw_notes : "")
                  . "\nPage: " . $page_url
                  . "\nIP: " . $ip_address;

if (!empty($remote_url)) {
    $auth = remote_jsonrpc($remote_url, "common", "authenticate", [$db, $username, $api_key, []]);
    if (!empty($auth['result'])) {
        $uid = $auth['result'];

        $create = remote_jsonrpc($remote_url, "object", "execute_kw", [
            $db,
            $uid,
            $api_key,
            "crm.lead",
            "create",
            [[
                "name"         => $service . " - " . $lead_name,
                "contact_name" => $lead_name,
                "partner_name" => $company,
                "email_from"   => $lead_email,
                "phone"        => $lead_phone,
                "description"  => $odoo_description
            ]]
        ]);

        if (!empty($create['result'])) {
            $lead_id     = $create['result'];
            $odoo_synced = true;
        } else {
            $odoo_error = $create['error']['data']['message'] ?? ($create['error']['message'] ?? 'Odoo lead creation failed');
        }

        if ($user_password !== '' && $lead_email !== '') {
            $existingUsers = remote_jsonrpc($remote_url, "object", "execute_kw", [
                $db, $uid, $api_key,
                "res.users", "search",
                [[["login", "=", $lead_email]]]
            ]);

            if (!empty($existingUsers['result']) && is_array($existingUsers['result'])) {
                $odoo_user_id = $existingUsers['result'][0];
                $user_error   = "User already exists in Odoo";
            } else {
                $groupIds = [];

                $grpInternal = remote_jsonrpc($remote_url, "object", "execute_kw", [
                    $db, $uid, $api_key,
                    "ir.model.data", "search_read",
                    [[["module", "=", "base"], ["name", "=", "group_user"]]],
                    ["fields" => ["res_id"]]
                ]);
                if (!empty($grpInternal['result'][0]['res_id'])) {
                    $groupIds[] = (int)$grpInternal['result'][0]['res_id'];
                }

                $grpSales = remote_jsonrpc($remote_url, "object", "execute_kw", [
                    $db, $uid, $api_key,
                    "ir.model.data", "search_read",
                    [[["module", "=", "sales_team"], ["name", "=", "group_sale_salesman"]]],
                    ["fields" => ["res_id"]]
                ]);
                if (!empty($grpSales['result'][0]['res_id'])) {
                    $groupIds[] = (int)$grpSales['result'][0]['res_id'];
                }

                $userPayload = [
                    "name"     => ($company !== '' && $company !== 'ShreemGTM Visitor') ? ($lead_name . " (" . $company . ")") : $lead_name,
                    "login"    => $lead_email,
                    "email"    => $lead_email,
                    "password" => $user_password,
                    "active"   => true
                ];
                if (!empty($groupIds)) {
                    $userPayload["group_ids"] = [[6, 0, $groupIds]];
                }

                $userRes = remote_jsonrpc($remote_url, "object", "execute_kw", [
                    $db, $uid, $api_key,
                    "res.users", "create",
                    [$userPayload]
                ]);

                if (!empty($userRes['result'])) {
                    $user_created = true;
                    $odoo_user_id = $userRes['result'];
                } else {
                    $user_error = $userRes['error']['data']['message'] ?? ($userRes['error']['message'] ?? 'Failed to create Odoo user');
                }
            }
        }
    } else {
        $odoo_error = $auth['error']['data']['message'] ?? ($auth['error']['message'] ?? 'Odoo authentication failed');
    }
}

$record = [
    "id"             => $lead_id,
    "name"           => $lead_name,
    "contact_name"   => $lead_name,
    "partner_name"   => $company,
    "email_from"     => $lead_email,
    "phone"          => $lead_phone,
    "service"        => $service,
    "source"         => $source,
    "preferred_slot" => $preferred_slot,
    "notes"          => $notes,
    "ip_address"     => $ip_address,
    "page_url"       => $page_url,
    "odoo_synced"    => $odoo_synced,
    "odoo_error"     => $odoo_error,
    "user_created"   => $user_created,
    "odoo_user_id"   => $odoo_user_id,
    "user_error"     => $user_error,
    "created_at"     => date("Y-m-d H:i:s")
];

array_unshift($local_leads, $record);
save_local_leads($local_file, $local_leads);

$subject = "New ShreemGTM Lead: " . $lead_name . " (" . $service . ")";
$body    = "New lead received on ShreemGTM:\n\n"
         . "Lead ID: " . $lead_id . "\n"
         . "Odoo Synced: " . ($odoo_synced ? "Yes" : "No") . "\n"
         . "User Created: " . ($user_created ? "Yes (ID #" . $odoo_user_id . ")" : "No") . "\n"
         . "Source: " . $source . "\n"
         . "Name: " . $lead_name . "\n"
         . "Email: " . $lead_email . "\n"
         . "Phone: " . $lead_phone . "\n"
         . "Company: " . $company . "\n"
         . "Service: " . $service . "\n"
         . "Preferred Slot: " . $preferred_slot . "\n"
         . "Message: " . $raw_notes . "\n"
         . "Page URL: " . $page_url . "\n"
         . "IP Address: " . $ip_address . "\n"
         . "Time: " . $record["created_at"] . "\n";

$headers = "From: ShreemGTM <" . $from_mail . ">\r\n"
         . "Reply-To: " . ($lead_email ?: $from_mail) . "\r\n"
         . "Content-Type: text/plain; charset=UTF-8\r\n";

$mail_sent = @mail($notify_to, $subject, $body, $headers);

echo json_encode([
    "status"       => "success",
    "success"      => true,
    "ok"           => true,
    "lead_id"      => $lead_id,
    "odoo_synced"  => $odoo_synced,
    "odoo_error"   => $odoo_error,
    "user_created" => $user_created,
    "odoo_user_id" => $odoo_user_id,
    "user_error"   => $user_error,
    "mail_sent"    => $mail_sent
]);
?>