<?php

namespace Tests\Support;

use App\Support\Ops\BackupFreshness;

/** A BackupFreshness whose answer the test chooses (the real engine replaces the default binding, docs/09 §6). */
final class FakeBackups implements BackupFreshness
{
    private function __construct(private readonly bool $fresh) {}

    /** Binds a fake that reports a verified backup within the window, or none. */
    public static function bind(bool $fresh): void
    {
        app()->instance(BackupFreshness::class, new self($fresh));
    }

    public function hasVerifiedBackupWithin(int $minutes): bool
    {
        return $this->fresh;
    }
}
