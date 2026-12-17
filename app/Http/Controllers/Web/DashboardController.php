<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AcLog;
use App\Models\NodeBatteryLog;
use App\Models\NodeLinkSample;
use App\Models\OccupancyLog;
use App\Models\Room;
use App\Models\SensorLog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $rooms = Room::orderBy('id', 'asc')->get();
        $roomIdParam = (string) $request->query('room_id', 'all');
        $isAllRooms = strtolower(trim($roomIdParam)) === 'all' || $roomIdParam === '';

        $currentRoom = null;
        if (!$isAllRooms && ctype_digit($roomIdParam)) {
            $currentRoom = Room::find((int) $roomIdParam);
            if (!$currentRoom) {
                $isAllRooms = true;
            }
        } else {
            $isAllRooms = true;
        }

        $selectedRoomId = $isAllRooms ? 'all' : (string) $currentRoom->id;
        $todayWib = Carbon::today('Asia/Jakarta');

        $scopeRoom = function ($query) use ($isAllRooms, $currentRoom) {
            return $isAllRooms ? $query : $query->where('room_id', $currentRoom->id);
        };

        $stats = [
            'sensor_today'    => $scopeRoom(SensorLog::query())->where('created_at', '>=', $todayWib)->count(),
            'sensor_total'    => $scopeRoom(SensorLog::query())->count(),
            'occupancy_today' => $scopeRoom(OccupancyLog::query())->where('created_at', '>=', $todayWib)->count(),
            'occupancy_total' => $scopeRoom(OccupancyLog::query())->count(),
            'ac_logs_today'   => $scopeRoom(AcLog::query())->where('created_at', '>=', $todayWib)->count(),
            'ac_logs_total'   => $scopeRoom(AcLog::query())->count(),
            'battery_logs'    => $scopeRoom(NodeBatteryLog::query())->count(),
            'sessions_count'  => $scopeRoom(NodeLinkSample::query())->select('room_id', 'session_id')->distinct()->get()->count(),
        ];

        $sessions = [];
        $sessionRows = $scopeRoom(NodeLinkSample::query())
            ->selectRaw('room_id, session_id, MAX(received_at) as last_received_at')
            ->groupBy('room_id', 'session_id')
            ->orderByDesc('last_received_at')
            ->orderByDesc('session_id')
            ->get();

        $timeout = (int) config('aacs.node_link_active_timeout_seconds', 30);
        $now = Carbon::now('UTC');

        foreach ($sessionRows as $sRow) {
            $sRoomId = (int) $sRow->room_id;
            $sId = (int) $sRow->session_id;

            $lastSample = NodeLinkSample::where('room_id', $sRoomId)
                ->where('session_id', $sId)
                ->orderByDesc('telemetry_seq')
                ->first();

            $firstSample = NodeLinkSample::where('room_id', $sRoomId)
                ->where('session_id', $sId)
                ->orderBy('telemetry_seq')
                ->first();

            $samplesCount = NodeLinkSample::where('room_id', $sRoomId)
                ->where('session_id', $sId)
                ->count();

            $isComplete = NodeLinkSample::where('room_id', $sRoomId)
                ->where('session_id', $sId)
                ->where('test_complete', true)
                ->exists();

            $lastSampleAt = $lastSample?->received_at ? Carbon::parse($lastSample->received_at)->utc() : null;
            $ageSeconds = $lastSampleAt ? max(0, $now->getTimestamp() - $lastSampleAt->getTimestamp()) : 999999;

            if ($isComplete) {
                $sessionState = 'COMPLETED';
            } elseif ($ageSeconds <= $timeout) {
                $sessionState = 'ACTIVE';
            } else {
                $sessionState = 'STALE';
            }

            $sent = $lastSample?->sent_total ?? 0;
            $acked = $lastSample?->acked_total ?? 0;
            $pdr = $sent > 0 ? round(100.0 * $acked / $sent, 2) : 0;

            $rssiAvg = NodeLinkSample::where('room_id', $sRoomId)
                ->where('session_id', $sId)
                ->where('telemetry_received', true)
                ->whereNotNull('rssi_dbm')
                ->avg('rssi_dbm');

            $sessions[] = [
                'room_id'       => $sRoomId,
                'session_id'    => $sId,
                'state'         => $sessionState,
                'samples_count' => $samplesCount,
                'sent_total'    => $sent,
                'acked_total'   => $acked,
                'failed_total'  => $lastSample?->failed_total ?? 0,
                'retries_total' => $lastSample?->retries_total ?? 0,
                'pdr'           => $pdr,
                'rssi_avg'      => $rssiAvg !== null ? round((float) $rssiAvg, 2) : '-',
                'battery_start' => $firstSample?->battery_percent,
                'battery_end'   => $lastSample?->battery_percent,
                'battery_mv_end'=> $lastSample?->battery_mv,
                'is_complete'   => $isComplete,
                'first_at'      => $firstSample?->received_at ? Carbon::parse($firstSample->received_at)->timezone('Asia/Jakarta')->format('d M Y H:i:s') : '-',
                'last_at'       => $lastSample?->received_at ? Carbon::parse($lastSample->received_at)->timezone('Asia/Jakarta')->format('d M Y H:i:s') : '-',
            ];
        }

        return view('dashboard', compact('rooms', 'currentRoom', 'isAllRooms', 'selectedRoomId', 'stats', 'sessions'));
    }
}
