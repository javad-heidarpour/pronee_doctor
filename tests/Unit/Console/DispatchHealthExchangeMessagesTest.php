<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use App\Models\HealthExchangeMessage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DispatchHealthExchangeMessagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('health_exchange_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->unsignedBigInteger('appointment_id')->nullable();
            $table->unsignedBigInteger('encounter_id')->nullable();
            $table->string('destination', 40);
            $table->string('event_type', 80);
            $table->char('idempotency_key', 64)->unique();
            $table->string('status', 20);
            $table->longText('payload');
            $table->longText('response_payload')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('remote_tracking_id', 120)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        config([
            'health_interop.destinations.sepas' => $this->destinationConfig(false),
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('health_exchange_messages');

        parent::tearDown();
    }

    public function test_disabled_destination_blocks_once_without_repeated_attempts(): void
    {
        Http::fake();

        $message = $this->createMessage(HealthExchangeMessage::PENDING, 0);

        Artisan::call('health:dispatch-exchange');
        $message->refresh();

        self::assertSame(HealthExchangeMessage::BLOCKED, $message->status);
        self::assertSame(1, $message->attempts);

        Artisan::call('health:dispatch-exchange');
        $message->refresh();

        self::assertSame(HealthExchangeMessage::BLOCKED, $message->status);
        self::assertSame(1, $message->attempts);
        Http::assertNothingSent();
    }

    public function test_blocked_message_is_retried_after_all_destination_gates_are_enabled(): void
    {
        config(['health_interop.destinations.sepas' => $this->destinationConfig(true)]);
        Http::fake([
            'https://interop.example.test/exchange' => Http::response([
                'accepted' => true,
                'tracking_id' => 'remote-123',
            ], 200),
        ]);

        $message = $this->createMessage(HealthExchangeMessage::BLOCKED, 1);

        Artisan::call('health:dispatch-exchange');
        $message->refresh();

        self::assertSame(HealthExchangeMessage::SENT, $message->status);
        self::assertSame(2, $message->attempts);
        self::assertSame('remote-123', $message->remote_tracking_id);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://interop.example.test/exchange'
            && ($request->data()['message_id'] ?? null) === $message->idempotency_key);
    }

    public function test_failed_message_is_not_retried_without_remote_idempotency_support(): void
    {
        config(['health_interop.destinations.sepas' => $this->destinationConfig(true)]);
        config(['health_interop.destinations.sepas.supports_idempotency' => false]);
        Http::fake();

        $message = $this->createMessage(
            HealthExchangeMessage::FAILED,
            1,
            now()->subHour()
        );

        Artisan::call('health:dispatch-exchange');
        $message->refresh();

        self::assertSame(HealthExchangeMessage::FAILED, $message->status);
        self::assertSame(1, $message->attempts);
        Http::assertNothingSent();
    }

    public function test_failed_message_is_retried_when_remote_idempotency_is_approved(): void
    {
        config(['health_interop.destinations.sepas' => $this->destinationConfig(true)]);
        Http::fake([
            'https://interop.example.test/exchange' => Http::response([
                'accepted' => true,
                'tracking_id' => 'retry-789',
            ], 200),
        ]);

        $message = $this->createMessage(
            HealthExchangeMessage::FAILED,
            1,
            now()->subHour()
        );

        Artisan::call('health:dispatch-exchange');
        $message->refresh();

        self::assertSame(HealthExchangeMessage::SENT, $message->status);
        self::assertSame(2, $message->attempts);
        self::assertSame('retry-789', $message->remote_tracking_id);
        Http::assertSentCount(1);
    }

    public function test_stale_processing_message_is_recovered_after_the_configured_lease(): void
    {
        config(['health_interop.destinations.sepas' => $this->destinationConfig(true)]);
        Http::fake([
            'https://interop.example.test/exchange' => Http::response([
                'accepted' => true,
                'tracking_id' => 'recovered-456',
            ], 200),
        ]);

        $message = $this->createMessage(
            HealthExchangeMessage::PROCESSING,
            1,
            now()->subHour(),
            now()->subMinutes(31)
        );

        Artisan::call('health:dispatch-exchange', ['--stale-after' => 30]);
        $message->refresh();

        self::assertSame(HealthExchangeMessage::SENT, $message->status);
        self::assertSame(2, $message->attempts);
        self::assertSame('recovered-456', $message->remote_tracking_id);
        Http::assertSentCount(1);
    }

    public function test_stale_processing_message_is_not_retried_without_remote_idempotency_support(): void
    {
        config(['health_interop.destinations.sepas' => $this->destinationConfig(true)]);
        config(['health_interop.destinations.sepas.supports_idempotency' => false]);
        Http::fake();

        $message = $this->createMessage(
            HealthExchangeMessage::PROCESSING,
            1,
            now()->subHour(),
            now()->subMinutes(31)
        );

        Artisan::call('health:dispatch-exchange', ['--stale-after' => 30]);
        $message->refresh();

        self::assertSame(HealthExchangeMessage::PROCESSING, $message->status);
        self::assertSame(1, $message->attempts);
        Http::assertNothingSent();
    }

    public function test_recently_processing_message_is_not_reclaimed(): void
    {
        config(['health_interop.destinations.sepas' => $this->destinationConfig(true)]);
        Http::fake();

        $message = $this->createMessage(
            HealthExchangeMessage::PROCESSING,
            1,
            now()->subHour(),
            now()->subMinutes(5)
        );

        Artisan::call('health:dispatch-exchange', ['--stale-after' => 30]);
        $message->refresh();

        self::assertSame(HealthExchangeMessage::PROCESSING, $message->status);
        self::assertSame(1, $message->attempts);
        Http::assertNothingSent();
    }


    public function test_exception_details_are_not_persisted_or_written_to_console(): void
    {
        config(['health_interop.destinations.sepas' => $this->destinationConfig(true)]);
        Http::fake(static function (): never {
            throw new \\RuntimeException('Sensitive clinical detail must not be exposed');
        });

        $message = $this->createMessage(HealthExchangeMessage::PENDING, 0);

        Artisan::call('health:dispatch-exchange');
        $output = Artisan::output();
        $message->refresh();

        self::assertSame(HealthExchangeMessage::FAILED, $message->status);
        self::assertSame('dispatch_failed', $message->last_error);
        self::assertStringNotContainsString('Sensitive clinical detail', $message->last_error);
        self::assertStringNotContainsString('Sensitive clinical detail', $output);
    }

    private function destinationConfig(bool $enabled): array
    {
        return [
            'enabled' => $enabled,
            'contract_approved' => $enabled,
            'supports_idempotency' => $enabled,
            'url' => $enabled ? 'https://interop.example.test/exchange' : null,
            'allowed_hosts' => $enabled ? ['interop.example.test'] : [],
            'token' => 'test-token',
            'headers' => [],
            'connect_timeout' => 5,
            'timeout' => 20,
        ];
    }

    private function createMessage(
        string $status,
        int $attempts,
        ?\Illuminate\Support\Carbon $availableAt = null,
        ?\Illuminate\Support\Carbon $updatedAt = null
    ): HealthExchangeMessage {
        $message = HealthExchangeMessage::query()->create([
            'doctor_id' => 1,
            'destination' => 'sepas',
            'event_type' => 'appointment.booked',
            'idempotency_key' => hash('sha256', uniqid('dispatch-test-', true)),
            'status' => $status,
            'payload' => ['test' => 'payload'],
            'attempts' => $attempts,
            'available_at' => $availableAt,
            'created_at' => now(),
        ]);

        if ($updatedAt !== null) {
            DB::table('health_exchange_messages')
                ->where('id', $message->id)
                ->update(['updated_at' => $updatedAt]);
            $message->refresh();
        }

        return $message;
    }
}
