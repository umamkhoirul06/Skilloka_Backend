<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Course;
use App\Models\CourseContent;
use App\Services\NotificationDispatcher;
use Illuminate\Support\Facades\Storage;

class ContentController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $courses = Course::where('tenant_id', $user->tenant_id)->latest()->get();

        $query = CourseContent::whereIn('course_id', $courses->pluck('id'))
            ->with('course');

        if ($request->filled('course_id')) {
            $query->where('course_id', $request->course_id);
        }

        $contents = $query->orderBy('order_index', 'asc')
            ->latest('updated_at')
            ->paginate(15)
            ->withQueryString();

        return view('admin.contents.index', compact('contents', 'courses'));
    }

    public function create(Request $request)
    {
        $user = Auth::user();
        $courses = Course::where('tenant_id', $user->tenant_id)->latest()->get();
        $selectedCourseId = $request->query('course_id');

        return view('admin.contents.create', compact('courses', 'selectedCourseId'));
    }

    public function store(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'course_id'    => 'required|uuid|exists:courses,id',
            'title'        => 'required|string|max:255',
            'type'         => 'required|in:document,video,article,link',
            'content_url'  => 'nullable|string|max:500',
            'file'         => 'nullable|file|mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,zip,mp4,jpg,jpeg,png,webp|max:20480', // Max 20MB whitelist
            'body'         => 'nullable|string',
            'order_index'  => 'nullable|integer',
            'is_published' => 'nullable',
        ]);

        // Security: verify course ownership
        $course = Course::where('id', $request->course_id)
            ->where('tenant_id', $user->tenant_id)
            ->firstOrFail();

        $filePath = null;
        if ($request->hasFile('file')) {
            $filePath = $request->file('file')->store('private_contents', 'local');
        }

        $isPublished = $request->has('is_published');

        $content = CourseContent::create([
            'course_id'    => $request->course_id,
            'title'        => $request->title,
            'type'         => $request->type,
            'content_url'  => $request->content_url,
            'file_path'    => $filePath,
            'body'         => $request->body,
            'order_index'  => $request->order_index ?? 0,
            'is_published' => $isPublished,
        ]);

        if ($isPublished) {
            NotificationDispatcher::notifyEnrolledStudents(
                $course->id,
                'Materi Baru Diunggah',
                $course->title . ': "' . $content->title . '" telah tersedia untuk dipelajari.',
                'course',
                '/my-course/' . $course->id,
                [
                    'course_id'  => $course->id,
                    'content_id' => $content->id,
                ]
            );
        }

        return redirect()
            ->route('admin.contents.index', ['course_id' => $request->course_id])
            ->with('success', 'Materi pembelajaran berhasil ditambahkan.');
    }

    public function edit($id)
    {
        $user = Auth::user();
        $courses = Course::where('tenant_id', $user->tenant_id)->get();

        $content = CourseContent::whereIn('course_id', $courses->pluck('id'))
            ->findOrFail($id);

        return view('admin.contents.edit', compact('content', 'courses'));
    }

    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $courses = Course::where('tenant_id', $user->tenant_id)->get();

        $content = CourseContent::whereIn('course_id', $courses->pluck('id'))
            ->findOrFail($id);

        $request->validate([
            'course_id'    => 'required|uuid|exists:courses,id',
            'title'        => 'required|string|max:255',
            'type'         => 'required|in:document,video,article,link',
            'content_url'  => 'nullable|string|max:500',
            'file'         => 'nullable|file|mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,zip,mp4,jpg,jpeg,png,webp|max:20480',
            'body'         => 'nullable|string',
            'order_index'  => 'nullable|integer',
            'is_published' => 'nullable',
        ]);

        $course = Course::where('id', $request->course_id)
            ->where('tenant_id', $user->tenant_id)
            ->firstOrFail();

        $wasPublished = (bool) $content->is_published;
        $hasNewFile = $request->hasFile('file');

        $filePath = $content->file_path;
        if ($hasNewFile) {
            if ($filePath) {
                if (Storage::disk('local')->exists($filePath)) {
                    Storage::disk('local')->delete($filePath);
                }
                if (Storage::disk('public')->exists($filePath)) {
                    Storage::disk('public')->delete($filePath);
                }
            }
            $filePath = $request->file('file')->store('private_contents', 'local');
        }

        $isPublished = $request->has('is_published');

        $content->update([
            'course_id'    => $request->course_id,
            'title'        => $request->title,
            'type'         => $request->type,
            'content_url'  => $request->content_url,
            'file_path'    => $filePath,
            'body'         => $request->body,
            'order_index'  => $request->order_index ?? 0,
            'is_published' => $isPublished,
        ]);

        if ($isPublished && (!$wasPublished || $hasNewFile)) {
            $bodyText = $hasNewFile && $wasPublished
                ? $course->title . ': File materi "' . $content->title . '" telah diperbarui.'
                : $course->title . ': "' . $content->title . '" telah tersedia untuk dipelajari.';

            NotificationDispatcher::notifyEnrolledStudents(
                $course->id,
                $hasNewFile && $wasPublished ? 'Materi Kursus Diperbarui' : 'Materi Baru Diunggah',
                $bodyText,
                'course',
                '/my-course/' . $course->id,
                [
                    'course_id'  => $course->id,
                    'content_id' => $content->id,
                ]
            );
        }

        return redirect()
            ->route('admin.contents.index', ['course_id' => $content->course_id])
            ->with('success', 'Materi berhasil diperbarui.');
    }

    public function download($id)
    {
        $user = Auth::user();
        $courses = Course::where('tenant_id', $user->tenant_id)->get();

        $content = CourseContent::whereIn('course_id', $courses->pluck('id'))
            ->findOrFail($id);

        if (!$content->file_path) {
            abort(404);
        }

        $disk = Storage::disk('local')->exists($content->file_path)
            ? Storage::disk('local')
            : (Storage::disk('public')->exists($content->file_path) ? Storage::disk('public') : null);

        if (!$disk) {
            abort(404);
        }

        return $disk->response($content->file_path, basename($content->file_path), [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy($id)
    {
        $user = Auth::user();
        $courses = Course::where('tenant_id', $user->tenant_id)->get();

        $content = CourseContent::whereIn('course_id', $courses->pluck('id'))
            ->findOrFail($id);

        if ($content->file_path) {
            if (Storage::disk('local')->exists($content->file_path)) {
                Storage::disk('local')->delete($content->file_path);
            }
            if (Storage::disk('public')->exists($content->file_path)) {
                Storage::disk('public')->delete($content->file_path);
            }
        }

        $courseId = $content->course_id;
        $content->delete();

        return redirect()
            ->route('admin.contents.index', ['course_id' => $courseId])
            ->with('success', 'Materi berhasil dihapus.');
    }
}
