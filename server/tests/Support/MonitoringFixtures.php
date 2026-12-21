<?php

namespace Tests\Support;

use App\Modules\Monitoring\Monitor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Fixtures for the monitoring checks (REC-5; Q-191, Q-206, Q-207, Q-210). Inbox and posting rows,
 * reconciliation runs and host reports are written through the superuser fixture connection,
 * as the stages that write them in production are tested elsewhere.
 */
trait MonitoringFixtures
{
    /**
     * The failures the monitor finds now, key => message.
     *
     * @return array<string, string>
     */
    protected function failures(): array
    {
        return app(Monitor::class)->failures();
    }

    /**
     * The failures of one check: those whose key is the check's name or starts with "{check}:".
     *
     * @return array<string, string>
     */
    protected function failing(string $check): array
    {
        return array_filter(
            $this->failures(),
            fn (string $key) => $key === $check || str_starts_with($key, $check.':'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    protected function syncedAt(array $tenant, array $device, ?CarbonImmutable $at): void
    {
        $this->fixture()->update(
            'update devices set last_synced_at = ? where tenant_id = ? and id = ?',
            [$at?->toIso8601String(), $tenant['tenant_id'], $device['device_id']],
        );
    }

    protected function registeredAt(array $tenant, array $device, CarbonImmutable $at): void
    {
        $this->fixture()->update(
            'update device_epochs set registered_at = ? where tenant_id = ? and device_id = ?',
            [$at->toIso8601String(), $tenant['tenant_id'], $device['device_id']],
        );
    }

    protected function setPaidThrough(array $tenant, ?string $date): void
    {
        $this->fixture()->update('update tenants set paid_through_date = ? where id = ?', [$date, $tenant['tenant_id']]);
    }

    /** An inbox row with its posting status, received at $receivedAt. */
    protected function inboxRow(array $tenant, array $device, int $sequence, string $status, CarbonImmutable $receivedAt, ?string $reviewReason = null): int
    {
        $bytes = '{"doc":"'.$sequence.'"}';
        $id = $this->fixture()->selectOne(
            "insert into inbox (tenant_id, legal_entity_id, branch_id, device_id, doc_id, doc_type, schema_version, install_epoch,
                device_sequence, raw_bytes, signature, sha256, received_at)
             values (?, ?, ?, ?, ?, 'sale', 1, 1, ?, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'), ?) returning id",
            [
                $tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $device['device_id'], (string) Str::uuid7(),
                $sequence, bin2hex($bytes), str_repeat('00', 64), hash('sha256', $bytes), $receivedAt->toIso8601String(),
            ],
        )->id;

        $this->fixture()->insert(
            'insert into document_postings (tenant_id, legal_entity_id, branch_id, inbox_id, status, review_reason, attempts)
             values (?, ?, ?, ?, ?, ?, 1)',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $id, $status, $reviewReason],
        );

        return $id;
    }

    /**
     * A reconciliation run of the branch with one difference per check name given.
     *
     * @param  list<string>  $checks
     */
    protected function reconciliationRun(array $tenant, array $checks, CarbonImmutable $at, string $trigger = 'nightly'): int
    {
        $runId = $this->fixture()->selectOne(
            'insert into reconciliation_runs (tenant_id, legal_entity_id, branch_id, started_at, finished_at, trigger, started_by_user_id, difference_count)
             values (?, ?, ?, ?, ?, ?, ?, ?) returning id',
            [
                $tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $at->toIso8601String(), $at->toIso8601String(), $trigger,
                $trigger === 'manual' ? $this->makeUser($tenant, 'owner', 'owner-'.uniqid().'@'.$tenant['slug'].'.example') : null, count($checks),
            ],
        )->id;

        foreach ($checks as $check) {
            $this->fixture()->insert(
                "insert into reconciliation_differences (tenant_id, legal_entity_id, branch_id, run_id, check_name, subject, expected, found, details)
                 values (?, ?, ?, ?, ?, 'product 1 saleable', '10', '9', '{}')",
                [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $runId, $check],
            );
        }

        return $runId;
    }

    /** @param  array<string, mixed>  $columns */
    protected function hostReport(string $host, array $columns = []): void
    {
        $columns += ['reported_at' => CarbonImmutable::now()->toIso8601String()];
        $names = implode(', ', array_keys($columns));
        $marks = implode(', ', array_fill(0, count($columns), '?'));
        $updates = implode(', ', array_map(fn ($c) => "{$c} = excluded.{$c}", array_keys($columns)));

        $this->fixture()->insert(
            "insert into host_status (host, {$names}) values (?, {$marks}) on conflict (host) do update set {$updates}",
            [$host, ...array_values(array_map(fn ($v) => $v instanceof CarbonImmutable ? $v->toIso8601String() : $v, $columns))],
        );
    }
}
