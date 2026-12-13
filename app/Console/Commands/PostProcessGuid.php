<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Settings;
use App\Services\AdditionalProcessing\AdditionalProcessingOrchestrator;
use App\Services\NfoService;
use App\Services\NNTP\NNTPService;
use App\Services\PostProcessService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PostProcessGuid extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'postprocess:guid
                            {type : Type: additional, nfo, movie, tv, anime, books, music, console, or games}
                            {guid : First character of release guid (a-f, 0-9), or a comma-separated list of them (e.g. 0,3,a) processed serially}
                            {renamed? : For movie/tv: process renamed only (optional)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Post process releases by GUID character';

    private ?NNTPService $nntp = null;

    public function __construct(
        private readonly PostProcessService $postProcessService,
        private readonly AdditionalProcessingOrchestrator $additionalProcessor
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * Several bucket chars can share one invocation so the runner pays the
     * PHP bootstrap and NNTP login once per child instead of once per bucket.
     * Buckets run serially; a failure in one is reported and the remaining
     * buckets still run.
     */
    public function handle(): int
    {
        $type = (string) $this->argument('type');
        $guids = self::parseGuidList((string) $this->argument('guid'));
        $renamed = $this->argument('renamed') ?? '';

        if ($guids === null) {
            $this->error('GUID character must be a-f or 0-9.');

            return self::FAILURE;
        }

        $status = self::SUCCESS;
        foreach ($guids as $guid) {
            if ($this->processBucket($type, $guid, $renamed) !== self::SUCCESS) {
                $status = self::FAILURE;
            }
        }

        return $status;
    }

    /**
     * Split the guid argument into validated, de-duplicated bucket chars.
     *
     * @return list<string>|null null when any entry is not a single a-f/0-9 char
     */
    public static function parseGuidList(string $argument): ?array
    {
        $chars = [];
        foreach (explode(',', $argument) as $char) {
            if (! self::isValidChar($char)) {
                return null;
            }
            $chars[$char] = true;
        }

        return array_map('strval', array_keys($chars));
    }

    private function processBucket(string $type, string $guid, string $renamed): int
    {
        try {
            match ($type) {
                'additional' => $this->processAdditional($guid),
                'nfo' => $this->processNfo($guid),
                'movie' => $this->postProcessService->processMovies('', $guid, $renamed),
                'tv' => $this->postProcessService->processTv('', $guid, $renamed),
                'anime' => $this->postProcessService->processAnime('', $guid),
                'books' => $this->postProcessService->processBooks('', $guid),
                'music' => $this->postProcessService->processMusic('', $guid),
                'console' => $this->postProcessService->processConsoles('', $guid),
                'games' => $this->postProcessService->processGames('', $guid),
                default => throw new \InvalidArgumentException(
                    'Invalid type. Must be: additional, nfo, movie, tv, anime, books, music, console, or games.'
                ),
            };

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error($e->getTraceAsString());
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Process additional data for releases.
     */
    private function processAdditional(string $guid): void
    {
        try {
            $this->additionalProcessor->start('', $guid);
        } finally {
            $this->additionalProcessor->finish();
        }
    }

    /**
     * Process NFO files for releases.
     */
    private function processNfo(string $guid): void
    {
        // One NNTP login per invocation, shared by every bucket in the list.
        $this->nntp ??= $this->getNntp();
        (new NfoService)->processNfoFiles(
            $this->nntp,
            '',
            $guid,
            (bool) Settings::settingValue('lookupimdb'),
            (bool) Settings::settingValue('lookuptv')
        );
    }

    /**
     * Check if the character contains a-f or 0-9.
     */
    private static function isValidChar(string $char): bool
    {
        return \in_array(
            $char,
            ['a', 'b', 'c', 'd', 'e', 'f', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            true
        );
    }

    /**
     * Get NNTP connection.
     */
    private function getNntp(): NNTPService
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
            throw new \RuntimeException($errorMessage);
        }

        return $nntp;
    }
}
