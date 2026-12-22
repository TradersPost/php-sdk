<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

/** How a confidential app proves itself at the token endpoint. */
enum ClientAuthMethod: string
{
    /** A public app: it sends only its client id and relies on PKCE. */
    case NONE = 'none';

    /** `client_id` and `client_secret` in the body of the token request. */
    case CLIENT_SECRET_POST = 'client_secret_post';

    /** HTTP Basic: the form-encoded id and secret, joined by a colon, in Base64. */
    case CLIENT_SECRET_BASIC = 'client_secret_basic';
}
