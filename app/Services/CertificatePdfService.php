<?php

namespace App\Services;

use App\Models\Certificate;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CertificatePdfService
{
    /**
     * Generate and store an official PDF certificate on private local disk.
     */
    public static function generateAndStore(Certificate $certificate): string
    {
        $certificate->loadMissing(['course.lpk', 'user', 'booking']);

        $slug = Str::slug($certificate->number ?: $certificate->id);
        $path = 'private_certificates/' . $slug . '.pdf';

        $pdf = Pdf::loadView('pdf.certificate', compact('certificate'))
            ->setPaper('a4', 'landscape');

        Storage::disk('local')->put($path, $pdf->output());

        if ($certificate->file_url !== $path) {
            $certificate->forceFill(['file_url' => $path])->save();
        }

        return $path;
    }

    /**
     * Resolve an existing certificate file path or generate the PDF on demand.
     * Returns [disk, path].
     */
    public static function resolveOrGenerate(Certificate $certificate): array
    {
        $path = $certificate->file_url;

        if (!empty($path) && !str_contains($path, '..') && !str_contains($path, "\0")) {
            if (Storage::disk('local')->exists($path)) {
                return [Storage::disk('local'), $path];
            }
            if (Storage::disk('public')->exists($path)) {
                return [Storage::disk('public'), $path];
            }
        }

        $generatedPath = self::generateAndStore($certificate);

        return [Storage::disk('local'), $generatedPath];
    }
}
