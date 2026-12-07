<?php namespace App\Controllers;

use App\Models\OrderModel;
use App\Libraries\ShopeePayService;
use App\Libraries\GopayHookService;
use App\Libraries\GopayMerchantService;

class Payment extends BaseController {

    protected $shopeeService;
    protected $gopayHookService;
    protected $gopayMerchantService;

    // QRIS Statis Resmi Shopee Partner Toko ZHAR STORE - GADGET (NMID: ID1026637793641)
    private string $officialStaticQris = "00020101021126610016ID.CO.SHOPEE.WWW01189360091800241576270208241576270303UBE51440014ID.CO.QRIS.WWW0215ID10266377936410303UBE5204481253033605802ID5910Zhar store6010PEKALONGAN61055111162070703A0163041111";

    public function __construct() {
        $this->shopeeService        = new ShopeePayService();
        $this->gopayHookService     = new GopayHookService();
        $this->gopayMerchantService = new GopayMerchantService();
    }

    private function resolveActiveProvider(?string $requested = null): array {
        $req = strtolower(trim((string) ($requested ?? '')));
        $gopayReady = $this->gopayMerchantService->isConfigured() && $this->gopayMerchantService->getStaticQris() !== '';

        if ($req !== 'shopee' && ($req === 'gopay' || $gopayReady) && $gopayReady) {
            return [
                'static_qris'    => $this->gopayMerchantService->getStaticQris(),
                'merchant_name'  => $this->gopayMerchantService->getMerchantName(),
                'nmid'           => $this->gopayMerchantService->getNmid(),
                'provider_label' => 'GoPay Merchant',
                'provider_code'  => 'GP',
                'health_url'     => base_url('api/gopay/health'),
                'footer_text'    => 'Dicetak resmi untuk merchant GoPay 93600914',
            ];
        }

        return [
            'static_qris'    => $this->officialStaticQris,
            'merchant_name'  => 'ZHAR STORE - GADGET',
            'nmid'           => 'ID1026637793641',
            'provider_label' => 'Shopee Partner',
            'provider_code'  => 'SP',
            'health_url'     => base_url('payment/health'),
            'footer_text'    => 'Dicetak resmi untuk merchant ShopeePay 93600918',
        ];
    }

    /**
     * Checkout demo / standalone
     */
    public function checkout() {
        $model = new OrderModel();
        
        $customAmount = (int) $this->request->getGet('amount');
        $total = ($customAmount > 0) ? $customAmount : 10000;

        $orderId = 'ORD-' . strtoupper(bin2hex(random_bytes(3)));
        $provider = $this->resolveActiveProvider($this->request->getGet('provider'));

        // Generate QRIS Dinamis dari QRIS Statis Resmi Merchant aktif (GoPay / Shopee)
        $dynamicQris = $this->generateDynamicQris($provider['static_qris'], $total);

        $data = [
            'order_id'    => $orderId,
            'produk'      => 'Topup / Pesanan Toko',
            'total_bayar' => $total,
            'status'      => 'pending',
            'created_at'  => date('Y-m-d H:i:s'),
        ];

        $model->save($data);

        return view('v_pembayaran', [
            'order_id'       => $orderId,
            'merchant_name'  => $provider['merchant_name'],
            'nmid'           => $provider['nmid'],
            'kota'           => 'PEKALONGAN',
            'produk'         => $data['produk'],
            'total_bayar'    => $total,
            'qris_data'      => $dynamicQris,
            'qris_dinamis'   => $dynamicQris,
            'qris_statis'    => $provider['static_qris'],
            'created_at'     => $data['created_at'],
            'merchant_info'  => $this->shopeeService->getSettings(),
            'provider_label' => $provider['provider_label'],
            'provider_code'  => $provider['provider_code'],
            'health_url'     => $provider['health_url'],
            'footer_text'    => $provider['footer_text'],
            'is_locked'      => false,
            'return_url'     => 'https://kodosshop.diaplikasi.com/',
        ]);
    }

