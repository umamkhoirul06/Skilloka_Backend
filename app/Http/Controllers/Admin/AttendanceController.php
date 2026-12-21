<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Booking;
use App\Models\Attendance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $selectedCourseId = $request->query('course_id');

        $courses = Course::where('tenant_id', $user->tenant_id)
            ->withCount(['bookings' => function ($q) {
                $q->whereIn('status', ['paid', 'confirmed', 'ongoing', 'completed', 'Selesai']);
            }])
            ->withCount('attendances')
            ->latest()
            ->get();

        $courseIds = $courses->pluck('id');

        $attendancesQuery = Attendance::whereIn('course_id', $courseIds)
            ->with(['course', 'user', 'booking'])
            ->latest('session_date')
            ->latest('created_at');

        if ($selectedCourseId && $courseIds->contains($selectedCourseId)) {
            $attendancesQuery->where('course_id', $selectedCourseId);
            $activeCourse = $courses->firstWhere('id', $selectedCourseId);
        } else {
            $selectedCourseId = null;
            $activeCourse = null;
        }

        $recentAttendances = $attendancesQuery->paginate(15)->withQueryString();

        // Rekap statistik kehadiran untuk kursus yang dipilih / seluruh kursus
        $statsQuery = Attendance::whereIn('course_id', $courseIds);
        if ($selectedCourseId) {
            $statsQuery->where('course_id', $selectedCourseId);
        }
        $stats = [
            'total'   => (clone $statsQuery)->count(),
            'present' => (clone $statsQuery)->where('status', 'present')->count(),
            'sick'    => (clone $statsQuery)->where('status', 'sick')->count(),
            'excused' => (clone $statsQuery)->where('status', 'excused')->count(),
            'absent'  => (clone $statsQuery)->where('status', 'absent')->count(),
        ];

        return view('admin.attendance.index', compact(
            'courses',
            'recentAttendances',
            'selectedCourseId',
            'activeCourse',
            'stats'
        ));
    }

    public function session(Request $request)
    {
        $user = Auth::user();
        $courses = Course::where('tenant_id', $user->tenant_id)->get();

        $selectedCourseId = $request->query('course_id', $courses->first()->id ?? null);
        $course = $selectedCourseId ? Course::with('schedules')->where('tenant_id', $user->tenant_id)->findOrFail($selectedCourseId) : null;

        $rawDate = $request->query('session_date', date('Y-m-d'));
        try {
            $sessionDate = Carbon::parse($rawDate)->format('Y-m-d');
        } catch (\Throwable $e) {
            $sessionDate = date('Y-m-d');
        }
        $sessionName = trim((string) $request->query('session_name', 'Pertemuan 1')) ?: 'Pertemuan 1';
        $scheduleId = $request->query('schedule_id', ($course && $course->schedules->count() > 0) ? $course->schedules->first()->id : null);

        $students = [];
        $existingSessions = collect();
        if ($course) {
            $existingSessions = Attendance::where('course_id', $course->id)
                ->select('session_date', 'session_name')
                ->distinct()
                ->orderBy('session_date', 'asc')
                ->orderBy('session_name', 'asc')
                ->get()
                ->map(fn ($row) => [
                    'session_date' => Carbon::parse($row->session_date)->format('Y-m-d'),
                    'date_label'   => Carbon::parse($row->session_date)->translatedFormat('d M Y'),
                    'session_name' => $row->session_name,
                ]);

            $bookings = Booking::with('user')
                ->where('course_id', $course->id)
                ->whereIn('status', ['paid', 'confirmed', 'ongoing', 'completed', 'Selesai'])
                ->latest()
                ->get()
                ->unique('user_id');

            // Fetch existing attendance for this session if exists
            $existingRecords = Attendance::where('course_id', $course->id)
                ->where('session_name', $sessionName)
                ->whereDate('session_date', $sessionDate)
                ->get()
                ->keyBy('booking_id');

            foreach ($bookings as $b) {
                $status = 'present';
                $notes = '';
                if ($existingRecords->has($b->id)) {
                    $status = $existingRecords->get($b->id)->status;
                    $notes = $existingRecords->get($b->id)->notes;
                }

                $students[] = [
                    'booking' => $b,
                    'user'    => $b->user,
                    'status'  => $status,
                    'notes'   => $notes,
                ];
            }
        }

        return view('admin.attendance.session', compact(
            'courses',
            'course',
            'students',
            'sessionDate',
            'sessionName',
            'scheduleId',
            'existingSessions'
        ));
    }

    public function store(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'course_id'           => 'required|uuid|exists:courses,id',
            'session_date'        => 'required|date',
            'session_name'        => 'required|string|max:100',
            'schedule_id'         => 'nullable|uuid',
            'attendance'          => 'required|array',
            'attendance.*.status' => 'required|in:present,sick,excused,absent',
            'attendance.*.notes'  => 'nullable|string|max:500',
        ]);

        $course = Course::where('id', $request->course_id)
            ->where('tenant_id', $user->tenant_id)
            ->firstOrFail();

        $normalizedDate = Carbon::parse($request->session_date)->format('Y-m-d');
        $normalizedSessionName = trim((string) $request->session_name);

        if ($normalizedSessionName === '') {
            return back()->withInput()->withErrors(['session_name' => 'Nama sesi pertemuan wajib diisi.']);
        }

        DB::beginTransaction();
        try {
            foreach ($request->attendance as $bookingId => $item) {
                $booking = Booking::where('id', $bookingId)
                    ->where('course_id', $course->id)
                    ->where('tenant_id', $user->tenant_id)
                    ->firstOrFail();

                Attendance::updateOrCreate(
                    [
                        'booking_id'   => $booking->id,
                        'session_name' => $normalizedSessionName,
                        'session_date' => $normalizedDate,
                    ],
                    [
                        'course_id'    => $course->id,
                        'schedule_id'  => $request->schedule_id,
                        'user_id'      => $booking->user_id,
                        'status'       => $item['status'] ?? 'present',
                        'notes'        => $item['notes'] ?? null,
                    ]
                );
            }

            DB::commit();

            return redirect()
                ->route('admin.attendance.session', [
                    'course_id'    => $course->id,
                    'session_name' => $normalizedSessionName,
                    'session_date' => $normalizedDate,
                    'schedule_id'  => $request->schedule_id,
                ])
                ->with('success', 'Presensi sesi "' . $normalizedSessionName . '" (' . Carbon::parse($normalizedDate)->translatedFormat('d M Y') . ') berhasil disimpan.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Illuminate\Support\Facades\Log::error('Gagal menyimpan presensi', ['error' => $e->getMessage()]);
            return back()->withErrors(['error' => 'Gagal menyimpan absensi. Pastikan data peserta valid.']);
        }
    }

    public function recap($courseId)
    {
        $user = Auth::user();
        $course = Course::where('tenant_id', $user->tenant_id)->findOrFail($courseId);

        $bookings = Booking::with('user')
            ->where('course_id', $course->id)
            ->whereIn('status', ['paid', 'confirmed', 'ongoing', 'completed', 'Selesai'])
            ->get();

        $attendancesByBooking = Attendance::whereIn('booking_id', $bookings->pluck('id'))
            ->get()
            ->groupBy('booking_id');

        $recap = [];
        foreach ($bookings as $b) {
            $attendances = $attendancesByBooking->get($b->id, collect());
            $total = $attendances->count();
            $present = $attendances->where('status', 'present')->count();
            $sick = $attendances->where('status', 'sick')->count();
            $excused = $attendances->where('status', 'excused')->count();
            $absent = $attendances->where('status', 'absent')->count();

            $percentage = $total > 0 ? round(($present / $total) * 100) : 0;

            $recap[] = [
                'booking'    => $b,
                'user'       => $b->user,
                'total'      => $total,
                'present'    => $present,
                'sick'       => $sick,
                'excused'    => $excused,
                'absent'     => $absent,
                'percentage' => $percentage,
            ];
        }

        return view('admin.attendance.recap', compact('course', 'recap'));
    }
}
