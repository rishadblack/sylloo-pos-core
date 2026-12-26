<?php

namespace Rishadblack\SyllooPosCore\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;

/**
 * Like Laravel's `encrypted` cast, but a value that can not be decrypted reads as null instead of breaking the page:
 * with the per-install key (the PC till's App\Support\ProcessSecrets) a value encrypted under a key that is gone (another
 * Windows user, a restored database) only means signing in online again. It encrypts with the models' encrypter
 * (`Model::encryptUsing()`, else `Crypt`), so a till that keeps its key elsewhere (the Android till: the Keystore)
 * sets it once for every encrypted column.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class TolerantEncrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Model::currentEncrypter()->decrypt($value, false);
        } catch (DecryptException) {
            return null;
        }
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Model::currentEncrypter()->encrypt((string) $value, false);
    }
}
