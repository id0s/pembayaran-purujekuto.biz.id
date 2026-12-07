<?php

namespace App\Libraries;

use Config\Database;

class GopayMerchantService
{
    public const GOBIZ_BASE_URL = 'https://api.gobiz.co.id';
    public const GOJEK_BASE_URL = 'https://api.gojekapi.com';
    public const DEFAULT_CLIENT_ID = 'go-biz-web-new';
    public const DEFAULT_APP_ID = 'go-biz-web-dashboard';
    public const REFRESH_BUFFER_SECONDS = 300;

    private array $settings = [];
    private string $accessToken = '';
    private string $refreshToken = '';
    private int $expiresAt = 0;
    private string $merchantId = '';
    private string $merchantName = '';
    private string $staticQris = '';
    private string $clientId = self::DEFAULT_CLIENT_ID;
    private string $otpToken = '';

    public function __construct()
    {
        $this->loadSettings();
    }

    /**
     * Muat kredensial dan state sesi GoPay Merchant (GoBiz) dari DB / .env
     */
    public function loadSettings(): void
    {
        $this->settings = [];
        try {
            $db = Database::connect();
            $rows = $db->table('merchant_settings')->get()->getResultArray();
            foreach ($rows as $row) {
                $this->settings[$row['key_name']] = (string) ($row['key_value'] ?? '');
            }
        } catch (\Throwable $e) {
            // Abaikan error DB saat inisialisasi CLI terisolasi
        }

        $this->accessToken  = $this->getSetting('gopay_access_token', 'GOPAY_ACCESS_TOKEN', '');
        $this->refreshToken = $this->getSetting('gopay_refresh_token', 'GOPAY_REFRESH_TOKEN', '');
        $this->expiresAt    = (int) $this->getSetting('gopay_expires_at', 'GOPAY_EXPIRES_AT', '0');
        $this->merchantId   = $this->getSetting('gopay_merchant_id', 'GOPAY_MERCHANT_ID', '');
        $this->merchantName = $this->getSetting('gopay_merchant_name', 'GOPAY_MERCHANT_NAME', '');
        $this->staticQris   = $this->getSetting('gopay_static_qris', 'GOPAY_STATIC_QRIS', '');
        $this->clientId     = $this->getSetting('gopay_client_id', 'GOPAY_CLIENT_ID', self::DEFAULT_CLIENT_ID) ?: self::DEFAULT_CLIENT_ID;
        $this->otpToken     = $this->getSetting('gopay_otp_token', '', '');
    }

    private function getSetting(string $dbKey, string $envKey = '', string $default = ''): string
    {
        if (isset($this->settings[$dbKey]) && $this->settings[$dbKey] !== '') {
            return $this->settings[$dbKey];
        }
        if ($envKey !== '') {
            $envVal = env($envKey);
            if ($envVal !== null && $envVal !== '') {
                return (string) $envVal;
            }
        }
        return $default;
    }

