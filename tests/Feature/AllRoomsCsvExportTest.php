<?php

namespace Tests\Feature;

use App\Models\AcLog;
use App\Models\NodeBatteryLog;
use App\Models\NodeLinkSample;
use App\Models\NodeTelemetryLog;
use App\Models\OccupancyLog;
use App\Models\RemoteTelemetryLog;
use App\Models\Room;
use App\Models\SensorLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AllRoomsCsvExportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Room $roomA;
    private Room $roomB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->roomA = Room::create([
            'user_id'  => $this->user->id,
            'name'     => 'Ruangan Lama',
            'ac_brand' => 'GREE',
        ]);
        $this->roomB = Room::create([
            'user_id'  => $this->user->id,
            'name'     => 'Ruangan Baru',
            'ac_brand' => 'GREE',
        ]);
    }

    public function test_dashboard_defaults_to_all_rooms_and_aggregates_stats(): void
    {
        OccupancyLog::create(['room_id' => $this->roomA->id, 'people_count' => 2]);
        OccupancyLog::create(['room_id' => $this->roomB->id, 'people_count' => 3]);

        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertSee('Semua Ruangan (Gabungan)');
        $this->assertTrue($response->viewData('isAllRooms'));
        $this->assertSame('all', $response->viewData('selectedRoomId'));
        $this->assertSame(2, $response->viewData('stats')['occupancy_total']);
    }

    public function test_export_csv_all_rooms_combines_sensor_ac_and_occupancy(): void
    {
        SensorLog::create(['room_id' => $this->roomA->id, 'temperature' => 24.5, 'humidity' => 60.0]);
        SensorLog::create(['room_id' => $this->roomB->id, 'temperature' => 25.5, 'humidity' => 62.0]);

        AcLog::create([
            'room_id'          => $this->roomA->id,
            'ac_brand'         => 'GREE',
            'power'            => 'ON',
            'setpoint'         => 24,
            'mode'             => 'MANUAL',
            'ac_mode'          => 'COOL',
            'fan_speed'        => 'LOW',
            'swing'            => 'AUTO',
            'control_source'   => 'REMOTE',
            'node_paired'      => true,
            'node_connected'   => true,
            'node_battery_low' => false,
        ]);
        AcLog::create([
            'room_id'          => $this->roomB->id,
            'ac_brand'         => 'GREE',
            'power'            => 'OFF',
            'setpoint'         => 25,
            'mode'             => 'MANUAL',
            'ac_mode'          => 'COOL',
            'fan_speed'        => 'LOW',
            'swing'            => 'AUTO',
            'control_source'   => 'REMOTE',
            'node_paired'      => true,
            'node_connected'   => true,
            'node_battery_low' => false,
        ]);

        OccupancyLog::create(['room_id' => $this->roomA->id, 'people_count' => 1]);
        OccupancyLog::create(['room_id' => $this->roomB->id, 'people_count' => 4]);

        foreach (['sensor', 'ac', 'occupancy'] as $type) {
            $res = $this->get("/api/v1/rooms/all/export-csv?type={$type}");
            $res->assertStatus(200);
            $content = $res->streamedContent();
            $lines = array_values(array_filter(explode("\n", trim($content))));
            $this->assertCount(3, $lines, "Expected 1 header + 2 data rows for type={$type}");
            $this->assertStringContainsString((string) $this->roomA->id, $content);
            $this->assertStringContainsString((string) $this->roomB->id, $content);
        }
    }

    public function test_export_battery_and_independent_telemetry_all_rooms(): void
    {
        NodeBatteryLog::create([
            'room_id'    => $this->roomA->id,
            'valid'      => true,
            'percent'    => 80,
            'millivolts' => 3900,
            'voltage'    => 3.9,
        ]);
        NodeBatteryLog::create([
            'room_id'    => $this->roomB->id,
            'valid'      => true,
            'percent'    => 60,
            'millivolts' => 3800,
            'voltage'    => 3.8,
        ]);

        RemoteTelemetryLog::create([
            'room_id'     => $this->roomA->id,
            'valid'       => true,
            'temperature' => 24.1,
            'humidity'    => 58.0,
            'received_at' => now(),
        ]);
        RemoteTelemetryLog::create([
            'room_id'     => $this->roomB->id,
            'valid'       => true,
            'temperature' => 26.2,
            'humidity'    => 61.0,
            'received_at' => now(),
        ]);

        NodeTelemetryLog::create([
            'room_id'     => $this->roomA->id,
            'valid'       => true,
            'temperature' => 23.9,
            'humidity'    => 57.0,
            'received_at' => now(),
        ]);
        NodeTelemetryLog::create([
            'room_id'     => $this->roomB->id,
            'valid'       => true,
            'temperature' => 26.0,
            'humidity'    => 60.0,
            'received_at' => now(),
        ]);

        NodeLinkSample::create([
            'room_id'              => $this->roomA->id,
            'session_id'           => 1001,
            'telemetry_seq'        => 1,
            'telemetry_packet_seq' => 1,
            'sent_total'           => 1,
            'acked_total'          => 1,
            'failed_total'         => 0,
            'retries_total'        => 0,
            'pdr'                  => 100.0,
            'telemetry_acked'      => true,
            'telemetry_received'   => true,
            'sensor_valid'         => true,
            'temperature_c'        => 25.0,
            'humidity_percent'     => 60.0,
            'battery_valid'        => true,
            'battery_mv'           => 3800,
            'battery_percent'      => 80,
            'rssi_dbm'             => -65,
            'test_complete'        => false,
            'received_at'          => now(),
        ]);
        NodeLinkSample::create([
            'room_id'              => $this->roomB->id,
            'session_id'           => 1002,
            'telemetry_seq'        => 1,
            'telemetry_packet_seq' => 1,
            'sent_total'           => 1,
            'acked_total'          => 1,
            'failed_total'         => 0,
            'retries_total'        => 0,
            'pdr'                  => 100.0,
            'telemetry_acked'      => true,
            'telemetry_received'   => true,
            'sensor_valid'         => true,
            'temperature_c'        => 26.0,
            'humidity_percent'     => 61.0,
            'battery_valid'        => true,
            'battery_mv'           => 3850,
            'battery_percent'      => 85,
            'rssi_dbm'             => -70,
            'test_complete'        => false,
            'received_at'          => now(),
        ]);

        $endpoints = [
            '/api/v1/rooms/all/battery/export-csv?days=7' => 3,
            '/api/v1/rooms/all/remote-telemetry/export.csv' => 3,
            '/api/v1/rooms/all/node-telemetry/export.csv' => 3,
            '/api/v1/rooms/all/sensor-sources/export.csv' => 5, // 1 header + 2 remote + 2 node
            '/api/v1/rooms/all/node-link-samples/export.csv' => 3,
        ];

        foreach ($endpoints as $url => $expectedLines) {
            $res = $this->get($url);
            $res->assertStatus(200);
            $content = $res->streamedContent();
            $lines = array_values(array_filter(explode("\n", trim($content))));
            $this->assertCount($expectedLines, $lines, "Failed line count for {$url}");
        }
    }

    public function test_invalid_room_id_returns_404(): void
    {
        $this->get('/api/v1/rooms/not-a-room/export-csv?type=occupancy')->assertStatus(404);
        $this->get('/api/v1/rooms/not-a-room/node-link-samples/export.csv')->assertStatus(404);
    }
}
