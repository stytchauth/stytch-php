# Stytch PHP SDK

The Stytch PHP SDK makes it simple to integrate Stytch into your PHP application.

## Installation

Install the SDK using Composer:

```bash
composer require stytch/stytch-php
```

## Usage

### Consumer (B2C) Client

```php
use Stytch\Consumer\Client;

$client = new Client(
    projectId: 'project-test-12345678-1234-1234-1234-123456789012',
    secret: 'secret-test-12345678901234567890123456789012',
);

// Create a user
$response = $client->users->create([
    'email' => 'user@example.com'
]);
```

### B2B Client

```php
use Stytch\B2B\Client;

$client = new Client(
    projectId: 'project-test-12345678-1234-1234-1234-123456789012',
    secret: 'secret-test-12345678901234567890123456789012',
);

// Create an organization
$response = $client->organizations->create([
    'organization_name' => 'Example Corp',
    'organization_slug' => 'example-corp'
]);
```

## Environment

The SDK supports both test and live environments:

- `test`: Uses `https://test.stytch.com`
- `live`: Uses `https://api.stytch.com`

If no environment is specified, the SDK will auto-detect based on your project ID.

## Async API Support

All SDK methods have async counterparts that return Guzzle Promises, allowing for non-blocking operations and concurrent requests.

### Basic Async Usage

```php
use GuzzleHttp\Promise\Utils;

// Single async request
$promise = $client->users->getAsync(['user_id' => 'user-123']);
$user = $promise->wait(); // Block until response

// Or use promise chaining
$promise->then(function($user) {
    echo "User: " . $user->name->firstName;
})->otherwise(function($exception) {
    echo "Error: " . $exception->getMessage();
});
```

### Concurrent Requests

```php
use GuzzleHttp\Promise\Utils;

// Send multiple requests concurrently
$promises = [
    'user1' => $client->users->getAsync(['user_id' => 'user-123']),
    'user2' => $client->users->getAsync(['user_id' => 'user-456']),
    'user3' => $client->users->getAsync(['user_id' => 'user-789']),
];

// Wait for all to complete
$responses = Utils::settle($promises)->wait();

foreach ($responses as $key => $response) {
    if ($response['state'] === 'fulfilled') {
        echo "User {$key}: " . $response['value']->name->firstName . "\n";
    } else {
        echo "Error for {$key}: " . $response['reason']->getMessage() . "\n";
    }
}
```

### Advanced Promise Usage

```php
use GuzzleHttp\Promise\Utils;

// Chain multiple operations
$client->users->createAsync(['email' => 'user@example.com'])
    ->then(function($createResponse) use ($client) {
        // User created, now send magic link
        return $client->magic_links->email->sendAsync([
            'user_id' => $createResponse->userId,
            'email' => $createResponse->user->emails[0]->email,
        ]);
    })
    ->then(function($sendResponse) {
        echo "Magic link sent! Request ID: " . $sendResponse->requestId;
    })
    ->otherwise(function($exception) {
        echo "Error in chain: " . $exception->getMessage();
    });
```

## Verifying JWTs Locally

Local JWT verification (`sessions->authenticateJwtLocal`, `sessions->authenticateJwt`, and `Stytch\Shared\JwtHelpers::authenticateJwtLocal`) accepts tokens signed with RS256 or ML-DSA-44.

`JwtHelpers::authenticateJwtLocal` checks the signature, issuer, audience, and times, but not the scopes or the type of token. If you use it to verify M2M or Connected Apps access tokens, check the scopes yourself and reject session JWTs. Both claims are in the `payload` that it returns:

```php
use Stytch\Shared\JwtHelpers;

// Fetch your project's JWKS and index the keys by kid. This endpoint needs no credentials.
$response = (new \GuzzleHttp\Client())->get("https://api.stytch.com/v1/sessions/jwks/{$projectId}");
$jwks = array_column(json_decode($response->getBody()->getContents(), true)['keys'], null, 'kid');

$payload = JwtHelpers::authenticateJwtLocal($jwks, $accessToken, $projectId)['payload'];

$isSessionJwt = isset($payload['https://stytch.com/session']);
$scopes = explode(' ', $payload['scope'] ?? '');
if ($isSessionJwt || !in_array('read:users', $scopes, true)) {
    // Reject the token
}
```

- Cache the JWKS for about 5 minutes, as the SDK does, instead of fetching it for every token. New keys are picked up when the cache expires.
- For B2B projects, use `/v1/b2b/sessions/jwks/{$projectId}`. For test projects, use `https://test.stytch.com`.
- Don't build the JWKS from `sessions->getJWKS()`, which leaves out the key data that ML-DSA-44 needs.
- The helper only accepts an issuer that contains your project ID. If a token was issued through a custom domain, its `iss` can be `https://<your domain>` without the project ID, and the helper rejects it.

ML-DSA-44 needs PHP 8.4 or newer with OpenSSL 3.5 or newer. Both are required. The SDK's ML-DSA-44 tests run in the `php:8.4-cli-trixie` image. To check your PHP:

```bash
php -r 'echo PHP_VERSION, " ", OPENSSL_VERSION_TEXT, "\n";'
```

On other runtimes, verifying an ML-DSA-44 token throws `Stytch\Core\MLDSAUnsupportedException` (a subclass of `StytchException`), and RS256 tokens still verify as before. `sessions->authenticateJwt` does not throw it, because it falls back to the Stytch API when a token cannot be verified locally.

## Error Handling

The SDK throws `StytchException` for API errors:

