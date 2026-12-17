<?php

namespace Tests\Feature;

use App\Console\Commands\MqttSubscribeCommand;
use App\Jobs\SendFcmNotificationJob;
use App\Models\AcLog;
use App\Models\Device;
use App\Models\NodeBatteryStatus;
use App\Models\Notification;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class NodeBatteryThresholdAndDedupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Room $room;
    private Device $device;
    private MqttSubscribeCommand $command;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();

        $this->user = User::factory()->create();
        $this->room = Room::create([
            'user_id'         => $this->user->id,
            'name'            => 'Lab IoT Baterai Test',
            'ac_brand'        => 'Daikin',
            'target_temp_min' => 18,
            'target_temp_max' => 30,
        ]);

        $this->device = Device::create([
            'room_id'       => $this->room->id,
            'user_id'       => $this->user->id,
            'device_type'   => 'ESP32',
            'serial_number' => 'ESP32-BATT-001',
            'status'        => 'ONLINE',
            'is_paired'     => true,
            'last_ping'     => now(),
        ]);

        $this->command = new MqttSubscribeCommand();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setNodeConnected(bool $connected = true, string $controlSource = 'USER_NODE'): void
    {
        AcLog::create([
            'room_id'          => $this->room->id,
            'ac_brand'         => $this->room->ac_brand,
            'power'            => 'ON',
            'setpoint'         => 24,
            'mode'             => 'MANUAL',
            'ac_mode'          => 'COOL',
            'fan_speed'        => 'MEDIUM',
            'swing'            => 'AUTO',
            'control_source'   => $controlSource,
            'node_paired'      => true,
            'node_connected'   => $connected,
            'node_battery_low' => false,
        ]);
    }

    /** 1. 3651 mV tidak warning */
    public function test_3651_mv_tidak_warning(): void
    {
        $this->setNodeConnected(true);

        $payload = json_encode([
            'type'       => 'NODE_BATTERY_WARNING',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3651,
            'percent'    => 31,
            'message'    => 'Warning test',
        ]);

        $result = $this->command->handleNotification("room/{$this->room->id}/notification", $payload);
        $this->assertFalse($result);

        $this->assertDatabaseMissing('notifications', [
            'room_id' => $this->room->id,
            'type'    => 'NODE_BATTERY_WARNING',
        ]);
        Bus::assertNotDispatched(SendFcmNotificationJob::class);
    }

    /** 2. 3650 mV warning sekali */
    public function test_3650_mv_warning_sekali(): void
    {
        $this->setNodeConnected(true, 'USER_NODE');

        $payload = json_encode([
            'type'       => 'NODE_BATTERY_WARNING',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3650,
            'percent'    => 30,
            'message'    => 'Baterai node sensor melemah (3,65 V atau lebih rendah); segera isi daya node',
        ]);

        $result = $this->command->handleNotification("room/{$this->room->id}/notification", $payload);
        $this->assertTrue($result);

        $this->assertDatabaseHas('notifications', [
            'room_id' => $this->room->id,
            'type'    => 'NODE_BATTERY_WARNING',
            'title'   => 'Baterai Node Melemah',
        ]);

        Bus::assertDispatched(SendFcmNotificationJob::class, function ($job) {
            return $job->userId === $this->user->id
                && $job->title === 'Baterai Node Melemah'
                && $job->data['type'] === 'NODE_BATTERY_WARNING'
                && $job->data['room_id'] === (string) $this->room->id;
        });

        // Warning TIDAK mengubah control_source dan TIDAK membuat node_battery_low=true
        $latestAc = AcLog::where('room_id', $this->room->id)->latest('created_at')->first();
        $this->assertEquals('USER_NODE', $latestAc->control_source);
        $this->assertFalse((bool) $latestAc->node_battery_low);
    }

    /** 3. 3601 mV belum low */
    public function test_3601_mv_belum_low(): void
    {
        $this->setNodeConnected(true);

        $payload = json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3601,
            'percent'    => 20,
        ]);

        $result = $this->command->handleNotification("room/{$this->room->id}/notification", $payload);
        $this->assertFalse($result);

        $this->assertDatabaseMissing('notifications', [
            'room_id' => $this->room->id,
            'type'    => 'NODE_BATTERY_LOW',
        ]);
    }

    /** 4. 3600 dan 3580 mV low sekali dengan persen <= 20 */
    public function test_3600_dan_3580_mv_low_sekali_dengan_persen_kurang_dari_sama_dengan_20(): void
    {
        $this->setNodeConnected(true, 'USER_NODE');

        // Test 3600 mV
        $payload1 = json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
            'message'    => 'Baterai node 3,60 V atau lebih rendah (20% atau kurang); segera isi daya node',
        ]);

        $result1 = $this->command->handleNotification("room/{$this->room->id}/notification", $payload1);
        $this->assertTrue($result1);

        $latestAc = AcLog::where('room_id', $this->room->id)->latest('created_at')->first();
        $this->assertTrue((bool) $latestAc->node_battery_low);
        $this->assertEquals('REMOTE', $latestAc->control_source);

        // Test 3580 mV di room kedua
        $room2 = Room::create([
            'user_id'         => $this->user->id,
            'name'            => 'Room 2',
            'ac_brand'        => 'Panasonic',
            'target_temp_min' => 18,
            'target_temp_max' => 30,
        ]);
        AcLog::create([
            'room_id'          => $room2->id,
            'ac_brand'         => $room2->ac_brand,
            'power'            => 'ON',
            'setpoint'         => 24,
            'mode'             => 'MANUAL',
            'ac_mode'          => 'COOL',
            'fan_speed'        => 'MEDIUM',
            'swing'            => 'AUTO',
            'control_source'   => 'USER_NODE',
            'node_paired'      => true,
            'node_connected'   => true,
            'node_battery_low' => false,
        ]);

        $payload2 = json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $room2->id,
            'valid'      => true,
            'millivolts' => 3580,
            'percent'    => 19,
        ]);

        $result2 = $this->command->handleNotification("room/{$room2->id}/notification", $payload2);
        $this->assertTrue($result2);

        $latestAc2 = AcLog::where('room_id', $room2->id)->latest('created_at')->first();
        $this->assertTrue((bool) $latestAc2->node_battery_low);
        $this->assertEquals('REMOTE', $latestAc2->control_source);
    }

    /** 5. Warning kemudian low menghasilkan dua tingkat notifikasi, masing-masing satu kali */
    public function test_warning_kemudian_low_menghasilkan_dua_tingkat_notifikasi_masing_masing_satu_kali(): void
    {
        $this->setNodeConnected(true, 'USER_NODE');

        // 1. Warning pertama
        $resWarn = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_WARNING',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3650,
            'percent'    => 30,
        ]));
        $this->assertTrue($resWarn);

        // Warning duplikat diabaikan
        $resWarnDup = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_WARNING',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3640,
            'percent'    => 28,
        ]));
        $this->assertTrue($resWarnDup);

        $warnCount = Notification::where('room_id', $this->room->id)->where('type', 'NODE_BATTERY_WARNING')->count();
        $this->assertEquals(1, $warnCount);

        // 2. Low berikutnya
        $resLow = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertTrue($resLow);

        // Low duplikat diabaikan
        $resLowDup = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3580,
            'percent'    => 19,
        ]));
        $this->assertTrue($resLowDup);

        $lowCount = Notification::where('room_id', $this->room->id)->where('type', 'NODE_BATTERY_LOW')->count();
        $this->assertEquals(1, $lowCount);

        // Total: tepat 1 warning dan 1 low
        $this->assertEquals(2, Notification::where('room_id', $this->room->id)->count());
    }

    /** 6. Awal langsung low menghasilkan satu low saja dan warning tercakup */
    public function test_awal_langsung_low_menghasilkan_satu_low_saja(): void
    {
        $this->setNodeConnected(true, 'USER_NODE');

        // Langsung kirim low
        $resLow = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertTrue($resLow);

        // Jika ada warning terlambat / pantulan 3650 mV, harus diabaikan
        $resWarn = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_WARNING',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3650,
            'percent'    => 30,
        ]));
        $this->assertTrue($resWarn);

        $this->assertEquals(1, Notification::where('room_id', $this->room->id)->count());
        $this->assertEquals(0, Notification::where('room_id', $this->room->id)->where('type', 'NODE_BATTERY_WARNING')->count());
        $this->assertEquals(1, Notification::where('room_id', $this->room->id)->where('type', 'NODE_BATTERY_LOW')->count());
    }

    /** 7. Pantulan 3600/3650/3699 mV mempertahankan latch low dan tidak menggandakan notifikasi */
    public function test_pantulan_tegangan_sesudah_low_mempertahankan_latch_low(): void
    {
        Carbon::setTestNow('2026-11-16 10:00:00');
        $this->setNodeConnected(true, 'USER_NODE');

        // 1. Picu low @ 3600 mV
        $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));

        // 2. Pantulan telemetri ke 3650 mV (30%)
        $this->command->handleNodeBattery("room/{$this->room->id}/node/battery", json_encode([
            'version'    => 1,
            'valid'      => true,
            'millivolts' => 3650,
            'percent'    => 30,
        ]));

        // Cek latest-status: node_battery_low tetap true karena latch aktif
        $resp = $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/rooms/{$this->room->id}/latest-status");
        $resp->assertStatus(200)
            ->assertJsonPath('data.node_battery_low', true)
            ->assertJsonPath('data.node_battery.millivolts', 3650);

        // 3. Pantulan telemetri ke 3699 mV (39%)
        $this->command->handleNodeBattery("room/{$this->room->id}/node/battery", json_encode([
            'version'    => 1,
            'valid'      => true,
            'millivolts' => 3699,
            'percent'    => 39,
        ]));

        $resp2 = $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/rooms/{$this->room->id}/latest-status");
        $resp2->assertStatus(200)
            ->assertJsonPath('data.node_battery_low', true)
            ->assertJsonPath('data.node_battery.millivolts', 3699);

        // Tidak ada duplikasi notifikasi
        $this->assertEquals(1, Notification::where('room_id', $this->room->id)->count());
    }

    /** 8. Pembacaan valid 3700 mV merearm sehingga siklus berikutnya boleh mengirim lagi */
    public function test_pembacaan_valid_3700_mv_merearm_siklus(): void
    {
        Carbon::setTestNow('2026-11-16 10:00:00');
        $this->setNodeConnected(true, 'USER_NODE');

        // 1. Picu low @ 3600 mV
        $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertEquals(1, Notification::where('room_id', $this->room->id)->count());

        // 2. Node diisi daya, pembacaan valid 3700 mV tiba
        $resBatt = $this->command->handleNodeBattery("room/{$this->room->id}/node/battery", json_encode([
            'version'    => 1,
            'valid'      => true,
            'millivolts' => 3700,
            'percent'    => 40,
        ]));
        $this->assertTrue($resBatt);

        // Endpoint latest-status sekarang harus false
        $resp = $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/rooms/{$this->room->id}/latest-status");
        $resp->assertStatus(200)
            ->assertJsonPath('data.node_battery_low', false)
            ->assertJsonPath('data.node_battery.millivolts', 3700);

        // 3. Pada siklus baru berikutnya (misal baterai melemah kembali ke 3650 mV 1 jam kemudian)
        Carbon::setTestNow('2026-11-16 11:00:00');

        $resWarn2 = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_WARNING',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3650,
            'percent'    => 30,
        ]));
        $this->assertTrue($resWarn2);

        // 4. Dan turun ke 3600 mV
        $resLow2 = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertTrue($resLow2);

        // Total notifikasi sekarang 3: 1 dari siklus 1, 2 dari siklus 2
        $this->assertEquals(3, Notification::where('room_id', $this->room->id)->count());
    }

    /** 9. Invalid/stale/offline menyembunyikan status low tetapi tidak menghapus state dedup */
    public function test_invalid_stale_offline_menyembunyikan_status_low_tanpa_hapus_latch(): void
    {
        Carbon::setTestNow('2026-11-16 10:00:00');
        $this->setNodeConnected(true, 'USER_NODE');

        // Picu low
        $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));

        // Status awal: low = true
        $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/rooms/{$this->room->id}/latest-status")
            ->assertJsonPath('data.node_battery_low', true);

        // Kasus A: Kirim telemetry valid=false
        $this->command->handleNodeBattery("room/{$this->room->id}/node/battery", json_encode([
            'version'    => 1,
            'valid'      => false,
            'millivolts' => null,
            'percent'    => null,
        ]));

        // Publik status menjadi false (disembunyikan)
        $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/rooms/{$this->room->id}/latest-status")
            ->assertJsonPath('data.node_battery_low', false)
            ->assertJsonPath('data.node_battery.valid', false);

        // Kasus B: Node kembali dengan pembacaan valid di bawah ambang pulih (3650 mV)
        $this->command->handleNodeBattery("room/{$this->room->id}/node/battery", json_encode([
            'version'    => 1,
            'valid'      => true,
            'millivolts' => 3650,
            'percent'    => 30,
        ]));

        // Latch kembali aktif: node_battery_low = true
        $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/rooms/{$this->room->id}/latest-status")
            ->assertJsonPath('data.node_battery_low', true);

        // Dedup state TIDAK terhapus: notifikasi tetap 1 (tidak duplikat)
        $this->assertEquals(1, Notification::where('room_id', $this->room->id)->count());
    }

    /** 10. Event terlambat setelah recovery tidak membuka kembali siklus */
    public function test_event_terlambat_setelah_recovery_diabaikan(): void
    {
        Carbon::setTestNow('2026-11-16 10:00:00');
        $this->setNodeConnected(true, 'USER_NODE');

        // Baterai sudah pulih dan fresh di 3750 mV
        $this->command->handleNodeBattery("room/{$this->room->id}/node/battery", json_encode([
            'version'    => 1,
            'valid'      => true,
            'millivolts' => 3750,
            'percent'    => 50,
        ]));

        // Event low lama/terlambat tiba
        $res = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertTrue($res);

        // Tidak boleh membuka siklus atau membuat notifikasi
        $this->assertEquals(0, Notification::where('room_id', $this->room->id)->count());

        $resp = $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/rooms/{$this->room->id}/latest-status");
        $resp->assertJsonPath('data.node_battery_low', false);
    }

    /** 11. Validasi penolakan payload: pecahan, string boolean, field hilang, offline, mismatch room */
    public function test_payload_invalid_ditolak(): void
    {
        $this->setNodeConnected(true);

        // 1. Pecahan (float 3600.5)
        $resFloat = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600.5,
            'percent'    => 20,
        ]));
        $this->assertFalse($resFloat);

        // 2. String boolean "true"
        $resStrBool = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => "true",
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertFalse($resStrBool);

        // 3. valid = false
        $resValidFalse = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => false,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertFalse($resValidFalse);

        // 4. Mismatch room_id
        $resMismatch = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => "9999",
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertFalse($resMismatch);

        // 5. Node offline
        AcLog::create([
            'room_id'          => $this->room->id,
            'ac_brand'         => $this->room->ac_brand,
            'power'            => 'ON',
            'setpoint'         => 24,
            'mode'             => 'MANUAL',
            'ac_mode'          => 'COOL',
            'fan_speed'        => 'MEDIUM',
            'swing'            => 'AUTO',
            'control_source'   => 'USER_NODE',
            'node_paired'      => true,
            'node_connected'   => false, // offline
            'node_battery_low' => false,
        ]);

        $resOffline = $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));
        $this->assertFalse($resOffline);

        $this->assertEquals(0, Notification::where('room_id', $this->room->id)->count());
    }

    /** 12. Factory reset membersihkan state dedup */
    public function test_factory_reset_membersihkan_state_dedup(): void
    {
        $this->setNodeConnected(true);

        // Picu low
        $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'       => 'NODE_BATTERY_LOW',
            'room_id'    => (string) $this->room->id,
            'valid'      => true,
            'millivolts' => 3600,
            'percent'    => 20,
        ]));

        $status = NodeBatteryStatus::where('room_id', $this->room->id)->first();
        $this->assertTrue($status->battery_low_sent);
        $this->assertTrue($status->is_low_latched);

        // Factory reset
        $this->command->handleNotification("room/{$this->room->id}/notification", json_encode([
            'type'    => 'DEVICE_FACTORY_RESET',
            'room_id' => (string) $this->room->id,
        ]));

        $statusFresh = $status->fresh();
        $this->assertFalse($statusFresh->battery_low_sent);
        $this->assertFalse($statusFresh->is_low_latched);
    }
}
