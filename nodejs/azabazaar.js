import crypto from 'node:crypto';
import { setTimeout as sleep } from 'node:timers/promises';

export class AzaBazaarError extends Error {
  constructor(message, {
    statusCode = 0,
    code = null,
    retryAfterSeconds = null,
    previousReference = null,
    requestId = null,
    response = null,
  } = {}) {
    super(message);
    this.name = 'AzaBazaarError';
    this.statusCode = statusCode;
    this.code = code;
    this.retryAfterSeconds = retryAfterSeconds;
    this.previousReference = previousReference;
    this.requestId = requestId;
    this.response = response;
  }
}

export class AzaBazaarClient {
  /**
   * @param {string} apiKey - Live (`sk_live_...`) or Sandbox (`sk_test_...`) API key
   * @param {object} [options]
   * @param {boolean} [options.sandbox] - Defaults to true if apiKey starts with `sk_test_` or `azb_test_`
   * @param {string}  [options.baseUrl] - Optional custom base URL override
   * @param {number}  [options.timeoutMs=30000] - Per-request timeout in ms
   * @param {boolean} [options.autoRetryPacing=true] - Auto-wait on short 429 pacing cooldowns
   * @param {number}  [options.maxPacingWaitSeconds=5] - Max Retry-After seconds to auto-wait
   * @param {number}  [options.maxPacingRetries=2] - Max automatic pacing retries
   */
  constructor(apiKey, {
    sandbox = undefined,
    baseUrl = undefined,
    timeoutMs = 30000,
    autoRetryPacing = true,
    maxPacingWaitSeconds = 5,
    maxPacingRetries = 2,
  } = {}) {
    if (!apiKey || typeof apiKey !== 'string' || !apiKey.trim()) {
      throw new Error('AzaBazaarClient requires a valid API key.');
    }

    this.apiKey = apiKey.trim();
    const isTestKey = /^(sk_test_|pk_test_|azb_test_)/i.test(this.apiKey);
    this.sandbox = typeof sandbox === 'boolean' ? sandbox : isTestKey;
    this.baseUrl = (baseUrl || (this.sandbox ? 'https://sandbox.azabazaar.com' : 'https://api.azabazaar.com')).replace(/\/+$/, '');
    this.timeoutMs = Math.max(1000, Number(timeoutMs) || 30000);
    this.autoRetryPacing = Boolean(autoRetryPacing);
    this.maxPacingWaitSeconds = Math.max(1, Math.min(30, Number(maxPacingWaitSeconds) || 5));
    this.maxPacingRetries = Math.max(0, Math.min(5, Number(maxPacingRetries) || 2));
  }

  static newIdempotencyKey(prefix = 'req') {
    const cleanPrefix = String(prefix || 'req').replace(/[^a-zA-Z0-9_-]/g, '');
    return `${cleanPrefix}_${crypto.randomUUID()}`;
  }

