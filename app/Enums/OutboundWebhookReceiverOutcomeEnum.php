<?php

declare(strict_types=1);

namespace App\Enums;

enum OutboundWebhookReceiverOutcomeEnum
{
    case Recorded;
    case Paused;
    case Discarded;
}
