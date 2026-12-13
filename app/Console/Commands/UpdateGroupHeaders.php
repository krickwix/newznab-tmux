<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\UsenetGroup;
use App\Services\Binaries\BinariesService;
use App\Services\NNTP\NNTPService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class UpdateGroupHeaders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * Several groups may be given: the binaries lane runs every small group
     * of a cycle in one child, so the ~0.3 CPU-s artisan boot is paid once
     * instead of once per group. One NNTP connection serves the whole batch.
     *
     * @var string
     */
    protected $signature = 'group:update-headers
        {group* : Group name(s)}
        {--time-budget=0 : Seconds after which the remaining groups are left for the next cycle (0 = no limit)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update the article headers of one or more groups';

    private ?NNTPService $nntp = null;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $names = array_values(array_unique(array_filter(
            array_map('trim', (array) $this->argument('group')),
            static fn (string $name): bool => $name !== '',
        )));
        $budget = max(0.0, (float) filter_var($this->option('time-budget'), FILTER_VALIDATE_FLOAT, ['options' => ['default' => 0.0]]));
        $startedAt = microtime(true);
        $failed = [];
        $connectFailed = false;

        foreach ($names as $position => $groupName) {
            if ($budget > 0 && $position > 0 && (microtime(true) - $startedAt) >= $budget) {
                $skipped = array_slice($names, $position);
                $message = sprintf(
                    'group:update-headers time budget of %ss spent; left for the next cycle: %s',
                    $budget,
                    implode(', ', $skipped),
                );
                Log::warning($message);
                $this->warn($message);
                break;
            }

            try {
                $groupMySQL = $this->loadGroup($groupName);
                if ($groupMySQL === null) {
                    $this->error("Group not found: {$groupName}");
                    $failed[] = $groupName;

                    continue;
                }

                try {
                    $nntp = $this->nntp();
                } catch (\Throwable $e) {
                    $connectFailed = true;
                    throw $e;
                }

                $this->updateOneGroup($nntp, $groupMySQL);
            } catch (\Throwable $e) {
                $failed[] = $groupName;
                Log::error('group:update-headers failed for '.$groupName.': '.$e->getMessage());
                Log::error($e->getTraceAsString());
                $this->error($e->getMessage());

                if ($connectFailed) {
                    // Could not connect: every remaining group would wait on
                    // the same dead server. Leave them for the next cycle.
                    $skipped = array_slice($names, $position + 1);
                    if ($skipped !== []) {
                        $this->error('Skipping, no usenet connection: '.implode(', ', $skipped));
                    }
                    break;
                }

                // The connection may be in an unknown state after a failure
                // part way through a group; close it without a QUIT round
                // trip and open a fresh one for the next.
                $this->dropNntp(force: true);
            }
        }

        $this->dropNntp();

        if ($failed !== [] && count($names) > 1) {
            $this->error('group:update-headers failed for: '.implode(', ', $failed));
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function loadGroup(string $groupName): ?array
    {
        $group = UsenetGroup::getByName($groupName);

        return $group?->toArray();
    }

    /**
     * @param  array<string, mixed>  $groupMySQL
     */
    protected function updateOneGroup(NNTPService $nntp, array $groupMySQL): void
    {
        // A fresh service per group: it keeps per-group part-repair state.
        $binaries = new BinariesService;
        $binaries->setNntp($nntp);
        $binaries->updateGroup($groupMySQL);
    }

    /**
     * Open the usenet connection.
     */
    protected function connectNntp(): NNTPService
    {
        $nntp = new NNTPService;

        $connectResult = config('nntmux_nntp.use_alternate_nntp_server') === true
            ? $nntp->doConnect(false, true)
            : $nntp->doConnect();

        if ($connectResult !== true) {
            $errorMessage = 'Unable to connect to usenet.';
            if (NNTPService::isError($connectResult)) {
                $errorMessage .= ' Error: '.$connectResult->getMessage();
            }
            throw new \Exception($errorMessage);
        }

        return $nntp;
    }

    private function nntp(): NNTPService
    {
        return $this->nntp ??= $this->connectNntp();
    }

    private function dropNntp(bool $force = false): void
    {
        if ($this->nntp === null) {
            return;
        }
        try {
            $this->nntp->doQuit($force);
        } catch (\Throwable) {
            // Best effort: the process is about to drop the socket anyway.
        }
        $this->nntp = null;
    }
}
