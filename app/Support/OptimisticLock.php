<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Edit conflicts (COMMON-STANDARD §3.4): a form posts the `version` it loaded; the row is locked,
 * compared and saved with version + 1, or STALE_VERSION is raised and nothing is written.
 */
final class OptimisticLock
{
    /**
     * Lock `$model` for update inside the caller's transaction and verify the loaded version.
     *
     * @template T of Model
     *
     * @param  T  $model
     * @return T the locked, fresh row
     */
    public static function check(Model $model, int $loadedVersion): Model
    {
        /** @var T $fresh */
        $fresh = $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();

        if ((int) $fresh->getAttribute('version') !== $loadedVersion) {
            $by = $fresh->getAttribute('updated_by');
            $name = $by ? User::query()->whereKey($by)->value('name') : null;

            throw new ApiError('STALE_VERSION', ['nama' => $name ?? 'pengguna lain']);
        }

        $fresh->setAttribute('version', $loadedVersion + 1);

        return $fresh;
    }
}
