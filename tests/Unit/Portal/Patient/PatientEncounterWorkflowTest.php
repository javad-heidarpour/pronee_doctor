<?php

declare(strict_types=1);

namespace Tests\Unit\Portal\Patient;

use App\Actions\Portal\Patient\CreatePatientEncounterAction;
use App\Actions\Portal\Patient\SignPatientEncounterAction;
use App\Actions\Portal\Patient\UpdatePatientEncounterAction;
use App\Actions\Security\RecordSecurityAuditEventAction;
use App\Http\Controllers\Portal\PatientEncounterController;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientEncounter;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

final class PatientEncounterWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('family')->nullable();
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
            $table->unsignedBigInteger('doctor_id')->nullable();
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
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('clinic_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('time_slot_id')->nullable();
            $table->string('patient_name')->nullable();
            $table->string('patient_phone')->nullable();
            $table->string('patient_national_code')->nullable();
            $table->string('visit_number')->nullable();
            $table->unsignedBigInteger('fee_rial')->nullable();
            $table->dateTime('reservation_expires_at')->nullable();
            $table->unsignedBigInteger('visit_reason_id')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('surgery_type_id')->nullable();
            $table->date('surgery_date')->nullable();
            $table->string('status');
            $table->timestamps();
        });

        Schema::create('patient_encounters', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('appointment_id');
            $table->unsignedBigInteger('amends_encounter_id')->nullable();
            $table->unsignedBigInteger('clinic_id');
            $table->unsignedBigInteger('author_id')->nullable();
            $table->unsignedBigInteger('signed_by')->nullable();
            $table->string('note_type');
            $table->string('status');
            $table->text('subjective')->nullable();
            $table->text('objective')->nullable();
            $table->text('assessment');
            $table->text('plan');
            $table->string('diagnosis')->nullable();
            $table->string('diagnosis_code')->nullable();
            $table->boolean('reviewed_allergies')->default(false);
            $table->boolean('reviewed_medications')->default(false);
            $table->boolean('reviewed_vitals')->default(false);
            $table->json('clinical_snapshot')->nullable();
            $table->dateTime('signed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_encounter_prescriptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('encounter_id');
            $table->string('medication_name');
            $table->string('strength')->nullable();
            $table->string('dosage');
            $table->string('route');
            $table->string('frequency');
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->string('quantity')->nullable();
            $table->text('instructions')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('patient_clinical_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('doctor_id');
            $table->string('kind');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('dosage')->nullable();
            $table->string('frequency')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_vital_signs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('doctor_id');
            $table->string('measurement_type');
            $table->decimal('value', 10, 2);
            $table->string('unit');
            $table->dateTime('measured_at');
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function test_reading_encounter_forms_is_audited_without_clinical_values(): void
    {
        DB::table('doctors')->insert([
            'id' => 11,
            'user_id' => 99,
            'is_active' => true,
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

        $patient = Patient::query()->create([
            'doctor_id' => 11,
            'name' => 'Audit Patient',
            'phone' => '09120000000',
            'national_code' => '0012345678',
        ]);
        $appointment = Appointment::query()->create([
            'doctor_id' => 11,
            'patient_id' => $patient->id,
            'clinic_id' => 31,
            'user_id' => 1234,
            'patient_name' => 'Audit Patient',
            'patient_phone' => '09120000000',
            'patient_national_code' => '0012345678',
            'fee_rial' => 1250000,
            'reservation_expires_at' => now()->addHour(),
            'description' => 'Sensitive booking details',
            'status' => 'confirmed',
        ]);
        $encounter = PatientEncounter::query()->create([
            'doctor_id' => 11,
            'patient_id' => $patient->id,
            'appointment_id' => $appointment->id,
            'clinic_id' => 31,
            'note_type' => 'consultation',
            'status' => PatientEncounter::STATUS_SIGNED,
            'assessment' => 'Sensitive assessment',
            'plan' => 'Sensitive plan',
            'reviewed_allergies' => true,
            'reviewed_medications' => true,
            'reviewed_vitals' => true,
        ]);

        $user = new User();
        $user->id = 99;
        $user->role = 'doctor';
        Auth::guard('web')->setUser($user);
        session(['active_doctor_id' => 11]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldReceive('handle')
            ->once()
            ->with('patient.encounters.listed', Mockery::type(Appointment::class), ['doctor_id' => 11]);
        $audit->shouldReceive('handle')
            ->once()
            ->with('patient.encounter.viewed', Mockery::type(PatientEncounter::class), ['doctor_id' => 11]);
        $audit->shouldReceive('handle')
            ->once()
            ->with('patient.encounter.amend_form_viewed', Mockery::type(PatientEncounter::class), ['doctor_id' => 11]);
        $audit->shouldReceive('handle')
            ->once()
            ->with('patient.encounter.create_form_viewed', Mockery::type(Appointment::class), ['doctor_id' => 11]);

        $controller = new PatientEncounterController();
        $request = Request::create('/portal/encounters', 'GET');
        $request->headers->set('X-Inertia', 'true');

        $show = $controller->show($encounter, $audit);
        $showProps = $show->toResponse($request)->getData(true)['props'];
        $this->assertSame([
            'id' => $appointment->id,
            'clinic' => ['id' => 31, 'name' => 'Test Clinic'],
        ], $showProps['appointment']);
        $this->assertSame(['id' => $patient->id, 'name' => 'Audit Patient'], $showProps['patient']);
        foreach (['doctor_id', 'patient_id', 'appointment_id', 'clinic_id', 'author_id', 'signed_by'] as $field) {
            $this->assertArrayNotHasKey($field, $showProps['encounter']);
        }
        foreach (['patient', 'appointment', 'clinic', 'author'] as $relation) {
            $this->assertArrayNotHasKey($relation, $showProps['encounter']);
        }
        $this->assertArrayNotHasKey('patient_phone', $showProps['appointment']);
        $this->assertArrayNotHasKey('patient_national_code', $showProps['appointment']);
        $this->assertArrayNotHasKey('user_id', $showProps['appointment']);
        $this->assertArrayNotHasKey('fee_rial', $showProps['appointment']);
        $this->assertArrayNotHasKey('description', $showProps['appointment']);

        $amend = $controller->amend($encounter, $audit);
        $amendProps = $amend->toResponse($request)->getData(true)['props'];
        $this->assertSame(['id' => $patient->id, 'name' => 'Audit Patient'], $amendProps['patient']);
        $this->assertArrayNotHasKey('patient_id', $amendProps['amendsEncounter']);
        $this->assertArrayNotHasKey('appointment_id', $amendProps['amendsEncounter']);

        $create = $controller->create($appointment, $audit);
        $createProps = $create->toResponse($request)->getData(true)['props'];
        $this->assertSame(['id' => $patient->id, 'name' => 'Audit Patient'], $createProps['patient']);
        $this->assertSame([
            'id' => $appointment->id,
            'clinic' => ['id' => 31, 'name' => 'Test Clinic'],
        ], $createProps['appointment']);

        $list = $controller->index($appointment, $audit);
        $listProps = $list->toResponse($request)->getData(true)['props'];
        $this->assertSame(['id' => $patient->id, 'name' => 'Audit Patient'], $listProps['appointment']['patient']);
        $this->assertArrayNotHasKey('phone', $listProps['appointment']['patient']);
        $this->assertArrayNotHasKey('national_code', $listProps['appointment']['patient']);
        $this->assertCount(1, $listProps['encounters']);
        $this->assertSame(0, $listProps['encounters'][0]['prescriptions_count']);
        $this->assertArrayNotHasKey('prescriptions', $listProps['encounters'][0]);
    }


    public function test_encounter_index_rejects_a_patient_record_owned_by_another_doctor(): void
    {
        $now = now();

        DB::table('doctors')->insert([
            [
                'id' => 11,
                'user_id' => 99,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 12,
                'user_id' => 100,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('addresses')->insert([
            'id' => 31,
            'doctor_id' => 11,
            'name' => 'Test Clinic',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $foreignPatient = Patient::query()->create([
            'doctor_id' => 12,
            'name' => 'Another Doctor Patient',
        ]);

        $appointment = Appointment::query()->create([
            'doctor_id' => 11,
            'patient_id' => $foreignPatient->id,
            'clinic_id' => 31,
            'status' => 'confirmed',
        ]);

        $user = new User();
        $user->id = 99;
        $user->role = 'doctor';
        Auth::guard('web')->setUser($user);
        session(['active_doctor_id' => 11]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldNotReceive('handle');

        $this->expectException(ModelNotFoundException::class);

        (new PatientEncounterController())->index($appointment, $audit);
    }

    public function test_it_creates_a_structured_draft_with_prescriptions_and_a_clinical_snapshot(): void
    {
        $doctor = new Doctor();
        $doctor->id = 11;
        $author = new User();
        $author->id = 21;

        $patient = Patient::query()->create([
            'doctor_id' => 11,
            'name' => 'Test Patient',
        ]);

        DB::table('addresses')->insert([
            'id' => 31, 'doctor_id' => 11, 'name' => 'Test Clinic', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $appointment = Appointment::query()->create([
            'doctor_id' => 11,
            'patient_id' => $patient->id,
            'clinic_id' => 31,
            'status' => 'confirmed',
        ]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldReceive('handle')
            ->once()
            ->with(
                'patient.encounter.created',
                Mockery::type(PatientEncounter::class),
                ['doctor_id' => 11, 'changed_fields' => ['clinical_note', 'prescriptions']]
            );

        $encounter = app(CreatePatientEncounterAction::class)->handle(
            $doctor,
            $author,
            $appointment,
            [
                'note_type' => 'consultation',
                'subjective' => 'Headache for two days',
                'objective' => 'No focal neurological deficit',
                'assessment' => 'Clinical assessment',
                'plan' => 'Follow up in one week',
                'diagnosis' => 'Headache',
                'diagnosis_code' => 'R51',
                'reviewed_allergies' => true,
                'reviewed_medications' => true,
                'reviewed_vitals' => true,
                'clinical_snapshot' => ['allergies' => [], 'medications' => [], 'vitals' => []],
                'prescriptions' => [[
                    'medication_name' => 'Example medicine',
                    'strength' => '500 mg',
                    'dosage' => 'One tablet',
                    'route' => 'oral',
                    'frequency' => 'Twice daily',
                    'duration_days' => 5,
                    'quantity' => '10 tablets',
                    'instructions' => 'After meals',
                ]],
            ],
            [31],
            $audit
        );

        $this->assertSame(PatientEncounter::STATUS_DRAFT, $encounter->status);
        $this->assertSame(11, (int) $encounter->doctor_id);
        $this->assertSame(21, (int) $encounter->author_id);
        $this->assertSame('R51', $encounter->diagnosis_code);
        $this->assertSame(1, $encounter->prescriptions->count());
        $this->assertSame('Example medicine', $encounter->prescriptions->first()->medication_name);
        $this->assertSame([], $encounter->clinical_snapshot['allergies']);
    }

    public function test_signing_requires_all_safety_reviews_and_marks_the_appointment_visited(): void
    {
        $doctor = new Doctor();
        $doctor->id = 12;
        $signer = new User();
        $signer->id = 22;
        DB::table('users')->insert([
            'id' => 22, 'name' => 'Test', 'family' => 'Doctor',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('addresses')->insert([
            'id' => 32, 'doctor_id' => 12, 'name' => 'Test Clinic', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $patient = Patient::query()->create(['doctor_id' => 12, 'name' => 'Patient']);
        $appointment = Appointment::query()->create([
            'doctor_id' => 12, 'patient_id' => $patient->id, 'clinic_id' => 32, 'status' => 'confirmed',
        ]);

        $encounter = PatientEncounter::query()->create([
            'doctor_id' => 12, 'patient_id' => $patient->id, 'appointment_id' => $appointment->id,
            'clinic_id' => 32, 'author_id' => 22, 'note_type' => 'consultation', 'status' => 'draft',
            'assessment' => 'Assessment', 'plan' => 'Plan',
            'reviewed_allergies' => false, 'reviewed_medications' => true, 'reviewed_vitals' => true,
        ]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldReceive('handle')
            ->once()
            ->with(
                'patient.encounter.signed',
                Mockery::type(PatientEncounter::class),
                ['doctor_id' => 12, 'status_changed' => true]
            );

        try {
            app(SignPatientEncounterAction::class)->handle($encounter, $signer, $doctor, [32], $audit);
            $this->fail('Signing without allergy review must be rejected.');
        } catch (ValidationException) {
            $this->assertSame('draft', $encounter->fresh()->status);
        }

        $encounter->update(['reviewed_allergies' => true]);
        $signed = app(SignPatientEncounterAction::class)->handle($encounter->fresh(), $signer, $doctor, [32], $audit);

        $this->assertSame(PatientEncounter::STATUS_SIGNED, $signed->status);
        $this->assertSame(22, (int) $signed->signed_by);
        $this->assertNotNull($signed->signed_at);
        $this->assertSame('visited', DB::table('appointments')->where('id', $appointment->id)->value('status'));

        try {
            $signed->update(['assessment' => 'Tampered']);
            $this->fail('Signed clinical notes must be immutable.');
        } catch (ValidationException) {
            $this->assertSame('Assessment', $signed->fresh()->assessment);
        }
    }

    public function test_a_correction_creates_a_new_encounter_without_mutating_the_signed_original(): void
    {
        $doctor = new Doctor();
        $doctor->id = 13;
        $author = new User();
        $author->id = 23;
        $patient = Patient::query()->create(['doctor_id' => 13, 'name' => 'Patient']);
        DB::table('addresses')->insert([
            'id' => 33, 'doctor_id' => 13, 'name' => 'Test Clinic', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $appointment = Appointment::query()->create([
            'doctor_id' => 13, 'patient_id' => $patient->id, 'clinic_id' => 33, 'status' => 'visited',
        ]);

        $original = PatientEncounter::query()->create([
            'doctor_id' => 13, 'patient_id' => $patient->id, 'appointment_id' => $appointment->id,
            'clinic_id' => 33, 'author_id' => 23, 'signed_by' => 23, 'note_type' => 'consultation',
            'status' => 'signed', 'assessment' => 'Original assessment', 'plan' => 'Original plan',
            'reviewed_allergies' => true, 'reviewed_medications' => true, 'reviewed_vitals' => true,
            'signed_at' => now(),
        ]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldReceive('handle')
            ->once()
            ->with(
                'patient.encounter.created',
                Mockery::type(PatientEncounter::class),
                ['doctor_id' => 13, 'changed_fields' => ['clinical_note', 'prescriptions']]
            );

        $amendment = app(CreatePatientEncounterAction::class)->handle($doctor, $author, $appointment, [
            'amends_encounter_id' => $original->id,
            'note_type' => 'consultation',
            'subjective' => 'Correction context',
            'objective' => 'Objective',
            'assessment' => 'Corrected assessment',
            'plan' => 'Corrected plan',
            'reviewed_allergies' => true,
            'reviewed_medications' => true,
            'reviewed_vitals' => true,
            'clinical_snapshot' => [],
            'prescriptions' => [],
        ], [33], $audit);

        $this->assertSame($original->id, (int) $amendment->amends_encounter_id);
        $this->assertSame('draft', $amendment->status);
        $this->assertSame('Original assessment', $original->fresh()->assessment);
        $this->assertSame('signed', $original->fresh()->status);
    }


    public function test_creation_reloads_the_appointment_and_rejects_a_changed_tenant(): void
    {
        $doctor = new Doctor();
        $doctor->id = 14;
        $author = new User();
        $author->id = 24;

        DB::table('addresses')->insert([
            'id' => 34, 'doctor_id' => 14, 'name' => 'Test Clinic', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $patient = Patient::query()->create(['doctor_id' => 14, 'name' => 'Patient']);
        $appointment = Appointment::query()->create([
            'doctor_id' => 14,
            'patient_id' => $patient->id,
            'clinic_id' => 34,
            'status' => 'confirmed',
        ]);
        $staleAppointment = $appointment->fresh();

        DB::table('appointments')->where('id', $appointment->id)->update(['doctor_id' => 99]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldNotReceive('handle');

        try {
            app(CreatePatientEncounterAction::class)->handle($doctor, $author, $staleAppointment, [
                'note_type' => 'consultation',
                'assessment' => 'Assessment',
                'plan' => 'Plan',
                'reviewed_allergies' => true,
                'reviewed_medications' => true,
                'reviewed_vitals' => true,
                'clinical_snapshot' => [],
                'prescriptions' => [],
            ], [34], $audit);
            $this->fail('A stale appointment moved to another doctor must not create an encounter.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseMissing('patient_encounters', ['appointment_id' => $appointment->id]);
        }
    }

    public function test_signing_revalidates_the_appointment_tenant_before_marking_it_visited(): void
    {
        $doctor = new Doctor();
        $doctor->id = 15;
        $signer = new User();
        $signer->id = 25;
        DB::table('users')->insert([
            'id' => 25, 'name' => 'Test', 'family' => 'Doctor',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('addresses')->insert([
            'id' => 35, 'doctor_id' => 15, 'name' => 'Test Clinic', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $patient = Patient::query()->create(['doctor_id' => 15, 'name' => 'Patient']);
        $appointment = Appointment::query()->create([
            'doctor_id' => 15, 'patient_id' => $patient->id, 'clinic_id' => 35, 'status' => 'confirmed',
        ]);
        $encounter = PatientEncounter::query()->create([
            'doctor_id' => 15, 'patient_id' => $patient->id, 'appointment_id' => $appointment->id,
            'clinic_id' => 35, 'author_id' => 25, 'note_type' => 'consultation', 'status' => 'draft',
            'assessment' => 'Assessment', 'plan' => 'Plan',
            'reviewed_allergies' => true, 'reviewed_medications' => true, 'reviewed_vitals' => true,
        ]);

        DB::table('appointments')->where('id', $appointment->id)->update(['doctor_id' => 99]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldNotReceive('handle');

        try {
            app(SignPatientEncounterAction::class)->handle($encounter, $signer, $doctor, [35], $audit);
            $this->fail('A cross-doctor appointment must not be marked visited.');
        } catch (ModelNotFoundException) {
            $this->assertSame('confirmed', DB::table('appointments')->where('id', $appointment->id)->value('status'));
            $this->assertSame(PatientEncounter::STATUS_DRAFT, $encounter->fresh()->status);
        }
    }

    public function test_update_revalidates_the_locked_encounter_tenant_before_writing_clinical_data(): void
    {
        $doctor = new Doctor();
        $doctor->id = 16;
        DB::table('addresses')->insert([
            'id' => 36, 'doctor_id' => 16, 'name' => 'Test Clinic', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $patient = Patient::query()->create(['doctor_id' => 16, 'name' => 'Patient']);
        $appointment = Appointment::query()->create([
            'doctor_id' => 16, 'patient_id' => $patient->id, 'clinic_id' => 36, 'status' => 'confirmed',
        ]);
        $encounter = PatientEncounter::query()->create([
            'doctor_id' => 16, 'patient_id' => $patient->id, 'appointment_id' => $appointment->id,
            'clinic_id' => 36, 'note_type' => 'consultation', 'status' => 'draft',
            'assessment' => 'Original assessment', 'plan' => 'Original plan',
            'reviewed_allergies' => true, 'reviewed_medications' => true, 'reviewed_vitals' => true,
        ]);

        DB::table('patient_encounters')->where('id', $encounter->id)->update(['doctor_id' => 99]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldNotReceive('handle');

        try {
            app(UpdatePatientEncounterAction::class)->handle($encounter, $doctor, [36], $patient, [
                'note_type' => 'consultation',
                'assessment' => 'Unauthorized replacement',
                'plan' => 'Unauthorized plan',
                'reviewed_allergies' => true,
                'reviewed_medications' => true,
                'reviewed_vitals' => true,
                'clinical_snapshot' => [],
                'prescriptions' => [],
            ], $audit);
            $this->fail('A stale encounter moved to another doctor must not be updated.');
        } catch (ModelNotFoundException) {
            $this->assertSame(
                'Original assessment',
                DB::table('patient_encounters')->where('id', $encounter->id)->value('assessment')
            );
        }
    }

    public function test_encounter_creation_rolls_back_when_audit_recording_fails(): void
    {
        $doctor = new Doctor();
        $doctor->id = 17;
        $author = new User();
        $author->id = 27;
        $patient = Patient::query()->create(['doctor_id' => 17, 'name' => 'Patient']);
        DB::table('addresses')->insert([
            'id' => 37, 'doctor_id' => 17, 'name' => 'Test Clinic', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $appointment = Appointment::query()->create([
            'doctor_id' => 17, 'patient_id' => $patient->id, 'clinic_id' => 37, 'status' => 'confirmed',
        ]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldReceive('handle')
            ->once()
            ->with(
                'patient.encounter.created',
                Mockery::type(PatientEncounter::class),
                ['doctor_id' => 17, 'changed_fields' => ['clinical_note', 'prescriptions']]
            )
            ->andThrow(new \RuntimeException('audit unavailable'));

        try {
            app(CreatePatientEncounterAction::class)->handle($doctor, $author, $appointment, [
                'note_type' => 'consultation',
                'assessment' => 'Assessment',
                'plan' => 'Plan',
                'reviewed_allergies' => true,
                'reviewed_medications' => true,
                'reviewed_vitals' => true,
                'clinical_snapshot' => [],
                'prescriptions' => [[
                    'medication_name' => 'Example medicine',
                    'dosage' => 'One tablet',
                    'route' => 'oral',
                    'frequency' => 'Daily',
                ]],
            ], [37], $audit);
            $this->fail('A failed audit write must roll back encounter creation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit unavailable', $exception->getMessage());
        }

        $this->assertDatabaseMissing('patient_encounters', ['appointment_id' => $appointment->id]);
        $this->assertDatabaseCount('patient_encounter_prescriptions', 0);
    }

    public function test_encounter_update_rolls_back_when_audit_recording_fails(): void
    {
        $doctor = new Doctor();
        $doctor->id = 18;
        $patient = Patient::query()->create(['doctor_id' => 18, 'name' => 'Patient']);
        DB::table('addresses')->insert([
            'id' => 38, 'doctor_id' => 18, 'name' => 'Test Clinic', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $appointment = Appointment::query()->create([
            'doctor_id' => 18, 'patient_id' => $patient->id, 'clinic_id' => 38, 'status' => 'confirmed',
        ]);
        $encounter = PatientEncounter::query()->create([
            'doctor_id' => 18, 'patient_id' => $patient->id, 'appointment_id' => $appointment->id,
            'clinic_id' => 38, 'note_type' => 'consultation', 'status' => 'draft',
            'assessment' => 'Original assessment', 'plan' => 'Original plan',
            'reviewed_allergies' => true, 'reviewed_medications' => true, 'reviewed_vitals' => true,
        ]);
        $originalPrescription = $encounter->prescriptions()->create([
            'medication_name' => 'Original medicine',
            'dosage' => 'One tablet',
            'route' => 'oral',
            'frequency' => 'Daily',
        ]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldReceive('handle')
            ->once()
            ->with(
                'patient.encounter.updated',
                Mockery::type(PatientEncounter::class),
                ['doctor_id' => 18, 'changed_fields' => ['clinical_note', 'prescriptions']]
            )
            ->andThrow(new \RuntimeException('audit unavailable'));

        try {
            app(UpdatePatientEncounterAction::class)->handle($encounter, $doctor, [38], $patient, [
                'note_type' => 'consultation',
                'assessment' => 'Replacement assessment',
                'plan' => 'Replacement plan',
                'reviewed_allergies' => true,
                'reviewed_medications' => true,
                'reviewed_vitals' => true,
                'clinical_snapshot' => [],
                'prescriptions' => [[
                    'medication_name' => 'Replacement medicine',
                    'dosage' => 'Two tablets',
                    'route' => 'oral',
                    'frequency' => 'Daily',
                ]],
            ], $audit);
            $this->fail('A failed audit write must roll back encounter updates.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit unavailable', $exception->getMessage());
        }

        $this->assertSame('Original assessment', $encounter->fresh()->assessment);
        $this->assertDatabaseHas('patient_encounter_prescriptions', [
            'id' => $originalPrescription->id,
            'medication_name' => 'Original medicine',
        ]);
        $this->assertDatabaseMissing('patient_encounter_prescriptions', [
            'medication_name' => 'Replacement medicine',
        ]);
    }

    public function test_encounter_signing_rolls_back_when_audit_recording_fails(): void
    {
        $doctor = new Doctor();
        $doctor->id = 19;
        $signer = new User();
        $signer->id = 29;
        DB::table('users')->insert([
            'id' => 29, 'name' => 'Test', 'family' => 'Signer',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $patient = Patient::query()->create(['doctor_id' => 19, 'name' => 'Patient']);
        DB::table('addresses')->insert([
            'id' => 39, 'doctor_id' => 19, 'name' => 'Test Clinic', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $appointment = Appointment::query()->create([
            'doctor_id' => 19, 'patient_id' => $patient->id, 'clinic_id' => 39, 'status' => 'confirmed',
        ]);
        $encounter = PatientEncounter::query()->create([
            'doctor_id' => 19, 'patient_id' => $patient->id, 'appointment_id' => $appointment->id,
            'clinic_id' => 39, 'author_id' => 29, 'note_type' => 'consultation', 'status' => 'draft',
            'assessment' => 'Assessment', 'plan' => 'Plan',
            'reviewed_allergies' => true, 'reviewed_medications' => true, 'reviewed_vitals' => true,
        ]);

        $audit = Mockery::mock(RecordSecurityAuditEventAction::class);
        $audit->shouldReceive('handle')
            ->once()
            ->with(
                'patient.encounter.signed',
                Mockery::type(PatientEncounter::class),
                ['doctor_id' => 19, 'status_changed' => true]
            )
            ->andThrow(new \RuntimeException('audit unavailable'));

        try {
            app(SignPatientEncounterAction::class)->handle($encounter, $signer, $doctor, [39], $audit);
            $this->fail('A failed audit write must roll back encounter signing and visit completion.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit unavailable', $exception->getMessage());
        }

        $this->assertSame(PatientEncounter::STATUS_DRAFT, $encounter->fresh()->status);
        $this->assertSame('confirmed', $appointment->fresh()->status);
    }

}