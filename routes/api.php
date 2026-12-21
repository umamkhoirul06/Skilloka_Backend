<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Imports Namespace Controller
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CourseController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\LpkController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\MyCourseController;
use App\Http\Controllers\Api\V1\BannerController;
use App\Http\Controllers\Api\V1\CertificateController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\ReviewController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\V1\ChatbotController;
use App\Http\Controllers\Admin\ProfileController;
use App\Models\Booking;
use App\Models\Certificate;
use App\Models\CourseContent;
use App\Services\CertificatePdfService;

// ==========================================
// 1. PUBLIC ROUTES (Tanpa Token / Bebas Akses)
// ==========================================
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/auth/validate-luhn', [AuthController::class, 'validateLuhn'])->middleware('throttle:30,1');
Route::post('/auth/request-otp', [AuthController::class, 'requestOtp'])->middleware('throttle:5,1');
Route::post('/auth/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1');

// Rute Kursus & LPK (Search & Autocomplete ditempatkan sebelum {id})
Route::get('/courses/search', [CourseController::class, 'search']);
Route::get('/courses/autocomplete', [CourseController::class, 'autocomplete']);
Route::get('/courses', [CourseController::class, 'index']);
Route::get('/courses/{courseId}/reviews', [ReviewController::class, 'index']);
Route::get('/courses/{id}', [CourseController::class, 'show']);
Route::get('/lpks', [LpkController::class, 'index']);
Route::get('/lpks/{id}', [LpkController::class, 'show']);

// Rute Lokasi dan Kategori
Route::get('/locations', [LocationController::class, 'index']);
Route::get('/categories', [CategoryController::class, 'index']);

// Rute Banners (Public)
Route::get('/banners', [BannerController::class, 'index']);

// Midtrans Webhook
Route::post('/payment/webhook', [PaymentController::class, 'webhook']);

// Chatbot AI Endpoint (Dilindungi Throttle agar kuota API aman)
Route::post('/chatbot/messages', [ChatbotController::class, 'sendMessage'])->middleware('throttle:20,1');
Route::post('/chatbot/message', [ChatbotController::class, 'sendMessage'])->middleware('throttle:20,1');

// ==========================================
// 1.5. MEDIA / STORAGE (Dilindungi dari Directory Traversal, Kebocoran Asset Privat & Dioptimasi Cache)
// ==========================================
Route::get('/private-media/{type}/{id}', function (string $type, string $id) {
    if (!in_array($type, ['content', 'certificate', 'qr'], true)) {
        abort(404);
    }

    if ($type === 'certificate') {
        $certificate = Certificate::findOrFail($id);
        [$disk, $certPath] = CertificatePdfService::resolveOrGenerate($certificate);

        return $disk->response($certPath, basename($certPath), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    $path = match ($type) {
        'content' => CourseContent::findOrFail($id)->file_path,
        'qr' => Booking::findOrFail($id)->qr_code_url,
    };

    if (empty($path) || str_contains($path, '..') || str_contains($path, "\0")) {
        abort(404);
    }

    $disk = Storage::disk('local')->exists($path)
        ? Storage::disk('local')
        : (Storage::disk('public')->exists($path) ? Storage::disk('public') : null);

    if (!$disk) {
        abort(404, 'File tidak ditemukan.');
    }

    return $disk->response($path, basename($path), [
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'private, max-age=300',
    ]);
})->name('api.private.media')->middleware('signed:relative');

Route::get('/media/{path}', function ($path) {
    // 🔒 OWASP A01: Mencegah Path Traversal & Akses Dotfiles
    if (
        str_contains($path, '..') ||
        str_contains($path, "\0") ||
        str_starts_with($path, '/') ||
        str_starts_with($path, '\\') ||
        str_starts_with(ltrim($path, '/'), '.') ||
        str_contains($path, '/.')
    ) {
        return response()->json([
            'success' => false,
            'message' => 'Akses ditolak (Path traversal terdeteksi).',
        ], 403);
    }

    // 🔒 OWASP A01 / A02: Blokir akses langsung ke materi berbayar, sertifikat, dan QR privat tanpa signed URL
    $normalized = ltrim(str_replace('\\', '/', $path), '/');
    foreach (['course_contents/', 'private_contents/', 'certificates/', 'private_certificates/', 'qrs/', 'private_qrs/'] as $protectedPrefix) {
        if (str_starts_with($normalized, $protectedPrefix)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Dokumen ini memerlukan tautan terautentikasi.',
            ], 403);
        }
    }

    if (!Storage::disk('public')->exists($path)) {
        return response()->json([
            'success' => false,
            'message' => 'File tidak ditemukan.',
        ], 404);
    }

    $mimeType = Storage::disk('public')->mimeType($path);
    $file = Storage::disk('public')->get($path);

    // ⚡ Performa: Cache-Control agar mobile tidak mendownload ulang gambar yang sama
    return response($file, 200)
        ->header('Content-Type', $mimeType)
        ->header('X-Content-Type-Options', 'nosniff')
        ->header('Cache-Control', 'public, max-age=604800, stale-while-revalidate=86400');
})->where('path', '.*');

// ==========================================
// 2. PROTECTED ROUTES (Wajib Token + Throttle Anti-Abuse)
// ==========================================
Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {

    // Rute Profil & Autentikasi
    Route::get('/profile', [ProfileController::class, 'apiShow']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/user/profile', [AuthController::class, 'me']);
    Route::put('/user/profile', [AuthController::class, 'updateProfile']);
    Route::post('/user/profile/photo', [AuthController::class, 'updatePhoto']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);


    // Rute Bookings
    Route::get('/user/bookings', [BookingController::class, 'index']);
    // Rute My Courses / Pembelajaran (PRD 8.8 & SPEC Section E)
    Route::get('/my-courses', [MyCourseController::class, 'index']);
    Route::get('/my-courses/{courseId}/content', [MyCourseController::class, 'content']);
    Route::get('/my-courses/{courseId}/attendance', [MyCourseController::class, 'attendance']);
    Route::get('/my-courses/{courseId}/certificate', [MyCourseController::class, 'certificate']);

    // Rute Sertifikat Pengguna
    Route::get('/user/certificates', [CertificateController::class, 'index']);
    Route::get('/certificates', [CertificateController::class, 'index']);

    // Rute Ulasan Kursus
    Route::post('/courses/{courseId}/reviews', [ReviewController::class, 'store']);

    // Rute Notifikasi In-App
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);

    Route::get('/bookings', [BookingController::class, 'index']);
    Route::post('/bookings', [BookingController::class, 'store']);
    Route::get('/bookings/{id}', [BookingController::class, 'show']);
    Route::patch('/bookings/{id}/cancel', [BookingController::class, 'cancel']);

    // Payment Transaction (Throttled ketat untuk mencegah double checkout / race condition)
    Route::post('/bookings/{id}/payment', [PaymentController::class, 'createTransaction'])->middleware('throttle:15,1');
    Route::post('/payment/create-transaction', [PaymentController::class, 'createTransaction'])->middleware('throttle:15,1');
    Route::post('/payment/confirm-dummy', [PaymentController::class, 'confirmDummy'])->middleware('throttle:10,1');

    // Favorites
    Route::get('/favorites', [FavoriteController::class, 'index']);
    Route::post('/favorites/{course}', [FavoriteController::class, 'toggle']);
});