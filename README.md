# AACS Backend (Automatic Air Conditioner System)

Backend sistem kendali pendingin udara pintar (*smart air conditioner*) berbasis IoT dan Vision AI untuk optimalisasi efisiensi energi serta kenyamanan ruangan, dikembangkan dan dioperasikan di atas **Raspberry Pi 5** sebagai proyek Capstone / Skripsi.

---

## 1. Ikhtisar Arsitektur Sistem

Sistem AACS mengintegrasikan perangkat keras nirkabel (ESP32-C3 & ESP32 Remote IR), broker MQTT TLS, backend Laravel + MariaDB, layanan visi komputer YOLOv8n secara *resident in-memory*, serta notifikasi push Firebase Cloud Messaging (FCM):

```text
[ESP32-C3 Node Portabel (SHT31 + Baterai LiPo)]
       │  (ESP-NOW Nirkabel)
       ▼
[ESP32 Remote IR (SHT31 + IR Transmitter)]
       │  (Wi-Fi / MQTT TLS Port 8883 - HiveMQ Cloud / Opsional Mosquitto 1883)
       ▼
[Raspberry Pi 5 (Debian/RPi OS 64-bit aarch64)]
  ├── Nginx + PHP 8.4-FPM (Laravel 13 Web, Dashboard, & REST API /api/v1)
  ├── MariaDB 11.8 (Database Operasional & Riset)
  ├── Supervisor Daemon:
  │     ├── aacs-mqtt  : `php artisan mqtt:subscribe`
  │     ├── aacs-queue : `php artisan queue:work` (FCM Push & Async Jobs)
  │     └── aacs-yolo  : `camera-service/detect_occupancy.py` (Port 5001 + Loop 120s)
  ├── Systemd Service:
  │     └── camerastream : `camera-service/stream.py` (MJPEG Port 5000 + v4l2 Focus Lock)
  └── Akses Publik (Opsional):
        ├── Cloudflare Tunnel -> Nginx Port 80 (Web & API HTTPS)
        └── Tailscale Funnel  -> Port 5000 / 8443 (Live Stream TLS/HTTPS)
```

---

## 2. Fitur Utama & Dashboard Web

### 2.1 Hub Ekspor CSV Riset (`/` dan `/dashboard`)
Antarmuka web untuk memantau ringkasan log sistem dan mengunduh dataset riset dalam format RFC 4180 CSV (BOM UTF-8, timestamp UTC & WIB). Secara default menampilkan mode gabungan **Semua Ruangan (`all`)** maupun filter per `room_id`:

| Kategori Data | Endpoint (`{roomId}` dapat berupa ID angka atau `all`) | Keterangan |
| :--- | :--- | :--- |
| Telemetri Sensor Aktif | `GET /api/v1/rooms/{roomId}/export-csv?type=sensor` | Log suhu & kelembapan (`sensor_logs`), mendukung `&date=today\|YYYY-MM-DD` atau `&days=N` |
| Status Operasional AC | `GET /api/v1/rooms/{roomId}/export-csv?type=ac` | Riwayat perintah, setpoint, mode, fan, swing, dan sumber kendali |
| Okupansi Ruangan | `GET /api/v1/rooms/{roomId}/export-csv?type=occupancy` | Jumlah orang hasil inferensi YOLOv8n (`occupancy_logs`) |
| Riwayat Baterai Node | `GET /api/v1/rooms/{roomId}/battery/export-csv?days=7` | Tegangan milivolt, volt, dan persentase baterai (retensi 7 hari) |
| Telemetri Remote Independen | `GET /api/v1/rooms/{roomId}/remote-telemetry/export.csv` | Sumber khusus sensor Remote SHT31 (`remote_telemetry_logs`) |
| Telemetri Node Independen | `GET /api/v1/rooms/{roomId}/node-telemetry/export.csv` | Sumber khusus sensor Node SHT31 (`node_telemetry_logs`) |
| Gabungan Sumber Sensor | `GET /api/v1/rooms/{roomId}/sensor-sources/export.csv` | Gabungan kronologis (`UNION ALL`) Remote & Node dalam format long |
| Link Metrics Per Sesi | `GET /api/v1/rooms/{roomId}/node-link-sessions/{sessionId}/export.csv` | Baris `SAMPLE` + 1 baris `SUMMARY` (PDR, RSSI, `Sequence_Gap`, kelengkapan data) |
| Raw Node Link Lintas Sesi | `GET /api/v1/rooms/{roomId}/node-link-samples/export.csv` | Ekspor kontinu lintas reboot dengan filter `&from=`, `&to=`, `&timezone=Asia/Jakarta` |

