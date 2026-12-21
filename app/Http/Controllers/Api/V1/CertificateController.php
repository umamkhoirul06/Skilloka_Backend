<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\BaseController;
use App\Models\Certificate;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class CertificateController extends BaseController
{
    /**
     * GET /api/user/certificates (alias: /api/certificates)
     * Daftar seluruh sertifikat milik pengguna yang sedang login.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $certificates = Certificate::with(['course.lpk'])
            ->where('user_id', $user->id)
            ->orderByDesc('issue_date')
            ->orderByDesc('created_at')
            ->get();

        $formatted = $certificates->map(function (Certificate $certificate) {
            return self::format($certificate);
        })->values();

        return $this->success($formatted, 'Daftar sertifikat berhasil dimuat.');
    }

    /**
     * Format satu objek sertifikat secara konsisten untuk mobile app.
     */
    public static function format(Certificate $certificate): array
    {
        $certificate->loadMissing(['course.lpk']);

        $course = $certificate->course;
        $lpk = $course?->lpk;

        $isExpired = $certificate->expiry_date
            ? Carbon::parse($certificate->expiry_date)->endOfDay()->isPast()
            : false;

        $signedPdfUrl = url(URL::temporarySignedRoute(
            'api.private.media',
            now()->addMinutes(120),
            [
                'type' => 'certificate',
                'id' => $certificate->id,
            ],
            false
        ));

        $issueIso = $certificate->issue_date
            ? Carbon::parse($certificate->issue_date)->toDateString()
            : null;
        $issueDisplay = $certificate->issue_date
            ? Carbon::parse($certificate->issue_date)->translatedFormat('d M Y')
            : '-';
        $expiryIso = $certificate->expiry_date
            ? Carbon::parse($certificate->expiry_date)->toDateString()
            : null;

        return [
            'id' => $certificate->id,
            'course_id' => $certificate->course_id,
            'booking_id' => $certificate->booking_id,
            'title' => $course?->title ?? 'Kursus Pelatihan',
            'course_name' => $course?->title ?? 'Kursus Pelatihan',
            'lpk_name' => $lpk?->name ?? 'LPK Mitra Skilloka',
            'lpk' => [
                'id' => $lpk?->id,
                'name' => $lpk?->name ?? 'LPK Mitra Skilloka',
                'logo' => $lpk?->logo_url,
            ],
            'number' => $certificate->number,
            'certificate_number' => $certificate->number,
            'certificate_no' => $certificate->number,
            'issue_date' => $issueIso,
            'issued_at' => $issueIso ?? $issueDisplay,
            'issued_at_label' => $issueDisplay,
            'expiry_date' => $expiryIso,
            'status' => $isExpired ? 'expired' : 'active',
            'file_url' => $signedPdfUrl,
            'download_url' => $signedPdfUrl,
            'url' => $signedPdfUrl,
            'created_at' => $certificate->created_at?->toIso8601String(),
        ];
    }
}