    /**
     * Endpoint pay dipanggil dari toko eksternal / toko-kelontong
     */
    public function pay() {
        $amount    = (int) $this->request->getGet('amount');
        $ref       = $this->request->getGet('ref') ?? ('ORD-' . strtoupper(bin2hex(random_bytes(3))));
        $produk    = $this->request->getGet('produk') ?? 'Pembayaran Toko';
        $returnUrl = trim((string) ($this->request->getGet('return_url') ?? ''));
        if ($returnUrl === '' || !preg_match('#^https?://#i', $returnUrl)) {
            $returnUrl = 'https://kodosshop.diaplikasi.com/orders/' . rawurlencode($ref);
        }

        $total = ($amount > 0) ? $amount : 10000;

        $model = new OrderModel();
        $provider = $this->resolveActiveProvider($this->request->getGet('provider'));

        // Generate QRIS Dinamis dari QRIS Statis Resmi Merchant aktif (GoPay / Shopee)
        $dynamicQris = $this->generateDynamicQris($provider['static_qris'], $total);

        $dataOrder = [
            'order_id'    => $ref,
            'produk'      => $produk,
            'total_bayar' => $total,
            'status'      => 'pending',
            'created_at'  => date('Y-m-d H:i:s'),
        ];

        $existing = $model->where('order_id', $ref)->first();
        if ($existing) {
            $model->update($existing['id'], [
                'produk'      => $produk,
                'total_bayar' => $total,
            ]);
        } else {
            $model->save($dataOrder);
        }

        return view('v_pembayaran', [
            'order_id'       => $ref,
            'merchant_name'  => $provider['merchant_name'],
            'nmid'           => $provider['nmid'],
            'kota'           => 'PEKALONGAN',
            'produk'         => $produk,
            'total_bayar'    => $total,
            'qris_data'      => $dynamicQris,
            'qris_dinamis'   => $dynamicQris,
            'qris_statis'    => $provider['static_qris'],
            'created_at'     => $dataOrder['created_at'],
            'merchant_info'  => $this->shopeeService->getSettings(),
            'provider_label' => $provider['provider_label'],
            'provider_code'  => $provider['provider_code'],
            'health_url'     => $provider['health_url'],
            'footer_text'    => $provider['footer_text'],
            'is_locked'      => true,
            'return_url'     => $returnUrl,
        ]);
    }