### 2.2 Live Showcase Expo (`/expo`)
Halaman demonstrasi *real-time* yang menampilkan:
- **Live Video Stream**: Proxy MJPEG melalui Nginx `/camera/stream` (`http://127.0.0.1:5000/video_feed`).
- **Hasil Deteksi Kepala (Bounding Box) Otomatis & On-Demand**: Panel gambar kanan otomatis diperbarui setiap 2 menit mengikuti hasil inferensi `detect_occupancy.py` (`public/captures/latest_detection.jpg` + `latest_meta.json`), serta tombol *Capture* manual via `POST /expo/rooms/{roomId}/capture-detect` yang memicu daemon port `5001`.
- **Grafik & Telemetri Live**: Pembaruan berkala suhu/kelembapan, okupansi, status baterai node, status online perangkat, dan riwayat status AC via `GET /expo/rooms/{roomId}/live-data`.

---

## 3. Referensi Topik MQTT

Komunikasi antara mikrokontroler ESP32, layanan visi komputer Python, dan worker Laravel (`MqttSubscribeCommand`) menggunakan topik terstruktur berikut:

| Arah | Topik | Payload & Keterangan |
| :--- | :--- | :--- |
| Subscribe | `room/{roomId}/telemetry` | Telemetri aktif: `{"suhu": 25.4, "kelembaban": 61.2, "source": "USER_NODE\|REMOTE", "valid": true}` |
| Subscribe | `room/{roomId}/remote/telemetry` | Telemetri independen Remote (`version: 1`, `source: "REMOTE"`, `valid`, `suhu`, `kelembaban`) |
| Subscribe | `room/{roomId}/node/telemetry` | Telemetri independen Node (`version: 1`, `source: "USER_NODE"\|"NODE"`, `valid`, `suhu`, `kelembaban`) |
| Subscribe | `room/{roomId}/node/battery` | Status baterai Node (`version: 1`, `valid`, `millivolts: 2500..4350`, `percent: 0..100`) |
| Subscribe | `room/{roomId}/node/link-metrics` | Evaluasi paket ESP-NOW (`version: 1`, `session_id`, `telemetry_seq`, `sent_total`, `acked_total`, `failed_total`, `retries_total`, `rssi_dbm`, status sensor & baterai, `test_complete`) |
| Subscribe | `room/{roomId}/occupancy` | Angka bulat skalar hasil deteksi kepala dari `detect_occupancy.py`, misalnya `"3"` (catatan: histori okupansi disimpan ke DB melalui `POST /api/v1/rooms/{roomId}/occupancy`) |
| Subscribe | `room/{roomId}/ac/status` | Heartbeat & status aktual AC (`power`, `suhu`, `mode`, `ac_mode`, `fan_speed`, `swing`, `control_source`, `node_paired`, `node_connected`) |
| Subscribe | `room/{roomId}/pairing/candidate` | Broadcast MAC kandidat perangkat saat mode pairing: `{"mac": "AA:BB:CC:DD:EE:FF"}` |
| Subscribe | `room/{roomId}/notification` | Event asinkron menuju database & FCM Push: `ROOM_EMPTY`, `DEVICE_FACTORY_RESET`, `NODE_OFFLINE`, `NODE_BATTERY_LOW`, `NODE_BATTERY_WARNING` |
| Publish | `room/{roomId}/ac/command` | Perintah kendali AC ke ESP32 Remote (`POWER`, `SET_TEMPERATURE`, `SET_MODE`, `SET_AC_MODE`, `SET_FAN`, `SET_SWING`, `UNPAIR`) |

---

## 4. Logika Baterai Node & Evaluasi ESP-NOW Link Metrics

