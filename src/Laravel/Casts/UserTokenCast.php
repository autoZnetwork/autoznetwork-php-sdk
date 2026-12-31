<?php

namespace Autoznetwork\AutozNetwork\Laravel\Casts;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Saloon\Http\Auth\AccessTokenAuthenticator;
use Throwable;

/**
 * Stores a user's autoZnetwork OAuth tokens (access token, refresh token, expiry)
 * in one text column, encrypted with the application key.
 *
 * Two things the applications' own copies of this cast did not do:
 *
 * - The column is encrypted at rest. Rows written before (plain JSON) are still
 *   read, and are encrypted the next time they are saved.
 * - The attribute never serializes. `toArray()` and `toJson()` give null for it,
 *   so the tokens cannot reach a page's props or an API response even when the
 *   model forgets to hide the attribute.
 *
 * @implements CastsAttributes<AccessTokenAuthenticator|null, AccessTokenAuthenticator|null>
 */
final class UserTokenCast implements CastsAttributes, SerializesCastableAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?AccessTokenAuthenticator
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $data = json_decode($this->plain($value) ?? '', true);

        if (! is_array($data) || ! isset($data['access_token']) || ! is_string($data['access_token'])) {
            return null;
        }

        return new AccessTokenAuthenticator(
            accessToken: $data['access_token'],
            refreshToken: $data['refresh_token'] ?? null,
            expiresAt: $this->expiresAt($data['expires_at'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if (! $value instanceof AccessTokenAuthenticator) {
            return null;
        }

        $json = (string) json_encode([
            'access_token' => $value->getAccessToken(),
            'refresh_token' => $value->getRefreshToken(),
            'expires_at' => $value->getExpiresAt()?->format(DateTimeInterface::ATOM),
        ]);

        // Encrypting the same tokens again gives different bytes each time, and
        // Eloquent re-runs this on every dirty check, so an unchanged token keeps
        // the bytes already stored. Otherwise the model would always look dirty.
        $current = $attributes[$key] ?? null;

        if (is_string($current) && ! str_starts_with(ltrim($current), '{') && $this->plain($current) === $json) {
            return $current;
        }

        return Crypt::encryptString($json);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): null
    {
        return null;
    }

    /**
     * The stored JSON: as is for a row written before encryption, decrypted
     * otherwise. Null when it cannot be decrypted (the application key changed),
     * which reads as "no token" and sends the user to sign in again.
     */
    private function plain(string $value): ?string
    {
        if (str_starts_with(ltrim($value), '{')) {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }

    private function expiresAt(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }
}
