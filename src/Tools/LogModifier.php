<?php

namespace Ravols\LaraLogsToolkit\Tools;

use Psr\Log\LoggerInterface;
use Ravols\LaraLogsToolkit\Enums\DeleteLogAction;

class LogModifier
{
    protected LoggerInterface $logger;

    public function setLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Delete the channel's own log files only: LATEST removes its current (or most recent) file,
     * ALL removes its current file and, for daily channels, every rotated file. Files of other
     * channels in the same directory are never touched.
     */
    public function delete(DeleteLogAction $action): void
    {
        $logAnalyser = (new LogAnalyser())->setLogger($this->logger);

        $files = match ($action) {
            DeleteLogAction::LATEST => array_filter([$logAnalyser->getLogFilePath()]),
            DeleteLogAction::ALL => $logAnalyser->getChannelLogFiles(),
        };

        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
