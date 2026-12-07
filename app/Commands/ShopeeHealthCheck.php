<?php

namespace App\Commands;

use App\Libraries\ShopeePayService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ShopeeHealthCheck extends BaseCommand
{
    protected $group       = 'Shopee';
    protected $name        = 'shopee:health';
    protected $description = 'Ping Shopee Partner untuk keep-alive sesi & catat status health ke log.';

    public function run(array $params)
    {
        $service = new ShopeePayService();
        $health  = $service->checkHealth();

        $logLine = sprintf(
            "[%s] status=%s code=%s latency=%dms message=%s\n",
            $health['checked_at'],
            strtoupper($health['status']),
            $health['code'] ?? 'null',
            $health['latency_ms'],
            $health['message']
        );

        $logFile = WRITEPATH . 'logs/shopee-health.log';
        file_put_contents($logFile, $logLine, FILE_APPEND | LOCK_EX);

        if ($health['healthy']) {
            CLI::write(trim($logLine), 'green');
            return EXIT_SUCCESS;
        }

        CLI::write(trim($logLine), 'red');
        return EXIT_ERROR;
    }
}
