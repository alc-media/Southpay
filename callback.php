<?php
session_start();
require_once 'radom_db.php';

$apiKey = getenv('SHOPIFY_CLIENT_ID'); 
$apiSecret = getenv('SHOPIFY_CLIENT_SECRET'); 

$params = $_GET;

if (!isset($params['code'], $params['shop'], $params['hmac'], $params['state'])) {
    die("Invalid request parameters.");
}

if (!isset($_SESSION['shopify_oauth_state']) || $params['state'] !== $_SESSION['shopify_oauth_state']) {
    die("State validation failed. Possible CSRF attack.");
}

unset($_SESSION['shopify_oauth_state']);

$shop = $params['shop'];
$hmac = $params['hmac'];
$params_copy = $params;
unset($params_copy['hmac']);
ksort($params_copy);
$computed_hmac = hash_hmac('sha256', http_build_query($params_copy), $apiSecret);

if (!hash_equals($hmac, $computed_hmac)) {
    die("HMAC validation failed.");
}

$url = "https://{$shop}/admin/oauth/access_token";
$payload = [
    "client_id" => $apiKey,
    "client_secret" => $apiSecret,
    "code" => $params['code']
];

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($payload));
$response = json_decode(curl_exec($ch), true);

if (isset($response['access_token'])) {
    $accessToken = $response['access_token'];

    $stmt = $pdo->prepare("
        INSERT INTO shopify_auth (shop_url, access_token) 
        VALUES (:shop, :token) 
        ON DUPLICATE KEY UPDATE access_token = :token
    ");
    
    $stmt->execute([
        ':shop' => $shop,
        ':token' => $accessToken
    ]);

    $redirectUrl = "https://{$shop}/admin/apps/{$apiKey}";
    header("Location: " . $redirectUrl);
    exit;
} else {
    die("Error retrieving access token: " . ($response['error_description'] ?? 'Unknown error'));
}