### 4.1 Manajemen Ambang Baterai & Histeresis
Diatur melalui model `App\Models\Room`, `config/mqtt.php`, dan `.env`:
- **Warning Threshold (`<= 3650 mV`, 21–100%)**: Memicu notifikasi `NODE_BATTERY_WARNING` maksimum 1 kali per siklus baterai tanpa mengubah `control_source`.
- **Low Threshold (`<= 3600 mV`, 0–20%)**: Mengaktifkan `is_low_latched = true`, mengirim notifikasi `NODE_BATTERY_LOW` maksimum 1 kali per siklus, dan melakukan **fallback otomatis `control_source` ke `REMOTE`** demi keandalan kontrol suhu.
- **Hysteresis Latch (`3601–3699 mV`)**: Mempertahankan status latch low apabila sebelumnya sempat turun ke kondisi low untuk mencegah fluktuasi status (*chattering*).
- **Recovery Threshold (`>= 3700 mV`)**: Membersihkan `is_low_latched`, mereset flag notifikasi siklus baterai, dan memulihkan operasi normal Node.
- **Freshness Timeout (`60 detik`)**: Jika usia data baterai melewati batas waktu atau `valid = false`, API publik melaporkan baterai invalid/stale tanpa menghapus state latch pada siklus aktif.

### 4.2 Evaluasi ESP-NOW Link Metrics
1. **Integritas Counter**: Backend memvalidasi `telemetry_seq > 0`, `sent_total > 0`, `acked_total <= sent_total`, `failed_total <= sent_total`, dan `sent_total == acked_total + failed_total`.
2. **Kalkulasi Ulang PDR**: Backend menghitung ulang Packet Delivery Ratio dengan rumus:
   $$\text{PDR} = \left(\frac{\text{acked\_total}}{\text{sent\_total}}\right) \times 100\%$$
3. **Status Sesi Tiga Tingkat**:
   - `COMPLETED`: Sesi memiliki sampel `test_complete: true` (atau `battery_valid = true` dengan `battery_percent <= 20%`).
   - `ACTIVE`: Sampel terakhir diterima dalam `<= NODE_LINK_ACTIVE_TIMEOUT_SECONDS` (default 30 detik).
   - `STALE`: Belum `COMPLETED` tetapi tidak ada sampel baru melebihi batas timeout.
4. **Agregasi Tier Baterai & Retensi Permanen**: API menyediakan rekap 8 rentang baterai (`100-91%` hingga `30-20%`), dan tabel `node_link_samples` disimpan permanen (tidak di-prune oleh `model:prune`).

---

## 5. Layanan Vision AI & Kamera (`camera-service/`)

Direktori `camera-service/` menampung seluruh kode visi komputer dan model terlatih sehingga siap dijalankan langsung di Raspberry Pi 5:

- `stream.py`: Layanan Flask HTTP MJPEG streamer berbasis arsitektur **Producer-Consumer** yang thread-safe (*background thread* membaca kamera kontinu ~25–30 FPS dengan kualitas JPEG 80 dan *auto-recovery* setelah 30 kegagalan baca, melayani banyak client ~20 FPS pada port `5000`), serta mengunci fokus optik webcam via `v4l2-ctl` (`focus_automatic_continuous=0`, `focus_absolute=240`).
- `detect_occupancy.py`: Layanan daemon YOLOv8n (`models/best.pt`, `~6.5 MB`) yang memuat model ke RAM (*resident in-memory*):
  - **Inferensi Terjadwal**: Berjalan otomatis pada jam operasional `07:00–17:00 WIB` setiap `120` detik (`CONF_THRESHOLD=0.6`, `imgsz=640`), dilengkapi mekanisme *heartbeat* setiap `120` detik.
  - **Capture On-Demand (`/expo`)**: Menyediakan server HTTP internal pada `127.0.0.1:5001` (`POST /trigger_capture`, `GET /status`) yang dipanggil oleh Laravel saat tombol *Capture* ditekan.
  - **Pembaruan Atomic UI & Retensi Gambar**: Menyimpan gambar mentah (`raw/`) dan teranotasi (`annotated/`) harian dengan retensi otomatis `4` hari, sekaligus memperbarui `public/captures/latest_detection.jpg` dan `latest_meta.json` secara atomic (`os.replace`).
- `models/best.pt`: Bobot model YOLOv8n deteksi kepala terlatih siap pakai (`6,506,538` bytes).
- `.env.example` & `requirements.txt`: Template konfigurasi dan daftar paket Python layanan kamera.

---

## 6. Perintah Artisan Kustom

