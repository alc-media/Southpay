<?php
require_once 'vendor/autoload.php';
require_once __DIR__ . '/env_loader.php';
require_once __DIR__ . '/radom_db.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

$LOG_FILE = __DIR__ . '/save-radom-session.log';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$headers = getallheaders();
$jwt = str_replace('Bearer ', '', $headers['Authorization'] ?? '');
$apiSecret = getenv('SHOPIFY_CLIENT_SECRET');

try {
    if (!$jwt) throw new Exception("Unauthorized");
    $decoded = JWT::decode($jwt, new Key($apiSecret, 'HS256'));
    $shopHost = parse_url($decoded->dest, PHP_URL_HOST);
    $stmt = $pdo->prepare("SELECT access_token FROM shopify_auth WHERE shop_url = ?");
    $stmt->execute([$shopHost]);
    $auth = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$auth) throw new Exception("Shop not found");
    $accessToken = $auth['access_token'];
} catch (Exception $e) {
    http_response_code(401);
    echo json_encode(['error' => $e->getMessage()]);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!$data || empty($data['orderId']) || empty($data['checkoutSessionId'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing data']);
    exit;
}

$orderId = $data['orderId'];
$checkoutSessionId = $data['checkoutSessionId'];
$checkoutUrl = $data['checkoutUrl'] ?? null;
$shopifyUserId = isset($data['shopify_user_id']) ? (int)$data['shopify_user_id'] : null;

$origin = $data['origin'] ?? [];
$config = $data['config'] ?? [];
$landingSite = $origin['landing'] ?? ($config['store_url'] ?? null);

$ownerId = "gid://shopify/Order/{$orderId}";
$mutation = 'mutation metafieldsSet($metafields: [MetafieldsSetInput!]!) { metafieldsSet(metafields: $metafields) { metafields { id namespace key value } userErrors { field message } } }';
$variables = [
    'metafields' => [[
        'ownerId' => $ownerId,
        'namespace' => 'radom',
        'key' => 'checkout_session_id',
        'type' => 'single_line_text_field',
        'value' => (string)$checkoutSessionId
    ]]
];

$ch = curl_init("https://{$shopHost}/admin/api/2024-07/graphql.json");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Shopify-Access-Token: {$accessToken}"],
    CURLOPT_POSTFIELDS => json_encode(['query' => $mutation, 'variables' => $variables])
]);
$response = curl_exec($ch);
$curlErr = curl_error($ch);
curl_close($ch);

if ($curlErr) {
    file_put_contents($LOG_FILE, "CURL ERROR: $curlErr\n", FILE_APPEND);
}

try {
    if (function_exists('radom_link_checkout_session')) {
        radom_link_checkout_session(
            $checkoutSessionId,
            $shopifyUserId,
            (int)$orderId,
            $ownerId,
            $checkoutUrl,
            null,
            null,
            'linked',
            [
                'source' => 'save-radom-session.php',
                'landing_site' => $landingSite,
                'source_name' => $origin['source'] ?? null,
                'utm' => $origin['utm'] ?? null,
                'success_url' => $config['successUrl'] ?? null,
                'cancel_url' => $config['cancelUrl'] ?? null
            ]
        );
    }
} catch (Exception $e) {
    file_put_contents($LOG_FILE, "DB ERROR: " . $e->getMessage() . "\n", FILE_APPEND);
}

echo json_encode(['success' => true]);