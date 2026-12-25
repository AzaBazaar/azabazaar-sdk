<?php
declare(strict_types=1);

require_once __DIR__ . '/AzaBazaarClient.php';

// Switch $sandbox = false when going Live with your sk_live_ / azb_live_ key.
// autoRetryPacing: true automatically waits on short 429 pacing cooldowns (up to 5s).
$apiKey = getenv('AZABAZAAR_API_KEY') ?: 'sk_test_YOUR_SANDBOX_KEY';

$azb = new AzaBazaarClient(
    apiKey: $apiKey,
    sandbox: true,
    autoRetryPacing: true,
    maxPacingWaitSeconds: 5,
    throwOnError: false
);

// 1. Check Wallet / Sandbox Float Balance
echo "=== 1. Balance ===\n";
print_r($azb->getBalance());

// 2. Fetch Active Networks & MTN Data Plans
echo "\n=== 2. Networks ===\n";
print_r($azb->getNetworks());

echo "\n=== 3. MTN Data Plans ===\n";
$plans = $azb->getDataPlans(1);
print_r(array_slice($plans['plans'] ?? [], 0, 2));

// 3. Purchase Airtime (with explicit Idempotency-Key)
echo "\n=== 4. Purchase Airtime ===\n";
$airKey = AzaBazaarClient::newIdempotencyKey('air');
$airRes = $azb->buyAirtime(
    phone: '08069309367',
    amount: 100,
    network: 1,
    idempotencyKey: $airKey,
    airtimeType: 'VTU'
);
print_r($airRes);

// 4. Purchase Data Bundle (SDK auto-paces if within the 3s interval)
echo "\n=== 5. Purchase Data Bundle ===\n";
$dataKey = AzaBazaarClient::newIdempotencyKey('data');
$dataRes = $azb->buyData(
    phone: '08069309367',
    serviceId: 'MT-0112',
    network: 1,
    idempotencyKey: $dataKey
);
print_r($dataRes);

// Replaying the same Idempotency-Key safely returns the existing order (no double debit)
echo "\n=== 6. Safe Idempotent Replay ===\n";
print_r($azb->buyData('08069309367', 'MT-0112', 1, $dataKey));

// 5. Check VTU Order Status
if (!empty($dataRes['order_reference'])) {
    echo "\n=== 7. Check Order Status ===\n";
    print_r($azb->getVtuStatus((string)$dataRes['order_reference']));
}

// 6. MTN FibreX: List Plans, Verify Customer ID & Activate
echo "\n=== 8. MTN FibreX Plans ===\n";
print_r($azb->getFibrexPlans());

echo "\n=== 9. Verify FibreX Customer ID ===\n";
$fbxVerify = $azb->verifyFibrex('FN12345');
print_r($fbxVerify);

echo "\n=== 10. Activate MTN FibreX ===\n";
$fbxRes = $azb->buyFibrex(
    fibrexNumber: 'FN12345',
    serviceId: 'FX-0001',
    idempotencyKey: AzaBazaarClient::newIdempotencyKey('fbx')
);
print_r($fbxRes);

// 7. Handling Cooldown Manually (when throwOnError: true or autoRetryPacing: false)
$strictAzb = new AzaBazaarClient($apiKey, sandbox: true, autoRetryPacing: false, throwOnError: true);
try {
    $strictAzb->buyAirtime('08069309367', 100, 1);
} catch (AzaBazaarException $e) {
    if ($e->statusCode === 429) {
        echo "\n[Cooldown Hit] Code={$e->errorCode}, Wait={$e->retryAfterSeconds}s, PrevRef={$e->previousReference}\n";
    } else {
        echo "\n[API Error {$e->statusCode}] {$e->getMessage()}\n";
    }
}

// 8. Webhook Signature Verification Example (for your webhook endpoint)
$sampleRawBody = '{"event":"vtu.completed","data":{"reference":"AZB-VTU-8F29A10C","status":"successful"},"timestamp":1795782000}';
$sampleSecret  = 'whsec_your_webhook_secret';
$sampleSig     = hash_hmac('sha256', $sampleRawBody, $sampleSecret);
$isValid       = AzaBazaarClient::verifyWebhookSignature($sampleRawBody, $sampleSig, $sampleSecret);
echo "\nWebhook signature valid: " . ($isValid ? 'YES' : 'NO') . "\n";