| Perintah | Fungsi |
| :--- | :--- |
| `php artisan mqtt:subscribe` | Menjalankan subscriber MQTT permanen untuk seluruh topik sensor, link metrics, baterai, status AC, dan notifikasi. |
| `php artisan iot:token {device_id} {--revoke-existing}` | Membuat Sanctum Bearer token berizin `iot:room-read` untuk device `RASPBERRY_PI` (`AACS_DEVICE_TOKEN`). |
| `php artisan occupancy:send {count} {--room=} {--loop}` | Mengirim nilai okupansi manual ke MQTT dan menyimpannya ke `occupancy_logs` untuk pengujian sistem. |
| `php artisan occupancy:countdown {start_count=3} {--interval=10} {--room=} {--skip-supervisor}` | Simulasi penurunan okupansi bertahap hingga `0` lalu menyalakan kembali service `aacs-yolo` (gunakan `--skip-supervisor` jika tanpa `sudo`). |
| `php artisan battery:export-csv {room_id} {--days=7} {--output=}` | Ekspor riwayat baterai Node ke file CSV (default disimpan ke `storage/app/exports/`). |
| `php artisan node-link:delete-session {roomId} {sessionId} {--backup} {--force}` | Menghapus satu sesi pengujian `node_link_samples` secara aman dengan pencadangan CSV otomatis ke `storage/app/backups/`. |
| `php artisan fcm:test-push {--user=1} {--token=}` | Diagnostik file kredensial Firebase Admin SDK dan uji pengiriman push notification FCM nyata. |

---

## 7. Struktur Direktori Utama

```text
aacs-backend/
├── app/
│   ├── Console/Commands/            # Perintah Artisan (mqtt:subscribe, iot:token, occupancy:*, dll.)
│   ├── Http/Controllers/
│   │   ├── Api/                     # REST API IoT, AC Command, Node Link Metrics, Telemetry CSV
│   │   └── Web/                     # DashboardController (CSV Hub) & ExpoDashboardController (/expo)
│   ├── Jobs/                        # PublishMqttCommand & SendFcmNotificationJob
│   ├── Models/                      # Eloquent Models & logika hysteresis baterai
│   └── Services/                    # FirebaseMessagingService & MqttService
├── camera-service/
│   ├── models/best.pt               # Bobot model YOLOv8n deteksi kepala siap pakai
│   ├── .env.example                 # Template konfigurasi kamera, API token, dan MQTT
│   ├── detect_occupancy.py          # Daemon inferensi YOLOv8n + HTTP trigger port 5001
│   ├── requirements.txt             # Daftar paket Python + instruksi PyTorch ARM64
│   └── stream.py                    # MJPEG streamer thread-safe port 5000
├── config/                          # Konfigurasi aacs.php, mqtt.php, firebase.php, dll.
├── database/migrations/             # Skema tabel MariaDB / MySQL
├── deploy/
│   ├── nginx/aacs.conf              # Template virtual host Nginx + proxy /camera/stream
│   ├── supervisor/                  # Template aacs-worker.conf, aacs-queue.conf, aacs-yolo.conf
│   └── systemd/camerastream.service # Template unit systemd untuk stream.py
├── resources/views/
│   ├── dashboard.blade.php          # UI Hub Ekspor CSV
│   └── expo.blade.php               # UI Live Showcase Expo
├── routes/
│   ├── api.php                      # Endpoint REST API & CSV export (/api/v1/...)
│   ├── console.php                  # Scheduler model:prune harian
│   └── web.php                      # Rute dashboard web & /expo
├── tests/                           # 206 pengujian otomatis PHPUnit (Unit & Feature)
├── .env.example                     # Template environment utama Laravel
├── phpunit.xml                      # Konfigurasi PHPUnit (database aacs_test)
└── test_mqtt.php                    # Skrip CLI uji cepat koneksi publish MQTT berbasis .env
```

---

## 8. Panduan Instalasi & Deployment di Raspberry Pi 5 (End-to-End)

Panduan ini disusun untuk lingkungan **Raspberry Pi OS / Debian 64-bit (`aarch64`)** menggunakan **PHP 8.4**, **MariaDB**, **Nginx**, **Supervisor**, dan **Python 3.11+**.

### Langkah 1 — Instalasi Paket Sistem
Tambahkan repositori PHP 8.4 jika belum tersedia di Debian/Raspberry Pi OS (atau gunakan paket Sury PHP), lalu pasang seluruh kebutuhan runtime:

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y \
  git curl unzip nginx supervisor mariadb-server v4l-utils \
  python3 python3-venv python3-pip \
  php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring \
  php8.4-xml php8.4-curl php8.4-zip php8.4-bcmath php8.4-intl

# Pasang Composer secara global
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

### Langkah 2 — Setup Database MariaDB
Buat database operasional (`aacs_db`), database pengujian (`aacs_test`), dan user MariaDB:

