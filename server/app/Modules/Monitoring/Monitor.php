<?php

namespace App\Modules\Monitoring;

use App\Modules\Monitoring\Checks\Check;
use App\Modules\Monitoring\Checks\DatabaseHealth;
use App\Modules\Monitoring\Checks\Hosts;
use App\Modules\Monitoring\Checks\LinkQueue;
use App\Modules\Monitoring\Checks\Queues;
use App\Modules\Monitoring\Checks\Stores;
use App\Modules\Monitoring\Checks\WalArchive;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs every REC-5 check (Q-191, Q-207, Q-210). A check that throws is itself a failure, so a
 * broken check cannot hide what it watches.
 */
class Monitor
{
    /** @var list<class-string<Check>> */
    private const CHECKS = [DatabaseHealth::class, WalArchive::class, Hosts::class, Queues::class, Stores::class, LinkQueue::class];

    public function __construct(private readonly Container $container) {}

    /** @return array<string, string> key => message */
    public function failures(): array
    {
        $failures = [];

        foreach (self::CHECKS as $class) {
            try {
                $failures += $this->container->make($class)->failures();
            } catch (Throwable $e) {
                $name = class_basename($class);
                Log::error("Monitoring check {$name} failed to run", ['exception' => $e]);
                $failures['check:'.$name] = "The {$name} check could not run: ".strtok($e->getMessage(), "\n");
            }
        }

        return $failures;
    }
}
