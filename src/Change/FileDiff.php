<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/** One file's worth of proposed change. */
final class FileDiff
{
    public const ADD = 'add';
    public const MODIFY = 'modify';
    public const DELETE = 'delete';

    /**
     * @param string $path        Relative to the application root.
     * @param string $operation   One of the constants above.
     * @param string $unified     Unified diff text, or a note when the file is binary.
     * @param bool   $truncated   The unified text is cut short: the person could not see it all.
     * @param bool   $containsNul A text file with NUL bytes in it.
     * @param string $addedText   Raw bytes of every added line (the whole new file when binary),
     *                            kept for the secret scan and never sent to the browser.
     * @param string $removedText Raw bytes of every removed line (the whole old file when binary).
     */
    public function __construct(
        public readonly string $path,
        public readonly string $operation,
        public readonly ?string $beforeSha,
        public readonly ?string $afterSha,
        public readonly int $linesAdded,
        public readonly int $linesRemoved,
        public readonly string $unified,
        public readonly bool $isBinary = false,
        public readonly bool $truncated = false,
        public readonly bool $containsNul = false,
        public readonly ?string $addedText = null,
        public readonly ?string $removedText = null
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'operation' => $this->operation,
            'before_sha' => $this->beforeSha,
            'after_sha' => $this->afterSha,
            'lines_added' => $this->linesAdded,
            'lines_removed' => $this->linesRemoved,
            'unified' => $this->unified,
            'is_binary' => $this->isBinary,
            'truncated' => $this->truncated,
            'contains_nul' => $this->containsNul,
        ];
    }
}