```bash
sudo mariadb -u root <<'SQL'
CREATE DATABASE IF NOT EXISTS aacs_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS aacs_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'aacs'@'127.0.0.1' IDENTIFIED BY 'GANTI_PASSWORD_DB_ANDA';
GRANT ALL PRIVILEGES ON aacs_db.* TO 'aacs'@'127.0.0.1';
GRANT ALL PRIVILEGES ON aacs_test.* TO 'aacs'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
```

### Langkah 3 — Clone Repositori & Konfigurasi Laravel
```bash
sudo mkdir -p /var/www
sudo chown -R $USER:www-data /var/www
cd /var/www
git clone https://github.com/Za1711/aacs-backend.git
cd /var/www/aacs-backend

composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Edit `/var/www/aacs-backend/.env` dan sesuaikan minimal bagian berikut:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://domain-anda.example.com`
- `DB_DATABASE=aacs_db`, `DB_USERNAME=aacs`, `DB_PASSWORD=GANTI_PASSWORD_DB_ANDA`
- Kredensial MQTT (`MQTT_HOST`, `MQTT_PORT=8883`, `MQTT_USERNAME`, `MQTT_PASSWORD`, `MQTT_USE_TLS=true` untuk HiveMQ Cloud; atau gunakan `127.0.0.1:1883` dengan `MQTT_USE_TLS=false` jika memakai Mosquitto lokal).

Jalankan migrasi dan atur hak akses agar `www-data` maupun user penjalan layanan YOLO dapat menulis ke folder `public/captures` secara bersama:

```bash
php artisan migrate --force

sudo chown -R $USER:www-data /var/www/aacs-backend
sudo chmod -R 775 storage bootstrap/cache public/captures
sudo chmod g+s public/captures
```

*(Opsional)* Tambahkan Laravel Scheduler ke crontab `www-data` agar perintah `model:prune` berjalan otomatis setiap hari untuk membersihkan log operasional di atas 3 hari:

```bash
(sudo crontab -u www-data -l 2>/dev/null; echo "* * * * * cd /var/www/aacs-backend && php artisan schedule:run >> /dev/null 2>&1") | sudo crontab -u www-data -
```

### Langkah 4 — Registrasi Perangkat Raspberry Pi & Generate `AACS_DEVICE_TOKEN`
Agar `detect_occupancy.py` dapat mengambil `room_id` aktif secara otomatis (`/api/v1/iot/my-room`) dan menyimpan hasil okupansi (`/api/v1/rooms/{id}/occupancy`), buat akun pengguna, ruangan, serta perangkat bertipe `RASPBERRY_PI`:

```bash
php artisan tinker --execute='
$user = App\Models\User::firstOrCreate(
    ["email" => "admin@example.com"],
    ["name" => "Admin AACS", "password" => bcrypt("password123"), "role" => "admin"]
);
$room = App\Models\Room::firstOrCreate(
    ["name" => "Ruang E11"],
    ["user_id" => $user->id, "ac_brand" => "GREE", "target_temp_min" => 20, "target_temp_max" => 26]
);
$device = App\Models\Device::firstOrCreate(
    ["serial_number" => "RASPI-AACS-01"],
    ["user_id" => $user->id, "room_id" => $room->id, "device_type" => "RASPBERRY_PI", "status" => "ONLINE"]
);
echo "Device ID = {$device->id}, Room ID = {$room->id}\n";
'
```

Lalu generate token Sanctum perangkat (ganti `<DEVICE_ID>` sesuai output di atas):

```bash
php artisan iot:token <DEVICE_ID>
```

Simpan token yang tampil untuk langkah konfigurasi `camera-service/.env`.

### Langkah 5 — Setup Python Vision AI (`camera-service/`)
1. Pastikan webcam USB terdeteksi oleh kernel Linux dan cek kontrol fokusnya:
   ```bash
   v4l2-ctl --list-devices
   ```
   *(Tambahkan user Anda ke grup `video` jika belum: `sudo usermod -aG video $USER`)*
2. Buat virtual environment dan pasang PyTorch CPU serta dependensi kamera:
   ```bash
   cd /var/www/aacs-backend/camera-service
   python3 -m venv .venv
   source .venv/bin/activate
   pip install --upgrade pip
   pip install torch torchvision --index-url https://download.pytorch.org/whl/cpu
   pip install -r requirements.txt
   deactivate
   ```
