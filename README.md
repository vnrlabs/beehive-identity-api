# Beehive Identity API

`vnrlabs/identity-api` is a Laravel 13 package for PHP 8.5. Composer installs Identity, Foundation and the neutral platform contracts. Laravel discovers the service provider. The host supplies its account provider and authentication configuration.

Run `composer validate --strict --no-check-lock`, `composer --working-dir=tests/ci test`, and `IDENTITY_API_TEST_CORE_ONLY=1 composer --working-dir=tests/ci test` from the package directory. The fixtures install the adapter and standalone Identity in separate clean hosts.

The versioned contract uses `/api/v1/identity` by default. It defines POST login/logout, GET me, and POST/GET/DELETE token collection operations plus DELETE a specific owned token. A host can select the prefix before routes are registered. The API uses shared Foundation Problem Details and request/correlation IDs independently of the Accept header.

Credential responses return only `access_token` and `token_type` with `Cache-Control: no-store`. Configure `public_claims` as a list of safe public claim names. The principal response groups claims in that configured order and preserves repeated values and provenance for each name. The token list maps only owned metadata and uses snake_case timestamp fields.

The native login limiter allows five attempts per normalized identifier and IP, with a separate limit of thirty per IP. Protected token issuance allows ten requests per verified actor, and other protected endpoints allow sixty. Override the four positive integers in `rate_limits` using a shared Laravel cache store where required. Email normalization trims and lowercases by default; configure an invokable `login_normalizer` when the credential provider uses different normalization.

Install the host's Sanctum migration and use a native tokenable account model. Select the native credential guard with `identity-api.credential_guard` and the Sanctum guard with `identity.sanctum_guard`. The adapter verifies the actual bearer using native Sanctum and leaves the host's stateful guard configuration available to other routes.

Define the native Gate abilities `identity-api.login` and `identity-api.tokens.issue`, `identity-api.tokens.list`, `identity-api.tokens.revoke`, and `identity-api.tokens.revoke-all`. A missing ability denies the operation. For issuance, the Gate receives the requested token name and configured abilities; specific revocation receives the token ID. Additional issuance also checks requested abilities against the current token. Configure `token_abilities` and native Sanctum expiry in the host.

The protected route stack runs Foundation correlation and scope cleanup first, then `ApiPrincipal`. That middleware verifies the bearer and invokes Identity's principal publisher before per-actor throttling, policies and controllers. Protected handlers can inject read-only `PrincipalContext`. Give hybrid browser or stateful SPA routes their own middleware stack.

Set `identity-api.enabled = true` after configuring the guards, account model and Gates. POST the configured identifier, password and `token_name` in the request body of `/api/v1/identity/login`. The adapter reads only those fields and never accepts credentials from the query string. Set `login_identifier_rules` to a list of extra Laravel rules to override the default email rule. Client-supplied owner, abilities and expiry fields have no effect.

GET `/me` projects the verified principal. Use the ordinary `identity-api.me.response` filter to add namespaced extension keys. The filter receives an initially empty array and a `principal` hook argument containing the immutable verified principal. Return JSON-compatible values under keys such as `example.badge`. The filter cannot replace identity fields or claims.

POST `/logout` with the bearer you are ending and an empty body. The successful response is empty with status 204. The operation revokes only the bearer used for that request; other tokens and browser sessions stay usable.

Use POST `/tokens` with `token_name` to create an additional credential. GET `/tokens` lists owned metadata. DELETE `/tokens/{id}` or DELETE `/tokens` revokes one or all owned tokens respectively. Both delete requests require an empty body. The collection delete includes the current bearer, while a different owner's tokens stay intact.

## Try the seven endpoints

Use a configured HTTPS host and an authorized fixture account. Set `API_URL` to the Identity API prefix, and set `API_EMAIL` and `API_PASSWORD` in your local environment. The example uses curl and jq. Configure the listed native Gate abilities for the fixture account, including issuance, listing and revocation.

