<?php
require_once 'vendor/autoload.php';
require_once __DIR__ . '/env_loader.php';
require_once __DIR__ . '/radom_db.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// --- BLOCO DE SEGURANÇA JWT ---
$headers = getallheaders();
$jwt = str_replace('Bearer ', '', $headers['Authorization'] ?? '');
$apiSecret = getenv('SHOPIFY_CLIENT_SECRET');

try {
    if (!$jwt) throw new Exception("Unauthorized: Missing token");

    $decoded = JWT::decode($jwt, new Key($apiSecret, 'HS256'));
    $shopHost = parse_url($decoded->dest, PHP_URL_HOST); // Extrai a loja do token assinado

    $stmt = $pdo->prepare("SELECT access_token FROM shopify_auth WHERE shop_url = ?");
    $stmt->execute([$shopHost]);
    $auth = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$auth) throw new Exception("Shop $shopHost not found");
    $accessToken = $auth['access_token'];

} catch (Exception $e) {
    http_response_code(401);
    echo json_encode(['error' => 'Auth Failed', 'details' => $e->getMessage()]);
    exit;
}

// --- PROCESSAMENTO DO INPUT ---
$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON input']);
    exit;
}

$orderId = $input['orderId'] ?? '';
$orderName = isset($input['orderName']) ? trim((string)$input['orderName']) : '';

// --- CONSTRUÇÃO DA QUERY GRAPHQL (Mantendo a lógica de fallback por Nome ou ID) ---
if ($orderName !== '') {
    if ($orderName[0] !== '#') $orderName = '#' . $orderName;
    $query = 'query ($q: String!) {
        orders(first: 1, query: $q) {
            edges {
                node {
                    id name currencyCode
                    customerJourneySummary {
                        firstVisit { landingPage source utmParameters { campaign source medium term content } }
                    }
                    currentTotalPriceSet { shopMoney { amount currencyCode } }
                    totalPriceSet { shopMoney { amount currencyCode } }
                    paymentGatewayNames
                }
            }
        }
        shop {
            metafields(first: 20, namespace: "radom") {
                edges { node { key value } }
            }
        }
    }';
    $vars = ['q' => "name:$orderName"];
} else {
    $numericId = preg_replace('/[^0-9]/', '', $orderId);
    $query = 'query ($id: ID!) {
        order(id: $id) {
            id name currencyCode
            customerJourneySummary {
                firstVisit { landingPage source utmParameters { campaign source medium term content } }
            }
            currentTotalPriceSet { shopMoney { amount currencyCode } }
            totalPriceSet { shopMoney { amount currencyCode } }
            paymentGatewayNames
        }
        shop {
            metafields(first: 20, namespace: "radom") {
                edges { node { key value } }
            }
        }
    }';
    $vars = ['id' => "gid://shopify/Order/$numericId"];
}

// --- EXECUÇÃO DO CURL ---
$ch = curl_init("https://$shopHost/admin/api/2024-07/graphql.json");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        "Content-Type: application/json",
        "X-Shopify-Access-Token: $accessToken"
    ],
    CURLOPT_POSTFIELDS => json_encode(['query' => $query, 'variables' => $vars]),
    CURLOPT_TIMEOUT => 10
]);

$response = curl_exec($ch);
$curlError = curl_error($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($curlError) {
    http_response_code(500);
    echo json_encode(['error' => 'Shopify API Connection Error', 'details' => $curlError]);
    exit;
}

$result = json_decode($response, true);
$dataRoot = $result['data'] ?? [];

// Lógica de extração da ordem conforme a query usada
$order = !empty($orderName) ? ($dataRoot['orders']['edges'][0]['node'] ?? null) : ($dataRoot['order'] ?? null);

if (!$order) {
    http_response_code(404);
    echo json_encode(['error' => 'Order not found', 'debug_id' => $orderId, 'debug_name' => $orderName]);
    exit;
}

// --- TRATAMENTO DE METADATA E CONFIGURAÇÕES ---
$config = [];
foreach ($dataRoot['shop']['metafields']['edges'] ?? [] as $edge) {
    $config[$edge['node']['key']] = $edge['node']['value'];
}

// Função de segurança para sincronizar com a tua DB local (se existir)
if (function_exists('radom_upsert_shopify_order')) {
    radom_upsert_shopify_order($order);
}

// --- RESPOSTA FINAL ---
$total = (float)($order['currentTotalPriceSet']['shopMoney']['amount'] ?? $order['totalPriceSet']['shopMoney']['amount'] ?? 0);

echo json_encode([
    'total' => $total,
    'currency' => $order['currencyCode'],
    'origin' => [
        'landing' => $order['customerJourneySummary']['firstVisit']['landingPage'] ?? null,
        'source' => $order['customerJourneySummary']['firstVisit']['source'] ?? null,
        'utm' => $order['customerJourneySummary']['firstVisit']['utmParameters'] ?? null
    ],
    'config' => $config,
    'shop_domain' => $shopHost
]);