```php
use Stytch\Core\StytchException;

try {
    $response = $client->users->create(['email' => 'invalid-email']);
} catch (StytchException $e) {
    echo 'Error: ' . $e->getMessage();
    echo 'Status Code: ' . $e->getCode();
    echo 'Error Type: ' . $e->getErrorType();
}
```

### Async Error Handling

Async methods handle errors through promise rejection:

```php
$client->users->getAsync(['user_id' => 'invalid-id'])
    ->then(function($user) {
        // Success handler
        return $user;
    })
    ->otherwise(function($exception) {
        // Error handler - $exception is a StytchException
        echo "Error: " . $exception->getMessage();
        echo "Status: " . $exception->getCode();
        return null; // Return fallback value
    });
```

## Requirements

- PHP 8.1 or higher
- Guzzle HTTP client
- PHP 8.4 or higher with OpenSSL 3.5 or higher, only to verify ML-DSA-44 JWTs locally (see [Verifying JWTs Locally](#verifying-jwts-locally))

## Upgrading to 4.0

Version 4.0 adds local verification of JWTs signed with ML-DSA-44. See [Verifying JWTs Locally](#verifying-jwts-locally) for the PHP and OpenSSL versions that it needs.

**Breaking change:** local verification only accepts RS256 and ML-DSA-44. Those are the only algorithms that Stytch signs JWTs with, so this only affects code that passes its own keys to `JwtHelpers::authenticateJwtLocal`.

## Upgrading to 2.0

### PHP 8.4 Compatibility

Version 2.0 adds full support for PHP 8.4 by using explicit nullable type declarations. If you're using PHP 8.4 with strict deprecation handling (common in PHPUnit/Laravel test environments), you **must** upgrade to v2.0+ to avoid deprecation errors.

**Fixed in v2.0:**

```php
// v1.x - Implicit nullable (deprecated in PHP 8.4)
function example(array $data = null) { }

// v2.0+ - Explicit nullable (PHP 8.4 compatible)
function example(?array $data = null) { }
```

### Breaking Changes

#### WhatsApp OTP Namespace Change

The WhatsApp OTP class has been renamed to fix capitalization:

```php
// v1.x
use Stytch\Consumer\Api\OTPsWhatsapp;  // Old
$client->otps->whatsapp->send(...);   // Still works

// v2.0+
use Stytch\Consumer\Api\OTPsWhatsApp;  // New (capital A)
$client->otps->whatsapp->send(...);   // Still works
```

**Impact:** Only affects code that directly imports or type-hints the `OTPsWhatsapp` class. The property access `$client->otps->whatsapp` remains unchanged.

### New Features in 2.0

- **Local JWT Authentication**: Authenticate JWTs locally without making an API call
- **RBAC Organization Policies**: Set and retrieve organization-specific RBAC policies
- **External ID Management**: Delete external IDs for users and organization members
- **DFP Email Risk API**: New device fingerprinting email risk endpoint

## Testing

The SDK includes a comprehensive test suite covering both Consumer and B2B functionality.

### Setup Tests

1. Set up environment variables:

```bash
export STYTCH_PROJECT_ID="your-consumer-project-id"
export STYTCH_PROJECT_SECRET="your-consumer-project-secret"
export STYTCH_B2B_PROJECT_ID="your-b2b-project-id"
export STYTCH_B2B_PROJECT_SECRET="your-b2b-project-secret"
```

2. Install test dependencies:

```bash
composer install
```

### Running Tests

```bash
# Run all tests
vendor/bin/phpunit

# Run Consumer tests only
vendor/bin/phpunit --testsuite Consumer

# Run B2B tests only
vendor/bin/phpunit --testsuite B2B

# Run with coverage
vendor/bin/phpunit --coverage-html coverage-html
```

### Test Coverage

The test suite covers:

**Consumer API:**

- Users: create, get, update, delete, search (sync & async)
- Passwords: create, authenticate, strength check, reset operations (sync & async)
- Sessions: authenticate, get, revoke, exchange (sync & async)
- Magic Links: send, authenticate, invite operations (sync & async)

**B2B API:**

- Organizations: create, get, update, delete, search (sync & async)
- Organization Members: create, get, update, delete, search, reactivate (sync & async)
- Passwords: create, authenticate, strength check, reset operations, discovery (sync & async)

**Async Functionality:**

- Core HTTP client async methods (GET, POST, PUT, DELETE)
- Promise chaining and error handling
- Concurrent request processing
- Integration with all API classes

See [tests/README.md](tests/README.md) for detailed testing documentation.

## Development

### Project Structure

```
src/
├── Consumer/           # Consumer (B2C) API client
│   ├── Api/           # API endpoint classes
│   ├── Models/        # Response models
│   └── Client.php     # Main consumer client
├── B2B/               # B2B API client
│   ├── Api/           # API endpoint classes
│   ├── Models/        # Response models
│   └── Client.php     # Main B2B client
├── Core/              # Shared core functionality
└── Shared/            # Shared utilities

tests/
├── Consumer/          # Consumer API tests
├── B2B/              # B2B API tests
├── Integration/      # Integration tests
└── TestCase.php      # Base test class
```

### Code Quality

This project uses:

- **PHPStan** for static analysis
- **PHPUnit** for testing
- **PSR-4** autoloading
- **PSR-12** coding standards

Run code quality checks:

```bash
vendor/bin/phpstan analyse src tests
vendor/bin/phpunit
```

## Contributing

Please see our [contribution guidelines](CONTRIBUTING.md) for details on how to contribute to this project.

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.
