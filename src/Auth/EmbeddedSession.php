<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Auth;

use Timowae\OkSdk\RestCredentials;
use Timowae\OkSdk\UserProfile;

final readonly class EmbeddedSession
{
    /** @internal */
    public function __construct(
        public RestCredentials $credentials,
        public UserProfile $profile,
    ) {
    }
}
