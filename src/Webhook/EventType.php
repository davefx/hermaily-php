<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Webhook;

/**
 * Event types of Hermaily's native webhook format (EventType in openapi.yaml).
 */
enum EventType: string
{
    case Send = 'send';
    case Delivery = 'delivery';
    case DeliveryDelay = 'delivery_delay';
    case Bounce = 'bounce';
    case Complaint = 'complaint';
    case Reject = 'reject';
    case Open = 'open';
    case Click = 'click';
    case RenderingFailure = 'rendering_failure';
    case Unsubscribe = 'unsubscribe';
}
