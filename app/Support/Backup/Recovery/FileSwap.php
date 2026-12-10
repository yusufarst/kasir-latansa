<?php

namespace App\Support\Backup\Recovery;

/**
 * The files half of a recovery's switch (docs/09 §9 step 11), with a durable journal.
 *
 * The live set moves to `.prev-<ts>/` and the restored set into the files root, one top-level entry at a
 * time, each with one rename inside the files volume. Every move is written to the journal before it is
 * made and marked done after it was seen to land, and the journal is written with fsync, so a worker that
 * dies at any point leaves enough to put every entry back. A move never replaces anything: if the target
 * exists the move is refused.
 *
 * rollback() is idempotent and checks the disk rather than trusting the journal alone: a move is undone
 * only when its target holds the entry and its source is free, and it reports success only when the
 * files root holds exactly the live entries it held before, the restored entries are back where they came
 * from and the previous folder is empty. When anything is ambiguous (both places taken, or neither) it
 * moves nothing more, deletes nothing and returns false: the caller keeps maintenance on and every folder
 * for the operator.
 */
final class FileSwap
{
    public const FILE = 'recovery-files.json';

    /** @param  array<string, mixed>  $journal */
    private function __construct(private array $journal, private readonly string $path) {}

    public static function path(): string
    {
        return rtrim((string) config('backup.control_path'), '/').'/'.self::FILE;
    }

    /** Starts the journal of a swap; nothing has moved yet. */
    public static function begin(string $root, string $prevDir, string $restoredDir, string $request): self
    {
        $path = self::path();
        if (is_file($path)) {
            $existing = self::load();
            if ($existing !== null && ! in_array($existing->state(), ['rolledback', 'committed'], true)) {
                throw new \RuntimeException('An earlier files swap is not settled');
            }
        }
        if (file_exists($prevDir)) {
            throw new \RuntimeException('The previous files folder already exists');
        }
        $swap = new self([
            'request' => $request, 'root' => $root, 'prev' => $prevDir, 'restored' => $restoredDir,
            'live_entries' => self::entries($root),
            'restored_entries' => is_dir($restoredDir) ? self::entries($restoredDir) : [],
            'moves' => [], 'state' => 'swapping',
        ], $path);
        $swap->save();

        return $swap;
    }

    /** The journal on disk, or null when there is none. An unreadable journal is an exception: never guess. */
    public static function load(): ?self
    {
        $path = self::path();
        if (! is_file($path)) {
            return null;
        }
        $journal = json_decode((string) @file_get_contents($path), true);
        if (! is_array($journal) || ! isset($journal['root'], $journal['prev'], $journal['restored'], $journal['moves'], $journal['state'])) {
            throw new \RuntimeException('The files journal cannot be read');
        }

        return new self($journal, $path);
    }

    public function state(): string
    {
        return (string) $this->journal['state'];
    }

    public function request(): string
    {
        return (string) ($this->journal['request'] ?? '');
    }

    /** Live set to `.prev-<ts>/`, restored set into place. On failure it rolls back; throws in both cases. */
    public function swap(): void
    {
        $root = (string) $this->journal['root'];
        $prev = (string) $this->journal['prev'];
        $restored = (string) $this->journal['restored'];
        try {
            if (! @mkdir($prev, 0700) && ! is_dir($prev)) {
                throw new \RuntimeException('Cannot create the previous files folder');
            }
            foreach ($this->journal['live_entries'] as $entry) {
                $this->move("{$root}/{$entry}", "{$prev}/{$entry}");
            }
            foreach ($this->journal['restored_entries'] as $entry) {
                $this->move("{$restored}/{$entry}", "{$root}/{$entry}");
            }
            $this->journal['state'] = 'swapped';
            $this->save();
        } catch (SimulatedCrash $e) {
            throw $e;
        } catch (\Throwable $e) {
            $back = $this->rollback();

            throw new FileSwapFailed(($back ? 'files swap failed and was undone: ' : 'files swap failed and could not be undone: ').$e->getMessage(), $back);
        }
    }

