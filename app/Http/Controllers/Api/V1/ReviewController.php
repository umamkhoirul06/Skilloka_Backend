<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\BaseController;
use App\Models\Booking;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Review;
use Illuminate\Http\Request;

class ReviewController extends BaseController
{
    private const ELIGIBLE_BOOKING_STATUSES = [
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

    /**
     * GET /api/courses/{courseId}/reviews
     * Menampilkan daftar ulasan untuk suatu kursus.
     */
    public function index(string $courseId)
    {
        $course = $this->resolveCourse($courseId);
        if (!$course) {
            return $this->error('Kursus tidak ditemukan.', 404);
        }

        $reviews = Review::with('user:id,name,photo,avatar')
            ->where('course_id', $course->id)
            ->latest()
            ->get()
            ->map(function (Review $review) {
                $user = $review->user;
                $rawAvatar = $user?->photo ?: $user?->avatar;
                $avatarUrl = null;
                if ($rawAvatar) {
                    $avatarUrl = (str_starts_with($rawAvatar, 'http://') || str_starts_with($rawAvatar, 'https://'))
                        ? $rawAvatar
                        : url('storage/' . ltrim($rawAvatar, '/'));
                }

                return [
                    'id' => $review->id,
                    'user_id' => $review->user_id,
                    'course_id' => $review->course_id,
                    'rating' => (int) $review->rating,
                    'comment' => $review->comment ?? '',
                    'is_verified_purchase' => (bool) $review->is_verified_purchase,
                    'user_name' => $user?->name ?? 'Peserta',
                    'avatar_url' => $avatarUrl,
                    'user' => [
                        'id' => $user?->id,
                        'name' => $user?->name ?? 'Peserta',
                        'avatar' => $avatarUrl,
                    ],
                    'created_at' => $review->created_at?->toIso8601String(),
                    'updated_at' => $review->updated_at?->toIso8601String(),
                ];
            })
            ->values();

        return $this->success($reviews, 'Daftar ulasan berhasil dimuat.');
    }

    /**
     * POST /api/courses/{courseId}/reviews
     * Menyimpan atau memperbarui ulasan kursus oleh peserta terdaftar / penerima sertifikat.
     */
    public function store(Request $request, string $courseId)
    {
        $user = $request->user();

        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
        ]);

        $course = $this->resolveCourse($courseId);
        if (!$course) {
            return $this->error('Kursus tidak ditemukan.', 404);
        }

        $hasCertificate = Certificate::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists();

        $hasEligibleBooking = Booking::with('payment')
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->get()
            ->contains(function (Booking $booking) {
                $bookingStatus = strtolower((string) $booking->status);
                $paymentStatus = strtolower((string) ($booking->payment?->status ?? ''));

                return in_array($bookingStatus, self::ELIGIBLE_BOOKING_STATUSES, true)
                    || in_array($paymentStatus, self::PAID_PAYMENT_STATUSES, true);
            });

        if (!$hasCertificate && !$hasEligibleBooking) {
            return $this->error('Ulasan hanya dapat diberikan oleh peserta yang terdaftar pada kursus ini.', 403);
        }

        $review = Review::updateOrCreate(
            [
                'user_id' => $user->id,
                'course_id' => $course->id,
            ],
            [
                'rating' => (int) $validated['rating'],
                'comment' => isset($validated['comment']) ? trim($validated['comment']) : null,
                'is_verified_purchase' => true,
            ]
        );

        $review->load('user:id,name,photo,avatar');

        return $this->success([
            'id' => $review->id,
            'course_id' => $review->course_id,
            'rating' => (int) $review->rating,
            'comment' => $review->comment ?? '',
            'is_verified_purchase' => (bool) $review->is_verified_purchase,
            'user_name' => $review->user?->name ?? 'Peserta',
            'created_at' => $review->created_at?->toIso8601String(),
        ], 'Ulasan berhasil disimpan.', 201);
    }

    private function resolveCourse(string $courseId): ?Course
    {
        $course = Course::find($courseId);
        if ($course) {
            return $course;
        }

        $booking = Booking::find($courseId);

        return $booking ? Course::find($booking->course_id) : null;
    }
}
