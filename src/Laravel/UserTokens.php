<?php

namespace Autoznetwork\AutozNetwork\Laravel;

use Autoznetwork\AutozNetwork\Exceptions\AuthenticatorMissing;
use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Model;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Auth\AccessTokenAuthenticator;

/**
 * Gives a valid autoZnetwork OAuth token for a user, renewing the stored one when
 * it is about to expire.
 *
 * autoZnetwork issues short-lived access tokens and rotates the refresh token on
 * every use, so renewing has two traps this class owns:
 *
 * - Two requests that both find the token expired would both spend the same
 *   refresh token, and the second is rejected. Renewal runs under a cache lock,
 *   and whoever waited for the lock takes the token the first request saved.
 * - A refresh token that autoZnetwork rejects (revoked, expired, already used)
 *   will be rejected every time. The stored token is cleared and
 *   `AuthenticatorMissing::userTokenRejected()` is thrown, so the application can
 *   send the user to sign in again once, not fail on every request. A network
 *   failure or a 5xx clears nothing and is rethrown.
 *
 * The model's attribute is expected to cast with `UserTokenCast`.
 *
 *     $factory->resolveAuthenticatorUsing(fn () => $tokens->for(Auth::user()));
 */
final class UserTokens
{
    public const string DEFAULT_ATTRIBUTE = 'autoznetwork_auth';

    /**
     * Renew this long before the token expires, so a request never starts with a
     * token that runs out on the way.
     */
    public const int LEEWAY_SECONDS = 60;

    private const int LOCK_SECONDS = 20;

    private const int LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly AutozNetworkFactory $factory,
        private readonly Cache $cache,
    ) {}

    /**
     * The user's token, renewed first when it is about to expire.
     *
     * @throws AuthenticatorMissing when the user has no token, or autoZnetwork rejected its refresh token
     */
    public function for(Model $user, string $attribute = self::DEFAULT_ATTRIBUTE): AccessTokenAuthenticator
    {
        $authenticator = $user->getAttribute($attribute);

        if (! $authenticator instanceof AccessTokenAuthenticator) {
            throw AuthenticatorMissing::noUserToken();
        }

        return $this->isExpiring($authenticator)
            ? $this->renew($user, $attribute, $authenticator->getAccessToken())
            : $authenticator;
    }

    /**
     * Renew the user's token now, whatever its expiry says: for an API call that
     * was answered 401 because autoZnetwork revoked the access token early.
     *
     * @throws AuthenticatorMissing when the user has no token, or autoZnetwork rejected its refresh token
     */
    public function refresh(Model $user, string $attribute = self::DEFAULT_ATTRIBUTE): AccessTokenAuthenticator
    {
        $authenticator = $user->getAttribute($attribute);

        if (! $authenticator instanceof AccessTokenAuthenticator) {
            throw AuthenticatorMissing::noUserToken();
        }

        return $this->renew($user, $attribute, $authenticator->getAccessToken());
    }

    /**
     * Remove the user's stored token.
     */
    public function forget(Model $user, string $attribute = self::DEFAULT_ATTRIBUTE): void
    {
        $this->store($user, $attribute, null);
    }

    public function isExpiring(AccessTokenAuthenticator $authenticator): bool
    {
        $expiresAt = $authenticator->getExpiresAt();

        return ! is_null($expiresAt)
            && $expiresAt->getTimestamp() <= (new DateTimeImmutable)->getTimestamp() + self::LEEWAY_SECONDS;
    }

    /**
     * @param  string  $staleAccessToken  the access token the caller found unusable
     */
    private function renew(Model $user, string $attribute, string $staleAccessToken): AccessTokenAuthenticator
    {
        return $this->locked($user, $attribute, function () use ($user, $attribute, $staleAccessToken): AccessTokenAuthenticator {
            $stored = $user->newQueryWithoutScopes()->find($user->getKey())?->getAttribute($attribute);

            if (! $stored instanceof AccessTokenAuthenticator) {
                throw AuthenticatorMissing::noUserToken();
            }

            // Another request renewed it while this one waited for the lock.
            if ($stored->getAccessToken() !== $staleAccessToken && ! $this->isExpiring($stored)) {
                $this->remember($user, $attribute, $stored);

                return $stored;
            }

            if (is_null($stored->getRefreshToken())) {
                $this->forget($user, $attribute);

                throw AuthenticatorMissing::userTokenRejected();
            }

            try {
                $renewed = $this->factory->auth()->refreshAccessToken($stored);
            } catch (RequestException $exception) {
                if (! in_array($exception->getStatus(), [400, 401], true)) {
                    throw $exception;
                }

                $this->forget($user, $attribute);

                throw AuthenticatorMissing::userTokenRejected($exception);
            }

            $this->store($user, $attribute, $renewed);

            return $renewed;
        });
    }

    /**
     * Saves without model events: a token renewal is not a change to the user that
     * observers, activity logs or `updated_at` should record.
     */
    private function store(Model $user, string $attribute, ?AccessTokenAuthenticator $authenticator): void
    {
        $row = $user->newQueryWithoutScopes()->find($user->getKey()) ?? $user;

        $row->timestamps = false;
        $row->setAttribute($attribute, $authenticator);
        $row->saveQuietly();

        $this->remember($user, $attribute, $authenticator);
    }

    /**
     * Put the saved token on the caller's instance without marking it dirty.
     */
    private function remember(Model $user, string $attribute, ?AccessTokenAuthenticator $authenticator): void
    {
        $user->setAttribute($attribute, $authenticator);
        $user->syncOriginalAttribute($attribute);
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function locked(Model $user, string $attribute, Closure $callback): mixed
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            return $callback();
        }

        return $store
            ->lock('autoznetwork:user-token:'.$user->getMorphClass().":{$user->getKey()}:$attribute", self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, $callback);
    }
}
