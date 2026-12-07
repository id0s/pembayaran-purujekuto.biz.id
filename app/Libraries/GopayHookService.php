<?php

namespace App\Libraries;

use App\Models\OrderModel;

class GopayHookService
{
    private string $logFile;
    private string $statusFile;

    public function __construct()
    {
        $this->logFile    = WRITEPATH . 'logs/gopay-hook.log';
        $this->statusFile = WRITEPATH . 'logs/gopay-hook-status.json';
    }

    /**
     * Proses payload notifikasi dari listener HP (fitur speaker/notif GoPay Merchant).
     */
    public function processNotification(array $payload, ?string $providedSecret = null): array
    {
        $expectedSecret = trim((string) env('GOPAY_HOOK_SECRET', ''));
        $incomingSecret = trim((string) ($providedSecret ?? $payload['secret'] ?? $payload['token'] ?? ''));

        if ($expectedSecret !== '' && !hash_equals($expectedSecret, $incomingSecret)) {
            $this->writeLog('REJECTED invalid hook secret');
            return [
                'status'  => 'error',
                'code'    => 401,
                'message' => 'Unauthorized: secret hook tidak valid.',
            ];
        }

        $package = trim((string) ($payload['package'] ?? $payload['app'] ?? ''));
        $title   = trim((string) ($payload['title'] ?? ''));
        $text    = trim((string) ($payload['text'] ?? $payload['message'] ?? $payload['body'] ?? $payload['notification'] ?? ''));
        $rawText = trim($title . ' ' . $text);

        // Jika package dikirim dan bukan dari aplikasi GoPay Merchant / GoBiz (opsional filter)
        if ($package !== '' && !$this->isAllowedPackage($package)) {
            $this->writeLog("IGNORED package={$package} text=\"{$rawText}\"");
            return [
                'status'  => 'ignored',
                'code'    => 200,
                'message' => 'Notifikasi diabaikan karena bukan dari aplikasi GoPay Merchant.',
                'package' => $package,
            ];
        }

        $amount = $this->resolveAmount($payload, $rawText);
        $orderId = $payload['order_id'] ?? $payload['ref'] ?? $payload['payment_reference_id'] ?? null;

        $this->recordStatus([
            'last_event_at' => date('Y-m-d H:i:s'),
            'last_package'  => $package !== '' ? $package : 'unknown',
            'last_title'    => $title,
            'last_text'     => $text,
            'last_amount'   => $amount,
        ]);

        if (($amount === null || $amount <= 0) && empty($orderId)) {
            $this->writeLog("NO_AMOUNT package={$package} text=\"{$rawText}\"");
            return [
                'status'  => 'ignored',
                'code'    => 422,
                'message' => 'Nominal pembayaran tidak ditemukan pada teks notifikasi.',
                'raw'     => $rawText,
            ];
        }

        $model = new OrderModel();
        $order = null;

        if (!empty($orderId)) {
            $candidate = $model->where('order_id', $orderId)->where('status', 'pending')->first();
            if ($candidate && ($amount === null || (int) $candidate['total_bayar'] === $amount)) {
                $order = $candidate;
            }
        } elseif ($amount !== null && $amount > 0) {
            // Ambil transaksi pending terbaru dalam 24 jam terakhir dengan nominal persis
            $cutoff = date('Y-m-d H:i:s', time() - 86400);
            $order = $model->where('total_bayar', $amount)
                ->where('status', 'pending')
                ->where('created_at >=', $cutoff)
                ->orderBy('id', 'DESC')
                ->first();
        }

        if (empty($order)) {
            $this->writeLog("UNMATCHED amount=" . ($amount ?? 'null') . " order_id=" . ($orderId ?? 'null') . " text=\"{$rawText}\"");
            return [
                'status'  => 'unmatched',
                'code'    => 404,
                'message' => 'Tidak ada pesanan pending yang cocok untuk nominal ini.',
                'amount'  => $amount,
            ];
        }

        $model->update($order['id'], [
            'status' => 'paid',
        ]);

        $this->writeLog("MATCHED order_id={$order['order_id']} amount={$order['total_bayar']} package={$package}");

        return [
            'status'   => 'success',
            'code'     => 200,
            'message'  => 'Pembayaran GoPay Merchant berhasil diverifikasi.',
            'order_id' => $order['order_id'],
            'amount'   => (int) $order['total_bayar'],
            'source'   => 'gopay_merchant_hook',
        ];
    }

