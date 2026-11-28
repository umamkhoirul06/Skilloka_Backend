<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Booking;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
class StudentController extends Controller
{
    /**
     * LIST STUDENT
     * Hanya menampilkan siswa yang memiliki booking
     * dengan pembayaran berstatus success pada LPK terkait.
     */
    public function index()
    {
        $tenantId = Auth::user()->tenant_id;

        $students = User::students()
            ->whereHas('bookings', function ($q) use ($tenantId) {
                $q->where('tenant_id', $tenantId)
                    ->where(function ($sub) {
                        $sub->whereHas('payment', function ($paymentQuery) {
                            $paymentQuery->where('status', 'success');
                        })->orWhereIn('status', ['paid', 'confirmed', 'ongoing', 'completed', 'Selesai']);
                    });
            })
            ->withCount([
                'bookings' => function ($q) use ($tenantId) {
                    $q->where('tenant_id', $tenantId)
                        ->where(function ($sub) {
                            $sub->whereHas('payment', function ($paymentQuery) {
                                $paymentQuery->where('status', 'success');
                            })->orWhereIn('status', ['paid', 'confirmed', 'ongoing', 'completed', 'Selesai']);
                        });
                }
            ])
            ->latest()
            ->paginate(10);

        return view('admin.students.index', compact('students'));
    }

    /**
     * Verifikasi hak akses multi-tenancy terhadap siswa
     */
    private function verifyStudentAccess(User $student): void
    {
        $tenantId = Auth::user()->tenant_id;

        $hasPaidBooking = $student->bookings()
            ->where('tenant_id', $tenantId)
            ->where(function ($sub) {
                $sub->whereHas('payment', function ($q) {
                    $q->where('status', 'success');
                })->orWhereIn('status', ['paid', 'confirmed', 'ongoing', 'completed', 'Selesai']);
            })
            ->exists();

        if (!$hasPaidBooking) {
            abort(403, 'Siswa tidak ditemukan atau Anda tidak memiliki akses ke data siswa ini.');
        }
    }

    /**
     * DETAIL STUDENT
     * Hanya dapat diakses jika siswa memiliki booking
     * yang sudah dibayar pada LPK terkait.
     */
    public function show(User $student)
    {
        $this->verifyStudentAccess($student);

        $tenantId = Auth::user()->tenant_id;

        $student->load([
            'bookings' => function ($q) use ($tenantId) {
                $q->where('tenant_id', $tenantId)
                    ->where(function ($sub) {
                        $sub->whereHas('payment', function ($paymentQuery) {
                            $paymentQuery->where('status', 'success');
                        })->orWhereIn('status', ['paid', 'confirmed', 'ongoing', 'completed', 'Selesai']);
                    })
                    ->latest();
            }
        ]);

        return view('admin.students.show', compact('student'));
    }

    /**
     * FORM EDIT STUDENT
     */
    public function edit(User $student)
    {
        $this->verifyStudentAccess($student);

        return view('admin.students.edit', compact('student'));
    }

    /**
     * UPDATE STUDENT
     * Admin LPK hanya dapat memperbarui nama tampilan siswa (bukan email/password global).
     */
    public function update(Request $request, User $student)
    {
        $this->verifyStudentAccess($student);

        $user = Auth::user();

        if ($user->hasRole('super_admin')) {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|email|unique:users,email,' . $student->id,
                'phone' => 'nullable|string|max:20|unique:users,phone,' . $student->id,
            ]);

            if ($request->filled('password')) {
                $request->validate([
                    'password' => 'required|string|min:8|confirmed',
                ]);
                $validated['password'] = Hash::make($request->password);
            }
        } else {
            // Admin LPK tidak diizinkan mengubah email, nomor login, atau password akun global siswa
            $validated = $request->validate([
                'name' => 'required|string|max:255',
            ]);
        }

        $student->update($validated);

        return redirect()
            ->route('admin.students.show', $student)
            ->with('success', 'Data siswa berhasil diperbarui.');
    }

    /**
     * UPDATE STATUS BELAJAR
     */
    public function updateStatusBelajar(Request $request, $bookingId)
    {
        $request->validate([
            'status_belajar' => 'required|in:sedang_belajar,lulus,magang',
        ]);

        $booking = Booking::where('id', $bookingId)
            ->where('tenant_id', Auth::user()->tenant_id)
            ->whereHas('payment', function ($q) {
                $q->where('status', 'success');
            })
            ->firstOrFail();

        $booking->update([
            'status_belajar' => $request->status_belajar,
        ]);

        return back()->with(
            'success',
            'Status belajar siswa berhasil diperbarui!'
        );
    }

    /**
     * DELETE STUDENT
     * Penghapusan akun global siswa dibatasi hanya untuk Super Admin.
     */
    public function destroy(User $student)
    {
        if (!Auth::user()->hasRole('super_admin')) {
            abort(403, 'Admin LPK tidak diizinkan menghapus akun global siswa.');
        }

        $student->delete();

        return redirect()
            ->route('admin.students.index')
            ->with('success', 'Data siswa berhasil dihapus.');
    }
}