3. Salin dan isi konfigurasi environment layanan kamera:
   ```bash
   cp .env.example .env
   nano .env
   ```
   Isi `AACS_DEVICE_TOKEN` dengan token dari Langkah 4 serta kredensial `MQTT_HOST`, `MQTT_PORT`, `MQTT_USER`, `MQTT_PASS`, `MQTT_USE_TLS` yang sama dengan Laravel `.env`. File bobot terlatih `models/best.pt` sudah tersedia di dalam repositori.

### Langkah 6 — Mengaktifkan Layanan Produksi (Nginx, Systemd, Supervisor)
Gunakan template siap pakai di folder `deploy/`:

```bash
# 1. Nginx Web Server & Camera Proxy
sudo cp /var/www/aacs-backend/deploy/nginx/aacs.conf /etc/nginx/sites-available/aacs
sudo sed -i "s/your-domain.example.com/$(hostname -I | awk '{print $1}')/g" /etc/nginx/sites-available/aacs
sudo ln -sf /etc/nginx/sites-available/aacs /etc/nginx/sites-enabled/aacs
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx

# 2. Systemd Camera MJPEG Stream Service (Port 5000)
sudo cp /var/www/aacs-backend/deploy/systemd/camerastream.service /etc/systemd/system/camerastream.service
sudo sed -i "s/<YOUR_USER>/$USER/g" /etc/systemd/system/camerastream.service
sudo systemctl daemon-reload
sudo systemctl enable --now camerastream.service

# 3. Supervisor Workers (MQTT Subscriber, Queue Worker, YOLOv8n Daemon)
sudo cp /var/www/aacs-backend/deploy/supervisor/aacs-worker.conf /etc/supervisor/conf.d/
sudo cp /var/www/aacs-backend/deploy/supervisor/aacs-queue.conf /etc/supervisor/conf.d/
sudo cp /var/www/aacs-backend/deploy/supervisor/aacs-yolo.conf /etc/supervisor/conf.d/
sudo sed -i "s/<YOUR_USER>/$USER/g" /etc/supervisor/conf.d/aacs-yolo.conf

sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status
```

Verifikasi seluruh layanan aktif:
- `sudo supervisorctl status` menampilkan `aacs-mqtt`, `aacs-queue:aacs-queue_00`, dan `aacs-yolo` dalam status `RUNNING`.
- `curl -s http://127.0.0.1:5001/status` mengembalikan JSON `{"status": "ok", ...}`.
- Akses dashboard melalui browser di `http://<IP_RASPBERRY_PI>/` dan live showcase di `http://<IP_RASPBERRY_PI>/expo`.

### Langkah 7 — Integrasi Opsional: Firebase FCM & Akses Jarak Jauh
- **Firebase Cloud Messaging (FCM)**: Unduh berkas *Private Key JSON* Service Account dari Firebase Console (*Project Settings -> Service Accounts*), simpan di `storage/app/firebase/aacs-firebase-adminsdk.json`, lalu atur `FIREBASE_CREDENTIALS` dan `FIREBASE_PROJECT_ID` di `.env`. Uji dengan `php artisan fcm:test-push --user=1`.
- **Cloudflare Tunnel (`cloudflared`)**: Arahkan tunnel HTTP ke `http://127.0.0.1:80` agar web dan `/api/v1/*` dapat diakses melalui HTTPS publik tanpa *port-forwarding* router.
- **Tailscale Funnel**: Publikasikan live stream MJPEG dengan enkripsi TLS via perintah:
  ```bash
  tailscale funnel --bg --https=8443 http://127.0.0.1:5000
  ```

---

## 9. Menjalankan Pengujian Otomatis (PHPUnit)

Pengujian otomatis Laravel menggunakan database terpisah `aacs_test` sesuai `phpunit.xml`. Untuk lingkungan lokal/pengujian, buat salinan dependensi dev (`composer install` tanpa `--no-dev`) lalu sesuaikan kredensial DB pengujian lewat `.env.testing` (atau ubah sementara `phpunit.xml` secara lokal tanpa di-commit):

```bash
# Contoh menjalankan seluruh 206 test PHPUnit (1.101 assertions)
DB_USERNAME=aacs DB_PASSWORD=GANTI_PASSWORD_DB_ANDA php artisan test
```

Pastikan `LOG_CHANNEL=null` (sudah diatur di `phpunit.xml`) dan seluruh kasus pengujian berstatus hijau (*passed*) sebelum menerapkan perubahan ke produksi.

---

## 10. Lisensi & Hak Cipta

Dikembangkan untuk proyek Capstone & Penelitian Skripsi AACS &copy; 2026.
