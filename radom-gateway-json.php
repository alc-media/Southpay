<?php
require_once __DIR__ . '/radom_db.php';
require_once __DIR__ . '/env_loader.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

$data = json_decode(file_get_contents('php://input'), true);
$action = $_GET['action'] ?? '';
$shopDomain = '';

if (isset($data['metadata'])) {
    foreach ($data['metadata'] as $meta) {
        if ($meta['key'] === 'shop_domain') {
            $shopDomain = $meta['value'];
            break;
        }
    }
}

if (empty($shopDomain)) {
    http_response_code(400);
    exit;
}

$stmt = $pdo->prepare("SELECT radom_api_token FROM shopify_auth WHERE shop_url = ?");
$stmt->execute([$shopDomain]);
$auth = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$auth || empty($auth['radom_api_token'])) {
    http_response_code(403);
    exit;
}

$RADOM_API_TOKEN = $auth['radom_api_token'];

if (isset($data['order_id'])) {
    $data['metadata'][] = ['key' => 'shopify_order_id', 'value' => (string)$data['order_id']];
}

$url = ($action === 'checkout-session') ? 'https://api.radom.com/checkout_session' : 'https://api.radom.com/payment_link';

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: ' . $RADOM_API_TOKEN],
    CURLOPT_POSTFIELDS => json_encode($data)
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$decoded = json_decode($response, true);
if ($action === 'checkout-session' && isset($decoded['checkoutSessionId']) && function_exists('radom_link_checkout_session')) {
    radom_link_checkout_session(
        $decoded['checkoutSessionId'],
        (int)$data['order_id'],
        "gid://shopify/Order/{$data['order_id']}",
        $decoded['checkoutSessionUrl'],
        (float)$data['total'],
        $data['currency'],
        $decoded['status'] ?? 'created',
        ['source' => 'radom-gateway-json.php']
    );
}

http_response_code($httpCode);
echo $response;