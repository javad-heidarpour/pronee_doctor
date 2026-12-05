<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HealthExchangeMessage;
use App\Services\HealthInterop\HealthExchangeGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DispatchHealthExchangeMessages extends Command
{
    protected $signature = 'health:dispatch-exchange {--limit=50} {--stale-after=30 : Minutes before an abandoned processing message can be retried}';
    protected $description = 'Dispatch pending health exchange messages to configured official gateways';

    public function handle(HealthExchangeGateway $gateway): int
    {
        $limit = max(1, min(200, (int) $this->option('limit')));
        $staleAfter = max(1, min(1440, (int) $this->option('stale-after')));
        $staleProcessingBefore = now()->subMinutes($staleAfter);

        // A blocked message is eligible again only after every explicit destination
        // gate is satisfied. Otherwise each scheduled run would retry it forever.
        $destinations = collect(config('health_interop.destinations', []));

        $retryableBlockedDestinations = $destinations
            ->filter(static fn ($destination): bool => is_array($destination)
                && (bool) ($destination['enabled'] ?? false)
                && (bool) ($destination['contract_approved'] ?? false)
                && filled($destination['url'] ?? null)
                && !empty($destination['allowed_hosts'] ?? []))
            ->keys()
            ->all();

        // Reclaiming a request after an ambiguous timeout can duplicate PHI at
        // the remote system. Require an explicitly approved idempotency contract.
        $idempotentRetryDestinations = $destinations
            ->filter(static fn ($destination): bool => is_array($destination)
                && (bool) ($destination['enabled'] ?? false)
                && (bool) ($destination['contract_approved'] ?? false)
                && (bool) ($destination['supports_idempotency'] ?? false)
                && filled($destination['url'] ?? null)
                && !empty($destination['allowed_hosts'] ?? []))
            ->keys()
            ->all();

        $ids = HealthExchangeMessage::query()
            ->where(function ($query) use (
                $retryableBlockedDestinations,
                $idempotentRetryDestinations,
                $staleProcessingBefore
            ): void {
                $query->where('status', HealthExchangeMessage::PENDING)
                    ->orWhere(function ($failed) use ($idempotentRetryDestinations): void {
                        $failed->where('status', HealthExchangeMessage::FAILED)
                            ->whereIn('destination', $idempotentRetryDestinations);
                    })->orWhere(function ($blocked) use ($retryableBlockedDestinations): void {
                    $blocked->where('status', HealthExchangeMessage::BLOCKED)
                        ->whereIn('destination', $retryableBlockedDestinations);
                })->orWhere(function ($processing) use (
                    $idempotentRetryDestinations,
                    $staleProcessingBefore
                ): void {
                    $processing->where('status', HealthExchangeMessage::PROCESSING)
                        ->whereIn('destination', $idempotentRetryDestinations)
                        ->whereNotNull('updated_at')
                        ->where('updated_at', '<=', $staleProcessingBefore);
                });
            })
            ->where(fn ($query) => $query->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($ids as $id) {
            $message = DB::transaction(function () use (
                $id,
                $retryableBlockedDestinations,
                $idempotentRetryDestinations,
                $staleProcessingBefore
            ): ?HealthExchangeMessage {
                $row = HealthExchangeMessage::query()->whereKey($id)->lockForUpdate()->first();

                if (!$row) {
                    return null;
                }

                $isRetryable = $row->status === HealthExchangeMessage::PENDING
                    || ($row->status === HealthExchangeMessage::FAILED
                        && in_array($row->destination, $idempotentRetryDestinations, true))
                    || ($row->status === HealthExchangeMessage::BLOCKED
                        && in_array($row->destination, $retryableBlockedDestinations, true))
                    || ($row->status === HealthExchangeMessage::PROCESSING
                        && in_array($row->destination, $idempotentRetryDestinations, true)
                        && $row->updated_at !== null
                        && $row->updated_at->lte($staleProcessingBefore));

                if (
                    !$isRetryable ||
                    ($row->available_at !== null && $row->available_at->isFuture())
                ) {
                    return null;
                }

                $row->update([
                    'status' => HealthExchangeMessage::PROCESSING,
                    'attempts' => $row->attempts + 1,
                ]);

                return $row->fresh();
            });

            if (!$message) {
                continue;
            }

            try {
                $result = $gateway->dispatch($message);
                $message->update([
                    'status' => HealthExchangeMessage::SENT,
                    'remote_tracking_id' => $result['tracking_id'],
                    'response_payload' => $result['response'],
                    'sent_at' => now(),
                    'last_error' => null,
                ]);
                $this->info("Message {$message->id} accepted.");
            } catch (Throwable $exception) {
                $disabled = str_contains($exception->getMessage(), 'پیکربندی یا فعال نشده');
                $errorCode = $disabled ? 'destination_not_ready' : 'dispatch_failed';

                $message->update([
                    'status' => $disabled ? HealthExchangeMessage::BLOCKED : HealthExchangeMessage::FAILED,
                    // Exception messages may contain remote details or sensitive data.
                    // Persist and display only a stable, non-sensitive error category.
                    'last_error' => $errorCode,
                    'available_at' => $disabled
                        ? null
                        : now()->addMinutes(min(360, 2 ** min(8, (int) $message->attempts))),
                ]);
                $this->warn("Message {$message->id}: {$errorCode}");
            }
        }

        return self::SUCCESS;
    }
}
