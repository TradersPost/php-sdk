<?php

// The sign-in of an app, step by step, against a stand-in server: the credentials are made up and nothing leaves this program.
// In your app, leave out `httpClient:`, keep the state and the code verifier in the person's session between steps 2 and 4, and send the
// person to `$request->url`.
// Run: php examples/oauth.php

require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use TradersPost\Client;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\TimeoutException;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthException;
use TradersPost\OAuth\Scope;

// Answers the token endpoint like the real one: a code works for the first token, a refresh token renews it.
$fakeServer = new class () implements ClientInterface {
    private int $issued = 0;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        ++$this->issued;

        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token'  => 'example-access-' . $this->issued,
            'token_type'    => 'Bearer',
            'expires_in'    => 3600,
            'refresh_token' => 'example-refresh-' . $this->issued,
            'scope'         => 'read:account read:trading',
        ], JSON_THROW_ON_ERROR));
    }
};

$redirectUri = 'https://app.example/callback';
$issuer      = 'https://api.traderspost.io';

// 1. Make the helpers with your app. They need no token and no client.
$oauth = new OAuth(clientId: 'my-app', clientSecret: 'fake-client-secret', httpClient: $fakeServer);

// 2. Build the authorization request: keep state and code verifier on your server (in the person's session), send the person to url.
$request = $oauth->newAuthorizationRequest($redirectUri, Scope::defaults());
$session = ['state' => $request->state, 'codeVerifier' => $request->codeVerifier];

echo 'send the person to ', $request->url, "\n";

// 3. The person approves, and the server sends them back to $redirectUri. Here is that address, made up.
$callback = $redirectUri . '?code=example-code&state=' . rawurlencode($session['state']) . '&iss=' . rawurlencode($issuer);

try {
    // 4. Read the redirect: the code comes only when the state is yours and the answer is from the server you asked.
    $code = OAuth::parseCallback($callback, $session['state'], $issuer);

    // 5. Trade the code for tokens. A code works once.
    $tokens = $oauth->exchange($code, $redirectUri, $session['codeVerifier']);

    // 6. Use the access token: it acts for the person who approved, within the scopes they approved.
    $client = new Client($tokens->accessToken);

    echo 'signed in with ', implode(' ', $tokens->scopes), '; the client is a ', $client::class, "\n";

    // 7. Renew when the access token is (nearly) expired, and store the new refresh token: it changes at each renewal. The margin is in
    // seconds; this one is larger than the 3600 s of the fake token, so the example takes the renewal path (use a minute or so in your app).
    if ($tokens->expired(7200) && $tokens->refreshToken !== null) {
        $tokens = $oauth->refresh($tokens->refreshToken);

        echo 'renewed, with ', implode(' ', $tokens->scopes), "\n";
    }
} catch (OAuthException $e) { // the person said no (access_denied), a wrong state, a refused code
    fwrite(STDERR, $e->errorCode . ': ' . $e->description . "\n");
    exit(1);
} catch (ConnectionException | TimeoutException $e) { // no answer
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
