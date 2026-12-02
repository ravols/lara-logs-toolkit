<?php

namespace Ravols\LaraLogsToolkit\Tools;

use Monolog\Handler\RotatingFileHandler;
use Psr\Log\LoggerInterface;
use Ravols\LaraLogsToolkit\Data\LogCountsData;

class LogAnalyser
{
    /**
     * A record header at the start of a line, e.g. "[2026-12-02 10:00:00] production.ERROR: message".
     * Group 1 is the level, group 2 the message. Anchoring to the line start keeps level names that
     * appear inside logged text (URLs, user input, exception messages) from being counted as records.
     */
    public const RECORD_HEADER_PATTERN = '/^\[[^\]]*\]\s+\S+?\.(EMERGENCY|ALERT|CRITICAL|ERROR|WARNING|NOTICE|INFO|DEBUG):\s*(.*)/';

    protected LoggerInterface $logger;
    protected array $logCounts = [
        'error' => 0,
        'info' => 0,
        'warning' => 0,
        'emergency' => 0,
        'alert' => 0,
        'critical' => 0,
        'debug' => 0,
        'notice' => 0,
    ];

    public function setLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    public function analyzeLogs(): LogCountsData
    {
        $handlers = $this->getHandlers();

        foreach ($handlers as $handler) {
            $url = $this->getHandlerUrl($handler);

            if ($url === null) {
                continue;
            }

            $filePath = $this->urlToFilePath($url);

            if (! $this->hasContent($filePath)) {
                $filePath = $this->findLatestLogFile($handler);
            }

            if ($filePath === null || ! $this->hasContent($filePath)) {
                continue;
            }

            // Stream line by line so large log files are never loaded into memory at once.
            foreach (new \SplFileObject($filePath) as $line) {
                $this->countLogLevels($line);
            }
        }

        return LogCountsData::fromArray($this->logCounts);
    }

    protected function getHandlers(): array
    {
        $monologLogger = $this->getMonologLogger();

        if ($monologLogger === null) {
            return [];
        }

        if (method_exists($monologLogger, 'getHandlers')) {
            return $monologLogger->getHandlers();
        }

        return [];
    }

    protected function getMonologLogger()
    {
        if (method_exists($this->logger, 'getHandlers')) {
            return $this->logger;
        }

        if (method_exists($this->logger, 'getLogger')) {
            return $this->logger->getLogger();
        }

        $reflection = new \ReflectionClass($this->logger);

        if ($reflection->hasMethod('getLogger')) {
            $method = $reflection->getMethod('getLogger');
            $monologLogger = $method->invoke($this->logger);

            if (is_object($monologLogger) && method_exists($monologLogger, 'getHandlers')) {
                return $monologLogger;
            }
        }

        // Try to get the underlying logger property
        if ($reflection->hasProperty('logger')) {
            $property = $reflection->getProperty('logger');
            $monologLogger = $property->getValue($this->logger);

            if (is_object($monologLogger) && method_exists($monologLogger, 'getHandlers')) {
                return $monologLogger;
            }
        }

        return null;
    }

    protected function getHandlerUrl($handler): ?string
    {
        if (! is_object($handler)) {
            return null;
        }

        if (method_exists($handler, 'getUrl')) {
            return $handler->getUrl();
        }

        $reflection = new \ReflectionClass($handler);

        if ($reflection->hasMethod('getUrl')) {
            $method = $reflection->getMethod('getUrl');

            return $method->invoke($handler);
        }

        // Try to get stream property (common in Monolog StreamHandler)
        if ($reflection->hasProperty('stream')) {
            $property = $reflection->getProperty('stream');
            $stream = $property->getValue($handler);

            if (is_resource($stream)) {
                $meta = stream_get_meta_data($stream);

                return $meta['uri'] ?? null;
            }
        }

        // Try to get url property (some handlers store URL directly)
        if ($reflection->hasProperty('url')) {
            $property = $reflection->getProperty('url');
            $url = $property->getValue($handler);

            if (is_string($url) && ! empty($url)) {
                return $url;
            }
        }

        return null;
    }

    protected function hasContent(string $filePath): bool
    {
        clearstatcache(true, $filePath);

        return is_file($filePath) && is_readable($filePath) && filesize($filePath) > 0;
    }

    protected function urlToFilePath(string $url): string
    {
        if (file_exists($url)) {
            return $url;
        }

        if (str_starts_with($url, 'file://')) {
            return substr($url, 7);
        }

        return $url;
    }

    /**
     * Existing log files written by the channel's own file handlers: the current file and,
     * for daily channels, its rotated files. Other files in the log directory are never included.
     *
     * @return array<string>
     */
    public function getChannelLogFiles(): array
    {
        $files = [];

        foreach ($this->getHandlers() as $handler) {
            $files = [...$files, ...$this->getHandlerLogFiles($handler)];
        }

        return array_values(array_unique($files));
    }

    /**
     * @return array<string>
     */
    protected function getHandlerLogFiles($handler): array
    {
        if ($handler instanceof RotatingFileHandler) {
            // Monolog's own pattern for this handler's rotated files, the one it uses to remove old ones.
            $files = glob((new \ReflectionMethod($handler, 'getGlobPattern'))->invoke($handler));

            return $files === false ? [] : array_values(array_filter($files, 'is_file'));
        }

        $url = $this->getHandlerUrl($handler);

        if ($url === null) {
            return [];
        }

        $filePath = $this->urlToFilePath($url);

        return is_file($filePath) ? [$filePath] : [];
    }

    protected function findLatestLogFile($handler): ?string
    {
        $files = $this->getHandlerLogFiles($handler);

        usort($files, fn (string $a, string $b): int => [filemtime($a), $a] <=> [filemtime($b), $b]);

        return $files === [] ? null : end($files);
    }

    protected function countLogLevels(string $line): void
    {
        if (preg_match(self::RECORD_HEADER_PATTERN, $line, $matches) === 1) {
            $this->logCounts[strtolower($matches[1])]++;
        }
    }

    public function getLogFilePath(): ?string
    {
        $handlers = $this->getHandlers();

        foreach ($handlers as $handler) {
            $url = $this->getHandlerUrl($handler);

            if ($url === null) {
                continue;
            }

            $filePath = $this->urlToFilePath($url);

            if (is_file($filePath)) {
                return $filePath;
            }

            $latestFile = $this->findLatestLogFile($handler);

            if ($latestFile !== null) {
                return $latestFile;
            }
        }

        return null;
    }
}
