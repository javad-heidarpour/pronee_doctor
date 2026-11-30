<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Actions\Security\RecordSecurityAuditEventAction;
use App\Http\Controllers\Portal\HealthInteropController;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientEncounter;
use App\Models\User;
use App\Services\HealthInterop\HealthExchangeOutbox;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class HealthInteropAuditAtomicityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('family')->nullable();
            $table->string('email')->nullable();
            $table->string('role');
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('doctors', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('addresses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('doctor_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('patients', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('doctor_id');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('national_code')->nullable();
            $table->timestamps();
        });

        Schema::create('appointments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->unsignedBigInteger('clinic_id');
            $table->date('appointment_date')->nullable();
            $table->string('appointment_time')->nullable();
            $table->string('status');
            $table->timestamps();
        });

        Schema::create('health_exchange_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->unsignedBigInteger('appointment_id')->nullable();
            $table->unsignedBigInteger('encounter_id')->nullable();
            $table->string('destination');
            $table->string('event_type');
            $table->string('idempotency_key')->unique();
            $table->string('status');
            $table->text('payload');
            $table->text('response_payload')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('remote_tracking_id')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_insurance_verifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('appointment_id')->nullable();
            $table->string('payer_code');
            $table->string('payer_name')->nullable();
            $table->text('policy_number')->nullable();
            $table->text('member_number')->nullable();
            $table->string('status');
            $table->timestamp('checked_at')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();
        });

        $this->authenticateDoctor();
    }

    protected function tearDown(): void
    {
        foreach ([
            'patient_insurance_verifications',
            'health_exchange_messages',
            'appointments',
            'patients',
            'addresses',
            'doctors',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_insurance_verification_is_rolled_back_when_audit_recording_fails(): void
    {
        $patient = $this->createPatient();
        $audit = $this->failingAudit();

        $this->assertAuditFailure(fn () => (new HealthInteropController())->verifyInsurance(
            Request::create('/portal/health-interop/patients/41/insurance-check', 'POST', [
                'payer_code' => 'tamin',
            ]),
            $patient,
            $audit
        ));

        $this->assertSame(0, DB::table('patient_insurance_verifications')->count());
    }

    public function test_appointment_outbox_message_is_rolled_back_when_audit_recording_fails(): void
    {
        $patient = $this->createPatient();
        $appointment = $this->createAppointment($patient);
        $appointment->setRelation('patient', $patient);
        $audit = $this->failingAudit();

        $this->assertAuditFailure(fn () => (new HealthInteropController())->queueAppointment(
            $appointment,
            new HealthExchangeOutbox(),
            $audit
        ));

        $this->assertSame(0, DB::table('health_exchange_messages')->count());
    }

    public function test_signed_encounter_outbox_message_is_rolled_back_when_audit_recording_fails(): void
    {
        $patient = $this->createPatient();
        $appointment = $this->createAppointment($patient);
        $appointment->setRelation('patient', $patient);

        $encounter = new PatientEncounter();
        $encounter->id = 801;
        $encounter->doctor_id = 11;
        $encounter->clinic_id = 31;
        $encounter->patient_id = $patient->id;
        $encounter->appointment_id = $appointment->id;
        $encounter->status = PatientEncounter::STATUS_SIGNED;
        $encounter->signed_at = now();
        $encounter->setRelation('patient', $patient);
        $encounter->setRelation('appointment', $appointment);
        $encounter->setRelation('prescriptions', collect());

        $audit = $this->failingAudit();

        $this->assertAuditFailure(fn () => (new HealthInteropController())->queueEncounter(
            $encounter,
            new HealthExchangeOutbox(),
            $audit
        ));

        $this->assertSame(0, DB::table('health_exchange_messages')->count());
    }

    private function authenticateDoctor(): void
    {
        DB::table('users')->insert([
            'id' => 99,
            'name' => 'Test Doctor',
            'family' => 'User',
            'email' => 'health-interop-audit@example.test',
            'role' => 'doctor',
            'is_active' => true,
            'deleted_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('doctors')->insert([
            'id' => 11,
            'user_id' => 99,
            'is_active' => true,
            'deleted_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('addresses')->insert([
            'id' => 31,
            'doctor_id' => 11,
            'name' => 'Test Clinic',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::guard('web')->setUser(User::query()->findOrFail(99));
        session(['active_doctor_id' => 11]);
    }

    private function createPatient(): Patient
    {
        DB::table('patients')->insert([
            'id' => 41,
            'doctor_id' => 11,
            'name' => 'Test Patient',
            'phone' => '09120000000',
            'national_code' => '0012345678',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Patient::query()->findOrFail(41);
    }

    private function createAppointment(Patient $patient): Appointment
    {
        DB::table('appointments')->insert([
            'id' => 701,
            'doctor_id' => 11,
            'patient_id' => $patient->id,
            'clinic_id' => 31,
            'appointment_date' => today()->toDateString(),
            'appointment_time' => '10:00',
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Appointment::query()->findOrFail(701);
    }

    private function failingAudit(): RecordSecurityAuditEventAction
    {
        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldReceive('handle')
            ->once()
            ->andThrow(new RuntimeException('audit unavailable'));

        return $audit;
    }

    private function assertAuditFailure(callable $operation): void
    {
        try {
            $operation();
            $this->fail('The operation must fail when its audit event cannot be recorded.');
        } catch (RuntimeException $exception) {
            $this->assertSame('audit unavailable', $exception->getMessage());
        }
    }
}
