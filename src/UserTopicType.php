<?php

declare(strict_types=1);

namespace Timowae\OkSdk;

enum UserTopicType: string
{
    case Post = 'USER';
    case Status = 'USER_STATUS';
    case Note = 'USER_NOTE';
}
