<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;
use Illuminate\Support\Facades\Log;

class PublishMqttCommand implements ShouldQueue
{
    use Queueable;

    public int $tries = 1; 
    public int $backoff = 2;

    public function __construct(
        public string $topic,
        public array $payload,
    ) {}

    public function handle(): void
    {
        $host     = config('mqtt.host');
        $port     = (int) config('mqtt.port', 1883);
        $username = config('mqtt.username');
        $password = config('mqtt.password');
        $useTls   = (bool) config('mqtt.use_tls', false);

        if (empty($host)) {
            throw new \RuntimeException('MQTT_HOST belum dikonfigurasi pada environment (.env).');
        }

        Log::info("MQTT Job starting", [
            'topic'   => $this->topic,
            'host'    => $host,
            'command' => $this->payload['command'] ?? 'UNKNOWN',
        ]);

        try {
            $mqtt = new MqttClient($host, $port, 'laravel-cmd-' . uniqid());

            $settings = (new ConnectionSettings())
                ->setConnectTimeout(5)
                ->setSocketTimeout(5);

            if (!empty($username)) {
                $settings->setUsername($username)
                         ->setPassword($password ?? '');
            }

            if ($useTls) {
                $settings->setUseTls(true)
                         ->setTlsVerifyPeer(false)
                         ->setTlsVerifyPeerName(false);
            }

            $mqtt->connect($settings, true);
            $mqtt->publish($this->topic, json_encode($this->payload), 0);
            $mqtt->disconnect();

            Log::info("MQTT Job SUCCESS [{$this->topic}]");
        } catch (\Throwable $e) {
            Log::error("MQTT Job FAILED", [
                'topic'     => $this->topic,
                'command'   => $this->payload['command'] ?? 'UNKNOWN',
                'exception' => get_class($e),
                'message'   => $e->getMessage()
            ]);
            throw $e;
        }
    }
}
