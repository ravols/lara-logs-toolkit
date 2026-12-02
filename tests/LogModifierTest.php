<?php

use Illuminate\Support\Facades\Log;
use Ravols\LaraLogsToolkit\Enums\DeleteLogAction;
use Ravols\LaraLogsToolkit\LaraLogsToolkit;
use Ravols\LaraLogsToolkit\Tools\LogAnalyser;
use Ravols\LaraLogsToolkit\Tools\LogModifier;

beforeEach(function (): void {
    $this->channelName = 'single';
    $this->logger = Log::channel($this->channelName);
    $this->logModifier = new LogModifier();
    $this->logModifier->setLogger($this->logger);
});

it('can delete all logs after adding log entries', function (): void {
    // Add some log entries
    $testMessage = 'Test log message for deletion';
    Log::channel($this->channelName)->info($testMessage);
    Log::channel($this->channelName)->error('Another test error message');
    Log::channel($this->channelName)->warning('Test warning message');

    // Verify logs exist by checking the log file
    $logAnalyser = new LogAnalyser();
    $logFile = $logAnalyser->setLogger($this->logger)->getLogFilePath();

    expect($logFile)->not->toBeNull()
        ->and(file_exists($logFile))->toBeTrue();

    $logContent = file_get_contents($logFile);
    expect($logContent)->toContain($testMessage);

    // Delete all logs
    $this->logModifier->delete(DeleteLogAction::ALL);

    // Verify the log file is deleted
    expect(file_exists($logFile))->toBeFalse();
});

it('can delete latest record after adding log entries', function (): void {
    // Add some log entries
    $testMessage = 'Test log message for latest deletion';
    Log::channel($this->channelName)->info($testMessage);

    // Verify log exists
    $logAnalyser = new LogAnalyser();
    $logFile = $logAnalyser->setLogger($this->logger)->getLogFilePath();

    expect($logFile)->not->toBeNull()
        ->and(file_exists($logFile))->toBeTrue();

    $logContent = file_get_contents($logFile);
    expect($logContent)->toContain($testMessage);

    // Delete latest record (which deletes the entire file based on current implementation)
    $this->logModifier->delete(DeleteLogAction::LATEST);

    // Verify the log file is deleted
    expect(file_exists($logFile))->toBeFalse();
});

describe('only touches the channel\'s own files', function (): void {
    beforeEach(function (): void {
        $this->logDir = storage_path('logs');
        $this->files = [
            'daily-old' => $this->logDir . '/laravel-2026-11-30.log',
            'daily-new' => $this->logDir . '/laravel-2026-12-01.log',
            'other-daily' => $this->logDir . '/laravel-worker-2026-12-01.log',
            'other' => $this->logDir . '/other.log',
        ];

        @unlink($this->logDir . '/laravel.log');

        foreach ($this->files as $file) {
            file_put_contents($file, "[2026-12-01 10:00:00] testing.INFO: entry\n");
        }

        touch($this->files['daily-old'], strtotime('2026-11-30 12:00:00'));
        touch($this->files['daily-new'], strtotime('2026-12-01 12:00:00'));
        touch($this->files['other-daily'], strtotime('2026-12-01 13:00:00'));
        touch($this->files['other'], strtotime('2026-12-01 14:00:00'));
    });

    afterEach(function (): void {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    });

    it('deletes all rotated files of a daily channel and nothing else', function (): void {
        (new LogModifier())->setLogger(Log::channel('daily'))->delete(DeleteLogAction::ALL);

        expect(file_exists($this->files['daily-old']))->toBeFalse()
            ->and(file_exists($this->files['daily-new']))->toBeFalse()
            ->and(file_exists($this->files['other-daily']))->toBeTrue()
            ->and(file_exists($this->files['other']))->toBeTrue();
    });

    it('deletes only the most recent file of a daily channel', function (): void {
        (new LogModifier())->setLogger(Log::channel('daily'))->delete(DeleteLogAction::LATEST);

        expect(file_exists($this->files['daily-new']))->toBeFalse()
            ->and(file_exists($this->files['daily-old']))->toBeTrue()
            ->and(file_exists($this->files['other-daily']))->toBeTrue()
            ->and(file_exists($this->files['other']))->toBeTrue();
    });

    it('deletes nothing when a single channel has no file of its own', function (DeleteLogAction $action): void {
        (new LogModifier())->setLogger(Log::channel('single'))->delete($action);

        foreach ($this->files as $file) {
            expect(file_exists($file))->toBeTrue();
        }
    })->with([DeleteLogAction::LATEST, DeleteLogAction::ALL]);

    it('does not read another channel\'s file when a single channel has no file', function (): void {
        $analysis = (new LaraLogsToolkit())->getLogAnalysis(Log::channel('single'));

        expect($analysis->getTotal())->toBe(0);
    });
});
