<?php

declare(strict_types=1);

namespace AliMirzaei\Idempotency;

enum ClaimResult
{
    case Acquired;
    case Replay;
    case InProgress;
    case DifferentRequest;
}