    /**
     * Update Nominal Pembayaran oleh Pengguna Sebelum Bayar
     */
    public function updateAmount() {
        $json = $this->request->getJSON(true) ?? $this->request->getPost();
        $orderId = $json['order_id'] ?? null;
        $amount  = (int) ($json['amount'] ?? 0);

        if (!$orderId || $amount <= 0) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Parameter order_id dan amount valid wajib diisi.'
            ])->setStatusCode(400);
        }

        $model = new OrderModel();
        $order = $model->where('order_id', $orderId)->first();

        if (!$order) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Pesanan tidak ditemukan.'
            ])->setStatusCode(404);
        }

        // Kunci nominal untuk pesanan dari toko eksternal (misal US-...)
        if (!str_starts_with((string) $order['order_id'], 'ORD-')) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Nominal pesanan ini terkunci dan tidak dapat diubah.'
            ])->setStatusCode(403);
        }

        $model->update($order['id'], [
            'total_bayar' => $amount,
            'updated_at'  => date('Y-m-d H:i:s')
        ]);

        $provider = $this->resolveActiveProvider();
        $newDynamicQris = $this->generateDynamicQris($provider['static_qris'], $amount);

        return $this->response->setJSON([
            'status'       => 'success',
            'message'      => 'Nominal berhasil diperbarui.',
            'order_id'     => $orderId,
            'total_bayar'  => $amount,
            'qris_dinamis' => $newDynamicQris,
        ]);
    }

    /**
     * Inject Nominal Dinamis ke String QRIS Statis dengan parser TLV EMVCo yang aman
     * (tidak merusak nilai tag lain seperti NMID yang mengandung angka "54").
     */
    private function generateDynamicQris(string $staticQris, int $amount): string {
        $qris = trim($staticQris);
        $len  = strlen($qris);
        $i    = 0;
        $tags = [];

        while ($i + 4 <= $len) {
            $tag    = substr($qris, $i, 2);
            $valLen = (int) substr($qris, $i + 2, 2);
            if ($valLen < 0 || $i + 4 + $valLen > $len) {
                break;
            }
            $val = substr($qris, $i + 4, $valLen);
            $i  += 4 + $valLen;

            // Buang tag CRC (63) & nominal lama (54)
            if ($tag === '63' || $tag === '54') {
                continue;
            }
            // Ubah Point of Initiation Method dari statis (11) ke dinamis (12)
            if ($tag === '01' && $val === '11') {
                $val = '12';
            }
            $tags[] = [$tag, $val];
        }

        $nominalStr = (string) $amount;
        $amountTag  = ['54', $nominalStr];
        $inserted   = false;
        $rebuilt    = '';

        foreach ($tags as [$tag, $val]) {
            if (!$inserted && $tag === '58') {
                $rebuilt .= '54' . sprintf('%02d', strlen($nominalStr)) . $nominalStr;
                $inserted = true;
            }
            $rebuilt .= $tag . sprintf('%02d', strlen($val)) . $val;
        }

        if (!$inserted) {
            $rebuilt .= '54' . sprintf('%02d', strlen($nominalStr)) . $nominalStr;
        }

        $dataTanpaCrc = $rebuilt . '6304';
        return $dataTanpaCrc . $this->crc16($dataTanpaCrc);
    }

    /**
     * Hitung CRC16 standar QRIS (CCITT-FALSE)
     */
    private function crc16(string $data): string {
        $crc = 0xFFFF;
        for ($i = 0; $i < strlen($data); $i++) {
            $x = (($crc >> 8) ^ ord($data[$i])) & 0xFF;
            $x ^= $x >> 4;
            $crc = (($crc << 8) ^ ($x << 12) ^ ($x << 5) ^ $x) & 0xFFFF;
        }
        return strtoupper(sprintf('%04X', $crc));
    }

    /**
     * Endpoint API ShopeePay CPM (Scan Barcode/QR Pembeli kode 918...)
     */
    public function processCPM() {
        $json = $this->request->getJSON(true) ?? $this->request->getPost();
        $orderId     = $json['order_id'] ?? null;
        $paymentCode = $json['payment_code'] ?? null;

        if (!$orderId || !$paymentCode) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Parameter order_id dan payment_code wajib diisi.'
            ])->setStatusCode(400);
        }

        $model = new OrderModel();
        $order = $model->where('order_id', $orderId)->first();

        if (!$order) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Pesanan tidak ditemukan.'
            ])->setStatusCode(404);
        }

        // Kunci nominal untuk pesanan dari toko eksternal (misal US-...)
        if (!str_starts_with((string) $order['order_id'], 'ORD-')) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Nominal pesanan ini terkunci dan tidak dapat diubah.'
            ])->setStatusCode(403);
        }

        $result = $this->shopeeService->createCPMPayment($orderId, $order['total_bayar'], $paymentCode);

        if (isset($result['errcode']) && $result['errcode'] === 0) {
            $model->update($order['id'], [
                'status'     => 'paid',
                'updated_at' => date('Y-m-d H:i:s')
            ]);

            return $this->response->setJSON([
                'status'  => 'success',
                'message' => 'Pembayaran ShopeePay CPM Berhasil!',
                'data'    => $result
            ]);
        }

        return $this->response->setJSON([
            'status'    => 'error',
            'errcode'   => $result['errcode'] ?? -1,
            'message'   => $result['debug_msg'] ?? 'Gagal memproses pembayaran ShopeePay.',
            'raw'       => $result
        ])->setStatusCode(400);
    }

    /**
     * Endpoint Simpan / Login Pengaturan Akun Shopee Partner Merchant
     */
    public function saveMerchantAccount() {
        $json = $this->request->getJSON(true) ?? $this->request->getPost();

        $this->shopeeService->saveSettings([
            'shopee_merchant_ext_id' => $json['merchant_ext_id'] ?? '',
            'shopee_store_ext_id'    => $json['store_ext_id'] ?? '',
            'shopee_client_id'       => $json['client_id'] ?? '',
            'shopee_secret_key'      => $json['secret_key'] ?? '',
            'shopee_base_url'        => $json['base_url'] ?? 'https://api.airpay.co.id',
        ]);

        return $this->response->setJSON([
            'status'   => 'success',
            'message'  => 'Kredensial Shopee Partner berhasil disimpan.',
            'settings' => $this->shopeeService->getSettings()
        ]);
    }

    /**
     * Endpoint API status transaksi (polling tanpa reload)
     * Otomatis cek mutasi real-time ShopeePay Partner tanpa MacroDroid / Ngrok!
     */
    public function checkStatus($orderId = null) {
        if (!$orderId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Order ID required']);
        }

        $model = new OrderModel();
        $order = $model->where('order_id', $orderId)->first();

        if (!$order) {
            return $this->response->setJSON(['status' => 'not_found', 'message' => 'Pesanan tidak ditemukan']);
        }

        // Jika status masih pending, otomatis cek mutasi real-time (Shopee Partner & GoPay Merchant)
        if ($order['status'] !== 'paid') {
            try {
                $verified = $this->shopeeService->verifyOrderPayment($order);
                if ((!$verified || empty($verified['matched'])) && $this->gopayMerchantService->isConfigured()) {
                    $verified = $this->gopayMerchantService->verifyOrderPayment($order);
                }
                if ($verified && !empty($verified['matched'])) {
                    $model->update($order['id'], [
                        'status'     => 'paid',
                        'updated_at' => date('Y-m-d H:i:s')
                    ]);
                    $order['status'] = 'paid';
                    $order['paid_meta'] = $verified;
                    $this->notifyUnisellWebhook($order);
                }
            } catch (\Throwable $e) {
                // Abaikan error jaringan sementara agar polling tidak macet
            }
        }

        return $this->response->setJSON([
            'status'      => $order['status'],
            'order_id'    => $order['order_id'],
            'total_bayar' => (int)$order['total_bayar'],
            'produk'      => $order['produk'] ?? 'Pesanan',
            'updated_at'  => $order['updated_at'] ?? null,
            'paid_meta'   => $order['paid_meta'] ?? null,
        ]);
    }

    /**
     * Endpoint API untuk melihat riwayat mutasi ShopeePay live
     */
    public function mutasiList() {
        $result = $this->shopeeService->getTransactionList(20, 72);
        return $this->response->setJSON($result);
    }

    /**
     * Endpoint cek kesehatan koneksi ke Shopee Partner
     */
    public function health() {
        $health = $this->shopeeService->checkHealth();
        return $this->response
            ->setStatusCode($health['healthy'] ? 200 : 503)
            ->setJSON($health);
    }

    /**
     * Simpan Token Shopee Partner secara langsung (1 klik dari UniSell Admin) + langsung cek koneksi
     */
    public function shopeeSetToken() {
        $json = $this->request->getJSON(true) ?? $this->request->getPost() ?? [];
        $token = trim((string) ($json['token'] ?? $json['shopee_token'] ?? ''));

        if ($token === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'status'  => 'error',
                'healthy' => false,
                'message' => 'Token Shopee Partner wajib diisi.',
            ]);
        }

        $this->shopeeService->saveSettings([
            'shopee_token' => $token,
        ]);

        // Reload instance agar memakai token terbaru dari database
        $this->shopeeService = new ShopeePayService();
        $health = $this->shopeeService->checkHealth();

        return $this->response
            ->setStatusCode($health['healthy'] ? 200 : 503)
            ->setJSON([
                'status'  => $health['healthy'] ? 'success' : 'unhealthy',
                'healthy' => (bool) ($health['healthy'] ?? false),
                'message' => $health['message'] ?? ($health['healthy'] ? 'Token Shopee Partner valid & terhubung.' : 'Token tersimpan namun gagal terhubung ke Shopee Partner.'),
                'health'  => $health,
            ]);
    }

    /**
     * Webhook penerima notifikasi fitur speaker/suara GoPay Merchant (dari listener HP)
     */
    public function gopayHook() {
        $payload = $this->request->getJSON(true) ?? $this->request->getPost() ?? [];
        $secret  = $this->request->getHeaderLine('X-Hook-Secret') ?: null;
        $result  = $this->gopayHookService->processNotification($payload, $secret);
        $code    = (int) ($result['code'] ?? 200);
        unset($result['code']);

        return $this->response->setStatusCode($code)->setJSON($result);
    }

    /**
     * Heartbeat dari perangkat listener GoPay Merchant
     */
    public function gopayPing() {
        $payload = $this->request->getJSON(true) ?? $this->request->getPost() ?? [];
        $secret  = $this->request->getHeaderLine('X-Hook-Secret') ?: null;
        $result  = $this->gopayHookService->recordPing($payload, $secret);
        $code    = (int) ($result['code'] ?? 200);
        unset($result['code']);

        return $this->response->setStatusCode($code)->setJSON($result);
    }

    /**
     * Status kesiapan GoPay Merchant (GoBiz API OAuth2 + notifikasi hook HP)
     */
    public function gopayHealth() {
        $apiHealth  = $this->gopayMerchantService->checkHealth();
        $hookHealth = $this->gopayHookService->checkHealth();
        $healthy    = ($apiHealth['healthy'] ?? false) || ($hookHealth['device_online'] ?? false);

        return $this->response
            ->setStatusCode($apiHealth['healthy'] ? 200 : ($this->gopayMerchantService->isConfigured() ? 503 : 200))
            ->setJSON([
                'healthy'    => $healthy,
                'status'     => $apiHealth['healthy'] ? 'healthy' : $apiHealth['status'],
                'api'        => $apiHealth,
                'hook'       => $hookHealth,
                'checked_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * Step 1 Login GoPay Merchant (GoBiz): kirim OTP ke nomor HP terdaftar
     */
    public function gopayRequestOtp() {
        $json = $this->request->getJSON(true) ?? $this->request->getPost() ?? [];
        $phone = (string) ($json['phone'] ?? $json['phone_number'] ?? '');
        $countryCode = (string) ($json['country_code'] ?? '62');

        $result = $this->gopayMerchantService->requestOtp($phone, $countryCode);
        $code = (int) ($result['code'] ?? 200);
        unset($result['code']);

        return $this->response->setStatusCode($code)->setJSON($result);
    }

    /**
     * Step 2 Login GoPay Merchant (GoBiz): verifikasi OTP & simpan token
     */
    public function gopayVerifyOtp() {
        $json = $this->request->getJSON(true) ?? $this->request->getPost() ?? [];
        $otp = (string) ($json['otp'] ?? '');
        $otpToken = isset($json['otp_token']) ? (string) $json['otp_token'] : null;

        $result = $this->gopayMerchantService->verifyOtp($otp, $otpToken);
        $code = (int) ($result['code'] ?? 200);
        unset($result['code']);

        return $this->response->setStatusCode($code)->setJSON($result);
    }

    /**
     * Paksa refresh access_token GoPay Merchant dari refresh_token
     */
    public function gopayRefresh() {
        $result = $this->gopayMerchantService->refreshToken();
        $code = (int) ($result['code'] ?? 200);
        unset($result['code']);

        return $this->response->setStatusCode($code)->setJSON($result);
    }

    /**
     * Simpan access_token & refresh_token GoPay Merchant langsung (tanpa MacroDroid)
     */
    public function gopaySetToken() {
        $json = $this->request->getJSON(true) ?? $this->request->getPost() ?? [];
        $accessToken  = (string) ($json['access_token'] ?? '');
        $refreshToken = (string) ($json['refresh_token'] ?? '');
        $merchantId   = (string) ($json['merchant_id'] ?? '');

        $result = $this->gopayMerchantService->setTokens($accessToken, $refreshToken, $merchantId);
        $code = (int) ($result['code'] ?? 200);
        unset($result['code']);

        return $this->response->setStatusCode($code)->setJSON($result);
    }

    /**
     * Ambil daftar mutasi GoPay Merchant (GoBiz) live
     */
    public function gopayMutasi() {
        $limit = (int) ($this->request->getGet('limit') ?? 20);
        $hours = (int) ($this->request->getGet('hours') ?? 24);
        $result = $this->gopayMerchantService->getTransactionList($limit, $hours);
        $code = (int) ($result['code'] ?? 200);

        return $this->response->setStatusCode($code)->setJSON($result);
    }

    /**
     * Webhook Notifikasi Shopee Partner
     */
    public function receiveNotif() {
        $json = $this->request->getJSON(true) ?? $this->request->getPost();
        
        $amount  = $json['amount'] ?? $json['total_bayar'] ?? $json['nominal'] ?? null;
        $orderId = $json['order_id'] ?? $json['ref'] ?? $json['payment_reference_id'] ?? null;

        $model = new OrderModel();
        $order = null;

        if ($orderId) {
            $order = $model->where('order_id', $orderId)->first();
        } elseif ($amount) {
            $order = $model->where('total_bayar', (int)$amount)->where('status', 'pending')->first();
        }

        if (!empty($order)) {
            $model->update($order['id'], ['status' => 'paid']);
            $this->notifyUnisellWebhook($order);
            return $this->response->setJSON([
                'status'  => 'success',
                'message' => 'Pembayaran berhasil dikonfirmasi',
                'data'    => $order
            ]);
        }

        return $this->response->setJSON([
            'status'  => 'error',
            'message' => 'Pesanan pending tidak ditemukan untuk data ini'
        ])->setStatusCode(404);
    }

    /**
     * Kirim webhook callback otomatis ke UniSell saat pembayaran terkonfirmasi PAID
     * agar UniSell langsung memproses fulfillment ke supplier (TokoVoucher, dll.).
     */
    private function notifyUnisellWebhook(array $order): void {
        $orderId = (string) ($order['order_id'] ?? '');
        if ($orderId === '' || str_starts_with($orderId, 'ORD-')) {
            return;
        }

        $webhookUrl = env('unisell.webhookUrl', 'http://127.0.0.1:8000/api/v1/payments/webhook');
        $payload = json_encode([
            'event_id' => 'pg-' . $orderId . '-' . time(),
            'order_id' => $orderId,
            'ref'      => $orderId,
            'status'   => 'paid',
            'amount'   => (int) ($order['total_bayar'] ?? 0),
        ]);

        try {
            $ch = curl_init($webhookUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
            ]);
            curl_exec($ch);
            curl_close($ch);
        } catch (\Throwable $e) {
            // Jangan gagalkan respons polling jika webhook sementara lambat
        }
    }

    /**
     * Simulasi Pembayaran Sukses (Testing Mode)
     */
    public function simulateSuccess($orderId = null) {
        if (ENVIRONMENT === 'production' || ($orderId && !str_starts_with((string) $orderId, 'ORD-'))) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Simulasi tidak diizinkan untuk transaksi ini.'
            ])->setStatusCode(403);
        }

        if (!$orderId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Order ID required']);
        }

        $model = new OrderModel();
        $order = $model->where('order_id', $orderId)->first();

        if (!$order) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Order not found']);
        }

        $model->update($order['id'], ['status' => 'paid']);

        return $this->response->setJSON([
            'status'   => 'success',
            'message'  => 'Status berhasil disimulasikan menjadi PAID',
            'order_id' => $orderId
        ]);
    }
}
