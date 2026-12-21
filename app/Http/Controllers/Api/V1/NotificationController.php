<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\BaseController;
use App\Models\AppNotification;
use Illuminate\Http\Request;

class NotificationController extends BaseController
{
    /**
     * GET /api/notifications
     * Daftar notifikasi terbaru milik pengguna login.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $notifications = AppNotification::where('user_id', $user->id)
            ->latest('created_at')
            ->limit(50)
            ->get()
            ->map(fn (AppNotification $n) => [
                'id' => $n->id,
                'title' => $n->title,
                'body' => $n->body,
                'message' => $n->body,
                'type' => $n->type,
                'route' => $n->route,
                'data' => $n->data,
                'is_read' => $n->read_at !== null,
                'read_at' => $n->read_at?->toIso8601String(),
                'created_at' => $n->created_at?->toIso8601String(),
            ])
            ->values();

        return $this->success($notifications, 'Notifikasi berhasil dimuat.');
    }

    /**
     * POST /api/notifications/{id}/read
     * Tandai satu notifikasi sebagai sudah dibaca.
     */
    public function markRead(Request $request, string $id)
    {
        $notification = AppNotification::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return $this->success(['id' => $notification->id, 'is_read' => true], 'Notifikasi ditandai sudah dibaca.');
    }

    /**
     * POST /api/notifications/read-all
     * Tandai semua notifikasi pengguna sebagai sudah dibaca.
     */
    public function markAllRead(Request $request)
    {
        AppNotification::where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return $this->success(null, 'Semua notifikasi ditandai sudah dibaca.');
    }
}
