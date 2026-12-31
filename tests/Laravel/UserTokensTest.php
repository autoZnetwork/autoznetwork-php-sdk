<?php

use Autoznetwork\AutozNetwork\Exceptions\AuthenticatorMissing;
use Autoznetwork\AutozNetwork\Laravel\Casts\UserTokenCast;
use Autoznetwork\AutozNetwork\Laravel\UserTokens;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Saloon\Exceptions\Request\Statuses\InternalServerErrorException;
use Saloon\Http\Auth\AccessTokenAuthenticator;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\OAuth2\GetRefreshTokenRequest;

class TokenUser extends Model
{
    protected $table = 'token_users';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['autoznetwork_auth' => UserTokenCast::class];
    }
}

beforeEach(function () {
    config()->set('database.default', 'testing');
    config()->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('cache.default', 'array');

    Schema::create('token_users', function (Blueprint $table) {
        $table->id();
        $table->text('autoznetwork_auth')->nullable();
        $table->timestamps();
    });
});

afterEach(fn () => MockClient::destroyGlobal());

function tokenUser(?string $accessToken = 'access-1', ?string $refreshToken = 'refresh-1', ?DateTimeImmutable $expiresAt = null): TokenUser
{
    return TokenUser::create([
        'autoznetwork_auth' => is_null($accessToken)
            ? null
            : new AccessTokenAuthenticator($accessToken, $refreshToken, $expiresAt ?? new DateTimeImmutable('+1 day')),
    ]);
}

function refreshAnswers(array ...$answers): void
{
    MockClient::global([
        GetRefreshTokenRequest::class => MockResponse::make(...($answers[0] ?? [[]])),
    ]);
}

it('stores the tokens encrypted and reads them back', function () {
    $user = tokenUser();

    $stored = DB::table('token_users')->value('autoznetwork_auth');

    expect($stored)->not->toContain('access-1')
        ->and($stored)->not->toContain('refresh-1')
        ->and($user->fresh()->autoznetwork_auth->getAccessToken())->toBe('access-1')
        ->and($user->fresh()->autoznetwork_auth->getRefreshToken())->toBe('refresh-1');
});

it('still reads a row written as plain JSON before encryption', function () {
    DB::table('token_users')->insert([
        'autoznetwork_auth' => json_encode(['access_token' => 'old-access', 'refresh_token' => 'old-refresh', 'expires_at' => '2030-01-01T00:00:00+00:00']),
    ]);

    $authenticator = TokenUser::query()->sole()->autoznetwork_auth;

    expect($authenticator->getAccessToken())->toBe('old-access')
        ->and($authenticator->getExpiresAt()->format('Y'))->toBe('2030');
});

it('reads a value it cannot decrypt as no token', function () {
    DB::table('token_users')->insert(['autoznetwork_auth' => 'not-json-not-encrypted']);

    expect(TokenUser::query()->sole()->autoznetwork_auth)->toBeNull();
});

it('never serializes the tokens', function () {
    $user = tokenUser();

    expect($user->toArray()['autoznetwork_auth'])->toBeNull()
        ->and($user->toJson())->not->toContain('access-1');
});

it('returns a token that is not about to expire without calling autoZnetwork', function () {
    MockClient::global([]);

    expect(app(UserTokens::class)->for(tokenUser())->getAccessToken())->toBe('access-1');

    MockClient::getGlobal()->assertNothingSent();
});

it('renews a token that is about to expire and saves the new pair', function () {
    refreshAnswers([['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600]]);
    $user = tokenUser(expiresAt: new DateTimeImmutable('+30 seconds'));

    $authenticator = app(UserTokens::class)->for($user);

    expect($authenticator->getAccessToken())->toBe('access-2')
        ->and($user->autoznetwork_auth->getAccessToken())->toBe('access-2')
        ->and($user->isDirty())->toBeFalse()
        ->and($user->fresh()->autoznetwork_auth->getRefreshToken())->toBe('refresh-2');
});

it('takes the token another request already renewed instead of spending the refresh token twice', function () {
    MockClient::global([]);
    $user = tokenUser(expiresAt: new DateTimeImmutable('-1 minute'));

    // A second request saved a renewed token after this one loaded the user.
    TokenUser::query()->sole()->update([
        'autoznetwork_auth' => new AccessTokenAuthenticator('access-2', 'refresh-2', new DateTimeImmutable('+1 hour')),
    ]);

    expect(app(UserTokens::class)->for($user)->getAccessToken())->toBe('access-2');

    MockClient::getGlobal()->assertNothingSent();
});

it('clears the token and asks for a new sign-in when autoZnetwork rejects the refresh token', function (int $status) {
    refreshAnswers([['error' => 'invalid_grant'], $status]);
    $user = tokenUser(expiresAt: new DateTimeImmutable('-1 minute'));

    expect(fn () => app(UserTokens::class)->for($user))
        ->toThrow(AuthenticatorMissing::class, 'sign in through autoZnetwork again')
        ->and($user->fresh()->autoznetwork_auth)->toBeNull()
        ->and($user->autoznetwork_auth)->toBeNull();
})->with([400, 401]);

it('keeps the token when autoZnetwork is failing, not rejecting it', function () {
    refreshAnswers([['message' => 'Server Error'], 500]);
    $user = tokenUser(expiresAt: new DateTimeImmutable('-1 minute'));

    expect(fn () => app(UserTokens::class)->for($user))->toThrow(InternalServerErrorException::class)
        ->and($user->fresh()->autoznetwork_auth->getRefreshToken())->toBe('refresh-1');
});

it('clears an expired token that has no refresh token', function () {
    MockClient::global([]);
    $user = tokenUser(refreshToken: null, expiresAt: new DateTimeImmutable('-1 minute'));

    expect(fn () => app(UserTokens::class)->for($user))->toThrow(AuthenticatorMissing::class)
        ->and($user->fresh()->autoznetwork_auth)->toBeNull();
});

it('says the user has no token when none is stored', function () {
    app(UserTokens::class)->for(tokenUser(accessToken: null));
})->throws(AuthenticatorMissing::class, 'has no autoZnetwork OAuth token');

it('renews on request even when the token has not expired', function () {
    refreshAnswers([['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600]]);
    $user = tokenUser();

    expect(app(UserTokens::class)->refresh($user)->getAccessToken())->toBe('access-2');
});

it('does not touch updated_at or fire model events when it saves a renewed token', function () {
    refreshAnswers([['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600]]);
    $user = tokenUser(expiresAt: new DateTimeImmutable('-1 minute'));
    DB::table('token_users')->update(['updated_at' => '2020-01-01 00:00:00']);

    $saved = 0;
    TokenUser::saved(function () use (&$saved) {
        $saved++;
    });

    app(UserTokens::class)->for($user);

    expect($saved)->toBe(0)
        ->and(DB::table('token_users')->value('updated_at'))->toBe('2020-01-01 00:00:00');
});
