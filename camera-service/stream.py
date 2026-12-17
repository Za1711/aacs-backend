import cv2
import os
import subprocess
import time
import threading
from flask import Flask, Response

BASE_DIR = os.path.dirname(os.path.abspath(__file__))


def load_env(filepath=None):
    if filepath is None:
        filepath = os.path.join(BASE_DIR, ".env")
    env_vars = {}
    if os.path.exists(filepath):
        with open(filepath, "r", encoding="utf-8") as f:
            for line in f:
                line = line.strip()
                if line and not line.startswith("#") and "=" in line:
                    key, val = line.split("=", 1)
                    val = val.strip().strip('"').strip("'")
                    env_vars[key.strip()] = val
    return env_vars


ENV = load_env()


def get_cfg(key, default=""):
    return ENV.get(key) or os.environ.get(key, default)


def parse_camera_source(raw_source):
    s = str(raw_source).strip()
    if s.isdigit():
        return int(s)
    return s


app = Flask(__name__)

# Gunakan 0 untuk USB webcam bawaan, atau ganti dengan "rtsp://..." / "/dev/video0"
SOURCE = parse_camera_source(get_cfg("CAMERA_SOURCE", "0"))
FOCUS_VALUE = int(get_cfg("CAMERA_FOCUS_VALUE", "240"))  # Nilai fokus optimal terkunci (titik ketajaman tertinggi)
STREAM_HOST = get_cfg("STREAM_HOST", "0.0.0.0")
STREAM_PORT = int(get_cfg("STREAM_PORT", "5000"))


def lock_camera_focus(source=0, focus_val=240):
    """Kunci autofocus agar webcam USB tidak hunting/blur saat operasional."""
    if isinstance(source, int):
        device_path = f"/dev/video{source}"
    elif isinstance(source, str) and source.startswith("/dev/video"):
        device_path = source
    else:
        return

    try:
        subprocess.run([
            'v4l2-ctl', '-d', device_path,
            '--set-ctrl=focus_automatic_continuous=0',
            f'--set-ctrl=focus_absolute={focus_val}'
        ], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        print(f"[CAM] Autofocus dimatikan ({device_path}). Fokus dikunci pada nilai {focus_val}.")
    except Exception as e:
        print(f"[CAM] Peringatan: Gagal set v4l2 focus: {e}")

class CameraStreamer:
    """
    Thread-safe camera streamer dengan arsitektur Producer-Consumer:
    - 1 background thread membaca frame dari hardware kamera secara kontinu.
    - Banyak client (browser, YOLO, dsb.) membaca frame JPEG yang di-cache secara bersamaan
      tanpa terjadi race condition atau frame drop.
    - Dilengkapi auto-recovery jika koneksi kamera sempat terputus.
    """
    def __init__(self, source=0):
        self.source = source
        self.cap = None
        self.latest_jpeg = None
        self.lock = threading.Lock()
        self.running = True
        self.open_camera()
        
        # Background worker thread untuk mengambil frame kamera
        self.thread = threading.Thread(target=self._capture_loop, daemon=True)
        self.thread.start()

    def open_camera(self):
        lock_camera_focus(self.source, FOCUS_VALUE)
        if self.cap is not None:
            try:
                self.cap.release()
            except:
                pass
        self.cap = cv2.VideoCapture(self.source)
        lock_camera_focus(self.source, FOCUS_VALUE)
        try:
            self.cap.set(cv2.CAP_PROP_AUTOFOCUS, 0)
            self.cap.set(cv2.CAP_PROP_FOCUS, FOCUS_VALUE)
        except:
            pass

    def _capture_loop(self):
        consecutive_failures = 0
        while self.running:
            if self.cap is None or not self.cap.isOpened():
                self.open_camera()
                time.sleep(1)
                continue

            success, frame = self.cap.read()
            if not success or frame is None:
                consecutive_failures += 1
                if consecutive_failures > 30:
                    print("[CAM] Terlalu banyak kegagalan read(). Re-opening camera...")
                    self.open_camera()
                    consecutive_failures = 0
                time.sleep(0.04)
                continue

            consecutive_failures = 0

            # Encode JPEG dengan kualitas optimal untuk streaming web yang lancar
            ret, buffer = cv2.imencode('.jpg', frame, [int(cv2.IMWRITE_JPEG_QUALITY), 80])
            if ret:
                jpeg_bytes = buffer.tobytes()
                with self.lock:
                    self.latest_jpeg = jpeg_bytes

            # Batasi frame capture agar hemat CPU (~25-30 FPS)
            time.sleep(0.033)

    def get_frame(self):
        with self.lock:
            return self.latest_jpeg

streamer = CameraStreamer(SOURCE)

def generate_frames():
    """Generator streaming MJPEG untuk client browser / OpenCV."""
    while True:
        frame_bytes = streamer.get_frame()
        if frame_bytes is None:
            time.sleep(0.04)
            continue
        
        yield (b'--frame\r\n'
               b'Content-Type: image/jpeg\r\n\r\n' + frame_bytes + b'\r\n')
        
        # Batasi rate pengiriman ke client (~20 FPS) agar stabil dan tidak menumpuk di buffer Tailscale
        time.sleep(0.05)

@app.route('/video_feed')
def video_feed():
    return Response(generate_frames(), mimetype='multipart/x-mixed-replace; boundary=frame')

@app.route('/')
def index():
    return f"<h3>Stream Kamera Aktif (Fokus Terkunci: {FOCUS_VALUE})</h3><p>Gunakan endpoint <code>/video_feed</code> untuk OpenCV.</p><img src='/video_feed' width='640'>"

if __name__ == '__main__':
    app.run(host=STREAM_HOST, port=STREAM_PORT, threaded=True)
