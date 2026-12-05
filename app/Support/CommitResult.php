<?php

namespace App\Support;

/** Outcome of a Commit: the replay-safe response and the created or changed record. */
final class CommitResult
{
    /**
     * @param  array<string, mixed>  $response
     */
    public function __construct(
        public readonly array $response,
        public readonly ?string $resultType = null,
        public readonly ?int $resultId = null,
        public readonly bool $replayed = false,
    ) {}
}