    /**
     * Heartbeat dari perangkat HP agar server tahu listener GoPay Merchant aktif.
     */
    public function recordPing(array $payload, ?string $providedSecret = null): array
    {
        $expectedSecret = trim((string) env('GOPAY_HOOK_SECRET', ''));
        $incomingSecret = trim((string) ($providedSecret ?? $payload['secret'] ?? $payload['token'] ?? ''));

        if ($expectedSecret !== '' && !hash_equals($expectedSecret, $incomingSecret)) {
            return [
                'status'  => 'error',
                'code'    => 401,
                'message' => 'Unauthorized: secret hook tidak valid.',
            ];
        }

        $now = date('Y-m-d H:i:s');
        $this->recordStatus([
            'last_ping_at' => $now,
            'device'       => trim((string) ($payload['device'] ?? 'android-listener')),
            'battery'      => $payload['battery'] ?? null,
        ]);

        $this->writeLog("PING device=" . ($payload['device'] ?? 'android-listener'));

        return [
            'status'    => 'success',
            'code'      => 200,
            'message'   => 'Heartbeat GoPay Merchant listener diterima.',
            'pinged_at' => $now,
        ];
    }

    /**
     * Cek status kesiapan GoPay Merchant hook & kapan terakhir perangkat melapor.
     */
    public function checkHealth(int $maxStaleSeconds = 900): array
    {
        $status = $this->readStatus();
        $lastHeartbeat = $status['last_ping_at'] ?? $status['last_event_at'] ?? null;
        $secondsAgo = $lastHeartbeat ? (time() - strtotime($lastHeartbeat)) : null;
        $deviceOnline = $secondsAgo !== null && $secondsAgo <= $maxStaleSeconds;

        return [
            'endpoint_ready' => true,
            'device_online'  => $deviceOnline,
            'status'         => $deviceOnline ? 'healthy' : 'waiting_device',
            'message'        => $deviceOnline
                ? 'Listener GoPay Merchant aktif.'
                : ($lastHeartbeat
                    ? 'Endpoint siap, tetapi listener HP belum mengirim heartbeat baru.'
                    : 'Endpoint siap, menunggu koneksi/notifikasi pertama dari HP GoPay Merchant.'),
            'last_ping_at'   => $status['last_ping_at'] ?? null,
            'last_event_at'  => $status['last_event_at'] ?? null,
            'last_amount'    => $status['last_amount'] ?? null,
            'seconds_ago'    => $secondsAgo,
            'secret_enabled' => trim((string) env('GOPAY_HOOK_SECRET', '')) !== '',
            'checked_at'     => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Ekstrak nominal IDR dari payload eksplisit atau teks notifikasi GoPay Merchant.
     */
    public function extractAmountFromText(string $text): ?int
    {
        if ($text === '') {
            return null;
        }

        // Prioritaskan pola mata uang Indonesia: Rp15.000, Rp 25.500,00, IDR 100,000
        if (preg_match('/(?:rp\.?|idr)\s*([0-9][0-9.,]*)/i', $text, $matches)) {
            return $this->parseIndonesianNumber($matches[1]);
        }

        return null;
    }

    private function resolveAmount(array $payload, string $rawText): ?int
    {
        foreach (['amount', 'total_bayar', 'nominal'] as $key) {
            if (isset($payload[$key]) && $payload[$key] !== '') {
                if (is_numeric($payload[$key])) {
                    return (int) $payload[$key];
                }
                $parsed = $this->parseIndonesianNumber((string) $payload[$key]);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }

        return $this->extractAmountFromText($rawText);
    }

    private function parseIndonesianNumber(string $raw): ?int
    {
        $clean = trim($raw);
        // Buang desimal ,00 atau .00 di akhir
        $clean = preg_replace('/([.,]00)$/', '', $clean);
        // Ambil digit saja
        $digits = preg_replace('/\D/', '', $clean);

        if ($digits === '' || $digits === null) {
            return null;
        }

        $value = (int) $digits;
        return $value > 0 ? $value : null;
    }

    private function isAllowedPackage(string $package): bool
    {
        $pkg = strtolower($package);
        $allowed = [
            'com.gojek.gopaymerchant',
            'com.gojek.merchant',
            'com.gojek.gobiz',
            'com.gopay.merchant',
            'id.co.gopay.merchant',
        ];

        foreach ($allowed as $candidate) {
            if ($pkg === $candidate || str_contains($pkg, 'gopaymerchant') || str_contains($pkg, 'gobiz') || str_contains($pkg, 'gopay.merchant')) {
                return true;
            }
        }

        return false;
    }

    private function recordStatus(array $patch): void
    {
        $current = $this->readStatus();
        $merged  = array_merge($current, $patch);
        @file_put_contents($this->statusFile, json_encode($merged, JSON_PRETTY_PRINT), LOCK_EX);
    }

    private function readStatus(): array
    {
        if (!is_file($this->statusFile)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($this->statusFile), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function writeLog(string $entry): void
    {
        $line = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $entry);
        @file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
    }
}
