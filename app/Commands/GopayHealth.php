<?php

namespace App\Commands;

use App\Libraries\GopayMerchantService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class GopayHealth extends BaseCommand
{
    protected $group       = 'GoPay';
    protected $name        = 'gopay:health';
    protected $description = 'Cek koneksi & refresh token GoPay Merchant (GoBiz) secara otomatis.';

    public function run(array $params)
    {
        $service = new GopayMerchantService();
        $health  = $service->checkHealth();

        $summary = $health['summary'] ?? [];
        $line = sprintf(
            "[%s] status=%s merchant=%s (%s) latency=%dms message=%s",
            $health['checked_at'],
            strtoupper($health['status']),
            $summary['merchant_name'] ?: '-',
            $summary['merchant_id'] ?: '-',
            $health['latency_ms'],
            $health['message']
        );

        if ($health['healthy']) {
            CLI::write($line, 'green');
            return EXIT_SUCCESS;
        }

        CLI::write($line, 'red');
        return EXIT_ERROR;
    }
}
