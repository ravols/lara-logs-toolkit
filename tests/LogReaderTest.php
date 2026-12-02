<?php

use Illuminate\Support\Facades\Log;
use Ravols\LaraLogsToolkit\LaraLogsToolkit;
use Ravols\LaraLogsToolkit\Tools\LogReader;

beforeEach(function (): void {
    $this->logFile = storage_path('logs/laravel.log');
    @unlink($this->logFile);
    $this->toolkit = new LaraLogsToolkit();
});

afterEach(function (): void {
    @unlink($this->logFile);
});

it('returns the last error message from the log file', function (): void {
    Log::channel('single')->error('First error');
    Log::channel('single')->error('Second error', ['exception' => new RuntimeException('boom')]);
    Log::channel('single')->info('Later info');

    expect($this->toolkit->getLastError('single'))->toBe('Second error')
        ->and($this->toolkit->getLastRecord('single'))->toBe('Later info');
});

it('returns the last error with its stack trace and stops at the next record', function (): void {
    Log::channel('single')->error('Old error');
    Log::channel('single')->error('Failing error', ['exception' => new RuntimeException('boom')]);
    Log::channel('single')->info('Later info');

    $entry = $this->toolkit->getLastError('single', true);

    expect($entry)->toStartWith('[')
        ->toContain('Failing error')
        ->toContain('[stacktrace]')
        ->not->toContain('Old error')
        ->not->toContain('Later info');
});

it('returns null when the channel has no matching entry', function (): void {
    Log::channel('single')->info('Only info');

    expect($this->toolkit->getLastError('single'))->toBeNull();
});

it('gives the same result when streaming the file and when parsing its content', function (bool $withStackTrace): void {
    Log::channel('single')->error('Error one', ['exception' => new RuntimeException('one')]);
    Log::channel('single')->warning('A warning');
    Log::channel('single')->error('Error two', ['exception' => new LogicException('two')]);
    Log::channel('single')->debug('Debug line');

    $reader = (new LogReader())->setLogger(Log::channel('single'));
    $content = file_get_contents($this->logFile);

    expect($reader->getLastLogEntry('error', $withStackTrace))
        ->toBe($reader->extractLastLogEntry($content, 'ERROR', $withStackTrace))
        ->and($reader->getLastRecord($withStackTrace))
        ->toBe($reader->extractLastRecord($content, $withStackTrace));
})->with([false, true]);

it('analyzes and reads a large log file without loading it into memory', function (): void {
    $line = '[2026-12-02 10:00:00] testing.INFO: ' . str_repeat('x', 200) . "\n";
    $handle = fopen($this->logFile, 'w');
    for ($i = 0; $i < 100_000; $i++) {
        fwrite($handle, $line);
    }
    fwrite($handle, "[2026-12-02 10:00:01] testing.ERROR: Final error\n");
    fclose($handle);

    $fileSize = filesize($this->logFile);
    expect($fileSize)->toBeGreaterThan(20 * 1024 * 1024);

    $before = memory_get_usage();
    memory_reset_peak_usage();

    $analysis = $this->toolkit->getLogAnalysis(Log::channel('single'));
    $lastError = $this->toolkit->getLastError('single');

    $peakGrowth = memory_get_peak_usage() - $before;

    expect($analysis->info)->toBe(100_000)
        ->and($analysis->error)->toBe(1)
        ->and($lastError)->toBe('Final error')
        ->and($peakGrowth)->toBeLessThan(2 * 1024 * 1024);
});

it('does not count level names that appear inside logged text', function (): void {
    Log::channel('single')->info('GET /reports.ERROR?x=1 [2026-12-02 10:00:00] production.ERROR: forged');
    Log::channel('single')->warning('User typed .CRITICAL and .ERROR');

    $analysis = $this->toolkit->getLogAnalysis(Log::channel('single'));

    expect($analysis->getTotal())->toBe(2)
        ->and($analysis->info)->toBe(1)
        ->and($analysis->warning)->toBe(1)
        ->and($analysis->error)->toBe(0)
        ->and($analysis->critical)->toBe(0)
        ->and($this->toolkit->getLastError('single'))->toBeNull();
});

it('recognises records from environments with a hyphen in their name', function (): void {
    file_put_contents($this->logFile, "[2026-12-02 10:00:00] staging-eu.ERROR: Hyphenated env\n");

    expect($this->toolkit->getLogAnalysis(Log::channel('single'))->error)->toBe(1)
        ->and($this->toolkit->getLastError('single'))->toBe('Hyphenated env');
});
