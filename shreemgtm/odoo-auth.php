<?php
$origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
header("Access-Control-Allow-Origin: " . ($origin ?: '*'));
header("Access-Control-Allow-Credentials: true");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

$remote_url = "https://tank-sierra-cable-specify.trycloudflare.com";
$db         = "odoo_crm";

function remote_jsonrpc($url, $service, $method, $args) {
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
            "Content-Type: application/json"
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

$raw   = file_get_contents("php://input");
$input = json_decode($raw, true);
if (!is_array($input) || empty($input)) {
    $input = $_POST ?: [];
}

$action   = trim((string)($input['action'] ?? 'login'));
$email    = strtolower(trim($input['email'] ?? ''));
$password = (string)($input['password'] ?? '');

if ($email === '' || $password === '') {
    echo json_encode([
        "success" => false,
        "message" => "Email and password are required."
    ]);
    exit;
}

if ($action === 'login' || $action === 'send_login_otp' || $action === 'verify_login_otp') {
    $auth = remote_jsonrpc($remote_url, "common", "authenticate", [$db, $email, $password, []]);

    if (!empty($auth['error'])) {
        echo json_encode([
            "success" => false,
            "message" => "Odoo server unreachable: " . $auth['error']
        ]);
        exit;
    }

    if (empty($auth['result'])) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid email or password."
        ]);
        exit;
    }

    $uid = (int)$auth['result'];

    echo json_encode([
        "success"      => true,
        "status"       => "success",
        "uid"          => $uid,
        "message"      => "Login successful.",
        "redirect_url" => rtrim($remote_url, "/") . "/odoo/crm"
    ]);
    exit;
}

echo json_encode([
    "success" => false,
    "message" => "Unsupported action."
]);
?>