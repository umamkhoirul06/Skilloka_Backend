<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Notification;


class PaymentController extends Controller
{
    public function __construct()
    {
        $serverKey = config('services.midtrans.server_key') ?: config('midtrans.server_key');
        Config::$serverKey = $serverKey;
        Config::$isProduction = filter_var(
            config('services.midtrans.is_production', config('midtrans.is_production', false)),
            FILTER_VALIDATE_BOOLEAN
        );
        Config::$isSanitized = true;
        Config::$is3ds = true;
    }

    /**
     * Membuat transaksi Midtrans untuk booking milik pengguna login.
     */
    public function createTransaction(Request $request, $id = null)
    {
        $targetId = $id ?? $request->input('order_id') ?? $request->input('booking_id');

        if (!$targetId) {
            return response()->json([
                'status' => 'error',
                'message' => 'Parameter order_id atau booking_id wajib diisi.',
            ], 422);
        }

        try {
            $booking = Booking::with('schedule')
                ->where('id', $targetId)
                ->where('user_id', $request->user()->id)
                ->first();

            if (!$booking) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Data booking tidak ditemukan.',
                ], 404);
            }

            if ($booking->status === 'Selesai') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Booking ini sudah diselesaikan.',
                ], 422);
            }

            $existingPayment = Payment::where('booking_id', $booking->id)
                ->where('status', 'success')
                ->exists();

            if ($existingPayment) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Booking ini sudah dibayar.',
                ], 422);
            }

            $isProd = Config::$isProduction;
            $buildRedirectUrl = fn (string $token) => $isProd
                ? "https://app.midtrans.com/snap/v2/vtweb/{$token}"
                : "https://app.sandbox.midtrans.com/snap/v2/vtweb/{$token}";

            if (!empty($booking->snap_token)) {
                return response()->json([
                    'status' => 'success',
                    'snap_token' => $booking->snap_token,
                    'redirect_url' => $buildRedirectUrl($booking->snap_token),
                    'order_id' => $booking->code ?? $booking->id,
                    'amount' => (float) $booking->total_price,
                ]);
            }

            $grossAmount = (int) round((float) $booking->total_price);
            if ($grossAmount <= 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Nominal pembayaran tidak valid.',
                ], 422);
            }

            if (empty(Config::$serverKey)) {
                Log::error('MIDTRANS_SERVER_KEY belum dikonfigurasi.');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Layanan pembayaran belum siap saat ini. Silakan hubungi admin.',
                ], 503);
            }

            $orderId = 'SKL-' . str_replace('-', '', $booking->id) . '-' . strtoupper(Str::random(8));

            $customerDetails = [
                'first_name' => $request->user()->name ?: 'Peserta Skilloka',
            ];
            if (!empty($request->user()->email)) {
                $customerDetails['email'] = $request->user()->email;
            }
            if (!empty($request->user()->phone)) {
                $customerDetails['phone'] = $request->user()->phone;
            }

            $params = [
                'transaction_details' => [
                    'order_id' => $orderId,
                    'gross_amount' => $grossAmount,
                ],
                'customer_details' => $customerDetails,
            ];

            $snapToken = Snap::getSnapToken($params);

            $booking->update([
                'snap_token' => $snapToken,
            ]);

            return response()->json([
                'status' => 'success',
                'snap_token' => $snapToken,
                'redirect_url' => $buildRedirectUrl($snapToken),
                'order_id' => $orderId,
                'amount' => (float) $booking->total_price,
            ]);
        } catch (\Throwable $e) {
            Log::error('Gagal membuat transaksi Midtrans', [
                'booking_id' => $targetId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Transaksi belum dapat dibuat saat ini. Silakan coba beberapa saat lagi.',
            ], 500);
        }
    }

    /**
     * Pembayaran simulasi untuk presentasi Demo / Expo.
     * Di production hanya aktif jika ALLOW_DEMO_PAYMENT=true di konfigurasi server
     * (dan memvalidasi EXPO_DEMO_SECRET jika dikonfigurasi).
     */
    public function confirmDummy(Request $request)
    {
        $allowDemoInProd = (bool) config('services.expo.allow_demo_payment', false);
        $demoSecret = (string) config('services.expo.demo_secret', '');

        if (app()->isProduction()) {
            if (!$allowDemoInProd) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Fitur pembayaran simulasi dinonaktifkan di environment production.',
                ], 403);
            }

            if ($demoSecret !== '') {
                $providedSecret = (string) $request->header('X-Expo-Demo-Secret', '');
                if (!hash_equals($demoSecret, $providedSecret)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Akses mode demo ditolak (Demo secret tidak valid).',
                    ], 403);
                }
            }
        }

        $validated = $request->validate([
            'booking_id' => ['required', 'string', 'exists:bookings,id'],
            'method' => ['required', 'string', 'max:50'],
        ]);

        $user = $request->user();

        try {
            $payment = DB::transaction(function () use ($validated, $user) {
                $booking = Booking::where('id', $validated['booking_id'])
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $alreadyPaid = in_array(strtolower((string) $booking->status), ['selesai', 'confirmed', 'paid'], true)
                    || Payment::where('booking_id', $booking->id)->where('status', 'success')->exists();

                if ($alreadyPaid) {
                    abort(422, 'Booking ini sudah lunas atau diselesaikan sebelumnya.');
                }

                $qrPath = 'private_qrs/booking_' . $booking->id . '.png';
                $qrData = "SKILLOKA-PAYMENT-ID:" . $booking->id;
                try {
                    \Illuminate\Support\Facades\Storage::disk('local')->put(
                        $qrPath,
                        \SimpleSoftwareIO\QrCode\Facades\QrCode::format('png')->size(300)->generate($qrData)
                    );
                } catch (\Throwable $qrEx) {
                    Log::warning('Gagal generate QR Code demo payment', ['error' => $qrEx->getMessage()]);
                }

                $payment = Payment::updateOrCreate(
                    ['booking_id' => $booking->id],
                    [
                        'user_id' => $booking->user_id,
                        'tenant_id' => $booking->tenant_id,
                        'method' => $validated['method'],
                        'provider' => 'Skilloka Demo / Simulasi Expo',
                        'external_id' => 'DEMO-' . Str::uuid(),
                        'amount' => $booking->total_price,
                        'status' => 'success',
                        'paid_at' => now(),
                        'notes' => 'Pembayaran simulasi sukses untuk demo / expo.',
                    ]
                );

                $booking->update([
                    'status' => 'confirmed',
                    'payment_method' => $validated['method'],
                    'status_belajar' => 'sedang_belajar',
                    'qr_code_url' => $qrPath,
                ]);

                Log::info('Expo demo payment executed', [
                    'user_id' => $user->id,
                    'booking_id' => $booking->id,
                ]);

                return $payment;
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Pembayaran simulasi demo berhasil.',
                'payment' => $payment,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Booking tidak ditemukan atau bukan milik akun ini.',
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('Pembayaran dummy gagal', [
                'booking_id' => $validated['booking_id'],
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Pembayaran gagal diproses.',
            ], 500);
        }
    }

    /**
     * Webhook Midtrans.
     * Memastikan signature sebelum memperbarui pembayaran.
     */
    public function webhook(Request $request)
    {
        $payload = $request->all();

        $orderId = $payload['order_id'] ?? '';
        $statusCode = $payload['status_code'] ?? '';
        $grossAmount = $payload['gross_amount'] ?? '';
        $signatureKey = $payload['signature_key'] ?? '';

        if (empty(Config::$serverKey)) {
            Log::error('MIDTRANS_SERVER_KEY belum dikonfigurasi saat menerima webhook.');
            return response()->json(['message' => 'Webhook unavailable'], 503);
        }

        $expectedSignature = hash(
            'sha512',
            $orderId . $statusCode . $grossAmount . Config::$serverKey
        );

        if (
            $signatureKey === '' ||
            ! hash_equals($expectedSignature, $signatureKey)
        ) {
            Log::warning('Signature webhook Midtrans tidak valid.');
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        try {
            $bookingId = str_starts_with($orderId, 'SKL-')
    ? substr($orderId, 4, 32)
    : $orderId;

if (strlen($bookingId) === 32) {
    $bookingId = substr($bookingId, 0, 8) . '-' .
        substr($bookingId, 8, 4) . '-' .
        substr($bookingId, 12, 4) . '-' .
        substr($bookingId, 16, 4) . '-' .
        substr($bookingId, 20, 12);
}

$booking = Booking::where('id', $bookingId)->firstOrFail();

            $transactionStatus = $payload['transaction_status'] ?? '';
            $fraudStatus = $payload['fraud_status'] ?? '';

            if (
                $transactionStatus === 'settlement' ||
                (
                    $transactionStatus === 'capture' &&
                    $fraudStatus === 'accept'
                )
            ) {
                DB::transaction(function () use ($booking, $payload) {
                    $lockedBooking = Booking::where('id', $booking->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    Payment::updateOrCreate(
                        ['booking_id' => $lockedBooking->id],
                        [
                            'user_id' => $lockedBooking->user_id,
                            'tenant_id' => $lockedBooking->tenant_id,
                            'method' => $payload['payment_type'] ?? 'midtrans',
                            'provider' => 'Midtrans',
                            'external_id' => $payload['transaction_id'] ?? $payload['order_id'],
                            'amount' => $lockedBooking->total_price,
                            'status' => 'success',
                            'paid_at' => now(),
                            'notes' => 'Pembayaran dikonfirmasi oleh webhook Midtrans.',
                        ]
                    );

                    $lockedBooking->update([
                        'status' => 'Selesai',
                        'status_belajar' => 'sedang_belajar',
                    ]);
                });
            } elseif (in_array($transactionStatus, ['deny', 'cancel', 'expire'], true)) {
                Payment::where('booking_id', $booking->id)
                    ->where('status', '!=', 'success')
                    ->update(['status' => 'failed']);
            }

            return response()->json(['message' => 'Webhook diterima']);
        } catch (\Throwable $e) {
            Log::error('Pemrosesan webhook Midtrans gagal', [
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Webhook gagal diproses'], 500);
        }
    }
}
