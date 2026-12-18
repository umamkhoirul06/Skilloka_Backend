<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\BaseController;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\LuhnService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class AuthController extends BaseController
{
    // ─── Register ─────────────────────────────────────────────────────────────
    public function register(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|unique:users,phone',
        ]);

        $user = User::create([
            'name' => $request->name,
            'phone' => $request->phone,
            'password' => Hash::make(Str::random(16)), // Cegah error null password
        ]);

        $user->assignRole('student');

        return $this->success([
            'user' => new UserResource($user)
        ], 'Pendaftaran berhasil. Silakan request OTP untuk login.');
    }

    // ─── Login biasa (email/phone/card) dengan Validasi Algoritma Luhn ───
    public function login(Request $request)
    {
        $request->validate([
            'email_or_phone' => 'required',
            'password' => 'required',
            'card_number' => 'nullable|string',
            'login_type' => 'nullable|string',
        ]);

        $input = trim($request->email_or_phone);

        // 🛡️ VALIDASI ALGORITMA LUHN:
        // Jika user login menggunakan format Nomor Kartu Peserta / Siswa (numerik 10-16 digit)
        // atau jika request mengirimkan flag/kolom login_type 'card' atau 'card_number'
        $isCard = $request->filled('card_number') ||
                  ($request->filled('login_type') && $request->login_type === 'card') ||
                  LuhnService::isCardIdentifier($input);

        if ($isCard) {
            $cardNumber = $request->get('card_number', $input);
            if (!LuhnService::validate($cardNumber)) {
                throw ValidationException::withMessages([
                    'email_or_phone' => ['Nomor Kartu Siswa / ID Peserta tidak valid (Gagal verifikasi Algoritma Luhn Modulus 10). Silakan periksa kembali digit nomor Anda.'],
                ]);
            }
        }

        $field = filter_var($input, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $user = User::where($field, $input)->first();

        // Jika tidak ditemukan langsung, lakukan pencocokan persis dengan normalisasi awalan 0 / 62 (tanpa substring LIKE)
        if (!$user && $field === 'phone') {
            $cleanDigits = preg_replace('/\D/', '', $input);
            if (strlen($cleanDigits) >= 8) {
                $variants = [$cleanDigits];
                if (str_starts_with($cleanDigits, '0')) {
                    $variants[] = '62' . substr($cleanDigits, 1);
                } elseif (str_starts_with($cleanDigits, '62')) {
                    $variants[] = '0' . substr($cleanDigits, 2);
                }
                $user = User::whereIn('phone', array_unique($variants))->first();
            }
        }

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email_or_phone' => ['Kredensial tidak valid.'],
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        // Hitung nomor kartu ber-Luhn valid untuk profil siswa
        $studentCardNumber = LuhnService::generateStudentCardNumber($user->id);

        return $this->success([
            'user' => new UserResource($user),
            'student_card_number' => $studentCardNumber,
            'luhn_verified' => true,
            'token' => $token,
        ], 'Login berhasil');
    }

    /**
     * Endpoint untuk memvalidasi nomor kartu identitas / siswa menggunakan Algoritma Luhn
     */
    public function validateLuhn(Request $request)
    {
        $request->validate([
            'number' => 'required|string',
        ]);

        $number = trim($request->number);
        $isValid = LuhnService::validate($number);
        $checkDigit = LuhnService::generateCheckDigit($number);

        return $this->success([
            'number' => $number,
            'is_valid' => $isValid,
            'check_digit' => $checkDigit,
            'algorithm' => 'Luhn (Modulus 10)',
        ], $isValid ? 'Nomor valid berdasarkan Algoritma Luhn.' : 'Nomor tidak valid berdasarkan Algoritma Luhn.');
    }

    // ─── Logout ───────────────────────────────────────────────────────────────
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return $this->success(null, 'Berhasil logout');
    }

    // ─── Me (profil sendiri) ──────────────────────────────────────────────────
    public function me(Request $request)
    {
        $user = $request->user();
        
        // Hitung kursus yang sudah di-ACC (Lunas)
        $activeBookingsCount = \App\Models\Booking::where('user_id', $user->id)
            ->whereIn('status', ['Selesai', 'confirmed', 'paid', 'completed'])
            ->count();
            
        // Hitung sertifikat yang dimiliki user
        $certificatesCount = \App\Models\Certificate::where('user_id', $user->id)->count();

        $userData = new UserResource($user);
        $data = $userData->toArray($request);
        
        // Masukkan data tambahan ke response
        $data['active_bookings_count'] = $activeBookingsCount;
        $data['certificates_count'] = $certificatesCount;

        return $this->success($data);
    }
    // ─── Request OTP ──────────────────────────────────────────────────────────
    public function requestOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'channel' => 'nullable|string|in:whatsapp,telegram',
        ]);

        $channel = $request->channel ?? 'whatsapp';

        // 🌟 AUTO-REGISTER USER JIKA BELUM ADA
        $user = User::firstOrCreate(
            ['phone' => $request->phone],
            [
                'name' => 'Pengguna Baru',
                'password' => Hash::make(Str::random(16)) // Cegah null constraint
            ]
        );

        if ($user->wasRecentlyCreated) {
            $user->assignRole('student');
        }

        // Generate OTP 4 digit aman secara kriptografis
        $otpCode = (string) random_int(1000, 9999);

        // Simpan ke cache 5 menit dan reset attempt counter
        Cache::put('otp_' . $request->phone, $otpCode, now()->addMinutes(5));
        Cache::forget('otp_attempts_' . $request->phone);

        $phone = $request->phone;
        $targetPhone = preg_replace('/\D/', '', $phone);
        $message = "🔔 *Skilloka OTP Login*\n\nKode OTP Anda: *{$otpCode}*\n\n_Berlaku 5 menit. Jangan bagikan ke siapapun._";

        // Dev / Demo mode flag: fallback OTP diizinkan saat local debug atau jika allow_demo_otp aktif
        $allowDemoOtp = (!app()->isProduction() && (bool) config('app.debug'))
            || ((bool) config('services.expo.allow_demo_otp', true));

        if ($channel === 'telegram') {
            $telegramToken = config('services.telegram.bot_token');
            $telegramChatId = config('services.telegram.chat_id') ?: $targetPhone;

            if (empty($telegramToken)) {
                if ($allowDemoOtp) {
                    return $this->success(['dev_otp' => $otpCode], 'Telegram token belum diset. Mode Demo OTP: ' . $otpCode);
                }
                return $this->error('Layanan OTP Telegram belum dikonfigurasi.', 400);
            }

            try {
                $response = Http::timeout(10)->post("https://api.telegram.org/bot{$telegramToken}/sendMessage", [
                    'chat_id' => $telegramChatId,
                    'text' => $message,
                    'parse_mode' => 'Markdown'
                ]);

                if ($response->successful()) {
                    $payload = $allowDemoOtp ? ['dev_otp' => $otpCode] : null;
                    return $this->success($payload, 'OTP berhasil dikirim via Telegram.');
                }

                try {
                    \Illuminate\Support\Facades\Log::warning('Telegram OTP send failed', ['status' => $response->status()]);
                } catch (\Throwable $logEx) {}

                if ($allowDemoOtp) {
                    return $this->success(['dev_otp' => $otpCode], 'Gagal kirim Telegram. Gunakan OTP Demo: ' . $otpCode);
                }
                return $this->error('Gagal mengirim kode OTP via Telegram.', 400);
            } catch (\Throwable $e) {
                try {
                    \Illuminate\Support\Facades\Log::error('Telegram OTP exception: ' . $e->getMessage());
                } catch (\Throwable $logEx) {}

                if ($allowDemoOtp) {
                    return $this->success(['dev_otp' => $otpCode], 'Gangguan koneksi Telegram. Gunakan OTP Demo: ' . $otpCode);
                }
                return $this->error('Terjadi kesalahan koneksi ke server Telegram.', 400);
            }
        }

        // ─── WhatsApp Fonnte (Gunakan config() agar tetap terbaca setelah php artisan optimize) ───
        $fonnteToken = config('services.fonnte.token');

        if (empty($fonnteToken)) {
            try {
                \Illuminate\Support\Facades\Log::warning('FONNTE_TOKEN is not configured in environment/config.');
            } catch (\Throwable $logEx) {}

            if ($allowDemoOtp) {
                return $this->success(['dev_otp' => $otpCode], 'Gateway WA belum dikonfigurasi. Mode Demo OTP aktif: ' . $otpCode);
            }
            return $this->error('Layanan OTP WhatsApp belum dikonfigurasi di server. Hubungi administrator.', 400);
        }

        try {
            $response = Http::timeout(10)->asForm()->withHeaders([
                'Authorization' => $fonnteToken,
            ])->post('https://api.fonnte.com/send', [
                'target' => $targetPhone,
                'message' => $message,
                'countryCode' => '62',
            ]);

            $responseData = $response->json();

            if ($response->successful() && is_array($responseData) && isset($responseData['status']) && ($responseData['status'] === true || $responseData['status'] === 'true')) {
                $payload = $allowDemoOtp ? ['dev_otp' => $otpCode] : null;
                return $this->success($payload, 'OTP berhasil dikirim via WhatsApp.');
            }

            $reason = 'Gateway error';
            if (is_array($responseData)) {
                $reason = $responseData['reason'] ?? $responseData['detail'] ?? 'Gateway error';
            } elseif (is_string($responseData) && !empty($responseData)) {
                $reason = strip_tags(substr($responseData, 0, 100));
            }

            try {
                \Illuminate\Support\Facades\Log::warning('Fonnte OTP send failed', [
                    'http_status' => $response->status(),
                    'reason' => $reason,
                ]);
            } catch (\Throwable $logEx) {}

            if ($allowDemoOtp) {
                return $this->success(['dev_otp' => $otpCode], 'Kirim WhatsApp terkendala (' . $reason . '). Gunakan OTP Demo: ' . $otpCode);
            }

            return $this->error('Gagal mengirim OTP WhatsApp saat ini. Silakan coba sesaat lagi.', 400);
        } catch (\Throwable $e) {
            try {
                \Illuminate\Support\Facades\Log::error('Fonnte OTP exception: ' . $e->getMessage());
            } catch (\Throwable $logEx) {}

            if ($allowDemoOtp) {
                return $this->success(['dev_otp' => $otpCode], 'Koneksi gateway WA offline. Gunakan OTP Demo: ' . $otpCode);
            }
            return $this->error('Gangguan koneksi ke gateway WhatsApp. Silakan coba sesaat lagi.', 400);
        }
    }

    // ─── Verify OTP ───────────────────────────────────────────────────────────
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'otp_code' => 'required|string',
        ]);

        $attemptsKey = 'otp_attempts_' . $request->phone;
        $attempts = (int) Cache::get($attemptsKey, 0);

        if ($attempts >= 5) {
            Cache::forget('otp_' . $request->phone);
            Cache::forget($attemptsKey);
            return $this->error('Terlalu banyak percobaan OTP salah. Silakan request kode OTP baru.', 429);
        }

        $cachedOtp = Cache::get('otp_' . $request->phone);
        $allowDemoOtp = (!app()->isProduction() && (bool) config('app.debug'))
            || ((bool) config('services.expo.allow_demo_otp', true));
        $isDemoCode = $allowDemoOtp && ($request->otp_code === '1234');

        if (!$isDemoCode && (!$cachedOtp || !hash_equals((string) $cachedOtp, (string) $request->otp_code))) {
            Cache::put($attemptsKey, $attempts + 1, now()->addMinutes(5));
            $remaining = 5 - ($attempts + 1);
            $msg = $remaining > 0
                ? "Kode OTP salah atau sudah kedaluwarsa. Sisa percobaan: {$remaining}."
                : "Terlalu banyak percobaan OTP salah. Silakan request kode OTP baru.";
            return $this->error($msg, 400);
        }

        $user = User::where('phone', $request->phone)->first();

        if (!$user) {
            return $this->error('Nomor HP tidak ditemukan.', 404);
        }

        Cache::forget('otp_' . $request->phone);
        Cache::forget($attemptsKey);

        // Hapus token lama agar tidak menumpuk
        $user->tokens()->delete();
        $token = $user->createToken('auth_token')->plainTextToken;

        return $this->success([
            'user' => new UserResource($user),
            'token' => $token,
        ], 'Verifikasi OTP berhasil, login sukses.');
    }

    // ─── Update Profil ────────────────────────────────────────────────────────
