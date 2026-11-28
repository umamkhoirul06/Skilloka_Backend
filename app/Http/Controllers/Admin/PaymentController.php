<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    /**
     * Verifikasi kepemilikan tenant terhadap record Payment agar tidak terjadi IDOR lintas-LPK.
     */
    private function authorizeTenantPayment(Payment $payment): void
    {
        $user = auth()->user();
        if (!$user) {
            abort(403);
        }

        if ($user->hasRole('super_admin')) {
            return;
        }

        $payment->loadMissing(['booking.course']);

        $ownerTenantId = $payment->tenant_id
            ?? $payment->booking?->tenant_id
            ?? $payment->booking?->course?->tenant_id;

        $ownerLpkId = $payment->booking?->lpk_id
            ?? $payment->booking?->course?->lpk_id;

        $tenantMatches = $user->tenant_id && $ownerTenantId && ($ownerTenantId === $user->tenant_id);
        $lpkMatches = $user->lpk_id && $ownerLpkId && ($ownerLpkId === $user->lpk_id);

        if (!$tenantMatches && !$lpkMatches) {
            abort(403, 'Anda tidak memiliki izin untuk mengakses pembayaran milik LPK lain.');
        }
    }

    // ── 0. List Payments ─────────────────────────────────────────
    public function index(Request $request)
    {
        $tenantId = auth()->user()->tenant_id ?? null;
        $lpkId = auth()->user()->lpk_id ?? null;

        $payments = Payment::with(['booking.user', 'booking.course'])
            ->when($tenantId || $lpkId, function ($q) use ($tenantId, $lpkId) {
                $q->whereHas('booking', function ($bq) use ($tenantId, $lpkId) {
                    if ($tenantId) {
                        $bq->where('tenant_id', $tenantId);
                    } elseif ($lpkId) {
                        $bq->where('lpk_id', $lpkId);
                    }
                });
            })
            ->latest()
            ->paginate(15);

        return view('admin.payments.index', compact('payments'));
    }

    public function show(Payment $payment)
    {
        $this->authorizeTenantPayment($payment);
        $payment->load(['booking.user', 'booking.course', 'booking.schedule']);
        return view('admin.payments.show', compact('payment'));
    }

    // ── 1. Update Status Manual oleh Admin ──────────────────────
    public function updateStatus(Request $request, Payment $payment)
    {
        $this->authorizeTenantPayment($payment);

        $request->validate([
            'status' => 'required|string|in:pending,paid,lunas,success,failed',
        ]);

        // Mapping agar aman dari Error Constraint Violation
        // DB Payments cuma terima: 'pending', 'success', 'failed'
        $finalStatus = in_array(strtolower($request->status), ['paid', 'lunas', 'success'], true)
            ? 'success'
            : strtolower($request->status);

        try {
            DB::beginTransaction();

            $payment->update([
                'status' => $finalStatus,
                'paid_at' => $finalStatus === 'success' ? ($payment->paid_at ?? now()) : $payment->paid_at,
                'verified_by' => auth()->id(),
                'verified_at' => $finalStatus === 'success' ? now() : $payment->verified_at,
            ]);

            // Jika pembayaran sukses, booking otomatis dianggap Lunas/Selesai
            if ($finalStatus === 'success' && $payment->booking) {
                $payment->booking->update([
                    'status' => 'Selesai',
                    'status_belajar' => $payment->booking->status_belajar ?? 'sedang_belajar',
                ]);
            }

            DB::commit();
            return back()->with('success', 'Status pembayaran berhasil diperbarui!');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin update payment status gagal', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
            return back()->with('error', 'Gagal memperbarui status pembayaran. Silakan coba lagi.');
        }
    }
}