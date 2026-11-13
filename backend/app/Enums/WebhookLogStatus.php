<?php

namespace App\Enums;

enum WebhookLogStatus: string
{
    case Received = 'received';
    case Processed = 'processed';
    case InvalidSignature = 'invalid_signature';
    case Failed = 'failed';
}