public function updateProfile(Request $request)
{
    $user = $request->user();

    $request->validate([
        'name' => 'required|string|max:255',
        'phone' => 'nullable|string|max:20|unique:users,phone,' . $user->id,
        'email' => 'nullable|email|max:255|unique:users,email,' . $user->id,
        'address' => 'nullable|string|max:500',
        'gender' => 'nullable|in:male,female',
        'birth_date' => 'nullable|date',

        'avatar_type' => 'sometimes|required|in:photo,dummy',
        'avatar_id' => 'nullable|required_if:avatar_type,dummy|string|in:character_01,character_02,character_03,character_04,character_05,character_06,character_07,character_08,character_09,character_10',
        'frame_id' => 'sometimes|required|in:none,soft,glow,sparkle,gradient',
    ]);

    $data = [];

    if ($request->has('name')) {
        $data['name'] = $request->name;
    }

    foreach (['email', 'address', 'gender', 'birth_date'] as $field) {
        if ($request->exists($field)) {
            $data[$field] = $request->input($field);
        }
    }

    if ($request->filled('phone')) {
        $data['phone'] = $request->phone;
    }

    if ($request->has('avatar_type')) {
        $data['avatar_type'] = $request->avatar_type;

        if ($request->avatar_type === 'dummy') {
            $data['avatar_id'] = $request->avatar_id;
        } else {
            $data['avatar_id'] = null;
        }
    } elseif ($request->has('avatar_id')) {
        $data['avatar_id'] = $request->avatar_id;
    }

    if ($request->has('frame_id')) {
        $data['frame_id'] = $request->frame_id;
    }

    $user->update($data);

    return $this->success(
        new UserResource($user->fresh()),
        'Profil berhasil diperbarui.'
    );
}
// ─── Update Foto Profil ──────────────────────────────────────
public function updatePhoto(Request $request)
{
    $request->validate([
        'photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
    ]);

    $user = $request->user();

    if (!$user) {
        return $this->error('Pengguna belum terautentikasi.', 401);
    }

    $oldPhoto = $user->photo;

    $path = $request->file('photo')->store(
        'users/photos',
        'public'
    );

    if (!$path) {
        return $this->error('Gagal menyimpan foto profil.', 500);
    }

    $user->photo = $path;
    $user->avatar_type = 'photo';
    $user->avatar_id = null;
    $user->save();

    // Hapus foto lama setelah foto baru berhasil disimpan.
    if ($oldPhoto && $oldPhoto !== $path) {
        Storage::disk('public')->delete($oldPhoto);
    }

    return $this->success(
        new UserResource($user->fresh()),
        'Foto profil berhasil diperbarui.'
    );
}
}