    /**
     * Simpan key/value pengaturan GoPay Merchant ke tabel merchant_settings
     */
    public function saveSettings(array $data): bool
    {
        $allowedKeys = [
            'gopay_access_token',
            'gopay_refresh_token',
            'gopay_expires_at',
            'gopay_merchant_id',
            'gopay_merchant_name',
            'gopay_static_qris',
            'gopay_client_id',
            'gopay_otp_token',
        ];

        $db = Database::connect();
        $builder = $db->table('merchant_settings');

        foreach ($allowedKeys as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $val = trim((string) $data[$key]);
            $exists = $builder->where('key_name', $key)->countAllResults();
            if ($exists > 0) {
                $builder->where('key_name', $key)->update([
                    'key_value'  => $val,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } else {
                $builder->insert([
                    'key_name'   => $key,
                    'key_value'  => $val,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        }

        $this->loadSettings();
        return true;
    }

    public function isConfigured(): bool
    {
        return $this->accessToken !== '' || $this->refreshToken !== '';
    }

    public function getStaticQris(): string
    {
        return $this->staticQris;
    }

    public function getMerchantName(): string
    {
        return $this->merchantName !== '' ? $this->merchantName : 'Zharstore';
    }

    public function getNmid(): string
    {
        if (preg_match('/ID\d{13}/', $this->staticQris, $m)) {
            return $m[0];
        }
        return 'ID1026656543570';
    }

    public function getSummary(): array
    {
        return [
            'configured'        => $this->isConfigured(),
            'merchant_id'       => $this->merchantId,
            'merchant_name'     => $this->merchantName,
            'has_access_token'  => $this->accessToken !== '',
            'has_refresh_token' => $this->refreshToken !== '',
            'has_static_qris'   => $this->staticQris !== '',
            'expires_at'        => $this->expiresAt > 0 ? date('Y-m-d H:i:s', $this->expiresAt) : null,
        ];
    }

    /**
     * Langkah 1 Login GoBiz: Minta kode OTP ke nomor HP terdaftar
     */
    public function requestOtp(string $phoneNumber, string $countryCode = '62'): array
    {
        $normalized = $this->normalizePhone($phoneNumber);
        if ($normalized === '') {
            return [
                'status'  => 'error',
                'code'    => 400,
                'message' => 'Nomor HP tidak valid.',
            ];
        }

        $resp = $this->requestJson(
            'POST',
            self::GOBIZ_BASE_URL . '/goid/login/request',
            [
                'client_id'    => $this->clientId,
                'phone_number' => $normalized,
                'country_code' => ltrim($countryCode, '+') ?: '62',
            ],
            ['Authorization: Bearer'],
            false
        );

        if (!$resp['ok']) {
            return [
                'status'  => 'error',
                'code'    => $resp['http_code'] ?: 502,
                'message' => $resp['message'] ?: 'Gagal meminta OTP GoBiz.',
                'raw'     => $resp['data'],
            ];
        }

        $data = $resp['data']['data'] ?? [];
        $otpToken = $data['otp_token'] ?? $data['token'] ?? '';
        if ($otpToken !== '') {
            $this->saveSettings(['gopay_otp_token' => $otpToken]);
        }

        return [
            'status'    => 'success',
            'code'      => 200,
            'message'   => 'OTP GoPay Merchant berhasil dikirim.',
            'otp_token' => $otpToken,
            'raw'       => $resp['data'],
        ];
    }

    /**
     * Langkah 2 Login GoBiz: Tukar OTP menjadi access_token + refresh_token, lalu sinkronkan profil merchant
     */
    public function verifyOtp(string $otp, ?string $otpToken = null): array
    {
        $tokenToUse = trim((string) ($otpToken ?: $this->otpToken));
        if ($tokenToUse === '' || trim($otp) === '') {
            return [
                'status'  => 'error',
                'code'    => 400,
                'message' => 'OTP dan otp_token wajib diisi (panggil request-otp lebih dulu).',
            ];
        }

        $resp = $this->requestJson(
            'POST',
            self::GOBIZ_BASE_URL . '/goid/token',
            [
                'client_id'  => $this->clientId,
                'grant_type' => 'otp',
                'data'       => [
                    'otp'       => trim($otp),
                    'otp_token' => $tokenToUse,
                ],
            ],
            ['Authorization: Bearer'],
            false
        );

        if (!$resp['ok'] || empty($resp['data']['access_token'])) {
            return [
                'status'  => 'error',
                'code'    => $resp['http_code'] ?: 401,
                'message' => $resp['message'] ?: 'Verifikasi OTP GoBiz gagal.',
                'raw'     => $resp['data'],
            ];
        }

        $this->persistTokenResponse($resp['data']);
        $sync = $this->syncMerchantProfile();

        return [
            'status'   => 'success',
            'code'     => 200,
            'message'  => 'Login GoPay Merchant berhasil.',
            'merchant' => $sync['merchant'] ?? $this->getSummary(),
        ];
    }

    /**
     * Simpan access_token / refresh_token GoPay Merchant langsung (tanpa lewat request-otp server)
     */
    public function setTokens(string $accessToken, string $refreshToken = '', string $merchantId = ''): array
    {
        $accessToken  = trim(preg_replace('/^Bearer\s+/i', '', $accessToken));
        $refreshToken = trim($refreshToken);
        $merchantId   = trim($merchantId);

        if ($accessToken === '' && $refreshToken === '') {
            return [
                'status'  => 'error',
                'code'    => 400,
                'message' => 'Minimal access_token atau refresh_token wajib diisi.',
            ];
        }

        $data = [];
        if ($accessToken !== '') {
            $data['gopay_access_token'] = $accessToken;
            $data['gopay_expires_at']   = (string) $this->extractJwtExp($accessToken);
        }
        if ($refreshToken !== '') {
            $data['gopay_refresh_token'] = $refreshToken;
        }
        if ($merchantId !== '') {
            $data['gopay_merchant_id'] = $merchantId;
        }

        $this->saveSettings($data);

        if ($this->accessToken === '' && $this->refreshToken !== '') {
            $ref = $this->refreshToken();
            if (($ref['status'] ?? '') !== 'success') {
                return $ref;
            }
        }

        $this->syncMerchantProfile();
        $health = $this->checkHealth();

        return [
            'status'  => $health['healthy'] ? 'success' : 'warning',
            'code'    => $health['healthy'] ? 200 : 502,
            'message' => $health['message'],
            'health'  => $health,
        ];
    }

    /**
     * Perbarui access_token menggunakan refresh_token GoID OAuth2
     */
    public function refreshToken(): array
    {
        if ($this->refreshToken === '') {
            return [
                'status'  => 'error',
                'code'    => 401,
                'message' => 'Refresh token GoPay Merchant belum tersedia. Silakan login OTP ulang.',
            ];
        }

        $resp = $this->requestJson(
            'POST',
            self::GOBIZ_BASE_URL . '/goid/token',
            [
                'client_id'  => $this->clientId,
                'grant_type' => 'refresh_token',
                'data'       => [
                    'refresh_token' => $this->refreshToken,
                ],
            ],
            ['Authorization: Bearer'],
            false
        );

        if (!$resp['ok'] || empty($resp['data']['access_token'])) {
            return [
                'status'  => 'error',
                'code'    => $resp['http_code'] ?: 401,
                'message' => $resp['message'] ?: 'Gagal me-refresh token GoBiz.',
                'raw'     => $resp['data'],
            ];
        }

        $this->persistTokenResponse($resp['data']);

        return [
            'status'     => 'success',
            'code'       => 200,
            'message'    => 'Token GoPay Merchant berhasil diperbarui.',
            'expires_at' => $this->expiresAt > 0 ? date('Y-m-d H:i:s', $this->expiresAt) : null,
        ];
    }

    /**
     * Sinkronkan merchant_id, nama merchant, dan QRIS statis outlet dari GoBiz
     */
    public function syncMerchantProfile(): array
    {
        $me = $this->requestAuthorized('GET', self::GOBIZ_BASE_URL . '/v1/users/me');
        $merchantId = $me['data']['user']['merchant_id'] ?? $this->merchantId;

        $merchantName = $this->merchantName;
        $staticQris   = $this->staticQris;

        // Fallback dari /goresto/v5/public/users/config (seperti di gopay-merchant-qris-gateway)
        if ($merchantId === '' || $merchantName === '') {
            $cfg = $this->requestAuthorized('GET', self::GOBIZ_BASE_URL . '/goresto/v5/public/users/config');
            $cfgData = $cfg['data']['data'] ?? $cfg['data'] ?? [];
            if ($merchantId === '') {
                $merchantId = $cfgData['merchant']['id'] ?? $cfgData['merchants'][0]['id'] ?? '';
            }
            if ($merchantName === '') {
                $merchantName = $cfgData['merchant']['name'] ?? $cfgData['merchants'][0]['name'] ?? '';
            }
        }

        $search = $this->requestAuthorized('POST', self::GOBIZ_BASE_URL . '/v1/merchants/search', [
            'from'    => 0,
            'size'    => 10,
            '_source' => ['id', 'merchant_name', 'outlet_name', 'pops', 'payment_settings.GOPAY'],
        ]);

        if (!empty($search['data']['hits'][0])) {
            $hit = $search['data']['hits'][0];
            $merchantId   = $merchantId ?: ($hit['id'] ?? '');
            $merchantName = $hit['merchant_name'] ?? $hit['outlet_name'] ?? $merchantName;
            foreach (($hit['pops'] ?? []) as $pop) {
                $aspiQr = $pop['gopay']['aspi_qr_string'] ?? $pop['gopay']['gopay_qr_string'] ?? '';
                if ($aspiQr !== '') {
                    $staticQris = $aspiQr;
                    break;
                }
            }
        }

        if ($merchantId !== '' || $merchantName !== '' || $staticQris !== '') {
            $this->saveSettings([
                'gopay_merchant_id'   => $merchantId,
                'gopay_merchant_name' => $merchantName,
                'gopay_static_qris'   => $staticQris,
            ]);
        }

        return [
            'status'   => ($me['ok'] || $search['ok']) ? 'success' : 'error',
            'merchant' => $this->getSummary(),
        ];
    }

    /**
     * Ambil daftar transaksi settled/capture dari GoBiz Merchant Analytics
     */
    public function getTransactionList(int $limit = 20, int $hoursBack = 24): array
    {
        if (!$this->isConfigured()) {
            return [
                'status'  => 'error',
                'code'    => 401,
                'message' => 'Akun GoPay Merchant belum login OTP.',
            ];
        }

        if ($this->merchantId === '') {
            $this->syncMerchantProfile();
        }

        if ($this->merchantId === '') {
            return [
                'status'  => 'error',
                'code'    => 422,
                'message' => 'Merchant ID GoPay belum ditemukan.',
            ];
        }

        $now = time();
        $size = max(1, min($limit, 100));
        $query = http_build_query([
            'from'          => 0,
            'size'          => $size,
            'start_time'    => gmdate('Y-m-d\TH:i:s\Z', $now - ($hoursBack * 3600)),
            'end_time'      => gmdate('Y-m-d\TH:i:s\Z', $now + 300),
            'merchant_ids'  => $this->merchantId,
            'statuses'      => 'SETTLEMENT,CAPTURE',
            'payment_types' => 'QRIS,GOPAY',
        ]);

        $resp = $this->requestAuthorized(
            'GET',
            self::GOJEK_BASE_URL . '/merchant-analytics/v2/merchants/transactions?' . $query
        );

        if (!$resp['ok']) {
            return [
                'status'  => 'error',
                'code'    => $resp['http_code'] ?: 502,
                'message' => $resp['message'] ?: 'Gagal mengambil mutasi GoPay Merchant.',
                'raw'     => $resp['data'],
            ];
        }

        $rawList = $resp['data']['transactions'] ?? $resp['data']['data']['transactions'] ?? [];
        $normalized = [];
        foreach ($rawList as $trx) {
            $minor = (float) ($trx['gross_amount'] ?? 0);
            $rupiah = $this->toWholeRupiah($minor);
            $normalized[] = [
                'id'               => $trx['id'] ?? null,
                'order_id'         => $trx['order_id'] ?? null,
                'status'           => $trx['transaction_status'] ?? null,
                'payment_type'     => $trx['payment_type'] ?? 'qris',
                'amount'           => $rupiah,
                'gross_minor'      => $minor,
                'transaction_time' => $trx['transaction_time'] ?? null,
                'settlement_time'  => $trx['settlement_time'] ?? null,
            ];
        }

        return [
            'status' => 'success',
            'code'   => 200,
            'total'  => $resp['data']['total'] ?? count($normalized),
            'data'   => $normalized,
        ];
    }

    /**
     * Verifikasi otomatis pembayaran order pending menggunakan mutasi GoPay Merchant
     */
    public function verifyOrderPayment(array $order)
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $targetAmount = (int) ($order['total_bayar'] ?? 0);
        if ($targetAmount <= 0) {
            return false;
        }

        try {
            $dt = new \DateTime($order['created_at'] ?? 'now', new \DateTimeZone('Asia/Jakarta'));
            $orderCreatedAt = $dt->getTimestamp();
        } catch (\Throwable $e) {
            $orderCreatedAt = time();
        }

        $feed = $this->getTransactionList(25, 24);
        if (($feed['status'] ?? '') !== 'success' || empty($feed['data'])) {
            return false;
        }

        foreach ($feed['data'] as $trx) {
            $trxStatus = strtolower((string) ($trx['status'] ?? ''));
            $trxAmount = $trx['amount'] ?? null;
            $trxTs     = !empty($trx['transaction_time']) ? strtotime((string) $trx['transaction_time']) : 0;

            if (in_array($trxStatus, ['settlement', 'capture'], true) && $trxAmount === $targetAmount) {
                if ($trxTs === 0 || $trxTs >= ($orderCreatedAt - 300)) {
                    return [
                        'matched'        => true,
                        'provider'       => 'gopay_merchant',
                        'transaction_id' => $trx['id'],
                        'gopay_order_id' => $trx['order_id'],
                        'amount'         => (string) $trxAmount,
                        'payment_method' => strtoupper((string) ($trx['payment_type'] ?? 'QRIS')),
                    ];
                }
            }
        }

        return false;
    }

    /**
     * Cek kesehatan koneksi API GoPay Merchant (GoBiz OAuth2 + feed transaksi)
     */
    public function checkHealth(): array
    {
        $start = microtime(true);

        if (!$this->isConfigured()) {
            return [
                'healthy'    => false,
                'status'     => 'unconfigured',
                'message'    => 'Akun GoPay Merchant belum login OTP.',
                'summary'    => $this->getSummary(),
                'latency_ms' => (int) round((microtime(true) - $start) * 1000),
                'checked_at' => date('Y-m-d H:i:s'),
            ];
        }

        $res = $this->getTransactionList(1, 24);
        $latencyMs = (int) round((microtime(true) - $start) * 1000);
        $isHealthy = ($res['status'] ?? '') === 'success';

        return [
            'healthy'    => $isHealthy,
            'status'     => $isHealthy ? 'healthy' : 'unhealthy',
            'message'    => $isHealthy
                ? 'Koneksi ke GoPay Merchant (GoBiz) sehat.'
                : ($res['message'] ?? 'Koneksi ke GoPay Merchant tidak sehat.'),
            'code'       => $res['code'] ?? null,
            'summary'    => $this->getSummary(),
            'latency_ms' => $latencyMs,
            'checked_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Konversi minor unit GoBiz (mis. 300100) ke Rupiah bulat (3001)
     */
    public function toWholeRupiah(float $minorUnits): ?int
    {
        if (!is_finite($minorUnits) || $minorUnits <= 0) {
            return null;
        }
        $whole = $minorUnits / 100;
        if (abs($whole - round($whole)) > 0.0001) {
            return null;
        }
        return (int) round($whole);
    }

    public function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone);
        if ($digits === null || $digits === '') {
            return '';
        }
        if (str_starts_with($digits, '62')) {
            $digits = substr($digits, 2);
        }
        return ltrim($digits, '0');
    }

    private function persistTokenResponse(array $payload): void
    {
        $accessToken = (string) ($payload['access_token'] ?? '');
        $refreshToken = (string) ($payload['refresh_token'] ?? $this->refreshToken);
        $expiresIn = (int) ($payload['expires_in'] ?? 0);
        $expiresAt = $expiresIn > 0 ? (time() + $expiresIn) : $this->extractJwtExp($accessToken);

        $this->saveSettings([
            'gopay_access_token'  => $accessToken,
            'gopay_refresh_token' => $refreshToken,
            'gopay_expires_at'    => (string) $expiresAt,
            'gopay_otp_token'     => '',
        ]);
    }

    private function extractJwtExp(string $jwt): int
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return time() + 3600;
        }
        $seg = strtr($parts[1], '-_', '+/');
        $pad = strlen($seg) % 4;
        if ($pad > 0) {
            $seg .= str_repeat('=', 4 - $pad);
        }
        $decoded = json_decode((string) base64_decode($seg), true);
        return (int) ($decoded['exp'] ?? (time() + 3600));
    }

    private function ensureValidToken(): ?string
    {
        if ($this->accessToken === '' || ($this->expiresAt > 0 && time() >= ($this->expiresAt - self::REFRESH_BUFFER_SECONDS))) {
            if ($this->refreshToken !== '') {
                $refreshed = $this->refreshToken();
                if (($refreshed['status'] ?? '') !== 'success') {
                    return $this->accessToken !== '' ? $this->accessToken : null;
                }
            }
        }
        return $this->accessToken !== '' ? $this->accessToken : null;
    }

    private function requestAuthorized(string $method, string $url, ?array $body = null): array
    {
        $token = $this->ensureValidToken();
        if ($token === null) {
            return [
                'ok'        => false,
                'http_code' => 401,
                'message'   => 'Access token GoPay Merchant tidak tersedia.',
                'data'      => null,
            ];
        }

        $resp = $this->requestJson($method, $url, $body, ['Authorization: Bearer ' . $token], true);

        // Auto-refresh sekali jika menerima 401
        if ($resp['http_code'] === 401 && $this->refreshToken !== '') {
            $refreshed = $this->refreshToken();
            if (($refreshed['status'] ?? '') === 'success' && $this->accessToken !== '') {
                $resp = $this->requestJson($method, $url, $body, ['Authorization: Bearer ' . $this->accessToken], true);
            }
        }

        return $resp;
    }

    private function requestJson(string $method, string $url, ?array $body = null, array $extraHeaders = [], bool $useAuth = true): array
    {
        $headers = [
            'Accept: application/json, text/plain, */*',
            'Content-Type: application/json',
            'Authentication-Type: go-id',
            'X-PhoneMake: Web',
            'X-PhoneModel: Web Client',
            'x-DeviceOS: Web',
            'X-User-Locale: id',
            'Gojek-Country-Code: ID',
            'Gojek-Timezone: Asia/Jakarta',
            'X-Platform: Web',
            'X-User-Type: merchant',
            'x-appId: ' . self::DEFAULT_APP_ID,
            'Origin: https://dashboard.gobiz.co.id',
            'Referer: https://dashboard.gobiz.co.id/',
        ];

        foreach ($extraHeaders as $h) {
            $headers[] = $h;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }

        $rawResponse = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            return [
                'ok'        => false,
                'http_code' => 0,
                'message'   => 'Koneksi ke GoBiz gagal: ' . $curlError,
                'data'      => null,
            ];
        }

        $decoded = json_decode((string) $rawResponse, true);
        $ok = $httpCode >= 200 && $httpCode < 300;
        if (is_array($decoded) && array_key_exists('success', $decoded) && $decoded['success'] === false) {
            $ok = false;
        }

        $msg = null;
        if (!$ok) {
            $msg = $decoded['errors'][0]['message']
                ?? $decoded['error_description']
                ?? $decoded['message']
                ?? $decoded['error']
                ?? ('HTTP ' . $httpCode);
        }

        return [
            'ok'        => $ok,
            'http_code' => $httpCode,
            'message'   => $msg,
            'data'      => is_array($decoded) ? $decoded : ['raw' => $rawResponse],
        ];
    }
}
