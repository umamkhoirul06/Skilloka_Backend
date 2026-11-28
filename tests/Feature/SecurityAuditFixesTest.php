<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Category;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Lpk;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SecurityAuditFixesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['super_admin', 'admin_lpk', 'student', 'user'] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }
    }

    private function createTenantAdmin(string $label): array
    {
        $tenant = Tenant::forceCreate([
            'id' => (string) Str::uuid(),
            'name' => "Tenant {$label}",
            'is_active' => true,
        ]);

        $lpk = Lpk::forceCreate([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => "LPK {$label}",
            'is_verified' => true,
            'status' => 'active',
            'status_verifikasi' => 'approved',
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'lpk_id' => $lpk->id,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        $admin->assignRole('admin_lpk');

        $category = Category::firstOrCreate(
            ['slug' => 'security-test-cat'],
            ['name' => 'Security Test Cat', 'icon' => 'fa-shield', 'color' => '#2563eb', 'order' => 99]
        );

        $course = Course::forceCreate([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'lpk_id' => $lpk->id,
            'category_id' => $category->id,
            'title' => "Kursus {$label}",
            'slug' => "kursus-{$label}-" . Str::random(5),
            'price' => 500000,
            'duration_hours' => 10,
            'level' => 'beginner',
            'is_active' => true,
        ]);

        $schedule = CourseSchedule::forceCreate([
            'id' => (string) Str::uuid(),
            'course_id' => $course->id,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'days_of_week' => 'Senin-Rabu',
            'daily_start' => '09:00',
            'daily_end' => '12:00',
            'max_capacity' => 20,
        ]);

        return compact('tenant', 'lpk', 'admin', 'course', 'schedule');
    }

    public function test_public_media_endpoint_blocks_private_directories_and_dotfiles(): void
    {
        $this->getJson('/api/media/course_contents/modul.pdf')->assertStatus(403);
        $this->getJson('/api/media/private_contents/modul.pdf')->assertStatus(403);
        $this->getJson('/api/media/certificates/cert.pdf')->assertStatus(403);
        $this->getJson('/api/media/private_certificates/cert.pdf')->assertStatus(403);
        $this->getJson('/api/media/qrs/qr.png')->assertStatus(403);
        $this->getJson('/api/media/private_qrs/qr.png')->assertStatus(403);
        $this->getJson('/api/media/.env')->assertStatus(403);
    }

    public function test_private_media_endpoint_requires_valid_signature(): void
    {
        $this->get('/api/private-media/content/00000000-0000-0000-0000-000000000000')
            ->assertStatus(403);
    }

    public function test_admin_lpk_cannot_view_or_update_other_tenant_payment(): void
    {
        $lpkA = $this->createTenantAdmin('A');
        $lpkB = $this->createTenantAdmin('B');

        $student = User::factory()->create(['status' => 'active']);
        $student->assignRole('student');

        $bookingB = Booking::forceCreate([
            'id' => (string) Str::uuid(),
            'user_id' => $student->id,
            'course_id' => $lpkB['course']->id,
            'lpk_id' => $lpkB['lpk']->id,
            'tenant_id' => $lpkB['tenant']->id,
            'schedule_id' => $lpkB['schedule']->id,
            'total_price' => 500000,
            'status' => 'Menunggu',
        ]);

        $paymentB = Payment::forceCreate([
            'id' => (string) Str::uuid(),
            'booking_id' => $bookingB->id,
            'user_id' => $student->id,
            'tenant_id' => $lpkB['tenant']->id,
            'amount' => 500000,
            'method' => 'midtrans',
            'provider' => 'Midtrans',
            'status' => 'pending',
        ]);

        $this->actingAs($lpkA['admin'], 'web')
            ->get(route('admin.payments.show', $paymentB))
            ->assertStatus(403);

        $this->actingAs($lpkA['admin'], 'web')
            ->patch(route('admin.payments.status', $paymentB), ['status' => 'success'])
            ->assertStatus(403);

        $this->assertEquals('pending', $paymentB->fresh()->status);
    }

    public function test_admin_lpk_cannot_modify_or_delete_other_tenant_schedule(): void
    {
        $lpkA = $this->createTenantAdmin('A');
        $lpkB = $this->createTenantAdmin('B');

        $this->actingAs($lpkA['admin'], 'web')
            ->get(route('admin.course-schedules.edit', $lpkB['schedule']))
            ->assertStatus(403);

        $this->actingAs($lpkA['admin'], 'web')
            ->delete(route('admin.course-schedules.destroy', $lpkB['schedule']))
            ->assertStatus(403);

        $this->actingAs($lpkA['admin'], 'web')
            ->post(route('admin.course-schedules.store'), [
                'course_id' => $lpkB['course']->id,
                'start_date' => now()->addDays(1)->toDateString(),
                'end_date' => now()->addDays(5)->toDateString(),
                'days_of_week' => 'Senin',
                'daily_start' => '08:00',
                'daily_end' => '10:00',
                'max_capacity' => 10,
            ])
            ->assertStatus(404);
    }

    public function test_admin_lpk_cannot_overwrite_student_email_password_or_delete_user(): void
    {
        $lpkA = $this->createTenantAdmin('A');
        $originalEmail = 'student.safe@example.com';
        $originalPassHash = Hash::make('OriginalPass123!');

        $student = User::factory()->create([
            'email' => $originalEmail,
            'password' => $originalPassHash,
            'status' => 'active',
        ]);
        $student->assignRole('student');

        $booking = Booking::forceCreate([
            'id' => (string) Str::uuid(),
            'user_id' => $student->id,
            'course_id' => $lpkA['course']->id,
            'lpk_id' => $lpkA['lpk']->id,
            'tenant_id' => $lpkA['tenant']->id,
            'schedule_id' => $lpkA['schedule']->id,
            'total_price' => 500000,
            'status' => 'confirmed',
        ]);

        Payment::forceCreate([
            'id' => (string) Str::uuid(),
            'booking_id' => $booking->id,
            'user_id' => $student->id,
            'tenant_id' => $lpkA['tenant']->id,
            'amount' => 500000,
            'method' => 'midtrans',
            'provider' => 'Midtrans',
            'status' => 'success',
        ]);

        $this->actingAs($lpkA['admin'], 'web')
            ->put(route('admin.students.update', $student), [
                'name' => 'Updated Name',
                'email' => 'hijacked@attacker.com',
                'password' => 'AttackerPass123!',
                'password_confirmation' => 'AttackerPass123!',
            ])
            ->assertRedirect(route('admin.students.show', $student));

        $freshStudent = $student->fresh();
        $this->assertEquals('Updated Name', $freshStudent->name);
        $this->assertEquals($originalEmail, $freshStudent->email);
        $this->assertFalse(Hash::check('AttackerPass123!', $freshStudent->password));

        $this->actingAs($lpkA['admin'], 'web')
            ->delete(route('admin.students.destroy', $student))
            ->assertStatus(403);
        $this->assertNull($student->fresh()->deleted_at);
    }

    public function test_demo_payment_respects_server_allow_flag_in_production(): void
    {
        $lpkA = $this->createTenantAdmin('A');
        $student = User::factory()->create(['status' => 'active']);
        $student->assignRole('student');

        $booking = Booking::forceCreate([
            'id' => (string) Str::uuid(),
            'user_id' => $student->id,
            'course_id' => $lpkA['course']->id,
            'lpk_id' => $lpkA['lpk']->id,
            'tenant_id' => $lpkA['tenant']->id,
            'schedule_id' => $lpkA['schedule']->id,
            'total_price' => 500000,
            'status' => 'Menunggu',
        ]);

        Sanctum::actingAs($student);

        $origEnv = app()['env'];
        try {
            app()['env'] = 'production';
            config()->set('services.expo.allow_demo_payment', false);

            // Client header X-Demo-Mode / is_demo cannot bypass when server disables demo mode
            $this->postJson('/api/payment/confirm-dummy', [
                'booking_id' => $booking->id,
                'method' => 'midtrans',
                'is_demo' => true,
            ], ['X-Demo-Mode' => 'true'])->assertStatus(403);

            // When presenter enables ALLOW_DEMO_PAYMENT for Expo, demo payment works seamlessly
            config()->set('services.expo.allow_demo_payment', true);
            config()->set('services.expo.demo_secret', '');

            $this->postJson('/api/payment/confirm-dummy', [
                'booking_id' => $booking->id,
                'method' => 'midtrans',
                'is_demo' => true,
            ], ['X-Demo-Mode' => 'true'])->assertOk();
        } finally {
            app()['env'] = $origEnv;
        }
    }

    public function test_otp_hardcoded_1234_and_dev_otp_are_blocked_in_production(): void
    {
        $phone = '081299998888';
        $student = User::factory()->create(['phone' => $phone, 'status' => 'active']);
        $student->assignRole('student');
        Cache::put('otp_' . $phone, '9876', now()->addMinutes(5));

        $origEnv = app()['env'];
        try {
            app()['env'] = 'production';
            config()->set('app.debug', false);
            config()->set('services.fonnte.token', null);
            config()->set('services.expo.allow_demo_otp', false);

            $reqRes = $this->postJson('/api/auth/request-otp', [
                'phone' => $phone,
                'channel' => 'whatsapp',
            ]);
            $reqRes->assertStatus(503);
            $this->assertArrayNotHasKey('dev_otp', $reqRes->json('data') ?? []);

            $this->postJson('/api/auth/verify-otp', [
                'phone' => $phone,
                'otp_code' => '1234',
            ])->assertStatus(400);
        } finally {
            app()['env'] = $origEnv;
        }
    }

    public function test_public_detail_routes_hide_inactive_courses_and_unverified_lpks(): void
    {
        $tenant = Tenant::forceCreate([
            'id' => (string) Str::uuid(),
            'name' => 'Tenant Pending',
            'is_active' => false,
        ]);

        $pendingLpk = Lpk::forceCreate([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'LPK Pending',
            'is_verified' => false,
            'status' => 'pending',
            'status_verifikasi' => 'pending',
        ]);

        $category = Category::firstOrCreate(
            ['slug' => 'security-test-cat-2'],
            ['name' => 'Security Test Cat 2', 'icon' => 'fa-shield', 'color' => '#2563eb', 'order' => 100]
        );

        $inactiveCourse = Course::forceCreate([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'lpk_id' => $pendingLpk->id,
            'category_id' => $category->id,
            'title' => 'Draft Hidden Course',
            'slug' => 'draft-hidden-' . Str::random(5),
            'price' => 100000,
            'duration_hours' => 5,
            'level' => 'beginner',
            'is_active' => false,
        ]);

        $this->get(route('public.lpk.detail', $pendingLpk->id))->assertStatus(404);
        $this->get(route('public.course.detail', $inactiveCourse->id))->assertStatus(404);
    }
}
