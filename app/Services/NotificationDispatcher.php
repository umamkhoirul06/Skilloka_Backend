<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Booking;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class NotificationDispatcher
{
    private const ACTIVE_BOOKING_STATUSES = [
        'paid',
        'confirmed',
        'ongoing',
        'completed',
        'selesai',
        'approved',
    ];

    private const PAID_PAYMENT_STATUSES = [
        'paid',
        'verified',
        'success',
        'settlement',
        'capture',
        'lunas',
    ];

    public static function notifyUser(
        string $userId,
        string $title,
        string $body,
        string $type = 'system',
        ?string $route = null,
        array $data = []
    ): void {
        try {
            AppNotification::create([
                'user_id' => $userId,
                'title' => $title,
                'body' => $body,
                'type' => $type,
                'route' => $route,
                'data' => empty($data) ? null : $data,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Gagal membuat notifikasi pengguna', [
                'user_id' => $userId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function notifyEnrolledStudents(
        string $courseId,
        string $title,
        string $body,
        string $type = 'course',
        ?string $route = null,
        array $data = []
    ): void {
        try {
            $userIds = Booking::where('course_id', $courseId)
                ->where(function ($q) {
                    $q->whereIn('status', array_merge(self::ACTIVE_BOOKING_STATUSES, ['Selesai', 'Confirmed', 'Paid']))
                        ->orWhereHas('payment', function ($pq) {
                            $pq->whereIn('status', self::PAID_PAYMENT_STATUSES);
                        });
                })
                ->pluck('user_id')
                ->filter()
                ->unique()
                ->values();

            if ($userIds->isEmpty()) {
                return;
            }

            $now = now();
            $encodedData = empty($data) ? null : json_encode($data);
            $rows = $userIds->map(fn (string $userId) => [
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'title' => $title,
                'body' => $body,
                'type' => $type,
                'route' => $route,
                'data' => $encodedData,
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            AppNotification::insert($rows);
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim notifikasi massal kursus', [
                'course_id' => $courseId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
