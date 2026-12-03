<?php

namespace Magpie\WordPress;

use Throwable;

/**
 * Turns a Throwable into the frame list Magpie stores, oldest call first.
 */
final class Stacktrace
{
    /** @var array<string, list<string>|null> */
    private $files = [];

    /** @var list<string> */
    private $inAppInclude;

    /** @var list<string> */
    private $inAppExclude;

    /** @var int */
    private $contextLines;

    /** @var int */
    private $maxFrames;

    /**
     * @param  list<string>  $inAppInclude
     * @param  list<string>  $inAppExclude
     * @param  int  $maxFrames  Frames nearest the throw site to keep; 0 keeps every frame.
     */
    public function __construct(array $inAppInclude = [], array $inAppExclude = [], int $contextLines = 5, int $maxFrames = 100)
    {
        $this->inAppInclude = $inAppInclude;
        $this->inAppExclude = $inAppExclude;
        $this->contextLines = $contextLines;
        $this->maxFrames = $maxFrames;
    }

    /**
     * @param  int  $skip  Innermost trace entries to leave out, such as the error handler's own call.
     * @return list<array<string, mixed>>
     */
    public function frames(Throwable $e, int $skip = 0): array
    {
        $trace = array_slice($e->getTrace(), $skip);
        $locations = array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $trace);

        if ($this->maxFrames > 0) {
            $locations = array_slice($locations, 0, $this->maxFrames);
        }

        $frames = [];

        foreach ($locations as $i => $location) {
            // A call site lives inside the function of the next trace entry up the stack.
            $enclosing = $trace[$i] ?? null;
            $file = $location['file'] ?? '[internal]';
            $line = (int) ($location['line'] ?? 0);

            $frame = [
                'filename' => $file,
                'lineno' => $line,
                'function' => $enclosing ? ($enclosing['class'] ?? '').($enclosing['type'] ?? '').($enclosing['function'] ?? '') : null,
                'in_app' => $this->inApp($file),
            ];

            if ($file !== '[internal]' && $line > 0) {
                $frame += $this->sourceContext($file, $line);
            }

            $frames[] = array_filter($frame, static function ($v) {
                return $v !== null;
            });
        }

        return array_reverse($frames);
    }

    private function inApp(string $file): bool
    {
        if ($file === '[internal]') {
            return false;
        }

        $path = self::normalise($file);

        foreach ($this->inAppExclude as $excluded) {
            if (self::under($path, self::normalise($excluded))) {
                return false;
            }
        }
        foreach ($this->inAppInclude as $included) {
            if (self::under($path, self::normalise($included))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function sourceContext(string $file, int $line): array
    {
        if ($this->contextLines < 1) {
            return [];
        }

        if (! array_key_exists($file, $this->files)) {
            $lines = is_readable($file) ? @file($file, FILE_IGNORE_NEW_LINES) : false;
            $this->files[$file] = $lines ?: null;
        }

        $lines = $this->files[$file];

        if ($lines === null || ! isset($lines[$line - 1])) {
            return [];
        }

        $start = max(0, $line - 1 - $this->contextLines);

        return [
            'pre_context' => array_slice($lines, $start, $line - 1 - $start),
            'context_line' => $lines[$line - 1],
            'post_context' => array_slice($lines, $line, $this->contextLines),
        ];
    }

    public static function normalise(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /** Whether $path is $dir or inside it. Both already normalised. */
    public static function under(string $path, string $dir): bool
    {
        return $dir !== '' && ($path === $dir || strncmp($path, $dir.'/', strlen($dir) + 1) === 0);
    }
}
