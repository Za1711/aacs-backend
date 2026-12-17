<?php

require __DIR__ . '/vendor/autoload.php';

use Dotenv\Dotenv;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;

Dotenv::createImmutable(__DIR__)->safeLoad();

$host     = $_ENV['MQTT_HOST'] ?? getenv('MQTT_HOST') ?: '';
$port     = (int) ($_ENV['MQTT_PORT'] ?? getenv('MQTT_PORT') ?: 1883);
$username = $_ENV['MQTT_USERNAME'] ?? getenv('MQTT_USERNAME') ?: null;
$password = $_ENV['MQTT_PASSWORD'] ?? getenv('MQTT_PASSWORD') ?: null;
$useTls   = filter_var($_ENV['MQTT_USE_TLS'] ?? getenv('MQTT_USE_TLS') ?: false, FILTER_VALIDATE_BOOLEAN);
$roomId   = isset($argv[1]) && is_numeric($argv[1]) ? (int) $argv[1] : 1;

if ($host === '') {
    fwrite(STDERR, "ERROR: MQTT_HOST belum diset pada file .env\n");
    exit(1);
}

try {
    $mqtt = new MqttClient($host, $port, 'test-publish-' . uniqid());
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
    echo "CONNECTED to {$host}:{$port}!\n";

    // Kirim perintah POWER ON ke ESP32 (ubah argumen CLI: php test_mqtt.php <room_id>)
    $payload = json_encode([
        'command'   => 'POWER',
        'value'     => 'ON',
        'mode'      => 'MANUAL',
        'timestamp' => time(),
    ]);

    $topic = "room/{$roomId}/ac/command";
    $mqtt->publish($topic, $payload, 0);
    echo "PUBLISHED to {$topic}: {$payload}\n";

    $mqtt->disconnect();
    echo "DONE!\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
