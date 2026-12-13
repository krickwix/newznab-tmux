<?php

declare(strict_types=1);

namespace Tests\Unit\Orchestrator;

use App\Services\Orchestrator\BackfillWindowPause;
use App\Services\Orchestrator\ControlProfileOverride;
use App\Services\Orchestrator\FreeAdaptiveStateStore;
use App\Services\OrchestratorStatusService;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClassConstant;

/**
 * settings.name is a varchar(25) primary key. A longer name is truncated on
 * insert, so updateOrCreate() looks up the full name, misses, inserts again and
 * hits a duplicate key on every write, while readers of the full name never
 * see a value. orchestrator_bf_window_pause_until (34) did exactly that.
 */
final class SettingNameLengthTest extends TestCase
{
    private const int MAX = 25;

    /**
     * orchestrator_* literals that are not settings rows (reason strings).
     */
    private const array NOT_SETTINGS = [
        'orchestrator_profile_unsafe',
    ];

    public function test_known_setting_constants_fit_the_column(): void
    {
        $names = [
            BackfillWindowPause::SETTING,
            ControlProfileOverride::SETTING,
            ...FreeAdaptiveStateStore::ALL,
            ...(new ReflectionClassConstant(OrchestratorStatusService::class, 'SETTING_NAMES'))->getValue(),
        ];

        $this->assertAllFit($names);
    }

    public function test_every_setting_constant_in_app_fits_the_column(): void
    {
        $names = [];
        foreach ($this->sources() as $source) {
            preg_match_all("/const\\s+(?:string\\s+)?SETTING\\s*=\\s*'([^']+)'/", $source, $m);
            array_push($names, ...$m[1]);
        }

        self::assertNotEmpty($names);
        $this->assertAllFit($names);
    }

    public function test_every_orchestrator_literal_in_app_fits_the_column(): void
    {
        $names = [];
        foreach ($this->sources() as $source) {
            preg_match_all("/['\"](orchestrator_[a-z0-9_]+)['\"]/", $source, $m);
            array_push($names, ...$m[1]);
        }

        self::assertNotEmpty($names);
        $this->assertAllFit(array_diff($names, self::NOT_SETTINGS));
    }

    public function test_every_name_written_through_settings_fits_the_column(): void
    {
        $names = [];
        foreach ($this->sources() as $source) {
            preg_match_all(
                "/(?:Settings::|table\\(['\"]settings['\"]\\))[^;]*?['\"]name['\"]\\s*(?:=>|,)\\s*'([^']+)'/s",
                $source,
                $m,
            );
            array_push($names, ...$m[1]);
        }

        self::assertNotEmpty($names);
        $this->assertAllFit($names);
    }

    /** @param  iterable<string>  $names */
    private function assertAllFit(iterable $names): void
    {
        $tooLong = [];
        foreach ($names as $name) {
            if (strlen($name) > self::MAX) {
                $tooLong[$name] = strlen($name);
            }
        }

        self::assertSame([], $tooLong, 'settings.name is varchar('.self::MAX.')');
    }

    /** @return iterable<string> */
    private function sources(): iterable
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/app'));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                yield (string) file_get_contents($file->getPathname());
            }
        }
    }
}
