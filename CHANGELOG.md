# Changelog

All notable changes to `autoznetwork/autoznetwork-php-sdk` are documented here.

## 2.0.0

### Breaking

- The Laravel layer moved to its own package, `autoznetwork/laravel-autoznetwork`: the service
  provider, `config/autoznetwork.php`, the `AutozNetwork` facade, `AutozNetworkFactory`,
  `Casts\UserTokenCast` and `UserTokens`. The class names are unchanged
  (`Autoznetwork\AutozNetwork\Laravel\*`), so a Laravel application requires that package and changes
  no code. This package no longer mentions `illuminate/*` at all and depends on Saloon only.
- `AuthenticatorMissing` stays here: it is what the Laravel package throws.

### Unchanged

- The 0.x class aliases under `compat/` stay for now, although 1.0.0 said 2.0 would remove them.

## 1.2.0

### Added

- `Laravel\Casts\UserTokenCast`: stores a user's OAuth tokens encrypted with the application key and
  never serializes them (`toArray()` / `toJson()` give null). It replaces the plain-JSON cast each
  application carried, and still reads rows that cast wrote.
- `Laravel\UserTokens`: `for($user)` returns a valid token, renewing one that expires within 60
  seconds under a cache lock and saving the new pair without model events. `refresh($user)` renews
  now; `forget($user)` clears the stored token.
- `AuthenticatorMissing::userTokenRejected()`: thrown (after the stored token is cleared) when
  autoZnetwork answers a refresh with 400 or 401, so the application can ask for a new sign-in once.

### Changed

- The `illuminate/*` packages are suggested, not required: `illuminate/contracts` and
  `illuminate/support` moved out of `require`, and `illuminate/database` (for the cast and
  `UserTokens`) joins them. A Laravel application already has all three, so nothing changes there; a
  plain PHP consumer now installs Saloon only. Laravel below 11 is declared as a conflict.
- autoZnetwork now issues 30-day access tokens with 180-day refresh tokens (was one year each), so an
  application that calls the API as the signed-in user will renew about monthly.

## 1.1.0

### Added

- `valuations()->estimate($vin, $mileage, $trim = null, $locationId = null)`: what a vehicle not in
  stock is worth today, from the organization's valuation books (`POST /valuations/estimate`). Needs
  the Appraisals add-on; without it the API answers 403 with `code: addon_not_enabled`.

## 1.0.0

### Breaking

- The namespace is now `Autoznetwork\AutozNetwork\` (was `AutozNetwork\`). The old names keep working
  in 1.x through lazily autoloaded aliases under `compat/`, so `use` statements, type hints,
  `extends BaseResource` and `assertSent(OldName::class)` need no change yet. One exception: Saloon's
  `MockClient` looks responses up by the request's real class name, so test maps keyed by old request
  names (`[AutozNetwork\Requests\...::class => MockResponse::make()]`) must switch to the new names.
  The aliases are removed in 2.0.
- Tenant scoping is immutable: `withOrganization()`, `withEnterprise()` and `withEntity()` return a
  new client and leave the original unchanged. Code that called them and ignored the return value must
  use the returned client. The mutable `organization()` / `enterprise()` aliases are gone.
- `AutozNetwork::__construct(Authenticator $authenticator, ?string $apiUrl = null, ...)` is typed; the
  third `AuthenticationType` argument and the `AuthenticationType` class are gone. Use
  `withEntity(EntityType $type, int|string $id)`.
- Removed requests and resources whose endpoints no longer exist on the API: Notifications, Roles,
  Permissions, Feeds create/get/delete, Syndications create/get/delete, `users()->delete()`,
  `vehicle()->bodyStyles()->get()`, `CreateInventoryImageRequest`. `AuthenticationException` and
  `AutozNetworkRequestException` (never thrown) are gone.
- Request constructor properties are `protected readonly`; `defaultQuery()` / `defaultBody()` are
  protected.

### Added

- Laravel wiring: `AutozNetworkServiceProvider` (auto-discovered), `AutozNetworkFactory`
  (`make()`, `asAdmin()`, `withAuthenticator()`, `resolveAuthenticatorUsing()`, `auth()`), the
  `AutozNetwork` facade and `config/autoznetwork.php` with the env names the applications already use.
  Applications can delete their own `AutozNetworkServiceProvider` and `AutoznetworkUtil`.
- `AuthenticatorMissing` thrown when a client is built without any token.
- `InventoryResource::findByStockOrVin()` and `InventoryResource::ANY_VEHICLE_FILTERS` (from the
  ChatMonster wrapper), `InventoryResource::activate()`.
- `filter()`, `exclude()`, `with()` and `orderBy()` on every resource.
- `EntityType::header()`.
- Connect (5s) and request (30s) timeouts, configurable.
- Non-JSON error responses (maintenance pages, WAF blocks) are summarized instead of quoted in
  exception messages.

### Fixed

- `withEntity()` sent a lowercase `X-AutozNetwork-organization-Id` header.
- `defaultOauthConfig()` on the API connector read properties that were never set.

## 0.4.0

- Last release under the `AutozNetwork\` namespace (Saloon 4).
