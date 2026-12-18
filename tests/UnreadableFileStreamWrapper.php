<?php

declare(strict_types=1);

namespace OpenAPITools\Tests\Generator\Templates;

use AllowDynamicProperties;

/**
 * Stream wrapper stub listing a single regular file that can't be opened, so `file()` returns `false` for it, even
 * when the tests run as `root`. PHP sets a `context` property on every instance, hence `AllowDynamicProperties`.
 *
 * phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps
 */
#[AllowDynamicProperties]
final class UnreadableFileStreamWrapper
{
    public const string PROTOCOL        = 'unreadable-file';
    private const string FILE_NAME      = 'unreadable.md';
    private const int REGULAR_FILE_MODE = 0100644;

    private bool $listed = false;

    public function dir_opendir(): bool
    {
        return true;
    }

    public function dir_readdir(): string|false
    {
        if ($this->listed) {
            return false;
        }

        $this->listed = true;

        return self::FILE_NAME;
    }

    public function dir_rewinddir(): bool
    {
        $this->listed = false;

        return true;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    /** @return array{mode: int} */
    public function url_stat(): array
    {
        return ['mode' => self::REGULAR_FILE_MODE];
    }

    public function stream_open(): bool
    {
        return false;
    }
}