    /**
     * Puts every entry back. Returns true only when the files root is exactly as it was before the swap.
     */
    public function rollback(): bool
    {
        if ($this->state() === 'rolledback') {
            return $this->settled();
        }
        if ($this->state() === 'committed') {
            return false; // a committed recovery is never undone
        }
        try {
            for ($i = count($this->journal['moves']) - 1; $i >= 0; $i--) {
                $move = $this->journal['moves'][$i];
                if ($move['state'] === 'undone') {
                    continue;
                }
                $atFrom = file_exists($move['from']) || is_link($move['from']);
                $atTo = file_exists($move['to']) || is_link($move['to']);
                if ($atFrom && ! $atTo) {
                    // never moved, or already moved back
                    $this->journal['moves'][$i]['state'] = 'undone';
                    $this->save();

                    continue;
                }
                if (! $atTo || $atFrom) {
                    return false; // neither place or both: ambiguous, leave everything for the operator
                }
                RecoveryFaults::check('files.undo');
                if (! @rename($move['to'], $move['from']) || ! file_exists($move['from']) || file_exists($move['to'])) {
                    return false;
                }
                $this->journal['moves'][$i]['state'] = 'undone';
                $this->save();
            }
            if (! $this->settled()) {
                return false;
            }
            $prev = (string) $this->journal['prev'];
            if (is_dir($prev) && ! @rmdir($prev)) {
                return false;
            }
            $this->journal['state'] = 'rolledback';
            $this->save();

            return true;
        } catch (SimulatedCrash $e) {
            throw $e;
        } catch (\Throwable) {
            return false;
        }
    }

    /** After the recovery is committed the swap can never be undone. */
    public function commit(): void
    {
        $this->journal['state'] = 'committed';
        $this->save();
    }

    /** Removes the journal of a settled swap (rolled back or committed). */
    public function forget(): void
    {
        if (in_array($this->state(), ['rolledback', 'committed'], true) && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    /** The root holds exactly the live entries, the restored entries are home, the previous folder is empty. */
    private function settled(): bool
    {
        $root = self::entries((string) $this->journal['root']);
        $live = $this->journal['live_entries'];
        sort($root);
        sort($live);
        if ($root !== $live) {
            return false;
        }
        $restored = (string) $this->journal['restored'];
        foreach ($this->journal['restored_entries'] as $entry) {
            if (! file_exists("{$restored}/{$entry}") && ! is_link("{$restored}/{$entry}")) {
                return false;
            }
        }
        $prev = (string) $this->journal['prev'];

        return ! is_dir($prev) || count(scandir($prev) ?: []) <= 2;
    }

    private function move(string $from, string $to): void
    {
        if (file_exists($to) || is_link($to)) {
            throw new \RuntimeException('Refusing to replace '.basename($to));
        }
        $this->journal['moves'][] = ['from' => $from, 'to' => $to, 'state' => 'pending'];
        $this->save();
        RecoveryFaults::check('files.move');
        if (! @rename($from, $to) || file_exists($from) || ! (file_exists($to) || is_link($to))) {
            throw new \RuntimeException('Cannot move '.basename($from));
        }
        $this->journal['moves'][array_key_last($this->journal['moves'])]['state'] = 'done';
        $this->save();
        RecoveryFaults::check('files.moved');
    }

    private function save(): void
    {
        RecoveryControl::atomic($this->path, (string) json_encode($this->journal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 0600);
    }

    /**
     * Names a swap moves: everything that does not start with a dot, so the `.restore-*` and `.prev-*`
     * folders of recoveries stay where they are.
     *
     * @return list<string>
     */
    public static function entries(string $dir): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '' && $name[0] !== '.') {
                $out[] = $name;
            }
        }

        return $out;
    }
}
