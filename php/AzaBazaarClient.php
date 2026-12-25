<?php
declare(strict_types=1);

/**
 * AzaBazaar Enterprise X — Official Lightweight PHP SDK (v43.0.0)
 * Docs: https://developer.azabazaar.com
 * Repo: https://github.com/AzaBazaar/azabazaar-sdk
 * PHP:  8.2+ / 8.3+ / 8.4+
 */

final class AzaBazaarException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $errorCode = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $previousReference = null,
        public readonly ?string $requestId = null,
        public readonly mixed $response = null
    ) {
        parent::__construct($message, $statusCode);
    }
}

final class AzaBazaarClient
{
    private string $apiKey;
    private string $baseUrl;
    private bool $sandbox;

    public function __construct(
        string $apiKey,
        ?bool $sandbox = null,
        private readonly int $timeout = 30,
        ?string $baseUrl = null,
        private readonly bool $autoRetryPacing = true,
        private readonly int $maxPacingWaitSeconds = 5,
        private readonly int $maxPacingRetries = 2,
        private readonly bool $throwOnError = false
    ) {
        $this->apiKey = trim($apiKey);
        if ($this->apiKey === '') {
            throw new InvalidArgumentException('AzaBazaarClient requires a valid API key.');
        }

        $isTestKey     = (bool)preg_match('/^(sk_test_|pk_test_|azb_test_)/i', $this->apiKey);
        $this->sandbox = $sandbox ?? $isTestKey;
        $defaultBase   = $this->sandbox ? 'https://sandbox.azabazaar.com' : 'https://api.azabazaar.com';
        $this->baseUrl = rtrim($baseUrl !== null && trim($baseUrl) !== '' ? trim($baseUrl) : $defaultBase, '/');
    }