  #buildQuery(params = {}) {
    const qs = new URLSearchParams();
    for (const [k, v] of Object.entries(params)) {
      if (v !== undefined && v !== null && v !== '') {
        qs.set(k, String(v));
      }
    }
    const str = qs.toString();
    return str ? `?${str}` : '';
  }

  async request(method, path, body = null, { idempotencyKey = null, headers: extraHeaders = {} } = {}) {
    const upperMethod = String(method || 'GET').toUpperCase();
    const cleanPath = path.startsWith('/') ? path : `/${path}`;
    const url = `${this.baseUrl}${cleanPath}`;

    let attempt = 0;
    while (true) {
      const headers = {
        'Authorization': `Bearer ${this.apiKey}`,
        'Accept': 'application/json',
        ...extraHeaders,
      };

      const hasBody = body !== null && body !== undefined && !['GET', 'HEAD'].includes(upperMethod);
      if (hasBody) {
        headers['Content-Type'] = 'application/json';
      }
      if (idempotencyKey) {
        headers['Idempotency-Key'] = String(idempotencyKey);
      }

      const res = await fetch(url, {
        method: upperMethod,
        headers,
        body: hasBody ? JSON.stringify(body) : undefined,
        signal: AbortSignal.timeout(this.timeoutMs),
      });

      const rawText = await res.text();
      let parsed = null;
      if (rawText) {
        try {
          parsed = JSON.parse(rawText);
        } catch {
          parsed = null;
        }
      }

      if (res.ok && parsed && parsed.status !== false) {
        return parsed;
      }

      const retryAfterHeader = res.headers.get('Retry-After');
      const retryAfterSec = parsed?.retry_after_seconds
        ?? (retryAfterHeader && /^\d+$/.test(retryAfterHeader.trim()) ? Number(retryAfterHeader.trim()) : null);
      const errCode = parsed?.code || null;
      const requestId = res.headers.get('X-Request-ID') || parsed?.request_id || null;

      // Only auto-wait on short per-user pacing cooldowns (never auto-retry DUPLICATE_ORDER_COOLDOWN / DUPLICATE_IN_FLIGHT)
      const isPacingCooldown = res.status === 429
        && (errCode === 'ORDER_COOLDOWN_ACTIVE' || errCode === 'ORDER_SLOWDOWN_BUSY');

      if (
        this.autoRetryPacing
        && isPacingCooldown
        && attempt < this.maxPacingRetries
        && retryAfterSec !== null
        && retryAfterSec > 0
        && retryAfterSec <= this.maxPacingWaitSeconds
      ) {
        attempt++;
        await sleep((retryAfterSec + 0.15) * 1000);
        continue;
      }

      const msg = parsed?.message || parsed?.error || `HTTP ${res.status} from ${cleanPath}`;
      throw new AzaBazaarError(msg, {
        statusCode: res.status,
        code: errCode,
        retryAfterSeconds: retryAfterSec,
        previousReference: parsed?.previous_reference || null,
        requestId,
        response: parsed ?? rawText,
      });
    }
  }

  // =========================================================================
  // 0. SYSTEM & HEALTH
  // =========================================================================

  health() {
    return this.request('GET', '/health');
  }

  // =========================================================================
  // 1. WALLETS, SETTLEMENT & LEDGER
  // =========================================================================

  getBalance() {
    return this.request('GET', '/wallet/balance');
  }

  getSettlementAccount() {
    return this.request('GET', '/wallet/settlement');
  }

  updateSettlementAccount({
    accountNumber,
    bankCode,
    autoSettlementEnabled = true,
    settlementSchedule = 'daily',
  }) {
    return this.request('POST', '/wallet/settlement', {
      account_number: accountNumber,
      bank_code: bankCode,
      auto_settlement_enabled: Boolean(autoSettlementEnabled),
      settlement_schedule: settlementSchedule,
    });
  }

  getTransactions({ limit = 20, offset = 0, service = '' } = {}) {
    return this.request('GET', `/transactions${this.#buildQuery({ limit, offset, service })}`);
  }

  // =========================================================================
  // 2. VTU TELECOM (AIRTIME, DATA & MTN FIBREX)
  // =========================================================================

  getNetworks() {
    return this.request('GET', '/vtu/networks');
  }

  getDataPlans(networkId, planType = '') {
    return this.request('GET', `/vtu/plans${this.#buildQuery({
      network_id: networkId,
      category: 'data',
      plan_type: planType,
    })}`);
  }

  getAirtimeRules(networkId) {
    return this.request('GET', `/vtu/plans${this.#buildQuery({
      network_id: networkId,
      category: 'airtime',
    })}`);
  }

  getFibrexPlans() {
    return this.request('GET', '/vtu/fibrex/plans');
  }

  verifyFibrex(fibrexNumber) {
    return this.request('POST', '/vtu/fibrex/verify', {
      fibrex_number: fibrexNumber,
    });
  }

  buyAirtime({
    phone,
    amount,
    networkId = undefined,
    airtimeType = 'VTU',
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('air'),
  }) {
    return this.request('POST', '/vtu/purchase', {
      service_category: 'airtime',
      phone,
      amount,
      ...(networkId ? { network_id: networkId } : {}),
      airtime_type: airtimeType,
    }, { idempotencyKey });
  }

  buyData({
    phone,
    serviceId,
    networkId = undefined,
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('data'),
  }) {
    return this.request('POST', '/vtu/purchase', {
      service_category: 'data',
      phone,
      service_id: serviceId,
      ...(networkId ? { network_id: networkId } : {}),
    }, { idempotencyKey });
  }

  buyFibrex({
    fibrexNumber,
    serviceId,
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('fbx'),
  }) {
    return this.request('POST', '/vtu/purchase', {
      service_category: 'fibrex',
      fibrex_number: fibrexNumber,
      service_id: serviceId,
      network_id: 1,
    }, { idempotencyKey });
  }

  getVtuStatus(reference) {
    return this.request('GET', `/vtu/status${this.#buildQuery({ reference })}`);
  }

  // =========================================================================
  // 3. AIRTIME-TO-CASH CONVERSION
  // =========================================================================

  getAirtimeCashRates(network = '') {
    return this.request('GET', `/airtime-cash/rates${this.#buildQuery({ network })}`);
  }

  sendAirtimeCashOtp({ phone, network = 'MTN', amount }) {
    return this.request('POST', '/airtime-cash/otp', { phone, network, amount });
  }

  verifyAirtimeCashOtp({ phone, network = 'MTN', otp, amount }) {
    return this.request('POST', '/airtime-cash/verify-otp', { phone, network, otp, amount });
  }

  liquidateAirtimeCash({
    phone,
    network = 'MTN',
    amount,
    sharePin,
    identifier,
    bankCode = undefined,
    accountNumber = undefined,
    accountName = undefined,
    useSettlementAccount = false,
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('a2c'),
  }) {
    return this.request('POST', '/airtime-cash/liquidate', {
      phone,
      network,
      amount,
      share_pin: sharePin,
      identifier,
      ...(bankCode ? { bank_code: bankCode } : {}),
      ...(accountNumber ? { account_number: accountNumber } : {}),
      ...(accountName ? { account_name: accountName } : {}),
      use_settlement_account: Boolean(useSettlementAccount),
    }, { idempotencyKey });
  }

  submitAirtimeCashUssd({
    senderPhone,
    network = 'MTN',
    amount,
    bankCode = undefined,
    accountNumber = undefined,
    useSettlementAccount = false,
  }) {
    return this.request('POST', '/airtime-cash/ussd', {
      sender_phone: senderPhone,
      network,
      amount,
      ...(bankCode ? { bank_code: bankCode } : {}),
      ...(accountNumber ? { account_number: accountNumber } : {}),
      use_settlement_account: Boolean(useSettlementAccount),
    });
  }

  submitAirtimeCashPin({
    phone,
    network = 'MTN',
    amount,
    cardPin,
    serialNumber = undefined,
    bankCode = undefined,
    accountNumber = undefined,
    useSettlementAccount = false,
  }) {
    return this.request('POST', '/airtime-cash/pin', {
      phone,
      network,
      amount,
      card_pin: cardPin,
      ...(serialNumber ? { serial_number: serialNumber } : {}),
      ...(bankCode ? { bank_code: bankCode } : {}),
      ...(accountNumber ? { account_number: accountNumber } : {}),
      use_settlement_account: Boolean(useSettlementAccount),
    });
  }

  requeryAirtimeCash(reference) {
    return this.request('GET', `/airtime-cash/requery${this.#buildQuery({ reference })}`);
  }

  // =========================================================================
  // 4. UTILITY BILLS (POWER, CABLE TV, EDUCATION)
  // =========================================================================

  getBillServices(type = '') {
    return this.request('GET', `/bills/services${this.#buildQuery({ type })}`);
  }

  getBillPackages(serviceCode) {
    return this.request('GET', `/bills/packages${this.#buildQuery({ service_code: serviceCode })}`);
  }

  validateBillCustomer({ serviceCode, customerAccount, meterType = 'prepaid' }) {
    return this.request('POST', '/bills/validate', {
      service_code: serviceCode,
      customer_account: customerAccount,
      meter_type: meterType,
    });
  }

  payBill({
    serviceCode,
    customerAccount,
    amount = undefined,
    packageCode = undefined,
    meterType = 'prepaid',
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('bill'),
  }) {
    return this.request('POST', '/bills/purchase', {
      service_code: serviceCode,
      customer_account: customerAccount,
      ...(amount !== undefined ? { amount } : {}),
      ...(packageCode ? { package_code: packageCode } : {}),
      meter_type: meterType,
    }, { idempotencyKey });
  }

  getBillStatus(reference) {
    return this.request('GET', `/bills/status${this.#buildQuery({ reference })}`);
  }

  // =========================================================================
  // 5. PVA, EMAIL OTP, TRAVEL eSIM & PRIVATE PROXIES
  // =========================================================================

  getPvaCategories() {
    return this.request('GET', '/pva/categories');
  }

  getPvaServices({ channel = '', country = '', category = '' } = {}) {
    return this.request('GET', `/pva/services${this.#buildQuery({ channel, country, category })}`);
  }

  orderPva({
    serviceId,
    channel = '',
    targetSite = '',
    mailType = '',
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('pva'),
  }) {
    return this.request('POST', '/pva/order', {
      service_id: serviceId,
      ...(channel ? { channel } : {}),
      ...(targetSite ? { target_site: targetSite } : {}),
      ...(mailType ? { mail_type: mailType } : {}),
    }, { idempotencyKey });
  }

  getPvaStatus(reference) {
    return this.request('GET', `/pva/sms${this.#buildQuery({ reference })}`);
  }

  resendPvaOtp(orderReference) {
    return this.request('POST', '/pva/resend', { order_reference: orderReference });
  }

  cancelPvaOrder(orderReference) {
    return this.request('POST', '/pva/cancel', { order_reference: orderReference });
  }

  getPvaOrders({ limit = 20, status = '' } = {}) {
    return this.request('GET', `/pva/orders${this.#buildQuery({ limit, status })}`);
  }

  // =========================================================================
  // 6. SOCIAL MEDIA BOOST (SMM)
  // =========================================================================

  getSocialCategories() {
    return this.request('GET', '/social/categories');
  }

  getSocialServices({
    category = '',
    search = '',
    platform = '',
    hasRefill = false,
    hasDripfeed = false,
    hasCancel = false,
    commentsOnly = false,
    limit = undefined,
  } = {}) {
    return this.request('GET', `/social/services${this.#buildQuery({
      category,
      search,
      platform,
      ...(hasRefill ? { has_refill: 1 } : {}),
      ...(hasDripfeed ? { has_dripfeed: 1 } : {}),
      ...(hasCancel ? { has_cancel: 1 } : {}),
      ...(commentsOnly ? { comments_only: 1 } : {}),
      limit,
    })}`);
  }

  getSocialService(serviceId) {
    return this.request('GET', `/social/service${this.#buildQuery({ service_id: serviceId })}`);
  }

  quoteSocialOrder({ serviceId, quantity, runs = undefined }) {
    return this.request('POST', '/social/quote', {
      service_id: serviceId,
      quantity,
      ...(runs !== undefined ? { runs } : {}),
    });
  }

  orderSocialBoost({
    serviceId,
    link,
    quantity = undefined,
    comments = undefined,
    runs = undefined,
    interval = undefined,
    note = undefined,
    allowDuplicate = false,
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('smm'),
  }) {
    return this.request('POST', '/social/order', {
      service_id: serviceId,
      link,
      ...(quantity !== undefined ? { quantity } : {}),
      ...(comments !== undefined ? { comments } : {}),
      ...(runs !== undefined ? { runs } : {}),
      ...(interval !== undefined ? { interval } : {}),
      ...(note ? { note } : {}),
      ...(allowDuplicate ? { allow_duplicate: true } : {}),
    }, { idempotencyKey });
  }

  getSocialOrders({ limit = 20, offset = 0, status = '', search = '' } = {}) {
    return this.request('GET', `/social/orders${this.#buildQuery({ limit, offset, status, search })}`);
  }

  getSocialOrderStatus(reference) {
    return this.request('GET', `/social/status${this.#buildQuery({ reference })}`);
  }

  cancelSocialOrder(reference) {
    return this.request('POST', '/social/cancel', { reference });
  }

  refillSocialOrder(referenceOrReferences) {
    const body = Array.isArray(referenceOrReferences)
      ? { references: referenceOrReferences }
      : { reference: referenceOrReferences };
    return this.request('POST', '/social/refill', body);
  }

  getSocialRefillStatus(refillId) {
    return this.request('GET', `/social/refill/status${this.#buildQuery({ refill_id: refillId })}`);
  }

  // =========================================================================
  // 7. CRYPTO & GIFTCARDS
  // =========================================================================

  getCryptoAssets() {
    return this.request('GET', '/crypto/assets');
  }

  getGiftcardProducts() {
    return this.request('GET', '/giftcards/products');
  }

  tradeGiftcard({
    productId,
    cardAmount,
    cardCode = '',
    imageUrls = [],
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('gft'),
  }) {
    return this.request('POST', '/giftcards/trade', {
      product_id: productId,
      card_amount: cardAmount,
      ...(cardCode ? { card_code: cardCode } : {}),
      image_urls: imageUrls,
    }, { idempotencyKey });
  }

  // =========================================================================
  // 8. BANKS & DIRECT NUBAN TRANSFERS
  // =========================================================================

  getBanks(search = '') {
    return this.request('GET', `/banks${this.#buildQuery({ search })}`);
  }

  resolveBankAccount({ accountNumber, bankCode }) {
    return this.request('POST', '/banks/resolve', {
      account_number: accountNumber,
      bank_code: bankCode,
    });
  }

  sendTransfer({
    amount,
    accountNumber = undefined,
    bankCode = undefined,
    accountName = undefined,
    narration = 'Merchant Payout',
    useSettlementAccount = false,
    idempotencyKey = AzaBazaarClient.newIdempotencyKey('trf'),
  }) {
    return this.request('POST', '/transfers/send', {
      amount,
      ...(accountNumber ? { account_number: accountNumber } : {}),
      ...(bankCode ? { bank_code: bankCode } : {}),
      ...(accountName ? { account_name: accountName } : {}),
      narration,
      use_settlement_account: Boolean(useSettlementAccount),
    }, { idempotencyKey });
  }

  // =========================================================================
  // 9. WEBHOOK SETTINGS & SIGNATURE VERIFICATION
  // =========================================================================

  getWebhookSettings() {
    return this.request('GET', '/webhooks');
  }

  updateWebhookSettings({ endpointUrl, isActive = true }) {
    return this.request('POST', '/webhooks', {
      endpoint_url: endpointUrl,
      is_active: isActive ? 1 : 0,
    });
  }

  /**
   * Verifies `X-AzaBazaar-Signature` (HMAC-SHA256 hex digest of the raw request body).
   *
   * @param {string|Buffer} rawBody - Exact raw request body bytes
   * @param {string} signatureHeader - Value of `X-AzaBazaar-Signature`
   * @param {string} webhookSecret - Your `whsec_...` secret token
   * @param {object} [options]
   * @param {string|number} [options.timestampHeader] - Optional `X-AzaBazaar-Timestamp` for replay check
   * @param {number} [options.maxAgeSeconds=300] - Replay tolerance window when `timestampHeader` is passed
   * @returns {boolean}
   */
  static verifyWebhook(rawBody, signatureHeader, webhookSecret, {
    timestampHeader = null,
    maxAgeSeconds = 300,
  } = {}) {
    if (!webhookSecret || !signatureHeader) return false;

    const cleanSig = String(signatureHeader).trim().toLowerCase();
    if (!/^[0-9a-f]{64}$/.test(cleanSig)) return false;

    if (timestampHeader !== null && timestampHeader !== undefined && String(timestampHeader).trim() !== '') {
      const ts = Number(timestampHeader);
      if (!Number.isFinite(ts) || Math.abs(Date.now() / 1000 - ts) > Math.max(60, maxAgeSeconds)) {
        return false;
      }
    }

    const payloadBuf = Buffer.isBuffer(rawBody) ? rawBody : Buffer.from(String(rawBody ?? ''), 'utf8');
    const expected = crypto.createHmac('sha256', String(webhookSecret)).update(payloadBuf).digest('hex');

    const a = Buffer.from(expected, 'hex');
    const b = Buffer.from(cleanSig, 'hex');
    return a.length === b.length && crypto.timingSafeEqual(a, b);
  }
}

export default AzaBazaarClient;
