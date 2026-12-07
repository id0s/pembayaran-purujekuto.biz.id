<?php

namespace App\Commands;

use App\Libraries\GopayMerchantService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class GopayLogin extends BaseCommand
{
    protected $group       = 'GoPay';
    protected $name        = 'gopay:login';
    protected $description = 'Login OTP ke akun GoPay Merchant (GoBiz) dan simpan token ke database.';

    public function run(array $params)
    {
        $service = new GopayMerchantService();

        $phone = $params[0] ?? CLI::prompt('Nomor HP terdaftar GoPay Merchant (contoh 0812xxx)');
        $req   = $service->requestOtp($phone);

        if (($req['status'] ?? '') !== 'success') {
            CLI::error('Gagal meminta OTP: ' . ($req['message'] ?? 'Unknown error'));
            if (!empty($req['raw'])) {
                CLI::write(json_encode($req['raw'], JSON_PRETTY_PRINT));
            }
            return EXIT_ERROR;
        }

        CLI::write('OTP terkirim. Silakan cek SMS/WhatsApp GoPay Merchant Anda.', 'yellow');
        $otp = CLI::prompt('Masukkan kode OTP');

        $verify = $service->verifyOtp($otp, $req['otp_token'] ?? null);
        if (($verify['status'] ?? '') !== 'success') {
            CLI::error('Verifikasi OTP gagal: ' . ($verify['message'] ?? 'Unknown error'));
            if (!empty($verify['raw'])) {
                CLI::write(json_encode($verify['raw'], JSON_PRETTY_PRINT));
            }
            return EXIT_ERROR;
        }

        $m = $verify['merchant'] ?? [];
        CLI::write('Login GoPay Merchant berhasil!', 'green');
        CLI::write('Merchant ID   : ' . ($m['merchant_id'] ?? '-'));
        CLI::write('Merchant Name : ' . ($m['merchant_name'] ?? '-'));
        CLI::write('Static QRIS   : ' . (!empty($m['has_static_qris']) ? 'Tersedia' : 'Belum ditemukan'));
        CLI::write('Expires At    : ' . ($m['expires_at'] ?? '-'));

        return EXIT_SUCCESS;
    }
}