    public static function newIdempotencyKey(string $prefix = 'req'): string
    {
        $cleanPrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'req';
        $data        = random_bytes(16);
        $data[6]     = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8]     = chr((ord($data[8]) & 0x3f) | 0x80);
        $uuid        = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
        return $cleanPrefix . '_' . $uuid;
    }

    // =========================================================================
    // 0. SYSTEM & HEALTH
    // =========================================================================

    public function health(): array
    {
        return $this->request('GET', '/health');
    }

    // =========================================================================
    // 1. WALLETS, SETTLEMENT & LEDGER
    // =========================================================================

    public function getBalance(): array
    {
        return $this->request('GET', '/wallet/balance');
    }

    public function getSettlementAccount(): array
    {
        return $this->request('GET', '/wallet/settlement');
    }

    public function updateSettlementAccount(
        string $accountNumber,
        string $bankCode,
        bool $autoSettlementEnabled = true,
        string $settlementSchedule = 'daily'
    ): array {
        return $this->request('POST', '/wallet/settlement', [
            'account_number'          => $accountNumber,
            'bank_code'               => $bankCode,
            'auto_settlement_enabled' => $autoSettlementEnabled,
            'settlement_schedule'     => $settlementSchedule,
        ]);
    }

    public function getTransactions(int $limit = 20, int $offset = 0, string $service = ''): array
    {
        return $this->request('GET', '/transactions' . $this->buildQuery([
            'limit'   => $limit,
            'offset'  => $offset,
            'service' => $service,
        ]));
    }

    // =========================================================================
    // 2. VTU TELECOM (AIRTIME, DATA & MTN FIBREX)
    // =========================================================================

    public function getNetworks(): array
    {
        return $this->request('GET', '/vtu/networks');
    }

    public function getDataPlans(int|string $networkId, string $planType = ''): array
    {
        return $this->request('GET', '/vtu/plans' . $this->buildQuery([
            'network_id' => $networkId,
            'category'   => 'data',
            'plan_type'  => $planType,
        ]));
    }

    public function getAirtimeRules(int|string $networkId): array
    {
        return $this->request('GET', '/vtu/plans' . $this->buildQuery([
            'network_id' => $networkId,
            'category'   => 'airtime',
        ]));
    }

    public function getFibrexPlans(): array
    {
        return $this->request('GET', '/vtu/fibrex/plans');
    }

    public function verifyFibrex(string $fibrexNumber): array
    {
        return $this->request('POST', '/vtu/fibrex/verify', [
            'fibrex_number' => $fibrexNumber,
        ]);
    }

    public function buyAirtime(
        string $phone,
        float $amount,
        int|string $network = 0,
        ?string $idempotencyKey = null,
        string $airtimeType = 'VTU'
    ): array {
        $payload = [
            'service_category' => 'airtime',
            'phone'            => $phone,
            'amount'           => $amount,
            'airtime_type'     => $airtimeType,
        ];
        if ($network !== 0 && $network !== '') {
            $payload[is_int($network) ? 'network_id' : 'network'] = $network;
        }
        return $this->request('POST', '/vtu/purchase', $payload, $idempotencyKey ?? self::newIdempotencyKey('air'));
    }

    public function buyData(
        string $phone,
        string $serviceId,
        int|string $network = 0,
        ?string $idempotencyKey = null
    ): array {
        $payload = [
            'service_category' => 'data',
            'phone'            => $phone,
            'service_id'       => $serviceId,
        ];
        if ($network !== 0 && $network !== '') {
            $payload[is_int($network) ? 'network_id' : 'network'] = $network;
        }
        return $this->request('POST', '/vtu/purchase', $payload, $idempotencyKey ?? self::newIdempotencyKey('data'));
    }

    public function buyFibrex(
        string $fibrexNumber,
        string $serviceId,
        ?string $idempotencyKey = null
    ): array {
        return $this->request('POST', '/vtu/purchase', [
            'service_category' => 'fibrex',
            'fibrex_number'    => $fibrexNumber,
            'service_id'       => $serviceId,
            'network_id'       => 1,
        ], $idempotencyKey ?? self::newIdempotencyKey('fbx'));
    }

    public function getVtuStatus(string $reference): array
    {
        return $this->request('GET', '/vtu/status' . $this->buildQuery(['reference' => $reference]));
    }

    // =========================================================================
    // 3. AIRTIME-TO-CASH CONVERSION
    // =========================================================================

    public function getAirtimeCashRates(?string $network = null): array
    {
        return $this->request('GET', '/airtime-cash/rates' . $this->buildQuery(['network' => $network]));
    }

    public function sendAirtimeCashOtp(string $phone, float $amount, string $network = 'MTN'): array
    {
        return $this->request('POST', '/airtime-cash/otp', [
            'phone'   => $phone,
            'network' => $network,
            'amount'  => $amount,
        ]);
    }

    public function verifyAirtimeCashOtp(string $phone, string $otp, float $amount, string $network = 'MTN'): array
    {
        return $this->request('POST', '/airtime-cash/verify-otp', [
            'phone'   => $phone,
            'network' => $network,
            'otp'     => $otp,
            'amount'  => $amount,
        ]);
    }

    public function liquidateAirtimeCash(
        string $phone,
        float $amount,
        string $sharePin,
        string $identifier,
        string $network = 'MTN',
        ?string $bankCode = null,
        ?string $accountNumber = null,
        ?string $accountName = null,
        bool $useSettlementAccount = false,
        ?string $idempotencyKey = null
    ): array {
        $payload = array_filter([
            'phone'                  => $phone,
            'network'                => $network,
            'amount'                 => $amount,
            'share_pin'              => $sharePin,
            'identifier'             => $identifier,
            'bank_code'              => $bankCode,
            'account_number'         => $accountNumber,
            'account_name'           => $accountName,
            'use_settlement_account' => $useSettlementAccount,
        ], static fn($v): bool => $v !== null && $v !== '');

        return $this->request('POST', '/airtime-cash/liquidate', $payload, $idempotencyKey ?? self::newIdempotencyKey('a2c'));
    }

    public function submitAirtimeCashUssd(
        string $senderPhone,
        float $amount,
        string $network = 'MTN',
        ?string $bankCode = null,
        ?string $accountNumber = null,
        bool $useSettlementAccount = false
    ): array {
        $payload = array_filter([
            'sender_phone'           => $senderPhone,
            'network'                => $network,
            'amount'                 => $amount,
            'bank_code'              => $bankCode,
            'account_number'         => $accountNumber,
            'use_settlement_account' => $useSettlementAccount,
        ], static fn($v): bool => $v !== null && $v !== '');

        return $this->request('POST', '/airtime-cash/ussd', $payload);
    }

    public function submitAirtimeCashPin(
        string $phone,
        float $amount,
        string $cardPin,
        string $network = 'MTN',
        ?string $serialNumber = null,
        ?string $bankCode = null,
        ?string $accountNumber = null,
        bool $useSettlementAccount = false
    ): array {
        $payload = array_filter([
            'phone'                  => $phone,
            'network'                => $network,
            'amount'                 => $amount,
            'card_pin'               => $cardPin,
            'serial_number'          => $serialNumber,
            'bank_code'              => $bankCode,
            'account_number'         => $accountNumber,
            'use_settlement_account' => $useSettlementAccount,
        ], static fn($v): bool => $v !== null && $v !== '');

        return $this->request('POST', '/airtime-cash/pin', $payload);
    }

    public function requeryAirtimeCash(string $reference): array
    {
        return $this->request('GET', '/airtime-cash/requery' . $this->buildQuery(['reference' => $reference]));
    }

    // =========================================================================
    // 4. UTILITY BILLS (POWER, CABLE TV, EDUCATION)
    // =========================================================================

    public function getBillServices(?string $type = null): array
    {
        return $this->request('GET', '/bills/services' . $this->buildQuery(['type' => $type]));
    }

    public function getBillPackages(string $serviceCode): array
    {
        return $this->request('GET', '/bills/packages' . $this->buildQuery(['service_code' => $serviceCode]));
    }

    public function validateBillCustomer(string $serviceCode, string $customerAccount, string $meterType = 'prepaid'): array
    {
        return $this->request('POST', '/bills/validate', [
            'service_code'     => $serviceCode,
            'customer_account' => $customerAccount,
            'meter_type'       => $meterType,
        ]);
    }

    public function payBill(
        string $serviceCode,
        string $customerAccount,
        ?float $amount = null,
        ?string $packageCode = null,
        string $meterType = 'prepaid',
        ?string $idempotencyKey = null
    ): array {
        $payload = array_filter([
            'service_code'     => $serviceCode,
            'customer_account' => $customerAccount,
            'amount'           => $amount,
            'package_code'     => $packageCode,
            'meter_type'       => $meterType,
        ], static fn($v): bool => $v !== null && $v !== '');

        return $this->request('POST', '/bills/purchase', $payload, $idempotencyKey ?? self::newIdempotencyKey('bill'));
    }

    public function getBillStatus(string $reference): array
    {
        return $this->request('GET', '/bills/status' . $this->buildQuery(['reference' => $reference]));
    }

    // =========================================================================
    // 5. PVA, EMAIL OTP, TRAVEL eSIM & PRIVATE PROXIES
    // =========================================================================

    public function getPvaCategories(): array
    {
        return $this->request('GET', '/pva/categories');
    }

    public function getPvaServices(?string $channel = null, ?string $country = null, ?string $category = null): array
    {
        return $this->request('GET', '/pva/services' . $this->buildQuery([
            'channel'  => $channel,
            'country'  => $country,
            'category' => $category,
        ]));
    }

    public function orderPva(
        string $serviceId,
        ?string $channel = null,
        ?string $targetSite = null,
        ?string $mailType = null,
        ?string $idempotencyKey = null
    ): array {
        $payload = array_filter([
            'service_id'  => $serviceId,
            'channel'     => $channel,
            'target_site' => $targetSite,
            'mail_type'   => $mailType,
        ], static fn($v): bool => $v !== null && $v !== '');

        return $this->request('POST', '/pva/order', $payload, $idempotencyKey ?? self::newIdempotencyKey('pva'));
    }

    public function getPvaStatus(string $reference): array
    {
        return $this->request('GET', '/pva/sms' . $this->buildQuery(['reference' => $reference]));
    }

    public function resendPvaOtp(string $orderReference): array
    {
        return $this->request('POST', '/pva/resend', ['order_reference' => $orderReference]);
    }

    public function cancelPvaOrder(string $orderReference): array
    {
        return $this->request('POST', '/pva/cancel', ['order_reference' => $orderReference]);
    }

    public function getPvaOrders(int $limit = 20, ?string $status = null): array
    {
        return $this->request('GET', '/pva/orders' . $this->buildQuery([
            'limit'  => $limit,
            'status' => $status,
        ]));
    }

    // =========================================================================
    // 6. SOCIAL MEDIA BOOST (SMM)
    // =========================================================================

    public function getSocialCategories(): array
    {
        return $this->request('GET', '/social/categories');
    }

    public function getSocialServices(
        ?string $category = null,
        ?string $search = null,
        ?string $platform = null,
        bool $hasRefill = false,
        bool $hasDripfeed = false,
        bool $hasCancel = false,
        bool $commentsOnly = false,
        ?int $limit = null
    ): array {
        return $this->request('GET', '/social/services' . $this->buildQuery([
            'category'      => $category,
            'search'        => $search,
            'platform'      => $platform,
            'has_refill'    => $hasRefill ? 1 : null,
            'has_dripfeed'  => $hasDripfeed ? 1 : null,
            'has_cancel'    => $hasCancel ? 1 : null,
            'comments_only' => $commentsOnly ? 1 : null,
            'limit'         => $limit,
        ]));
    }

    public function getSocialService(string $serviceId): array
    {
        return $this->request('GET', '/social/service' . $this->buildQuery(['service_id' => $serviceId]));
    }

    public function quoteSocialOrder(string $serviceId, int $quantity, ?int $runs = null): array
    {
        $payload = ['service_id' => $serviceId, 'quantity' => $quantity];
        if ($runs !== null) $payload['runs'] = $runs;
        return $this->request('POST', '/social/quote', $payload);
    }

    public function orderSocialBoost(
        string $serviceId,
        string $link,
        ?int $quantity = null,
        string|array|null $comments = null,
        ?int $runs = null,
        ?int $interval = null,
        ?string $note = null,
        bool $allowDuplicate = false,
        ?string $idempotencyKey = null
    ): array {
        $payload = array_filter([
            'service_id'      => $serviceId,
            'link'            => $link,
            'quantity'        => $quantity,
            'comments'        => $comments,
            'runs'            => $runs,
            'interval'        => $interval,
            'note'            => $note,
            'allow_duplicate' => $allowDuplicate ? true : null,
        ], static fn($v): bool => $v !== null && $v !== '');

        return $this->request('POST', '/social/order', $payload, $idempotencyKey ?? self::newIdempotencyKey('smm'));
    }

    public function getSocialOrders(int $limit = 20, int $offset = 0, ?string $status = null, ?string $search = null): array
    {
        return $this->request('GET', '/social/orders' . $this->buildQuery([
            'limit'  => $limit,
            'offset' => $offset,
            'status' => $status,
            'search' => $search,
        ]));
    }

    public function getSocialOrderStatus(string $reference): array
    {
        return $this->request('GET', '/social/status' . $this->buildQuery(['reference' => $reference]));
    }

    public function cancelSocialOrder(string $reference): array
    {
        return $this->request('POST', '/social/cancel', ['reference' => $reference]);
    }

    public function refillSocialOrder(string|array $referenceOrReferences): array
    {
        $payload = is_array($referenceOrReferences)
            ? ['references' => array_values($referenceOrReferences)]
            : ['reference' => $referenceOrReferences];
        return $this->request('POST', '/social/refill', $payload);
    }

    public function getSocialRefillStatus(int $refillId): array
    {
        return $this->request('GET', '/social/refill/status' . $this->buildQuery(['refill_id' => $refillId]));
    }

    // =========================================================================
    // 7. CRYPTO & GIFTCARDS
    // =========================================================================

    public function getCryptoAssets(): array
    {
        return $this->request('GET', '/crypto/assets');
    }

    public function getGiftcardProducts(): array
    {
        return $this->request('GET', '/giftcards/products');
    }

    public function tradeGiftcard(
        string $productId,
        float $cardAmount,
        string $cardCode = '',
        array $imageUrls = [],
        ?string $idempotencyKey = null
    ): array {
        $payload = [
            'product_id'  => $productId,
            'card_amount' => $cardAmount,
            'image_urls'  => array_values($imageUrls),
        ];
        if ($cardCode !== '') $payload['card_code'] = $cardCode;
        return $this->request('POST', '/giftcards/trade', $payload, $idempotencyKey ?? self::newIdempotencyKey('gft'));
    }

    // =========================================================================
    // 8. BANKS & DIRECT NUBAN TRANSFERS
    // =========================================================================

    public function getBanks(?string $search = null): array
    {
        return $this->request('GET', '/banks' . $this->buildQuery(['search' => $search]));
    }

    public function resolveBankAccount(string $accountNumber, string $bankCode): array
    {
        return $this->request('POST', '/banks/resolve', [
            'account_number' => $accountNumber,
            'bank_code'      => $bankCode,
        ]);
    }

    public function sendTransfer(
        string $accountNumber,
        string $bankCode,
        float $amount,
        string $narration = 'Merchant Payout',
        ?string $idempotencyKey = null,
        ?string $accountName = null,
        bool $useSettlementAccount = false
    ): array {
        $payload = array_filter([
            'account_number'         => $accountNumber,
            'bank_code'              => $bankCode,
            'amount'                 => $amount,
            'narration'              => $narration,
            'account_name'           => $accountName,
            'use_settlement_account' => $useSettlementAccount ? true : null,
        ], static fn($v): bool => $v !== null && $v !== '');

        return $this->request('POST', '/transfers/send', $payload, $idempotencyKey ?? self::newIdempotencyKey('trf'));
    }

    // =========================================================================
    // 9. WEBHOOKS & SIGNATURE VERIFICATION
    // =========================================================================

    public function getWebhookSettings(): array
    {
        return $this->request('GET', '/webhooks');
    }

    public function updateWebhookSettings(string $endpointUrl, bool $isActive = true): array
    {
        return $this->request('POST', '/webhooks', [
            'endpoint_url' => $endpointUrl,
            'is_active'    => $isActive ? 1 : 0,
        ]);
    }

    /**
     * Verifies `X-AzaBazaar-Signature` (HMAC-SHA256 hex digest of raw request body).
     * Optionally checks `X-AzaBazaar-Timestamp` against `$maxAgeSeconds` (300s default).
     */
    public static function verifyWebhookSignature(
        string $rawBody,
        string $signatureHeader,
        string $webhookSecret,
        string|int|null $timestampHeader = null,
        int $maxAgeSeconds = 300
    ): bool {
        $cleanSig = strtolower(trim($signatureHeader));
        if ($webhookSecret === '' || strlen($cleanSig) !== 64 || !ctype_xdigit($cleanSig)) {
            return false;
        }

        if ($timestampHeader !== null && trim((string)$timestampHeader) !== '') {
            $tsStr = trim((string)$timestampHeader);
            if (!ctype_digit($tsStr) || abs(time() - (int)$tsStr) > max(60, $maxAgeSeconds)) {
                return false;
            }
        }

        $expected = hash_hmac('sha256', $rawBody, $webhookSecret);
        return hash_equals($expected, $cleanSig);
    }

    // =========================================================================
    // HTTP TRANSPORT & SMART COOLDOWN PACING
    // =========================================================================

    private function buildQuery(array $params): string
    {
        $filtered = array_filter($params, static fn($v): bool => $v !== null && $v !== '');
        if (empty($filtered)) return '';
        return '?' . http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
    }

    public function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $upperMethod = strtoupper(trim($method));
        $cleanPath   = str_starts_with($path, '/') ? $path : '/' . $path;
        $url         = $this->baseUrl . $cleanPath;
        $hasBody     = ($body !== null && !in_array($upperMethod, ['GET', 'HEAD'], true));

        $attempt = 0;
        while (true) {
            $headers = [
                'Authorization: Bearer ' . $this->apiKey,
                'Accept: application/json',
            ];
            if ($hasBody) {
                $headers[] = 'Content-Type: application/json';
            }
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
            }

            $respHeaders = [];
            $ch          = curl_init($url);
            if ($ch === false) {
                $errOut = ['status' => false, 'http_code' => 0, 'message' => 'Failed to initialize cURL'];
                if ($this->throwOnError) throw new AzaBazaarException($errOut['message']);
                return $errOut;
            }

            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS      => 0,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_TIMEOUT        => max(1, $this->timeout),
                CURLOPT_CONNECTTIMEOUT => min(10, max(2, $this->timeout)),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_CUSTOMREQUEST  => $upperMethod,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
                    $len = strlen($headerLine);
                    if (str_contains($headerLine, ':')) {
                        [$hk, $hv] = explode(':', $headerLine, 2);
                        $respHeaders[strtolower(trim($hk))] = trim($hv);
                    }
                    return $len;
                },
            ];
            if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            if ($hasBody) {
                $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            curl_setopt_array($ch, $opts);
            $raw  = curl_exec($ch);
            $err  = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);

            if (!is_string($raw) || trim($raw) === '') {
                $errOut = [
                    'status'     => false,
                    'http_code'  => $code,
                    'request_id' => $respHeaders['x-request-id'] ?? null,
                    'message'    => $err !== '' ? $err : 'Empty gateway response',
                ];
                if ($this->throwOnError) {
                    throw new AzaBazaarException($errOut['message'], $code, null, null, null, $errOut['request_id']);
                }
                return $errOut;
            }

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $errOut = [
                    'status'     => false,
                    'http_code'  => $code,
                    'request_id' => $respHeaders['x-request-id'] ?? null,
                    'message'    => "Unexpected non-JSON response (HTTP {$code})",
                    'raw'        => $raw,
                ];
                if ($this->throwOnError) {
                    throw new AzaBazaarException($errOut['message'], $code, null, null, null, $errOut['request_id'], $raw);
                }
                return $errOut;
            }

            $retryAfterSec = isset($decoded['retry_after_seconds'])
                ? (int)$decoded['retry_after_seconds']
                : (isset($respHeaders['retry-after']) && ctype_digit($respHeaders['retry-after']) ? (int)$respHeaders['retry-after'] : null);
            $errCode   = isset($decoded['code']) ? (string)$decoded['code'] : null;
            $requestId = $respHeaders['x-request-id'] ?? ($decoded['request_id'] ?? null);

            // Auto-wait ONLY on short pacing cooldowns (never auto-retry DUPLICATE_ORDER_COOLDOWN or DUPLICATE_IN_FLIGHT)
            $isPacingCooldown = ($code === 429 && in_array($errCode, ['ORDER_COOLDOWN_ACTIVE', 'ORDER_SLOWDOWN_BUSY'], true));
            if (
                $this->autoRetryPacing
                && $isPacingCooldown
                && $attempt < $this->maxPacingRetries
                && $retryAfterSec !== null
                && $retryAfterSec > 0
                && $retryAfterSec <= $this->maxPacingWaitSeconds
            ) {
                $attempt++;
                usleep((int)(($retryAfterSec + 0.15) * 1_000_000));
                continue;
            }

            $decoded['http_code'] ??= $code;
            if ($requestId !== null && !isset($decoded['request_id'])) {
                $decoded['request_id'] = $requestId;
            }
            if ($retryAfterSec !== null && !isset($decoded['retry_after_seconds'])) {
                $decoded['retry_after_seconds'] = $retryAfterSec;
            }

            if ($this->throwOnError && ($code >= 400 || (isset($decoded['status']) && $decoded['status'] === false))) {
                throw new AzaBazaarException(
                    (string)($decoded['message'] ?? "API request failed (HTTP {$code})"),
                    $code,
                    $errCode,
                    $retryAfterSec,
                    isset($decoded['previous_reference']) ? (string)$decoded['previous_reference'] : null,
                    $requestId,
                    $decoded
                );
            }

            return $decoded;
        }
    }
}
