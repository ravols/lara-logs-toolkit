<?php

namespace Ravols\LaraLogsToolkit\Tools;

use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

class LogReader
{
    private const RECORD_HEADER_PATTERN = '/^\[.*?\]\s+\w+\.(ERROR|INFO|WARNING|CRITICAL|ALERT|EMERGENCY|DEBUG|NOTICE):/';

    protected LoggerInterface $logger;

    public function setLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Get the log file content
     *
     * @deprecated Loads the whole file into memory. Use getLastLogEntry() or getLastRecord(), which stream the file.
     *
     * @return string|null Log file content or null if file not found
     */
    public function getLogContent(): ?string
    {
        $logAnalyser = new LogAnalyser();
        $logFilePath = $logAnalyser->setLogger($this->logger)->getLogFilePath();

        if ($logFilePath === null || ! file_exists($logFilePath)) {
            return null;
        }

        $content = file_get_contents($logFilePath);

        if ($content === false || empty($content)) {
            return null;
        }

        return $content;
    }

    /**
     * Get the last log entry of a specific level from the log file.
     * The file is streamed line by line, so only one entry is held in memory.
     *
     * @param string $level Log level (ERROR, INFO, WARNING, etc.)
     * @param bool $withStackTrace If true, includes stack trace
     * @return string|null The last log entry or null
     */
    public function getLastLogEntry(string $level, bool $withStackTrace = false): ?string
    {
        $lines = $this->streamLogLines();

        return $lines === null ? null : $this->findLastEntry($lines, strtoupper($level), $withStackTrace);
    }

    /**
     * Get the last log entry of any level from the log file.
     * The file is streamed line by line, so only one entry is held in memory.
     *
     * @param bool $withStackTrace If true, includes stack trace
     * @return string|null The last log entry or null
     */
    public function getLastRecord(bool $withStackTrace = false): ?string
    {
        $lines = $this->streamLogLines();

        return $lines === null ? null : $this->findLastEntry($lines, null, $withStackTrace);
    }

    /**
     * Extract the last log entry of a specific level
     *
     * @param string $content Log file content
     * @param string $level Log level (ERROR, INFO, WARNING, etc.)
     * @param bool $withStackTrace If true, includes stack trace
     * @return string|null The last log entry or null
     */
    public function extractLastLogEntry(string $content, string $level, bool $withStackTrace = false): ?string
    {
        return $this->findLastEntry(explode("\n", $content), strtoupper($level), $withStackTrace);
    }

    /**
     * Extract the last log entry of any level
     *
     * @param string $content Log file content
     * @param bool $withStackTrace If true, includes stack trace
     * @return string|null The last log entry or null
     */
    public function extractLastRecord(string $content, bool $withStackTrace = false): ?string
    {
        return $this->findLastEntry(explode("\n", $content), null, $withStackTrace);
    }

    protected function streamLogLines(): ?\SplFileObject
    {
        $logFilePath = (new LogAnalyser())->setLogger($this->logger)->getLogFilePath();

        if ($logFilePath === null || ! is_file($logFilePath) || ! is_readable($logFilePath)) {
            return null;
        }

        $file = new \SplFileObject($logFilePath);
        $file->setFlags(\SplFileObject::DROP_NEW_LINE);

        return $file;
    }

    /**
     * Walk the lines once, keeping only the latest matching entry: its first line plus,
     * when a stack trace is wanted, the lines after it up to the next record header
     * (an entry never extends past one).
     *
     * @param iterable<string> $lines Log file lines
     * @param string|null $level Upper-case log level, or null for any level
     * @param bool $withStackTrace If true, includes stack trace
     * @return string|null The last log entry or null
     */
    protected function findLastEntry(iterable $lines, ?string $level, bool $withStackTrace): ?string
    {
        $levelPattern = $level !== null ? preg_quote($level, '/') : '(ERROR|INFO|WARNING|CRITICAL|ALERT|EMERGENCY|DEBUG|NOTICE)';
        $pattern = '/\[.*?\]\s+\w+\.' . $levelPattern . ':/';

        $entry = null;
        $collecting = false;

        foreach ($lines as $line) {
            if (preg_match($pattern, $line)) {
                $entry = [$line];
                $collecting = $withStackTrace;

                continue;
            }

            if (! $collecting) {
                continue;
            }

            if (preg_match(self::RECORD_HEADER_PATTERN, $line)) {
                $collecting = false;

                continue;
            }

            $entry[] = $line;
        }

        if ($entry === null) {
            return null;
        }

        if (! $withStackTrace) {
            return $this->extractLogMessage($entry[0], $level);
        }

        $endIndex = $this->findLogEntryEndIndex($entry, 0);

        return trim(implode("\n", array_slice($entry, 0, $endIndex + 1)));
    }

    /**
     * Find the end index of a log entry (where stack trace ends)
     *
     * @param array<string> $lines Log file lines
     * @param int $startIndex Start index of the log entry
     * @return int End index
     */
    protected function findLogEntryEndIndex(array $lines, int $startIndex): int
    {
        $inStackTrace = false;
        $endIndex = $startIndex;
        $consecutiveEmptyLines = 0;

        for ($i = $startIndex + 1; $i < count($lines); $i++) {
            $line = $lines[$i];
            $trimmedLine = trim($line);

            if (Str::contains(Str::lower($line), '[stack trace]')) {
                $inStackTrace = true;
                $endIndex = $i;
                $consecutiveEmptyLines = 0;

                continue;
            }

            if ($inStackTrace) {
                if (Str::match('/^#\d+\s+/', $trimmedLine) || (Str::startsWith($trimmedLine, '{') && Str::endsWith($trimmedLine, '}'))) {
                    $endIndex = $i;
                    $consecutiveEmptyLines = 0;

                    continue;
                }

                if ($trimmedLine === '') {
                    $consecutiveEmptyLines++;
                    if ($consecutiveEmptyLines >= 2) {
                        break;
                    }

                    continue;
                }

                if (Str::match(self::RECORD_HEADER_PATTERN, $line)) {
                    break;
                }

                $endIndex = $i;
                $consecutiveEmptyLines = 0;
            } else {
                if (Str::match(self::RECORD_HEADER_PATTERN, $line)) {
                    break;
                }

                if ($trimmedLine !== '') {
                    $endIndex = $i;
                }
            }
        }

        return $endIndex;
    }

    /**
     * Extract log message from a log line
     *
     * @param string $line Log line
     * @param string|null $level Log level (optional, for more specific extraction)
     * @return string|null Extracted log message
     */
    protected function extractLogMessage(string $line, ?string $level = null): ?string
    {
        $levelPattern = $level !== null ? preg_quote($level, '/') : '(?:ERROR|INFO|WARNING|CRITICAL|ALERT|EMERGENCY|DEBUG|NOTICE)';
        $pattern = '/\[.*?\]\s+\w+\.' . $levelPattern . ':\s*(.+)/';

        $message = Str::match($pattern, $line);

        if ($message === null) {
            return null;
        }

        $message = trim($message);

        return Str::contains($message, '{"exception"')
            ? trim(Str::before($message, '{"exception"'))
            : $message;
    }
}