```sh
login() {
  jq -n --arg name "$1" '{email: env.API_EMAIL, password: env.API_PASSWORD, token_name: $name}' |
    curl -fsS -H 'Content-Type: application/json' --data-binary @- "$API_URL/login" |
    jq -er .access_token
}
token=$(login walkthrough)
curl -fsS -H "Authorization: Bearer $token" "$API_URL/me"
extra=$(
  curl -fsS -H "Authorization: Bearer $token" -H 'Content-Type: application/json' \
    -d '{"token_name":"walkthrough-extra"}' "$API_URL/tokens" | jq -er .access_token
)
id=$(
  curl -fsS -H "Authorization: Bearer $token" "$API_URL/tokens" |
    jq -er '.[] | select(.name == "walkthrough-extra") | .id'
)
curl -fsS -X DELETE -H "Authorization: Bearer $token" "$API_URL/tokens/$id"
curl -sS -o /dev/null -w '%{http_code}\n' -H "Authorization: Bearer $extra" "$API_URL/me"
curl -fsS -X POST -H "Authorization: Bearer $token" "$API_URL/logout"
token=$(login walkthrough-final)
curl -fsS -X DELETE -H "Authorization: Bearer $token" "$API_URL/tokens"
unset token extra
```

Login returns 200, additional token issuance returns 201, and confirmed logout or revocation returns 204. The revoked bearer check prints 401. The list and principal endpoints return 200. Invalid input, missing or invalid authorization, denied operation and exceeded limits use the platform Problem Details schema with 422, 401, 403 and 429 respectively. Unexpected API failures use the shared 500 response. Adapter reporting records exception type and request/correlation IDs without attaching exception text or request credentials.

## Compose role-backed permissions

The package contributes four optional grant keys under the native `beehive.permissions` container tag. Foundation’s shared catalogue attributes these definitions to `vnrlabs/identity-api` as ordinary token-management grants. Keep the existing host Gate callbacks for request-level policy.

| Assignable grant | Reserved host policy |
| --- | --- |
| `identity-api.token.issue` | `identity-api.tokens.issue` |
| `identity-api.token.list` | `identity-api.tokens.list` |
| `identity-api.token.revoke` | `identity-api.tokens.revoke` |
| `identity-api.token.revoke-all` | `identity-api.tokens.revoke-all` |

A role-backed host can combine the grant with its own operation constraints inside the existing callback. For example, after importing the package constants:

```php
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use VnrLabs\Beehive\IdentityApi\Authorization\TokenPermissions;
use VnrLabs\Beehive\IdentityApi\Authorization\TokenPolicies;

Gate::define(TokenPolicies::ISSUE, function ($owner, string $name): Response {
    $grant = Gate::forUser($owner)->inspect(TokenPermissions::ISSUE);

    return $grant->allowed() && ! in_array($name, ['cli', 'mobile'], true)
        ? Response::deny(null, 'host.token.name_blocked')
        : $grant;
});
```

Register any public denial code with Foundation's `ProblemMappingRegistry::registerRestriction()` and supply its title and optional detail as translation keys. For example, register `host.token.name_blocked` with `host::errors.token_name_blocked` and provide the translation in the host. Foundation renders the localized problem. Unregistered reasons use the generic failure response. Login only exposes a registered reason after credential verification.

Hosts without a role catalogue can continue defining the same policy callbacks using their own rules. Login remains the independent `identity-api.login` policy. Keep that key and every `identity-api.tokens.*` key out of persisted RBAC records so a grant resolver cannot short-circuit a host callback.

For an existing deployment, inventory reserved records and their role/direct assignments in each active guard before enabling the role-based resolver. Review each existing assignment against the intended host policy. Migrate approved token-management assignments to the corresponding singular `identity-api.token.*` keys, then remove the reserved assignments and records through the host's deployment migration. The login key has no assignable counterpart. Clear the grant resolver's permission cache and verify both a permitted operation and a granted operation blocked by its host condition.

## Standalone CI

Run `composer --working-dir=tests/ci test` with PHP 8.5, Git and Composer. The test fixture fetches the pinned standalone dependencies into a temporary directory. Development aliases exist only in the clean consumer fixture. See [migration provenance](MIGRATION_PROVENANCE.md) for the original source revision.
